<?php
// ============================
// Exchange create (PM5 Dark)
// Совместимо со стеком transfer_market.php: includes/auth.php + db_old.php
// Добавлен вывод фатальных ошибок (для диагностики HTTP 500)
// ============================

header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Пытаемся показать фатальные ошибки даже если сервер отдаёт 500
function pm5_exchange_shutdown_handler(){
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        echo "\n\n<div style=\"max-width:1100px;margin:20px auto;padding:14px;border-radius:12px;background:#210; color:#ffd; border:1px solid rgba(255,200,120,.35); font-family:Consolas,monospace; white-space:pre-wrap;\">";
        echo "FATAL: " . $e['message'] . "\n" . $e['file'] . ":" . $e['line'];
        echo "</div>";
    }
}
register_shutdown_function('pm5_exchange_shutdown_handler');

session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/money_helpers.php';
require_once 'includes/exchange_helpers.php';

// check_transfer_window.php не обязателен, но если у тебя есть — подключим (не упадём если нет)
if (file_exists('includes/check_transfer_window.php')) {
    require_once 'includes/check_transfer_window.php';
}

function pm5_exchange_has_column($db, $table, $column) {
    $table = mysql_real_escape_string($table, $db);
    $column = mysql_real_escape_string($column, $db);
    $res = mysql_query("SHOW COLUMNS FROM `$table` LIKE '$column'", $db);
    return ($res && mysql_num_rows($res) > 0);
}

$user_id = 0;
if (isset($_SESSION['user']['id'])) {
    $user_id = intval($_SESSION['user']['id']);
}

$session_club_id = 0;
if (isset($_SESSION['club_id'])) {
    $session_club_id = intval($_SESSION['club_id']);
} elseif (isset($_SESSION['user']['club_id'])) {
    $session_club_id = intval($_SESSION['user']['club_id']);
}

if ($user_id <= 0 && $session_club_id <= 0) {
    header('HTTP/1.1 403 Forbidden'); // http_response_code() отсутствует в PHP 5.3
    die('Нет доступа.');
}

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function ec_photo($id, $id_sofifa){
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf, 0, 3) . '/' . substr($sf, 3) . '/26_120.png');
    }
    $local = 'img/players/' . intval($id) . '.png';
    return file_exists($local) ? $local : 'img/players/default.png';
}

// 1) Текущее трансферное окно (обмены доступны с 48ч ТО — после выкупов —
//    и до 23:59 последнего дня ТО)
$window = null;
$window_id = null;
if (function_exists('pm5_get_current_window')) {
    $cw = pm5_get_current_window();
    if (pm5_is_loan_exchange_open($cw)) {
        // Подтягиваем полную запись окна (для совместимости с остальной логикой)
        $res_window = mysql_query("SELECT * FROM transfer_windows WHERE id = " . intval($cw['id']) . " LIMIT 1", $db);
        if ($res_window && mysql_num_rows($res_window) > 0) {
            $window = mysql_fetch_assoc($res_window);
            $window_id = intval($window['id']);
        }
    }
} else {
    $res_window = mysql_query("SELECT * FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1", $db);
    if ($res_window && mysql_num_rows($res_window) > 0) {
        $window = mysql_fetch_assoc($res_window);
        $window_id = intval($window['id']);
    }
}

