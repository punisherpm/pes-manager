<?php
/**
 * Создание онлайн-трансляции тренером.
 * Выбор матча + ссылка (VK/Twitch/YouTube) + комментаторы → плеер на сайте + премии.
 */
require_once 'includes/auth.php';        // $pdo, сессия
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/broadcast_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }
$user_id = (int)$_SESSION['user']['id'];

pm5_broadcast_ensure_schema($pdo);

$as = $pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$season_id = $as ? (int)$as['id'] : 0;

$flash = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create') {
    $match_id = isset($_POST['match_id']) ? (int)$_POST['match_id'] : 0;
    $url = isset($_POST['url']) ? trim($_POST['url']) : '';
    $comms = isset($_POST['commentators']) && is_array($_POST['commentators']) ? $_POST['commentators'] : array();
    $res = pm5_broadcast_create($pdo, $user_id, $match_id, $url, $comms, $user_id);
    if ($res['ok']) { $_SESSION['bc_flash'] = 'Трансляция создана, премии начислены.'; header('Location: broadcast_create.php'); exit; }
    $error = $res['error'];
}
if (isset($_SESSION['bc_flash'])) { $flash = $_SESSION['bc_flash']; unset($_SESSION['bc_flash']); }

// названия клубов и сборных
$club_name = array();
foreach ($pdo->query("SELECT id, name FROM clubs")->fetchAll(PDO::FETCH_ASSOC) as $c) $club_name[(int)$c['id']] = $c['name'];
$nt_name = array();
foreach ($pdo->query("SELECT id, name FROM national_teams")->fetchAll(PDO::FETCH_ASSOC) as $n) $nt_name[(int)$n['id']] = $n['name'];

function bc_side_name($row, $side, $club_name, $nt_name) {
    $pt = ($side === 'home') ? $row['home_participant_type'] : $row['away_participant_type'];
    if ($pt === 'national_team') {
        $id = (int)(($side === 'home') ? $row['home_national_team_id'] : $row['away_national_team_id']);
        return isset($nt_name[$id]) ? $nt_name[$id] : 'Сборная';
    }
    $id = (int)(($side === 'home') ? $row['home_club_id'] : $row['away_club_id']);
    return isset($club_name[$id]) ? $club_name[$id] : 'Клуб';
}

