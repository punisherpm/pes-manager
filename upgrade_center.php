<?php
/**
 * Центр прокачек — хаб. Статус периода прокачек, пул очков клуба,
 * список игроков клуба с доступными очками, распределение пула на игрока.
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

$win = pm5_upgrade_window();
$flash_ok  = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$flash_err = isset($_GET['err']) ? trim($_GET['err']) : '';

$club_name = '';
$club_pool = 0;
$club_salary_mln = 0.0;
$coeff = 0.0;
$players = array();

if ($club_id > 0 && $season_id > 0) {
    $cs = $pdo->prepare("SELECT name FROM clubs WHERE id = ?");
    $cs->execute(array($club_id));
    $club_name = (string)$cs->fetchColumn();

    $club_pool = pm5_upg_club_pool($pdo, $club_id, $season_id);
    $club_salary_mln = pm5_upg_club_salary_mln($pdo, $club_id);
    $coeff = pm5_upg_salary_coeff($club_salary_mln);

    // Свои игроки: в клубе + возвращающиеся из аренды в ближайшее ТО (минус арендованные сюда).
    $win_scope_all = ($win['scope'] === 'all');
    foreach (pm5_upg_manageable_players($pdo, $club_id) as $p) {
        $pid = (int)$p['id'];
        // Авто-начисление базы — только тем, кого реально можно качать в текущем окне:
        // малое ТО (scope loan_returns) → лишь возвращающиеся из аренды; большое ТО → все.
        // Остальным (напр. свой ≤21 перед малым ТО) — снимаем преждевременно начисленную базу.
        if ($win_scope_all || !empty($p['_returning'])) {
            pm5_upg_ensure_base_allotment($pdo, $p, $season_id);
        } else {
            pm5_upg_clear_unused_auto_base($pdo, $pid, $season_id);
        }
        $granted = pm5_upg_player_granted($pdo, $pid, $season_id);
        $spent = pm5_upg_player_spent($pdo, $pid, $season_id);
        list($elig_ok, $elig_err) = pm5_upg_player_eligibility($pdo, $p, $is_admin);
        $p['available'] = pm5_upg_player_available($pdo, $pid, $season_id);
        $p['reg_used']  = max(0, $spent - $granted['individual']);
        $p['individual']= (int)$granted['individual'];
        $p['elig_ok'] = $elig_ok;
        $p['elig_err']= $elig_err;
        $p['returning'] = !empty($p['_returning']);
        $players[] = $p;
    }
}

function uc_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Центр прокачек — PM5</title>
<link rel="stylesheet" href="css/upgrade-center.css?v=<?php echo @filemtime(__DIR__ . '/css/upgrade-center.css'); ?>">
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="upg-wrap">
  <div class="upg-h">
    <div>
      <div class="upg-title"><span class="ic"><i class="fa-solid fa-dumbbell"></i></span>Центр прокачек</div>
      <div class="upg-sub"><?php echo $club_name ? uc_h($club_name) : 'Без клуба'; ?><?php
        if ($season_id <= 0) echo ' · нет активного сезона'; ?></div>
      <a class="upg-btn" href="upgrade_rules.php" style="display:inline-block;margin-top:10px;text-decoration:none;"><i class="fa-solid fa-book-open"></i> Правила прокачек</a>
    </div>
    <?php
      $win_scope_txt = ($win['to_type'] === 'small')
        ? 'малое ТО — только прокачки вернувшихся из аренды'
        : 'большое ТО — все прокачки';
    ?>
    <?php if ($win['active']): ?>
      <div class="upg-window open"><span class="dot"></span>
        <span>Период прокачек <b>идёт</b> — завершится <b><?php echo date('d.m.Y H:i', $win['close_ts']); ?></b>
        (ТО <?php echo uc_h($win['next']['name']); ?>: <b><?php echo $win_scope_txt; ?></b>)</span></div>
    <?php elseif ($win['next']): ?>
      <div class="upg-window closed"><span class="dot"></span>
        <span>Период прокачек <b>не активен</b>. Начнётся <b><?php echo date('d.m.Y H:i', $win['open_ts']); ?></b>
        (за 72ч до ТО <?php echo uc_h($win['next']['name']); ?> — <?php echo $win_scope_txt; ?>)</span></div>
    <?php else: ?>
      <div class="upg-window closed"><span class="dot"></span>
        <span>Нет предстоящего ТО — период прокачек недоступен.</span></div>
    <?php endif; ?>
  </div>

  <?php if ($flash_ok): ?><div class="upg-flash ok"><?php echo uc_h($flash_ok); ?></div><?php endif; ?>
  <?php if ($flash_err): ?><div class="upg-flash err"><?php echo uc_h($flash_err); ?></div><?php endif; ?>

  <?php if ($club_id <= 0): ?>
    <div class="upg-empty">У вас нет клуба — прокачки недоступны.</div>
  <?php elseif ($season_id <= 0): ?>
    <div class="upg-empty">Нет активного сезона.</div>
  <?php else: ?>

  <div class="upg-cards">
    <div class="upg-card"><div class="k">Пул очков клуба</div><div class="v"><?php echo (int)$club_pool; ?></div></div>
    <div class="upg-card"><div class="k">Зарплата клуба</div><div class="v"><?php echo number_format($club_salary_mln, 1, '.', ' '); ?><small> млн</small></div></div>
    <div class="upg-card"><div class="k">Коэффициент</div><div class="v"><?php echo $coeff > 0 ? ('×' . rtrim(rtrim(number_format($coeff,1,'.',''),'0'),'.')) : '—'; ?></div></div>
    <div class="upg-card"><div class="k">Игроков</div><div class="v"><?php echo count($players); ?></div></div>
  </div>

  <?php if ($coeff <= 0): ?>
    <div class="upg-flash err">Зарплата клуба выше 80 млн — прокачка игроков запрещена регламентом.</div>
  <?php endif; ?>

  <?php // Распределение пула клуба на игрока ?>
  <?php if ($club_pool > 0 && ($win['active'] || $is_admin) && $coeff > 0): ?>
  <form class="upg-distrib" method="post" action="upgrade_action.php">
    <input type="hidden" name="action" value="distribute">
    <span>Распределить из пула:</span>
    <select name="player_id" required>
      <option value="">— игрок 22+ —</option>
      <?php foreach ($players as $p):
          if (!$p['elig_ok'] || (int)$p['age'] <= 21) continue;
          // Малое ТО — только вернувшиеся из аренды
          if ($win['scope'] !== 'all' && empty($p['returning'])) continue;
      ?>
        <option value="<?php echo (int)$p['id']; ?>"><?php echo uc_h($p['name']); ?></option>
      <?php endforeach; ?>
    </select>
    <input type="number" name="amount" min="1" max="<?php echo (int)$club_pool; ?>" value="1" required style="width:90px;">
    <button type="submit" class="upg-btn">Распределить</button>
    <span class="upg-note">доступно <?php echo (int)$club_pool; ?> очк.</span>
  </form>
  <?php endif; ?>

  <?php if (empty($players)): ?>
    <div class="upg-empty">В клубе нет игроков.</div>
  <?php else: ?>
  <table class="upg-table">
    <thead><tr>
      <th>Игрок</th><th>Поз.</th><th class="num">Возраст</th><th class="num">ЗП, млн</th>
      <th class="num">Доступно</th><th class="num">Общие+аренда /50</th><th></th>
    </tr></thead>
    <tbody>
      <?php foreach ($players as $p): ?>
      <tr>
        <td><a class="upg-link" href="upgrade_player.php?id=<?php echo (int)$p['id']; ?>"><?php echo uc_h($p['name']); ?></a>
            <?php if (!empty($p['returning'])): ?><span class="upg-pos" style="margin-left:6px;color:#ffd089;background:rgba(255,196,77,.12);">возвращается из аренды</span><?php endif; ?>
            <?php if (!$p['elig_ok']): ?><div class="upg-bad"><?php echo uc_h($p['elig_err']); ?></div><?php endif; ?></td>
        <td><span class="upg-pos"><?php echo uc_h($p['position']); ?></span></td>
        <td class="num"><?php echo (int)$p['age']; ?></td>
        <td class="num"><?php echo number_format((int)$p['salary'] / 1000000, 1, '.', ' '); ?></td>
        <td class="num upg-pts"><?php echo (int)$p['available']; ?><?php if ($p['individual'] > 0): ?> <span class="upg-note">(+<?php echo (int)$p['individual']; ?> личн.)</span><?php endif; ?></td>
        <td class="num"><?php echo (int)$p['reg_used']; ?> / <?php echo PM5_UPG_MAX_SPENT_PER_PLAYER; ?></td>
        <?php $p_blocked_scope = ($win['scope'] !== 'all' && empty($p['returning'])); ?>
        <td>
          <?php if ($p_blocked_scope): ?>
            <span class="upg-note" title="Полные прокачки — перед большим ТО">только перед большим ТО</span>
          <?php else: ?>
            <a class="upg-link" href="upgrade_player.php?id=<?php echo (int)$p['id']; ?>">Прокачать →</a>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php endif; ?>
</div>
</body>
</html>
