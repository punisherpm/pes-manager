<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);
@set_time_limit(0);

header('Content-Type: text/html; charset=utf-8');
echo '<style>body{font-family:Segoe UI,Arial,sans-serif;font-size:105%;padding:20px;}table{border-collapse:collapse;margin-bottom:10px;}td,th{border:1px solid #ccc;padding:4px 8px;}fieldset{margin:6px 0;padding:6px 10px;}legend{font-weight:bold;}button{padding:10px 20px;font-size:16px;background:#080;color:#fff;border:none;cursor:pointer;margin-top:15px;}.skip{color:#888;}</style>';

if (session_id() === '') session_start();
if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') die('Доступ запрещён');
if (!isset($pdo) || !($pdo instanceof PDO)) die('❌ PDO не найден');

function ih($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function iout($s) { echo $s . '<br>'; if (function_exists('ob_flush')) @ob_flush(); flush(); }

function imp_normalize_header($h) {
    $h = trim((string)$h);
    $h = str_replace(array("\xEF\xBB\xBF","\r","\n"), '', $h);
    $h = preg_replace('/\s+/u', ' ', $h);
    return strtoupper($h);
}
function imp_club_key($name) {
    $name = trim((string)$name);
    $name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = preg_replace('/\b(fc|cf|fk|sc)\b\.?/u', '', $name);
    $name = preg_replace('/\s+/u', ' ', $name);
    return trim($name);
}
function imp_detect_delimiter($line) {
    $best = ';'; $bc = 0;
    foreach (array(';',',',"\t") as $d) {
        $p = str_getcsv($line, $d);
        $c = is_array($p) ? count($p) : 0;
        if ($c > $bc) { $bc = $c; $best = $d; }
        if ($c > 0) {
            $n = imp_normalize_header($p[0]);
            if ($n === 'NAME' || $n === 'PLAYER NAME') return $d;
        }
    }
    return $best;
}
function imp_get_row_value($row, $keys, $default = '') {
    foreach ($keys as $k) if (isset($row[$k])) return $row[$k];
    return $default;
}
function imp_to_int_or_null($v) {
    $v = trim((string)$v);
    return $v === '' ? null : intval($v);
}
function imp_trim_or_null($v) {
    $v = trim((string)$v);
    return $v === '' ? null : $v;
}
function imp_get_position_flag($row, $code) {
    $code = strtoupper(trim((string)$code));
    if ($code === '') return 0;
    $d = imp_get_row_value($row, array($code, 'POS '.$code, 'POSITION '.$code), '');
    if ($d !== '') return intval($d);
    foreach ($row as $hn => $hv) {
        $hn = strtoupper(trim((string)$hn));
        if (preg_match('/^'.preg_quote($code,'/').'\s+\d+$/u', $hn)) return intval($hv);
    }
    return 0;
}
function imp_assign(&$pd, $col, $val, $cols) {
    if (isset($cols[$col])) $pd[$col] = $val;
}

$position_codes = array('GK'=>0,'CWP'=>2,'CBT'=>3,'SB'=>4,'DMF'=>5,'WB'=>6,'CMF'=>7,'SMF'=>8,'AMF'=>9,'WF'=>10,'SS'=>11,'CF'=>12);
$code_to_position = array_flip($position_codes);

function imp_build_player_data($row, $cols, $position_codes, $code_to_position, $club_id) {
    $pd = array();
    $name = trim((string)imp_get_row_value($row, array('NAME','PLAYER NAME')));
    imp_assign($pd, 'name', $name, $cols);
    if ($club_id !== null) imp_assign($pd, 'club_id', $club_id, $cols);

    $raw_reg = imp_get_row_value($row, array('REGISTERED POSITION'));
    $raw_pos = strtoupper(trim(str_replace(' ','',(string)$raw_reg)));
    if (isset($position_codes[$raw_pos])) $position = $raw_pos;
    elseif (is_numeric($raw_pos) && isset($code_to_position[intval($raw_pos)])) $position = $code_to_position[intval($raw_pos)];
    else $position = null;

    $positions_all = array();
    foreach ($position_codes as $pos => $c) {
        if (intval(imp_get_position_flag($row, $pos)) > 0) $positions_all[] = $pos;
    }
    if ($position !== null && !in_array($position, $positions_all, true)) $positions_all[] = $position;

    imp_assign($pd, 'id_sofifa', imp_to_int_or_null(imp_get_row_value($row, array('ID','SOFIFA ID','ID_SOFIFA'))), $cols);
    imp_assign($pd, 'position', $position, $cols);
    imp_assign($pd, 'positions_all', implode(',', $positions_all), $cols);
    imp_assign($pd, 'age', imp_to_int_or_null(imp_get_row_value($row, array('AGE'))), $cols);
    imp_assign($pd, 'nationality', trim((string)imp_get_row_value($row, array('NATIONALITY'))), $cols);
    imp_assign($pd, 'height', imp_to_int_or_null(imp_get_row_value($row, array('HEIGHT'))), $cols);
    imp_assign($pd, 'weight', imp_to_int_or_null(imp_get_row_value($row, array('WEIGHT'))), $cols);
    imp_assign($pd, 'foot_side', trim((string)imp_get_row_value($row, array('FAVOURED FOOT'))), $cols);
    imp_assign($pd, 'pitch_side', trim((string)imp_get_row_value($row, array('FAVOURED SIDE'))), $cols);
    imp_assign($pd, 'club_number', imp_to_int_or_null(imp_get_row_value($row, array('CLUB NUMBER'))), $cols);
    imp_assign($pd, 'weak_foot_acc', imp_to_int_or_null(imp_get_row_value($row, array('WEAK FOOT ACCURACY'))), $cols);
    imp_assign($pd, 'weak_foot_freq', imp_to_int_or_null(imp_get_row_value($row, array('WEAK FOOT FREQUENCY'))), $cols);
    imp_assign($pd, 'attack', imp_to_int_or_null(imp_get_row_value($row, array('ATTACK'))), $cols);
    imp_assign($pd, 'defence', imp_to_int_or_null(imp_get_row_value($row, array('DEFENSE','DEFENCE'))), $cols);
    imp_assign($pd, 'balance', imp_to_int_or_null(imp_get_row_value($row, array('BALANCE'))), $cols);
    imp_assign($pd, 'stamina', imp_to_int_or_null(imp_get_row_value($row, array('STAMINA'))), $cols);
    imp_assign($pd, 'speed', imp_to_int_or_null(imp_get_row_value($row, array('TOP SPEED'))), $cols);
    imp_assign($pd, 'acceleration', imp_to_int_or_null(imp_get_row_value($row, array('ACCELERATION'))), $cols);
    imp_assign($pd, 'response', imp_to_int_or_null(imp_get_row_value($row, array('RESPONSE'))), $cols);
    imp_assign($pd, 'agility', imp_to_int_or_null(imp_get_row_value($row, array('AGILITY'))), $cols);
    imp_assign($pd, 'dribble_accuracy', imp_to_int_or_null(imp_get_row_value($row, array('DRIBBLE ACCURACY'))), $cols);
    imp_assign($pd, 'dribble_speed', imp_to_int_or_null(imp_get_row_value($row, array('DRIBBLE SPEED'))), $cols);
    imp_assign($pd, 'short_pass_accuracy', imp_to_int_or_null(imp_get_row_value($row, array('SHORT PASS ACCURACY'))), $cols);
    imp_assign($pd, 'short_pass_speed', imp_to_int_or_null(imp_get_row_value($row, array('SHORT PASS SPEED'))), $cols);
    imp_assign($pd, 'long_pass_accuracy', imp_to_int_or_null(imp_get_row_value($row, array('LONG PASS ACCURACY'))), $cols);
    imp_assign($pd, 'long_pass_speed', imp_to_int_or_null(imp_get_row_value($row, array('LONG PASS SPEED'))), $cols);
    imp_assign($pd, 'shot_accuracy', imp_to_int_or_null(imp_get_row_value($row, array('SHOT ACCURACY'))), $cols);
    imp_assign($pd, 'shot_power', imp_to_int_or_null(imp_get_row_value($row, array('SHOT POWER'))), $cols);
    imp_assign($pd, 'shot_technique', imp_to_int_or_null(imp_get_row_value($row, array('SHOT TECHNIQUE'))), $cols);
    imp_assign($pd, 'free_kick', imp_to_int_or_null(imp_get_row_value($row, array('FREE KICK ACCURACY'))), $cols);
    imp_assign($pd, 'curling', imp_to_int_or_null(imp_get_row_value($row, array('CURLING'))), $cols);
    imp_assign($pd, 'header', imp_to_int_or_null(imp_get_row_value($row, array('HEADING'))), $cols);
    imp_assign($pd, 'jump', imp_to_int_or_null(imp_get_row_value($row, array('JUMP'))), $cols);
    imp_assign($pd, 'technique', imp_to_int_or_null(imp_get_row_value($row, array('TECHNIQUE'))), $cols);
    imp_assign($pd, 'aggression', imp_to_int_or_null(imp_get_row_value($row, array('AGGRESSION'))), $cols);
    imp_assign($pd, 'mentality', imp_to_int_or_null(imp_get_row_value($row, array('MENTALITY'))), $cols);
    imp_assign($pd, 'gk_ability', imp_to_int_or_null(imp_get_row_value($row, array('GOAL KEEPING'))), $cols);
    imp_assign($pd, 'teamwork', imp_to_int_or_null(imp_get_row_value($row, array('TEAM WORK'))), $cols);
    imp_assign($pd, 'consistency', imp_to_int_or_null(imp_get_row_value($row, array('CONSISTENCY'))), $cols);
    imp_assign($pd, 'condition', imp_to_int_or_null(imp_get_row_value($row, array('CONDITION / FITNESS'))), $cols);
    imp_assign($pd, 'injury', imp_trim_or_null(imp_get_row_value($row, array('INJURY TOLERANCE','INJURY TOLLERANCE'))), $cols);
    imp_assign($pd, 'dribbling', imp_to_int_or_null(imp_get_row_value($row, array('DRIBBLING'))), $cols);
    imp_assign($pd, 'tactical_dribble', imp_to_int_or_null(imp_get_row_value($row, array('TACTICAL DRIBBLE','TACTIAL DRIBBLE'))), $cols);
    imp_assign($pd, 'positioning', imp_to_int_or_null(imp_get_row_value($row, array('POSITIONING'))), $cols);
    imp_assign($pd, 'reaction', imp_to_int_or_null(imp_get_row_value($row, array('REACTION'))), $cols);
    imp_assign($pd, 'playmaking', imp_to_int_or_null(imp_get_row_value($row, array('PLAYMAKING'))), $cols);
    imp_assign($pd, 'passing', imp_to_int_or_null(imp_get_row_value($row, array('PASSING'))), $cols);
    imp_assign($pd, 'scoring', imp_to_int_or_null(imp_get_row_value($row, array('SCORING'))), $cols);
    imp_assign($pd, 'one_on_one', imp_to_int_or_null(imp_get_row_value($row, array('1-1 SCORING'))), $cols);
    imp_assign($pd, 'post_player', imp_to_int_or_null(imp_get_row_value($row, array('POST PLAYER'))), $cols);
    imp_assign($pd, 'lines', imp_to_int_or_null(imp_get_row_value($row, array('LINES'))), $cols);
    imp_assign($pd, 'middle_shooting', imp_to_int_or_null(imp_get_row_value($row, array('MIDDLE SHOOTING'))), $cols);
    imp_assign($pd, 'side', imp_to_int_or_null(imp_get_row_value($row, array('SIDE'))), $cols);
    imp_assign($pd, 'centre', imp_to_int_or_null(imp_get_row_value($row, array('CENTRE'))), $cols);
    imp_assign($pd, 'penalties', imp_to_int_or_null(imp_get_row_value($row, array('PENALTIES'))), $cols);
    imp_assign($pd, 'one_touch_pass', imp_to_int_or_null(imp_get_row_value($row, array('1-TOUCH PASS'))), $cols);
    imp_assign($pd, 'outside', imp_to_int_or_null(imp_get_row_value($row, array('OUTSIDE CURVE','OUTSIDE'))), $cols);
    imp_assign($pd, 'marking', imp_to_int_or_null(imp_get_row_value($row, array('MARKING'))), $cols);
    imp_assign($pd, 'sliding', imp_to_int_or_null(imp_get_row_value($row, array('SLIDING'))), $cols);
    imp_assign($pd, 'covering', imp_to_int_or_null(imp_get_row_value($row, array('COVERING'))), $cols);
    imp_assign($pd, 'd_line_control', imp_to_int_or_null(imp_get_row_value($row, array('D-LINE CONTROL'))), $cols);
    imp_assign($pd, 'penalty_stopper', imp_to_int_or_null(imp_get_row_value($row, array('PENALTY STOPPER'))), $cols);
    imp_assign($pd, 'one_on_one_stopper', imp_to_int_or_null(imp_get_row_value($row, array('1-1 STOPPER','1-ON-1 STOPPER'))), $cols);
    imp_assign($pd, 'long_throw', imp_to_int_or_null(imp_get_row_value($row, array('LONG THROW'))), $cols);
    imp_assign($pd, 'skin_color', imp_to_int_or_null(imp_get_row_value($row, array('SKIN COLOR'))), $cols);

    if (isset($cols['needs_salary_update']) && !isset($pd['needs_salary_update'])) $pd['needs_salary_update'] = 1;
    if (isset($cols['is_on_transfer']) && !isset($pd['is_on_transfer'])) $pd['is_on_transfer'] = 0;

    return $pd;
}

$uploaded_path = __DIR__ . '/import_uploaded.csv';
$default_path = __DIR__ . '/final_converted.csv';

// Обработка загрузки нового файла
if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
    $tmp = $_FILES['csv_file']['tmp_name'];
    if (!move_uploaded_file($tmp, $uploaded_path)) die('❌ Не удалось сохранить загруженный файл');
    echo '<div style="background:#d4f4d4;padding:8px;margin:10px 0;">✅ Файл загружен: '.ih($_FILES['csv_file']['name']).' ('.intval(filesize($uploaded_path)).' байт)</div>';
}

