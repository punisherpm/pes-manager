<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/finance_helpers.php';

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['id'])) {
    die('Доступ запрещён.');
}

if (!isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die('Только администратор может отменять трансферы.');
}

function admin_cancel_redirect($url, $message) {
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    header('Location: ' . $url . $sep . 'msg=' . urlencode($message));
    exit;
}

$cancel_admin_id = isset($_SESSION['user']['id']) ? intval($_SESSION['user']['id']) : 0;
$type = isset($_GET['type']) ? trim((string)$_GET['type']) : '';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) {
    admin_cancel_redirect('transfer_market.php', 'Некорректный идентификатор трансфера.');
}

if ($type === 'listing') {
    $res = mysql_query("SELECT * FROM transfer_listings WHERE id = $id LIMIT 1", $db);
    if (!$res || mysql_num_rows($res) === 0) {
        admin_cancel_redirect('transfer_market.php', 'Лот не найден.');
    }
    $lot = mysql_fetch_assoc($res);

    $player_id = intval($lot['player_id']);
    $price = intval($lot['current_bid']);
    $seller_user_id = intval($lot['seller_id']);

    // Сумма, которую реально начислили продавцу при ставке. Для выкупа это нетто
    // после налога и с учётом кэпа (start_price); покупателю при этом возвращается полный current_bid.
    $is_buyout_lot = (isset($lot['is_buyout']) && intval($lot['is_buyout']) === 1);
    $seller_reverse = $is_buyout_lot
        ? pm5_net_after_tax(min($price, intval($lot['start_price'])))
        : $price;

    $buyer_user_id = isset($lot['current_bidder_id']) ? intval($lot['current_bidder_id']) : 0;
    if ($buyer_user_id <= 0 && $price > 0) {
        $last_bid_res = mysql_query("SELECT bidder_id FROM transfer_bids WHERE listing_id = $id ORDER BY bid_time DESC LIMIT 1", $db);
        if ($last_bid_res && mysql_num_rows($last_bid_res) > 0) {
            $buyer_user_id = intval(mysql_result($last_bid_res, 0));
        }
    }

    $buyer_club_id = 0;
    $seller_club_id = 0;

    $seller_user_res = mysql_query("SELECT club_id FROM users WHERE id = $seller_user_id LIMIT 1", $db);
    if (!$seller_user_res || mysql_num_rows($seller_user_res) === 0) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось определить клуб продавца.');
    }
    $seller_club_id = intval(mysql_result($seller_user_res, 0));

    if ($buyer_user_id > 0) {
        $buyer_user_res = mysql_query("SELECT club_id FROM users WHERE id = $buyer_user_id LIMIT 1", $db);
        if (!$buyer_user_res || mysql_num_rows($buyer_user_res) === 0) {
            admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось определить клуб покупателя.');
        }
        $buyer_club_id = intval(mysql_result($buyer_user_res, 0));
    }

    $player_res = mysql_query("SELECT club_id FROM players WHERE id = $player_id LIMIT 1", $db);
    if (!$player_res || mysql_num_rows($player_res) === 0) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Игрок не найден.');
    }
    $current_player_club = intval(mysql_result($player_res, 0));

    if (intval($lot['active']) === 1) {
        // Откат активного лота: если есть текущая ставка, вернуть резерв покупателю и забрать у продавца.
        if ($price > 0 && $buyer_club_id > 0) {
            $seller_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
            if (!$seller_budget_res || mysql_num_rows($seller_budget_res) === 0) {
                admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось получить бюджет клуба продавца.');
            }
            $seller_budget = intval(mysql_result($seller_budget_res, 0));
            if ($seller_budget < $seller_reverse) {
                admin_cancel_redirect('lot.php?id=' . $id, 'Откат активного лота невозможен: у продавца недостаточно средств для возврата ставки.');
            }
            $buyer_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $buyer_club_id LIMIT 1", $db);
            $buyer_old_bud = ($buyer_bud_res && mysql_num_rows($buyer_bud_res) > 0) ? intval(mysql_result($buyer_bud_res, 0)) : 0;

            mysql_query("UPDATE clubs SET budget = budget - $seller_reverse WHERE id = $seller_club_id", $db);
            pm5_log_budget($db, $seller_club_id, $seller_budget, $seller_budget - $seller_reverse, $cancel_admin_id, 'Отмена трансфера: возврат начисления', 'admin_cancel', $id);
            mysql_query("UPDATE clubs SET budget = budget + $price WHERE id = $buyer_club_id", $db);
            pm5_log_budget($db, $buyer_club_id, $buyer_old_bud, $buyer_old_bud + $price, $cancel_admin_id, 'Отмена трансфера: возврат ставки', 'admin_cancel', $id);
        }

        mysql_query("UPDATE transfer_listings SET active = 0, removed_at = NOW(), transfer_type = 'cancelled_admin', current_bid = 0, current_bidder_id = NULL WHERE id = $id LIMIT 1", $db);
        mysql_query("UPDATE players SET club_id = $seller_club_id, is_on_transfer = 0, on_transfer = NULL WHERE id = $player_id", $db);
        admin_cancel_redirect('lot.php?id=' . $id, 'Активный трансфер отменён администратором.');
    }

    // Откат завершённого трансфера (игрок уже перешёл)
    if ($buyer_user_id <= 0 || $price <= 0) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Лот завершён без продажи — откат не требуется.');
    }

    if ($current_player_club !== $buyer_club_id) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Откат невозможен: игрок уже не в клубе покупателя.');
    }

    $seller_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
    if (!$seller_budget_res || mysql_num_rows($seller_budget_res) === 0) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось получить бюджет клуба продавца.');
    }
    $seller_budget = intval(mysql_result($seller_budget_res, 0));

    if ($seller_budget < $seller_reverse) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Откат невозможен: у клуба продавца недостаточно средств для возврата.');
    }

    $buyer_bud_res2 = mysql_query("SELECT budget FROM clubs WHERE id = $buyer_club_id LIMIT 1", $db);
    $buyer_old_bud2 = ($buyer_bud_res2 && mysql_num_rows($buyer_bud_res2) > 0) ? intval(mysql_result($buyer_bud_res2, 0)) : 0;

    mysql_query("UPDATE clubs SET budget = budget - $seller_reverse WHERE id = $seller_club_id", $db);
    pm5_log_budget($db, $seller_club_id, $seller_budget, $seller_budget - $seller_reverse, $cancel_admin_id, 'Отмена трансфера: возврат начисления', 'admin_cancel', $id);
    mysql_query("UPDATE clubs SET budget = budget + $price WHERE id = $buyer_club_id", $db);
    pm5_log_budget($db, $buyer_club_id, $buyer_old_bud2, $buyer_old_bud2 + $price, $cancel_admin_id, 'Отмена трансфера: возврат средств покупателю', 'admin_cancel', $id);
    mysql_query("UPDATE players SET club_id = $seller_club_id, is_on_transfer = 0, on_transfer = NULL WHERE id = $player_id", $db);

    mysql_query("UPDATE transfer_listings SET transfer_type = 'cancelled_admin', current_bid = 0, current_bidder_id = NULL, removed_at = NOW() WHERE id = $id LIMIT 1", $db);

    admin_cancel_redirect('lot.php?id=' . $id, 'Трансфер отменён администратором: игрок и деньги возвращены.');
}

