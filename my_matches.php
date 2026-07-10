<?php
/**
 * Мои матчи (7.1.2)
 * Список матчей текущего пользователя: ожидающие оформления, ближайшие, последние результаты.
 */
require_once 'includes/auth.php';
require_once 'includes/helpers.php';
require_once 'includes/match_helpers.php';
require_once 'includes/national_team_helpers.php';
require_once 'includes/disqualification_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id      = intval($_SESSION['user']['id']);
$user_club_id = intval($_SESSION['user']['club_id']);
$mm_opens_sel = pm5_has_column($pdo, 'competition_rounds', 'opens_at') ? 'cr.opens_at' : 'NULL AS opens_at';

// Абсолютный URL сайта (для ссылки на матч в сообщении сопернику).
// Учитываем подкаталог установки (напр. /pes-manager) из пути текущего скрипта.
$mm_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$mm_host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'pm5online.ru';
$mm_dir    = isset($_SERVER['SCRIPT_NAME']) ? rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') : '';
$mm_base   = $mm_scheme . '://' . $mm_host . $mm_dir;

// Логотип участника: клуб → uploads/logos, сборная → флаг/герб.
function mm_logo($pdo, $ptype, $id, $size = 22) {
    if ($ptype === 'national_team') return pm5_participant_logo_html($pdo, 'national_team', (int)$id, $size);
    return '<img class="mm-club-logo" src="uploads/logos/' . (int)$id . '.png" alt="" onerror="this.style.display=\'none\'">';
}
function mm_sort_pending($a, $b) {
    $ad = isset($a['deadline']) ? $a['deadline'] : null;
    $bd = isset($b['deadline']) ? $b['deadline'] : null;
    if ($ad !== $bd) { if ($ad === null) return 1; if ($bd === null) return -1; return strcmp($ad, $bd); }
    $as = !empty($a['scheduled_date']) ? $a['scheduled_date'] : null;
    $bs = !empty($b['scheduled_date']) ? $b['scheduled_date'] : null;
    if ($as !== $bs) { if ($as === null) return 1; if ($bs === null) return -1; return strcmp($as, $bs); }
    return (int)$a['id'] - (int)$b['id'];
}
function mm_sort_recent($a, $b) {
    $cmp = strcmp((string)(isset($b['played_date']) ? $b['played_date'] : ''),
                  (string)(isset($a['played_date']) ? $a['played_date'] : ''));
    if ($cmp !== 0) return $cmp;
    return (int)$b['id'] - (int)$a['id'];
}

// Сборные под управлением пользователя (для матчей ЧМ).
$my_nt_ids = array();
try {
    $nt = $pdo->prepare("SELECT id FROM national_teams WHERE manager_id = ?");
    $nt->execute(array($user_id));
    while ($r = $nt->fetch()) $my_nt_ids[] = intval($r['id']);
} catch (Exception $e) { /* модуль сборных может отсутствовать */ }

$pending = array();
$recent  = array();

// ── Клубные матчи ──
if ($user_club_id > 0) {
    $st = $pdo->prepare("
        SELECT m.id, m.scheduled_date, m.status, m.competition_id, m.round_id,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo, c.season_id,
               cr.name AS round_name, cr.round_number, cr.deadline, $mm_opens_sel
        FROM matches m
        JOIN clubs h ON h.id = m.home_club_id
        JOIN clubs a ON a.id = m.away_club_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_club_id = ? OR m.away_club_id = ?)
          AND m.status IN ('scheduled','technical_home','technical_away','technical_both')
    ");
    $st->execute(array($user_club_id, $user_club_id));
    foreach ($st->fetchAll() as $m) {
        $m['home_ptype'] = 'club'; $m['away_ptype'] = 'club';
        $m['mine_home'] = ((int)$m['home_id'] === $user_club_id);
        $m['mine_away'] = ((int)$m['away_id'] === $user_club_id);
        $pending[] = $m;
    }

    $st = $pdo->prepare("
        SELECT m.id, m.home_score, m.away_score, m.home_pen, m.away_pen, m.status, m.played_date,
               m.scheduled_date, m.competition_id, m.round_id,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo, c.season_id,
               cr.name AS round_name, cr.round_number, cr.deadline, $mm_opens_sel
        FROM matches m
        JOIN clubs h ON h.id = m.home_club_id
        JOIN clubs a ON a.id = m.away_club_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_club_id = ? OR m.away_club_id = ?)
          AND m.status = 'played'
        ORDER BY m.played_date DESC, m.id DESC
        LIMIT 20
    ");
    $st->execute(array($user_club_id, $user_club_id));
    foreach ($st->fetchAll() as $m) {
        $m['home_ptype'] = 'club'; $m['away_ptype'] = 'club';
        $m['mine_home'] = ((int)$m['home_id'] === $user_club_id);
        $m['mine_away'] = ((int)$m['away_id'] === $user_club_id);
        $recent[] = $m;
    }
}