// Очистка загруженного файла (вернуться к дефолту)
if (isset($_GET['reset']) && file_exists($uploaded_path)) {
    @unlink($uploaded_path);
    header('Location: import_csv_filtered.php');
    exit;
}

// Выбор активного файла: загруженный приоритетнее
if (file_exists($uploaded_path)) {
    $filename = $uploaded_path;
    $filename_label = 'загруженный (import_uploaded.csv)';
} elseif (file_exists($default_path)) {
    $filename = $default_path;
    $filename_label = 'дефолтный (final_converted.csv)';
} else {
    // Файла нет — покажем только форму загрузки
    echo '<h2>📥 Фильтрованный импорт CSV</h2>';
    echo '<form method="post" enctype="multipart/form-data">';
    echo '<p>Загрузите CSV файл с игроками:</p>';
    echo '<input type="file" name="csv_file" accept=".csv" required> ';
    echo '<button type="submit">Загрузить</button>';
    echo '</form>';
    exit;
}

// === ШАГ 1: парсим CSV и собираем все подходящие строки в память ===
$club_rows = $pdo->query('SELECT id, name FROM clubs')->fetchAll(PDO::FETCH_ASSOC);
$club_by_key = array();
$club_by_id = array();
foreach ($club_rows as $c) {
    $cid = intval($c['id']);
    $club_by_id[$cid] = $c['name'];
    $k = imp_club_key($c['name']);
    if ($k !== '') $club_by_key[$k] = array('id' => $cid, 'name' => $c['name']);
}