if ($type === 'draft') {
    $res = mysql_query("SELECT * FROM transfer_listings WHERE id = $id LIMIT 1", $db);
    if (!$res || mysql_num_rows($res) === 0) {
        admin_cancel_redirect('transfer_market.php', 'Драфт-лот не найден.');
    }
    $lot = mysql_fetch_assoc($res);
    if (!isset($lot['transfer_type']) || $lot['transfer_type'] !== 'draft') {
        admin_cancel_redirect('lot.php?id=' . $id, 'Это не драфт-лот.');
    }

    $player_id = intval($lot['player_id']);
    $price = intval($lot['current_bid']);
    $seller_user_id = intval($lot['seller_id']);
    $buyer_user_id = isset($lot['current_bidder_id']) ? intval($lot['current_bidder_id']) : 0;
    if ($buyer_user_id <= 0 && $price > 0) {
        $last_bid_res = mysql_query("SELECT bidder_id FROM transfer_bids WHERE listing_id = $id ORDER BY bid_time DESC LIMIT 1", $db);
        if ($last_bid_res && mysql_num_rows($last_bid_res) > 0) {
            $buyer_user_id = intval(mysql_result($last_bid_res, 0));
        }
    }

    $seller_user_res = mysql_query("SELECT club_id FROM users WHERE id = $seller_user_id LIMIT 1", $db);
    if (!$seller_user_res || mysql_num_rows($seller_user_res) === 0) {
        admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось определить клуб драфт-продавца.');
    }
    $seller_club_id = intval(mysql_result($seller_user_res, 0));

    $buyer_club_id = 0;
    if ($buyer_user_id > 0) {
        $buyer_user_res = mysql_query("SELECT club_id FROM users WHERE id = $buyer_user_id LIMIT 1", $db);
        if (!$buyer_user_res || mysql_num_rows($buyer_user_res) === 0) {
            admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось определить клуб покупателя драфта.');
        }
        $buyer_club_id = intval(mysql_result($buyer_user_res, 0));
    }

    if ($price > 0 && $buyer_club_id > 0) {
        $seller_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
        if (!$seller_budget_res || mysql_num_rows($seller_budget_res) === 0) {
            admin_cancel_redirect('lot.php?id=' . $id, 'Не удалось получить бюджет клуба драфт-продавца.');
        }
        $seller_budget = intval(mysql_result($seller_budget_res, 0));
        if ($seller_budget < $price) {
            admin_cancel_redirect('lot.php?id=' . $id, 'Откат драфта невозможен: у клуба-продавца недостаточно средств для возврата.');
        }
        $draft_buy_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $buyer_club_id LIMIT 1", $db);
        $draft_buy_old_bud = ($draft_buy_bud_res && mysql_num_rows($draft_buy_bud_res) > 0) ? intval(mysql_result($draft_buy_bud_res, 0)) : 0;

        mysql_query("UPDATE clubs SET budget = budget - $price WHERE id = $seller_club_id", $db);
        pm5_log_budget($db, $seller_club_id, $seller_budget, $seller_budget - $price, $cancel_admin_id, 'Отмена драфта: возврат начисления', 'admin_cancel', $id);
        mysql_query("UPDATE clubs SET budget = budget + $price WHERE id = $buyer_club_id", $db);
        pm5_log_budget($db, $buyer_club_id, $draft_buy_old_bud, $draft_buy_old_bud + $price, $cancel_admin_id, 'Отмена драфта: возврат ставки', 'admin_cancel', $id);
    }

    mysql_query("UPDATE transfer_listings SET active = 0, removed_at = NOW(), transfer_type = 'draft_cancelled_admin', current_bid = 0, current_bidder_id = NULL WHERE id = $id LIMIT 1", $db);
    mysql_query("UPDATE players SET club_id = $seller_club_id, is_on_transfer = 0, on_transfer = NULL WHERE id = $player_id", $db);
    admin_cancel_redirect('lot.php?id=' . $id, 'Драфт отменён администратором: игрок и деньги возвращены.');
}

