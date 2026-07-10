<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/finance_helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/exchange_helpers.php';
require_once 'includes/helpers.php';
$_xc_w = pm5_get_current_window();
if (!pm5_is_loan_exchange_open($_xc_w)) {
    if ($_xc_w && time() < pm5_loan_exchange_open_ts($_xc_w)) {
        die('Обмены откроются после закрытия выкупов (через 48 часов от начала ТО).');
    }
    die('Период обменов завершён (доступно до 23:59 последнего дня ТО).');
}

$club_id = 0;
if (isset($_SESSION['club_id'])) {
    $club_id = intval($_SESSION['club_id']);
} elseif (isset($_SESSION['user']['club_id'])) {
    $club_id = intval($_SESSION['user']['club_id']);
} elseif (isset($_SESSION['user']['id'])) {
    $user_id = intval($_SESSION['user']['id']);
    $club_res = mysql_query("SELECT club_id FROM users WHERE id = $user_id LIMIT 1", $db);
    if ($club_res && mysql_num_rows($club_res) > 0) {
        $club_row = mysql_fetch_assoc($club_res);
        $club_id = intval($club_row['club_id']);
    }
}

if ($club_id <= 0) {
    die("Нет доступа.");
}
$exchange_id = intval(isset($_GET['id']) ? $_GET['id'] : 0);

$res = mysql_query("SELECT * FROM transfer_exchanges WHERE id = $exchange_id");
$exchange = mysql_fetch_assoc($res);

if (!$exchange) {
    die("Обмен не найден.");
}

if ($exchange['status'] != 'pending') {
    die("Обмен уже завершён.");
}

if ($exchange['club_to_id'] != $club_id) {
    die("Вы не можете подтвердить этот обмен.");
}

if (strtotime($exchange['expires_at']) < time()) {
    pm5_refund_exchange_extra_payment($db, $exchange_id, 'Возврат доплаты: истёк срок обмена', $club_id);
    mysql_query("
        UPDATE transfer_exchanges
        SET status = 'expired',
            cancel_reason = 'Истёк срок подтверждения'
        WHERE id = $exchange_id
    ");
    die("Срок подтверждения истёк.");
}

/* --- ПОЛУЧАЕМ ДАННЫЕ --- */

$club_from_id = intval($exchange['club_from_id']);
$club_to_id   = intval($exchange['club_to_id']);

$players_from = explode(",", $exchange['players_from']);
$players_to   = explode(",", $exchange['players_to']);

$extra_payment = intval($exchange['extra_payment']);
$payment_from_club_id = intval($exchange['payment_from_club_id']);

/* --- ПРОВЕРКА ИГРОКОВ --- */

foreach ($players_from as $player_id) {

    $player_id = intval($player_id);

    $res = mysql_query("SELECT club_id FROM players WHERE id = $player_id");
    $player = mysql_fetch_assoc($res);

    if (!$player || $player['club_id'] != $club_from_id) {
        die("Игрок инициатора больше не доступен.");
    }
}

foreach ($players_to as $player_id) {

    $player_id = intval($player_id);

    $res = mysql_query("SELECT club_id FROM players WHERE id = $player_id");
    $player = mysql_fetch_assoc($res);

    if (!$player || $player['club_id'] != $club_to_id) {
        die("Игрок второго клуба больше не доступен.");
    }
}

/* --- ПРОВЕРКА ДОПЛАТЫ --- */

if ($extra_payment > 0) {

    $res = mysql_query("SELECT budget FROM clubs WHERE id = $payment_from_club_id");
    $club_data = mysql_fetch_assoc($res);

    if (!$club_data || $club_data['budget'] < $extra_payment) {
        die("Недостаточно средств для доплаты.");
    }
}

/* --- ВЫПОЛНЕНИЕ ОБМЕНА --- */

/* меняем клубы. needs_salary_update=1 — чтобы новый клуб мог назначить зарплату
   пришедшему по обмену игроку (как при аукционе/драфте/выкупе). */
foreach ($players_from as $player_id) {
    $player_id = intval($player_id);
    mysql_query("UPDATE players SET club_id = $club_to_id, needs_salary_update = 1 WHERE id = $player_id");
    pm5_assign_club_number_if_needed($db, $player_id, $club_to_id);
}

foreach ($players_to as $player_id) {
    $player_id = intval($player_id);
    mysql_query("UPDATE players SET club_id = $club_from_id, needs_salary_update = 1 WHERE id = $player_id");
    pm5_assign_club_number_if_needed($db, $player_id, $club_from_id);
}

/* доплата */
if ($extra_payment > 0) {

    $is_reserved = pm5_exchange_table_has_reserved_column($db)
        && intval($exchange['extra_payment_reserved']) === 1;

    if (!$is_reserved) {
        // Старая логика для обменов, созданных до внедрения резервирования.
        $deduct_res = mysql_query("
            UPDATE clubs
            SET budget = budget - $extra_payment
            WHERE id = $payment_from_club_id AND budget >= $extra_payment
        ");
        if (!$deduct_res || mysql_affected_rows($db) === 0) {
            die("Недостаточно средств для доплаты.");
        }
    } else {
        // Деньги уже списаны при создании — снимаем флаг резерва.
        mysql_query("UPDATE transfer_exchanges SET extra_payment_reserved = 0 WHERE id = $exchange_id");
    }

    $receiver_id = ($payment_from_club_id == $club_from_id)
        ? $club_to_id
        : $club_from_id;

    $net_extra_payment = pm5_net_after_tax($extra_payment);

    mysql_query("
        UPDATE clubs
        SET budget = budget + $net_extra_payment
        WHERE id = $receiver_id
    ");
}

/* обновляем статус */
mysql_query("
    UPDATE transfer_exchanges
    SET status = 'approved',
        confirmed_at = NOW()
    WHERE id = $exchange_id
");

echo "Обмен успешно подтверждён.";
?>