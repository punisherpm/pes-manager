<?php
// Статистика трансферного рынка (JSON).
// GET ?scope=<window_id>  → статистика конкретного ТО
// GET ?scope=all          → агрегат за все окна
// Без scope               → активное окно (или последнее).
//
// "Вложено" клубом = сумма его текущих лидирующих/победных ставок
// (current_bid по лотам и арендам + доплаты по обменам). Для активного
// окна это «зарезервировано на ставках», для закрытых — фактически потрачено.

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once 'includes/auth.php';
require_once 'includes/db.php';
if (file_exists('includes/money_helpers.php')) require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';

if (!function_exists('pm5_format_millions')) {
    function pm5_format_millions($amount) {
        $amount = intval(round(floatval($amount) / 500000) * 500000);
        $m = $amount / 1000000;
        if (abs($m - round($m)) < 0.00001) return (string)intval(round($m));
        return rtrim(rtrim(number_format($m, 1, ',', ''), '0'), ',');
    }
}

if (!isset($_SESSION['user']) || empty($_SESSION['user']['id'])) {
    echo json_encode(array('ok' => false, 'error' => 'not_logged_in'));
    exit;
}

function money_fmt($v) { return pm5_format_millions($v) . ' млн'; }

// Топ-5 клубов по числовому полю $field из карты клубов.
function pm5_rank_clubs($map, $field, $positive_only) {
    $arr = array_values($map);
    usort($arr, function($a, $b) use ($field) {
        if ($a[$field] == $b[$field]) return 0;
        return ($a[$field] < $b[$field]) ? 1 : -1;
    });
    $out = array();
    foreach ($arr as $v) {
        if ($positive_only && $v[$field] <= 0) continue;
        $out[] = $v;
        if (count($out) >= 5) break;
    }
    return $out;
}

