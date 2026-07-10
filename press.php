<?php
/**
 * Пресса — лента статей: карточки с обложками, фильтр по рубрике/тегу,
 * пагинация. Скрытые статьи видят только модераторы/админы (с пометкой).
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

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id = intval($_SESSION['user']['id']);
$role    = (string)$_SESSION['user']['role'];
$is_mod  = pm5_press_is_modadmin($role);

$cat  = isset($_GET['cat']) ? intval($_GET['cat']) : 0;
$tag  = isset($_GET['tag']) ? trim($_GET['tag']) : '';
$page = max(1, isset($_GET['page']) ? intval($_GET['page']) : 1);
$per  = 12;

$flash_ok  = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$flash_err = isset($_GET['err']) ? trim($_GET['err']) : '';

$cats = pm5_press_categories($pdo);

$where = $is_mod ? "1=1" : "a.status = 'published'";
$params = array();
if ($cat > 0) { $where .= " AND a.category_id = ?"; $params[] = $cat; }
if ($tag !== '') {
    $where .= " AND EXISTS (SELECT 1 FROM press_article_tags at JOIN press_tags t ON t.id = at.tag_id
                            WHERE at.article_id = a.id AND t.name = ?)";
    $params[] = $tag;
}

$cnt = $pdo->prepare("SELECT COUNT(*) FROM press_articles a WHERE $where");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
if ($page > $pages) $page = $pages;
$offset = ($page - 1) * $per;

$sql = "SELECT a.*, u.username AS author_name, c.name AS category_name,
          (SELECT COUNT(*) FROM entity_reactions er WHERE er.target_type = 'article' AND er.target_id = a.id) AS likes,
          (SELECT COUNT(*) FROM press_comments pc WHERE pc.article_id = a.id AND pc.deleted = 0) AS comments
        FROM press_articles a
        JOIN users u ON u.id = a.author_id
        LEFT JOIN press_categories c ON c.id = a.category_id
        WHERE $where
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT $per OFFSET $offset";
$st = $pdo->prepare($sql);
$st->execute($params);
$articles = $st->fetchAll(PDO::FETCH_ASSOC);

function pr_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function pr_qs($over) {
    $q = array();
    foreach (array('cat','tag','page') as $k) {
        $v = isset($over[$k]) ? $over[$k] : (isset($_GET[$k]) ? $_GET[$k] : '');
        if ($v !== '' && $v !== 0 && $v !== '0') $q[] = $k . '=' . rawurlencode($v);
    }
    return $q ? ('?' . implode('&', $q)) : '';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Пресса — PM5</title>
<link rel="stylesheet" href="css/press.css?v=<?php echo @filemtime(__DIR__ . '/css/press.css'); ?>">
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="pr-wrap">
  <div class="pr-h">
    <div>
      <div class="pr-title"><span class="ic"><i class="fa-solid fa-newspaper"></i></span>Пресса</div>
      <div class="pr-sub">Статьи, обзоры и творчество тренеров лиги</div>
    </div>
    <a class="pr-btn accent" href="press_edit.php"><i class="fa-solid fa-pen-nib"></i> Написать статью</a>
  </div>

  <?php if ($flash_ok): ?><div class="pr-flash ok"><?php echo pr_h($flash_ok); ?></div><?php endif; ?>
  <?php if ($flash_err): ?><div class="pr-flash err"><?php echo pr_h($flash_err); ?></div><?php endif; ?>

  <div class="pr-filters">
    <a class="pr-chip<?php echo $cat === 0 ? ' on' : ''; ?>" href="press.php">Все рубрики</a>
    <?php foreach ($cats as $c): ?>
      <a class="pr-chip<?php echo $cat === (int)$c['id'] ? ' on' : ''; ?>" href="press.php?cat=<?php echo (int)$c['id']; ?>"><?php echo pr_h($c['name']); ?></a>
    <?php endforeach; ?>
    <?php if ($tag !== ''): ?>
      <span class="pr-chip on">#<?php echo pr_h($tag); ?> <a href="<?php echo pr_h(pr_qs(array('tag'=>'', 'page'=>''))); ?>" style="color:inherit;text-decoration:none;">×</a></span>
    <?php endif; ?>
  </div>

  <?php if (empty($articles)): ?>
    <div class="pr-empty">Статей пока нет — станьте первым автором!</div>
  <?php else: ?>
  <div class="pr-grid">
    <?php foreach ($articles as $a): ?>
    <a class="pr-card<?php echo $a['status'] === 'hidden' ? ' hidden-art' : ''; ?>" href="press_article.php?id=<?php echo (int)$a['id']; ?>">
      <div class="cover">
        <?php if ($a['cover_path']): ?>
          <img src="<?php echo pr_h($a['cover_path']); ?>" alt="" loading="lazy">
        <?php else: ?>
          <div class="ph"><i class="fa-solid fa-newspaper"></i></div>
        <?php endif; ?>
        <?php if ($a['category_name']): ?><span class="cat"><?php echo pr_h($a['category_name']); ?></span><?php endif; ?>
        <?php if ($a['status'] === 'hidden'): ?><span class="cat" style="left:auto;right:10px;background:rgba(255,92,92,.85);">скрыта</span><?php endif; ?>
      </div>
      <div class="body">
        <div class="t"><?php echo pr_h($a['title']); ?></div>
        <div class="meta">
          <span><i class="fa-solid fa-user"></i> <?php echo pr_h($a['author_name']); ?></span>
          <span><i class="fa-regular fa-clock"></i> <?php echo pr_h(pm5_format_dt($a['created_at'], 'd.m.Y')); ?></span>
        </div>
        <div class="stats">
          <span><i class="fa-solid fa-face-smile"></i> <?php echo (int)$a['likes']; ?></span>
          <span><i class="fa-solid fa-comment"></i> <?php echo (int)$a['comments']; ?></span>
          <span><i class="fa-solid fa-eye"></i> <?php echo (int)$a['views']; ?></span>
        </div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>

  <?php if ($pages > 1): ?>
  <div class="pr-pager">
    <?php for ($p = 1; $p <= $pages; $p++): ?>
      <?php if ($p === $page): ?><span class="cur"><?php echo $p; ?></span>
      <?php else: ?><a href="<?php echo pr_h(pr_qs(array('page' => $p))); ?>"><?php echo $p; ?></a><?php endif; ?>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
</body>
</html>
