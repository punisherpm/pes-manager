<?php
// Обновление игроков (тренер): выбор до N игроков в 3-дневном окне после ТО.
// В момент выбора браузер тянет свежие характеристики с Sofifa и сохраняет снимок;
// БД игрока меняется не сейчас, а на дедлайне (cron_apply_player_updates.php).
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/time_helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/player_update_helpers.php';

if (!isset($_SESSION['user'])) {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><meta charset="UTF-8">Доступ запрещён.';
    exit;
}

$user    = $_SESSION['user'];
$user_id = intval($user['id']);
$club_id = intval($user['club_id']);

// ── Окно обновлений (как в salary_changes) ──────────────────────────────────
$pw        = pu_post_window($db);
$now_ts    = time();
$window_id = $pw ? $pw['id'] : 0;
$max_slots = $pw ? $pw['max_slots'] : 0;
$deadline  = $pw ? $pw['deadline'] : 0;

$open_error = '';
if ($club_id <= 0) {
    $open_error = 'У вас нет клуба.';
} elseif (pm5_get_current_window()) {
    $open_error = 'Окно обновлений откроется в 23:59 — после окончательного закрытия ТО.';
} elseif (!$pw) {
    $open_error = 'Нет закрытых трансферных окон.';
} elseif ($now_ts > $deadline) {
    $open_error = 'Окно обновлений завершено. Оно действовало 3 дня после закрытия ТО «' . htmlspecialchars($pw['name']) . '» (до ' . pm5_format_dt($deadline, 'd.m.Y H:i', true) . ').';
}
$window_open = ($open_error === '');

// ── ID арендованных игроков (их обновлять нельзя — это не «ваши» игроки) ─────
$loaned_ids = array();
if ($club_id > 0) {
    $lr = mysql_query("SELECT player_id FROM transfer_loans WHERE borrower_club_id = $club_id AND status = 'active'", $db);
    if ($lr) { while ($row = mysql_fetch_assoc($lr)) { $loaned_ids[] = intval($row['player_id']); } }
}

