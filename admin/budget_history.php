<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/money_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$clubs_res = mysql_query("SELECT id, name FROM clubs WHERE league_id IS NOT NULL ORDER BY name ASC", $db);
$clubs = array();
while ($crow = mysql_fetch_assoc($clubs_res)) {
    $clubs[] = $crow;
}

$selected_club_id = 0;
if (isset($_GET['club_id']) && intval($_GET['club_id']) > 0) {
    $selected_club_id = intval($_GET['club_id']);
} elseif (!empty($clubs)) {
    $selected_club_id = intval($clubs[0]['id']);
}

$selected_club_name = '';
foreach ($clubs as $c) {
    if (intval($c['id']) === $selected_club_id) {
        $selected_club_name = $c['name'];
        break;
    }
}

$filter_type = isset($_GET['ref_type']) ? trim($_GET['ref_type']) : 'all';

$history = array();
if ($selected_club_id > 0) {
    $type_where = '';
    if ($filter_type !== 'all' && $filter_type !== '') {
        $ft_esc = mysql_real_escape_string($filter_type, $db);
        $type_where = "AND bh.reference_type = '$ft_esc'";
    }
    $hist_res = mysql_query("
        SELECT bh.*, u.username
        FROM budget_history bh
        LEFT JOIN users u ON u.id = bh.changed_by
        WHERE bh.club_id = $selected_club_id $type_where
        ORDER BY bh.changed_at DESC
    ", $db);
    if ($hist_res) {
        while ($row = mysql_fetch_assoc($hist_res)) {
            $history[] = $row;
        }
    }
}

// Получить уникальные типы для выбранного клуба
$all_types_res = mysql_query("SELECT DISTINCT reference_type FROM budget_history WHERE club_id = $selected_club_id ORDER BY reference_type", $db);
$all_types = array();
if ($all_types_res) {
    while ($tr = mysql_fetch_assoc($all_types_res)) {
        $all_types[] = $tr['reference_type'];
    }
}

$type_labels = array(
    'manual'         => 'Вручную',
    'admin_edit'     => 'Ред. вручную',
    'draft'          => 'Драфт',
    'auction_bid'    => 'Аукцион (спис.)',
    'auction_refund' => 'Аукцион (возврат)',
    'auction_sale'   => 'Продажа',
    'loan_bid'       => 'Аренда (спис.)',
    'loan_refund'    => 'Аренда (возврат)',
    'loan_sale'      => 'Аренда (доход)',
    'buyout'         => 'Выкуп',
    'admin_cancel'   => 'Отмена (адм.)',
);

admin_page_start('История бюджетов', 'Полная история изменений бюджета клубов');
?>

<section class="panel">
  <form method="get" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px;">
    <label style="margin:0;font-weight:600;">Клуб:</label>
    <select name="club_id" onchange="this.form.submit()" style="width:auto;min-width:220px;">
      <?php foreach ($clubs as $c): ?>
        <option value="<?php echo intval($c['id']); ?>" <?php echo intval($c['id']) === $selected_club_id ? 'selected' : ''; ?>>
          <?php echo admin_h($c['name']); ?>
        </option>
      <?php endforeach; ?>
    </select>
    <?php if ($filter_type !== 'all'): ?>
      <input type="hidden" name="ref_type" value="<?php echo admin_h($filter_type); ?>">
    <?php endif; ?>
  </form>

  <?php if (!empty($all_types)): ?>
  <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
    <a href="?club_id=<?php echo $selected_club_id; ?>" class="chip <?php echo $filter_type === 'all' ? 'active' : ''; ?>" style="text-decoration:none;">Все</a>
    <?php foreach ($all_types as $rt): ?>
      <?php $lbl = isset($type_labels[$rt]) ? $type_labels[$rt] : admin_h($rt); ?>
      <a href="?club_id=<?php echo $selected_club_id; ?>&ref_type=<?php echo urlencode($rt); ?>"
         class="chip <?php echo $filter_type === $rt ? 'active' : ''; ?>"
         style="text-decoration:none;"><?php echo $lbl; ?></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (empty($history)): ?>
    <p style="color:#8FA3C7;">История бюджета пуста.</p>
  <?php else: ?>
    <div style="overflow:auto;">
      <table>
        <thead>
          <tr>
            <th>Дата</th>
            <th>Причина</th>
            <th>Тип</th>
            <th>Изменение</th>
            <th>Баланс после</th>
            <th>Кто</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($history as $row): ?>
            <?php
              $delta = intval($row['new_budget']) - intval($row['old_budget']);
              $delta_fmt = ($delta >= 0 ? '+' : '') . pm5_format_millions($delta) . ' млн';
              $delta_color = $delta >= 0 ? '#B6FF3B' : '#FF4D6D';
              $rt = $row['reference_type'];
              $rt_label = isset($type_labels[$rt]) ? $type_labels[$rt] : admin_h($rt);
            ?>
            <tr>
              <td style="white-space:nowrap;color:#8FA3C7;"><?php echo admin_h($row['changed_at']); ?></td>
              <td><?php echo admin_h($row['reason'] !== '' ? $row['reason'] : '—'); ?></td>
              <td><span style="background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.14);border-radius:6px;padding:2px 7px;font-size:12px;"><?php echo $rt_label; ?></span></td>
              <td style="font-weight:800;color:<?php echo $delta_color; ?>;"><?php echo $delta_fmt; ?></td>
              <td><?php echo pm5_format_millions($row['new_budget']); ?> млн</td>
              <td style="color:#8FA3C7;"><?php echo !empty($row['username']) ? admin_h($row['username']) : '—'; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<style>
.chip{
  padding:6px 12px;border-radius:999px;font-size:12.5px;font-weight:700;cursor:pointer;
  background:rgba(5,10,18,.35);border:1px solid rgba(31,42,64,.9);color:#8FA3C7;
  transition:.15s ease;
}
.chip:hover{border-color:rgba(124,182,255,.35);}
.chip.active{background:rgba(47,112,246,.18);border-color:#75a8ff;color:#dce8ff;}
</style>

<?php admin_page_end(); ?>
