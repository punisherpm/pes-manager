<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/check_transfer_window.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$user = $_SESSION['user'];
$user_id = intval($user['id']);

function mb_h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function mb_money($v) {
    return pm5_format_millions((int)$v) . ' млн';
}

function mb_player_photo($player_id, $id_sofifa = null) {
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf_id = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf_id, 0, 3) . '/' . substr($sf_id, 3) . '/26_120.png');
    }
    $path = 'img/players/' . intval($player_id) . '.png';
    return file_exists($path) ? $path : 'img/players/default.png';
}

// pm5_get_current_window() считает окно живым до 23:59 последнего дня (аренды/обмены)
$current_tw = pm5_get_current_window();
if (!$current_tw) {
    pm5_error_page('Трансферное окно сейчас не активно. Дождитесь открытия нового окна.');
}
$current_tw_id   = intval($current_tw['id']);
$current_tw_name = isset($current_tw['name']) ? $current_tw['name'] : ('#' . $current_tw_id);

$query = "
    SELECT
        tl.*,
        p.name AS player_name,
        p.id_sofifa AS id_sofifa,
        p.position AS player_position,
        c.name AS seller_club_name,
        tb.bid_amount AS your_bid,
        tb.bid_time AS bid_time
    FROM transfer_listings tl
    JOIN players p ON tl.player_id = p.id
    LEFT JOIN users u ON tl.seller_id = u.id
    LEFT JOIN clubs c ON u.club_id = c.id
    LEFT JOIN (
        SELECT b1.listing_id, b1.bid_amount, b1.bid_time
        FROM transfer_bids b1
        INNER JOIN (
            SELECT listing_id, MAX(bid_time) AS max_time
            FROM transfer_bids
            WHERE bidder_id = $user_id
            GROUP BY listing_id
        ) b2 ON b1.listing_id = b2.listing_id AND b1.bid_time = b2.max_time
        WHERE b1.bidder_id = $user_id
    ) tb ON tb.listing_id = tl.id
    WHERE
        (tl.current_bidder_id = $user_id OR tb.listing_id IS NOT NULL)
        AND tl.transfer_window_id = $current_tw_id
    ORDER BY tl.created_at DESC
";

$result = mysql_query($query, $db);
if (!$result) {
    die('Ошибка запроса: ' . mysql_error());
}