// Опциональные фильтр + принудительный клуб (работают и на GET-превью, и на POST-импорте)
$csv_club_filter = isset($_REQUEST['csv_club_filter']) ? trim((string)$_REQUEST['csv_club_filter']) : '';
$target_club_id = isset($_REQUEST['target_club_id']) ? intval($_REQUEST['target_club_id']) : 0;
if ($target_club_id > 0 && !isset($club_by_id[$target_club_id])) {
    $target_club_id = 0; // защита от подмены
}
$csv_club_filter_key = $csv_club_filter !== '' ? imp_club_key($csv_club_filter) : '';

$fh = fopen($filename, 'r');
$first = fgets($fh);
$delim = imp_detect_delimiter($first);
rewind($fh);
$raw_header = fgetcsv($fh, 0, $delim);
$header = array();
foreach ($raw_header as $v) $header[] = imp_normalize_header($v);

$rows_by_name = array();
$total_csv = 0; $skipped_no_club = 0; $skipped_no_name = 0; $skipped_filter = 0;
$idx = 0;
while (($r = fgetcsv($fh, 0, $delim)) !== false) {
    $idx++;
    $total_csv++;
    if (count($r) !== count($header)) continue;
    $row = array_combine($header, $r);
    if ($row === false) continue;
    $name = trim((string)imp_get_row_value($row, array('NAME','PLAYER NAME')));
    if ($name === '') { $skipped_no_name++; continue; }
    $club_csv = trim((string)imp_get_row_value($row, array('CLUB TEAM','CLUB')));
    $ck = imp_club_key($club_csv);

    // Фильтр по CLUB TEAM из CSV (если задан)
    if ($csv_club_filter_key !== '' && $ck !== $csv_club_filter_key) {
        $skipped_filter++;
        continue;
    }

    // Резолв клуба для записи в БД:
    // - если задан target_club_id — всегда пишем в него (даже если CSV-клуба нет в БД);
    // - иначе ищем CSV-клуб в БД, при отсутствии — пропускаем.
    if ($target_club_id > 0) {
        $resolved_club_id = $target_club_id;
        $resolved_club_db = $club_by_id[$target_club_id];
    } elseif ($ck !== '' && isset($club_by_key[$ck])) {
        $resolved_club_id = $club_by_key[$ck]['id'];
        $resolved_club_db = $club_by_key[$ck]['name'];
    } else {
        $skipped_no_club++;
        continue;
    }

    $rows_by_name[$name][] = array(
        'idx' => $idx,
        'row' => $row,
        'club_csv' => $club_csv,
        'club_id' => $resolved_club_id,
        'club_db' => $resolved_club_db,
    );
}
fclose($fh);

