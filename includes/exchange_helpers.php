<?php

require_once __DIR__ . '/budget_helpers.php';

if (!function_exists('pm5_exchange_table_has_reserved_column')) {
    function pm5_exchange_table_has_reserved_column($db) {
        static $cached = null;
        if ($cached !== null) return $cached;
        $res = mysql_query("SHOW COLUMNS FROM `transfer_exchanges` LIKE 'extra_payment_reserved'", $db);
        $cached = ($res && mysql_num_rows($res) > 0);
        return $cached;
    }
}

// Резервирует доплату по обмену: списывает с клуба-плательщика и проставляет флаг.
// Возвращает true при успехе. Если столбец extra_payment_reserved отсутствует
// в схеме — резервирование не делается (старая логика).
if (!function_exists('pm5_reserve_exchange_extra_payment')) {
    function pm5_reserve_exchange_extra_payment($db, $exchange_id, $payer_club_id, $amount, $actor_user_id) {
        $exchange_id   = intval($exchange_id);
        $payer_club_id = intval($payer_club_id);
        $amount        = intval($amount);
        $actor_user_id = intval($actor_user_id);

        if ($amount <= 0 || $payer_club_id <= 0 || $exchange_id <= 0) return false;
        if (!pm5_exchange_table_has_reserved_column($db)) return false;

        $bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $payer_club_id LIMIT 1", $db);
        if (!$bud_res || mysql_num_rows($bud_res) === 0) return false;
        $old_bud = intval(mysql_result($bud_res, 0));

        $upd = mysql_query("UPDATE clubs SET budget = budget - $amount WHERE id = $payer_club_id AND budget >= $amount", $db);
        if (!$upd || mysql_affected_rows($db) === 0) return false;

        pm5_log_budget($db, $payer_club_id, $old_bud, $old_bud - $amount, $actor_user_id,
            'Резерв доплаты по обмену', 'exchange_reserve', $exchange_id);

        mysql_query("UPDATE transfer_exchanges SET extra_payment_reserved = 1 WHERE id = $exchange_id", $db);
        return true;
    }
}

// Возвращает зарезервированную доплату клубу-плательщику. Безопасно вызывать
// многократно: проверяет флаг extra_payment_reserved и сбрасывает его после возврата.
if (!function_exists('pm5_refund_exchange_extra_payment')) {
    function pm5_refund_exchange_extra_payment($db, $exchange_id, $reason, $actor_user_id) {
        $exchange_id   = intval($exchange_id);
        $actor_user_id = intval($actor_user_id);

        if (!pm5_exchange_table_has_reserved_column($db)) return false;

        $r = mysql_query("SELECT extra_payment, payment_from_club_id, extra_payment_reserved FROM transfer_exchanges WHERE id = $exchange_id LIMIT 1", $db);
        if (!$r || mysql_num_rows($r) === 0) return false;
        $ex = mysql_fetch_assoc($r);

        if (intval($ex['extra_payment_reserved']) !== 1) return false;
        $amount = intval($ex['extra_payment']);
        $payer  = intval($ex['payment_from_club_id']);
        if ($amount <= 0 || $payer <= 0) {
            mysql_query("UPDATE transfer_exchanges SET extra_payment_reserved = 0 WHERE id = $exchange_id", $db);
            return false;
        }

        $bud_res = mysql_query("SELECT budget FROM clubs WHERE id = $payer LIMIT 1", $db);
        $old_bud = ($bud_res && mysql_num_rows($bud_res) > 0) ? intval(mysql_result($bud_res, 0)) : 0;

        mysql_query("UPDATE clubs SET budget = budget + $amount WHERE id = $payer", $db);
        pm5_log_budget($db, $payer, $old_bud, $old_bud + $amount, $actor_user_id,
            $reason, 'exchange_refund', $exchange_id);

        mysql_query("UPDATE transfer_exchanges SET extra_payment_reserved = 0 WHERE id = $exchange_id", $db);
        return true;
    }
}
