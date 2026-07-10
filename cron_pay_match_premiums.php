<?php
/**
 * cron_pay_match_premiums.php
 * Страховочный досбор премий ИО и за видеообзоры по активному сезону.
 *
 * Премии начисляются сразу при оформлении (match_submit / admin/match_edit), но
 * на случай сбоя хука (тихая ошибка, нестандартный путь правки результата) этот
 * cron периодически добирает пропущенные начисления. Полностью идемпотентен —
 * pm5_match_premiums_pay_match не дублирует уже учтённые match+side.
 *
 * Рекомендуемый интервал: каждые 30–60 минут.
 */
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db.php';         // $pdo
require_once 'includes/db_old.php';     // $db (для observability)
require_once 'includes/cron_observability.php';
require_once 'includes/io_premium_helpers.php';

$run_id = pm5_cron_observe_start($db, 'cron_pay_match_premiums', 'досбор премий ИО/видео по активному сезону');

try {
    $season_id = (int)$pdo->query("SELECT id FROM seasons WHERE status = 'active' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($season_id <= 0) {
        $msg = 'Нет активного сезона — нечего обрабатывать.';
        echo "✅ {$msg}\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', 0, 0, 0, $msg);
        exit;
    }

    $processed = pm5_match_premiums_pay_season($pdo, $season_id, null);
    $msg = "Сезон #{$season_id}: проверено матчей — {$processed} (новые начисления добраны, дубли пропущены).";
    echo "✅ {$msg}\n";
    pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $processed, 0, $msg);
} catch (Exception $e) {
    $msg = 'Ошибка досбора премий: ' . $e->getMessage();
    echo "❌ {$msg}\n";
    pm5_cron_observe_finish($db, $run_id, 'error', 0, 0, 1, $msg);
}
