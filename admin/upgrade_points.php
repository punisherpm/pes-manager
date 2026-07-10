<?php
/**
 * Админка: очки прокачек.
 *  - Авто-начисление за сезон (dry-run + commit) — pm5_upg_calc_season.
 *  - Ручное начисление/правка очков клубу или игроку.
 *  - Лог прокачек с откатом.
 */
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/upgrade_helpers.php';
require_once '../includes/upgrade_points_calc.php';
require_once '_layout.php';

if (!admin_is_allowed()) { die('Доступ запрещён'); }

$admin_id = intval($_SESSION['user']['id']);
$message = ''; $error = '';
$dry = null;

// Сезоны
$seasons = $pdo->query("SELECT id, name, status FROM seasons ORDER BY start_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$active_season = pm5_upg_active_season_id($pdo);
$season_id = isset($_GET['season_id']) ? intval($_GET['season_id']) : $active_season;
if ($season_id <= 0 && !empty($seasons)) $season_id = (int)$seasons[0]['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $season_id = isset($_POST['season_id']) ? intval($_POST['season_id']) : $season_id;
    try {
        if ($action === 'recalc_dry') {
            $dry = pm5_upg_calc_season($pdo, $season_id, false, $admin_id);
            $message = 'Предпросмотр расчёта (ничего не записано).';
        } elseif ($action === 'recalc_commit') {
            $force = !empty($_POST['force']);
            $res = pm5_upg_calc_season($pdo, $season_id, true, $admin_id, $force);
            if (!empty($res['ok'])) {
                $message = 'Очки начислены: записей в журнале — ' . (int)$res['ledger_rows']
                    . '. Прежние авто-начисления сезона перезаписаны.';
                $dry = $res;
            } else {
                $error = 'Ошибка расчёта: ' . (isset($res['error']) ? $res['error'] : 'неизвестно');
            }
        } elseif ($action === 'grant') {
            $stype = ($_POST['subject_type'] === 'club') ? 'club' : 'player';
            $sid   = intval($_POST['subject_id']);
            $delta = intval($_POST['delta']);
            $reason = trim((string)$_POST['reason']);
            if ($sid <= 0 || $delta === 0) throw new Exception('Укажите ID субъекта и ненулевое количество.');
            if ($reason === '') $reason = 'Ручная правка администратора';
            pm5_upg_grant($pdo, $stype, $sid, $season_id, $delta, $reason, 'admin', $admin_id, 'manual', null);
            $message = 'Начислено ' . $delta . ' очк. (' . $stype . ' #' . $sid . ').';
        } elseif ($action === 'revert') {
            $log_id = intval($_POST['log_id']);
            $res = pm5_upg_revert_log($pdo, $log_id, $admin_id);
            if ($res['ok']) $message = 'Прокачка #' . $log_id . ' отменена, очки возвращены.';
            else $error = $res['error'];
        } elseif ($action === 'burn') {
            $burned = pm5_upg_burn_season($pdo, $season_id, $admin_id);
            if ($burned < 0) $error = 'Ошибка сжигания очков.';
            else $message = 'Сожжены неиспользованные очки у ' . $burned . ' субъектов сезона.';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Данные для отображения
$club_pools = array();
if ($season_id > 0) {
    $cp = $pdo->prepare("
        SELECT l.subject_id AS club_id, c.name AS club_name, SUM(l.delta) AS pool
        FROM upgrade_point_ledger l
        LEFT JOIN clubs c ON c.id = l.subject_id
        WHERE l.season_id = ? AND l.subject_type = 'club'
        GROUP BY l.subject_id, c.name
        HAVING pool <> 0
        ORDER BY pool DESC");
    $cp->execute(array($season_id));
    $club_pools = $cp->fetchAll(PDO::FETCH_ASSOC);
}

// Последние прокачки (журнал)
$logs = array();
if ($season_id > 0) {
    $lg = $pdo->prepare("
        SELECT ul.*, p.name AS player_name
        FROM upgrade_log ul
        LEFT JOIN players p ON p.id = ul.player_id
        WHERE ul.season_id = ?
        ORDER BY ul.id DESC LIMIT 60");
    $lg->execute(array($season_id));
    $logs = $lg->fetchAll(PDO::FETCH_ASSOC);
}

admin_page_start('Очки прокачек', 'Авто-начисление из матч-центра, ручная правка и откат прокачек');
?>

<?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

<div class="panel">
  <h3>Сезон</h3>
  <form method="get" style="display:flex; gap:10px; align-items:flex-end; max-width:420px;">
    <div style="flex:1;">
      <label>Выбор сезона</label>
      <select name="season_id" onchange="this.form.submit()">
        <?php foreach ($seasons as $s): ?>
          <option value="<?php echo (int)$s['id']; ?>" <?php echo ((int)$s['id'] === $season_id ? 'selected' : ''); ?>>
            <?php echo admin_h($s['name']); ?> (<?php echo admin_h($s['status']); ?>)<?php echo ((int)$s['id'] === $active_season ? ' — активный' : ''); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>
</div>

<div class="panel">
  <h3>Авто-начисление за сезон</h3>
  <p class="muted">Считает командные очки (места/стадии × коэффициент зарплаты клуба) в пул клубов,
     индивидуальные очки бомбардиров и базовый позиционный надел игрокам. Commit перезаписывает
     прежние авто-начисления сезона (ручные правки/траты не трогаются).</p>
  <div class="actions">
    <form method="post" class="inline-form">
      <input type="hidden" name="action" value="recalc_dry">
      <input type="hidden" name="season_id" value="<?php echo $season_id; ?>">
      <button type="submit" class="btn"><i class="fa-solid fa-eye"></i> Предпросмотр (dry-run)</button>
    </form>
    <form method="post" class="inline-form" onsubmit="return confirm('Начислить очки за сезон? Прежние авто-начисления будут перезаписаны.');">
      <input type="hidden" name="action" value="recalc_commit">
      <input type="hidden" name="season_id" value="<?php echo $season_id; ?>">
      <label style="display:inline-flex; align-items:center; gap:6px; margin:0 10px 0 0; text-transform:none; letter-spacing:0; font-weight:500;">
        <input type="checkbox" name="force" value="1"> Принудительно (если уже были траты)
      </label>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-bolt"></i> Начислить (commit)</button>
    </form>
  </div>

  <?php if ($dry !== null && !empty($dry['ok'])): ?>
    <h4>Результат расчёта<?php echo !empty($dry['committed']) ? ' (записано)' : ' (предпросмотр)'; ?></h4>
    <?php
      $cnt_clubs = 0; foreach ($dry['clubs'] as $d) { if ($d['pool'] > 0) $cnt_clubs++; }
      $cnt_scorer = count($dry['player_scorer']);
      $cnt_base   = count($dry['player_base']);
    ?>
    <p class="muted">Клубов с пулом: <b><?php echo $cnt_clubs; ?></b> ·
       бомбардиров: <b><?php echo $cnt_scorer; ?></b> ·
       базовый надел игрокам: <b><?php echo $cnt_base; ?></b></p>
    <?php if (!empty($dry['clubs'])): ?>
    <table>
      <thead><tr><th>Клуб</th><th>Командные очки</th><th>Коэфф.</th><th>В пул</th></tr></thead>
      <tbody>
      <?php
        // имена клубов
        $club_ids = array_keys($dry['clubs']);
        $names = array();
        if ($club_ids) {
            $in = implode(',', array_map('intval', $club_ids));
            foreach ($pdo->query("SELECT id, name FROM clubs WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $names[(int)$r['id']] = $r['name'];
        }
        foreach ($dry['clubs'] as $cid => $d):
            if ($d['team_points'] <= 0 && $d['pool'] <= 0) continue;
      ?>
        <tr>
          <td><?php echo admin_h(isset($names[$cid]) ? $names[$cid] : ('#'.$cid)); ?></td>
          <td><?php echo (int)$d['team_points']; ?></td>
          <td><?php echo $d['coeff'] > 0 ? ('×' . rtrim(rtrim(number_format($d['coeff'],1,'.',''),'0'),'.')) : '— (запрет)'; ?></td>
          <td><b style="color:var(--accent);font-weight:800"><?php echo (int)$d['pool']; ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="panel">
  <h3>Сгорание очков (конец сезона)</h3>
  <p class="muted">Обнуляет неиспользованные очки игроков и пулы клубов выбранного сезона.
     Выполняется автоматически при закрытии сезона; здесь — ручной запуск. Идемпотентно.</p>
  <form method="post" class="inline-form" onsubmit="return confirm('Сжечь все неиспользованные очки этого сезона? Действие необратимо.');">
    <input type="hidden" name="action" value="burn">
    <input type="hidden" name="season_id" value="<?php echo $season_id; ?>">
    <button type="submit" class="btn btn-danger"><i class="fa-solid fa-fire"></i> Сжечь неиспользованные очки сезона</button>
  </form>
</div>

<div class="panel">
  <h3>Ручное начисление / правка</h3>
  <p class="muted">Можно начислить очки в пул клуба или напрямую игроку. Отрицательное значение — списание.</p>
  <form method="post" class="row" style="align-items:end;">
    <input type="hidden" name="action" value="grant">
    <input type="hidden" name="season_id" value="<?php echo $season_id; ?>">
    <div>
      <label>Кому</label>
      <select name="subject_type">
        <option value="club">Клуб (пул)</option>
        <option value="player">Игрок</option>
      </select>
    </div>
    <div>
      <label>ID субъекта</label>
      <input type="number" name="subject_id" min="1" placeholder="club_id / player_id" required>
    </div>
    <div>
      <label>Очки (± )</label>
      <input type="number" name="delta" value="10" required>
    </div>
    <div>
      <label>Причина</label>
      <input type="text" name="reason" placeholder="комментарий">
    </div>
    <div>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Начислить</button>
    </div>
  </form>
</div>

<div class="panel">
  <h3>Пулы клубов (сезон)</h3>
  <?php if (empty($club_pools)): ?>
    <p class="muted">Нет начислений в пулы клубов за этот сезон.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Клуб</th><th>Пул</th></tr></thead>
    <tbody>
    <?php foreach ($club_pools as $cp): ?>
      <tr><td><?php echo admin_h($cp['club_name'] !== null ? $cp['club_name'] : ('#'.$cp['club_id'])); ?></td>
          <td><b style="color:var(--accent);font-weight:800"><?php echo (int)$cp['pool']; ?></b></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="panel">
  <h3>Журнал прокачек (последние 60)</h3>
  <?php if (empty($logs)): ?>
    <p class="muted">Прокачек пока нет.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>#</th><th>Игрок</th><th>Тип</th><th>Поле</th><th>Было→Стало</th><th>Очки</th><th>Когда</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($logs as $lg): ?>
      <tr style="<?php echo (int)$lg['reverted'] ? 'opacity:.5;' : ''; ?>">
        <td><?php echo (int)$lg['id']; ?></td>
        <td><?php echo admin_h($lg['player_name'] !== null ? $lg['player_name'] : ('#'.$lg['player_id'])); ?></td>
        <td><?php echo admin_h($lg['change_type']); ?></td>
        <td><?php echo admin_h($lg['field_name']); ?></td>
        <td><?php echo admin_h($lg['old_value']); ?> → <?php echo admin_h($lg['new_value']); ?></td>
        <td><?php echo (int)$lg['points_spent']; ?></td>
        <td class="muted"><?php echo admin_h($lg['created_at']); ?></td>
        <td>
          <?php if ((int)$lg['reverted']): ?>
            <span class="muted">отменено</span>
          <?php else: ?>
            <form method="post" class="inline-form" onsubmit="return confirm('Откатить прокачку #<?php echo (int)$lg['id']; ?>? Значение скилла вернётся, очки — игроку.');">
              <input type="hidden" name="action" value="revert">
              <input type="hidden" name="season_id" value="<?php echo $season_id; ?>">
              <input type="hidden" name="log_id" value="<?php echo (int)$lg['id']; ?>">
              <button type="submit" class="btn btn-danger" style="padding:5px 10px;"><i class="fa-solid fa-rotate-left"></i> Откат</button>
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
