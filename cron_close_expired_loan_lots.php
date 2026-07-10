<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/db_old.php';
require_once 'includes/loan_helpers.php';
require_once 'includes/cron_observability.php';

$run_id = pm5_cron_observe_start($db, 'cron_close_expired_loan_lots', 'close expired loan listings');
$processed = 0;
$success = 0;
$errors = 0;

$res = mysql_query("SELECT id FROM transfer_loan_listings WHERE status='active' AND expires_at <= NOW()", $db);
if (!$res || mysql_num_rows($res) == 0) {
    $msg = 'Нет истёкших лотов аренды.';
    echo $msg . "\n";
    pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $msg);
    exit;
}

while ($lot = mysql_fetch_assoc($res)) {
    $processed++;
    $listing_id = intval($lot['id']);

    $res_bid = mysql_query("SELECT id FROM transfer_loan_bids WHERE listing_id=$listing_id ORDER BY bid_amount DESC, bid_time ASC LIMIT 1", $db);
    if (!$res_bid || mysql_num_rows($res_bid) == 0) {
        mysql_query("UPDATE transfer_loan_listings SET status='expired' WHERE id=$listing_id", $db);
        echo "Лот #$listing_id закрыт без ставок.\n";
        $success++;
        continue;
    }

    $bid = mysql_fetch_assoc($res_bid);
    $err = null;
    if (pm5_finalize_loan_listing($listing_id, intval($bid['id']), $db, $err)) {
        echo "Лот #$listing_id завершён автоматически.\n";
        $success++;
    } else {
        echo "Лот #$listing_id ошибка: " . $err . "\n";
        $errors++;
    }
}

$status = ($errors > 0) ? (($success > 0) ? 'warning' : 'failed') : 'ok';
$msg = "Обработано {$processed}, успешно {$success}, ошибок {$errors}.";
pm5_cron_observe_finish($db, $run_id, $status, $processed, $success, $errors, $msg);
