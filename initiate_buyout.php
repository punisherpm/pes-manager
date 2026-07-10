<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Europe/Moscow');

require_once 'includes/auth.php';

require_once 'includes/db_old.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/check_transfer_window.php';
pm5_require_active_transfer_window();
require_once 'includes/money_helpers.php';
require_once 'includes/finance_helpers.php';
require_once 'includes/notification_helpers.php';
require_once 'includes/exchange_helpers.php';

header('Content-Type: text/html; charset=utf-8');


function buyout_fail_with_popup($message, $player_id) {
    $message_js = json_encode($message);
    $redirect = 'player.php?id=' . intval($player_id);
    echo "<meta charset=\"UTF-8\">";
    echo "<script>alert(" . $message_js . "); window.location.href='" . $redirect . "';</script>";
    exit;
}

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['id'])) {
    die("Пользователь не найден.");
}

$user_id = intval($_SESSION['user']['id']);
$player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
$bid_step_million = isset($_POST['bid_step_million']) ? $_POST['bid_step_million'] : 0;
$now = date('Y-m-d H:i:s');

$bid_step = pm5_parse_million_input($bid_step_million);
if ($bid_step < 1000000 || $bid_step > 5000000 || $bid_step % 1000000 !== 0) {
    buyout_fail_with_popup("Шаг ставки должен быть от 1 до 5 млн и кратен 1 млн.", $player_id);
}

// Проверка активного ТО
$to_query = "SELECT * FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1";
$to_result = mysql_query($to_query, $db);
if (!$to_result || mysql_num_rows($to_result) == 0) {
    die("Трансферное окно не активно или не найдено.");
}
$transfer_window = mysql_fetch_assoc($to_result);
$transfer_window_id = intval($transfer_window['id']);
$window_start = strtotime($transfer_window['start_time']);
$buyout_deadline = $window_start + 48 * 3600;
if (time() > $buyout_deadline) {
    buyout_fail_with_popup("Срок выкупов (48 часов с начала ТО) истек.", $player_id);
}

// Получаем игрока
$player_result = mysql_query("SELECT * FROM players WHERE id = $player_id", $db);
if (!$player_result || mysql_num_rows($player_result) == 0) {
    die("Игрок не найден.");
}
$player = mysql_fetch_assoc($player_result);
$salary = floatval($player['salary']);
$club_id = intval($player['club_id']);

// Если игрок в активной аренде — владельцем для денег считается арендодатель
$active_loan_owner_club_id = 0;
$loan_owner_res = mysql_query("SELECT lender_club_id FROM transfer_loans WHERE player_id = $player_id AND status = 'active' ORDER BY id DESC LIMIT 1", $db);
if ($loan_owner_res && mysql_num_rows($loan_owner_res) > 0) {
    $loan_owner_row = mysql_fetch_assoc($loan_owner_res);
    $active_loan_owner_club_id = intval($loan_owner_row['lender_club_id']);
}
$effective_owner_club_id = ($active_loan_owner_club_id > 0) ? $active_loan_owner_club_id : $club_id;

// Нельзя выкупать игрока из клуба без тренера
$coach_check_res = mysql_query("SELECT id FROM users WHERE club_id = $effective_owner_club_id LIMIT 1", $db);
if (!$coach_check_res || mysql_num_rows($coach_check_res) == 0) {
    buyout_fail_with_popup("Нельзя выкупить игрока из клуба без тренера.", $player_id);
}

// Проверка клуба пользователя
$user_club_res = mysql_query("SELECT club_id FROM users WHERE id = $user_id LIMIT 1", $db);
if (!$user_club_res || mysql_num_rows($user_club_res) == 0) {
    die("Пользователь не найден.");
}
$user_club_id = intval(mysql_result($user_club_res, 0));
if ($user_club_id == $effective_owner_club_id) {
    buyout_fail_with_popup("Вы не можете выкупить собственного игрока.", $player_id);
}

