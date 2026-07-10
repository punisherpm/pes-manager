<?php
/**
 * Центр прокачек — обработчик действий (POST).
 *   action=apply      → применить одну прокачку (скилл/звезда/кондиция/слабая нога/травма)
 *   action=distribute → распределить очки из пула клуба на игрока
 *
 * Источник правды по валидации — includes/upgrade_helpers.php. CSRF в проекте не используется.
 */
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/upgrade_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id  = intval($_SESSION['user']['id']);
$club_id  = intval($_SESSION['user']['club_id']);
$role     = (string)$_SESSION['user']['role'];
$is_admin = ($role === 'admin');
$season_id = pm5_upg_active_season_id($pdo);

function upg_redirect($url) { header('Location: ' . $url); exit; }

$action = isset($_POST['action']) ? $_POST['action'] : '';

if ($season_id <= 0) {
    upg_redirect('upgrade_center.php?err=' . rawurlencode('Нет активного сезона.'));
}

if ($action === 'distribute') {
    $player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
    $amount    = isset($_POST['amount']) ? intval($_POST['amount']) : 0;

    // Распределяем из пула КЛУБА-ВЛАДЕЛЬЦА (для возвращающихся из аренды физический клуб иной).
    $st = $pdo->prepare("SELECT id, club_id, age FROM players WHERE id = ?");
    $st->execute(array($player_id));
    $pl = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pl) upg_redirect('upgrade_center.php?err=' . rawurlencode('Игрок не найден.'));

    if ($is_admin) {
        $owner_club = pm5_upg_owner_club($pdo, $pl);
    } else {
        list($can, $why, $is_ret) = pm5_upg_can_manage($pdo, $pl, $club_id);
        if (!$can) {
            upg_redirect('upgrade_center.php?err=' . rawurlencode($why));
        }
        $owner_club = $club_id;
        // Период прокачек (админ распределяет в любое время)
        $win = pm5_upgrade_window();
        if (empty($win['active'])) {
            upg_redirect('upgrade_center.php?err=' . rawurlencode('Период прокачек не активен.'));
        }
        // Малое ТО — только вернувшиеся из аренды
        if ($win['scope'] === 'loan_returns' && !$is_ret) {
            upg_redirect('upgrade_center.php?err=' . rawurlencode('Перед малым ТО доступны только прокачки вернувшихся из аренды.'));
        }
    }

    $res = pm5_upg_distribute($pdo, $owner_club, $player_id, $amount, $season_id, $user_id);
    if ($res['ok']) {
        upg_redirect('upgrade_center.php?msg=' . rawurlencode('Распределено ' . $amount . ' очк. на игрока.'));
    } else {
        upg_redirect('upgrade_center.php?err=' . rawurlencode($res['error']));
    }
}

if ($action === 'apply') {
    $player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
    $type  = isset($_POST['type']) ? (string)$_POST['type'] : '';
    $field = isset($_POST['field']) ? (string)$_POST['field'] : '';
    $to    = isset($_POST['to']) ? (string)$_POST['to'] : '';

    $back = 'upgrade_player.php?id=' . $player_id;

    $st = $pdo->prepare("SELECT * FROM players WHERE id = ?");
    $st->execute(array($player_id));
    $player = $st->fetch(PDO::FETCH_ASSOC);
    if (!$player) upg_redirect('upgrade_center.php?err=' . rawurlencode('Игрок не найден.'));

    if (!$is_admin) {
        list($can, $why, $is_ret) = pm5_upg_can_manage($pdo, $player, $club_id);
        if (!$can) {
            upg_redirect($back . '&err=' . rawurlencode($why));
        }
        // Малое ТО — только прокачки вернувшихся из аренды
        $win = pm5_upgrade_window();
        if ($win['scope'] === 'loan_returns' && !$is_ret) {
            upg_redirect($back . '&err=' . rawurlencode('Перед малым ТО доступны только прокачки вернувшихся из аренды.'));
        }
    }

    // Для травмы $to — буква, для остального — число
    $change = array('type'=>$type, 'field'=>$field);
    if ($type === 'injury') { $change['to'] = strtoupper(trim($to)); }
    else { $change['to'] = intval($to); }

    $res = pm5_upg_apply_change($pdo, $player, $change, $season_id, $user_id, $is_admin);
    if ($res['ok']) {
        upg_redirect($back . '&msg=' . rawurlencode('Прокачка применена (−' . $res['cost'] . ' очк.).'));
    } else {
        upg_redirect($back . '&err=' . rawurlencode($res['error']));
    }
}

if ($action === 'revert') {
    // Тренер редактирует (отменяет) свою прокачку, пока окно открыто (до дедлайна).
    $log_id = isset($_POST['log_id']) ? intval($_POST['log_id']) : 0;

    $st = $pdo->prepare("SELECT * FROM upgrade_log WHERE id = ? AND reverted = 0");
    $st->execute(array($log_id));
    $lg = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lg) upg_redirect('upgrade_center.php?err=' . rawurlencode('Прокачка не найдена или уже отменена.'));

    $player_id = (int)$lg['player_id'];
    $back = 'upgrade_player.php?id=' . $player_id;

    if (!$is_admin) {
        $ps = $pdo->prepare("SELECT * FROM players WHERE id = ?");
        $ps->execute(array($player_id));
        $player = $ps->fetch(PDO::FETCH_ASSOC);
        if (!$player) upg_redirect('upgrade_center.php?err=' . rawurlencode('Игрок не найден.'));

        list($can, $why) = pm5_upg_can_manage($pdo, $player, $club_id);
        if (!$can) upg_redirect($back . '&err=' . rawurlencode($why));

        $win = pm5_upgrade_window();
        if (empty($win['active'])) {
            upg_redirect($back . '&err=' . rawurlencode('Период прокачек завершён — редактирование недоступно (дедлайн прошёл).'));
        }
        // Редактировать можно только прокачки, сделанные в текущем окне.
        if (strtotime($lg['created_at']) < (int)$win['open_ts']) {
            upg_redirect($back . '&err=' . rawurlencode('Эту прокачку уже нельзя отменить — она сделана в другом периоде прокачек.'));
        }
    }

    $res = pm5_upg_revert_log($pdo, $log_id, $user_id);
    if ($res['ok']) {
        upg_redirect($back . '&msg=' . rawurlencode('Прокачка отменена, очки возвращены.'));
    } else {
        upg_redirect($back . '&err=' . rawurlencode($res['error']));
    }
}

upg_redirect('upgrade_center.php');
