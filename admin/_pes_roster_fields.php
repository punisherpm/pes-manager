<?php
// Общие определения структуры реестра pes_roster — зеркало ids.csv.
// Используются импортом (import_pes_roster), синхронизацией (sync) и экспортом.

// db-колонка => нормализованный заголовок CSV (числовые поля)
$ROSTER_INT_COLS = array(
    'height'=>'HEIGHT','weight'=>'WEIGHT','age'=>'AGE',
    'weak_foot_acc'=>'WEAK FOOT ACCURACY','weak_foot_freq'=>'WEAK FOOT FREQUENCY',
    'attack'=>'ATTACK','defence'=>'DEFENSE','balance'=>'BALANCE','stamina'=>'STAMINA',
    'speed'=>'TOP SPEED','acceleration'=>'ACCELERATION','response'=>'RESPONSE','agility'=>'AGILITY',
    'dribble_accuracy'=>'DRIBBLE ACCURACY','dribble_speed'=>'DRIBBLE SPEED',
    'short_pass_accuracy'=>'SHORT PASS ACCURACY','short_pass_speed'=>'SHORT PASS SPEED',
    'long_pass_accuracy'=>'LONG PASS ACCURACY','long_pass_speed'=>'LONG PASS SPEED',
    'shot_accuracy'=>'SHOT ACCURACY','shot_power'=>'SHOT POWER','shot_technique'=>'SHOT TECHNIQUE',
    'free_kick'=>'FREE KICK ACCURACY','curling'=>'CURLING','header'=>'HEADING','jump'=>'JUMP',
    'technique'=>'TECHNIQUE','aggression'=>'AGGRESSION','mentality'=>'MENTALITY',
    'gk_ability'=>'GOAL KEEPING','teamwork'=>'TEAM WORK','consistency'=>'CONSISTENCY','condition'=>'CONDITION / FITNESS',
    'dribbling'=>'DRIBBLING','tactical_dribble'=>'TACTIAL DRIBBLE','positioning'=>'POSITIONING','reaction'=>'REACTION',
    'playmaking'=>'PLAYMAKING','passing'=>'PASSING','scoring'=>'SCORING','one_on_one'=>'1-1 SCORING',
    'post_player'=>'POST PLAYER','lines'=>'LINES','middle_shooting'=>'MIDDLE SHOOTING','side'=>'SIDE',
    'centre'=>'CENTRE','penalties'=>'PENALTIES','one_touch_pass'=>'1-TOUCH PASS','outside'=>'OUTSIDE',
    'marking'=>'MARKING','sliding'=>'SLIDING','covering'=>'COVERING','d_line_control'=>'D-LINE CONTROL',
    'penalty_stopper'=>'PENALTY STOPPER','one_on_one_stopper'=>'1-ON-1 STOPPER','long_throw'=>'LONG THROW',
    'club_number'=>'CLUB NUMBER',
    'dribble_style'=>'DRIBBLE STYLE','free_kick_style'=>'FREE KICK STYLE','pk_style'=>'PK STYLE','drop_kick_style'=>'DROP KICK STYLE',
    'international_number'=>'INTERNATIONAL NUMBER','classic_number'=>'CLASSIC NUMBER',
    'skin_color'=>'SKIN COLOR',
);

// db-колонка => нормализованный заголовок CSV (строковые поля)
$ROSTER_STR_COLS = array(
    'name'=>'NAME','nationality'=>'NATIONALITY','club_team'=>'CLUB TEAM',
    'foot_side'=>'FAVOURED FOOT','pitch_side'=>'FAVOURED SIDE','injury'=>'INJURY TOLERANCE',
);

// Код позиции PES => заголовок-флаг и REGISTERED POSITION
$ROSTER_POSITION_CODES = array(
    'GK'=>0,'CWP'=>2,'CBT'=>3,'SB'=>4,'DMF'=>5,'WB'=>6,'CMF'=>7,'SMF'=>8,'AMF'=>9,'WF'=>10,'SS'=>11,'CF'=>12,
);

// Нормализация заголовка CSV (как в импортах): BOM, схлопывание пробелов, верхний регистр.
if (!function_exists('roster_nh')) {
    function roster_nh($h) {
        $h = trim((string)$h);
        $h = str_replace("\xEF\xBB\xBF", '', $h);
        $h = str_replace(array("\r", "\n"), '', $h);
        $h = preg_replace('/\s+/u', ' ', $h);
        return strtoupper($h);
    }
}

// Полный список колонок и их DDL (для доращивания таблицы).
function roster_full_ddl() {
    global $ROSTER_INT_COLS, $ROSTER_STR_COLS;
    $ddl = array(
        'name'             => "VARCHAR(160) NOT NULL DEFAULT ''",
        'nationality'      => 'VARCHAR(96) NULL',
        'club_team'        => 'VARCHAR(160) NULL',
        'foot_side'        => 'VARCHAR(8) NULL',
        'pitch_side'       => 'VARCHAR(8) NULL',
        'injury'           => 'VARCHAR(4) NULL',
        'position'         => 'VARCHAR(8) NULL',
        'positions_all'    => 'VARCHAR(64) NULL',
        'disposable'       => 'TINYINT(1) NOT NULL DEFAULT 0',
        'linked_player_id' => 'INT NULL',
        'source'           => "VARCHAR(8) NOT NULL DEFAULT 'roster'",
        'updated_at'       => 'DATETIME NULL',
    );
    foreach ($ROSTER_INT_COLS as $col => $h) {
        if (!isset($ddl[$col])) $ddl[$col] = 'INT NULL';
    }
    return $ddl;
}

// Гарантируем таблицу и все колонки. Возвращает список добавленных. $err по ссылке.
function roster_ensure_schema($db, &$err) {
    $err = '';
    if (!mysql_query("CREATE TABLE IF NOT EXISTS pes_roster (id_pes INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", $db)) {
        $err = mysql_error($db);
        return array();
    }
    $existing = array();
    $res = mysql_query("SHOW COLUMNS FROM pes_roster", $db);
    if (!$res) { $err = mysql_error($db); return array(); }
    while ($r = mysql_fetch_assoc($res)) $existing[$r['Field']] = true;

    $added = array();
    foreach (roster_full_ddl() as $col => $ddl) {
        if (isset($existing[$col])) continue;
        if (!mysql_query("ALTER TABLE pes_roster ADD COLUMN `$col` $ddl", $db)) {
            $err = "ADD `$col`: " . mysql_error($db);
            return $added;
        }
        $added[] = $col;
    }
    // индексы (молча — если уже есть, MySQL вернёт ошибку, игнорируем)
    @mysql_query("ALTER TABLE pes_roster ADD KEY idx_club (club_team)", $db);
    @mysql_query("ALTER TABLE pes_roster ADD KEY idx_disposable (disposable)", $db);
    @mysql_query("ALTER TABLE pes_roster ADD KEY idx_source (source)", $db);
    return $added;
}
