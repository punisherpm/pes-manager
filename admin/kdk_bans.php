<?php
/**
 * Админ: дисквалификации решением КДК — «виртуальная красная карточка».
 * Бан игрока на N игровых недель в конкретном турнире (или во всех),
 * с причиной. Вливается в общий расчёт дисквалификаций (блокировка
 * оформления матчей + списки под турами). Статистику карточек НЕ меняет.
 */
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/db.php';
require_once '../includes/disqualification_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

date_default_timezone_set('Europe/Moscow');
$message = '';
$error = '';
$admin_id = intval($_SESSION['user']['id']);

// Активный сезон
$season = $pdo->query("SELECT id, name FROM seasons WHERE status = 'active' ORDER BY start_date DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$season_id = $season ? (int)$season['id'] : 0;

/* ---------- POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $season_id > 0) {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'create') {
            $player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;
            $comp_id   = isset($_POST['competition_id']) ? intval($_POST['competition_id']) : 0; // 0 = все турниры
            $week_from = isset($_POST['week_from']) ? intval($_POST['week_from']) : 0;
            $weeks     = max(1, min(20, isset($_POST['weeks']) ? intval($_POST['weeks']) : 1));
            $reason    = trim(isset($_POST['reason']) ? $_POST['reason'] : '');
            $reason    = mb_substr($reason, 0, 255, 'UTF-8');

            if ($player_id <= 0) throw new Exception('Выберите игрока.');
            if ($week_from <= 0) throw new Exception('Выберите неделю начала бана.');
            if ($reason === '') throw new Exception('Укажите причину (решение КДК).');

            $ps = $pdo->prepare("SELECT name FROM players WHERE id = ?");
            $ps->execute(array($player_id));
            $pname = $ps->fetchColumn();
            if (!$pname) throw new Exception('Игрок не найден.');

            if ($comp_id > 0) {
                $cs = $pdo->prepare("SELECT id FROM competitions WHERE id = ? AND season_id = ?");
                $cs->execute(array($comp_id, $season_id));
                if (!$cs->fetchColumn()) throw new Exception('Турнир не из активного сезона.');
            }
            $ws = $pdo->prepare("SELECT COUNT(*) FROM season_weeks WHERE season_id = ? AND week_number = ?");
            $ws->execute(array($season_id, $week_from));
            if (!(int)$ws->fetchColumn()) throw new Exception('Такой игровой недели нет в сезоне.');

            $ins = $pdo->prepare("INSERT INTO kdk_bans (season_id, player_id, competition_id, week_from, weeks, reason, created_by, created_at)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            $ins->execute(array($season_id, $player_id, $comp_id > 0 ? $comp_id : null, $week_from, $weeks, $reason, $admin_id));
            $message = 'Дисквалификация выдана: ' . admin_h($pname) . ', с недели ' . $week_from
                     . ' на ' . $weeks . ' нед.';
        } elseif ($action === 'revoke') {
            $ban_id = isset($_POST['ban_id']) ? intval($_POST['ban_id']) : 0;
            $up = $pdo->prepare("UPDATE kdk_bans SET revoked = 1, revoked_by = ?, revoked_at = NOW() WHERE id = ? AND revoked = 0");
            $up->execute(array($admin_id, $ban_id));
            $message = $up->rowCount() ? 'Дисквалификация снята.' : 'Запись не найдена или уже снята.';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

/* ---------- Данные для формы ---------- */
$comps = array();
$weeks_list = array();
$players = array();
$bans = array();
if ($season_id > 0) {
    $st = $pdo->prepare("SELECT id, name FROM competitions WHERE season_id = ? ORDER BY name");
    $st->execute(array($season_id));
    $comps = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("SELECT week_number, date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number");
    $st->execute(array($season_id));
    $weeks_list = $st->fetchAll(PDO::FETCH_ASSOC);

    $players = $pdo->query("SELECT p.id, p.name, c.name AS club_name FROM players p
                            JOIN clubs c ON c.id = p.club_id ORDER BY c.name, p.name")->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("SELECT k.*, p.name AS player_name, c.name AS comp_name,
                                u.username AS created_by_name, ru.username AS revoked_by_name
                         FROM kdk_bans k
                         JOIN players p ON p.id = k.player_id
                         LEFT JOIN competitions c ON c.id = k.competition_id
                         LEFT JOIN users u ON u.id = k.created_by
                         LEFT JOIN users ru ON ru.id = k.revoked_by
                         WHERE k.season_id = ?
                         ORDER BY k.revoked, k.id DESC");
    $st->execute(array($season_id));
    $bans = $st->fetchAll(PDO::FETCH_ASSOC);
}

// Неделя по умолчанию — ближайшая, которая ещё не началась (или текущая)
$today = date('Y-m-d');
$default_week = 0;
foreach ($weeks_list as $w) {
    if ($w['date_to'] >= $today) { $default_week = (int)$w['week_number']; break; }
}

admin_page_start('Дисквалификации (КДК)', 'Ручная дисквалификация игрока — «красная карточка» решением КДК');
?>

<?php if ($message): ?><div class="notice notice-success"><?php echo $message; ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

<?php if ($season_id <= 0): ?>
  <div class="panel">Нет активного сезона.</div>
<?php else: ?>

<div class="panel">
  <h3>Выдать дисквалификацию — сезон «<?php echo admin_h($season['name']); ?>»</h3>
  <form method="post" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:12px; align-items:end;">
    <input type="hidden" name="action" value="create">
    <label>Игрок
      <select name="player_id" required style="width:100%;">
        <option value="">— выберите игрока —</option>
        <?php
          $cur_club = null;
          foreach ($players as $p) {
              if ($p['club_name'] !== $cur_club) {
                  if ($cur_club !== null) echo '</optgroup>';
                  echo '<optgroup label="' . admin_h($p['club_name']) . '">';
                  $cur_club = $p['club_name'];
              }
              echo '<option value="' . (int)$p['id'] . '">' . admin_h($p['name']) . '</option>';
          }
          if ($cur_club !== null) echo '</optgroup>';
        ?>
      </select>
    </label>
    <label>Турнир
      <select name="competition_id" style="width:100%;">
        <option value="0">Все турниры сезона</option>
        <?php foreach ($comps as $c): ?>
          <option value="<?php echo (int)$c['id']; ?>"><?php echo admin_h($c['name']); ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>С недели
      <select name="week_from" required style="width:100%;">
        <?php foreach ($weeks_list as $w): ?>
          <option value="<?php echo (int)$w['week_number']; ?>"<?php if ((int)$w['week_number'] === $default_week) echo ' selected'; ?>>
            Неделя <?php echo (int)$w['week_number']; ?> (<?php echo date('d.m', strtotime($w['date_from'])); ?>–<?php echo date('d.m', strtotime($w['date_to'])); ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Недель бана
      <input type="number" name="weeks" min="1" max="20" value="1" required style="width:100%;">
    </label>
    <label style="grid-column:1/-1;">Причина (решение КДК)
      <input type="text" name="reason" maxlength="255" required style="width:100%;" placeholder="Например: оскорбление соперника в чате, протокол КДК №12">
    </label>
    <div><button type="submit" class="btn btn-primary"><i class="fa-solid fa-gavel"></i> Выдать дисквалификацию</button></div>
  </form>
  <p class="muted" style="margin-bottom:0;">
    Семантика — как у красной карточки: бан действует указанные игровые недели в выбранном турнире
    (или во всех), игрок попадает в списки дисквалифицированных под турами, оформление матча с ним
    блокируется. Статистику карточек запись НЕ меняет. В двухматчевых противостояниях действует
    стандартное правило пар (пропускается первый матч пары).
  </p>
</div>

<div class="panel">
  <h3>Дисквалификации сезона</h3>
  <?php if (empty($bans)): ?>
    <p class="muted">Записей нет.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>#</th><th>Игрок</th><th>Турнир</th><th>Недели</th><th>Причина</th><th>Кто выдал</th><th>Когда</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($bans as $b): ?>
      <tr<?php if ($b['revoked']) echo ' style="opacity:.55;"'; ?>>
        <td><?php echo (int)$b['id']; ?></td>
        <td><?php echo admin_h($b['player_name']); ?></td>
        <td><?php echo $b['comp_name'] !== null ? admin_h($b['comp_name']) : '<i>все турниры</i>'; ?></td>
        <td><?php echo (int)$b['week_from']; ?><?php if ((int)$b['weeks'] > 1) echo '–' . ((int)$b['week_from'] + (int)$b['weeks'] - 1); ?>
            (<?php echo (int)$b['weeks']; ?> нед.)</td>
        <td><?php echo admin_h($b['reason']); ?></td>
        <td><?php echo admin_h($b['created_by_name'] !== null ? $b['created_by_name'] : '—'); ?></td>
        <td><?php echo admin_h(date('d.m.Y H:i', strtotime($b['created_at']))); ?></td>
        <td>
          <?php if ($b['revoked']): ?>
            <span class="muted">снята<?php if ($b['revoked_by_name'] !== null) echo ' — ' . admin_h($b['revoked_by_name']); ?></span>
          <?php else: ?>
            <form method="post" class="inline-form" onsubmit="return confirm('Снять дисквалификацию?');">
              <input type="hidden" name="action" value="revoke">
              <input type="hidden" name="ban_id" value="<?php echo (int)$b['id']; ?>">
              <button type="submit" class="btn btn-danger" style="padding:5px 10px;">Снять</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php endif; ?>

<?php admin_page_end(); ?>
