<?php
/**
 * AJAX/JSON-эндпоинт для виджетов рейтингов.
 *
 * Параметры:
 *   type       = club | manager | league   (default: club)
 *   scope      = alltime | season | multi  (default: alltime)
 *   season_id  = int (для scope=season)
 *   season_ids = ?season_ids[]=1&season_ids[]=2 (для scope=multi)
 *   limit      = int (default 10, max 200)
 */
require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/flag_helpers.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    echo json_encode(array('error' => 'auth required'));
    exit;
}

$type = isset($_GET['type']) ? $_GET['type'] : 'club';
if (!in_array($type, array('club', 'manager', 'league', 'national_team'), true)) $type = 'club';

$scope = isset($_GET['scope']) ? $_GET['scope'] : 'alltime';
if (!in_array($scope, array('alltime', 'season', 'multi'), true)) $scope = 'alltime';

$limit = isset($_GET['limit']) ? max(1, min(200, intval($_GET['limit']))) : 10;

$opts = array('limit' => $limit);
if ($scope === 'season') {
    $opts['scope'] = 'season';
    $opts['season_id'] = isset($_GET['season_id']) ? intval($_GET['season_id']) : 0;
} elseif ($scope === 'multi') {
    $opts['scope'] = 'multi';
    $opts['season_ids'] = isset($_GET['season_ids']) && is_array($_GET['season_ids'])
        ? array_map('intval', $_GET['season_ids']) : array();
} else {
    $opts['scope'] = 'alltime';
}

try {
    $rows = pm5_get_rating_top($pdo, $type, $opts);
    $out = array();
    foreach ($rows as $r) {
        // Флаг для сборных (ISO по стране)
        $flag = null;
        if ($type === 'national_team' && !empty($r['country'])) {
            $iso = pm5_nationality_to_iso($r['country']);
            if ($iso !== '') $flag = 'https://cdn.jsdelivr.net/npm/flag-icons@7/flags/4x3/' . $iso . '.svg';
        }
        $out[] = array(
            'rank'           => intval($r['rank']),
            'subject_id'     => intval($r['subject_id']),
            'name'           => isset($r['name']) ? $r['name'] : ('#' . intval($r['subject_id'])),
            'points'         => intval($r['points']),
            'matches_played' => intval($r['matches_played']),
            'wins'           => intval($r['wins']),
            'draws'          => intval($r['draws']),
            'losses'         => intval($r['losses']),
            'avg_points'     => round((float)$r['avg_points'], 3),
            'logo'           => isset($r['logo']) ? $r['logo'] : null,
            'flag'           => $flag,
        );
    }
    echo json_encode(array(
        'type'  => $type,
        'scope' => $scope,
        'rows'  => $out,
    ));
} catch (Exception $e) {
    echo json_encode(array('error' => $e->getMessage()));
}