try {
    // Список окон + активное
    $windows = $pdo->query("SELECT id, name FROM transfer_windows ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $active_row = $pdo->query("SELECT id FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $active_window_id = $active_row ? intval($active_row['id']) : 0;

    // Определяем scope
    $scope_raw = isset($_GET['scope']) ? (string)$_GET['scope'] : '';
    $is_all = ($scope_raw === 'all');
    $wid = 0;
    if (!$is_all) {
        if ($scope_raw !== '' && ctype_digit($scope_raw)) {
            $wid = intval($scope_raw);
        } elseif ($active_window_id > 0) {
            $wid = $active_window_id;
        } elseif (!empty($windows)) {
            $wid = intval($windows[0]['id']);
        }
    }
    if (!$is_all && $wid <= 0 && empty($windows)) {
        echo json_encode(array('ok' => true, 'windows' => array(), 'active_window_id' => 0,
            'scope' => array('id' => 'none', 'label' => 'Нет окон'), 'stats' => null));
        exit;
    }

    // Условия фильтра по окну (целое — безопасно подставлять литералом)
    $L  = $is_all ? '' : " AND tl.transfer_window_id = $wid";   // transfer_listings tl
    $LL = $is_all ? '' : " AND ll.transfer_window_id = $wid";   // transfer_loan_listings ll
    $EX = $is_all ? '' : " AND te.transfer_window_id = $wid";   // transfer_exchanges te

    $scope_label = 'За всё время';
    if (!$is_all) {
        foreach ($windows as $w) {
            if (intval($w['id']) === $wid) { $scope_label = $w['name']; break; }
        }
    }

    // --- Топ-5 самых дорогих лотов (аукционы/выкупы/драфты + аренды) ---
    $rows1 = $pdo->query("
        SELECT p.name AS player, COALESCE(c.name,'—') AS club, tl.current_bid AS amount, tl.id AS lid
        FROM transfer_listings tl
        JOIN players p ON p.id = tl.player_id
        LEFT JOIN users u ON u.id = tl.current_bidder_id
        LEFT JOIN clubs c ON c.id = u.club_id
        WHERE tl.current_bid > 0 $L
        ORDER BY tl.current_bid DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $rows2 = $pdo->query("
        SELECT p.name AS player, COALESCE(c.name,'—') AS club, ll.current_bid AS amount, ll.id AS lid
        FROM transfer_loan_listings ll
        JOIN players p ON p.id = ll.player_id
        LEFT JOIN clubs c ON c.id = ll.current_bidder_club_id
        WHERE ll.current_bid > 0 $LL
        ORDER BY ll.current_bid DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows1 as $k => $r) { $rows1[$k]['link'] = 'lot.php?id=' . intval($r['lid']); }
    foreach ($rows2 as $k => $r) { $rows2[$k]['link'] = 'loan_lot.php?id=' . intval($r['lid']); }
    $merged = array_merge($rows1, $rows2);
    usort($merged, function($a, $b) { return intval($b['amount']) - intval($a['amount']); });
    $merged = array_slice($merged, 0, 5);
    $top_priciest = array();
    foreach ($merged as $m) {
        $top_priciest[] = array('player' => $m['player'], 'club' => $m['club'], 'amount_fmt' => money_fmt($m['amount']), 'link' => $m['link']);
    }

    // --- Топ-5 торгов (макс число ставок) ---
    $b1 = $pdo->query("
        SELECT p.name AS player, COALESCE(c.name,'—') AS club, tl.id AS lid,
               (SELECT COUNT(*) FROM transfer_bids b WHERE b.listing_id = tl.id) AS bids
        FROM transfer_listings tl
        JOIN players p ON p.id = tl.player_id
        LEFT JOIN users u ON u.id = tl.current_bidder_id
        LEFT JOIN clubs c ON c.id = u.club_id
        WHERE 1=1 $L
        ORDER BY bids DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $b2 = $pdo->query("
        SELECT p.name AS player, COALESCE(c.name,'—') AS club, ll.id AS lid,
               (SELECT COUNT(*) FROM transfer_loan_bids b WHERE b.listing_id = ll.id) AS bids
        FROM transfer_loan_listings ll
        JOIN players p ON p.id = ll.player_id
        LEFT JOIN clubs c ON c.id = ll.current_bidder_club_id
        WHERE 1=1 $LL
        ORDER BY bids DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($b1 as $k => $r) { $b1[$k]['link'] = 'lot.php?id=' . intval($r['lid']); }
    foreach ($b2 as $k => $r) { $b2[$k]['link'] = 'loan_lot.php?id=' . intval($r['lid']); }
    $bmerged = array();
    foreach (array_merge($b1, $b2) as $r) { if (intval($r['bids']) > 0) $bmerged[] = $r; }
    usort($bmerged, function($a, $b) { return intval($b['bids']) - intval($a['bids']); });
    $bmerged = array_slice($bmerged, 0, 5);
    $top_bids = array();
    foreach ($bmerged as $r) {
        $top_bids[] = array('player' => $r['player'], 'club' => $r['club'], 'bids' => intval($r['bids']), 'link' => $r['link']);
    }

    // --- Топ-5 самых подорожавших (×от старта) ---
    $over_rows = $pdo->query("
        SELECT p.name AS player, COALESCE(c.name,'—') AS club,
               tl.start_price, tl.current_bid, tl.id AS lid,
               (tl.current_bid / tl.start_price) AS mult
        FROM transfer_listings tl
        JOIN players p ON p.id = tl.player_id
        LEFT JOIN users u ON u.id = tl.current_bidder_id
        LEFT JOIN clubs c ON c.id = u.club_id
        WHERE tl.start_price > 0 AND tl.current_bid > tl.start_price $L
        ORDER BY mult DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $top_overpay = array();
    foreach ($over_rows as $o) {
        $pct = (floatval($o['start_price']) > 0)
            ? round((floatval($o['current_bid']) / floatval($o['start_price']) - 1) * 100)
            : 0;
        $top_overpay[] = array(
            'player' => $o['player'], 'club' => $o['club'],
            'growth_pct' => $pct,
            'start_fmt' => money_fmt($o['start_price']), 'current_fmt' => money_fmt($o['current_bid']),
            'link' => 'lot.php?id=' . intval($o['lid']),
        );
    }

    // --- Средняя цена игрока (по лотам со ставками) ---
    $q = $pdo->query("SELECT AVG(tl.current_bid) AS a, COUNT(*) AS n
                      FROM transfer_listings tl WHERE tl.current_bid > 0 $L");
    $avg = $q->fetch(PDO::FETCH_ASSOC);
    $avg_fmt = ($avg && intval($avg['n']) > 0) ? money_fmt($avg['a']) : null;

    // --- Оборот рынка ---
    $turnover = 0;
    $turnover += floatval($pdo->query("SELECT COALESCE(SUM(tl.current_bid),0) FROM transfer_listings tl WHERE tl.current_bid > 0 $L")->fetchColumn());
    $turnover += floatval($pdo->query("SELECT COALESCE(SUM(ll.current_bid),0) FROM transfer_loan_listings ll WHERE ll.current_bid > 0 $LL")->fetchColumn());
    $turnover += floatval($pdo->query("SELECT COALESCE(SUM(te.extra_payment),0) FROM transfer_exchanges te WHERE te.extra_payment > 0 AND te.status <> 'pending' $EX")->fetchColumn());

    // --- Кол-во лотов по типам ---
    $counts = array('auction' => 0, 'buyout' => 0, 'draft' => 0, 'loan' => 0, 'exchange' => 0, 'total' => 0);
    $q = $pdo->query("SELECT tl.is_buyout, tl.transfer_type FROM transfer_listings tl WHERE 1=1 $L");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (strpos((string)$r['transfer_type'], 'draft') === 0) $counts['draft']++;
        elseif (intval($r['is_buyout']) === 1) $counts['buyout']++;
        else $counts['auction']++;
    }
    $counts['loan'] = intval($pdo->query("SELECT COUNT(*) FROM transfer_loan_listings ll WHERE 1=1 $LL")->fetchColumn());
    $counts['exchange'] = intval($pdo->query("SELECT COUNT(*) FROM transfer_exchanges te WHERE te.status <> 'pending' $EX")->fetchColumn());
    $counts['total'] = $counts['auction'] + $counts['buyout'] + $counts['draft'] + $counts['loan'] + $counts['exchange'];

    // --- Деньги клубов: доходы (+) и расходы (−) по трансферам ---
    // Расходы (−): покупатель по ставкам/арендам + плательщик доплаты в обмене
    $spend_rows = $pdo->query("
        SELECT x.cid AS cid, c.name AS club, SUM(x.amount) AS total
        FROM (
            SELECT u.club_id AS cid, tl.current_bid AS amount
            FROM transfer_listings tl
            JOIN users u ON u.id = tl.current_bidder_id
            WHERE tl.current_bid > 0 AND tl.current_bidder_id > 0 AND u.club_id > 0 $L
            UNION ALL
            SELECT ll.current_bidder_club_id AS cid, ll.current_bid AS amount
            FROM transfer_loan_listings ll
            WHERE ll.current_bid > 0 AND ll.current_bidder_club_id > 0 $LL
            UNION ALL
            SELECT te.payment_from_club_id AS cid, te.extra_payment AS amount
            FROM transfer_exchanges te
            WHERE te.extra_payment > 0 AND te.payment_from_club_id > 0 AND te.status <> 'pending' $EX
        ) x
        JOIN clubs c ON c.id = x.cid
        GROUP BY x.cid, c.name")->fetchAll(PDO::FETCH_ASSOC);
    // Доходы (+): продавец по ставкам/арендам + получатель доплаты в обмене
    $income_rows = $pdo->query("
        SELECT x.cid AS cid, c.name AS club, SUM(x.amount) AS total
        FROM (
            SELECT u.club_id AS cid, tl.current_bid AS amount
            FROM transfer_listings tl
            JOIN users u ON u.id = tl.seller_id
            WHERE tl.current_bid > 0 AND tl.current_bidder_id > 0 AND u.club_id > 0 $L
            UNION ALL
            SELECT ll.lender_club_id AS cid, ll.current_bid AS amount
            FROM transfer_loan_listings ll
            WHERE ll.current_bid > 0 AND ll.lender_club_id > 0 $LL
            UNION ALL
            SELECT CASE WHEN te.payment_from_club_id = te.club_from_id THEN te.club_to_id ELSE te.club_from_id END AS cid,
                   te.extra_payment AS amount
            FROM transfer_exchanges te
            WHERE te.extra_payment > 0 AND te.payment_from_club_id > 0 AND te.status <> 'pending' $EX
        ) x
        JOIN clubs c ON c.id = x.cid
        GROUP BY x.cid, c.name")->fetchAll(PDO::FETCH_ASSOC);

    $club_map = array();
    foreach ($income_rows as $r) {
        $cid = intval($r['cid']);
        if (!isset($club_map[$cid])) $club_map[$cid] = array('name' => $r['club'], 'in' => 0.0, 'out' => 0.0);
        $club_map[$cid]['in'] += floatval($r['total']);
    }
    foreach ($spend_rows as $r) {
        $cid = intval($r['cid']);
        if (!isset($club_map[$cid])) $club_map[$cid] = array('name' => $r['club'], 'in' => 0.0, 'out' => 0.0);
        $club_map[$cid]['out'] += floatval($r['total']);
    }
    foreach ($club_map as $cid => $v) { $club_map[$cid]['bal'] = $v['in'] - $v['out']; }

    $top_plus = array();
    foreach (pm5_rank_clubs($club_map, 'in', true) as $v) {
        $top_plus[] = array('club' => $v['name'], 'amount_fmt' => money_fmt($v['in']));
    }
    $top_minus = array();
    foreach (pm5_rank_clubs($club_map, 'out', true) as $v) {
        $top_minus[] = array('club' => $v['name'], 'amount_fmt' => money_fmt($v['out']));
    }
    $top_balance = array();
    foreach (pm5_rank_clubs($club_map, 'bal', false) as $v) {
        $bal = $v['bal'];
        $sign = ($bal > 0) ? '+' : (($bal < 0) ? '-' : '');
        $top_balance[] = array(
            'club' => $v['name'],
            'amount_fmt' => $sign . money_fmt(abs($bal)),
            'positive' => ($bal >= 0),
        );
    }
    // Текущие бюджеты клубов (живой остаток, не зависит от выбранного окна)
    $budget_rows = $pdo->query("SELECT name, budget FROM clubs ORDER BY budget DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $top_budgets = array();
    foreach ($budget_rows as $r) {
        $top_budgets[] = array('club' => $r['name'], 'amount_fmt' => money_fmt($r['budget']));
    }

    // --- Топ-5 активных покупателей (по числу ставок) ---
    $buyers = $pdo->query("
        SELECT c.name AS club, COUNT(*) AS cnt
        FROM (
            SELECT u.club_id AS cid
            FROM transfer_bids b
            JOIN transfer_listings tl ON tl.id = b.listing_id
            JOIN users u ON u.id = b.bidder_id
            WHERE u.club_id > 0 $L
            UNION ALL
            SELECT lb.bidder_club_id AS cid
            FROM transfer_loan_bids lb
            JOIN transfer_loan_listings ll ON ll.id = lb.listing_id
            WHERE lb.bidder_club_id > 0 $LL
        ) x
        JOIN clubs c ON c.id = x.cid
        GROUP BY x.cid, c.name
        ORDER BY cnt DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $top_buyers = array();
    foreach ($buyers as $r) { $top_buyers[] = array('club' => $r['club'], 'bids' => intval($r['cnt'])); }

    // --- Топ-5 активных продавцов (по числу выставленных лотов) ---
    $sellers = $pdo->query("
        SELECT c.name AS club, COUNT(*) AS cnt
        FROM (
            SELECT u.club_id AS cid
            FROM transfer_listings tl
            JOIN users u ON u.id = tl.seller_id
            WHERE u.club_id > 0 $L
            UNION ALL
            SELECT ll.lender_club_id AS cid
            FROM transfer_loan_listings ll
            WHERE ll.lender_club_id > 0 $LL
        ) x
        JOIN clubs c ON c.id = x.cid
        GROUP BY x.cid, c.name
        ORDER BY cnt DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $top_sellers = array();
    foreach ($sellers as $r) { $top_sellers[] = array('club' => $r['club'], 'lots' => intval($r['cnt'])); }

    echo json_encode(array(
        'ok' => true,
        'windows' => $windows,
        'active_window_id' => $active_window_id,
        'scope' => array('id' => ($is_all ? 'all' : $wid), 'label' => $scope_label),
        'stats' => array(
            'top_priciest' => $top_priciest,
            'top_overpay' => $top_overpay,
            'top_bids' => $top_bids,
            'top_buyers' => $top_buyers,
            'top_sellers' => $top_sellers,
            'avg_fmt' => $avg_fmt,
            'turnover_fmt' => money_fmt($turnover),
            'counts' => $counts,
            'top_plus' => $top_plus,
            'top_minus' => $top_minus,
            'top_balance' => $top_balance,
            'top_budgets' => $top_budgets,
        ),
    ));
} catch (PDOException $e) {
    echo json_encode(array('ok' => false, 'error' => 'db_error', 'message' => $e->getMessage()));
}
