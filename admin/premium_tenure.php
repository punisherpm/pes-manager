<?php
require_once '../includes/auth.php';        // $pdo
require_once '../includes/db_old.php';       // $db (mysql_*)
require_once '_layout.php';

if (!admin_is_allowed()) { die('Доступ запрещён'); }
date_default_timezone_set('Europe/Moscow');

mysql_query("CREATE TABLE IF NOT EXISTS club_manager_tenure (
  club_id INT NOT NULL, user_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
  last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);

$message = ''; $error = '';

// активный сезон — для отметки last_counted_season_id (чтобы новый сезон инкрементил один раз)
$as_res = mysql_query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC LIMIT 1", $db);
$active_season_id = ($as_res && mysql_num_rows($as_res)) ? (int)mysql_result($as_res, 0) : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tenure']) && is_array($_POST['tenure'])) {
    $saved = 0;
    foreach ($_POST['tenure'] as $club_id => $val) {
        $club_id = (int)$club_id;
        $cnt = max(1, (int)$val);
        // текущий тренер клуба
        $mres = mysql_query("SELECT id FROM users WHERE club_id = $club_id ORDER BY id LIMIT 1", $db);
        if (!$mres || !mysql_num_rows($mres)) continue;
        $uid = (int)mysql_result($mres, 0);
        $lc = $active_season_id ? $active_season_id : 'NULL';
        mysql_query("INSERT INTO club_manager_tenure (club_id, user_id, seasons_count, last_counted_season_id, updated_at)
                     VALUES ($club_id, $uid, $cnt, $lc, NOW())
                     ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), seasons_count=VALUES(seasons_count),
                                             last_counted_season_id=VALUES(last_counted_season_id), updated_at=NOW()", $db);
        $saved++;
    }
    $message = "Сохранено: $saved клубов.";
}

// клубы с тренерами + текущий стаж
$rows = array();
$q = mysql_query("SELECT c.id, c.name, u.username, t.seasons_count
                  FROM clubs c
                  JOIN users u ON u.club_id = c.id
                  LEFT JOIN club_manager_tenure t ON t.club_id = c.id
                  ORDER BY c.name", $db);
while ($q && ($r = mysql_fetch_assoc($q))) $rows[] = $r;

admin_page_start('Стаж тренеров', 'Сколько сезонов тренер уже в клубе (бонус +5% к игровой премии за сезон). База задаётся вручную, дальше система инкрементит при создании нового сезона.');
?>
<div class="card">
  <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
  <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

  <div class="notice notice-info" style="margin-bottom:12px;">
    Проставь текущий стаж (например, 4 — если тренер в клубе уже 4 сезона до этой системы).
    При создании следующего сезона он автоматически станет 5, а при смене тренера сбросится в 1.
  </div>

  <?php if (!$rows): ?>
    <div style="color:var(--text-muted);">Нет клубов с назначенными тренерами.</div>
  <?php else: ?>
  <form method="post">
    <table style="font-size:13px;">
      <thead><tr><th>Клуб</th><th>Тренер</th><th style="width:120px;">Стаж (сезонов)</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): $cid = (int)$r['id']; $cnt = $r['seasons_count'] !== null ? (int)$r['seasons_count'] : 1; ?>
        <tr>
          <td><strong><?php echo admin_h($r['name']); ?></strong></td>
          <td style="color:var(--text-muted);"><?php echo admin_h($r['username']); ?></td>
          <td><input type="number" name="tenure[<?php echo $cid; ?>]" value="<?php echo $cnt; ?>" min="1" style="width:80px;"></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div class="actions" style="margin-top:12px;"><button class="btn btn-primary" type="submit">Сохранить</button></div>
  </form>
  <?php endif; ?>
</div>
<?php admin_page_end(); ?>
