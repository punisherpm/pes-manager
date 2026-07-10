<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);
@set_time_limit(0);

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        echo '<br>❌ Фатальная ошибка: ' . htmlspecialchars($err['message'], ENT_QUOTES, 'UTF-8');
    }
});

header('Content-Type: text/html; charset=utf-8');
echo '<style>body{font-size:105%;font-family:Segoe UI,Arial,sans-serif;}</style>';

if (session_id() === '') {
    session_start();
}

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die('Доступ запрещён');
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die('❌ Ошибка: PDO-подключение не найдено в ../includes/db.php');
}

function import_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function import_echo($text) {
    echo import_h($text) . '<br>';
    if (function_exists('ob_flush')) {
        @ob_flush();
    }
    flush();
}

function import_pdo_error_text($pdo) {
    if (!is_object($pdo) || !method_exists($pdo, 'errorInfo')) {
        return 'unknown_pdo_error';
    }
    $err = $pdo->errorInfo();
    if (is_array($err) && isset($err[2]) && $err[2] !== null && $err[2] !== '') {
        return (string)$err[2];
    }
    return 'unknown_pdo_error';
}

function import_normalize_header($header) {
    $header = trim((string)$header);
    $header = str_replace("\xEF\xBB\xBF", '', $header);
    $header = str_replace("\r", '', $header);
    $header = str_replace("\n", '', $header);
    $header = preg_replace('/\s+/u', ' ', $header);
    return strtoupper($header);
}

function import_get_row_value($row, $keys, $default = '') {
    foreach ($keys as $key) {
        if (isset($row[$key])) {
            return $row[$key];
        }
    }
    return $default;
}

function import_detect_delimiter($line) {
    $candidates = array(';', ',', "\t");
    $best = ';';
    $bestCount = 0;

    foreach ($candidates as $delimiter) {
        $parsed = str_getcsv($line, $delimiter);
        $count = is_array($parsed) ? count($parsed) : 0;

        if ($count > $bestCount) {
            $bestCount = $count;
            $best = $delimiter;
        }

        if ($count > 0) {
            $normalized = import_normalize_header($parsed[0]);
            if ($normalized === 'NAME' || $normalized === 'PLAYER NAME') {
                return $delimiter;
            }
        }
    }

    return $best;
}

function import_to_int_or_null($value) {
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    return intval($value);
}

function import_trim_or_null($value) {
    $value = trim((string)$value);
    return ($value === '') ? null : $value;
}

if (!function_exists('import_trim_or_nul')) {
    function import_trim_or_nul($value) {
        return import_trim_or_null($value);
    }
}

function import_assign_if_exists(&$player_data, $column, $value, $player_columns) {
    if (isset($player_columns[$column])) {
        $player_data[$column] = $value;
    }
}

function import_get_position_flag($row, $position_code) {
    $position_code = strtoupper(trim((string)$position_code));
    if ($position_code === '') {
        return 0;
    }

    $direct = import_get_row_value($row, array(
        $position_code,
        'POS ' . $position_code,
        'POSITION ' . $position_code
    ), '');

    if ($direct !== '') {
        return intval($direct);
    }

    foreach ($row as $header_name => $header_value) {
        $header_name = strtoupper(trim((string)$header_name));
        if (preg_match('/^' . preg_quote($position_code, '/') . '\s+\d+$/u', $header_name)) {
            return intval($header_value);
        }
    }

    return 0;
}

function import_club_key($name) {
    $name = trim((string)$name);
    if (function_exists('mb_strtolower')) {
        $name = mb_strtolower($name, 'UTF-8');
    } else {
        $name = strtolower($name);
    }
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = preg_replace('/\b(fc|cf|fk|sc)\b\.?/u', '', $name);
    $name = preg_replace('/\s+/u', ' ', $name);
    return trim($name);
}

