<?php
// Запись пользовательских уведомлений (попап на сайте + догон при входе).
// Вызывается из mysql_*-эндпоинтов ($db). Читается notifications_poll.php.
// Таблица: sql/create_user_notifications.sql.

if (!function_exists('pm5_add_notification')) {
    function pm5_add_notification($db, $user_id, $type, $message, $link = null) {
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return;
        }
        $type = mysql_real_escape_string((string)$type, $db);
        $message = mysql_real_escape_string((string)$message, $db);
        if ($link === null || $link === '') {
            $link_sql = 'NULL';
        } else {
            $link_sql = "'" . mysql_real_escape_string((string)$link, $db) . "'";
        }
        mysql_query("
            INSERT INTO user_notifications (user_id, type, message, link, created_at)
            VALUES ($user_id, '$type', '$message', $link_sql, NOW())
        ", $db);
    }
}
