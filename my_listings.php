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

$user    = $_SESSION['user'];
$user_id = intval($user['id']);
$club_id = intval($user['club_id']);

function ml_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ml_money($v) { return pm5_format_millions((int)$v) . ' млн'; }

function ml_player_photo($player_id, $id_sofifa = null) {
    // Приоритет — фото с CDN Sofifa (как на трансферном рынке)
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf_id = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return 'draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf_id, 0, 3) . '/' . substr($sf_id, 3) . '/26_120.png');
    }
    $path = 'img/players/' . intval($player_id) . '.png';
    return file_exists($path) ? $path : 'img/players/default.png';
}

function ml_fetch_players_map($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) $ids[$id] = true;
    }
    if (empty($ids)) return array();
    $id_list = implode(',', array_keys($ids));
    $res = mysql_query("SELECT id, name FROM players WHERE id IN ($id_list)", $db);
    $map = array();
    if ($res) while ($r = mysql_fetch_assoc($res)) $map[intval($r['id'])] = $r['name'];
    return $map;
}

// Трансферные окна
$windows = array();
$wr = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows ORDER BY id DESC", $db);
if ($wr) while ($w = mysql_fetch_assoc($wr)) $windows[] = $w;

$active_window_id = 0;
$ar = mysql_query("SELECT id FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1", $db);
if ($ar && mysql_num_rows($ar) > 0) $active_window_id = intval(mysql_result($ar, 0));

$selected_window_id = isset($_GET['window_id']) ? intval($_GET['window_id']) : 0;
if ($selected_window_id <= 0)
    $selected_window_id = $active_window_id > 0 ? $active_window_id : (isset($windows[0]) ? intval($windows[0]['id']) : 0);

$status_filter = isset($_GET['status']) ? trim((string)$_GET['status']) : 'all';
if (!in_array($status_filter, array('all','active','closed'), true)) $status_filter = 'all';

$type_filter = isset($_GET['type']) ? trim((string)$_GET['type']) : 'all';
if (!in_array($type_filter, array('all','auction','draft','exchange','loan','buyout'), true)) $type_filter = 'all';

$window_start = '';
$window_end   = '';
foreach ($windows as $w) {
    if (intval($w['id']) === $selected_window_id) {
        $window_start = $w['start_time'];
        $window_end   = $w['end_time'];
        break;
    }
}

function ml_filter_url($over = array()) {
    global $selected_window_id, $status_filter, $type_filter;
    $p = array('window_id' => $selected_window_id, 'status' => $status_filter, 'type' => $type_filter);
    foreach ($over as $k => $v) $p[$k] = $v;
    return 'my_listings.php?' . http_build_query($p);
}

$items = array();

// ── 1) Аукционы и Драфты ─────────────────────────────────
$where_listing = "tl.seller_id = $user_id";
if ($selected_window_id > 0) $where_listing .= " AND tl.transfer_window_id = $selected_window_id";
if ($status_filter === 'active') $where_listing .= " AND tl.active = 1";
if ($status_filter === 'closed') $where_listing .= " AND tl.active = 0";

