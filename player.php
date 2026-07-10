<?php
// player.php
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/match_helpers.php';
require_once 'includes/flag_helpers.php';
require_once 'includes/check_transfer_window.php';

// Embed-режим: страница вставляется в iframe на других страницах (например lot.php).
// В этом режиме скрываем навигацию, шапку и блоки-действия (выкуп/аукцион/аренда),
// чтобы оставить только саму карточку игрока.
$is_embed = !empty($_GET['embed']);

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die("Неверный ID игрока");
}

$player_id = intval($_GET['id']);
$club_id   = intval($_SESSION['user']['club_id']);

// Получаем данные игрока
$res = mysql_query("SELECT * FROM players WHERE id=$player_id", $db);
if (!$res) die("Ошибка запроса: ".mysql_error($db));
$player = mysql_fetch_assoc($res);
if (!$player) die("Игрок не найден");

// Вызван ли игрок в сборную на активный сезон (для значка глобуса)
$is_called_up = false;
$cu_sid_res = mysql_query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1", $db);
$cu_sid = ($cu_sid_res && mysql_num_rows($cu_sid_res)) ? intval(mysql_result($cu_sid_res, 0)) : 0;
if ($cu_sid > 0) {
    $cu_res = @mysql_query("SELECT 1 FROM national_team_squads WHERE season_id = $cu_sid AND player_id = $player_id LIMIT 1", $db);
    $is_called_up = ($cu_res && mysql_num_rows($cu_res) > 0);
}

// Проверяем: игрок уже на аукционе?
$lot_res = mysql_query("SELECT * FROM transfer_listings WHERE player_id=$player_id AND active=1 LIMIT 1", $db);
$player_on_auction = ($lot_res && mysql_num_rows($lot_res) > 0);
$lot_data = $player_on_auction ? mysql_fetch_assoc($lot_res) : null;

$loan_res = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id=$player_id AND status='active' LIMIT 1", $db);
$player_on_loan_market = ($loan_res && mysql_num_rows($loan_res) > 0);

$active_loan_info = null;
$active_loan_res = mysql_query("
    SELECT tl.lender_club_id, lc.name AS lender_club_name, tl.end_window_id, tl.return_window_name,
           COALESCE(tw.name, tl.return_window_name) AS end_window_name
    FROM transfer_loans tl
    JOIN clubs lc ON lc.id = tl.lender_club_id
    LEFT JOIN transfer_windows tw ON tw.id = tl.end_window_id
    WHERE tl.player_id = $player_id AND tl.status = 'active'
    ORDER BY tl.id DESC
    LIMIT 1
", $db);
if ($active_loan_res && mysql_num_rows($active_loan_res) > 0) {
    $active_loan_info = mysql_fetch_assoc($active_loan_res);
}
$is_borrowed_from_another_club = ($active_loan_info && intval($active_loan_info['lender_club_id']) !== intval($club_id));

// Проверяем трансферное окно (считается активным до 23:59 последнего дня)
$window = pm5_get_current_window();
if ($window) {
    $window_res = mysql_query("SELECT * FROM transfer_windows WHERE id = " . intval($window['id']) . " LIMIT 1", $db);
    if ($window_res && mysql_num_rows($window_res) > 0) {
        $window = mysql_fetch_assoc($window_res);
    }
}
$window_id = $window ? $window['id'] : 0;
$buyout_deadline_ts = ($window && isset($window['start_time'])) ? (strtotime($window['start_time']) + 48 * 3600) : 0;
$is_buyout_period_active = ($buyout_deadline_ts > 0 && time() <= $buyout_deadline_ts);

// Период увольнений/отмены: 3 суток после закрытия ТО (как смена зарплат).
$release_period = pm5_release_period($db);
$is_release_period_active = $release_period['active'];

// Вычисляем сумму выкупа
$buyout_price = ceil($player['salary'] * 15);
$popup_message = isset($_GET['msg']) ? trim($_GET['msg']) : '';

// Проверка возможности выкупа
$can_buyout = false;
$buyout_reason = '';
if ($player['club_id'] != $club_id) {
    // Определяем фактического владельца (арендодатель или клуб)
    $eff_owner = ($active_loan_info && intval($active_loan_info['lender_club_id']) !== intval($club_id))
        ? intval($active_loan_info['lender_club_id']) : intval($player['club_id']);
    $owner_coach_res = mysql_query("SELECT id FROM users WHERE club_id = $eff_owner LIMIT 1", $db);
    $owner_has_coach = ($owner_coach_res && mysql_num_rows($owner_coach_res) > 0);

    if ($player_on_auction) {
        $buyout_reason = 'Игрок уже выставлен на аукцион другим клубом.';
    } elseif (!$owner_has_coach) {
        $buyout_reason = 'Нельзя выкупить игрока из клуба без тренера.';
    } else {
        $can_buyout = ($window_id > 0 && $is_buyout_period_active);
    }
}
$show_buyout_block = ($player['club_id'] != $club_id) && $is_buyout_period_active;
$buyout_lot_link = ($player_on_auction && $lot_data && isset($lot_data['id'])) ? ('lot.php?id=' . intval($lot_data['id'])) : '';

// Фото игрока
if (!empty($player['id_sofifa']) && strlen((string)$player['id_sofifa']) >= 4) {
    $sf_id = str_pad((string)$player['id_sofifa'], 6, '0', STR_PAD_LEFT);
    $cdn_url = "https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png";
    $photo_path = "draft.php?img=1&url=" . urlencode($cdn_url);
} elseif (file_exists("img/players/{$player['id']}.png")) {
    $photo_path = "img/players/{$player['id']}.png";
} else {
    $photo_path = "img/players/default.png";
}

// Клуб игрока
$club_res = mysql_query("SELECT id, name, league_id FROM clubs WHERE id=" . intval($player['club_id']), $db);
$player_club = ($club_res && mysql_num_rows($club_res) > 0) ? mysql_fetch_assoc($club_res) : null;

// Тренер клуба игрока
$player_manager = null;
if ($player_club) {
    $mgr_res = mysql_query("SELECT id, username FROM users WHERE club_id=" . intval($player_club['id']) . " LIMIT 1", $db);
    if ($mgr_res && mysql_num_rows($mgr_res) > 0) {
        $player_manager = mysql_fetch_assoc($mgr_res);
    }
}

function pm5_prepare_player_logo($club_id) {
    $club_id = intval($club_id);
    $source_path = "uploads/logos/{$club_id}.png";
    $default_path = "uploads/logos/default.png";

    if (!file_exists($source_path)) {
        return file_exists($default_path) ? $default_path : $source_path;
    }

    if (!function_exists('imagecreatefrompng') || !function_exists('imagepng')) {
        return $source_path;
    }

    $cache_dir = 'uploads/logos/normalized';
    if (!is_dir($cache_dir)) {
        @mkdir($cache_dir, 0775, true);
    }

    $cache_file = $cache_dir . '/' . $club_id . '.png';
    $source_mtime = intval(@filemtime($source_path));
    $cache_mtime = intval(@filemtime($cache_file));
    if ($cache_mtime >= $source_mtime && file_exists($cache_file)) {
        return $cache_file;
    }

    $image = @imagecreatefrompng($source_path);
    if (!$image) {
        return $source_path;
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $min_x = $width;
    $min_y = $height;
    $max_x = -1;
    $max_y = -1;

    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $rgba = imagecolorat($image, $x, $y);
            $alpha = ($rgba & 0x7F000000) >> 24;
            if ($alpha < 126) {
                if ($x < $min_x) { $min_x = $x; }
                if ($y < $min_y) { $min_y = $y; }
                if ($x > $max_x) { $max_x = $x; }
                if ($y > $max_y) { $max_y = $y; }
            }
        }
    }

    if ($max_x < 0 || $max_y < 0) {
        imagedestroy($image);
        return $source_path;
    }

    $crop_width = $max_x - $min_x + 1;
    $crop_height = $max_y - $min_y + 1;
    $cropped = imagecreatetruecolor($crop_width, $crop_height);
    if (!$cropped) {
        imagedestroy($image);
        return $source_path;
    }

    imagealphablending($cropped, false);
    imagesavealpha($cropped, true);
    $transparent = imagecolorallocatealpha($cropped, 0, 0, 0, 127);
    imagefill($cropped, 0, 0, $transparent);
    imagecopy($cropped, $image, 0, 0, $min_x, $min_y, $crop_width, $crop_height);

    $saved = @imagepng($cropped, $cache_file);
    imagedestroy($cropped);
    imagedestroy($image);

    return $saved ? $cache_file : $source_path;
}

// Логотип клуба
$club_logo_path = $player_club
    ? pm5_prepare_player_logo($player_club['id'])
    : 'uploads/logos/default.png';

// Позиции
function parse_positions_all($raw) {
    $parts = explode(',', $raw);
    $positions = array();
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p != '') $positions[] = $p;
    }
    return $positions;
}