// ─────────────────────────────────────────────────────────────────────────────
// JSON API: выбор / отмена выбора игрока
// ─────────────────────────────────────────────────────────────────────────────
$api = isset($_GET['api']) ? $_GET['api'] : '';
if ($api !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$window_open) { echo json_encode(array('success' => false, 'error' => 'closed', 'message' => $open_error)); exit; }

    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['player_id'])) { echo json_encode(array('success' => false, 'error' => 'bad_request')); exit; }
    $pid = intval($data['player_id']);
    if ($pid <= 0) { echo json_encode(array('success' => false, 'error' => 'bad_player')); exit; }

    // Игрок должен принадлежать клубу тренера.
    $chk = mysql_query("SELECT id FROM players WHERE id = $pid AND club_id = $club_id LIMIT 1", $db);
    if (!$chk || mysql_num_rows($chk) === 0) { echo json_encode(array('success' => false, 'error' => 'not_your_player')); exit; }
    if (in_array($pid, $loaned_ids)) { echo json_encode(array('success' => false, 'error' => 'loaned')); exit; }

    if ($api === 'unselect') {
        mysql_query("DELETE pus FROM player_update_selections pus
                     JOIN users u ON u.id = pus.user_id
                     WHERE u.club_id = $club_id AND pus.player_id = $pid
                       AND pus.transfer_window_id = $window_id AND pus.applied = 0", $db);
        echo json_encode(array('success' => true, 'action' => 'unselected', 'player_id' => $pid));
        exit;
    }

    if ($api === 'select') {
        $fields = isset($data['fields']) && is_array($data['fields']) ? pu_filter_payload($data['fields']) : array();
        if (empty($fields)) { echo json_encode(array('success' => false, 'error' => 'empty_payload')); exit; }
        $id_sofifa = isset($data['id_sofifa']) ? intval($data['id_sofifa']) : 0;

        // Уже выбран? (повторный выбор = обновить снимок, слот не тратит)
        $sel_q = mysql_query("SELECT pus.id FROM player_update_selections pus
                              JOIN users u ON u.id = pus.user_id
                              WHERE u.club_id = $club_id AND pus.player_id = $pid AND pus.transfer_window_id = $window_id
                              LIMIT 1", $db);
        $already = ($sel_q && mysql_num_rows($sel_q) > 0);

        if (!$already) {
            // Считаем занятые слоты клуба в этом окне (другие игроки).
            $cnt_q = mysql_query("SELECT COUNT(DISTINCT pus.player_id) AS c
                                  FROM player_update_selections pus
                                  JOIN users u ON u.id = pus.user_id
                                  WHERE u.club_id = $club_id AND pus.transfer_window_id = $window_id
                                    AND pus.player_id <> $pid", $db);
            $used_others = ($cnt_q && mysql_num_rows($cnt_q) > 0) ? intval(mysql_result($cnt_q, 0)) : 0;
            if ($used_others >= $max_slots) {
                echo json_encode(array('success' => false, 'error' => 'no_slots', 'message' => 'Все слоты обновлений уже заняты.'));
                exit;
            }
        }

        $payload_json = json_encode($fields);
        $payload_esc  = mysql_real_escape_string($payload_json, $db);
        $sf_sql       = $id_sofifa > 0 ? $id_sofifa : 'NULL';
        // UPSERT по (player_id, transfer_window_id).
        $ok = mysql_query("
            INSERT INTO player_update_selections
                (user_id, player_id, transfer_window_id, id_sofifa, payload, selected_at, applied)
            VALUES ($user_id, $pid, $window_id, $sf_sql, '$payload_esc', NOW(), 0)
            ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id), id_sofifa = VALUES(id_sofifa),
                payload = VALUES(payload), selected_at = NOW(), applied = 0, applied_at = NULL
        ", $db);
        if ($ok) {
            echo json_encode(array('success' => true, 'action' => 'selected', 'player_id' => $pid, 'fields' => count($fields)));
        } else {
            echo json_encode(array('success' => false, 'error' => 'db_error', 'message' => mysql_error($db)));
        }
        exit;
    }

    echo json_encode(array('success' => false, 'error' => 'unknown_api'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// Данные для страницы
// ─────────────────────────────────────────────────────────────────────────────
$selected = array(); // player_id => array(selected_at, id_sofifa)
if ($window_id > 0 && $club_id > 0) {
    $sq = mysql_query("SELECT pus.player_id, pus.selected_at, pus.id_sofifa
                       FROM player_update_selections pus
                       JOIN users u ON u.id = pus.user_id
                       WHERE u.club_id = $club_id AND pus.transfer_window_id = $window_id
                       GROUP BY pus.player_id", $db);
    if ($sq) {
        while ($r = mysql_fetch_assoc($sq)) {
            $selected[intval($r['player_id'])] = array(
                'selected_at' => $r['selected_at'],
                'id_sofifa'   => intval($r['id_sofifa']),
            );
        }
    }
}
$used_slots = count($selected);
$remaining  = $max_slots - $used_slots;

$players = array();
if ($window_open && $club_id > 0) {
    $pr = mysql_query("SELECT id, name, position, age, id_sofifa FROM players WHERE club_id = $club_id ORDER BY position, name", $db);
    if ($pr) {
        while ($p = mysql_fetch_assoc($pr)) {
            $pid = intval($p['id']);
            $p['is_selected'] = isset($selected[$pid]);
            $p['is_loaned']   = in_array($pid, $loaned_ids);
            $p['has_sofifa']  = ($p['id_sofifa'] !== null && $p['id_sofifa'] !== '' && intval($p['id_sofifa']) > 0);
            $p['sel_at']      = isset($selected[$pid]) ? $selected[$pid]['selected_at'] : '';
            $players[] = $p;
        }
    }
}

// Конфиг конвертера для клиента (как в admin/update_players.php).
$JS_CONFIG = array(
    'skills'  => pu_skill_cols(),
    'abilities' => pu_ability_cols(),
    'saRemap' => array('reaction' => 'reaction_sa', 'side' => 'side_sa', 'penalties' => 'penalties_sa'),
    'physInt' => pu_phys_int_cols(),
    'strCols' => pu_str_cols(),
);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Обновление игроков</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{ box-sizing:border-box; }
body{
  margin:0; min-height:100vh; font-family:var(--font-display);
  font-size:105%; color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
    radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
    radial-gradient(820px 520px at 50% 92%, rgba(182,255,59,.06), transparent 62%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  padding:24px;
}
.container{
  max-width:900px; margin:0 auto; padding:22px; border-radius:18px;
  background:linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border:1px solid var(--stroke); backdrop-filter:blur(16px); -webkit-backdrop-filter:blur(16px);
  box-shadow:var(--shadow);
}
h1{ margin:0; font-size:18px; font-weight:800; letter-spacing:.3px; }
.sub{ margin:6px 0 0; color:rgba(143,163,199,.85); font-size:12.5px; }
.topbar{ display:flex; align-items:flex-start; justify-content:space-between; gap:16px; padding:4px 2px 18px; border-bottom:1px solid rgba(22,32,51,.9); }
.kpis{ display:flex; align-items:center; gap:10px; flex-wrap:wrap; justify-content:flex-end; }
.kpi{ padding:10px 12px; border-radius:14px; background:rgba(5,10,18,.45); border:1px solid var(--stroke2); min-width:150px; }
.kpi .label{ display:block; font-size:12px; color:rgba(143,163,199,.85); }
.kpi .value{ display:block; margin-top:2px; font-weight:800; font-size:15px; letter-spacing:.2px; }
.kpi .value b{ color:var(--lime); text-shadow:0 0 18px rgba(182,255,59,.18); }
.msg-error{ margin:14px 0; padding:12px 14px; border-radius:12px; background:rgba(255,77,109,.1); border:1px solid rgba(255,77,109,.3); color:rgba(255,77,109,.95); font-size:13px; font-weight:600; }
.msg-info{ margin:14px 0; padding:12px 14px; border-radius:12px; background:rgba(0,180,255,.07); border:1px solid rgba(0,180,255,.22); color:rgba(120,200,255,.95); font-size:13px; line-height:1.5; }
.section{ margin-top:16px; border-radius:16px; background:rgba(5,10,18,.35); border:1px solid rgba(22,32,51,.9); padding:14px; }
.section-title{ margin:0 0 10px; font-size:13px; color:rgba(143,163,199,.9); font-weight:750; letter-spacing:.25px; }
.table-wrap{ overflow:auto; border-radius:14px; border:1px solid rgba(22,32,51,.9); background:rgba(7,10,15,.28); }
table{ width:100%; border-collapse:collapse; min-width:620px; }
th,td{ padding:12px 10px; text-align:center; font-size:13.5px; border-bottom:1px solid rgba(22,32,51,.75); }
th{ position:sticky; top:0; z-index:1; background:rgba(10,16,28,.92); color:rgba(143,163,199,.92); font-weight:800; letter-spacing:.2px; }
tr:hover td{ background:rgba(182,255,59,.03); }
td.name-cell{ text-align:left; }
a{ color:rgba(234,241,255,.92); text-decoration:none; border-bottom:1px solid rgba(182,255,59,0); transition:.15s ease; }
a:hover{ border-bottom-color:rgba(182,255,59,.45); }
.btn{ appearance:none; border:none; cursor:pointer; user-select:none; padding:8px 14px; border-radius:12px; font-weight:800; font-size:12px; letter-spacing:.2px; color:rgba(234,241,255,.95); background:rgba(5,10,18,.35); border:1px solid rgba(22,32,51,.9); transition:.15s ease; }
.btn:hover{ transform:translateY(-1px); border-color:rgba(182,255,59,.28); box-shadow:0 0 0 3px rgba(182,255,59,.07); }
.btn:disabled{ opacity:.4; cursor:not-allowed; transform:none; box-shadow:none; }
.btn-primary{ border:1px solid rgba(182,255,59,.40); background:linear-gradient(180deg, rgba(182,255,59,.22), rgba(182,255,59,.12)); }
.btn-primary:hover{ box-shadow:0 0 30px rgba(182,255,59,.14); }
.btn-undo{ border:1px solid rgba(255,100,100,.35); background:rgba(255,80,80,.1); color:rgba(255,120,120,.9); }
.btn-undo:hover{ border-color:rgba(255,100,100,.6); box-shadow:0 0 20px rgba(255,80,80,.12); }
.tag{ display:inline-block; padding:3px 8px; border-radius:8px; font-size:11px; font-weight:700; }
.tag-sel{ background:rgba(182,255,59,.1); border:1px solid rgba(182,255,59,.25); color:rgba(182,255,59,.9); }
.tag-loan{ background:rgba(251,146,60,.12); border:1px solid rgba(251,146,60,.3); color:rgba(251,146,60,.9); }
.row-disabled td{ opacity:.5; }
.hint{ margin-top:5px; font-size:10.5px; color:rgba(143,163,199,.8); white-space:nowrap; }
.hint.warn{ color:rgba(251,191,36,.9); }
.hint i{ margin-right:4px; }
@media(max-width:700px){ .topbar{ flex-direction:column; } .kpis{ justify-content:flex-start; } .kpi{ min-width:unset; width:100%; } }
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="container">
  <div class="topbar">
    <div>
      <h1><i class="fas fa-cloud-arrow-down" style="color:var(--lime);margin-right:6px;font-size:16px;"></i>Обновление игроков</h1>
      <?php if ($pw): ?>
      <p class="sub">После ТО «<?php echo htmlspecialchars($pw['name']); ?>» &middot; до <?php echo htmlspecialchars(pm5_format_dt($deadline, 'd.m.Y H:i', true)); ?></p>
      <?php endif; ?>
    </div>
    <?php if ($window_open): ?>
    <div class="kpis">
      <div class="kpi">
        <span class="label">Тип ТО</span>
        <span class="value"><?php echo $max_slots === 5 ? 'Большое' : 'Малое'; ?></span>
      </div>
      <div class="kpi">
        <span class="label">Осталось слотов</span>
        <span class="value"><b id="kpi-remaining"><?php echo $remaining; ?></b> / <?php echo $max_slots; ?></span>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <?php if (!$window_open): ?>
    <div class="msg-error"><i class="fas fa-circle-exclamation" style="margin-right:6px;"></i><?php echo $open_error; ?></div>
  <?php else: ?>
    <div class="msg-info">
      <i class="fas fa-circle-info" style="margin-right:6px;"></i>
      Отметьте игроков, которых хотите обновить (характеристики берутся с Sofifa).
      Выбор можно менять до дедлайна — <b>в БД изменения применятся автоматически на дедлайне</b>
      (<?php echo htmlspecialchars(pm5_format_dt($deadline, 'd.m.Y H:i', true)); ?>).
    </div>

    <?php if (!empty($players)): ?>
    <div class="section">
      <h2 class="section-title">Игроки клуба</h2>
      <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Игрок</th>
            <th>Позиция</th>
            <th>Возраст</th>
            <th>Статус</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($players as $p):
          $pid       = intval($p['id']);
          $is_sel    = !empty($p['is_selected']);
          $is_loaned = !empty($p['is_loaned']);
          $has_sf    = !empty($p['has_sofifa']);
          $disabled_row = ($is_loaned || (!$has_sf && !$is_sel));
        ?>
          <tr id="row-<?php echo $pid; ?>" class="<?php echo $disabled_row && !$is_sel ? 'row-disabled' : ''; ?>"
              data-pid="<?php echo $pid; ?>"
              data-sofifa="<?php echo intval($p['id_sofifa']); ?>"
              data-name="<?php echo htmlspecialchars($p['name'], ENT_QUOTES); ?>">
            <td class="name-cell">
              <a href="player.php?id=<?php echo $pid; ?>"><?php echo htmlspecialchars($p['name']); ?></a>
              <?php if ($is_loaned): ?><span class="tag tag-loan" style="margin-left:5px;">аренда</span><?php endif; ?>
            </td>
            <td><?php echo htmlspecialchars($p['position']); ?></td>
            <td><?php echo intval($p['age']); ?></td>
            <td class="status-cell">
              <?php if ($is_sel): ?>
                <span class="tag tag-sel">выбран</span>
                <div class="hint"><i class="fas fa-camera"></i> снимок от <?php echo htmlspecialchars(pm5_format_dt($p['sel_at'], 'd.m H:i')); ?></div>
              <?php elseif ($is_loaned): ?>
                <span class="hint">— нельзя обновлять арендованного</span>
              <?php elseif (!$has_sf): ?>
                <span class="hint warn"><i class="fas fa-triangle-exclamation"></i> нет Sofifa ID</span>
              <?php else: ?>
                &mdash;
              <?php endif; ?>
            </td>
            <td class="action-cell">
              <?php if ($is_sel): ?>
                <button type="button" class="btn btn-undo" onclick="puUnselect(<?php echo $pid; ?>)"><i class="fas fa-xmark"></i> Отменить</button>
              <?php elseif (!$is_loaned && $has_sf): ?>
                <button type="button" class="btn btn-primary" onclick="puSelect(<?php echo $pid; ?>)"<?php echo $remaining > 0 ? '' : ' disabled title="Слоты заняты"'; ?>><i class="fas fa-cloud-arrow-down"></i> Обновить</button>
              <?php else: ?>
                &mdash;
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($window_open): ?>
<script src="converter-core.js?v=2"></script>
<script>
var PU = <?php echo json_encode($JS_CONFIG); ?>;

function cleanInt(v){ if(v===null||v===undefined||v===''){return v;} var m=String(v).match(/-?\d+/); return m?parseInt(m[0],10):v; }

// Из результата конвертера собираем payload для БД (как в admin/update_players.php).
function buildPayload(res){
  var bp = (res && res.basePayload) || {};
  var f = {};
  PU.skills.forEach(function(c){ f[c] = bp[c]; });
  PU.abilities.forEach(function(c){ var src = PU.saRemap[c] || c; f[c] = bp[src] ? 1 : 0; });
  PU.physInt.forEach(function(c){ f[c] = cleanInt(bp[c]); });
  PU.strCols.forEach(function(c){ f[c] = bp[c]; });
  if (f.position) f.position = String(f.position).replace(/\*/g,'').trim();
  var jl = (res && res.jsonLd) || {};
  var nat = jl.nationality;
  if (Object.prototype.toString.call(nat) === '[object Array]') nat = nat[0];
  f.nationality = (nat && String(nat).trim() !== '') ? String(nat).trim() : bp.nationality;
  return f;
}

function setBusy(pid, text){
  var cell = document.querySelector('#row-'+pid+' .action-cell');
  if (cell) cell.innerHTML = '<span class="hint"><i class="fas fa-spinner fa-spin"></i> '+text+'</span>';
}

async function puSelect(pid){
  var row = document.getElementById('row-'+pid);
  if (!row) return;
  var sofifa = parseInt(row.getAttribute('data-sofifa'),10) || 0;
  var name = row.getAttribute('data-name') || '';
  if (!sofifa){ alert('У игрока нет Sofifa ID — обновить нельзя.'); return; }
  if (!confirm('Выбрать игрока ' + name + ' для обновления?\n\nБудут взяты свежие характеристики с Sofifa. В БД они применятся на дедлайне.')) return;
  setBusy(pid, 'Получаю данные с Sofifa…');
  try {
    var url = 'https://sofifa.com/player/'+sofifa+'/?hl=en-US';
    var resp = await fetch('draft.php?proxy=1&url='+encodeURIComponent(url), { cache:'no-store' });
    var data = await resp.json();
    var html = data && data.contents;
    if (!html) throw new Error('пустой ответ от Sofifa');
    var res = window.PM5Converter.convertFromHtml(html, url);
    var payload = buildPayload(res);
    var r = await fetch('update_players_user.php?api=select', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ player_id: pid, id_sofifa: sofifa, fields: payload })
    });
    var d = await r.json();
    if (d && d.success){ location.reload(); }
    else { alert('Не удалось выбрать: ' + ((d && (d.message||d.error)) || 'ошибка')); location.reload(); }
  } catch(e){
    alert('Ошибка получения данных с Sofifa: ' + (e && e.message ? e.message : e));
    location.reload();
  }
}

async function puUnselect(pid){
  var row = document.getElementById('row-'+pid);
  var name = row ? (row.getAttribute('data-name')||'') : '';
  if (!confirm('Отменить выбор игрока ' + name + '?\n\nОн не будет обновлён на дедлайне, слот освободится.')) return;
  setBusy(pid, 'Отменяю…');
  try {
    var r = await fetch('update_players_user.php?api=unselect', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ player_id: pid })
    });
    var d = await r.json();
    location.reload();
  } catch(e){ location.reload(); }
}
</script>
<?php endif; ?>
</body>
</html>
