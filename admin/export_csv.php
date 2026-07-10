<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';

@set_time_limit(0);

if (session_id() === '') {
    session_start();
}

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    header('Content-Type: text/html; charset=utf-8');
    die('Доступ запрещён');
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    header('Content-Type: text/html; charset=utf-8');
    die('❌ Ошибка: PDO-подключение не найдено в ../includes/db.php');
}

// --- Значения для колонок, которых нет в таблице players ---------------------
// Импорт (import_csv.php) эти колонки не читает, поэтому из БД их восстановить
// нельзя. Чтобы итоговый CSV по структуре совпадал с import.csv, выводим
// фиксированные заглушки. При необходимости поменяйте здесь.
$EXPORT_DEFAULTS = array(
    'DRIBBLE STYLE'        => '1',
    'FREE KICK STYLE'      => '1',
    'PK STYLE'             => '1',
    'DROP KICK STYLE'      => '1',
    // 0 = «не в сборной» (раньше был 1 — забивал ростеры сборных при импорте в
    // option-файл). Составы сборных формирует admin/export_roster_csv.php.
    'INTERNATIONAL NUMBER' => '0',
    'CLASSIC NUMBER'       => '0',
);

// --- Карта позиций (как в import_csv.php) -------------------------------------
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
    'CF'  => 12,
);

// Заголовок CSV — ровно тот же порядок и написание, что в import.csv.
// Первая колонка ID — для синхронизации с option-файлом через PESFan Editor.
$header = array(
    'ID',
    'NAME',
    'GK  0', 'CWP  2', 'CBT  3', 'SB  4', 'DMF  5', 'WB  6',
    'CMF  7', 'SMF  8', 'AMF  9', 'WF 10', 'SS  11', 'CF  12',
    'REGISTERED POSITION',
    'HEIGHT', 'FAVOURED FOOT', 'FAVOURED SIDE',
    'WEAK FOOT ACCURACY', 'WEAK FOOT FREQUENCY',
    'ATTACK', 'DEFENSE', 'BALANCE', 'STAMINA', 'TOP SPEED', 'ACCELERATION',
    'RESPONSE', 'AGILITY', 'DRIBBLE ACCURACY', 'DRIBBLE SPEED',
    'SHORT PASS ACCURACY', 'SHORT PASS SPEED', 'LONG PASS ACCURACY', 'LONG PASS SPEED',
    'SHOT ACCURACY', 'SHOT POWER', 'SHOT TECHNIQUE', 'FREE KICK ACCURACY',
    'CURLING', 'HEADING', 'JUMP', 'TECHNIQUE', 'AGGRESSION', 'MENTALITY',
    'GOAL KEEPING', 'TEAM WORK', 'CONSISTENCY', 'CONDITION / FITNESS',
    'DRIBBLING', 'TACTIAL DRIBBLE', 'POSITIONING', 'REACTION', 'PLAYMAKING',
    'PASSING', 'SCORING', '1-1 SCORING', 'POST PLAYER', 'LINES', 'MIDDLE SHOOTING',
    'SIDE', 'CENTRE', 'PENALTIES', '1-TOUCH PASS', 'OUTSIDE',
    'MARKING', 'SLIDING', 'COVERING', 'D-LINE CONTROL',
    'PENALTY STOPPER', '1-ON-1 STOPPER', 'LONG THROW',
    'INJURY TOLERANCE',
    'DRIBBLE STYLE', 'FREE KICK STYLE', 'PK STYLE', 'DROP KICK STYLE',
    'AGE', 'WEIGHT', 'NATIONALITY',
    'INTERNATIONAL NUMBER', 'CLASSIC NUMBER',
    'CLUB TEAM', 'CLUB NUMBER', 'SKIN COLOR',
);

