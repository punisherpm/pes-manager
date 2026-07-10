<?php
// Инициация аукциона на уволенного игрока (раздел «Уволенные» на ТО).
// По механике — как драфт: клуб запускает лот на свободного агента-уволенного,
// сразу резервируя стартовую ставку. Стартовая цена = released_salary * 5,
// но не менее 5 млн. Покупка вне лимита 7 (см. transfer_bid.php).
// Правило: игрока нельзя выкупить в том же ТО, в котором он был уволен.

session_start();
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$user_id = intval($_SESSION['user']['id']);
$club_id = intval($_SESSION['user']['club_id']);
$player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
$bid_step_million = isset($_POST['bid_step_million']) ? intval($_POST['bid_step_million']) : 1;
if ($bid_step_million < 1) $bid_step_million = 1;
if ($bid_step_million > 5) $bid_step_million = 5;

function rc_back($msg) {
    header('Location: transfer_market.php?msg=' . urlencode($msg));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $player_id <= 0 || $club_id <= 0) {
    rc_back('Некорректный запрос.');
}

// Активное ТО обязательно
$win = mysql_query("SELECT id, end_time FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1", $db);
if (!$win || mysql_num_rows($win) === 0) {
    rc_back('Сейчас нет активного трансферного окна.');
}
$winrow = mysql_fetch_assoc($win);
$window_id = intval($winrow['id']);
$window_end_ts = strtotime($winrow['end_time']);

// Игрок — уволенный свободный агент
$res = mysql_query("SELECT id, name, salary, club_id, released_at, released_window_id, released_salary FROM players WHERE id = $player_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res) === 0) {
    rc_back('Игрок не найден.');
}
$p = mysql_fetch_assoc($res);

if (!empty($p['club_id'])) {
    rc_back('Игрок уже состоит в клубе.');
}
if (empty($p['released_at'])) {
    rc_back('Игрок не является уволенным.');
}
// Правило: нельзя выкупить в том же ТО, где уволен
if (intval($p['released_window_id']) === $window_id) {
    rc_back('Этого игрока нельзя выкупить в том же ТО, в котором его уволили — он будет доступен со следующего ТО.');
}
// Уже идёт аукцион?
$exist = mysql_query("SELECT id FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
if ($exist && mysql_num_rows($exist) > 0) {
    $erow = mysql_fetch_assoc($exist);
    header('Location: lot.php?id=' . intval($erow['id']));
    exit;
}

// Стартовая цена = зарплата при увольнении * 5, минимум 5 млн
$base_salary = intval($p['released_salary']) > 0 ? intval($p['released_salary']) : intval($p['salary']);
$start_price = pm5_round_to_half_million($base_salary * 5);
if ($start_price < 5000000) {
    $start_price = 5000000;
}
$bid_step = $bid_step_million * 1000000;
$seller_id = 999; // системный пользователь Free Agent

$now = date('Y-m-d H:i:s');
$expires_ts = time() + 86400; // 24 часа, как обычный аукцион
if ($window_end_ts > 0) {
    $expires_ts = min($expires_ts, $window_end_ts);
}
if ($expires_ts <= time()) {
    $expires_ts = time() + 600; // минимум 10 минут, если окно почти закрыто
}
$expires_at = date('Y-m-d H:i:s', $expires_ts);
$start_sql = number_format($start_price, 2, '.', '');

// Резервируем стартовую ставку у инициатора
$old_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $club_id LIMIT 1", $db);
$old_bud = ($old_bud_res && mysql_num_rows($old_bud_res) > 0) ? intval(mysql_result($old_bud_res, 0)) : 0;
$deduct = mysql_query("UPDATE clubs SET budget = budget - $start_sql WHERE id = $club_id AND budget >= $start_sql", $db);
if (!$deduct || mysql_affected_rows($db) === 0) {
    rc_back('Недостаточно бюджета для стартовой ставки (' . pm5_format_millions($start_price) . ' млн).');
}

// Создаём лот
$ins = mysql_query("
    INSERT INTO transfer_listings
    (player_id, seller_id, start_price, created_at, active, is_buyout, bid_step, expires_at,
     current_bid, current_bidder_id, transfer_type, original_start_price, original_bid_step, transfer_window_id)
    VALUES
    ($player_id, $seller_id, '$start_sql', '$now', 1, 0, $bid_step, '$expires_at',
     '$start_sql', $user_id, 'released', '$start_sql', $bid_step, $window_id)
", $db);
if (!$ins) {
    mysql_query("UPDATE clubs SET budget = budget + $start_sql WHERE id = $club_id", $db);
    rc_back('Ошибка создания лота: ' . mysql_error($db));
}
$listing_id = intval(mysql_insert_id());

pm5_log_budget($db, $club_id, $old_bud, $old_bud - intval($start_price), $user_id, 'Стартовая ставка на уволенного', 'released', $listing_id);

// Первая ставка по стартовой цене
$bidins = mysql_query("INSERT INTO transfer_bids (listing_id, bidder_id, bid_amount, bid_time, is_protection)
    VALUES ($listing_id, $user_id, '$start_sql', '$now', 0)", $db);
if (!$bidins) {
    mysql_query("UPDATE clubs SET budget = budget + $start_sql WHERE id = $club_id", $db);
    mysql_query("DELETE FROM transfer_listings WHERE id = $listing_id LIMIT 1", $db);
    rc_back('Ошибка ставки: ' . mysql_error($db));
}

// Помечаем игрока выставленным
mysql_query("UPDATE players SET is_on_transfer = 1, on_transfer = 'released' WHERE id = $player_id LIMIT 1", $db);

header('Location: lot.php?id=' . $listing_id);
exit;
