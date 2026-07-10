<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/check_transfer_window.php';

if (!isset($_SESSION['user']['id'])) die('Нет доступа.');
$user_id = intval($_SESSION['user']['id']);
$club_id = intval($_SESSION['user']['club_id']);

function loan_bid_fail_with_popup($listing_id, $message) {
    $listing_id = intval($listing_id);
    $message = urlencode($message);
    header("Location: loan_lot.php?id=" . $listing_id . "&msg=" . $message);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') die('Неверный метод запроса.');
$listing_id = intval(isset($_POST['listing_id']) ? $_POST['listing_id'] : 0);

$res = mysql_query("SELECT * FROM transfer_loan_listings WHERE id = $listing_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res)==0) loan_bid_fail_with_popup($listing_id, 'Лот аренды не найден.');
$lot = mysql_fetch_assoc($res);
if ($lot['status'] !== 'active') loan_bid_fail_with_popup($listing_id, 'Лот аренды закрыт.');
if (intval($lot['lender_club_id']) === $club_id) loan_bid_fail_with_popup($listing_id, 'Нельзя делать ставку на аренду своего игрока.');
if (strtotime($lot['expires_at']) < time()) loan_bid_fail_with_popup($listing_id, 'Срок подачи ставок истёк.');

$start_price = intval($lot['start_price']);
$bid_amount = pm5_parse_million_input(isset($_POST['bid_amount']) ? $_POST['bid_amount'] : 0);

if ($bid_amount !== 0 && ($bid_amount < 1000000 || $bid_amount > 5000000)) {
    loan_bid_fail_with_popup($listing_id, 'Ставка на аренду должна быть 0 или от 1 до 5 млн.');
}
if ($bid_amount < $start_price) {
    loan_bid_fail_with_popup($listing_id, 'Ставка ниже минимальной компенсации, установленной арендодателем.');
}

$current_bid = intval($lot['current_bid']);

if (intval($lot['current_bidder_club_id']) === $club_id) {
    loan_bid_fail_with_popup($listing_id, 'Ваша ставка ещё никем не перебита.');
}

// Аренды: с 48-го часа ТО (после выкупов) до 23:59 последнего дня
$w = pm5_get_current_window();
if (!pm5_is_loan_exchange_open($w)) {
    if ($w && time() < pm5_loan_exchange_open_ts($w)) {
        loan_bid_fail_with_popup($listing_id, 'Аренды откроются после закрытия выкупов (через 48 часов от начала ТО).');
    } else {
        loan_bid_fail_with_popup($listing_id, 'Период аренд завершён (доступно до 23:59 последнего дня ТО).');
    }
}
$window_id = intval($w['id']);
$res_take = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE borrower_club_id = $club_id AND start_window_id = $window_id", $db);
$take_cnt = 0;
if ($res_take && mysql_num_rows($res_take)>0) {
    $take_row = mysql_fetch_assoc($res_take);
    $take_cnt = intval($take_row['cnt']);
}
if ($take_cnt >= 2) loan_bid_fail_with_popup($listing_id, 'За это ТО клуб уже взял 2 игроков в аренду.');

if ($bid_amount > 0) {
    // Резервирование средств — только для платных ставок.
    $club_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $club_id LIMIT 1", $db);
    if (!$club_budget_res || mysql_num_rows($club_budget_res) == 0) {
        loan_bid_fail_with_popup($listing_id, 'Не удалось определить бюджет вашего клуба.');
    }
    $club_budget = mysql_fetch_assoc($club_budget_res);
    if (intval($club_budget['budget']) < $bid_amount) {
        loan_bid_fail_with_popup($listing_id, 'Недостаточно бюджета для такой ставки по аренде.');
    }
    $loan_old_bud = intval($club_budget['budget']);
    $deduct_res = mysql_query("UPDATE clubs SET budget = budget - $bid_amount WHERE id = $club_id AND budget >= $bid_amount", $db);
    if (!$deduct_res || mysql_affected_rows($db) === 0) {
        loan_bid_fail_with_popup($listing_id, 'Недостаточно бюджета для такой ставки по аренде.');
    }
    pm5_log_budget($db, $club_id, $loan_old_bud, $loan_old_bud - $bid_amount, $user_id, 'Ставка на аренду', 'loan_bid', $listing_id);
}

$now = date('Y-m-d H:i:s');
mysql_query("INSERT INTO transfer_loan_bids (listing_id, bidder_user_id, bidder_club_id, bid_amount, bid_time)
            VALUES ($listing_id, $user_id, $club_id, $bid_amount, '$now')", $db);

mysql_query("UPDATE transfer_loan_listings SET current_bid=$bid_amount, current_bidder_user_id=$user_id, current_bidder_club_id=$club_id WHERE id=$listing_id", $db);

// Авто-снятие парного лота: при ставке на аренду отменяем активные аукционные
// лоты этого же игрока, возвращая резерв текущему лидеру (если он был).
// Выкупы (is_buyout=1) не трогаем — у них сложная финансовая логика.
$paired_player_id = intval($lot['player_id']);
$auc_lots_res = mysql_query("SELECT * FROM transfer_listings WHERE player_id = $paired_player_id AND active = 1", $db);
if ($auc_lots_res) {
    while ($al = mysql_fetch_assoc($auc_lots_res)) {
        $al_id = intval($al['id']);
        if (intval($al['is_buyout']) === 1) {
            continue;
        }
        $al_cur_bid = intval($al['current_bid']);
        $al_cur_bidder = intval($al['current_bidder_id']);
        if ($al_cur_bidder > 0 && $al_cur_bid > 0) {
            $cb_club_res = mysql_query("SELECT club_id FROM users WHERE id = $al_cur_bidder LIMIT 1", $db);
            if ($cb_club_res && mysql_num_rows($cb_club_res) > 0) {
                $cb_club = intval(mysql_result($cb_club_res, 0));
                $cb_old_res = mysql_query("SELECT budget FROM clubs WHERE id = $cb_club LIMIT 1", $db);
                $cb_old = ($cb_old_res && mysql_num_rows($cb_old_res) > 0) ? intval(mysql_result($cb_old_res, 0)) : 0;
                mysql_query("UPDATE clubs SET budget = budget + $al_cur_bid WHERE id = $cb_club", $db);
                pm5_log_budget($db, $cb_club, $cb_old, $cb_old + $al_cur_bid, $user_id, 'Возврат ставки (снятие парного лота)', 'auction_refund', $al_id);
            }
        }
        mysql_query("UPDATE transfer_listings SET active = 0, current_bid = 0, current_bidder_id = NULL WHERE id = $al_id", $db);
    }
}

loan_bid_fail_with_popup($listing_id, 'Ставка по аренде принята.');
