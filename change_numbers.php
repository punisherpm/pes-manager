<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';

require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/time_helpers.php';
require_once 'includes/check_transfer_window.php';

if (!isset($_SESSION['user'])) {
    echo '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>Ошибка</title></head><body>Доступ запрещён.</body></html>';
    exit;
}

$user    = $_SESSION['user'];
$club_id = intval($user['club_id']);
if ($club_id <= 0) {
    pm5_error_page('У вас нет клуба.', 'home.php');
}

pm5_settings_ensure($db);
$is_admin = isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin';

$error = '';
$success = '';
$override_msg = '';

// Админ: установить/снять разовый оверрайд дедлайна смены номеров.
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_override'])) {
    $raw = trim((string)(isset($_POST['override']) ? $_POST['override'] : ''));
    if ($raw === '') {
        pm5_setting_set($db, 'numbers_deadline_override', null);
        $override_msg = 'Оверрайд снят — действует обычный дедлайн (3 суток после ТО).';
    } else {
        $ots = strtotime(str_replace('T', ' ', $raw));
        if ($ots > 0) {
            pm5_setting_set($db, 'numbers_deadline_override', date('Y-m-d H:i:s', $ots));
            $override_msg = 'Дедлайн смены номеров перенесён на ' . date('d.m.Y H:i', $ots) . '.';
        } else {
            $override_msg = 'Некорректная дата оверрайда.';
        }
    }
}

// Последнее закрытое ТО + обычный дедлайн (как в salary_changes.php)
$window = null;
$wres = mysql_query("SELECT id, name, end_time FROM transfer_windows WHERE end_time IS NOT NULL AND end_time <= NOW() ORDER BY end_time DESC LIMIT 1", $db);
if ($wres && mysql_num_rows($wres) > 0) $window = mysql_fetch_assoc($wres);

$end_ts   = $window ? strtotime($window['end_time']) : 0;
$deadline = $end_ts ? (strtotime(date('Y-m-d', $end_ts) . ' 23:59:59') + 3 * 86400) : 0;
$now_ts   = time();

// Оверрайд (только для номеров): если задан и позже обычного — продлевает дедлайн.
$ov_raw = pm5_setting_get($db, 'numbers_deadline_override');
$ov_ts  = $ov_raw ? strtotime($ov_raw) : 0;
$eff_deadline = ($ov_ts > $deadline) ? $ov_ts : $deadline;

// Период: открыт после 23:59 закрытия ТО и до (продлённого) дедлайна.
if (pm5_get_current_window()) {
    $error = 'Смена номеров откроется в 23:59 — после окончательного закрытия ТО.';
} elseif (!$window && $eff_deadline <= 0) {
    $error = 'Нет закрытых трансферных окон.';
} elseif ($now_ts > $eff_deadline) {
    $error = 'Период смены номеров завершён (до ' . pm5_format_dt($eff_deadline, 'd.m.Y H:i', true) . ').';
}

// POST: сохранение номеров всего состава
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['numbers']) && is_array($_POST['numbers']) && !$error) {
    $assign = array();   // player_id => номер|null
    $seen   = array();   // номер => player_id (уникальность в клубе)
    $bad    = '';
    foreach ($_POST['numbers'] as $pid => $val) {
        $pid = intval($pid);
        $val = trim((string)$val);
        if ($val === '' || $val === '0') { $assign[$pid] = null; continue; }
        if (!ctype_digit($val)) { $bad = 'Некорректный номер — допустимо 1–99 или пусто.'; break; }
        $n = intval($val);
        if ($n < 1 || $n > 99) { $bad = 'Номер должен быть от 1 до 99.'; break; }
        if (isset($seen[$n])) { $bad = 'Номер ' . $n . ' назначен двум игрокам — номера в клубе должны быть уникальны.'; break; }
        $seen[$n] = $pid;
        $assign[$pid] = $n;
    }
    if ($bad !== '') {
        $error = $bad;
    } else {
        mysql_query("START TRANSACTION", $db);
        $ok = true;
        foreach ($assign as $pid => $n) {
            $nsql = ($n === null) ? 'NULL' : intval($n);
            if (!mysql_query("UPDATE players SET club_number = $nsql WHERE id = " . intval($pid) . " AND club_id = $club_id", $db)) { $ok = false; break; }
        }
        if ($ok) { mysql_query("COMMIT", $db); $success = 'Номера состава обновлены.'; }
        else     { mysql_query("ROLLBACK", $db); $error = 'Ошибка сохранения: ' . mysql_error($db); }
    }
}