$listings_res = mysql_query("
    SELECT tl.id, tl.player_id, tl.start_price, tl.current_bid, tl.current_bidder_id,
           tl.expires_at, tl.created_at, tl.active, tl.transfer_type, tl.is_buyout,
           p.name AS player_name, p.position AS player_position, p.id_sofifa,
           bc.name AS bidder_club_name
    FROM transfer_listings tl
    JOIN players p ON p.id = tl.player_id
    LEFT JOIN users bu ON bu.id = tl.current_bidder_id
    LEFT JOIN clubs bc ON bc.id = bu.club_id
    WHERE $where_listing
    ORDER BY tl.created_at DESC
", $db);

if ($listings_res) {
    while ($r = mysql_fetch_assoc($listings_res)) {
        $is_draft  = strpos((string)$r['transfer_type'], 'draft') === 0;
        $is_buyout = intval($r['is_buyout']) === 1;
        $is_active = intval($r['active']) === 1;
        $has_bid   = intval($r['current_bid']) > 0;
        if ($is_draft) {
            $row_type = 'Драфт'; $row_type_key = 'draft';
        } elseif ($is_buyout) {
            $row_type = 'Выкуп'; $row_type_key = 'buyout';
        } else {
            $row_type = 'Аукцион'; $row_type_key = 'auction';
        }
        $items[] = array(
            'kind'        => 'listing',
            'type'        => $row_type,
            'type_key'    => $row_type_key,
            'id'          => intval($r['id']),
            'link'        => 'lot.php?id=' . intval($r['id']),
            'player_name' => $r['player_name'],
            'position'    => $r['player_position'],
            'photo'       => ml_player_photo($r['player_id'], $r['id_sofifa']),
            'start_price' => intval($r['start_price']),
            'current_bid' => intval($r['current_bid']),
            'bidder_club' => $r['bidder_club_name'],
            'expires_at'  => $r['expires_at'],
            'created_at'  => $r['created_at'],
            'is_active'   => $is_active && ($r['expires_at'] ? strtotime($r['expires_at']) > time() : true),
            'status_text' => ($is_active && ($r['expires_at'] ? strtotime($r['expires_at']) > time() : true)) ? 'Активен' : ($has_bid ? 'Продан' : 'Не продан'),
            'status_key'  => ($is_active && ($r['expires_at'] ? strtotime($r['expires_at']) > time() : true)) ? 'live' : ($has_bid ? 'sold' : 'nosale'),
            'meta'        => 'Лот #' . intval($r['id']),
            'partner'     => '',
            'players_to'  => '',
            'extra'       => '',
        );
    }
}

// ── 2) Обмены ────────────────────────────────────────────
$where_exchange = "te.club_from_id = $club_id";
if ($selected_window_id > 0) {
    if ($window_start !== '' && $window_end !== '') {
        $ws = mysql_real_escape_string($window_start, $db);
        $we = mysql_real_escape_string($window_end, $db);
        $where_exchange .= " AND (te.transfer_window_id = $selected_window_id OR ((te.transfer_window_id IS NULL OR te.transfer_window_id = 0) AND te.created_at BETWEEN '$ws' AND '$we'))";
    } else {
        $where_exchange .= " AND te.transfer_window_id = $selected_window_id";
    }
}
if ($status_filter === 'active') $where_exchange .= " AND te.status = 'pending'";
if ($status_filter === 'closed') $where_exchange .= " AND te.status <> 'pending'";

$ex_status_map = array('pending'=>'Ожидает','approved'=>'Подтверждён','rejected'=>'Отклонён','expired'=>'Истёк');
$ex_skey_map   = array('pending'=>'live','approved'=>'approved','rejected'=>'rejected','expired'=>'nosale');

$ex_res = mysql_query("
    SELECT te.id, te.players_from, te.players_to, te.extra_payment, te.payment_from_club_id,
           te.status, te.created_at, te.expires_at,
           cp.name AS payer_club_name, ct.name AS club_to_name
    FROM transfer_exchanges te
    LEFT JOIN clubs cp ON cp.id = te.payment_from_club_id
    LEFT JOIN clubs ct ON ct.id = te.club_to_id
    WHERE $where_exchange
    ORDER BY te.created_at DESC
", $db);

if ($ex_res) {
    while ($r = mysql_fetch_assoc($ex_res)) {
        $from_map   = ml_fetch_players_map($r['players_from'], $db);
        $to_map     = ml_fetch_players_map($r['players_to'], $db);
        $from_names = implode(', ', array_values($from_map)) ?: 'Обмен';
        $to_names   = implode(', ', array_values($to_map));

        $first_pid = 0;
        foreach (explode(',', (string)$r['players_from']) as $pid) {
            $pid = intval(trim($pid));
            if ($pid > 0) { $first_pid = $pid; break; }
        }
        $first_sofifa = null;
        if ($first_pid > 0) {
            $sf_res = mysql_query("SELECT id_sofifa FROM players WHERE id = $first_pid LIMIT 1", $db);
            if ($sf_res && mysql_num_rows($sf_res) > 0) {
                $sf_row = mysql_fetch_assoc($sf_res);
                $first_sofifa = $sf_row['id_sofifa'];
            }
        }

        $is_pending  = ((string)$r['status'] === 'pending');
        $status_text = isset($ex_status_map[$r['status']]) ? $ex_status_map[$r['status']] : $r['status'];
        $status_key  = isset($ex_skey_map[$r['status']])   ? $ex_skey_map[$r['status']]   : 'nosale';

        $has_payment = intval($r['extra_payment']) >= 500000;
        $extra = '';
        if ($has_payment) {
            $payer = (intval($r['payment_from_club_id']) === $club_id) ? 'платим мы' : 'платит партнёр';
            $extra = ml_money($r['extra_payment']) . ' — ' . $payer;
        }

        $items[] = array(
            'kind'        => 'exchange',
            'type'        => 'Обмен',
            'type_key'    => 'exchange',
            'id'          => intval($r['id']),
            'link'        => 'exchange_lot.php?id=' . intval($r['id']),
            'player_name' => $from_names,
            'position'    => '',
            'photo'       => $first_pid > 0 ? ml_player_photo($first_pid, $first_sofifa) : 'img/players/default.png',
            'start_price' => 0,
            'current_bid' => $has_payment ? intval($r['extra_payment']) : 0,
            'bidder_club' => $r['club_to_name'],
            'expires_at'  => $r['expires_at'],
            'created_at'  => $r['created_at'],
            'is_active'   => $is_pending,
            'status_text' => $status_text,
            'status_key'  => $status_key,
            'meta'        => 'Обмен #' . intval($r['id']),
            'partner'     => $r['club_to_name'],
            'players_to'  => $to_names,
            'extra'       => $extra,
        );
    }
}

// ── 3) Аренды ────────────────────────────────────────────
$where_loan = "ll.lender_user_id = $user_id";
if ($selected_window_id > 0) $where_loan .= " AND ll.transfer_window_id = $selected_window_id";
if ($status_filter === 'active') $where_loan .= " AND ll.status = 'active'";
if ($status_filter === 'closed') $where_loan .= " AND ll.status <> 'active'";

$loan_res = mysql_query("
    SELECT ll.id, ll.player_id, ll.current_bid, ll.start_price, ll.expires_at, ll.created_at, ll.status,
           p.name AS player_name, p.position AS player_position, p.id_sofifa,
           bc.name AS bidder_club_name
    FROM transfer_loan_listings ll
    JOIN players p ON p.id = ll.player_id
    LEFT JOIN clubs bc ON bc.id = ll.current_bidder_club_id
    WHERE $where_loan
    ORDER BY ll.created_at DESC
", $db);

if ($loan_res) {
    while ($r = mysql_fetch_assoc($loan_res)) {
        $is_active = ((string)$r['status'] === 'active');
        $has_bid   = intval($r['current_bid']) > 0;
        $items[] = array(
            'kind'        => 'loan',
            'type'        => 'Аренда',
            'type_key'    => 'loan',
            'id'          => intval($r['id']),
            'link'        => 'loan_lot.php?id=' . intval($r['id']),
            'player_name' => $r['player_name'],
            'position'    => $r['player_position'],
            'photo'       => ml_player_photo($r['player_id'], $r['id_sofifa']),
            'start_price' => intval($r['start_price']),
            'current_bid' => intval($r['current_bid']),
            'bidder_club' => $r['bidder_club_name'],
            'expires_at'  => $r['expires_at'],
            'created_at'  => $r['created_at'],
            'is_active'   => $is_active,
            'status_text' => $is_active ? 'Активна' : ($has_bid ? 'Сдана' : 'Не сдана'),
            'status_key'  => $is_active ? 'live' : ($has_bid ? 'sold' : 'nosale'),
            'meta'        => 'Аренда #' . intval($r['id']),
            'partner'     => '',
            'players_to'  => '',
            'extra'       => '',
        );
    }
}

usort($items, function($a, $b) { return strcmp((string)$b['created_at'], (string)$a['created_at']); });

if ($type_filter !== 'all') {
    $items = array_values(array_filter($items, function($it) use ($type_filter) {
        return $it['type_key'] === $type_filter;
    }));
}

$total        = count($items);
$active_count = 0;
foreach ($items as $it) { if ($it['is_active']) $active_count++; }
$closed_count = $total - $active_count;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Мои лоты</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{box-sizing:border-box;}
body{
  margin:0; min-height:100vh;
  font-family:var(--font-display);
  color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%,rgba(182,255,59,.08),transparent 60%),
    radial-gradient(760px 460px at 88% 18%,rgba(0,180,255,.08),transparent 60%),
    linear-gradient(180deg,var(--bg0),var(--bg1));
  padding:24px;
}
a{text-decoration:none;color:inherit;}

.container{
  max-width:1120px; margin:0 auto; padding:22px;
  border-radius:18px;
  background:linear-gradient(180deg,rgba(14,22,37,.86),rgba(10,16,28,.86));
  border:1px solid var(--stroke);
  box-shadow:var(--shadow);
}

/* TOPBAR */
.topbar{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;border-bottom:1px solid rgba(22,32,51,.9);padding-bottom:14px;}
h1{margin:0;font-size:20px;}
.sub{margin-top:5px;color:var(--muted);font-size:13px;}
.summary{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:4px;}
.sum-pill{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:999px;font-size:12px;font-weight:700;}
.sum-pill.total {border:1px solid var(--stroke);background:rgba(5,10,18,.45);color:var(--muted);}
.sum-pill.active{border:1px solid rgba(182,255,59,.35);background:rgba(182,255,59,.08);color:var(--lime);}
.sum-pill.closed{border:1px solid var(--stroke2);background:rgba(5,10,18,.25);color:var(--muted);}

/* FILTERS */
.filter-section{margin-top:14px;display:flex;flex-direction:column;gap:10px;}
.filter-row{display:flex;align-items:center;gap:10px;}
.filter-row-multi{display:flex;gap:16px;flex-wrap:wrap;}
.filter-group{display:flex;align-items:center;gap:8px;}
.filter-label{font-size:11px;font-weight:700;color:var(--muted);letter-spacing:.3px;text-transform:uppercase;white-space:nowrap;flex-shrink:0;}
.chip-scroll{display:flex;gap:6px;overflow-x:auto;padding-bottom:2px;scrollbar-width:none;flex:1;}
.chip-scroll::-webkit-scrollbar{display:none;}
.chip-group{display:flex;gap:6px;flex-wrap:wrap;}
.chip{display:inline-flex;align-items:center;gap:5px;padding:6px 13px;border-radius:999px;font-size:12px;font-weight:600;border:1px solid var(--stroke2);background:rgba(5,10,18,.45);color:var(--muted);white-space:nowrap;transition:border-color .15s,background .15s,color .15s;}
.chip:hover{border-color:rgba(182,255,59,.28);color:var(--text);}
.chip-on{color:var(--lime);border-color:rgba(182,255,59,.40);background:rgba(182,255,59,.10);}
.chip-live-dot{width:5px;height:5px;border-radius:50%;background:var(--lime);display:inline-block;animation:pm5pulse 2s ease infinite;}

/* GRID */
.card-grid{margin-top:16px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;}
@media(max-width:860px){.card-grid{grid-template-columns:1fr;}}

/* CARD */
.card{
  display:flex;flex-direction:column;
  border-radius:16px;
  background:rgba(5,10,18,.50);
  border:1px solid var(--stroke2);
  border-left:3px solid var(--accent,var(--stroke));
  transition:.16s ease;
}
.card:hover{
  transform:translateY(-2px);
  border-color:rgba(255,255,255,.13);
  box-shadow:0 8px 32px rgba(0,0,0,.40);
}
.card-body{padding:14px 14px 12px;flex:1;}

/* HEAD */
.card-head{display:flex;align-items:flex-start;gap:12px;}
.player-photo{width:56px;height:56px;border-radius:13px;object-fit:cover;flex:0 0 auto;border:1px solid var(--stroke2);background:rgba(5,10,18,.4);}
.card-title{flex:1;min-width:0;}
.player-name{font-size:15px;font-weight:800;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.player-sub{font-size:12px;color:var(--muted);margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.card-badges{display:flex;flex-direction:column;align-items:flex-end;gap:5px;flex-shrink:0;}
.type-badge{font-size:11px;font-weight:700;padding:3px 9px;border-radius:999px;letter-spacing:.15px;white-space:nowrap;}
.status-badge{font-size:10.5px;font-weight:700;padding:3px 8px;border-radius:999px;white-space:nowrap;display:flex;align-items:center;gap:4px;}
.status-live    {color:var(--lime);border:1px solid rgba(182,255,59,.30);background:rgba(182,255,59,.07);}
.status-sold    {color:#FF4D6D;border:1px solid rgba(255,77,109,.30);background:rgba(255,77,109,.07);}
.status-nosale  {color:var(--muted);border:1px solid var(--stroke2);background:rgba(5,10,18,.3);}
.status-approved{color:var(--lime);border:1px solid rgba(182,255,59,.30);background:rgba(182,255,59,.07);}
.status-rejected{color:#FF4D6D;border:1px solid rgba(255,77,109,.30);background:rgba(255,77,109,.07);}

/* Pulse dot */
@keyframes pm5pulse{0%,100%{opacity:1;}50%{opacity:.3;}}
.dot-live{width:6px;height:6px;border-radius:50%;background:var(--lime);animation:pm5pulse 2s ease infinite;flex-shrink:0;}

/* STATS */
.card-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;margin-top:12px;}
.stat-item{padding:9px 10px;border-radius:11px;background:rgba(7,10,15,.50);border:1px solid var(--stroke2);}
.stat-label{font-size:10px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.25px;margin-bottom:5px;}
.stat-value{font-size:13px;font-weight:700;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.stat-value.hi{color:var(--lime);}
.stat-value.dim{color:var(--muted);font-weight:400;font-size:12px;}

/* FOOTER */
.card-footer{display:flex;align-items:center;justify-content:space-between;margin-top:10px;padding-top:10px;border-top:1px solid rgba(22,32,51,.7);font-size:12px;}
.cd-label{color:var(--muted);}
.cd-value{font-weight:700;color:var(--lime);}
.cd-done{color:var(--muted);}
.created-at{color:var(--muted);font-size:11px;}

/* EMPTY */
.empty{margin-top:16px;padding:28px;border-radius:14px;border:1px dashed var(--stroke2);color:var(--muted);text-align:center;font-size:14px;line-height:1.6;}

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
.pcard-badges{position:absolute;top:8px;left:8px;right:8px;display:flex;justify-content:space-between;align-items:flex-start;gap:6px;pointer-events:none;}
.type-badge{font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;white-space:nowrap;}
.status-badge{font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;white-space:nowrap;display:inline-flex;align-items:center;gap:4px;}
.status-live    {color:var(--lime,#b5ff3b);border:1px solid rgba(182,255,59,.30);background:rgba(182,255,59,.07);}
.status-sold    {color:#FF4D6D;border:1px solid rgba(255,77,109,.30);background:rgba(255,77,109,.07);}
.status-nosale  {color:var(--muted,#8b90a0);border:1px solid rgba(255,255,255,0.08);background:rgba(5,10,18,.3);}
.status-approved{color:var(--lime,#b5ff3b);border:1px solid rgba(182,255,59,.30);background:rgba(182,255,59,.07);}
.status-rejected{color:#FF4D6D;border:1px solid rgba(255,77,109,.30);background:rgba(255,77,109,.07);}
.pcard-info{margin-top:10px;width:100%;display:flex;flex-direction:column;gap:2px;}
.pcard-row{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:3px 0;border-bottom:1px solid rgba(255,255,255,0.03);}
.pcard-row:last-child{border-bottom:none;}
.pcard-k{color:var(--muted,#8b90a0);text-transform:uppercase;font-size:9.5px;letter-spacing:.05em;white-space:nowrap;}
.pcard-v{font-weight:700;font-size:12px;color:var(--text-main,#f5f7ff);text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:62%;}
.pcard-v.hi{color:var(--lime,#b5ff3b);}
.pcard-v.dim{color:var(--muted,#8b90a0);font-weight:400;}
.pcard-foot{margin-top:10px;width:100%;display:flex;align-items:center;justify-content:space-between;gap:8px;padding-top:8px;border-top:1px solid rgba(255,255,255,0.05);font-size:11px;}
.pcard-cd{font-weight:700;color:var(--lime,#b5ff3b);}
.pcard-cd-label{color:var(--muted,#8b90a0);}
.pcard-created{color:var(--muted,#8b90a0);font-size:10px;}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">

  <div class="topbar">
    <div>
      <h1>Мои лоты</h1>
      <div class="sub">Аукционы, драфты, обмены и аренды игроков вашего клуба</div>
    </div>
    <div class="summary">
      <span class="sum-pill total"><i class="fas fa-list"></i> Всего: <?php echo $total; ?></span>
      <span class="sum-pill active"><span class="dot-live"></span> Активных: <?php echo $active_count; ?></span>
      <span class="sum-pill closed"><i class="fas fa-check"></i> Закрытых: <?php echo $closed_count; ?></span>
    </div>
  </div>

  <div class="filter-section">

    <div class="filter-row">
      <span class="filter-label">ТО</span>
      <div class="chip-scroll">
        <?php foreach ($windows as $w):
          $wid = intval($w['id']);
          $won = ($wid === $selected_window_id);
        ?>
        <a class="chip<?php echo $won ? ' chip-on' : ''; ?>"
           href="<?php echo ml_h(ml_filter_url(array('window_id' => $wid))); ?>">
          <?php echo ml_h($w['name']); ?>
          <?php if ($wid === $active_window_id): ?><span class="chip-live-dot"></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="filter-row-multi">
      <div class="filter-group">
        <span class="filter-label">Статус</span>
        <div class="chip-group">
          <?php foreach (array('all' => 'Все', 'active' => 'Активные', 'closed' => 'Завершённые') as $sv => $sl):
            $son = ($status_filter === $sv);
          ?>
          <a class="chip<?php echo $son ? ' chip-on' : ''; ?>"
             href="<?php echo ml_h(ml_filter_url(array('status' => $sv))); ?>">
            <?php echo $sl; ?>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="filter-group">
        <span class="filter-label">Вид</span>
        <div class="chip-group">
          <?php
          $type_opts = array(
            'all'      => array('Все',     '#B6FF3B'),
            'auction'  => array('Аукцион', '#B6FF3B'),
            'draft'    => array('Драфт',   '#a78bfa'),
            'exchange' => array('Обмен',   '#38bdf8'),
            'loan'     => array('Аренда',  '#fb923c'),
            'buyout'   => array('Выкуп',   '#fbbf24'),
          );
          foreach ($type_opts as $tv => $topt):
            $ton = ($type_filter === $tv);
            $tc  = $topt[1];
          ?>
          <a class="chip<?php echo $ton ? ' chip-on' : ''; ?>"
             <?php if ($ton && $tv !== 'all'): ?>style="color:<?php echo $tc; ?>;border-color:<?php echo $tc; ?>66;background:<?php echo $tc; ?>1a;"<?php endif; ?>
             href="<?php echo ml_h(ml_filter_url(array('type' => $tv))); ?>">
            <?php echo $topt[0]; ?>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div>

  <?php if (empty($items)): ?>
    <div class="empty">
      <i class="fas fa-inbox" style="font-size:28px;display:block;margin-bottom:10px;opacity:.35;"></i>
      В выбранном трансферном окне лоты не найдены.
    </div>
  <?php else: ?>
    <?php
      $accent_map = array(
          'auction'  => '#B6FF3B',
          'draft'    => '#a78bfa',
          'exchange' => '#38bdf8',
          'loan'     => '#fb923c',
          'buyout'   => '#fbbf24',
      );
      $group_order = array(
          'auction'  => 'Аукционы',
          'draft'    => 'Драфты',
          'exchange' => 'Обмены',
          'loan'     => 'Аренды',
          'buyout'   => 'Выкупы',
      );
      $grouped = array();
      foreach ($items as $it) { $grouped[$it['type_key']][] = $it; }
    ?>
    <div class="squad-groups">
      <?php foreach ($group_order as $gk => $glabel): ?>
        <?php if (empty($grouped[$gk])) { continue; } ?>
        <?php $gaccent = isset($accent_map[$gk]) ? $accent_map[$gk] : '#8FA3C7'; ?>
        <div class="squad-group">
          <div class="squad-group-head">
            <span class="squad-group-title" style="color:<?php echo $gaccent; ?>;"><?php echo ml_h($glabel); ?></span>
            <span class="squad-group-count"><?php echo count($grouped[$gk]); ?></span>
          </div>
          <div class="squad-grid">
            <?php foreach ($grouped[$gk] as $it):
                $accent     = $gaccent;
                $expires_ts = $it['expires_at'] ? strtotime($it['expires_at']) : 0;
                $created_ts = $it['created_at'] ? strtotime($it['created_at']) : 0;
            ?>
            <a class="pcard" href="<?php echo ml_h($it['link']); ?>" style="--accent:<?php echo $accent; ?>;">
              <div class="pcard-badges">
                <span class="type-badge" style="color:<?php echo $accent; ?>;border:1px solid <?php echo $accent; ?>40;background:<?php echo $accent; ?>18;"><?php echo ml_h($it['type']); ?></span>
                <span class="status-badge status-<?php echo ml_h($it['status_key']); ?>">
                  <?php if ($it['status_key'] === 'live'): ?><span class="dot-live"></span><?php endif; ?>
                  <?php echo ml_h($it['status_text']); ?>
                </span>
              </div>
              <img class="pcard-photo" src="<?php echo ml_h($it['photo']); ?>" alt="">
              <div class="pcard-name"><?php echo ml_h($it['player_name']); ?></div>
              <div class="pcard-sub">
                <?php
                  $sub_parts = array();
                  if (!empty($it['position'])) $sub_parts[] = ml_h(pm5_display_position($it['position']));
                  $sub_parts[] = ml_h($it['meta']);
                  echo implode(' · ', $sub_parts);
                ?>
              </div>
              <div class="pcard-info">
                <?php if ($it['kind'] === 'exchange'): ?>
                  <div class="pcard-row"><span class="pcard-k">Партнёр</span><span class="pcard-v <?php echo empty($it['partner']) ? 'dim' : ''; ?>"><?php echo ml_h($it['partner'] ?: '—'); ?></span></div>
                  <div class="pcard-row"><span class="pcard-k">Получаем</span><span class="pcard-v <?php echo empty($it['players_to']) ? 'dim' : ''; ?>"><?php echo ml_h($it['players_to'] ?: '—'); ?></span></div>
                  <div class="pcard-row"><span class="pcard-k">Доплата</span><span class="pcard-v <?php echo $it['current_bid'] > 0 ? 'hi' : 'dim'; ?>"><?php echo ml_h($it['current_bid'] > 0 ? $it['extra'] : 'нет'); ?></span></div>
                <?php else: ?>
                  <div class="pcard-row"><span class="pcard-k">Стартовая</span><span class="pcard-v <?php echo $it['start_price'] > 0 ? '' : 'dim'; ?>"><?php echo $it['start_price'] > 0 ? ml_h(ml_money($it['start_price'])) : '—'; ?></span></div>
                  <div class="pcard-row"><span class="pcard-k"><?php echo $it['kind'] === 'loan' ? 'Компенсация' : 'Ставка'; ?></span><span class="pcard-v <?php echo $it['current_bid'] > 0 ? 'hi' : 'dim'; ?>"><?php echo $it['current_bid'] > 0 ? ml_h(ml_money($it['current_bid'])) : 'нет'; ?></span></div>
                  <div class="pcard-row"><span class="pcard-k"><?php echo $it['kind'] === 'loan' ? 'Арендатор' : 'Покупатель'; ?></span><span class="pcard-v <?php echo empty($it['bidder_club']) ? 'dim' : ''; ?>"><?php echo ml_h(!empty($it['bidder_club']) ? $it['bidder_club'] : '—'); ?></span></div>
                <?php endif; ?>
              </div>
              <div class="pcard-foot">
                <?php if ($it['is_active'] && $expires_ts > 0): ?>
                  <span class="pcard-cd-label">⏱</span>
                  <span class="pcard-cd countdown" data-expires="<?php echo $expires_ts; ?>">—</span>
                <?php elseif ($expires_ts > 0): ?>
                  <span class="pcard-created">Закрыт <?php echo ml_h(pm5_format_dt($expires_ts, 'd.m.Y H:i')); ?></span><span></span>
                <?php else: ?>
                  <span></span><span></span>
                <?php endif; ?>
                <?php if ($created_ts): ?><span class="pcard-created"><?php echo ml_h(pm5_format_dt($created_ts, 'd.m H:i')); ?></span><?php endif; ?>
              </div>
            </a>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

</div>

<script>
function updateCountdowns() {
  var nodes = document.querySelectorAll('.countdown[data-expires]');
  var now   = Math.floor(Date.now() / 1000);
  nodes.forEach(function(node) {
    var exp = parseInt(node.getAttribute('data-expires'), 10);
    if (!exp || exp <= now) { node.textContent = 'истёк'; return; }
    var d    = exp - now;
    var days = Math.floor(d / 86400);
    var h    = Math.floor((d % 86400) / 3600);
    var m    = Math.floor((d % 3600) / 60);
    var s    = d % 60;
    node.textContent = (days > 0 ? days + 'д ' : '') + h + 'ч ' + m + 'м ' + s + 'с';
  });
}
updateCountdowns();
setInterval(updateCountdowns, 1000);
</script>
</body>
</html>
