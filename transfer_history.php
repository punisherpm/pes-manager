<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

function th($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function th_money($v) {
    return pm5_format_millions((int)$v) . ' млн';
}

function th_lower($s) {
    $s = (string)$s;
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($s, 'UTF-8');
    }
    return strtolower($s);
}

function th_contains($haystack, $needle) {
    $haystack = th_lower($haystack);
    $needle = th_lower($needle);
    if ($needle === '') return true;

    if (function_exists('mb_strpos')) {
        return mb_strpos($haystack, $needle) !== false;
    }
    return strpos($haystack, $needle) !== false;
}

function die_sql($label, $db) {
    die("<pre style='max-width:1200px;margin:20px auto;padding:12px;border-radius:12px;background:#120; color:#ffd; border:1px solid rgba(255,200,120,.35); font-family:Consolas,monospace; white-space:pre-wrap;'>
{$label} SQL ERROR:
" . htmlspecialchars(mysql_error($db), ENT_QUOTES, 'UTF-8') . "
</pre>");
}

$windows_res = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows ORDER BY id DESC", $db);
if (!$windows_res) {
    die_sql('WINDOWS', $db);
}

$windows = array();
while ($w = mysql_fetch_assoc($windows_res)) {
    $windows[] = $w;
}

if (empty($windows)) {
    pm5_error_page('Трансферные окна не найдены. Обратитесь к администратору.');
}

$active_window_id = 0;
$active_res = mysql_query("SELECT id FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1", $db);
if ($active_res && mysql_num_rows($active_res) > 0) {
    $active_window_id = intval(mysql_result($active_res, 0));
}

$selected_window_id = isset($_GET['window_id']) ? intval($_GET['window_id']) : 0;
if ($selected_window_id <= 0) {
    $selected_window_id = ($active_window_id > 0) ? $active_window_id : intval($windows[0]['id']);
}

$selected_window = null;
$window_ids = array();
$selected_window_index = 0; // важно: инициализация

foreach ($windows as $idx => $w) {
    $wid = intval($w['id']);
    $window_ids[] = $wid;
    if ($wid === $selected_window_id) {
        $selected_window = $w;
        $selected_window_index = $idx;
    }
}

if (!$selected_window) {
    $selected_window = $windows[0];
    $selected_window_id = intval($selected_window['id']);
    $selected_window_index = 0;
}

$prev_window_id = isset($windows[$selected_window_index + 1]) ? intval($windows[$selected_window_index + 1]['id']) : 0;
$next_window_id = isset($windows[$selected_window_index - 1]) ? intval($windows[$selected_window_index - 1]['id']) : 0;

$window_start = mysql_real_escape_string($selected_window['start_time'], $db);
$window_end   = mysql_real_escape_string($selected_window['end_time'], $db);

$filter_type   = isset($_GET['type']) ? trim((string)$_GET['type']) : 'all';
$filter_club   = isset($_GET['club']) ? trim((string)$_GET['club']) : '';
$filter_search = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

$events = array();

// 1) Завершённые аукционы / выкупы / драфты (по id ТО)
$sql_listings = "
    SELECT
        tl.id, tl.player_id, tl.seller_id, tl.start_price, tl.current_bid, tl.current_bidder_id, tl.is_buyout, tl.transfer_type,
        tl.created_at, tl.removed_at, tl.expires_at, tl.active,
        p.name AS player_name,
        su.club_id AS seller_club_id, sc.name AS seller_club_name,
        bu.club_id AS buyer_club_id, bc.name AS buyer_club_name
    FROM transfer_listings tl
    LEFT JOIN players p ON p.id = tl.player_id
    LEFT JOIN users su ON su.id = tl.seller_id
    LEFT JOIN clubs sc ON sc.id = su.club_id
    LEFT JOIN users bu ON bu.id = tl.current_bidder_id
    LEFT JOIN clubs bc ON bc.id = bu.club_id
    WHERE tl.active = 0
      AND tl.transfer_window_id = $selected_window_id
";

$listings_res = mysql_query($sql_listings, $db);
if (!$listings_res) {
    die_sql('LISTINGS', $db);
}

while ($row = mysql_fetch_assoc($listings_res)) {
    $event_time = !empty($row['removed_at'])
        ? $row['removed_at']
        : (!empty($row['expires_at']) ? $row['expires_at'] : $row['created_at']);

    $kind = 'auction';
    if (intval($row['is_buyout']) === 1) {
        $kind = 'buyout';
    }
    if (strpos((string)$row['transfer_type'], 'draft') === 0) {
        $kind = 'draft';
    }
    if ((string)$row['transfer_type'] === 'released') {
        $kind = 'released';
    }

    if (strpos((string)$row['transfer_type'], 'cancelled_admin') !== false) {
        $status = 'cancelled_admin';
    } elseif (intval($row['current_bid']) > 0 && intval($row['current_bidder_id']) > 0) {
        $status = 'completed';
    } else {
        $status = 'closed';
    }

    $player_name = !empty($row['player_name']) ? $row['player_name'] : ('#' . intval($row['player_id']));

    $events[] = array(
        'type' => $kind,
        'event_time' => $event_time,
        'created_at' => $row['created_at'],
        'title' => 'Игрок: ' . $player_name,
        'player_name' => $player_name,
        'club_from' => $row['seller_club_name'],
        'club_to' => $row['buyer_club_name'],
        'amount' => intval($row['current_bid']),
        'status' => $status,
        'details' => 'Лот #' . intval($row['id']),
        'link' => 'lot.php?id=' . intval($row['id'])
    );
}

// 2) Совершённые обмены (по id ТО; fallback для старых строк без transfer_window_id)
$sql_ex = "
    SELECT
        te.id, te.club_from_id, te.club_to_id, te.extra_payment, te.status,
        te.created_at, te.confirmed_at, te.transfer_window_id,
        cf.name AS club_from_name, ct.name AS club_to_name
    FROM transfer_exchanges te
    LEFT JOIN clubs cf ON cf.id = te.club_from_id
    LEFT JOIN clubs ct ON ct.id = te.club_to_id
    WHERE te.status <> 'pending'
      AND (
            te.transfer_window_id = $selected_window_id
            OR (
                (te.transfer_window_id IS NULL OR te.transfer_window_id = 0)
                AND COALESCE(te.confirmed_at, te.created_at) BETWEEN '$window_start' AND '$window_end'
            )
      )
";

$ex_res = mysql_query($sql_ex, $db);
if (!$ex_res) {
    die_sql('EXCHANGES', $db);
}

while ($row = mysql_fetch_assoc($ex_res)) {
    $event_time = !empty($row['confirmed_at']) ? $row['confirmed_at'] : $row['created_at'];

    $events[] = array(
        'type' => 'exchange',
        'event_time' => $event_time,
        'created_at' => $row['created_at'],
        'title' => 'Обмен клубов',
        'player_name' => '',
        'club_from' => $row['club_from_name'],
        'club_to' => $row['club_to_name'],
        'amount' => intval($row['extra_payment']),
        'status' => $row['status'],
        'details' => 'Обмен #' . intval($row['id']),
        'link' => 'exchange_lot.php?id=' . intval($row['id'])
    );
}

// 3) Совершённые аренды (по id ТО)
$sql_loans = "
    SELECT
        tl.id, tl.listing_id, tl.player_id, tl.lender_club_id, tl.borrower_club_id, tl.compensation, tl.status,
        tl.started_at, tl.ended_at, tl.start_window_id, tl.end_window_id,
        p.name AS player_name, lc.name AS lender_club_name, bc.name AS borrower_club_name
    FROM transfer_loans tl
    LEFT JOIN players p ON p.id = tl.player_id
    LEFT JOIN clubs lc ON lc.id = tl.lender_club_id
    LEFT JOIN clubs bc ON bc.id = tl.borrower_club_id
    WHERE tl.status IN ('active','finished')
      AND (tl.start_window_id = $selected_window_id OR tl.end_window_id = $selected_window_id)
";

$loans_res = mysql_query($sql_loans, $db);
if (!$loans_res) {
    die_sql('LOANS', $db);
}

while ($row = mysql_fetch_assoc($loans_res)) {
    $event_time = !empty($row['started_at']) ? $row['started_at'] : $row['ended_at'];
    $created_at = !empty($row['started_at']) ? $row['started_at'] : $row['ended_at'];

    $player_name = !empty($row['player_name']) ? $row['player_name'] : ('#' . intval($row['player_id']));

    $events[] = array(
        'type' => 'loan',
        'event_time' => $event_time,
        'created_at' => $created_at,
        'title' => 'Аренда оформлена: ' . $player_name,
        'player_name' => $player_name,
        'club_from' => $row['lender_club_name'],
        'club_to' => $row['borrower_club_name'],
        'amount' => intval($row['compensation']),
        'status' => $row['status'],
        'details' => 'Аренда #' . intval($row['id']),
        'link' => intval($row['listing_id']) > 0 ? ('loan_lot.php?id=' . intval($row['listing_id'])) : ('player.php?id=' . intval($row['player_id']))
    );
}

usort($events, function($a, $b) {
    return strcmp((string)$b['event_time'], (string)$a['event_time']);
});

$filtered = array();
$filter_club_l = th_lower($filter_club);
$filter_search_l = th_lower($filter_search);

foreach ($events as $e) {
    if ($filter_type !== 'all' && $e['type'] !== $filter_type) {
        continue;
    }

    $club_blob = trim((string)$e['club_from'] . ' ' . (string)$e['club_to']);
    if ($filter_club_l !== '' && !th_contains($club_blob, $filter_club_l)) {
        continue;
    }

    $search_blob = trim((string)$e['title'] . ' ' . (string)$e['details'] . ' ' . (string)$e['player_name']);
    if ($filter_search_l !== '' && !th_contains($search_blob, $filter_search_l)) {
        continue;
    }

    $filtered[] = $e;
}

$type_titles = array(
    'all'          => 'Все',
    'auction'      => 'Аукционы',
    'buyout'       => 'Выкупы',
    'draft'        => 'Драфты',
    'released'     => 'Уволенные',
    'exchange'     => 'Обмены',
    'loan_listing' => 'Лоты аренды',
    'loan'         => 'Аренды',
);

$type_colors = array(
    'all'          => '#B6FF3B',
    'auction'      => '#B6FF3B',
    'buyout'       => '#fbbf24',
    'draft'        => '#a78bfa',
    'released'     => '#ff9f43',
    'exchange'     => '#38bdf8',
    'loan_listing' => '#fb923c',
    'loan'         => '#fb923c',
);

function th_filter_url($over = array()) {
    global $selected_window_id, $filter_type, $filter_club, $filter_search;
    $p = array(
        'window_id' => $selected_window_id,
        'type'      => $filter_type,
        'club'      => $filter_club,
        'q'         => $filter_search,
    );
    foreach ($over as $k => $v) $p[$k] = $v;
    return 'transfer_history.php?' . http_build_query($p);
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>История ТО</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;font-family:var(--font-display);color:var(--text-main);background:radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),linear-gradient(180deg,var(--bg0),var(--bg1));padding:24px}
.container{max-width:1180px;margin:auto;padding:22px;border-radius:18px;background:linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));border:1px solid var(--stroke)}
.header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:16px}
.h-title{font-size:28px;font-weight:900}
.h-sub{color:var(--muted);font-size:14px}
.nav{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 12px;border-radius:12px;border:1px solid var(--stroke);background:rgba(5,10,18,.45);color:var(--text);text-decoration:none;font-weight:700}
.btn:hover{border-color:rgba(182,255,59,.45)}
.panel{background:rgba(5,10,18,.45);border:1px solid rgba(22,32,51,.9);border-radius:16px;padding:14px;margin-bottom:14px}
.input{padding:10px 12px;border-radius:12px;border:1px solid var(--stroke);background:rgba(5,10,18,.55);color:var(--text);font-size:13px;outline:none;}
.input:focus{border-color:rgba(182,255,59,.45);}
.input::placeholder{color:rgba(143,163,199,.55);}
/* FILTER CHIPS */
@keyframes pm5pulse{0%,100%{opacity:1;}50%{opacity:.3;}}
.filter-section{display:flex;flex-direction:column;gap:10px;}
.filter-row{display:flex;align-items:center;gap:10px;}
.filter-search-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:2px;}
.filter-label{font-size:11px;font-weight:700;color:var(--muted);letter-spacing:.3px;text-transform:uppercase;white-space:nowrap;flex-shrink:0;}
.chip-scroll{display:flex;gap:6px;overflow-x:auto;padding-bottom:2px;scrollbar-width:none;flex:1;}
.chip-scroll::-webkit-scrollbar{display:none;}
.chip-group{display:flex;gap:6px;flex-wrap:wrap;}
.chip{display:inline-flex;align-items:center;gap:5px;padding:6px 13px;border-radius:999px;font-size:12px;font-weight:600;border:1px solid rgba(31,42,64,.9);background:rgba(5,10,18,.45);color:var(--muted);white-space:nowrap;transition:border-color .15s,background .15s,color .15s;text-decoration:none;}
.chip:hover{border-color:rgba(182,255,59,.28);color:var(--text);}
.chip-on{color:var(--lime);border-color:rgba(182,255,59,.40);background:rgba(182,255,59,.10);}
.chip-live-dot{width:5px;height:5px;border-radius:50%;background:var(--lime);display:inline-block;animation:pm5pulse 2s ease infinite;}
.table-wrap{overflow:auto}
table{width:100%;border-collapse:collapse;min-width:980px}
th,td{padding:10px 8px;border-bottom:1px solid rgba(22,32,51,.9);font-size:14px;vertical-align:top}
th{color:var(--muted);text-align:left;font-weight:700}
.muted{color:var(--muted)}
.badge{display:inline-flex;padding:3px 9px;border-radius:999px;font-size:12px;border:1px solid rgba(143,163,199,.3);color:var(--muted)}
.badge.ok{color:var(--lime);border-color:rgba(182,255,59,.5)}
.badge.cancel{color:var(--danger);border-color:rgba(255,107,107,.5)}
@media (max-width:980px){.filters{grid-template-columns:1fr 1fr}.filters .full{grid-column:1 / -1}}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">
  <div class="header">
    <div>
      <div class="h-title">Архив трансферных окон</div>
      <div class="h-sub">Полная история операций по каждому ТО: аукционы, выкупы, обмены и аренды.</div>
    </div>
    <div class="nav">
      <a class="btn" href="home.php">← На главную</a>
      <a class="btn" href="transfer_market.php">Трансферный рынок</a>
    </div>
  </div>

  <div class="panel filter-section">

    <div class="filter-row">
      <span class="filter-label">ТО</span>
      <div class="chip-scroll">
        <?php foreach ($windows as $w): $wid = intval($w['id']); $won = ($wid === $selected_window_id); ?>
        <a class="chip<?php echo $won ? ' chip-on' : ''; ?>"
           href="<?php echo th(th_filter_url(array('window_id' => $wid, 'q' => '', 'club' => ''))); ?>">
          <?php echo th(!empty($w['name']) ? $w['name'] : ('ТО #' . $wid)); ?>
          <?php if ($wid === $active_window_id): ?><span class="chip-live-dot"></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="filter-row">
      <span class="filter-label">Тип</span>
      <div class="chip-group">
        <?php foreach ($type_titles as $tv => $tl):
          $ton = ($filter_type === $tv);
          $tc  = isset($type_colors[$tv]) ? $type_colors[$tv] : '#B6FF3B';
        ?>
        <a class="chip<?php echo $ton ? ' chip-on' : ''; ?>"
           <?php if ($ton && $tv !== 'all'): ?>style="color:<?php echo $tc; ?>;border-color:<?php echo $tc; ?>66;background:<?php echo $tc; ?>1a;"<?php endif; ?>
           href="<?php echo th(th_filter_url(array('type' => $tv))); ?>">
          <?php echo th($tl); ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>

    <form class="filter-search-row" method="get">
      <input type="hidden" name="window_id" value="<?php echo intval($selected_window_id); ?>">
      <input type="hidden" name="type" value="<?php echo th($filter_type); ?>">
      <input class="input" style="flex:2;min-width:180px;" type="text" name="q"
             placeholder="Поиск по игроку, деталям" value="<?php echo th($filter_search); ?>">
      <input class="input" style="flex:1;min-width:130px;" type="text" name="club"
             placeholder="Фильтр по клубу" value="<?php echo th($filter_club); ?>">
      <button class="btn" type="submit">Найти</button>
      <?php if ($filter_search !== '' || $filter_club !== ''): ?>
        <a class="btn" href="<?php echo th(th_filter_url(array('q' => '', 'club' => ''))); ?>">Сброс</a>
      <?php endif; ?>
    </form>

  </div>

  <div class="panel">
    <div class="nav" style="justify-content:space-between;margin-bottom:10px;">
      <div style="font-weight:800;">Операции: <?php echo intval(count($filtered)); ?></div>
      <div class="muted">Показаны результаты по выбранным фильтрам</div>
    </div>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Дата</th>
            <th>Тип</th>
            <th>Операция</th>
            <th>Клубы</th>
            <th>Сумма</th>
            <th>Статус</th>
            <th>Ссылка</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($filtered)): ?>
            <tr><td colspan="7" class="muted">По заданным фильтрам ничего не найдено.</td></tr>
          <?php else: ?>
            <?php foreach ($filtered as $e): ?>
              <?php
                $status_class = 'badge';
                if ($e['status'] === 'completed' || $e['status'] === 'approved' || $e['status'] === 'finished') $status_class .= ' ok';
                if (strpos((string)$e['status'], 'cancel') !== false || $e['status'] === 'rejected') $status_class .= ' cancel';
              ?>
              <tr>
                <td>
                  <?php echo th(pm5_format_dt($e['event_time'], 'd.m.Y H:i')); ?>
                  <div class="muted">создано: <?php echo th(pm5_format_dt($e['created_at'], 'd.m.Y H:i')); ?></div>
                </td>
                <td><?php echo th(isset($type_titles[$e['type']]) ? $type_titles[$e['type']] : $e['type']); ?></td>
                <td>
                  <div><?php echo th($e['title']); ?></div>
                  <div class="muted"><?php echo th($e['details']); ?></div>
                </td>
                <td>
                  <div>От: <?php echo th($e['club_from'] !== '' ? $e['club_from'] : '—'); ?></div>
                  <div class="muted">К: <?php echo th($e['club_to'] !== '' ? $e['club_to'] : '—'); ?></div>
                </td>
                <td><?php echo intval($e['amount']) > 0 ? th(th_money($e['amount'])) : '—'; ?></td>
                <?php
                  $status_labels = array(
                      'completed'=>'Продан','approved'=>'Подтверждён','finished'=>'Завершена',
                      'closed'=>'Не продан','rejected'=>'Отклонён','expired'=>'Истёк',
                      'cancelled_admin'=>'Отменён (адм.)',
                  );
                  $status_label = isset($status_labels[$e['status']]) ? $status_labels[$e['status']] : $e['status'];
                ?>
                <td><span class="<?php echo $status_class; ?>"><?php echo th($status_label); ?></span></td>
                <td><a class="btn" href="<?php echo th($e['link']); ?>">Открыть</a></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
