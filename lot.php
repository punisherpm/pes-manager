<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/money_helpers.php';
require_once 'includes/finance_helpers.php';
require_once 'includes/reactions.php';

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    pm5_error_page('Неверный ID лота.');
}

$listing_id = intval($_GET['id']);
$user_id = $_SESSION['user']['id'];
$popup_message = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$is_admin = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');

function format_price($value) {
    return pm5_format_millions($value) . ' млн';
}

// Получение информации о лоте
$listing_res = mysql_query("
    SELECT tl.id, tl.player_id, tl.seller_id, tl.start_price, tl.current_bid, tl.current_bidder_id, tl.bid_step, tl.expires_at, tl.created_at, tl.removed_at, tl.active, tl.transfer_type, tl.is_buyout,
           p.name AS player_name, p.age, p.salary, p.position,
           c.id AS seller_club_id, c.name AS seller_club,
           u.username AS seller_name
    FROM transfer_listings tl
    JOIN players p ON tl.player_id = p.id
    LEFT JOIN users u ON tl.seller_id = u.id
    LEFT JOIN clubs c ON u.club_id = c.id
    WHERE tl.id = $listing_id
", $db);

if (!$listing_res || mysql_num_rows($listing_res) === 0) {
    pm5_error_page('Лот не найден.');
}

$listing = mysql_fetch_assoc($listing_res);
$current_bidder_id = isset($listing['current_bidder_id']) ? intval($listing['current_bidder_id']) : 0;
$transfer_type_raw = isset($listing['transfer_type']) ? (string)$listing['transfer_type'] : '';
$is_admin_cancelled = (strpos($transfer_type_raw, 'cancelled_admin') !== false);
$is_draft_listing = (strpos($transfer_type_raw, 'draft') === 0);
$is_released_listing = ($transfer_type_raw === 'released');
$is_buyout_listing = (intval($listing['is_buyout']) === 1);
if ($is_draft_listing) {
    $listing_type_label = 'Драфт';
} elseif ($is_released_listing) {
    $listing_type_label = 'Уволенный';
} elseif ($is_buyout_listing) {
    $listing_type_label = 'Выкуп';
} else {
    $listing_type_label = 'Аукцион';
}
$admin_cancel_type = $is_draft_listing ? 'draft' : 'listing';
$admin_cancel_label = $is_draft_listing ? '↩ Отменить драфт (админ)' : '↩ Отменить трансфер (админ)';

$seller_club_id = isset($listing['seller_club_id']) ? intval($listing['seller_club_id']) : 0;
$seller_club_name = isset($listing['seller_club']) ? trim((string)$listing['seller_club']) : '';
$seller_name = isset($listing['seller_name']) ? trim((string)$listing['seller_name']) : '';

if ($seller_club_name === '') {
    $seller_club_name = $is_draft_listing ? 'Свободный агент' : 'Неизвестный клуб';
}
if ($seller_name === '') {
    $seller_name = $is_draft_listing ? 'Система' : 'Неизвестный продавец';
}

// История ставок
$bids_res = mysql_query("
    SELECT b.id AS bid_id, b.bid_amount, b.bid_time, u.username AS bidder_username, u.id AS bidder_id,
           c.name AS bidder_club, c.id AS bidder_club_id
    FROM transfer_bids b
    JOIN users u ON b.bidder_id = u.id
    JOIN clubs c ON u.club_id = c.id
    WHERE b.listing_id = $listing_id
    ORDER BY b.bid_time DESC
", $db);

// Текущая ставка (как показывать)
$current_bid_html = "Ставок нет";
$has_bids = ($bids_res && mysql_num_rows($bids_res) > 0);

if ($has_bids) {
    // Берём последнюю (самую свежую) запись — bids_res уже DESC
    $last_bid = mysql_fetch_assoc($bids_res);

    $current_bid_html = format_price($listing['current_bid'])
        . " — <a class='pm5-link' href='club.php?club_id={$last_bid['bidder_club_id']}'>"
        . htmlspecialchars($last_bid['bidder_club'])
        . "</a> (<a class='pm5-link' href='profile.php?user_id={$last_bid['bidder_id']}'>"
        . htmlspecialchars($last_bid['bidder_username'])
        . "</a>)";

    // Вернём курсор в начало для вывода истории
    mysql_data_seek($bids_res, 0);
}

// Предзагрузка реакций: сам лот + все ставки по нему.
pm5_reactions_ensure_schema($db);
$reactions_preload = pm5_reactions_preload($db, 'lot', array($listing_id), $user_id);
$bid_ids = array();
$bidids_res = mysql_query("SELECT id FROM transfer_bids WHERE listing_id = $listing_id", $db);
if ($bidids_res) { while ($br = mysql_fetch_assoc($bidids_res)) { $bid_ids[] = intval($br['id']); } }
$reactions_preload = array_merge($reactions_preload, pm5_reactions_preload($db, 'bid', $bid_ids, $user_id));

$expires_ts = isset($listing['expires_at']) ? strtotime($listing['expires_at']) : time();
$lot_closed_at = '';
if (intval($listing['active']) === 0) {
    if (!empty($listing['removed_at'])) {
        $lot_closed_at = $listing['removed_at'];
    } elseif ($has_bids && isset($last_bid) && !empty($last_bid['bid_time'])) {
        $lot_closed_at = $last_bid['bid_time'];
    } elseif (!empty($listing['expires_at'])) {
        $lot_closed_at = $listing['expires_at'];
    } else {
        $lot_closed_at = date('Y-m-d H:i:s');
    }
}

$lot_created_at = !empty($listing['created_at']) ? $listing['created_at'] : (!empty($listing['expires_at']) ? $listing['expires_at'] : date('Y-m-d H:i:s'));

// Backward-compat alias: protects from notices if old template fragment still references legacy variable.
$transfer_completed_at = $lot_closed_at;

// Данные для окна расчёта защиты выкупа.
// Защитную ставку делает владелец игрока (seller) на выкупном лоте. При защите
// списывается: ранее начисленная прибыль с выкупа (отменяется) + цена защиты
// (ставка - зарплата*13). Зеркало логики transfer_bid.php.
$is_protection_bid = ($listing['seller_id'] == $user_id && $is_buyout_listing);
$defender_budget = 0;
$protection_income_reversal = 0;
$player_salary_abs = intval($listing['salary']);
if ($is_protection_bid) {
    $defender_club_id = intval($_SESSION['user']['club_id']);
    $def_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $defender_club_id LIMIT 1", $db);
    if ($def_bud_res && mysql_num_rows($def_bud_res) > 0) {
        $defender_budget = intval(mysql_result($def_bud_res, 0));
    }
    $buyout_cap = intval($listing['start_price']);
    $protection_income_reversal = pm5_net_after_tax(min(intval($listing['current_bid']), $buyout_cap));
    if ($protection_income_reversal < 0) $protection_income_reversal = 0;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Лот: <?php echo htmlspecialchars($listing['player_name']); ?></title>
<link rel="stylesheet" href="css/pm5-theme.css">

<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{
  font-family:var(--font-display);
  background:var(--bg-page);
  color:var(--text-main);
  -webkit-font-smoothing:antialiased;
  overflow-x:hidden;
}

/* Ambient */
.ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden;}
.ambient::before{content:'';position:absolute;top:-30vh;left:-20vw;width:80vw;height:80vh;background:radial-gradient(ellipse,rgba(181,255,59,0.04)0%,transparent 70%);}
.ambient::after{content:'';position:absolute;bottom:-20vh;right:-15vw;width:60vw;height:60vh;background:radial-gradient(ellipse,rgba(16,19,32,0.7)0%,transparent 70%);}

.page{position:relative;z-index:2;min-height:100vh;}
.container{max-width:1080px;margin:0 auto;padding:32px 24px 60px;animation:fadeUp .5s var(--ease-out) both;}
@keyframes fadeUp{from{opacity:0;transform:translateY(16px);}to{opacity:1;transform:translateY(0);}}

a{color:inherit;text-decoration:none;}
.pm5-link{color:var(--text-main);border-bottom:1px solid transparent;transition:border-color .2s;}
.pm5-link:hover{border-bottom-color:var(--border-glow);}

/* Hero header */
.hero{
  position:relative;
  border-radius:var(--radius-xl);
  background:var(--bg-glass-strong);
  backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);
  border:1px solid var(--border-subtle);
  box-shadow:var(--shadow-card);
  padding:24px;
  margin-bottom:18px;
  overflow:hidden;
}
.hero::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.18),transparent);}
.hero-row{display:flex;align-items:flex-start;justify-content:space-between;gap:24px;flex-wrap:wrap;}
.hero-left{min-width:0;flex:1 1 320px;}
.hero h1{
  margin:0;font-size:30px;font-weight:800;letter-spacing:-0.01em;line-height:1.15;
  background:linear-gradient(135deg,var(--text-main)20%,var(--accent)100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.meta{margin-top:10px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px;color:var(--text-muted);}
.dot{width:3px;height:3px;border-radius:50%;background:var(--text-muted);opacity:.6;}
.badge{
  display:inline-flex;align-items:center;gap:6px;
  padding:3px 10px;border-radius:var(--radius-pill);
  font-family:var(--font-mono);font-size:11px;font-weight:600;letter-spacing:0.04em;
  border:1px solid rgba(181,255,59,0.25);background:rgba(181,255,59,0.08);color:var(--accent);
}
.badge.lot{font-family:var(--font-mono);background:rgba(255,255,255,0.04);border-color:var(--border-subtle);color:var(--text-muted);}
.badge.danger{border-color:rgba(255,92,92,0.35);background:rgba(255,92,92,0.10);color:var(--danger);}

.kpis{display:flex;gap:10px;flex-wrap:wrap;}
.kpi{
  min-width:200px;padding:14px 16px;border-radius:var(--radius-lg);
  background:rgba(5,10,18,0.45);border:1px solid var(--border-subtle);
}
.kpi .lbl{font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-muted);}
.kpi .val{display:block;margin-top:6px;font-family:var(--font-mono);font-size:22px;font-weight:600;color:var(--text-main);}
.kpi .val.accent{color:var(--accent);text-shadow:0 0 18px rgba(181,255,59,.18);}

/* Info grid */
.panel{
  position:relative;
  border-radius:var(--radius-xl);
  background:var(--bg-glass-strong);
  backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  border:1px solid var(--border-subtle);
  box-shadow:var(--shadow-card);
  padding:20px;margin-bottom:18px;
  overflow:hidden;
}
.panel::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.12),transparent);}