// === ШАГ 2: POST с action=import = реальный импорт ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'import') {
    $choices = isset($_POST['choice']) && is_array($_POST['choice']) ? $_POST['choice'] : array();
    $club_override = isset($_POST['club_override']) && is_array($_POST['club_override']) ? $_POST['club_override'] : array();

    // валидные id клубов для защиты от подмены
    $valid_club_ids = array();
    foreach ($pdo->query('SELECT id FROM clubs')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $valid_club_ids[intval($cid)] = true;
    }

    $player_columns = array();
    foreach ($pdo->query('SHOW COLUMNS FROM players')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $player_columns[$c['Field']] = true;
    }
    if (empty($player_columns)) die('❌ players: не удалось прочитать структуру');

    $inserted = 0; $skipped_user = 0;
    $insert_stmt_cache = array();

    try {
        $pdo->beginTransaction();
        foreach ($rows_by_name as $name => $candidates) {
            $chosen_rows = array();
            if (count($candidates) === 1) {
                $chosen_rows[] = $candidates[0];
            } else {
                $picked = isset($choices[$name]) && is_array($choices[$name]) ? array_map('intval', $choices[$name]) : array();
                if (empty($picked)) { $skipped_user += count($candidates); continue; }
                foreach ($candidates as $c) {
                    if (in_array($c['idx'], $picked, true)) $chosen_rows[] = $c;
                    else $skipped_user++;
                }
            }

            foreach ($chosen_rows as $chosen) {
                $effective_club_id = $chosen['club_id'];
                if (isset($club_override[$name][$chosen['idx']])) {
                    $ov = intval($club_override[$name][$chosen['idx']]);
                    if (isset($valid_club_ids[$ov])) $effective_club_id = $ov;
                }
                $pd = imp_build_player_data($chosen['row'], $player_columns, $position_codes, $code_to_position, $effective_club_id);
                if (empty($pd)) continue;

                $cols = array_keys($pd);
                $vals = array_values($pd);
                $cache_key = implode('|', $cols);
                if (!isset($insert_stmt_cache[$cache_key])) {
                    $sql = 'INSERT INTO players (`'.implode('`,`',$cols).'`) VALUES ('.implode(',', array_fill(0,count($cols),'?')).')';
                    $insert_stmt_cache[$cache_key] = $pdo->prepare($sql);
                }
                $insert_stmt_cache[$cache_key]->execute($vals);
                $inserted++;
            }
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        die('❌ Ошибка импорта: ' . ih($e->getMessage()));
    }

    echo '<h2>✅ Импорт завершён</h2>';
    iout('👤 Добавлено игроков: <b>'.$inserted.'</b>');
    iout('⚠️ Пропущено по выбору пользователя: '.$skipped_user);
    echo '<a href="import_csv_filtered.php">← Назад</a>';
    exit;
}

