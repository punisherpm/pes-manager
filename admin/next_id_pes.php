<?php
/**
 * Возвращает id_pes, который будет присвоен следующему созданному вручную игроку
 * (для показа в превью add_player.php). Логика идентична присвоению в
 * add_player_save.php: слот слабого незаигранного из реестра → иначе генерация.
 *
 * Только чтение, ничего не резервирует. Доступ: админ. JSON.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';

if (!is_logged_in() || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    echo json_encode(array('success' => false, 'error' => 'forbidden'));
    exit;
}

$id_pes = 0;
$source = '';
if (function_exists('pm5_pick_weak_roster_slot')) {
    $id_pes = pm5_pick_weak_roster_slot($db);
    if ($id_pes > 0) $source = 'roster_weak';
}
if ($id_pes <= 0 && function_exists('pm5_generate_unique_id_pes')) {
    $id_pes = pm5_generate_unique_id_pes($db);
    if ($id_pes > 0) $source = 'generated';
}

echo json_encode(array('success' => true, 'id_pes' => $id_pes, 'source' => $source));
exit;