.panel-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;}
.panel-title{margin:0;font-size:14px;font-weight:700;letter-spacing:0.01em;}
.muted{color:var(--text-muted);font-size:13px;}

.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;}
.stat{
  padding:12px 14px;border-radius:var(--radius-md);
  background:rgba(10,13,24,0.55);border:1px solid var(--border-subtle);
}
.stat .lbl{display:block;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-muted);}
.stat .val{display:block;margin-top:5px;font-size:14px;font-weight:700;color:var(--text-main);}
.stat .val.mono{font-family:var(--font-mono);font-weight:600;}

.kv-row{margin-top:12px;font-size:13px;color:var(--text-muted);padding-top:12px;border-top:1px solid var(--border-subtle);}
.kv-row strong{color:var(--text-main);font-weight:600;}

/* Action / bid form */
.bid-form{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
.input{
  flex:1 1 220px;min-width:200px;
  padding:12px 14px;border-radius:var(--radius-md);
  background:rgba(5,10,18,0.55);border:1px solid var(--border-subtle);
  color:var(--text-main);font-family:var(--font-mono);font-size:14px;outline:none;
  transition:border-color .2s,box-shadow .2s;
}
.input::placeholder{color:var(--text-muted);opacity:.7;}
.input:focus{border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-glow);}

