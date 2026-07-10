<?php
/**
 * Rating helpers — клубы, тренеры, лиги.
 *
 * Очки за матч:
 *   league / cup / group_knockout  — победа +2, ничья +1, поражение 0
 *   european_cup (ЕК)              — победа +3, ничья +2, поражение 0
 *
 * Сущности:
 *   club    — обе команды каждого сыгранного матча
 *   manager — matches.home_manager_id / away_manager_id (если NULL — не начисляем)
 *   league  — только ЕК-матчи: очки прибавляются лиге clubs.league_id обоих участников
 *
 * Scope:
 *   season  — season_id = competitions.season_id
 *   alltime — season_id IS NULL (точнее 0, см. UNIQUE с NULL в MySQL)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/io_helpers.php';

/**
 * Тариф очков по типу соревнования.
 * @return array{win:int,draw:int,loss:int}
 */
function pm5_rating_tariff($comp_type)
{
    if ($comp_type === 'european_cup') {
        return array('win' => 3, 'draw' => 2, 'loss' => 0);
    }
    // league, cup, group_knockout, custom — единая шкала
    return array('win' => 2, 'draw' => 1, 'loss' => 0);
}

/**
 * Определить исход для рейтинга по основному счёту/статусу матча.
 *
 * Пенальти и доп.время игнорируются: ничья в основное время = ничья в рейтинге.
 *
 * @return array|null  null если матч не учитывается (scheduled/cancelled),
 *                     иначе array(home => 'W'|'D'|'L', away => 'W'|'D'|'L')
 */
function pm5_rating_outcome($status, $home_score, $away_score)
{
    if ($status === 'technical_both') {
        return array('home' => 'L', 'away' => 'L');
    }
    if ($status === 'technical_home') {
        return array('home' => 'W', 'away' => 'L');
    }
    if ($status === 'technical_away') {
        return array('home' => 'L', 'away' => 'W');
    }
    if ($status !== 'played') {
        return null;
    }
    $hs = intval($home_score);
    $as = intval($away_score);
    if ($hs > $as) return array('home' => 'W', 'away' => 'L');
    if ($hs < $as) return array('home' => 'L', 'away' => 'W');
    return array('home' => 'D', 'away' => 'D');
}

function pm5_rating_points_for_outcome($tariff, $outcome)
{
    if ($outcome === 'W') return $tariff['win'];
    if ($outcome === 'D') return $tariff['draw'];
    return $tariff['loss'];
}

/**
 * Загрузить расширенный контекст матча для пересчёта.
 * @return array|null
 */
