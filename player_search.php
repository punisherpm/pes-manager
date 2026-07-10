<?php
/**
 * Быстрый поиск игроков по фамилии (AJAX, для поповера в хедере).
 *   GET q=<строка> → до 8 игроков, имя начинается/содержит запрос.
 * Возвращает {ok:true, items:[{id,name,pos,club}]}.
 */
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';

if (!function_exists('is_logged_in') || !is_logged_in()) {
    echo json_encode(array('ok' => false, 'items' => array()));
    exit;
}

$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$items = array();
$len = function_exists('mb_strlen') ? mb_strlen($q, 'UTF-8') : strlen($q);

if ($q !== '' && $len >= 2) {
    $qe = mysql_real_escape_string($q, $db);
    $res = mysql_query("SELECT p.id, p.name, p.position, c.name AS club
                        FROM players p
                        LEFT JOIN clubs c ON c.id = p.club_id
                        WHERE p.name LIKE '%$qe%'
                        ORDER BY (p.name LIKE '$qe%') DESC, p.name ASC
                        LIMIT 8", $db);
    if ($res) {
        while ($r = mysql_fetch_assoc($res)) {
            $items[] = array(
                'id'   => (int)$r['id'],
                'name' => $r['name'],
                'pos'  => function_exists('pm5_display_position') ? pm5_display_position($r['position']) : $r['position'],
                'club' => $r['club'] !== null ? $r['club'] : '',
            );
        }
    }
}

echo json_encode(array('ok' => true, 'items' => $items));
