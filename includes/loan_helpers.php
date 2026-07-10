<?php

require_once __DIR__ . '/finance_helpers.php';
require_once __DIR__ . '/budget_helpers.php';
require_once __DIR__ . '/check_transfer_window.php';

function pm5_get_active_window($db) {
    // Окно считается активным до 23:59 последнего дня (аренды/обмены)
    $cw = pm5_get_current_window();
    if (!$cw) return null;
    $res = mysql_query("SELECT * FROM transfer_windows WHERE id = " . intval($cw['id']) . " LIMIT 1", $db);
    if ($res && mysql_num_rows($res) > 0) {
        return mysql_fetch_assoc($res);
    }
    return null;
}

function pm5_get_next_window_id($current_window_id, $db) {
    return pm5_get_window_id_after_steps($current_window_id, 1, $db);
}

function pm5_get_window_id_after_steps($current_window_id, $steps, $db) {
    $current_window_id = intval($current_window_id);
    $steps = intval($steps);
    if ($steps < 1) $steps = 1;

    $res = mysql_query("SELECT id FROM transfer_windows WHERE id > $current_window_id ORDER BY id ASC", $db);
    if (!$res || mysql_num_rows($res) == 0) return 0;

    $ids = array();
    while ($row = mysql_fetch_assoc($res)) {
        $ids[] = intval($row['id']);
    }

    if (count($ids) < $steps) return 0;
    return intval($ids[$steps - 1]);
}

// Имя ТО возврата по правилу аренды: текущее имя + 1.0.
// Пример: 0.5 → 1.5, 1.0 → 2.0, 2.0 → 3.0. Формат всегда X.Y (одна цифра после точки).
function pm5_calc_loan_return_window_name($current_window_name) {
    $current = floatval($current_window_name);
    if ($current <= 0) return null;
    return number_format($current + 1.0, 1, '.', '');
}

// Найти ID ТО по имени, если оно существует в БД. Иначе 0.
function pm5_get_window_id_by_name($name, $db) {
    $name_esc = mysql_real_escape_string((string)$name);
    $res = mysql_query("SELECT id FROM transfer_windows WHERE name = '$name_esc' LIMIT 1", $db);
    if ($res && mysql_num_rows($res) > 0) {
        return intval(mysql_result($res, 0));
    }
    return 0;
}

