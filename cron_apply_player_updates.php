<?php
/*
 * cron_apply_player_updates.php
 *
 * Применяет выбранные тренерами обновления игроков (player_update_selections),
 * у которых уже прошёл дедлайн окна обновлений (23:59 последнего дня ТО + 3 суток).
 * Снимок характеристик (payload), снятый с Sofifa в момент выбора, переносится
 * в players (только whitelist игровых полей). Применённые помечаются applied=1.
 *
 * Идемпотентно: повторный запуск не трогает уже применённые записи.
 * Рекомендуемая частота: раз в час (cron).
 */

header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db_old.php';
require_once 'includes/player_update_helpers.php';
require_once 'includes/cron_observability.php';

$run_id    = pm5_cron_observe_start($db, 'cron_apply_player_updates', 'apply trainer player updates after deadline');
$processed = 0;
$success   = 0;
$errors    = 0;
$final_message = '';

try {
    $res = mysql_query("
        SELECT pus.id, pus.player_id, pus.payload, tw.end_time
        FROM player_update_selections pus
        JOIN transfer_windows tw ON tw.id = pus.transfer_window_id
        WHERE pus.applied = 0
        ORDER BY pus.id ASC
    ", $db);

    if (!$res || mysql_num_rows($res) === 0) {
        $final_message = 'Нет неприменённых выборов.';
        echo $final_message . "\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
        exit;
    }

    $now = time();
    $rows = array();
    while ($r = mysql_fetch_assoc($res)) { $rows[] = $r; }

    foreach ($rows as $r) {
        $end_ts = strtotime($r['end_time']);
        $last_day_2359 = $end_ts ? strtotime(date('Y-m-d', $end_ts) . ' 23:59:59') : 0;
        $deadline = $last_day_2359 ? ($last_day_2359 + 3 * 86400) : 0;
        // Дедлайн ещё не прошёл — оставляем выбор как есть (тренер может передумать).
        if ($deadline === 0 || $now <= $deadline) continue;

        $processed++;
        $sel_id = intval($r['id']);
        $pid    = intval($r['player_id']);
        $fields = json_decode($r['payload'], true);

        if (!is_array($fields) || empty($fields)) {
            // Битый/пустой снимок — помечаем применённым, чтобы не зацикливаться.
            mysql_query("UPDATE player_update_selections SET applied = 1, applied_at = NOW() WHERE id = $sel_id", $db);
            $errors++;
            echo "⚠ Пустой снимок для выбора #$sel_id (игрок $pid) — пропущен.\n";
            continue;
        }

        $res_apply = pu_apply_fields($db, $pid, $fields);
        if ($res_apply['ok']) {
            mysql_query("UPDATE player_update_selections SET applied = 1, applied_at = NOW() WHERE id = $sel_id", $db);
            $success++;
            $cnt = count($res_apply['changed']);
            echo "✅ Игрок $pid обновлён (полей: $cnt).\n";
        } else {
            // Ошибка записи — НЕ помечаем applied, повторим в следующий запуск.
            $errors++;
            echo "❌ Игрок $pid: ошибка применения — " . $res_apply['error'] . "\n";
        }
    }

    if ($processed === 0) {
        $final_message = 'Есть выборы, но их дедлайн ещё не наступил.';
    } else {
        $final_message = "Применено: $success, ошибок: $errors (обработано $processed).";
    }
    echo $final_message . "\n";
    pm5_cron_observe_finish($db, $run_id, ($errors > 0 && $success === 0) ? 'failed' : 'ok', $processed, $success, $errors, $final_message);
} catch (Exception $e) {
    $errors++;
    $final_message = 'Исключение: ' . $e->getMessage();
    echo "❌ " . $final_message . "\n";
    pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors, $final_message);
}
