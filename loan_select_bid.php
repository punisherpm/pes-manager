<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/loan_helpers.php';
require_once 'includes/check_transfer_window.php';

function loan_select_fail_with_popup($listing_id, $message) {
    $listing_id = intval($listing_id);
    $message = urlencode($message);
    header("Location: loan_lot.php?id=" . $listing_id . "&msg=" . $message);
    exit;
}

$listing_id = intval(isset($_GET['listing_id']) ? $_GET['listing_id'] : 0);
$bid_id = intval(isset($_GET['bid_id']) ? $_GET['bid_id'] : 0);

if (!isset($_SESSION['user']['club_id'])) loan_select_fail_with_popup($listing_id, 'Нет доступа.');
$_lse_w = pm5_get_current_window();
if (!pm5_is_loan_exchange_open($_lse_w)) {
    if ($_lse_w && time() < pm5_loan_exchange_open_ts($_lse_w)) {
        loan_select_fail_with_popup($listing_id, 'Аренды откроются после закрытия выкупов (через 48 часов от начала ТО).');
    } else {
        loan_select_fail_with_popup($listing_id, 'Период аренд завершён (доступно до 23:59 последнего дня ТО).');
    }
}
$club_id = intval($_SESSION['user']['club_id']);
$selector_user_id = isset($_SESSION['user']['id']) ? intval($_SESSION['user']['id']) : 0;

$res = mysql_query("SELECT lender_club_id, status FROM transfer_loan_listings WHERE id=$listing_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res)==0) loan_select_fail_with_popup($listing_id, 'Лот не найден.');
$lot = mysql_fetch_assoc($res);
if (intval($lot['lender_club_id']) !== $club_id) loan_select_fail_with_popup($listing_id, 'Вы не можете выбрать клуб для этого лота.');
if ($lot['status'] !== 'active') loan_select_fail_with_popup($listing_id, 'Лот уже закрыт.');

$err = null;
if (!pm5_finalize_loan_listing($listing_id, $bid_id, $db, $err, $selector_user_id)) {
    loan_select_fail_with_popup($listing_id, $err ? $err : 'Не удалось завершить аренду.');
}

loan_select_fail_with_popup($listing_id, '✅ Клуб для аренды выбран, аренда оформлена.');