.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  padding:11px 18px;border-radius:var(--radius-md);
  font-family:var(--font-display);font-weight:600;font-size:13px;
  letter-spacing:0.02em;cursor:pointer;border:1px solid var(--border-subtle);
  background:rgba(255,255,255,0.03);color:var(--text-main);
  text-decoration:none;transition:all .2s var(--ease-out);
}
.btn:hover{border-color:var(--border-glow);background:rgba(181,255,59,0.06);transform:translateY(-1px);}
.btn-primary{
  background:rgba(181,255,59,0.10);border-color:rgba(181,255,59,0.35);color:var(--accent);font-weight:700;
}
.btn-primary:hover{background:rgba(181,255,59,0.18);box-shadow:var(--shadow-accent);}
.btn-danger{border-color:rgba(255,92,92,0.35);color:var(--danger);background:rgba(255,92,92,0.06);}
.btn-danger:hover{background:rgba(255,92,92,0.12);}

.notice{
  padding:12px 14px;border-radius:var(--radius-md);
  background:rgba(181,255,59,0.06);border:1px solid rgba(181,255,59,0.2);
  color:var(--accent);font-size:13px;font-weight:600;
}
.notice.danger{background:rgba(255,92,92,0.08);border-color:rgba(255,92,92,0.25);color:var(--danger);}
.notice.muted{background:rgba(255,255,255,0.03);border-color:var(--border-subtle);color:var(--text-muted);font-weight:500;}

