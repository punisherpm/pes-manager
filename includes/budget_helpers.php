<?php

function pm5_log_budget($db, $club_id, $old_budget, $new_budget, $user_id, $reason, $ref_type = 'manual', $ref_id = null) {
    $club_id      = intval($club_id);
    $old_budget   = intval($old_budget);
    $new_budget   = intval($new_budget);
    $user_id      = intval($user_id);
    $reason_esc   = mysql_real_escape_string($reason, $db);
    $ref_type_esc = mysql_real_escape_string($ref_type, $db);
    $ref_id_sql   = ($ref_id !== null) ? intval($ref_id) : 'NULL';

    mysql_query("
        INSERT INTO budget_history (club_id, old_budget, new_budget, changed_by, changed_at, reason, reference_type, reference_id)
        VALUES ($club_id, $old_budget, $new_budget, $user_id, NOW(), '$reason_esc', '$ref_type_esc', $ref_id_sql)
    ", $db);
}
