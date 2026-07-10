<?php
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();
require_once 'includes/auth.php';
require_once 'includes/db_old.php';

if (file_exists('includes/money_helpers.php')) {
    require_once 'includes/money_helpers.php';
}
require_once 'includes/helpers.php';
if (!function_exists('pm5_round_to_half_million')) {
    function pm5_round_to_half_million($amount) {
        $amount = floatval($amount);
        return intval(round($amount / 500000) * 500000);
    }
}
if (!function_exists('pm5_format_millions')) {
    function pm5_format_millions($amount) {
        $amount = pm5_round_to_half_million($amount);
        $millions = $amount / 1000000;
        if (abs($millions - round($millions)) < 0.00001) {
            return (string)intval(round($millions));
        }
        $text = number_format($millions, 1, ',', '');
        return rtrim(rtrim($text, '0'), ',');
    }
}

if (file_exists('includes/check_transfer_window.php')) {
    require_once 'includes/check_transfer_window.php';
}

// Получаем текущее трансферное окно
$window = null;
$window_id = null;
$no_window_msg = null;

// pm5_get_current_window() считает окно «живым» до 23:59 последнего дня:
// аренды/обмены доступны до 23:59, аукционы могут продолжаться по правилу 10 минут.
$_cw_temp = function_exists('pm5_get_current_window') ? pm5_get_current_window() : null;
if ($_cw_temp) {
    $window = $_cw_temp;
    $window_id = $_cw_temp['id'];
}

// Период выкупов (0–48ч ТО) vs аренд/обменов (48ч – 23:59 последнего дня).
$tm_loan_exchange_open = false;
$tm_is_buyout_period = false;
if ($window) {
    $tm_start_ts = strtotime($window['start_time']);
    $tm_open_ts = $tm_start_ts + 48 * 3600;
    $tm_is_buyout_period = (time() < $tm_open_ts);
    if (function_exists('pm5_get_current_window')) {
        $tm_cw = pm5_get_current_window();
        $tm_loan_exchange_open = $tm_cw ? pm5_is_loan_exchange_open($tm_cw) : false;
    } else {
        $tm_loan_exchange_open = (time() >= $tm_open_ts);
    }
}

$current_club_id = 0;
if (isset($_SESSION['club_id'])) {
    $current_club_id = intval($_SESSION['club_id']);
}

if ($current_club_id <= 0 && isset($_SESSION['user']['club_id'])) {
    $current_club_id = intval($_SESSION['user']['club_id']);
}

if ($current_club_id <= 0 && isset($_SESSION['user']['id'])) {
    $current_user_id = intval($_SESSION['user']['id']);
    $my_club_res = mysql_query("SELECT club_id FROM users WHERE id = $current_user_id LIMIT 1", $db);
    if ($my_club_res && mysql_num_rows($my_club_res) > 0) {
        $my_club = mysql_fetch_assoc($my_club_res);
        $current_club_id = intval($my_club['club_id']);
    }
}

$is_admin = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');

// Бюджет текущего клуба
$current_club_budget = null;
$current_club_name = null;
if ($current_club_id > 0) {
    $cb_res = mysql_query("SELECT name, budget FROM clubs WHERE id = $current_club_id LIMIT 1", $db);
    if ($cb_res && mysql_num_rows($cb_res) > 0) {
        $cb_row = mysql_fetch_assoc($cb_res);
        $current_club_name = $cb_row['name'];
        $current_club_budget = floatval($cb_row['budget']);
    }
}

function format_price($value) {
    return pm5_format_millions($value) . ' млн';
}

function exchange_players_label($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    if (empty($ids)) {
        return '—';
    }

    $names = array();
    foreach ($ids as $id) {
        $res = mysql_query("SELECT name FROM players WHERE id = $id LIMIT 1", $db);
        if ($res && mysql_num_rows($res) > 0) {
            $row = mysql_fetch_assoc($res);
            $names[] = $row['name'];
        }
    }

    if (empty($names)) {
        return '—';
    }

    return implode(', ', $names);
}

function exchange_players_positions_label($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    if (empty($ids)) {
        return '—';
    }

    $positions = array();
    foreach ($ids as $id) {
        $res = mysql_query("SELECT position FROM players WHERE id = $id LIMIT 1", $db);
        if ($res && mysql_num_rows($res) > 0) {
            $row = mysql_fetch_assoc($res);
            $pos = trim((string)$row['position']);
            if ($pos !== '') {
                $positions[] = pm5_display_position($pos);
            }
        }
    }

    if (empty($positions)) {
        return '—';
    }

    return implode(', ', $positions);
}

function exchange_players_salary_label($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    if (empty($ids)) {
        return '—';
    }

    $sum_salary = 0;
    foreach ($ids as $id) {
        $res = mysql_query("SELECT salary FROM players WHERE id = $id LIMIT 1", $db);
        if ($res && mysql_num_rows($res) > 0) {
            $row = mysql_fetch_assoc($res);
            $sum_salary += intval($row['salary']);
        }
    }

    if ($sum_salary <= 0) {
        return '—';
    }

    return pm5_format_salary($sum_salary);
}

