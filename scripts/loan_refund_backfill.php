<?php
/**
 * Одноразовый бэкфилл: возврат денег непобедившим участникам лотов аренды,
 * где арендодатель выбрал бесплатную (0 млн) ставку. До фикса pm5_finalize_loan_listing
 * возврат был обёрнут в `if ($compensation > 0)` и не срабатывал в этом случае.
 *
 * Запуск (на хостинге через браузер):
 *   /scripts/loan_refund_backfill.php?dry=1   — посмотреть, что будет возвращено
 *   /scripts/loan_refund_backfill.php?run=1   — выполнить возврат
 *
 * Защита от двойного возврата: проверяем budget_history по
 * (reference_type='loan_refund', reference_id=$listing_id, club_id=$bidder).
 */

header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_old.php';
require_once __DIR__ . '/../includes/budget_helpers.php';

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die("Только админ.\n");
}

$dry_run = !isset($_GET['run']);
$actor_user_id = intval($_SESSION['user']['id']);

echo $dry_run ? "=== DRY RUN (добавь ?run=1 для выполнения) ===\n\n" : "=== ВЫПОЛНЯЕТСЯ ВОЗВРАТ ===\n\n";

// 1. Находим все завершённые лоты, где выбранная ставка = 0.
$sql_lots = "
SELECT l.id AS listing_id, l.selected_bid_id, l.player_id, l.lender_club_id,
       b.bid_amount AS selected_amount
FROM transfer_loan_listings l
JOIN transfer_loan_bids b ON b.id = l.selected_bid_id
WHERE l.status = 'completed'
  AND l.selected_bid_id IS NOT NULL
  AND b.bid_amount = 0
";
$res_lots = mysql_query($sql_lots, $db);
if (!$res_lots) die("Ошибка: " . mysql_error($db) . "\n");

$total_refunded = 0;
$total_amount = 0;

while ($lot = mysql_fetch_assoc($res_lots)) {
    $listing_id = intval($lot['listing_id']);
    $selected_bid_id = intval($lot['selected_bid_id']);

    echo "Лот #$listing_id (выбранная ставка = 0 млн):\n";

    // 2. Все остальные платные ставки на этом лоте.
    $sql_bids = "
    SELECT id, bidder_club_id, bid_amount
    FROM transfer_loan_bids
    WHERE listing_id = $listing_id
      AND id != $selected_bid_id
      AND bid_amount > 0
      AND bidder_club_id > 0
    ";
    $res_bids = mysql_query($sql_bids, $db);
    if (!$res_bids) { echo "  ошибка: " . mysql_error($db) . "\n"; continue; }

    while ($bid = mysql_fetch_assoc($res_bids)) {
        $bid_id = intval($bid['id']);
        $bidder_club = intval($bid['bidder_club_id']);
        $amount = intval($bid['bid_amount']);

        // 3. Проверяем — не возвращали ли уже.
        $chk = mysql_query("
            SELECT id FROM budget_history
            WHERE club_id = $bidder_club
              AND reference_type = 'loan_refund'
              AND reference_id = $listing_id
            LIMIT 1
        ", $db);
        if ($chk && mysql_num_rows($chk) > 0) {
            echo "  bid #$bid_id (клуб $bidder_club, $amount) — уже возвращено, пропуск\n";
            continue;
        }

        if ($dry_run) {
            echo "  bid #$bid_id (клуб $bidder_club): вернётся " . number_format($amount/1000000, 2) . " млн\n";
        } else {
            $bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $bidder_club LIMIT 1", $db);
            $old_bud = ($bud_res && mysql_num_rows($bud_res) > 0) ? intval(mysql_result($bud_res, 0)) : 0;
            mysql_query("UPDATE clubs SET budget = budget + $amount WHERE id = $bidder_club", $db);
            pm5_log_budget($db, $bidder_club, $old_bud, $old_bud + $amount, $actor_user_id,
                'Возврат ставки по аренде (бэкфилл)', 'loan_refund', $listing_id);
            echo "  bid #$bid_id (клуб $bidder_club): возвращено " . number_format($amount/1000000, 2) . " млн\n";
        }
        $total_refunded++;
        $total_amount += $amount;
    }
}

echo "\nИтого: " . $total_refunded . " ставок, " . number_format($total_amount/1000000, 2) . " млн\n";
echo $dry_run ? "(dry run — деньги не двигались)\n" : "(возврат выполнен)\n";