function pm5_finalize_loan_listing($listing_id, $bid_id, $db, &$error_out, $user_id = 0) {
    $listing_id = intval($listing_id);
    $bid_id = intval($bid_id);
    $error_out = null;

    $res_listing = mysql_query("SELECT * FROM transfer_loan_listings WHERE id = $listing_id LIMIT 1", $db);
    if (!$res_listing || mysql_num_rows($res_listing) == 0) {
        $error_out = 'Лот аренды не найден.';
        return false;
    }
    $listing = mysql_fetch_assoc($res_listing);
    if ($listing['status'] !== 'active') {
        $error_out = 'Лот аренды уже закрыт.';
        return false;
    }

    $res_bid = mysql_query("SELECT * FROM transfer_loan_bids WHERE id = $bid_id AND listing_id = $listing_id LIMIT 1", $db);
    if (!$res_bid || mysql_num_rows($res_bid) == 0) {
        $error_out = 'Ставка по аренде не найдена.';
        return false;
    }
    $bid = mysql_fetch_assoc($res_bid);

    $player_id = intval($listing['player_id']);
    $lender_club_id = intval($listing['lender_club_id']);
    $borrower_club_id = intval($bid['bidder_club_id']);
    $compensation = intval($bid['bid_amount']);
    $window_id = intval($listing['transfer_window_id']);

    $res_player = mysql_query("SELECT club_id FROM players WHERE id = $player_id LIMIT 1", $db);
    if (!$res_player || mysql_num_rows($res_player) == 0) {
        $error_out = 'Игрок не найден.';
        return false;
    }
    $player = mysql_fetch_assoc($res_player);
    if (intval($player['club_id']) !== $lender_club_id) {
        $error_out = 'Игрок уже не принадлежит арендодателю.';
        return false;
    }

    $res_take_limit = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE borrower_club_id = $borrower_club_id AND start_window_id = $window_id", $db);
    $take_cnt = 0;
    if ($res_take_limit && mysql_num_rows($res_take_limit) > 0) {
        $take_row = mysql_fetch_assoc($res_take_limit);
        $take_cnt = intval($take_row['cnt']);
    }
    if ($take_cnt >= 2) {
        $error_out = 'Клуб уже взял максимум 2 игроков в аренду за текущее ТО.';
        return false;
    }

    $res_give_limit = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE lender_club_id = $lender_club_id AND start_window_id = $window_id", $db);
    $give_cnt = 0;
    if ($res_give_limit && mysql_num_rows($res_give_limit) > 0) {
        $give_row = mysql_fetch_assoc($res_give_limit);
        $give_cnt = intval($give_row['cnt']);
    }
    if ($give_cnt >= 2) {
        $error_out = 'Клуб уже отдал максимум 2 игроков в аренду за текущее ТО.';
        return false;
    }

    // Считаем имя ТО возврата (current + 1.0). ТО с этим именем может ещё
    // не существовать в БД — это нормально, cron вернёт игрока, когда оно настанет.
    $current_window_name = isset($listing['transfer_window_id']) ? '' : '';
    $cw_res = mysql_query("SELECT name FROM transfer_windows WHERE id = $window_id LIMIT 1", $db);
    if ($cw_res && mysql_num_rows($cw_res) > 0) {
        $current_window_name = mysql_result($cw_res, 0);
    }
    $return_window_name = pm5_calc_loan_return_window_name($current_window_name);
    if ($return_window_name === null) {
        $error_out = 'Не удалось определить имя ТО возврата (текущее ТО имеет некорректное имя).';
        return false;
    }
    $return_window_name_esc = mysql_real_escape_string($return_window_name);
    // Если ТО возврата уже создано в БД — заполним и end_window_id для UI.
    $end_window_id = pm5_get_window_id_by_name($return_window_name, $db);

    // Все ставки держатся в резерве до выбора победителя: возвращаем средства всем НЕвыбранным платным ставкам.
    // Возврат не должен зависеть от размера выбранной ставки — иначе при выборе бесплатной (0 млн) ставки
    // платные ставки других клубов оставались бы заблокированными в резерве.
    $res_all_bids = mysql_query("SELECT id, bidder_club_id, bid_amount FROM transfer_loan_bids WHERE listing_id = $listing_id", $db);
    if ($res_all_bids) {
        while ($row_bid = mysql_fetch_assoc($res_all_bids)) {
            $row_bid_id = intval($row_bid['id']);
            $row_bidder_club = intval($row_bid['bidder_club_id']);
            $row_bid_amount = intval($row_bid['bid_amount']);
            if ($row_bid_id !== $bid_id && $row_bidder_club > 0 && $row_bid_amount > 0) {
                $refund_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $row_bidder_club LIMIT 1", $db);
                $refund_old_bud = ($refund_bud_res && mysql_num_rows($refund_bud_res) > 0) ? intval(mysql_result($refund_bud_res, 0)) : 0;
                mysql_query("UPDATE clubs SET budget = budget + $row_bid_amount WHERE id = $row_bidder_club", $db);
                pm5_log_budget($db, $row_bidder_club, $refund_old_bud, $refund_old_bud + $row_bid_amount, $user_id, 'Возврат ставки по аренде', 'loan_refund', $listing_id);
            }
        }
    }

    if ($compensation > 0) {
        // У выбранной ставки деньги уже были в резерве с момента её создания.
        $net_compensation = pm5_net_after_tax($compensation);
        $lender_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $lender_club_id LIMIT 1", $db);
        $lender_old_bud = ($lender_bud_res && mysql_num_rows($lender_bud_res) > 0) ? intval(mysql_result($lender_bud_res, 0)) : 0;
        mysql_query("UPDATE clubs SET budget = budget + $net_compensation WHERE id = $lender_club_id", $db);
        pm5_log_budget($db, $lender_club_id, $lender_old_bud, $lender_old_bud + $net_compensation, $user_id, 'Компенсация за аренду игрока', 'loan_sale', $listing_id);
    }

    $now = date('Y-m-d H:i:s');
    $end_window_id_sql = $end_window_id > 0 ? $end_window_id : 'NULL';

    // Сначала пишем запись аренды. Если INSERT падает (например, по constraint),
    // НЕ переводим игрока — иначе он зависнет в чужом клубе без записи аренды.
    $ins_ok = mysql_query("INSERT INTO transfer_loans (listing_id, player_id, lender_club_id, borrower_club_id, compensation, start_window_id, end_window_id, return_window_name, started_at, status)
                 VALUES ($listing_id, $player_id, $lender_club_id, $borrower_club_id, $compensation, $window_id, $end_window_id_sql, '$return_window_name_esc', '$now', 'active')", $db);
    if (!$ins_ok) {
        $error_out = 'Не удалось сохранить аренду в БД: ' . mysql_error($db);
        return false;
    }

    mysql_query("UPDATE players SET club_id = $borrower_club_id WHERE id = $player_id", $db);

    mysql_query("UPDATE transfer_loan_listings
                 SET status = 'completed', selected_bid_id = $bid_id, current_bid = $compensation,
                     current_bidder_user_id = " . intval($bid['bidder_user_id']) . ",
                     current_bidder_club_id = $borrower_club_id,
                     loan_end_window_id = $end_window_id_sql,
                     return_window_name = '$return_window_name_esc'
                 WHERE id = $listing_id", $db);

    return true;
}