if ($type === 'loan') {
    $res = mysql_query("SELECT * FROM transfer_loan_listings WHERE id = $id LIMIT 1", $db);
    if (!$res || mysql_num_rows($res) === 0) {
        admin_cancel_redirect('transfer_market.php', 'Лот аренды не найден.');
    }
    $lot = mysql_fetch_assoc($res);

    $listing_id = intval($lot['id']);
    $player_id = intval($lot['player_id']);
    $lender_club_id = intval($lot['lender_club_id']);

    if ($lot['status'] === 'active') {
        $bids_res = mysql_query("SELECT bidder_club_id, bid_amount FROM transfer_loan_bids WHERE listing_id = $listing_id", $db);
        if ($bids_res) {
            while ($bid = mysql_fetch_assoc($bids_res)) {
                $bidder_club_id = intval($bid['bidder_club_id']);
                $bid_amount = intval($bid['bid_amount']);
                if ($bidder_club_id > 0 && $bid_amount > 0) {
                    $loan_cancel_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $bidder_club_id LIMIT 1", $db);
                    $loan_cancel_old_bud = ($loan_cancel_bud_res && mysql_num_rows($loan_cancel_bud_res) > 0) ? intval(mysql_result($loan_cancel_bud_res, 0)) : 0;
                    mysql_query("UPDATE clubs SET budget = budget + $bid_amount WHERE id = $bidder_club_id", $db);
                    pm5_log_budget($db, $bidder_club_id, $loan_cancel_old_bud, $loan_cancel_old_bud + $bid_amount, $cancel_admin_id, 'Отмена аренды: возврат ставки', 'admin_cancel', $listing_id);
                }
            }
        }

        mysql_query("UPDATE transfer_loan_listings SET status = 'cancelled', current_bid = 0, current_bidder_user_id = NULL, current_bidder_club_id = NULL WHERE id = $listing_id LIMIT 1", $db);
        admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Арендный лот отменён администратором, ставки возвращены.');
    }

    if ($lot['status'] !== 'completed') {
        admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Откат возможен только для активного или завершённого лота аренды.');
    }

    $loan_res = mysql_query("SELECT * FROM transfer_loans WHERE listing_id = $listing_id ORDER BY id DESC LIMIT 1", $db);
    if (!$loan_res || mysql_num_rows($loan_res) === 0) {
        admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Активная аренда по лоту не найдена.');
    }
    $loan = mysql_fetch_assoc($loan_res);

    $borrower_club_id = intval($loan['borrower_club_id']);
    $compensation = intval($loan['compensation']);

    $player_res = mysql_query("SELECT club_id FROM players WHERE id = $player_id LIMIT 1", $db);
    if (!$player_res || mysql_num_rows($player_res) === 0) {
        admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Игрок аренды не найден.');
    }
    $current_player_club = intval(mysql_result($player_res, 0));
    if ($current_player_club !== $borrower_club_id) {
        admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Откат аренды невозможен: игрок уже не в клубе-арендаторе.');
    }

    if ($compensation > 0) {
        $lender_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $lender_club_id LIMIT 1", $db);
        if (!$lender_budget_res || mysql_num_rows($lender_budget_res) === 0) {
            admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Не удалось получить бюджет клуба-арендодателя.');
        }
        $lender_budget = intval(mysql_result($lender_budget_res, 0));
        if ($lender_budget < $compensation) {
            admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Откат аренды невозможен: у клуба-арендодателя недостаточно средств для возврата компенсации.');
        }

        $lender_bud_res_c = mysql_query("SELECT budget FROM clubs WHERE id = $lender_club_id LIMIT 1", $db);
        $lender_old_bud_c = ($lender_bud_res_c && mysql_num_rows($lender_bud_res_c) > 0) ? intval(mysql_result($lender_bud_res_c, 0)) : 0;
        $borrower_bud_res_c = mysql_query("SELECT budget FROM clubs WHERE id = $borrower_club_id LIMIT 1", $db);
        $borrower_old_bud_c = ($borrower_bud_res_c && mysql_num_rows($borrower_bud_res_c) > 0) ? intval(mysql_result($borrower_bud_res_c, 0)) : 0;
        mysql_query("UPDATE clubs SET budget = budget - $compensation WHERE id = $lender_club_id", $db);
        pm5_log_budget($db, $lender_club_id, $lender_old_bud_c, $lender_old_bud_c - $compensation, $cancel_admin_id, 'Отмена аренды: возврат компенсации', 'admin_cancel', $listing_id);
        mysql_query("UPDATE clubs SET budget = budget + $compensation WHERE id = $borrower_club_id", $db);
        pm5_log_budget($db, $borrower_club_id, $borrower_old_bud_c, $borrower_old_bud_c + $compensation, $cancel_admin_id, 'Отмена аренды: возврат ставки', 'admin_cancel', $listing_id);
    }

    mysql_query("UPDATE players SET club_id = $lender_club_id WHERE id = $player_id", $db);
    mysql_query("UPDATE transfer_loans SET status = 'finished', ended_at = NOW() WHERE id = " . intval($loan['id']) . " LIMIT 1", $db);
    mysql_query("UPDATE transfer_loan_listings SET status = 'cancelled' WHERE id = $listing_id LIMIT 1", $db);

    admin_cancel_redirect('loan_lot.php?id=' . $listing_id, 'Аренда отменена администратором: игрок и компенсация возвращены.');
}

