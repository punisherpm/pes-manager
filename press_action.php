<?php
/**
 * Пресса — POST-экшены: сохранение статьи, загрузки (TinyMCE-картинки,
 * обложка, аудио), скрыть/удалить, комментарии, лайки.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
session_start();

require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/press_helpers.php';

if (!is_logged_in()) {
    if (isset($_GET['action']) && $_GET['action'] === 'tinymce_image') {
        header('Content-Type: application/json'); echo '{"error":"auth"}'; exit;
    }
    header('Location: index.php'); exit;
}

$user_id = intval($_SESSION['user']['id']);
$role    = (string)$_SESSION['user']['role'];
$is_mod  = pm5_press_is_modadmin($role);

$action = isset($_POST['action']) ? $_POST['action'] : (isset($_GET['action']) ? $_GET['action'] : '');

function press_redirect($url) { header('Location: ' . $url); exit; }
function press_back($article_id, $msg, $err) {
    $q = $msg !== '' ? ('msg=' . rawurlencode($msg)) : ('err=' . rawurlencode($err));
    press_redirect('press_article.php?id=' . (int)$article_id . '&' . $q);
}

/* ---------- Загрузка картинки из TinyMCE (JSON) ---------- */
if ($action === 'tinymce_image') {
    header('Content-Type: application/json');
    $file = isset($_FILES['file']) ? $_FILES['file'] : null;
    $res = pm5_press_upload_image($pdo, $file, $user_id, 'image', 0);
    if (!$res['ok']) {
        echo '{"error":' . json_encode($res['error']) . '}'; exit;
    }
    if (!isset($_SESSION['pm5_press_pending'])) $_SESSION['pm5_press_pending'] = array();
    $_SESSION['pm5_press_pending'][] = (int)$res['media_id'];
    echo '{"location":' . json_encode($res['file_path']) . '}'; exit;
}

/* ---------- Сохранение статьи (создание/правка) ---------- */
if ($action === 'save') {
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    $title = trim(isset($_POST['title']) ? $_POST['title'] : '');
    $title = mb_substr($title, 0, 200, 'UTF-8');
    $category_id = isset($_POST['category_id']) ? intval($_POST['category_id']) : 0;
    $tags = isset($_POST['tags']) ? $_POST['tags'] : '';
    $body_raw = isset($_POST['body']) ? $_POST['body'] : '';

    $back_edit = 'press_edit.php' . ($article_id > 0 ? '?id=' . $article_id : '');
    if ($title === '') press_redirect($back_edit . ($article_id > 0 ? '&' : '?') . 'err=' . rawurlencode('Укажите заголовок.'));
    try {
        $body = pm5_press_sanitize_html($body_raw);
    } catch (Exception $e) {
        // Не роняем 500 — показываем причину (текст статьи остаётся в редакторе у автора).
        press_redirect($back_edit . ($article_id > 0 ? '&' : '?') . 'err=' . rawurlencode('Ошибка обработки текста: ' . $e->getMessage()));
    }
    if (trim(strip_tags($body)) === '' && strpos($body, '<img') === false && strpos($body, '<iframe') === false) {
        press_redirect($back_edit . ($article_id > 0 ? '&' : '?') . 'err=' . rawurlencode('Статья пуста.'));
    }
    if ($category_id > 0) {
        $cs = $pdo->prepare("SELECT id FROM press_categories WHERE id = ?");
        $cs->execute(array($category_id));
        if (!$cs->fetchColumn()) $category_id = 0;
    }

    if ($article_id > 0) {
        $st = $pdo->prepare("SELECT * FROM press_articles WHERE id = ?");
        $st->execute(array($article_id));
        $art = $st->fetch(PDO::FETCH_ASSOC);
        if (!$art) press_redirect('press.php?err=' . rawurlencode('Статья не найдена.'));
        if (!pm5_press_can_edit($art, $user_id, $role)) press_back($article_id, '', 'Можно редактировать только свои статьи.');
        $up = $pdo->prepare("UPDATE press_articles SET title = ?, category_id = ?, body_html = ?, updated_at = NOW() WHERE id = ?");
        $up->execute(array($title, $category_id > 0 ? $category_id : null, $body, $article_id));
    } else {
        $ins = $pdo->prepare("INSERT INTO press_articles (author_id, category_id, title, body_html, status, created_at, updated_at)
                              VALUES (?, ?, ?, ?, 'published', NOW(), NOW())");
        $ins->execute(array($user_id, $category_id > 0 ? $category_id : null, $title, $body));
        $article_id = (int)$pdo->lastInsertId();
    }

    pm5_press_save_tags($pdo, $article_id, $tags);

    // Обложка (опционально)
    if (isset($_FILES['cover']) && !empty($_FILES['cover']['tmp_name'])) {
        $res = pm5_press_upload_image($pdo, $_FILES['cover'], $user_id, 'cover', $article_id);
        if ($res['ok']) {
            $pdo->prepare("UPDATE press_articles SET cover_path = ? WHERE id = ?")
                ->execute(array($res['file_path'], $article_id));
        } else {
            press_back($article_id, '', 'Статья сохранена, но обложка не загрузилась: ' . $res['error']);
        }
    }

    // Привязываем картинки, загруженные из редактора в этой сессии
    if (!empty($_SESSION['pm5_press_pending'])) {
        pm5_press_claim_media($pdo, $article_id, $user_id, $_SESSION['pm5_press_pending']);
        $_SESSION['pm5_press_pending'] = array();
    }

    press_back($article_id, 'Статья сохранена.', '');
}

/* ---------- Аудио ---------- */
if ($action === 'upload_audio') {
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    $st = $pdo->prepare("SELECT * FROM press_articles WHERE id = ?");
    $st->execute(array($article_id));
    $art = $st->fetch(PDO::FETCH_ASSOC);
    if (!$art) press_redirect('press.php?err=' . rawurlencode('Статья не найдена.'));
    if (!pm5_press_can_edit($art, $user_id, $role)) press_back($article_id, '', 'Нет прав.');
    $res = pm5_press_upload_audio($pdo, isset($_FILES['audio']) ? $_FILES['audio'] : null, $user_id, $article_id);
    if ($res['ok']) press_redirect('press_edit.php?id=' . $article_id . '&msg=' . rawurlencode('Аудио добавлено.'));
    press_redirect('press_edit.php?id=' . $article_id . '&err=' . rawurlencode($res['error']));
}

if ($action === 'delete_audio') {
    $media_id = isset($_POST['media_id']) ? intval($_POST['media_id']) : 0;
    $st = $pdo->prepare("SELECT m.*, a.author_id FROM press_media m
                         LEFT JOIN press_articles a ON a.id = m.article_id WHERE m.id = ? AND m.kind = 'audio'");
    $st->execute(array($media_id));
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) press_redirect('press.php?err=' . rawurlencode('Файл не найден.'));
    $owner = ((int)$m['user_id'] === $user_id) || ($m['author_id'] !== null && (int)$m['author_id'] === $user_id);
    if (!$owner && !$is_mod) press_redirect('press.php?err=' . rawurlencode('Нет прав.'));
    @unlink(dirname(__FILE__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $m['file_path']));
    $pdo->prepare("DELETE FROM press_media WHERE id = ?")->execute(array($media_id));
    press_redirect('press_edit.php?id=' . (int)$m['article_id'] . '&msg=' . rawurlencode('Аудио удалено.'));
}

/* ---------- Скрыть / показать / удалить статью ---------- */
if ($action === 'hide' || $action === 'unhide') {
    if (!$is_mod) press_redirect('press.php?err=' . rawurlencode('Только модератор.'));
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    if ($action === 'hide') {
        $pdo->prepare("UPDATE press_articles SET status = 'hidden', hidden_by = ? WHERE id = ?")->execute(array($user_id, $article_id));
        press_back($article_id, 'Статья скрыта.', '');
    }
    $pdo->prepare("UPDATE press_articles SET status = 'published', hidden_by = NULL WHERE id = ?")->execute(array($article_id));
    press_back($article_id, 'Статья снова опубликована.', '');
}

if ($action === 'delete') {
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    $st = $pdo->prepare("SELECT * FROM press_articles WHERE id = ?");
    $st->execute(array($article_id));
    $art = $st->fetch(PDO::FETCH_ASSOC);
    if (!$art) press_redirect('press.php?err=' . rawurlencode('Статья не найдена.'));
    if (!pm5_press_can_edit($art, $user_id, $role)) press_back($article_id, '', 'Нет прав.');

    $ms = $pdo->prepare("SELECT file_path FROM press_media WHERE article_id = ?");
    $ms->execute(array($article_id));
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        @unlink(dirname(__FILE__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $m['file_path']));
    }
    $pdo->prepare("DELETE FROM press_media WHERE article_id = ?")->execute(array($article_id));
    $pdo->prepare("DELETE FROM press_comments WHERE article_id = ?")->execute(array($article_id));
    $pdo->prepare("DELETE FROM press_likes WHERE article_id = ?")->execute(array($article_id));
    $pdo->prepare("DELETE FROM press_article_tags WHERE article_id = ?")->execute(array($article_id));
    $pdo->prepare("DELETE FROM press_articles WHERE id = ?")->execute(array($article_id));
    press_redirect('press.php?msg=' . rawurlencode('Статья удалена.'));
}

