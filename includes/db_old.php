<?php
// Канонический пояс системы для всех mysql_*-страниц (как auth.php для PDO):
// метки времени в БД записаны в МСК, иначе date()/strtotime() считали бы под
// поясом php.ini и ломали временную логику (кулдауны, окна, финализация ЗП).
date_default_timezone_set('Europe/Moscow');

// Настройки подключения к БД. Реальные значения задаются при развёртывании.
$db = mysql_connect('localhost', 'DB_USER', 'DB_PASSWORD');
mysql_select_db('pm5_database', $db);
mysql_query("SET NAMES utf8");
?>
