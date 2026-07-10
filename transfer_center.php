<?php
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/tc_reactions.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

if (!function_exists('pm5_round_to_half_million')) {
    function pm5_round_to_half_million($amount) {
        $amount = floatval($amount);
        return intval(round($amount / 500000) * 500000);
    }
}

$user     = $_SESSION['user'];
$user_id  = intval($user['id']);
$club_id  = isset($user['club_id']) ? intval($user['club_id']) : 0;
$role     = isset($user['role']) ? (string)$user['role'] : '';
$is_priv  = in_array($role, array('admin', 'moderator'), true);

function tc_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function tc_money($v) { return pm5_format_millions((int)$v) . ' млн'; }

function tc_player_photo($id_sofifa, $player_id) {
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf_id = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf_id, 0, 3) . '/' . substr($sf_id, 3) . '/26_120.png');
    }
    $path = 'img/players/' . intval($player_id) . '.png';
    return file_exists($path) ? $path : 'img/players/default.png';
}

// Допустимые коды позиций (в «отображаемом» виде, как pm5_display_position).
$TC_POSITIONS = array(
    'Вратарь'     => array('GK'),
    'Защита'      => array('CB', 'SB', 'WB'),
    'Полузащита'  => array('DM', 'CM', 'AM', 'SM'),
    'Атака'       => array('WG', 'WF', 'SS', 'CF'),
);
$TC_POS_VALID = array();
foreach ($TC_POSITIONS as $grp) {
    foreach ($grp as $code) { $TC_POS_VALID[$code] = true; }
}

