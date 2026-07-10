<?php
/**
 * Центр прокачек — рабочая страница игрока. Скиллы, спец-умения (звёзды),
 * кондиции, точность слабой ноги, травма. Каждая операция — отдельная POST-форма
 * в upgrade_action.php; стоимость и доступность считаются на сервере (источник правды).
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/upgrade_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id  = intval($_SESSION['user']['id']);
$club_id  = intval($_SESSION['user']['club_id']);
$role     = (string)$_SESSION['user']['role'];
$is_admin = ($role === 'admin');
$season_id = pm5_upg_active_season_id($pdo);

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) { die('Неверный ID игрока'); }
$player_id = intval($_GET['id']);

$st = $pdo->prepare("SELECT * FROM players WHERE id = ?");
$st->execute(array($player_id));
$player = $st->fetch(PDO::FETCH_ASSOC);
if (!$player) { die('Игрок не найден'); }

// Свой игрок = в клубе ИЛИ отдан в аренду и возвращается в ближайшее ТО.
list($is_owner, $manage_reason, $is_returning) = pm5_upg_can_manage($pdo, $player, $club_id);
$win = pm5_upgrade_window();
// Охват окна: малое ТО (x.5) → только вернувшиеся из аренды; большое ТО (x.0) → все.
$scope_ok = ($win['scope'] === 'all') || $is_returning;

// Авто-начисление базового надела до расчёта очков — только тем, кого можно качать в текущем
// окне (малое ТО → лишь возвращающиеся из аренды). Админ — всегда (минует окно/охват).
// Своим вне охвата (напр. ≤21 перед малым ТО) — снимаем преждевременно начисленную базу.
if ($season_id > 0 && ($is_admin || ($is_owner && $scope_ok))) {
    pm5_upg_ensure_base_allotment($pdo, $player, $season_id);
} elseif ($season_id > 0 && $is_owner && !$scope_ok) {
    pm5_upg_clear_unused_auto_base($pdo, $player_id, $season_id);
}

$granted   = $season_id > 0 ? pm5_upg_player_granted($pdo, $player_id, $season_id) : array('individual'=>0,'regular'=>0);
$available = $season_id > 0 ? pm5_upg_player_available($pdo, $player_id, $season_id) : 0;
$spent     = $season_id > 0 ? pm5_upg_player_spent($pdo, $player_id, $season_id) : 0;
$reg_used  = max(0, $spent - $granted['individual']); // общие+аренда тратятся после индивидуальных
list($elig_ok, $elig_err) = pm5_upg_player_eligibility($pdo, $player, $is_admin);

// Админ прокачивает в любое время (минуя окно 72ч и охват); тренер — только в открытом
// окне и в его охвате (малое ТО → только вернувшиеся из аренды).
$can_act = (($is_admin || ($win['active'] && $scope_ok)) && ($is_owner || $is_admin) && $elig_ok && $season_id > 0);

$age    = (int)$player['age'];
$branch = pm5_upg_age_branch($age);
$posc   = pm5_upg_position_class($player['position']);

// Полная история прокачек игрока (все сезоны, включая отменённые).
// Действующие записи текущего периода можно отменить до дедлайна.
$hs = $pdo->prepare(
    "SELECT ul.*, s.name AS season_name, u.username AS manager_name, ru.username AS reverted_by_name
       FROM upgrade_log ul
       LEFT JOIN seasons s ON s.id = ul.season_id
       LEFT JOIN users u  ON u.id = ul.manager_id
       LEFT JOIN users ru ON ru.id = ul.reverted_by
      WHERE ul.player_id = ?
      ORDER BY ul.id DESC");
$hs->execute(array($player_id));
$my_upgrades = $hs->fetchAll(PDO::FETCH_ASSOC);
// Подписи полей для истории
$upg_labels = array_merge(pm5_upg_skill_fields(), pm5_upg_ability_fields(),
                          pm5_upg_condition_fields(), pm5_upg_weakfoot_fields());
$upg_labels['injury'] = 'Injury Tolerance';

$flash_ok  = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$flash_err = isset($_GET['err']) ? trim($_GET['err']) : '';

function up_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/* Кнопка действия по результату валидации. */
function up_action_btn($pdo, $player, $season_id, $type, $field, $to, $label, $can_act, $cls = '') {
    global $is_admin; // админ обходит лимит зарплаты клуба >80 млн
    $change = array('type'=>$type, 'field'=>$field, 'to'=>$to);
    $v = pm5_upg_validate_change($pdo, $player, $change, $season_id, !empty($is_admin));
    $cost = (int)$v['cost'];
    $enabled = ($can_act && $v['ok']);
    $title = $v['ok'] ? ('Стоимость: ' . $cost . ' очк.') : up_h($v['error']);
    $cost_txt = $v['ok'] ? ('<span class="c">' . $cost . '</span>') : '';
    if ($enabled) {
        $h  = '<form class="upg-inline-form" method="post" action="upgrade_action.php" onsubmit="return confirm(\'Применить прокачку? Спишется ' . $cost . ' очк.\');">';
        $h .= '<input type="hidden" name="action" value="apply">';
        $h .= '<input type="hidden" name="player_id" value="' . (int)$player['id'] . '">';
        $h .= '<input type="hidden" name="type" value="' . up_h($type) . '">';
        $h .= '<input type="hidden" name="field" value="' . up_h($field) . '">';
        $h .= '<input type="hidden" name="to" value="' . up_h($to) . '">';
        $h .= '<button type="submit" class="upg-btn ' . $cls . '" title="' . $title . '">' . up_h($label) . ' ' . $cost_txt . '</button>';
        $h .= '</form>';
        return $h;
    }
    return '<button type="button" class="upg-btn ' . $cls . '" disabled title="' . $title . '">' . up_h($label) . ' ' . $cost_txt . '</button>';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Прокачка — <?php echo up_h($player['name']); ?></title>
<link rel="stylesheet" href="css/upgrade-center.css?v=<?php echo @filemtime(__DIR__ . '/css/upgrade-center.css'); ?>">
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="upg-wrap">
  <a class="upg-back" href="upgrade_center.php">← Центр прокачек</a>

  <div class="upg-player-head" style="margin-top:10px;">
    <div>
      <div class="nm"><?php echo up_h($player['name']); ?></div>
      <div class="meta"><span class="upg-pos"><?php echo up_h($player['position']); ?></span>
        · <?php echo $age; ?> лет · ЗП <?php echo number_format((int)$player['salary']/1000000, 1, '.', ' '); ?> млн
        · ветка <?php echo $branch === 'u21' ? '≤21' : '22+'; ?></div>
    </div>
    <div class="upg-cards" style="margin:0; flex:1; min-width:340px;">
      <div class="upg-card"><div class="k">Доступно к трате</div><div class="v"><?php echo (int)$available; ?></div></div>
      <div class="upg-card"><div class="k">Общие+аренда (лимит 50)</div><div class="v"><?php echo (int)$reg_used; ?><small> / <?php echo PM5_UPG_MAX_SPENT_PER_PLAYER; ?></small></div></div>
      <div class="upg-card"><div class="k">Личные (сверх лимита)</div><div class="v"><?php echo (int)$granted['individual']; ?></div></div>
    </div>
  </div>

  <?php if ($flash_ok): ?><div class="upg-flash ok"><?php echo up_h($flash_ok); ?></div><?php endif; ?>
  <?php if ($flash_err): ?><div class="upg-flash err"><?php echo up_h($flash_err); ?></div><?php endif; ?>

  <?php if (!$elig_ok): ?>
    <div class="upg-flash err"><?php echo up_h($elig_err); ?></div>
  <?php elseif (!$is_owner && !$is_admin): ?>
    <div class="upg-flash err"><?php echo up_h($manage_reason !== '' ? $manage_reason : 'Это не ваш игрок'); ?> — прокачка недоступна (только просмотр).</div>
  <?php elseif ($win['active'] && !$scope_ok && !$is_admin): ?>
    <div class="upg-flash err">Сейчас малое ТО (<?php echo up_h($win['next'] ? $win['next']['name'] : ''); ?>) — доступны только прокачки вернувшихся из аренды. Все прокачки откроются перед большим ТО.</div>
  <?php elseif (!$win['active'] && !$is_admin): ?>
    <div class="upg-flash err">Период прокачек не активен — изменения недоступны.</div>
  <?php elseif (!$win['active'] && $is_admin): ?>
    <div class="upg-flash ok">Период прокачек не активен, но вы администратор — изменения доступны.</div>
  <?php endif; ?>

  <?php
    $skills    = pm5_upg_skill_fields();
    $abilities = pm5_upg_ability_fields();
    $conds     = pm5_upg_condition_fields();
    $weak      = pm5_upg_weakfoot_fields();
    // Начисления сезона: за что выданы личные и общие очки
    $personal_grants = $season_id > 0 ? pm5_upg_player_personal_grants($pdo, $player_id, $season_id) : array();
    $regular_grants  = $season_id > 0 ? pm5_upg_player_regular_grants($pdo, $player_id, $season_id) : array();
  ?>

  <?php if (!empty($personal_grants)): ?>
  <div class="upg-sec">Личные очки — за что выданы</div>
  <div class="upg-personal">
    <?php foreach ($personal_grants as $pg): ?>
      <div class="upg-personal-row">
        <span class="pts">+<?php echo (int)$pg['delta']; ?></span>
        <span class="why"><?php echo up_h($pg['reason'] !== '' ? $pg['reason'] : $pg['ref_type']); ?></span>
        <span class="upg-note"><?php echo up_h(date('d.m.Y', strtotime($pg['created_at']))); ?></span>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!empty($regular_grants)): ?>
  <div class="upg-sec">Общие очки — за что начислены</div>
  <div class="upg-personal">
    <?php foreach ($regular_grants as $rg):
        $rg_why = ($rg['ref_type'] === 'distribute' && $rg['club_name'] !== null)
            ? ('Из пула клуба «' . $rg['club_name'] . '»')
            : ($rg['reason'] !== '' ? $rg['reason'] : $rg['ref_type']);
    ?>
      <div class="upg-personal-row reg">
        <span class="pts">+<?php echo (int)$rg['delta']; ?></span>
        <span class="why"><?php echo up_h($rg_why); ?></span>
        <span class="upg-note"><?php echo up_h(date('d.m.Y', strtotime($rg['created_at']))); ?></span>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="upg-sec">Скиллы</div>
  <div class="upg-grid">
    <?php foreach ($skills as $f => $label):
        $cur = (int)(isset($player[$f]) ? $player[$f] : 0);
        $phys_locked = (pm5_upg_is_physical($f) && $age > PM5_UPG_AGE_PHYSICAL_LOCK);
    ?>
    <div class="upg-skill">
      <div>
        <div class="nm"><?php echo up_h($label); ?></div>
        <?php if ($phys_locked): ?><div class="upg-note">физика 28+: заблокировано</div><?php endif; ?>
      </div>
      <div style="display:flex; align-items:center; gap:8px;">
        <span class="val <?php echo $phys_locked ? 'locked' : ''; ?>"><?php echo $cur; ?></span>
        <?php if (!$phys_locked): ?>
        <div class="upg-acts">
          <?php echo up_action_btn($pdo, $player, $season_id, 'skill', $f, $cur + 1, '+1', $can_act); ?>
          <?php echo up_action_btn($pdo, $player, $season_id, 'skill', $f, $cur + 2, '+2', $can_act); ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="upg-sec">Спец-умения (звёзды)</div>
  <?php
    $on = array();
    foreach ($abilities as $f => $label) { if (!empty($player[$f])) $on[$f] = $label; }
    $star_count = count($on);
  ?>
  <?php if ($on): ?>
  <div class="upg-star-list" style="margin-bottom:14px;">
    <?php foreach ($on as $f => $label): ?>
      <span class="upg-star-on">★ <?php echo up_h($label); ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($branch === 'u21'): ?>
    <div class="upg-note">Игрокам ≤21 нельзя добавлять спец-умения.</div>
  <?php else: ?>
    <div class="upg-note" style="margin-bottom:10px;">Следующая звезда (#<?php echo $star_count + 1; ?>) стоит
      <?php echo pm5_upg_star_cost($star_count); ?> очк. Доступны только умения с выполненными пре-реквизитами:</div>
    <div class="upg-grid">
      <?php
        $any_candidate = false;
        foreach ($abilities as $f => $label):
            if (!empty($player[$f])) continue;            // уже есть
            list($pq_ok, $pq_err) = pm5_upg_star_prereq($player, $f);
            if (!$pq_ok) continue;                         // нет пре-реквизита — не показываем
            $any_candidate = true;
      ?>
      <div class="upg-skill">
        <div class="nm">★ <?php echo up_h($label); ?></div>
        <div class="upg-acts">
          <?php echo up_action_btn($pdo, $player, $season_id, 'star', $f, 1, 'Добавить', $can_act, 'star'); ?>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (!$any_candidate): ?>
        <div class="upg-empty" style="grid-column:1/-1;">Нет умений, доступных к добавлению (не выполнены пре-реквизиты).</div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="upg-sec">Кондиции и слабая нога</div>
  <div class="upg-grid">
    <?php foreach (array_merge($conds, $weak) as $f => $label):
        $cur = (int)(isset($player[$f]) ? $player[$f] : 0);
        $type = isset($conds[$f]) ? 'condition' : 'weak_foot';
    ?>
    <div class="upg-skill">
      <div class="nm"><?php echo up_h($label); ?></div>
      <div style="display:flex; align-items:center; gap:8px;">
        <span class="val"><?php echo $cur; ?></span>
        <div class="upg-acts">
          <?php echo up_action_btn($pdo, $player, $season_id, $type, $f, min(8, $cur + 1), '+1', $can_act); ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="upg-sec">Травмоустойчивость</div>
  <?php $inj = isset($player['injury']) ? strtoupper(trim((string)$player['injury'])) : ''; ?>
  <div class="upg-skill" style="max-width:360px;">
    <div class="nm">Injury Tolerance</div>
    <div style="display:flex; align-items:center; gap:8px;">
      <span class="val"><?php echo up_h($inj !== '' ? $inj : '—'); ?></span>
      <div class="upg-acts">
        <?php if ($inj === 'C'): ?>
          <?php echo up_action_btn($pdo, $player, $season_id, 'injury', 'injury', 'B', '→ B', $can_act); ?>
        <?php elseif ($inj === 'B'): ?>
          <?php echo up_action_btn($pdo, $player, $season_id, 'injury', 'injury', 'A', '→ A', $can_act); ?>
        <?php else: ?>
          <span class="upg-note"><?php echo $inj === 'A' ? 'максимум' : 'недоступно'; ?></span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="upg-sec">История прокачек
    <?php if (!empty($my_upgrades)): ?>
      <button type="button" class="upg-btn upg-hist-toggle" onclick="var b=document.getElementById('upg-hist'); var on=b.style.display==='none'; b.style.display=on?'':'none'; this.innerHTML=on?'Свернуть':'Показать (<?php echo count($my_upgrades); ?>)';">Показать (<?php echo count($my_upgrades); ?>)</button>
    <?php endif; ?>
  </div>
  <?php if (empty($my_upgrades)): ?>
    <div class="upg-empty">Прокачек пока нет.</div>
  <?php else: ?>
    <div id="upg-hist" style="display:none;">
    <?php if ($win['active'] && ($is_owner || $is_admin)): ?>
      <div class="upg-note" style="margin-bottom:10px;">Свои прокачки этого периода можно отменить до дедлайна
        (<?php echo date('d.m.Y H:i', $win['close_ts']); ?>) — очки вернутся, можно перераспределить.</div>
    <?php endif; ?>
    <table class="upg-table">
      <thead><tr><th>Сезон</th><th>Что</th><th>Изменение</th><th class="num">Очки</th><th>Кто</th><th>Когда</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($my_upgrades as $lg):
          $lbl = isset($upg_labels[$lg['field_name']]) ? $upg_labels[$lg['field_name']] : $lg['field_name'];
          $is_rev = !empty($lg['reverted']);
          $this_window = (!$is_rev && (int)$lg['season_id'] === (int)$season_id
                          && strtotime($lg['created_at']) >= (int)$win['open_ts']);
          $editable = !$is_rev && ($is_admin || ($is_owner && $win['active'] && $this_window));
      ?>
        <tr<?php if ($is_rev) echo ' class="upg-tr-rev"'; ?>>
          <td class="upg-note"><?php echo up_h($lg['season_name'] !== null ? $lg['season_name'] : ('#' . $lg['season_id'])); ?></td>
          <td><?php echo up_h($lbl); ?></td>
          <td><span class="chg"><?php echo up_h($lg['old_value']); ?> → <?php echo up_h($lg['new_value']); ?></span></td>
          <td class="num">−<?php echo (int)$lg['points_spent']; ?></td>
          <td class="upg-note"><?php echo up_h($lg['manager_name'] !== null ? $lg['manager_name'] : '—'); ?></td>
          <td class="upg-note"><?php echo up_h($lg['created_at']); ?></td>
          <td>
            <?php if ($is_rev): ?>
              <span class="upg-note" title="<?php echo up_h('Отменена ' . $lg['reverted_at'] . ($lg['reverted_by_name'] !== null ? ' (' . $lg['reverted_by_name'] . ')' : '')); ?>">отменена<?php
                if ($lg['reverted_by_name'] !== null) echo ' — ' . up_h($lg['reverted_by_name']); ?></span>
            <?php elseif ($editable): ?>
              <form class="upg-inline-form" method="post" action="upgrade_action.php" onsubmit="return confirm('Отменить эту прокачку? Значение скилла вернётся, очки — обратно.');">
                <input type="hidden" name="action" value="revert">
                <input type="hidden" name="log_id" value="<?php echo (int)$lg['id']; ?>">
                <button type="submit" class="upg-btn" style="border-color:rgba(255,92,92,.35);background:rgba(255,92,92,.1);color:#ff9a9a;"><i class="fa-solid fa-rotate-left"></i> Отменить</button>
              </form>
            <?php elseif (!$this_window): ?>
              <span class="upg-note">прошлый период</span>
            <?php else: ?>
              <span class="upg-note">—</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>

</div>
</body>
</html>
