<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/money_helpers.php';
require_once 'includes/reactions.php';

if (!isset($_SESSION['user']['id'])) die('Нет доступа.');
$user_id = intval($_SESSION['user']['id']);
$club_id = intval($_SESSION['user']['club_id']);
$is_admin = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');
$listing_id = intval(isset($_GET['id']) ? $_GET['id'] : 0);
$popup_message = isset($_GET['msg']) ? trim($_GET['msg']) : '';

$res = mysql_query("SELECT l.*, p.name AS player_name, p.age, p.position, p.salary, p.nationality, p.id_sofifa, c.name AS lender_club_name
                    FROM transfer_loan_listings l
                    JOIN players p ON p.id=l.player_id
                    JOIN clubs c ON c.id=l.lender_club_id
                    WHERE l.id=$listing_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res) == 0) die('Лот аренды не найден.');
$lot = mysql_fetch_assoc($res);

$bids = mysql_query("SELECT b.*, u.username, c.name AS club_name
                    FROM transfer_loan_bids b
                    JOIN users u ON u.id=b.bidder_user_id
                    JOIN clubs c ON c.id=b.bidder_club_id
                    WHERE b.listing_id=$listing_id
                    ORDER BY b.bid_amount DESC, b.bid_time ASC", $db);

$is_current_bidder = (intval($lot['current_bidder_club_id']) === $club_id);

// Предзагрузка реакций: сам лот аренды + ставки по нему.
pm5_reactions_ensure_schema($db);
$reactions_preload = pm5_reactions_preload($db, 'loan_lot', array($listing_id), $user_id);
$loan_bid_ids = array();
$lbids_res = mysql_query("SELECT id FROM transfer_loan_bids WHERE listing_id = $listing_id", $db);
if ($lbids_res) { while ($lb = mysql_fetch_assoc($lbids_res)) { $loan_bid_ids[] = intval($lb['id']); } }
$reactions_preload = array_merge($reactions_preload, pm5_reactions_preload($db, 'loan_bid', $loan_bid_ids, $user_id));
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Лот аренды: <?php echo htmlspecialchars($lot['player_name']); ?></title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{box-sizing:border-box}
body{
  margin:0; min-height:100vh; font-family:var(--font-display);
  color:var(--text-main);
  background:radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
             radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
             linear-gradient(180deg,var(--bg0),var(--bg1));
  padding:24px;
}
.container{
  max-width:900px; margin:auto; border-radius:18px; padding:22px;
  background:linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border:1px solid var(--stroke);
}
h1{margin:0 0 14px;font-size:22px}
.muted{color:var(--muted)}
.panel{background:rgba(5,10,18,.45);border:1px solid rgba(22,32,51,.9);border-radius:16px;padding:14px;margin-bottom:14px}
.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 14px}
.row{font-size:14px;color:rgba(143,163,199,.92)}
.row strong{color:var(--text)}
.form{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.input{padding:10px 12px;border-radius:14px;border:1px solid var(--stroke);background:rgba(5,10,18,.55);color:var(--text);font-size:14px;outline:0;width:230px}
.btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 12px;border-radius:14px;border:1px solid rgba(22,32,51,.9);background:rgba(5,10,18,.3);color:var(--text);text-decoration:none;font-weight:700}
.btn:hover{border-color:rgba(182,255,59,.4)}
.list{list-style:none;padding:0;margin:0;display:flex;flex-direction:column;gap:8px}
.list li{padding:10px 12px;border-radius:14px;background:rgba(7,10,15,.28);border:1px solid rgba(22,32,51,.9);font-size:14px}
.badge{display:inline-block;margin-left:8px;padding:4px 8px;border-radius:999px;border:1px solid rgba(182,255,59,.4);color:var(--lime);font-size:12px}
.actions{display:flex;gap:10px;flex-wrap:wrap}
.pcard{display:flex;gap:16px;align-items:center;padding:14px;border-radius:16px;background:rgba(5,10,18,.45);border:1px solid rgba(22,32,51,.9);margin-bottom:14px;}
.pcard-photo{width:96px;height:96px;object-fit:contain;background:linear-gradient(145deg,#1d2235,#0b0d18);border-radius:14px;border:1px solid rgba(255,255,255,0.08);flex-shrink:0;}
.pcard-body{flex:1;min-width:0;}
.pcard-link{color:var(--text);font-weight:700;font-size:18px;text-decoration:none;}
.pcard-link:hover{color:var(--lime);}
.pcard-meta{margin-top:6px;font-size:13px;color:rgba(143,163,199,.92);display:flex;flex-wrap:wrap;gap:10px;}
.pcard-meta b{color:var(--text);font-weight:600;}
@media (max-width: 820px){.grid{grid-template-columns:1fr}.pcard{flex-direction:column;text-align:center;}}
</style>
</head>
<body>
<div class="container">
  <h1>Лот аренды: <?php echo htmlspecialchars($lot['player_name']); ?></h1>
  <div class="sub" style="color:var(--muted);margin:-8px 0 14px;">Тип: <b style="color:var(--lime);">Аренда</b></div>

  <div class="panel">
    <div class="grid">
      <div class="row"><strong>Игрок:</strong> <a class="muted" style="color:var(--lime);" href="player.php?id=<?php echo intval($lot['player_id']); ?>"><?php echo htmlspecialchars($lot['player_name']); ?></a></div>
      <div class="row"><strong>Клуб:</strong> <?php echo htmlspecialchars($lot['lender_club_name']); ?></div>
      <div class="row"><strong>Мин. компенсация:</strong> <?php echo number_format($lot['start_price']/1000000,2); ?> млн</div>
      <div class="row"><strong>До:</strong> <?php echo htmlspecialchars(pm5_format_dt($lot['expires_at'], 'd.m.Y H:i')); ?></div>
      <div class="row"><strong>Статус:</strong> <?php echo htmlspecialchars($lot['status']); ?></div>
    </div>
    <div class="ent-reactions" data-target-type="loan_lot" data-target-id="<?php echo intval($listing_id); ?>" style="margin-top:12px;"></div>
  </div>

  <?php if ($lot['status'] === 'active' && $club_id !== intval($lot['lender_club_id'])): ?>
  <div class="panel">
    <?php if ($is_current_bidder): ?>
      <span class="muted">Ваша ставка ещё никем не перебита.</span>
    <?php else: ?>
    <form class="form" method="post" action="loan_bid.php">
      <input type="hidden" name="listing_id" value="<?php echo $listing_id; ?>">
      <input class="input" type="number" name="bid_amount"
             min="<?php echo intval($lot['start_price']) === 0 ? '0' : '1'; ?>"
             max="5" step="0.5" required
             placeholder="<?php echo intval($lot['start_price']) === 0 ? 'Компенсация (0 = бесплатно)' : 'Компенсация, млн'; ?>">
      <button class="btn" type="submit">Сделать ставку на аренду</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php
    $no_bids = (!$bids || mysql_num_rows($bids) === 0);
    if ($bids) mysql_data_seek($bids, 0);
    $is_lender = ($club_id === intval($lot['lender_club_id']));
  ?>
  <?php if ($lot['status'] === 'active' && $is_lender && $no_bids): ?>
  <div class="panel">
    <form method="post" action="loan_remove_listing.php" onsubmit="return confirm('Снять лот аренды с рынка?');">
      <input type="hidden" name="listing_id" value="<?php echo $listing_id; ?>">
      <button class="btn" style="border-color:rgba(255,107,107,.5);color:#ffb3b3;" type="submit">✕ Снять с рынка</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($is_admin): ?>
  <div class="panel">
    <a class="btn" style="border-color:rgba(255,107,107,.5);color:#ffb3b3;" href="admin_cancel_transfer.php?type=loan&id=<?php echo intval($listing_id); ?>">↩ Отменить аренду (админ)</a>
  </div>
  <?php endif; ?>

  <div class="panel">
    <?php if ($lot['status'] === 'active' && $club_id === intval($lot['lender_club_id'])): ?>
      <div class="muted" style="margin-bottom:10px;">Выберите клуб-арендатора:</div>
    <?php endif; ?>

    <ul class="list">
      <?php if ($bids && mysql_num_rows($bids) > 0): ?>
        <?php while($b = mysql_fetch_assoc($bids)): ?>
          <li>
            <strong><?php echo htmlspecialchars($b['club_name']); ?></strong>
            — <?php echo number_format($b['bid_amount']/1000000,2); ?> млн
            <span class="muted">(<?php echo htmlspecialchars(pm5_format_dt($b['bid_time'], 'd.m.Y H:i')); ?>)</span>

            <?php if ($lot['status'] === 'active' && $club_id === intval($lot['lender_club_id'])): ?>
              <span class="actions" style="margin-top:8px;display:inline-flex;">
                <a class="btn" href="loan_select_bid.php?listing_id=<?php echo $listing_id; ?>&bid_id=<?php echo intval($b['id']); ?>">Выбрать</a>
              </span>
            <?php endif; ?>
            <div class="ent-reactions" data-target-type="loan_bid" data-target-id="<?php echo intval($b['id']); ?>" style="margin-top:8px;"></div>
          </li>
        <?php endwhile; ?>
      <?php else: ?>
        <li class="muted">Ставок пока нет.</li>
      <?php endif; ?>
    </ul>
  </div>

  <!-- Карточка игрока (встроена из player.php в embed-режиме) -->
  <section class="player-embed-wrap" style="margin-bottom:14px;">
    <iframe class="playerEmbedFrame"
            src="player.php?id=<?php echo intval($lot['player_id']); ?>&embed=1"
            style="width:100%;border:0;display:block;background:transparent;height:900px;"
            scrolling="no"
            loading="lazy"></iframe>
  </section>

  <a class="btn" href="transfer_market.php">Назад на рынок</a>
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

<script>
(function(){
  var popupMessage = <?php echo json_encode($popup_message); ?>;
  if (popupMessage) {
    alert(popupMessage);
    var cleanUrl = window.location.pathname + '?id=' + <?php echo intval($listing_id); ?>;
    window.history.replaceState({}, document.title, cleanUrl);
  }
})();
</script>
<?php require_once 'includes/reactions_ui.php'; ?>
</body>
</html>