// Колонка CSV (числовая характеристика) => поле таблицы players.
// Зеркало import_assign_if_exists(...) из import_csv.php.
$col_to_field = array(
    'HEIGHT'               => 'height',
    'FAVOURED FOOT'        => 'foot_side',
    'FAVOURED SIDE'        => 'pitch_side',
    'WEAK FOOT ACCURACY'   => 'weak_foot_acc',
    'WEAK FOOT FREQUENCY'  => 'weak_foot_freq',
    'ATTACK'               => 'attack',
    'DEFENSE'              => 'defence',
    'BALANCE'              => 'balance',
    'STAMINA'              => 'stamina',
    'TOP SPEED'            => 'speed',
    'ACCELERATION'         => 'acceleration',
    'RESPONSE'             => 'response',
    'AGILITY'              => 'agility',
    'DRIBBLE ACCURACY'     => 'dribble_accuracy',
    'DRIBBLE SPEED'        => 'dribble_speed',
    'SHORT PASS ACCURACY'  => 'short_pass_accuracy',
    'SHORT PASS SPEED'     => 'short_pass_speed',
    'LONG PASS ACCURACY'   => 'long_pass_accuracy',
    'LONG PASS SPEED'      => 'long_pass_speed',
    'SHOT ACCURACY'        => 'shot_accuracy',
    'SHOT POWER'           => 'shot_power',
    'SHOT TECHNIQUE'       => 'shot_technique',
    'FREE KICK ACCURACY'   => 'free_kick',
    'CURLING'              => 'curling',
    'HEADING'              => 'header',
    'JUMP'                 => 'jump',
    'TECHNIQUE'            => 'technique',
    'AGGRESSION'           => 'aggression',
    'MENTALITY'            => 'mentality',
    'GOAL KEEPING'         => 'gk_ability',
    'TEAM WORK'            => 'teamwork',
    'CONSISTENCY'          => 'consistency',
    'CONDITION / FITNESS'  => 'condition',
    'DRIBBLING'            => 'dribbling',
    'TACTIAL DRIBBLE'      => 'tactical_dribble',
    'POSITIONING'          => 'positioning',
    'REACTION'             => 'reaction',
    'PLAYMAKING'           => 'playmaking',
    'PASSING'              => 'passing',
    'SCORING'              => 'scoring',
    '1-1 SCORING'          => 'one_on_one',
    'POST PLAYER'          => 'post_player',
    'LINES'                => 'lines',
    'MIDDLE SHOOTING'      => 'middle_shooting',
    'SIDE'                 => 'side',
    'CENTRE'               => 'centre',
    'PENALTIES'            => 'penalties',
    '1-TOUCH PASS'         => 'one_touch_pass',
    'OUTSIDE'              => 'outside',
    'MARKING'              => 'marking',
    'SLIDING'              => 'sliding',
    'COVERING'             => 'covering',
    'D-LINE CONTROL'       => 'd_line_control',
    'PENALTY STOPPER'      => 'penalty_stopper',
    '1-ON-1 STOPPER'       => 'one_on_one_stopper',
    'LONG THROW'           => 'long_throw',
    'INJURY TOLERANCE'     => 'injury',
    'AGE'                  => 'age',
    'WEIGHT'               => 'weight',
    'NATIONALITY'          => 'nationality',
    'CLUB NUMBER'          => 'club_number',
    'SKIN COLOR'           => 'skin_color',
);

// Какие реально поля есть в таблице players (как в импорте — на случай отличий).
$player_columns = array();
$columns_stmt = $pdo->query('SHOW COLUMNS FROM players');
if ($columns_stmt) {
    while ($column_row = $columns_stmt->fetch(PDO::FETCH_ASSOC)) {
        if (isset($column_row['Field'])) {
            $player_columns[$column_row['Field']] = true;
        }
    }
}

/**
 * Сведение латиницы с диакритикой к простому ASCII, чтобы экспорт совпадал
 * с форматом import.csv (Wöber -> Wober, Saša Kalajdžić -> Sasa Kalajdzic).
 * Кириллицу и прочее не трогаем — только латинские диакритические знаки.
 */
