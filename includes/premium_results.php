<?php
/**
 * Авто-сбор входных данных для расчёта премий из результатов сезона.
 * Читает competitions / competition_rounds / matches / competition_participants /
 * competition_standings (PDO) и превращает в массив входов для pm5_calc_premium().
 *
 * Что НЕ удаётся однозначно определить автоматически — модератор правит в админке:
 * стадии пред-заполняются, но остаются редактируемыми.
 *
 * Требует подключённого includes/premium_calc.php.
 */

/* Порядок стадий плей-офф для кумулятивного заполнения. */
function pm5_stage_rank($stage) {
    switch ($stage) {
        case 'group':   return 1;
        case 'round16': return 2;
        case 'quarter': return 3;
        case 'semi':    return 4;
        case 'final':   return 5;
    }
    return 0;
}

/**
 * Классифицировать тур в премиальную стадию: group|round16|quarter|semi|final|null.
 * Сначала по явному типу (ЕК), затем по названию (кубок/ЧМ).
 */
function pm5_premium_stage_of_round($type, $name) {
    $type = (string)$type;
    if ($type === 'ec_final') return 'final';
    if ($type === 'ec_sf')    return 'semi';
    if ($type === 'ec_qf')    return 'quarter';
    if ($type === 'ec_group' || $type === 'group_round') return 'group';

    $n = function_exists('mb_strtolower') ? mb_strtolower((string)$name, 'UTF-8') : strtolower((string)$name);
    // полуфинал содержит «финал» — проверяем раньше
    if (strpos($n, '1/2') !== false || strpos($n, 'полуфинал') !== false) return 'semi';
    if (strpos($n, '1/4') !== false || strpos($n, 'четверть') !== false) return 'quarter';
    if (strpos($n, '1/8') !== false) return 'round16';
    if ($type === 'final' || strpos($n, 'финал') !== false) return 'final';
    if (strpos($n, 'групп') !== false) return 'group';
    return null;
}

/** Победитель матча → club_id или null (учитывает технические и пенальти). */
function pm5_match_winner($m) {
    $st = $m['status'];
    if ($st === 'technical_home') return (int)$m['home_club_id'];
    if ($st === 'technical_away') return (int)$m['away_club_id'];
    if ($st !== 'played' || $m['home_score'] === null) return null;
    $hs = (int)$m['home_score']; $as = (int)$m['away_score'];
    if ($hs > $as) return (int)$m['home_club_id'];
    if ($as > $hs) return (int)$m['away_club_id'];
    // ничья → пенальти
    $hp = $m['home_pen']; $ap = $m['away_pen'];
    if ($hp !== null && $ap !== null) {
        if ((int)$hp > (int)$ap) return (int)$m['home_club_id'];
        if ((int)$ap > (int)$hp) return (int)$m['away_club_id'];
    }
    return null;
}

/**
 * Результаты одного соревнования по всем клубам.
 * @return array club_id => ['seed'=>int, 'stages'=>['group'=>b,'quarter'=>b,'semi'=>b,'final'=>b,'win'=>b]]
 */
