<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=UTF-8');

header('Content-Type: text/html; charset=utf-8');
require_once 'includes/auth.php';

require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/roster_helpers.php';
require_once 'includes/flag_helpers.php';
require_once 'includes/time_helpers.php';
require_once 'includes/check_transfer_window.php';

if (!isset($_SESSION['user'])) {
    echo '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>Ошибка доступа</title></head><body>Доступ запрещён. Пожалуйста, войдите в систему.</body></html>';
    exit;
}

$user = $_SESSION['user'];
$user_id = intval($user['id']);
$is_admin_or_moderator = in_array($user['role'], array('admin', 'moderator'));
$is_admin = ($user['role'] === 'admin');

$club_id = 0;
if (isset($user['club_id'])) {
    $club_id = intval($user['club_id']);
}

if ($club_id <= 0 && isset($_SESSION['club_id'])) {
    $club_id = intval($_SESSION['club_id']);
}

// Для админа разрешаем открыть любой клуб через GET
if ($is_admin && isset($_GET['club_id']) && intval($_GET['club_id']) > 0) {
    $club_id = intval($_GET['club_id']);
    $_SESSION['club_id'] = $club_id;
    $_SESSION['user']['club_id'] = $club_id;
}

// Если всё ещё нет клуба — пробуем взять из users
if ($club_id <= 0 && $user_id > 0) {
    $club_res = mysql_query("SELECT club_id FROM users WHERE id = $user_id LIMIT 1", $db);
    if (!$club_res) {
        die('Ошибка запроса club_id пользователя: ' . mysql_error());
    }

    if (mysql_num_rows($club_res) > 0) {
        $club_row = mysql_fetch_assoc($club_res);
        $db_club_id = intval($club_row['club_id']);
        if ($db_club_id > 0) {
            $club_id = $db_club_id;
            $_SESSION['club_id'] = $db_club_id;
            $_SESSION['user']['club_id'] = $db_club_id;
        }
    }
}

if ($club_id <= 0) {
    echo '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>Клуб не найден</title></head><body>Клуб не найден.</body></html>';
    exit;
}

// Область клубов для выборок
$club_scope_ids = array($club_id);
$club_scope_ids_sql = implode(',', array_map('intval', $club_scope_ids));

// Список клубов для админа
$clubs_for_admin = array();
if ($is_admin) {
    $clubs_res = mysql_query("SELECT id, name FROM clubs WHERE league_id IS NOT NULL ORDER BY name ASC", $db);
    if (!$clubs_res) {
        die('Ошибка загрузки списка клубов: ' . mysql_error());
    }

    while ($club_row = mysql_fetch_assoc($clubs_res)) {
        $clubs_for_admin[] = $club_row;
    }
}

function dashboard_input_millions($value) {
    return str_replace(',', '.', (string)pm5_format_millions_precise($value));
}

$edit_salaries = isset($_GET['edit_salaries']) && $is_admin_or_moderator;
$edit_budget = isset($_GET['edit_budget']) && $is_admin_or_moderator;

