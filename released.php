<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

function rl_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// Активное ТО (покупка доступна только во время окна)
$window_id = 0;
$win = mysql_query("SELECT id FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1", $db);
if ($win && mysql_num_rows($win) > 0) {
    $window_id = intval(mysql_result($win, 0));
}

// Свой клуб и период отмены увольнения (3 суток после ТО).
$my_club_id = intval($_SESSION['user']['club_id']);
$release_period = pm5_release_period($db);

// Гарантируем колонку released_club_number — если игроков увольняли до её
// добавления, её в БД ещё нет, и запрос ниже (с @) молча падает → пустой список.
$rcn_col = mysql_query("SHOW COLUMNS FROM players LIKE 'released_club_number'", $db);
if ($rcn_col && mysql_num_rows($rcn_col) === 0) {
    mysql_query("ALTER TABLE players ADD COLUMN released_club_number INT NULL DEFAULT NULL", $db);
}

// Список уволенных свободных агентов, ещё не на активном лоте
$released = array();
$res = @mysql_query("
    SELECT p.id, p.name, p.position, p.id_sofifa, p.released_salary, p.salary, p.released_window_id,
           p.released_from_club_id, p.released_club_number, p.released_at,
           rc.name AS released_from_name
    FROM players p
    LEFT JOIN clubs rc ON rc.id = p.released_from_club_id
    WHERE p.released_at IS NOT NULL
      AND (p.club_id IS NULL OR p.club_id = 0)
      AND NOT EXISTS (SELECT 1 FROM transfer_listings tl WHERE tl.player_id = p.id AND tl.active = 1)
    ORDER BY p.released_at DESC
", $db);
if ($res) {
    while ($r = mysql_fetch_assoc($res)) { $released[] = $r; }
}

function rl_photo($r) {
    if (!empty($r['id_sofifa']) && strlen((string)$r['id_sofifa']) >= 4) {
        $sf = str_pad((string)$r['id_sofifa'], 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf, 0, 3) . '/' . substr($sf, 3) . '/26_120.png');
    }
    return 'img/players/default.png';
}