// Группировка ставок: лидируете / перебили / завершённые
$bid_groups = array(
    'leading' => array('label' => 'Вы лидируете',  'accent' => '#B6FF3B', 'items' => array()),
    'outbid'  => array('label' => 'Вас перебили',  'accent' => '#fb923c', 'items' => array()),
    'ended'   => array('label' => 'Завершённые',   'accent' => '#8FA3C7', 'items' => array()),
);
$total_bids = 0;
while ($row = mysql_fetch_assoc($result)) {
    $total_bids++;
    $is_active = intval($row['active']) === 1;
    $is_leading = intval($row['current_bidder_id']) === $user_id;
    if (!$is_active) {
        $gk = 'ended';
    } elseif ($is_leading) {
        $gk = 'leading';
    } else {
        $gk = 'outbid';
    }
    $bid_groups[$gk]['items'][] = $row;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Мои ставки</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{ box-sizing:border-box; }
body{
  margin:0;
  min-height:100vh;
  font-family:var(--font-display);
  color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
    radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  padding:24px;
}
.container{
  max-width:1200px;
  margin:0 auto;
  padding:22px;
  border-radius:18px;
  background: linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border:1px solid var(--stroke);
  box-shadow:var(--shadow);
}
.topbar{
  display:flex;
  align-items:flex-start;
  justify-content:space-between;
  gap:12px;
  flex-wrap:wrap;
  border-bottom:1px solid rgba(22,32,51,.9);
  padding-bottom:14px;
}
h1{margin:0;font-size:20px;}
.sub{margin-top:6px;color:var(--muted);font-size:13px;}
.back{
  display:inline-flex;
  align-items:center;
  gap:8px;
  padding:10px 12px;
  border-radius:12px;
  border:1px solid var(--stroke2);
  background:rgba(5,10,18,.45);
  color:var(--text);
  text-decoration:none;
}
.back:hover{border-color:rgba(182,255,59,.35);}
.table-wrap{margin-top:16px;overflow:auto;border:1px solid var(--stroke2);border-radius:14px;}
table{width:100%;border-collapse:collapse;min-width:920px;}
thead th{
  text-align:left;
  font-size:12px;
  color:var(--muted);
  background: rgba(7,10,15,.55);
  padding:12px;
  border-bottom:1px solid var(--stroke2);
}
tbody td{
  padding:12px;
  border-bottom:1px solid rgba(22,32,51,.7);
  vertical-align:middle;
  font-size:14px;
}
tbody tr:hover{background:rgba(7,10,15,.35);}
a.lot{color:var(--text);text-decoration:none;border-bottom:1px solid rgba(182,255,59,0);}
a.lot:hover{border-bottom-color:rgba(182,255,59,.45);}
.badge{display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;font-weight:700;}
.badge.active{color:var(--lime);border:1px solid rgba(182,255,59,.35);background:rgba(182,255,59,.08);}
.badge.ended{color:#ff9cb0;border:1px solid rgba(255,77,109,.35);background:rgba(255,77,109,.08);}
.empty{margin-top:16px;padding:14px;border-radius:12px;border:1px dashed var(--stroke2);color:var(--muted);}
.muted{color:var(--muted);}

/* SQUAD-STYLE CARDS (как состав клуба) */
.squad-groups{display:flex;flex-direction:column;gap:24px;margin-top:16px;}
.squad-group-head{display:flex;align-items:center;gap:10px;margin:0 0 12px;}
.squad-group-title{font-size:13px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;}
.squad-group-count{font-size:11px;font-weight:700;color:var(--muted,#8b90a0);background:rgba(255,255,255,0.05);border:1px solid rgba(255,255,255,0.08);border-radius:999px;padding:1px 9px;}
.squad-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;}
.pcard{position:relative;display:flex;flex-direction:column;align-items:center;background:rgba(16,19,32,0.5);border:1px solid rgba(255,255,255,0.05);border-left:3px solid var(--accent,#8FA3C7);border-radius:14px;padding:34px 12px 12px;text-decoration:none;color:inherit;transition:border-color .2s,transform .2s;}
.pcard:hover{border-color:rgba(255,255,255,.13);transform:translateY(-2px);box-shadow:0 8px 32px rgba(0,0,0,.40);}
.pcard-photo{width:104px;height:104px;object-fit:contain;display:block;}
.pcard-name{margin-top:8px;font-size:14px;font-weight:800;color:var(--text-main,#f5f7ff);text-align:center;line-height:1.2;white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis;}
.pcard-sub{margin-top:3px;font-size:11px;color:var(--muted,#8b90a0);text-align:center;white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis;}
.pcard-badges{position:absolute;top:8px;left:8px;right:8px;display:flex;justify-content:flex-end;align-items:flex-start;gap:6px;pointer-events:none;}
.status-badge{font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;white-space:nowrap;display:inline-flex;align-items:center;gap:4px;}
.status-live{color:var(--lime,#b5ff3b);border:1px solid rgba(182,255,59,.30);background:rgba(182,255,59,.07);}
.status-ended{color:#ff9cb0;border:1px solid rgba(255,77,109,.30);background:rgba(255,77,109,.08);}
.dot-live{width:6px;height:6px;border-radius:50%;background:var(--lime,#b5ff3b);flex-shrink:0;animation:pm5pulse 2s ease infinite;}
@keyframes pm5pulse{0%,100%{opacity:1;}50%{opacity:.3;}}
.pcard-info{margin-top:10px;width:100%;display:flex;flex-direction:column;gap:2px;}
.pcard-row{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:3px 0;border-bottom:1px solid rgba(255,255,255,0.03);}
.pcard-row:last-child{border-bottom:none;}
.pcard-k{color:var(--muted,#8b90a0);text-transform:uppercase;font-size:9.5px;letter-spacing:.05em;white-space:nowrap;}
.pcard-v{font-weight:700;font-size:12px;color:var(--text-main,#f5f7ff);text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:62%;}
.pcard-v.hi{color:var(--lime,#b5ff3b);}
.pcard-v.dim{color:var(--muted,#8b90a0);font-weight:400;}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">
  <div class="topbar">
    <div>
      <h1>Мои ставки</h1>
      <div class="sub">Ставки в текущем ТО: <?php echo mb_h($current_tw_name); ?></div>
    </div>
    <a class="back" href="transfer_market.php">← Назад на трансферный рынок</a>
  </div>

  <?php if ($total_bids == 0): ?>
    <div class="empty">Вы ещё не делали ставок в текущем трансферном окне.</div>
  <?php else: ?>
    <div class="squad-groups">
      <?php foreach ($bid_groups as $gk => $grp): ?>
        <?php if (empty($grp['items'])) { continue; } ?>
        <div class="squad-group">
          <div class="squad-group-head">
            <span class="squad-group-title" style="color:<?php echo $grp['accent']; ?>;"><?php echo mb_h($grp['label']); ?></span>
            <span class="squad-group-count"><?php echo count($grp['items']); ?></span>
          </div>
          <div class="squad-grid">
            <?php foreach ($grp['items'] as $row):
                $is_active = intval($row['active']) === 1;
                $is_leading = intval($row['current_bidder_id']) === $user_id;
                $photo = mb_player_photo($row['player_id'], $row['id_sofifa']);
            ?>
            <a class="pcard" href="lot.php?id=<?php echo intval($row['id']); ?>" style="--accent:<?php echo $grp['accent']; ?>;">
              <div class="pcard-badges">
                <span class="status-badge <?php echo $is_active ? 'status-live' : 'status-ended'; ?>">
                  <?php if ($is_active): ?><span class="dot-live"></span><?php endif; ?>
                  <?php echo $is_active ? 'Активен' : 'Завершён'; ?>
                </span>
              </div>
              <img class="pcard-photo" src="<?php echo mb_h($photo); ?>" alt="">
              <div class="pcard-name"><?php echo mb_h($row['player_name']); ?></div>
              <div class="pcard-sub">
                <?php
                  $sub_parts = array();
                  if (!empty($row['player_position'])) $sub_parts[] = mb_h(pm5_display_position($row['player_position']));
                  if (!empty($row['seller_club_name'])) $sub_parts[] = mb_h($row['seller_club_name']);
                  echo implode(' · ', $sub_parts);
                ?>
              </div>
              <div class="pcard-info">
                <div class="pcard-row"><span class="pcard-k">Ваша ставка</span><span class="pcard-v <?php echo $row['your_bid'] !== null ? '' : 'dim'; ?>"><?php echo $row['your_bid'] !== null ? mb_h(mb_money($row['your_bid'])) : '—'; ?></span></div>
                <div class="pcard-row"><span class="pcard-k">Текущая</span><span class="pcard-v <?php echo $is_leading ? 'hi' : ''; ?>"><?php echo $row['current_bid'] !== null ? mb_h(mb_money($row['current_bid'])) : '—'; ?></span></div>
                <div class="pcard-row"><span class="pcard-k">Стартовая</span><span class="pcard-v"><?php echo mb_h(mb_money($row['start_price'])); ?></span></div>
                <div class="pcard-row"><span class="pcard-k">Завершение</span><span class="pcard-v"><?php echo mb_h(pm5_format_dt($row['expires_at'], 'd.m H:i')); ?></span></div>
              </div>
            </a>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