// матчи сезона (запланированные и сыгранные), без уже имеющейся трансляции
$matches = array();
if ($season_id > 0) {
    $mq = $pdo->prepare("SELECT m.*, comp.name AS comp_name FROM matches m
        JOIN competitions comp ON comp.id = m.competition_id
        WHERE comp.season_id = ? AND m.status IN ('scheduled','played','technical_home','technical_away','technical_both')
          AND m.id NOT IN (SELECT match_id FROM broadcasts)
        ORDER BY m.scheduled_date DESC, m.id DESC LIMIT 2000");
    $mq->execute(array($season_id));
    $matches = $mq->fetchAll(PDO::FETCH_ASSOC);
}

// чьи это матчи (для фильтра «только мои»): мой клуб + мои сборные
$my_club = 0;
$cc = $pdo->prepare("SELECT club_id FROM users WHERE id = ?"); $cc->execute(array($user_id));
$ccr = $cc->fetch(PDO::FETCH_ASSOC); if ($ccr && $ccr['club_id'] !== null) $my_club = (int)$ccr['club_id'];
$my_nts = array();
$nq = $pdo->prepare("SELECT id FROM national_teams WHERE manager_id = ?"); $nq->execute(array($user_id));
foreach ($nq->fetchAll(PDO::FETCH_COLUMN) as $nid) $my_nts[(int)$nid] = true;

$match_data = array(); $comp_set = array(); $mine_count = 0;
foreach ($matches as $m) {
    $label = bc_side_name($m, 'home', $club_name, $nt_name) . ' — ' . bc_side_name($m, 'away', $club_name, $nt_name);
    $dt = $m['scheduled_date'] ? (' · ' . substr($m['scheduled_date'], 0, 16)) : '';
    $mine = ($my_club > 0 && ((int)$m['home_club_id'] === $my_club || (int)$m['away_club_id'] === $my_club))
         || isset($my_nts[(int)$m['home_national_team_id']]) || isset($my_nts[(int)$m['away_national_team_id']]);
    if ($mine) $mine_count++;
    $cid = (int)$m['competition_id'];
    $comp_set[$cid] = $m['comp_name'];
    $match_data[] = array('id'=>(int)$m['id'], 'label'=>$label . ' [' . $m['comp_name'] . ']' . $dt, 'comp'=>$cid, 'mine'=>$mine ? 1 : 0);
}
asort($comp_set);

// тренеры для комментаторов
$coaches = $pdo->prepare("SELECT id, username FROM users WHERE club_id IS NOT NULL AND id <> ? ORDER BY username");
$coaches->execute(array($user_id));
$coaches = $coaches->fetchAll(PDO::FETCH_ASSOC);

// мои трансляции
$mine = array();
if ($season_id > 0) {
    $mq2 = $pdo->prepare("SELECT b.*, m.home_participant_type, m.away_participant_type, m.home_club_id, m.away_club_id,
                                 m.home_national_team_id, m.away_national_team_id
                          FROM broadcasts b JOIN matches m ON m.id = b.match_id
                          WHERE b.streamer_user_id = ? AND b.season_id = ? ORDER BY b.created_at DESC");
    $mq2->execute(array($user_id, $season_id));
    $mine = $mq2->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Трансляции — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div style="max-width:760px;margin:20px auto;padding:0 14px;">
  <h1 style="font-size:22px;">Создать трансляцию</h1>
  <?php if ($flash): ?><div class="notice notice-success" style="margin:10px 0;"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>
  <?php if ($error): ?><div class="notice notice-error" style="margin:10px 0;"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

  <?php if ($season_id <= 0): ?>
    <div class="notice notice-warn">Нет активного сезона.</div>
  <?php else: ?>
  <form method="post" class="card" style="padding:16px;display:flex;flex-direction:column;gap:12px;">
    <input type="hidden" name="action" value="create">
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
      <label style="flex:1;min-width:220px;">Соревнование<br>
        <select id="comp-filter" style="width:100%;">
          <option value="">Все соревнования</option>
          <?php foreach ($comp_set as $cid => $cname): ?>
          <option value="<?php echo (int)$cid; ?>"><?php echo htmlspecialchars($cname); ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label style="display:flex;align-items:center;gap:6px;white-space:nowrap;padding-bottom:6px;">
        <input type="checkbox" id="mine-only" <?php echo $mine_count > 0 ? 'checked' : ''; ?>> Только мои матчи<?php echo $mine_count > 0 ? '' : ' (нет своих)'; ?>
      </label>
    </div>
    <label>Матч<br>
      <select name="match_id" id="match-select" required style="width:100%;">
        <option value="">— выберите матч —</option>
        <?php foreach ($match_data as $m): ?>
        <option value="<?php echo (int)$m['id']; ?>" data-comp="<?php echo (int)$m['comp']; ?>" data-mine="<?php echo (int)$m['mine']; ?>"><?php echo htmlspecialchars($m['label']); ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Ссылка на трансляцию (VK / Twitch / YouTube)<br>
      <input type="url" name="url" required placeholder="https://..." style="width:100%;"></label>
    <label>Комментаторы (необязательно, можно несколько)<br>
      <select name="commentators[]" multiple size="6" style="width:100%;">
        <?php foreach ($coaches as $c): ?>
        <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['username']); ?></option>
        <?php endforeach; ?>
      </select>
      <span style="font-size:12px;color:var(--text-muted);">Удерживайте Ctrl, чтобы выбрать нескольких.</span>
    </label>
    <div><button class="btn btn-primary" type="submit">Создать трансляцию</button></div>
  </form>

  <h2 style="font-size:18px;margin-top:24px;">Мои трансляции этого сезона</h2>
  <?php if (!$mine): ?>
    <div style="color:var(--text-muted);">Пока нет.</div>
  <?php else: ?>
  <table style="width:100%;font-size:13px;">
    <thead><tr><th>Матч</th><th>Платформа</th><th>Тип</th><th>Ссылка</th></tr></thead>
    <tbody>
      <?php foreach ($mine as $b):
        $lbl = bc_side_name($b, 'home', $club_name, $nt_name) . ' — ' . bc_side_name($b, 'away', $club_name, $nt_name);
        $tier_lbl = array('regular'=>'обычный','playoff'=>'плей-офф','final'=>'финал');
      ?>
      <tr>
        <td><?php echo htmlspecialchars($lbl); ?></td>
        <td><?php echo htmlspecialchars($b['platform']); ?></td>
        <td><?php echo isset($tier_lbl[$b['tier']]) ? $tier_lbl[$b['tier']] : $b['tier']; ?></td>
        <td><a href="<?php echo htmlspecialchars($b['url']); ?>" target="_blank" rel="noopener">открыть</a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php endif; ?>
</div>
</div>
<script>
(function(){
  var compF = document.getElementById('comp-filter'),
      mineF = document.getElementById('mine-only'),
      sel   = document.getElementById('match-select');
  if (!sel || !compF || !mineF) return;
  var placeholder = sel.options[0];
  var all = Array.prototype.slice.call(sel.querySelectorAll('option[data-comp]'));
  function rebuild(){
    var comp = compF.value, mine = mineF.checked;
    sel.innerHTML = '';
    sel.appendChild(placeholder);
    all.forEach(function(o){
      if (mine && o.getAttribute('data-mine') !== '1') return;
      if (comp && o.getAttribute('data-comp') !== comp) return;
      sel.appendChild(o);
    });
  }
  compF.addEventListener('change', rebuild);
  mineF.addEventListener('change', rebuild);
  rebuild();
})();
</script>
</body>
</html>