/* History */
.history{display:flex;flex-direction:column;gap:8px;max-height:380px;overflow-y:auto;padding-right:6px;}
.history::-webkit-scrollbar{width:4px;}
.history::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.08);border-radius:4px;}
.bid-row{
  display:flex;align-items:center;justify-content:space-between;gap:10px;
  padding:10px 14px;border-radius:var(--radius-md);
  background:rgba(10,13,24,0.55);border:1px solid var(--border-subtle);
  font-size:13px;
}
.bid-row .who{display:flex;flex-direction:column;gap:2px;min-width:0;}
.bid-row .who b{font-weight:600;color:var(--text-main);}
.bid-row .who .small{font-size:11px;color:var(--text-muted);}
.bid-row .amt{font-family:var(--font-mono);font-weight:600;color:var(--accent);font-size:14px;white-space:nowrap;}
.bid-row .when{font-family:var(--font-mono);font-size:11px;color:var(--text-muted);white-space:nowrap;}

.empty{padding:18px;text-align:center;color:var(--text-muted);font-size:13px;}

.back{margin-top:12px;display:flex;justify-content:center;}

@media(max-width:760px){
  .stats{grid-template-columns:1fr 1fr;}
  .kpi{min-width:100%;}
  .hero h1{font-size:24px;}
}
@media(max-width:480px){
  .stats{grid-template-columns:1fr;}
  .bid-row{flex-wrap:wrap;}
}

/* Protection cost modal */
.pm5-modal-overlay{
  position:fixed;inset:0;z-index:1000;display:none;
  align-items:center;justify-content:center;padding:20px;
  background:rgba(2,4,8,0.72);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);
  animation:fadeUp .25s var(--ease-out) both;
}
.pm5-modal-overlay.open{display:flex;}
.pm5-modal{
  width:100%;max-width:440px;
  border-radius:var(--radius-xl);
  background:var(--bg-glass-strong);
  backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);
  border:1px solid var(--border-subtle);box-shadow:var(--shadow-card);
  padding:22px;position:relative;overflow:hidden;
}
.pm5-modal::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.25),transparent);}
.pm5-modal h3{display:flex;align-items:center;gap:9px;margin:0 0 4px;font-size:17px;font-weight:800;}
.pm5-modal h3 i{color:var(--accent);}
.pm5-modal .sub{font-size:12.5px;color:var(--text-muted);margin-bottom:16px;}
.calc-row{
  display:flex;align-items:center;justify-content:space-between;gap:12px;
  padding:10px 0;font-size:14px;
}
.calc-row + .calc-row{border-top:1px solid var(--border-subtle);}
.calc-row .lbl{color:var(--text-muted);}
.calc-row .lbl .hint{display:block;font-size:11px;opacity:.7;margin-top:2px;}
.calc-row .num{font-family:var(--font-mono);font-weight:600;color:var(--text-main);white-space:nowrap;}
.calc-row.deduct .num{color:var(--danger);}
.calc-row.total{
  margin-top:6px;padding:14px;border-top:1px solid var(--border-glow);
  background:rgba(181,255,59,0.06);border-radius:var(--radius-md);
}
.calc-row.total .lbl{color:var(--text-main);font-weight:700;}
.calc-row.total .num{font-size:18px;color:var(--accent);}
.calc-row.total.negative .num{color:var(--danger);}
.modal-warn{
  margin-top:12px;padding:10px 12px;border-radius:var(--radius-md);
  background:rgba(255,92,92,0.08);border:1px solid rgba(255,92,92,0.25);
  color:var(--danger);font-size:12.5px;font-weight:600;display:none;
}
.modal-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:18px;}
</style>
</head>

