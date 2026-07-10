<?php
require_once '../includes/auth.php';        // $pdo
require_once '../includes/db_old.php';       // $db (mysql_*)
require_once '_layout.php';

if (!admin_is_allowed()) { die('Доступ запрещён'); }
date_default_timezone_set('Europe/Moscow');

mysql_query("CREATE TABLE IF NOT EXISTS national_team_tenure (
  national_team_id INT NOT NULL, manager_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
  last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (national_team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);

$message = ''; $error = '';

$as_res = mysql_query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC LIMIT 1", $db);
$active_season_id = ($as_res && mysql_num_rows($as_res)) ? (int)mysql_result($as_res, 0) : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tenure']) && is_array($_POST['tenure'])) {
    $saved = 0;
    foreach ($_POST['tenure'] as $nt_id => $val) {
        $nt_id = (int)$nt_id;
        $cnt = max(1, (int)$val);
        $mres = mysql_query("SELECT manager_id FROM national_teams WHERE id = $nt_id AND manager_id IS NOT NULL LIMIT 1", $db);
        if (!$mres || !mysql_num_rows($mres)) continue;
        $mid = (int)mysql_result($mres, 0);
        $lc = $active_season_id ? $active_season_id : 'NULL';
        mysql_query("INSERT INTO national_team_tenure (national_team_id, manager_id, seasons_count, last_counted_season_id, updated_at)
                     VALUES ($nt_id, $mid, $cnt, $lc, NOW())
                     ON DUPLICATE KEY UPDATE manager_id=VALUES(manager_id), seasons_count=VALUES(seasons_count),
                                             last_counted_season_id=VALUES(last_counted_season_id), updated_at=NOW()", $db);
        $saved++;
    }
    $message = "Сохранено: $saved сборных.";
}

$rows = array();
$q = mysql_query("SELECT nt.id, nt.name, u.username, t.seasons_count
                  FROM national_teams nt
                  JOIN users u ON u.id = nt.manager_id
                  LEFT JOIN national_team_tenure t ON t.national_team_id = nt.id
                  ORDER BY nt.name", $db);
while ($q && ($r = mysql_fetch_assoc($q))) $rows[] = $r;

admin_page_start('Стаж в сборных', 'Сколько сезонов тренер уже ведёт сборную (бонус +5% к премии за ЧМ за сезон). База — вручную, дальше система инкрементит при создании сезона.');
?>
<div class="card">
  <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
  <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

  <div class="notice notice-info" style="margin-bottom:12px;">
    По умолчанию у всех стаж 1 (отсчёт с текущего сезона). Каждый следующий сезон — +1; при смене тренера сборной сбрасывается в 1.
  </div>

  <?php if (!$rows): ?>
    <div style="color:var(--text-muted);">Нет сборных с назначенными тренерами.</div>
  <?php else: ?>
  <form method="post">
    <table style="font-size:13px;">
      <thead><tr><th>Сборная</th><th>Тренер</th><th style="width:120px;">Стаж (сезонов)</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): $nid = (int)$r['id']; $cnt = $r['seasons_count'] !== null ? (int)$r['seasons_count'] : 1; ?>
        <tr>
          <td><strong><?php echo admin_h($r['name']); ?></strong></td>
          <td style="color:var(--text-muted);"><?php echo admin_h($r['username']); ?></td>
          <td><input type="number" name="tenure[<?php echo $nid; ?>]" value="<?php echo $cnt; ?>" min="1" style="width:80px;"></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div class="actions" style="margin-top:12px;"><button class="btn btn-primary" type="submit">Сохранить</button></div>
  </form>
  <?php endif; ?>
</div>
<?php admin_page_end(); ?>