$main_position = $player['position'];
$additional_positions = array();
if (!empty($player['positions_all'])) {
    $all_positions = parse_positions_all($player['positions_all']);
    $additional_positions = array_diff($all_positions, array($main_position));
}

function position_css_class($position) {
    $map = array(
        'GK'=>'pos-gk',
        'CWP'=>'pos-def','CBT'=>'pos-def','SB'=>'pos-def',
        'DMF'=>'pos-mid','WB'=>'pos-mid','CMF'=>'pos-mid','SMF'=>'pos-mid','AMF'=>'pos-mid',
        'WF'=>'pos-fwd','SS'=>'pos-fwd','CF'=>'pos-fwd'
    );
    return isset($map[$position]) ? $map[$position] : '';
}

// Скиллы и способности
$skills = array(
    'attack'=>'Attack','defence'=>'Defence','balance'=>'Balance','stamina'=>'Stamina',
    'speed'=>'Speed','acceleration'=>'Acceleration','response'=>'Response','agility'=>'Agility',
    'dribble_accuracy'=>'Dribble Accuracy','dribble_speed'=>'Dribble Speed',
    'short_pass_accuracy'=>'Short Pass Accuracy','short_pass_speed'=>'Short Pass Speed',
    'long_pass_accuracy'=>'Long Pass Accuracy','long_pass_speed'=>'Long Pass Speed',
    'shot_accuracy'=>'Shot Accuracy','shot_power'=>'Shot Power','shot_technique'=>'Shot Technique',
    'free_kick'=>'Free Kick Accuracy','curling'=>'Curling','header'=>'Header','jump'=>'Jump',
    'technique'=>'Technique','aggression'=>'Aggression','mentality'=>'Mentality',
    'gk_ability'=>'GK Ability','teamwork'=>'Teamwork'
);

$abilities = array(
    'dribbling'=>'Dribbling','tactical_dribble'=>'Tactical Dribble','positioning'=>'Positioning',
    'reaction'=>'Reaction','playmaking'=>'Playmaking','passing'=>'Passing','scoring'=>'Scoring',
    'one_on_one'=>'1-on-1 Scoring','post_player'=>'Post Player','lines'=>'Lines',
    'middle_shooting'=>'Middle Shooting','side'=>'Side','centre'=>'Centre',
    'penalties'=>'Penalties','one_touch_pass'=>'One-touch Pass','outside'=>'Outside',
    'marking'=>'Marking','sliding'=>'Sliding','covering'=>'Covering',
    'd_line_control'=>'D-Line Control','penalty_stopper'=>'Penalty Stopper',
    'one_on_one_stopper'=>'1-on-1 Stopper','long_throw'=>'Long Throw'
);

function clip99($v){
    $v = intval($v);
    if ($v < 1) return 1;
    if ($v > 99) return 99;
    return $v;
}

function skill_tier_class($v) {
    $v = intval($v);
    if ($v >= 95) return 'skill-tier-red';
    if ($v >= 90) return 'skill-tier-orange';
    if ($v >= 80) return 'skill-tier-yellow';
    if ($v >= 75) return 'skill-tier-green';
    return 'skill-tier-white';
}

// 6.4 — Матч-статистика игрока: общая + по клубам
$player_match_stats = pm5_get_player_season_stats($pdo, $player_id);