<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="container">

  <!-- HERO -->
  <section class="hero">
    <div class="hero-row">
      <div class="hero-left">
        <h1><a class="pm5-link" href="player.php?id=<?php echo $listing['player_id']; ?>"><?php echo htmlspecialchars($listing['player_name']); ?></a></h1>
        <div class="meta">
          <span class="badge">
            <?php
              $type_icon = 'fa-gavel';
              if ($is_draft_listing) $type_icon = 'fa-wand-magic-sparkles';
              elseif ($is_released_listing) $type_icon = 'fa-user-slash';
              elseif ($is_buyout_listing) $type_icon = 'fa-shield-halved';
            ?>
            <i class="fas <?php echo $type_icon; ?>"></i>
            <?php echo htmlspecialchars($listing_type_label); ?>
          </span>
          <span class="badge lot">№<?php echo intval($listing['id']); ?></span>
          <span class="dot"></span>
          <span>продавец:</span>
          <?php if ($seller_club_id > 0): ?>
            <a class="pm5-link" href="club.php?club_id=<?php echo $seller_club_id; ?>"><?php echo htmlspecialchars($seller_club_name, ENT_QUOTES, 'UTF-8'); ?></a>
          <?php else: ?>
            <?php echo htmlspecialchars($seller_club_name, ENT_QUOTES, 'UTF-8'); ?>
          <?php endif; ?>
          <span class="muted">(<?php echo htmlspecialchars($seller_name, ENT_QUOTES, 'UTF-8'); ?>)</span>
        </div>
      </div>

      <div class="kpis">
        <div class="kpi">
          <span class="lbl">Текущая ставка</span>
          <span class="val accent"><?php echo $has_bids ? format_price($listing['current_bid']) : '—'; ?></span>
        </div>
        <div class="kpi">
          <?php if (intval($listing['active']) === 1): ?>
            <span class="lbl">До завершения</span>
            <span class="val" id="countdown">--:--:--</span>
          <?php else: ?>
            <span class="lbl"><?php echo $is_admin_cancelled ? 'Отменён' : 'Завершён'; ?></span>
            <span class="val" style="font-size:15px;"><?php echo htmlspecialchars(pm5_format_dt($lot_closed_at, 'd.m.Y H:i')); ?></span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </section>

  <!-- INFO -->
  <section class="panel">
    <div class="panel-head"><h2 class="panel-title">Информация о лоте</h2></div>
    <div class="stats">
      <div class="stat"><span class="lbl">Возраст</span><span class="val"><?php echo intval($listing['age']); ?></span></div>
      <div class="stat"><span class="lbl">Позиция</span><span class="val"><?php echo htmlspecialchars(pm5_display_position($listing['position'])); ?></span></div>
      <div class="stat"><span class="lbl">Зарплата</span><span class="val mono"><?php echo pm5_format_salary($listing['salary']); ?></span></div>
      <div class="stat"><span class="lbl">Стартовая цена</span><span class="val mono"><?php echo format_price($listing['start_price']); ?></span></div>
      <div class="stat"><span class="lbl">Шаг ставки</span><span class="val mono"><?php echo format_price($listing['bid_step']); ?></span></div>
      <div class="stat"><span class="lbl">Истекает</span><span class="val mono" style="font-size:12.5px;"><?php echo htmlspecialchars(pm5_format_dt($listing['expires_at'], 'd.m.Y H:i')); ?></span></div>
    </div>
    <?php if ($has_bids): ?>
      <div class="kv-row"><strong>Лидер:</strong> <?php echo $current_bid_html; ?></div>
    <?php endif; ?>
    <div class="ent-reactions" data-target-type="lot" data-target-id="<?php echo intval($listing['id']); ?>" style="margin-top:14px;"></div>
  </section>

  <!-- ACTION -->
  <?php
  $can_withdraw = ($listing['seller_id'] == $user_id && $listing['active'] == 1 && floatval($listing['current_bid']) == 0);
  ?>
  <?php if (intval($listing['active']) === 1): ?>
    <section class="panel">
      <div class="panel-head">
        <h2 class="panel-title">Сделать ставку</h2>
        <span class="muted">Сумма в миллионах · кратно 0.5</span>
      </div>

      <?php if ($current_bidder_id === intval($user_id)): ?>
        <div class="notice">Ваша ставка ещё никем не перебита.</div>
      <?php elseif ($listing['seller_id'] == $user_id && !$is_buyout_listing): ?>
        <div class="notice muted">Это ваш лот — ставить нельзя.</div>
      <?php else: ?>
        <form method="post" action="transfer_bid.php" class="bid-form" id="bidForm">
          <input type="hidden" name="listing_id" value="<?php echo $listing_id; ?>">
          <input class="input" type="number" name="bid_million" id="bidInput" min="0.5" step="0.5" required placeholder="Ваша ставка (млн)">
          <button class="btn btn-primary" type="submit"><i class="fas <?php echo $is_protection_bid ? 'fa-shield-halved' : 'fa-gavel'; ?>"></i> <?php echo $is_protection_bid ? 'Защитить игрока' : 'Сделать ставку'; ?></button>
        </form>
      <?php endif; ?>

      <?php if ($can_withdraw || $is_admin): ?>
        <div style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <?php if ($can_withdraw): ?>
            <form action="withdraw_transfer.php" method="post" style="margin:0;">
              <input type="hidden" name="listing_id" value="<?php echo $listing_id; ?>">
              <button class="btn btn-danger" type="submit"><i class="fas fa-xmark"></i> Снять с трансфера</button>
            </form>
            <span class="muted">Доступно, пока нет ставок</span>
          <?php endif; ?>
          <?php if ($is_admin): ?>
            <a class="btn btn-danger" href="admin_cancel_transfer.php?type=<?php echo urlencode($admin_cancel_type); ?>&id=<?php echo intval($listing_id); ?>"><i class="fas fa-rotate-left"></i> <?php echo htmlspecialchars(trim(str_replace('↩','',$admin_cancel_label))); ?></a>
          <?php endif; ?>
        </div>
        <?php if ($can_withdraw): ?>
          <div style="margin-top:12px;">
            <div class="muted" style="margin-bottom:6px;">Изменить стартовую цену (можно через 6 ч после выставления или прошлой смены, пока нет ставок)</div>
            <form action="edit_listing.php" method="post" style="margin:0;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
              <input type="hidden" name="listing_id" value="<?php echo $listing_id; ?>">
              <input class="input" type="number" name="start_price" step="0.5" min="0.5" required
                     value="<?php echo htmlspecialchars(pm5_format_millions_precise($listing['start_price']), ENT_QUOTES, 'UTF-8'); ?>"
                     placeholder="Старт (млн)" style="max-width:140px;">
              <input class="input" type="number" name="bid_step" step="1" min="1" max="5" required
                     value="<?php echo intval($listing['bid_step'] / 1000000); ?>"
                     placeholder="Шаг (1–5)" style="max-width:120px;">
              <button class="btn btn-primary" type="submit"><i class="fas fa-pen"></i> Изменить цену</button>
            </form>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  <?php else: ?>
    <section class="panel">
      <div class="panel-head">
        <h2 class="panel-title"><?php echo $is_admin_cancelled ? 'Трансфер отменён' : 'Трансфер завершён'; ?></h2>
        <span class="badge danger"><i class="fas fa-flag-checkered"></i> Закрыт</span>
      </div>
      <div class="stats">
        <div class="stat"><span class="lbl">Лот создан</span><span class="val mono" style="font-size:13px;"><?php echo htmlspecialchars(pm5_format_dt($lot_created_at, 'd.m.Y H:i')); ?></span></div>
        <div class="stat"><span class="lbl">Лот закрыт</span><span class="val mono" style="font-size:13px;"><?php echo htmlspecialchars(pm5_format_dt($lot_closed_at, 'd.m.Y H:i')); ?></span></div>
        <div class="stat"><span class="lbl">Финальная ставка</span><span class="val mono"><?php echo $has_bids ? format_price($listing['current_bid']) : '—'; ?></span></div>
      </div>
      <?php if ($is_admin && $current_bidder_id > 0 && intval($listing['current_bid']) > 0): ?>
        <div style="margin-top:14px;">
          <a class="btn btn-danger" href="admin_cancel_transfer.php?type=<?php echo urlencode($admin_cancel_type); ?>&id=<?php echo intval($listing_id); ?>"><i class="fas fa-rotate-left"></i> <?php echo htmlspecialchars(trim(str_replace('↩','',$admin_cancel_label))); ?></a>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <!-- HISTORY -->
  <section class="panel">
    <div class="panel-head">
      <h2 class="panel-title">История ставок</h2>
      <span class="muted"><?php echo $has_bids ? mysql_num_rows($bids_res) . ' записей' : '0 записей'; ?></span>
    </div>
    <?php if ($has_bids): ?>
      <div class="history">
        <?php while ($row = mysql_fetch_assoc($bids_res)): ?>
          <div class="bid-row">
            <div class="who">
              <b><a class="pm5-link" href="profile.php?user_id=<?php echo intval($row['bidder_id']); ?>"><?php echo htmlspecialchars($row['bidder_username']); ?></a></b>
              <span class="small"><a class="pm5-link" href="club.php?club_id=<?php echo intval($row['bidder_club_id']); ?>"><?php echo htmlspecialchars($row['bidder_club']); ?></a></span>
            </div>
            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
              <span class="amt"><?php echo format_price($row['bid_amount']); ?></span>
              <span class="when"><?php echo htmlspecialchars(pm5_format_dt($row['bid_time'], 'd.m.Y H:i')); ?></span>
              <div class="ent-reactions" data-target-type="bid" data-target-id="<?php echo intval($row['bid_id']); ?>"></div>
            </div>
          </div>
        <?php endwhile; ?>
      </div>
    <?php else: ?>
      <div class="empty">Пока нет ставок.</div>
    <?php endif; ?>
  </section>

  <!-- Карточка игрока (встроена из player.php в embed-режиме) -->
  <section class="player-embed-wrap" style="margin-top:18px;">
    <iframe id="playerEmbedFrame"
            src="player.php?id=<?php echo intval($listing['player_id']); ?>&embed=1"
            style="width:100%;border:0;display:block;background:transparent;"
            scrolling="no"
            loading="lazy"></iframe>
  </section>

  <div class="back">
    <a class="btn" href="transfer_market.php"><i class="fas fa-arrow-left"></i> На трансферный рынок</a>
  </div>

