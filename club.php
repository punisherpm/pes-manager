<?php
require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/flag_helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/premium_calc.php';
require_once 'includes/premium_results.php';

if (!isset($_GET['club_id']) || !is_numeric($_GET['club_id'])) {
    die("Неверный ID клуба");
}

$club_id = intval($_GET['club_id']);

// Определяем сортировку
$sortable_columns = array('name','nationality','age','position','salary','salary_buyout');
$sort = isset($_GET['sort']) && in_array($_GET['sort'],$sortable_columns) ? $_GET['sort'] : 'name';
$order = (isset($_GET['order']) && $_GET['order'] === 'desc') ? 'DESC' : 'ASC';
$next_order = $order === 'ASC' ? 'desc' : 'asc';

// Получение данных клуба
$res = mysql_query("SELECT * FROM clubs WHERE id = $club_id", $db);
if (!$res || mysql_num_rows($res) == 0) {
    die("Клуб не найден");
}
$club = mysql_fetch_assoc($res);

// Получаем игроков клуба с сортировкой:
//  - всех, кто физически числится за клубом (включая взятых в аренду),
//  - плюс отданных в аренду (их players.club_id указывает на арендатора).
$players_res = mysql_query("
    (SELECT p.*, p.salary*15 AS salary_buyout, 0 AS is_loaned_out,
            (SELECT 1 FROM transfer_loans tl2
             WHERE tl2.player_id = p.id AND tl2.status='active'
               AND tl2.borrower_club_id = $club_id LIMIT 1) AS is_loan_in
     FROM players p
     WHERE p.club_id = $club_id)
    UNION ALL
    (SELECT p.*, p.salary*15 AS salary_buyout, 1 AS is_loaned_out, 0 AS is_loan_in
     FROM players p
     JOIN transfer_loans tl ON tl.player_id = p.id
     WHERE tl.status = 'active' AND tl.lender_club_id = $club_id)
    ORDER BY $sort $order
", $db);

$players = array();
if ($players_res) {
    while ($p = mysql_fetch_assoc($players_res)) {
        $players[] = $p;
    }
}

// Игроки, вызванные в сборную на активный сезон (для значка глобуса на карточке)
$called_up = array();
if (!empty($players)) {
    $cu_ids = array();
    foreach ($players as $pl) { $cu_ids[] = intval($pl['id']); }
    $cu_ids_sql = implode(',', $cu_ids);
    $cu_sid_res = mysql_query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1", $db);
    $cu_sid = ($cu_sid_res && mysql_num_rows($cu_sid_res)) ? intval(mysql_result($cu_sid_res, 0)) : 0;
    if ($cu_sid > 0 && $cu_ids_sql !== '') {
        $cu_res = @mysql_query("SELECT DISTINCT player_id FROM national_team_squads WHERE season_id = $cu_sid AND player_id IN ($cu_ids_sql)", $db);
        if ($cu_res) { while ($cr = mysql_fetch_assoc($cu_res)) { $called_up[intval($cr['player_id'])] = true; } }
    }
}

$total_salaries = 0;
foreach ($players as $p) {
    // Зарплату отданного в аренду игрока платит клуб-арендатор, поэтому не учитываем.
    if (intval($p['is_loaned_out'])) {
        continue;
    }
    $total_salaries += intval($p['salary']);
}

// Тренер клуба
$manager_res = mysql_query("SELECT id, username FROM users WHERE club_id = $club_id LIMIT 1", $db);
$club_manager = ($manager_res && mysql_num_rows($manager_res) > 0) ? mysql_fetch_assoc($manager_res) : null;

// Активный сезон — для карточки премии (рендерится компонентом includes/premium_card.php)
$ps_res = mysql_query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1", $db);
$premium_season_id = ($ps_res && mysql_num_rows($ps_res)) ? intval(mysql_result($ps_res, 0)) : 0;

// Счётчик выкупов из клуба за текущее ТО (лимит 3, см. initiate_buyout.php:178).
// Показываем только в активной фазе ТО: NOW() между start_time и end_time
// (без after-hours хвоста до 23:59).
$club_buyout_count = 0;
$club_buyout_limit = 3;
$_club_w = pm5_get_current_window();
$club_window_active = false;
if ($_club_w && isset($_club_w['start_ts'], $_club_w['end_ts'])) {
    $now_ts = time();
    $club_window_active = ($now_ts >= intval($_club_w['start_ts']) && $now_ts < intval($_club_w['end_ts']));
}
if ($club_window_active) {
    $w_start = mysql_real_escape_string($_club_w['start_time'], $db);
    $w_end   = mysql_real_escape_string($_club_w['end_time'], $db);
    $buyout_cnt_res = mysql_query("
        SELECT COUNT(*) FROM transfer_listings tl
        JOIN users u ON u.id = tl.seller_id
        WHERE u.club_id = $club_id
          AND tl.is_buyout = 1
          AND tl.created_at BETWEEN '$w_start' AND '$w_end'
    ", $db);
    if ($buyout_cnt_res) {
        $club_buyout_count = intval(mysql_result($buyout_cnt_res, 0));
    }
}

$loan_info_by_player = array();
if (!empty($players)) {
    $ids = array();
    foreach ($players as $pl) {
        $ids[] = intval($pl['id']);
    }
    $ids = array_unique($ids);
    $id_list = implode(',', $ids);

    if (!empty($id_list)) {
        $loan_info_res = mysql_query("
            SELECT tl.player_id, tl.lender_club_id, tl.borrower_club_id,
                   lc.name AS lender_club_name, bc.name AS borrower_club_name,
                   tl.end_window_id, tl.return_window_name,
                   COALESCE(tw.name, tl.return_window_name) AS end_window_name
            FROM transfer_loans tl
            JOIN clubs lc ON lc.id = tl.lender_club_id
            JOIN clubs bc ON bc.id = tl.borrower_club_id
            LEFT JOIN transfer_windows tw ON tw.id = tl.end_window_id
            WHERE tl.status = 'active' AND tl.player_id IN ($id_list)
            ORDER BY tl.id DESC
        ", $db);
        if ($loan_info_res) {
            while ($lr = mysql_fetch_assoc($loan_info_res)) {
                $pid = intval($lr['player_id']);
                if (!isset($loan_info_by_player[$pid])) {
                    $loan_info_by_player[$pid] = $lr;
                }
            }
        }
    }
}

function format_price($value) {
    return pm5_format_millions($value) . ' млн';
}

// История бюджета и зарплат
$budget_history = array();
$salary_history = array();

$can_see_history = false;
if (isset($_SESSION['user'])) {
    $sv_role = $_SESSION['user']['role'];
    $sv_club = intval($_SESSION['user']['club_id']);
    $can_see_history = ($sv_role === 'admin' || $sv_club === $club_id);
}

if ($can_see_history) {
    $bh_res = mysql_query("
        SELECT bh.*, u.username
        FROM budget_history bh
        LEFT JOIN users u ON bh.changed_by = u.id
        WHERE bh.club_id = $club_id
        ORDER BY bh.changed_at DESC
    ", $db);
    if ($bh_res) {
        while ($row = mysql_fetch_assoc($bh_res)) {
            $budget_history[] = $row;
        }
    }

    $sh_res = mysql_query("
        SELECT sh.*, p.name AS player_name, u.username
        FROM salary_history sh
        LEFT JOIN players p ON sh.player_id = p.id
        LEFT JOIN users u ON sh.changed_by = u.id
        WHERE p.club_id = $club_id
        ORDER BY sh.changed_at DESC
    ", $db);
    if ($sh_res) {
        while ($row = mysql_fetch_assoc($sh_res)) {
            $salary_history[] = $row;
        }
    }
}

// 6.5.1 — Текущая позиция в каждом соревновании
$club_standings = $pdo->prepare("
    SELECT cs.position, cs.played, cs.won, cs.drawn, cs.lost, cs.points, cs.form, cs.group_name,
           c.id AS comp_id, c.name AS comp_name, c.type AS comp_type
    FROM competition_standings cs
    JOIN competitions c ON c.id = cs.competition_id
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    WHERE cs.club_id = ? AND c.status = 'active'
    ORDER BY c.name
");
$club_standings->execute(array($club_id));
$club_standings = $club_standings->fetchAll();

// 6.5.4 — Полное расписание клуба
$club_all_matches = $pdo->prepare("
    SELECT m.id, m.home_score, m.away_score, m.home_pen, m.away_pen, m.status, m.played_date, m.scheduled_date,
           h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
           c.name AS comp_name, c.id AS comp_id, cr.name AS round_name, cr.round_number
    FROM matches m
    JOIN clubs h ON h.id = m.home_club_id
    JOIN clubs a ON a.id = m.away_club_id
    JOIN competitions c ON c.id = m.competition_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    WHERE (m.home_club_id = ? OR m.away_club_id = ?) AND c.status = 'active'
    ORDER BY c.name, cr.round_number, m.id
");
$club_all_matches->execute(array($club_id, $club_id));
$club_all_matches = $club_all_matches->fetchAll();

$club_schedule_by_comp = array();
foreach ($club_all_matches as $cm) {
    $key = $cm['comp_name'];
    if (!isset($club_schedule_by_comp[$key])) {
        $club_schedule_by_comp[$key] = array('comp_id' => (int)$cm['comp_id'], 'matches' => array());
    }
    $club_schedule_by_comp[$key]['matches'][] = $cm;
}

// 6.5 — Последние матчи и результаты клуба
$club_recent_matches = $pdo->prepare("
    SELECT m.id, m.home_score, m.away_score, m.home_pen, m.away_pen, m.status, m.played_date,
           h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
           c.name AS comp_name
    FROM matches m
    JOIN clubs h ON h.id = m.home_club_id
    JOIN clubs a ON a.id = m.away_club_id
    JOIN competitions c ON c.id = m.competition_id
    WHERE (m.home_club_id = ? OR m.away_club_id = ?)
      AND m.status IN ('played','technical_home','technical_away','technical_both')
    ORDER BY m.played_date DESC, m.id DESC
    LIMIT 5
");
$club_recent_matches->execute(array($club_id, $club_id));
$club_recent_matches = $club_recent_matches->fetchAll();

$club_upcoming_matches = $pdo->prepare("
    SELECT m.id, m.scheduled_date,
           h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
           c.name AS comp_name, cr.name AS round_name
    FROM matches m
    JOIN clubs h ON h.id = m.home_club_id
    JOIN clubs a ON a.id = m.away_club_id
    JOIN competitions c ON c.id = m.competition_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    WHERE (m.home_club_id = ? OR m.away_club_id = ?)
      AND m.status = 'scheduled'
    ORDER BY m.scheduled_date IS NULL, m.scheduled_date ASC, m.id ASC
    LIMIT 3
");
$club_upcoming_matches->execute(array($club_id, $club_id));
$club_upcoming_matches = $club_upcoming_matches->fetchAll();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($club['name']); ?></title>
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
.topbar-logo {
  display: flex; align-items: center; gap: 10px;
  font-weight: 700; font-size: 15px;
  letter-spacing: 0.08em; text-transform: uppercase;
  color: var(--text-muted); transition: color 0.3s var(--ease-out);
  text-decoration: none;
}
.topbar-logo:hover { color: var(--text-main); }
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

/* Main layout */
.main-layout {
  max-width: 1200px; width: 100%;
  margin: 0 auto; padding: 32px 24px 60px;
  animation: fadeUp 0.6s var(--ease-out) both;
}
@keyframes fadeUp {
  from { opacity: 0; transform: translateY(20px); }
  to { opacity: 1; transform: translateY(0); }
}

/* Page header */
.page-header {
  display: flex; align-items: flex-start; justify-content: space-between;
  gap: 20px; margin-bottom: 24px; padding-bottom: 20px;
  border-bottom: 1px solid var(--border-subtle);
  flex-wrap: wrap;
}
.page-header-left {
  display: flex; align-items: center; gap: 16px;
  min-width: 0;
}
.club-logo-wrap {
  width: 52px; height: 52px; flex: 0 0 auto;
  display: flex; align-items: center; justify-content: center;
}
.club-logo-wrap img {
  max-width: 52px; max-height: 52px; object-fit: contain;
}
.club-logo-wrap .fallback {
  width: 52px; height: 52px; display: flex; align-items: center; justify-content: center;
  color: var(--accent); font-size: 24px;
  background: var(--accent-glow); border: 1px solid var(--border-glow);
  border-radius: var(--radius-md);
}
.page-header-left .title-block { min-width: 0; }
.page-header-left h1 {
  font-size: 24px; font-weight: 700; letter-spacing: -0.02em; margin-bottom: 4px;
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.page-header-left .subtitle {
  font-size: 13px; color: var(--text-muted); font-weight: 400;
}
.page-header-left .subtitle a.manager-link {
  color: var(--accent); border-bottom: 1px solid rgba(181,255,59,0.3);
  transition: all 0.2s var(--ease-out);
}
.page-header-left .subtitle a.manager-link:hover {
  color: var(--text-main); border-bottom-color: var(--text-main);
}

/* KPIs */
.kpis {
  display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
}
.kpi {
  padding: 12px 16px; border-radius: var(--radius-lg);
  background: var(--bg-glass-strong);
  border: 1px solid var(--border-subtle);
  backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
  min-width: 160px; position: relative; overflow: hidden;
}
.kpi::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent, rgba(181,255,59,0.15), transparent);
}
.kpi .label {
  display: block; font-size: 10px; font-weight: 600; text-transform: uppercase;
  letter-spacing: 0.08em; color: var(--accent); margin-bottom: 4px;
}
.kpi .value {
  font-family: var(--font-mono); font-size: 18px; font-weight: 700;
  color: var(--text-main);
}

/* Card */
.card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  padding: 22px; box-shadow: var(--shadow-card);
  position: relative; overflow: hidden;
  transition: border-color 0.4s var(--ease-out);
}
.card::before {
  content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px;
  background: linear-gradient(90deg, transparent 0%, rgba(181,255,59,0.2) 50%, transparent 100%);
}
.card:hover { border-color: rgba(255,255,255,0.1); }

.card-header {
  display: flex; align-items: center; justify-content: space-between;
  gap: 12px; margin-bottom: 16px; flex-wrap: wrap;
}
.card-title {
  font-size: 15px; font-weight: 700; letter-spacing: -0.01em;
  display: flex; align-items: center; gap: 10px;
}
.card-title .icon {
  display: inline-flex; align-items: center; justify-content: center;
  width: 32px; height: 32px; border-radius: var(--radius-sm);
  background: var(--accent-glow); border: 1px solid var(--border-glow);
  color: var(--accent); font-size: 13px;
}
.card-badge {
  font-family: var(--font-mono); font-size: 11px; font-weight: 600;
  color: var(--accent); padding: 4px 10px;
  border-radius: var(--radius-pill);
  border: 1px solid var(--border-glow); background: var(--accent-glow);
}

/* Buttons */
.pm5-btn-secondary {
  display: inline-flex; align-items: center; gap: 8px;
  appearance: none; border: none; cursor: pointer; user-select: none;
  padding: 9px 16px; border-radius: var(--radius-md);
  font-family: var(--font-display); font-size: 11px; font-weight: 700;
  letter-spacing: 0.06em; text-transform: uppercase;
  color: var(--text-main); text-decoration: none;
  background: rgba(255,255,255,0.04);
  border: 1px solid var(--border-subtle);
  transition: all 0.25s var(--ease-out);
}
.pm5-btn-secondary i { color: var(--accent); font-size: 12px; }
.pm5-btn-secondary:hover {
  border-color: var(--border-glow); background: var(--accent-glow);
  box-shadow: var(--shadow-accent); transform: translateY(-1px);
  color: var(--text-main);
}
.pm5-btn-secondary:active { transform: translateY(0); }

/* Tables */
.table-wrap {
  overflow: auto; border-radius: var(--radius-lg);
  border: 1px solid var(--border-subtle);
  margin-top: 16px;
}
table {
  width: 100%; border-collapse: collapse; min-width: 920px;
}
th, td {
  padding: 12px 12px; text-align: center;
  font-size: 13px; border-bottom: 1px solid rgba(255,255,255,0.04);
  vertical-align: middle;
}
th {
  position: sticky; top: 0; z-index: 1;
  background: rgba(16,19,32,0.95);
  font-size: 10px; font-weight: 600; text-transform: uppercase;
  letter-spacing: 0.08em; color: var(--accent);
  border-bottom: 1px solid var(--border-glow);
}
th a {
  color: var(--accent); text-decoration: none;
  transition: color 0.2s;
}
th a:hover { color: var(--text-main); }
tr:hover td { background: rgba(181,255,59,0.02); }
tr:last-child td { border-bottom: none; }
td:first-child, th:first-child { width: 60px; }
td:nth-child(2), th:nth-child(2) { text-align: left; }

.player-photo {
  width: 40px; height: 40px; border-radius: var(--radius-sm);
  object-fit: cover;
  border: 1px solid rgba(255,255,255,0.08);
  background: linear-gradient(145deg, #1d2235, #0b0d18);
}

/* Links */
a {
  color: var(--text-main); text-decoration: none;
  transition: color 0.2s var(--ease-out);
}
a:hover { color: var(--accent); }

.loan-hint {
  margin-top: 2px; font-size: 11px; color: var(--text-muted); line-height: 1.35;
}
.loan-hint.out { color: #ffaa3c; }
tr.row-loaned-out { opacity: 0.72; }
tr.row-loaned-out td { background: rgba(255,170,60,0.04); }
tr.row-loaned-in td { background: rgba(255,170,60,0.04); }
.loaned-out-salary { text-decoration: line-through; color: var(--text-muted); }
tr.player-row[data-href] { cursor: pointer; }
tr.player-row[data-href]:hover td { background: rgba(124,182,255,0.06); }
.ppro[data-href], .pcard[data-href] { cursor: pointer; }

/* sort arrow */
.sort {
  display: inline-flex; align-items: center; gap: 6px;
}
.sort .arrow {
  font-size: 10px; color: var(--text-muted);
}

/* Responsive */
@media (max-width: 900px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 20px 14px 40px; }
  .page-header { flex-direction: column; }
  .page-header-left { flex-wrap: wrap; }
  .kpis { width: 100%; }
  .kpi { min-width: unset; flex: 1; }
}

/* Toggle (history) */
.toggle {
  margin-top: 12px; border-radius: var(--radius-lg);
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border-subtle);
  overflow: hidden;
}
.toggle-btn {
  width: 100%; display: flex; align-items: center; justify-content: space-between;
  gap: 12px; padding: 14px 18px;
  background: transparent; border: none;
  color: var(--text-main); font-family: var(--font-display);
  font-size: 13px; font-weight: 600;
  letter-spacing: -0.01em; cursor: pointer;
  transition: background 0.2s;
}
.toggle-btn:hover { background: rgba(255,255,255,0.03); }
.toggle-btn .hint {
  font-family: var(--font-mono); font-size: 10px; font-weight: 500;
  color: var(--text-muted); letter-spacing: 0.04em;
}
.toggle-content {
  display: none; padding: 0 14px 14px;
  border-top: 1px solid var(--border-subtle);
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
    <div class="page-header-left">
      <?php
        $logo_path = "uploads/logos/".$club['id'].".png";
        $logo_src = file_exists($logo_path) ? $logo_path : "";
      ?>
      <div class="club-logo-wrap" title="<?php echo htmlspecialchars($club['name']); ?>">
        <?php if ($logo_src): ?>
          <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Эмблема">
        <?php else: ?>
          <div class="fallback"><i class="fa-solid fa-shield-halved"></i></div>
        <?php endif; ?>
      </div>

      <div class="title-block">
        <h1><?php echo htmlspecialchars($club['name']); ?></h1>
        <div class="subtitle">
          Состав клуба и зарплаты
          <?php if ($club_manager): ?>
            &middot; Тренер: <a class="manager-link" href="profile.php?user_id=<?php echo intval($club_manager['id']); ?>"><?php echo htmlspecialchars($club_manager['username']); ?></a>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="kpis">
      <div class="kpi">
        <span class="label">Бюджет клуба</span>
        <span class="value"><?php echo pm5_format_millions($club['budget']); ?> <span style="font-size:12px;color:var(--text-muted);font-weight:400;">млн</span></span>
      </div>
      <div class="kpi">
        <span class="label">Сумма зарплат</span>
        <span class="value"><?php echo pm5_format_millions_precise(pm5_round_salary($total_salaries)); ?> <span style="font-size:12px;color:var(--text-muted);font-weight:400;">млн</span></span>
      </div>

      <?php if ($club_window_active): ?>
      <div class="kpi" title="Выкупы игроков из этого клуба за текущее ТО (лимит <?php echo intval($club_buyout_limit); ?>)">
        <span class="label">Выкупы за ТО</span>
        <span class="value" style="<?php echo ($club_buyout_count >= $club_buyout_limit) ? 'color:#ff8a8a;' : ''; ?>">
          <?php echo intval($club_buyout_count); ?>/<?php echo intval($club_buyout_limit); ?>
        </span>
      </div>
      <?php endif; ?>

      <?php
      $club_rating = pm5_get_rating_for($pdo, 'club', $club_id, array('scope' => 'alltime'));
      if ($club_rating):
      ?>
      <a class="kpi" href="ratings.php?tab=club" style="text-decoration:none;color:inherit;cursor:pointer;">
        <span class="label">Рейтинг клубов</span>
        <span class="value">#<?php echo intval($club_rating['rank']); ?>
          <span style="font-size:12px;color:var(--text-muted);font-weight:400;">из <?php echo intval($club_rating['total']); ?> · <?php echo intval($club_rating['points']); ?> очк.</span>
        </span>
      </a>
      <?php endif; ?>

      <a class="pm5-btn-secondary" href="league.php?id=<?php echo $club['league_id']; ?>">
        <i class="fa-solid fa-arrow-left"></i> Назад к лиге
      </a>
    </div>
  </div>

  <?php require_once 'includes/premium_card.php'; pm5_render_premium_card($pdo, $db, $premium_season_id, $club_id); ?>

  <?php
  require_once 'includes/trophy_helpers.php';
  $club_trophies = pm5_trophies_for_club($pdo, $club_id);
  ?>
  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-trophy"></i></span>
        Трофеи
      </div>
      <span class="card-badge"><?php echo count($club_trophies); ?></span>
    </div>
    <?php if (empty($club_trophies)): ?>
      <div style="padding:14px 4px;color:#8b90a0;font-size:13px;">Трофеев пока нет.</div>
    <?php else: ?>
      <div class="trophy-grid">
        <?php foreach ($club_trophies as $t):
            $tlogo = pm5_trophy_img($t);
        ?>
        <div class="trophy-item">
          <div class="trophy-ic"><?php if ($tlogo !== ''): ?><img src="<?php echo htmlspecialchars($tlogo, ENT_QUOTES, 'UTF-8'); ?>" alt=""><?php else: ?><i class="fa-solid fa-trophy"></i><?php endif; ?></div>
          <div class="trophy-meta">
            <div class="trophy-name"><?php echo htmlspecialchars($t['comp_name'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="trophy-sub"><?php echo htmlspecialchars($t['season_name'] ? $t['season_name'] : ('Сезон ' . $t['season_id']), ENT_QUOTES, 'UTF-8'); ?><?php if (!empty($t['coach_name'])): ?> · <i class="fa-solid fa-user-tie"></i> <?php echo htmlspecialchars($t['coach_name'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <style>
  .trophy-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px;}
  .trophy-item{display:flex;align-items:center;gap:12px;padding:11px 13px;border:1px solid rgba(255,255,255,.07);border-radius:12px;background:rgba(255,255,255,.03);}
  .trophy-ic{width:42px;height:42px;flex:0 0 auto;display:grid;place-items:center;border-radius:10px;background:rgba(246,201,74,.12);color:#f6c94a;font-size:18px;}
  .trophy-ic img{width:34px;height:34px;object-fit:contain;}
  .trophy-name{font-weight:700;font-size:14px;line-height:1.2;}
  .trophy-sub{font-size:11.5px;color:#8b90a0;margin-top:3px;}
  </style>

  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-users"></i></span>
        Состав
      </div>
      <span class="card-badge"><?php echo count($players); ?> игроков</span>
    </div>

    <style>
      .squad-groups { display: flex; flex-direction: column; gap: 24px; }
      .squad-group-head { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; }
      .squad-group-title { font-size: 13px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--accent, #b5ff3b); }
      .squad-group-count { font-size: 11px; font-weight: 700; color: var(--text-muted, #8b90a0); background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08); border-radius: 999px; padding: 1px 9px; }
      .squad-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
      .pcard { background: rgba(16,19,32,0.5); border: 1px solid rgba(255,255,255,0.05); border-radius: 14px; padding: 14px 12px 12px; display: flex; flex-direction: column; align-items: center; transition: border-color .2s, transform .2s; }
      .pcard:hover { border-color: rgba(181,255,59,0.25); transform: translateY(-2px); }
      .pcard-loaned { border-color: rgba(96,165,250,0.35); }
      .pcard-loaned-out { border-color: rgba(251,191,36,0.4); }
      .pcard-photo-link { display: block; line-height: 0; }
      .pcard-photo { width: 110px; height: 110px; object-fit: contain; background: transparent; display: block; }
      .pcard-name { margin-top: 8px; font-size: 14px; font-weight: 700; color: var(--text-main, #f5f7ff); text-align: center; text-decoration: none; line-height: 1.2; }
      .pcard-name:hover { color: var(--accent, #b5ff3b); }
      .pcard-loan { margin-top: 4px; font-size: 10px; color: #8fb3ff; text-align: center; }
      .pcard-loan.out { color: #f3d68a; }
      .pcard-info { margin-top: 10px; width: 100%; display: flex; flex-direction: column; gap: 2px; }
      .pcard-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 3px 0; border-bottom: 1px solid rgba(255,255,255,0.03); }
      .pcard-row:last-child { border-bottom: none; }
      .pcard-k { color: var(--text-muted, #8b90a0); text-transform: uppercase; font-size: 9.5px; letter-spacing: .05em; }
      .pcard-v { font-weight: 700; font-size: 12px; color: var(--text-main, #f5f7ff); text-align: right; }

      /* Карточка игрока — hero + список статов с зелёным акцентом */
      .ppro { position: relative; background: linear-gradient(180deg, rgba(20,26,42,0.85), rgba(12,16,28,0.92)); border: 1px solid rgba(255,255,255,0.06); border-radius: 20px; overflow: hidden; transition: border-color .2s, transform .2s; }
      .ppro:hover { border-color: var(--border-glow); transform: translateY(-2px); }
      .ppro.pcard-loaned { border-color: rgba(96,165,250,0.35); }
      .ppro.pcard-loaned-out { border-color: rgba(251,191,36,0.4); }
      .ppro-hero { position: relative; display: flex; align-items: flex-end; gap: 8px; padding: 12px 16px 8px; min-height: 152px; background: radial-gradient(150px 120px at 28% 55%, rgba(181,255,59,0.10), transparent 70%); }
      .ppro-wm { position: absolute; top: 0; left: 12px; font-size: 78px; font-weight: 800; line-height: 1; color: rgba(255,255,255,0.045); z-index: 0; pointer-events: none; letter-spacing: -3px; }
      .ppro-nt { position: absolute; top: 10px; right: 12px; z-index: 2; color: var(--accent, #b5ff3b); font-size: 15px; line-height: 1; }
      .ppro-photo-link { display: block; line-height: 0; position: relative; z-index: 1; }
      .ppro-photo { width: 118px; height: 150px; object-fit: contain; object-position: bottom center; display: block; }
      .ppro-hd { flex: 1; text-align: right; position: relative; z-index: 1; padding-bottom: 4px; min-width: 0; }
      .ppro-name { display: block; font-size: 18px; font-weight: 800; color: var(--text-main, #f5f7ff); text-decoration: none; line-height: 1.12; letter-spacing: .2px; }
      .ppro-name:hover { color: var(--accent); }
      .ppro-num { font-size: 50px; font-weight: 800; line-height: 1; margin-top: 4px; color: transparent; -webkit-text-stroke: 2px var(--accent); }
      .ppro-pos { font-size: 17px; font-weight: 800; color: var(--accent); letter-spacing: 1.5px; margin-top: 2px; }
      .ppro-loan { padding: 0 16px 4px; font-size: 10px; color: #8fb3ff; text-align: center; }
      .ppro-loan.out { color: #f3d68a; }
      .ppro-stats { padding: 4px 16px 14px; display: flex; flex-direction: column; }
      .ppro-row { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.05); }
      .ppro-row:last-child { border-bottom: none; }
      .ppro-ic { width: 38px; height: 38px; flex: 0 0 38px; display: flex; align-items: center; justify-content: center; border-radius: 50%; background: var(--accent-glow); border: 1px solid var(--border-glow); color: var(--accent); font-size: 15px; font-weight: 800; line-height: 1; }
      .ppro-k { flex: 1; color: var(--text-muted, #8b90a0); text-transform: uppercase; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; }
      .ppro-val { font-weight: 800; font-size: 15px; color: var(--text-main, #f5f7ff); text-align: right; white-space: nowrap; }
      .sort-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 18px; }
      .sort-bar-label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--text-muted, #8b90a0); margin-right: 2px; }
      .sort-chip { font-size: 12px; font-weight: 600; padding: 5px 12px; border-radius: 999px; border: 1px solid rgba(255,255,255,0.08); background: rgba(255,255,255,0.03); color: var(--text-muted, #8b90a0); text-decoration: none; transition: border-color .15s, background .15s, color .15s; }
      .sort-chip:hover { border-color: rgba(181,255,59,0.3); color: var(--text-main, #f5f7ff); }
      .sort-chip.is-active { border-color: rgba(181,255,59,0.45); background: rgba(181,255,59,0.1); color: var(--accent, #b5ff3b); }
    </style>

    <div class="sort-bar">
      <span class="sort-bar-label">Сортировка</span>
      <?php
        $cl_sort_fields = array(
            'name'          => 'Имя',
            'nationality'   => 'Национальность',
            'age'           => 'Возраст',
            'salary'        => 'Зарплата',
            'salary_buyout' => 'Выкуп',
        );
        foreach ($cl_sort_fields as $f => $flabel):
            $active = ($sort === $f);
            $chip_order = ($active && $order === 'ASC') ? 'desc' : 'asc';
            $arrow = $active ? ($order === 'ASC' ? ' ↑' : ' ↓') : '';
      ?>
        <a class="sort-chip<?php echo $active ? ' is-active' : ''; ?>"
           href="?club_id=<?php echo $club_id; ?>&sort=<?php echo $f; ?>&order=<?php echo $chip_order; ?>"><?php echo htmlspecialchars($flabel, ENT_QUOTES, 'UTF-8') . $arrow; ?></a>
      <?php endforeach; ?>
    </div>

    <?php
      // Группировка состава по позициям для карточного вида
      $cl_groups = array(
          'GK'  => array('label' => 'Вратари',       'players' => array()),
          'DEF' => array('label' => 'Защитники',     'players' => array()),
          'MID' => array('label' => 'Полузащитники', 'players' => array()),
          'ATT' => array('label' => 'Нападающие',    'players' => array()),
      );
      $cl_pos_group = array(
          'GK'=>'GK',
          'CWP'=>'DEF','CBT'=>'DEF','CB'=>'DEF','SB'=>'DEF',
          'DMF'=>'MID','WB'=>'MID','CMF'=>'MID','SMF'=>'MID','AMF'=>'MID',
          'DM'=>'MID','CM'=>'MID','SM'=>'MID','AM'=>'MID',
          'WF'=>'ATT','WG'=>'ATT','SS'=>'ATT','CF'=>'ATT',
      );
      foreach ($players as $pl_g) {
          $code = strtoupper(trim($pl_g['position']));
          $grp_key = isset($cl_pos_group[$code]) ? $cl_pos_group[$code] : 'MID';
          $cl_groups[$grp_key]['players'][] = $pl_g;
      }
    ?>
    <div class="squad-groups">
      <?php foreach ($cl_groups as $grp): ?>
        <?php if (empty($grp['players'])) { continue; } ?>
        <div class="squad-group">
          <div class="squad-group-head">
            <span class="squad-group-title"><?php echo htmlspecialchars($grp['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="squad-group-count"><?php echo count($grp['players']); ?></span>
          </div>
          <div class="squad-grid">
            <?php foreach ($grp['players'] as $player): ?>
              <?php
                if (!empty($player['id_sofifa']) && strlen((string)$player['id_sofifa']) >= 4) {
                    $sf_id = str_pad((string)$player['id_sofifa'], 6, '0', STR_PAD_LEFT);
                    $photo_src = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
                } elseif (file_exists("img/players/".$player['id'].".png")) {
                    $photo_src = "img/players/".$player['id'].".png";
                } else {
                    $photo_src = "img/players/default.png";
                }
                $is_loaned_out = !empty($player['is_loaned_out']);
                $is_loan_in    = !empty($player['is_loan_in']);
                $card_cls = $is_loaned_out ? ' pcard-loaned-out' : ($is_loan_in ? ' pcard-loaned' : '');
                $loan_info = isset($loan_info_by_player[intval($player['id'])]) ? $loan_info_by_player[intval($player['id'])] : null;
                $window_label = $loan_info ? (!empty($loan_info['end_window_name']) ? $loan_info['end_window_name'] : ('#' . intval($loan_info['end_window_id']))) : '';
              ?>
              <?php $num = intval($player['club_number']); $pos = pm5_display_position($player['position']); $pid = intval($player['id']); ?>
              <div class="ppro<?php echo $card_cls; ?>" data-href="player.php?id=<?php echo $pid; ?>">
                <div class="ppro-hero">
                  <?php if ($num > 0): ?><span class="ppro-wm"><?php echo $num; ?></span><?php endif; ?>
                  <?php if (isset($called_up[$pid])): ?><span class="ppro-nt" title="Вызван в сборную"><i class="fa-solid fa-globe"></i></span><?php endif; ?>
                  <a class="ppro-photo-link" href="player.php?id=<?php echo $pid; ?>">
                    <img class="ppro-photo" src="<?php echo htmlspecialchars($photo_src); ?>" alt="<?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?>">
                  </a>
                  <div class="ppro-hd">
                    <a class="ppro-name" href="player.php?id=<?php echo $pid; ?>"><?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php if ($num > 0): ?><div class="ppro-num"><?php echo $num; ?></div><?php endif; ?>
                    <div class="ppro-pos"><?php echo htmlspecialchars($pos, ENT_QUOTES, 'UTF-8'); ?></div>
                  </div>
                </div>
                <?php if ($loan_info && $is_loaned_out): ?>
                  <div class="ppro-loan out">В аренде в <?php echo htmlspecialchars($loan_info['borrower_club_name']); ?> до ТО <?php echo htmlspecialchars($window_label); ?></div>
                <?php elseif ($loan_info): ?>
                  <div class="ppro-loan">В аренде из <?php echo htmlspecialchars($loan_info['lender_club_name']); ?> до ТО <?php echo htmlspecialchars($window_label); ?></div>
                <?php endif; ?>
                <div class="ppro-stats">
                  <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-flag"></i></span><span class="ppro-k">Национальность</span><span class="ppro-val"><?php echo pm5_flag_html($player['nationality'], 'lg'); ?></span></div>
                  <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-calendar-days"></i></span><span class="ppro-k">Возраст</span><span class="ppro-val"><?php echo intval($player['age']); ?></span></div>
                  <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-wallet"></i></span><span class="ppro-k">Зарплата</span><span class="ppro-val"><?php echo pm5_format_salary($player['salary']); ?></span></div>
                  <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-tag"></i></span><span class="ppro-k">Выкуп</span><span class="ppro-val"><?php echo pm5_format_salary($player['salary']*15); ?></span></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if ($can_see_history): ?>
  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-clock-rotate-left"></i></span>
        История изменений
      </div>
    </div>

    <div class="toggle">
      <button class="toggle-btn" type="button" onclick="toggleBox('budget-history')">
        <span>История бюджета</span>
        <span class="hint">показать / скрыть</span>
      </button>
      <div class="toggle-content" id="budget-history">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Старый</th>
                <th>Новый</th>
                <th>Изменил</th>
                <th>Дата</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($budget_history as $bh): ?>
              <tr>
                <td><?php echo intval($bh['id']); ?></td>
                <td><?php echo pm5_format_millions($bh['old_budget']); ?></td>
                <td><?php echo pm5_format_millions($bh['new_budget']); ?></td>
                <td><?php echo !empty($bh['username']) ? htmlspecialchars($bh['username'], ENT_QUOTES, 'UTF-8') : 'неизвестно'; ?></td>
                <td><?php echo htmlspecialchars(pm5_format_dt($bh['changed_at'], 'd.m.Y H:i'), ENT_QUOTES, 'UTF-8'); ?></td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($budget_history)): ?>
              <tr>
                <td colspan="5">История бюджета пуста</td>
              </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="toggle" style="margin-top:12px;">
      <button class="toggle-btn" type="button" onclick="toggleBox('salary-history')">
        <span>История зарплат</span>
        <span class="hint">показать / скрыть</span>
      </button>
      <div class="toggle-content" id="salary-history">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Игрок</th>
                <th>Старая</th>
                <th>Новая</th>
                <th>Изменил</th>
                <th>Дата</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($salary_history as $sh): ?>
              <tr>
                <td><?php echo intval($sh['id']); ?></td>
                <td><?php echo htmlspecialchars($sh['player_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?php echo pm5_format_millions_precise($sh['old_salary']); ?></td>
                <td><?php echo pm5_format_millions_precise($sh['new_salary']); ?></td>
                <td><?php echo !empty($sh['username']) ? htmlspecialchars($sh['username'], ENT_QUOTES, 'UTF-8') : 'неизвестно'; ?></td>
                <td><?php echo htmlspecialchars(pm5_format_dt($sh['changed_at'], 'd.m.Y H:i'), ENT_QUOTES, 'UTF-8'); ?></td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($salary_history)): ?>
              <tr>
                <td colspan="6">История зарплат пуста</td>
              </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- 6.5.1 Позиция в соревнованиях -->
  <?php if ($club_standings): ?>
  <div class="card" style="margin-top:20px;">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-trophy"></i></span>
        Турнирное положение
      </div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:10px;">
      <?php foreach ($club_standings as $cs): ?>
      <a href="competition.php?id=<?php echo $cs['comp_id']; ?>" style="display:block;padding:14px;border-radius:12px;background:rgba(255,255,255,0.02);border:1px solid rgba(255,255,255,0.06);text-decoration:none;color:#f5f7ff;transition:all .2s;">
        <div style="font-weight:700;font-size:14px;margin-bottom:6px;"><?php echo htmlspecialchars($cs['comp_name']); ?><?php if ($cs['group_name']): ?> <span style="color:#8b90a0;font-size:12px;">Группа <?php echo htmlspecialchars($cs['group_name']); ?></span><?php endif; ?></div>
        <div style="display:flex;gap:12px;align-items:baseline;">
          <span style="font-family:var(--font-mono);font-size:28px;font-weight:800;color:#b5ff3b;"><?php echo (int)$cs['position']; ?></span>
          <span style="font-size:12px;color:#8b90a0;">место</span>
          <span style="font-family:var(--font-mono);font-size:13px;color:#f5f7ff;"><?php echo (int)$cs['played']; ?>и <?php echo (int)$cs['won']; ?>в <?php echo (int)$cs['drawn']; ?>н <?php echo (int)$cs['lost']; ?>п</span>
          <span style="font-family:var(--font-mono);font-size:14px;font-weight:700;color:#b5ff3b;"><?php echo (int)$cs['points']; ?> очк.</span>
        </div>
        <?php if ($cs['form']): ?>
        <div style="margin-top:6px;">
          <?php for ($fi = 0; $fi < strlen($cs['form']); $fi++): $fch = $cs['form'][$fi]; ?>
          <span style="display:inline-block;width:16px;height:16px;border-radius:3px;text-align:center;font-size:10px;font-weight:700;line-height:16px;margin-right:1px;<?php
            if ($fch === 'W') echo 'background:rgba(62,187,129,0.3);color:#7fffb0;';
            elseif ($fch === 'D') echo 'background:rgba(255,200,50,0.2);color:#ffd866;';
            else echo 'background:rgba(255,92,92,0.2);color:#ff8a8a;';
          ?>"><?php echo $fch; ?></span>
          <?php endfor; ?>
        </div>
        <?php endif; ?>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- 6.5 Матчи клуба -->
  <?php if ($club_upcoming_matches || $club_recent_matches): ?>
  <div class="card" style="margin-top:20px;">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-futbol"></i></span>
        Матчи
      </div>
    </div>

    <?php if ($club_upcoming_matches): ?>
    <h3 style="font-size:14px;font-weight:600;color:#8b90a0;margin-bottom:8px;">Ближайшие</h3>
    <div style="display:flex;flex-direction:column;gap:4px;margin-bottom:16px;">
      <?php foreach ($club_upcoming_matches as $um): ?>
      <a href="match.php?id=<?php echo (int)$um['id']; ?>" style="display:grid;grid-template-columns:1fr 60px 1fr auto;gap:6px;align-items:center;padding:6px 10px;border-radius:6px;background:rgba(255,255,255,0.02);border:1px solid transparent;text-decoration:none;font-size:13px;color:#f5f7ff;transition:all .15s;">
        <span style="text-align:right;font-weight:600;<?php echo intval($um['home_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($um['home_name']); ?></span>
        <span style="text-align:center;font-family:monospace;font-weight:700;">— : —</span>
        <span style="font-weight:600;<?php echo intval($um['away_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($um['away_name']); ?></span>
        <span style="font-size:11px;color:#8b90a0;"><?php echo $um['scheduled_date'] ? htmlspecialchars(substr($um['scheduled_date'],0,10)) : '—'; ?></span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($club_recent_matches): ?>
    <h3 style="font-size:14px;font-weight:600;color:#8b90a0;margin-bottom:8px;">Последние результаты</h3>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <?php foreach ($club_recent_matches as $rm):
        $is_tech = in_array($rm['status'], array('technical_home','technical_away','technical_both'));
        $score_text = intval($rm['home_score']).':'.intval($rm['away_score']);
        if ($rm['home_pen'] !== null) $score_text .= ' ('.intval($rm['home_pen']).':'.intval($rm['away_pen']).' пен.)';
      ?>
      <a href="match.php?id=<?php echo (int)$rm['id']; ?>" style="display:grid;grid-template-columns:1fr 80px 1fr auto;gap:6px;align-items:center;padding:6px 10px;border-radius:6px;background:rgba(255,255,255,0.02);border:1px solid transparent;text-decoration:none;font-size:13px;color:#f5f7ff;transition:all .15s;">
        <span style="text-align:right;font-weight:600;<?php echo intval($rm['home_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($rm['home_name']); ?></span>
        <span style="text-align:center;font-family:monospace;font-weight:700;<?php echo $is_tech ? 'color:#ff5c5c;font-size:12px;' : ''; ?>"><?php echo htmlspecialchars($score_text); ?><?php if ($is_tech): ?> ТП<?php endif; ?></span>
        <span style="font-weight:600;<?php echo intval($rm['away_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($rm['away_name']); ?></span>
        <span style="font-size:11px;color:#8b90a0;"><?php echo $rm['played_date'] ? htmlspecialchars(substr($rm['played_date'],0,10)) : ''; ?></span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- 6.5.4 Полное расписание по соревнованиям -->
  <?php if ($club_schedule_by_comp): ?>
  <div class="card" style="margin-top:20px;">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-calendar-days"></i></span>
        Полное расписание
      </div>
    </div>
    <?php foreach ($club_schedule_by_comp as $comp_name => $comp_data): ?>
    <div class="toggle" style="margin-bottom:8px;">
      <button class="toggle-btn" type="button" onclick="toggleBox('sched-<?php echo $comp_data['comp_id']; ?>')">
        <span><?php echo htmlspecialchars($comp_name); ?> (<?php echo count($comp_data['matches']); ?> матчей)</span>
        <span class="hint">показать / скрыть</span>
      </button>
      <div class="toggle-content" id="sched-<?php echo $comp_data['comp_id']; ?>">
        <div style="display:flex;flex-direction:column;gap:4px;padding-top:8px;">
          <?php foreach ($comp_data['matches'] as $sm):
            $has_score = $sm['home_score'] !== null;
            $is_tech = in_array($sm['status'], array('technical_home','technical_away','technical_both'));
            $sc = $has_score ? intval($sm['home_score']).':'.intval($sm['away_score']) : '— : —';
            if ($has_score && $sm['home_pen'] !== null) $sc .= ' ('.intval($sm['home_pen']).':'.intval($sm['away_pen']).' пен.)';
          ?>
          <a href="match.php?id=<?php echo (int)$sm['id']; ?>" style="display:grid;grid-template-columns:auto 1fr 70px 1fr;gap:6px;align-items:center;padding:6px 10px;border-radius:6px;background:rgba(255,255,255,0.02);border:1px solid transparent;text-decoration:none;font-size:13px;color:#f5f7ff;transition:all .15s;">
            <span style="font-size:11px;color:#8b90a0;min-width:50px;"><?php echo htmlspecialchars($sm['round_name'] ? $sm['round_name'] : 'Тур '.$sm['round_number']); ?></span>
            <span style="text-align:right;font-weight:600;<?php echo intval($sm['home_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($sm['home_name']); ?></span>
            <span style="text-align:center;font-family:monospace;font-weight:700;<?php echo $is_tech ? 'color:#ff5c5c;font-size:12px;' : ''; ?>"><?php echo htmlspecialchars($sc); ?></span>
            <span style="font-weight:600;<?php echo intval($sm['away_id']) === $club_id ? 'color:#b5ff3b;' : ''; ?>"><?php echo htmlspecialchars($sm['away_name']); ?></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  </main>
</div>
<script>
function toggleBox(id){
  var el=document.getElementById(id);
  if(!el)return;
  el.style.display=el.style.display==='block'?'none':'block';
}
</script>
<script>
// Клик по любой области строки/карточки игрока открывает его карточку.
// Игнорируем клики по интерактивным элементам внутри строки.
(function(){
  var rows = document.querySelectorAll('tr.player-row[data-href], .ppro[data-href], .pcard[data-href]');
  rows.forEach(function(row){
    row.addEventListener('click', function(e){
      if (e.target.closest('a, button, form, input, select, textarea, label')) return;
      var href = row.getAttribute('data-href');
      if (!href) return;
      if (e.ctrlKey || e.metaKey) window.open(href, '_blank');
      else window.location.href = href;
    });
    row.addEventListener('auxclick', function(e){
      if (e.button !== 1) return;
      if (e.target.closest('a, button, form, input, select, textarea, label')) return;
      var href = row.getAttribute('data-href');
      if (href) window.open(href, '_blank');
    });
  });
})();
</script>
</body>
</html>