// ── Матчи сборных (ЧМ) ──
if ($my_nt_ids) {
    $in = implode(',', array_fill(0, count($my_nt_ids), '?'));

    $st = $pdo->prepare("
        SELECT m.id, m.scheduled_date, m.status, m.competition_id, m.round_id,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo, c.season_id,
               cr.name AS round_name, cr.round_number, cr.deadline, $mm_opens_sel
        FROM matches m
        JOIN national_teams h ON h.id = m.home_national_team_id
        JOIN national_teams a ON a.id = m.away_national_team_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_national_team_id IN ($in) OR m.away_national_team_id IN ($in))
          AND m.status IN ('scheduled','technical_home','technical_away','technical_both')
    ");
    $st->execute(array_merge($my_nt_ids, $my_nt_ids));
    foreach ($st->fetchAll() as $m) {
        $m['home_ptype'] = 'national_team'; $m['away_ptype'] = 'national_team';
        $m['mine_home'] = in_array((int)$m['home_id'], $my_nt_ids, true);
        $m['mine_away'] = in_array((int)$m['away_id'], $my_nt_ids, true);
        $pending[] = $m;
    }

    $st = $pdo->prepare("
        SELECT m.id, m.home_score, m.away_score, m.home_pen, m.away_pen, m.status, m.played_date,
               m.scheduled_date, m.competition_id, m.round_id,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo, c.season_id,
               cr.name AS round_name, cr.round_number, cr.deadline, $mm_opens_sel
        FROM matches m
        JOIN national_teams h ON h.id = m.home_national_team_id
        JOIN national_teams a ON a.id = m.away_national_team_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_national_team_id IN ($in) OR m.away_national_team_id IN ($in))
          AND m.status = 'played'
        ORDER BY m.played_date DESC, m.id DESC
        LIMIT 20
    ");
    $st->execute(array_merge($my_nt_ids, $my_nt_ids));
    foreach ($st->fetchAll() as $m) {
        $m['home_ptype'] = 'national_team'; $m['away_ptype'] = 'national_team';
        $m['mine_home'] = in_array((int)$m['home_id'], $my_nt_ids, true);
        $m['mine_away'] = in_array((int)$m['away_id'], $my_nt_ids, true);
        $recent[] = $m;
    }
}

// ── Матчи под ИО (исполняющим обязанности) ──
// Клубы/сборные, которые пользователь сейчас замещает; берём их матчи и
// оставляем только те, что реально покрыты назначением (контекст + окно).
require_once 'includes/io_helpers.php';
$io_cov = pm5_io_covered_entities($pdo, $user_id);
$io_club_ids = array_keys($io_cov['club_ids']);
$io_nt_ids   = array_keys($io_cov['nt_ids']);

$seen = array();
foreach ($pending as $m) $seen[(int)$m['id']] = true;
foreach ($recent as $m)  $seen[(int)$m['id']] = true;

$io_cols = "m.id, m.scheduled_date, m.status, m.competition_id, m.round_id,
            m.home_score, m.away_score, m.home_pen, m.away_pen, m.played_date,
            c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo, c.season_id,
            cr.name AS round_name, cr.round_number, cr.deadline, $mm_opens_sel";
$io_rows = array();

if ($io_club_ids) {
    $in = implode(',', array_fill(0, count($io_club_ids), '?'));
    $st = $pdo->prepare("
        SELECT $io_cols, h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id
        FROM matches m
        JOIN clubs h ON h.id = m.home_club_id
        JOIN clubs a ON a.id = m.away_club_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_club_id IN ($in) OR m.away_club_id IN ($in))
          AND m.status IN ('scheduled','technical_home','technical_away','technical_both','played')
    ");
    $st->execute(array_merge($io_club_ids, $io_club_ids));
    foreach ($st->fetchAll() as $m) { $m['home_ptype'] = 'club'; $m['away_ptype'] = 'club'; $io_rows[] = $m; }
}
if ($io_nt_ids) {
    $in = implode(',', array_fill(0, count($io_nt_ids), '?'));
    $st = $pdo->prepare("
        SELECT $io_cols, h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id
        FROM matches m
        JOIN national_teams h ON h.id = m.home_national_team_id
        JOIN national_teams a ON a.id = m.away_national_team_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_national_team_id IN ($in) OR m.away_national_team_id IN ($in))
          AND m.status IN ('scheduled','technical_home','technical_away','technical_both','played')
    ");
    $st->execute(array_merge($io_nt_ids, $io_nt_ids));
    foreach ($st->fetchAll() as $m) { $m['home_ptype'] = 'national_team'; $m['away_ptype'] = 'national_team'; $io_rows[] = $m; }
}