function import_prepare_cached_insert_stmt($pdo, $insert_columns, &$stmt_cache) {
    $cache_key = implode('|', $insert_columns);

    if (isset($stmt_cache[$cache_key]) && is_object($stmt_cache[$cache_key])) {
        return $stmt_cache[$cache_key];
    }

    $sql = 'INSERT INTO players (`' . implode('`,`', $insert_columns) . '`) VALUES (' . implode(',', array_fill(0, count($insert_columns), '?')) . ')';
    $stmt = $pdo->prepare($sql);

    if (!$stmt) {
        throw new PDOException('prepare INSERT players failed: ' . import_pdo_error_text($pdo));
    }

    $stmt_cache[$cache_key] = $stmt;
    return $stmt;
}

import_echo('✅ Старт импорта');
import_echo('ℹ️ Версия импорт-скрипта: 2026-05-21-ambiguous-log');

$filename = __DIR__ . '/final_converted.csv';
if (!file_exists($filename)) {
    die('❌ CSV файл не найден');
}

$handle = fopen($filename, 'r');
if (!$handle) {
    die('❌ Не удалось открыть CSV файл');
}

$first_line = fgets($handle);
if ($first_line === false) {
    fclose($handle);
    die('❌ Некорректный CSV: пустой файл');
}

$delimiter = import_detect_delimiter($first_line);
rewind($handle);

$raw_header = fgetcsv($handle, 0, $delimiter);
if ($raw_header === false || !isset($raw_header[0])) {
    fclose($handle);
    die('❌ Некорректный CSV: не удалось прочитать заголовок');
}

$header = array();
foreach ($raw_header as $value) {
    $header[] = import_normalize_header($value);
}

if (!in_array('NAME', $header, true) && !in_array('PLAYER NAME', $header, true)) {
    fclose($handle);
    die('❌ В CSV не найдена колонка NAME/PLAYER NAME');
}

$position_codes = array(
    'GK'  => 0,
    'CWP' => 2,
    'CBT' => 3,
    'SB'  => 4,
    'DMF' => 5,
    'WB'  => 6,
    'CMF' => 7,
    'SMF' => 8,
    'AMF' => 9,
    'WF'  => 10,
    'SS'  => 11,
    'CF'  => 12
);
$code_to_position = array_flip($position_codes);

$club_names_map = array();
$invalid_rows = 0;
$empty_name_rows = 0;
$total_csv_rows = 0;

while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
    $total_csv_rows++;

    if (count($data) !== count($header)) {
        $invalid_rows++;
        continue;
    }

    $row = array_combine($header, $data);
    if ($row === false) {
        $invalid_rows++;
        continue;
    }

    $name = trim((string)import_get_row_value($row, array('NAME', 'PLAYER NAME')));
    if ($name === '') {
        $empty_name_rows++;
        continue;
    }

    $club_name = trim((string)import_get_row_value($row, array('CLUB TEAM', 'CLUB')));
    if ($club_name === '') {
        $club_name = 'Без клуба';
    }

    $club_names_map[$club_name] = true;
}
fclose($handle);

import_echo('ℹ️ Прочитано строк CSV: ' . intval($total_csv_rows) . ' (предварительный проход)');

$club_names = array_keys($club_names_map);
natcasesort($club_names);
$club_names = array_values($club_names);

$created_clubs = 0;
$inserted_players = 0;
$updated_players = 0;
$skipped_players = 0;

$protected_update_columns = array(
    'id' => true,
    'id_sofifa' => true,
    'salary' => true,
    'needs_salary_update' => true
);

