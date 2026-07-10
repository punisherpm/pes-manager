<?php
// Endpoint для всплывающих уведомлений (см. nav.php, поллер).
//   GET  — вернуть непоказанные уведомления текущего пользователя (без пометки).
//   POST ids[] — пометить указанные записи показанными (по закрытии окна).
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';   // сессия + $pdo + канонический пояс
require_once 'includes/db_old.php'; // $db (mysql_*)

if (!is_logged_in()) {
    echo json_encode(array('ok' => false, 'items' => array()));
    exit;
}

$user_id = intval($_SESSION['user']['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ids = isset($_POST['ids']) ? (array)$_POST['ids'] : array();
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!empty($ids)) {
        $in = implode(',', $ids);
        mysql_query("UPDATE user_notifications SET seen_at = NOW()
                     WHERE user_id = $user_id AND id IN ($in) AND seen_at IS NULL", $db);
    }
    echo json_encode(array('ok' => true));
    exit;
}

// Режим истории (?h=1): последние уведомления независимо от seen_at — для
// поповера-колокольчика (показывает то, что уже всплывало тренеру). Обычный GET
// (без h) отдаёт только непоказанные — для поллера всплывашек.
$history = isset($_GET['h']) && $_GET['h'] == '1';

$items = array();
if ($history) {
    $res = mysql_query("SELECT id, type, message, link, created_at, seen_at
                        FROM user_notifications
                        WHERE user_id = $user_id
                        ORDER BY created_at DESC, id DESC
                        LIMIT 30", $db);
} else {
    $res = mysql_query("SELECT id, type, message, link, created_at, NULL AS seen_at
                        FROM user_notifications
                        WHERE user_id = $user_id AND seen_at IS NULL
                        ORDER BY created_at ASC, id ASC
                        LIMIT 50", $db);
}
if ($res) {
    while ($row = mysql_fetch_assoc($res)) {
        $items[] = array(
            'id'      => intval($row['id']),
            'type'    => $row['type'],
            'message' => $row['message'],
            'link'    => $row['link'],
            'seen'    => ($row['seen_at'] !== null) ? 1 : 0,
            'time'    => function_exists('pm5_format_dt') ? pm5_format_dt($row['created_at'], 'd.m H:i') : substr((string)$row['created_at'], 5, 11),
        );
    }
}

echo json_encode(array('ok' => true, 'items' => $items));