function rl_start_price($r) {
    $base = intval($r['released_salary']) > 0 ? intval($r['released_salary']) : intval($r['salary']);
    $p = pm5_round_to_half_million($base * 5);
    if ($p < 5000000) { $p = 5000000; }
    return $p;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Уволенные</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*{box-sizing:border-box;}
body{margin:0;min-height:100vh;font-family:var(--font-display);color:var(--text-main);
  background:radial-gradient(900px 560px at 14% 14%,rgba(182,255,59,.08),transparent 60%),
    radial-gradient(760px 460px at 88% 18%,rgba(255,159,67,.08),transparent 60%),
    linear-gradient(180deg,var(--bg0),var(--bg1));padding:24px;}
a{text-decoration:none;color:inherit;}
.container{max-width:1120px;margin:0 auto;padding:22px;border-radius:18px;
  background:linear-gradient(180deg,rgba(14,22,37,.86),rgba(10,16,28,.86));border:1px solid var(--stroke);}
.topbar{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;border-bottom:1px solid rgba(22,32,51,.9);padding-bottom:14px;}
h1{margin:0;font-size:22px;}
h1 i{color:#ff9f43;margin-right:8px;}
.sub{margin-top:6px;color:var(--muted);font-size:13px;line-height:1.5;}
.back{display:inline-flex;align-items:center;gap:8px;padding:10px 12px;border-radius:12px;border:1px solid var(--stroke2);background:rgba(5,10,18,.45);color:var(--text);text-decoration:none;}
.back:hover{border-color:rgba(182,255,59,.35);}
.notice{margin-top:16px;padding:12px 16px;border-radius:12px;border:1px solid rgba(255,159,67,.3);background:rgba(255,159,67,.07);color:var(--muted);font-size:13px;line-height:1.5;}
.empty{margin-top:16px;padding:28px;border-radius:14px;border:1px dashed var(--stroke2);color:var(--muted);text-align:center;font-size:14px;}
.grid{margin-top:18px;display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;}
.card{display:flex;flex-direction:column;align-items:center;background:rgba(5,10,18,.50);border:1px solid var(--stroke2);border-left:3px solid #ff9f43;border-radius:14px;padding:14px 12px 12px;}
.photo{width:100px;height:100px;object-fit:contain;}
.name{margin-top:6px;font-size:14px;font-weight:800;text-align:center;line-height:1.2;}
.name a:hover{color:var(--lime);}
.subm{margin-top:3px;font-size:11px;color:var(--muted);text-align:center;white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis;}
.price{margin-top:8px;font-size:12px;color:var(--muted);}
.price b{color:var(--lime);font-family:var(--font-mono,monospace);font-weight:700;}
.buy-form{margin-top:10px;width:100%;display:flex;flex-direction:column;gap:6px;}
.step-row{display:flex;align-items:center;gap:6px;justify-content:center;}
.step-row input{width:62px;padding:6px 8px;border-radius:10px;border:1px solid var(--stroke2);background:rgba(5,10,18,.55);color:var(--text);font-family:var(--font-mono,monospace);font-size:12px;text-align:center;outline:none;}
.step-lbl{font-size:10px;color:var(--muted);}
.btn-buy{width:100%;padding:9px 12px;border-radius:10px;border:none;cursor:pointer;font-weight:700;font-size:12px;
  color:#05060a;background:linear-gradient(135deg,#ffcf80,#ff9f43);}
.btn-buy:hover{filter:brightness(1.06);}
.locked{margin-top:10px;width:100%;text-align:center;font-size:11px;color:var(--muted);
  border:1px dashed var(--stroke2);border-radius:10px;padding:8px 6px;line-height:1.4;}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">
  <div class="topbar">
    <div>
      <h1><i class="fa-solid fa-user-slash"></i>Уволенные</h1>
      <div class="sub">Свободные агенты, уволенные из клубов. Доступны к выкупу каждое ТО через аукцион (как драфт): стартовая ставка = зарплата при увольнении ×5 (мин 5 млн), вне лимита 7 покупок. Игрока нельзя выкупить в том же ТО, в котором его уволили.</div>
    </div>
    <a class="back" href="transfer_market.php">← На трансферный рынок</a>
  </div>

  <?php if ($window_id <= 0): ?>
    <div class="notice"><i class="fa-solid fa-circle-info"></i> Сейчас нет активного трансферного окна — выкуп откроется с началом ТО. Список ниже доступен для ознакомления.</div>
  <?php endif; ?>

  <?php if (empty($released)): ?>
    <div class="empty">
      <i class="fa-solid fa-inbox" style="font-size:28px;display:block;margin-bottom:10px;opacity:.35;"></i>
      Уволенных игроков пока нет.
    </div>
  <?php else: ?>
    <div class="grid">
      <?php foreach ($released as $r): ?>
        <?php
          $pid = intval($r['id']);
          $photo = rl_photo($r);
          $start = rl_start_price($r);
          $start_fmt = pm5_format_millions($start);
          $same_window = ($window_id > 0 && intval($r['released_window_id']) === $window_id);
          $buyable = ($window_id > 0 && !$same_window);
          $is_mine = ($my_club_id > 0 && intval($r['released_from_club_id']) === $my_club_id);
          // Отмена только в рамках того же ТО: игрок уволен в текущем периоде
          // (released_at не раньше закрытия окна периода) — надёжнее, чем сверка id окна.
          $period_end_ts = ($release_period['window'] && !empty($release_period['window']['end_time'])) ? strtotime($release_period['window']['end_time']) : 0;
          $same_release_period = ($period_end_ts > 0 && !empty($r['released_at']) && strtotime($r['released_at']) >= $period_end_ts);
          $can_undo = ($is_mine && $release_period['active'] && $same_release_period);
        ?>
        <div class="card">
          <a href="player.php?id=<?php echo $pid; ?>"><img class="photo" src="<?php echo rl_h($photo); ?>" alt="" loading="lazy"></a>
          <div class="name"><a href="player.php?id=<?php echo $pid; ?>"><?php echo rl_h($r['name']); ?></a></div>
          <div class="subm"><?php echo rl_h(pm5_display_position($r['position'])); ?><?php if (!empty($r['released_from_name'])): ?> · из <?php echo rl_h($r['released_from_name']); ?><?php endif; ?></div>
          <div class="price">Старт: <b><?php echo $start_fmt; ?> млн</b></div>
          <?php if ($can_undo): ?>
            <form class="buy-form" method="post" action="cancel_release.php" onsubmit="return confirm('Отменить увольнение? Игрок вернётся в ваш клуб.');">
              <input type="hidden" name="player_id" value="<?php echo $pid; ?>">
              <div class="step-row">
                <span class="step-lbl">Номер</span>
                <input type="number" name="club_number" min="1" max="99" placeholder="<?php echo intval($r['released_club_number']) > 0 ? intval($r['released_club_number']) : '—'; ?>">
                <span class="step-lbl">(по умолч. прежний)</span>
              </div>
              <button class="btn-buy" type="submit" style="background:linear-gradient(180deg,rgba(255,184,77,.22),rgba(255,184,77,.12));border-color:rgba(255,184,77,.4);color:#ffce8a;">
                <i class="fa-solid fa-rotate-left"></i> Отменить увольнение
              </button>
            </form>
            <div class="locked" style="margin-top:6px;">Ваш уволенный · вернуть можно до <?php echo rl_h(date('d.m.Y H:i', $release_period['deadline'])); ?></div>
          <?php elseif ($buyable): ?>
            <form class="buy-form" method="post" action="released_create.php" onsubmit="return confirm('Запустить аукцион? Стартовая ставка <?php echo $start_fmt; ?> млн спишется сразу.');">
              <input type="hidden" name="player_id" value="<?php echo $pid; ?>">
              <div class="step-row">
                <span class="step-lbl">Шаг</span>
                <input type="number" name="bid_step_million" min="1" max="5" value="1">
                <span class="step-lbl">млн</span>
              </div>
              <button class="btn-buy" type="submit">Выкупить с аукциона</button>
            </form>
          <?php elseif ($same_window): ?>
            <div class="locked">Уволен в текущем ТО — доступен к выкупу со следующего ТО.</div>
          <?php else: ?>
            <div class="locked">Выкуп откроется в трансферном окне.</div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
