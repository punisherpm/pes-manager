<?php

// Лимиты состава
define('PM5_ROSTER_MIN', 18);
define('PM5_ROSTER_ACTIVE_MAX', 32);
define('PM5_ROSTER_OWNED_MAX', 36);

/**
 * Возвращает срез состава клуба:
 *  - active_count  — игроки, физически числящиеся за клубом (players.club_id = X), включая взятых в аренду,
 *                    т.е. это «активный состав», который видит PES (≤ 32).
 *  - loaned_out    — игроки клуба, отданные в аренду (transfer_loans.status='active', lender_club_id = X).
 *  - loaned_in     — игроки, взятые клубом в аренду у других (transfer_loans.status='active', borrower_club_id = X).
 *  - owned_count   — общее число игроков во владении клуба = active_count − loaned_in + loaned_out (≤ 36).
 *  - active_gk     — число вратарей (position='GK') в активном составе.
 */
function pm5_get_roster_status($db, $club_id) {
    $club_id = intval($club_id);

    $active_count = 0;
    $active_gk = 0;
    $res = mysql_query("SELECT position FROM players WHERE club_id = $club_id", $db);
    if ($res) {
        while ($row = mysql_fetch_assoc($res)) {
            $active_count++;
            if (trim((string)$row['position']) === 'GK') {
                $active_gk++;
            }
        }
    }

    $loaned_out = 0;
    $res = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE status = 'active' AND lender_club_id = $club_id", $db);
    if ($res && mysql_num_rows($res) > 0) {
        $row = mysql_fetch_assoc($res);
        $loaned_out = intval($row['cnt']);
    }

    $loaned_in = 0;
    $res = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE status = 'active' AND borrower_club_id = $club_id", $db);
    if ($res && mysql_num_rows($res) > 0) {
        $row = mysql_fetch_assoc($res);
        $loaned_in = intval($row['cnt']);
    }

    $owned_count = $active_count - $loaned_in + $loaned_out;

    return array(
        'active_count' => $active_count,
        'loaned_out'   => $loaned_out,
        'loaned_in'    => $loaned_in,
        'owned_count'  => $owned_count,
        'active_gk'    => $active_gk,
        'min'          => PM5_ROSTER_MIN,
        'active_max'   => PM5_ROSTER_ACTIVE_MAX,
        'owned_max'    => PM5_ROSTER_OWNED_MAX,
    );
}

/**
 * Возвращает список предупреждений (строк) о состоянии состава.
 * Пустой массив = всё в норме.
 */
function pm5_roster_warnings($status) {
    $warnings = array();

    if ($status['owned_count'] < $status['min']) {
        $warnings[] = "В команде {$status['owned_count']} игроков — это меньше минимума ({$status['min']}). Доукомплектуйте состав.";
    }

    if ($status['active_gk'] < 1) {
        $warnings[] = "В активном составе нет вратаря. Нужен минимум один вратарь, не отданный в аренду.";
    }

    if ($status['active_count'] > $status['active_max']) {
        $warnings[] = "В активном составе {$status['active_count']} игроков — превышен лимит {$status['active_max']} (ограничение PES). Освободите места через продажу или аренду.";
    }

    if ($status['owned_count'] > $status['owned_max']) {
        $warnings[] = "Всего игроков во владении {$status['owned_count']} — превышен максимум {$status['owned_max']} (32 в составе + 4 в аренде).";
    }

    return $warnings;
}

/**
 * Возвращает HTML-баннер со статусом состава и предупреждениями.
 * Выводит даже когда всё ок — чтобы менеджер видел числа.
 */
function pm5_roster_status_html($db, $club_id) {
    $status = pm5_get_roster_status($db, $club_id);
    $warnings = pm5_roster_warnings($status);

    $ok = empty($warnings);
    $bg = $ok ? 'rgba(182,255,59,0.10)' : 'rgba(255,170,60,0.12)';
    $border = $ok ? 'rgba(182,255,59,0.35)' : 'rgba(255,170,60,0.55)';
    $icon = $ok ? 'fa-circle-check' : 'fa-triangle-exclamation';
    $icon_color = $ok ? '#b6ff3b' : '#ffaa3c';

    $html  = '<div style="margin:12px 0;padding:12px 16px;border-radius:12px;'
           . 'background:' . $bg . ';border:1px solid ' . $border . ';color:#eaf1ff;'
           . 'font-family:\'Segoe UI\',system-ui,Arial,sans-serif;font-size:13px;line-height:1.5">';
    $html .= '<div style="display:flex;align-items:center;gap:10px;font-weight:800;margin-bottom:6px">';
    $html .= '<i class="fas ' . $icon . '" style="color:' . $icon_color . '"></i>';
    $html .= 'Состав: ' . intval($status['active_count']) . '/' . intval($status['active_max']) . ' в активном составе'
           . ' &middot; всего ' . intval($status['owned_count']) . '/' . intval($status['owned_max'])
           . ' &middot; в аренде отдано ' . intval($status['loaned_out'])
           . ', взято ' . intval($status['loaned_in'])
           . ' &middot; вратарей в составе: ' . intval($status['active_gk']);
    $html .= '</div>';

    if (!$ok) {
        $html .= '<ul style="margin:4px 0 0;padding-left:22px;color:#ffd28a">';
        foreach ($warnings as $w) {
            $html .= '<li>' . htmlspecialchars($w, ENT_QUOTES, 'UTF-8') . '</li>';
        }
        $html .= '</ul>';
        $html .= '<div style="margin-top:6px;font-size:11px;color:#8fa3c7">Лимит: минимум ' . PM5_ROSTER_MIN
               . ', максимум ' . PM5_ROSTER_ACTIVE_MAX . ' в активном составе ('
               . PM5_ROSTER_OWNED_MAX . ' с учётом отданных в аренду), хотя бы 1 вратарь в активном составе.</div>';
    }

    $html .= '</div>';
    return $html;
}