// === GET: показать форму ===
echo '<h2>📥 Фильтрованный импорт CSV</h2>';

// Форма загрузки/смены файла
echo '<form method="post" enctype="multipart/form-data" style="background:#f6f6f6;padding:10px;margin-bottom:15px;">';
echo '<b>Источник:</b> '.ih($filename_label).' &nbsp;|&nbsp; ';
echo '<input type="file" name="csv_file" accept=".csv"> ';
echo '<button type="submit" style="background:#06c;">Загрузить другой</button> ';
if ($filename === $uploaded_path) {
    echo ' <a href="?reset=1" style="margin-left:10px;">← вернуть дефолтный</a>';
}
echo '</form>';

// Форма фильтра CLUB TEAM + принудительного клуба БД
echo '<form method="get" style="background:#fffbe6;padding:10px;margin-bottom:15px;border:1px solid #e6c200;">';
echo '<b>Фильтр (необязательно):</b><br>';
echo 'Только строки с CLUB TEAM = <input type="text" name="csv_club_filter" value="'.ih($csv_club_filter).'" placeholder="напр. FC Akhmat" style="width:220px;"> ';
echo '→ записать в клуб БД: <select name="target_club_id"><option value="0">— не менять —</option>';
$all_clubs_sorted_pre = $club_rows;
usort($all_clubs_sorted_pre, function($a, $b) { return strcasecmp($a['name'], $b['name']); });
foreach ($all_clubs_sorted_pre as $club) {
    $sel = (intval($club['id']) === $target_club_id) ? ' selected' : '';
    echo '<option value="'.intval($club['id']).'"'.$sel.'>'.ih($club['name']).' (id='.intval($club['id']).')</option>';
}
echo '</select> ';
echo '<button type="submit" style="background:#e6c200;color:#000;">Применить</button>';
if ($csv_club_filter !== '' || $target_club_id > 0) {
    echo ' <a href="import_csv_filtered.php" style="margin-left:10px;">× сбросить</a>';
}
echo '</form>';