foreach ($io_rows as $m) {
    $mid = (int)$m['id'];
    if (isset($seen[$mid])) continue;
    $side = pm5_io_covered_side($pdo, $user_id, $mid); // проверка контекста + окна
    if ($side === null) continue;
    $seen[$mid] = true;
    $m['mine_home'] = ($side === 'home');
    $m['mine_away'] = ($side === 'away');
    $m['is_io'] = true;
    if ($m['status'] === 'played') $recent[] = $m; else $pending[] = $m;
}

usort($pending, 'mm_sort_pending');
usort($recent, 'mm_sort_recent');
$recent = array_slice($recent, 0, 10);

function mmh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function mm_round_label($name, $number) {
    $name = trim((string)$name);
    if ($name !== '') return $name;
    $n = (int)$number;
    return $n > 0 ? ('Тур ' . $n) : '';
}

/**
 * Дисквалифицированные на конкретный матч игроки, разбитые по сторонам
 * (только игроки участвующих в матче клубов/сборных).
 * @return array{home: array<int,array{name,reasons}>, away: array<...>}
 */
function mm_match_disqualified($pdo, $m) {
    $out = array('home' => array(), 'away' => array());
    try {
        $ctx = array(
            'id'             => (int)$m['id'],
            'competition_id' => (int)$m['competition_id'],
            'round_id'       => (int)$m['round_id'],
            'scheduled_date' => isset($m['scheduled_date']) ? $m['scheduled_date'] : null,
        );
        $disq = pm5_get_match_disqualified_players($pdo, $ctx); // pid => [bans]
        if (!$disq) return $out;

        $pids = array_map('intval', array_keys($disq));
        $ph = implode(',', array_fill(0, count($pids), '?'));
        $home_id = (int)$m['home_id'];
        $away_id = (int)$m['away_id'];

        if (isset($m['home_ptype']) && $m['home_ptype'] === 'national_team') {
            $sql = "SELECT p.id, p.name, s.national_team_id AS side
                    FROM national_team_squads s JOIN players p ON p.id = s.player_id
                    WHERE s.season_id = ? AND s.national_team_id IN (?, ?) AND p.id IN ($ph)";
            $st = $pdo->prepare($sql);
            $st->execute(array_merge(array((int)$m['season_id'], $home_id, $away_id), $pids));
        } else {
            $sql = "SELECT id, name, club_id AS side FROM players
                    WHERE club_id IN (?, ?) AND id IN ($ph)";
            $st = $pdo->prepare($sql);
            $st->execute(array_merge(array($home_id, $away_id), $pids));
        }

        foreach ($st->fetchAll() as $r) {
            $pid = (int)$r['id'];
            $reasons = array();
            if (isset($disq[$pid])) {
                foreach ($disq[$pid] as $b) $reasons[] = pm5_disq_reason_label($b);
                $reasons = array_values(array_unique($reasons));
            }
            $icons = isset($disq[$pid]) ? pm5_disq_icons_html($disq[$pid]) : '';
            $entry = array('name' => $r['name'], 'reasons' => $reasons, 'icons' => $icons);
            if ((int)$r['side'] === $home_id) $out['home'][] = $entry;
            else $out['away'][] = $entry;
        }
    } catch (Exception $e) {
        return array('home' => array(), 'away' => array());
    }
    return $out;
}

/**
 * Ссылка ВК тренера команды-соперника в матче.
 * @return string '' если у соперника нет привязанного VK.
 */
function mm_opponent_vk($pdo, $m) {
    $opp_id = !empty($m['mine_home']) ? (int)$m['away_id'] : (int)$m['home_id'];
    if ($opp_id <= 0) return '';
    try {
        // Если сторону соперника на этот матч ведёт ИО — пишем ему, а не
        // действующему тренеру (только для матчей, где он реально заменяет).
        if (function_exists('pm5_io_side_substitute')) {
            $opp_side = !empty($m['mine_home']) ? 'away' : 'home';
            $io_uid = pm5_io_side_substitute($pdo, (int)$m['id'], $opp_side);
            if ($io_uid) {
                $iv = $pdo->prepare("SELECT vk_url FROM users WHERE id = ?");
                $iv->execute(array($io_uid));
                $io_vk = trim((string)$iv->fetchColumn());
                if ($io_vk !== '') return $io_vk;
            }
        }

        if (isset($m['home_ptype']) && $m['home_ptype'] === 'national_team') {
            $st = $pdo->prepare("SELECT u.vk_url FROM national_teams nt JOIN users u ON u.id = nt.manager_id WHERE nt.id = ?");
            $st->execute(array($opp_id));
        } else {
            $st = $pdo->prepare("SELECT vk_url FROM users WHERE club_id = ? ORDER BY id LIMIT 1");
            $st->execute(array($opp_id));
        }
        $vk = (string)$st->fetchColumn();
        return trim($vk);
    } catch (Exception $e) {
        return '';
    }
}
/**
 * Превращает ссылку на профиль ВК в ссылку «написать сообщение» (диалог).
 * Используем домен мессенджера vk.me: он открывает диалог напрямую и для
 * числовых профилей (vk.me/idXXX), и для именных (vk.me/screen_name) — в
 * отличие от vk.com/write, который работает только с числовым id. Это важно
 * для ИО-тренеров, у которых часто именной адрес ВК.
 */