// Нельзя выкупать игрока, если он уже выставлен на аукцион/выкуп
$active_listing_res = mysql_query("SELECT id, is_buyout FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
if ($active_listing_res && mysql_num_rows($active_listing_res) > 0) {
    $active_listing = mysql_fetch_assoc($active_listing_res);
    if (intval($active_listing['is_buyout']) === 1) {
        buyout_fail_with_popup("Игрок уже находится в процессе выкупа.", $player_id);
    }
    buyout_fail_with_popup("Игрок уже выставлен на аукцион. Нельзя начать выкуп.", $player_id);
}

// Нельзя выкупить игрока в то же ТО, в которое его текущий клуб-владелец его
// купил (аукцион/выкуп/драфт) или получил по обмену. Зеркало проверок в
// transfer_list_player.php и exchange_create.php, но применённое к игроку-цели
// и его владельцу ($effective_owner_club_id).
$buyout_ws = mysql_real_escape_string($transfer_window['start_time'], $db);
$buyout_we = mysql_real_escape_string($transfer_window['end_time'], $db);

$acq_listing_res = mysql_query("
    SELECT tl.id
    FROM transfer_listings tl
    JOIN users ub ON ub.id = tl.current_bidder_id
    WHERE tl.player_id = $player_id
      AND tl.active = 0
      AND tl.current_bidder_id IS NOT NULL
      AND ub.club_id = $effective_owner_club_id
      AND tl.transfer_window_id = $transfer_window_id
    LIMIT 1
", $db);
if ($acq_listing_res && mysql_num_rows($acq_listing_res) > 0) {
    buyout_fail_with_popup("Нельзя выкупить игрока в то же ТО, в которое его купил текущий клуб.", $player_id);
}

$acq_exchange_res = mysql_query("
    SELECT te.id
    FROM transfer_exchanges te
    WHERE te.status = 'approved'
      AND COALESCE(te.confirmed_at, te.created_at) BETWEEN '$buyout_ws' AND '$buyout_we'
      AND (
        (te.club_from_id = $effective_owner_club_id AND (
            te.players_to LIKE '%,$player_id,%' OR te.players_to LIKE '$player_id,%' OR te.players_to LIKE '%,$player_id' OR te.players_to = '$player_id'
        ))
        OR
        (te.club_to_id = $effective_owner_club_id AND (
            te.players_from LIKE '%,$player_id,%' OR te.players_from LIKE '$player_id,%' OR te.players_from LIKE '%,$player_id' OR te.players_from = '$player_id'
        ))
      )
    LIMIT 1
", $db);
if ($acq_exchange_res && mysql_num_rows($acq_exchange_res) > 0) {
    buyout_fail_with_popup("Нельзя выкупить игрока в то же ТО, в которое его клуб получил по обмену.", $player_id);
}

// Получаем seller_id по клубу фактического владельца (для выплат при выкупе)
$seller_res = mysql_query("SELECT id, club_id FROM users WHERE club_id = $effective_owner_club_id LIMIT 1", $db);
if (!$seller_res || mysql_num_rows($seller_res) == 0) {
    die("Не удалось определить владельца игрока.");
}
$seller = mysql_fetch_assoc($seller_res);
$seller_id = intval($seller['id']);
$seller_club_id = intval($seller['club_id']);

// Проверка лимита покупок (7 за ТО, без драфтов)
$purchase_count_res = mysql_query("
    SELECT COUNT(*) FROM transfer_listings tl
    JOIN users bu ON bu.id = tl.current_bidder_id
    WHERE bu.club_id = $user_club_id
      AND tl.current_bidder_id != tl.seller_id
      AND tl.current_bid > 0
      AND tl.transfer_window_id = $transfer_window_id
      AND (tl.transfer_type IS NULL OR tl.transfer_type NOT LIKE 'draft%')
", $db);
$purchase_count = intval(mysql_result($purchase_count_res, 0));
if ($purchase_count >= 7) {
    buyout_fail_with_popup("Ваш клуб достиг лимита покупок (7) в этом трансферном окне.", $player_id);
}

// Проверка лимита выкупов
$count_query = "
    SELECT COUNT(*) FROM transfer_listings 
    WHERE seller_id = $seller_id 
    AND is_buyout = 1 
    AND created_at BETWEEN '{$transfer_window['start_time']}' AND '{$transfer_window['end_time']}'
";
$count_result = mysql_query($count_query, $db);
$buyout_count = intval(mysql_result($count_result, 0));
if ($buyout_count >= 3) {
    buyout_fail_with_popup("Нельзя выкупить более 3 игроков из одного клуба за трансферное окно.", $player_id);
}

// Параметры лота
$buyout_price = pm5_round_to_half_million($salary * 15);
$expires_at = date('Y-m-d H:i:s', time() + 86400);

$buyer_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $user_club_id LIMIT 1", $db);
if (!$buyer_budget_res || mysql_num_rows($buyer_budget_res) == 0) {
    die("Не удалось получить бюджет клуба покупателя.");
}
$buyer_budget_row = mysql_fetch_assoc($buyer_budget_res);
if (floatval($buyer_budget_row['budget']) < $buyout_price) {
    buyout_fail_with_popup("Недостаточно бюджета для выкупа этого игрока.", $player_id);
}

// Добавление лота
$query = sprintf(
    "INSERT INTO transfer_listings
    (player_id, seller_id, start_price, created_at, active, is_buyout, buyout_initiator_id, bid_step, expires_at, current_bid, current_bidder_id, transfer_window_id)
    VALUES (%d, %d, %f, '%s', 1, 1, %d, %d, '%s', %f, %d, %d)",
    $player_id,
    $seller_id,
    $buyout_price,
    $now,
    $user_id,
    $bid_step,
    $expires_at,
    $buyout_price,
    $user_id,
    $transfer_window_id
);
$result = mysql_query($query, $db);

echo "<meta charset=\"UTF-8\">";
if ($result) {
    $listing_id = mysql_insert_id($db);

    // Добавляем первую ставку
    mysql_query(sprintf(
        "INSERT INTO transfer_bids 
        (listing_id, bidder_id, bid_amount, bid_time, is_protection) 
        VALUES (%d, %d, %f, '%s', 0)",
        $listing_id,
        $user_id,
        $buyout_price,
        $now
    ), $db);

    // Обновление бюджета покупателя с защитой от ухода в минус
    $buyer_old_bud = intval($buyer_budget_row['budget']);
    $update_buyer_query = sprintf(
        "UPDATE clubs SET budget = budget - %f WHERE id = %d AND budget >= %f",
        $buyout_price,
        $user_club_id,
        $buyout_price
    );
    $update_buyer_result = mysql_query($update_buyer_query, $db);
    if (!$update_buyer_result) {
        die("❌ Ошибка при списании с бюджета покупателя: " . mysql_error($db));
    }
    if (mysql_affected_rows($db) === 0) {
        buyout_fail_with_popup("Недостаточно бюджета для выкупа этого игрока.", $player_id);
    }
    pm5_log_budget($db, $user_club_id, $buyer_old_bud, $buyer_old_bud - intval($buyout_price), $user_id, 'Выкуп игрока', 'buyout', $listing_id);

    // Начисляем продавцу сразу (с налогом 10%).
    $seller_net = pm5_net_after_tax($buyout_price);
    $seller_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
    $seller_old_bud = ($seller_bud_res && mysql_num_rows($seller_bud_res) > 0) ? intval(mysql_result($seller_bud_res, 0)) : 0;
    $update_seller_query = sprintf(
        "UPDATE clubs SET budget = budget + %d WHERE id = %d",
        $seller_net,
        $seller_club_id
    );
    $update_seller_result = mysql_query($update_seller_query, $db);
    if (!$update_seller_result) {
        die("❌ Ошибка при зачислении на бюджет продавца: " . mysql_error($db));
    }
    pm5_log_budget($db, $seller_club_id, $seller_old_bud, $seller_old_bud + $seller_net, $user_id, 'Продажа игрока (выкуп)', 'buyout', $listing_id);

    // ================================
    // АВТООТМЕНА ОБМЕНОВ/АРЕНД ПРИ ВЫКУПЕ
    // ================================
    $player_id_for_cancel = $player_id;
    // Сначала находим все pending-обмены с этим игроком и возвращаем доплату
    // их плательщикам (если она была зарезервирована), потом помечаем cancelled_buyout.
    $find_exchanges = mysql_query("
        SELECT id FROM transfer_exchanges
        WHERE status = 'pending'
        AND (
            players_from LIKE '%,$player_id_for_cancel,%'
            OR players_from LIKE '$player_id_for_cancel,%'
            OR players_from LIKE '%,$player_id_for_cancel'
            OR players_from = '$player_id_for_cancel'
            OR
            players_to LIKE '%,$player_id_for_cancel,%'
            OR players_to LIKE '$player_id_for_cancel,%'
            OR players_to LIKE '%,$player_id_for_cancel'
            OR players_to = '$player_id_for_cancel'
        )
    ", $db);
    if ($find_exchanges) {
        while ($ex_row = mysql_fetch_assoc($find_exchanges)) {
            pm5_refund_exchange_extra_payment($db, intval($ex_row['id']),
                'Возврат доплаты: обмен отменён из-за выкупа игрока', $user_id);
        }
    }
    mysql_query("
        UPDATE transfer_exchanges
        SET status = 'cancelled_buyout',
            cancel_reason = 'Игрок был выкуплен'
        WHERE status = 'pending'
        AND (
            players_from LIKE '%,$player_id_for_cancel,%'
            OR players_from LIKE '$player_id_for_cancel,%'
            OR players_from LIKE '%,$player_id_for_cancel'
            OR players_from = '$player_id_for_cancel'
            OR
            players_to LIKE '%,$player_id_for_cancel,%'
            OR players_to LIKE '$player_id_for_cancel,%'
            OR players_to LIKE '%,$player_id_for_cancel'
            OR players_to = '$player_id_for_cancel'
        )
    ", $db);

    // Снимаем активные лоты аренды и возвращаем резервы всем клубам по ставкам
    $loan_lots_res = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id = $player_id_for_cancel AND status = 'active'", $db);
    if ($loan_lots_res) {
        while ($loan_lot = mysql_fetch_assoc($loan_lots_res)) {
            $loan_listing_id = intval($loan_lot['id']);

            $loan_bids_res = mysql_query("SELECT bidder_club_id, bid_amount FROM transfer_loan_bids WHERE listing_id = $loan_listing_id", $db);
            if ($loan_bids_res) {
                while ($loan_bid = mysql_fetch_assoc($loan_bids_res)) {
                    $bid_club_id = intval($loan_bid['bidder_club_id']);
                    $bid_amount = intval($loan_bid['bid_amount']);
                    if ($bid_club_id > 0 && $bid_amount > 0) {
                        mysql_query("UPDATE clubs SET budget = budget + $bid_amount WHERE id = $bid_club_id", $db);
                    }
                }
            }

            mysql_query("UPDATE transfer_loan_listings SET status = 'cancelled' WHERE id = $loan_listing_id", $db);
        }
    }

    // Если игрок был в активной аренде — завершаем аренду принудительно (игрок уйдёт покупателю)
    mysql_query("UPDATE transfer_loans SET status = 'finished', ended_at = NOW() WHERE player_id = $player_id_for_cancel AND status = 'active'", $db);

    // Уведомление владельцу: его игрока выкупили.
    $buyer_club_name = '';
    $bcn_res = mysql_query("SELECT name FROM clubs WHERE id = $user_club_id LIMIT 1", $db);
    if ($bcn_res && mysql_num_rows($bcn_res) > 0) {
        $buyer_club_name = (string)mysql_result($bcn_res, 0);
    }
    if ($seller_id > 0 && $seller_id !== $user_id) {
        $buyout_msg = 'Вашего игрока ' . (string)$player['name'] . ' выкупил клуб ' . $buyer_club_name
                    . ' за ' . pm5_format_millions($buyout_price) . ' млн';
        pm5_add_notification($db, $seller_id, 'buyout', $buyout_msg, 'lot.php?id=' . $listing_id);
    }

    buyout_fail_with_popup('Выкуп успешно инициирован. Средства списаны у покупателя, продавцу сразу начислена сумма выкупа за вычетом налога 10%.', $player_id);
} else {
    buyout_fail_with_popup('Ошибка при выкупе: ' . mysql_error($db), $player_id);
}
?>
