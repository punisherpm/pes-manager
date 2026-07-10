<?php
/**
 * Пресса — просмотр статьи: тело (очищенный HTML), аудио-приложения,
 * лайк, комментарии, кнопки автора/модератора.
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/time_helpers.php';
require_once 'includes/press_helpers.php';
require_once 'includes/reactions.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id = intval($_SESSION['user']['id']);
$role    = (string)$_SESSION['user']['role'];
$is_mod  = pm5_press_is_modadmin($role);

$article_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$st = $pdo->prepare("SELECT a.*, u.username AS author_name, c.name AS category_name
                     FROM press_articles a
                     JOIN users u ON u.id = a.author_id
                     LEFT JOIN press_categories c ON c.id = a.category_id
                     WHERE a.id = ?");
$st->execute(array($article_id));
$art = $st->fetch(PDO::FETCH_ASSOC);
if (!$art) { header('Location: press.php?err=' . rawurlencode('Статья не найдена.')); exit; }

$can_edit = pm5_press_can_edit($art, $user_id, $role);
if ($art['status'] === 'hidden' && !$can_edit) {
    header('Location: press.php?err=' . rawurlencode('Статья скрыта модератором.')); exit;
}

// Счётчик просмотров: раз за сессию на статью
if (!isset($_SESSION['pm5_press_viewed'])) $_SESSION['pm5_press_viewed'] = array();
if (empty($_SESSION['pm5_press_viewed'][$article_id])) {
    $pdo->prepare("UPDATE press_articles SET views = views + 1 WHERE id = ?")->execute(array($article_id));
    $_SESSION['pm5_press_viewed'][$article_id] = 1;
    $art['views'] = (int)$art['views'] + 1;
}

$tags  = pm5_press_article_tags($pdo, $article_id);
$audio = pm5_press_article_audio($pdo, $article_id);

// Реакции-смайлы (единая система с трансферным центром)
$reactions_preload = array(
    'article:' . $article_id => pm5_reactions_for_target($db, 'article', $article_id, $user_id),
);

$cm = $pdo->prepare("SELECT pc.*, u.username FROM press_comments pc
                     JOIN users u ON u.id = pc.user_id
                     WHERE pc.article_id = ? AND pc.deleted = 0
                     ORDER BY pc.created_at, pc.id");
$cm->execute(array($article_id));
$comments = $cm->fetchAll(PDO::FETCH_ASSOC);

$flash_ok  = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$flash_err = isset($_GET['err']) ? trim($_GET['err']) : '';

function pa_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo pa_h($art['title']); ?> — Пресса PM5</title>
<link rel="stylesheet" href="css/press.css?v=<?php echo @filemtime(__DIR__ . '/css/press.css'); ?>">
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="pr-wrap pr-narrow">
  <a class="pr-back" href="press.php"><i class="fa-solid fa-arrow-left"></i> Пресса</a>

  <?php if ($flash_ok): ?><div class="pr-flash ok"><?php echo pa_h($flash_ok); ?></div><?php endif; ?>
  <?php if ($flash_err): ?><div class="pr-flash err"><?php echo pa_h($flash_err); ?></div><?php endif; ?>

  <?php if ($art['status'] === 'hidden'): ?>
    <div class="pr-flash err">Статья скрыта модератором — её видят только автор и модераторы.</div>
  <?php endif; ?>

  <article class="pr-article">
    <?php if ($art['cover_path']): ?>
      <div class="pr-art-cover"><img src="<?php echo pa_h($art['cover_path']); ?>" alt=""></div>
    <?php endif; ?>

    <h1 class="pr-art-title"><?php echo pa_h($art['title']); ?></h1>
    <div class="pr-art-meta">
      <span><i class="fa-solid fa-user"></i> <?php echo pa_h($art['author_name']); ?></span>
      <?php if ($art['category_name']): ?>
        <a class="pr-chip sm" href="press.php?cat=<?php echo (int)$art['category_id']; ?>"><?php echo pa_h($art['category_name']); ?></a>
      <?php endif; ?>
      <span><i class="fa-regular fa-clock"></i> <?php echo pa_h(pm5_format_dt($art['created_at'], 'd.m.Y H:i', true)); ?></span>
      <span><i class="fa-solid fa-eye"></i> <?php echo (int)$art['views']; ?></span>
      <?php if ($can_edit): ?>
        <span class="pr-art-actions">
          <a class="pr-btn" href="press_edit.php?id=<?php echo (int)$art['id']; ?>"><i class="fa-solid fa-pen"></i> Редактировать</a>
          <?php if ($is_mod && $art['status'] === 'published'): ?>
            <form class="pr-inline" method="post" action="press_action.php"><input type="hidden" name="action" value="hide"><input type="hidden" name="article_id" value="<?php echo (int)$art['id']; ?>"><button type="submit" class="pr-btn warn">Скрыть</button></form>
          <?php elseif ($is_mod): ?>
            <form class="pr-inline" method="post" action="press_action.php"><input type="hidden" name="action" value="unhide"><input type="hidden" name="article_id" value="<?php echo (int)$art['id']; ?>"><button type="submit" class="pr-btn">Показать</button></form>
          <?php endif; ?>
          <form class="pr-inline" method="post" action="press_action.php" onsubmit="return confirm('Удалить статью безвозвратно (вместе с файлами и комментариями)?');">
            <input type="hidden" name="action" value="delete"><input type="hidden" name="article_id" value="<?php echo (int)$art['id']; ?>">
            <button type="submit" class="pr-btn danger"><i class="fa-solid fa-trash"></i></button>
          </form>
        </span>
      <?php endif; ?>
    </div>

    <div class="pr-art-body">
      <?php echo $art['body_html']; /* очищено HTMLPurifier при сохранении */ ?>
    </div>

    <?php if (!empty($audio)): ?>
    <div class="pr-audio-list">
      <div class="pr-sec">Аудио</div>
      <?php foreach ($audio as $m): ?>
        <div class="pr-audio">
          <audio controls preload="none" src="<?php echo pa_h($m['file_path']); ?>"></audio>
          <span class="nm"><?php echo pa_h($m['orig_name'] !== null && $m['orig_name'] !== '' ? $m['orig_name'] : basename($m['file_path'])); ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($tags)): ?>
    <div class="pr-tags">
      <?php foreach ($tags as $t): ?>
        <a class="pr-chip sm" href="press.php?tag=<?php echo rawurlencode($t); ?>">#<?php echo pa_h($t); ?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="pr-likebar" id="likes">
      <div class="ent-reactions" data-target-type="article" data-target-id="<?php echo (int)$art['id']; ?>"></div>
      <span class="pr-note">Оцените статью</span>
    </div>
  </article>

  <div class="pr-sec">Комментарии (<?php echo count($comments); ?>)</div>

  <?php if (empty($comments)): ?>
    <div class="pr-empty">Пока нет комментариев — будьте первым.</div>
  <?php else: ?>
    <div class="pr-comments">
      <?php foreach ($comments as $c): ?>
      <div class="pr-comment">
        <div class="head">
          <b><?php echo pa_h($c['username']); ?></b>
          <span class="pr-note"><?php echo pa_h(pm5_format_dt($c['created_at'], 'd.m.Y H:i')); ?></span>
          <?php if ((int)$c['user_id'] === $user_id || $is_mod): ?>
            <form class="pr-inline" method="post" action="press_action.php" onsubmit="return confirm('Удалить комментарий?');">
              <input type="hidden" name="action" value="comment_delete">
              <input type="hidden" name="comment_id" value="<?php echo (int)$c['id']; ?>">
              <button type="submit" class="pr-x" title="Удалить">×</button>
            </form>
          <?php endif; ?>
        </div>
        <div class="body"><?php echo nl2br(pa_h($c['body'])); ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($art['status'] === 'published'): ?>
  <form class="pr-comment-form" method="post" action="press_action.php">
    <input type="hidden" name="action" value="comment_add">
    <input type="hidden" name="article_id" value="<?php echo (int)$art['id']; ?>">
    <textarea name="body" rows="3" maxlength="2000" placeholder="Ваш комментарий..." required></textarea>
    <button type="submit" class="pr-btn accent">Отправить</button>
  </form>
  <?php endif; ?>
</div>
<?php require 'includes/reactions_ui.php'; ?>
</body>
</html>
