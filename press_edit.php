<?php
/**
 * Пресса — создание/редактирование статьи. TinyMCE 6 (jsDelivr, GPL),
 * загрузка картинок прямо из редактора (images_upload_url), видео-эмбеды
 * через плагин media (YouTube/VK/Rutube — фильтр на сервере), обложка,
 * аудио-приложения (mp3) для сохранённой статьи.
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/press_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id = intval($_SESSION['user']['id']);
$role    = (string)$_SESSION['user']['role'];

$article_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$art = null;
if ($article_id > 0) {
    $st = $pdo->prepare("SELECT * FROM press_articles WHERE id = ?");
    $st->execute(array($article_id));
    $art = $st->fetch(PDO::FETCH_ASSOC);
    if (!$art) { header('Location: press.php?err=' . rawurlencode('Статья не найдена.')); exit; }
    if (!pm5_press_can_edit($art, $user_id, $role)) {
        header('Location: press_article.php?id=' . $article_id . '&err=' . rawurlencode('Можно редактировать только свои статьи.')); exit;
    }
}

$cats = pm5_press_categories($pdo);
$tags_str = $art ? implode(', ', pm5_press_article_tags($pdo, $article_id)) : '';
$audio = $art ? pm5_press_article_audio($pdo, $article_id) : array();

$flash_ok  = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$flash_err = isset($_GET['err']) ? trim($_GET['err']) : '';

function pe_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $art ? 'Редактирование статьи' : 'Новая статья'; ?> — Пресса PM5</title>
<link rel="stylesheet" href="css/press.css?v=<?php echo @filemtime(__DIR__ . '/css/press.css'); ?>">
<script src="https://cdn.jsdelivr.net/npm/tinymce@6.8.3/tinymce.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/tinymce-i18n@23.10.9/langs6/ru.min.js"></script>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="pr-wrap pr-narrow">
  <a class="pr-back" href="<?php echo $art ? 'press_article.php?id=' . (int)$art['id'] : 'press.php'; ?>"><i class="fa-solid fa-arrow-left"></i> <?php echo $art ? 'К статье' : 'Пресса'; ?></a>

  <div class="pr-h" style="margin-top:10px;">
    <div class="pr-title"><span class="ic"><i class="fa-solid fa-pen-nib"></i></span><?php echo $art ? 'Редактирование статьи' : 'Новая статья'; ?></div>
  </div>

  <?php if ($flash_ok): ?><div class="pr-flash ok"><?php echo pe_h($flash_ok); ?></div><?php endif; ?>
  <?php if ($flash_err): ?><div class="pr-flash err"><?php echo pe_h($flash_err); ?></div><?php endif; ?>

  <form class="pr-editor" method="post" action="press_action.php" enctype="multipart/form-data">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="article_id" value="<?php echo $art ? (int)$art['id'] : 0; ?>">

    <label class="pr-lbl">Заголовок</label>
    <input class="pr-input" type="text" name="title" maxlength="200" required
           value="<?php echo $art ? pe_h($art['title']) : ''; ?>" placeholder="Заголовок статьи">

    <div class="pr-editor-row">
      <div>
        <label class="pr-lbl">Рубрика</label>
        <select class="pr-input" name="category_id">
          <option value="0">— без рубрики —</option>
          <?php foreach ($cats as $c): ?>
            <option value="<?php echo (int)$c['id']; ?>"<?php if ($art && (int)$art['category_id'] === (int)$c['id']) echo ' selected'; ?>><?php echo pe_h($c['name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="pr-lbl">Теги (через запятую, до 8)</label>
        <input class="pr-input" type="text" name="tags" value="<?php echo pe_h($tags_str); ?>" placeholder="дерби, сезон 3, интервью">
      </div>
      <div>
        <label class="pr-lbl">Обложка (JPG/PNG, до 4 МБ)<?php if ($art && $art['cover_path']) echo ' — заменить'; ?></label>
        <input class="pr-input" type="file" name="cover" accept="image/*">
      </div>
    </div>

    <label class="pr-lbl">Текст статьи</label>
    <textarea id="pr-body" name="body"><?php echo $art ? pe_h($art['body_html']) : ''; ?></textarea>
    <div class="pr-note" style="margin-top:6px;">Картинки перетаскивайте прямо в текст (загрузятся на сервер).
      Видео — кнопка «Медиа»: вставьте ссылку YouTube / VK / Rutube.</div>

    <div class="pr-editor-actions">
      <button type="submit" class="pr-btn accent big"><i class="fa-solid fa-floppy-disk"></i> <?php echo $art ? 'Сохранить изменения' : 'Опубликовать'; ?></button>
    </div>
  </form>

  <?php if ($art): ?>
  <div class="pr-sec">Аудио-приложения (MP3, до <?php echo round(PM5_PRESS_AUDIO_MAX_BYTES/1048576); ?> МБ, максимум <?php echo PM5_PRESS_MAX_AUDIO; ?>)</div>
  <?php if (!empty($audio)): ?>
    <div class="pr-audio-list">
      <?php foreach ($audio as $m): ?>
      <div class="pr-audio">
        <audio controls preload="none" src="<?php echo pe_h($m['file_path']); ?>"></audio>
        <span class="nm"><?php echo pe_h($m['orig_name'] !== null && $m['orig_name'] !== '' ? $m['orig_name'] : basename($m['file_path'])); ?></span>
        <form class="pr-inline" method="post" action="press_action.php" onsubmit="return confirm('Удалить аудио?');">
          <input type="hidden" name="action" value="delete_audio">
          <input type="hidden" name="media_id" value="<?php echo (int)$m['id']; ?>">
          <button type="submit" class="pr-x" title="Удалить">×</button>
        </form>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <form class="pr-audio-form" method="post" action="press_action.php" enctype="multipart/form-data">
    <input type="hidden" name="action" value="upload_audio">
    <input type="hidden" name="article_id" value="<?php echo (int)$art['id']; ?>">
    <input class="pr-input" type="file" name="audio" accept=".mp3,audio/mpeg" required>
    <button type="submit" class="pr-btn"><i class="fa-solid fa-music"></i> Загрузить аудио</button>
  </form>
  <?php else: ?>
    <div class="pr-note" style="margin-top:18px;">Аудио-приложения можно будет добавить после первого сохранения статьи.</div>
  <?php endif; ?>
</div>

<script>
tinymce.init({
  selector: '#pr-body',
  language: 'ru',
  skin: 'oxide-dark',
  content_css: 'dark',
  height: 560,
  menubar: false,
  plugins: 'lists link image media table code autolink autoresize quickbars',
  toolbar: 'undo redo | blocks | bold italic underline strikethrough | alignleft aligncenter alignright | bullist numlist blockquote hr | link image media table | code',
  quickbars_insert_toolbar: false,
  block_formats: 'Абзац=p; Заголовок=h2; Подзаголовок=h3; Мелкий заголовок=h4',
  images_upload_url: 'press_action.php?action=tinymce_image',
  automatic_uploads: true,
  images_reuse_filename: false,
  paste_data_images: true,
  file_picker_types: 'image',
  relative_urls: false,
  remove_script_host: true,
  convert_urls: true,
  media_alt_source: false,
  media_poster: false,
  media_dimensions: true,
  content_style: 'body{font-family:Outfit,system-ui,sans-serif;font-size:15px;} img{max-width:100%;height:auto;}',
  branding: false,
  promotion: false
});
</script>
</body>
</html>
