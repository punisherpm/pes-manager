<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/db_old.php';
require_once 'includes/loan_helpers.php';
require_once 'includes/cron_observability.php';

$run_id = pm5_cron_observe_start($db, 'cron_finish_loans', 'finish active loans by transfer window id');
$processed = 0;
$success = 0;
$errors = 0;

// Возврат происходит, когда наступает ТО с именем >= return_window_name аренды.
// (имя — float-строка вида 0.5, 1.0, 1.5...). Если активного ТО нет, берём
// последнее стартовавшее.
$window = pm5_get_active_window($db);
$current_window_id = 0;
$current_window_name = '';

if ($window) {
    $current_window_id = intval($window['id']);
    $current_window_name = isset($window['name']) ? $window['name'] : '';
} else {
    $last_started_res = mysql_query("SELECT id, name FROM transfer_windows WHERE start_time <= NOW() ORDER BY start_time DESC LIMIT 1", $db);
    if ($last_started_res && mysql_num_rows($last_started_res) > 0) {
        $last_started = mysql_fetch_assoc($last_started_res);
        $current_window_id = intval($last_started['id']);
        $current_window_name = $last_started['name'];
    }
}

if ($current_window_id <= 0 || $current_window_name === '') {
    $msg = 'Не удалось определить текущее/последнее ТО.';
    echo $msg . "\n";
    pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors + 1, $msg);
    exit;
}

$current_name_num = floatval($current_window_name);
// Выбираем активные аренды, у которых return_window_name <= current_window_name
// (сравнение по float, чтобы 1.5 < 10.0 работало корректно).
// Фолбэк: старые аренды без return_window_name — по end_window_id <= current_window_id.
$res = mysql_query("
    SELECT * FROM transfer_loans
    WHERE status='active'
      AND (
        (return_window_name IS NOT NULL AND return_window_name <> '' AND CAST(return_window_name AS DECIMAL(10,2)) <= $current_name_num)
        OR (return_window_name IS NULL AND end_window_id IS NOT NULL AND end_window_id <= $current_window_id)
      )
", $db);
if (!$res || mysql_num_rows($res) == 0) {
    $msg = 'Нет аренд для возврата.';
    echo $msg . "\n";
    pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $msg);
    exit;
}

while ($loan = mysql_fetch_assoc($res)) {
    $processed++;
    $loan_id = intval($loan['id']);
    $player_id = intval($loan['player_id']);
    $lender_club_id = intval($loan['lender_club_id']);

    $ok_player = mysql_query("UPDATE players SET club_id = $lender_club_id WHERE id = $player_id", $db);
    $ok_loan = mysql_query("UPDATE transfer_loans SET status='finished', ended_at=NOW() WHERE id=$loan_id", $db);

    if ($ok_player && $ok_loan) {
        $success++;
        echo "Возврат аренды #$loan_id выполнен.\n";
    } else {
        $errors++;
        echo "Ошибка возврата аренды #$loan_id: " . mysql_error($db) . "\n";
    }
}

$status = ($errors > 0) ? (($success > 0) ? 'warning' : 'failed') : 'ok';
$msg = "Обработано {$processed}, успешно {$success}, ошибок {$errors}.";
pm5_cron_observe_finish($db, $run_id, $status, $processed, $success, $errors, $msg);