</div>
</div>

<?php if ($is_protection_bid): ?>
<!-- Окно расчёта стоимости защиты -->
<div class="pm5-modal-overlay" id="protectModal">
  <div class="pm5-modal" role="dialog" aria-modal="true">
    <h3><i class="fas fa-shield-halved"></i> Защита игрока</h3>
    <div class="sub">Проверьте, как защита отразится на бюджете клуба.</div>

    <div class="calc-row">
      <span class="lbl">Бюджет сейчас</span>
      <span class="num" id="calcBudget">—</span>
    </div>
    <div class="calc-row deduct">
      <span class="lbl">− Списание прибыли с выкупа<span class="hint">отмена ранее начисленного дохода</span></span>
      <span class="num" id="calcReversal">—</span>
    </div>
    <div class="calc-row deduct">
      <span class="lbl">− Цена защиты<span class="hint">ставка − зарплата × 13</span></span>
      <span class="num" id="calcProtection">—</span>
    </div>
    <div class="calc-row total" id="calcTotalRow">
      <span class="lbl">Итоговый бюджет после защиты</span>
      <span class="num" id="calcTotal">—</span>
    </div>

    <div class="modal-warn" id="calcWarn"><i class="fas fa-triangle-exclamation"></i> Недостаточно бюджета для этой защиты.</div>

    <div class="modal-actions">
      <button type="button" class="btn" id="protectCancel">Отмена</button>
      <button type="button" class="btn btn-primary" id="protectConfirm"><i class="fas fa-shield-halved"></i> Подтвердить защиту</button>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