if ($type === 'exchange') {
    $res = mysql_query("SELECT * FROM transfer_exchanges WHERE id = $id LIMIT 1", $db);
    if (!$res || mysql_num_rows($res) === 0) {
        admin_cancel_redirect('transfer_market.php', 'Обмен не найден.');
    }

    $exchange = mysql_fetch_assoc($res);
    if ($exchange['status'] !== 'approved') {
        admin_cancel_redirect('transfer_market.php', 'Откат доступен только для подтверждённых обменов.');
    }

    $club_from_id = intval($exchange['club_from_id']);
    $club_to_id = intval($exchange['club_to_id']);

    $players_from = array_filter(array_map('intval', explode(',', (string)$exchange['players_from'])));
    $players_to = array_filter(array_map('intval', explode(',', (string)$exchange['players_to'])));

    if (empty($players_from) && empty($players_to)) {
        admin_cancel_redirect('transfer_market.php', 'В обмене нет игроков для отката.');
    }

    foreach ($players_from as $pid) {
        $r = mysql_query("SELECT club_id FROM players WHERE id = $pid LIMIT 1", $db);
        if (!$r || mysql_num_rows($r) === 0 || intval(mysql_result($r, 0)) !== $club_to_id) {
            admin_cancel_redirect('transfer_market.php', 'Откат обмена невозможен: игрок из клуба-источника уже не в ожидаемом клубе.');
        }
    }

    foreach ($players_to as $pid) {
        $r = mysql_query("SELECT club_id FROM players WHERE id = $pid LIMIT 1", $db);
        if (!$r || mysql_num_rows($r) === 0 || intval(mysql_result($r, 0)) !== $club_from_id) {
            admin_cancel_redirect('transfer_market.php', 'Откат обмена невозможен: игрок из клуба-получателя уже не в ожидаемом клубе.');
        }
    }

    $extra_payment = intval($exchange['extra_payment']);
    $payment_from_club_id = intval($exchange['payment_from_club_id']);

    if ($extra_payment > 0 && $payment_from_club_id > 0) {
        $receiver_club_id = ($payment_from_club_id === $club_from_id) ? $club_to_id : $club_from_id;

        $receiver_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $receiver_club_id LIMIT 1", $db);
        if (!$receiver_budget_res || mysql_num_rows($receiver_budget_res) === 0) {
            admin_cancel_redirect('transfer_market.php', 'Не удалось получить бюджет клуба-получателя доплаты.');
        }
        $receiver_budget = intval(mysql_result($receiver_budget_res, 0));

        if ($receiver_budget < $extra_payment) {
            admin_cancel_redirect('transfer_market.php', 'Откат обмена невозможен: у клуба-получателя доплаты недостаточно средств для возврата.');
        }

        mysql_query("UPDATE clubs SET budget = budget - $extra_payment WHERE id = $receiver_club_id", $db);
        mysql_query("UPDATE clubs SET budget = budget + $extra_payment WHERE id = $payment_from_club_id", $db);
    }

    foreach ($players_from as $pid) {
        mysql_query("UPDATE players SET club_id = $club_from_id WHERE id = $pid", $db);
    }
    foreach ($players_to as $pid) {
        mysql_query("UPDATE players SET club_id = $club_to_id WHERE id = $pid", $db);
    }

    mysql_query("UPDATE transfer_exchanges SET status = 'cancelled_admin' WHERE id = $id LIMIT 1", $db);
    admin_cancel_redirect('transfer_market.php', 'Обмен отменён администратором: игроки и деньги возвращены.');
}

admin_cancel_redirect('transfer_market.php', 'Неизвестный тип отката.');
