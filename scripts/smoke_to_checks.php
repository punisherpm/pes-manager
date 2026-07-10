<?php
header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/db_old.php';
require_once __DIR__ . '/../includes/money_helpers.php';
require_once __DIR__ . '/../includes/loan_helpers.php';

$fail = 0;
function smoke_ok($msg) { echo "[OK] $msg\n"; }
function smoke_fail($msg) { global $fail; $fail++; echo "[FAIL] $msg\n"; }

function assert_true($cond, $msg_ok, $msg_fail) {
    if ($cond) smoke_ok($msg_ok); else smoke_fail($msg_fail);
}

echo "=== PM5 TO Smoke Checks ===\n";

// 1) Money parser/formatter sanity
$cases = array(
    '7,5' => '7,5',
    '7.5' => '7,5',
    '7000000' => '7',
    '115500000' => '115,5'
);
foreach ($cases as $input => $expected_text) {
    $parsed = pm5_parse_million_input($input);
    $txt = pm5_format_millions($parsed);
    assert_true($txt === $expected_text, "money '{$input}' => '{$txt}'", "money '{$input}' expected '{$expected_text}', got '{$txt}'");
}

// 2) Active/current window detection
$window = pm5_get_active_window($db);
if ($window) {
    smoke_ok('Active TO detected: #' . intval($window['id']) . ' ' . $window['name']);
} else {
    smoke_ok('No active TO at runtime (allowed for smoke).');
}

// 3) Core tables presence
$tables = array('transfer_windows','transfer_listings','transfer_bids','transfer_loan_listings','transfer_loan_bids','transfer_loans','transfer_exchanges');
foreach ($tables as $t) {
    $res = mysql_query("SHOW TABLES LIKE '" . mysql_real_escape_string($t, $db) . "'", $db);
    assert_true($res && mysql_num_rows($res) > 0, "table $t exists", "table $t missing");
}

// 4) Query health checks
$q1 = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_listings WHERE active = 1", $db);
assert_true($q1 && mysql_num_rows($q1) > 0, 'active listings count query OK', 'active listings count query failed');

$q2 = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loan_listings WHERE status = 'active'", $db);
assert_true($q2 && mysql_num_rows($q2) > 0, 'active loan listings count query OK', 'active loan listings count query failed');

$q3 = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_exchanges WHERE status IN ('pending','approved')", $db);
assert_true($q3 && mysql_num_rows($q3) > 0, 'exchange status query OK', 'exchange status query failed');

echo "\n=== Smoke Result: FAIL={$fail} ===\n";
exit($fail > 0 ? 1 : 0);
