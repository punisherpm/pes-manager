<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/money_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) { die('Доступ запрещён'); }
date_default_timezone_set('Europe/Moscow');

mysql_query("CREATE TABLE IF NOT EXISTS premium_adjustments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT, season_id INT NOT NULL, club_id INT NOT NULL,
  kind VARCHAR(20) NOT NULL, amount INT NOT NULL, comment VARCHAR(255) NOT NULL DEFAULT '',
  created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_season_club (season_id, club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);
@mysql_query("ALTER TABLE premium_adjustments MODIFY kind VARCHAR(20) NOT NULL", $db); // upgrade со старого ENUM

$KIND_LABELS = array('media'=>'Медиа', 'io'=>'ИО', 'bonus'=>'Бонус', 'penalty'=>'Штраф');

$season_id = isset($_GET['season']) ? (int)$_GET['season'] : (isset($_POST['season']) ? (int)$_POST['season'] : 0);
$club_id   = isset($_GET['club'])   ? (int)$_GET['club']   : (isset($_POST['club'])   ? (int)$_POST['club']   : 0);
$admin_id  = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0;
$message = ''; $error = '';

if ($season_id <= 0 || $club_id <= 0) { die('Не указан сезон или клуб.'); }

// проверка: премия сезона уже применена? — тогда правки запрещены
$pa = mysql_query("SELECT status FROM premiums WHERE season_id=$season_id AND club_id=$club_id LIMIT 1", $db);
$is_applied = ($pa && mysql_num_rows($pa)) ? (mysql_result($pa, 0) === 'applied') : false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_applied) {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    if ($action === 'add') {
        $kind = in_array($_POST['kind'], array('media','bonus','penalty'), true) ? $_POST['kind'] : 'bonus';
        $amount = (int)round((float)str_replace(',', '.', $_POST['amount']));
        $comment = mysql_real_escape_string(trim(substr($_POST['comment'], 0, 255)), $db);
        if ($amount <= 0) {
            $error = 'Сумма должна быть больше нуля.';
        } else {
            mysql_query("INSERT INTO premium_adjustments (season_id, club_id, kind, amount, comment, created_by, created_at)
                         VALUES ($season_id, $club_id, '$kind', $amount, '$comment', $admin_id, NOW())", $db);
            $message = 'Добавлено.';
        }
    } elseif ($action === 'delete') {
        $aid = (int)$_POST['adj_id'];
        mysql_query("DELETE FROM premium_adjustments WHERE id=$aid AND season_id=$season_id AND club_id=$club_id", $db);
        $message = 'Удалено.';
    }
}

$club_name = '';
$cn = mysql_query("SELECT name FROM clubs WHERE id=$club_id LIMIT 1", $db);
if ($cn && mysql_num_rows($cn)) $club_name = mysql_result($cn, 0);
$season_name = '';
$sn = mysql_query("SELECT name FROM seasons WHERE id=$season_id LIMIT 1", $db);
if ($sn && mysql_num_rows($sn)) $season_name = mysql_result($sn, 0);

$adjs = array();
$aq = mysql_query("SELECT a.*, u.username FROM premium_adjustments a
                   LEFT JOIN users u ON u.id = a.created_by
                   WHERE a.season_id=$season_id AND a.club_id=$club_id ORDER BY a.created_at", $db);
while ($aq && ($r = mysql_fetch_assoc($aq))) $adjs[] = $r;

admin_page_start('Ручные правки премии', admin_h($club_name) . ' · сезон ' . admin_h($season_name));
?>
<div class="card">
  <p style="margin-top:0;"><a href="premiums.php?season=<?php echo $season_id; ?>">← К таблице премий</a></p>
  <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
  <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>
  <?php if ($is_applied): ?>
    <div class="notice notice-warn">Премия этого клуба за сезон уже применена в бюджет — правки заблокированы.</div>
  <?php else: ?>
  <form method="post" style="margin-bottom:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
    <input type="hidden" name="season" value="<?php echo $season_id; ?>">
    <input type="hidden" name="club" value="<?php echo $club_id; ?>">
    <input type="hidden" name="action" value="add">
    <label>Тип<br>
      <select name="kind">
        <option value="media">Медиа, +</option>
        <option value="bonus">Бонус, +</option>
        <option value="penalty">Штраф, −</option>
      </select>
    </label>
    <label>Сумма (млн)<br><input type="text" name="amount" style="width:90px;" placeholder="напр. 10"></label>
    <label>Комментарий (за что)<br><input type="text" name="comment" style="width:260px;" maxlength="255"></label>
    <button class="btn btn-primary" type="submit">Добавить</button>
  </form>
  <?php endif; ?>

  <?php if (!$adjs): ?>
    <div style="color:var(--text-muted);">Правок пока нет.</div>
  <?php else: ?>
  <table style="font-size:13px;">
    <thead><tr><th>Тип</th><th>Сумма</th><th>Комментарий</th><th>Кто</th><th>Когда</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($adjs as $a): ?>
      <tr>
        <td><?php echo (isset($KIND_LABELS[$a['kind']]) ? $KIND_LABELS[$a['kind']] : admin_h($a['kind'])) . ($a['kind'] === 'penalty' ? ' −' : ' +'); ?></td>
        <td><?php echo (int)$a['amount']; ?> млн</td>
        <td><?php echo admin_h($a['comment']); ?></td>
        <td style="color:var(--text-muted);"><?php echo admin_h($a['username'] ? $a['username'] : '—'); ?></td>
        <td style="color:var(--text-muted);"><?php echo admin_h($a['created_at']); ?></td>
        <td>
          <?php if (!$is_applied): ?>
          <form method="post" onsubmit="return confirm('Удалить правку?');" style="margin:0;">
            <input type="hidden" name="season" value="<?php echo $season_id; ?>">
            <input type="hidden" name="club" value="<?php echo $club_id; ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="adj_id" value="<?php echo (int)$a['id']; ?>">
            <button class="btn" type="submit">Удалить</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php admin_page_end(); ?>
