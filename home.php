<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/national_team_helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/time_helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

$user = $_SESSION['user'];
$user_id = intval($user['id']);
$club_id = intval($user['club_id']);
$is_admin_or_moderator = in_array($user['role'], array('admin', 'moderator'));
$is_admin = ($user['role'] === 'admin');

// AJAX: таблица выбранного турнира (для выпадающего списка в блоке таблиц)
if (isset($_GET['standings_ajax'])) {
    header('Content-Type: text/html; charset=utf-8');
    echo dt_render_standings($db, intval($_GET['standings_ajax']), $club_id);
    exit;
}

// =====================================
// Клуб (бюджет, имя, лига)
// =====================================
$club = null;
if ($club_id > 0) {
    $cq = mysql_query("SELECT name, budget, league_id FROM clubs WHERE id = $club_id", $db);
    if ($cq) { $club = mysql_fetch_assoc($cq); }
}
if (!$club) { $club = array('name' => '—', 'budget' => 0, 'league_id' => 0); }
$club_league_id = intval($club['league_id']);

// =====================================
// Показатели клуба: зарплаты, игроки, место в чемпионате
// =====================================
$salary_sum = 0.0;      // в млн
$players_count = 0;
$league_pos = null;
$league_total = null;
if ($club_id > 0) {
    $sq = mysql_query("SELECT COALESCE(SUM(salary),0) AS s, COUNT(*) AS c FROM players WHERE club_id = $club_id", $db);
    if ($sq && mysql_num_rows($sq) > 0) {
        $sr = mysql_fetch_assoc($sq);
        $salary_sum = (float)$sr['s'];
        $players_count = (int)$sr['c'];
    }

    $ps = mysql_query("
        SELECT cs.position, cs.competition_id
        FROM competition_standings cs
        JOIN competitions c ON c.id = cs.competition_id
        JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
        WHERE cs.club_id = $club_id AND c.status = 'active'
          AND (c.category = 'Чемпионат' OR c.type = 'league')
        ORDER BY cs.position ASC
        LIMIT 1
    ", $db);
    if ($ps && mysql_num_rows($ps) > 0) {
        $pr = mysql_fetch_assoc($ps);
        $league_pos = (int)$pr['position'];
        $ct = mysql_query("SELECT COUNT(*) AS c FROM competition_standings WHERE competition_id = " . intval($pr['competition_id']), $db);
        if ($ct && mysql_num_rows($ct) > 0) { $league_total = (int)mysql_result($ct, 0); }
    }
}

// =====================================
// Последние матчи клуба И сборной тренера
// =====================================
$recent_matches = array();
$nt_id = 0;
$ntq = mysql_query("SELECT id FROM national_teams WHERE manager_id = $user_id LIMIT 1", $db);
if ($ntq && mysql_num_rows($ntq) > 0) { $ntr = mysql_fetch_assoc($ntq); $nt_id = intval($ntr['id']); }

if ($club_id > 0 || $nt_id > 0) {
    $conds = array();
    if ($club_id > 0) { $conds[] = "m.home_club_id = $club_id"; $conds[] = "m.away_club_id = $club_id"; }
    if ($nt_id > 0)   { $conds[] = "m.home_national_team_id = $nt_id"; $conds[] = "m.away_national_team_id = $nt_id"; }
    $where = implode(' OR ', $conds);
    $rm = mysql_query("
        SELECT m.id, m.home_score, m.away_score, m.played_date,
               m.home_participant_type, m.away_participant_type,
               m.home_club_id, m.away_club_id,
               hc.name AS home_club, ac.name AS away_club,
               hnt.name AS home_nt, hnt.logo AS home_nt_logo, hnt.country AS home_nt_country,
               ant.name AS away_nt, ant.logo AS away_nt_logo, ant.country AS away_nt_country,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo
        FROM matches m
        LEFT JOIN clubs hc ON hc.id = m.home_club_id
        LEFT JOIN clubs ac ON ac.id = m.away_club_id
        LEFT JOIN national_teams hnt ON hnt.id = m.home_national_team_id
        LEFT JOIN national_teams ant ON ant.id = m.away_national_team_id
        LEFT JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        WHERE ($where)
          AND m.status IN ('played','technical_home','technical_away','technical_both')
        ORDER BY m.played_date DESC, m.id DESC
        LIMIT 5
    ", $db);
    if ($rm) { while ($r = mysql_fetch_assoc($rm)) { $recent_matches[] = $r; } }
}

// =====================================
// Лучшие игроки клуба (голы / игры по событиям матчей)
// =====================================
$top_players = array();
if ($club_id > 0) {
    $tp = mysql_query("
        SELECT p.id, p.name, p.position, p.id_sofifa,
               SUM(CASE WHEN e.event_type = 'goal' THEN 1 ELSE 0 END) AS goals,
               SUM(CASE WHEN e.event_type = 'mvp' THEN 1 ELSE 0 END) AS mvp
        FROM players p
        LEFT JOIN match_events e ON e.player_id = p.id
        WHERE p.club_id = $club_id
        GROUP BY p.id, p.name, p.position, p.id_sofifa
        ORDER BY goals DESC, mvp DESC, p.name ASC
        LIMIT 5
    ", $db);
    if ($tp) { while ($r = mysql_fetch_assoc($tp)) { $top_players[] = $r; } }
}

// =====================================
// Турнирные таблицы: список турниров + активный по умолчанию
// =====================================
$standings_comps = array();
$sc = mysql_query("
    SELECT c.id, c.name, c.category, c.type, c.logo AS comp_logo, t.logo AS template_logo
    FROM competitions c
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    LEFT JOIN competition_templates t ON t.id = c.template_id
    WHERE c.status = 'active'
      AND EXISTS (SELECT 1 FROM competition_standings cs WHERE cs.competition_id = c.id)
    ORDER BY FIELD(c.category,'Чемпионат','ЕК','ЧМ','Суперкубок'), c.name
", $db);
if ($sc) { while ($r = mysql_fetch_assoc($sc)) { $standings_comps[] = $r; } }

// По умолчанию — чемпионат клуба тренера; иначе первый турнир из списка.
$active_comp_id = 0;
if ($club_id > 0) {
    $dq = mysql_query("
        SELECT cs.competition_id
        FROM competition_standings cs
        JOIN competitions c ON c.id = cs.competition_id
        JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
        WHERE cs.club_id = $club_id AND c.status = 'active'
          AND (c.type = 'league' OR c.category = 'Чемпионат')
        ORDER BY cs.competition_id ASC LIMIT 1
    ", $db);
    if ($dq && mysql_num_rows($dq) > 0) { $active_comp_id = (int)mysql_result($dq, 0); }
}
if ($active_comp_id === 0 && !empty($standings_comps)) { $active_comp_id = (int)$standings_comps[0]['id']; }

// =====================================
// Лиги (чипы) — реальные логотипы, активная = лига клуба
// =====================================
$leagues = array(
    array('id' => 1, 'name' => 'АПЛ',      'img' => 'https://pm5online.ru/files/epl.png'),
    array('id' => 2, 'name' => 'Ла Лига',  'img' => 'https://pm5online.ru/files/laliga.png'),
    array('id' => 3, 'name' => 'РПЛ',      'img' => 'https://pm5online.ru/files/rpl.png'),
    array('id' => 4, 'name' => 'Серия A',  'img' => 'https://pm5online.ru/files/seriea.png'),
    array('id' => 5, 'name' => 'Евролига', 'img' => 'https://pm5online.ru/files/euro.png'),
);

// =====================================
// Календарь сезона (понедельные блоки из season_weeks)
// =====================================
$season_calendar = array();
$season_calendar_name = '';
$sc_season_res = mysql_query("SELECT id, name FROM seasons WHERE status = 'active' ORDER BY id DESC LIMIT 1", $db);
if ($sc_season_res && mysql_num_rows($sc_season_res) > 0) {
    $sc_season = mysql_fetch_assoc($sc_season_res);
    $sc_season_id = intval($sc_season['id']);
    $season_calendar_name = $sc_season['name'];
    $sc_weeks_res = mysql_query("
        SELECT week_number, date_from, date_to, description
        FROM season_weeks
        WHERE season_id = $sc_season_id
        ORDER BY week_number ASC
    ", $db);
    $sc_today = date('Y-m-d');
    if ($sc_weeks_res) {
        while ($w = mysql_fetch_assoc($sc_weeks_res)) {
            $w['is_current'] = ($sc_today >= $w['date_from'] && $sc_today <= $w['date_to']);
            $w['is_past']    = ($sc_today > $w['date_to']);
            $season_calendar[] = $w;
        }
    }
}

// =====================================
// Календарь ТО: активное (или живущее в 10-мин режиме), иначе ближайшее будущее
// =====================================
$tw_cal = null;
$tw_now = time();
$tw_active = pm5_get_current_window();
if ($tw_active && $tw_now >= $tw_active['start_ts']) {
    if ($tw_now < pm5_buyout_draft_deadline_ts($tw_active)) {
        $phase_now = 'Драфты и выкупы';
    } elseif ($tw_now < pm5_loan_exchange_deadline_ts($tw_active)) {
        $phase_now = 'Аренды и обмены';
    } else {
        $phase_now = '10-минутный режим аукционов';
    }
    $tw_cal = array(
        'state'     => 'active',
        'name'      => $tw_active['name'],
        'start_ts'  => $tw_active['start_ts'],
        'end_ts'    => $tw_active['end_ts'],
        'phase_now' => $phase_now,
    );
} else {
    $tw_next = pm5_get_next_window();
    if ($tw_next) {
        $secs  = $tw_next['start_ts'] - $tw_now;
        if ($secs < 0) $secs = 0;
        $days  = (int)floor($secs / 86400);
        $hours = (int)floor(($secs % 86400) / 3600);
        $tw_cal = array(
            'state'     => 'upcoming',
            'name'      => $tw_next['name'],
            'start_ts'  => $tw_next['start_ts'],
            'end_ts'    => strtotime($tw_next['end_time']),
            'countdown' => ($days > 0 ? $days . ' д. ' : '') . $hours . ' ч.',
        );
    }
}

// ── Помощники представления ───────────────────────────────────────────────
function dt_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// Диапазон недели «3–9 авг» / «28 июл – 3 авг».
function dt_week_range($from, $to) {
    static $months = array(1=>'янв',2=>'фев',3=>'мар',4=>'апр',5=>'мая',6=>'июн',
                           7=>'июл',8=>'авг',9=>'сен',10=>'окт',11=>'ноя',12=>'дек');
    $f = strtotime($from); $t = strtotime($to);
    if (!$f || !$t) return '';
    $df = (int)date('j', $f); $mf = (int)date('n', $f);
    $dt = (int)date('j', $t); $mt = (int)date('n', $t);
    if ($mf === $mt) return $df . '–' . $dt . ' ' . $months[$mt];
    return $df . ' ' . $months[$mf] . ' – ' . $dt . ' ' . $months[$mt];
}

function dt_club_logo($cid) {
    $path = 'uploads/logos/' . intval($cid) . '.png';
    return file_exists($path) ? $path : '';
}

function dt_player_photo($p) {
    if (!empty($p['id_sofifa']) && strlen((string)$p['id_sofifa']) >= 4) {
        $sf = str_pad((string)$p['id_sofifa'], 6, '0', STR_PAD_LEFT);
        return "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf, 0, 3) . "/" . substr($sf, 3) . "/26_120.png");
    }
    if (file_exists('img/players/' . intval($p['id']) . '.png')) {
        return 'img/players/' . intval($p['id']) . '.png';
    }
    return 'img/players/default.png';
}

// Рендер турнирной таблицы выбранного соревнования (с группами и подсветкой клуба тренера).
function dt_render_standings($db, $cid, $highlight_club_id) {
    $cid = intval($cid);
    if ($cid <= 0) return '<div class="empty">Турнир не выбран.</div>';
    // Суперкубок — это плей-офф: показываем сетку матчей, а не таблицу.
    $tq = mysql_query("SELECT type FROM competitions WHERE id = $cid LIMIT 1", $db);
    $ctype = ($tq && mysql_num_rows($tq) > 0) ? mysql_result($tq, 0) : '';
    if ($ctype === 'super_cup') return dt_render_bracket($db, $cid, $highlight_club_id);
    $q = mysql_query("
        SELECT cs.participant_type, cs.club_id, cs.national_team_id, cs.group_name,
               cs.played, cs.won, cs.drawn, cs.lost, cs.goal_difference, cs.points, cs.position,
               cl.name AS club_name,
               nt.name AS nt_name, nt.logo AS nt_logo, nt.country AS nt_country
        FROM competition_standings cs
        LEFT JOIN clubs cl ON cl.id = cs.club_id
        LEFT JOIN national_teams nt ON nt.id = cs.national_team_id
        WHERE cs.competition_id = $cid
        ORDER BY (cs.group_name IS NULL), cs.group_name ASC, cs.position ASC
    ", $db);
    if (!$q || mysql_num_rows($q) === 0) return '<div class="empty">Таблица пока пуста.</div>';

    $groups = array();
    while ($r = mysql_fetch_assoc($q)) {
        $g = ($r['group_name'] !== null && $r['group_name'] !== '') ? $r['group_name'] : '';
        $groups[$g][] = $r;
    }
    $multi = (count($groups) > 1) || !isset($groups['']);

    ob_start();
    foreach ($groups as $gname => $grows) {
        if ($multi && $gname !== '') { echo '<div class="grp">Группа ' . dt_h($gname) . '</div>'; }
        echo '<table class="stbl"><thead><tr>'
           . '<th>#</th><th class="l">Команда</th><th>И</th><th>В</th><th>Н</th><th>П</th><th>РМ</th><th>О</th>'
           . '</tr></thead><tbody>';
        $rank = 0;
        foreach ($grows as $r) {
            $rank++;
            $is_nt = ($r['participant_type'] === 'national_team');
            if ($is_nt) {
                $name  = $r['nt_name'];
                $crest = pm5_nt_logo_html(array('name' => $r['nt_name'], 'logo' => $r['nt_logo'], 'country' => $r['nt_country']), 20);
                $cell  = dt_h((string)$name);
            } else {
                $name  = $r['club_name'];
                $logo  = dt_club_logo($r['club_id']);
                $crest = $logo !== '' ? '<img class="screst" src="' . dt_h($logo) . '" alt="">' : '<span class="screst fb">FC</span>';
                $cell  = '<a href="club.php?club_id=' . intval($r['club_id']) . '">' . dt_h((string)$name) . '</a>';
            }
            if ($name === null) continue;
            $me = (!$is_nt && intval($r['club_id']) === intval($highlight_club_id) && $highlight_club_id > 0) ? ' class="me"' : '';
            $gd = (int)$r['goal_difference'];
            $gd_str = ($gd > 0 ? '+' : '') . $gd;
            echo '<tr' . $me . '>'
               . '<td class="spos">' . $rank . '</td>'
               . '<td class="l"><span class="sname">' . $crest . $cell . '</span></td>'
               . '<td>' . intval($r['played']) . '</td>'
               . '<td>' . intval($r['won']) . '</td>'
               . '<td>' . intval($r['drawn']) . '</td>'
               . '<td>' . intval($r['lost']) . '</td>'
               . '<td>' . dt_h($gd_str) . '</td>'
               . '<td class="spts">' . intval($r['points']) . '</td>'
               . '</tr>';
        }
        echo '</tbody></table>';
    }
    return ob_get_clean();
}

// Сторона матча (клуб/сборная) → имя, герб, id клуба.
function dt_match_side($r, $side) {
    if ($r[$side . '_participant_type'] === 'national_team') {
        $name  = $r[$side . '_nt'];
        $crest = pm5_nt_logo_html(array('name' => $r[$side . '_nt'], 'logo' => $r[$side . '_nt_logo'], 'country' => $r[$side . '_nt_country']), 22);
        return array('name' => $name, 'crest' => $crest, 'cid' => 0);
    }
    $name = $r[$side . '_club'];
    $logo = dt_club_logo($r[$side . '_club_id']);
    $crest = $logo !== '' ? '<img class="bcrest" src="' . dt_h($logo) . '" alt="">' : '<span class="bcrest fb">FC</span>';
    return array('name' => $name, 'crest' => $crest, 'cid' => intval($r[$side . '_club_id']));
}

// Сетка плей-офф суперкубка (полуфиналы → финал; одиночный финал = карточка результата).
function dt_render_bracket($db, $cid, $highlight_club_id) {
    $q = mysql_query("
        SELECT m.id, m.home_score, m.away_score, m.status, m.home_pen, m.away_pen,
               m.home_participant_type, m.away_participant_type,
               m.home_club_id, m.away_club_id,
               hc.name AS home_club, ac.name AS away_club,
               hnt.name AS home_nt, hnt.logo AS home_nt_logo, hnt.country AS home_nt_country,
               ant.name AS away_nt, ant.logo AS away_nt_logo, ant.country AS away_nt_country,
               cr.round_number, cr.name AS round_name
        FROM matches m
        LEFT JOIN clubs hc ON hc.id = m.home_club_id
        LEFT JOIN clubs ac ON ac.id = m.away_club_id
        LEFT JOIN national_teams hnt ON hnt.id = m.home_national_team_id
        LEFT JOIN national_teams ant ON ant.id = m.away_national_team_id
        LEFT JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE m.competition_id = " . intval($cid) . "
        ORDER BY cr.round_number ASC, m.id ASC
    ", $db);
    if (!$q || mysql_num_rows($q) === 0) return '<div class="empty">Матчи ещё не определены.</div>';

    $rounds = array();
    while ($r = mysql_fetch_assoc($q)) {
        $rn = ($r['round_name'] !== null && $r['round_name'] !== '') ? $r['round_name'] : ('Раунд ' . intval($r['round_number']));
        $rounds[$rn][] = $r;
    }

    $played_st = array('played', 'technical_home', 'technical_away', 'technical_both');
    ob_start();
    echo '<div class="bracket">';
    foreach ($rounds as $rname => $ms) {
        echo '<div class="brk-round"><div class="brk-round-h">' . dt_h($rname) . '</div>';
        foreach ($ms as $r) {
            $played = in_array($r['status'], $played_st);
            $hs = intval($r['home_score']); $as = intval($r['away_score']);
            $hp = $r['home_pen']; $ap = $r['away_pen'];
            $win = array('home' => false, 'away' => false);
            if ($played) {
                if ($hs > $as) $win['home'] = true;
                elseif ($as > $hs) $win['away'] = true;
                elseif ($hp !== null && $ap !== null) {
                    if (intval($hp) > intval($ap)) $win['home'] = true;
                    elseif (intval($ap) > intval($hp)) $win['away'] = true;
                }
            }
            echo '<a class="brk-match" href="match.php?id=' . intval($r['id']) . '">';
            foreach (array('home', 'away') as $side) {
                $s = dt_match_side($r, $side);
                $sc = $played ? intval($r[$side . '_score']) : '–';
                $cls = $win[$side] ? ' win' : '';
                $me  = ($s['cid'] > 0 && $highlight_club_id > 0 && $s['cid'] === intval($highlight_club_id)) ? ' me' : '';
                echo '<div class="brk-side' . $cls . $me . '">' . $s['crest']
                   . '<span class="bname">' . dt_h((string)$s['name']) . '</span>'
                   . '<span class="bscore">' . $sc . '</span></div>';
            }
            if ($hp !== null && $ap !== null) {
                echo '<div class="brk-pen">пенальти ' . intval($hp) . ':' . intval($ap) . '</div>';
            }
            echo '</a>';
        }
        echo '</div>';
    }
    echo '</div>';
    return ob_get_clean();
}

function dt_time_ago($dt) {
    $ts = strtotime($dt);
    if (!$ts) return '';
    $diff = time() - $ts;
    if ($diff < 0) $diff = 0;
    if ($diff < 60) return 'только что';
    if ($diff < 3600) return floor($diff / 60) . ' мин. назад';
    if ($diff < 86400) return floor($diff / 3600) . ' ч. назад';
    return floor($diff / 86400) . ' д. назад';
}

// Уведомление об ИО: ник тренера и клуб делаем кликабельными (только их, не всю строку).
// Работает и для старых уведомлений: чистим текст («Тренер», «(ЕК)»), id берём из
// ссылки (request_io.php?coach=..&club=..), а если их нет — ищем по имени в БД.
function dt_render_io_notif($db, $message, $link) {
    // Чистка текста: убрать «Тренер », упростить контекст «(ЕК)».
    $text = preg_replace('/^Тренер\s+/u', '', (string)$message);
    $text = str_replace(' (ЕК)', '', $text);

    $coach_id = 0; $club_id = 0;
    $qs = parse_url((string)$link, PHP_URL_QUERY);
    $has_ids = ($qs !== null && $qs !== '' && strpos($qs, 'coach=') !== false);
    if ($qs) {
        parse_str($qs, $q);
        $coach_id = isset($q['coach']) ? intval($q['coach']) : 0;
        $club_id  = isset($q['club'])  ? intval($q['club'])  : 0;
    }

    $club_name = preg_match('/«(.+?)»/u', $text, $m)  ? $m[1]  : '';
    $nick      = preg_match('/^(.+?)\s+стал\b/u', $text, $mm) ? $mm[1] : '';

    // Если id не пришли в ссылке (старые уведомления) — ищем по имени.
    if ($club_id <= 0 && $club_name !== '') {
        $r = mysql_query("SELECT id FROM clubs WHERE name = '" . mysql_real_escape_string($club_name, $db) . "' LIMIT 1", $db);
        if ($r && mysql_num_rows($r) > 0) { $club_id = (int)mysql_result($r, 0); }
    }
    if ($coach_id <= 0 && $nick !== '') {
        $r = mysql_query("SELECT id FROM users WHERE username = '" . mysql_real_escape_string($nick, $db) . "' LIMIT 1", $db);
        if ($r && mysql_num_rows($r) > 0) { $coach_id = (int)mysql_result($r, 0); }
    }

    // Старые уведомления без срока: подтягиваем его из последнего назначения ИО.
    if (!$has_ids && $coach_id > 0 && function_exists('pm5_io_duration_label')) {
        $cond = ($club_id > 0) ? (' AND target_club_id = ' . $club_id) : '';
        $r = mysql_query("SELECT duration_type FROM io_assignments WHERE substitute_user_id = " . $coach_id . $cond . " ORDER BY id DESC LIMIT 1", $db);
        if ($r && mysql_num_rows($r) > 0) {
            $term = function_exists('mb_strtolower')
                ? mb_strtolower(pm5_io_duration_label(mysql_result($r, 0)), 'UTF-8')
                : strtolower(pm5_io_duration_label(mysql_result($r, 0)));
            if ($term !== '') {
                $text = preg_replace('/\.\s*$/u', '', $text) . ' на ' . $term . '.';
            }
        }
    }

    $out = dt_h($text);
    if ($club_id > 0 && $club_name !== '') {
        $needle = '«' . dt_h($club_name) . '»';
        $out = str_replace($needle, '<a href="club.php?club_id=' . $club_id . '">' . $needle . '</a>', $out);
    }
    if ($coach_id > 0 && $nick !== '') {
        $en = dt_h($nick);
        $out = preg_replace('/^' . preg_quote($en, '/') . '/u', '<a href="profile.php?user_id=' . $coach_id . '">' . $en . '</a>', $out, 1);
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Центр управления клубом</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg0:#05070b; --bg1:#0a0e15;
  --panel:rgba(15,20,30,.78); --panel2:rgba(12,16,24,.9);
  --stroke:rgba(255,255,255,.07);
  --accent:#b5ff3b; --accent2:#78c81f;
  --text:#f3f6ff; --muted:#8b93a7;
  --danger:#ff5c5c;
  --radius:18px;
  --font-display:'Outfit',system-ui,sans-serif; --font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{min-height:100%;}
body{
  font-family:var(--font-display); color:var(--text);
  background:
    linear-gradient(180deg, rgba(4,6,10,.30) 0%, rgba(4,6,10,.52) 100%) center / cover no-repeat fixed, /* затемнение для читаемости */
    url('img/stadium_bg.jpg') center top / cover no-repeat fixed,                                        /* фото стадиона */
    #04060a;                                                                                              /* база */
  -webkit-font-smoothing:antialiased;
}
/* Стадионная фактура: зерно + виньетка по краям */
.bg-fx{position:fixed;inset:0;z-index:0;pointer-events:none;
  background:radial-gradient(130% 90% at 50% 0%, transparent 52%, rgba(0,0,0,.5) 100%);}
.bg-fx::before{content:'';position:absolute;inset:0;opacity:.045;
  background-image:url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size:150px;}
a{color:inherit;text-decoration:none;}
.wrap{max-width:1380px;margin:0 auto;padding:0 28px;position:relative;z-index:1;}

/* ── Top bar ── */
.nav{
  display:flex;align-items:center;justify-content:space-between;
  height:78px;border-bottom:1px solid var(--stroke);
  position:sticky;top:0;z-index:50;
  background:rgba(5,7,11,.72);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);
}
.brand{display:flex;align-items:center;gap:12px;}
.nav-inner{display:flex;align-items:center;justify-content:space-between;height:100%;width:100%;padding:0 24px;position:relative;}
.brand-mark{
  width:46px;height:46px;border-radius:12px;display:grid;place-items:center;
  background:linear-gradient(135deg,var(--accent),var(--accent2));color:#05070b;
  font-size:15px;font-weight:800;letter-spacing:-.03em;
  box-shadow:0 0 24px rgba(181,255,59,.25);
}
.nav-links{display:flex;gap:30px;align-items:center;position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);}
.nav-links a{
  font-size:13px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);
  padding:6px 0;position:relative;transition:color .2s;
}
.nav-links a:hover{color:var(--text);}
.nav-links a.active{color:var(--text);}
.nav-links a.active::after{
  content:'';position:absolute;left:0;right:0;bottom:-6px;height:2px;border-radius:2px;
  background:var(--accent);box-shadow:0 0 10px var(--accent);
}
.nav-right{display:flex;align-items:center;gap:12px;}
.icon-btn{
  width:44px;height:44px;border-radius:12px;display:grid;place-items:center;
  border:1px solid var(--stroke);background:rgba(255,255,255,.03);color:var(--muted);
  font-size:16px;cursor:pointer;transition:all .2s;
}
.icon-btn:hover{color:var(--accent);border-color:rgba(181,255,59,.35);background:rgba(181,255,59,.06);}
.role-pill{
  display:inline-flex;align-items:center;gap:10px;
  padding:9px 14px;border-radius:12px;font-size:13px;font-weight:600;
  border:1px solid var(--stroke);background:rgba(255,255,255,.03);color:var(--text);
}
.role-pill .ava{width:24px;height:24px;border-radius:50%;display:grid;place-items:center;background:rgba(181,255,59,.12);color:var(--accent);font-size:12px;}
.role-pill .chev{color:var(--muted);font-size:11px;}

/* ── Поповеры хедера (поиск, уведомления) ── */
.nav-pop{position:relative;}
.icon-btn{position:relative;}
.notif-dot{position:absolute;top:7px;right:7px;width:8px;height:8px;border-radius:50%;background:var(--accent);box-shadow:0 0 8px var(--accent);display:none;}
.pop-panel{position:absolute;top:calc(100% + 12px);right:0;z-index:120;width:340px;max-width:88vw;
  background:linear-gradient(180deg,#0c111b,#070a11);border:1px solid var(--stroke);border-radius:14px;
  box-shadow:0 24px 70px rgba(0,0,0,.6);padding:14px;opacity:0;transform:translateY(-8px);pointer-events:none;
  transition:opacity .2s,transform .2s;}
.pop-panel.open{opacity:1;transform:translateY(0);pointer-events:auto;}
.pop-head{font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:var(--muted);margin-bottom:10px;padding:0 4px;}
.qs-input{width:100%;padding:11px 13px;border-radius:10px;border:1px solid var(--stroke);background:rgba(255,255,255,.04);color:var(--text);font-size:14px;outline:none;font-family:inherit;}
.qs-input:focus{border-color:rgba(181,255,59,.4);}
.qs-results{display:flex;flex-direction:column;margin:8px 0;max-height:300px;overflow-y:auto;}
.qs-item{display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:9px;color:var(--text);text-decoration:none;}
.qs-item:hover{background:rgba(255,255,255,.05);}
.qs-item .nm{font-weight:700;font-size:13px;}
.qs-item .meta{font-size:11px;color:var(--muted);}
.qs-empty{color:var(--muted);font-size:12px;padding:10px;text-align:center;}
.qs-adv{display:flex;align-items:center;justify-content:center;gap:8px;padding:10px;border-radius:10px;border:1px solid rgba(181,255,59,.3);background:rgba(181,255,59,.08);color:var(--accent);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;text-decoration:none;}
.qs-adv:hover{background:rgba(181,255,59,.15);}
.notif-list{display:flex;flex-direction:column;max-height:380px;overflow-y:auto;margin:0 -4px;}
.notif-item{display:flex;gap:11px;padding:11px 10px;border-radius:10px;color:var(--text);text-decoration:none;}
.notif-item:hover{background:rgba(255,255,255,.04);}
.notif-item.unseen{background:rgba(181,255,59,.06);}
.notif-item .ni-ic{width:32px;height:32px;border-radius:9px;flex:0 0 auto;display:grid;place-items:center;background:rgba(181,255,59,.1);color:var(--accent);font-size:13px;}
.notif-item .ni-msg{font-size:13px;line-height:1.45;}
.notif-item .ni-time{font-size:11px;color:var(--muted);margin-top:3px;display:block;}
.pop-empty{color:var(--muted);font-size:12px;padding:18px;text-align:center;}

/* ── Бургер-меню (мобильное) ── */
.burger{display:grid;width:44px;height:44px;border-radius:12px;place-items:center;border:1px solid var(--stroke);background:rgba(255,255,255,.03);color:var(--accent);font-size:17px;cursor:pointer;position:relative;transition:all .2s;}
.burger:hover{border-color:rgba(181,255,59,.35);background:rgba(181,255,59,.06);}
.burger i{position:absolute;transition:opacity .2s,transform .25s cubic-bezier(.34,1.56,.64,1);}
.burger .x{opacity:0;transform:rotate(-45deg) scale(.6);}
.burger.open .b{opacity:0;transform:rotate(45deg) scale(.6);}
.burger.open .x{opacity:1;transform:rotate(0) scale(1);}
.drawer-ov{position:fixed;inset:0;z-index:90;background:rgba(3,6,12,.6);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);opacity:0;pointer-events:none;transition:opacity .3s;}
.drawer-ov.open{opacity:1;pointer-events:auto;}
.drawer{position:fixed;top:0;right:0;bottom:0;width:300px;max-width:84vw;z-index:95;
  background:linear-gradient(180deg,#0c111b,#070a11);border-left:1px solid var(--stroke);
  box-shadow:-24px 0 70px rgba(0,0,0,.6);transform:translateX(105%);transition:transform .34s cubic-bezier(.4,0,.2,1);
  display:flex;flex-direction:column;padding:22px 16px;}
.drawer.open{transform:translateX(0);}
.drawer-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:22px;padding:0 6px;}
.drawer-head .dbrand{display:flex;align-items:center;gap:10px;}
.drawer-head .bm{width:38px;height:38px;border-radius:10px;display:grid;place-items:center;background:linear-gradient(135deg,var(--accent),var(--accent2));color:#05070b;font-size:13px;font-weight:900;letter-spacing:-.03em;}
.drawer-close{width:38px;height:38px;border-radius:10px;border:1px solid var(--stroke);background:none;color:var(--muted);font-size:16px;cursor:pointer;display:grid;place-items:center;transition:all .2s;}
.drawer-close:hover{color:var(--accent);border-color:rgba(181,255,59,.35);}
.drawer-list{display:flex;flex-direction:column;gap:2px;flex:1;overflow-y:auto;margin:0 -4px;padding:0 4px;}
.drawer-list::-webkit-scrollbar{width:6px;}
.drawer-list::-webkit-scrollbar-thumb{background:rgba(255,255,255,.1);border-radius:6px;}
.drawer-div{height:1px;background:var(--stroke);margin:8px 8px;}
.drawer-list a{display:flex;align-items:center;gap:13px;padding:11px 14px;border-radius:11px;font-size:13.5px;font-weight:600;color:var(--muted);position:relative;opacity:0;transform:translateX(16px);}
.drawer.open .drawer-list a{opacity:1;transform:translateX(0);transition:opacity .3s,transform .3s,background .2s,color .2s;}
.drawer-list a i{width:22px;text-align:center;font-size:15px;color:var(--muted);transition:color .2s;}
.drawer-list a:hover{background:rgba(255,255,255,.04);color:var(--text);}
.drawer-list a:hover i{color:var(--accent);}
.drawer-list a.active{background:rgba(181,255,59,.1);color:var(--text);}
.drawer-list a.active i{color:var(--accent);}
.drawer-list a.active::before{content:'';position:absolute;left:0;top:9px;bottom:9px;width:3px;border-radius:3px;background:var(--accent);box-shadow:0 0 10px var(--accent);}
.drawer-foot{margin-top:14px;padding-top:14px;border-top:1px solid var(--stroke);display:flex;flex-direction:column;gap:8px;}
.drawer-foot .dprofile{display:flex;align-items:center;gap:12px;padding:10px 12px;border-radius:12px;background:rgba(255,255,255,.03);border:1px solid var(--stroke);font-size:14px;font-weight:600;}
.drawer-foot .dprofile .ava{width:32px;height:32px;border-radius:50%;display:grid;place-items:center;background:rgba(181,255,59,.12);color:var(--accent);flex:0 0 auto;}
.dlogout{display:flex;align-items:center;gap:11px;padding:11px 14px;border-radius:11px;font-size:13.5px;font-weight:600;color:var(--danger);transition:background .2s;}
.dlogout i{width:22px;text-align:center;}
.dlogout:hover{background:rgba(255,92,92,.1);}
@media(max-width:1100px){ .burger{display:grid;} }

/* ── Hero ── */
.hero{display:grid;grid-template-columns:1.2fr .9fr;gap:30px;align-items:start;padding:52px 0 30px;}
.hero h1{font-size:60px;font-weight:800;line-height:.98;letter-spacing:-.02em;text-transform:uppercase;}
.hero h1 .lime{color:var(--accent);}
.hero .lead{margin-top:18px;font-size:17px;color:var(--muted);font-weight:400;}
.leagues{display:flex;gap:28px;flex-wrap:nowrap;margin-top:34px;align-items:center;}
.lchip{
  display:grid;place-items:center;
  transition:transform .2s;
}
.lchip img{height:60px;width:60px;object-fit:contain;display:block;}
.lchip:hover{transform:translateY(-3px);}

/* budget card */
.budget{
  position:relative;border-radius:24px;padding:32px 34px;
  border:1px solid rgba(181,255,59,.35);
  background:linear-gradient(160deg,rgba(20,28,18,.92),rgba(10,14,20,.92));
  box-shadow:0 24px 70px rgba(0,0,0,.5), 0 0 40px rgba(181,255,59,.06) inset;
  overflow:hidden;min-height:240px;
  display:flex;align-items:center;justify-content:space-between;gap:24px;
}
.budget-img,.budget-ov{position:absolute;inset:0;z-index:0;pointer-events:none;}
.budget-img{
  background:url('uploads/cards/08_byudzhet_kluba.png') center / cover no-repeat;
  opacity:.5;transform:scale(1.02);transition:transform .5s ease;
}
.budget:hover .budget-img{transform:scale(1.06);}
.budget-ov{background:linear-gradient(160deg, rgba(14,20,14,.78) 0%, rgba(10,14,20,.62) 55%, rgba(10,14,20,.82) 100%);}
.budget::after{
  content:'';position:absolute;right:-40px;top:-40px;width:260px;height:260px;z-index:0;
  background:radial-gradient(circle,rgba(181,255,59,.14),transparent 70%);pointer-events:none;
}
.budget-main{position:relative;z-index:1;}
.budget .amount{font-size:46px;font-weight:800;color:var(--accent);margin:0 0 22px;letter-spacing:-.01em;font-variant-numeric:tabular-nums;white-space:nowrap;}
.budget .amount small{font-size:20px;font-weight:700;}
.bstats{display:flex;gap:30px;}
.bstat{display:flex;flex-direction:column;gap:5px;}
.bstat .bv{font-size:24px;font-weight:800;color:var(--text);letter-spacing:-.01em;font-variant-numeric:tabular-nums;line-height:1;}
.bstat .bv small{font-size:13px;font-weight:600;color:var(--muted);}
.bstat .bl{font-size:11px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);font-weight:600;}
.budget .club{position:relative;z-index:1;text-align:center;flex:0 0 auto;}
.budget .club img{width:130px;height:130px;object-fit:contain;filter:drop-shadow(0 8px 20px rgba(0,0,0,.5));}
.budget .club .fallback{width:130px;height:130px;border-radius:18px;display:grid;place-items:center;background:rgba(181,255,59,.08);border:1px solid rgba(181,255,59,.25);color:var(--accent);font-size:48px;}
.budget .club .cname{margin-top:10px;font-size:15px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;}
.budget .club .csub{margin-top:3px;font-size:12px;color:var(--muted);font-weight:500;}

/* ── Action cards ── */
.cards{display:grid;grid-template-columns:repeat(4,1fr);gap:22px;margin:34px 0;}
.acard{
  border-radius:20px;padding:24px;border:1px solid var(--stroke);
  background:linear-gradient(160deg,rgba(16,21,31,.6),rgba(9,12,18,.72));
  backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px);
  display:flex;flex-direction:column;min-height:230px;transition:all .25s;position:relative;overflow:hidden;
}
.acard:hover{border-color:rgba(181,255,59,.4);transform:translateY(-3px);box-shadow:0 18px 40px rgba(0,0,0,.4);}
.acard .card-bg{position:absolute;right:-14px;bottom:-26px;font-size:128px;line-height:1;color:rgba(181,255,59,.06);pointer-events:none;z-index:0;transition:transform .35s,color .25s;}
.acard:hover .card-bg{transform:scale(1.06) rotate(-4deg);color:rgba(181,255,59,.11);}
.acard > .ico,.acard > h3,.acard > p,.acard > .open{position:relative;z-index:1;}
/* карточка с фото */
.acard.has-img{background:linear-gradient(160deg,rgba(10,14,20,.55),rgba(8,11,16,.68));}
.acard .card-img,.acard .card-ov{position:absolute;inset:0;z-index:0;pointer-events:none;}
.acard .card-img{background-position:right center;background-size:cover;background-repeat:no-repeat;transition:transform .4s var(--ease,ease);}
.acard:hover .card-img{transform:scale(1.05);}
.acard .card-ov{background:linear-gradient(90deg, rgba(10,14,20,.97) 0%, rgba(10,14,20,.82) 38%, rgba(10,14,20,.22) 72%, rgba(10,14,20,0) 100%);}
.acard .ico{
  width:54px;height:54px;border-radius:14px;display:grid;place-items:center;font-size:22px;
  background:rgba(181,255,59,.1);border:1px solid rgba(181,255,59,.25);color:var(--accent);margin-bottom:18px;
}
.acard h3{font-size:17px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;margin-bottom:10px;}
.acard p{font-size:14px;color:var(--muted);line-height:1.5;margin-top:auto;}
.acard .open{
  display:flex;align-items:center;justify-content:space-between;
  margin-top:18px;padding-top:16px;border-top:1px solid var(--stroke);
  font-size:14px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--text);
}
.acard .open i{color:var(--accent);transition:transform .2s;}
.acard:hover .open i{transform:translateX(4px);}

/* ── Bottom panels ── */
.panels{display:grid;grid-template-columns:repeat(3,1fr);gap:22px;margin-bottom:50px;}
.panel{
  position:relative;overflow:hidden;
  display:flex;flex-direction:column;
  border-radius:20px;border:1px solid var(--stroke);
  background:linear-gradient(160deg,rgba(16,21,31,.6),rgba(9,12,18,.72));
  backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px);
  padding:22px 24px;
}
/* строки равномерно заполняют высоту панели — без пустоты снизу */
.panel > .mrow,.panel > .nrow{flex:1 1 0;}
.panel > .ptbl{flex:1 1 auto;height:100%;}
.panel > .empty{flex:1 1 auto;display:flex;align-items:center;}
.panel-img{
  position:absolute;top:0;right:0;width:62%;height:100%;z-index:0;pointer-events:none;
  background-position:right center;background-size:cover;background-repeat:no-repeat;
  opacity:.22;
  -webkit-mask-image:linear-gradient(90deg, transparent 0%, #000 70%);
          mask-image:linear-gradient(90deg, transparent 0%, #000 70%);
}
.panel > .panel-head,.panel > .empty,.panel > .ptbl,.panel > .mrow,.panel > .nrow,.panel > .stand-body{position:relative;z-index:1;}
.panel > .stand-body{flex:1 1 auto;}
.panel-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;}
.panel-head h4{font-size:14px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;}
.panel-head a{font-size:12px;font-weight:600;color:var(--muted);display:inline-flex;align-items:center;gap:5px;}
.panel-head a:hover{color:var(--accent);}
.panel-head a i{font-size:10px;}
.empty{color:var(--muted);font-size:13px;padding:14px 0;}

/* matches */
.mrow{display:flex;align-items:center;gap:10px;padding:11px 0;border-bottom:1px solid rgba(255,255,255,.04);font-size:13px;}
.mrow:last-child{border-bottom:none;}
.mcomp{width:26px;height:26px;object-fit:contain;flex:0 0 auto;margin-right:2px;}
.mcomp.fb{display:grid;place-items:center;color:var(--accent);font-size:12px;}
.mlogo{width:24px;height:24px;object-fit:contain;flex:0 0 auto;}
.mlogo.fb{display:grid;place-items:center;color:var(--muted);background:rgba(255,255,255,.04);border-radius:6px;font-size:11px;}
.mteam{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.mteam.r{text-align:right;}
.mscore{font-family:var(--font-mono);font-weight:700;font-size:14px;min-width:42px;text-align:center;}

/* top players */
.ptbl{width:100%;border-collapse:collapse;}
.ptbl th{font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);text-align:center;padding:0 4px 8px;}
.ptbl th.l{text-align:left;}
.ptbl td{padding:9px 4px;border-top:1px solid rgba(255,255,255,.04);font-size:13px;text-align:center;}
.ptbl td.l{text-align:left;}
.prank{color:var(--muted);font-family:var(--font-mono);width:18px;}
.pphoto{width:34px;height:34px;object-fit:contain;vertical-align:middle;}
.pname{display:inline-flex;align-items:center;gap:10px;}
.ppos{color:var(--muted);font-size:12px;}
.pgoals{color:var(--accent);font-weight:700;}
.pmvp{font-weight:700;}

/* турнирная таблица */
.stand-sel{font-family:var(--font-display);font-size:12px;font-weight:600;color:var(--text);
  background:rgba(255,255,255,.04);border:1px solid var(--stroke);border-radius:9px;padding:7px 10px;cursor:pointer;outline:none;max-width:160px;}
.stand-sel:hover{border-color:rgba(181,255,59,.35);}
.stand-sel option,.stand-sel optgroup{background:#0c1018;color:var(--text);}
.stand-body{max-height:360px;overflow-y:auto;margin:0 -4px;padding:0 4px;}
.stand-body::-webkit-scrollbar{width:6px;}
.stand-body::-webkit-scrollbar-thumb{background:rgba(255,255,255,.1);border-radius:6px;}
.grp{font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--accent);margin:14px 0 6px;}
.grp:first-child{margin-top:0;}
.stbl{width:100%;border-collapse:collapse;}
.stbl th{font-size:10px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);text-align:center;padding:0 4px 9px;
  position:sticky;top:0;background:rgba(10,14,21,.94);backdrop-filter:blur(4px);z-index:2;}
.stbl th.l{text-align:left;padding-left:2px;}
.stbl td{padding:8px 4px;border-top:1px solid rgba(255,255,255,.04);font-size:13px;text-align:center;font-variant-numeric:tabular-nums;}
.stbl td.l{text-align:left;}
.spos{color:var(--muted);font-family:var(--font-mono);width:22px;}
.sname{display:inline-flex;align-items:center;gap:9px;min-width:0;}
.screst{width:22px;height:22px;object-fit:contain;flex:0 0 auto;}
.screst.fb{width:22px;height:22px;display:grid;place-items:center;font-size:9px;color:var(--muted);background:rgba(255,255,255,.05);border-radius:5px;}
.spts{color:var(--accent);font-weight:800;}
.stbl tr.me td{background:rgba(181,255,59,.09);}
.stbl tr.me .sname{font-weight:700;}

/* сетка плей-офф (суперкубок) */
.bracket{display:flex;flex-direction:column;gap:18px;padding-top:2px;}
.brk-round{display:flex;flex-direction:column;gap:10px;}
.brk-round-h{font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--accent);}
.brk-match{display:block;border:1px solid var(--stroke);border-radius:12px;overflow:hidden;background:rgba(255,255,255,.02);transition:border-color .2s,transform .2s;}
.brk-match:hover{border-color:rgba(181,255,59,.35);transform:translateY(-1px);}
.brk-side{display:flex;align-items:center;gap:10px;padding:10px 12px;font-size:13px;}
.brk-side + .brk-side{border-top:1px solid rgba(255,255,255,.06);}
.bcrest{width:24px;height:24px;object-fit:contain;flex:0 0 auto;}
.bcrest.fb{display:grid;place-items:center;font-size:9px;color:var(--muted);background:rgba(255,255,255,.05);border-radius:5px;}
.bname{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:var(--muted);}
.bscore{font-family:var(--font-mono);font-weight:700;font-size:15px;min-width:20px;text-align:center;color:var(--muted);}
.brk-side.win .bname{color:var(--text);font-weight:700;}
.brk-side.win .bscore{color:var(--accent);}
.brk-side.me{background:rgba(181,255,59,.07);}
.brk-pen{text-align:center;font-size:11px;color:var(--muted);padding:5px 0 7px;border-top:1px solid rgba(255,255,255,.04);}

/* notifications */
.nrow{display:flex;align-items:center;gap:14px;padding:11px 0;border-bottom:1px solid rgba(255,255,255,.04);}
.nrow:last-child{border-bottom:none;}
.ntext{flex:1;min-width:0;font-size:13px;line-height:1.4;color:var(--muted);}
.ntext a{color:var(--text);font-weight:600;border-bottom:1px solid rgba(181,255,59,.3);transition:color .2s,border-color .2s;}
.ntext a:hover{color:var(--accent);border-color:var(--accent);}
.ntime{color:var(--muted);font-size:12px;white-space:nowrap;flex:0 0 auto;}

/* footer */
.foot{border-top:1px solid var(--stroke);padding:26px 0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;}
.foot .cp{font-size:12px;color:var(--muted);line-height:1.6;}
.foot .fl{display:flex;gap:34px;}
.foot .fl a{font-size:12px;color:var(--muted);letter-spacing:.06em;text-transform:uppercase;}
.foot .fl a:hover{color:var(--text);}
.foot .soc{display:flex;gap:10px;}
.foot .soc a{width:36px;height:36px;border-radius:50%;display:grid;place-items:center;background:rgba(181,255,59,.1);border:1px solid rgba(181,255,59,.2);color:var(--accent);}

/* ── Календари (сезон + ТО) ── */
.cal-row{display:flex;flex-wrap:wrap;gap:22px;margin:34px 0;}
.cal{
  flex:1 1 340px;position:relative;overflow:hidden;display:flex;flex-direction:column;
  border-radius:20px;border:1px solid var(--stroke);
  background:linear-gradient(160deg,rgba(16,21,31,.6),rgba(9,12,18,.72));
  backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px);
  padding:22px 24px;
}
.cal-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:16px;
  padding-bottom:12px;border-bottom:1px solid var(--stroke);}
.cal-head .cal-kicker{font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:var(--accent);}
.cal-head h4{font-size:16px;font-weight:800;letter-spacing:.02em;}
.cal-head .cal-meta{margin-left:auto;font-size:12px;color:var(--muted);font-family:var(--font-mono);letter-spacing:.02em;}

/* сворачивание */
.cal-collapsible .cal-head{cursor:pointer;user-select:none;}
.cal-chev{margin-left:6px;align-self:center;color:var(--muted);font-size:11px;transition:transform .3s,color .2s;}
.cal-collapsible .cal-head:hover .cal-chev{color:var(--accent);}
.cal.is-collapsed .cal-head{margin-bottom:0;padding-bottom:0;border-bottom-color:transparent;}
.cal.is-collapsed .cal-body{display:none;}
.cal.is-collapsed .cal-chev{transform:rotate(-90deg);}

/* — ТО — */
.cal.cal-tw{border-left:2px solid var(--accent);}
.cal.cal-tw.upcoming{border-left-color:#7cb6ff;}
.cal-tw.upcoming .cal-kicker{color:#7cb6ff;}
.tw-now{font-size:13px;color:var(--muted);margin-bottom:12px;display:flex;align-items:center;gap:8px;}
.tw-now::before{content:'';width:7px;height:7px;border-radius:50%;background:var(--accent);box-shadow:0 0 8px var(--accent);flex:0 0 auto;}
.cal-tw.upcoming .tw-now::before{background:#7cb6ff;box-shadow:0 0 8px #7cb6ff;}
.tw-now b{color:var(--text);font-weight:700;}
.tw-phase{display:flex;align-items:baseline;justify-content:space-between;gap:14px;font-size:13px;padding:9px 0;border-top:1px solid rgba(255,255,255,.04);}
.tw-phase:first-of-type{border-top:none;}
.tw-phase .tl{color:var(--muted);}
.tw-phase .tt{color:var(--text);font-family:var(--font-mono);font-size:12px;white-space:nowrap;}
.tw-phase .tnote{font-size:10px;color:var(--muted);margin-left:6px;}
.tw-sub{margin-top:10px;padding-top:12px;border-top:1px dashed var(--stroke);
  font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);}
.tw-sub + .tw-phase{border-top:none;}
/* связанные периоды — стек: название сверху, срок снизу */
.tw-rel{padding:9px 0;border-top:1px solid rgba(255,255,255,.04);}
.tw-sub + .tw-rel{border-top:none;}
.tw-rel-label{font-size:13px;color:var(--text);margin-bottom:3px;}
.tw-rel-time{font-family:var(--font-mono);font-size:12px;color:var(--muted);}
.tw-rel-note{font-family:var(--font-display);font-size:11px;color:var(--muted);opacity:.75;}

/* — Сезон — */
.cal.cal-season{border-left:2px solid #7cb6ff;}
.cal-season .cal-kicker{color:#7cb6ff;}
.sc-scroll{max-height:300px;overflow-y:auto;margin:0 -4px;padding:0 4px;}
.sc-scroll::-webkit-scrollbar{width:6px;}
.sc-scroll::-webkit-scrollbar-thumb{background:rgba(255,255,255,.1);border-radius:6px;}
.sc-week{display:flex;align-items:baseline;gap:12px;font-size:13px;padding:9px 0;border-top:1px solid rgba(255,255,255,.04);}
.sc-week:first-child{border-top:none;}
.sc-range{font-family:var(--font-mono);font-size:12px;color:var(--text);white-space:nowrap;min-width:104px;}
.sc-desc{color:var(--muted);flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.sc-week.past{opacity:.4;}
.sc-week.current .sc-range{color:var(--accent);font-weight:700;}
.sc-week.current .sc-desc{color:var(--text);}
.sc-week.current::before{content:'';width:7px;height:7px;border-radius:50%;background:var(--accent);box-shadow:0 0 8px var(--accent);align-self:center;margin-right:-6px;flex:0 0 auto;}

@media(max-width:1100px){
  .hero{grid-template-columns:1fr;}
  .cards{grid-template-columns:repeat(2,1fr);}
  .panels{grid-template-columns:1fr;}
  .hero h1{font-size:46px;}
  .nav-links{display:none;}
}
@media(max-width:600px){
  .cards{grid-template-columns:1fr;}
  .wrap{padding:0 16px;}
  .nav-inner{padding:0 16px;}
  .hero h1{font-size:36px;}
}
</style>
</head>
<body>
<div class="bg-fx"></div>

<nav class="nav">
  <div class="nav-inner">
    <a class="brand" href="home.php">
      <div class="brand-mark">PM5</div>
    </a>
    <div class="nav-links">
      <a href="home.php" class="active">Главная</a>
      <a href="match_center.php">Турниры</a>
      <a href="ratings.php">Рейтинги</a>
      <a href="transfer_market.php">Трансферы</a>
      <a href="statistics.php">Статистика</a>
      <a href="news.php">Новости</a>
    </div>
    <div class="nav-right">
      <button class="burger" id="navBurger" type="button" title="Меню" aria-label="Меню"><i class="fa-solid fa-bars b"></i><i class="fa-solid fa-xmark x"></i></button>

      <div class="nav-pop" id="searchPop">
        <button class="icon-btn" type="button" id="searchBtn" title="Поиск игрока" aria-label="Поиск игрока"><i class="fa-solid fa-magnifying-glass"></i></button>
        <div class="pop-panel pop-search" id="searchPanel">
          <input type="text" id="quickSearch" class="qs-input" placeholder="Фамилия игрока…" autocomplete="off">
          <div class="qs-results" id="qsResults"></div>
          <a class="qs-adv" href="search.php"><i class="fa-solid fa-sliders"></i> Расширенный поиск</a>
        </div>
      </div>

      <div class="nav-pop" id="notifPop">
        <button class="icon-btn" type="button" id="notifBtn" title="Уведомления" aria-label="Уведомления"><i class="fa-solid fa-bell"></i><span class="notif-dot" id="notifDot"></span></button>
        <div class="pop-panel pop-notif" id="notifPanel">
          <div class="pop-head">Уведомления</div>
          <div class="notif-list" id="notifList"><div class="pop-empty">Загрузка…</div></div>
        </div>
      </div>
    </div>
  </div>
</nav>

<div class="wrap">

  <!-- HERO -->
  <section class="hero">
    <div>
      <h1>Центр управления<br><span class="lime">клубом</span></h1>
      <p class="lead">Управляй клубом. Побеждай. Стань лучшим.</p>

      <div class="leagues">
        <?php foreach ($leagues as $lg): $active = (intval($lg['id']) === $club_league_id); ?>
        <a class="lchip <?php echo $active ? 'active' : ''; ?>" href="league.php?id=<?php echo intval($lg['id']); ?>" title="<?php echo dt_h($lg['name']); ?>">
          <img src="<?php echo dt_h($lg['img']); ?>" alt="<?php echo dt_h($lg['name']); ?>">
        </a>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- BUDGET CARD -->
    <div class="budget">
      <span class="budget-img"></span>
      <span class="budget-ov"></span>
      <div class="budget-main">
        <div class="amount"><?php echo pm5_format_millions_precise($club['budget']); ?> <small>млн</small></div>
        <div class="bstats">
          <div class="bstat">
            <span class="bv"><?php echo pm5_format_millions_precise($salary_sum); ?> <small>млн</small></span>
            <span class="bl">Зарплаты</span>
          </div>
          <div class="bstat">
            <span class="bv"><?php echo intval($players_count); ?></span>
            <span class="bl">Игроки</span>
          </div>
          <div class="bstat">
            <span class="bv"><?php echo ($league_pos !== null) ? intval($league_pos) : '—'; ?><?php if ($league_total !== null): ?><small>/<?php echo intval($league_total); ?></small><?php endif; ?></span>
            <span class="bl">Место</span>
          </div>
        </div>
      </div>
      <div class="club">
        <?php $logo = dt_club_logo($club_id); ?>
        <?php if ($logo !== ''): ?>
          <img src="<?php echo dt_h($logo); ?>" alt="<?php echo dt_h($club['name']); ?>">
        <?php else: ?>
          <div class="fallback"><i class="fa-solid fa-shield-halved"></i></div>
        <?php endif; ?>
        <div class="cname"><?php echo dt_h($club['name']); ?></div>
      </div>
    </div>
  </section>

  <!-- ACTION CARDS -->
  <section class="cards">
    <a class="acard has-img" href="dashboard.php">
      <span class="card-img" style="background-image:url('uploads/cards/01_sostav_komandy.png');"></span>
      <span class="card-ov"></span>
      <h3>Состав команды</h3>
      <p>Просмотр и управление игроками вашего клуба</p>
      <div class="open">Открыть <i class="fa-solid fa-arrow-right"></i></div>
    </a>
    <a class="acard has-img" href="transfer_market.php">
      <span class="card-img" style="background-image:url('uploads/cards/02_transfery.png');"></span>
      <span class="card-ov"></span>
      <h3>Трансферы</h3>
      <p>Покупка, продажа и аренда футболистов</p>
      <div class="open">Открыть <i class="fa-solid fa-arrow-right"></i></div>
    </a>
    <a class="acard has-img" href="match_center.php">
      <span class="card-img" style="background-image:url('uploads/cards/03_matchi_i_turniry.png');"></span>
      <span class="card-ov"></span>
      <h3>Матчи и турниры</h3>
      <p>Календарь матчей, турнирные таблицы и результаты</p>
      <div class="open">Открыть <i class="fa-solid fa-arrow-right"></i></div>
    </a>
    <a class="acard has-img" href="statistics.php">
      <span class="card-img" style="background-image:url('uploads/cards/04_statistika.png');"></span>
      <span class="card-ov"></span>
      <h3>Статистика</h3>
      <p>Подробная статистика клуба, игроков и матчей</p>
      <div class="open">Открыть <i class="fa-solid fa-arrow-right"></i></div>
    </a>
  </section>

  <!-- BOTTOM PANELS -->
  <section class="panels">

    <!-- Последние матчи -->
    <div class="panel">
      <span class="panel-img" style="background-image:url('uploads/cards/05_poslednie_matchi.png');"></span>
      <div class="panel-head">
        <h4>Последние матчи</h4>
        <a href="match_center.php">Все матчи <i class="fa-solid fa-chevron-right"></i></a>
      </div>
      <?php if (empty($recent_matches)): ?>
        <div class="empty">Сыгранных матчей пока нет.</div>
      <?php else: foreach ($recent_matches as $m):
        $clogo = pm5_competition_logo_url(isset($m['comp_logo']) ? $m['comp_logo'] : null, isset($m['template_logo']) ? $m['template_logo'] : null);
        if ($m['home_participant_type'] === 'national_team') {
            $home_name = $m['home_nt'];
            $home_crest = pm5_nt_logo_html(array('name'=>$m['home_nt'],'logo'=>$m['home_nt_logo'],'country'=>$m['home_nt_country']), 24);
        } else {
            $home_name = $m['home_club']; $hl = dt_club_logo($m['home_club_id']);
            $home_crest = $hl ? '<img class="mlogo" src="'.dt_h($hl).'" alt="">' : '<span class="mlogo fb">FC</span>';
        }
        if ($m['away_participant_type'] === 'national_team') {
            $away_name = $m['away_nt'];
            $away_crest = pm5_nt_logo_html(array('name'=>$m['away_nt'],'logo'=>$m['away_nt_logo'],'country'=>$m['away_nt_country']), 24);
        } else {
            $away_name = $m['away_club']; $al = dt_club_logo($m['away_club_id']);
            $away_crest = $al ? '<img class="mlogo" src="'.dt_h($al).'" alt="">' : '<span class="mlogo fb">FC</span>';
        }
      ?>
      <a class="mrow" href="match.php?id=<?php echo intval($m['id']); ?>">
        <?php if ($clogo !== ''): ?><img class="mcomp" src="<?php echo dt_h($clogo); ?>" alt="" title="<?php echo dt_h($m['comp_name']); ?>"><?php else: ?><span class="mcomp fb"><i class="fa-solid fa-trophy"></i></span><?php endif; ?>
        <?php echo $home_crest; ?>
        <span class="mteam"><?php echo dt_h($home_name); ?></span>
        <span class="mscore"><?php echo intval($m['home_score']); ?>:<?php echo intval($m['away_score']); ?></span>
        <span class="mteam r"><?php echo dt_h($away_name); ?></span>
        <?php echo $away_crest; ?>
      </a>
      <?php endforeach; endif; ?>
    </div>

    <!-- Лучшие игроки -->
    <div class="panel">
      <span class="panel-img" style="background-image:url('uploads/cards/06_luchshie_igroki.png');"></span>
      <div class="panel-head">
        <h4>Лучшие игроки</h4>
        <a href="dashboard.php">Все игроки <i class="fa-solid fa-chevron-right"></i></a>
      </div>
      <?php if (empty($top_players)): ?>
        <div class="empty">Нет данных по игрокам.</div>
      <?php else: ?>
      <table class="ptbl">
        <thead><tr><th></th><th class="l">Игрок</th><th></th><th>Голы</th><th>MVP</th></tr></thead>
        <tbody>
        <?php $rank = 0; foreach ($top_players as $p): $rank++; ?>
          <tr onclick="location.href='player.php?id=<?php echo intval($p['id']); ?>'" style="cursor:pointer;">
            <td class="prank"><?php echo $rank; ?></td>
            <td class="l"><span class="pname"><img class="pphoto" src="<?php echo dt_h(dt_player_photo($p)); ?>" alt=""><?php echo dt_h($p['name']); ?></span></td>
            <td class="ppos"><?php echo dt_h(pm5_display_position($p['position'])); ?></td>
            <td class="pgoals"><?php echo intval($p['goals']); ?></td>
            <td class="pmvp"><?php echo intval($p['mvp']); ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <!-- Турнирная таблица -->
    <div class="panel panel-standings">
      <span class="panel-img" style="background-image:url('uploads/cards/03_matchi_i_turniry.png');"></span>
      <div class="panel-head">
        <h4>Турнирная таблица</h4>
        <?php if (!empty($standings_comps)): ?>
        <select id="standSel" class="stand-sel" title="Выбрать турнир">
          <?php
          $cur_cat = '';
          foreach ($standings_comps as $c):
            if ($c['category'] !== $cur_cat) {
              if ($cur_cat !== '') echo '</optgroup>';
              $cur_cat = $c['category'];
              echo '<optgroup label="' . dt_h($cur_cat) . '">';
            }
          ?>
          <option value="<?php echo (int)$c['id']; ?>" <?php echo ((int)$c['id'] === $active_comp_id ? 'selected' : ''); ?>><?php echo dt_h($c['name']); ?></option>
          <?php endforeach; if ($cur_cat !== '') echo '</optgroup>'; ?>
        </select>
        <?php endif; ?>
      </div>
      <div class="stand-body" id="standBody">
        <?php
        if (empty($standings_comps)) {
            echo '<div class="empty">Активных турниров нет.</div>';
        } else {
            echo dt_render_standings($db, $active_comp_id, $club_id);
        }
        ?>
      </div>
    </div>

  </section>

  <!-- КАЛЕНДАРИ: сезон + ТО (сворачиваемые, в самом низу) -->
  <?php
  $has_sc = !empty($season_calendar);
  $has_tw = ($tw_cal !== null);
  if ($has_sc || $has_tw):
  ?>
  <section class="cal-row">

    <?php if ($has_sc):
      $sc_total = count($season_calendar);
      $sc_cur_num = 0;
      foreach ($season_calendar as $w) { if (!empty($w['is_current'])) { $sc_cur_num = (int)$w['week_number']; break; } }
    ?>
    <div class="cal cal-season cal-collapsible" id="calSeason" data-cal-key="cal_season_collapsed">
      <div class="cal-head">
        <span class="cal-kicker">Сезон</span>
        <h4><?php echo dt_h($season_calendar_name !== '' ? $season_calendar_name : 'Календарь'); ?></h4>
        <span class="cal-meta"><?php echo $sc_cur_num > 0 ? ('нед. ' . $sc_cur_num . ' / ' . $sc_total) : ($sc_total . ' нед.'); ?></span>
        <i class="fa-solid fa-chevron-down cal-chev"></i>
      </div>
      <div class="cal-body">
        <div class="sc-scroll" id="scScroll">
          <?php foreach ($season_calendar as $w):
            $cls = !empty($w['is_current']) ? ' current' : (!empty($w['is_past']) ? ' past' : '');
            $range = dt_week_range($w['date_from'], $w['date_to']);
            $desc  = trim((string)$w['description']);
          ?>
          <div class="sc-week<?php echo $cls; ?>"<?php if (!empty($w['is_current'])) echo ' id="scCurrent"'; ?> title="<?php echo dt_h($desc); ?>">
            <span class="sc-range"><?php echo dt_h($range); ?></span>
            <span class="sc-desc"><?php echo $desc !== '' ? dt_h($desc) : '—'; ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($has_tw):
      $is_active = ($tw_cal['state'] === 'active');
      $st = $tw_cal['start_ts']; $en = $tw_cal['end_ts'];
      $loan_open        = $st + 48 * 3600;
      $last_day_2359    = strtotime(date('Y-m-d', $en) . ' 23:59:59');
      $auction_deadline = strtotime(date('Y-m-d', $en) . ' 15:00:00');
      $upg_open         = $st - 72 * 3600;          // прокачки: за 3 суток до старта ТО
      $post_to_deadline = $last_day_2359 + 3 * 86400; // обновления игроков и смена зарплат: 3 суток после ТО
    ?>
    <div class="cal cal-tw cal-collapsible<?php echo $is_active ? '' : ' upcoming'; ?>" id="calTw" data-cal-key="cal_tw_collapsed">
      <div class="cal-head">
        <span class="cal-kicker"><?php echo $is_active ? 'Идёт ТО' : 'Следующее ТО'; ?></span>
        <h4>ТО <?php echo dt_h($tw_cal['name']); ?></h4>
        <span class="cal-meta"><?php echo $is_active ? ('до ' . dt_h(pm5_format_dt($en, 'd.m H:i'))) : ('через ' . dt_h($tw_cal['countdown'])); ?></span>
        <i class="fa-solid fa-chevron-down cal-chev"></i>
      </div>
      <div class="cal-body">
        <?php if ($is_active): ?>
        <div class="tw-now">Сейчас: <b><?php echo dt_h($tw_cal['phase_now']); ?></b></div>
        <?php endif; ?>
        <div class="tw-phase"><span class="tl">Драфты и выкупы</span><span class="tt"><?php echo dt_h(pm5_format_dt($st, 'd.m H:i')); ?> → <?php echo dt_h(pm5_format_dt($loan_open, 'd.m H:i')); ?></span></div>
        <div class="tw-phase"><span class="tl">Аренды и обмены</span><span class="tt"><?php echo dt_h(pm5_format_dt($loan_open, 'd.m H:i')); ?> → <?php echo dt_h(pm5_format_dt($last_day_2359, 'd.m H:i')); ?></span></div>
        <div class="tw-phase"><span class="tl">Создание лотов</span><span class="tt">до <?php echo dt_h(pm5_format_dt($auction_deadline, 'd.m H:i')); ?></span></div>
        <div class="tw-phase"><span class="tl">Торги</span><span class="tt">до <?php echo dt_h(pm5_format_dt($en, 'd.m H:i')); ?><span class="tnote">+10 мин</span></span></div>

        <div class="tw-sub">Связанные периоды</div>
        <div class="tw-rel">
          <div class="tw-rel-label">Прокачки игроков</div>
          <div class="tw-rel-time"><?php echo dt_h(pm5_format_dt($upg_open, 'd.m H:i')); ?> → <?php echo dt_h(pm5_format_dt($st, 'd.m H:i')); ?> <span class="tw-rel-note">(трое суток до открытия ТО)</span></div>
        </div>
        <div class="tw-rel" title="Тренер выбирает игроков на обновление характеристик; применяется на дедлайне.">
          <div class="tw-rel-label"><a href="update_players_user.php" style="color:inherit;border-bottom:1px dashed var(--stroke);">Обновления игроков</a></div>
          <div class="tw-rel-time">до <?php echo dt_h(pm5_format_dt($post_to_deadline, 'd.m H:i')); ?> <span class="tw-rel-note">(трое суток после закрытия ТО)</span></div>
        </div>
        <div class="tw-rel">
          <div class="tw-rel-label">Смена зарплат</div>
          <div class="tw-rel-time">до <?php echo dt_h(pm5_format_dt($post_to_deadline, 'd.m H:i')); ?> <span class="tw-rel-note">(трое суток после закрытия ТО)</span></div>
        </div>
      </div>
    </div>
    <?php endif; ?>

  </section>
  <script>
  // Сворачивание календарей с запоминанием состояния (раскрываются только вручную).
  (function(){
    var cals = document.querySelectorAll('.cal-collapsible');
    for (var i = 0; i < cals.length; i++) {
      (function(cal){
        var head = cal.querySelector('.cal-head');
        var key  = cal.getAttribute('data-cal-key');
        try { if (key && localStorage.getItem(key) === '1') cal.classList.add('is-collapsed'); } catch(e){}
        if (!head) return;
        head.addEventListener('click', function(){
          cal.classList.toggle('is-collapsed');
          var collapsed = cal.classList.contains('is-collapsed');
          try { if (key) localStorage.setItem(key, collapsed ? '1' : '0'); } catch(e){}
          // При раскрытии календаря сезона — доскроллить к текущей неделе.
          if (!collapsed) {
            var box = cal.querySelector('.sc-scroll'), cur = cal.querySelector('#scCurrent');
            if (box && cur) box.scrollTop = Math.max(0, cur.offsetTop - box.clientHeight/2 + cur.clientHeight/2);
          }
        });
      })(cals[i]);
    }
    // Автоскролл к текущей неделе при загрузке (если календарь не свёрнут).
    var season = document.getElementById('calSeason');
    if (season && !season.classList.contains('is-collapsed')) {
      var box = document.getElementById('scScroll'), cur = document.getElementById('scCurrent');
      if (box && cur) box.scrollTop = Math.max(0, cur.offsetTop - box.clientHeight/2 + cur.clientHeight/2);
    }
  })();
  </script>
  <?php endif; ?>

  <!-- FOOTER -->
  <footer class="foot" style="justify-content:center;">
    <div class="soc">
      <a href="https://vk.com/pm5online" target="_blank" rel="noopener" aria-label="VK"><i class="fa-brands fa-vk"></i></a>
    </div>
  </footer>

</div>

<!-- ── Мобильный drawer ── -->
<div class="drawer-ov" id="navOv"></div>
<aside class="drawer" id="navDrawer">
  <div class="drawer-head">
    <div class="dbrand"><span class="bm">PM5</span></div>
    <button class="drawer-close" id="drawerClose" type="button" aria-label="Закрыть"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <?php
  $dt_is_nt = false;
  $ntq = mysql_query("SELECT 1 FROM national_teams WHERE manager_id = $user_id LIMIT 1", $db);
  if ($ntq && mysql_num_rows($ntq) > 0) $dt_is_nt = true;
  ?>
  <nav class="drawer-list">
    <a href="home.php" class="active"><i class="fa-solid fa-house"></i> Главная</a>
    <a href="dashboard.php"><i class="fa-solid fa-coins"></i> Бюджет и зарплаты</a>
    <a href="transfer_market.php"><i class="fa-solid fa-right-left"></i> Трансферный рынок</a>
    <a href="transfer_center.php"><i class="fa-solid fa-store"></i> Трансфер-центр</a>
    <a href="my_listings.php"><i class="fa-solid fa-tags"></i> Мои лоты</a>
    <a href="my_bids.php"><i class="fa-solid fa-gavel"></i> Мои ставки</a>
    <a href="transfer_history.php"><i class="fa-solid fa-clock-rotate-left"></i> История сделок</a>
    <a href="converter.php"><i class="fa-solid fa-arrows-rotate"></i> Конвертер</a>
    <a href="released.php"><i class="fa-solid fa-user-slash"></i> Уволенные</a>
    <a href="search.php"><i class="fa-solid fa-magnifying-glass"></i> Поиск игроков</a>
    <span class="drawer-div"></span>
    <a href="match_center.php"><i class="fa-solid fa-futbol"></i> Матч-центр</a>
    <a href="broadcast_create.php"><i class="fa-solid fa-video"></i> Трансляции</a>
    <a href="premium_calculator.php"><i class="fa-solid fa-calculator"></i> Калькулятор премий</a>
    <a href="my_matches.php"><i class="fa-solid fa-calendar-check"></i> Мои матчи</a>
    <a href="request_io.php"><i class="fa-solid fa-user-clock"></i> Замены (ИО)</a>
    <a href="ratings.php"><i class="fa-solid fa-ranking-star"></i> Рейтинги</a>
    <a href="statistics.php"><i class="fa-solid fa-chart-simple"></i> Статистика</a>
    <a href="hall_of_fame.php"><i class="fa-solid fa-trophy"></i> Зал славы</a>
    <?php if ($dt_is_nt): ?><a href="national_squad.php"><i class="fa-solid fa-flag-checkered"></i> Сборная</a><?php endif; ?>
    <span class="drawer-div"></span>
    <a href="rules.php"><i class="fa-solid fa-book"></i> Правила ТО</a>
    <a href="profile.php"><i class="fa-solid fa-user"></i> Личный кабинет</a>
    <?php if ($is_admin): ?>
    <span class="drawer-div"></span>
    <a href="admin/index.php"><i class="fa-solid fa-user-shield"></i> Админка</a>
    <?php endif; ?>
  </nav>
  <div class="drawer-foot">
    <div class="dprofile"><span class="ava"><i class="fa-solid fa-user"></i></span>
      <span><?php echo $is_admin ? 'Администратор' : ($is_admin_or_moderator ? 'Модератор' : dt_h($user['username'])); ?></span>
    </div>
    <a class="dlogout" href="logout.php"><i class="fa-solid fa-right-from-bracket"></i> Выйти из аккаунта</a>
  </div>
</aside>

<script>
// Мобильный бургер-drawer.
(function(){
  var burger=document.getElementById('navBurger'), drawer=document.getElementById('navDrawer'), ov=document.getElementById('navOv');
  if(!burger||!drawer||!ov) return;
  function open(){burger.classList.add('open');drawer.classList.add('open');ov.classList.add('open');document.body.style.overflow='hidden';}
  function close(){burger.classList.remove('open');drawer.classList.remove('open');ov.classList.remove('open');document.body.style.overflow='';}
  burger.addEventListener('click',function(){drawer.classList.contains('open')?close():open();});
  ov.addEventListener('click',close);
  var dc=document.getElementById('drawerClose'); if(dc)dc.addEventListener('click',close);
  var links=drawer.querySelectorAll('a'); for(var i=0;i<links.length;i++) links[i].addEventListener('click',close);
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'||e.keyCode===27) close(); });
})();
</script>

<script>
// Переключение турнирной таблицы из выпадающего списка.
(function(){
  var sel = document.getElementById('standSel');
  var body = document.getElementById('standBody');
  if (!sel || !body) return;
  sel.addEventListener('change', function(){
    var id = sel.value;
    body.style.opacity = '.45';
    fetch('home.php?standings_ajax=' + encodeURIComponent(id), {credentials:'same-origin'})
      .then(function(r){ return r.ok ? r.text() : null; })
      .then(function(html){ if (html !== null) body.innerHTML = html; body.style.opacity = '1'; })
      .catch(function(){ body.style.opacity = '1'; });
  });
})();
</script>

<script>
// Поповеры хедера: поиск игрока (live) и уведомления (история).
(function(){
  var POPS=[];
  function closeAll(except){ for(var i=0;i<POPS.length;i++){ if(POPS[i]!==except) POPS[i].hide(); } }
  function panel(btnId, panelId, onOpen){
    var btn=document.getElementById(btnId), pan=document.getElementById(panelId);
    if(!btn||!pan) return null;
    var api={open:false};
    api.show=function(){ closeAll(api); pan.classList.add('open'); api.open=true; if(onOpen)onOpen(); };
    api.hide=function(){ pan.classList.remove('open'); api.open=false; };
    btn.addEventListener('click',function(e){ e.stopPropagation(); api.open?api.hide():api.show(); });
    pan.addEventListener('click',function(e){ e.stopPropagation(); });
    POPS.push(api); return api;
  }
  document.addEventListener('click',function(){ closeAll(null); });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'||e.keyCode===27) closeAll(null); });
  function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

  // ── Поиск игрока ──
  panel('searchBtn','searchPanel',function(){ var i=document.getElementById('quickSearch'); if(i) i.focus(); });
  var qs=document.getElementById('quickSearch'), qr=document.getElementById('qsResults'), tmr=null;
  function doSearch(){
    var q=qs.value.replace(/^\s+|\s+$/g,'');
    if(q.length<2){ qr.innerHTML=''; return; }
    fetch('player_search.php?q='+encodeURIComponent(q),{credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(!d || !d.items || !d.items.length){ qr.innerHTML='<div class="qs-empty">Ничего не найдено</div>'; return; }
        var h=''; for(var i=0;i<d.items.length;i++){ var p=d.items[i];
          h+='<a class="qs-item" href="player.php?id='+p.id+'"><span><span class="nm">'+esc(p.name)+'</span><br><span class="meta">'+esc(p.pos||'')+(p.club?(' · '+esc(p.club)):'')+'</span></span></a>';
        }
        qr.innerHTML=h;
      }).catch(function(){ qr.innerHTML=''; });
  }
  if(qs){
    qs.addEventListener('input',function(){ clearTimeout(tmr); tmr=setTimeout(doSearch,220); });
    qs.addEventListener('keydown',function(e){ if(e.key==='Enter'){ var q=qs.value.replace(/^\s+|\s+$/g,''); if(q) window.location='search.php?name='+encodeURIComponent(q); } });
  }

  // ── Уведомления ──
  panel('notifBtn','notifPanel',loadNotifs);
  var nl=document.getElementById('notifList');
  function icFor(t){ var m={buyout:'fa-hand-holding-dollar',bid_on_player:'fa-gavel',outbid:'fa-arrow-trend-down',io_request:'fa-user-clock',match_dispute:'fa-triangle-exclamation',transfer:'fa-right-left',premium:'fa-coins'}; return m[t]||'fa-bell'; }
  function loadNotifs(){
    if(!nl) return;
    nl.innerHTML='<div class="pop-empty">Загрузка…</div>';
    fetch('notifications_poll.php?h=1',{credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(!d || !d.items || !d.items.length){ nl.innerHTML='<div class="pop-empty">Уведомлений пока нет</div>'; return; }
        var h=''; for(var i=0;i<d.items.length;i++){ var n=d.items[i];
          var inner='<span class="ni-ic"><i class="fa-solid '+icFor(n.type)+'"></i></span><span><span class="ni-msg">'+esc(n.message)+'</span><span class="ni-time">'+esc(n.time)+'</span></span>';
          if(n.link){ h+='<a class="notif-item'+(n.seen?'':' unseen')+'" href="'+esc(n.link)+'">'+inner+'</a>'; }
          else { h+='<div class="notif-item'+(n.seen?'':' unseen')+'">'+inner+'</div>'; }
        }
        nl.innerHTML=h;
        var dot=document.getElementById('notifDot'); if(dot) dot.style.display='none';
      }).catch(function(){ nl.innerHTML='<div class="pop-empty">Ошибка загрузки</div>'; });
  }
  // индикатор непрочитанных при загрузке
  fetch('notifications_poll.php',{credentials:'same-origin'})
    .then(function(r){ return r.json(); })
    .then(function(d){ if(d && d.items && d.items.length){ var dot=document.getElementById('notifDot'); if(dot) dot.style.display='block'; } })
    .catch(function(){});
})();
</script>
<?php require_once 'includes/notif_popups.php'; ?>
</body>
</html>