try {
    $pdo->beginTransaction();

    $player_columns = array();
    $columns_stmt = $pdo->query('SHOW COLUMNS FROM players');
    if (!$columns_stmt) {
        throw new PDOException('SHOW COLUMNS FROM players failed: ' . import_pdo_error_text($pdo));
    }

    while ($column_row = $columns_stmt->fetch(PDO::FETCH_ASSOC)) {
        if (isset($column_row['Field'])) {
            $player_columns[$column_row['Field']] = true;
        }
    }

    if (empty($player_columns)) {
        throw new PDOException('Не удалось прочитать структуру таблицы players');
    }

    $club_id_map = array();
    $club_id_map_by_key = array();

    $existing_clubs_stmt = $pdo->query('SELECT id, name FROM clubs');
    if (!$existing_clubs_stmt) {
        throw new PDOException('SELECT id, name FROM clubs failed: ' . import_pdo_error_text($pdo));
    }

    while ($club_row = $existing_clubs_stmt->fetch(PDO::FETCH_ASSOC)) {
        $existing_name = trim((string)$club_row['name']);
        if ($existing_name === '') {
            continue;
        }

        $existing_id = intval($club_row['id']);
        $club_id_map[$existing_name] = $existing_id;

        $club_key = import_club_key($existing_name);
        if ($club_key !== '' && !isset($club_id_map_by_key[$club_key])) {
            $club_id_map_by_key[$club_key] = $existing_id;
        }
    }

    $insert_club_stmt = $pdo->prepare('INSERT INTO clubs (name) VALUES (?)');
    if (!$insert_club_stmt) {
        throw new PDOException('prepare INSERT clubs failed: ' . import_pdo_error_text($pdo));
    }

    foreach ($club_names as $club_name) {
        $club_key = import_club_key($club_name);

        if (isset($club_id_map[$club_name])) {
            continue;
        }

        if ($club_key !== '' && isset($club_id_map_by_key[$club_key])) {
            $club_id_map[$club_name] = intval($club_id_map_by_key[$club_key]);
            continue;
        }

        $insert_club_stmt->execute(array($club_name));
        $new_club_id = intval($pdo->lastInsertId());

        $club_id_map[$club_name] = $new_club_id;
        if ($club_key !== '' && !isset($club_id_map_by_key[$club_key])) {
            $club_id_map_by_key[$club_key] = $new_club_id;
        }

        $created_clubs++;
    }

    $select_by_sofifa_stmt = null;
    if (isset($player_columns['id_sofifa'])) {
        $select_by_sofifa_stmt = $pdo->prepare('SELECT id, club_id FROM players WHERE id_sofifa = ? LIMIT 1');
        if (!$select_by_sofifa_stmt) {
            throw new PDOException('prepare SELECT by id_sofifa failed: ' . import_pdo_error_text($pdo));
        }
    }

    $select_by_name_club_stmt = $pdo->prepare('SELECT id FROM players WHERE name = ? AND club_id <=> ? LIMIT 1');
    if (!$select_by_name_club_stmt) {
        throw new PDOException('prepare SELECT by name+club failed: ' . import_pdo_error_text($pdo));
    }

    $select_by_name_stmt = $pdo->prepare('SELECT id FROM players WHERE name = ?');
    if (!$select_by_name_stmt) {
        throw new PDOException('prepare SELECT by name failed: ' . import_pdo_error_text($pdo));
    }

    $ambiguous_skipped = 0;

    import_echo('ℹ️ Начинаем вставку / обновление игроков...');

    $handle_insert = fopen($filename, 'r');
    if (!$handle_insert) {
        throw new PDOException('Не удалось повторно открыть CSV для вставки игроков');
    }

    $raw_header_insert = fgetcsv($handle_insert, 0, $delimiter);
    if ($raw_header_insert === false || !isset($raw_header_insert[0])) {
        fclose($handle_insert);
        throw new PDOException('Некорректный CSV при повторном чтении заголовка');
    }

    $header_insert = array();
    foreach ($raw_header_insert as $value) {
        $header_insert[] = import_normalize_header($value);
    }

    $insert_stmt_cache = array();
    $update_stmt_cache = array();

    while (($data = fgetcsv($handle_insert, 0, $delimiter)) !== false) {
        if (count($data) !== count($header_insert)) {
            $skipped_players++;
            continue;
        }

        $row = array_combine($header_insert, $data);
        if ($row === false) {
            $skipped_players++;
            continue;
        }

        $name = trim((string)import_get_row_value($row, array('NAME', 'PLAYER NAME')));
        if ($name === '') {
            $skipped_players++;
            continue;
        }

        $club_name = trim((string)import_get_row_value($row, array('CLUB TEAM', 'CLUB')));
        if ($club_name === '') {
            $club_name = 'Без клуба';
        }

        $club_id = null;
        if (isset($club_id_map[$club_name])) {
            $club_id = intval($club_id_map[$club_name]);
        }

        $raw_registered_position = import_get_row_value($row, array('REGISTERED POSITION'));
        $raw_pos = strtoupper(trim(str_replace(' ', '', (string)$raw_registered_position)));

        if (isset($position_codes[$raw_pos])) {
            $position = $raw_pos;
        } elseif (is_numeric($raw_pos) && isset($code_to_position[intval($raw_pos)])) {
            $position = $code_to_position[intval($raw_pos)];
        } else {
            $position = null;
        }

        $positions_all = array();
        foreach ($position_codes as $pos => $code) {
            $raw_pos_value = import_get_position_flag($row, $pos);
            if (intval($raw_pos_value) > 0) {
                $positions_all[] = $pos;
            }
        }

        if ($position !== null && !in_array($position, $positions_all, true)) {
            $positions_all[] = $position;
        }

        $positions_all_str = implode(',', $positions_all);

        $player_data = array();

        import_assign_if_exists($player_data, 'name', $name, $player_columns);

        if ($club_id !== null) {
            import_assign_if_exists($player_data, 'club_id', $club_id, $player_columns);
        }

        import_assign_if_exists($player_data, 'id_sofifa', import_to_int_or_null(import_get_row_value($row, array('ID', 'SOFIFA ID', 'ID_SOFIFA'))), $player_columns);
        import_assign_if_exists($player_data, 'position', $position, $player_columns);
        import_assign_if_exists($player_data, 'positions_all', $positions_all_str, $player_columns);

        import_assign_if_exists($player_data, 'age', import_to_int_or_null(import_get_row_value($row, array('AGE'))), $player_columns);
        import_assign_if_exists($player_data, 'nationality', trim((string)import_get_row_value($row, array('NATIONALITY'))), $player_columns);
        import_assign_if_exists($player_data, 'height', import_to_int_or_null(import_get_row_value($row, array('HEIGHT'))), $player_columns);
        import_assign_if_exists($player_data, 'weight', import_to_int_or_null(import_get_row_value($row, array('WEIGHT'))), $player_columns);
        import_assign_if_exists($player_data, 'foot_side', trim((string)import_get_row_value($row, array('FAVOURED FOOT'))), $player_columns);
        import_assign_if_exists($player_data, 'pitch_side', trim((string)import_get_row_value($row, array('FAVOURED SIDE'))), $player_columns);
        import_assign_if_exists($player_data, 'club_number', import_to_int_or_null(import_get_row_value($row, array('CLUB NUMBER'))), $player_columns);
        import_assign_if_exists($player_data, 'weak_foot_acc', import_to_int_or_null(import_get_row_value($row, array('WEAK FOOT ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'weak_foot_freq', import_to_int_or_null(import_get_row_value($row, array('WEAK FOOT FREQUENCY'))), $player_columns);

        import_assign_if_exists($player_data, 'attack', import_to_int_or_null(import_get_row_value($row, array('ATTACK'))), $player_columns);
        import_assign_if_exists($player_data, 'defence', import_to_int_or_null(import_get_row_value($row, array('DEFENSE', 'DEFENCE'))), $player_columns);
        import_assign_if_exists($player_data, 'balance', import_to_int_or_null(import_get_row_value($row, array('BALANCE'))), $player_columns);
        import_assign_if_exists($player_data, 'stamina', import_to_int_or_null(import_get_row_value($row, array('STAMINA'))), $player_columns);
        import_assign_if_exists($player_data, 'speed', import_to_int_or_null(import_get_row_value($row, array('TOP SPEED'))), $player_columns);
        import_assign_if_exists($player_data, 'acceleration', import_to_int_or_null(import_get_row_value($row, array('ACCELERATION'))), $player_columns);
        import_assign_if_exists($player_data, 'response', import_to_int_or_null(import_get_row_value($row, array('RESPONSE'))), $player_columns);
        import_assign_if_exists($player_data, 'agility', import_to_int_or_null(import_get_row_value($row, array('AGILITY'))), $player_columns);
        import_assign_if_exists($player_data, 'dribble_accuracy', import_to_int_or_null(import_get_row_value($row, array('DRIBBLE ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'dribble_speed', import_to_int_or_null(import_get_row_value($row, array('DRIBBLE SPEED'))), $player_columns);
        import_assign_if_exists($player_data, 'short_pass_accuracy', import_to_int_or_null(import_get_row_value($row, array('SHORT PASS ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'short_pass_speed', import_to_int_or_null(import_get_row_value($row, array('SHORT PASS SPEED'))), $player_columns);
        import_assign_if_exists($player_data, 'long_pass_accuracy', import_to_int_or_null(import_get_row_value($row, array('LONG PASS ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'long_pass_speed', import_to_int_or_null(import_get_row_value($row, array('LONG PASS SPEED'))), $player_columns);
        import_assign_if_exists($player_data, 'shot_accuracy', import_to_int_or_null(import_get_row_value($row, array('SHOT ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'shot_power', import_to_int_or_null(import_get_row_value($row, array('SHOT POWER'))), $player_columns);
        import_assign_if_exists($player_data, 'shot_technique', import_to_int_or_null(import_get_row_value($row, array('SHOT TECHNIQUE'))), $player_columns);
        import_assign_if_exists($player_data, 'free_kick', import_to_int_or_null(import_get_row_value($row, array('FREE KICK ACCURACY'))), $player_columns);
        import_assign_if_exists($player_data, 'curling', import_to_int_or_null(import_get_row_value($row, array('CURLING'))), $player_columns);
        import_assign_if_exists($player_data, 'header', import_to_int_or_null(import_get_row_value($row, array('HEADING'))), $player_columns);
        import_assign_if_exists($player_data, 'jump', import_to_int_or_null(import_get_row_value($row, array('JUMP'))), $player_columns);
        import_assign_if_exists($player_data, 'technique', import_to_int_or_null(import_get_row_value($row, array('TECHNIQUE'))), $player_columns);
        import_assign_if_exists($player_data, 'aggression', import_to_int_or_null(import_get_row_value($row, array('AGGRESSION'))), $player_columns);
        import_assign_if_exists($player_data, 'mentality', import_to_int_or_null(import_get_row_value($row, array('MENTALITY'))), $player_columns);
        import_assign_if_exists($player_data, 'gk_ability', import_to_int_or_null(import_get_row_value($row, array('GOAL KEEPING'))), $player_columns);
        import_assign_if_exists($player_data, 'teamwork', import_to_int_or_null(import_get_row_value($row, array('TEAM WORK'))), $player_columns);
        import_assign_if_exists($player_data, 'consistency', import_to_int_or_null(import_get_row_value($row, array('CONSISTENCY'))), $player_columns);
        import_assign_if_exists($player_data, 'condition', import_to_int_or_null(import_get_row_value($row, array('CONDITION / FITNESS'))), $player_columns);
        import_assign_if_exists($player_data, 'injury', import_trim_or_null(import_get_row_value($row, array('INJURY TOLERANCE', 'INJURY TOLLERANCE'))), $player_columns);

        import_assign_if_exists($player_data, 'dribbling', import_to_int_or_null(import_get_row_value($row, array('DRIBBLING'))), $player_columns);
        import_assign_if_exists($player_data, 'tactical_dribble', import_to_int_or_null(import_get_row_value($row, array('TACTICAL DRIBBLE', 'TACTIAL DRIBBLE'))), $player_columns);
        import_assign_if_exists($player_data, 'positioning', import_to_int_or_null(import_get_row_value($row, array('POSITIONING'))), $player_columns);
        import_assign_if_exists($player_data, 'reaction', import_to_int_or_null(import_get_row_value($row, array('REACTION'))), $player_columns);
        import_assign_if_exists($player_data, 'playmaking', import_to_int_or_null(import_get_row_value($row, array('PLAYMAKING'))), $player_columns);
        import_assign_if_exists($player_data, 'passing', import_to_int_or_null(import_get_row_value($row, array('PASSING'))), $player_columns);
        import_assign_if_exists($player_data, 'scoring', import_to_int_or_null(import_get_row_value($row, array('SCORING'))), $player_columns);
        import_assign_if_exists($player_data, 'one_on_one', import_to_int_or_null(import_get_row_value($row, array('1-1 SCORING'))), $player_columns);
        import_assign_if_exists($player_data, 'post_player', import_to_int_or_null(import_get_row_value($row, array('POST PLAYER'))), $player_columns);
        import_assign_if_exists($player_data, 'lines', import_to_int_or_null(import_get_row_value($row, array('LINES'))), $player_columns);
        import_assign_if_exists($player_data, 'middle_shooting', import_to_int_or_null(import_get_row_value($row, array('MIDDLE SHOOTING'))), $player_columns);
        import_assign_if_exists($player_data, 'side', import_to_int_or_null(import_get_row_value($row, array('SIDE'))), $player_columns);
        import_assign_if_exists($player_data, 'centre', import_to_int_or_null(import_get_row_value($row, array('CENTRE'))), $player_columns);
        import_assign_if_exists($player_data, 'penalties', import_to_int_or_null(import_get_row_value($row, array('PENALTIES'))), $player_columns);
        import_assign_if_exists($player_data, 'one_touch_pass', import_to_int_or_null(import_get_row_value($row, array('1-TOUCH PASS'))), $player_columns);
        import_assign_if_exists($player_data, 'outside', import_to_int_or_null(import_get_row_value($row, array('OUTSIDE CURVE', 'OUTSIDE'))), $player_columns);
        import_assign_if_exists($player_data, 'marking', import_to_int_or_null(import_get_row_value($row, array('MARKING'))), $player_columns);
        import_assign_if_exists($player_data, 'sliding', import_to_int_or_null(import_get_row_value($row, array('SLIDING'))), $player_columns);
        import_assign_if_exists($player_data, 'covering', import_to_int_or_null(import_get_row_value($row, array('COVERING'))), $player_columns);
        import_assign_if_exists($player_data, 'd_line_control', import_to_int_or_null(import_get_row_value($row, array('D-LINE CONTROL'))), $player_columns);
        import_assign_if_exists($player_data, 'penalty_stopper', import_to_int_or_null(import_get_row_value($row, array('PENALTY STOPPER'))), $player_columns);
        import_assign_if_exists($player_data, 'one_on_one_stopper', import_to_int_or_null(import_get_row_value($row, array('1-1 STOPPER', '1-ON-1 STOPPER'))), $player_columns);
        import_assign_if_exists($player_data, 'long_throw', import_to_int_or_null(import_get_row_value($row, array('LONG THROW'))), $player_columns);
        import_assign_if_exists($player_data, 'skin_color', import_to_int_or_null(import_get_row_value($row, array('SKIN COLOR'))), $player_columns);

        if (empty($player_data)) {
            $skipped_players++;
            continue;
        }

        $existing_player_id = null;

        $sofifa_id = isset($player_data['id_sofifa']) ? import_to_int_or_null($player_data['id_sofifa']) : null;

        if ($sofifa_id !== null && $select_by_sofifa_stmt) {
            $select_by_sofifa_stmt->execute(array($sofifa_id));
            $existing_player_row = $select_by_sofifa_stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing_player_row) {
                $existing_player_id = intval($existing_player_row['id']);
            }
        }

        // 1) основной поиск: name + club_id (NULL-safe через <=>)
        if (!$existing_player_id) {
            $select_by_name_club_stmt->execute(array($name, $club_id));
            $existing_player_row = $select_by_name_club_stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing_player_row) {
                $existing_player_id = intval($existing_player_row['id']);
            }
        }

        // 2) фолбэк: ищем по name — если ровно одна запись, считаем что это тот же
        // игрок (мог сменить клуб в системе через трансфер). Если тёзок несколько —
        // пропускаем во избежание случайного слияния и логируем.
        if (!$existing_player_id) {
            $select_by_name_stmt->execute(array($name));
            $rows_by_name = $select_by_name_stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows_by_name) === 1) {
                $existing_player_id = intval($rows_by_name[0]['id']);
            } elseif (count($rows_by_name) > 1) {
                $ambiguous_ids = array();
                foreach ($rows_by_name as $r) {
                    $ambiguous_ids[] = intval($r['id']);
                }
                import_echo('⚠️ Пропущен (тёзки): "' . $name . '" (CSV club: "' . $club_name . '") — в БД id=' . implode(',', $ambiguous_ids));
                $ambiguous_skipped++;
                $skipped_players++;
                continue;
            }
        }

        if ($existing_player_id) {
            $update_data = array();

            foreach ($player_data as $column_name => $column_value) {
                if (isset($protected_update_columns[$column_name])) {
                    continue;
                }
                $update_data[$column_name] = $column_value;
            }

            // Полный сброс составов: для существующих игроков обнуляем флаги
            // трансфера (CSV их не содержит), чтобы убрать остатки тестовых ТО.
            if (isset($player_columns['is_on_transfer'])) {
                $update_data['is_on_transfer'] = 0;
            }
            if (isset($player_columns['on_transfer'])) {
                $update_data['on_transfer'] = null;
            }

            if (empty($update_data)) {
                $skipped_players++;
                continue;
            }

            $update_columns = array_keys($update_data);
            $update_cache_key = implode('|', $update_columns);

            if (!isset($update_stmt_cache[$update_cache_key])) {
                $set_parts = array();
                foreach ($update_columns as $column_name) {
                    $set_parts[] = '`' . $column_name . '` = ?';
                }

                $update_sql = 'UPDATE players SET ' . implode(', ', $set_parts) . ' WHERE id = ? LIMIT 1';
                $update_stmt_cache[$update_cache_key] = $pdo->prepare($update_sql);

                if (!$update_stmt_cache[$update_cache_key]) {
                    throw new PDOException('prepare UPDATE players failed: ' . import_pdo_error_text($pdo));
                }
            }

            $update_values = array();
            foreach ($update_columns as $column_name) {
                $update_values[] = $update_data[$column_name];
            }
            $update_values[] = intval($existing_player_id);

            $update_stmt_cache[$update_cache_key]->execute($update_values);
            $updated_players++;

            if (($updated_players % 500) === 0) {
                import_echo('🔁 Обновлено игроков: ' . intval($updated_players));
            }

            continue;
        }

        if (isset($player_columns['needs_salary_update']) && !isset($player_data['needs_salary_update'])) {
            $player_data['needs_salary_update'] = 1;
        }

        if (isset($player_columns['is_on_transfer']) && !isset($player_data['is_on_transfer'])) {
            $player_data['is_on_transfer'] = 0;
        }

        $insert_columns = array_keys($player_data);
        if (empty($insert_columns)) {
            $skipped_players++;
            continue;
        }

        $insert_values = array();
        foreach ($insert_columns as $column_name) {
            $insert_values[] = $player_data[$column_name];
        }

        $insert_stmt = import_prepare_cached_insert_stmt($pdo, $insert_columns, $insert_stmt_cache);
        if (!is_object($insert_stmt) || !method_exists($insert_stmt, 'execute')) {
            throw new PDOException('insert statement is invalid for players import');
        }

        $insert_stmt->execute($insert_values);
        $inserted_players++;

        if (($inserted_players % 500) === 0) {
            import_echo('⏳ Добавлено игроков: ' . intval($inserted_players));
        }
    }

    fclose($handle_insert);

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    die('❌ Ошибка импорта: ' . import_h($e->getMessage()));
}

echo 'ℹ️ Разделитель CSV: ' . import_h($delimiter === "\t" ? 'TAB' : $delimiter) . '<br>';
echo '🏟️ Клубов создано: ' . intval($created_clubs) . '<br>';
echo '👤 Игроков добавлено: ' . intval($inserted_players) . '<br>';
echo '🔁 Игроков обновлено: ' . intval($updated_players) . '<br>';
echo '⚠️ Пропущено строк (битые колонки): ' . intval($invalid_rows) . '<br>';
echo '⚠️ Пропущено строк (пустое имя): ' . intval($empty_name_rows) . '<br>';
echo '⚠️ Пропущено игроков при обработке: ' . intval($skipped_players) . '<br>';
echo '⚠️ Из них пропущено из-за нескольких тёзок по имени: ' . intval(isset($ambiguous_skipped) ? $ambiguous_skipped : 0) . '<br>';
echo '<br>✅ Импорт завершён<br>';
