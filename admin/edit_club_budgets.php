<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/budget_helpers.php';
require_once '../includes/money_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['budgets'])) {
    $admin_id = isset($_SESSION['user']['id']) ? intval($_SESSION['user']['id']) : 0;
    foreach ($_POST['budgets'] as $club_id => $budget) {
        $club_id = intval($club_id);
        $budget  = pm5_round_to_half_million(intval($budget));
        $old_res = mysql_query("SELECT budget FROM clubs WHERE id = $club_id LIMIT 1", $db);
        if ($old_res && mysql_num_rows($old_res) > 0) {
            $old_bud = intval(mysql_result($old_res, 0));
            mysql_query("UPDATE clubs SET budget = $budget WHERE id = $club_id", $db);
            if ($old_bud !== $budget) {
                pm5_log_budget($db, $club_id, $old_bud, $budget, $admin_id, 'Ручное редактирование бюджета', 'admin_edit');
            }
        } else {
            mysql_query("UPDATE clubs SET budget = $budget WHERE id = $club_id", $db);
        }
    }
    $message = 'Бюджеты успешно обновлены.';
}

$res = mysql_query('SELECT clubs.id, clubs.name, clubs.budget, leagues.name AS league_name FROM clubs LEFT JOIN leagues ON clubs.league_id = leagues.id ORDER BY leagues.name IS NULL, leagues.name ASC, clubs.name ASC', $db);
$clubs_by_league = array();
while ($row = mysql_fetch_assoc($res)) {
    $league = $row['league_name'] ? $row['league_name'] : 'Без лиги';
    if (!isset($clubs_by_league[$league])) {
        $clubs_by_league[$league] = array();
    }
    $clubs_by_league[$league][] = $row;
}

admin_page_start('Редактирование бюджетов', 'Изменение бюджетов клубов по лигам.');
?>
<style>
.clubs-grid{display:grid;gap:10px;margin-top:10px;}
.club-tile{
  display:flex;flex-direction:column;align-items:center;gap:8px;
  padding:12px 8px;
  background:rgba(255,255,255,0.03);
  border:1px solid rgba(255,255,255,0.06);
  border-radius:10px;
  transition:border-color .2s;
}
.club-tile:hover{border-color:rgba(181,255,59,0.25);}
.club-tile-logo{
  width:56px;height:56px;object-fit:contain;
  background:rgba(0,0,0,0.18);border-radius:8px;
  padding:4px;
}
.club-tile-name{
  font-size:10px;color:var(--text-muted, #8b90a0);
  text-align:center;line-height:1.2;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
  max-width:100%;
}
.club-tile-input{
  width:100%;text-align:center;
  background:rgba(0,0,0,0.25);border:1px solid rgba(255,255,255,0.08);
  color:var(--text-main, #f5f7ff);
  border-radius:6px;padding:6px 4px;
  font-family:var(--font-mono, monospace);font-size:13px;
  outline:none;transition:border-color .2s;
}
.club-tile-input:focus{border-color:var(--accent, #b5ff3b);}
</style>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>

    <div style="margin-bottom:16px;">
        <a class="btn btn-primary" href="salary_deductions.php">💰 Снимки и списание зарплат →</a>
    </div>

    <form method="post">
        <?php foreach ($clubs_by_league as $league_name => $clubs):
            $count = count($clubs);
            $cols = max(1, (int)ceil($count / 2));
        ?>
            <section class="panel" style="margin-bottom:12px;">
                <h3><?php echo admin_h($league_name); ?> <small style="color:var(--text-muted,#8b90a0);font-weight:400;">(<?php echo $count; ?>)</small></h3>
                <div class="clubs-grid" style="grid-template-columns:repeat(<?php echo $cols; ?>, 1fr);">
                    <?php foreach ($clubs as $club):
                        $cid = intval($club['id']);
                        $logo_file = __DIR__ . '/../uploads/logos/' . $cid . '.png';
                        $logo_src = file_exists($logo_file)
                            ? '../uploads/logos/' . $cid . '.png'
                            : '../uploads/logos/default.png';
                    ?>
                        <div class="club-tile">
                            <img class="club-tile-logo" src="<?php echo admin_h($logo_src); ?>" alt="<?php echo admin_h($club['name']); ?>" title="<?php echo admin_h($club['name']); ?>">
                            <input class="club-tile-input" type="number" name="budgets[<?php echo $cid; ?>]" value="<?php echo intval($club['budget']); ?>" title="<?php echo admin_h($club['name']); ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <div class="actions"><button class="btn btn-primary" type="submit">Сохранить изменения</button></div>
    </form>
</section>
<?php admin_page_end(); ?>
