<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';

if (!isset($_SESSION['user'])) {
    die("Доступ запрещён.");
}

function edit_listing_redirect($listing_id, $message) {
    $listing_id = intval($listing_id);
    $message = urlencode($message);
    header("Location: lot.php?id=" . $listing_id . "&msg=" . $message);
    exit;
}

$user_id    = intval($_SESSION['user']['id']);
$listing_id = intval($_POST['listing_id']);

$new_price = pm5_parse_million_input(isset($_POST['start_price']) ? $_POST['start_price'] : 0);
$new_step  = pm5_parse_million_input(isset($_POST['bid_step']) ? $_POST['bid_step'] : 0);

if ($new_step < 1000000 || $new_step > 5000000 || $new_step % 1000000 !== 0) {
    edit_listing_redirect($listing_id, "Шаг ставки должен быть от 1 до 5 млн и кратен 1 млн.");
}

// Лот должен существовать, быть активным и принадлежать продавцу
$res = mysql_query("
    SELECT tl.*, p.salary
    FROM transfer_listings tl
    JOIN players p ON p.id = tl.player_id
    WHERE tl.id = $listing_id
      AND tl.seller_id = $user_id
      AND tl.active = 1
    LIMIT 1
", $db);
if (!$res || mysql_num_rows($res) == 0) {
    edit_listing_redirect($listing_id, "Лот не найден, неактивен или вы не являетесь его владельцем.");
}

$row = mysql_fetch_assoc($res);

// Нельзя менять цену, если уже есть ставки
$bid_count_res = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_bids WHERE listing_id = $listing_id", $db);
$bid_data = mysql_fetch_assoc($bid_count_res);
if (intval($bid_data['cnt']) > 0) {
    edit_listing_redirect($listing_id, "Невозможно изменить цену — уже есть ставки.");
}

// Правило 6 часов: от выставления ИЛИ от последней смены цены — что позже
$base_ts = strtotime($row['created_at']);
if (!empty($row['last_price_update'])) {
    $last_ts = strtotime($row['last_price_update']);
    if ($last_ts > $base_ts) $base_ts = $last_ts;
}
$can_edit_at = $base_ts + 6 * 3600;
if (time() < $can_edit_at) {
    $minutes_left = (int)ceil(($can_edit_at - time()) / 60);
    edit_listing_redirect($listing_id, "Сменить цену можно через 6 часов после выставления или прошлой смены. Осталось " . $minutes_left . " мин.");
}

// Стартовая цена в тех же пределах, что и при выставлении
$max_price = intval($row['salary']) * 15;
if ($new_price < 1000000 || $new_price > $max_price) {
    edit_listing_redirect($listing_id, "Стартовая цена должна быть от 1 млн и не превышать лимит (" . pm5_format_millions($max_price) . " млн).");
}

mysql_query("
    UPDATE transfer_listings
    SET start_price = $new_price,
        bid_step = $new_step,
        last_price_update = NOW(),
        last_price_change_at = NOW()
    WHERE id = $listing_id
    LIMIT 1
", $db);

edit_listing_redirect($listing_id, "Стартовая цена обновлена.");