function export_translit($value) {
    static $map = array(
        // a
        'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ā'=>'a','ă'=>'a','ą'=>'a','ǎ'=>'a','ǻ'=>'a',
        'À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','Ā'=>'A','Ă'=>'A','Ą'=>'A','Ǎ'=>'A',
        // c
        'ç'=>'c','ć'=>'c','č'=>'c','ĉ'=>'c','ċ'=>'c',
        'Ç'=>'C','Ć'=>'C','Č'=>'C','Ĉ'=>'C','Ċ'=>'C',
        // d
        'ď'=>'d','đ'=>'d','ð'=>'d',
        'Ď'=>'D','Đ'=>'D','Ð'=>'D',
        // e
        'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ē'=>'e','ĕ'=>'e','ė'=>'e','ę'=>'e','ě'=>'e',
        'È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E','Ē'=>'E','Ĕ'=>'E','Ė'=>'E','Ę'=>'E','Ě'=>'E',
        // g
        'ĝ'=>'g','ğ'=>'g','ġ'=>'g','ģ'=>'g',
        'Ĝ'=>'G','Ğ'=>'G','Ġ'=>'G','Ģ'=>'G',
        // h
        'ĥ'=>'h','ħ'=>'h','Ĥ'=>'H','Ħ'=>'H',
        // i
        'ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ĩ'=>'i','ī'=>'i','ĭ'=>'i','į'=>'i','ı'=>'i',
        'Ì'=>'I','Í'=>'I','Î'=>'I','Ï'=>'I','Ĩ'=>'I','Ī'=>'I','Ĭ'=>'I','Į'=>'I','İ'=>'I',
        // j
        'ĵ'=>'j','Ĵ'=>'J',
        // k
        'ķ'=>'k','Ķ'=>'K',
        // l
        'ĺ'=>'l','ļ'=>'l','ľ'=>'l','ł'=>'l','ŀ'=>'l',
        'Ĺ'=>'L','Ļ'=>'L','Ľ'=>'L','Ł'=>'L','Ŀ'=>'L',
        // n
        'ñ'=>'n','ń'=>'n','ņ'=>'n','ň'=>'n','ŉ'=>'n',
        'Ñ'=>'N','Ń'=>'N','Ņ'=>'N','Ň'=>'N',
        // o
        'ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ō'=>'o','ŏ'=>'o','ő'=>'o','ǿ'=>'o',
        'Ò'=>'O','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ø'=>'O','Ō'=>'O','Ŏ'=>'O','Ő'=>'O',
        // r
        'ŕ'=>'r','ŗ'=>'r','ř'=>'r','Ŕ'=>'R','Ŗ'=>'R','Ř'=>'R',
        // s
        'ś'=>'s','ŝ'=>'s','ş'=>'s','š'=>'s','ș'=>'s','ß'=>'ss',
        'Ś'=>'S','Ŝ'=>'S','Ş'=>'S','Š'=>'S','Ș'=>'S',
        // t
        'ţ'=>'t','ť'=>'t','ŧ'=>'t','ț'=>'t',
        'Ţ'=>'T','Ť'=>'T','Ŧ'=>'T','Ț'=>'T',
        // u
        'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ũ'=>'u','ū'=>'u','ŭ'=>'u','ů'=>'u','ű'=>'u','ų'=>'u',
        'Ù'=>'U','Ú'=>'U','Û'=>'U','Ü'=>'U','Ũ'=>'U','Ū'=>'U','Ŭ'=>'U','Ů'=>'U','Ű'=>'U','Ų'=>'U',
        // w
        'ŵ'=>'w','Ŵ'=>'W',
        // y
        'ý'=>'y','ÿ'=>'y','ŷ'=>'y','Ý'=>'Y','Ÿ'=>'Y','Ŷ'=>'Y',
        // z
        'ź'=>'z','ż'=>'z','ž'=>'z','Ź'=>'Z','Ż'=>'Z','Ž'=>'Z',
        // лигатуры
        'æ'=>'ae','Æ'=>'AE','œ'=>'oe','Œ'=>'OE','þ'=>'th','Þ'=>'Th',
    );

    $value = strtr((string)$value, $map);

    // Подчищаем остатки (если попался символ вне карты) через iconv-транслит.
    if (preg_match('/[^\x00-\x7F]/', $value) && function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) {
            $value = $converted;
        }
    }

    return $value;
}

/**
 * Экранирование одного поля по правилам CSV (RFC 4180):
 * кавычим только если внутри есть запятая, кавычка или перевод строки.
 * Это даёт тот же «чистый» вид, что в import.csv.
 */