// Разбивка статистики по клубам И сборным (parity: события сборных тоже учитываются)
$player_club_stats_stmt = $pdo->prepare("
    SELECT subject_id, subject_name, kind, country, matches, goals, yellow_cards, red_cards, mvp, injury_light, injury_heavy
    FROM (
        SELECT me.club_id AS subject_id, c.name AS subject_name, 'club' AS kind, NULL AS country,
            COUNT(DISTINCT me.match_id) AS matches,
            SUM(CASE WHEN me.event_type = 'goal' THEN 1 ELSE 0 END) AS goals,
            SUM(CASE WHEN me.event_type = 'yellow_card' THEN 1 ELSE 0 END) AS yellow_cards,
            SUM(CASE WHEN me.event_type IN ('red_card','second_yellow') THEN 1 ELSE 0 END) AS red_cards,
            SUM(CASE WHEN me.event_type = 'mvp' THEN 1 ELSE 0 END) AS mvp,
            SUM(CASE WHEN me.event_type = 'injury_light' THEN 1 ELSE 0 END) AS injury_light,
            SUM(CASE WHEN me.event_type = 'injury_heavy' THEN 1 ELSE 0 END) AS injury_heavy
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN clubs c ON c.id = me.club_id
        WHERE me.player_id = ? AND m.status = 'played'
        GROUP BY me.club_id, c.name
        UNION ALL
        SELECT me.national_team_id AS subject_id, nt.name AS subject_name, 'national_team' AS kind, nt.country AS country,
            COUNT(DISTINCT me.match_id) AS matches,
            SUM(CASE WHEN me.event_type = 'goal' THEN 1 ELSE 0 END) AS goals,
            SUM(CASE WHEN me.event_type = 'yellow_card' THEN 1 ELSE 0 END) AS yellow_cards,
            SUM(CASE WHEN me.event_type IN ('red_card','second_yellow') THEN 1 ELSE 0 END) AS red_cards,
            SUM(CASE WHEN me.event_type = 'mvp' THEN 1 ELSE 0 END) AS mvp,
            SUM(CASE WHEN me.event_type = 'injury_light' THEN 1 ELSE 0 END) AS injury_light,
            SUM(CASE WHEN me.event_type = 'injury_heavy' THEN 1 ELSE 0 END) AS injury_heavy
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN national_teams nt ON nt.id = me.national_team_id
        WHERE me.player_id = ? AND m.status = 'played'
        GROUP BY me.national_team_id, nt.name
    ) u
    ORDER BY matches DESC
");
$player_club_stats_stmt->execute(array($player_id, $player_id));
$player_club_stats = $player_club_stats_stmt->fetchAll();

// 6.6 — История переходов игрока (аукционы/выкупы/драфты, обмены, аренды + возвраты)
$player_transfers = array();

$auct_stmt = $pdo->prepare("
    SELECT tl.id, tl.transfer_type, tl.is_buyout, tl.current_bid,
           tl.removed_at, tl.expires_at, tl.created_at,
           sc.id AS seller_club_id, sc.name AS seller_club_name,
           bc.id AS buyer_club_id, bc.name AS buyer_club_name,
           tw.name AS window_name
    FROM transfer_listings tl
    LEFT JOIN users su ON su.id = tl.seller_id
    LEFT JOIN clubs sc ON sc.id = su.club_id
    LEFT JOIN users bu ON bu.id = tl.current_bidder_id
    LEFT JOIN clubs bc ON bc.id = bu.club_id
    LEFT JOIN transfer_windows tw ON tw.id = tl.transfer_window_id
    WHERE tl.player_id = ?
      AND tl.active = 0
      AND tl.current_bid > 0
      AND tl.current_bidder_id IS NOT NULL
      AND (tl.transfer_type IS NULL OR tl.transfer_type NOT LIKE 'cancelled%')
");
$auct_stmt->execute(array($player_id));
foreach ($auct_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $type_label = 'Аукцион';
    if (intval($row['is_buyout']) === 1) {
        $type_label = 'Выкуп';
    } elseif (strpos((string)$row['transfer_type'], 'draft') === 0) {
        $type_label = 'Драфт';
    } elseif ((string)$row['transfer_type'] === 'released') {
        $type_label = 'Уволенный';
    }
    $event_time = !empty($row['removed_at']) ? $row['removed_at']
        : (!empty($row['expires_at']) ? $row['expires_at'] : $row['created_at']);
    $player_transfers[] = array(
        'time'           => $event_time,
        'window_name'    => $row['window_name'],
        'type'           => $type_label,
        'from_club_id'   => $row['seller_club_id'],
        'from_club_name' => $row['seller_club_name'],
        'to_club_id'     => $row['buyer_club_id'],
        'to_club_name'   => $row['buyer_club_name'],
        'amount'         => intval($row['current_bid']),
    );
}

$ex_stmt = $pdo->prepare("
    SELECT te.id, te.club_from_id, te.club_to_id, te.players_from, te.players_to,
           te.confirmed_at, te.created_at,
           cf.name AS club_from_name, ct.name AS club_to_name,
           tw.name AS window_name
    FROM transfer_exchanges te
    LEFT JOIN clubs cf ON cf.id = te.club_from_id
    LEFT JOIN clubs ct ON ct.id = te.club_to_id
    LEFT JOIN transfer_windows tw ON tw.id = te.transfer_window_id
    WHERE te.status = 'approved'
      AND (FIND_IN_SET(?, te.players_from) > 0 OR FIND_IN_SET(?, te.players_to) > 0)
");
$ex_stmt->execute(array($player_id, $player_id));
foreach ($ex_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $players_from = array_filter(array_map('intval', explode(',', (string)$row['players_from'])));
    $is_from_side = in_array(intval($player_id), $players_from, true);
    if ($is_from_side) {
        $from_id = $row['club_from_id']; $from_name = $row['club_from_name'];
        $to_id   = $row['club_to_id'];   $to_name   = $row['club_to_name'];
    } else {
        $from_id = $row['club_to_id'];   $from_name = $row['club_to_name'];
        $to_id   = $row['club_from_id']; $to_name   = $row['club_from_name'];
    }
    $event_time = !empty($row['confirmed_at']) ? $row['confirmed_at'] : $row['created_at'];
    $player_transfers[] = array(
        'time'           => $event_time,
        'window_name'    => $row['window_name'],
        'type'           => 'Обмен',
        'from_club_id'   => $from_id,
        'from_club_name' => $from_name,
        'to_club_id'     => $to_id,
        'to_club_name'   => $to_name,
        'amount'         => 0,
    );
}

$loans_stmt = $pdo->prepare("
    SELECT tl.id, tl.lender_club_id, tl.borrower_club_id, tl.compensation, tl.status,
           tl.started_at, tl.ended_at,
           lc.name AS lender_club_name, bc.name AS borrower_club_name,
           tws.name AS start_window_name, twe.name AS end_window_name
    FROM transfer_loans tl
    LEFT JOIN clubs lc ON lc.id = tl.lender_club_id
    LEFT JOIN clubs bc ON bc.id = tl.borrower_club_id
    LEFT JOIN transfer_windows tws ON tws.id = tl.start_window_id
    LEFT JOIN transfer_windows twe ON twe.id = tl.end_window_id
    WHERE tl.player_id = ?
");
$loans_stmt->execute(array($player_id));
foreach ($loans_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $player_transfers[] = array(
        'time'           => $row['started_at'],
        'window_name'    => $row['start_window_name'],
        'type'           => 'Аренда',
        'from_club_id'   => $row['lender_club_id'],
        'from_club_name' => $row['lender_club_name'],
        'to_club_id'     => $row['borrower_club_id'],
        'to_club_name'   => $row['borrower_club_name'],
        'amount'         => intval($row['compensation']),
    );
    if ($row['status'] === 'finished' && !empty($row['ended_at'])) {
        $player_transfers[] = array(
            'time'           => $row['ended_at'],
            'window_name'    => $row['end_window_name'],
            'type'           => 'Возврат из аренды',
            'from_club_id'   => $row['borrower_club_id'],
            'from_club_name' => $row['borrower_club_name'],
            'to_club_id'     => $row['lender_club_id'],
            'to_club_name'   => $row['lender_club_name'],
            'amount'         => 0,
        );
    }
}

usort($player_transfers, function($a, $b) {
    return strcmp((string)$b['time'], (string)$a['time']);
});
?>
<!DOCTYPE html>
<html lang="ru"<?php echo $is_embed ? ' class="player-embed-html"' : ''; ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($player['name']); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root {
  --bg-page: #05060a;
  --bg-glass-strong: rgba(16, 19, 32, 0.78);
  --border-subtle: rgba(255, 255, 255, 0.06);
  --border-glow: rgba(181, 255, 59, 0.25);
  --text-main: #f5f7ff;
  --text-muted: #8b90a0;
  --accent: #b5ff3b;
  --accent-soft: rgba(181, 255, 59, 0.18);
  --accent-glow: rgba(181, 255, 59, 0.08);
  --danger: #ff5c5c;
  --shadow-card: 0 8px 32px rgba(0, 0, 0, 0.4);
  --shadow-accent: 0 4px 30px rgba(181, 255, 59, 0.08);
  --radius-xl: 24px;
  --radius-lg: 18px;
  --radius-md: 12px;
  --radius-sm: 8px;
  --radius-pill: 999px;
  --ease-out: cubic-bezier(0.22, 1, 0.36, 1);
  --ease-spring: cubic-bezier(0.34, 1.56, 0.64, 1);
  --font-display: 'Outfit', system-ui, sans-serif;
  --font-mono: 'JetBrains Mono', monospace;
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; }
body {
  font-family: var(--font-display);
  background: var(--bg-page);
  color: var(--text-main);
  overflow-x: hidden;
  -webkit-font-smoothing: antialiased;
}

/* Ambient */
.ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
.ambient::before {
  content: '';
  position: absolute;
  top: -30vh; left: -20vw;
  width: 80vw; height: 80vh;
  background: radial-gradient(ellipse, rgba(181,255,59,0.04) 0%, transparent 70%);
  animation: drift 18s ease-in-out infinite alternate;
}
.ambient::after {
  content: '';
  position: absolute;
  bottom: -20vh; right: -15vw;
  width: 60vw; height: 60vh;
  background: radial-gradient(ellipse, rgba(16,19,32,0.7) 0%, transparent 70%);
  animation: drift 22s ease-in-out infinite alternate-reverse;
}
@keyframes drift {
  0% { transform: translate(0, 0) scale(1); }
  100% { transform: translate(60px, 40px) scale(1.08); }
}
.grain {
  position: fixed; inset: 0; z-index: 1; pointer-events: none; opacity: 0.025;
  background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size: 128px;
}

.page { position: relative; z-index: 2; min-height: 100vh; display: flex; flex-direction: column; }

/* Topbar */
.topbar {
  position: sticky; top: 0; z-index: 100;
  display: flex; align-items: center; justify-content: space-between;
  padding: 0 40px; height: 60px;
  backdrop-filter: blur(30px) saturate(1.4);
  -webkit-backdrop-filter: blur(30px) saturate(1.4);
  background: rgba(5, 6, 10, 0.7);
  border-bottom: 1px solid var(--border-subtle);
}
.logo {
  display: flex; align-items: center; gap: 10px;
  font-weight: 700; font-size: 15px;
  letter-spacing: 0.08em; text-transform: uppercase;
  color: var(--text-muted); transition: color 0.3s var(--ease-out);
}
.logo:hover { color: var(--text-main); }
.logo-mark {
  width: 28px; height: 28px; border-radius: 8px;
  background: linear-gradient(135deg, var(--accent), #78c81f);
  display: grid; place-items: center;
  font-size: 11px; font-weight: 800; color: #05060a;
  letter-spacing: -0.02em;
  box-shadow: 0 0 20px rgba(181,255,59,0.15);
}
.topbar-tag {
  font-family: var(--font-mono); font-size: 10px; font-weight: 500;
  color: var(--accent); padding: 3px 8px;
  border-radius: var(--radius-pill);
  border: 1px solid rgba(181,255,59,0.2);
  background: rgba(181,255,59,0.06);
  letter-spacing: 0.04em;
}

/* Main */
.main-layout {
  max-width: 1200px; width: 100%;
  margin: 0 auto; padding: 32px 24px 60px;
  animation: fadeUp 0.6s var(--ease-out) both;
}
@keyframes fadeUp {
  from { opacity: 0; transform: translateY(20px); }
  to { opacity: 1; transform: translateY(0); }
}

/* Player Layout */
.player-layout { display: flex; gap: 20px; align-items: flex-start; justify-content: center; }

/* LEFT */
.player-left {
  flex: 0 0 38%; max-width: 38%;
  display: flex; flex-direction: column; gap: 16px;
  position: sticky; top: 80px;
}

.card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px);
  -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  padding: 22px;
  box-shadow: var(--shadow-card);
  position: relative; overflow: hidden;
  transition: border-color 0.4s var(--ease-out);
}
.card::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent 0%, rgba(181,255,59,0.2) 50%, transparent 100%);
}
.card:hover { border-color: rgba(255,255,255,0.1); }

.photo-club-box { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 6px; }
.player-photo {
  width: 110px; height: 140px;
  border-radius: var(--radius-lg); object-fit: cover;
  background: linear-gradient(145deg, #1d2235, #0b0d18);
  border: 1px solid rgba(255,255,255,0.08);
  transition: transform 0.4s var(--ease-out), box-shadow 0.4s var(--ease-out);
}
.player-photo:hover { transform: scale(1.03); box-shadow: 0 8px 32px rgba(0,0,0,0.5); }
.club-logo-slot { width: 110px; height: 140px; display: flex; align-items: center; justify-content: center; }
.club-logo {
  max-width: 110px; max-height: 140px;
  border-radius: 0; object-fit: contain; object-position: left center;
  background: transparent; border: none;
}
.club-logo-empty {
  width: 96px; height: 96px;
  display: flex; align-items: center; justify-content: center;
  border-radius: 18px;
  background: rgba(255,255,255,0.04);
  border: 1px dashed rgba(255,255,255,0.12);
  color: rgba(255,255,255,0.25);
  font-size: 40px;
}
.club-number-box { display: flex; align-items: center; height: 140px; }
.club-number-box .cn-hash { font-size: 18px; font-weight: 700; color: rgba(143,163,199,0.55); margin-right: 1px; }
.club-number-box .cn-val { font-size: 44px; font-weight: 800; line-height: 1; color: rgba(182,255,59,0.95); text-shadow: 0 0 22px rgba(182,255,59,0.18); }

.player-info h2 {
  font-size: 22px; font-weight: 700;
  letter-spacing: -0.01em; margin-bottom: 14px; line-height: 1.2;
}

.player-meta-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 2px; }
.player-meta-item {
  padding: 8px 10px; border-radius: var(--radius-sm);
  font-size: 12px; color: var(--text-muted); line-height: 1.5;
  transition: background 0.25s var(--ease-out);
}
.player-meta-item:hover { background: rgba(255,255,255,0.03); }
.player-meta-item strong {
  display: block; font-weight: 500; font-size: 10px;
  text-transform: uppercase; letter-spacing: 0.08em;
  color: var(--accent); margin-bottom: 2px;
}

/* Position tags */
.player-badges-row { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
.pos-tag {
  display: inline-block; padding: 3px 9px;
  border-radius: var(--radius-pill);
  font-size: 11px; font-weight: 600;
  letter-spacing: 0.04em; line-height: 1.4;
}
.pos-gk  { background: rgba(255,159,67,0.12); border: 1px solid rgba(255,159,67,0.35); color: #ff9f43; }
.pos-def { background: rgba(96,165,250,0.12); border: 1px solid rgba(96,165,250,0.35); color: #60a5fa; }
.pos-mid { background: rgba(181,255,59,0.12); border: 1px solid rgba(181,255,59,0.35); color: #b5ff3b; }
.pos-fwd { background: rgba(255,92,92,0.12); border: 1px solid rgba(255,92,92,0.35); color: #ff5c5c; }
.pos-primary.pos-gk  { background: rgba(255,159,67,0.25); border-color: #ff9f43; box-shadow: 0 0 8px rgba(255,159,67,0.2); font-weight: 700; }
.pos-primary.pos-def { background: rgba(96,165,250,0.25); border-color: #60a5fa; box-shadow: 0 0 8px rgba(96,165,250,0.2); font-weight: 700; }
.pos-primary.pos-mid { background: rgba(181,255,59,0.25); border-color: #b5ff3b; box-shadow: 0 0 8px rgba(181,255,59,0.2); font-weight: 700; }
.pos-primary.pos-fwd { background: rgba(255,92,92,0.25); border-color: #ff5c5c; box-shadow: 0 0 8px rgba(255,92,92,0.2); font-weight: 700; }

/* Abilities */
.abilities-card {
  padding: 14px 16px; border-radius: var(--radius-lg);
  background: var(--accent-glow); border: 1px solid var(--border-glow);
  position: relative;
}
.abilities-card::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent, rgba(181,255,59,0.3), transparent);
}
.abilities-inline-list { display: flex; flex-wrap: wrap; gap: 6px; list-style: none; }
.abilities-inline-list li {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 5px 10px; border-radius: var(--radius-pill);
  border: 1px solid rgba(181,255,59,0.35);
  background: rgba(5,6,10,0.8);
  font-size: 11px; font-weight: 500; color: var(--text-main);
  transition: all 0.25s var(--ease-out); cursor: default;
}
.abilities-inline-list li span { color: var(--accent); font-size: 10px; }
.abilities-inline-list li:hover {
  background: rgba(181,255,59,0.12); border-color: rgba(181,255,59,0.6);
  transform: translateY(-2px); box-shadow: 0 4px 12px rgba(181,255,59,0.1);
}

/* Action cards */
.action-card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-lg);
  border: 1px solid var(--border-subtle);
  padding: 16px 18px; box-shadow: var(--shadow-card);
}
.action-card h3 {
  margin: 0 0 10px; font-size: 14px; font-weight: 600; color: var(--text-main);
}
.action-card p { margin: 0; font-size: 12px; color: var(--text-muted); line-height: 1.5; }
.action-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 8px; }

/* Inputs & buttons */
.pm5-input {
  padding: 10px 14px; border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03); color: var(--text-main);
  font-family: var(--font-display); font-size: 13px; outline: none;
  transition: border-color 0.3s, box-shadow 0.3s; width: 130px;
}
.pm5-input:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }

.pm5-btn-primary {
  padding: 10px 18px; border-radius: var(--radius-md); border: none;
  cursor: pointer; font-family: var(--font-display);
  font-size: 12px; font-weight: 700;
  letter-spacing: 0.08em; text-transform: uppercase;
  color: #05060a;
  background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 40%, #78c81f 100%);
  box-shadow: 0 4px 20px rgba(181,255,59,0.2);
  transition: transform 0.2s var(--ease-spring), box-shadow 0.3s var(--ease-out);
}
.pm5-btn-primary:hover { transform: scale(1.03); box-shadow: 0 6px 30px rgba(181,255,59,0.3); }
.pm5-btn-primary:active { transform: scale(0.98); }

.pm5-btn-secondary {
  padding: 10px 14px; border-radius: var(--radius-md);
  border: 1px solid rgba(255,255,255,0.08); background: rgba(3,5,12,0.7);
  color: var(--text-main); font-family: var(--font-display);
  font-size: 11px; font-weight: 600; letter-spacing: 0.06em;
  text-transform: uppercase; text-decoration: none; cursor: pointer;
  display: inline-flex; align-items: center; gap: 8px;
  transition: all 0.25s var(--ease-out);
}
.pm5-btn-secondary:hover {
  border-color: var(--border-glow); background: rgba(181,255,59,0.06);
  box-shadow: var(--shadow-accent); transform: translateY(-1px);
}

.pm5-btn-danger {
  padding: 10px 14px; border-radius: var(--radius-md);
  border: 1px solid rgba(255,92,92,0.3); background: rgba(255,92,92,0.08);
  color: var(--danger, #ff5c5c); font-family: var(--font-display);
  font-size: 11px; font-weight: 700; letter-spacing: 0.06em;
  text-transform: uppercase; text-decoration: none; cursor: pointer;
  display: inline-flex; align-items: center; gap: 8px;
  transition: all 0.25s var(--ease-out);
}
.pm5-btn-danger:hover {
  border-color: rgba(255,92,92,0.6); background: rgba(255,92,92,0.16);
  box-shadow: 0 4px 20px rgba(255,92,92,0.1); transform: translateY(-1px);
}

.pm5-link { color: var(--text-main); text-decoration: none; border-bottom: 1px solid transparent; transition: border-color 0.2s; }
.pm5-link:hover { border-bottom-color: rgba(181,255,59,0.55); }

/* RIGHT — STATS */
.player-right {
  flex: 0 1 460px; max-width: 460px; min-width: 0;
  display: flex; flex-direction: column; gap: 12px;
}
.player-right > .card {
  display: flex; flex-direction: column;
}
.stats-grid {
  display: flex; flex-direction: column; gap: 4px;
}

.skill-row {
  padding: 6px 12px; border-radius: var(--radius-sm);
  background: rgba(16,19,32,0.5);
  border: 1px solid rgba(255,255,255,0.03);
  display: grid; grid-template-columns: 1fr auto;
  align-items: center; gap: 10px;
  transition: all 0.3s var(--ease-out); cursor: default;
}
.skill-row:hover { background: rgba(16,19,32,0.85); border-color: rgba(181,255,59,0.2); transform: translateX(3px); }
.skill-name {
  font-size: 10px; font-weight: 500; text-transform: uppercase;
  letter-spacing: 0.07em; color: var(--text-muted);
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.skill-value {
  font-family: var(--font-mono); font-size: 12px; font-weight: 700;
  text-align: center; min-width: 36px;
  padding: 3px 9px; border-radius: var(--radius-pill);
  border: 1px solid transparent;
}

/* Skill tiers — цветная капсула значения (фон + рамка + цвет по тиру) */
.skill-tier-white .skill-value  { color: #c8cad0; background: rgba(200,202,208,0.12); border-color: rgba(200,202,208,0.22); }
.skill-tier-green .skill-value  { color: #6bd600; background: rgba(107,214,0,0.14);  border-color: rgba(107,214,0,0.30); }
.skill-tier-yellow .skill-value { color: #ffff00; background: rgba(255,255,0,0.12);  border-color: rgba(255,255,0,0.30); }
.skill-tier-orange .skill-value { color: #ff8c00; background: rgba(255,140,0,0.14);  border-color: rgba(255,140,0,0.32); }
.skill-tier-red .skill-value    { color: #ff0000; background: rgba(255,0,0,0.14);    border-color: rgba(255,0,0,0.32); }

@keyframes barGrow { from { width: 0% !important; } }

/* Action stack */
.action-stack { display: flex; flex-direction: column; gap: 10px; }

/* Share button */
.share-btn {
  border-color: rgba(181,255,59,0.15);
  background: rgba(181,255,59,0.04);
}
.share-btn:hover {
  border-color: rgba(181,255,59,0.4);
  background: rgba(181,255,59,0.1);
}

/* Responsive */
@media (max-width: 820px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 20px 14px 40px; }
  .player-layout { flex-direction: column; }
  .player-left { flex: 1 1 auto; max-width: 100%; position: static; }
  .player-right { flex: 1 1 auto; max-width: 100%; }
  .club-logo-slot { width: 110px; height: 140px; }
}

/* Player Stats compact block */
.pst-card-block { padding: 14px 16px; }
.pst-header {
  font-size: 12px; font-weight: 700; text-transform: uppercase;
  letter-spacing: 0.08em; color: var(--accent); margin-bottom: 10px;
}
.pst-header i { margin-right: 4px; }
.pst-club-row {
  padding: 6px 0;
  border-bottom: 1px solid rgba(255,255,255,0.04);
}
.pst-club-name {
  display: flex; align-items: center; gap: 6px;
  font-size: 12px; font-weight: 600; margin-bottom: 4px;
}
.pst-club-logo {
  width: 16px; height: 16px; object-fit: contain; border-radius: 2px;
}
.pst-total-row {
  padding-top: 8px; margin-top: 2px;
}
.pst-total-label {
  font-size: 11px; font-weight: 700; text-transform: uppercase;
  letter-spacing: 0.06em; color: var(--text-muted);
}
.pst-icons {
  display: flex; flex-wrap: wrap; gap: 6px;
}
.pst-item {
  display: inline-flex; align-items: center; gap: 3px;
  font-family: var(--font-mono); font-size: 12px; font-weight: 600;
  padding: 2px 7px; border-radius: var(--radius-pill);
  background: rgba(255,255,255,0.04);
  border: 1px solid rgba(255,255,255,0.06);
  cursor: default;
  transition: background 0.2s;
}
.pst-item:hover { background: rgba(255,255,255,0.08); }
.pst-item i { font-size: 10px; }

/* Transfer history */
.pth-row {
  display: grid;
  grid-template-columns: 80px 90px 1fr auto;
  gap: 8px;
  align-items: center;
  padding: 6px 0;
  border-bottom: 1px solid rgba(255,255,255,0.04);
  font-size: 12px;
}
.pth-row:last-child { border-bottom: none; }
.pth-window { color: var(--text-muted); font-family: var(--font-mono); font-size: 11px; }
.pth-type {
  display: inline-block;
  padding: 2px 8px;
  border-radius: var(--radius-pill);
  font-size: 11px;
  font-weight: 700;
  background: rgba(255,255,255,0.05);
  border: 1px solid rgba(255,255,255,0.08);
  text-align: center;
}
.pth-type.t-auction { color: #b5ff3b; border-color: rgba(181,255,59,0.35); background: rgba(181,255,59,0.10); }
.pth-type.t-buyout  { color: #ff9d3b; border-color: rgba(255,157,59,0.35);  background: rgba(255,157,59,0.10); }
.pth-type.t-draft   { color: #6fc7ff; border-color: rgba(111,199,255,0.35); background: rgba(111,199,255,0.10); }
.pth-type.t-exchange{ color: #c994ff; border-color: rgba(201,148,255,0.35); background: rgba(201,148,255,0.10); }
.pth-type.t-loan    { color: #ffd24a; border-color: rgba(255,210,74,0.35);  background: rgba(255,210,74,0.10); }
.pth-type.t-return  { color: #8b90a0; border-color: rgba(139,144,160,0.35); background: rgba(139,144,160,0.10); }
.pth-type.t-released{ color: #ff9f43; border-color: rgba(255,159,67,0.35);  background: rgba(255,159,67,0.10); }
.pth-clubs { display: flex; align-items: center; gap: 6px; color: var(--text-main); font-weight: 500; flex-wrap: wrap; }
.pth-clubs i { color: var(--text-muted); font-size: 10px; }
.pth-amount { font-family: var(--font-mono); font-size: 12px; font-weight: 700; color: var(--accent); white-space: nowrap; }
.pth-amount.zero { color: var(--text-muted); font-weight: 500; }
.pth-empty { padding: 10px 0; color: var(--text-muted); font-size: 12px; text-align: center; }
.pst-goals { color: var(--accent); border-color: rgba(181,255,59,0.2); }
.pst-goals i { color: var(--accent); }
.pst-assists { color: #60a5fa; border-color: rgba(96,165,250,0.2); }
.pst-assists i { color: #60a5fa; }
.pst-yc { color: #ffd866; border-color: rgba(255,216,102,0.2); }
.pst-rc { color: #ff5c5c; border-color: rgba(255,92,92,0.2); }
.pst-card { display: inline-block; width: 8px; height: 11px; border-radius: 1px; }
.pst-card-y { background: #ffd866; }
.pst-card-r { background: #ff5c5c; }
.pst-mvp { color: #ffaa00; border-color: rgba(255,170,0,0.2); }
.pst-mvp i { color: #ffaa00; }
.pst-inj { color: #ff9f43; border-color: rgba(255,159,67,0.2); }
.pst-injh { color: #ff5c5c; border-color: rgba(255,92,92,0.2); }
.pst-cross { font-size: 12px; font-weight: 900; line-height: 1; }
.pst-cross-y { color: #ffd866; }
.pst-cross-r { color: #ff5c5c; }
</style>
</head>

<body<?php echo $is_embed ? ' class="player-embed"' : ''; ?>>
<?php if (!$is_embed) require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">
  <?php if (!$is_embed): ?>
  <?php endif; ?>

  <main class="main-layout">
    <section class="player-layout">

      <!-- LEFT -->
      <aside class="player-left">
        <div class="card">
          <div class="photo-club-box">
            <img class="player-photo" src="<?php echo htmlspecialchars($photo_path); ?>" alt="Фото игрока">
            <div class="club-logo-slot">
              <?php if ($player_club): ?>
                <img class="club-logo" src="<?php echo htmlspecialchars($club_logo_path, ENT_QUOTES, 'UTF-8'); ?>" alt="Логотип клуба"
                     onerror="this.outerHTML='<div class=&quot;club-logo-empty&quot; title=&quot;Без клуба&quot;><i class=&quot;fa-solid fa-shield-halved&quot;></i></div>';">
              <?php else: ?>
                <div class="club-logo-empty" title="Без клуба"><i class="fa-solid fa-shield-halved"></i></div>
              <?php endif; ?>
            </div>
            <?php if ($player_club && intval($player['club_number']) > 0): ?>
              <div class="club-number-box" title="Номер в составе">
                <span class="cn-hash">#</span><span class="cn-val"><?php echo intval($player['club_number']); ?></span>
              </div>
            <?php endif; ?>
          </div>

          <div class="player-info">
            <h2><?php echo htmlspecialchars($player['name']); ?><?php if ($is_called_up): ?> <span class="pl-nt-badge" title="Вызван в сборную" style="color:var(--accent,#b5ff3b);font-size:0.7em;vertical-align:middle;margin-left:8px;"><i class="fa-solid fa-globe"></i></span><?php endif; ?></h2>

            <div class="player-meta-grid">
              <?php if($player_club): ?>
                <div class="player-meta-item">
                  <strong>Клуб</strong>
                  <a class="pm5-link" href="club.php?club_id=<?php echo intval($player_club['id']); ?>">
                    <?php echo htmlspecialchars($player_club['name']); ?>
                  </a>
                </div>
              <?php endif; ?>

              <div class="player-meta-item">
                <strong>Тренер</strong>
                <?php if($player_manager): ?>
                  <a class="pm5-link" href="profile.php?user_id=<?php echo intval($player_manager['id']); ?>">
                    <?php echo htmlspecialchars($player_manager['username']); ?>
                  </a>
                <?php else: ?>
                  —
                <?php endif; ?>
              </div>

              <div class="player-meta-item"><strong>Национальность</strong> <?php echo pm5_flag_html($player['nationality'], 'md'); ?></div>
              <div class="player-meta-item"><strong>Возраст</strong> <?php echo intval($player['age']); ?></div>
              <div class="player-meta-item"><strong>Рост</strong> <?php echo intval($player['height']); ?> см</div>
              <div class="player-meta-item"><strong>Вес</strong> <?php echo intval($player['weight']); ?> кг</div>
              <div class="player-meta-item"><strong>Нога/Сторона</strong> <?php echo htmlspecialchars($player['foot_side']) . (($player['pitch_side'] !== null && $player['pitch_side'] !== '') ? ' / ' . htmlspecialchars($player['pitch_side']) : ''); ?></div>
              <div class="player-meta-item"><strong>Травма</strong> <?php echo htmlspecialchars($player['injury']); ?></div>
              <div class="player-meta-item"><strong>WFA</strong> <?php echo intval($player['weak_foot_acc']); ?></div>
              <div class="player-meta-item"><strong>WFF</strong> <?php echo intval($player['weak_foot_freq']); ?></div>
              <div class="player-meta-item"><strong>Condition</strong> <?php echo intval($player['condition']); ?></div>
              <div class="player-meta-item"><strong>Consistency</strong> <?php echo intval($player['consistency']); ?></div>
              <div class="player-meta-item"><strong>Зарплата</strong> <?php echo pm5_format_salary($player['salary']); ?></div>
              <div class="player-meta-item"><strong>Выкуп</strong> <?php echo pm5_format_salary($player['salary']*15); ?></div>
            </div>

            <div class="player-badges-row">
              <?php
                $all_positions = array_merge(array($main_position), $additional_positions);
                foreach($all_positions as $idx => $pos):
                  $pos_cls = position_css_class($pos);
                  $is_main = ($idx === 0);
              ?>
                <span class="pos-tag <?php echo $pos_cls; ?><?php echo $is_main ? ' pos-primary' : ''; ?>">
                  <?php echo htmlspecialchars(pm5_display_position($pos)); ?>
                </span>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <?php
          $has_abilities = false;
          foreach ($abilities as $ab_key => $ab_label) {
              if (!empty($player[$ab_key])) { $has_abilities = true; break; }
          }
        ?>
        <?php if ($has_abilities): ?>
        <div class="abilities-card">
          <ul class="abilities-inline-list">
            <?php foreach($abilities as $key => $label): ?>
              <?php if (!empty($player[$key])): ?>
                <li><span>★</span> <?php echo htmlspecialchars($label); ?></li>
              <?php endif; ?>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php endif; ?>

        <?php
        function render_stat_icons($s) {
            $parts = array();
            $parts[] = '<span class="pst-item pst-goals" title="Голы"><i class="fas fa-futbol"></i> ' . (int)$s['goals'] . '</span>';
            $parts[] = '<span class="pst-item pst-yc" title="ЖК"><span class="pst-card pst-card-y"></span>' . (int)$s['yellow_cards'] . '</span>';
            $parts[] = '<span class="pst-item pst-rc" title="КК"><span class="pst-card pst-card-r"></span>' . (int)$s['red_cards'] . '</span>';
            $parts[] = '<span class="pst-item pst-inj" title="Лёгкие травмы"><span class="pst-cross pst-cross-y">✚</span>' . (int)$s['injury_light'] . '</span>';
            $parts[] = '<span class="pst-item pst-injh" title="Тяжёлые травмы"><span class="pst-cross pst-cross-r">✚</span>' . (int)$s['injury_heavy'] . '</span>';
            $parts[] = '<span class="pst-item pst-mvp" title="MVP"><i class="fas fa-star"></i> ' . (int)$s['mvp'] . '</span>';
            return implode('', $parts);
        }
        ?>
        <div class="card pst-card-block">
          <div class="pst-header"><i class="fas fa-chart-line"></i> Статистика</div>

          <?php if (count($player_club_stats) > 1): ?>
          <?php foreach ($player_club_stats as $cs): ?>
          <div class="pst-club-row">
            <div class="pst-club-name">
              <?php if ($cs['kind'] === 'national_team'): ?>
                <span class="pst-club-logo" style="display:inline-flex;align-items:center;justify-content:center;"><?php echo pm5_flag_html($cs['country'], 'sm'); ?></span>
                <a href="national_team.php?id=<?php echo intval($cs['subject_id']); ?>" class="pm5-link"><?php echo htmlspecialchars($cs['subject_name']); ?></a>
              <?php else: ?>
                <img class="pst-club-logo" src="<?php echo htmlspecialchars(pm5_prepare_player_logo(intval($cs['subject_id']))); ?>" alt="">
                <a href="club.php?club_id=<?php echo intval($cs['subject_id']); ?>" class="pm5-link"><?php echo htmlspecialchars($cs['subject_name']); ?></a>
              <?php endif; ?>
            </div>
            <div class="pst-icons"><?php echo render_stat_icons($cs); ?></div>
          </div>
          <?php endforeach; ?>
          <div class="pst-total-row">
            <div class="pst-club-name"><span class="pst-total-label">Всего</span></div>
            <div class="pst-icons"><?php echo render_stat_icons($player_match_stats); ?></div>
          </div>
          <?php else: ?>
          <div class="pst-icons" style="padding:4px 0;"><?php echo render_stat_icons($player_match_stats); ?></div>
          <?php endif; ?>
        </div>

        <div class="card pst-card-block">
          <div class="pst-header"><i class="fas fa-right-left"></i> История переходов</div>
          <?php if (empty($player_transfers)): ?>
            <div class="pth-empty">Переходов нет</div>
          <?php else: ?>
            <?php foreach ($player_transfers as $tr):
                $type_class = 't-auction';
                if ($tr['type'] === 'Выкуп') { $type_class = 't-buyout'; }
                elseif ($tr['type'] === 'Драфт') { $type_class = 't-draft'; }
                elseif ($tr['type'] === 'Обмен') { $type_class = 't-exchange'; }
                elseif ($tr['type'] === 'Аренда') { $type_class = 't-loan'; }
                elseif ($tr['type'] === 'Возврат из аренды') { $type_class = 't-return'; }
                elseif ($tr['type'] === 'Уволенный') { $type_class = 't-released'; }
                $window_label = !empty($tr['window_name']) ? $tr['window_name'] : '—';
            ?>
            <div class="pth-row">
              <div class="pth-window"><?php echo htmlspecialchars($window_label); ?></div>
              <div><span class="pth-type <?php echo $type_class; ?>"><?php echo htmlspecialchars($tr['type']); ?></span></div>
              <div class="pth-clubs">
                <?php if (!empty($tr['from_club_id'])): ?>
                  <a class="pm5-link" href="club.php?club_id=<?php echo intval($tr['from_club_id']); ?>"><?php echo htmlspecialchars($tr['from_club_name']); ?></a>
                <?php else: ?>
                  <span><?php echo htmlspecialchars(!empty($tr['from_club_name']) ? $tr['from_club_name'] : '—'); ?></span>
                <?php endif; ?>
                <i class="fas fa-arrow-right"></i>
                <?php if (!empty($tr['to_club_id'])): ?>
                  <a class="pm5-link" href="club.php?club_id=<?php echo intval($tr['to_club_id']); ?>"><?php echo htmlspecialchars($tr['to_club_name']); ?></a>
                <?php else: ?>
                  <span><?php echo htmlspecialchars(!empty($tr['to_club_name']) ? $tr['to_club_name'] : '—'); ?></span>
                <?php endif; ?>
              </div>
              <div class="pth-amount <?php echo intval($tr['amount']) > 0 ? '' : 'zero'; ?>">
                <?php echo intval($tr['amount']) > 0 ? (pm5_format_millions(intval($tr['amount'])) . ' млн') : '—'; ?>
              </div>
            </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>

        <?php if (!$is_embed): ?>
        <div class="action-card">
          <div class="action-row" style="margin-top:0;">
            <a class="pm5-btn-secondary" href="club.php?club_id=<?php echo $player_club ? intval($player_club['id']) : intval($player['club_id']); ?>">
              <i class="fa-solid fa-arrow-left"></i> Назад к составу
            </a>
            <?php if($player_club && !empty($player_club['league_id'])): ?>
              <a class="pm5-btn-secondary" href="league.php?id=<?php echo intval($player_club['league_id']); ?>">
                <i class="fa-solid fa-trophy"></i> Лига
              </a>
            <?php endif; ?>
            <button id="sharePlayerBtn" class="pm5-btn-secondary share-btn" onclick="sharePlayer()">
              <i class="fa-solid fa-share-nodes"></i> Share Player
            </button>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($active_loan_info): ?>
        <div style="font-size:13px; color:var(--text-muted); line-height:1.5; padding: 0 4px;">
          В аренде из
          <a class="pm5-link" href="club.php?club_id=<?php echo intval($active_loan_info['lender_club_id']); ?>"><?php echo htmlspecialchars($active_loan_info['lender_club_name']); ?></a>
          до ТО <?php echo htmlspecialchars(!empty($active_loan_info['end_window_name']) ? $active_loan_info['end_window_name'] : ('#' . intval($active_loan_info['end_window_id']))); ?>
        </div>
        <?php endif; ?>

      </aside>

      <!-- RIGHT -->
      <section class="player-right">
        <div class="card" style="padding: 16px;">
          <div class="stats-grid">
            <?php $skill_idx = 0; foreach ($skills as $key => $label): ?>
              <?php if (isset($player[$key])): $val = clip99($player[$key]); ?>
                <div class="skill-row <?php echo skill_tier_class($val); ?>" style="animation: fadeUp 0.3s var(--ease-out) <?php echo (0.02 * $skill_idx); ?>s both;">
                  <span class="skill-name"><?php echo htmlspecialchars($label); ?></span>
                  <span class="skill-value"><?php echo $val; ?></span>
                </div>
              <?php $skill_idx++; endif; ?>
            <?php endforeach; ?>
          </div>
        </div>

        <?php if (!$is_embed): ?>
        <div class="action-stack">
          <?php if ($show_buyout_block): ?>
          <div class="action-card">
            <h3>Выкуп</h3>
            <?php if ($can_buyout): ?>
              <form action="initiate_buyout.php" method="post">
                <input type="hidden" name="player_id" value="<?php echo $player_id; ?>">
                <p><strong style="color:var(--text-main); font-weight:600;">Сумма:</strong> <?php echo pm5_format_salary($buyout_price); ?> €</p>
                <div class="action-row">
                  <input class="pm5-input" type="number" name="bid_step_million" min="1" max="5" step="1" required placeholder="Шаг (1–5)" data-default="1">
                  <button class="pm5-btn-primary" type="submit">Выкупить</button>
                </div>
              </form>
            <?php else: ?>
              <p>
                <?php if ($player_on_auction && $buyout_lot_link): ?>
                  Игрок уже выставлен на аукцион. <a href="<?php echo htmlspecialchars($buyout_lot_link); ?>" class="pm5-link">Открыть лот</a>
                <?php else: ?>
                  <?php echo htmlspecialchars($buyout_reason ? $buyout_reason : 'Выкуп невозможен — трансферное окно закрыто.'); ?>
                <?php endif; ?>
              </p>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <?php if ($player['club_id'] == $club_id): ?>
          <div class="action-card">
            <h3>Аукцион</h3>
            <?php if ($is_borrowed_from_another_club): ?>
              <p>Нельзя выставить на аукцион арендованного игрока.</p>
            <?php elseif (!$player_on_auction): ?>
              <form method="post" action="transfer_list_player.php">
                <input type="hidden" name="player_id" value="<?php echo $player_id; ?>">
                <div class="action-row" style="gap:8px;">
                  <input class="pm5-input" type="number" name="start_price" step="0.5" min="0.5" required placeholder="Старт (млн)" data-default="<?php echo pm5_format_millions_precise(pm5_round_salary($player['salary']*15)); ?>">
                  <input class="pm5-input" type="number" name="bid_step_million" step="1" min="1" max="5" required placeholder="Шаг (1–5)" data-default="1">
                  <button class="pm5-btn-primary" type="submit">Выставить</button>
                </div>
              </form>
            <?php else: ?>
              <p>Игрок уже выставлен на аукцион.</p>
            <?php endif; ?>
          </div>

          <div class="action-card">
            <h3>Аренда</h3>
            <?php if ($is_borrowed_from_another_club): ?>
              <p>Нельзя выставить в аренду арендованного игрока.</p>
            <?php elseif ($is_buyout_period_active): ?>
              <p>Аренды откроются после закрытия выкупов (через 48 часов от начала ТО).</p>
            <?php elseif (!$player_on_loan_market): ?>
              <form method="post" action="loan_list_player.php">
                <input type="hidden" name="player_id" value="<?php echo $player_id; ?>">
                <div class="action-row" style="gap:8px;">
                  <input class="pm5-input" type="number" name="start_price" step="0.5" min="0" max="5" required placeholder="Компенсация (0-5 млн)" data-default="0">
                  <button class="pm5-btn-primary" type="submit">Выставить в аренду</button>
                </div>
                <p style="margin-top:8px; font-size:11px;">Срок аренды: 1 сезон (2 ТО), зарплата не меняется.</p>
              </form>
            <?php else: ?>
              <p>Игрок уже выставлен в аренду.</p>
            <?php endif; ?>
          </div>

          <div class="action-card">
            <h3>Увольнение</h3>
            <?php if ($player_on_auction): ?>
              <p>Сначала снимите игрока с аукциона.</p>
            <?php elseif ($player_on_loan_market || $active_loan_info): ?>
              <p>Нельзя уволить игрока, пока он участвует в аренде.</p>
            <?php elseif (!$is_release_period_active): ?>
              <p>Уволить игрока можно только в течение 3 суток после закрытия ТО.</p>
            <?php else: ?>
              <p>Игрок покинет клуб и станет свободным агентом («Уволенные»). На следующих ТО его смогут подписать другие клубы.</p>
              <p style="font-size:11px;opacity:.75;">Передумать можно до <?php echo htmlspecialchars(date('d.m.Y H:i', $release_period['deadline'])); ?> — увольнение отменяется в разделе «Уволенные».</p>
              <form method="post" action="release_player.php" onsubmit="return confirm('Уволить игрока? Он покинет клуб и станет свободным агентом.');">
                <input type="hidden" name="player_id" value="<?php echo $player_id; ?>">
                <div class="action-row">
                  <button class="pm5-btn-danger" type="submit">Уволить</button>
                </div>
              </form>
            <?php endif; ?>
          </div>
          <?php endif; ?>

        </div>
        <?php endif; ?>


      </section>

    </section>
  </main>
</div>

<script>
(function(){
  var popupMessage = <?php echo json_encode($popup_message); ?>;
  if (popupMessage) {
    alert(popupMessage);
    var cleanUrl = window.location.pathname + '?id=' + <?php echo intval($player_id); ?>;
    window.history.replaceState({}, document.title, cleanUrl);
  }
})();

async function sharePlayer() {
  var btn = document.getElementById('sharePlayerBtn');
  var origText = btn.innerHTML;
  btn.textContent = 'Capturing…';
  btn.disabled = true;

  try {
    var nameEl = document.querySelector('.player-info h2');
    var metaItems = document.querySelectorAll('.player-meta-item');
    var abilityItems = document.querySelectorAll('.abilities-inline-list li');
    var skillRows = document.querySelectorAll('.skill-row');
    var photoEl = document.querySelector('.player-photo');
    var clubEl = document.querySelector('.club-logo');

    function loadImg(src) {
      return new Promise(function(resolve) {
        if (!src) { resolve(null); return; }
        var img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = function() { resolve(img); };
        img.onerror = function() { resolve(null); };
        img.src = src;
      });
    }

    var photoImg = await loadImg(photoEl ? photoEl.src : '');
    var clubImg = await loadImg(clubEl ? clubEl.src : '');

    // Флаг национальности — отдельная картинка (SVG с flag-icons).
    var flagEl = document.querySelector('.player-meta-item img.pm5-flag')
              || document.querySelector('.player-meta-item img');
    var flagImg = await loadImg(flagEl ? flagEl.src : '');

    // Текст мета-поля без содержимого <style>/<script> (иначе в кадр
    // попадает CSS, который pm5_flag_html инлайнит перед первым флагом).
    function metaText(item, labelEl) {
      var clone = item.cloneNode(true);
      var junk = clone.querySelectorAll('style, script');
      for (var k = 0; k < junk.length; k++) junk[k].parentNode.removeChild(junk[k]);
      var t = clone.textContent || '';
      if (labelEl) t = t.replace(labelEl.textContent, '');
      return t.trim();
    }

    var S = 2;
    var PAD = 28;
    var LEFT_W = 340;
    var GAP = 20;
    var SKILL_ROW_H = 28;
    var SKILL_GAP = 3;

    var skills = [];
    skillRows.forEach(function(row) {
      var nameSpan = row.querySelector('.skill-name');
      var valSpan = row.querySelector('.skill-value');
      if (nameSpan && valSpan) {
        skills.push({ name: nameSpan.textContent, val: parseInt(valSpan.textContent, 10) || 0 });
      }
    });

    var RIGHT_W = 420;
    var skillsH = skills.length * (SKILL_ROW_H + SKILL_GAP);
    var metaRows = Math.ceil(metaItems.length / 2);
    var leftContentH = 150 + 10 + (metaRows * 28) + 20 + 40 + 20 + 36;
    var totalH = Math.max(leftContentH, skillsH) + PAD * 2 + 20;
    var totalW = PAD + LEFT_W + GAP + RIGHT_W + PAD;

    var canvas = document.createElement('canvas');
    canvas.width = totalW * S;
    canvas.height = totalH * S;
    var ctx = canvas.getContext('2d');
    ctx.scale(S, S);

    function roundRect(x, y, w, h, r) {
      ctx.beginPath();
      ctx.moveTo(x + r, y);
      ctx.lineTo(x + w - r, y);
      ctx.quadraticCurveTo(x + w, y, x + w, y + r);
      ctx.lineTo(x + w, y + h - r);
      ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
      ctx.lineTo(x + r, y + h);
      ctx.quadraticCurveTo(x, y + h, x, y + h - r);
      ctx.lineTo(x, y + r);
      ctx.quadraticCurveTo(x, y, x + r, y);
      ctx.closePath();
    }

    function tierColor(v) {
      if (v >= 95) return '#ff0000';
      if (v >= 90) return '#ff8c00';
      if (v >= 80) return '#ffff00';
      if (v >= 75) return '#6bd600';
      return '#c8cad0';
    }

    // Background
    ctx.fillStyle = '#05060a';
    ctx.fillRect(0, 0, totalW, totalH);

    // ---- LEFT PANEL ----
    var lx = PAD;
    var ly = PAD;

    roundRect(lx, ly, LEFT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    var grad = ctx.createLinearGradient(lx, ly, lx + LEFT_W, ly);
    grad.addColorStop(0, 'transparent');
    grad.addColorStop(0.5, 'rgba(181,255,59,0.2)');
    grad.addColorStop(1, 'transparent');
    ctx.strokeStyle = grad;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(lx + 18, ly + 0.5);
    ctx.lineTo(lx + LEFT_W - 18, ly + 0.5);
    ctx.stroke();

    var cx = lx + 18;
    var cy = ly + 18;

    var imgW = 100, imgH = 130, imgR = 12;
    if (photoImg) {
      ctx.save();
      roundRect(cx, cy, imgW, imgH, imgR);
      ctx.clip();
      ctx.drawImage(photoImg, cx, cy, imgW, imgH);
      ctx.restore();
    } else {
      roundRect(cx, cy, imgW, imgH, imgR);
      ctx.fillStyle = '#1a1e32';
      ctx.fill();
    }
    roundRect(cx, cy, imgW, imgH, imgR);
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    if (clubImg) {
      ctx.save();
      roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
      ctx.clip();
      ctx.drawImage(clubImg, cx + imgW + 12, cy, imgW, imgH);
      ctx.restore();
    } else {
      roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
      ctx.fillStyle = '#1a1e32';
      ctx.fill();
    }
    roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    cy += imgH + 16;

    ctx.fillStyle = '#f5f7ff';
    ctx.font = '600 18px Outfit, system-ui, sans-serif';
    ctx.fillText(nameEl ? nameEl.textContent : '', cx, cy + 14);
    cy += 30;

    var metaColW = (LEFT_W - 36) / 2;
    metaItems.forEach(function(item, i) {
      var col = i % 2;
      var row = Math.floor(i / 2);
      var mx = cx + col * metaColW;
      var my = cy + row * 28;

      var label = item.querySelector('strong');

      ctx.fillStyle = '#b5ff3b';
      ctx.font = '500 8px Outfit, system-ui, sans-serif';
      ctx.fillText((label ? label.textContent : '').toUpperCase(), mx, my + 8);

      ctx.fillStyle = '#8b90a0';
      ctx.font = '400 11px Outfit, system-ui, sans-serif';

      var imgInItem = item.querySelector('img');
      if (imgInItem) {
        var cname = imgInItem.getAttribute('title') || imgInItem.getAttribute('alt') || '';
        if (flagImg) {
          var fw = 20, fh = 15; // соотношение флага 4:3
          ctx.drawImage(flagImg, mx, my + 11, fw, fh);
          if (cname) ctx.fillText(cname, mx + fw + 6, my + 22);
        } else {
          // флаг не загрузился — показываем название страны текстом
          ctx.fillText(cname, mx, my + 22);
        }
      } else {
        ctx.fillText(metaText(item, label), mx, my + 22);
      }
    });

    cy += Math.ceil(metaItems.length / 2) * 28 + 12;

    if (abilityItems.length > 0) {
      var ax = cx;
      var ay = cy;
      var maxAx = lx + LEFT_W - 18;
      abilityItems.forEach(function(li) {
        var txt = li.textContent.trim();
        ctx.font = '500 10px Outfit, system-ui, sans-serif';
        var tw = ctx.measureText(txt).width + 16;
        if (ax + tw > maxAx) { ax = cx; ay += 22; }

        roundRect(ax, ay, tw, 20, 10);
        ctx.fillStyle = 'rgba(5,6,10,0.9)';
        ctx.fill();
        ctx.strokeStyle = 'rgba(181,255,59,0.4)';
        ctx.lineWidth = 1;
        ctx.stroke();

        ctx.fillStyle = '#f5f7ff';
        ctx.font = '500 10px Outfit, system-ui, sans-serif';
        ctx.fillText(txt, ax + 8, ay + 14);
        ax += tw + 6;
      });
      cy = ay + 32;
    }

    // ---- RIGHT PANEL ----
    var rx = PAD + LEFT_W + GAP;
    var ry = PAD;

    roundRect(rx, ry, RIGHT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    var grad2 = ctx.createLinearGradient(rx, ry, rx + RIGHT_W, ry);
    grad2.addColorStop(0, 'transparent');
    grad2.addColorStop(0.5, 'rgba(181,255,59,0.2)');
    grad2.addColorStop(1, 'transparent');
    ctx.strokeStyle = grad2;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(rx + 18, ry + 0.5);
    ctx.lineTo(rx + RIGHT_W - 18, ry + 0.5);
    ctx.stroke();

    var sx = rx + 14;
    var sy = ry + 14;
    var sW = RIGHT_W - 28;
    var NAME_COL = 110;
    var VAL_COL = 36;
    var BAR_H = 4;

    skills.forEach(function(sk, i) {
      var rowY = sy + i * (SKILL_ROW_H + SKILL_GAP);
      var col = tierColor(sk.val);

      roundRect(sx, rowY, sW, SKILL_ROW_H, 6);
      ctx.fillStyle = '#0e1124';
      ctx.fill();

      ctx.fillStyle = '#8b90a0';
      ctx.font = '500 9px Outfit, system-ui, sans-serif';
      ctx.textAlign = 'left';
      ctx.fillText(sk.name.toUpperCase(), sx + 8, rowY + 13);

      ctx.fillStyle = col;
      ctx.font = '600 11px JetBrains Mono, monospace';
      ctx.textAlign = 'right';
      ctx.fillText(sk.val.toString(), sx + sW - 8, rowY + 13);
      ctx.textAlign = 'left';

      var barX = sx + NAME_COL;
      var barW = sW - NAME_COL - VAL_COL;
      var barY = rowY + 18;
      roundRect(barX, barY, barW, BAR_H, 2);
      ctx.fillStyle = 'rgba(255,255,255,0.04)';
      ctx.fill();

      var fillW = Math.max(0, (sk.val / 100) * barW);
      if (fillW > 0) {
        roundRect(barX, barY, fillW, BAR_H, 2);
        ctx.fillStyle = col;
        ctx.globalAlpha = 0.8;
        ctx.fill();
        ctx.globalAlpha = 1;
      }
    });

    canvas.toBlob(async function(blob) {
      if (!blob) {
        btn.innerHTML = origText;
        btn.disabled = false;
        return;
      }
      try {
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        btn.textContent = 'Copied!';
      } catch (e) {
        var link = document.createElement('a');
        link.download = 'player.png';
        link.href = URL.createObjectURL(blob);
        link.click();
        URL.revokeObjectURL(link.href);
        btn.textContent = 'Saved!';
      }
      setTimeout(function() { btn.innerHTML = origText; btn.disabled = false; }, 2000);
    }, 'image/png');

  } catch (e) {
    console.error('Share error:', e);
    btn.textContent = 'Error';
    setTimeout(function() { btn.innerHTML = origText; btn.disabled = false; }, 1500);
  }
}
</script>
<?php if ($is_embed): ?>
<style>
/* Embed-режим: убираем отступ под nav, делаем фон прозрачным под iframe-родителя.
   Критично: убираем height/min-height: 100% и 100vh, иначе body растёт под высоту
   iframe, скрипт ресайзит iframe, и цикл уходит в бесконечный рост. */
html.player-embed-html, html.player-embed-html body.player-embed { height: auto; min-height: 0; }
body.player-embed { background: transparent; overflow: hidden; }
body.player-embed .page { padding: 0; margin: 0; min-height: 0; display: block; }
body.player-embed .main-layout { padding: 16px; min-height: 0; }
body.player-embed .topbar,
body.player-embed nav,
body.player-embed .nav,
body.player-embed .sidebar { display: none !important; }
/* Иногда правая колонка с пустой action-stack даёт пустое место — пусть займёт нужный размер */
body.player-embed .player-right { min-height: 0; }
</style>
<script>
// Сообщаем родительскому фрейму высоту, чтобы он мог авто-ресайзить iframe.
// Меряем по .main-layout (а не body), чтобы исключить рост от viewport-зависимых стилей.
(function(){
  var lastSent = -1;
  function postHeight(){
    try {
      var el = document.querySelector('.main-layout');
      if (!el) return;
      var h = el.getBoundingClientRect().height;
      // Гистерезис: посылаем только если разница > 4px, чтобы не уйти в петлю.
      if (Math.abs(h - lastSent) < 4) return;
      lastSent = h;
      parent.postMessage({ type: 'pm5_player_embed_height', height: Math.ceil(h) }, '*');
    } catch (e) {}
  }
  window.addEventListener('load', postHeight);
  setTimeout(postHeight, 100);
  setTimeout(postHeight, 500);
  setTimeout(postHeight, 1500);
  // На случай динамической подгрузки изображений
  document.addEventListener('load', postHeight, true);
})();
</script>
<?php endif; ?>
</body>
</html>