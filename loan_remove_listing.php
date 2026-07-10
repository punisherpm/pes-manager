<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';

function loan_remove_fail_with_popup($listing_id, $message) {
    $listing_id = intval($listing_id);
    $message = urlencode($message);
    header("Location: loan_lot.php?id=" . $listing_id . "&msg=" . $message);
    exit;
}

if (!isset($_SESSION['user']['club_id'])) loan_remove_fail_with_popup(0, 'Нет доступа.');
$club_id = intval($_SESSION['user']['club_id']);
$user_id = intval($_SESSION['user']['id']);

$listing_id = 0;
if (!empty($_REQUEST['listing_id'])) {
    $listing_id = intval($_REQUEST['listing_id']);
} elseif (!empty($_REQUEST['id'])) {
    $listing_id = intval($_REQUEST['id']);
}
if ($listing_id <= 0) loan_remove_fail_with_popup(0, 'Неверный ID лота.');

$res = mysql_query("SELECT id, lender_club_id, player_id, status FROM transfer_loan_listings WHERE id = $listing_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res) == 0) loan_remove_fail_with_popup($listing_id, 'Лот не найден.');
$lot = mysql_fetch_assoc($res);

if (intval($lot['lender_club_id']) !== $club_id) loan_remove_fail_with_popup($listing_id, 'Вы не владелец лота.');
if ($lot['status'] !== 'active') loan_remove_fail_with_popup($listing_id, 'Лот уже закрыт.');

$bids_res = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loan_bids WHERE listing_id = $listing_id", $db);
$bids_cnt = 0;
if ($bids_res && mysql_num_rows($bids_res) > 0) {
    $row = mysql_fetch_assoc($bids_res);
    $bids_cnt = intval($row['cnt']);
}
if ($bids_cnt > 0) loan_remove_fail_with_popup($listing_id, 'Нельзя снять лот аренды — уже есть ставки.');

mysql_query("UPDATE transfer_loan_listings SET status = 'cancelled' WHERE id = $listing_id", $db);

loan_remove_fail_with_popup($listing_id, '✅ Лот аренды снят с рынка.');
