<?php
/**
 * Переключение реакции на сущность ТО (AJAX): лот или ставку.
 *   POST action=toggle&target_type=<lot|loan_lot|exchange|bid|loan_bid>
 *        &target_id=<id>&reaction=<slug>
 *   → ставит/снимает/заменяет реакцию пользователя (одна на сущность),
 *     возвращает обновлённую сводку: {ok:true, reactions:[{k,c,m}, ...]}.
 */
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/reactions.php';

if (!function_exists('is_logged_in') || !is_logged_in()) {
    echo json_encode(array('ok' => false, 'error' => 'Не авторизован.'));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(array('ok' => false, 'error' => 'Только POST.'));
    exit;
}

$user_id = (int)$_SESSION['user']['id'];
pm5_reactions_ensure_schema($db);

$action = isset($_POST['action']) ? (string)$_POST['action'] : '';
$type   = isset($_POST['target_type']) ? (string)$_POST['target_type'] : '';
$id     = isset($_POST['target_id']) ? (int)$_POST['target_id'] : 0;
$slug   = isset($_POST['reaction']) ? (string)$_POST['reaction'] : '';

if ($action !== 'toggle' || $id <= 0 || !pm5_reaction_target_valid($type) || !tc_reaction_valid($slug)) {
    echo json_encode(array('ok' => false, 'error' => 'Некорректный запрос.'));
    exit;
}

// Цель должна существовать в своей таблице.
$targets = pm5_reaction_targets();
$tbl = $targets[$type];
$chk = mysql_query("SELECT 1 FROM $tbl WHERE id = $id LIMIT 1", $db);
if (!$chk || mysql_num_rows($chk) === 0) {
    echo json_encode(array('ok' => false, 'error' => 'Объект не найден.'));
    exit;
}

$type_esc = mysql_real_escape_string($type, $db);
$slug_esc = mysql_real_escape_string($slug, $db);

// Одна реакция на пользователя: клик по своей текущей — снимает, по другой — заменяет.
$cur = '';
$cq = mysql_query("SELECT reaction FROM entity_reactions
                   WHERE target_type = '$type_esc' AND target_id = $id AND user_id = $user_id LIMIT 1", $db);
if ($cq && mysql_num_rows($cq) > 0) {
    $crow = mysql_fetch_assoc($cq);
    $cur = (string)$crow['reaction'];
}
if ($cur === $slug) {
    mysql_query("DELETE FROM entity_reactions
                 WHERE target_type = '$type_esc' AND target_id = $id AND user_id = $user_id", $db);
} else {
    mysql_query("INSERT INTO entity_reactions (target_type, target_id, user_id, reaction, created_at)
                 VALUES ('$type_esc', $id, $user_id, '$slug_esc', NOW())
                 ON DUPLICATE KEY UPDATE reaction = VALUES(reaction), created_at = NOW()", $db);
}

echo json_encode(array('ok' => true, 'reactions' => pm5_reactions_for_target($db, $type, $id, $user_id)));