// --- Lazy-создание таблиц (на случай неприменённой миграции) ---
mysql_query("CREATE TABLE IF NOT EXISTS tc_listings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    club_id INT NOT NULL,
    user_id INT NOT NULL,
    type ENUM('sell','want','exchange','loan') NOT NULL,
    player_id INT DEFAULT NULL,
    target_positions VARCHAR(64) DEFAULT NULL,
    price_hint BIGINT DEFAULT NULL,
    age_min TINYINT UNSIGNED DEFAULT NULL,
    age_max TINYINT UNSIGNED DEFAULT NULL,
    note VARCHAR(500) DEFAULT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bumped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_status_type (status, type),
    KEY idx_club (club_id),
    KEY idx_bumped (bumped_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", $db);

mysql_query("CREATE TABLE IF NOT EXISTS tc_listing_players (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    player_id INT NOT NULL,
    side ENUM('offer','want') NOT NULL DEFAULT 'offer',
    PRIMARY KEY (id),
    KEY idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", $db);

// Последний заход пользователя в центр — для бейджа «свежих» в навигации.
mysql_query("CREATE TABLE IF NOT EXISTS tc_seen (
    user_id INT NOT NULL,
    seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", $db);

// Реакции на лоты (как у постов в Telegram).
tc_reactions_ensure_schema($db);

// Самовосстановление ENUM: добавляем 'loan' к существующим таблицам (созданным
// до появления аренд). ALTER выполняется один раз — когда значения ещё нет.
$_tc_col = mysql_query("SHOW COLUMNS FROM tc_listings LIKE 'type'", $db);
if ($_tc_col && mysql_num_rows($_tc_col) > 0) {
    $_tc_coldef = mysql_fetch_assoc($_tc_col);
    if (stripos($_tc_coldef['Type'], "'loan'") === false) {
        mysql_query("ALTER TABLE tc_listings MODIFY type ENUM('sell','want','exchange','loan') NOT NULL", $db);
    }
}

// --- Текущее ТО (только для информационного баннера) ---
$tc_window = null;
$wres = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time ORDER BY start_time DESC LIMIT 1", $db);
if ($wres && mysql_num_rows($wres) > 0) {
    $tc_window = mysql_fetch_assoc($wres);
}

// --- Ростер текущего клуба (для формы создания) ---
$my_roster = array();
if ($club_id > 0) {
    $rres = mysql_query("SELECT id, name, position, age, salary, id_sofifa
                         FROM players WHERE club_id = $club_id ORDER BY position, name", $db);
    if ($rres) {
        while ($pr = mysql_fetch_assoc($rres)) { $my_roster[] = $pr; }
    }
}
$roster_ids = array();
foreach ($my_roster as $pr) { $roster_ids[intval($pr['id'])] = true; }

// ===================== ОБРАБОТКА ДЕЙСТВИЙ =====================
$flash = null;
$flash_type = 'ok';

function tc_valid_positions($raw, $valid) {
    $out = array();
    if (!is_array($raw)) { return $out; }
    foreach ($raw as $code) {
        $code = strtoupper(trim((string)$code));
        if (isset($valid[$code]) && !in_array($code, $out, true)) {
            $out[] = $code;
        }
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? (string)$_POST['action'] : '';

    if ($action === 'create') {
        if ($club_id <= 0) {
            $flash = 'У вас нет клуба — нельзя создавать объявления.';
            $flash_type = 'err';
        } else {
            $type = isset($_POST['type']) ? (string)$_POST['type'] : '';
            $note = isset($_POST['note']) ? trim((string)$_POST['note']) : '';
            if (function_exists('mb_substr')) { $note = mb_substr($note, 0, 500, 'UTF-8'); }
            else { $note = substr($note, 0, 500); }
            $note_esc = mysql_real_escape_string($note, $db);

            // Ориентир по цене (млн → абсолют, шаг 0.5 млн)
            $price_raw = isset($_POST['price_hint']) ? str_replace(',', '.', trim((string)$_POST['price_hint'])) : '';
            $price_sql = 'NULL';
            if ($price_raw !== '' && is_numeric($price_raw) && floatval($price_raw) > 0) {
                $price_sql = (string)pm5_round_to_half_million(floatval($price_raw) * 1000000);
            }

            $positions = tc_valid_positions(isset($_POST['positions']) ? $_POST['positions'] : array(), $TC_POS_VALID);
            $pos_sql = empty($positions) ? 'NULL' : "'" . mysql_real_escape_string(implode(',', $positions), $db) . "'";

            $age_min = (isset($_POST['age_min']) && $_POST['age_min'] !== '') ? max(14, min(45, intval($_POST['age_min']))) : null;
            $age_max = (isset($_POST['age_max']) && $_POST['age_max'] !== '') ? max(14, min(45, intval($_POST['age_max']))) : null;
            if ($age_min !== null && $age_max !== null && $age_min > $age_max) {
                $t = $age_min; $age_min = $age_max; $age_max = $t;
            }
            $age_min_sql = ($age_min === null) ? 'NULL' : (string)$age_min;
            $age_max_sql = ($age_max === null) ? 'NULL' : (string)$age_max;

            $ok = true;
            $err = '';
            $player_sql = 'NULL';
            $offer_players = array();

            if ($type === 'sell' || $type === 'loan') {
                $pid = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
                if ($pid <= 0 || !isset($roster_ids[$pid])) {
                    $ok = false; $err = 'Выберите игрока из своего клуба.';
                } else {
                    $player_sql = (string)$pid;
                }
            } elseif ($type === 'exchange') {
                $raw_offer = isset($_POST['offer_players']) ? $_POST['offer_players'] : array();
                if (!is_array($raw_offer)) { $raw_offer = array($raw_offer); }
                foreach ($raw_offer as $op) {
                    $op = intval($op);
                    if ($op > 0 && isset($roster_ids[$op]) && !in_array($op, $offer_players, true)) {
                        $offer_players[] = $op;
                    }
                }
                if (empty($offer_players)) {
                    $ok = false; $err = 'Укажите хотя бы одного своего игрока на обмен.';
                }
            } elseif ($type === 'want') {
                if (empty($positions) && $note === '') {
                    $ok = false; $err = 'Для объявления «Ищу» укажите позиции или опишите запрос в комментарии.';
                }
            } else {
                $ok = false; $err = 'Неизвестный тип объявления.';
            }

            if (!$ok) {
                $flash = $err; $flash_type = 'err';
            } else {
                $type_esc = mysql_real_escape_string($type, $db);
                $sql = "INSERT INTO tc_listings
                        (club_id, user_id, type, player_id, target_positions, price_hint, age_min, age_max, note, status, created_at, bumped_at)
                        VALUES
                        ($club_id, $user_id, '$type_esc', $player_sql, $pos_sql, $price_sql, $age_min_sql, $age_max_sql, '$note_esc', 'open', NOW(), NOW())";
                if (mysql_query($sql, $db)) {
                    $new_id = intval(mysql_insert_id($db));
                    if ($type === 'exchange' && !empty($offer_players)) {
                        foreach ($offer_players as $op) {
                            mysql_query("INSERT INTO tc_listing_players (listing_id, player_id, side) VALUES ($new_id, " . intval($op) . ", 'offer')", $db);
                        }
                    }
                    $flash = 'Объявление опубликовано.';
                } else {
                    $flash = 'Ошибка сохранения: ' . mysql_error($db);
                    $flash_type = 'err';
                }
            }
        }
    } elseif (in_array($action, array('close', 'reopen', 'delete', 'bump'), true)) {
        $lid = isset($_POST['listing_id']) ? intval($_POST['listing_id']) : 0;
        if ($lid > 0) {
            $own = mysql_query("SELECT user_id FROM tc_listings WHERE id = $lid LIMIT 1", $db);
            if ($own && mysql_num_rows($own) > 0) {
                $own_row = mysql_fetch_assoc($own);
                $is_owner = (intval($own_row['user_id']) === $user_id) || $is_priv;
                if ($is_owner) {
                    if ($action === 'close') {
                        mysql_query("UPDATE tc_listings SET status='closed' WHERE id = $lid", $db);
                        $flash = 'Объявление снято.';
                    } elseif ($action === 'reopen') {
                        mysql_query("UPDATE tc_listings SET status='open', bumped_at=NOW() WHERE id = $lid", $db);
                        $flash = 'Объявление снова активно.';
                    } elseif ($action === 'bump') {
                        // Поднятие наверх — только для админов/модераторов (анти-спам).
                        if ($is_priv) {
                            mysql_query("UPDATE tc_listings SET bumped_at=NOW() WHERE id = $lid", $db);
                            $flash = 'Объявление поднято наверх.';
                        } else {
                            $flash = 'Поднимать объявления может только администрация.'; $flash_type = 'err';
                        }
                    } elseif ($action === 'delete') {
                        mysql_query("DELETE FROM tc_listings WHERE id = $lid", $db);
                        mysql_query("DELETE FROM tc_listing_players WHERE listing_id = $lid", $db);
                        $flash = 'Объявление удалено.';
                    }
                } else {
                    $flash = 'Это не ваше объявление.'; $flash_type = 'err';
                }
            }
        }
    }

    // PRG: сохраняем flash в сессии и редиректим, чтобы избежать повторной отправки
    $_SESSION['tc_flash'] = $flash;
    $_SESSION['tc_flash_type'] = $flash_type;
    header('Location: transfer_center.php');
    exit;
}

if (isset($_SESSION['tc_flash'])) {
    $flash = $_SESSION['tc_flash'];
    $flash_type = isset($_SESSION['tc_flash_type']) ? $_SESSION['tc_flash_type'] : 'ok';
    unset($_SESSION['tc_flash'], $_SESSION['tc_flash_type']);
}

// Отмечаем заход в центр как «просмотрено» — сбрасывает бейдж свежих в навигации.
// Выполняется только на GET (POST выше завершается редиректом).
mysql_query("INSERT INTO tc_seen (user_id, seen_at) VALUES ($user_id, NOW())
             ON DUPLICATE KEY UPDATE seen_at = NOW()", $db);

// ===================== ЗАГРУЗКА ОБЪЯВЛЕНИЙ =====================
// Открытые объявления видны всем; свои — в любом статусе (включая снятые).
$listings = array();
$lres = mysql_query("
    SELECT l.*, c.name AS club_name, u.username, u.vk_url,
           p.name AS player_name, p.position AS player_position,
           p.age AS player_age, p.salary AS player_salary, p.id_sofifa AS player_sofifa
    FROM tc_listings l
    JOIN clubs c ON c.id = l.club_id
    LEFT JOIN users u ON u.id = l.user_id
    LEFT JOIN players p ON p.id = l.player_id
    WHERE l.status = 'open' OR l.user_id = $user_id
    ORDER BY (l.status = 'open') DESC, l.bumped_at DESC
", $db);
if ($lres) {
    while ($lr = mysql_fetch_assoc($lres)) { $listings[] = $lr; }
}

// Игроки на обмен (side=offer) для загруженных объявлений — одним запросом.
$offer_map = array();
$ex_ids = array();
foreach ($listings as $l) {
    if ($l['type'] === 'exchange') { $ex_ids[] = intval($l['id']); }
}
if (!empty($ex_ids)) {
    $in = implode(',', $ex_ids);
    $opres = mysql_query("
        SELECT lp.listing_id, p.id, p.name, p.position, p.age, p.id_sofifa
        FROM tc_listing_players lp
        JOIN players p ON p.id = lp.player_id
        WHERE lp.side = 'offer' AND lp.listing_id IN ($in)
    ", $db);
    if ($opres) {
        while ($op = mysql_fetch_assoc($opres)) {
            $lid = intval($op['listing_id']);
            if (!isset($offer_map[$lid])) { $offer_map[$lid] = array(); }
            $offer_map[$lid][] = $op;
        }
    }
}

// Реакции по всем загруженным лотам — одним запросом. $react_js[listing_id] =
// [{k:slug, c:count, m:0|1}] в каноническом порядке (только count > 0).
$react_js = array();
foreach ($listings as $l) { $react_js[intval($l['id'])] = array(); }
if (!empty($react_js)) {
    $rids = implode(',', array_map('intval', array_keys($react_js)));
    $rres = mysql_query("SELECT listing_id, reaction, COUNT(*) AS cnt, MAX(user_id = $user_id) AS mine
                         FROM tc_reactions WHERE listing_id IN ($rids)
                         GROUP BY listing_id, reaction", $db);
    $react_raw = array();
    if ($rres) {
        while ($rr = mysql_fetch_assoc($rres)) {
            if (!tc_reaction_valid($rr['reaction'])) { continue; }
            $rlid = intval($rr['listing_id']);
            if (!isset($react_raw[$rlid])) { $react_raw[$rlid] = array(); }
            $react_raw[$rlid][$rr['reaction']] = array('c' => intval($rr['cnt']), 'm' => intval($rr['mine']) ? 1 : 0);
        }
    }
    $react_slug_order = array_keys(tc_reaction_map());
    foreach ($react_raw as $rlid => $by_slug) {
        $arr = array();
        foreach ($react_slug_order as $slug) {
            if (isset($by_slug[$slug])) {
                $arr[] = array('k' => $slug, 'c' => $by_slug[$slug]['c'], 'm' => $by_slug[$slug]['m']);
            }
        }
        $react_js[$rlid] = $arr;
    }
}

$type_meta = array(
    'sell'     => array('label' => 'Продам',  'icon' => 'fa-tag',              'cls' => 'sell'),
    'loan'     => array('label' => 'Аренда',  'icon' => 'fa-clock-rotate-left','cls' => 'loan'),
    'want'     => array('label' => 'Ищу',     'icon' => 'fa-magnifying-glass', 'cls' => 'want'),
    'exchange' => array('label' => 'Обмен',   'icon' => 'fa-right-left',       'cls' => 'exchange'),
);

$page_title = 'Трансфер-центр';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Трансфер-центр</title>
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
a { color: inherit; }
.ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
.ambient::before {
  content: ''; position: absolute; top: -30vh; left: -20vw; width: 80vw; height: 80vh;
  background: radial-gradient(ellipse, rgba(181,255,59,0.04) 0%, transparent 70%);
}
.grain {
  position: fixed; inset: 0; z-index: 1; pointer-events: none; opacity: 0.025;
  background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size: 128px;
}
.page { position: relative; z-index: 2; min-height: 100vh; display: flex; flex-direction: column; }
.topbar {
  position: sticky; top: 0; z-index: 100;
  display: flex; align-items: center; justify-content: space-between;
  padding: 0 40px; height: 60px;
  backdrop-filter: blur(30px) saturate(1.4); -webkit-backdrop-filter: blur(30px) saturate(1.4);
  background: rgba(5, 6, 10, 0.7); border-bottom: 1px solid var(--border-subtle);
}
.logo { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 15px; letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-muted); text-decoration: none; }
.logo:hover { color: var(--text-main); }
.logo-mark { width: 28px; height: 28px; border-radius: 8px; background: linear-gradient(135deg, var(--accent), #78c81f); display: grid; place-items: center; font-size: 11px; font-weight: 800; color: #05060a; box-shadow: 0 0 20px rgba(181,255,59,0.15); }
.topbar-tag { font-family: var(--font-mono); font-size: 10px; font-weight: 500; color: var(--accent); padding: 3px 8px; border-radius: var(--radius-pill); border: 1px solid rgba(181,255,59,0.2); background: rgba(181,255,59,0.06); }
.main-layout { max-width: 1280px; width: 100%; margin: 0 auto; padding: 32px 24px 60px; animation: fadeUp 0.5s var(--ease-out) both; }
@keyframes fadeUp { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: translateY(0); } }
.page-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; }
.page-header-info h1 { font-size: 22px; font-weight: 700; margin-bottom: 6px; }
.page-header-info .sub { font-size: 13px; color: var(--text-muted); max-width: 620px; line-height: 1.5; }
.header-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.pm5-btn-primary { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: var(--radius-md); border: none; cursor: pointer; font-family: var(--font-display); font-size: 12px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: #05060a; text-decoration: none; background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 40%, #78c81f 100%); box-shadow: 0 4px 20px rgba(181,255,59,0.2); transition: transform 0.2s var(--ease-spring), box-shadow 0.3s var(--ease-out); }
.pm5-btn-primary:hover { transform: scale(1.03); box-shadow: 0 6px 30px rgba(181,255,59,0.3); }
.pm5-btn-primary i { color: #05060a; }
.pm5-btn-secondary { display: inline-flex; align-items: center; gap: 8px; padding: 9px 13px; border-radius: var(--radius-md); border: 1px solid rgba(255,255,255,0.08); background: rgba(3,5,12,0.7); color: var(--text-main); font-family: var(--font-display); font-size: 11px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; text-decoration: none; cursor: pointer; transition: all 0.25s var(--ease-out); }
.pm5-btn-secondary:hover { border-color: var(--border-glow); background: rgba(181,255,59,0.06); transform: translateY(-1px); }
.pm5-btn-secondary i { color: var(--accent); }
.pm5-btn-danger { display: inline-flex; align-items: center; gap: 6px; padding: 7px 11px; border-radius: var(--radius-md); border: 1px solid rgba(255,92,92,0.3); background: rgba(255,92,92,0.08); color: var(--danger); font-family: var(--font-display); font-size: 11px; font-weight: 600; text-transform: uppercase; cursor: pointer; transition: all 0.25s var(--ease-out); }
.pm5-btn-danger:hover { border-color: rgba(255,92,92,0.6); background: rgba(255,92,92,0.14); }
.pm5-badge { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: var(--radius-pill); background: rgba(5,6,10,0.6); border: 1px solid var(--border-subtle); font-size: 12px; font-weight: 500; color: var(--text-muted); white-space: nowrap; }
.pm5-badge b { color: var(--accent); font-weight: 700; }
.pm5-notice { padding: 14px 18px; border-radius: var(--radius-lg); background: var(--accent-glow); border: 1px solid var(--border-glow); color: var(--text-muted); font-size: 13px; line-height: 1.5; margin-bottom: 18px; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
.pm5-notice strong { color: var(--text-main); }
.pm5-notice.err { background: rgba(255,92,92,0.08); border-color: rgba(255,92,92,0.3); }
.pm5-notice.err strong, .pm5-notice.err { color: #ffb4b4; }
.pm5-input { padding: 10px 14px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle); background: rgba(255,255,255,0.03); color: var(--text-main); font-family: var(--font-display); font-size: 13px; outline: none; transition: border-color 0.3s, box-shadow 0.3s; }
.pm5-input::placeholder { color: rgba(139,144,160,0.6); }
.pm5-input:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }
/* Filters */
.filters-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.filters-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; flex: 1; }
.input-search { min-width: min(420px, 60vw); flex: 1; }
.filters-extra { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin-bottom: 22px; }
.filter-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.filter-label { font-size: 10px; font-weight: 600; letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-muted); }
.chip { display: inline-flex; align-items: center; gap: 5px; padding: 6px 13px; border-radius: var(--radius-pill); border: 1px solid rgba(255,255,255,0.12); background: rgba(255,255,255,0.04); color: var(--text-muted); font-size: 11px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; cursor: pointer; transition: filter .15s, border-color .15s, color .15s; user-select: none; }
.chip:hover { filter: brightness(1.25); color: var(--text-main); }
.chip[data-type="sell"].active     { background: rgba(181,255,59,0.2);  border-color: #b5ff3b; color: #b5ff3b; }
.chip[data-type="loan"].active     { background: rgba(251,146,60,0.2);  border-color: #fb923c; color: #fb923c; }
.chip[data-type="want"].active     { background: rgba(96,165,250,0.2);  border-color: #60a5fa; color: #60a5fa; }
.chip[data-type="exchange"].active { background: rgba(167,139,250,0.2); border-color: #a78bfa; color: #a78bfa; }
.chip[data-mine].active            { background: rgba(255,191,36,0.2);  border-color: #fbbf24; color: #fbbf24; }
.pos-chip.active[data-pos-group="GK"]  { background: rgba(255,159,67,0.28); border-color: #ff9f43; color:#ffd9b3; }
.pos-chip.active[data-pos-group="DEF"] { background: rgba(96,165,250,0.28); border-color: #60a5fa; color:#bcd8ff; }
.pos-chip.active[data-pos-group="MID"] { background: rgba(181,255,59,0.28); border-color: #b5ff3b; color:#e0ffb3; }
.pos-chip.active[data-pos-group="ATT"] { background: rgba(255,92,92,0.28); border-color: #ff5c5c; color:#ffc4c4; }
.price-input { width: 84px; padding: 8px 10px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle); background: rgba(255,255,255,0.03); color: var(--text-main); font-family: var(--font-mono); font-size: 12px; outline: none; text-align: center; }
.price-input:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }
.price-sep { color: var(--text-muted); }
.price-suffix { font-size: 11px; color: var(--text-muted); }
/* Cards grid */
.cards-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); gap: 16px; }
.tc-card { position: relative; background: var(--bg-glass-strong); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px); border-radius: var(--radius-lg); border: 1px solid var(--border-subtle); box-shadow: var(--shadow-card); padding: 18px; display: flex; flex-direction: column; gap: 12px; transition: border-color .3s, transform .2s; }
.tc-card:hover { border-color: rgba(255,255,255,0.12); transform: translateY(-2px); }
.tc-card.closed { opacity: 0.55; }
.tc-card-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.type-tag { display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: var(--radius-pill); font-size: 10px; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; }
.type-tag.sell     { background: rgba(181,255,59,0.16);  color: #b5ff3b; border: 1px solid rgba(181,255,59,0.35); }
.type-tag.loan     { background: rgba(251,146,60,0.16);  color: #fb923c; border: 1px solid rgba(251,146,60,0.35); }
.type-tag.want     { background: rgba(96,165,250,0.16);  color: #60a5fa; border: 1px solid rgba(96,165,250,0.35); }
.type-tag.exchange { background: rgba(167,139,250,0.16); color: #a78bfa; border: 1px solid rgba(167,139,250,0.35); }
.mine-flag { font-size: 9px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: #fbbf24; border: 1px solid rgba(251,191,36,0.4); background: rgba(251,191,36,0.12); padding: 3px 8px; border-radius: var(--radius-pill); }
.closed-flag { font-size: 9px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-muted); border: 1px solid var(--border-subtle); padding: 3px 8px; border-radius: var(--radius-pill); }
.player-line { display: flex; align-items: center; gap: 12px; text-decoration: none; color: inherit; border-radius: 10px; transition: background .15s; }
a.player-line { cursor: pointer; }
a.player-line:hover { background: rgba(181,255,59,0.05); }
a.player-line:hover .pl-name { color: var(--accent); }
a.player-line:hover .player-thumb { border-color: var(--border-glow); }
.player-thumb { width: 52px; height: 52px; border-radius: 10px; object-fit: cover; border: 1px solid rgba(255,255,255,0.1); background: #0b0e16; flex-shrink: 0; }
.player-line .pl-name { font-weight: 700; font-size: 15px; }
.player-line .pl-meta { font-size: 11px; color: var(--text-muted); margin-top: 2px; }
.players-stack { display: flex; flex-direction: column; gap: 8px; }
.players-stack .player-line .player-thumb { width: 40px; height: 40px; border-radius: 8px; }
.players-stack .player-line .pl-name { font-size: 13px; }
.tc-section-label { font-size: 10px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-muted); margin-bottom: 6px; }
.pos-badges { display: flex; flex-wrap: wrap; gap: 5px; }
.pos-badge { font-family: var(--font-mono); font-size: 11px; font-weight: 600; padding: 3px 9px; border-radius: 6px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); color: var(--text-main); }
.tc-info-row { display: flex; flex-wrap: wrap; gap: 8px; }
.info-pill { font-size: 11px; color: var(--text-muted); background: rgba(255,255,255,0.04); border: 1px solid var(--border-subtle); border-radius: var(--radius-pill); padding: 4px 11px; }
.info-pill b { color: var(--accent); font-weight: 700; }
.tc-note { font-size: 13px; color: #c9cdda; line-height: 1.5; background: rgba(255,255,255,0.03); border-left: 2px solid var(--border-glow); border-radius: 0 8px 8px 0; padding: 8px 12px; white-space: pre-wrap; word-break: break-word; }
.tc-card-foot { margin-top: auto; padding-top: 12px; border-top: 1px solid var(--border-subtle); display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.tc-club { font-size: 11px; color: var(--text-muted); display: inline-flex; align-items: center; gap: 6px; }
.tc-club b { color: var(--text-main); font-weight: 600; }
.tc-club-logo { width: 18px; height: 18px; object-fit: contain; border-radius: 4px; flex: 0 0 auto; }
.contact-actions { display: flex; gap: 6px; flex-wrap: wrap; }
.contact-btn { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; text-decoration: none; padding: 6px 11px; border-radius: var(--radius-md); border: 1px solid rgba(255,255,255,0.1); color: var(--text-main); transition: all .2s; }
.contact-btn:hover { border-color: var(--border-glow); background: rgba(181,255,59,0.06); }
.contact-btn.vk { color: #6aa3ff; border-color: rgba(106,163,255,0.35); }
.contact-btn.vk:hover { background: rgba(106,163,255,0.1); }
.owner-actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
.owner-actions form { margin: 0; }
.icon-btn { background: rgba(255,255,255,0.04); border: 1px solid var(--border-subtle); color: var(--text-muted); width: 30px; height: 30px; border-radius: 8px; cursor: pointer; font-size: 12px; transition: all .2s; }
.icon-btn:hover { color: var(--text-main); border-color: var(--border-glow); }
.icon-btn.danger:hover { color: var(--danger); border-color: rgba(255,92,92,0.5); }
.icon-btn.admin { color: var(--accent); border-color: rgba(181,255,59,0.35); background: rgba(181,255,59,0.07); }
.icon-btn.admin:hover { background: rgba(181,255,59,0.15); border-color: var(--accent); }
.empty-state { text-align: center; padding: 70px 20px; color: var(--text-muted); }
.empty-state i { font-size: 42px; color: rgba(181,255,59,0.3); margin-bottom: 16px; }
.empty-state h3 { color: var(--text-main); font-size: 18px; margin-bottom: 8px; }
.count-badge { font-size: 12px; color: var(--text-muted); }
.count-badge b { color: var(--accent); }
/* Modal */
.modal-overlay { position: fixed; inset: 0; z-index: 1000; background: rgba(3,5,10,0.75); backdrop-filter: blur(6px); display: none; align-items: flex-start; justify-content: center; padding: 40px 16px; overflow-y: auto; }
.modal-overlay.open { display: flex; }
.modal { width: 100%; max-width: 560px; background: #0c0f18; border: 1px solid var(--border-subtle); border-radius: var(--radius-xl); box-shadow: var(--shadow-card); padding: 26px; animation: fadeUp 0.3s var(--ease-out) both; }
.modal-title { font-size: 18px; font-weight: 700; margin-bottom: 4px; }
.modal-sub { font-size: 12px; color: var(--text-muted); margin-bottom: 18px; }
.field { margin-bottom: 16px; }
.field > label { display: block; font-size: 11px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); margin-bottom: 7px; }
.field select, .field input[type=text], .field input[type=number], .field textarea { width: 100%; padding: 10px 12px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle); background: rgba(255,255,255,0.03); color: var(--text-main); font-family: var(--font-display); font-size: 13px; outline: none; }
.field select option { background: #0c0f18; }
.field textarea { resize: vertical; min-height: 70px; }
.field select:focus, .field input:focus, .field textarea:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }
.type-pick { display: flex; gap: 8px; flex-wrap: wrap; }
.type-pick label { flex: 1; min-width: 110px; cursor: pointer; }
.type-pick input { position: absolute; opacity: 0; pointer-events: none; }
.type-pick .tp-box { display: flex; flex-direction: column; align-items: center; gap: 5px; padding: 12px 8px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle); background: rgba(255,255,255,0.03); font-size: 12px; font-weight: 700; transition: all .2s; text-align: center; }
.type-pick .tp-box i { font-size: 17px; }
.type-pick input:checked + .tp-box { border-color: var(--border-glow); background: rgba(181,255,59,0.08); color: var(--accent); }
.pos-pick { display: flex; flex-direction: column; gap: 8px; }
.pos-pick-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.pos-pick-group .pg-label { font-size: 10px; color: var(--text-muted); width: 80px; }
.pos-opt { cursor: pointer; }
.pos-opt input { position: absolute; opacity: 0; pointer-events: none; }
.pos-opt span { display: inline-block; font-family: var(--font-mono); font-size: 12px; padding: 5px 11px; border-radius: 7px; border: 1px solid var(--border-subtle); background: rgba(255,255,255,0.03); color: var(--text-muted); transition: all .15s; }
.pos-opt input:checked + span { border-color: var(--border-glow); background: rgba(181,255,59,0.12); color: var(--accent); }
.age-row { display: flex; align-items: center; gap: 10px; }
.age-row input { width: 90px; }
.modal-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 22px; }
.tc-subgroup { display: none; }
.tc-subgroup.show { display: block; }
/* Reactions (Telegram-style) */
.tc-reactions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.tc-reactions:empty { display: none; }
.react-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: var(--radius-pill); border: 1px solid rgba(255,255,255,0.1); background: rgba(255,255,255,0.04); cursor: pointer; line-height: 1; user-select: none; transition: transform .15s var(--ease-spring), border-color .15s, background .15s; }
.react-pill:hover { border-color: var(--border-glow); background: rgba(181,255,59,0.06); transform: translateY(-1px); }
.react-pill .re { font-size: 14px; }
.react-pill .rc { font-family: var(--font-mono); font-size: 11px; font-weight: 600; color: var(--text-muted); }
.react-pill.mine { border-color: var(--accent); background: var(--accent-soft); }
.react-pill.mine .rc { color: var(--accent); }
.react-add { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: var(--radius-pill); border: 1px dashed rgba(255,255,255,0.16); background: rgba(255,255,255,0.03); color: var(--text-muted); cursor: pointer; font-size: 12px; transition: border-color .15s, color .15s; }
.react-add:hover { border-color: var(--border-glow); color: var(--accent); }
.react-picker { position: absolute; top: calc(100% + 8px); left: 0; z-index: 60; display: none; grid-template-columns: repeat(5, 1fr); gap: 3px; padding: 7px; border-radius: var(--radius-md); background: #0c0f18; border: 1px solid var(--border-subtle); box-shadow: var(--shadow-card); }
.react-picker.open { display: grid; }
.react-picker .pick { width: 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 9px; cursor: pointer; font-size: 19px; line-height: 1; transition: transform .12s var(--ease-spring), background .15s; }
.react-picker .pick:hover { background: rgba(181,255,59,0.1); transform: scale(1.25); }
.react-picker .pick.mine { background: var(--accent-soft); }
@media (max-width: 820px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 22px 14px 50px; }
  .filters-bar, .filters-extra { flex-direction: column; align-items: stretch; }
}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">
  <main class="main-layout">
    <div class="page-header">
      <div class="page-header-info">
        <h1>Трансфер-центр</h1>
        <div class="sub">Выкладывайте игроков на продажу, в аренду или обмен, ищите усиление по позициям. Договаривайтесь заранее — сама сделка проходит на трансферном рынке во время ТО.</div>
      </div>
      <div class="header-actions">
        <button type="button" class="pm5-btn-primary" onclick="openCreateModal()">
          <i class="fa-solid fa-plus"></i> Создать объявление
        </button>
      </div>
    </div>

    <?php if ($flash !== null): ?>
      <div class="pm5-notice <?php echo $flash_type === 'err' ? 'err' : ''; ?>">
        <strong><?php echo tc_h($flash); ?></strong>
      </div>
    <?php endif; ?>

    <?php if ($tc_window): ?>
      <div class="pm5-notice">
        <i class="fa-solid fa-circle-info" style="color:var(--accent);"></i>
        <span><strong>Сейчас идёт ТО «<?php echo tc_h($tc_window['name']); ?>».</strong> Договорённости из центра можно оформлять на боевом рынке.</span>
        <a class="pm5-btn-secondary" href="transfer_market.php" style="margin-left:auto;"><i class="fa-solid fa-right-left"></i> На трансферный рынок</a>
      </div>
    <?php endif; ?>

    <!-- Фильтры -->
    <div class="filters-bar">
      <div class="filters-left">
        <input id="tcSearch" class="pm5-input input-search" type="text" placeholder="Поиск: игрок, клуб, позиция, текст объявления" autocomplete="off">
      </div>
      <div class="filters-right">
        <span class="count-badge">Показано: <b id="tcCount">0</b> / <?php echo count($listings); ?></span>
      </div>
    </div>

    <div class="filters-extra">
      <div class="filter-group">
        <span class="filter-label">Тип:</span>
        <span class="chip" data-type="sell">Продам</span>
        <span class="chip" data-type="loan">Аренда</span>
        <span class="chip" data-type="want">Ищу</span>
        <span class="chip" data-type="exchange">Обмен</span>
      </div>
      <div class="filter-group">
        <span class="filter-label">Позиция:</span>
        <span class="chip pos-chip" data-pos-group="GK">ВРТ</span>
        <span class="chip pos-chip" data-pos-group="DEF">ЗАЩ</span>
        <span class="chip pos-chip" data-pos-group="MID">ПЗЩ</span>
        <span class="chip pos-chip" data-pos-group="ATT">НАП</span>
      </div>
      <div class="filter-group">
        <span class="filter-label">Цена:</span>
        <input id="priceMin" class="price-input" type="number" min="0" step="0.5" placeholder="от">
        <span class="price-sep">—</span>
        <input id="priceMax" class="price-input" type="number" min="0" step="0.5" placeholder="до">
        <span class="price-suffix">млн</span>
      </div>
      <div class="filter-group">
        <span class="chip" data-mine="1"><i class="fa-solid fa-user"></i> Только мои</span>
        <button type="button" class="pm5-btn-secondary" onclick="resetFilters()"><i class="fa-solid fa-filter-circle-xmark"></i> Сбросить</button>
      </div>
    </div>

    <div class="cards-grid" id="cardsGrid">
    <?php foreach ($listings as $l):
        $lid = intval($l['id']);
        $type = $l['type'];
        $meta = isset($type_meta[$type]) ? $type_meta[$type] : $type_meta['sell'];
        $is_mine = (intval($l['user_id']) === $user_id);
        $is_closed = ($l['status'] === 'closed');

        // Сбор позиций и цены для дата-атрибутов фильтра
        $card_positions = array();
        $offer_players = isset($offer_map[$lid]) ? $offer_map[$lid] : array();

        if (($type === 'sell' || $type === 'loan') && !empty($l['player_name'])) {
            $card_positions[] = pm5_display_position($l['player_position']);
        }
        if ($l['target_positions'] !== null && $l['target_positions'] !== '') {
            foreach (explode(',', $l['target_positions']) as $tp) {
                $tp = trim($tp); if ($tp !== '') { $card_positions[] = $tp; }
            }
        }
        foreach ($offer_players as $op) {
            $card_positions[] = pm5_display_position($op['position']);
        }
        $card_positions = array_values(array_unique($card_positions));
        $price_mln = ($l['price_hint'] !== null && $l['price_hint'] !== '') ? round(intval($l['price_hint']) / 1000000, 2) : '';

        // Текст для поиска
        $search_blob = $meta['label'] . ' ' . $l['club_name'] . ' ' . $l['player_name'] . ' ' . implode(' ', $card_positions) . ' ' . $l['note'];
    ?>
      <div class="tc-card<?php echo $is_closed ? ' closed' : ''; ?>"
           data-listing="<?php echo $lid; ?>"
           data-type="<?php echo tc_h($type); ?>"
           data-mine="<?php echo $is_mine ? '1' : '0'; ?>"
           data-positions="<?php echo tc_h(implode(',', $card_positions)); ?>"
           data-price="<?php echo $price_mln === '' ? '' : tc_h($price_mln); ?>"
           data-search="<?php echo tc_h(mb_strtolower($search_blob, 'UTF-8')); ?>">
        <div class="tc-card-top">
          <span class="type-tag <?php echo $meta['cls']; ?>"><i class="fa-solid <?php echo $meta['icon']; ?>"></i> <?php echo $meta['label']; ?></span>
          <div style="display:flex;gap:6px;">
            <?php if ($is_closed): ?><span class="closed-flag">Снято</span><?php endif; ?>
            <?php if ($is_mine): ?><span class="mine-flag">Моё</span><?php endif; ?>
          </div>
        </div>

        <?php if (($type === 'sell' || $type === 'loan') && !empty($l['player_name'])): ?>
          <a class="player-line" href="player.php?id=<?php echo intval($l['player_id']); ?>">
            <img class="player-thumb" src="<?php echo tc_h(tc_player_photo($l['player_sofifa'], $l['player_id'])); ?>" alt="" loading="lazy">
            <div>
              <div class="pl-name"><?php echo tc_h($l['player_name']); ?></div>
              <div class="pl-meta"><?php echo tc_h(pm5_display_position($l['player_position'])); ?> · <?php echo intval($l['player_age']); ?> лет · ЗП <?php echo tc_h(pm5_format_salary($l['player_salary'])); ?></div>
            </div>
          </a>
          <?php if ($price_mln !== ''): ?>
            <div class="tc-info-row"><span class="info-pill"><?php echo $type === 'loan' ? 'Стоимость аренды' : 'Ориентир'; ?>: <b><?php echo tc_money($l['price_hint']); ?></b></span></div>
          <?php endif; ?>

        <?php elseif ($type === 'exchange'): ?>
          <?php if (!empty($offer_players)): ?>
            <div>
              <div class="tc-section-label">Отдаёт</div>
              <div class="players-stack">
                <?php foreach ($offer_players as $op): ?>
                  <a class="player-line" href="player.php?id=<?php echo intval($op['id']); ?>">
                    <img class="player-thumb" src="<?php echo tc_h(tc_player_photo($op['id_sofifa'], $op['id'])); ?>" alt="" loading="lazy">
                    <div>
                      <div class="pl-name"><?php echo tc_h($op['name']); ?></div>
                      <div class="pl-meta"><?php echo tc_h(pm5_display_position($op['position'])); ?> · <?php echo intval($op['age']); ?> лет</div>
                    </div>
                  </a>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
          <?php if (!empty($card_positions) && $l['target_positions'] !== null && $l['target_positions'] !== ''): ?>
            <div>
              <div class="tc-section-label">Хочет взамен</div>
              <div class="pos-badges">
                <?php foreach (explode(',', $l['target_positions']) as $tp): $tp = trim($tp); if ($tp === '') continue; ?>
                  <span class="pos-badge"><?php echo tc_h($tp); ?></span>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
          <?php if ($price_mln !== ''): ?>
            <div class="tc-info-row"><span class="info-pill">Доплата: <b><?php echo tc_money($l['price_hint']); ?></b></span></div>
          <?php endif; ?>

        <?php else: /* want */ ?>
          <?php if ($l['target_positions'] !== null && $l['target_positions'] !== ''): ?>
            <div>
              <div class="tc-section-label">Ищет на позиции</div>
              <div class="pos-badges">
                <?php foreach (explode(',', $l['target_positions']) as $tp): $tp = trim($tp); if ($tp === '') continue; ?>
                  <span class="pos-badge"><?php echo tc_h($tp); ?></span>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
          <div class="tc-info-row">
            <?php if ($l['age_min'] !== null || $l['age_max'] !== null): ?>
              <span class="info-pill">Возраст:
                <b><?php
                  if ($l['age_min'] !== null && $l['age_max'] !== null) echo intval($l['age_min']) . '–' . intval($l['age_max']);
                  elseif ($l['age_min'] !== null) echo 'от ' . intval($l['age_min']);
                  else echo 'до ' . intval($l['age_max']);
                ?></b>
              </span>
            <?php endif; ?>
            <?php if ($price_mln !== ''): ?>
              <span class="info-pill">Бюджет: <b>до <?php echo tc_money($l['price_hint']); ?></b></span>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($l['note'] !== null && trim($l['note']) !== ''): ?>
          <div class="tc-note"><?php echo tc_h($l['note']); ?></div>
        <?php endif; ?>

        <div class="tc-reactions" data-listing="<?php echo $lid; ?>"></div>

        <div class="tc-card-foot">
          <?php $tc_club_logo = 'uploads/logos/' . intval($l['club_id']) . '.png'; ?>
          <span class="tc-club"><?php if (file_exists($tc_club_logo)): ?><img class="tc-club-logo" src="<?php echo tc_h($tc_club_logo); ?>" alt=""><?php else: ?><i class="fa-solid fa-shield-halved" style="opacity:.6;"></i><?php endif; ?> <b><?php echo tc_h($l['club_name']); ?></b><?php echo !empty($l['username']) ? ' · ' . tc_h($l['username']) : ''; ?></span>
          <div class="owner-actions">
            <?php if ($is_priv && !$is_closed): /* поднять наверх — только администрация */ ?>
              <form method="post"><input type="hidden" name="action" value="bump"><input type="hidden" name="listing_id" value="<?php echo $lid; ?>"><button class="icon-btn admin" title="Поднять наверх (админ)"><i class="fa-solid fa-arrow-up"></i></button></form>
            <?php endif; ?>
            <?php if ($is_mine): ?>
              <?php if ($is_closed): ?>
                <form method="post"><input type="hidden" name="action" value="reopen"><input type="hidden" name="listing_id" value="<?php echo $lid; ?>"><button class="icon-btn" title="Снова активно"><i class="fa-solid fa-rotate-left"></i></button></form>
              <?php else: ?>
                <form method="post"><input type="hidden" name="action" value="close"><input type="hidden" name="listing_id" value="<?php echo $lid; ?>"><button class="icon-btn" title="Снять"><i class="fa-solid fa-eye-slash"></i></button></form>
              <?php endif; ?>
              <form method="post" onsubmit="return confirm('Удалить объявление безвозвратно?');"><input type="hidden" name="action" value="delete"><input type="hidden" name="listing_id" value="<?php echo $lid; ?>"><button class="icon-btn danger" title="Удалить"><i class="fa-solid fa-trash"></i></button></form>
            <?php elseif ($is_priv): ?>
              <form method="post" onsubmit="return confirm('Удалить объявление безвозвратно?');"><input type="hidden" name="action" value="delete"><input type="hidden" name="listing_id" value="<?php echo $lid; ?>"><button class="icon-btn danger" title="Удалить (админ)"><i class="fa-solid fa-trash"></i></button></form>
            <?php endif; ?>
            <?php if (!$is_mine): ?>
              <?php if (!empty($l['vk_url'])): ?>
                <a class="contact-btn vk" href="<?php echo tc_h($l['vk_url']); ?>" target="_blank" rel="noopener"><i class="fa-brands fa-vk"></i> VK</a>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
    </div>

    <div class="empty-state" id="emptyState" style="display:none;">
      <i class="fa-solid fa-inbox"></i>
      <h3>Объявлений не найдено</h3>
      <p>Попробуйте изменить фильтры или создайте первое объявление.</p>
    </div>
  </main>
</div>

<!-- ===== Модалка создания ===== -->
<div class="modal-overlay" id="createModal">
  <div class="modal">
    <div class="modal-title">Новое объявление</div>
    <div class="modal-sub">Выберите тип и заполните поля. Объявление видно всем клубам.</div>
    <?php if ($club_id <= 0): ?>
      <div class="pm5-notice err"><strong>У вас нет клуба — создавать объявления нельзя.</strong></div>
    <?php else: ?>
    <form method="post" id="createForm">
      <input type="hidden" name="action" value="create">

      <div class="field">
        <label>Тип объявления</label>
        <div class="type-pick">
          <label><input type="radio" name="type" value="sell" checked onchange="tcSwitchType('sell')"><span class="tp-box"><i class="fa-solid fa-tag"></i> Продам</span></label>
          <label><input type="radio" name="type" value="loan" onchange="tcSwitchType('loan')"><span class="tp-box"><i class="fa-solid fa-clock-rotate-left"></i> Аренда</span></label>
          <label><input type="radio" name="type" value="want" onchange="tcSwitchType('want')"><span class="tp-box"><i class="fa-solid fa-magnifying-glass"></i> Ищу</span></label>
          <label><input type="radio" name="type" value="exchange" onchange="tcSwitchType('exchange')"><span class="tp-box"><i class="fa-solid fa-right-left"></i> Обмен</span></label>
        </div>
      </div>

      <!-- SELL -->
      <div class="tc-subgroup show" data-group="sell">
        <div class="field">
          <label>Игрок на продажу</label>
          <select name="player_id">
            <option value="">— выберите из своего клуба —</option>
            <?php foreach ($my_roster as $pr): ?>
              <option value="<?php echo intval($pr['id']); ?>"><?php echo tc_h($pr['name']); ?> (<?php echo tc_h(pm5_display_position($pr['position'])); ?>, <?php echo intval($pr['age']); ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>Ориентир по цене (млн), необязательно</label>
          <input type="number" name="price_hint" min="0" step="0.5" placeholder="напр. 12.5" form="createForm">
        </div>
      </div>

      <!-- LOAN -->
      <div class="tc-subgroup" data-group="loan">
        <div class="field">
          <label>Игрок в аренду</label>
          <select name="player_id" disabled>
            <option value="">— выберите из своего клуба —</option>
            <?php foreach ($my_roster as $pr): ?>
              <option value="<?php echo intval($pr['id']); ?>"><?php echo tc_h($pr['name']); ?> (<?php echo tc_h(pm5_display_position($pr['position'])); ?>, <?php echo intval($pr['age']); ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>Стоимость аренды (млн), необязательно</label>
          <input type="number" name="price_hint" min="0" step="0.5" placeholder="напр. 3" form="createForm" disabled>
        </div>
      </div>

      <!-- WANT -->
      <div class="tc-subgroup" data-group="want">
        <div class="field">
          <label>Какие позиции ищете</label>
          <div class="pos-pick">
            <?php foreach ($TC_POSITIONS as $grp_name => $codes): ?>
              <div class="pos-pick-group">
                <span class="pg-label"><?php echo tc_h($grp_name); ?></span>
                <?php foreach ($codes as $code): ?>
                  <label class="pos-opt"><input type="checkbox" name="positions[]" value="<?php echo $code; ?>"><span><?php echo $code; ?></span></label>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="field">
          <label>Возраст (необязательно)</label>
          <div class="age-row">
            <input type="number" name="age_min" min="14" max="45" placeholder="от">
            <span class="price-sep">—</span>
            <input type="number" name="age_max" min="14" max="45" placeholder="до">
          </div>
        </div>
        <div class="field">
          <label>Бюджет (млн), необязательно</label>
          <input type="number" name="price_hint" min="0" step="0.5" placeholder="до скольки готовы потратить" form="createForm" disabled>
        </div>
      </div>

      <!-- EXCHANGE -->
      <div class="tc-subgroup" data-group="exchange">
        <div class="field">
          <label>Кого отдаёте (свои игроки, можно несколько)</label>
          <select name="offer_players[]" multiple size="6" style="min-height:120px;">
            <?php foreach ($my_roster as $pr): ?>
              <option value="<?php echo intval($pr['id']); ?>"><?php echo tc_h($pr['name']); ?> (<?php echo tc_h(pm5_display_position($pr['position'])); ?>, <?php echo intval($pr['age']); ?>)</option>
            <?php endforeach; ?>
          </select>
          <div style="font-size:11px;color:var(--text-muted);margin-top:6px;">Ctrl/Cmd — выбрать несколько</div>
        </div>
        <div class="field">
          <label>Хотите взамен на позиции (необязательно)</label>
          <div class="pos-pick">
            <?php foreach ($TC_POSITIONS as $grp_name => $codes): ?>
              <div class="pos-pick-group">
                <span class="pg-label"><?php echo tc_h($grp_name); ?></span>
                <?php foreach ($codes as $code): ?>
                  <label class="pos-opt"><input type="checkbox" name="ex_positions[]" value="<?php echo $code; ?>"><span><?php echo $code; ?></span></label>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="field">
          <label>Доплата с вашей стороны (млн), необязательно</label>
          <input type="number" name="price_hint" min="0" step="0.5" placeholder="напр. 5" form="createForm" disabled>
        </div>
      </div>

      <div class="field">
        <label>Комментарий</label>
        <textarea name="note" maxlength="500" placeholder="Условия, пожелания, контакт для связи…"></textarea>
      </div>

      <div class="modal-actions">
        <button type="button" class="pm5-btn-secondary" onclick="closeCreateModal()">Отмена</button>
        <button type="submit" class="pm5-btn-primary"><i class="fa-solid fa-paper-plane"></i> Опубликовать</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>

<script>
var POSITION_GROUPS = { GK:['GK'], DEF:['CB','SB','WB'], MID:['DM','CM','AM','SM'], ATT:['WG','WF','SS','CF'] };

/* ---------- Модалка ---------- */
function openCreateModal(){ document.getElementById('createModal').classList.add('open'); }
function closeCreateModal(){ document.getElementById('createModal').classList.remove('open'); }
document.getElementById('createModal').addEventListener('click', function(e){ if (e.target === this) closeCreateModal(); });

function tcSwitchType(type){
  var groups = document.querySelectorAll('.tc-subgroup');
  for (var i=0;i<groups.length;i++){
    var show = groups[i].getAttribute('data-group') === type;
    groups[i].classList.toggle('show', show);
    // отключаем поля скрытых групп, чтобы не слать конфликтующие price_hint/positions
    var fields = groups[i].querySelectorAll('input, select, textarea');
    for (var j=0;j<fields.length;j++){ fields[j].disabled = !show; }
  }
}
// Инициализация: активна группа sell
tcSwitchType('sell');

// Для «обмена» отправляем выбранные позиции под именем positions[]
var createForm = document.getElementById('createForm');
if (createForm){
  createForm.addEventListener('submit', function(){
    var type = (createForm.querySelector('input[name=type]:checked')||{}).value;
    if (type === 'exchange'){
      var exGroup = document.querySelector('.tc-subgroup[data-group=exchange]');
      var checks = exGroup.querySelectorAll('input[name="ex_positions[]"]:checked');
      for (var i=0;i<checks.length;i++){
        var hid = document.createElement('input');
        hid.type='hidden'; hid.name='positions[]'; hid.value=checks[i].value;
        createForm.appendChild(hid);
      }
    }
  });
}

/* ---------- Фильтры ---------- */
var activeTypes = {}, activePosGroups = {}, mineOnly = false;

function bindChips(){
  var chips = document.querySelectorAll('.filters-extra .chip');
  for (var i=0;i<chips.length;i++){
    chips[i].addEventListener('click', function(){
      if (this.hasAttribute('data-type')){
        var t = this.getAttribute('data-type');
        activeTypes[t] = !activeTypes[t];
        this.classList.toggle('active', activeTypes[t]);
      } else if (this.hasAttribute('data-pos-group')){
        var g = this.getAttribute('data-pos-group');
        activePosGroups[g] = !activePosGroups[g];
        this.classList.toggle('active', activePosGroups[g]);
      } else if (this.hasAttribute('data-mine')){
        mineOnly = !mineOnly;
        this.classList.toggle('active', mineOnly);
      }
      applyFilters();
    });
  }
  document.getElementById('tcSearch').addEventListener('input', applyFilters);
  document.getElementById('priceMin').addEventListener('input', applyFilters);
  document.getElementById('priceMax').addEventListener('input', applyFilters);
}

function activeList(obj){ var r=[]; for (var k in obj){ if (obj[k]) r.push(k); } return r; }

function applyFilters(){
  var q = document.getElementById('tcSearch').value.toLowerCase().trim();
  var pmin = parseFloat(document.getElementById('priceMin').value);
  var pmax = parseFloat(document.getElementById('priceMax').value);
  var types = activeList(activeTypes);
  var groups = activeList(activePosGroups);

  // разворачиваем группы позиций в конкретные коды
  var wantPos = {};
  for (var i=0;i<groups.length;i++){
    var codes = POSITION_GROUPS[groups[i]] || [];
    for (var j=0;j<codes.length;j++){ wantPos[codes[j]] = true; }
  }

  var cards = document.querySelectorAll('#cardsGrid .tc-card');
  var shown = 0;
  for (var c=0;c<cards.length;c++){
    var card = cards[c];
    var ok = true;

    if (types.length && types.indexOf(card.getAttribute('data-type')) === -1) ok = false;
    if (ok && mineOnly && card.getAttribute('data-mine') !== '1') ok = false;
    if (ok && q && card.getAttribute('data-search').indexOf(q) === -1) ok = false;

    if (ok && groups.length){
      var cardPos = (card.getAttribute('data-positions')||'').split(',');
      var match = false;
      for (var p=0;p<cardPos.length;p++){ if (wantPos[cardPos[p].trim()]){ match = true; break; } }
      if (!match) ok = false;
    }

    if (ok && (!isNaN(pmin) || !isNaN(pmax))){
      var priceAttr = card.getAttribute('data-price');
      if (priceAttr === '' ){ ok = false; }
      else {
        var price = parseFloat(priceAttr);
        if (!isNaN(pmin) && price < pmin) ok = false;
        if (!isNaN(pmax) && price > pmax) ok = false;
      }
    }

    card.style.display = ok ? '' : 'none';
    if (ok) shown++;
  }
  document.getElementById('tcCount').textContent = shown;
  document.getElementById('emptyState').style.display = (shown === 0) ? 'block' : 'none';
  document.getElementById('cardsGrid').style.display = (shown === 0) ? 'none' : 'grid';
}

function resetFilters(){
  activeTypes = {}; activePosGroups = {}; mineOnly = false;
  var chips = document.querySelectorAll('.filters-extra .chip.active');
  for (var i=0;i<chips.length;i++){ chips[i].classList.remove('active'); }
  document.getElementById('tcSearch').value = '';
  document.getElementById('priceMin').value = '';
  document.getElementById('priceMax').value = '';
  applyFilters();
}

bindChips();
applyFilters();

/* ---------- Реакции на лоты (как в Telegram) ---------- */
var REACT_EMOJI = <?php echo json_encode(tc_reaction_map()); ?>;
var REACT_ORDER = <?php echo json_encode(array_keys(tc_reaction_map())); ?>;
var TC_REACT    = <?php echo json_encode((object)$react_js); ?>;

function buildReactions(container){
  var lid = container.getAttribute('data-listing');
  var data = TC_REACT[lid] || [];
  var html = '', i;
  for (i=0;i<data.length;i++){
    var r = data[i], emo = REACT_EMOJI[r.k] || '';
    html += '<button type="button" class="react-pill'+(r.m?' mine':'')+'" data-react="'+r.k+'">'
          + '<span class="re">'+emo+'</span><span class="rc">'+r.c+'</span></button>';
  }
  var picks = '';
  for (i=0;i<REACT_ORDER.length;i++){
    var k = REACT_ORDER[i], mine = false;
    for (var m=0;m<data.length;m++){ if (data[m].k===k && data[m].m){ mine=true; break; } }
    picks += '<span class="pick'+(mine?' mine':'')+'" data-react="'+k+'">'+(REACT_EMOJI[k]||'')+'</span>';
  }
  html += '<button type="button" class="react-add" title="Добавить реакцию">'
        + '<i class="fa-regular fa-face-smile"></i><span class="react-picker">'+picks+'</span></button>';
  container.innerHTML = html;
}

function closeReactPickers(){
  var ps = document.querySelectorAll('.react-picker.open');
  for (var i=0;i<ps.length;i++){ ps[i].classList.remove('open'); }
}

function reactToggle(lid, slug){
  var xhr = new XMLHttpRequest();
  xhr.open('POST', 'tc_react.php', true);
  xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
  xhr.onreadystatechange = function(){
    if (xhr.readyState !== 4) return;
    var res; try { res = JSON.parse(xhr.responseText); } catch(e){ return; }
    if (res && res.ok){
      TC_REACT[lid] = res.reactions || [];
      var cont = document.querySelector('.tc-reactions[data-listing="'+lid+'"]');
      if (cont) buildReactions(cont);
    }
  };
  xhr.send('action=toggle&listing_id='+encodeURIComponent(lid)+'&reaction='+encodeURIComponent(slug));
}

document.addEventListener('click', function(e){
  var pick = e.target.closest('.pick');
  if (pick){
    var c1 = pick.closest('.tc-reactions');
    if (c1){ reactToggle(c1.getAttribute('data-listing'), pick.getAttribute('data-react')); }
    closeReactPickers();
    return;
  }
  var pill = e.target.closest('.react-pill');
  if (pill){
    var c2 = pill.closest('.tc-reactions');
    if (c2){ reactToggle(c2.getAttribute('data-listing'), pill.getAttribute('data-react')); }
    return;
  }
  var add = e.target.closest('.react-add');
  if (add){
    var pk = add.querySelector('.react-picker');
    var wasOpen = pk && pk.classList.contains('open');
    closeReactPickers();
    if (pk && !wasOpen){ pk.classList.add('open'); }
    return;
  }
  closeReactPickers();
});

(function initReactions(){
  var conts = document.querySelectorAll('.tc-reactions');
  for (var i=0;i<conts.length;i++){ buildReactions(conts[i]); }
})();
</script>
</body>
</html>