function pm5_rating_load_match_ctx($pdo, $match_id)
{
    $stmt = $pdo->prepare("
        SELECT m.id, m.status, m.home_score, m.away_score,
               m.home_club_id, m.away_club_id,
               m.home_national_team_id, m.away_national_team_id,
               m.home_manager_id, m.away_manager_id,
               c.type AS comp_type, c.season_id, c.participant_type,
               ch.league_id AS home_league_id,
               ca.league_id AS away_league_id
        FROM matches m
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN clubs ch ON ch.id = m.home_club_id
        LEFT JOIN clubs ca ON ca.id = m.away_club_id
        WHERE m.id = ?
    ");
    $stmt->execute(array(intval($match_id)));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Атомарно изменить агрегат рейтинга. Создаёт запись если её нет.
 * Все дельты могут быть отрицательными (для revert).
 *
 * Для alltime передавайте $season_id = 0 (NULL не годится для UNIQUE).
 * Внутри сохраняем 0, а во внешних API мапим в NULL.
 */
function pm5_rating_apply_delta($pdo, $subject_type, $subject_id, $scope, $season_id,
                                $d_points, $d_played, $d_wins, $d_draws, $d_losses)
{
    if ($subject_id <= 0) return;
    $season_id = ($scope === 'alltime') ? 0 : intval($season_id);

    $sel = $pdo->prepare("
        SELECT id FROM ratings
        WHERE subject_type = ? AND subject_id = ? AND scope = ? AND season_id = ?
    ");
    $sel->execute(array($subject_type, intval($subject_id), $scope, $season_id));
    $id = $sel->fetchColumn();

    if ($id) {
        $upd = $pdo->prepare("
            UPDATE ratings
            SET points = points + ?, matches_played = matches_played + ?,
                wins = wins + ?, draws = draws + ?, losses = losses + ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $upd->execute(array(
            intval($d_points), intval($d_played),
            intval($d_wins), intval($d_draws), intval($d_losses),
            intval($id)
        ));
    } else {
        $ins = $pdo->prepare("
            INSERT INTO ratings
                (subject_type, subject_id, scope, season_id,
                 points, matches_played, wins, draws, losses, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $ins->execute(array(
            $subject_type, intval($subject_id), $scope, $season_id,
            intval($d_points), intval($d_played),
            intval($d_wins), intval($d_draws), intval($d_losses)
        ));
    }
}

/**
 * Применить вклад матча в рейтинги (инкрементально).
 * Идемпотентно НЕ является — вызывать ровно один раз для каждого результата.
 */
function pm5_apply_match_to_ratings($pdo, $match_id, $sign = 1)
{
    $ctx = pm5_rating_load_match_ctx($pdo, $match_id);
    if (!$ctx) return;

    $outcomes = pm5_rating_outcome($ctx['status'], $ctx['home_score'], $ctx['away_score']);
    if ($outcomes === null) return;

    $tariff = pm5_rating_tariff($ctx['comp_type']);
    $sign = ($sign < 0) ? -1 : 1;
    $season_id = intval($ctx['season_id']);
    $is_ec = ($ctx['comp_type'] === 'european_cup');
    // Тип субъекта стороны: для ЧМ — сборная, иначе клуб (см. §1.5 NATIONAL_TEAMS.md)
    $subj_type = (isset($ctx['participant_type']) && $ctx['participant_type'] === 'national_team')
        ? 'national_team' : 'club';
    $is_nt = ($subj_type === 'national_team');

    $sides = array(
        'home' => array(
            'subject_id' => $is_nt ? intval($ctx['home_national_team_id']) : intval($ctx['home_club_id']),
            'manager_id' => intval($ctx['home_manager_id']),
            'league_id'  => intval($ctx['home_league_id']),
            'outcome'    => $outcomes['home'],
        ),
        'away' => array(
            'subject_id' => $is_nt ? intval($ctx['away_national_team_id']) : intval($ctx['away_club_id']),
            'manager_id' => intval($ctx['away_manager_id']),
            'league_id'  => intval($ctx['away_league_id']),
            'outcome'    => $outcomes['away'],
        ),
    );

    foreach ($sides as $s) {
        $pts = pm5_rating_points_for_outcome($tariff, $s['outcome']) * $sign;
        $played = 1 * $sign;
        $w = ($s['outcome'] === 'W') ? $sign : 0;
        $d = ($s['outcome'] === 'D') ? $sign : 0;
        $l = ($s['outcome'] === 'L') ? $sign : 0;

        // Субъект стороны: клуб ИЛИ сборная (очки идут в свой scope рейтинга)
        if ($s['subject_id'] > 0) {
            pm5_rating_apply_delta($pdo, $subj_type, $s['subject_id'], 'alltime', 0, $pts, $played, $w, $d, $l);
            pm5_rating_apply_delta($pdo, $subj_type, $s['subject_id'], 'season',  $season_id, $pts, $played, $w, $d, $l);
        }
        // manager — только если был зафиксирован на момент матча (и для клубов, и для сборных)
        if ($s['manager_id'] > 0) {
            pm5_rating_apply_delta($pdo, 'manager', $s['manager_id'], 'alltime', 0, $pts, $played, $w, $d, $l);
            pm5_rating_apply_delta($pdo, 'manager', $s['manager_id'], 'season',  $season_id, $pts, $played, $w, $d, $l);
        }
        // league — только ЕК (клубы)
        if ($is_ec && $s['league_id'] > 0) {
            pm5_rating_apply_delta($pdo, 'league', $s['league_id'], 'alltime', 0, $pts, $played, $w, $d, $l);
            pm5_rating_apply_delta($pdo, 'league', $s['league_id'], 'season',  $season_id, $pts, $played, $w, $d, $l);
        }
    }
}

function pm5_revert_match_from_ratings($pdo, $match_id)
{
    pm5_apply_match_to_ratings($pdo, $match_id, -1);
}

/**
 * Полный пересчёт. Очищает таблицу и применяет все сыгранные матчи.
 * Использовать при бэкфилле или починке. Внутри — собственная транзакция.
 */
function pm5_recalculate_all_ratings($pdo)
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM ratings");

        // 1) Для матчей с результатом, но без полного снапшота тренеров — добираем
        //    из текущей привязки тренеров (users.club_id / national_teams.manager_id).
        //    Условие OR: матчи с частичным снапшотом (одна сторона есть, другая NULL)
        //    тоже пересоберутся — иначе вторая сторона навсегда осталась бы без рейтинга.
        $missing = $pdo->query("
            SELECT id FROM matches
            WHERE status IN ('played','technical_home','technical_away','technical_both')
              AND (home_manager_id IS NULL OR away_manager_id IS NULL)
        ");
        while ($mrow = $missing->fetch(PDO::FETCH_ASSOC)) {
            pm5_set_match_manager_snapshot($pdo, intval($mrow['id']));
        }

        // 2) Полный пересчёт от истории матчей
        $stmt = $pdo->query("
            SELECT m.id
            FROM matches m
            JOIN competitions c ON c.id = m.competition_id
            WHERE m.status IN ('played','technical_home','technical_away','technical_both')
            ORDER BY m.id ASC
        ");
        $count = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            pm5_apply_match_to_ratings($pdo, intval($row['id']), 1);
            $count++;
        }
        $pdo->commit();
        return $count;
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Топ рейтинга. Тай-брейк: средние очки за матч (matches_played > 0), затем имя.
 *
 * @param string $subject_type  'club' | 'manager' | 'league'
 * @param array  $opts          scope = 'alltime' (default) | 'season' | 'multi'
 *                              season_id (для 'season'), season_ids array (для 'multi')
 *                              limit (default 50), offset (default 0)
 */
function pm5_get_rating_top($pdo, $subject_type, $opts = array())
{
    $scope = isset($opts['scope']) ? $opts['scope'] : 'alltime';
    $limit = isset($opts['limit']) ? max(1, intval($opts['limit'])) : 50;
    $offset = isset($opts['offset']) ? max(0, intval($opts['offset'])) : 0;

    if ($scope === 'multi') {
        $season_ids = isset($opts['season_ids']) ? array_filter(array_map('intval', $opts['season_ids'])) : array();
        if (!$season_ids) return array();
        $placeholders = implode(',', array_fill(0, count($season_ids), '?'));
        $sql = "
            SELECT subject_id, SUM(points) AS points, SUM(matches_played) AS matches_played,
                   SUM(wins) AS wins, SUM(draws) AS draws, SUM(losses) AS losses
            FROM ratings
            WHERE subject_type = ? AND scope = 'season' AND season_id IN ($placeholders)
            GROUP BY subject_id
        ";
        $params = array_merge(array($subject_type), $season_ids);
    } elseif ($scope === 'season') {
        $season_id = isset($opts['season_id']) ? intval($opts['season_id']) : 0;
        $sql = "
            SELECT subject_id, points, matches_played, wins, draws, losses
            FROM ratings
            WHERE subject_type = ? AND scope = 'season' AND season_id = ?
        ";
        $params = array($subject_type, $season_id);
    } else {
        $sql = "
            SELECT subject_id, points, matches_played, wins, draws, losses
            FROM ratings
            WHERE subject_type = ? AND scope = 'alltime' AND season_id = 0
        ";
        $params = array($subject_type);
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Подтянуть имя сущности и применить тай-брейк (avg points)
    $rows = pm5_rating_attach_names($pdo, $subject_type, $rows);

    usort($rows, function ($a, $b) {
        if ((int)$b['points'] !== (int)$a['points']) return (int)$b['points'] - (int)$a['points'];
        $aa = ((int)$a['matches_played'] > 0) ? ((float)$a['points'] / (int)$a['matches_played']) : 0.0;
        $bb = ((int)$b['matches_played'] > 0) ? ((float)$b['points'] / (int)$b['matches_played']) : 0.0;
        if ($bb != $aa) return ($bb > $aa) ? 1 : -1;
        return strcasecmp($a['name'], $b['name']);
    });

    // Проставить место
    $rank = 0; $prev_pts = null; $prev_avg = null; $shown = 0;
    foreach ($rows as $i => $r) {
        $shown++;
        $avg = ((int)$r['matches_played'] > 0) ? ((float)$r['points'] / (int)$r['matches_played']) : 0.0;
        if ($prev_pts === null || $r['points'] != $prev_pts || abs($avg - $prev_avg) > 1e-9) {
            $rank = $shown;
        }
        $rows[$i]['rank'] = $rank;
        $rows[$i]['avg_points'] = $avg;
        $prev_pts = $r['points'];
        $prev_avg = $avg;
    }

    return array_slice($rows, $offset, $limit);
}

/**
 * Получить рейтинг и позицию для конкретной сущности.
 * Возвращает array{rank,total,points,matches_played,wins,draws,losses,avg_points,name} или null.
 */
function pm5_get_rating_for($pdo, $subject_type, $subject_id, $opts = array())
{
    $opts['limit'] = 100000;
    $opts['offset'] = 0;
    $all = pm5_get_rating_top($pdo, $subject_type, $opts);
    $total = count($all);
    foreach ($all as $r) {
        if ((int)$r['subject_id'] === intval($subject_id)) {
            $r['total'] = $total;
            return $r;
        }
    }
    return null;
}

/**
 * Подтянуть имена для списка subject_id. Возвращает rows с полем name.
 */
function pm5_rating_attach_names($pdo, $subject_type, $rows)
{
    if (!$rows) return $rows;
    $ids = array();
    foreach ($rows as $r) $ids[(int)$r['subject_id']] = true;
    $ids = array_keys($ids);
    if (!$ids) return $rows;
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $names = array();
    $logos = array();
    if ($subject_type === 'club') {
        $st = $pdo->prepare("SELECT id, name, logo, league_id FROM clubs WHERE id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $names[(int)$c['id']] = $c['name'];
            $logos[(int)$c['id']] = $c['logo'];
        }
    } elseif ($subject_type === 'manager') {
        $st = $pdo->prepare("SELECT id, username FROM users WHERE id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $names[(int)$u['id']] = $u['username'];
        }
    } elseif ($subject_type === 'national_team') {
        $countries = array();
        $st = $pdo->prepare("SELECT id, name, country, logo FROM national_teams WHERE id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $names[(int)$t['id']] = $t['name'];
            $logos[(int)$t['id']] = $t['logo'];
            $countries[(int)$t['id']] = $t['country'];
        }
    } else { // league
        $st = $pdo->prepare("SELECT id, name FROM leagues WHERE id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $names[(int)$l['id']] = $l['name'];
        }
    }

    foreach ($rows as $i => $r) {
        $sid = (int)$r['subject_id'];
        $rows[$i]['name'] = isset($names[$sid]) ? $names[$sid] : ('#' . $sid);
        if ($subject_type === 'club') {
            $rows[$i]['logo'] = isset($logos[$sid]) ? $logos[$sid] : null;
        } elseif ($subject_type === 'national_team') {
            $rows[$i]['logo'] = isset($logos[$sid]) ? $logos[$sid] : null;
            $rows[$i]['country'] = isset($countries[$sid]) ? $countries[$sid] : null;
        }
    }
    return $rows;
}

/**
 * Сохранить снапшот тренеров обеих команд в матч (NULL если тренера нет).
 * Вызывать перед/при оформлении матча.
 *
 * Реализация в две стадии (SELECT → UPDATE) для совместимости со старыми
 * версиями MariaDB/PDO, где multi-table UPDATE мог давать тихий no-op.
 */
/**
 * Тренер клуба = пользователь, привязанный к клубу (users.club_id) — это источник
 * истины во всём приложении (см. club.php). clubs.manager_id заполняется только
 * через admin/assign_manager.php, а admin/users.php ставит лишь users.club_id, из-за
 * чего clubs.manager_id у большинства клубов NULL. Поэтому берём из users, а
 * clubs.manager_id оставляем как запасной источник для legacy-привязок.
 */
function pm5_club_manager_user_id($pdo, $club_id)
{
    $club_id = intval($club_id);
    if ($club_id <= 0) return null;
    $st = $pdo->prepare("SELECT id FROM users WHERE club_id = ? ORDER BY id LIMIT 1");
    $st->execute(array($club_id));
    $uid = $st->fetchColumn();
    if ($uid) return (int)$uid;
    $st2 = $pdo->prepare("SELECT manager_id FROM clubs WHERE id = ?");
    $st2->execute(array($club_id));
    $mid = $st2->fetchColumn();
    return ($mid !== false && (int)$mid > 0) ? (int)$mid : null;
}

function pm5_set_match_manager_snapshot($pdo, $match_id)
{
    $match_id = intval($match_id);
    // Тренер стороны: для клубов — users.club_id, для сборных — national_teams.manager_id
    $sel = $pdo->prepare("
        SELECT c.participant_type,
               m.home_club_id, m.away_club_id,
               nh.manager_id  AS home_nt_mgr, na.manager_id AS away_nt_mgr
        FROM matches m
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN national_teams nh ON nh.id = m.home_national_team_id
        LEFT JOIN national_teams na ON na.id = m.away_national_team_id
        WHERE m.id = ?
    ");
    $sel->execute(array($match_id));
    $r = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$r) return;

    if ($r['participant_type'] === 'national_team') {
        $home_mgr = ($r['home_nt_mgr'] !== null && intval($r['home_nt_mgr']) > 0) ? intval($r['home_nt_mgr']) : null;
        $away_mgr = ($r['away_nt_mgr'] !== null && intval($r['away_nt_mgr']) > 0) ? intval($r['away_nt_mgr']) : null;
    } else {
        $home_mgr = pm5_club_manager_user_id($pdo, $r['home_club_id']);
        $away_mgr = pm5_club_manager_user_id($pdo, $r['away_club_id']);
    }

    // Если сторону вёл ИО (исполняющий обязанности) — тренерский рейтинг идёт ему,
    // т.к. матч играл он, а не оригинальный тренер. Клубный рейтинг не меняется
    // (он привязан к home_club_id/away_club_id). См. includes/io_helpers.php.
    if (function_exists('pm5_io_acting_managers')) {
        $io_mgr = pm5_io_acting_managers($pdo, $match_id);
        if (!empty($io_mgr['home'])) $home_mgr = (int)$io_mgr['home'];
        if (!empty($io_mgr['away'])) $away_mgr = (int)$io_mgr['away'];
    }

    $upd = $pdo->prepare("UPDATE matches SET home_manager_id = ?, away_manager_id = ? WHERE id = ?");
    $upd->execute(array($home_mgr, $away_mgr, $match_id));
}