/* ---------- Комментарии ---------- */
if ($action === 'comment_add') {
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    $body = trim(isset($_POST['body']) ? $_POST['body'] : '');
    $body = mb_substr($body, 0, 2000, 'UTF-8');
    if ($body === '') press_back($article_id, '', 'Пустой комментарий.');
    $st = $pdo->prepare("SELECT id FROM press_articles WHERE id = ? AND status = 'published'");
    $st->execute(array($article_id));
    if (!$st->fetchColumn()) press_redirect('press.php?err=' . rawurlencode('Статья не найдена.'));
    // Флуд-контроль
    $st = $pdo->prepare("SELECT COUNT(*) FROM press_comments WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL " . (int)PM5_PRESS_COMMENT_COOLDOWN . " SECOND)");
    $st->execute(array($user_id));
    if ((int)$st->fetchColumn() > 0) press_back($article_id, '', 'Слишком часто — подождите пару секунд.');
    $pdo->prepare("INSERT INTO press_comments (article_id, user_id, body, created_at) VALUES (?, ?, ?, NOW())")
        ->execute(array($article_id, $user_id, $body));
    press_back($article_id, 'Комментарий добавлен.', '');
}

if ($action === 'comment_delete') {
    $comment_id = isset($_POST['comment_id']) ? intval($_POST['comment_id']) : 0;
    $st = $pdo->prepare("SELECT * FROM press_comments WHERE id = ? AND deleted = 0");
    $st->execute(array($comment_id));
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) press_redirect('press.php?err=' . rawurlencode('Комментарий не найден.'));
    if ((int)$c['user_id'] !== $user_id && !$is_mod) press_back((int)$c['article_id'], '', 'Нет прав.');
    $pdo->prepare("UPDATE press_comments SET deleted = 1, deleted_by = ? WHERE id = ?")->execute(array($user_id, $comment_id));
    press_back((int)$c['article_id'], 'Комментарий удалён.', '');
}

/* Реакции-смайлы на статьи — единый AJAX-эндпоинт react.php (target_type=article). */

press_redirect('press.php');
