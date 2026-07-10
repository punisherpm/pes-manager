<?php
/**
 * Авто-начисление очков прокачки за сезон из данных матч-центра.
 * Переиспользует разбор соревнований из includes/premium_results.php
 * (pm5_season_competition_buckets / pm5_competition_results) и подставляет
 * очковую таблицу регламента прокачек (includes/upgrade_rules.php).
 *
 * Три источника очков:
 *   1) Командные очки (места/стадии турниров) × коэффициент зарплаты клуба → пул клуба.
 *   2) Индивидуальные очки бомбардиров (чемпионат/ЛЧ/ЛЕ) → игроку.
 *   3) Базовый позиционный надел (за сезон, по позиции/возрасту/голам) → игроку.
 *
 * Идемпотентно: при commit удаляет прежние source='auto' записи сезона и пишет заново
 * (ручные/распределение/траты не трогаются).
 *
 * Требует подключённых includes/db.php ($pdo), includes/db_old.php ($db не нужен —
 * зарплата клуба читается через PDO), includes/premium_results.php, includes/upgrade_helpers.php.
 *
 * PHP 5.3-совместимо.
 */

require_once dirname(__FILE__) . '/upgrade_rules.php';
require_once dirname(__FILE__) . '/upgrade_helpers.php';
require_once dirname(__FILE__) . '/premium_results.php';
require_once dirname(__FILE__) . '/match_helpers.php'; // pm5_get_top_scorers

/** Голы каждого игрока за сезон (по сыгранным матчам соревнований сезона). */
if (!function_exists('pm5_upg_season_player_goals')) {
function pm5_upg_season_player_goals($pdo, $season_id) {
    $st = $pdo->prepare("
        SELECT me.player_id, COUNT(*) AS goals
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN competitions c ON c.id = m.competition_id
        WHERE c.season_id = ? AND me.event_type = 'goal' AND m.status = 'played'
        GROUP BY me.player_id
    ");
    $st->execute(array((int)$season_id));
    $out = array();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['player_id']] = (int)$r['goals'];
    }
    return $out;
}}

/**
 * Главный расчёт. $commit=false → dry-run (только разбивка, без записи в БД).
 * Возвращает структуру с разбивкой по клубам/игрокам.
 */