function mm_vk_write_url($vk_url) {
    $vk_url = trim((string)$vk_url);
    if ($vk_url === '') return $vk_url;
    // Достаём screen name / id из ссылки на профиль (vk.com/<name>, m.vk.com/<name>,
    // vk.ru/<name>, со схемой и без, с хвостовыми / ? #).
    if (preg_match('~(?:^|//|\.)vk\.(?:com|ru)/([^/?#]+)~i', $vk_url, $mt)) {
        $screen = $mt[1];
        // Нормализуем уже готовую write-ссылку vk.com/writeXXX → idXXX.
        if (preg_match('~^write(\d+)$~i', $screen, $w)) $screen = 'id' . $w[1];
        return 'https://vk.me/' . $screen;
    }
    return $vk_url;
}

/**
 * Текст сообщения сопернику для ВК: инфо о матче (турнир, клубы,
 * дисквалификации) + ссылка на матч. $mm_disq — результат mm_match_disqualified().
 */
function mm_vk_message($m, $round_label, $mm_disq, $link) {
    $lines = array();
    $lines[] = 'Привет! У нас с тобой тур, когда можешь сыграть?';

    $comp = trim((string)$m['comp_name']);
    if ($round_label !== '') $comp .= ' — ' . $round_label;
    $lines[] = 'Турнир: ' . $comp;
    $lines[] = 'Матч: ' . $m['home_name'] . ' — ' . $m['away_name'];

    $disq_lines = array();
    foreach (array('home', 'away') as $sd) {
        if (empty($mm_disq[$sd])) continue;
        $club = $m[$sd . '_name'];
        foreach ($mm_disq[$sd] as $pl) {
            $reason = !empty($pl['reasons']) ? implode(', ', $pl['reasons']) : 'дисквалификация';
            $disq_lines[] = '— ' . $pl['name'] . ' (' . $club . '): ' . $reason;
        }
    }
    if ($disq_lines) {
        $lines[] = 'Дисквалификации:';
        foreach ($disq_lines as $dl) $lines[] = $dl;
    } else {
        $lines[] = 'Дисквалифицированных нет';
    }
    $lines[] = $link;
    return implode("\n", $lines);
}

function mm_fmt_d($d) {
    if (!$d) return '';
    $ts = strtotime($d);
    return $ts ? date('d.m', $ts) : '';
}
function mm_week_range($from, $to) {
    $f = mm_fmt_d($from); $t = mm_fmt_d($to);
    if ($f === '' && $t === '') return '';
    if ($f === $t) return $f;
    return $f . ' – ' . $t;
}
function mm_week_of($pdo, $m) {
    static $cache = array();
    $mid = (int)$m['id'];
    if (array_key_exists($mid, $cache)) return $cache[$mid];
    $wk = null;
    try { $wk = pm5_get_match_game_week($pdo, $m); } catch (Exception $e) { $wk = null; }
    $cache[$mid] = $wk ? $wk : false;
    return $cache[$mid];
}
/**
 * Группирует матчи по игровым неделям (season_weeks). Не привязанные к
 * неделе — в группу «Дата не назначена» (всегда в конце).
 * @param bool $desc  true — недели по убыванию (для результатов).
 */
function mm_group_by_week($pdo, $matches, $desc = false) {
    $groups = array();
    foreach ($matches as $m) {
        $wk = mm_week_of($pdo, $m);
        if ($wk) {
            $key  = (int)$wk['season_id'] . '_' . (int)$wk['week_number'];
            $sort = (string)$wk['date_from'] . '_' . str_pad((string)(int)$wk['week_number'], 5, '0', STR_PAD_LEFT);
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'label'   => 'Игровая неделя ' . (int)$wk['week_number'],
                    'range'   => mm_week_range($wk['date_from'], $wk['date_to']),
                    'sort'    => $sort,
                    'matches' => array(),
                );
            }
            $groups[$key]['matches'][] = $m;
        } else {
            if (!isset($groups['none'])) {
                $groups['none'] = array('label' => 'Дата не назначена', 'range' => '', 'sort' => '', 'matches' => array());
            }
            $groups['none']['matches'][] = $m;
        }
    }
    $none = null;
    if (isset($groups['none'])) { $none = $groups['none']; unset($groups['none']); }
    uasort($groups, function ($a, $b) use ($desc) {
        $c = strcmp($a['sort'], $b['sort']);
        return $desc ? -$c : $c;
    });
    if ($none) $groups['none'] = $none;
    return $groups;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Мои матчи — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg-page:#05060a;--bg-glass:rgba(16,19,32,0.55);--bg-glass-strong:rgba(16,19,32,0.78);
  --border-subtle:rgba(255,255,255,0.06);--border-glow:rgba(181,255,59,0.25);
  --text-main:#f5f7ff;--text-muted:#8b90a0;--accent:#b5ff3b;--accent-soft:rgba(181,255,59,0.18);
  --danger:#ff5c5c;--shadow-card:0 8px 32px rgba(0,0,0,0.4);
  --radius-lg:18px;--radius-md:12px;--radius-sm:8px;--radius-pill:999px;
  --ease-out:cubic-bezier(0.22,1,0.36,1);
  --font-display:'Outfit',system-ui,sans-serif;--font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:var(--font-display);background:var(--bg-page);color:var(--text-main);min-height:100vh;-webkit-font-smoothing:antialiased;}
.ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden;}
.ambient::before{content:'';position:absolute;top:-30vh;left:-20vw;width:80vw;height:80vh;background:radial-gradient(ellipse,rgba(181,255,59,0.04)0%,transparent 70%);animation:drift 18s ease-in-out infinite alternate;}
@keyframes drift{0%{transform:translate(0,0)scale(1);}100%{transform:translate(60px,40px)scale(1.08);}}
.page{position:relative;z-index:2;min-height:100vh;}
.container{max-width:1040px;width:100%;margin:0 auto;padding:32px 24px 60px;animation:fadeUp .5s var(--ease-out) both;}
@keyframes fadeUp{from{opacity:0;transform:translateY(16px);}to{opacity:1;transform:translateY(0);}}
a{color:var(--text-main);text-decoration:none;transition:color .15s;}a:hover{color:var(--accent);}
h1{font-size:26px;font-weight:800;margin-bottom:6px;}
h2{font-size:18px;font-weight:700;margin-bottom:12px;}
.subtitle{color:var(--text-muted);font-size:14px;margin-bottom:24px;}
.card{background:var(--bg-glass-strong);border:1px solid var(--border-subtle);border-radius:var(--radius-lg);padding:24px;margin-bottom:20px;backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);box-shadow:var(--shadow-card);}

.badge{display:inline-flex;align-items:center;font-size:10px;padding:2px 8px;border-radius:var(--radius-pill);font-weight:700;letter-spacing:.03em;}
.badge-warn{background:rgba(255,200,50,0.12);color:#ffd866;}
.badge-tech{background:rgba(255,92,92,0.12);color:#ff8a8a;}
.badge-action{background:var(--accent-soft);color:var(--accent);}

.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:var(--radius-sm);font-weight:700;font-size:12px;border:1px solid var(--border-glow);background:var(--accent-soft);color:var(--accent);text-decoration:none;transition:all .15s;}
.btn:hover{background:rgba(181,255,59,0.25);color:var(--accent);}
.btn-danger{border-color:rgba(255,92,92,0.3);background:rgba(255,92,92,0.08);color:var(--danger);}
.btn-danger:hover{background:rgba(255,92,92,0.16);color:var(--danger);}
.btn-vk{border-color:rgba(0,119,255,0.4);background:rgba(0,119,255,0.12);color:#5aa9ff;cursor:pointer;}
.btn-vk:hover{background:rgba(0,119,255,0.22);color:#7fbcff;}
.btn-vk img{width:15px;height:15px;border-radius:3px;display:block;}

.mm-toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%) translateY(20px);background:var(--bg-glass-strong);border:1px solid var(--border-glow);color:var(--text-main);padding:12px 18px;border-radius:var(--radius-md);font-size:13px;font-weight:600;box-shadow:var(--shadow-card);opacity:0;pointer-events:none;transition:opacity .2s,transform .2s;z-index:200;backdrop-filter:blur(10px);max-width:90vw;text-align:center;}
.mm-toast.show{opacity:1;transform:translateX(-50%) translateY(0);}

.empty{color:var(--text-muted);font-size:14px;padding:14px;text-align:center;background:rgba(255,255,255,0.02);border:1px dashed var(--border-subtle);border-radius:var(--radius-md);}

/* Сетка недель в 2 столбца */
.mm-weeks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 22px;align-items:start;}
.mm-week-col{min-width:0;}
@media (max-width:760px){.mm-weeks{grid-template-columns:1fr;}}

/* Заголовок игровой недели */
.mm-week{display:flex;align-items:center;gap:12px;margin:18px 0 12px;}
.mm-week-col:first-child .mm-week,.mm-week-col:nth-child(2) .mm-week{margin-top:2px;}
.mm-week-chip{display:inline-flex;align-items:center;gap:8px;padding:6px 14px;border-radius:var(--radius-pill);background:var(--accent-soft);border:1px solid var(--border-glow);color:var(--accent);font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;white-space:nowrap;}
.mm-week-chip i{font-size:11px;}
.mm-week-dates{font-size:11px;font-weight:600;color:var(--text-muted);white-space:nowrap;font-family:var(--font-mono);}
.mm-week-rule{flex:1;height:1px;background:linear-gradient(90deg,var(--border-subtle),transparent);}

