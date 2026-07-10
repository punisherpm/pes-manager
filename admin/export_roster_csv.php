<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';            // PDO
require_once '_csv_helpers.php';

@set_time_limit(0);
if (session_id() === '') session_start();

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    header('Content-Type: text/html; charset=utf-8');
    die('Доступ запрещён');
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
    header('Content-Type: text/html; charset=utf-8');
    die('❌ PDO-подключение не найдено');
}

// Таблица должна существовать
try {
    $pdo->query("SELECT 1 FROM pes_roster LIMIT 1");
} catch (Exception $e) {
    header('Content-Type: text/html; charset=utf-8');
    die('❌ Реестр pes_roster не найден. Сначала импортируй ростер и синхронизируй из БД.');
}

// Коды позиций (как в import/export_csv)
$position_codes = array(
    'GK'=>0,'CWP'=>2,'CBT'=>3,'SB'=>4,'DMF'=>5,'WB'=>6,'CMF'=>7,'SMF'=>8,'AMF'=>9,'WF'=>10,'SS'=>11,'CF'=>12,
);

// Заголовок — ровно как ids.csv
$header = array(
    'ID','NAME',
    'GK  0','CWP  2','CBT  3','SB  4','DMF  5','WB  6','CMF  7','SMF  8','AMF  9','WF 10','SS  11','CF  12',
    'REGISTERED POSITION','HEIGHT','FAVOURED FOOT','FAVOURED SIDE','WEAK FOOT ACCURACY','WEAK FOOT FREQUENCY',
    'ATTACK','DEFENSE','BALANCE','STAMINA','TOP SPEED','ACCELERATION','RESPONSE','AGILITY','DRIBBLE ACCURACY','DRIBBLE SPEED',
    'SHORT PASS ACCURACY','SHORT PASS SPEED','LONG PASS ACCURACY','LONG PASS SPEED','SHOT ACCURACY','SHOT POWER','SHOT TECHNIQUE','FREE KICK ACCURACY',
    'CURLING','HEADING','JUMP','TECHNIQUE','AGGRESSION','MENTALITY','GOAL KEEPING','TEAM WORK','CONSISTENCY','CONDITION / FITNESS',
    'DRIBBLING','TACTIAL DRIBBLE','POSITIONING','REACTION','PLAYMAKING','PASSING','SCORING','1-1 SCORING','POST PLAYER','LINES','MIDDLE SHOOTING',
    'SIDE','CENTRE','PENALTIES','1-TOUCH PASS','OUTSIDE','MARKING','SLIDING','COVERING','D-LINE CONTROL','PENALTY STOPPER','1-ON-1 STOPPER','LONG THROW',
    'INJURY TOLERANCE','DRIBBLE STYLE','FREE KICK STYLE','PK STYLE','DROP KICK STYLE',
    'AGE','WEIGHT','NATIONALITY','INTERNATIONAL NUMBER','CLASSIC NUMBER','CLUB TEAM','CLUB NUMBER','SKIN COLOR',
    // Доп. колонки (читает PESFan fix10+): посадка вызванных в ростер чужой нации
    // option-файла, сохраняя гражданство (Kazakhstan → слот Wales). Пусто = не трогать.
    'ROSTER NATION','ROSTER NUMBER',
);

