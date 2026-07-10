<?php
/**
 * Переключение реакции на лот трансфер-центра (AJAX).
 *   POST action=toggle&listing_id=<id>&reaction=<slug>
 *     → ставит/снимает реакцию текущего пользователя, возвращает обновлённую
 *       сводку реакций лота: {ok:true, reactions:[{k,c,m}, ...]}.
 * Реагировать можно на открытые лоты (видны всем) и на свои.
 */
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/tc_reactions.php';

if (!function_exists('is_logged_in') || !is_logged_in()) {
    echo json_encode(array('ok' => false, 'error' => 'Не авторизован.'));
    exit;
}

$user_id = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(array('ok' => false, 'error' => 'Только POST.'));
    exit;
}

tc_reactions_ensure_schema($db);

$action  = isset($_POST['action']) ? (string)$_POST['action'] : '';
$lid     = isset($_POST['listing_id']) ? (int)$_POST['listing_id'] : 0;
$slug    = isset($_POST['reaction']) ? (string)$_POST['reaction'] : '';

if ($action !== 'toggle' || $lid <= 0 || !tc_reaction_valid($slug)) {
    echo json_encode(array('ok' => false, 'error' => 'Некорректный запрос.'));
    exit;
}

// Лот должен существовать и быть доступен пользователю (открыт либо свой).
$chk = mysql_query("SELECT status, user_id FROM tc_listings WHERE id = $lid LIMIT 1", $db);
if (!$chk || mysql_num_rows($chk) === 0) {
    echo json_encode(array('ok' => false, 'error' => 'Лот не найден.'));
    exit;
}
$lrow = mysql_fetch_assoc($chk);
if ($lrow['status'] !== 'open' && (int)$lrow['user_id'] !== $user_id) {
    echo json_encode(array('ok' => false, 'error' => 'Лот недоступен.'));
    exit;
}

$slug_esc = mysql_real_escape_string($slug, $db);

// Одна реакция на пользователя: клик по своей текущей реакции — снимает её,
// клик по другой — заменяет (PK listing_id+user_id, ON DUPLICATE KEY UPDATE).
$cur = '';
$cq = mysql_query("SELECT reaction FROM tc_reactions WHERE listing_id = $lid AND user_id = $user_id LIMIT 1", $db);
if ($cq && mysql_num_rows($cq) > 0) {
    $crow = mysql_fetch_assoc($cq);
    $cur = (string)$crow['reaction'];
}
if ($cur === $slug) {
    mysql_query("DELETE FROM tc_reactions WHERE listing_id = $lid AND user_id = $user_id", $db);
} else {
    mysql_query("INSERT INTO tc_reactions (listing_id, user_id, reaction, created_at)
                 VALUES ($lid, $user_id, '$slug_esc', NOW())
                 ON DUPLICATE KEY UPDATE reaction = VALUES(reaction), created_at = NOW()", $db);
}

echo json_encode(array('ok' => true, 'reactions' => tc_reactions_for_listing($db, $lid, $user_id)));