// 2) Наш клуб
$me = null;
if ($user_id > 0) {
    $me_res = mysql_query("
    SELECT u.id, u.club_id, c.name AS club_name, c.budget
    FROM users u
    JOIN clubs c ON u.club_id = c.id
    WHERE u.id = $user_id
    LIMIT 1
", $db);
    if ($me_res && mysql_num_rows($me_res) > 0) {
        $me = mysql_fetch_assoc($me_res);
    }
}

if (!$me && $session_club_id > 0) {
    $club_res = mysql_query("SELECT id, name AS club_name, budget FROM clubs WHERE id = $session_club_id LIMIT 1", $db);
    if ($club_res && mysql_num_rows($club_res) > 0) {
        $club_data = mysql_fetch_assoc($club_res);
        $me = array(
            'id' => 0,
            'club_id' => intval($club_data['id']),
            'club_name' => $club_data['club_name'],
            'budget' => $club_data['budget']
        );
    }
}

if (!$me) {
    die('Не удалось определить клуб пользователя.');
}
$club_from_id = intval($me['club_id']);

$errors = array();
$success = null;

// ===== helper: check player belongs to club and not in listing/exchange
function player_ok_for_exchange($player_id, $club_id, $db, &$salary_out){
    $player_id = intval($player_id);
    $club_id = intval($club_id);

    $r = mysql_query("SELECT id, salary, club_id FROM players WHERE id = $player_id LIMIT 1", $db);
    if (!$r || mysql_num_rows($r) === 0) return 'Игрок не найден.';
    $p = mysql_fetch_assoc($r);
    if (intval($p['club_id']) !== $club_id) return 'Игрок принадлежит другому клубу.';

    $r2 = mysql_query("SELECT id FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
    if ($r2 && mysql_num_rows($r2) > 0) return 'Игрок участвует в аукционе/выкупе.';

    $r3 = mysql_query("\n        SELECT id FROM transfer_exchanges\n        WHERE status = 'pending'\n          AND (\n            players_from LIKE '%,$player_id,%' OR players_from LIKE '$player_id,%' OR players_from LIKE '%,$player_id' OR players_from = '$player_id'\n            OR\n            players_to   LIKE '%,$player_id,%' OR players_to   LIKE '$player_id,%' OR players_to   LIKE '%,$player_id' OR players_to   = '$player_id'\n          )\n        LIMIT 1\n    ", $db);
    if ($r3 && mysql_num_rows($r3) > 0) return 'Игрок уже участвует в другом обмене.';

    $r4 = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id = $player_id AND status = 'active' LIMIT 1", $db);
    if ($r4 && mysql_num_rows($r4) > 0) return 'Игрок участвует в аренде.';

    // Арендованный игрок (на момент аренды club_id = клуб-арендатор) не подлежит обмену
    $r4b = mysql_query("SELECT id FROM transfer_loans WHERE player_id = $player_id AND status = 'active' LIMIT 1", $db);
    if ($r4b && mysql_num_rows($r4b) > 0) return 'Игрок арендован — недоступен для обмена.';

    // Нельзя продать игрока в то же ТО, в которое он был куплен (аукцион/выкуп/драфт/обмен)
    global $window;
    if ($window && isset($window['id'])) {
        $window_id_local = intval($window['id']);
        $window_start = mysql_real_escape_string($window['start_time'], $db);
        $window_end = mysql_real_escape_string($window['end_time'], $db);

        $rb1 = mysql_query("SELECT tl.id FROM transfer_listings tl JOIN users ub ON ub.id = tl.current_bidder_id WHERE tl.player_id = $player_id AND tl.active = 0 AND tl.current_bidder_id IS NOT NULL AND ub.club_id = $club_id AND tl.transfer_window_id = $window_id_local LIMIT 1", $db);
        if ($rb1 && mysql_num_rows($rb1) > 0) return 'Нельзя отдать игрока в обмен в то же ТО, в которое он был куплен.';

        $rb2 = mysql_query("
            SELECT te.id FROM transfer_exchanges te
            WHERE te.status = 'approved'
              AND te.created_at BETWEEN '$window_start' AND '$window_end'
              AND (
                (te.club_from_id = $club_id AND (
                    te.players_to LIKE '%,$player_id,%' OR te.players_to LIKE '$player_id,%' OR te.players_to LIKE '%,$player_id' OR te.players_to = '$player_id'
                ))
                OR
                (te.club_to_id = $club_id AND (
                    te.players_from LIKE '%,$player_id,%' OR te.players_from LIKE '$player_id,%' OR te.players_from LIKE '%,$player_id' OR te.players_from = '$player_id'
                ))
              )
            LIMIT 1
        ", $db);
        if ($rb2 && mysql_num_rows($rb2) > 0) return 'Нельзя отдать игрока в обмен в то же ТО, в которое он был получен по обмену.';
    }

    $salary_out += intval($p['salary']);
    return null;
}

// =============================
// POST: создание обмена
// =============================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$window_id) {
        $cw_check = function_exists('pm5_get_current_window') ? pm5_get_current_window() : null;
        if ($cw_check && time() < pm5_loan_exchange_open_ts($cw_check)) {
            $errors[] = 'Обмены откроются после закрытия выкупов (через 48 часов от начала ТО).';
        } else {
            $errors[] = 'Трансферное окно не активно (или период обменов завершён).';
        }
    }

    $club_to_id = intval(isset($_POST['club_to_id']) ? $_POST['club_to_id'] : 0);
    if ($club_to_id <= 0 || $club_to_id === $club_from_id) {
        $errors[] = 'Неверный клуб-партнёр.';
    }

    $players_from_raw = isset($_POST['players_from']) ? (array)$_POST['players_from'] : array();
    $players_to_raw   = isset($_POST['players_to']) ? (array)$_POST['players_to'] : array();

    $players_from = array_values(array_filter(array_map('intval', $players_from_raw)));
    $players_to   = array_values(array_filter(array_map('intval', $players_to_raw)));

    $count_from = count($players_from);
    $count_to   = count($players_to);

    if ($count_from < 1 || $count_from > 2 || $count_to < 1 || $count_to > 2) {
        $errors[] = 'Разрешены только форматы 1x1, 2x1, 1x2, 2x2.';
    }

    $salary_from = 0;
    $salary_to   = 0;

    if (empty($errors)) {
        foreach ($players_from as $pid) {
            $msg = player_ok_for_exchange($pid, $club_from_id, $db, $salary_from);
            if ($msg) { $errors[] = 'Отдаваемые: ' . $msg; break; }
        }
    }

    if (empty($errors)) {
        foreach ($players_to as $pid) {
            $msg = player_ok_for_exchange($pid, $club_to_id, $db, $salary_to);
            if ($msg) { $errors[] = 'Получаемые: ' . $msg; break; }
        }
    }

    // лимит разницы зарплат
    if (empty($errors)) {
        $diff = abs($salary_from - $salary_to);
        if ($count_from == 1 && $count_to == 1 && $diff > 2000000) $errors[] = 'Превышен лимит 2 млн.';
        if (($count_from == 2 && $count_to == 1) || ($count_from == 1 && $count_to == 2)) {
            if ($diff > 4000000) $errors[] = 'Превышен лимит 4 млн.';
        }
        if ($count_from == 2 && $count_to == 2 && $diff > 5000000) $errors[] = 'Превышен лимит 5 млн.';
    }

    // доплата (пользователь вводит в млн, умножаем на 1 000 000)
    $extra_payment = intval(round(floatval(isset($_POST['extra_payment']) ? $_POST['extra_payment'] : 0) * 1000000));
    $payment_side  = (string)(isset($_POST['payment_side']) ? $_POST['payment_side'] : '');
    $payment_from_club_id = "NULL";

    if (empty($errors)) {
        if ($extra_payment < 0 || $extra_payment > 15000000) $errors[] = 'Доплата от 0 до 15 млн.';
    }

    if (empty($errors) && $extra_payment > 0) {
        if ($payment_side === 'from') {
            $payment_from_club_id = (string)$club_from_id;
        } elseif ($payment_side === 'to') {
            $payment_from_club_id = (string)$club_to_id;
        } else {
            $errors[] = 'Не указано, кто платит доплату.';
        }

        if (empty($errors)) {
            $r = mysql_query("SELECT budget FROM clubs WHERE id = ".intval($payment_from_club_id)." LIMIT 1", $db);
            $cd = ($r && mysql_num_rows($r) > 0) ? mysql_fetch_assoc($r) : null;
            if (!$cd || intval($cd['budget']) < $extra_payment) $errors[] = 'Недостаточно средств для доплаты.';
        }
    }

    // лимит обменов за ТО: 2
    if (empty($errors) && $window) {
        $start = mysql_real_escape_string($window['start_time'], $db);
        $end   = mysql_real_escape_string($window['end_time'], $db);
        $r = mysql_query("\n            SELECT COUNT(*) AS cnt\n            FROM transfer_exchanges\n            WHERE (club_from_id = $club_from_id OR club_to_id = $club_from_id)\n              AND created_at BETWEEN '$start' AND '$end'\n        ", $db);
        $cnt = 0;
        if ($r && mysql_num_rows($r) > 0) {
            $cnt_row = mysql_fetch_assoc($r);
            $cnt = intval($cnt_row['cnt']);
        }
        if ($cnt >= 2) $errors[] = 'Ваш клуб уже совершил максимальное количество обменов (2) за текущее ТО.';
    }

    // insert
    if (empty($errors)) {
        $players_from_str = mysql_real_escape_string(implode(',', $players_from), $db);
        $players_to_str   = mysql_real_escape_string(implode(',', $players_to), $db);

        $created_at = date('Y-m-d H:i:s');
        $expires_at = date('Y-m-d H:i:s', time() + 86400);

        $has_exchange_window_col = pm5_exchange_has_column($db, 'transfer_exchanges', 'transfer_window_id');
        $window_id_for_insert = ($window && isset($window['id'])) ? intval($window['id']) : 'NULL';

        if ($has_exchange_window_col) {
            $sql = "\n            INSERT INTO transfer_exchanges\n              (club_from_id, club_to_id,\n               players_from, players_to,\n               salary_from, salary_to,\n               extra_payment, payment_from_club_id,\n               status, created_at, expires_at, transfer_window_id)\n            VALUES\n              ($club_from_id, $club_to_id,\n               '$players_from_str', '$players_to_str',\n               $salary_from, $salary_to,\n               $extra_payment, $payment_from_club_id,\n               'pending', '$created_at', '$expires_at', $window_id_for_insert)\n        ";
        } else {
            $sql = "\n            INSERT INTO transfer_exchanges\n              (club_from_id, club_to_id,\n               players_from, players_to,\n               salary_from, salary_to,\n               extra_payment, payment_from_club_id,\n               status, created_at, expires_at)\n            VALUES\n              ($club_from_id, $club_to_id,\n               '$players_from_str', '$players_to_str',\n               $salary_from, $salary_to,\n               $extra_payment, $payment_from_club_id,\n               'pending', '$created_at', '$expires_at')\n        ";
        }

        $ok = mysql_query($sql, $db);
        if (!$ok) {
            $errors[] = 'Ошибка БД: ' . mysql_error($db);
        } else {
            $new_exchange_id = intval(mysql_insert_id($db));
            // Резервируем доплату сразу — чтобы инициатор/партнёр не мог потратить
            // зарезервированные деньги до подтверждения. При отклонении/истечении
            // деньги вернутся через pm5_refund_exchange_extra_payment.
            if ($extra_payment > 0 && $payment_from_club_id !== 'NULL' && $new_exchange_id > 0) {
                $reserved = pm5_reserve_exchange_extra_payment($db, $new_exchange_id, intval($payment_from_club_id), $extra_payment, $user_id);
                if (!$reserved && pm5_exchange_table_has_reserved_column($db)) {
                    // Не смогли зарезервировать — откатываем создание обмена.
                    mysql_query("DELETE FROM transfer_exchanges WHERE id = $new_exchange_id LIMIT 1", $db);
                    $errors[] = 'Недостаточно средств для резерва доплаты (возможно, бюджет изменился).';
                } else {
                    $success = 'Обмен успешно создан. Доплата зарезервирована до подтверждения/отклонения.';
                }
            } else {
                $success = 'Обмен успешно создан.';
            }
        }
    }
}

// =============================
// GET: данные для интерфейса
// =============================
$club_to_id_selected = 0;
if (isset($_POST['club_to_id'])) {
    $club_to_id_selected = intval($_POST['club_to_id']);
} elseif (isset($_GET['club_to_id'])) {
    $club_to_id_selected = intval($_GET['club_to_id']);
}
if ($club_to_id_selected === $club_from_id) $club_to_id_selected = 0;

$clubs_res = mysql_query("SELECT c.id, c.name FROM clubs c WHERE c.id <> $club_from_id AND c.league_id IS NOT NULL AND c.league_id > 0 AND EXISTS (SELECT 1 FROM users u WHERE u.club_id = c.id) ORDER BY c.name", $db);

// Оставляем в списках только игроков, доступных к обмену (исключаем тех, кто
// пришёл в это ТО, на аукционе/в аренде и т.п.) — та же проверка, что и на submit.
function ec_eligible_players($res, $owner_club_id, $db) {
    $out = array();
    if ($res) {
        while ($p = mysql_fetch_assoc($res)) {
            $tmp = 0;
            if (player_ok_for_exchange(intval($p['id']), $owner_club_id, $db, $tmp) === null) {
                $out[] = $p;
            }
        }
    }
    return $out;
}

$my_players_res = mysql_query("SELECT id, name, position, salary, id_sofifa FROM players WHERE club_id = $club_from_id ORDER BY name", $db);
$my_players = ec_eligible_players($my_players_res, $club_from_id, $db);

$to_club = null;
$to_players = array();
$to_players_loaded = false;
if ($club_to_id_selected > 0) {
    $to_club_res = mysql_query("SELECT id, name, budget FROM clubs WHERE id = $club_to_id_selected LIMIT 1", $db);
    if ($to_club_res && mysql_num_rows($to_club_res) > 0) {
        $to_club = mysql_fetch_assoc($to_club_res);
        $to_players_res = mysql_query("SELECT id, name, position, salary, id_sofifa FROM players WHERE club_id = $club_to_id_selected ORDER BY name", $db);
        $to_players = ec_eligible_players($to_players_res, $club_to_id_selected, $db);
        $to_players_loaded = ($to_players_res !== false);
    }
}

$selected_from = array_map('intval', isset($_POST['players_from']) ? (array)$_POST['players_from'] : array());
$selected_to   = array_map('intval', isset($_POST['players_to']) ? (array)$_POST['players_to'] : array());
$extra_payment_val = floatval(isset($_POST['extra_payment']) ? $_POST['extra_payment'] : 0);
$payment_side_val  = (string)(isset($_POST['payment_side']) ? $_POST['payment_side'] : '');

?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Оформить обмен</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg-page:#05060a; --bg-glass-strong:rgba(16,19,32,0.78);
  --border-subtle:rgba(255,255,255,0.06); --border-glow:rgba(181,255,59,0.25);
  --text-main:#f5f7ff; --text-muted:#8b90a0; --accent:#b5ff3b;
  --accent-soft:rgba(181,255,59,0.18); --accent-glow:rgba(181,255,59,0.08);
  --danger:#ff5c5c; --shadow-card:0 8px 32px rgba(0,0,0,0.4);
  --radius-xl:24px; --radius-lg:18px; --radius-md:12px; --radius-pill:999px;
  --ease-out:cubic-bezier(0.22,1,0.36,1); --ease-spring:cubic-bezier(0.34,1.56,0.64,1);
  --font-display:'Outfit',system-ui,sans-serif; --font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{font-family:var(--font-display);background:var(--bg-page);color:var(--text-main);overflow-x:hidden;-webkit-font-smoothing:antialiased;}
.ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden;}
.ambient::before{content:'';position:absolute;top:-30vh;left:-20vw;width:80vw;height:80vh;background:radial-gradient(ellipse,rgba(181,255,59,0.04) 0%,transparent 70%);animation:drift 18s ease-in-out infinite alternate;}
.ambient::after{content:'';position:absolute;bottom:-20vh;right:-15vw;width:60vw;height:60vh;background:radial-gradient(ellipse,rgba(16,19,32,0.7) 0%,transparent 70%);animation:drift 22s ease-in-out infinite alternate-reverse;}
@keyframes drift{0%{transform:translate(0,0) scale(1);}100%{transform:translate(60px,40px) scale(1.08);}}
.sitebar{position:sticky;top:0;z-index:100;display:flex;align-items:center;justify-content:space-between;padding:0 40px;height:60px;backdrop-filter:blur(30px) saturate(1.4);-webkit-backdrop-filter:blur(30px) saturate(1.4);background:rgba(5,6,10,0.7);border-bottom:1px solid var(--border-subtle);position:relative;z-index:2;}
.logo{display:flex;align-items:center;gap:10px;font-weight:700;font-size:15px;letter-spacing:0.08em;text-transform:uppercase;color:var(--text-muted);text-decoration:none;}
.logo:hover{color:var(--text-main);}
.logo-mark{width:28px;height:28px;border-radius:8px;background:linear-gradient(135deg,var(--accent),#78c81f);display:grid;place-items:center;font-size:11px;font-weight:800;color:#05060a;box-shadow:0 0 20px rgba(181,255,59,0.15);}
.topbar-tag{font-family:var(--font-mono);font-size:10px;font-weight:500;color:var(--accent);padding:3px 8px;border-radius:var(--radius-pill);border:1px solid rgba(181,255,59,0.2);background:rgba(181,255,59,0.06);letter-spacing:0.04em;}
.container{position:relative;z-index:2;max-width:1100px;margin:0 auto;padding:32px 24px 60px;animation:fadeUp .6s var(--ease-out) both;}
@keyframes fadeUp{from{opacity:0;transform:translateY(20px);}to{opacity:1;transform:translateY(0);}}
.topbar{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:20px;}
h1{font-size:22px;font-weight:700;letter-spacing:-0.01em;}
.sub{margin-top:6px;color:var(--text-muted);font-size:13px;}
.actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;}
.badge{display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border-radius:var(--radius-pill);background:rgba(5,6,10,0.6);border:1px solid var(--border-subtle);font-size:12px;font-weight:500;color:var(--text-muted);white-space:nowrap;}
.badge i{color:var(--accent);}
.btn{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;border-radius:var(--radius-md);border:1px solid rgba(255,255,255,0.08);background:rgba(3,5,12,0.7);color:var(--text-main);font-family:var(--font-display);font-size:11px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;text-decoration:none;cursor:pointer;transition:all .25s var(--ease-out);}
.btn:hover{border-color:var(--border-glow);background:rgba(181,255,59,0.06);transform:translateY(-1px);}
.btn i{color:var(--accent);}
.btn-primary{color:#05060a;background:linear-gradient(135deg,#d4ff80 0%,#b5ff3b 40%,#78c81f 100%);border:none;box-shadow:0 4px 20px rgba(181,255,59,0.2);font-weight:700;letter-spacing:0.08em;}
.btn-primary:hover{transform:scale(1.03);box-shadow:0 6px 30px rgba(181,255,59,0.3);background:linear-gradient(135deg,#d4ff80 0%,#b5ff3b 40%,#78c81f 100%);}
.btn-primary i{color:#05060a;}
.notice{margin:16px 0 0;padding:14px 18px;border-radius:var(--radius-lg);border:1px solid var(--border-glow);background:var(--accent-glow);color:var(--text-muted);font-size:13px;line-height:1.5;}
.notice b{color:var(--text-main);}
.notice.err{border-color:rgba(255,92,92,0.3);background:rgba(255,92,92,0.08);}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:16px;}
.card{border-radius:var(--radius-xl);border:1px solid var(--border-subtle);background:var(--bg-glass-strong);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);box-shadow:var(--shadow-card);padding:18px;position:relative;overflow:hidden;}
.card::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.2),transparent);}
.field{display:flex;flex-direction:column;gap:8px;}
label{font-size:11px;font-weight:600;letter-spacing:.04em;color:var(--text-muted);}
select,input{padding:10px 12px;border-radius:var(--radius-md);border:1px solid var(--border-subtle);background:rgba(255,255,255,0.03);color:var(--text-main);font-family:var(--font-display);font-size:13px;outline:none;transition:border-color .3s,box-shadow .3s;}
select:focus,input:focus{border-color:var(--border-glow);box-shadow:0 0 0 3px var(--accent-soft);}
select option{background:#0B1220;color:#EAF1FF;}
.lists{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:14px;}
.list{max-height:440px;overflow:auto;border-radius:var(--radius-lg);border:1px solid var(--border-subtle);background:rgba(0,0,0,0.18);padding:8px;}
.item{display:flex;gap:10px;align-items:center;padding:8px;border-radius:var(--radius-md);cursor:pointer;transition:background .15s;}
.item:hover{background:rgba(181,255,59,0.05);}
.item input{margin:0;flex-shrink:0;accent-color:var(--accent);width:16px;height:16px;}
.item-photo{width:40px;height:40px;border-radius:10px;object-fit:contain;background:linear-gradient(145deg,#1d2235,#0b0d18);border:1px solid rgba(255,255,255,0.08);flex-shrink:0;}
.item-name{font-weight:600;font-size:13px;}
.meta{font-size:11px;color:var(--text-muted);margin-top:2px;}
.hint{margin-top:8px;font-size:12px;color:var(--text-muted);line-height:1.5;}
.footer{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-top:18px;}
.sep{height:1px;background:var(--border-subtle);margin:16px 0;}
@media (max-width:920px){.grid,.lists{grid-template-columns:1fr;}.sitebar{padding:0 16px;height:52px;}.container{padding:20px 14px 40px;}}
</style>
</head>
<body>
<div class="ambient"></div>
<header class="sitebar">
  <a href="index.php" class="logo"><div class="logo-mark">PM5</div> pm5online.ru</a>
  <span class="topbar-tag">обмен</span>
</header>

<div class="container">
  <div class="topbar">
    <div>
      <h1>Оформить обмен</h1>
      <div class="sub">Собери пакет игроков, укажи доплату и отправь предложение клубу‑партнёру</div>
    </div>
    <div class="actions">
      <span class="badge"><i class="fa-solid fa-shield-halved"></i> <?php echo h($me['club_name']); ?></span>
      <a class="btn" href="transfer_market.php"><i class="fa-solid fa-arrow-left"></i> Назад</a>
    </div>
  </div>

  <?php if (!$window_id):
    $cw_msg = function_exists('pm5_get_current_window') ? pm5_get_current_window() : null;
    $is_pre_open = ($cw_msg && time() < pm5_loan_exchange_open_ts($cw_msg));
  ?>
    <div class="notice err"><b>
      <?php if ($is_pre_open): ?>
        Обмены ещё не открыты.
      <?php else: ?>
        Трансферное окно не активно.
      <?php endif; ?>
    </b>
    <?php if ($is_pre_open): ?>
      Сейчас идёт период выкупов (48 часов с начала ТО). Обмены и аренды откроются после его завершения.
    <?php else: ?>
      Создание обменов недоступно.
    <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="notice">
      <b>ТО:</b> <?php echo h(isset($window['name']) ? $window['name'] : ('#'.$window_id)); ?> ·
      <b>период:</b> <?php echo h(pm5_format_dt($window['start_time'], 'd.m.Y H:i')); ?> — <?php echo h(pm5_format_dt($window['end_time'], 'd.m.Y H:i')); ?> (<?php echo h(pm5_tz_label()); ?>)
    </div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="notice err">
      <b>Не получилось создать обмен:</b>
      <ul style="margin:8px 0 0 18px;">
        <?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if ($success): ?>
    <div class="notice"><b><?php echo h($success); ?></b> Он появится в списке на трансферном рынке.</div>
  <?php endif; ?>

  <form method="get" action="exchange_create.php" style="margin-top:16px;">
    <div class="card">
      <div class="field">
        <label>Клуб‑партнёр (для загрузки списка игроков)</label>
        <select name="club_to_id" onchange="this.form.submit()">
          <option value="">— выбери клуб —</option>
          <?php if ($clubs_res): while($c = mysql_fetch_assoc($clubs_res)): $cid=intval($c['id']); ?>
            <option value="<?php echo $cid; ?>" <?php echo ($club_to_id_selected===$cid?'selected':''); ?>><?php echo h($c['name']); ?></option>
          <?php endwhile; endif; ?>
        </select>
        <div class="hint">Выбор клуба обновляет правый список игроков.</div>
      </div>
    </div>
  </form>

  <form method="post" action="exchange_create.php" <?php echo (!$window_id ? 'style="opacity:.55; pointer-events:none;"' : ''); ?>>
    <input type="hidden" name="club_to_id" value="<?php echo intval($club_to_id_selected); ?>">

    <div class="grid">
      <div class="card">
        <div class="field">
          <label>Доплата (0–15 млн)</label>
          <input type="number" name="extra_payment" min="0" max="15" step="0.5" value="<?php echo ($extra_payment_val > 0 ? rtrim(rtrim(number_format($extra_payment_val, 1, '.', ''), '0'), '.') : '0'); ?>">
          <div class="hint">Если доплата &gt; 0 — выбери, кто платит.</div>
        </div>

        <div class="sep"></div>

        <div class="field">
          <label>Кто платит доплату</label>
          <select name="payment_side">
            <option value="" <?php echo ($payment_side_val===''?'selected':''); ?>>— не требуется (если доплата 0) —</option>
            <option value="from" <?php echo ($payment_side_val==='from'?'selected':''); ?>>Плачу я (<?php echo h($me['club_name']); ?>)</option>
            <?php if ($to_club): ?>
              <option value="to" <?php echo ($payment_side_val==='to'?'selected':''); ?>>Платит партнёр (<?php echo h($to_club['name']); ?>)</option>
            <?php endif; ?>
          </select>
        </div>
      </div>

      <div class="card">
        <div class="hint" style="margin:0;">Форматы: 1x1, 2x1, 1x2, 2x2. Максимум 2 игрока с каждой стороны.</div>
        <div class="hint" style="margin:6px 0 0;">Срок действия: 24 часа (попадёт в общий список рынка).</div>
      </div>
    </div>

    <div class="lists">
      <div>
        <div class="hint" style="margin:10px 0 8px;">Игроки, которых ты отдаёшь</div>
        <div class="list">
          <?php if (empty($my_players)): ?>
            <div class="hint">Нет игроков, доступных к обмену.</div>
          <?php else: foreach ($my_players as $p): $pid=intval($p['id']); ?>
            <label class="item">
              <input type="checkbox" name="players_from[]" value="<?php echo $pid; ?>" <?php echo in_array($pid, $selected_from, true) ? 'checked' : ''; ?>>
              <img class="item-photo" src="<?php echo h(ec_photo($pid, $p['id_sofifa'])); ?>" alt="" loading="lazy">
              <div>
                <div class="item-name"><?php echo h($p['name']); ?></div>
                <div class="meta"><?php echo h(pm5_display_position($p['position'])); ?> · <?php echo h(pm5_format_salary($p['salary'])); ?></div>
              </div>
            </label>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <div>
        <div class="hint" style="margin:10px 0 8px;">Игроки, которых ты хочешь получить</div>
        <div class="list">
          <?php if (!$club_to_id_selected): ?>
            <div class="hint">Сначала выбери клуб‑партнёр выше.</div>
          <?php elseif (!$to_players_loaded): ?>
            <div class="hint">Не удалось загрузить игроков клуба.</div>
          <?php elseif (empty($to_players)): ?>
            <div class="hint">У клуба нет игроков, доступных к обмену.</div>
          <?php else: foreach ($to_players as $p): $pid=intval($p['id']); ?>
            <label class="item">
              <input type="checkbox" name="players_to[]" value="<?php echo $pid; ?>" <?php echo in_array($pid, $selected_to, true) ? 'checked' : ''; ?>>
              <img class="item-photo" src="<?php echo h(ec_photo($pid, $p['id_sofifa'])); ?>" alt="" loading="lazy">
              <div>
                <div class="item-name"><?php echo h($p['name']); ?></div>
                <div class="meta"><?php echo h(pm5_display_position($p['position'])); ?> · <?php echo h(pm5_format_salary($p['salary'])); ?></div>
              </div>
            </label>
          <?php endforeach; endif; ?>
        </div>
      </div>
    </div>

    <div class="footer">
      <button class="btn btn-primary" type="submit"><i class="fa-solid fa-paper-plane"></i> Отправить предложение</button>
      <a class="btn" href="transfer_market.php"><i class="fa-solid fa-xmark"></i> Отмена</a>
    </div>

  </form>

</div>

</body>
</html>
