<?php
header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/db_old.php';

$fail = 0;
$warn = 0;

function gate_ok($msg) { echo "[OK] $msg\n"; }
function gate_warn($msg) { global $warn; $warn++; echo "[WARN] $msg\n"; }
function gate_fail($msg) { global $fail; $fail++; echo "[FAIL] $msg\n"; }

function table_exists($db, $table) {
    $table = mysql_real_escape_string($table, $db);
    $res = mysql_query("SHOW TABLES LIKE '$table'", $db);
    return ($res && mysql_num_rows($res) > 0);
}

function column_exists($db, $table, $column) {
    $table = mysql_real_escape_string($table, $db);
    $column = mysql_real_escape_string($column, $db);
    $res = mysql_query("SHOW COLUMNS FROM `$table` LIKE '$column'", $db);
    return ($res && mysql_num_rows($res) > 0);
}

echo "=== PM5 TO Release Gate ===\n";

$res_active = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time ORDER BY id DESC", $db);
if (!$res_active) {
    gate_fail('Ошибка запроса активного ТО: ' . mysql_error($db));
} else {
    $cnt = mysql_num_rows($res_active);
    if ($cnt == 0) {
        gate_warn('Сейчас нет активного ТО (это допустимо, если запускаете gate до открытия).');
    } elseif ($cnt > 1) {
        gate_fail('Найдено более одного активного ТО. Проверьте пересечения окон.');
    } else {
        $w = mysql_fetch_assoc($res_active);
        gate_ok('Активное ТО: #' . intval($w['id']) . ' (' . $w['name'] . ').');
    }
}

$res_overlap = mysql_query("\n    SELECT COUNT(*) AS cnt\n    FROM transfer_windows w1\n    JOIN transfer_windows w2 ON w1.id < w2.id\n      AND w1.start_time < w2.end_time\n      AND w2.start_time < w1.end_time\n", $db);
if ($res_overlap && mysql_num_rows($res_overlap) > 0) {
    $row = mysql_fetch_assoc($res_overlap);
    if (intval($row['cnt']) > 0) gate_fail('Есть пересекающиеся окна в transfer_windows.');
    else gate_ok('Пересечений окон не найдено.');
} else {
    gate_fail('Не удалось проверить пересечения окон.');
}

$required_tables = array('transfer_windows','transfer_listings','transfer_bids','transfer_exchanges','transfer_loan_listings','transfer_loan_bids','transfer_loans');
foreach ($required_tables as $t) {
    if (table_exists($db, $t)) gate_ok("Таблица $t присутствует.");
    else gate_fail("Таблица $t отсутствует.");
}

if (column_exists($db, 'transfer_exchanges', 'confirmed_at')) gate_ok('transfer_exchanges.confirmed_at присутствует.');
else gate_fail('transfer_exchanges.confirmed_at отсутствует (нужна миграция).');

if (table_exists($db, 'cron_job_runs')) {
    gate_ok('Таблица cron_job_runs присутствует.');

    $jobs = array('cron_close_expired_lots','cron_close_expired_loan_lots','cron_finish_loans');
    foreach ($jobs as $job) {
        $job_esc = mysql_real_escape_string($job, $db);
        $res = mysql_query("SELECT status, started_at, finished_at FROM cron_job_runs WHERE job_name='$job_esc' ORDER BY id DESC LIMIT 1", $db);
        if ($res && mysql_num_rows($res) > 0) {
            $r = mysql_fetch_assoc($res);
            gate_ok("Последний запуск $job: статус={$r['status']}, start={$r['started_at']}, finish={$r['finished_at']}.");
        } else {
            gate_warn("Нет записей запусков для $job.");
        }
    }
} else {
    gate_warn('Таблица cron_job_runs отсутствует: наблюдаемость cron ограничена.');
}

$res_orphan = mysql_query("\n    SELECT COUNT(*) AS cnt\n    FROM transfer_loans tl\n    LEFT JOIN players p ON p.id = tl.player_id\n    WHERE tl.status='active' AND (p.id IS NULL)\n", $db);
if ($res_orphan && mysql_num_rows($res_orphan) > 0) {
    $row = mysql_fetch_assoc($res_orphan);
    if (intval($row['cnt']) > 0) gate_fail('Есть активные аренды без игрока (битые данные).');
    else gate_ok('Битых активных аренд не найдено.');
} else {
    gate_fail('Не удалось проверить битые активные аренды.');
}

echo "\n=== Result: FAIL={$fail}, WARN={$warn} ===\n";
exit($fail > 0 ? 2 : 0);