function pm5_competition_results($pdo, $competition_id) {
    $competition_id = (int)$competition_id;

    // 1. Туры → стадия
    $rounds = $pdo->prepare("SELECT id, type, name FROM competition_rounds WHERE competition_id = ?");
    $rounds->execute(array($competition_id));
    $round_stage = array();   // round_id => stage
    $final_round_ids = array();
    foreach ($rounds->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $stage = pm5_premium_stage_of_round($r['type'], $r['name']);
        if ($stage === null) continue;
        $round_stage[(int)$r['id']] = $stage;
        if ($stage === 'final') $final_round_ids[(int)$r['id']] = true;
    }

    // 2. Участники → seed, инициализация
    $parts = $pdo->prepare("SELECT club_id, seed FROM competition_participants WHERE competition_id = ?");
    $parts->execute(array($competition_id));
    $out = array();
    foreach ($parts->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $cid = (int)$p['club_id'];
        $out[$cid] = array(
            'seed'  => $p['seed'] !== null ? (int)$p['seed'] : 0,
            'deep'  => 0,            // макс. достигнутый ранг стадии
            'group' => false,
            'win'   => false,
        );
    }

    // Посев из позиции в таблице, если seed не задан явно.
    // ЕК: единая таблица, позиция 1..N; ЧМ: место в группе.
    $sres = $pdo->prepare("SELECT club_id, position FROM competition_standings WHERE competition_id = ?");
    $sres->execute(array($competition_id));
    foreach ($sres->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $cid = (int)$s['club_id'];
        if (isset($out[$cid]) && $out[$cid]['seed'] <= 0 && (int)$s['position'] > 0) {
            $out[$cid]['seed'] = (int)$s['position'];
        }
    }

    // 3. Матчи → отметить участие в стадиях и победителя финала
    $ms = $pdo->prepare("SELECT round_id, home_club_id, away_club_id, home_score, away_score,
                                home_pen, away_pen, status
                         FROM matches WHERE competition_id = ?");
    $ms->execute(array($competition_id));
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $rid = (int)$m['round_id'];
        if (!isset($round_stage[$rid])) continue;
        $stage = $round_stage[$rid];
        $rank  = pm5_stage_rank($stage);
        foreach (array((int)$m['home_club_id'], (int)$m['away_club_id']) as $cid) {
            if (!isset($out[$cid])) continue; // на случай неполных данных
            if ($stage === 'group') $out[$cid]['group'] = true;
            if ($rank > $out[$cid]['deep']) $out[$cid]['deep'] = $rank;
        }
        if (isset($final_round_ids[$rid])) {
            $w = pm5_match_winner($m);
            if ($w !== null && isset($out[$w])) $out[$w]['win'] = true;
        }
    }

    // 4. Кумулятивные флаги стадий
    $res = array();
    foreach ($out as $cid => $d) {
        $res[$cid] = array(
            'seed' => $d['seed'],
            'stages' => array(
                'group'   => $d['group'],
                'quarter' => $d['deep'] >= 3,
                'semi'    => $d['deep'] >= 4,
                'final'   => $d['deep'] >= 5,
                'win'     => $d['win'],
            ),
        );
    }
    return $res;
}

/* ---------- ЧМ: результаты сборных и привязка к клубам ---------- */

/**
 * Результаты ЧМ по сборным (участники — national_team_id, не клубы).
 * Посев = место в группе (ранг по position внутри group_name).
 * @return array national_team_id => ['seed'=>int, 'stages'=>[...]]
 */
