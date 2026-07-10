<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/loan_helpers.php';
require_once 'includes/money_helpers.php';
require_once 'includes/check_transfer_window.php';

if (!isset($_SESSION['user']['id'])) die('Нет доступа.');
$user_id = intval($_SESSION['user']['id']);
$club_id = intval($_SESSION['user']['club_id']);


function loan_list_redirect_with_popup($player_id, $message) {
    $player_id = intval($player_id);
    $message = urlencode($message);
    header("Location: player.php?id=" . $player_id . "&msg=" . $message);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') loan_list_redirect_with_popup(0, 'Неверный метод запроса.');

$player_id = intval(isset($_POST['player_id']) ? $_POST['player_id'] : 0);
$start_price = pm5_parse_million_input(isset($_POST['start_price']) ? $_POST['start_price'] : 0);
if ($start_price < 0 || $start_price > 5000000) loan_list_redirect_with_popup($player_id, 'Компенсация за аренду должна быть от 0 до 5 млн.');

// Аренды: с 48-го часа ТО (после выкупов) до 23:59 последнего дня
$window = pm5_get_current_window();
if (!pm5_is_loan_exchange_open($window)) {
    if ($window && time() < pm5_loan_exchange_open_ts($window)) {
        loan_list_redirect_with_popup($player_id, 'Аренды откроются после закрытия выкупов (через 48 часов от начала ТО).');
    } else {
        loan_list_redirect_with_popup($player_id, 'Период аренд завершён (доступно до 23:59 последнего дня ТО).');
    }
}
$window_id = intval($window['id']);
// Лот аренды должен жить до 23:59 последнего дня ТО, а не до end_time (20:00)
$window_end = date('Y-m-d H:i:s', $window['last_day_2359_ts']);
$window_start = mysql_real_escape_string($window['start_time'], $db);

$res_player = mysql_query("SELECT id, name, age, salary, club_id FROM players WHERE id = $player_id LIMIT 1", $db);
if (!$res_player || mysql_num_rows($res_player) == 0) loan_list_redirect_with_popup($player_id, 'Игрок не найден.');
$player = mysql_fetch_assoc($res_player);
if (intval($player['club_id']) !== $club_id) loan_list_redirect_with_popup($player_id, 'Вы можете отдать в аренду только своего игрока.');

// Нельзя повторно сдавать в аренду игрока, которого клуб сам арендует
$active_loan_res = mysql_query("
SELECT lender_club_id
FROM transfer_loans
WHERE player_id = $player_id AND status = 'active'
ORDER BY id DESC
LIMIT 1
", $db);
if ($active_loan_res && mysql_num_rows($active_loan_res) > 0) {
  $active_loan = mysql_fetch_assoc($active_loan_res);
  if (intval($active_loan['lender_club_id']) !== $club_id) {
    loan_list_redirect_with_popup($player_id, 'Нельзя выставить в аренду арендованного игрока.');
  }
}

$age = intval($player['age']);
$salary = intval($player['salary']);
if ($age >= 22 && $salary > 5000000) loan_list_redirect_with_popup($player_id, 'Нельзя отдавать в аренду игрока 22+ с зарплатой > 5 млн.');
if ($age <= 21 && $salary > 3000000) loan_list_redirect_with_popup($player_id, 'Нельзя отдавать в аренду игрока 21- с зарплатой > 3 млн.');

$check_auction = mysql_query("SELECT id, is_buyout, current_bidder_id FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
if ($check_auction && mysql_num_rows($check_auction) > 0) {
    $active_lot = mysql_fetch_assoc($check_auction);
    if (intval($active_lot['is_buyout']) === 1) {
        loan_list_redirect_with_popup($player_id, 'Нельзя выставить в аренду: игрок уже выкупается.');
    }
    if (!empty($active_lot['current_bidder_id'])) {
        loan_list_redirect_with_popup($player_id, 'Нельзя выставить в аренду: на аукционе уже есть ставки.');
    }
    // Аукцион без ставок — разрешаем сосуществование лотов; первая ставка автоматически снимет парный лот.
}

$check_exchange = mysql_query("SELECT id FROM transfer_exchanges WHERE status='pending' AND (
players_from LIKE '%,$player_id,%' OR players_from LIKE '$player_id,%' OR players_from LIKE '%,$player_id' OR players_from='$player_id' OR
players_to LIKE '%,$player_id,%' OR players_to LIKE '$player_id,%' OR players_to LIKE '%,$player_id' OR players_to='$player_id'
) LIMIT 1", $db);
if ($check_exchange && mysql_num_rows($check_exchange) > 0) loan_list_redirect_with_popup($player_id, 'Игрок участвует в обмене.');

$check_loan = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id = $player_id AND status = 'active' LIMIT 1", $db);
if ($check_loan && mysql_num_rows($check_loan) > 0) loan_list_redirect_with_popup($player_id, 'Игрок уже выставлен в аренду.');

// Считаем только реально занятые слоты: active (ещё ждёт ставки или выбора) и completed (аренда оформлена).
// cancelled (снят арендодателем до ставок) и expired (никто не взял) — слот не занимают.
$res_give_limit = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loan_listings WHERE lender_club_id = $club_id AND status IN ('active','completed') AND created_at BETWEEN '$window_start' AND '$window_end'", $db);
$give_cnt = 0;
if ($res_give_limit && mysql_num_rows($res_give_limit) > 0) {
  $row = mysql_fetch_assoc($res_give_limit);
  $give_cnt = intval($row['cnt']);
}
if ($give_cnt >= 2) loan_list_redirect_with_popup($player_id, 'За одно ТО можно отдать максимум 2 игроков в аренду.');

$created_at = date('Y-m-d H:i:s');
$sql = "INSERT INTO transfer_loan_listings
(player_id, lender_user_id, lender_club_id, start_price, current_bid, transfer_window_id, status, created_at, expires_at)
VALUES ($player_id, $user_id, $club_id, $start_price, 0, $window_id, 'active', '$created_at', '$window_end')";

if (!mysql_query($sql, $db)) {
    loan_list_redirect_with_popup($player_id, 'Ошибка БД: ' . mysql_error($db));
}

loan_list_redirect_with_popup($player_id, 'Игрок выставлен в аренду.');