// CSV-колонка => поле pes_roster (имена колонок совпадают со схемой).
$col_to_field = array(
    'HEIGHT'=>'height','FAVOURED FOOT'=>'foot_side','FAVOURED SIDE'=>'pitch_side',
    'WEAK FOOT ACCURACY'=>'weak_foot_acc','WEAK FOOT FREQUENCY'=>'weak_foot_freq',
    'ATTACK'=>'attack','DEFENSE'=>'defence','BALANCE'=>'balance','STAMINA'=>'stamina','TOP SPEED'=>'speed','ACCELERATION'=>'acceleration',
    'RESPONSE'=>'response','AGILITY'=>'agility','DRIBBLE ACCURACY'=>'dribble_accuracy','DRIBBLE SPEED'=>'dribble_speed',
    'SHORT PASS ACCURACY'=>'short_pass_accuracy','SHORT PASS SPEED'=>'short_pass_speed','LONG PASS ACCURACY'=>'long_pass_accuracy','LONG PASS SPEED'=>'long_pass_speed',
    'SHOT ACCURACY'=>'shot_accuracy','SHOT POWER'=>'shot_power','SHOT TECHNIQUE'=>'shot_technique','FREE KICK ACCURACY'=>'free_kick',
    'CURLING'=>'curling','HEADING'=>'header','JUMP'=>'jump','TECHNIQUE'=>'technique','AGGRESSION'=>'aggression','MENTALITY'=>'mentality',
    'GOAL KEEPING'=>'gk_ability','TEAM WORK'=>'teamwork','CONSISTENCY'=>'consistency','CONDITION / FITNESS'=>'condition',
    'DRIBBLING'=>'dribbling','TACTIAL DRIBBLE'=>'tactical_dribble','POSITIONING'=>'positioning','REACTION'=>'reaction','PLAYMAKING'=>'playmaking',
    'PASSING'=>'passing','SCORING'=>'scoring','1-1 SCORING'=>'one_on_one','POST PLAYER'=>'post_player','LINES'=>'lines','MIDDLE SHOOTING'=>'middle_shooting',
    'SIDE'=>'side','CENTRE'=>'centre','PENALTIES'=>'penalties','1-TOUCH PASS'=>'one_touch_pass','OUTSIDE'=>'outside',
    'MARKING'=>'marking','SLIDING'=>'sliding','COVERING'=>'covering','D-LINE CONTROL'=>'d_line_control','PENALTY STOPPER'=>'penalty_stopper','1-ON-1 STOPPER'=>'one_on_one_stopper','LONG THROW'=>'long_throw',
    'INJURY TOLERANCE'=>'injury','AGE'=>'age','WEIGHT'=>'weight',
    'DRIBBLE STYLE'=>'dribble_style','FREE KICK STYLE'=>'free_kick_style','PK STYLE'=>'pk_style','DROP KICK STYLE'=>'drop_kick_style',
    'INTERNATIONAL NUMBER'=>'international_number','CLASSIC NUMBER'=>'classic_number',
    'SKIN COLOR'=>'skin_color',
);
// Заглушки, если поле в реестре пустое (у драфтов стили могут быть NULL).
// Номера сборных по умолчанию 0 = «не в сборной»: раньше дефолт был 1 и при
// импорте в option-файл забивал ростеры сборных всеми подряд игроками их нации.
// Реальный состав управляемых наций задаётся ниже из модуля «Сборные».
$DEFAULTS = array(
    'DRIBBLE STYLE'=>'1','FREE KICK STYLE'=>'1','PK STYLE'=>'1','DROP KICK STYLE'=>'1',
    'INTERNATIONAL NUMBER'=>'0','CLASSIC NUMBER'=>'0','CLUB NUMBER'=>'1',
);

// --- Скачивание ---
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="pes_roster_export.csv"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // BOM
fwrite($out, export_csv_line($header));

// INTERNATIONAL NUMBER выгружается как есть из pes_roster (дефолт 0). Состав
// сборных задаётся заранее в players.international_number кнопкой «Проставить
// вызванным» на admin/national_teams.php, затем синхронизируется в реестр.

// ROSTER NATION / NUMBER: для сборных с заданным option_file_nation (своей нации
// в option-файле нет — садим в чужой слот, напр. Kazakhstan → Wales) собираем
// id_pes → (нация option-файла, номер 1..23). По id_pes, поэтому экспортируй
// ПОСЛЕ синхронизации players → pes_roster. Читает редактор PESFan fix10+.
$roster_by_idpes = array();   // id_pes => array('nation'=>'Wales','num'=>n)
try {
    $asid = 0;
    $asq = $pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1");
    if ($asq) $asid = (int)$asq->fetchColumn();
    if ($asid > 0) {
        $rq = $pdo->prepare("
            SELECT nt.id AS team_id, nt.option_file_nation AS ofn, p.id_pes
            FROM national_team_squads s
            JOIN national_teams nt ON nt.id = s.national_team_id
            JOIN players p ON p.id = s.player_id
            WHERE s.season_id = ? AND p.id_pes IS NOT NULL
              AND nt.option_file_nation IS NOT NULL AND nt.option_file_nation <> ''
            ORDER BY nt.id, (p.position LIKE 'GK%') DESC, p.name ASC
        ");
        $rq->execute(array($asid));
        $cur = null; $num = 0;
        foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['team_id'] !== $cur) { $cur = $r['team_id']; $num = 0; }
            if ($num >= 23) continue;
            $num++;
            $roster_by_idpes[(int)$r['id_pes']] = array('nation' => $r['ofn'], 'num' => $num);
        }
    }
} catch (Exception $e) {
    // нет модуля/колонки option_file_nation — выгружаем без ROSTER NATION
    $roster_by_idpes = array();
}

