<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/check_transfer_window.php';
// Ставки разрешены пока лот активен и не истёк по expires_at.
// Жёсткая проверка end_time здесь не нужна — после end_time лоты живут в 10-минутном режиме.
// Но ограничиваем верхний край: после 23:59 последнего дня ТО ставки не принимаем.
$bid_window = pm5_get_current_window();
if (!$bid_window) {
    if (!function_exists('pm5_error_page')) require_once 'includes/helpers.php';
    pm5_error_page('Период ставок завершён.', 'transfer_market.php');
}
require_once 'includes/money_helpers.php';
require_once 'includes/finance_helpers.php';
require_once 'includes/notification_helpers.php';

if (!is_logged_in()) {
    die("Доступ запрещён.");
}

function bid_fail_with_popup($listing_id, $message) {
    $listing_id = intval($listing_id);
    $message = urlencode($message);
    header("Location: lot.php?id=" . $listing_id . "&msg=" . $message);
    exit;
}

$bidder_id = $_SESSION['user']['id'];
$club_id = intval($_SESSION['user']['club_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['listing_id']) || !isset($_POST['bid_million'])) {
        die("Некорректные данные. Пожалуйста, заполните форму заново.");
    }

    $listing_id = intval($_POST['listing_id']);
    $bid_amount = pm5_parse_million_input($_POST['bid_million']);

    if ($bid_amount < 1000000) {
        bid_fail_with_popup($listing_id, "Сумма ставки должна быть не менее 1 млн.");
    }

    // Получаем лот
    $res = mysql_query("SELECT * FROM transfer_listings WHERE id = $listing_id AND active = 1", $db);
    if (!$res) {
        die("Ошибка при запросе лота: " . mysql_error());
    }
    if (mysql_num_rows($res) == 0) {
        bid_fail_with_popup($listing_id, "Лот не найден или неактивен.");
    }

    $lot = mysql_fetch_assoc($res);

    // Проверка лимита покупок (7 за ТО, без драфтов, уволенных и защиты)
    $is_draft_lot = (isset($lot['transfer_type']) && strpos((string)$lot['transfer_type'], 'draft') === 0);
    $is_released_lot = (isset($lot['transfer_type']) && (string)$lot['transfer_type'] === 'released');
    $is_seller_defending = ($lot['seller_id'] == $bidder_id && $lot['is_buyout'] == 1);
    if (!$is_draft_lot && !$is_released_lot && !$is_seller_defending) {
        $tw_id = intval($lot['transfer_window_id']);
        $purchase_count_res = mysql_query("
            SELECT COUNT(*) FROM transfer_listings tl
            JOIN users bu ON bu.id = tl.current_bidder_id
            WHERE bu.club_id = $club_id
              AND tl.current_bidder_id != tl.seller_id
              AND tl.current_bid > 0
              AND tl.transfer_window_id = $tw_id
              AND (tl.transfer_type IS NULL OR (tl.transfer_type NOT LIKE 'draft%' AND tl.transfer_type <> 'released'))
              AND tl.id != $listing_id
        ", $db);
        $purchase_count = intval(mysql_result($purchase_count_res, 0));
        if ($purchase_count >= 7) {
            bid_fail_with_popup($listing_id, "Ваш клуб достиг лимита покупок (7) в этом трансферном окне.");
        }
    }

    // Проверка защиты выкупа
    $is_protection = 0;
    $protection_cost = 0;
    $expected_to_reverse = 0;
    if ($lot['seller_id'] == $bidder_id && $lot['is_buyout'] == 1) {
        $is_protection = 1;
        $player_id = intval($lot['player_id']);
        $res_salary = mysql_query("SELECT salary FROM players WHERE id = $player_id", $db);
        if (!$res_salary || mysql_num_rows($res_salary) == 0) {
            die("Не удалось получить зарплату игрока.");
        }
        $salary = intval(mysql_result($res_salary, 0));
        $protection_cost = $bid_amount - ($salary * 13);
        if ($protection_cost < 0) $protection_cost = 0;
        // При защите выкупа дополнительно списывается отмена ранее начисленного дохода
        // (см. блок ниже: $to_reverse). Учитываем это в проверке бюджета, иначе
        // итоговое списание (protection_cost + to_reverse) может увести клуб в минус.
        $buyout_cap_pre = intval($lot['start_price']);
        $expected_to_reverse = pm5_net_after_tax(min(intval($lot['current_bid']), $buyout_cap_pre));
        if ($expected_to_reverse < 0) $expected_to_reverse = 0;
    } elseif ($lot['seller_id'] == $bidder_id) {
        bid_fail_with_popup($listing_id, 'Нельзя ставить на собственного игрока.');
    }

    // Запрет на самоперебивание
    if (intval($lot['current_bidder_id']) === intval($bidder_id)) {
        bid_fail_with_popup($listing_id, 'Ваша ставка ещё никем не перебита.');
    }

    // Проверка минимальной ставки
    $current_bid = intval($lot['current_bid']);
    $bid_step = intval($lot['bid_step']);
    $start_price = intval($lot['start_price']);
    $min_required = ($current_bid > 0) ? $current_bid + $bid_step : $start_price;
    if ($bid_amount < $min_required) {
        bid_fail_with_popup($listing_id, "Ваша ставка должна быть не менее " . pm5_format_millions($min_required) . " млн");
    }

    // Запрет на уход в минус
    $user_club_id = intval($_SESSION['user']['club_id']);
    $cost_to_deduct = $is_protection ? $protection_cost : $bid_amount;
    $required_budget = $cost_to_deduct + ($is_protection ? $expected_to_reverse : 0);
    $club_budget_res = mysql_query("SELECT budget FROM clubs WHERE id = $user_club_id LIMIT 1", $db);
    if (!$club_budget_res || mysql_num_rows($club_budget_res) == 0) {
        bid_fail_with_popup($listing_id, "Не удалось определить бюджет вашего клуба.");
    }
    $club_budget_row = mysql_fetch_assoc($club_budget_res);
    if (intval($club_budget_row['budget']) < $required_budget) {
        bid_fail_with_popup($listing_id, "Недостаточно бюджета для этой ставки.");
    }

    // Вернуть деньги предыдущему участнику
    if (!empty($lot['current_bidder_id'])) {
        $prev_bidder_id = intval($lot['current_bidder_id']);
        $prev_bid_amount = intval($lot['current_bid']);

        $prev_club_res = mysql_query("SELECT club_id FROM users WHERE id = $prev_bidder_id", $db);
        if ($prev_club_res && mysql_num_rows($prev_club_res) > 0) {
            $prev_club_id = intval(mysql_result($prev_club_res, 0));

            // Для защиты выкупа резервировалась не вся ставка, а только protection_cost.
            $refund_amount = $prev_bid_amount;
            if (intval($lot['is_buyout']) == 1 && intval($lot['seller_id']) == $prev_bidder_id) {
                $player_id_for_refund = intval($lot['player_id']);
                $salary_res = mysql_query("SELECT salary FROM players WHERE id = $player_id_for_refund LIMIT 1", $db);
                if ($salary_res && mysql_num_rows($salary_res) > 0) {
                    $prev_salary = intval(mysql_result($salary_res, 0));
                    $refund_amount = $prev_bid_amount - ($prev_salary * 13);
                    if ($refund_amount < 0) {
                        $refund_amount = 0;
                    }
                }
            }

            if ($refund_amount > 0) {
                $prev_club_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $prev_club_id LIMIT 1", $db);
                $prev_club_old_bud = ($prev_club_bud_res && mysql_num_rows($prev_club_bud_res) > 0) ? intval(mysql_result($prev_club_bud_res, 0)) : 0;
                $r = mysql_query("UPDATE clubs SET budget = budget + $refund_amount WHERE id = $prev_club_id", $db);
                if (!$r) die("Ошибка при возврате бюджета предыдущему клубу: " . mysql_error());
                pm5_log_budget($db, $prev_club_id, $prev_club_old_bud, $prev_club_old_bud + $refund_amount, $bidder_id, 'Возврат ставки на аукционе', 'auction_refund', $listing_id);
            }
        }
    }

    // Списываем деньги у нового участника
    $bidder_old_bud = intval($club_budget_row['budget']);
    $r = mysql_query("UPDATE clubs SET budget = budget - $cost_to_deduct WHERE id = $user_club_id AND budget >= $required_budget", $db);
    if (!$r) die("Ошибка при списании бюджета у нового клуба: " . mysql_error());
    if (mysql_affected_rows($db) === 0) {
        bid_fail_with_popup($listing_id, "Недостаточно бюджета для этой ставки.");
    }
    pm5_log_budget($db, $user_club_id, $bidder_old_bud, $bidder_old_bud - $cost_to_deduct, $bidder_id, 'Ставка на аукционе', 'auction_bid', $listing_id);

    // Начисляем/списываем продавцу доход от продажи.
    // При обычных ставках — дельта между новой и предыдущей ставкой (с налогом 10%).
    // При защите выкупа — продавец не продаёт, а защищает: отменяем ранее начисленный доход.
    // При перебитии защиты — покупатель снова побеждает: возвращаем доход продавцу.
    $seller_id = intval($lot['seller_id']);
    $seller_club_res = mysql_query("SELECT club_id FROM users WHERE id = $seller_id", $db);
    if ($seller_club_res && mysql_num_rows($seller_club_res) > 0) {
        $seller_club_id = intval(mysql_result($seller_club_res, 0));

        if (intval($lot['is_buyout']) === 1) {
            $buyout_cap = intval($lot['start_price']);

            if ($is_protection) {
                // Продавец защищает выкуп — отменяем ранее начисленный доход,
                // т.к. продажа фактически не состоялась (покупателю вернули деньги).
                $to_reverse = pm5_net_after_tax(min(intval($lot['current_bid']), $buyout_cap));
                if ($to_reverse > 0) {
                    $seller_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
                    $seller_old_bud = ($seller_bud_res && mysql_num_rows($seller_bud_res) > 0) ? intval(mysql_result($seller_bud_res, 0)) : 0;
                    $r = mysql_query("UPDATE clubs SET budget = budget - $to_reverse WHERE id = $seller_club_id", $db);
                    if (!$r) die("Ошибка при отмене дохода продавца: " . mysql_error());
                    pm5_log_budget($db, $seller_club_id, $seller_old_bud, $seller_old_bud - $to_reverse, $bidder_id, 'Отмена дохода (защита выкупа)', 'auction_sale', $listing_id);
                }
            } elseif (intval($lot['seller_id']) == intval($lot['current_bidder_id'])) {
                // Покупатель перебивает защиту продавца — продажа снова актуальна,
                // начисляем продавцу доход заново.
                $to_credit = pm5_net_after_tax(min(intval($bid_amount), $buyout_cap));
                if ($to_credit > 0) {
                    $seller_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
                    $seller_old_bud = ($seller_bud_res && mysql_num_rows($seller_bud_res) > 0) ? intval(mysql_result($seller_bud_res, 0)) : 0;
                    $r = mysql_query("UPDATE clubs SET budget = budget + $to_credit WHERE id = $seller_club_id", $db);
                    if (!$r) die("Ошибка при начислении бюджета продавцу: " . mysql_error());
                    pm5_log_budget($db, $seller_club_id, $seller_old_bud, $seller_old_bud + $to_credit, $bidder_id, 'Доход от продажи игрока (перебита защита)', 'auction_sale', $listing_id);
                }
            } else {
                // Обычная ставка покупателя поверх другого покупателя на выкупном лоте.
                // Дельта = 0 из-за кэпа, но оставляем для корректности.
                $gross_prev_capped = min(intval($lot['current_bid']), $buyout_cap);
                $gross_new_capped = min(intval($bid_amount), $buyout_cap);
                $net_delta = pm5_net_after_tax($gross_new_capped) - pm5_net_after_tax($gross_prev_capped);
                if ($net_delta > 0) {
                    $seller_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
                    $seller_old_bud = ($seller_bud_res && mysql_num_rows($seller_bud_res) > 0) ? intval(mysql_result($seller_bud_res, 0)) : 0;
                    $r = mysql_query("UPDATE clubs SET budget = budget + $net_delta WHERE id = $seller_club_id", $db);
                    if (!$r) die("Ошибка при начислении бюджета продавцу: " . mysql_error());
                    pm5_log_budget($db, $seller_club_id, $seller_old_bud, $seller_old_bud + $net_delta, $bidder_id, 'Доход от продажи игрока', 'auction_sale', $listing_id);
                }
            }
        } else {
            // Обычный аукцион (не выкуп) — стандартная дельта.
            $gross_prev = intval($lot['current_bid']);
            $gross_new = intval($bid_amount);
            $net_delta = pm5_net_after_tax($gross_new) - pm5_net_after_tax($gross_prev);
            if ($net_delta > 0) {
                $seller_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $seller_club_id LIMIT 1", $db);
                $seller_old_bud = ($seller_bud_res && mysql_num_rows($seller_bud_res) > 0) ? intval(mysql_result($seller_bud_res, 0)) : 0;
                $r = mysql_query("UPDATE clubs SET budget = budget + $net_delta WHERE id = $seller_club_id", $db);
                if (!$r) die("Ошибка при начислении бюджета продавцу: " . mysql_error());
                pm5_log_budget($db, $seller_club_id, $seller_old_bud, $seller_old_bud + $net_delta, $bidder_id, 'Доход от продажи игрока', 'auction_sale', $listing_id);
            }
        }
    }

    // Обновляем лот
    $now = date('Y-m-d H:i:s');

    // По умолчанию после ставки лот получает таймер:
    // - 24 часа для аукциона/выкупа
    // - 12 часов для драфта
    $bid_ts = time();
    $timer_seconds = 86400;
    if (isset($lot['transfer_type']) && strpos((string)$lot['transfer_type'], 'draft') === 0) {
        $timer_seconds = 43200;
    }
    $normal_ts = $bid_ts + $timer_seconds;

    // Получаем end_time ТО лота
    $window_end_ts = 0;
    $window_res = mysql_query("SELECT end_time FROM transfer_windows WHERE id = " . intval($lot['transfer_window_id']) . " LIMIT 1", $db);
    if ($window_res && mysql_num_rows($window_res) > 0) {
        $window_row = mysql_fetch_assoc($window_res);
        $window_end_ts = strtotime($window_row['end_time']);
    }

    // Если обычный таймер выходит за end_time ТО — переходим в 10-минутный режим:
    // expires_at = max(end_time, bid_time) + 10мин.
    // Это позволяет лоту прожить минимум 10 минут после end_time, и каждая
    // новая ставка после end_time продлевает на 10 минут.
    if ($window_end_ts > 0 && $normal_ts > $window_end_ts) {
        $target_ts = max($window_end_ts, $bid_ts) + 600;
    } else {
        $target_ts = $normal_ts;
    }
    $expires_at = date('Y-m-d H:i:s', $target_ts);

    $r = mysql_query("
        UPDATE transfer_listings
        SET current_bid = $bid_amount,
            current_bidder_id = $bidder_id,
            expires_at = '$expires_at'
        WHERE id = $listing_id
    ", $db);
    if (!$r) die("Ошибка при обновлении лота: " . mysql_error());

    // История ставок
    $q = "INSERT INTO transfer_bids (listing_id, bidder_id, bid_amount, bid_time, is_protection)
          VALUES ($listing_id, $bidder_id, $bid_amount, '$now', $is_protection)";
    $r = mysql_query($q, $db);
    if (!$r) die("Ошибка при сохранении истории ставки: " . mysql_error() . "<br>Запрос: $q");

    // Уведомления: продавцу — о ставке на его игрока; прошлому лидеру — о перебитии.
    $notif_player_id = intval($lot['player_id']);
    $notif_name = '';
    $np_res = mysql_query("SELECT name FROM players WHERE id = $notif_player_id LIMIT 1", $db);
    if ($np_res && mysql_num_rows($np_res) > 0) {
        $notif_name = (string)mysql_result($np_res, 0);
    }
    $notif_link = 'lot.php?id=' . $listing_id;
    $seller_user_id = intval($lot['seller_id']);
    $prev_bidder_user_id = intval($lot['current_bidder_id']);
    if ($seller_user_id > 0 && $seller_user_id !== 999 && $seller_user_id !== intval($bidder_id)) {
        pm5_add_notification($db, $seller_user_id, 'bid_on_player',
            'Ставка на вашего игрока ' . $notif_name . ': ' . pm5_format_millions($bid_amount) . ' млн', $notif_link);
    }
    if ($prev_bidder_user_id > 0 && $prev_bidder_user_id !== intval($bidder_id) && $prev_bidder_user_id !== $seller_user_id) {
        pm5_add_notification($db, $prev_bidder_user_id, 'outbid',
            'Вашу ставку на ' . $notif_name . ' перебили — текущая ' . pm5_format_millions($bid_amount) . ' млн', $notif_link);
    }

    // Авто-снятие парного лота: при ставке на аукционном/выкупном/драфтовом лоте
    // отменяем активные арендные лоты этого же игрока (если на них ещё нет ставок).
    // Если на арендном лоте уже есть ставки — оставляем его в покое (редкий race),
    // но возвращаем все резервы для безопасности.
    $paired_player_id = intval($lot['player_id']);
    $loan_lots_res = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id = $paired_player_id AND status = 'active'", $db);
    if ($loan_lots_res) {
        while ($ll = mysql_fetch_assoc($loan_lots_res)) {
            $ll_id = intval($ll['id']);
            $bids_res = mysql_query("SELECT bidder_club_id, bid_amount FROM transfer_loan_bids WHERE listing_id = $ll_id", $db);
            if ($bids_res) {
                while ($lb = mysql_fetch_assoc($bids_res)) {
                    $b_club = intval($lb['bidder_club_id']);
                    $b_amt = intval($lb['bid_amount']);
                    if ($b_club > 0 && $b_amt > 0) {
                        $b_old_res = mysql_query("SELECT budget FROM clubs WHERE id = $b_club LIMIT 1", $db);
                        $b_old = ($b_old_res && mysql_num_rows($b_old_res) > 0) ? intval(mysql_result($b_old_res, 0)) : 0;
                        mysql_query("UPDATE clubs SET budget = budget + $b_amt WHERE id = $b_club", $db);
                        pm5_log_budget($db, $b_club, $b_old, $b_old + $b_amt, $bidder_id, 'Возврат ставки (снятие парного лота)', 'loan_refund', $ll_id);
                    }
                }
            }
            mysql_query("UPDATE transfer_loan_listings SET status = 'cancelled', current_bid = 0, current_bidder_user_id = NULL, current_bidder_club_id = NULL WHERE id = $ll_id", $db);
        }
    }

    bid_fail_with_popup($listing_id, 'Ставка успешно принята!');

} else {
    echo "<meta charset=\"UTF-8\">";
    echo "Неверный метод запроса.";
}
?>