function export_csv_field($value) {
    $value = (string)$value;
    if ($value === '') {
        return '';
    }
    if (preg_match('/[",\r\n]/', $value)) {
        return '"' . str_replace('"', '""', $value) . '"';
    }
    return $value;
}

function export_csv_line($fields) {
    $out = array();
    foreach ($fields as $f) {
        $out[] = export_csv_field($f);
    }
    return implode(',', $out) . "\r\n";
}

// --- Отдаём файл на скачивание ------------------------------------------------
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="export.csv"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
// UTF-8 BOM — чтобы Excel на русской Windows не открывал файл как Windows-1251
// и не превращал диакритику (Saša Kalajdžić и т.п.) в кракозябры. Импорт BOM
// срезает (см. import_normalize_header в import_csv.php), round-trip не страдает.
fwrite($out, "\xEF\xBB\xBF");
fwrite($out, export_csv_line($header));

$sql = 'SELECT p.*, c.name AS club_name
        FROM players p
        LEFT JOIN clubs c ON c.id = p.club_id
        ORDER BY p.id';
$stmt = $pdo->query($sql);

while ($p = $stmt->fetch(PDO::FETCH_ASSOC)) {
    // positions_all хранится как "GK,CMF,..." — разворачиваем во флаги колонок.
    $positions_all = array();
    if (isset($p['positions_all']) && $p['positions_all'] !== null && $p['positions_all'] !== '') {
        foreach (explode(',', (string)$p['positions_all']) as $pos) {
            $pos = strtoupper(trim($pos));
            if ($pos !== '') {
                $positions_all[$pos] = true;
            }
        }
    }

    // REGISTERED POSITION — числовой код позиции игрока.
    $reg_position = '';
    if (isset($p['position']) && $p['position'] !== null && $p['position'] !== '') {
        $pos_code = strtoupper(trim((string)$p['position']));
        if (isset($position_codes[$pos_code])) {
            $reg_position = $position_codes[$pos_code];
        }
    }

    $row = array();
    foreach ($header as $col) {
        if ($col === 'ID') {
            // id_pes из БД. Если null — оставляем пусто (PESFan Editor при
            // импорте пропустит/перейдёт к последовательной нумерации).
            $row[] = (isset($p['id_pes']) && $p['id_pes'] !== null && $p['id_pes'] !== '')
                ? (string)intval($p['id_pes']) : '';
        } elseif ($col === 'NAME') {
            $row[] = isset($p['name']) ? export_translit($p['name']) : '';
        } elseif (isset($position_codes[ rtrim(preg_replace('/\s+\d+$/', '', $col)) ]) && preg_match('/\s+\d+$/', $col)) {
            // Колонки-флаги вида "GK  0", "CWP  2" и т.д.
            $code = strtoupper(trim(preg_replace('/\s+\d+$/', '', $col)));
            $row[] = isset($positions_all[$code]) ? '1' : '0';
        } elseif ($col === 'REGISTERED POSITION') {
            $row[] = $reg_position;
        } elseif ($col === 'CLUB TEAM') {
            $row[] = (isset($p['club_name']) && $p['club_name'] !== null) ? export_translit($p['club_name']) : '';
        } elseif (isset($EXPORT_DEFAULTS[$col])) {
            $row[] = $EXPORT_DEFAULTS[$col];
        } elseif ($col === 'CLUB NUMBER') {
            // У задрафтованных с sofifa игроков номера нет — ставим 1 по умолчанию.
            $cn = (isset($p['club_number']) && $p['club_number'] !== null && $p['club_number'] !== '')
                ? $p['club_number'] : '1';
            $row[] = $cn;
        } elseif ($col === 'NATIONALITY') {
            $row[] = (isset($p['nationality']) && $p['nationality'] !== null) ? export_translit($p['nationality']) : '';
        } elseif (isset($col_to_field[$col])) {
            $field = $col_to_field[$col];
            $row[] = (isset($p[$field]) && $p[$field] !== null) ? $p[$field] : '';
        } else {
            $row[] = '';
        }
    }

    fwrite($out, export_csv_line($row));
}

fclose($out);
exit;
