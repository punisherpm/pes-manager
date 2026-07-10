<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$viewer_id      = intval($_SESSION['user']['id']);
$viewer_club_id = intval($_SESSION['user']['club_id']);
$viewer_role    = $_SESSION['user']['role'];
$is_admin       = ($viewer_role === 'admin');

$club_id = isset($_GET['club_id']) ? intval($_GET['club_id']) : 0;
if ($club_id <= 0) {
    die('<meta charset="UTF-8">Неверный ID клуба.');
}

// Доступ: тренер этого клуба ИЛИ админ
if (!$is_admin && $viewer_club_id !== $club_id) {
    die('<meta charset="UTF-8">Доступ запрещён.');
}

$club_res = mysql_query("SELECT name FROM clubs WHERE id = $club_id LIMIT 1", $db);
if (!$club_res || mysql_num_rows($club_res) === 0) {
    die('<meta charset="UTF-8">Клуб не найден.');
}
$club = mysql_fetch_assoc($club_res);

$history = array();
$history_res = mysql_query("
    SELECT bh.*, u.username
    FROM budget_history bh
    LEFT JOIN users u ON u.id = bh.changed_by
    WHERE bh.club_id = $club_id
    ORDER BY bh.changed_at DESC
", $db);
if ($history_res) {
    while ($row = mysql_fetch_assoc($history_res)) {
        $history[] = $row;
    }
}

// Уникальные типы операций для фильтра
$ref_types = array();
foreach ($history as $row) {
    $rt = $row['reference_type'];
    if (!in_array($rt, $ref_types)) {
        $ref_types[] = $rt;
    }
}

$type_labels = array(
    'manual'       => 'Вручную',
    'admin_edit'   => 'Ред. вручную',
    'draft'        => 'Драфт',
    'auction_bid'  => 'Аукцион (спис.)',
    'auction_refund' => 'Аукцион (возврат)',
    'auction_sale' => 'Продажа',
    'loan_bid'     => 'Аренда (спис.)',
    'loan_refund'  => 'Аренда (возврат)',
    'loan_sale'    => 'Аренда (доход)',
    'buyout'       => 'Выкуп',
    'released'     => 'Уволенный (старт)',
    'admin_cancel' => 'Отмена (адм.)',
);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>История бюджета — <?php echo htmlspecialchars($club['name'], ENT_QUOTES, 'UTF-8'); ?></title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{box-sizing:border-box;}
body{
  margin:0;min-height:100vh;
  font-family:var(--font-display);
  color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%,rgba(182,255,59,.08),transparent 60%),
    radial-gradient(760px 460px at 88% 18%,rgba(0,180,255,.08),transparent 60%),
    radial-gradient(820px 520px at 50% 92%,rgba(182,255,59,.06),transparent 62%),
    linear-gradient(180deg,var(--bg0),var(--bg1));
  padding:24px;
}
.container{
  max-width:1100px;margin:0 auto;padding:22px;
  border-radius:18px;
  background:linear-gradient(180deg,rgba(14,22,37,.86),rgba(10,16,28,.86));
  border:1px solid var(--stroke);
  backdrop-filter:blur(16px);
  box-shadow:var(--shadow);
}
.topbar{
  display:flex;align-items:flex-start;justify-content:space-between;gap:14px;
  padding:4px 2px 16px;border-bottom:1px solid rgba(22,32,51,.9);flex-wrap:wrap;
  margin-bottom:16px;
}
h1{margin:0;font-size:18px;font-weight:800;}
.sub{margin:4px 0 0;color:var(--muted);font-size:13px;}
.btn{
  display:inline-flex;align-items:center;gap:8px;
  padding:9px 13px;border-radius:12px;font-weight:700;font-size:13px;
  color:rgba(234,241,255,.92);
  background:rgba(5,10,18,.35);border:1px solid rgba(22,32,51,.9);
  text-decoration:none;cursor:pointer;transition:.15s ease;
}
.btn:hover{transform:translateY(-1px);border-color:rgba(182,255,59,.28);}
.chips{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;}
.chip{
  padding:6px 12px;border-radius:999px;font-size:12.5px;font-weight:700;cursor:pointer;
  background:rgba(5,10,18,.35);border:1px solid rgba(22,32,51,.9);color:var(--muted);
  transition:.15s ease;user-select:none;
}
.chip:hover{border-color:rgba(182,255,59,.3);}
.chip.active{background:rgba(182,255,59,.12);border-color:rgba(182,255,59,.45);color:var(--lime);}
.table-wrap{overflow:auto;border-radius:14px;border:1px solid rgba(22,32,51,.9);background:rgba(7,10,15,.28);}
table{width:100%;border-collapse:collapse;min-width:680px;}
th,td{padding:11px 10px;text-align:left;font-size:13.5px;border-bottom:1px solid rgba(22,32,51,.75);}
th{position:sticky;top:0;z-index:1;background:rgba(10,16,28,.92);color:rgba(143,163,199,.92);font-weight:800;}
tr:hover td{background:rgba(182,255,59,.03);}
.pos{color:var(--lime);font-weight:800;}
.neg{color:var(--danger);font-weight:800;}
.muted{color:var(--muted);}
.type-chip{
  display:inline-block;padding:3px 8px;border-radius:6px;font-size:11.5px;font-weight:700;
  background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);
}
.empty{padding:24px;text-align:center;color:var(--muted);}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">

  <div class="topbar">
    <div>
      <h1>История бюджета</h1>
      <div class="sub"><?php echo htmlspecialchars($club['name'], ENT_QUOTES, 'UTF-8'); ?></div>
    </div>
    <a class="btn" href="club.php?club_id=<?php echo $club_id; ?>"><i class="fa-solid fa-arrow-left"></i> К клубу</a>
  </div>

  <?php if (!empty($ref_types)): ?>
  <div class="chips" id="filter-chips">
    <span class="chip active" data-type="all" onclick="filterType(this,'all')">Все (<?php echo count($history); ?>)</span>
    <?php foreach ($ref_types as $rt): ?>
      <?php
        $cnt = 0;
        foreach ($history as $h) { if ($h['reference_type'] === $rt) $cnt++; }
        $lbl = isset($type_labels[$rt]) ? $type_labels[$rt] : htmlspecialchars($rt, ENT_QUOTES, 'UTF-8');
      ?>
      <span class="chip" data-type="<?php echo htmlspecialchars($rt, ENT_QUOTES, 'UTF-8'); ?>" onclick="filterType(this,'<?php echo htmlspecialchars($rt, ENT_QUOTES, 'UTF-8'); ?>')"><?php echo $lbl; ?> (<?php echo $cnt; ?>)</span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="table-wrap">
    <table id="history-table">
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
        <?php if (empty($history)): ?>
          <tr><td colspan="6" class="empty">История бюджета пуста</td></tr>
        <?php else: ?>
          <?php foreach ($history as $row): ?>
            <?php
              $delta = intval($row['new_budget']) - intval($row['old_budget']);
              $delta_str = ($delta >= 0 ? '+' : '') . pm5_format_millions($delta) . ' млн';
              $delta_class = $delta >= 0 ? 'pos' : 'neg';
              $rt = $row['reference_type'];
              $rt_label = isset($type_labels[$rt]) ? $type_labels[$rt] : htmlspecialchars($rt, ENT_QUOTES, 'UTF-8');
            ?>
            <tr data-type="<?php echo htmlspecialchars($rt, ENT_QUOTES, 'UTF-8'); ?>">
              <td class="muted" style="white-space:nowrap;"><?php echo htmlspecialchars(pm5_format_dt($row['changed_at'], 'd.m.Y H:i'), ENT_QUOTES, 'UTF-8'); ?></td>
              <td><?php echo htmlspecialchars($row['reason'] !== '' ? $row['reason'] : '—', ENT_QUOTES, 'UTF-8'); ?></td>
              <td><span class="type-chip"><?php echo $rt_label; ?></span></td>
              <td class="<?php echo $delta_class; ?>"><?php echo $delta_str; ?></td>
              <td><?php echo pm5_format_millions($row['new_budget']); ?> млн</td>
              <td class="muted"><?php echo !empty($row['username']) ? htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') : '—'; ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

</div>
<script>
function filterType(chip, type) {
  document.querySelectorAll('#filter-chips .chip').forEach(function(c){ c.classList.remove('active'); });
  chip.classList.add('active');
  document.querySelectorAll('#history-table tbody tr[data-type]').forEach(function(tr){
    tr.style.display = (type === 'all' || tr.dataset.type === type) ? '' : 'none';
  });
}
</script>
</body>
</html>