// Состав клуба (физически в клубе: club_id = клуб)
$players = array();
$pres = mysql_query("SELECT id, name, position, age, club_number FROM players WHERE club_id = $club_id ORDER BY (club_number IS NULL OR club_number = 0), club_number, name", $db);
if ($pres) while ($p = mysql_fetch_assoc($pres)) $players[] = $p;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Смена номеров</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*{ box-sizing:border-box; }
body{ margin:0; min-height:100vh; font-family:var(--font-display); font-size:105%; color:var(--text-main);
  background: radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
              radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
              linear-gradient(180deg, var(--bg0), var(--bg1)); padding:24px; }
.container{ max-width:760px; margin:0 auto; padding:22px; border-radius:18px;
  background:linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border:1px solid var(--stroke); box-shadow:var(--shadow); }
.topbar{ display:flex; align-items:flex-start; justify-content:space-between; gap:16px; padding:4px 2px 18px; border-bottom:1px solid rgba(22,32,51,.9); }
h1{ margin:0; font-size:18px; font-weight:800; }
.sub{ margin:6px 0 0; color:rgba(143,163,199,.85); font-size:12.5px; }
.msg-error{ margin:14px 0; padding:12px 14px; border-radius:12px; background:rgba(255,77,109,.1); border:1px solid rgba(255,77,109,.3); color:rgba(255,77,109,.95); font-size:13px; font-weight:600; }
.msg-success{ margin:14px 0; padding:12px 14px; border-radius:12px; background:rgba(182,255,59,.08); border:1px solid rgba(182,255,59,.25); color:rgba(182,255,59,.95); font-size:13px; font-weight:600; }
.table-wrap{ overflow:auto; border-radius:14px; border:1px solid rgba(22,32,51,.9); background:rgba(7,10,15,.28); margin-top:14px; }
table{ width:100%; border-collapse:collapse; min-width:480px; }
th,td{ padding:11px 12px; text-align:left; font-size:13.5px; border-bottom:1px solid rgba(22,32,51,.75); }
th{ background:rgba(10,16,28,.92); color:rgba(143,163,199,.92); font-weight:800; }
td.num-cell{ width:120px; text-align:center; }
a.pl{ color:rgba(234,241,255,.92); text-decoration:none; border-bottom:1px solid rgba(182,255,59,0); }
a.pl:hover{ border-bottom-color:rgba(182,255,59,.45); }
.num-input{ width:74px; padding:8px; border-radius:10px; border:1px solid var(--stroke); background:rgba(5,10,18,.55); color:var(--text); font-size:14px; font-weight:800; text-align:center; outline:none; font-family:var(--font-mono); }
.num-input:focus{ border-color:rgba(182,255,59,.6); box-shadow:0 0 0 3px rgba(182,255,59,.15); }
.bar{ display:flex; gap:10px; align-items:center; margin-top:16px; }
.btn{ appearance:none; border:none; cursor:pointer; padding:10px 18px; border-radius:12px; font-weight:800; font-size:13px; color:rgba(234,241,255,.95); background:rgba(5,10,18,.35); border:1px solid rgba(22,32,51,.9); text-decoration:none; }
.btn-primary{ border:1px solid rgba(182,255,59,.40); background:linear-gradient(180deg, rgba(182,255,59,.22), rgba(182,255,59,.12)); }
.pos{ font-size:11px; color:rgba(143,163,199,.8); }
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="container">
  <div class="topbar">
    <div>
      <h1><i class="fa-solid fa-hashtag" style="color:var(--lime);margin-right:6px;"></i>Смена номеров</h1>
      <?php if ($window): ?>
      <p class="sub">После ТО «<?php echo htmlspecialchars($window['name']); ?>» &middot; до <?php echo htmlspecialchars(pm5_format_dt($eff_deadline, 'd.m.Y H:i', true)); ?><?php echo ($ov_ts > $deadline) ? ' <span style="color:rgba(255,184,77,.9)">(продлён)</span>' : ''; ?>. Менять можно хоть весь состав, номер 1–99, уникальный в клубе.</p>
      <?php endif; ?>
    </div>
    <a class="btn" href="dashboard.php"><i class="fa-solid fa-arrow-left"></i> Назад</a>
  </div>

  <?php if ($error): ?>
    <div class="msg-error"><i class="fa-solid fa-circle-exclamation" style="margin-right:6px;"></i><?php echo $error; ?></div>
  <?php endif; ?>
  <?php if ($success): ?>
    <div class="msg-success"><i class="fa-solid fa-circle-check" style="margin-right:6px;"></i><?php echo $success; ?></div>
  <?php endif; ?>
  <?php if ($override_msg): ?>
    <div class="msg-success" style="background:rgba(255,184,77,.08);border-color:rgba(255,184,77,.25);color:rgba(255,184,77,.95);"><i class="fa-solid fa-clock" style="margin-right:6px;"></i><?php echo htmlspecialchars($override_msg); ?></div>
  <?php endif; ?>

  <?php if ($is_admin): ?>
    <form method="post" style="margin:14px 0; padding:12px 14px; border-radius:12px; border:1px dashed rgba(255,184,77,.3); background:rgba(255,184,77,.04);">
      <div style="font-size:12px; color:rgba(143,163,199,.9); margin-bottom:8px;"><i class="fa-solid fa-user-shield" style="margin-right:5px;color:rgba(255,184,77,.9);"></i><b>Админ:</b> разовый перенос дедлайна смены номеров (не трогает ТО, зарплаты и увольнения).</div>
      <input type="hidden" name="set_override" value="1">
      <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
        <input type="datetime-local" name="override" class="num-input" style="width:auto; font-family:var(--font-display); font-weight:600;"
               value="<?php echo $ov_ts > 0 ? date('Y-m-d\TH:i', $ov_ts) : ''; ?>">
        <button class="btn btn-primary" type="submit">Перенести</button>
        <button class="btn" type="submit" onclick="this.form.override.value='';">Снять оверрайд</button>
      </div>
    </form>
  <?php endif; ?>

  <?php if (!$error && !empty($players)): ?>
  <form method="post">
    <div class="table-wrap">
      <table>
        <thead><tr><th>Игрок</th><th>Позиция</th><th class="num-cell">Номер</th></tr></thead>
        <tbody>
        <?php foreach ($players as $p): $pid = intval($p['id']); ?>
          <tr>
            <td><a class="pl" href="player.php?id=<?php echo $pid; ?>"><?php echo htmlspecialchars($p['name']); ?></a> <span class="pos"><?php echo intval($p['age']); ?> лет</span></td>
            <td class="pos"><?php echo htmlspecialchars(pm5_display_position($p['position'])); ?></td>
            <td class="num-cell">
              <input class="num-input" type="number" min="1" max="99" name="numbers[<?php echo $pid; ?>]"
                     value="<?php echo intval($p['club_number']) > 0 ? intval($p['club_number']) : ''; ?>" placeholder="—">
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="bar">
      <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Сохранить номера</button>
      <span class="pos">Пусто = без номера.</span>
    </div>
  </form>
  <?php elseif (!$error): ?>
    <p class="sub" style="margin-top:16px;">В клубе нет игроков.</p>
  <?php endif; ?>
</div>
</body>
</html>
