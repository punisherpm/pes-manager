<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/helpers.php';

function draft_extract_sofifa_id($url) {
    $url = (string)$url;
    if ($url === '') {
        return 0;
    }
    if (preg_match('~sofifa\.com/player/([0-9]+)~i', $url, $m)) {
        return intval($m[1]);
    }
    return 0;
}

// проверка логина
if (!is_logged_in() || empty($_SESSION['user']['id'])) {
    echo json_encode(array(
        'success' => false,
        'error'   => 'not_logged_in'
    ));
    exit;
}

$user    = $_SESSION['user'];
$user_id = (int)$user['id'];
$club_id = isset($user['club_id']) ? (int)$user['club_id'] : 0;

if ($club_id <= 0) {
    $clubRes = mysql_query("SELECT club_id FROM users WHERE id = {$user_id} LIMIT 1", $db);
    if ($clubRes && mysql_num_rows($clubRes) > 0) {
        $clubRow = mysql_fetch_assoc($clubRes);
        $club_id = intval($clubRow['club_id']);
    }
}

if ($club_id <= 0) {
    echo json_encode(array('success' => false, 'error' => 'club_not_found'));
    exit;
}

$clubExistsRes = mysql_query("SELECT id FROM clubs WHERE id = {$club_id} LIMIT 1", $db);
if (!$clubExistsRes || mysql_num_rows($clubExistsRes) === 0) {
    echo json_encode(array('success' => false, 'error' => 'club_not_found'));
    exit;
}

// читаем JSON
$raw  = file_get_contents('php://input');
// file_put_contents('/tmp/draft_raw.log', date('c')."\n".$raw."\n---\n", FILE_APPEND);

$data = json_decode($raw, true);

if ($raw === '' || $data === null || !is_array($data)) {
    echo json_encode(array('success' => false, 'error' => 'bad_json'));
    exit;
}

// Драфтуемый игрок до завершения аукциона — свободный агент (НЕ принадлежит
// инициатору). Победитель проставляется в cron_close_expired_lots при закрытии лота.
$data['club_id'] = null;

// убрать звёздочку из лучшей позиции
if (isset($data['position'])) {
    $data['position'] = str_replace('*', '', (string)$data['position']);
}

// флаги способностей по умолчанию 0
$boolFields = array('reaction', 'side', 'penalties');
foreach ($boolFields as $bf) {
    if (!isset($data[$bf]) || $data[$bf] === null || $data[$bf] === '') {
        $data[$bf] = 0;
    }
}

// игрок на трансфере по драфту
$data['is_on_transfer'] = 1;
$data['on_transfer']    = 'draft';

// Зарплата по умолчанию для драфтуемого игрока — 1 млн (раньше ставилась 0,
// а 1 млн проставлялся только при покупке). needs_salary_update=1 — победитель
// аукциона сможет назначить свою зарплату.
$data['salary'] = 1000000;
$data['needs_salary_update'] = 1;

// Дефолты PES-стилей/номеров — конвертер их не присылает, а для option-файла
// (обратный экспорт) они нужны. Стили = 1, номера = 0 (как у задрафченных,
// которых нет в ids.csv). См. admin/fill_draft_style_defaults.php.
if (!isset($data['dribble_style']))       $data['dribble_style'] = 1;
if (!isset($data['free_kick_style']))     $data['free_kick_style'] = 1;
if (!isset($data['pk_style']))            $data['pk_style'] = 1;
if (!isset($data['drop_kick_style']))     $data['drop_kick_style'] = 1;
if (!isset($data['international_number'])) $data['international_number'] = 0;
if (!isset($data['classic_number']))      $data['classic_number'] = 0;

$sofifaId = draft_extract_sofifa_id(isset($data['sofifa_url']) ? $data['sofifa_url'] : '');
if ($sofifaId > 0) {
    $data['id_sofifa'] = $sofifaId;
}