/* Карточка матча */
.mm-list{display:flex;flex-direction:column;gap:10px;}
.mm{background:rgba(255,255,255,0.025);border:1px solid var(--border-subtle);border-radius:var(--radius-md);overflow:hidden;transition:border-color .15s,transform .15s;}
.mm:hover{border-color:rgba(181,255,59,0.2);transform:translateY(-1px);}
.mm-mine{border-left:3px solid var(--accent);}
.mm-top{display:flex;align-items:center;gap:8px;padding:8px 14px;border-bottom:1px solid var(--border-subtle);background:rgba(255,255,255,0.015);font-size:11.5px;color:var(--text-muted);}
.mm-comp{display:inline-flex;align-items:center;gap:6px;font-weight:600;color:var(--text-main);min-width:0;flex-shrink:1;}
.mm-comp img{width:15px;height:15px;object-fit:contain;flex-shrink:0;}
.mm-comp .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.mm-round{color:var(--accent);font-weight:700;white-space:nowrap;flex-shrink:0;}
.mm-top-right{margin-left:auto;display:inline-flex;align-items:center;gap:8px;white-space:nowrap;flex-shrink:0;}
.mm-period{color:#ffd866;font-weight:600;}
.mm-date{font-family:var(--font-mono);}

.mm-body{display:grid;grid-template-columns:1fr auto 1fr;gap:12px;align-items:center;padding:14px;text-decoration:none;}
.mm-team{display:inline-flex;align-items:center;gap:9px;font-weight:600;font-size:15px;color:var(--text-main);min-width:0;}
.mm-team.home{justify-content:flex-end;text-align:right;}
.mm-team .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.mm-team img.mm-club-logo{width:26px;height:26px;object-fit:contain;flex-shrink:0;}
.mm-team.mine .nm{color:var(--accent);font-weight:700;}
.mm-score{font-family:var(--font-mono);font-weight:800;font-size:18px;letter-spacing:1px;min-width:66px;text-align:center;padding:6px 10px;border-radius:var(--radius-sm);background:rgba(0,0,0,0.28);border:1px solid var(--border-subtle);color:var(--text-main);white-space:nowrap;}
.mm-score.tech{color:var(--danger);font-size:13px;}
.mm-score.vs{color:var(--text-muted);font-size:13px;font-weight:700;letter-spacing:2px;}

.mm-foot{padding:0 14px 14px;display:flex;flex-direction:column;gap:10px;}
.mm-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:center;}
.mm-actions .btn{padding:0;width:48px;height:34px;justify-content:center;font-size:15px;}
.mm-actions .btn i{margin:0;}