if (!function_exists('pm5_upg_calc_season')) {
function pm5_upg_calc_season($pdo, $season_id, $commit, $by_user_id, $force = false) {
    $season_id = (int)$season_id;

    // Защита пересчёта (commit): нельзя по закрытому сезону; если уже были траты/
    // распределения — только принудительно (иначе балансы могут уйти в минус).
    if ($commit) {
        $sst = $pdo->prepare("SELECT status FROM seasons WHERE id = ?");
        $sst->execute(array($season_id));
        $sstatus = (string)$sst->fetchColumn();
        if ($sstatus === 'finished' || $sstatus === 'archived') {
            return array('ok'=>false, 'error'=>'Сезон закрыт/архивирован — пересчёт очков недоступен.');
        }
        if (!$force) {
            $cc = $pdo->prepare("SELECT COUNT(*) FROM upgrade_point_ledger
                                 WHERE season_id = ? AND source IN ('spend','distribute')");
            $cc->execute(array($season_id));
            $used = (int)$cc->fetchColumn();
            if ($used > 0) {
                return array('ok'=>false, 'needs_force'=>true,
                    'error'=>'По сезону уже есть траты/распределения (' . $used . '). '
                        . 'Пересчёт перезапишет авто-начисления и может увести балансы в минус. '
                        . 'Повторите с галкой «Принудительно».');
            }
        }
    }

    $buckets = pm5_season_competition_buckets($pdo, $season_id);

    // Кэш результатов соревнований (место + стадии по клубам).
    // Учитываются только лиги, кубки и ЕК (вкл. суперкубки). Бакет 'wc' (ЧМ/сборные)
    // в расчёт прокачек НЕ берём.
    $results_cache = array();
    foreach (array('league','ucl','uel','cup','scup_league','scup_cup') as $bk) {
        foreach ($buckets[$bk] as $cid) {
            if (!isset($results_cache[$cid])) $results_cache[$cid] = pm5_competition_results($pdo, $cid);
        }
    }

    // ---------- 1. Командные очки → пул клуба ----------
    $club_team_points = array(); // club_id => raw team points
    // лиги (места)
    foreach ($buckets['league'] as $cid) {
        foreach ($results_cache[$cid] as $club_id => $r) {
            $club_team_points[$club_id] = (isset($club_team_points[$club_id]) ? $club_team_points[$club_id] : 0)
                + pm5_upg_league_place_points($r['seed']);
        }
    }
    // ЛЧ / ЛЕ
    foreach (array('ucl'=>'ucl', 'uel'=>'uel') as $bk => $t) {
        foreach ($buckets[$bk] as $cid) {
            foreach ($results_cache[$cid] as $club_id => $r) {
                $club_team_points[$club_id] = (isset($club_team_points[$club_id]) ? $club_team_points[$club_id] : 0)
                    + pm5_upg_ec_points($t, $r['seed'], $r['stages']);
            }
        }
    }
    // Кубок лиги
    foreach ($buckets['cup'] as $cid) {
        foreach ($results_cache[$cid] as $club_id => $r) {
            $club_team_points[$club_id] = (isset($club_team_points[$club_id]) ? $club_team_points[$club_id] : 0)
                + pm5_upg_cup_points($r['stages']);
        }
    }
    // Суперкубки (только победа)
    foreach (array('scup_league'=>false, 'scup_cup'=>true) as $bk => $is_uefa) {
        foreach ($buckets[$bk] as $cid) {
            foreach ($results_cache[$cid] as $club_id => $r) {
                $club_team_points[$club_id] = (isset($club_team_points[$club_id]) ? $club_team_points[$club_id] : 0)
                    + pm5_upg_supercup_points($r['stages'], $is_uefa);
            }
        }
    }

    // Применить коэффициент зарплаты клуба → пул
    $clubs_out = array();
    foreach ($club_team_points as $club_id => $raw) {
        $coeff = pm5_upg_salary_coeff(pm5_upg_club_salary_mln($pdo, $club_id));
        $pool  = (int)floor($raw * $coeff);
        $clubs_out[$club_id] = array('team_points'=>(int)$raw, 'coeff'=>$coeff, 'pool'=>$pool);
    }

    // ---------- 2. Индивидуальные очки бомбардиров ----------
    $player_scorer = array(); // player_id => points
    $scorer_detail = array(); // player_id => array of [comp_id, rank, pts]
    foreach (array('league','ucl','uel') as $bk) {
        foreach ($buckets[$bk] as $cid) {
            $top = pm5_get_top_scorers($pdo, $cid, 3);
            $rank = 0;
            foreach ($top as $row) {
                $rank++;
                $pts = pm5_upg_scorer_points($rank);
                if ($pts <= 0) continue;
                $pid = (int)$row['player_id'];
                $player_scorer[$pid] = (isset($player_scorer[$pid]) ? $player_scorer[$pid] : 0) + $pts;
                $scorer_detail[$pid][] = array('comp'=>(int)$cid, 'rank'=>$rank, 'pts'=>$pts);
            }
        }
    }

    // ---------- 3. Базовый («бесплатный») позиционный надел ----------
    // Получают: ВСЕ молодые игроки (≤21) и только АРЕНДОВАННЫЕ игроки 22+
    // (собственным игрокам 22+ базовый надел не положен).
    $season_goals = pm5_upg_season_player_goals($pdo, $season_id);

    // Игроки на активной аренде (для права 22+ на базовый надел)
    $loaned = array();
    foreach ($pdo->query("SELECT player_id FROM transfer_loans WHERE status='active'")->fetchAll(PDO::FETCH_COLUMN) as $lpid) {
        $loaned[(int)$lpid] = true;
    }

    $player_base = array(); // player_id => points
    $players = $pdo->query("SELECT id, position, age, club_id FROM players WHERE club_id IS NOT NULL AND club_id > 0")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($players as $p) {
        $pid = (int)$p['id'];
        $branch = pm5_upg_age_branch($p['age']);
        // 22+ получают базу только если в аренде; ≤21 — всегда
        if ($branch === 'a22' && empty($loaned[$pid])) continue;
        $posc = pm5_upg_position_class($p['position']);
        $goals = isset($season_goals[$pid]) ? $season_goals[$pid] : 0;
        $base = pm5_upg_base_allotment($posc, $branch, $goals);
        if ($base > 0) $player_base[$pid] = $base;
    }

    // ---------- Запись (если commit) ----------
    $ledger_rows = 0;
    if ($commit) {
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare("DELETE FROM upgrade_point_ledger WHERE season_id = ? AND source = 'auto'");
            $del->execute(array($season_id));

            // Пул клубов
            foreach ($clubs_out as $club_id => $d) {
                if ($d['pool'] <= 0) continue;
                pm5_upg_grant($pdo, 'club', $club_id, $season_id, $d['pool'],
                    'Командные очки сезона (×' . rtrim(rtrim(number_format($d['coeff'],1,'.',''),'0'),'.') . ')',
                    'auto', $by_user_id, 'pool', null);
                $ledger_rows++;
            }
            // Личные (бомбардиры)
            foreach ($player_scorer as $pid => $pts) {
                if ($pts <= 0) continue;
                pm5_upg_grant($pdo, 'player', $pid, $season_id, $pts,
                    'Бомбардир (личные очки)', 'auto', $by_user_id, 'scorer', null);
                $ledger_rows++;
            }
            // Базовый надел
            foreach ($player_base as $pid => $pts) {
                if ($pts <= 0) continue;
                pm5_upg_grant($pdo, 'player', $pid, $season_id, $pts,
                    'Базовый надел за сезон', 'auto', $by_user_id, 'base', null);
                $ledger_rows++;
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>$e->getMessage());
        }
    }

    return array(
        'ok'         => true,
        'season_id'  => $season_id,
        'committed'  => (bool)$commit,
        'clubs'      => $clubs_out,
        'player_scorer' => $player_scorer,
        'scorer_detail' => $scorer_detail,
        'player_base'   => $player_base,
        'ledger_rows'   => $ledger_rows,
    );
}}