// =====================================
// Новые игроки (needs_salary_update=1)
// =====================================
$new_players = array();
$new_players_query = mysql_query("
    SELECT * 
    FROM players 
    WHERE club_id IN ($club_scope_ids_sql) AND needs_salary_update = 1
", $db);

if (!$new_players_query) {
    die('Ошибка загрузки новых игроков: ' . mysql_error());
}

while ($player = mysql_fetch_assoc($new_players_query)) {
    $new_players[] = $player;
}

// =====================================
// Обработка формы назначения зарплаты новым игрокам
// =====================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_salary']) && is_array($_POST['set_salary'])) {
    foreach ($_POST['set_salary'] as $player_id => $salary) {
        $player_id = intval($player_id);
        $salary = pm5_parse_million_input_precise($salary);

        if ($salary >= 500000 && $salary % 100000 === 0) {
            $res_old = mysql_query("
                SELECT salary 
                FROM players 
                WHERE id = $player_id 
                  AND club_id IN ($club_scope_ids_sql) 
                  AND needs_salary_update = 1
            ", $db);

            if (!$res_old) {
                die('Ошибка проверки старой зарплаты нового игрока: ' . mysql_error());
            }

            if (mysql_num_rows($res_old) > 0) {
                $row_old = mysql_fetch_assoc($res_old);
                $old_salary = intval($row_old['salary']);

                $update_ok = mysql_query("
                    UPDATE players 
                    SET salary = $salary, needs_salary_update = 0 
                    WHERE id = $player_id
                ", $db);

                if (!$update_ok) {
                    die('Ошибка обновления зарплаты нового игрока: ' . mysql_error());
                }

                $history_ok = mysql_query("
                    INSERT INTO salary_history (player_id, old_salary, new_salary, changed_by, changed_at)
                    VALUES ($player_id, $old_salary, $salary, $user_id, NOW())
                ", $db);

                if (!$history_ok) {
                    die('Ошибка записи истории зарплаты нового игрока: ' . mysql_error());
                }
            }
        }
    }

    header("Location: dashboard.php" . ($is_admin ? "?club_id=" . $club_id : ""));
    exit;
}

// =====================================
// Сохранение зарплат и бюджета
// =====================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $is_admin_or_moderator) {
    if (isset($_POST['salary']) && is_array($_POST['salary'])) {
        foreach ($_POST['salary'] as $player_id => $salary) {
            $player_id = intval($player_id);
            $salary = pm5_parse_million_input_precise($salary);

            if ($salary >= 500000 && $salary % 100000 === 0) {
                $res_old = mysql_query("
                    SELECT salary 
                    FROM players 
                    WHERE id = $player_id 
                      AND club_id IN ($club_scope_ids_sql)
                ", $db);

                if (!$res_old) {
                    die('Ошибка проверки текущей зарплаты: ' . mysql_error());
                }

                if (mysql_num_rows($res_old) > 0) {
                    $row_old = mysql_fetch_assoc($res_old);
                    $old_salary = intval($row_old['salary']);

                    if ($old_salary !== $salary) {
                        $update_ok = mysql_query("
                            UPDATE players 
                            SET salary = $salary 
                            WHERE id = $player_id
                        ", $db);

                        if (!$update_ok) {
                            die('Ошибка обновления зарплаты игрока: ' . mysql_error());
                        }

                        $history_ok = mysql_query("
                            INSERT INTO salary_history (player_id, old_salary, new_salary, changed_by, changed_at)
                            VALUES ($player_id, $old_salary, $salary, $user_id, NOW())
                        ", $db);

                        if (!$history_ok) {
                            die('Ошибка записи истории зарплаты: ' . mysql_error());
                        }
                    }
                }
            }
        }

        header("Location: dashboard.php" . ($is_admin ? "?club_id=" . $club_id : ""));
        exit;

    } elseif (isset($_POST['budget'])) {
        $new_budget = pm5_parse_million_input(isset($_POST['budget']) ? $_POST['budget'] : 0);

        if ($new_budget >= 0) {
            $result = mysql_query("SELECT budget FROM clubs WHERE id = $club_id", $db);
            if (!$result) {
                die('Ошибка загрузки бюджета клуба: ' . mysql_error());
            }

            if (mysql_num_rows($result) > 0) {
                $row = mysql_fetch_assoc($result);
                $old_budget = intval($row['budget']);

                if ($old_budget != $new_budget) {
                    $update_ok = mysql_query("UPDATE clubs SET budget = $new_budget WHERE id = $club_id", $db);
                    if (!$update_ok) {
                        die('Ошибка обновления бюджета клуба: ' . mysql_error());
                    }

                    pm5_log_budget($db, $club_id, $old_budget, $new_budget, $user_id, 'Ручное редактирование бюджета', 'admin_edit');
                }
            }
        }

        header("Location: dashboard.php" . ($is_admin ? "?club_id=" . $club_id : ""));
        exit;
    }
}

// =====================================
// Проверка периода смены зарплат (3 дня после закрытия ТО)
// =====================================
$salary_change_active = false;
$salary_change_pending = false; // ТО закрылось, но ещё до 23:59 (salary_changes.php заблокирован)
$salary_change_deadline = '';
$numbers_change_active = false;   // смена номеров: тот же период + возможный оверрайд
$numbers_change_deadline = '';
$salary_change_remaining = 0;
$salary_change_max = 0;
$salary_change_window_name = '';

$sc_window_res = mysql_query("
    SELECT id, name, end_time
    FROM transfer_windows
    WHERE end_time IS NOT NULL AND end_time <= NOW()
    ORDER BY end_time DESC
    LIMIT 1
", $db);
if ($sc_window_res && mysql_num_rows($sc_window_res) > 0) {
    $sc_window = mysql_fetch_assoc($sc_window_res);
    $sc_end_ts = strtotime($sc_window['end_time']);
    // Дедлайн считается так же, как в salary_changes.php: конец дня закрытия + 3 суток
    $sc_last_day_2359_ts = $sc_end_ts ? strtotime(date('Y-m-d', $sc_end_ts) . ' 23:59:59') : 0;
    $sc_deadline_ts = $sc_last_day_2359_ts ? $sc_last_day_2359_ts + 3 * 86400 : 0;
    if ($sc_deadline_ts > 0 && time() <= $sc_deadline_ts) {
        $salary_change_active = true;
        $salary_change_deadline = pm5_format_dt($sc_deadline_ts, 'd.m.Y H:i', true);
        $salary_change_window_name = $sc_window['name'];
        $sc_name_num = floatval($sc_window['name']);
        $salary_change_max = (fmod($sc_name_num, 1.0) != 0) ? 3 : 5;
        $sc_used = 0;
        $sc_win_id = intval($sc_window['id']);
        $sc_slots_res = mysql_query("
            SELECT COUNT(DISTINCT scs.player_id) AS cnt
            FROM salary_change_slots scs
            JOIN users u ON u.id = scs.user_id
            WHERE u.club_id = $club_id
              AND scs.transfer_window_id = $sc_win_id
              AND scs.is_arrival = 0
        ", $db);
        if ($sc_slots_res && mysql_num_rows($sc_slots_res) > 0) {
            $sc_used = intval(mysql_result($sc_slots_res, 0));
        }
        $salary_change_remaining = $salary_change_max - $sc_used;
        // ТО закрылось по end_time, но ещё «живо» до 23:59 — salary_changes.php пока заблокирован
        $sc_current = pm5_get_current_window();
        if ($sc_current && intval($sc_current['id']) === $sc_win_id) {
            $salary_change_pending = true;
        }
    }

    // Смена номеров: тот же период, но с разовым оверрайдом дедлайна (app_settings).
    $nc_ov = pm5_setting_get($db, 'numbers_deadline_override');
    $nc_ov_ts = $nc_ov ? strtotime($nc_ov) : 0;
    $nc_eff_ts = ($nc_ov_ts > $sc_deadline_ts) ? $nc_ov_ts : $sc_deadline_ts;
    if ($nc_eff_ts > 0 && time() <= $nc_eff_ts && !pm5_get_current_window()) {
        $numbers_change_active = true;
        $numbers_change_deadline = pm5_format_dt($nc_eff_ts, 'd.m.Y H:i', true);
    }
}

// =====================================
// Данные клуба
// =====================================
$club_query = mysql_query("SELECT name, budget, logo FROM clubs WHERE id = $club_id", $db);
if (!$club_query) {
    die('Ошибка загрузки клуба: ' . mysql_error());
}

$club = mysql_fetch_assoc($club_query);

if (!$club && $user_id > 0) {
    $club_res = mysql_query("SELECT club_id FROM users WHERE id = $user_id LIMIT 1", $db);
    if (!$club_res) {
        die('Ошибка повторной загрузки club_id: ' . mysql_error());
    }

    if (mysql_num_rows($club_res) > 0) {
        $club_row = mysql_fetch_assoc($club_res);
        $db_club_id = intval($club_row['club_id']);

        if ($db_club_id > 0) {
            $club_id = $db_club_id;
            $_SESSION['club_id'] = $db_club_id;
            $_SESSION['user']['club_id'] = $db_club_id;

            $club_scope_ids = array($club_id);
            $club_scope_ids_sql = implode(',', array_map('intval', $club_scope_ids));

            $club_query = mysql_query("SELECT name, budget, logo FROM clubs WHERE id = $club_id", $db);
            if (!$club_query) {
                die('Ошибка повторной загрузки клуба: ' . mysql_error());
            }

            $club = mysql_fetch_assoc($club_query);
        }
    }
}

if (!$club) {
    echo '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>Клуб не найден</title></head><body>Клуб не найден.</body></html>';
    exit;
}

// =====================================
// Игроки
// =====================================
$players = array();
$players_query = mysql_query("
    (SELECT p.*, 0 AS is_loaned_out,
            (SELECT 1 FROM transfer_loans tl2
             WHERE tl2.player_id = p.id AND tl2.status = 'active'
               AND tl2.borrower_club_id IN ($club_scope_ids_sql) LIMIT 1) AS is_loan_in
     FROM players p
     WHERE p.club_id IN ($club_scope_ids_sql))
    UNION ALL
    (SELECT p.*, 1 AS is_loaned_out, 0 AS is_loan_in
     FROM players p
     JOIN transfer_loans tl ON tl.player_id = p.id
     WHERE tl.status = 'active' AND tl.lender_club_id IN ($club_scope_ids_sql))
", $db);
if (!$players_query) {
    die('Ошибка запроса игроков: ' . mysql_error());
}

while ($player = mysql_fetch_assoc($players_query)) {
    $players[] = $player;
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

// =====================================
// Активные аренды
// =====================================
$loan_info_by_player = array();
if (!empty($players)) {
    $player_ids = array();
    foreach ($players as $pl) {
        $player_ids[] = intval($pl['id']);
    }

    $ids_sql = implode(',', $player_ids);

    if ($ids_sql !== '') {
        $loan_info_res = mysql_query("
            SELECT
                tl.player_id,
                tl.lender_club_id,
                lc.name AS lender_club_name,
                tl.borrower_club_id,
                bc.name AS borrower_club_name,
                tl.end_window_id,
                tl.return_window_name,
                COALESCE(tw.name, tl.return_window_name) AS end_window_name
            FROM transfer_loans tl
            JOIN clubs lc ON lc.id = tl.lender_club_id
            JOIN clubs bc ON bc.id = tl.borrower_club_id
            LEFT JOIN transfer_windows tw ON tw.id = tl.end_window_id
            WHERE tl.status = 'active'
              AND tl.player_id IN ($ids_sql)
        ", $db);

        if (!$loan_info_res) {
            die('Ошибка загрузки аренд: ' . mysql_error());
        }

        while ($lr = mysql_fetch_assoc($loan_info_res)) {
            $pid = intval($lr['player_id']);
            $loan_info_by_player[$pid] = $lr;
        }
    }
}

// =====================================
// Сортировка
// =====================================
$position_order = array(
    'GK' => 1,
    'CWP' => 2,
    'CBT' => 3,
    'SB' => 4,
    'DMF' => 5,
    'WB' => 6,
    'CMF' => 7,
    'SMF' => 8,
    'AMF' => 9,
    'WF' => 10,
    'SS' => 11,
    'CF' => 12
);

$allowed_sort_fields = array('name', 'nationality', 'age', 'position', 'salary', 'buyout');
$sort_by = isset($_GET['sort']) && in_array($_GET['sort'], $allowed_sort_fields, true) ? $_GET['sort'] : 'name';
$order = (isset($_GET['order']) && $_GET['order'] === 'desc') ? 'desc' : 'asc';

usort($players, function ($a, $b) use ($sort_by, $order, $position_order) {
    if ($sort_by === 'position') {
        $a_val = isset($position_order[$a['position']]) ? $position_order[$a['position']] : 99;
        $b_val = isset($position_order[$b['position']]) ? $position_order[$b['position']] : 99;
    } elseif ($sort_by === 'buyout') {
        $a_val = intval($a['salary']) * 15;
        $b_val = intval($b['salary']) * 15;
    } else {
        $a_val = isset($a[$sort_by]) ? $a[$sort_by] : '';
        $b_val = isset($b[$sort_by]) ? $b[$sort_by] : '';
    }

    if ($a_val == $b_val) {
        return 0;
    }

    if ($order === 'asc') {
        return ($a_val < $b_val) ? -1 : 1;
    }

    return ($a_val > $b_val) ? -1 : 1;
});

// =====================================
// Сумма зарплат
// =====================================
$total_salaries = 0;
foreach ($players as $p) {
    // Зарплату отданного в аренду игрока платит клуб-арендатор — не учитываем.
    if (!empty($p['is_loaned_out'])) {
        continue;
    }
    $total_salaries += intval($p['salary']);
}

// =====================================
// Истории
// =====================================
$budget_history = array();
$budget_history_query = mysql_query("
    SELECT bh.*, u.username
    FROM budget_history bh
    LEFT JOIN users u ON bh.changed_by = u.id
    WHERE bh.club_id = $club_id
    ORDER BY bh.changed_at DESC
", $db);

if (!$budget_history_query) {
    die('Ошибка загрузки истории бюджета: ' . mysql_error());
}

while ($row = mysql_fetch_assoc($budget_history_query)) {
    $budget_history[] = $row;
}

$salary_history = array();
$salary_history_query = mysql_query("
    SELECT sh.*, p.name AS player_name, u.username
    FROM salary_history sh
    LEFT JOIN players p ON sh.player_id = p.id
    LEFT JOIN users u ON sh.changed_by = u.id
    WHERE p.club_id IN ($club_scope_ids_sql)
    ORDER BY sh.changed_at DESC
", $db);

if (!$salary_history_query) {
    die('Ошибка загрузки истории зарплат: ' . mysql_error());
}

while ($row = mysql_fetch_assoc($salary_history_query)) {
    $salary_history[] = $row;
}

function sort_link($field, $sort_by, $order, $is_admin, $club_id, $edit_salaries, $edit_budget) {
    $next_order = ($sort_by === $field && $order === 'asc') ? 'desc' : 'asc';

    $params = array(
        'sort=' . urlencode($field),
        'order=' . urlencode($next_order)
    );

    if ($is_admin) {
        $params[] = 'club_id=' . intval($club_id);
    }
    if ($edit_salaries) {
        $params[] = 'edit_salaries=1';
    }
    if ($edit_budget) {
        $params[] = 'edit_budget=1';
    }

    return '?' . implode('&', $params);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Управление клубом</title>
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
.page-header-left h1 {
  font-size: 24px; font-weight: 700; letter-spacing: -0.02em; margin-bottom: 4px;
}
.page-header-left .subtitle {
  font-size: 13px; color: var(--text-muted); font-weight: 400;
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

/* Card */
.card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  padding: 22px; box-shadow: var(--shadow-card);
  position: relative; overflow: hidden;
  transition: border-color 0.4s var(--ease-out);
  margin-bottom: 20px;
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

/* Actions bar */
.actions { display: flex; gap: 8px; flex-wrap: wrap; }

.btn {
  appearance: none; border: none; cursor: pointer; user-select: none;
  padding: 9px 16px; border-radius: var(--radius-md);
  font-family: var(--font-display); font-size: 11px; font-weight: 700;
  letter-spacing: 0.06em; text-transform: uppercase;
  color: var(--text-main); text-decoration: none;
  background: rgba(255,255,255,0.04);
  border: 1px solid var(--border-subtle);
  transition: all 0.25s var(--ease-out);
}
.btn:hover {
  border-color: var(--border-glow); background: var(--accent-glow);
  box-shadow: var(--shadow-accent); transform: translateY(-1px);
}
.btn:active { transform: translateY(0); }

button {
  appearance: none; border: none; cursor: pointer;
  font-family: var(--font-display);
}

.btn-primary {
  color: #05060a;
  background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 40%, #78c81f 100%);
  border: none;
  box-shadow: 0 4px 20px rgba(181,255,59,0.2);
  padding: 10px 20px; font-size: 12px; font-weight: 700;
  letter-spacing: 0.08em; text-transform: uppercase;
  border-radius: var(--radius-md);
  transition: transform 0.2s var(--ease-spring), box-shadow 0.3s var(--ease-out);
}
.btn-primary:hover { transform: scale(1.03); box-shadow: 0 6px 30px rgba(181,255,59,0.3); }
.btn-primary:active { transform: scale(0.98); }

.btn-ghost {
  background: rgba(255,255,255,0.03);
}

.btn-danger {
  border-color: rgba(255,92,92,0.25); background: rgba(255,92,92,0.06);
  color: var(--danger);
}
.btn-danger:hover {
  border-color: rgba(255,92,92,0.5); background: rgba(255,92,92,0.1);
  box-shadow: 0 0 20px rgba(255,92,92,0.08);
}

/* Admin selector */
.admin-selector {
  margin-top: 12px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;
}
.admin-selector .admin-badge {
  display: inline-flex; align-items: center; gap: 6px;
  font-size: 10px; font-weight: 600; text-transform: uppercase;
  letter-spacing: 0.08em; color: var(--accent);
  padding: 5px 10px; border-radius: var(--radius-pill);
  border: 1px solid var(--border-glow); background: var(--accent-glow);
}

/* Inputs */
.input {
  padding: 9px 12px; border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03); color: var(--text-main);
  font-family: var(--font-mono); font-size: 13px; outline: none;
  transition: border-color 0.3s, box-shadow 0.3s;
  width: 110px; text-align: center;
}
.input:focus {
  border-color: var(--border-glow); box-shadow: 0 0 0 3px var(--accent-soft);
}
select.input {
  font-family: var(--font-display); text-align: left;
  background: #0B1220; cursor: pointer;
  -webkit-appearance: none; -moz-appearance: none; appearance: none;
  padding-right: 32px;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='7'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%238FA3C7' stroke-width='1.5' fill='none'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 10px center;
}
select.input option {
  background: #0B1220; color: #EAF1FF;
}

/* Tables */
.table-wrap {
  overflow: auto; border-radius: var(--radius-lg);
  border: 1px solid var(--border-subtle);
}

table {
  width: 100%; border-collapse: collapse; min-width: 720px;
}

th, td {
  padding: 12px 12px; text-align: center;
  font-size: 13px; border-bottom: 1px solid rgba(255,255,255,0.04);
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

.player-img {
  width: 38px; height: 38px; border-radius: var(--radius-sm);
  object-fit: cover;
  border: 1px solid rgba(255,255,255,0.08);
  background: linear-gradient(145deg, #1d2235, #0b0d18);
}

a {
  color: var(--text-main); text-decoration: none;
  transition: color 0.2s var(--ease-out);
}
a:hover { color: var(--accent); }

.loan-hint {
  margin-top: 2px; font-size: 11px; color: var(--text-muted); line-height: 1.35;
}
tr.row-loaned-in td { background: rgba(255,170,60,0.04); }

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

/* Center buttons */
.center {
  display: flex; justify-content: center; align-items: center;
  gap: 10px; flex-wrap: wrap; margin-top: 16px;
}

/* Badge */
.badge {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 5px 10px; border-radius: var(--radius-pill);
  font-size: 11px; font-weight: 500;
  background: var(--accent-glow); border: 1px solid var(--border-glow);
  color: var(--text-muted);
}
.badge i { color: var(--accent); font-size: 11px; }

/* Budget edit section */
.budget-edit {
  display: flex; gap: 10px; align-items: center; flex-wrap: wrap;
}

/* Responsive */
@media (max-width: 900px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 20px 14px 40px; }
  .page-header { flex-direction: column; }
  .kpis { width: 100%; }
  .kpi { min-width: unset; flex: 1; }
}
</style>

<script>
function toggleBox(id){
  var el = document.getElementById(id);
  if(!el) return;
  el.style.display = (el.style.display === 'block') ? 'none' : 'block';
}
</script>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">

  <main class="main-layout">

  <?php echo pm5_roster_status_html($db, $club_id); ?>

  <div class="page-header">
    <div class="page-header-left">
      <h1>Управление клубом</h1>
      <div class="subtitle"><?php echo htmlspecialchars($club['name'], ENT_QUOTES, 'UTF-8'); ?></div>

      <?php if ($is_admin && !empty($clubs_for_admin)): ?>
      <form method="get" class="admin-selector">
        <span class="admin-badge"><i class="fa-solid fa-shield-halved"></i> Клуб</span>

        <select class="input" name="club_id" onchange="this.form.submit()" style="width:auto; min-width:220px;">
          <?php foreach ($clubs_for_admin as $club_option): ?>
            <?php $club_option_id = intval($club_option['id']); ?>
            <option value="<?php echo $club_option_id; ?>" <?php echo $club_option_id === $club_id ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($club_option['name'], ENT_QUOTES, 'UTF-8'); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <?php if ($edit_salaries): ?><input type="hidden" name="edit_salaries" value="1"><?php endif; ?>
        <?php if ($edit_budget): ?><input type="hidden" name="edit_budget" value="1"><?php endif; ?>

        <noscript><button class="btn btn-ghost" type="submit">Открыть</button></noscript>
      </form>
      <?php endif; ?>
    </div>

    <div class="kpis">
      <?php $logo_path = 'uploads/logos/' . $club_id . '.png'; ?>

      <div class="club-logo-wrap" title="Логотип клуба">
        <?php if (file_exists($logo_path)): ?>
          <img src="<?php echo htmlspecialchars($logo_path, ENT_QUOTES, 'UTF-8'); ?>" alt="Club logo">
        <?php else: ?>
          <div class="fallback"><i class="fa-solid fa-shield-halved"></i></div>
        <?php endif; ?>
      </div>

      <div class="kpi">
        <span class="label">Бюджет</span>
        <span class="value"><?php echo pm5_format_millions($club['budget']); ?> млн</span>
      </div>

      <div class="kpi">
        <span class="label">Сумма зарплат</span>
        <span class="value"><?php echo pm5_format_millions_precise($total_salaries); ?> млн</span>
      </div>
    </div>
  </div>

  <?php
  require_once 'includes/db.php';
  require_once 'includes/premium_card.php';
  $prem_ps = $pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
  pm5_render_premium_card($pdo, $db, $prem_ps ? (int)$prem_ps['id'] : 0, $club_id);
  ?>

  <?php if ($salary_change_active && $salary_change_pending): ?>
  <div class="card" style="border:1px solid rgba(143,163,199,.2);background:linear-gradient(135deg,rgba(143,163,199,.04),rgba(143,163,199,.01));">
    <div class="card-header">
      <div class="card-title">
        <span class="icon" style="background:rgba(143,163,199,.1);border-color:rgba(143,163,199,.2);color:rgba(143,163,199,.8);"><i class="fa-solid fa-clock"></i></span>
        Смена зарплат — скоро
      </div>
    </div>
    <div style="padding:0 16px 16px;font-size:13px;color:rgba(143,163,199,.75);line-height:1.6;">
      После ТО «<?php echo htmlspecialchars($salary_change_window_name); ?>» откроется смена зарплат.
      Доступно слотов: <b style="color:rgba(143,163,199,.95);"><?php echo $salary_change_max; ?></b>.
      Откроется сегодня в 23:59. Дедлайн: <b><?php echo $salary_change_deadline; ?></b>.
    </div>
  </div>
  <?php elseif ($salary_change_active): ?>
  <div class="card" style="border:1px solid rgba(182,255,59,.25);background:linear-gradient(135deg,rgba(182,255,59,.06),rgba(182,255,59,.02));">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-money-bill-transfer"></i></span>
        Смена зарплат
      </div>
      <?php if ($salary_change_remaining > 0): ?>
      <a class="btn-primary" href="salary_changes.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:10px;font-size:13px;font-weight:700;text-decoration:none;color:#fff;border:1px solid rgba(182,255,59,.4);background:linear-gradient(180deg,rgba(182,255,59,.22),rgba(182,255,59,.12));">
        <i class="fa-solid fa-arrow-right"></i> Перейти
      </a>
      <?php endif; ?>
    </div>
    <div style="padding:0 16px 16px;font-size:13px;color:rgba(143,163,199,.9);line-height:1.6;">
      После ТО «<?php echo htmlspecialchars($salary_change_window_name); ?>» доступна смена зарплат.
      <?php if ($salary_change_remaining > 0): ?>
        Осталось слотов: <b style="color:#B6FF3B;"><?php echo $salary_change_remaining; ?></b> / <?php echo $salary_change_max; ?>.
      <?php else: ?>
        Все слоты использованы (<b style="color:rgba(255,92,92,.9);"><?php echo $salary_change_max; ?> / <?php echo $salary_change_max; ?></b>).
        <a href="salary_changes.php" style="color:rgba(143,163,199,.85);border-bottom:1px dashed rgba(143,163,199,.4);">Просмотреть или отменить изменения</a>.
      <?php endif; ?>
      Дедлайн: <b><?php echo $salary_change_deadline; ?></b>.
    </div>
  </div>
  <?php endif; ?>

  <?php
  // Обновление игроков — то же окно, что и смена зарплат (3 суток после ТО).
  $pu_used = 0; $pu_remaining = 0;
  if ($salary_change_active && isset($sc_win_id) && $sc_win_id > 0) {
      $pu_cnt = mysql_query("SELECT COUNT(DISTINCT pus.player_id) AS c
                             FROM player_update_selections pus
                             JOIN users u ON u.id = pus.user_id
                             WHERE u.club_id = $club_id AND pus.transfer_window_id = $sc_win_id", $db);
      if ($pu_cnt && mysql_num_rows($pu_cnt) > 0) $pu_used = intval(mysql_result($pu_cnt, 0));
      $pu_remaining = $salary_change_max - $pu_used;
  }
  ?>
  <?php if ($salary_change_active && $salary_change_pending): ?>
  <div class="card" style="border:1px solid rgba(143,163,199,.2);background:linear-gradient(135deg,rgba(143,163,199,.04),rgba(143,163,199,.01));">
    <div class="card-header">
      <div class="card-title">
        <span class="icon" style="background:rgba(143,163,199,.1);border-color:rgba(143,163,199,.2);color:rgba(143,163,199,.8);"><i class="fa-solid fa-clock"></i></span>
        Обновление игроков — скоро
      </div>
    </div>
    <div style="padding:0 16px 16px;font-size:13px;color:rgba(143,163,199,.75);line-height:1.6;">
      После ТО «<?php echo htmlspecialchars($salary_change_window_name); ?>» можно будет выбрать игроков на обновление характеристик.
      Доступно слотов: <b style="color:rgba(143,163,199,.95);"><?php echo $salary_change_max; ?></b>.
      Откроется сегодня в 23:59. Дедлайн: <b><?php echo $salary_change_deadline; ?></b>.
    </div>
  </div>
  <?php elseif ($salary_change_active): ?>
  <div class="card" style="border:1px solid rgba(182,255,59,.25);background:linear-gradient(135deg,rgba(182,255,59,.06),rgba(182,255,59,.02));">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-cloud-arrow-down"></i></span>
        Обновление игроков
      </div>
      <a class="btn-primary" href="update_players_user.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:10px;font-size:13px;font-weight:700;text-decoration:none;color:#fff;border:1px solid rgba(182,255,59,.4);background:linear-gradient(180deg,rgba(182,255,59,.22),rgba(182,255,59,.12));">
        <i class="fa-solid fa-arrow-right"></i> Перейти
      </a>
    </div>
    <div style="padding:0 16px 16px;font-size:13px;color:rgba(143,163,199,.9);line-height:1.6;">
      После ТО «<?php echo htmlspecialchars($salary_change_window_name); ?>» можно выбрать игроков на обновление характеристик (с Sofifa).
      Изменения применятся автоматически на дедлайне.
      <?php if ($pu_remaining > 0): ?>
        Осталось слотов: <b style="color:#B6FF3B;"><?php echo $pu_remaining; ?></b> / <?php echo $salary_change_max; ?>.
      <?php else: ?>
        Все слоты использованы (<b style="color:rgba(255,92,92,.9);"><?php echo $salary_change_max; ?> / <?php echo $salary_change_max; ?></b>).
        <a href="update_players_user.php" style="color:rgba(143,163,199,.85);border-bottom:1px dashed rgba(143,163,199,.4);">Изменить выбор</a>.
      <?php endif; ?>
      Дедлайн: <b><?php echo $salary_change_deadline; ?></b>.
    </div>
  </div>
  <?php endif; ?>

  <?php if ($numbers_change_active): ?>
  <div class="card" style="border:1px solid rgba(182,255,59,.25);background:linear-gradient(135deg,rgba(182,255,59,.06),rgba(182,255,59,.02));">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-hashtag"></i></span>
        Смена номеров
      </div>
      <a class="btn-primary" href="change_numbers.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:10px;font-size:13px;font-weight:700;text-decoration:none;color:#fff;border:1px solid rgba(182,255,59,.4);background:linear-gradient(180deg,rgba(182,255,59,.22),rgba(182,255,59,.12));">
        <i class="fa-solid fa-arrow-right"></i> Перейти
      </a>
    </div>
    <div style="padding:0 16px 16px;font-size:13px;color:rgba(143,163,199,.9);line-height:1.6;">
      Можно изменить номера всему составу (1–99, уникальные в клубе). Дедлайн: <b><?php echo $numbers_change_deadline; ?></b>.
    </div>
  </div>
  <?php endif; ?>

  <?php if (count($new_players) > 0): ?>
  <style>
    .np-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
    .np-salary-form { margin-top: 10px; width: 100%; display: flex; flex-direction: column; gap: 6px; }
    .np-salary-form .input { width: 100%; padding: 6px 8px; font-size: 12px; text-align: center; }
    .np-save-btn { width: 100%; padding: 8px 12px; font-size: 11px; font-weight: 700; white-space: nowrap; border-radius: 10px; }
    .np-buyout-hint { font-size: 10.5px; color: var(--text-muted, #8b90a0); text-align: center; line-height: 1.3; }
    .np-buyout-hint b { color: var(--accent, #b5ff3b); font-weight: 700; }
    .pcard-loan-hint { margin-top: 4px; font-size: 10px; color: #8fb3ff; text-align: center; line-height: 1.3; }
  </style>
  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-user-plus"></i></span>
        Назначение зарплаты новым игрокам
      </div>
      <span class="card-badge"><?php echo count($new_players); ?></span>
    </div>

    <div class="np-grid">
      <?php foreach ($new_players as $player): ?>
        <?php
          if (!empty($player['id_sofifa']) && strlen((string)$player['id_sofifa']) >= 4) {
              $sf_id = str_pad((string)$player['id_sofifa'], 6, '0', STR_PAD_LEFT);
              $p_photo = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
          } elseif (file_exists('img/players/' . $player['id'] . '.png')) {
              $p_photo = "img/players/" . intval($player['id']) . ".png";
          } else {
              $p_photo = "img/players/default.png";
          }
          $loan_info = isset($loan_info_by_player[intval($player['id'])]) ? $loan_info_by_player[intval($player['id'])] : null;
          $window_label = $loan_info ? (!empty($loan_info['end_window_name']) ? $loan_info['end_window_name'] : ('#' . intval($loan_info['end_window_id']))) : '';
        ?>
        <div class="pcard<?php echo $loan_info ? ' pcard-loaned' : ''; ?>" data-href="player.php?id=<?php echo intval($player['id']); ?>">
          <a class="pcard-photo-link" href="player.php?id=<?php echo intval($player['id']); ?>">
            <img class="pcard-photo" src="<?php echo htmlspecialchars($p_photo); ?>" alt="<?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?>">
          </a>
          <a class="pcard-name" href="player.php?id=<?php echo intval($player['id']); ?>"><?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?></a>
          <?php if ($loan_info): ?>
            <div class="pcard-loan-hint">В аренде из <?php echo htmlspecialchars($loan_info['lender_club_name'], ENT_QUOTES, 'UTF-8'); ?> до ТО <?php echo htmlspecialchars($window_label, ENT_QUOTES, 'UTF-8'); ?></div>
          <?php endif; ?>
          <div class="pcard-info">
            <?php if (intval($player['club_number']) > 0): ?>
            <div class="pcard-row"><span class="pcard-k">Номер</span><span class="pcard-v">#<?php echo intval($player['club_number']); ?></span></div>
            <?php endif; ?>
            <div class="pcard-row"><span class="pcard-k">Национальность</span><span class="pcard-v"><?php echo pm5_flag_html($player['nationality'], 'sm'); ?></span></div>
            <div class="pcard-row"><span class="pcard-k">Возраст</span><span class="pcard-v"><?php echo intval($player['age']); ?></span></div>
            <div class="pcard-row"><span class="pcard-k">Позиция</span><span class="pcard-v"><?php echo htmlspecialchars(pm5_display_position($player['position']), ENT_QUOTES, 'UTF-8'); ?></span></div>
          </div>
          <form method="post" class="np-salary-form">
            <?php if ($is_admin): ?><input type="hidden" name="club_id" value="<?php echo $club_id; ?>"><?php endif; ?>
            <input class="input np-salary-input" type="number" name="set_salary[<?php echo intval($player['id']); ?>]"
                   value="<?php echo htmlspecialchars(dashboard_input_millions($player['salary']), ENT_QUOTES, 'UTF-8'); ?>"
                   step="0.1" min="0.5" title="Зарплата, млн" oninput="pm5UpdateBuyout(this)">
            <div class="np-buyout-hint">Выкуп: <b class="np-buyout-val">—</b> млн</div>
            <button class="btn-primary np-save-btn" type="submit">Сохранить</button>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <script>
    function pm5FormatMillions(v) {
      if (!isFinite(v) || v <= 0) return '—';
      var s = v.toFixed(1);
      return s.replace(/\.0$/, '').replace('.', ',');
    }
    function pm5UpdateBuyout(input) {
      var form = input.closest('.np-salary-form');
      if (!form) return;
      var out = form.querySelector('.np-buyout-val');
      if (!out) return;
      var salary = parseFloat(String(input.value).replace(',', '.'));
      // База выкупа: зарплата × 15, округление до 0,5 млн
      var raw = salary * 15;
      var rounded = Math.round(raw * 2) / 2;
      out.textContent = pm5FormatMillions(rounded);
    }
    document.querySelectorAll('.np-salary-input').forEach(function(inp){ pm5UpdateBuyout(inp); });
  </script>
  <?php endif; ?>

  <style>
    .sort-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 18px; }
    .sort-bar-label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--text-muted, #8b90a0); margin-right: 2px; }
    .sort-chip { font-size: 12px; font-weight: 600; padding: 5px 12px; border-radius: 999px; border: 1px solid rgba(255,255,255,0.08); background: rgba(255,255,255,0.03); color: var(--text-muted, #8b90a0); text-decoration: none; transition: border-color .15s, background .15s, color .15s; }
    .sort-chip:hover { border-color: rgba(181,255,59,0.3); color: var(--text-main, #f5f7ff); }
    .sort-chip.is-active { border-color: rgba(181,255,59,0.45); background: rgba(181,255,59,0.1); color: var(--accent, #b5ff3b); }
    .squad-groups { display: flex; flex-direction: column; gap: 24px; }
    .squad-group-head { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; }
    .squad-group-title { font-size: 13px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--accent, #b5ff3b); }
    .squad-group-count { font-size: 11px; font-weight: 700; color: var(--text-muted, #8b90a0); background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08); border-radius: 999px; padding: 1px 9px; }
    .squad-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
    .pcard { background: rgba(16,19,32,0.5); border: 1px solid rgba(255,255,255,0.05); border-radius: 14px; padding: 14px 12px 12px; display: flex; flex-direction: column; align-items: center; transition: border-color .2s, transform .2s; }
    .pcard:hover { border-color: rgba(181,255,59,0.25); transform: translateY(-2px); }
    .pcard-loaned { border-color: rgba(96,165,250,0.35); }
    .pcard-loaned-out { border-color: rgba(251,191,36,0.4); }
    .pcard-loan.out { color: #f3d68a; }
    .pcard-photo-link { display: block; line-height: 0; }
    .pcard-photo { width: 110px; height: 110px; object-fit: contain; background: transparent; display: block; }
    .pcard-name { margin-top: 8px; font-size: 14px; font-weight: 700; color: var(--text-main, #f5f7ff); text-align: center; text-decoration: none; line-height: 1.2; }
    .pcard-name:hover { color: var(--accent, #b5ff3b); }
    .pcard-loan { margin-top: 4px; font-size: 10px; color: #8fb3ff; text-align: center; }
    .pcard-info { margin-top: 10px; width: 100%; display: flex; flex-direction: column; gap: 2px; }
    .pcard-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 3px 0; border-bottom: 1px solid rgba(255,255,255,0.03); }
    .pcard-row:last-child { border-bottom: none; }
    .pcard-k { color: var(--text-muted, #8b90a0); text-transform: uppercase; font-size: 9.5px; letter-spacing: .05em; }
    .pcard-v { font-weight: 700; font-size: 12px; color: var(--text-main, #f5f7ff); text-align: right; }
    .pcard-salary-input { width: 74px; padding: 4px 6px; font-size: 12px; }

    /* Карточка игрока (squad) — hero + список статов с зелёным акцентом */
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
    .ppro-ic .pm5-flag { width: 22px; height: 15px; }
    .ppro-k { flex: 1; color: var(--text-muted, #8b90a0); text-transform: uppercase; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; }
    .ppro-val { font-weight: 800; font-size: 15px; color: var(--text-main, #f5f7ff); text-align: right; white-space: nowrap; }
    .ppro-val .input { width: 84px; text-align: right; }
  </style>
  <?php if ($players): ?>
  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-users"></i></span>
        Состав клуба
      </div>

      <div class="actions">
        <?php if ($is_admin_or_moderator): ?>
          <?php if (!$edit_salaries): ?>
            <a class="btn btn-ghost" href="?edit_salaries=1<?php echo $is_admin ? '&club_id=' . $club_id : ''; ?><?php echo $edit_budget ? '&edit_budget=1' : ''; ?>">Редактировать зарплаты</a>
          <?php else: ?>
            <a class="btn btn-ghost" href="dashboard.php<?php echo $is_admin ? '?club_id=' . $club_id : ''; ?>">Отмена</a>
          <?php endif; ?>

          <?php if (!$edit_budget): ?>
            <a class="btn btn-ghost" href="?edit_budget=1<?php echo $is_admin ? '&club_id=' . $club_id : ''; ?><?php echo $edit_salaries ? '&edit_salaries=1' : ''; ?>">Редактировать бюджет</a>
          <?php else: ?>
            <a class="btn btn-ghost" href="dashboard.php<?php echo $is_admin ? '?club_id=' . $club_id : ''; ?>">Отмена</a>
          <?php endif; ?>
        <?php endif; ?>

        <a class="btn btn-ghost" href="home.php">На главную</a>
      </div>
    </div>

    <form method="post">
      <?php if ($is_admin): ?><input type="hidden" name="club_id" value="<?php echo $club_id; ?>"><?php endif; ?>

      <div class="sort-bar">
        <span class="sort-bar-label">Сортировка</span>
        <?php
          $td_sort_fields = array(
              'name'        => 'Имя',
              'nationality' => 'Национальность',
              'age'         => 'Возраст',
              'salary'      => 'Зарплата',
              'buyout'      => 'Выкуп',
          );
          foreach ($td_sort_fields as $f => $flabel):
              $active = ($sort_by === $f);
              $arrow = $active ? ($order === 'asc' ? ' ↑' : ' ↓') : '';
        ?>
          <a class="sort-chip<?php echo $active ? ' is-active' : ''; ?>"
             href="<?php echo htmlspecialchars(sort_link($f, $sort_by, $order, $is_admin, $club_id, $edit_salaries, $edit_budget), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flabel, ENT_QUOTES, 'UTF-8') . $arrow; ?></a>
        <?php endforeach; ?>
      </div>

      <?php
        // Группировка состава по позициям для карточного вида
        $td_groups = array(
            'GK'  => array('label' => 'Вратари',       'players' => array()),
            'DEF' => array('label' => 'Защитники',     'players' => array()),
            'MID' => array('label' => 'Полузащитники', 'players' => array()),
            'ATT' => array('label' => 'Нападающие',    'players' => array()),
        );
        $td_pos_group = array(
            'GK'=>'GK',
            'CWP'=>'DEF','CBT'=>'DEF','CB'=>'DEF','SB'=>'DEF',
            'DMF'=>'MID','WB'=>'MID','CMF'=>'MID','SMF'=>'MID','AMF'=>'MID',
            'DM'=>'MID','CM'=>'MID','SM'=>'MID','AM'=>'MID',
            'WF'=>'ATT','WG'=>'ATT','SS'=>'ATT','CF'=>'ATT',
        );
        foreach ($players as $pl_g) {
            $code = strtoupper(trim($pl_g['position']));
            $grp_key = isset($td_pos_group[$code]) ? $td_pos_group[$code] : 'MID';
            $td_groups[$grp_key]['players'][] = $pl_g;
        }
      ?>
      <div class="squad-groups">
        <?php foreach ($td_groups as $grp): ?>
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
                      $p_photo = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
                  } elseif (file_exists('img/players/' . $player['id'] . '.png')) {
                      $p_photo = "img/players/" . intval($player['id']) . ".png";
                  } else {
                      $p_photo = "img/players/default.png";
                  }
                  $loan_info = isset($loan_info_by_player[intval($player['id'])]) ? $loan_info_by_player[intval($player['id'])] : null;
                  $is_loaned_out = !empty($player['is_loaned_out']);
                  $card_cls = $is_loaned_out ? ' pcard-loaned-out' : ($loan_info ? ' pcard-loaned' : '');
                  $window_label = $loan_info ? (!empty($loan_info['end_window_name']) ? $loan_info['end_window_name'] : ('#' . intval($loan_info['end_window_id']))) : '';
                ?>
                <?php
                  $num = intval($player['club_number']);
                  $pos = pm5_display_position($player['position']);
                  $pid = intval($player['id']);
                ?>
                <div class="ppro<?php echo $card_cls; ?>" data-href="player.php?id=<?php echo $pid; ?>">
                  <div class="ppro-hero">
                    <?php if ($num > 0): ?><span class="ppro-wm"><?php echo $num; ?></span><?php endif; ?>
                    <?php if (isset($called_up[$pid])): ?><span class="ppro-nt" title="Вызван в сборную"><i class="fa-solid fa-globe"></i></span><?php endif; ?>
                    <a class="ppro-photo-link" href="player.php?id=<?php echo $pid; ?>">
                      <img class="ppro-photo" src="<?php echo htmlspecialchars($p_photo); ?>" alt="<?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?>">
                    </a>
                    <div class="ppro-hd">
                      <a class="ppro-name" href="player.php?id=<?php echo $pid; ?>"><?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                      <?php if ($num > 0): ?><div class="ppro-num"><?php echo $num; ?></div><?php endif; ?>
                      <div class="ppro-pos"><?php echo htmlspecialchars($pos, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                  </div>
                  <?php if ($loan_info && $is_loaned_out): ?>
                    <div class="ppro-loan out">В аренде в <?php echo htmlspecialchars($loan_info['borrower_club_name'], ENT_QUOTES, 'UTF-8'); ?> до ТО <?php echo htmlspecialchars($window_label, ENT_QUOTES, 'UTF-8'); ?></div>
                  <?php elseif ($loan_info): ?>
                    <div class="ppro-loan">В аренде из <?php echo htmlspecialchars($loan_info['lender_club_name'], ENT_QUOTES, 'UTF-8'); ?> до ТО <?php echo htmlspecialchars($window_label, ENT_QUOTES, 'UTF-8'); ?></div>
                  <?php endif; ?>
                  <div class="ppro-stats">
                    <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-flag"></i></span><span class="ppro-k">Национальность</span><span class="ppro-val"><?php echo pm5_flag_html($player['nationality'], 'lg'); ?></span></div>
                    <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-calendar-days"></i></span><span class="ppro-k">Возраст</span><span class="ppro-val"><?php echo intval($player['age']); ?></span></div>
                    <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-wallet"></i></span><span class="ppro-k">Зарплата</span><span class="ppro-val">
                      <?php if ($edit_salaries && !$is_loaned_out): ?>
                        <input class="input pcard-salary-input" type="number" name="salary[<?php echo $pid; ?>]" value="<?php echo htmlspecialchars(dashboard_input_millions($player['salary']), ENT_QUOTES, 'UTF-8'); ?>" step="0.1" min="0.5">
                      <?php else: ?>
                        <?php echo pm5_format_millions_precise($player['salary']); ?> млн
                      <?php endif; ?>
                    </span></div>
                    <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-tag"></i></span><span class="ppro-k">Выкуп</span><span class="ppro-val"><?php echo pm5_format_millions_precise(intval($player['salary']) * 15); ?> млн</span></div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <?php if ($edit_salaries): ?>
      <div class="center">
        <button class="btn-primary" type="submit">Сохранить зарплаты</button>
      </div>
      <?php endif; ?>
    </form>

    <?php if ($edit_budget): ?>
    <div class="card" style="margin-top:16px;">
      <div class="card-header">
        <div class="card-title">
          <span class="icon"><i class="fa-solid fa-coins"></i></span>
          Редактирование бюджета
        </div>
      </div>

      <form method="post" class="budget-edit">
        <?php if ($is_admin): ?><input type="hidden" name="club_id" value="<?php echo $club_id; ?>"><?php endif; ?>

        <span class="badge"><i class="fa-solid fa-coins"></i> Новый бюджет (млн)</span>

        <input class="input"
               type="number"
               name="budget"
               value="<?php echo htmlspecialchars(dashboard_input_millions($club['budget']), ENT_QUOTES, 'UTF-8'); ?>"
               step="0.5"
               min="0"
               required>

        <button class="btn-primary" type="submit">Сохранить</button>
      </form>
    </div>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="card">
    <div class="card-header">
      <div class="card-title">
        <span class="icon"><i class="fa-solid fa-users"></i></span>
        Состав клуба
      </div>
    </div>
    <div class="badge"><i class="fa-solid fa-circle-info"></i> В этом клубе пока нет игроков.</div>
  </div>
  <?php endif; ?>

  <?php if ($is_admin_or_moderator): ?>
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
                <th>Дата</th>
                <th>Причина</th>
                <th>Изменение</th>
                <th>Баланс после</th>
                <th>Изменил</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($budget_history as $bh):
                $bh_delta = intval($bh['new_budget']) - intval($bh['old_budget']);
                $bh_delta_fmt = ($bh_delta >= 0 ? '+' : '') . pm5_format_millions_precise($bh_delta) . ' млн';
                $bh_delta_color = $bh_delta >= 0 ? 'var(--accent)' : 'var(--danger)';

                $bh_ref_type = isset($bh['reference_type']) ? $bh['reference_type'] : '';
                $bh_ref_id   = isset($bh['reference_id']) ? intval($bh['reference_id']) : 0;
                $bh_link = '';
                if ($bh_ref_id > 0) {
                    $bh_loan_types = array('loan_bid' => 1, 'loan_refund' => 1, 'loan_sale' => 1);
                    if (isset($bh_loan_types[$bh_ref_type])) {
                        $bh_link = 'loan_lot.php?id=' . $bh_ref_id;
                    } elseif ($bh_ref_type === 'exchange') {
                        $bh_link = 'exchange_lot.php?id=' . $bh_ref_id;
                    } elseif ($bh_ref_type !== 'admin_edit' && $bh_ref_type !== 'manual') {
                        $bh_link = 'lot.php?id=' . $bh_ref_id;
                    }
                }

                $bh_reason_text = htmlspecialchars(!empty($bh['reason']) ? $bh['reason'] : '—', ENT_QUOTES, 'UTF-8');
                if ($bh_link) {
                    $bh_reason_html = '<a href="' . htmlspecialchars($bh_link, ENT_QUOTES, 'UTF-8') . '" style="color:var(--text-main);border-bottom:1px dashed var(--border-glow);transition:color .15s;">' . $bh_reason_text . '</a>';
                } else {
                    $bh_reason_html = $bh_reason_text;
                }
              ?>
              <tr>
                <td style="white-space:nowrap;"><?php echo htmlspecialchars(pm5_format_dt($bh['changed_at'], 'd.m.Y H:i'), ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?php echo $bh_reason_html; ?></td>
                <td style="font-weight:700;color:<?php echo $bh_delta_color; ?>;"><?php echo $bh_delta_fmt; ?></td>
                <td><?php echo pm5_format_millions_precise($bh['new_budget']); ?> млн</td>
                <td><?php echo !empty($bh['username']) ? htmlspecialchars($bh['username'], ENT_QUOTES, 'UTF-8') : '—'; ?></td>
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

  </main>
</div>

<style>
tr.player-row[data-href] { cursor: pointer; }
tr.player-row[data-href]:hover td { background: rgba(124,182,255,0.06); }
.pcard[data-href], .ppro[data-href] { cursor: pointer; }
</style>
<script>
// Клик по любой области строки/карточки игрока открывает его карточку.
// Игнорируем клики по интерактивным элементам (поле зарплаты, кнопки, ссылки).
(function(){
  var rows = document.querySelectorAll('tr.player-row[data-href], .pcard[data-href], .ppro[data-href]');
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
