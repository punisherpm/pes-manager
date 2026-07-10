<?php
/**
 * Endpoint всплывающего окна запросов на ИО (см. nav.php, IO-поллер).
 *   GET            — открытые запросы, которые пользователь может закрыть и ещё
 *                    не скрывал (с деталями: команда, срок, матчи).
 *   POST action=accept&request_id   — принять (стать ИО) + скрыть.
 *   POST action=decline&request_id  — отказаться: адресный запрос отклоняется
 *                                     (с уведомлением), открытый — просто скрыт у себя.
 *   POST action=dismiss&request_id  — закрыть окно без действия (скрыть у себя).
 */
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';   // сессия + $pdo + канонический пояс
require_once 'includes/db_old.php'; // $db (mysql_*) — для уведомлений
require_once 'includes/helpers.php';
require_once 'includes/io_helpers.php';
require_once 'includes/notification_helpers.php';

if (!is_logged_in()) {
    echo json_encode(array('ok' => false, 'items' => array()));
    exit;
}

$user_id = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $rid    = isset($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
    try {
        if ($rid <= 0) throw new Exception('Не указан запрос.');

        if ($action === 'accept') {
            pm5_io_accept_request($pdo, $db, $rid, $user_id);
            pm5_io_dismiss_popup($pdo, $rid, $user_id);
            echo json_encode(array('ok' => true, 'message' => 'Вы стали ИО по этому запросу.'));
            exit;
        }

        if ($action === 'decline') {
            // Адресный запрос (лично мне) — отклоняем по-настоящему (со сменой
            // статуса и уведомлением). Открытый — просто прячем у себя, чтобы
            // другие подходящие тренеры могли его закрыть.
            $st = $pdo->prepare("SELECT * FROM io_requests WHERE id = ?");
            $st->execute(array($rid));
            $req = $st->fetch();
            if ($req && $req['status'] === 'open'
                && $req['target_substitute_user_id'] !== null
                && (int)$req['target_substitute_user_id'] === $user_id) {
                pm5_io_decline_request($pdo, $db, $rid, $user_id);
            }
            pm5_io_dismiss_popup($pdo, $rid, $user_id);
            echo json_encode(array('ok' => true));
            exit;
        }

        if ($action === 'dismiss') {
            pm5_io_dismiss_popup($pdo, $rid, $user_id);
            echo json_encode(array('ok' => true));
            exit;
        }

        throw new Exception('Неизвестное действие.');
    } catch (Exception $e) {
        echo json_encode(array('ok' => false, 'error' => $e->getMessage()));
        exit;
    }
}

// ── GET: список запросов для попапа ──
$items = array();
foreach (pm5_io_popup_requests_for_user($pdo, $user_id) as $r) {
    $matches = array();
    foreach ($r['matches'] as $m) {
        $d = isset($m['scheduled_date']) ? $m['scheduled_date'] : null;
        $matches[] = array(
            'home' => $m['home_name'],
            'away' => $m['away_name'],
            'date' => $d ? (function_exists('pm5_format_dt') ? pm5_format_dt($d, 'd.m H:i') : substr((string)$d, 0, 16)) : '',
        );
    }
    $items[] = array(
        'id'        => (int)$r['id'],
        'requester' => $r['requester_name'],
        'context'   => pm5_io_context_label($r['context']),
        'entity'    => $r['entity_name'],
        'term'      => pm5_io_assignment_term_text($r),
        'addressed' => $r['target_substitute_user_id'] !== null,
        'comment'   => $r['comment'],
        'matches'   => $matches,
    );
}

echo json_encode(array('ok' => true, 'items' => $items));
