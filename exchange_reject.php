<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/exchange_helpers.php';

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
    die("Этот обмен уже завершён.");
}

if ($exchange['club_to_id'] != $club_id) {
    die("Вы не можете отклонить этот обмен.");
}

/* если истёк срок */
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

/* отклоняем */

pm5_refund_exchange_extra_payment($db, $exchange_id, 'Возврат доплаты: обмен отклонён', $club_id);

mysql_query("
    UPDATE transfer_exchanges
    SET status = 'rejected',
        cancel_reason = 'Обмен отклонён вторым клубом'
    WHERE id = $exchange_id
");

echo "Обмен отклонён.";
?>