<?php
/**
 * Создание игрока в БД из конвертации Sofifa (админ).
 *
 * Принимает JSON = basePayload конвертера (converter-core.js, как у драфта),
 * но в отличие от draft_create.php НЕ создаёт трансферный лот: игрок заводится
 * как свободный агент (club_id = NULL, is_on_transfer = 0). Назначается id_pes.
 *
 * Доступ: только админ. Возвращает JSON.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';

if (!is_logged_in() || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    echo json_encode(array('success' => false, 'error' => 'forbidden'));
    exit;
}

function addp_extract_sofifa_id($url) {
    if (preg_match('~sofifa\.com/player/([0-9]+)~i', (string)$url, $m)) {
        return intval($m[1]);
    }
    return 0;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if ($raw === '' || !is_array($data)) {
    echo json_encode(array('success' => false, 'error' => 'bad_json'));
    exit;
}

// Имя обязательно — без него игрок бессмысленен.
$name = isset($data['name']) ? trim((string)$data['name']) : '';
if ($name === '') {
    echo json_encode(array('success' => false, 'error' => 'no_name', 'message' => 'Не удалось определить имя игрока из конвертации.'));
    exit;
}

// --- Свободный агент, без лота ---
$data['club_id']             = null;   // вне клуба
$data['is_on_transfer']      = 0;      // не на трансфере
$data['on_transfer']         = null;
$data['salary']              = 0;
$data['needs_salary_update'] = 1;      // назначить зп при попадании в клуб

// Лучшая позиция без звёздочки.
if (isset($data['position'])) {
    $data['position'] = str_replace('*', '', (string)$data['position']);
}

// Спецспособности конвертер шлёт с суффиксом _sa (чтобы не конфликтовать с
// одноимёнными колонками). Перекладываем в реальные колонки players.
foreach (array('reaction', 'side', 'penalties') as $sa) {
    $val = (!empty($data[$sa . '_sa']) || !empty($data[$sa])) ? 1 : 0;
    $data[$sa] = $val;
}

// Дефолты PES-стилей/номеров (конвертер их не присылает, нужны для экспорта
// в option-файл) — как в draft_create.php.
if (!isset($data['dribble_style']))       $data['dribble_style'] = 1;
if (!isset($data['free_kick_style']))     $data['free_kick_style'] = 1;
if (!isset($data['pk_style']))            $data['pk_style'] = 1;
if (!isset($data['drop_kick_style']))     $data['drop_kick_style'] = 1;
if (!isset($data['international_number'])) $data['international_number'] = 0;
if (!isset($data['classic_number']))      $data['classic_number'] = 0;

// Sofifa ID из ссылки.
$sofifaId = addp_extract_sofifa_id(isset($data['sofifa_url']) ? $data['sofifa_url'] : '');
if ($sofifaId > 0) {
    $data['id_sofifa'] = $sofifaId;

    // Запрет дубля по Sofifa ID (как в драфте).
    $existsRes = mysql_query("SELECT id, name FROM players WHERE id_sofifa = " . intval($sofifaId) . " LIMIT 1", $db);
    if ($existsRes && mysql_num_rows($existsRes) > 0) {
        $ex = mysql_fetch_assoc($existsRes);
        echo json_encode(array(
            'success' => false,
            'error'   => 'sofifa_duplicate',
            'message' => 'Игрок с таким Sofifa ID уже есть в базе: ' . $ex['name'] . ' (ID ' . $ex['id'] . ').'
        ));
        exit;
    }
}

// Автоопределение цвета кожи по фото Sofifa (только если колонка есть на хостинге).
$skinColCheck = mysql_query("SHOW COLUMNS FROM `players` LIKE 'skin_color'", $db);
if ($skinColCheck && mysql_num_rows($skinColCheck) > 0) {
    if (!isset($data['skin_color']) || $data['skin_color'] === '' || $data['skin_color'] === null) {
        $data['skin_color'] = ($sofifaId > 0 && function_exists('pm5_detect_skin_color_from_sofifa'))
            ? pm5_detect_skin_color_from_sofifa($sofifaId, 1)
            : 1;
    }
}

// Колонки players, которые принимаем из конвертера (как в draft_create.php).
$fields = array(
    'name', 'position', 'positions_all',
    'id_sofifa',
    'salary', 'club_id', 'is_on_transfer', 'on_transfer',
    'age', 'nationality', 'height', 'weight', 'foot_side', 'pitch_side',
    'weak_foot_acc', 'weak_foot_freq', 'consistency', 'condition',
    'injury', 'needs_salary_update', 'skin_color',

    'attack', 'defence', 'balance', 'stamina', 'speed', 'acceleration',
    'response', 'agility', 'dribble_accuracy', 'dribble_speed',
    'short_pass_accuracy', 'short_pass_speed', 'long_pass_accuracy',
    'long_pass_speed', 'shot_accuracy', 'shot_power', 'shot_technique',
    'free_kick', 'curling', 'header', 'jump', 'technique', 'aggression',
    'mentality', 'gk_ability', 'teamwork',

    'dribbling', 'tactical_dribble', 'positioning', 'reaction',
    'playmaking', 'passing', 'scoring', 'one_on_one', 'post_player',
    'lines', 'middle_shooting', 'side', 'centre', 'penalties',
    'one_touch_pass', 'outside', 'marking', 'sliding', 'covering',
    'd_line_control', 'penalty_stopper', 'one_on_one_stopper',
    'long_throw',

    'dribble_style', 'free_kick_style', 'pk_style', 'drop_kick_style',
    'international_number', 'classic_number'
);

// Высоту/вес конвертер может прислать строкой ("180cm"/"75kg") — берём число.
foreach (array('height', 'weight') as $numf) {
    if (isset($data[$numf]) && $data[$numf] !== null && $data[$numf] !== '') {
        $digits = preg_replace('/[^0-9]/', '', (string)$data[$numf]);
        $data[$numf] = ($digits !== '') ? intval($digits) : null;
    }
}

$cols   = array();
$values = array();
foreach ($fields as $f) {
    if (!array_key_exists($f, $data)) continue;
    $cols[] = '`' . $f . '`';
    if ($data[$f] === null || $data[$f] === '') {
        $values[] = 'NULL';
    } else {
        $values[] = "'" . mysql_real_escape_string((string)$data[$f]) . "'";
    }
}

if (!$cols) {
    echo json_encode(array('success' => false, 'error' => 'no_fields'));
    exit;
}

$sql = 'INSERT INTO `players` (' . implode(',', $cols) . ') VALUES (' . implode(',', $values) . ')';
if (!mysql_query($sql, $db)) {
    echo json_encode(array('success' => false, 'error' => 'insert_failed', 'message' => mysql_error($db)));
    exit;
}

$playerId = (int)mysql_insert_id($db);

// Назначаем id_pes: как у драфта — замещаем самого слабого незаигранного из
// реестра, иначе генерируем свободный слот.
// Если превью уже показало слот (desired_id_pes) и он всё ещё свободен —
// используем именно его, чтобы присвоенное совпало с показанным.
$new_id_pes = 0;
$desired = isset($data['desired_id_pes']) ? intval($data['desired_id_pes']) : 0;
if ($desired > 0) {
    $chk = mysql_query("SELECT id FROM players WHERE id_pes = $desired LIMIT 1", $db);
    if (!$chk || mysql_num_rows($chk) === 0) {
        $new_id_pes = $desired; // слот ещё не занят — берём показанный в превью
    }
}
if ($new_id_pes <= 0 && function_exists('pm5_pick_weak_roster_slot')) {
    $new_id_pes = pm5_pick_weak_roster_slot($db);
}
if ($new_id_pes <= 0 && function_exists('pm5_generate_unique_id_pes')) {
    $new_id_pes = pm5_generate_unique_id_pes($db);
}
if ($new_id_pes > 0) {
    mysql_query("UPDATE players SET id_pes = $new_id_pes WHERE id = $playerId", $db);
}

echo json_encode(array(
    'success'   => true,
    'player_id' => $playerId,
    'id_pes'    => $new_id_pes,
    'name'      => $name
));
exit;