// Загружаем активные лоты
if ($window_id) {
    $listings_res = mysql_query("
        SELECT tl.*, p.name AS player_name, p.position, p.salary, p.id_sofifa,
               COALESCE(c.name, pc.name, 'Свободный агент') AS club_name,
               GREATEST(
                   COALESCE((SELECT MAX(b.bid_time) FROM transfer_bids b WHERE b.listing_id = tl.id), tl.created_at),
                   COALESCE(tl.last_price_update, tl.created_at)
               ) AS sort_ts
        FROM transfer_listings tl
        JOIN players p ON tl.player_id = p.id
        LEFT JOIN users u ON tl.seller_id = u.id
        LEFT JOIN clubs c ON u.club_id = c.id
        LEFT JOIN clubs pc ON p.club_id = pc.id
        WHERE tl.active = 1 AND tl.transfer_window_id = $window_id
        ORDER BY GREATEST(
                   COALESCE((SELECT MAX(b.bid_time) FROM transfer_bids b WHERE b.listing_id = tl.id), tl.created_at),
                   COALESCE(tl.last_price_update, tl.created_at)
                 ) DESC
    ", $db);

    // Обмены текущего ТО: по id окна, либо (для строк без window_id) по времени создания.
    $tm_ws = mysql_real_escape_string($window['start_time'], $db);
    $tm_we = mysql_real_escape_string($window['end_time'], $db);
    $exchanges_res = mysql_query("
        SELECT te.*, cf.name AS club_from_name, ct.name AS club_to_name,
               GREATEST(te.created_at, COALESCE(te.confirmed_at, te.created_at)) AS sort_ts
        FROM transfer_exchanges te
        JOIN clubs cf ON te.club_from_id = cf.id
        JOIN clubs ct ON te.club_to_id = ct.id
        WHERE te.status IN ('pending', 'approved')
          AND (
                te.transfer_window_id = $window_id
                OR ((te.transfer_window_id IS NULL OR te.transfer_window_id = 0)
                    AND te.created_at BETWEEN '$tm_ws' AND '$tm_we')
              )
        ORDER BY te.created_at DESC
    ", $db);

    $loan_listings_res = mysql_query("
        SELECT ll.*, p.name AS player_name, p.position, p.salary, p.id_sofifa, lc.name AS lender_club_name,
               COALESCE((SELECT MAX(b.bid_time) FROM transfer_loan_bids b WHERE b.listing_id = ll.id), ll.created_at) AS sort_ts
        FROM transfer_loan_listings ll
        JOIN players p ON p.id = ll.player_id
        JOIN clubs lc ON lc.id = ll.lender_club_id
        WHERE ll.status = 'active'
          AND ll.transfer_window_id = $window_id
        ORDER BY COALESCE((SELECT MAX(b.bid_time) FROM transfer_loan_bids b WHERE b.listing_id = ll.id), ll.created_at) DESC
    ", $db);

    $has_listings = ($listings_res && mysql_num_rows($listings_res) > 0);
    $has_exchanges = ($exchanges_res && mysql_num_rows($exchanges_res) > 0);
    $has_loan_listings = ($loan_listings_res && mysql_num_rows($loan_listings_res) > 0);
} else {
    $listings_res = false;
    $exchanges_res = false;
    $loan_listings_res = false;
    $has_listings = false;
    $has_exchanges = false;
    $has_loan_listings = false;
    $no_window_msg = "Сейчас трансферное окно не активно. Действия с игроками недоступны.";
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Трансферный рынок</title>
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
  text-decoration: none;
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
  max-width: 1280px; width: 100%;
  margin: 0 auto; padding: 32px 24px 60px;
  animation: fadeUp 0.6s var(--ease-out) both;
}
@keyframes fadeUp {
  from { opacity: 0; transform: translateY(20px); }
  to { opacity: 1; transform: translateY(0); }
}

/* Cards */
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

/* Page header */
.page-header {
  display: flex; align-items: flex-start; justify-content: space-between;
  gap: 16px; flex-wrap: wrap; margin-bottom: 20px;
}
.page-header-info h1 {
  font-size: 22px; font-weight: 700; letter-spacing: -0.01em;
  margin-bottom: 6px;
}
.page-header-info .sub {
  font-size: 13px; color: var(--text-muted); font-weight: 400;
}
.header-actions {
  display: flex; gap: 10px; flex-wrap: wrap; align-items: center;
}

/* Buttons */
.pm5-btn-primary {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 10px 18px; border-radius: var(--radius-md); border: none;
  cursor: pointer; font-family: var(--font-display);
  font-size: 12px; font-weight: 700;
  letter-spacing: 0.08em; text-transform: uppercase;
  color: #05060a; text-decoration: none;
  background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 40%, #78c81f 100%);
  box-shadow: 0 4px 20px rgba(181,255,59,0.2);
  transition: transform 0.2s var(--ease-spring), box-shadow 0.3s var(--ease-out);
}
.pm5-btn-primary:hover { transform: scale(1.03); box-shadow: 0 6px 30px rgba(181,255,59,0.3); }
.pm5-btn-primary:active { transform: scale(0.98); }
.pm5-btn-primary i { color: #05060a; }

.pm5-btn-secondary {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 10px 14px; border-radius: var(--radius-md);
  border: 1px solid rgba(255,255,255,0.08); background: rgba(3,5,12,0.7);
  color: var(--text-main); font-family: var(--font-display);
  font-size: 11px; font-weight: 600; letter-spacing: 0.06em;
  text-transform: uppercase; text-decoration: none; cursor: pointer;
  transition: all 0.25s var(--ease-out);
}
.pm5-btn-secondary:hover {
  border-color: var(--border-glow); background: rgba(181,255,59,0.06);
  box-shadow: var(--shadow-accent); transform: translateY(-1px);
}
.pm5-btn-secondary i { color: var(--accent); }

.pm5-btn-danger {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 8px 12px; border-radius: var(--radius-md);
  border: 1px solid rgba(255,92,92,0.3); background: rgba(255,92,92,0.08);
  color: var(--danger); font-family: var(--font-display);
  font-size: 11px; font-weight: 600; letter-spacing: 0.06em;
  text-transform: uppercase; text-decoration: none; cursor: pointer;
  transition: all 0.25s var(--ease-out);
}
.pm5-btn-danger:hover {
  border-color: rgba(255,92,92,0.6); background: rgba(255,92,92,0.14);
  box-shadow: 0 4px 20px rgba(255,92,92,0.1); transform: translateY(-1px);
}

/* Badge / Tag */
.pm5-badge {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 8px 14px; border-radius: var(--radius-pill);
  background: rgba(5,6,10,0.6); border: 1px solid var(--border-subtle);
  font-size: 12px; font-weight: 500; color: var(--text-muted);
  white-space: nowrap;
}
.pm5-badge b {
  color: var(--accent); font-weight: 700;
  text-shadow: 0 0 18px rgba(181,255,59,0.18);
}

.pm5-budget-chip {
  display: inline-flex; align-items: center; gap: 10px;
  padding: 8px 14px; border-radius: var(--radius-pill);
  background: rgba(181,255,59,0.06); border: 1px solid rgba(181,255,59,0.22);
  font-size: 12px; font-weight: 500; color: var(--text-muted);
  white-space: nowrap; text-decoration: none;
  transition: all .2s var(--ease-out);
}
.pm5-budget-chip i { color: var(--accent); font-size: 12px; }
.pm5-budget-chip .lbl { font-size: 10px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: var(--text-muted); }
.pm5-budget-chip b {
  color: var(--accent); font-weight: 700; font-family: var(--font-mono);
  text-shadow: 0 0 18px rgba(181,255,59,0.18);
}
.pm5-budget-chip:hover {
  background: rgba(181,255,59,0.10); border-color: rgba(181,255,59,0.35);
  transform: translateY(-1px); box-shadow: var(--shadow-accent);
}

/* Notice */
.pm5-notice {
  padding: 14px 18px; border-radius: var(--radius-lg);
  background: var(--accent-glow); border: 1px solid var(--border-glow);
  color: var(--text-muted); font-size: 13px; line-height: 1.5;
  position: relative;
}
.pm5-notice::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent, rgba(181,255,59,0.3), transparent);
}
.pm5-notice strong { color: var(--text-main); }

/* Inputs */
.pm5-input {
  padding: 10px 14px; border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03); color: var(--text-main);
  font-family: var(--font-display); font-size: 13px; outline: none;
  transition: border-color 0.3s, box-shadow 0.3s;
}
.pm5-input::placeholder { color: rgba(139,144,160,0.6); }
.pm5-input:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }

/* Filters bar */
.filters-bar {
  display: flex; align-items: center; justify-content: space-between;
  gap: 12px; flex-wrap: wrap; margin-bottom: 12px;
}
.filters-left {
  display: flex; align-items: center; gap: 10px; flex-wrap: wrap; flex: 1;
}
.filters-right {
  display: flex; align-items: center; gap: 10px;
}
.input-search {
  min-width: min(480px, 60vw); flex: 1;
}

/* Extra filters row */
.filters-extra {
  display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
  margin-bottom: 20px;
}
.filter-group {
  display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
}
.filter-label {
  font-size: 10px; font-weight: 600; letter-spacing: 0.08em;
  text-transform: uppercase; color: var(--text-muted);
}
.pos-chip {
  display: inline-flex; align-items: center;
  padding: 7px 14px; border-radius: var(--radius-pill);
  border: 1px solid;
  font-family: var(--font-display);
  font-size: 11px; font-weight: 700;
  letter-spacing: 0.06em; cursor: pointer;
  transition: all 0.2s var(--ease-out);
  user-select: none;
}
.pos-chip { background: rgba(255,255,255,0.04); border-color: rgba(255,255,255,0.12); color: var(--text-muted, #8b90a0); }
.pos-chip:hover { filter: brightness(1.2); color: var(--text-main, #f5f7ff); }
.type-chip { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; cursor: pointer; border: 1px solid rgba(255,255,255,0.12); background: rgba(255,255,255,0.04); color: var(--text-muted, #8b90a0); transition: filter .15s, box-shadow .15s, border-color .15s; user-select: none; }
.type-chip:hover { filter: brightness(1.2); color: var(--text-main, #f5f7ff); }
.type-chip[data-lot-type="auction"].active  { background: rgba(181,255,59,0.22); border-color: #b5ff3b; color: #b5ff3b; }
.type-chip[data-lot-type="buyout"].active   { background: rgba(255,92,92,0.22); border-color: #ff5c5c; color: #ff5c5c; }
.type-chip[data-lot-type="draft"].active    { background: rgba(96,165,250,0.22); border-color: #60a5fa; color: #60a5fa; }
.type-chip[data-lot-type="released"].active { background: rgba(251,191,36,0.22); border-color: #fbbf24; color: #fbbf24; }
.type-chip[data-lot-type="loan"].active     { background: rgba(251,146,60,0.22); border-color: #fb923c; color: #fb923c; }
.type-chip[data-lot-type="exchange"].active { background: rgba(167,139,250,0.22); border-color: #a78bfa; color: #a78bfa; }
.pos-chip.active[data-pos-group="GK"]  { background: rgba(255,159,67,0.28); border-color: #ff9f43; box-shadow: 0 0 10px rgba(255,159,67,0.25); }
.pos-chip.active[data-pos-group="DEF"] { background: rgba(96,165,250,0.28); border-color: #60a5fa; box-shadow: 0 0 10px rgba(96,165,250,0.25); }
.pos-chip.active[data-pos-group="MID"] { background: rgba(181,255,59,0.28); border-color: #b5ff3b; box-shadow: 0 0 10px rgba(181,255,59,0.25); }
.pos-chip.active[data-pos-group="ATT"] { background: rgba(255,92,92,0.28); border-color: #ff5c5c; box-shadow: 0 0 10px rgba(255,92,92,0.25); }
.price-input {
  width: 90px; padding: 8px 10px;
  border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03);
  color: var(--text-main);
  font-family: var(--font-mono);
  font-size: 12px; outline: none;
  text-align: center;
  transition: border-color 0.3s, box-shadow 0.3s;
}
.price-input::placeholder { color: rgba(139,144,160,0.6); }
.price-input:focus { border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft); }
.price-sep { color: var(--text-muted); font-size: 12px; }
.price-suffix { font-size: 11px; color: var(--text-muted); margin-left: 2px; }

/* Table */
.table-card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px);
  -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  box-shadow: var(--shadow-card);
  position: relative; overflow: hidden;
}
.table-card::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent 0%, rgba(181,255,59,0.2) 50%, transparent 100%);
  z-index: 1;
}
.table-wrap {
  overflow-x: auto;
}

table {
  width: 100%; border-collapse: collapse; min-width: 1060px;
}
th, td {
  padding: 12px 10px; font-size: 13px;
  border-bottom: 1px solid rgba(255,255,255,0.04);
  text-align: center; vertical-align: middle;
}
th {
  position: sticky; top: 0; z-index: 1;
  background: rgba(5,6,10,0.92);
  color: var(--text-muted); font-weight: 600;
  font-size: 10px; text-transform: uppercase;
  letter-spacing: 0.08em;
  border-bottom: 1px solid var(--border-subtle);
}
tbody tr {
  transition: background 0.25s var(--ease-out);
}
tbody tr:hover td {
  background: rgba(181,255,59,0.03);
}
td a {
  color: var(--text-main); text-decoration: none;
  border-bottom: 1px solid transparent;
  transition: border-color 0.2s;
}
td a:hover { border-bottom-color: rgba(181,255,59,0.55); }

/* Player photo in table */
.player-thumb {
  width: 36px; height: 36px; border-radius: 50%;
  object-fit: cover; vertical-align: middle;
  background: linear-gradient(145deg, #1d2235, #0b0d18);
  border: 1px solid rgba(255,255,255,0.08);
}

.player-cell {
  display: inline-flex; align-items: center; gap: 10px;
}

/* Highlight current bidder */
.highlight {
  background: rgba(181,255,59,0.08) !important;
  box-shadow: inset 0 0 0 1px rgba(181,255,59,0.18);
  border-radius: var(--radius-sm);
}

.countdown {
  font-family: var(--font-mono); font-size: 13px; font-weight: 500;
  color: var(--accent); letter-spacing: 0.04em;
}
.countdown.inactive {
  color: var(--text-muted); font-style: italic;
  font-family: var(--font-display);
}

/* Type badges */
.type-tag {
  display: inline-block; padding: 4px 10px;
  border-radius: var(--radius-pill);
  font-size: 11px; font-weight: 600; letter-spacing: 0.04em;
}
.type-auction { background: rgba(96,165,250,0.12); border: 1px solid rgba(96,165,250,0.3); color: #60a5fa; }
.type-draft { background: rgba(181,255,59,0.12); border: 1px solid rgba(181,255,59,0.3); color: #b5ff3b; }
.type-buyout { background: rgba(255,159,67,0.12); border: 1px solid rgba(255,159,67,0.3); color: #ff9f43; }
.type-loan { background: rgba(168,85,247,0.12); border: 1px solid rgba(168,85,247,0.3); color: #a855f7; }
.type-exchange { background: rgba(255,92,92,0.12); border: 1px solid rgba(255,92,92,0.3); color: #ff5c5c; }
.type-released { background: rgba(255,159,67,0.12); border: 1px solid rgba(255,159,67,0.3); color: #ff9f43; }

/* Footer */
.footer-actions {
  margin-top: 24px; display: flex; justify-content: center;
  gap: 10px; flex-wrap: wrap;
}

/* Modal */
.modal {
  display: none; position: fixed; inset: 0;
  background: rgba(0,0,0,0.6);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  z-index: 9999;
}
.modal-card {
  width: min(520px, calc(100% - 32px));
  margin: 100px auto;
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px);
  -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  box-shadow: 0 30px 80px rgba(0,0,0,0.65);
  padding: 24px;
  position: relative; overflow: hidden;
}
.modal-card::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent 0%, rgba(181,255,59,0.25) 50%, transparent 100%);
}
.modal-title {
  margin: 0; font-size: 18px; font-weight: 700; letter-spacing: -0.01em;
}
.modal-sub {
  margin-top: 10px; color: var(--text-muted); font-size: 13px; line-height: 1.5;
}
.modal-actions {
  display: flex; gap: 10px; justify-content: flex-end;
  flex-wrap: wrap; margin-top: 16px;
}

/* Responsive */
@media (max-width: 820px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 20px 14px 40px; }
  .page-header { flex-direction: column; }
  .header-actions { width: 100%; justify-content: flex-start; }
  .filters-bar { flex-direction: column; align-items: stretch; }
  .input-search { min-width: 100%; }
}
</style>
</head>

<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">
  <main class="main-layout">
    <?php require_once 'includes/transfer_stats_panel.php'; ?>
    <?php require_once 'includes/chat_panel.php'; ?>


    <!-- Page Header -->
    <div class="page-header">
      <div class="page-header-info">
        <h1>Трансферный рынок</h1>
        <div class="sub">Актуальные лоты текущего окна, ставки и таймеры</div>
      </div>
      <div class="header-actions">
        <?php if ($window): ?>
          <a class="pm5-btn-primary" href="draft.php">
            <i class="fa-solid fa-wand-magic-sparkles"></i> Драфт
          </a>
          <?php if ($tm_loan_exchange_open): ?>
            <a class="pm5-btn-primary" href="exchange_create.php">
              <i class="fa-solid fa-right-left"></i> Обмен
            </a>
          <?php else: ?>
            <span class="pm5-btn-primary" style="opacity:.5;cursor:not-allowed;" title="Обмены откроются через 48 часов от начала ТО, после закрытия выкупов">
              <i class="fa-solid fa-right-left"></i> Обмен (после выкупов)
            </span>
          <?php endif; ?>
          <a class="pm5-btn-primary" href="released.php">
            <i class="fa-solid fa-user-slash"></i> Уволенные
          </a>
        <?php endif; ?>
        <?php if ($current_club_budget !== null): ?>
          <a class="pm5-budget-chip" href="club.php?club_id=<?php echo intval($current_club_id); ?>" title="<?php echo htmlspecialchars($current_club_name, ENT_QUOTES, 'UTF-8'); ?>">
            <i class="fa-solid fa-wallet"></i>
            <span class="lbl">Бюджет</span>
            <b><?php echo pm5_format_millions($current_club_budget); ?> млн</b>
          </a>
        <?php endif; ?>
        <?php if ($window): ?>
          <div class="pm5-badge">
            <span>Окно:</span>
            <b><?php echo htmlspecialchars($window['name']); ?></b>
          </div>
        <?php else: ?>
          <div class="pm5-badge"><span>Окно:</span> <b>не активно</b></div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($window): ?>
      <div class="pm5-notice" style="margin-bottom: 20px;">
        <strong>Период проведения ТО:</strong>
        <?php
          echo htmlspecialchars(pm5_format_dt($window['start_time'], 'd.m.Y H:i')) . ' — ' . htmlspecialchars(pm5_format_dt($window['end_time'], 'd.m.Y H:i'));
        ?>
        (<?php echo htmlspecialchars(pm5_tz_label()); ?>)
      </div>
    <?php endif; ?>

    <?php if ($no_window_msg): ?>
      <div class="pm5-notice" style="margin-bottom: 20px;">
        <strong><?php echo htmlspecialchars($no_window_msg); ?></strong>
      </div>
    <?php endif; ?>

    <?php if ($has_listings || $has_exchanges || $has_loan_listings): ?>

      <!-- SEARCH / FILTERS -->
      <div class="filters-bar">
        <div class="filters-left">
          <input id="lotSearch" class="pm5-input input-search" type="text"
                 placeholder="Поиск по лотам: игрок, клуб, позиция, тип трансфера"
                 autocomplete="off">
          <button type="button" class="pm5-btn-secondary" onclick="clearLotSearch()">
            <i class="fa-solid fa-xmark"></i> Очистить
          </button>
        </div>
        <div class="filters-right">
          <div class="pm5-badge" id="lotCountBadge">
            <span>Показано:</span> <b id="lotCount">0 / 0</b>
          </div>
        </div>
      </div>

      <!-- EXTRA FILTERS (positions + price) -->
      <div class="filters-extra">
        <div class="filter-group">
          <span class="filter-label">Позиция:</span>
          <span class="pos-chip" data-pos-group="GK" title="Вратари">ВРТ</span>
          <span class="pos-chip" data-pos-group="DEF" title="Защитники (CB, SB)">ЗАЩ</span>
          <span class="pos-chip" data-pos-group="MID" title="Полузащитники (DM, CM, AM, SM, WB)">ПЗЩ</span>
          <span class="pos-chip" data-pos-group="ATT" title="Нападающие (CF, WF, WG)">НАП</span>
        </div>
        <div class="filter-group">
          <span class="filter-label">Тип:</span>
          <span class="type-chip" data-lot-type="auction"  title="Аукционы">Аукцион</span>
          <span class="type-chip" data-lot-type="buyout"   title="Выкупы">Выкуп</span>
          <span class="type-chip" data-lot-type="draft"    title="Драфты">Драфт</span>
          <span class="type-chip" data-lot-type="released" title="Уволенные игроки">Уволенный</span>
          <span class="type-chip" data-lot-type="loan"     title="Аренды">Аренда</span>
          <span class="type-chip" data-lot-type="exchange" title="Обмены">Обмен</span>
        </div>
        <div class="filter-group">
          <span class="filter-label">Цена:</span>
          <input id="priceMin" class="price-input" type="number" min="0" step="0.5" placeholder="от" autocomplete="off">
          <span class="price-sep">—</span>
          <input id="priceMax" class="price-input" type="number" min="0" step="0.5" placeholder="до" autocomplete="off">
          <span class="price-suffix">млн</span>
          <button type="button" class="pm5-btn-secondary" onclick="resetAllFilters()" style="padding:6px 10px; font-size:10px;">
            <i class="fa-solid fa-filter-circle-xmark"></i> Сбросить
          </button>
        </div>
      </div>

      <div class="table-card">
        <div class="table-wrap">
          <table id="lotsTable">
            <thead>
              <tr>
                <th></th>
                <th>Игрок</th>
                <th>Позиция</th>
                <th>Клуб</th>
                <th>Зарплата</th>
                <th>Старт</th>
                <th>Текущая ставка</th>
                <th>До завершения</th>
                <th>Тип</th>
              </tr>
            </thead>
            <tbody>
            <?php
              // Единый хронологический список: лоты + аренды + обмены, по времени активности
              $all_rows = array();
              if ($has_listings) { while ($r = mysql_fetch_assoc($listings_res)) { $all_rows[] = array('t'=>'listing','d'=>$r,'ts'=>strtotime($r['sort_ts'])); } }
              if ($has_loan_listings) { while ($r = mysql_fetch_assoc($loan_listings_res)) { $all_rows[] = array('t'=>'loan','d'=>$r,'ts'=>strtotime($r['sort_ts'])); } }
              if ($has_exchanges) { while ($r = mysql_fetch_assoc($exchanges_res)) { $all_rows[] = array('t'=>'exchange','d'=>$r,'ts'=>strtotime($r['sort_ts'])); } }
              usort($all_rows, function($a, $b) { if ($a['ts'] == $b['ts']) return 0; return ($a['ts'] < $b['ts']) ? 1 : -1; });
              foreach ($all_rows as $item):
                if ($item['t'] === 'listing'):
                  $row = $item['d'];
              ?>
              <?php
                $listing_id = $row['id'];
                $expires_at_ts = strtotime($row['expires_at']);

                $current_bid = '';
                $highlight = '';

                $bids_check = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_bids WHERE listing_id = " . intval($listing_id), $db);
                $bids = mysql_fetch_assoc($bids_check);
                $has_bids = ($bids['cnt'] > 0);

                if ($has_bids && $row['current_bid'] > 0) {
                    $bidder_res = mysql_query("
                        SELECT u.username, c.name AS club_name
                        FROM users u
                        JOIN clubs c ON u.club_id = c.id
                        WHERE u.id = " . intval($row['current_bidder_id']) . "
                        LIMIT 1
                    ", $db);

                    if ($bidder_res && mysql_num_rows($bidder_res) > 0) {
                        $bidder = mysql_fetch_assoc($bidder_res);
                        if (isset($_SESSION['user']['id']) && $row['current_bidder_id'] == $_SESSION['user']['id']) {
                            $highlight = 'highlight';
                        }
                        $current_bid = format_price($row['current_bid']) . " (" . htmlspecialchars($bidder['club_name']) . ")";
                    } else {
                        $current_bid = format_price($row['current_bid']);
                    }
                } else {
                    $current_bid = "ставок нет";
                }

                // Player photo
                if (!empty($row['id_sofifa']) && strlen((string)$row['id_sofifa']) >= 4) {
                    $sf_id = str_pad((string)$row['id_sofifa'], 6, '0', STR_PAD_LEFT);
                    $p_photo = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
                } else {
                    $p_photo = "img/players/default.png";
                }

                // Type label
                $is_draft = (strpos((string)$row['transfer_type'], 'draft') === 0);
                $is_buyout_type = !empty($row['is_buyout']);
                $is_released_type = ((string)$row['transfer_type'] === 'released');
                if ($is_draft) {
                    $type_label = 'Драфт';
                    $type_class = 'type-draft';
                } elseif ($is_released_type) {
                    $type_label = 'Уволенный';
                    $type_class = 'type-released';
                } elseif ($is_buyout_type) {
                    $type_label = 'Выкуп';
                    $type_class = 'type-buyout';
                } else {
                    $type_label = 'Аукцион';
                    $type_class = 'type-auction';
                }

                $listing_pos_disp = pm5_display_position($row['position']);
                $listing_start_price = intval($row['start_price']);
                $listing_current_bid = intval($row['current_bid']);
                $listing_type_key = $is_draft ? 'draft' : ($is_released_type ? 'released' : ($is_buyout_type ? 'buyout' : 'auction'));
              ?>

              <tr class="lot-row"
                  data-positions="<?php echo htmlspecialchars($listing_pos_disp); ?>"
                  data-lot-type="<?php echo htmlspecialchars($listing_type_key); ?>"
                  data-start-price="<?php echo $listing_start_price; ?>"
                  data-current-bid="<?php echo $listing_current_bid; ?>"
                  data-href="lot.php?id=<?php echo $listing_id; ?>">
                <td><img class="player-thumb" src="<?php echo htmlspecialchars($p_photo); ?>" alt="" loading="lazy"></td>
                <td><a href="lot.php?id=<?php echo $listing_id; ?>"><?php echo htmlspecialchars($row['player_name']); ?></a></td>
                <td><?php echo htmlspecialchars(pm5_display_position($row['position'])); ?></td>
                <td><?php echo htmlspecialchars($row['club_name']); ?></td>
                <td><?php echo pm5_format_salary($row['salary']); ?></td>
                <td><?php echo format_price($row['start_price']); ?></td>
                <td class="<?php echo $highlight; ?>"><?php echo $current_bid; ?></td>

                <td class="countdown<?php echo !$has_bids ? ' inactive' : ''; ?>"
                    <?php if ($has_bids) echo 'data-expires="' . $expires_at_ts . '"'; ?>>
                  <?php
                    if (!$has_bids) {
                        echo htmlspecialchars(pm5_format_dt($window['end_time'], 'd.m.Y H:i'));
                    }
                  ?>
                </td>

                <td><span class="type-tag <?php echo $type_class; ?>"><?php echo $type_label; ?></span></td>
              </tr>
            <?php
                elseif ($item['t'] === 'loan'):
                  $loan = $item['d'];
              ?>
              <?php
                $loan_expires_ts = strtotime($loan['expires_at']);

                $loan_highlight = '';
                if (!empty($loan['current_bidder_user_id'])) {
                    $loan_bidder_res = mysql_query("
                        SELECT name AS club_name
                        FROM clubs
                        WHERE id = " . intval($loan['current_bidder_club_id']) . "
                        LIMIT 1
                    ", $db);
                    $loan_bid_label = format_price(intval($loan['current_bid']));
                    if ($loan_bidder_res && mysql_num_rows($loan_bidder_res) > 0) {
                        $loan_bidder_row = mysql_fetch_assoc($loan_bidder_res);
                        $loan_bid_label .= " (" . htmlspecialchars($loan_bidder_row['club_name']) . ")";
                    }
                    if (isset($_SESSION['user']['id']) && $loan['current_bidder_user_id'] == $_SESSION['user']['id']) {
                        $loan_highlight = 'highlight';
                    }
                } else {
                    $loan_bid_label = 'ставок нет';
                }

                // Player photo
                if (!empty($loan['id_sofifa']) && strlen((string)$loan['id_sofifa']) >= 4) {
                    $sf_id = str_pad((string)$loan['id_sofifa'], 6, '0', STR_PAD_LEFT);
                    $p_photo = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
                } else {
                    $p_photo = "img/players/default.png";
                }

                $loan_pos_disp = pm5_display_position($loan['position']);
                $loan_start_price = intval($loan['start_price']);
                $loan_current_bid = intval($loan['current_bid']);
              ?>
              <tr class="lot-row"
                  data-positions="<?php echo htmlspecialchars($loan_pos_disp); ?>"
                  data-lot-type="loan"
                  data-start-price="<?php echo $loan_start_price; ?>"
                  data-current-bid="<?php echo $loan_current_bid; ?>"
                  data-href="loan_lot.php?id=<?php echo intval($loan['id']); ?>">
                <td><img class="player-thumb" src="<?php echo htmlspecialchars($p_photo); ?>" alt="" loading="lazy"></td>
                <td><a href="loan_lot.php?id=<?php echo intval($loan['id']); ?>"><?php echo htmlspecialchars($loan['player_name']); ?></a></td>
                <td><?php echo htmlspecialchars(pm5_display_position($loan['position'])); ?></td>
                <td><?php echo htmlspecialchars($loan['lender_club_name']); ?></td>
                <td><?php echo pm5_format_salary($loan['salary']); ?></td>
                <td><?php echo format_price($loan['start_price']); ?></td>
                <td class="<?php echo $loan_highlight; ?>"><?php echo $loan_bid_label; ?></td>
                <td class="countdown" data-expires="<?php echo $loan_expires_ts; ?>"></td>
                <td><span class="type-tag type-loan">Аренда</span></td>
              </tr>
            <?php
                else:
                  $exchange = $item['d'];
              ?>
              <?php
                $expires_at_ts = strtotime($exchange['expires_at']);
                $from_players = exchange_players_label($exchange['players_from'], $db);
                $to_players = exchange_players_label($exchange['players_to'], $db);
                $from_positions = exchange_players_positions_label($exchange['players_from'], $db);
                $to_positions = exchange_players_positions_label($exchange['players_to'], $db);
                $from_salary = exchange_players_salary_label($exchange['players_from'], $db);
                $to_salary = exchange_players_salary_label($exchange['players_to'], $db);
                $payment_label = 'без доплаты';

                if (intval($exchange['extra_payment']) > 0) {
                    if (intval($exchange['payment_from_club_id']) === intval($exchange['club_from_id'])) {
                        $payment_label = 'доплата от ' . htmlspecialchars($exchange['club_from_name']) . ': ' . format_price($exchange['extra_payment']);
                    } else {
                        $payment_label = 'доплата от ' . htmlspecialchars($exchange['club_to_name']) . ': ' . format_price($exchange['extra_payment']);
                    }
                }

                $exchange_positions_combined = trim($from_positions . ', ' . $to_positions, " ,");
                $exchange_extra = intval($exchange['extra_payment']);
              ?>
              <tr class="lot-row"
                  data-positions="<?php echo htmlspecialchars($exchange_positions_combined); ?>"
                  data-lot-type="exchange"
                  data-start-price="<?php echo $exchange_extra; ?>"
                  data-current-bid="0"
                  data-href="exchange_lot.php?id=<?php echo intval($exchange['id']); ?>">
                <td><i class="fa-solid fa-right-left" style="color: var(--accent); font-size: 16px;"></i></td>
                <td><a href="exchange_lot.php?id=<?php echo intval($exchange['id']); ?>"><?php echo htmlspecialchars($from_players); ?> &#8644; <?php echo htmlspecialchars($to_players); ?></a></td>
                <td><?php echo htmlspecialchars($from_positions); ?> &#8644; <?php echo htmlspecialchars($to_positions); ?></td>
                <td><?php echo htmlspecialchars($exchange['club_from_name']); ?> &#8644; <?php echo htmlspecialchars($exchange['club_to_name']); ?></td>
                <td><?php echo htmlspecialchars($from_salary); ?> &#8644; <?php echo htmlspecialchars($to_salary); ?></td>
                <td><?php echo htmlspecialchars(pm5_format_dt($exchange['created_at'], 'd.m.Y H:i')); ?></td>
                <td><?php echo $payment_label; ?></td>
                <?php if ($exchange['status'] === 'approved'): ?>
                  <td style="color: var(--accent);">&#10003; Подтверждён</td>
                <?php else: ?>
                  <td class="countdown" data-expires="<?php echo $expires_at_ts; ?>"></td>
                <?php endif; ?>
                <td>
                  <span class="type-tag type-exchange">Обмен</span>
                  <?php if ($exchange['status'] === 'pending' && $current_club_id === intval($exchange['club_to_id'])): ?>
                    <button type="button" class="pm5-btn-secondary" onclick="openExchangeConfirmModal(<?php echo intval($exchange['id']); ?>)" style="margin-left:6px; padding:5px 10px; font-size:10px;">Подтвердить</button>
                  <?php endif; ?>
                  <?php if ($is_admin && $exchange['status'] === 'approved'): ?>
                    <a class="pm5-btn-danger" href="admin_cancel_transfer.php?type=exchange&id=<?php echo intval($exchange['id']); ?>" style="margin-left:6px; padding:5px 10px; font-size:10px;">Отменить</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php
                endif;
              endforeach;
              ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php elseif ($window): ?>
      <div class="card" style="text-align: center; padding: 40px 22px;">
        <p style="color: var(--text-muted); font-size: 14px;">Пока нет активных лотов в этом окне.</p>
      </div>
    <?php endif; ?>

    <div class="footer-actions">
      <a href="index.php" class="pm5-btn-secondary"><i class="fa-solid fa-house"></i> На главную</a>
      <a href="transfer_market.php" class="pm5-btn-secondary"><i class="fa-solid fa-rotate-right"></i> Обновить</a>
    </div>

  </main>
</div>

<script>
function updateCountdowns() {
  var elements = document.querySelectorAll('.countdown[data-expires]');
  var now = Math.floor(Date.now() / 1000);

  elements.forEach(function(el) {
    var expires = parseInt(el.getAttribute('data-expires'), 10);
    var diff = expires - now;

    if (diff < 0) {
      el.textContent = '00:00:00';
    } else {
      var hours = Math.floor(diff / 3600);
      var minutes = Math.floor((diff % 3600) / 60);
      var seconds = diff % 60;
      el.textContent =
        String(hours).padStart(2, '0') + ':' +
        String(minutes).padStart(2, '0') + ':' +
        String(seconds).padStart(2, '0');
    }
  });
}
updateCountdowns();
setInterval(updateCountdowns, 1000);
</script>

<script>
function normalizeText(s){
  return (s || '')
    .toString()
    .toLowerCase()
    .replace(/\s+/g, ' ')
    .trim();
}

function updateLotCount(visible, total){
  var el = document.getElementById('lotCount');
  if(!el) return;
  el.textContent = visible + ' / ' + total;
}

var POSITION_GROUPS = {
  GK:  ['GK'],
  DEF: ['CB','SB'],
  MID: ['DM','CM','AM','SM','WB'],
  ATT: ['CF','WF','WG','SS']
};

function getActivePosGroups(){
  var chips = document.querySelectorAll('.pos-chip.active');
  var groups = [];
  chips.forEach(function(c){ groups.push(c.getAttribute('data-pos-group')); });
  return groups;
}

function getActiveTypes(){
  var chips = document.querySelectorAll('.type-chip.active');
  var types = [];
  chips.forEach(function(c){ types.push(c.getAttribute('data-lot-type')); });
  return types;
}

function rowMatchesTypes(row, types){
  if(!types.length) return true;
  var t = (row.getAttribute('data-lot-type') || '').toLowerCase();
  return types.indexOf(t) !== -1;
}

function rowMatchesPositionGroups(row, groups){
  if(!groups.length) return true;
  var raw = (row.getAttribute('data-positions') || '').toUpperCase();
  if(!raw) return false;
  var tokens = raw.split(/[^A-Z]+/).filter(Boolean);
  for(var i = 0; i < groups.length; i++){
    var codes = POSITION_GROUPS[groups[i]] || [];
    for(var j = 0; j < codes.length; j++){
      if(tokens.indexOf(codes[j]) !== -1) return true;
    }
  }
  return false;
}

function parsePriceInput(id){
  var el = document.getElementById(id);
  if(!el) return null;
  var v = el.value.replace(',', '.').trim();
  if(v === '') return null;
  var n = parseFloat(v);
  if(isNaN(n) || n < 0) return null;
  return n * 1000000;
}

function rowMatchesPrice(row, minRub, maxRub){
  if(minRub === null && maxRub === null) return true;
  var start = parseInt(row.getAttribute('data-start-price') || '0', 10);
  var bid = parseInt(row.getAttribute('data-current-bid') || '0', 10);
  var effective = bid > 0 ? bid : start;
  // Для обменов с extra_payment = 0 — не фильтруем (пропускаем как «без цены»)
  if(effective <= 0) return true;
  if(minRub !== null && effective < minRub) return false;
  if(maxRub !== null && effective > maxRub) return false;
  return true;
}

function filterLots(){
  var input = document.getElementById('lotSearch');
  var q = normalizeText(input ? input.value : '');
  var groups = getActivePosGroups();
  var types = getActiveTypes();
  var minRub = parsePriceInput('priceMin');
  var maxRub = parsePriceInput('priceMax');
  var rows = document.querySelectorAll('#lotsTable tbody tr.lot-row');

  var total = rows.length;
  var visible = 0;

  rows.forEach(function(row){
    var text = normalizeText(row.innerText);
    var matchText = (q === '') ? true : (text.indexOf(q) !== -1);
    var matchPos = rowMatchesPositionGroups(row, groups);
    var matchType = rowMatchesTypes(row, types);
    var matchPrice = rowMatchesPrice(row, minRub, maxRub);
    var match = matchText && matchPos && matchType && matchPrice;

    row.style.display = match ? '' : 'none';
    if(match) visible++;
  });

  updateLotCount(visible, total);
}

function clearLotSearch(){
  var input = document.getElementById('lotSearch');
  if(input){
    input.value = '';
    input.focus();
  }
  filterLots();
}

function resetAllFilters(){
  var input = document.getElementById('lotSearch');
  if(input) input.value = '';
  var pmin = document.getElementById('priceMin');
  var pmax = document.getElementById('priceMax');
  if(pmin) pmin.value = '';
  if(pmax) pmax.value = '';
  document.querySelectorAll('.pos-chip.active').forEach(function(c){
    c.classList.remove('active');
  });
  document.querySelectorAll('.type-chip.active').forEach(function(c){
    c.classList.remove('active');
  });
  filterLots();
}

document.addEventListener('DOMContentLoaded', function(){
  var input = document.getElementById('lotSearch');
  if(input){
    input.addEventListener('input', filterLots);
  }
  document.querySelectorAll('.pos-chip').forEach(function(chip){
    chip.addEventListener('click', function(){
      chip.classList.toggle('active');
      filterLots();
    });
  });
  document.querySelectorAll('.type-chip').forEach(function(chip){
    chip.addEventListener('click', function(){
      chip.classList.toggle('active');
      filterLots();
    });
  });
  ['priceMin','priceMax'].forEach(function(id){
    var el = document.getElementById(id);
    if(el) el.addEventListener('input', filterLots);
  });
  filterLots();

  // Клик по любой области строки лота открывает его. Игнорируем клики по
  // интерактивным элементам внутри (ссылки, кнопки, формы, инпуты).
  var rows = document.querySelectorAll('#lotsTable tbody tr.lot-row[data-href]');
  rows.forEach(function(row){
    row.style.cursor = 'pointer';
    row.addEventListener('click', function(e){
      if (e.target.closest('a, button, form, input, select, textarea, label')) return;
      var href = row.getAttribute('data-href');
      if (!href) return;
      if (e.ctrlKey || e.metaKey || e.button === 1) {
        window.open(href, '_blank');
      } else {
        window.location.href = href;
      }
    });
    // Поддержка средней кнопки мыши через auxclick
    row.addEventListener('auxclick', function(e){
      if (e.button !== 1) return;
      if (e.target.closest('a, button, form, input, select, textarea, label')) return;
      var href = row.getAttribute('data-href');
      if (href) window.open(href, '_blank');
    });
  });
});
</script>

<style>
#lotsTable tbody tr.lot-row[data-href]:hover {
  background: rgba(124, 182, 255, 0.06);
}
</style>

<script>
document.addEventListener('keydown', function(e){
  if(e.key === 'Escape'){
    closeExchangeConfirmModal();
  }
});
</script>


<!-- EXCHANGE CONFIRM MODAL -->
<div id="exchangeConfirmModal" class="modal" onclick="exchangeModalBackdropClose(event)">
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="exchangeConfirmTitle">
    <h2 id="exchangeConfirmTitle" class="modal-title">Подтвердить обмен</h2>
    <div class="modal-sub" id="exchangeConfirmText">Вы уверены, что хотите подтвердить этот обмен?</div>

    <div class="modal-actions">
      <button class="pm5-btn-primary" type="button" onclick="submitExchangeConfirm()">
        <i class="fa-solid fa-check"></i> Подтвердить
      </button>
      <button class="pm5-btn-secondary" type="button" onclick="closeExchangeConfirmModal()">
        <i class="fa-solid fa-xmark"></i> Отмена
      </button>
    </div>
  </div>
</div>

<script>
var exchangeConfirmId = 0;

function openExchangeConfirmModal(exchangeId){
  exchangeConfirmId = parseInt(exchangeId, 10) || 0;
  var m = document.getElementById('exchangeConfirmModal');
  var text = document.getElementById('exchangeConfirmText');
  if (!m || !text || exchangeConfirmId <= 0) return;
  text.textContent = 'Вы уверены, что хотите подтвердить этот обмен?';
  m.style.display = 'block';
}

function closeExchangeConfirmModal(){
  var m = document.getElementById('exchangeConfirmModal');
  if (!m) return;
  m.style.display = 'none';
}

function exchangeModalBackdropClose(e){
  if(e.target && e.target.id === 'exchangeConfirmModal'){
    closeExchangeConfirmModal();
  }
}

function submitExchangeConfirm(){
  var text = document.getElementById('exchangeConfirmText');
  if (!text || exchangeConfirmId <= 0) return;

  text.textContent = 'Подтверждаем обмен...';

  fetch('exchange_confirm.php?id=' + encodeURIComponent(exchangeConfirmId), { credentials: 'same-origin' })
    .then(function(r){ return r.text(); })
    .then(function(msg){
      text.textContent = (msg || 'Готово').replace(/\s+/g, ' ').trim();
      setTimeout(function(){
        window.location.reload();
      }, 900);
    })
    .catch(function(){
      text.textContent = 'Ошибка при подтверждении обмена. Попробуйте ещё раз.';
    });
}
</script>

</body>
</html>
