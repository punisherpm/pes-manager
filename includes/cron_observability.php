<?php

function pm5_cron_runs_table_exists($db) {
    $res = mysql_query("SHOW TABLES LIKE 'cron_job_runs'", $db);
    return ($res && mysql_num_rows($res) > 0);
}

function pm5_cron_observe_start($db, $job_name, $meta_text) {
    if (!pm5_cron_runs_table_exists($db)) return 0;

    $job_name = mysql_real_escape_string($job_name, $db);
    $meta_text = mysql_real_escape_string($meta_text, $db);
    $host = function_exists('gethostname') ? gethostname() : '';
    $host = mysql_real_escape_string((string)$host, $db);
    $pid = function_exists('getmypid') ? intval(getmypid()) : 0;

    $q = "INSERT INTO cron_job_runs (job_name, status, started_at, host, pid, meta_text)\n"
       . "VALUES ('$job_name', 'running', NOW(), '" . $host . "', " . $pid . ", '" . $meta_text . "')";

    if (!mysql_query($q, $db)) return 0;
    return intval(mysql_insert_id($db));
}

function pm5_cron_observe_finish($db, $run_id, $status, $processed, $success, $errors, $message) {
    $run_id = intval($run_id);
    if ($run_id <= 0) return;

    $allowed = array('ok', 'warning', 'failed');
    if (!in_array($status, $allowed, true)) $status = 'failed';

    $processed = intval($processed);
    $success = intval($success);
    $errors = intval($errors);
    $message = mysql_real_escape_string((string)$message, $db);
    $status_esc = mysql_real_escape_string($status, $db);

    mysql_query(
        "UPDATE cron_job_runs\n"
      . "SET status = '$status_esc', finished_at = NOW(), processed_count = $processed, success_count = $success, error_count = $errors, message = '$message'\n"
      . "WHERE id = $run_id\n"
      . "LIMIT 1",
        $db
    );
}