// Авто-ресайз iframe с player-карточкой по высоте контента (postMessage из player.php?embed=1)
(function(){
  var frame = document.getElementById('playerEmbedFrame');
  if (!frame) return;
  window.addEventListener('message', function(e){
    var data = e && e.data;
    if (data && data.type === 'pm5_player_embed_height' && typeof data.height === 'number') {
      frame.style.height = (data.height + 8) + 'px';
    }
  });
  // Начальная высота — на случай если postMessage запоздал
  frame.style.height = '900px';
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

(function(){
  var expires = <?php echo intval($expires_ts); ?>; // seconds
  var el = document.getElementById('countdown');
  if (!el) return;

  function tick(){
    var now = Math.floor(Date.now()/1000);
    var diff = expires - now;
    if(diff < 0) diff = 0;

    var h = Math.floor(diff / 3600);
    var m = Math.floor((diff % 3600) / 60);
    var s = diff % 60;

    el.textContent =
      String(h).padStart(2,'0') + ':' +
      String(m).padStart(2,'0') + ':' +
      String(s).padStart(2,'0');
  }

  tick();
  setInterval(tick, 1000);
})();
</script>

<?php if ($is_protection_bid): ?>
<script>
(function(){
  var protection = {
    budget: <?php echo intval($defender_budget); ?>,
    salary: <?php echo intval($player_salary_abs); ?>,
    reversal: <?php echo intval($protection_income_reversal); ?>
  };

  var form    = document.getElementById('bidForm');
  var input   = document.getElementById('bidInput');
  var overlay = document.getElementById('protectModal');
  if (!form || !input || !overlay) return;

  var elBudget     = document.getElementById('calcBudget');
  var elReversal   = document.getElementById('calcReversal');
  var elProtection = document.getElementById('calcProtection');
  var elTotal      = document.getElementById('calcTotal');
  var elTotalRow   = document.getElementById('calcTotalRow');
  var elWarn       = document.getElementById('calcWarn');
  var btnConfirm   = document.getElementById('protectConfirm');
  var btnCancel    = document.getElementById('protectCancel');

  var confirmed = false;

  // Зеркало pm5_parse_million_input: млн → абсолют, округление до 0.5 млн.
  function parseMillionInput(raw){
    raw = String(raw).trim();
    if (raw === '') return 0;
    var normalized = raw.replace(/[\s']/g, '');
    var hasDec = normalized.indexOf(',') !== -1 || normalized.indexOf('.') !== -1;
    normalized = normalized.replace(',', '.');
    var num = parseFloat(normalized);
    if (isNaN(num)) return 0;
    var amount;
    if (hasDec) amount = num * 1e6;
    else if (num >= 100000) amount = num;
    else amount = num * 1e6;
    return Math.round(amount / 500000) * 500000;
  }

  // Зеркало pm5_format_millions.
  function fmt(abs){
    abs = Math.round(abs / 500000) * 500000;
    var m = abs / 1e6;
    if (Math.abs(m - Math.round(m)) < 0.00001) return String(Math.round(m));
    return String(m).replace('.', ',');
  }

  function recalc(){
    var bidAbs   = parseMillionInput(input.value);
    var protCost = Math.max(0, bidAbs - protection.salary * 13);
    var total    = protection.budget - protection.reversal - protCost;

    elBudget.textContent     = fmt(protection.budget) + ' млн';
    elReversal.textContent   = '−' + fmt(protection.reversal) + ' млн';
    elProtection.textContent = '−' + fmt(protCost) + ' млн';
    elTotal.textContent      = fmt(total) + ' млн';

    var insufficient = total < 0;
    elTotalRow.classList.toggle('negative', insufficient);
    elWarn.style.display = insufficient ? 'block' : 'none';
    btnConfirm.disabled = insufficient;
    btnConfirm.style.opacity = insufficient ? '0.5' : '';
    btnConfirm.style.pointerEvents = insufficient ? 'none' : '';
  }

  function openModal(){ recalc(); overlay.classList.add('open'); }
  function closeModal(){ overlay.classList.remove('open'); }

  form.addEventListener('submit', function(e){
    if (confirmed) return; // повторная отправка после подтверждения — пропускаем
    e.preventDefault();
    openModal();
  });

  btnConfirm.addEventListener('click', function(){
    confirmed = true;
    closeModal();
    form.submit();
  });

  btnCancel.addEventListener('click', closeModal);
  overlay.addEventListener('click', function(e){ if (e.target === overlay) closeModal(); });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape') closeModal(); });
})();
</script>
<?php endif; ?>

<?php require_once 'includes/reactions_ui.php'; ?>
</body>
</html>