/* Дисквалификации */
.mm-disq{padding:9px 12px;border-radius:var(--radius-sm);background:rgba(255,92,92,0.06);border:1px solid rgba(255,92,92,0.18);}
.mm-disq-title{display:flex;align-items:center;gap:6px;font-size:10.5px;font-weight:800;color:#ff8a8a;margin-bottom:5px;text-transform:uppercase;letter-spacing:.5px;}
.mm-disq-side{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:3px 0;font-size:12px;}
.mm-disq-team{color:#ff8a8a;font-weight:700;display:inline-flex;align-items:center;gap:5px;}
.mm-disq img.mm-club-logo{width:16px;height:16px;object-fit:contain;flex-shrink:0;vertical-align:middle;}
.mm-disq-player{color:var(--text-main);}
.mm-disq-reason{color:var(--text-muted);font-size:11px;}
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="container">

<h1><i class="fas fa-calendar-check" style="color:var(--accent);"></i> Мои матчи</h1>
<div class="subtitle">Матчи вашего клуба и сборной во всех соревнованиях</div>

<!-- Ожидают оформления -->
<div class="card">
    <h2><i class="fas fa-clock" style="color:#ffd866;"></i> Ожидают оформления (<?php echo count($pending); ?>)</h2>
    <?php if ($pending): ?>
    <div class="mm-weeks">
    <?php foreach (mm_group_by_week($pdo, $pending, false) as $grp): ?>
    <div class="mm-week-col">
    <div class="mm-week">
        <span class="mm-week-chip"><i class="far fa-calendar"></i> <?php echo mmh($grp['label']); ?></span>
        <?php if ($grp['range']): ?><span class="mm-week-dates"><?php echo mmh($grp['range']); ?></span><?php endif; ?>
        <span class="mm-week-rule"></span>
    </div>
    <div class="mm-list">
    <?php foreach ($grp['matches'] as $m):
        $is_tech = in_array($m['status'], array('technical_home','technical_away','technical_both'));
        $mine = (!empty($m['mine_home']) || !empty($m['mine_away']));
        $mm_logo = pm5_competition_logo_url(isset($m['comp_logo']) ? $m['comp_logo'] : null, isset($m['template_logo']) ? $m['template_logo'] : null);
        $p_round = mm_round_label($m['round_name'], $m['round_number']);
        $p_period = pm5_round_period(isset($m['opens_at']) ? $m['opens_at'] : null, $m['deadline']);
        $mm_disq = mm_match_disqualified($pdo, $m);
    ?>
    <div class="mm<?php echo $mine ? ' mm-mine' : ''; ?>">
        <div class="mm-top">
            <span class="mm-comp">
                <?php if ($mm_logo): ?><img src="<?php echo mmh($mm_logo); ?>" alt=""><?php endif; ?>
                <span class="nm"><?php echo mmh($m['comp_name']); ?></span>
            </span>
            <span class="mm-top-right">
                <?php if (!empty($m['is_io'])): ?><span class="badge" style="background:var(--accent-soft,rgba(181,255,59,.16));color:var(--accent,#b5ff3b);border:1px solid rgba(181,255,59,.3);">ИО</span><?php endif; ?>
                <?php if ($is_tech): ?><span class="badge badge-tech">ТП</span><?php endif; ?>
                <?php if ($p_round !== ''): ?><span class="mm-round"><?php echo mmh($p_round); ?></span><?php endif; ?>
            </span>
        </div>
        <a class="mm-body" href="match.php?id=<?php echo (int)$m['id']; ?>">
            <span class="mm-team home <?php echo !empty($m['mine_home']) ? 'mine' : ''; ?>">
                <span class="nm"><?php echo mmh($m['home_name']); ?></span>
                <?php echo mm_logo($pdo, $m['home_ptype'], $m['home_id']); ?>
            </span>
            <span class="mm-score <?php echo $is_tech ? 'tech' : 'vs'; ?>"><?php echo $is_tech ? 'ТП' : 'VS'; ?></span>
            <span class="mm-team away <?php echo !empty($m['mine_away']) ? 'mine' : ''; ?>">
                <?php echo mm_logo($pdo, $m['away_ptype'], $m['away_id']); ?>
                <span class="nm"><?php echo mmh($m['away_name']); ?></span>
            </span>
        </a>
        <div class="mm-foot">
            <?php if ($mm_disq['home'] || $mm_disq['away']): ?>
            <div class="mm-disq">
                <div class="mm-disq-title"><i class="fas fa-ban"></i> Дисквалифицированы на этот матч</div>
                <?php foreach (array('home', 'away') as $sd): ?>
                    <?php if ($mm_disq[$sd]):
                        $sd_id = (int)$m[$sd . '_id']; $sd_pt = $m[$sd . '_ptype']; $sd_name = $m[$sd . '_name']; ?>
                    <div class="mm-disq-side">
                        <span class="mm-disq-team"><?php echo mm_logo($pdo, $sd_pt, $sd_id, 16); ?> <?php echo mmh($sd_name); ?>:</span>
                        <?php foreach ($mm_disq[$sd] as $pl): ?>
                            <span class="mm-disq-player"><?php echo mmh($pl['name']); ?><?php if (!empty($pl['icons'])): ?> <span class="mm-disq-reason" title="<?php echo mmh(implode(', ', $pl['reasons'])); ?>"><?php echo $pl['icons']; ?></span><?php endif; ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="mm-actions">
                <a class="btn" href="match_submit.php?id=<?php echo (int)$m['id']; ?>" title="Оформить"><i class="fas fa-edit"></i></a>
                <?php if ($m['status'] === 'scheduled'): ?>
                <a class="btn btn-danger" href="match_notify.php?id=<?php echo (int)$m['id']; ?>" title="Проблемы с матчем"><i class="fas fa-triangle-exclamation"></i></a>
                <?php endif; ?>
                <?php $opp_vk = mm_opponent_vk($pdo, $m); ?>
                <?php if ($opp_vk !== ''): ?>
                <button type="button" class="btn btn-vk" title="Написать сопернику"
                        data-vk="<?php echo mmh(mm_vk_write_url($opp_vk)); ?>"
                        data-link="<?php echo mmh($mm_base . '/match.php?id=' . (int)$m['id']); ?>"
                        data-msg="<?php echo mmh(mm_vk_message($m, $p_round, $mm_disq, $mm_base . '/match.php?id=' . (int)$m['id'])); ?>"
                        onclick="mmWriteOpponent(this)">
                    <img src="uploads/logos/vk.png" alt="">
                </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty">Все матчи оформлены. Отлично!</div>
    <?php endif; ?>
</div>

<!-- Последние результаты -->
<div class="card">
    <h2><i class="fas fa-flag-checkered"></i> Последние результаты</h2>
    <?php if ($recent): ?>
    <div class="mm-weeks">
    <?php foreach (mm_group_by_week($pdo, $recent, true) as $grp): ?>
    <div class="mm-week-col">
    <div class="mm-week">
        <span class="mm-week-chip"><i class="far fa-calendar"></i> <?php echo mmh($grp['label']); ?></span>
        <?php if ($grp['range']): ?><span class="mm-week-dates"><?php echo mmh($grp['range']); ?></span><?php endif; ?>
        <span class="mm-week-rule"></span>
    </div>
    <div class="mm-list">
    <?php foreach ($grp['matches'] as $m):
        $score_text = intval($m['home_score']).':'.intval($m['away_score']);
        $is_tech = in_array($m['status'], array('technical_home','technical_away','technical_both'));
        $mine = (!empty($m['mine_home']) || !empty($m['mine_away']));
        $r_round = mm_round_label($m['round_name'], $m['round_number']);
        $mr_logo = pm5_competition_logo_url(isset($m['comp_logo']) ? $m['comp_logo'] : null, isset($m['template_logo']) ? $m['template_logo'] : null);
    ?>
    <div class="mm<?php echo $mine ? ' mm-mine' : ''; ?>">
        <div class="mm-top">
            <span class="mm-comp">
                <?php if ($mr_logo): ?><img src="<?php echo mmh($mr_logo); ?>" alt=""><?php endif; ?>
                <span class="nm"><?php echo mmh($m['comp_name']); ?></span>
            </span>
            <?php if ($r_round !== ''): ?><span class="mm-round"><?php echo mmh($r_round); ?></span><?php endif; ?>
            <span class="mm-top-right">
                <?php if (!empty($m['is_io'])): ?><span class="badge" style="background:var(--accent-soft,rgba(181,255,59,.16));color:var(--accent,#b5ff3b);border:1px solid rgba(181,255,59,.3);">ИО</span><?php endif; ?>
                <?php if ($is_tech): ?><span class="badge badge-tech">ТП</span><?php endif; ?>
                <?php if ($m['played_date']): ?><span class="mm-date"><?php echo mmh(substr($m['played_date'], 0, 10)); ?></span><?php endif; ?>
            </span>
        </div>
        <a class="mm-body" href="match.php?id=<?php echo (int)$m['id']; ?>">
            <span class="mm-team home <?php echo !empty($m['mine_home']) ? 'mine' : ''; ?>">
                <span class="nm"><?php echo mmh($m['home_name']); ?></span>
                <?php echo mm_logo($pdo, $m['home_ptype'], $m['home_id']); ?>
            </span>
            <span class="mm-score <?php echo $is_tech ? 'tech' : ''; ?>"><?php echo mmh($score_text); ?></span>
            <span class="mm-team away <?php echo !empty($m['mine_away']) ? 'mine' : ''; ?>">
                <?php echo mm_logo($pdo, $m['away_ptype'], $m['away_id']); ?>
                <span class="nm"><?php echo mmh($m['away_name']); ?></span>
            </span>
        </a>
        <?php if ($m['home_pen'] !== null): ?>
        <div style="text-align:center;padding:0 14px 10px;font-size:11px;color:var(--text-muted);font-family:var(--font-mono);margin-top:-4px;">серия пенальти <?php echo intval($m['home_pen']); ?>:<?php echo intval($m['away_pen']); ?></div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty">Сыгранных матчей пока нет.</div>
    <?php endif; ?>
</div>

<div style="text-align:center;">
    <a href="match_center.php" style="color:var(--text-muted);font-size:13px;">← Матч-центр</a>
</div>

</div>
</div>
<script>
function mmToast(text){
    var t = document.getElementById('mm-toast');
    if(!t){ t = document.createElement('div'); t.id='mm-toast'; t.className='mm-toast'; document.body.appendChild(t); }
    t.textContent = text;
    t.classList.add('show');
    clearTimeout(t._tm);
    t._tm = setTimeout(function(){ t.classList.remove('show'); }, 4500);
}
function mmWriteOpponent(btn){
    var vk   = btn.getAttribute('data-vk');
    var link = btn.getAttribute('data-link');
    var msg  = btn.getAttribute('data-msg') || ('Привет! У нас с тобой тур, когда можешь сыграть?\n' + link);
    var ok = false;
    // Синхронное копирование в буфер (надёжно работает в обработчике клика)
    try {
        var ta = document.createElement('textarea');
        ta.value = msg;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.focus(); ta.select();
        ok = document.execCommand('copy');
        document.body.removeChild(ta);
    } catch(e){}
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(msg).then(function(){ ok = true; }).catch(function(){});
    }
    window.open(vk, '_blank', 'noopener');
    mmToast(ok ? 'Сообщение скопировано — вставьте его в диалог ВК (Ctrl+V)'
               : 'Откройте диалог и напишите сопернику');
}
</script>
</body>
</html>
