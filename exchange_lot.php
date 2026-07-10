<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/reactions.php';

if (!is_logged_in()) {
    die('Доступ запрещён. Пожалуйста, войдите в систему.');
}

$club_id = intval($_SESSION['user']['club_id']);
$exchange_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($exchange_id <= 0) {
    die('Некорректный ID обмена.');
}

function ex_h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function ex_player_photo($id, $id_sofifa) {
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf, 0, 3) . '/' . substr($sf, 3) . '/26_120.png');
    }
    $local = 'img/players/' . intval($id) . '.png';
    return file_exists($local) ? $local : 'img/players/default.png';
}

function ex_players($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) $ids[] = $id;
    }
    if (empty($ids)) return array();

    $in = implode(',', $ids);
    $res = mysql_query("SELECT id, name, position, salary, age, nationality, id_sofifa FROM players WHERE id IN ($in)", $db);
    $map = array();
    if ($res) {
        while ($r = mysql_fetch_assoc($res)) {
            $map[intval($r['id'])] = $r;
        }
    }

    $out = array();
    foreach ($ids as $pid) {
        $r = isset($map[$pid]) ? $map[$pid] : null;
        $out[] = array(
            'id'    => $pid,
            'name'  => $r ? $r['name'] : ('Игрок #' . $pid),
            'pos'   => $r ? pm5_display_position($r['position']) : '',
            'salary'=> $r ? intval($r['salary']) : 0,
            'age'   => $r ? intval($r['age']) : 0,
            'nationality' => $r ? (string)$r['nationality'] : '',
            'photo' => ex_player_photo($pid, $r ? $r['id_sofifa'] : null),
        );
    }
    return $out;
}

$sql = "
    SELECT te.*, cf.name AS club_from_name, ct.name AS club_to_name, cp.name AS payer_club_name
    FROM transfer_exchanges te
    JOIN clubs cf ON cf.id = te.club_from_id
    JOIN clubs ct ON ct.id = te.club_to_id
    LEFT JOIN clubs cp ON cp.id = te.payment_from_club_id
    WHERE te.id = $exchange_id
    LIMIT 1
";
$res = mysql_query($sql, $db);
if (!$res || mysql_num_rows($res) === 0) {
    die('Обмен не найден.');
}
$exchange = mysql_fetch_assoc($res);

$players_from = ex_players($exchange['players_from'], $db);
$players_to = ex_players($exchange['players_to'], $db);
$is_pending_for_me = ((string)$exchange['status'] === 'pending' && intval($exchange['club_to_id']) === $club_id);

$status_map = array('pending'=>'Ожидает','approved'=>'Подтверждён','rejected'=>'Отклонён','expired'=>'Истёк');
$status_label = isset($status_map[$exchange['status']]) ? $status_map[$exchange['status']] : $exchange['status'];

// Реакции на лот обмена.
$ex_user_id = intval($_SESSION['user']['id']);
pm5_reactions_ensure_schema($db);
$reactions_preload = pm5_reactions_preload($db, 'exchange', array($exchange_id), $ex_user_id);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Обмен #<?php echo intval($exchange['id']); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg-page:#05060a; --bg-glass-strong:rgba(16,19,32,0.78);
  --border-subtle:rgba(255,255,255,0.06); --border-glow:rgba(181,255,59,0.25);
  --text-main:#f5f7ff; --text-muted:#8b90a0; --accent:#b5ff3b;
  --accent-soft:rgba(181,255,59,0.18); --accent-glow:rgba(181,255,59,0.08);
  --danger:#ff5c5c; --shadow-card:0 8px 32px rgba(0,0,0,0.4);
  --shadow-accent:0 4px 30px rgba(181,255,59,0.08);
  --radius-xl:24px; --radius-lg:18px; --radius-md:12px; --radius-sm:8px; --radius-pill:999px;
  --ease-out:cubic-bezier(0.22,1,0.36,1); --ease-spring:cubic-bezier(0.34,1.56,0.64,1);
  --font-display:'Outfit',system-ui,sans-serif; --font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{font-family:var(--font-display);background:var(--bg-page);color:var(--text-main);overflow-x:hidden;-webkit-font-smoothing:antialiased;}
.ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden;}
.ambient::before{content:'';position:absolute;top:-30vh;left:-20vw;width:80vw;height:80vh;background:radial-gradient(ellipse,rgba(181,255,59,0.04) 0%,transparent 70%);animation:drift 18s ease-in-out infinite alternate;}
.ambient::after{content:'';position:absolute;bottom:-20vh;right:-15vw;width:60vw;height:60vh;background:radial-gradient(ellipse,rgba(16,19,32,0.7) 0%,transparent 70%);animation:drift 22s ease-in-out infinite alternate-reverse;}
@keyframes drift{0%{transform:translate(0,0) scale(1);}100%{transform:translate(60px,40px) scale(1.08);}}
.page{position:relative;z-index:2;min-height:100vh;display:flex;flex-direction:column;}
.topbar{position:sticky;top:0;z-index:100;display:flex;align-items:center;justify-content:space-between;padding:0 40px;height:60px;backdrop-filter:blur(30px) saturate(1.4);-webkit-backdrop-filter:blur(30px) saturate(1.4);background:rgba(5,6,10,0.7);border-bottom:1px solid var(--border-subtle);}
.logo{display:flex;align-items:center;gap:10px;font-weight:700;font-size:15px;letter-spacing:0.08em;text-transform:uppercase;color:var(--text-muted);text-decoration:none;transition:color .3s var(--ease-out);}
.logo:hover{color:var(--text-main);}
.logo-mark{width:28px;height:28px;border-radius:8px;background:linear-gradient(135deg,var(--accent),#78c81f);display:grid;place-items:center;font-size:11px;font-weight:800;color:#05060a;box-shadow:0 0 20px rgba(181,255,59,0.15);}
.topbar-tag{font-family:var(--font-mono);font-size:10px;font-weight:500;color:var(--accent);padding:3px 8px;border-radius:var(--radius-pill);border:1px solid rgba(181,255,59,0.2);background:rgba(181,255,59,0.06);letter-spacing:0.04em;}
.main-layout{max-width:1100px;width:100%;margin:0 auto;padding:32px 24px 60px;animation:fadeUp .6s var(--ease-out) both;}
@keyframes fadeUp{from{opacity:0;transform:translateY(20px);}to{opacity:1;transform:translateY(0);}}
.page-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:20px;}
.page-header h1{font-size:22px;font-weight:700;letter-spacing:-0.01em;margin-bottom:6px;}
.page-header .sub{font-size:13px;color:var(--text-muted);}
.page-header .sub b{color:var(--accent);}
.card{background:var(--bg-glass-strong);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);border-radius:var(--radius-xl);border:1px solid var(--border-subtle);padding:22px;box-shadow:var(--shadow-card);position:relative;overflow:hidden;}
.card::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent 0%,rgba(181,255,59,0.2) 50%,transparent 100%);}
.card h3{font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--accent);margin-bottom:14px;}
.cols{display:grid;grid-template-columns:1fr 1fr;gap:16px;}
.swap-arrow{display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-size:18px;}
@media(max-width:820px){.cols{grid-template-columns:1fr;}.topbar{padding:0 16px;height:52px;}.main-layout{padding:20px 14px 40px;}}
.pl{display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 10px 12px;border-radius:var(--radius-md);background:rgba(255,255,255,0.03);border:1px solid var(--border-subtle);margin-bottom:10px;text-decoration:none;color:var(--text-main);transition:border-color .2s,transform .2s;}
.pl:last-child{margin-bottom:0;}
.pl:hover{border-color:var(--border-glow);transform:translateY(-2px);box-shadow:0 6px 24px rgba(0,0,0,0.4);}
.pl img{width:96px;height:96px;border-radius:14px;object-fit:contain;background:linear-gradient(145deg,#1d2235,#0b0d18);border:1px solid rgba(255,255,255,0.08);flex-shrink:0;}
.pl-info{width:100%;text-align:center;}
.pl-name{font-weight:700;font-size:15px;line-height:1.2;}
.pl-sub{font-size:12px;color:var(--text-muted);margin-top:4px;}
.pl-meta{display:flex;justify-content:center;gap:8px;flex-wrap:wrap;margin-top:6px;font-size:11px;color:var(--text-muted);font-family:var(--font-mono);}
.pl-meta span{padding:2px 8px;border-radius:var(--radius-pill);background:rgba(255,255,255,0.04);border:1px solid var(--border-subtle);}
.pl-meta b{color:var(--text-main);font-weight:600;}
.empty-pl{color:var(--text-muted);font-size:13px;padding:10px 0;}
.meta{margin-top:16px;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;}
@media(max-width:820px){.meta{grid-template-columns:1fr 1fr;}}
.box{padding:12px 14px;border-radius:var(--radius-md);background:rgba(255,255,255,0.03);border:1px solid var(--border-subtle);}
.box b{display:block;font-size:9px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--text-muted);margin-bottom:5px;}
.box span{font-size:13px;font-weight:600;}
.st{display:inline-block;padding:3px 10px;border-radius:var(--radius-pill);font-size:12px;font-weight:700;}
.st-pending{color:#fbbf24;border:1px solid rgba(251,191,36,.3);background:rgba(251,191,36,.1);}
.st-approved{color:var(--accent);border:1px solid var(--border-glow);background:var(--accent-glow);}
.st-rejected,.st-expired{color:var(--danger);border:1px solid rgba(255,92,92,.3);background:rgba(255,92,92,.08);}
.actions{margin-top:18px;display:flex;gap:10px;flex-wrap:wrap;justify-content:center;}
.pm5-btn-primary{display:inline-flex;align-items:center;gap:8px;padding:10px 18px;border-radius:var(--radius-md);border:none;cursor:pointer;font-family:var(--font-display);font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#05060a;text-decoration:none;background:linear-gradient(135deg,#d4ff80 0%,#b5ff3b 40%,#78c81f 100%);box-shadow:0 4px 20px rgba(181,255,59,0.2);transition:transform .2s var(--ease-spring),box-shadow .3s var(--ease-out);}
.pm5-btn-primary:hover{transform:scale(1.03);box-shadow:0 6px 30px rgba(181,255,59,0.3);}
.pm5-btn-secondary{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;border-radius:var(--radius-md);border:1px solid rgba(255,255,255,0.08);background:rgba(3,5,12,0.7);color:var(--text-main);font-family:var(--font-display);font-size:11px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;text-decoration:none;cursor:pointer;transition:all .25s var(--ease-out);}
.pm5-btn-secondary:hover{border-color:var(--border-glow);background:rgba(181,255,59,0.06);box-shadow:var(--shadow-accent);transform:translateY(-1px);}
.pm5-btn-secondary i{color:var(--accent);}
.pm5-btn-danger{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;border-radius:var(--radius-md);border:1px solid rgba(255,92,92,0.3);background:rgba(255,92,92,0.08);color:var(--danger);font-family:var(--font-display);font-size:11px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;text-decoration:none;cursor:pointer;transition:all .25s var(--ease-out);}
.pm5-btn-danger:hover{border-color:rgba(255,92,92,0.6);background:rgba(255,92,92,0.16);transform:translateY(-1px);}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="page">

  <main class="main-layout">
    <div class="page-header">
      <div>
        <h1>Обмен #<?php echo intval($exchange['id']); ?></h1>
        <div class="sub"><b><?php echo ex_h($exchange['club_from_name']); ?></b> &#8644; <b><?php echo ex_h($exchange['club_to_name']); ?></b></div>
      </div>
      <a class="pm5-btn-secondary" href="transfer_market.php"><i class="fa-solid fa-arrow-left"></i> На рынок</a>
    </div>

    <div class="meta">
      <div class="box"><b>Статус</b><span><span class="st st-<?php echo ex_h($exchange['status']); ?>"><?php echo ex_h($status_label); ?></span></span></div>
      <div class="box"><b>Доплата</b><span><?php echo intval($exchange['extra_payment']) > 0 ? ex_h(pm5_format_millions($exchange['extra_payment']) . ' млн') : 'без доплаты'; ?></span></div>
      <div class="box"><b>Кто платит</b><span><?php echo !empty($exchange['payer_club_name']) ? ex_h($exchange['payer_club_name']) : '—'; ?></span></div>
      <div class="box"><b>Создан</b><span><?php echo ex_h(pm5_format_dt($exchange['created_at'], 'd.m.Y H:i')); ?></span></div>
      <div class="box"><b>До</b><span><?php echo !empty($exchange['expires_at']) ? ex_h(pm5_format_dt($exchange['expires_at'], 'd.m.Y H:i')) : '—'; ?></span></div>
      <div class="box"><b>Подтверждён</b><span><?php echo !empty($exchange['confirmed_at']) ? ex_h(pm5_format_dt($exchange['confirmed_at'], 'd.m.Y H:i')) : '—'; ?></span></div>
    </div>

    <div class="ent-reactions" data-target-type="exchange" data-target-id="<?php echo intval($exchange['id']); ?>" style="margin-top:16px;"></div>

    <?php if ($is_pending_for_me): ?>
    <div class="actions" style="margin-top:18px;">
      <a class="pm5-btn-primary" href="exchange_confirm.php?id=<?php echo intval($exchange['id']); ?>"><i class="fa-solid fa-check"></i> Подтвердить обмен</a>
      <a class="pm5-btn-danger" href="exchange_reject.php?id=<?php echo intval($exchange['id']); ?>" onclick="return confirm('Отклонить обмен?');"><i class="fa-solid fa-xmark"></i> Отклонить</a>
    </div>
    <?php endif; ?>

    <section class="card" style="margin-top:18px;">
      <h3>Отдаёт <?php echo ex_h($exchange['club_from_name']); ?></h3>
      <?php if (empty($players_from)): ?><div class="empty-pl">Нет игроков</div><?php endif; ?>
      <?php foreach ($players_from as $p): ?>
        <iframe class="playerEmbedFrame"
                src="player.php?id=<?php echo intval($p['id']); ?>&embed=1"
                style="width:100%;border:0;display:block;background:transparent;height:900px;margin-bottom:10px;"
                scrolling="no"
                loading="lazy"></iframe>
      <?php endforeach; ?>
    </section>

    <section class="card" style="margin-top:14px;">
      <h3>Отдаёт <?php echo ex_h($exchange['club_to_name']); ?></h3>
      <?php if (empty($players_to)): ?><div class="empty-pl">Нет игроков</div><?php endif; ?>
      <?php foreach ($players_to as $p): ?>
        <iframe class="playerEmbedFrame"
                src="player.php?id=<?php echo intval($p['id']); ?>&embed=1"
                style="width:100%;border:0;display:block;background:transparent;height:900px;margin-bottom:10px;"
                scrolling="no"
                loading="lazy"></iframe>
      <?php endforeach; ?>
    </section>
  </main>
</div>

<script>
// Авто-ресайз iframe с player-карточкой по высоте контента (postMessage из player.php?embed=1)
(function(){
  window.addEventListener('message', function(e){
    var data = e && e.data;
    if (data && data.type === 'pm5_player_embed_height' && typeof data.height === 'number') {
      var frames = document.querySelectorAll('.playerEmbedFrame');
      for (var i = 0; i < frames.length; i++) {
        if (frames[i].contentWindow === e.source) {
          frames[i].style.height = (data.height + 8) + 'px';
          break;
        }
      }
    }
  });
})();
</script>
<?php require_once 'includes/reactions_ui.php'; ?>
</body>
</html>
