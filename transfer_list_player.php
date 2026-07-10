<?php
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/check_transfer_window.php';
pm5_require_auction_listing_window();
require_once 'includes/money_helpers.php';

if (!is_logged_in()) {
    die("Доступ запрещён");
}

$user_id = intval($_SESSION['user']['id']);
$club_id = intval($_SESSION['user']['club_id']);


function transfer_list_fail_with_popup($player_id, $message) {
    $player_id = intval($player_id);
    $message = urlencode($message);
    header("Location: player.php?id=" . $player_id . "&msg=" . $message);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    transfer_list_fail_with_popup(0, "Неверный метод запроса.");
}

$player_id = intval($_POST['player_id']);

// --- Стартовая цена (млн → абсолют)
$start_price = pm5_parse_million_input(isset($_POST['start_price']) ? $_POST['start_price'] : 0);

// --- Шаг ставки (млн → абсолют)
$bid_step_million_raw = isset($_POST['bid_step_million']) ? $_POST['bid_step_million'] : 0;
$bid_step = pm5_parse_million_input($bid_step_million_raw);
if ($bid_step < 1000000 || $bid_step > 5000000 || $bid_step % 1000000 !== 0) {
    transfer_list_fail_with_popup($player_id, "Шаг ставки должен быть от 1 до 5 млн и кратен 1 млн.");
}

// --- Проверка игрока и принадлежности клубу
$res = mysql_query("
    SELECT *
    FROM players
    WHERE id = $player_id
      AND club_id = $club_id
      AND is_on_transfer = 0
    LIMIT 1
", $db);

if (!$res || mysql_num_rows($res) === 0) {
    transfer_list_fail_with_popup($player_id, "Игрок не найден, не принадлежит вашему клубу или уже участвует в трансфере.");
}

$player = mysql_fetch_assoc($res);
$max_price = $player['salary'] * 15;

// Нельзя выставлять на аукцион игрока, которого клуб только арендует
$active_loan_res = mysql_query("
    SELECT lender_club_id
    FROM transfer_loans
    WHERE player_id = $player_id
      AND status = 'active'
    ORDER BY id DESC
    LIMIT 1
", $db);
if ($active_loan_res && mysql_num_rows($active_loan_res) > 0) {
    $active_loan = mysql_fetch_assoc($active_loan_res);
    if (intval($active_loan['lender_club_id']) !== $club_id) {
        transfer_list_fail_with_popup($player_id, "Нельзя выставить на аукцион арендованного игрока.");
    }
}

// --- Проверка стартовой цены
if ($start_price > $max_price || $start_price < 1000000) {
    transfer_list_fail_with_popup($player_id, "Стартовая цена превышает лимит или некорректна.");
}

// --- Проверка активного трансферного окна
$window_res = mysql_query("
    SELECT id, start_time, end_time
    FROM transfer_windows
    WHERE NOW() BETWEEN start_time AND end_time
    LIMIT 1
", $db);

if (!$window_res || mysql_num_rows($window_res) === 0) {
    transfer_list_fail_with_popup($player_id, "Нет активного трансферного окна.");
}

$transfer_window = mysql_fetch_assoc($window_res);
$transfer_window_id = intval($transfer_window['id']);
$window_start = mysql_real_escape_string($transfer_window['start_time'], $db);
$window_end = mysql_real_escape_string($transfer_window['end_time'], $db);

// Нельзя в одно и то же ТО купить игрока и сразу продать
$bought_listing_res = mysql_query("
    SELECT tl.id
    FROM transfer_listings tl
    JOIN users ub ON ub.id = tl.current_bidder_id
    WHERE tl.player_id = $player_id
      AND tl.active = 0
      AND tl.current_bidder_id IS NOT NULL
      AND ub.club_id = $club_id
      AND tl.transfer_window_id = $transfer_window_id
    LIMIT 1
", $db);
if ($bought_listing_res && mysql_num_rows($bought_listing_res) > 0) {
    transfer_list_fail_with_popup($player_id, "Нельзя продать игрока в то же трансферное окно, в которое он был куплен.");
}

$bought_exchange_res = mysql_query("
    SELECT te.id
    FROM transfer_exchanges te
    WHERE te.status = 'approved'
      AND COALESCE(te.confirmed_at, te.created_at) BETWEEN '$window_start' AND '$window_end'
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
if ($bought_exchange_res && mysql_num_rows($bought_exchange_res) > 0) {
    transfer_list_fail_with_popup($player_id, "Нельзя продать игрока в то же трансферное окно, в которое он был получен по обмену.");
}

// --- Проверка на дублирующий лот
$check = mysql_query("
    SELECT id, is_buyout
    FROM transfer_listings
    WHERE player_id = $player_id
      AND active = 1
    LIMIT 1
", $db);

if ($check && mysql_num_rows($check) > 0) {
    $active_lot = mysql_fetch_assoc($check);
    if (intval($active_lot['is_buyout']) === 1) {
        transfer_list_fail_with_popup($player_id, "Нельзя выставить на аукцион: игрок уже выкупается.");
    }
    transfer_list_fail_with_popup($player_id, "Этот игрок уже выставлен на трансфер.");
}

// --- Если игрок уже выставлен в аренду со ставками — нельзя выставить на аукцион
$check_loan = mysql_query("
    SELECT id, current_bidder_user_id
    FROM transfer_loan_listings
    WHERE player_id = $player_id
      AND status = 'active'
    LIMIT 1
", $db);
if ($check_loan && mysql_num_rows($check_loan) > 0) {
    $active_loan_lot = mysql_fetch_assoc($check_loan);
    if (!empty($active_loan_lot['current_bidder_user_id'])) {
        transfer_list_fail_with_popup($player_id, "Нельзя выставить на аукцион: на лоте аренды уже есть ставки.");
    }
    // Аренда без ставок — разрешаем сосуществование; первая ставка снимет парный лот.
}

$now = date('Y-m-d H:i:s');
$expires_at = $window_end; // до конца текущего ТО

// --- Создание лота
$query = "
    INSERT INTO transfer_listings (
        player_id,
        seller_id,
        start_price,
        created_at,
        active,
        is_buyout,
        bid_step,
        expires_at,
        current_bid,
        current_bidder_id,
        transfer_window_id
    ) VALUES (
        $player_id,
        $user_id,
        $start_price,
        '$now',
        1,
        0,
        $bid_step,
        '$expires_at',
        0,
        NULL,
        $transfer_window_id
    )
";

$result = mysql_query($query, $db);

if ($result) {
    mysql_query("
        UPDATE players
        SET
            is_on_transfer = 1,
            on_transfer = 'auction'
        WHERE id = $player_id
        LIMIT 1
    ", $db);

    transfer_list_fail_with_popup($player_id, 'Игрок успешно выставлен на аукцион.');
} else {
    transfer_list_fail_with_popup($player_id, 'Ошибка при добавлении в трансферный список: ' . mysql_error($db));
}
