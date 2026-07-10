<?php
/*
 * cron_finalize_salaries.php
 *
 * Снимает флаг needs_salary_update с игроков, если 3-дневное окно
 * смены зарплат после закрытия последнего ТО уже истекло.
 *
 * После этого старая зарплата (которая осталась с прошлого клуба после
 * перехода) фиксируется как текущая. Тренер всё ещё может менять её
 * через стандартную смену зарплат в следующих окнах.
 *
 * Рекомендуемая частота запуска: раз в час (cron).
 */

header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db_old.php';
require_once 'includes/cron_observability.php';

$run_id = pm5_cron_observe_start($db, 'cron_finalize_salaries', 'auto-clear needs_salary_update after 3-day window');
$processed = 0;
$success = 0;
$errors = 0;
$final_message = '';

try {
    // Берём самое свежее ТО (по end_time). Если оно есть — проверяем,
    // прошло ли 3 дня после end_time.
    $res = mysql_query("SELECT id, name, end_time FROM transfer_windows ORDER BY end_time DESC LIMIT 1", $db);
    if (!$res || mysql_num_rows($res) == 0) {
        $final_message = 'Нет ни одного ТО.';
        echo $final_message . "\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
        exit;
    }

    $window = mysql_fetch_assoc($res);
    $end_ts = strtotime($window['end_time']);
    $deadline = $end_ts + 3 * 86400;

    if (time() < $deadline) {
        $final_message = 'Срок смены зарплат после ТО «' . $window['name'] . '» ещё не истёк (до ' . date('Y-m-d H:i:s', $deadline) . ').';
        echo $final_message . "\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
        exit;
    }

    // Считаем, скольким игрокам ещё стоит флаг
    $cnt_res = mysql_query("SELECT COUNT(*) FROM players WHERE needs_salary_update = 1", $db);
    $processed = ($cnt_res && mysql_num_rows($cnt_res) > 0) ? intval(mysql_result($cnt_res, 0)) : 0;

    if ($processed === 0) {
        $final_message = 'Нет игроков с needs_salary_update = 1.';
        echo $final_message . "\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
        exit;
    }

    // Снимаем флаг — зарплата у этих игроков остаётся прежней (как у прошлого клуба)
    $upd = mysql_query("UPDATE players SET needs_salary_update = 0 WHERE needs_salary_update = 1", $db);
    if (!$upd) {
        $errors = $processed;
        $final_message = 'Ошибка обновления: ' . mysql_error($db);
        echo "❌ " . $final_message . "\n";
        pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors, $final_message);
        exit;
    }

    $success = mysql_affected_rows($db);
    $final_message = "Снят флаг needs_salary_update у {$success} игроков (ТО «{$window['name']}» закрыто >3 дней назад).";
    echo "✅ " . $final_message . "\n";
    pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
} catch (Exception $e) {
    $errors++;
    $final_message = 'Исключение: ' . $e->getMessage();
    echo "❌ " . $final_message . "\n";
    pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors, $final_message);
}