iout('Всего строк CSV: '.$total_csv);
iout('Пропущено (нет имени): '.$skipped_no_name);
if ($csv_club_filter !== '') iout('Пропущено (не совпал CLUB TEAM): '.$skipped_filter);
iout('Пропущено (клуб не из БД): '.$skipped_no_club);
if ($target_club_id > 0) {
    iout('🎯 Принудительный клуб БД: <b>'.ih($club_by_id[$target_club_id]).'</b> (id='.$target_club_id.')');
}
iout('Подходящих уникальных имён: <b>'.count($rows_by_name).'</b>');

$auto = 0; $ambig = array();
foreach ($rows_by_name as $name => $cands) {
    if (count($cands) === 1) $auto++;
    else $ambig[$name] = $cands;
}
iout('Авто-импорт (1 кандидат): '.$auto);
iout('Требуют выбора (тёзки): <b>'.count($ambig).'</b>');

// Превью игроков, которые будут импортированы автоматически (по 1 кандидату)
if ($auto > 0) {
    echo '<details open style="margin:10px 0;background:#f0f7ff;padding:8px;border:1px solid #b6d4f6;">';
    echo '<summary style="cursor:pointer;font-weight:bold;">👁 Превью игроков на авто-импорт ('.$auto.')</summary>';
    echo '<table style="margin-top:8px;"><thead><tr>'
       . '<th>#</th><th>Имя</th><th>Возраст</th><th>Поз.</th><th>Нация</th>'
       . '<th>CSV club</th><th>→ Клуб в БД</th><th>sofifa_id</th>'
       . '</tr></thead><tbody>';
    $n = 0;
    foreach ($rows_by_name as $pname => $cands) {
        if (count($cands) !== 1) continue;
        $n++;
        $c = $cands[0];
        $row = $c['row'];
        echo '<tr>';
        echo '<td>'.$n.'</td>';
        echo '<td>'.ih($pname).'</td>';
        echo '<td>'.ih(imp_get_row_value($row, array('AGE'))).'</td>';
        echo '<td>'.ih(imp_get_row_value($row, array('REGISTERED POSITION'))).'</td>';
        echo '<td>'.ih(imp_get_row_value($row, array('NATIONALITY'))).'</td>';
        echo '<td>'.ih($c['club_csv']).'</td>';
        echo '<td><b>'.ih($c['club_db']).'</b> (id='.intval($c['club_id']).')</td>';
        echo '<td>'.ih(imp_get_row_value($row, array('ID','SOFIFA ID','ID_SOFIFA'))).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></details>';
}

echo '<form method="post">';
echo '<input type="hidden" name="action" value="import">';
echo '<input type="hidden" name="csv_club_filter" value="'.ih($csv_club_filter).'">';
echo '<input type="hidden" name="target_club_id" value="'.intval($target_club_id).'">';

// Все клубы для выпадающего списка переопределения
$all_clubs_sorted = $club_rows;
usort($all_clubs_sorted, function($a, $b) { return strcasecmp($a['name'], $b['name']); });

if (!empty($ambig)) {
    echo '<h3>Отметь, кого импортировать (можно нескольких или ни одного). Клуб можно переопределить:</h3>';
    foreach ($ambig as $name => $cands) {
        echo '<fieldset><legend>'.ih($name).' ('.count($cands).' кандидатов)</legend>';
        foreach ($cands as $c) {
            $row = $c['row'];
            $age = ih(imp_get_row_value($row, array('AGE')));
            $nat = ih(imp_get_row_value($row, array('NATIONALITY')));
            $pos = ih(imp_get_row_value($row, array('REGISTERED POSITION')));
            $sofifa = ih(imp_get_row_value($row, array('ID','SOFIFA ID','ID_SOFIFA')));
            echo '<label style="display:inline-block;min-width:600px;"><input type="checkbox" name="choice['.ih($name).'][]" value="'.$c['idx'].'" checked> ';
            echo 'age='.$age.', nat='.$nat.', pos='.$pos.', sofifa_id='.$sofifa.' (CSV club: '.ih($c['club_csv']).')</label> ';
            echo 'клуб: <select name="club_override['.ih($name).']['.$c['idx'].']">';
            foreach ($all_clubs_sorted as $club) {
                $sel = (intval($club['id']) === $c['club_id']) ? ' selected' : '';
                echo '<option value="'.intval($club['id']).'"'.$sel.'>'.ih($club['name']).'</option>';
            }
            echo '</select><br>';
        }
        echo '</fieldset>';
    }
}

echo '<button type="submit">📥 Импортировать ('.$auto.' авто + выбранные)</button>';
echo '</form>';