function pm5_wc_results_by_nt($pdo, $competition_id) {
    $competition_id = (int)$competition_id;

    $rounds = $pdo->prepare("SELECT id, type, name FROM competition_rounds WHERE competition_id = ?");
    $rounds->execute(array($competition_id));
    $round_stage = array(); $final_round_ids = array();
    foreach ($rounds->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $stage = pm5_premium_stage_of_round($r['type'], $r['name']);
        if ($stage === null) continue;
        $round_stage[(int)$r['id']] = $stage;
        if ($stage === 'final') $final_round_ids[(int)$r['id']] = true;
    }

    $parts = $pdo->prepare("SELECT national_team_id, seed FROM competition_participants
                            WHERE competition_id = ? AND participant_type='national_team' AND national_team_id IS NOT NULL");
    $parts->execute(array($competition_id));
    $out = array();
    foreach ($parts->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $nt = (int)$p['national_team_id'];
        $out[$nt] = array('seed'=>$p['seed']!==null?(int)$p['seed']:0, 'deep'=>0, 'group'=>false, 'win'=>false);
    }

    // посев = место в группе (ранг по position внутри group_name), если seed не задан
    $sres = $pdo->prepare("SELECT national_team_id, group_name, position FROM competition_standings
                           WHERE competition_id = ? AND national_team_id IS NOT NULL");
    $sres->execute(array($competition_id));
    $byGroup = array();
    foreach ($sres->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $byGroup[(string)$s['group_name']][] = array('nt'=>(int)$s['national_team_id'], 'pos'=>(int)$s['position']);
    }
    foreach ($byGroup as $rowsg) {
        usort($rowsg, function($a,$b){ return $a['pos'] - $b['pos']; });
        $rank = 0;
        foreach ($rowsg as $rg) {
            $rank++;
            if (isset($out[$rg['nt']]) && $out[$rg['nt']]['seed'] <= 0) $out[$rg['nt']]['seed'] = $rank;
        }
    }

    $ms = $pdo->prepare("SELECT round_id, home_national_team_id AS h, away_national_team_id AS a,
                                home_score, away_score, home_pen, away_pen, status
                         FROM matches WHERE competition_id = ?");
    $ms->execute(array($competition_id));
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $rid = (int)$m['round_id'];
        if (!isset($round_stage[$rid])) continue;
        $stage = $round_stage[$rid]; $rank = pm5_stage_rank($stage);
        foreach (array((int)$m['h'], (int)$m['a']) as $nt) {
            if (!isset($out[$nt])) continue;
            if ($stage === 'group') $out[$nt]['group'] = true;
            if ($rank > $out[$nt]['deep']) $out[$nt]['deep'] = $rank;
        }
        if (isset($final_round_ids[$rid])) {
            $w = pm5_match_winner(array('status'=>$m['status'],
                'home_club_id'=>$m['h'], 'away_club_id'=>$m['a'],
                'home_score'=>$m['home_score'], 'away_score'=>$m['away_score'],
                'home_pen'=>$m['home_pen'], 'away_pen'=>$m['away_pen']));
            if ($w !== null && isset($out[$w])) $out[$w]['win'] = true;
        }
    }

    $res = array();
    foreach ($out as $nt => $d) {
        $res[$nt] = array('seed'=>$d['seed'], 'stages'=>array(
            'group'=>$d['group'], 'quarter'=>$d['deep']>=3, 'semi'=>$d['deep']>=4,
            'final'=>$d['deep']>=5, 'win'=>$d['win']));
    }
    return $res;
}

/**
 * Очки ЧМ по клубам: сборная → её тренер (national_teams.manager_id) → клуб тренера.
 * @return array club_id => ['points'=>int, 'nt_id'=>int, 'nt_tenure'=>int]
 */
function pm5_season_wc_points_by_club($pdo, $wc_comp_ids) {
    $map = array();
    if (!$wc_comp_ids) return $map;
    $nt2club = array();
    $q = $pdo->query("SELECT nt.id AS nt_id, u.club_id FROM national_teams nt
                      JOIN users u ON u.id = nt.manager_id WHERE u.club_id IS NOT NULL");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $nt2club[(int)$r['nt_id']] = (int)$r['club_id'];

    foreach ($wc_comp_ids as $cid) {
        $res = pm5_wc_results_by_nt($pdo, $cid);
        foreach ($res as $nt => $r) {
            if (!isset($nt2club[$nt])) continue;
            $club = $nt2club[$nt];
            $pts = pm5_tournament_points('wc', $r['seed'], $r['stages']);
            if (!isset($map[$club])) $map[$club] = array('points'=>0, 'nt_id'=>$nt, 'nt_tenure'=>pm5_nt_tenure($pdo, $nt));
            $map[$club]['points'] += $pts;
        }
    }
    return $map;
}

/** Стаж тренера в сборной. По умолчанию 1. */
function pm5_nt_tenure($pdo, $nt_id) {
    $nt_id = (int)$nt_id;
    try {
        $st = $pdo->prepare("SELECT seasons_count FROM national_team_tenure WHERE national_team_id = ?");
        $st->execute(array($nt_id));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? max(1, (int)$row['seasons_count']) : 1;
    } catch (Exception $e) { return 1; }
}

/**
 * Соревнования сезона, разнесённые по премиальным «корзинам».
 * @return array ['league'=>[ids], 'ucl'=>[ids], 'uel'=>[ids], 'cup'=>[ids],
 *                'wc'=>[ids], 'scup_league'=>[ids], 'scup_cup'=>[ids]]
 */
function pm5_season_competition_buckets($pdo, $season_id) {
    $season_id = (int)$season_id;
    $st = $pdo->prepare("SELECT id, name, type, COALESCE(category,'') AS category, ec_tier
                         FROM competitions
                         WHERE season_id = ? AND status IN ('active','finished')");
    $st->execute(array($season_id));
    $b = array('league'=>array(), 'ucl'=>array(), 'uel'=>array(), 'cup'=>array(),
               'wc'=>array(), 'scup_league'=>array(), 'scup_cup'=>array());
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cat = $c['category']; $type = $c['type'];
        $nm  = function_exists('mb_strtolower') ? mb_strtolower($c['name'], 'UTF-8') : strtolower($c['name']);
        if ($cat === 'ЕК' && $c['ec_tier'] === 'ucl')      $b['ucl'][] = (int)$c['id'];
        elseif ($cat === 'ЕК' && $c['ec_tier'] === 'uel')  $b['uel'][] = (int)$c['id'];
        elseif ($cat === 'ЧМ')                              $b['wc'][]  = (int)$c['id'];
        elseif ($type === 'super_cup') {
            // Суперкубок УЕФА (европейский) vs суперкубки лиг (внутренние) — по названию
            if (strpos($nm, 'uefa') !== false || strpos($nm, 'уефа') !== false)
                $b['scup_cup'][] = (int)$c['id'];     // Суперкубок УЕФА (10 очков)
            else
                $b['scup_league'][] = (int)$c['id'];  // Суперкубок лиги (7 очков)
        }
        elseif ($type === 'cup')                            $b['cup'][] = (int)$c['id'];
        elseif ($type === 'league' || $cat === 'Чемпионат') $b['league'][] = (int)$c['id'];
    }
    return $b;
}

/** Место клуба в лиге (competition_standings.position) среди лиг сезона. */
function pm5_club_league_place($pdo, $league_comp_ids, $club_id) {
    if (!$league_comp_ids) return 0;
    $in = implode(',', array_map('intval', $league_comp_ids));
    $st = $pdo->prepare("SELECT position FROM competition_standings
                         WHERE competition_id IN ($in) AND club_id = ? LIMIT 1");
    $st->execute(array((int)$club_id));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? (int)$row['position'] : 0;
}

/** Размер лиги клуба (число участников его лиги). По умолчанию 12. */
function pm5_club_league_size($pdo, $league_comp_ids, $club_id) {
    if (!$league_comp_ids) return 12;
    $in = implode(',', array_map('intval', $league_comp_ids));
    $st = $pdo->prepare("SELECT competition_id FROM competition_participants
                         WHERE competition_id IN ($in) AND club_id = ? LIMIT 1");
    $st->execute(array((int)$club_id));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 12;
    $comp = (int)$row['competition_id'];
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM competition_participants WHERE competition_id = $comp")->fetchColumn();
    return $cnt >= 2 ? $cnt : 12;
}

/**
 * Собрать очки турниров для клуба за сезон (готовые pts_* для pm5_calc_premium).
 * $results_cache — массив corzina=>[comp_id=>pm5_competition_results()] (чтоб не дёргать БД повторно).
 */
function pm5_club_tournament_points($club_id, $buckets, $results_cache) {
    $club_id = (int)$club_id;
    $sum = array('pts_ucl'=>0, 'pts_uel'=>0, 'pts_cup'=>0,
                 'pts_scup_league'=>0, 'pts_scup_cup'=>0, 'pts_wc'=>0);
    $map = array(
        'ucl' => array('key'=>'pts_ucl', 't'=>'ucl'),
        'uel' => array('key'=>'pts_uel', 't'=>'uel'),
        'cup' => array('key'=>'pts_cup', 't'=>'cup'),
        'wc'  => array('key'=>'pts_wc',  't'=>'wc'),
    );
    foreach ($map as $bucket => $cfg) {
        foreach ($buckets[$bucket] as $cid) {
            if (!isset($results_cache[$cid][$club_id])) continue;
            $r = $results_cache[$cid][$club_id];
            $sum[$cfg['key']] += pm5_tournament_points($cfg['t'], $r['seed'], $r['stages']);
        }
    }
    // суперкубки: очки только за победу
    foreach ($buckets['scup_league'] as $cid) {
        if (!empty($results_cache[$cid][$club_id]['stages']['win'])) $sum['pts_scup_league'] += 7;
    }
    foreach ($buckets['scup_cup'] as $cid) {
        if (!empty($results_cache[$cid][$club_id]['stages']['win'])) $sum['pts_scup_cup'] += 10;
    }
    return $sum;
}

/**
 * Онлайн-проекция премии клуба за сезон (для показа тренеру).
 * ЗП берётся ТЕКУЩАЯ (средняя за сезон появляется после малого ТО).
 * @return array ['calc'=>..., 'place'=>, 'pts'=>, 'salary'=>, 'tenure'=>]
 */
function pm5_club_premium_projection($pdo, $db, $season_id, $club_id) {
    $season_id = (int)$season_id; $club_id = (int)$club_id;
    $buckets = pm5_season_competition_buckets($pdo, $season_id);
    $results_cache = array();
    foreach (array('ucl','uel','cup','wc','scup_league','scup_cup') as $bk) {
        foreach ($buckets[$bk] as $cid) {
            if (!isset($results_cache[$cid])) $results_cache[$cid] = pm5_competition_results($pdo, $cid);
        }
    }
    $place  = pm5_club_league_place($pdo, $buckets['league'], $club_id);
    $lsize  = pm5_club_league_size($pdo, $buckets['league'], $club_id);
    $pts    = pm5_club_tournament_points($club_id, $buckets, $results_cache);
    // ЧМ — через сборную тренера
    $wc_map = pm5_season_wc_points_by_club($pdo, $buckets['wc']);
    $wc_ten = isset($wc_map[$club_id]) ? $wc_map[$club_id]['nt_tenure'] : 1;
    $pts['pts_wc'] = isset($wc_map[$club_id]) ? $wc_map[$club_id]['points'] : 0;
    $salary = pm5_current_salary($db, $club_id);
    $tenure = pm5_club_tenure($db, $club_id);
    $bonus = 0; $pen = 0;
    $aq = $pdo->prepare("SELECT kind, SUM(amount) AS s FROM premium_adjustments WHERE season_id=? AND club_id=? GROUP BY kind");
    $aq->execute(array($season_id, $club_id));
    foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if ($a['kind'] === 'bonus') $bonus = (int)$a['s']; else $pen = (int)$a['s'];
    }
    $calc = pm5_calc_premium(array_merge($pts, array(
        'avg_salary' => $salary, 'tenure_seasons' => $tenure,
        'league_place' => $place, 'league_size' => $lsize,
        'wc_tenure' => $wc_ten,
        'manual_bonus' => $bonus, 'penalty' => $pen,
    )));
    return array('calc'=>$calc, 'place'=>$place, 'size'=>$lsize, 'pts'=>$pts,
                 'salary'=>$salary, 'tenure'=>$tenure, 'wc_tenure'=>$wc_ten);
}

/* ---------- Стаж тренера (AM) ---------- */

/**
 * Засчитать сезон в стаж тренеров (вызывается при СОЗДАНИИ нового сезона).
 * Тот же тренер в клубе → +1; сменился → сброс в 1; нет записи → создать с 1.
 * Защита от двойного учёта через last_counted_season_id.
 */
function pm5_advance_tenure($pdo, $new_season_id) {
    $new_season_id = (int)$new_season_id;
    $pdo->exec("CREATE TABLE IF NOT EXISTS club_manager_tenure (
        club_id INT NOT NULL, user_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
        last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (club_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

    $mgrs = $pdo->query("SELECT club_id, MIN(id) AS user_id FROM users
                         WHERE club_id IS NOT NULL GROUP BY club_id")->fetchAll(PDO::FETCH_ASSOC);
    $existing = array();
    foreach ($pdo->query("SELECT club_id, user_id, last_counted_season_id FROM club_manager_tenure")->fetchAll(PDO::FETCH_ASSOC) as $t)
        $existing[(int)$t['club_id']] = $t;

    foreach ($mgrs as $m) {
        $cid = (int)$m['club_id']; $uid = (int)$m['user_id'];
        if (isset($existing[$cid])) {
            $row = $existing[$cid];
            if ((int)$row['last_counted_season_id'] === $new_season_id) continue; // уже учтён
            if ((int)$row['user_id'] === $uid) {
                $st = $pdo->prepare("UPDATE club_manager_tenure
                    SET seasons_count = seasons_count + 1, last_counted_season_id = ?, updated_at = NOW()
                    WHERE club_id = ?");
                $st->execute(array($new_season_id, $cid));
            } else {
                $st = $pdo->prepare("UPDATE club_manager_tenure
                    SET user_id = ?, seasons_count = 1, last_counted_season_id = ?, updated_at = NOW()
                    WHERE club_id = ?");
                $st->execute(array($uid, $new_season_id, $cid));
            }
        } else {
            $st = $pdo->prepare("INSERT INTO club_manager_tenure
                (club_id, user_id, seasons_count, last_counted_season_id, updated_at)
                VALUES (?, ?, 1, ?, NOW())");
            $st->execute(array($cid, $uid, $new_season_id));
        }
    }
}

/** Засчитать сезон в стаж тренеров СБОРНЫХ (при создании нового сезона). */
function pm5_advance_nt_tenure($pdo, $new_season_id) {
    $new_season_id = (int)$new_season_id;
    $pdo->exec("CREATE TABLE IF NOT EXISTS national_team_tenure (
        national_team_id INT NOT NULL, manager_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
        last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (national_team_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

    $nts = $pdo->query("SELECT id, manager_id FROM national_teams WHERE manager_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $existing = array();
    foreach ($pdo->query("SELECT national_team_id, manager_id, last_counted_season_id FROM national_team_tenure")->fetchAll(PDO::FETCH_ASSOC) as $t)
        $existing[(int)$t['national_team_id']] = $t;

    foreach ($nts as $n) {
        $nt = (int)$n['id']; $mid = (int)$n['manager_id'];
        if (isset($existing[$nt])) {
            $row = $existing[$nt];
            if ((int)$row['last_counted_season_id'] === $new_season_id) continue;
            if ((int)$row['manager_id'] === $mid) {
                $st = $pdo->prepare("UPDATE national_team_tenure
                    SET seasons_count = seasons_count + 1, last_counted_season_id = ?, updated_at = NOW()
                    WHERE national_team_id = ?");
                $st->execute(array($new_season_id, $nt));
            } else {
                $st = $pdo->prepare("UPDATE national_team_tenure
                    SET manager_id = ?, seasons_count = 1, last_counted_season_id = ?, updated_at = NOW()
                    WHERE national_team_id = ?");
                $st->execute(array($mid, $new_season_id, $nt));
            }
        } else {
            $st = $pdo->prepare("INSERT INTO national_team_tenure
                (national_team_id, manager_id, seasons_count, last_counted_season_id, updated_at)
                VALUES (?, ?, 1, ?, NOW())");
            $st->execute(array($nt, $mid, $new_season_id));
        }
    }
}
