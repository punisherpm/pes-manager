<?php

function pm5_round_to_half_million($amount) {
    $amount = floatval($amount);
    return intval(round($amount / 500000) * 500000);
}

// Зарплата: шаг 100 000, минимум 500 000
function pm5_round_salary($amount) {
    $amount = intval(round(floatval($amount) / 100000)) * 100000;
    return max(500000, $amount);
}

function pm5_format_salary($amount) {
    return pm5_format_millions_precise(pm5_round_salary(intval($amount))) . ' млн';
}

function pm5_parse_million_input($value) {
    if (is_array($value)) return 0;

    $raw = trim((string)$value);
    if ($raw === '') return 0;

    // Убираем обычные/неразрывные пробелы и апострофы-разделители тысяч.
    $normalized = str_replace(array(' ', "\xC2\xA0", "'"), '', $raw);

    // Поддержка и 7,5 и 7.5
    $has_decimal_separator = (strpos($normalized, ',') !== false || strpos($normalized, '.') !== false);
    $normalized = str_replace(',', '.', $normalized);

    if ($normalized === '' || !is_numeric($normalized)) return 0;

    $numeric = floatval($normalized);

    // Защита от «ввода с нулями»:
    // - если пользователь ввёл десятичную часть (7,5 / 7.5) — считаем, что это миллионы;
    // - если ввёл большое целое число без разделителя (например 7000000 / 115500000),
    //   считаем, что это абсолютная сумма в валюте;
    // - иначе считаем, что это миллионы.
    if ($has_decimal_separator) {
        $amount = $numeric * 1000000;
    } elseif ($numeric >= 100000) {
        $amount = $numeric;
    } else {
        $amount = $numeric * 1000000;
    }

    return pm5_round_to_half_million($amount);
}


function pm5_parse_million_input_precise($value) {
    if (is_array($value)) return 0;

    $raw = trim((string)$value);
    if ($raw === '') return 0;

    $normalized = str_replace(array(' ', "Â ", "'"), '', $raw);
    $has_decimal_separator = (strpos($normalized, ',') !== false || strpos($normalized, '.') !== false);
    $normalized = str_replace(',', '.', $normalized);

    if ($normalized === '' || !is_numeric($normalized)) return 0;

    $numeric = floatval($normalized);

    if ($has_decimal_separator) {
        $amount = $numeric * 1000000;
    } elseif ($numeric >= 100000) {
        $amount = $numeric;
    } else {
        $amount = $numeric * 1000000;
    }

    return intval(round($amount));
}

function pm5_format_millions_precise($amount) {
    if (is_string($amount)) {
        $amount = str_replace(array(' ', "\xC2\xA0"), '', $amount);
        $amount = str_replace(',', '.', $amount);
    }

    if (!is_numeric($amount)) {
        $amount = 0;
    }

    $amount = intval(round(floatval($amount)));
    $millions = $amount / 1000000;

    if ($amount % 1000000 === 0) {
        return (string)intval($millions);
    }

    if ($amount % 100000 === 0) {
        $text = number_format($millions, 1, ',', '');
        return rtrim(rtrim($text, '0'), ',');
    }

    $text = number_format($millions, 2, ',', '');
    return rtrim(rtrim($text, '0'), ',');
}

function pm5_format_millions($amount) {
    $amount = pm5_round_to_half_million($amount);
    $millions = $amount / 1000000;
    if (abs($millions - round($millions)) < 0.00001) {
        return (string)intval(round($millions));
    }
    $text = number_format($millions, 1, ',', '');
    return rtrim(rtrim($text, '0'), ',');
}