// Строгая проверка по Sofifa ID: если такой id_sofifa уже есть в БД — драфт запрещён.
// Без исключений (лига/трансфер/переиспользование) — игрок должен быть полностью новым.
if ($sofifaId > 0) {
    $existsRes = mysql_query("
        SELECT id, name, club_id
        FROM players
        WHERE id_sofifa = " . intval($sofifaId) . "
        LIMIT 1
    ", $db);
    if ($existsRes && mysql_num_rows($existsRes) > 0) {
        $existingPlayer = mysql_fetch_assoc($existsRes);
        echo json_encode(array(
            'success' => false,
            'error' => 'sofifa_duplicate',
            'message' => 'Игрок с таким Sofifa ID уже есть в базе: ' . $existingPlayer['name'] . ' (ID ' . $existingPlayer['id'] . '). Драфтить нельзя.'
        ));
        exit;
    }
}

// Проверки по имени убраны — достаточно строгой проверки по id_sofifa выше.

// Автоопределение цвета кожи по фото Sofifa. Дефолт 1 (светлый), если фото нет
// или не распозналось. Модератор правит вручную в admin/edit_player_skin.php.
// Колонку добавляем в data только если она реально есть в таблице (миграция
// alter_players_add_skin_color.sql могла быть ещё не накатана на хостинге) —
// иначе INSERT упадёт и сломает драфт целиком.
$skinColCheck = mysql_query("SHOW COLUMNS FROM `players` LIKE 'skin_color'", $db);
if ($skinColCheck && mysql_num_rows($skinColCheck) > 0) {
    if (!isset($data['skin_color']) || $data['skin_color'] === '' || $data['skin_color'] === null) {
        $data['skin_color'] = ($sofifaId > 0)
            ? pm5_detect_skin_color_from_sofifa($sofifaId, 1)
            : 1;
    }
}

// поля таблицы players
$fields = array(
    'name','position','positions_all',
    'id_sofifa',
    'salary','club_id','is_on_transfer','on_transfer',
    'age','nationality','height','weight','foot_side','pitch_side',
    'weak_foot_acc','weak_foot_freq','consistency','condition',
    'injury','needs_salary_update','skin_color',

    'attack','defence','balance','stamina','speed','acceleration',
    'response','agility','dribble_accuracy','dribble_speed',
    'short_pass_accuracy','short_pass_speed','long_pass_accuracy',
    'long_pass_speed','shot_accuracy','shot_power','shot_technique',
    'free_kick','curling','header','jump','technique','aggression',
    'mentality','gk_ability','teamwork',

    'dribbling','tactical_dribble','positioning','reaction',
    'playmaking','passing','scoring','one_on_one','post_player',
    'lines','middle_shooting','side','centre','penalties',
    'one_touch_pass','outside','marking','sliding','covering',
    'd_line_control','penalty_stopper','one_on_one_stopper',
    'long_throw',

    'dribble_style','free_kick_style','pk_style','drop_kick_style',
    'international_number','classic_number'
);

// шаг аукциона (кратность 1 млн, диапазон 1..5 млн)
$step = pm5_parse_million_input(isset($data['step']) ? $data['step'] : 0);
if ($step < 1000000 || $step > 5000000 || $step % 1000000 !== 0) {
    echo json_encode(array('success' => false, 'error' => 'step_range'));
    exit;
}

// стартовая цена драфта: 1/2 от Sofifa, кратно 0.5 млн, но не менее 1 млн
$playerValueRaw = isset($data['playerValueRaw']) ? floatval($data['playerValueRaw']) : 0.0;
if ($playerValueRaw > 0) {
    $draftStartPrice = pm5_round_to_half_million($playerValueRaw / 2);
} else {
    $draftStartPrice = pm5_round_to_half_million(isset($data['playerValue']) ? floatval($data['playerValue']) : 0.0);
}
$draftStartPrice = max(1000000, $draftStartPrice);

// проверяем активное трансферное окно ДО любых INSERT
$transfer_window_id = 'NULL';
$tw = null;
$window_res = mysql_query("
    SELECT id, start_time, end_time
    FROM transfer_windows
    WHERE NOW() BETWEEN start_time AND end_time
    LIMIT 1
", $db);
if ($window_res && mysql_num_rows($window_res) > 0) {
    $tw = mysql_fetch_assoc($window_res);
    $transfer_window_id = (int)$tw['id'];
}

if ($transfer_window_id === 'NULL') {
    echo json_encode(array('success' => false, 'error' => 'no_active_window'));
    exit;
}

// Драфт доступен только в первые 48 часов с начала ТО (по аналогии с выкупами)
$tw_start_ts = strtotime($tw['start_time']);
if (time() > $tw_start_ts + 48 * 3600) {
    echo json_encode(array('success' => false, 'error' => 'draft_deadline_exceeded', 'message' => 'Драфт доступен только в первые 48 часов с начала ТО.'));
    exit;
}

// INSERT нового игрока (драфт всегда создаёт нового, не переиспользует существующих)
$cols   = array();
$values = array();

foreach ($fields as $f) {
    if (array_key_exists($f, $data)) {
        $cols[] = '`'.$f.'`';

        if ($data[$f] === null || $data[$f] === '') {
            $values[] = 'NULL';
        } else {
            $values[] = "'" . mysql_real_escape_string((string)$data[$f]) . "'";
        }
    }
}

if (!$cols) {
    echo json_encode(array('success' => false, 'error' => 'no_fields'));
    exit;
}

$sql = 'INSERT INTO `players` ('.implode(',', $cols).') VALUES ('.implode(',', $values).')';

$res = mysql_query($sql);
if (!$res) {
    echo json_encode(array(
        'success' => false,
        'error'   => 'insert_failed: ' . mysql_error()
    ));
    exit;
}

$playerId = (int)mysql_insert_id();

// Назначаем id_pes: драфт замещает самого слабого незаигранного игрока реестра
// (слот 1500..4800, не занятый игроками БД). Если реестра/кандидата нет —
// фолбэк на случайный свободный слот через генератор.
$new_id_pes = 0;
if (function_exists('pm5_pick_weak_roster_slot')) {
    $new_id_pes = pm5_pick_weak_roster_slot($db);
}
if ($new_id_pes <= 0 && function_exists('pm5_generate_unique_id_pes')) {
    $new_id_pes = pm5_generate_unique_id_pes($db);
}
if ($new_id_pes > 0) {
    mysql_query("UPDATE players SET id_pes = $new_id_pes WHERE id = $playerId", $db);
}

// продавец — системный пользователь Free Agent (users.id = 999)
$freeAgentUserId = 999;
$sellerId        = $freeAgentUserId;

// текущий ставящий — реальный тренер
$currentBidderId = $user_id;

// защита от нулевого шага/цены
$bidStep = $step;
if ($draftStartPrice <= 0) {
    $draftStartPrice = $bidStep;
}

$startPriceSql = mysql_real_escape_string(number_format($draftStartPrice, 2, '.', ''));
$bidStepSql    = (int)$bidStep;

$now = date('Y-m-d H:i:s');
$draft_expires_ts = time() + 43200; // 12 часов на драфт-ставку
if ($transfer_window_id !== 'NULL' && isset($tw['id'])) {
    $window_end_res = mysql_query("SELECT end_time FROM transfer_windows WHERE id = " . intval($tw['id']) . " LIMIT 1", $db);
    if ($window_end_res && mysql_num_rows($window_end_res) > 0) {
        $window_end_row = mysql_fetch_assoc($window_end_res);
        $window_end_ts = strtotime($window_end_row['end_time']);
        if ($window_end_ts > 0) {
            $draft_expires_ts = min($draft_expires_ts, $window_end_ts);
        }
    }
}
$draft_expires_at = date('Y-m-d H:i:s', $draft_expires_ts);

// INSERT в transfer_listings
$sqlListing = "
    INSERT INTO `transfer_listings`
    (`player_id`, `seller_id`, `start_price`, `created_at`, `active`, `is_buyout`,
     `bid_step`, `expires_at`, `current_bid`, `current_bidder_id`, `transfer_type`,
     `original_start_price`, `original_bid_step`, `transfer_window_id`)
    VALUES
    (
        {$playerId},
        {$sellerId},
        '{$startPriceSql}',
        '{$now}',
        1,
        0,
        {$bidStepSql},
        '{$draft_expires_at}',
        {$startPriceSql},
        {$currentBidderId},
        'draft',
        {$startPriceSql},
        {$bidStepSql},
        {$transfer_window_id}
    )
";

$resListing = mysql_query($sqlListing);
if (!$resListing) {
    // Откатываем созданного игрока — иначе он останется с is_on_transfer=1
    // и on_transfer='draft', без лота, и не сможет участвовать в новых сделках.
    if (isset($playerId) && $playerId > 0) {
        mysql_query("DELETE FROM players WHERE id = {$playerId} LIMIT 1", $db);
    }
    echo json_encode(array(
        'success' => false,
        'error'   => 'listing_insert_failed: ' . mysql_error()
    ));
    exit;
}

$listingId = (int)mysql_insert_id();

// резервируем бюджет клуба, создавшего драфт-ставку
$draft_old_bud_res = mysql_query("SELECT budget FROM clubs WHERE id = {$club_id} LIMIT 1", $db);
$draft_old_bud = ($draft_old_bud_res && mysql_num_rows($draft_old_bud_res) > 0) ? intval(mysql_result($draft_old_bud_res, 0)) : 0;
$deductDraft = mysql_query("UPDATE clubs SET budget = budget - {$startPriceSql} WHERE id = {$club_id} AND budget >= {$startPriceSql}", $db);
if (!$deductDraft || mysql_affected_rows($db) === 0) {
    // откатываем созданный лот и игрока, если не хватает бюджета
    mysql_query("DELETE FROM transfer_listings WHERE id = {$listingId} LIMIT 1", $db);
    mysql_query("DELETE FROM players WHERE id = {$playerId} LIMIT 1", $db);
    echo json_encode(array(
        'success' => false,
        'error'   => 'insufficient_budget'
    ));
    exit;
}

pm5_log_budget($db, $club_id, $draft_old_bud, $draft_old_bud - intval($draftStartPrice), $user_id, 'Ставка на драфт', 'draft', $listingId);

// первая ставка в transfer_bids по стартовой цене
$sqlBid = "
    INSERT INTO `transfer_bids`
    (`listing_id`, `bidder_id`, `bid_amount`, `is_protection`)
    VALUES
    (
        {$listingId},
        {$currentBidderId},
        '{$startPriceSql}',
        0
    )
";

$resBid = mysql_query($sqlBid);
if (!$resBid) {
    // На этом этапе уже: создан игрок, создан лот, списан бюджет.
    // Откатываем всё, чтобы не оставить осиротевшего игрока и не потерять деньги.
    mysql_query("UPDATE clubs SET budget = budget + {$startPriceSql} WHERE id = {$club_id}", $db);
    mysql_query("DELETE FROM transfer_listings WHERE id = {$listingId} LIMIT 1", $db);
    mysql_query("DELETE FROM players WHERE id = {$playerId} LIMIT 1", $db);
    echo json_encode(array(
        'success' => false,
        'error'   => 'bid_insert_failed: ' . mysql_error()
    ));
    exit;
}

// ответ
echo json_encode(array(
    'success'           => true,
    'player_id'         => $playerId,
    'listing_id'        => $listingId,
    'step'              => $step,
    'draft_start_price' => $draftStartPrice
));
exit;