$stmt = $pdo->query("SELECT * FROM pes_roster ORDER BY id_pes");
while ($p = $stmt->fetch(PDO::FETCH_ASSOC)) {
    // флаги позиций из positions_all
    $positions_all = array();
    if (isset($p['positions_all']) && $p['positions_all'] !== null && $p['positions_all'] !== '') {
        foreach (explode(',', (string)$p['positions_all']) as $pos) {
            $pos = strtoupper(trim($pos));
            if ($pos !== '') $positions_all[$pos] = true;
        }
    }
    // REGISTERED POSITION -> числовой код
    $reg_position = '';
    if (isset($p['position']) && $p['position'] !== null && $p['position'] !== '') {
        $pc = strtoupper(trim((string)$p['position']));
        if (isset($position_codes[$pc])) $reg_position = $position_codes[$pc];
    }

    $row = array();
    foreach ($header as $col) {
        if ($col === 'ID') {
            $row[] = (isset($p['id_pes']) && $p['id_pes'] !== null && $p['id_pes'] !== '') ? (string)intval($p['id_pes']) : '';
        } elseif ($col === 'NAME') {
            $row[] = isset($p['name']) ? export_translit($p['name']) : '';
        } elseif (preg_match('/\s+\d+$/', $col) && isset($position_codes[ strtoupper(trim(preg_replace('/\s+\d+$/', '', $col))) ])) {
            // колонки-флаги "GK  0", "CWP  2", ...
            $code = strtoupper(trim(preg_replace('/\s+\d+$/', '', $col)));
            $row[] = isset($positions_all[$code]) ? '1' : '0';
        } elseif ($col === 'REGISTERED POSITION') {
            $row[] = $reg_position;
        } elseif ($col === 'CLUB TEAM') {
            $row[] = (isset($p['club_team']) && $p['club_team'] !== null) ? export_translit($p['club_team']) : '';
        } elseif ($col === 'NATIONALITY') {
            $row[] = (isset($p['nationality']) && $p['nationality'] !== null) ? export_translit($p['nationality']) : '';
        } elseif ($col === 'CLUB NUMBER') {
            $row[] = (isset($p['club_number']) && $p['club_number'] !== null && $p['club_number'] !== '') ? $p['club_number'] : $DEFAULTS['CLUB NUMBER'];
        } elseif ($col === 'ROSTER NATION') {
            $idp = (isset($p['id_pes']) && $p['id_pes'] !== null) ? (int)$p['id_pes'] : 0;
            $row[] = isset($roster_by_idpes[$idp]) ? export_translit($roster_by_idpes[$idp]['nation']) : '';
        } elseif ($col === 'ROSTER NUMBER') {
            $idp = (isset($p['id_pes']) && $p['id_pes'] !== null) ? (int)$p['id_pes'] : 0;
            $row[] = isset($roster_by_idpes[$idp]) ? (string)$roster_by_idpes[$idp]['num'] : '';
        } elseif (isset($col_to_field[$col])) {
            $field = $col_to_field[$col];
            $val = (isset($p[$field]) && $p[$field] !== null && $p[$field] !== '') ? $p[$field] : null;
            if ($val === null && isset($DEFAULTS[$col])) $val = $DEFAULTS[$col];
            $row[] = ($val === null) ? '' : $val;
        } else {
            $row[] = '';
        }
    }
    fwrite($out, export_csv_line($row));
}
fclose($out);
exit;
