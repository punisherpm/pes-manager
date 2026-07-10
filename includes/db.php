<?php
// Настройки подключения к БД. Реальные значения задаются при развёртывании.
$_pdo_host = 'localhost';
$_pdo_dbname = 'pm5_database';
$_pdo_user = 'DB_USER';
$_pdo_pass = 'DB_PASSWORD';
$charset = 'utf8';

$dsn = "mysql:host=$_pdo_host;dbname=$_pdo_dbname;charset=$charset";
$options = array(
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true
);

try {
    $pdo = new PDO($dsn, $_pdo_user, $_pdo_pass, $options);
} catch (PDOException $e) {
    die("Ошибка подключения к БД: " . $e->getMessage());
}
?>