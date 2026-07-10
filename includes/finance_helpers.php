<?php

require_once __DIR__ . '/money_helpers.php';

if (!function_exists('pm5_net_after_tax')) {
    function pm5_net_after_tax($gross_amount) {
        $gross = max(0, intval($gross_amount));
        // Налог 10%, итог округляется до ближайшего 0,5 млн (по правилам математики),
        // чтобы бюджеты в БД всегда были кратны 0,5 млн.
        return pm5_round_to_half_million($gross * 0.9);
    }
}

if (!function_exists('pm5_tax_amount')) {
    function pm5_tax_amount($gross_amount) {
        $gross = max(0, intval($gross_amount));
        $net = pm5_net_after_tax($gross);
        return $gross - $net;
    }
}
