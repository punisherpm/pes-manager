<?php
// Увольнение игрока: тренер освобождает игрока своего клуба.
// Игрок не удаляется из БД — становится свободным агентом (club_id = NULL)
// с метками released_at / released_from_club_id / released_window_id.
// Метка released_window_id нужна для правила «нельзя купить в том же ТО,
// в котором игрок был уволен» (раздел «Уволенные» на трансферном рынке).

session_start();
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$club_id   = intval($_SESSION['user']['club_id']);
$player_id = isset($_POST['player_id']) ? intval($_POST['player_id']) : 0;

function rp_redirect($pid, $msg) {
    header('Location: player.php?id=' . intval($pid) . '&msg=' . urlencode($msg));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $player_id <= 0) {
    rp_redirect($player_id, 'Некорректный запрос.');
}

// Гарантируем наличие колонок увольнения (однократная миграция)
$col_check = mysql_query("SHOW COLUMNS FROM players LIKE 'released_at'", $db);
if ($col_check && mysql_num_rows($col_check) === 0) {
    mysql_query("ALTER TABLE players
        ADD COLUMN released_at DATETIME NULL DEFAULT NULL,
        ADD COLUMN released_from_club_id INT NULL DEFAULT NULL,
        ADD COLUMN released_window_id INT NULL DEFAULT NULL,
        ADD COLUMN released_salary INT NULL DEFAULT NULL", $db);
}
// На случай, если колонки уже были, но released_salary ещё нет
$col_sal = mysql_query("SHOW COLUMNS FROM players LIKE 'released_salary'", $db);
if ($col_sal && mysql_num_rows($col_sal) === 0) {
    mysql_query("ALTER TABLE players ADD COLUMN released_salary INT NULL DEFAULT NULL", $db);
}
// Номер игрока до увольнения (дефолт при отмене/покупке)
$col_rcn = mysql_query("SHOW COLUMNS FROM players LIKE 'released_club_number'", $db);
if ($col_rcn && mysql_num_rows($col_rcn) === 0) {
    mysql_query("ALTER TABLE players ADD COLUMN released_club_number INT NULL DEFAULT NULL", $db);
}

// club_id должен допускать NULL (свободный агент). Если колонка NOT NULL,
// то SET club_id = NULL приводится к 0 и нарушает внешний ключ players_ibfk_1.
$col_club = mysql_query("SHOW COLUMNS FROM players LIKE 'club_id'", $db);
if ($col_club && mysql_num_rows($col_club) > 0) {
    $club_col_row = mysql_fetch_assoc($col_club);
    if (isset($club_col_row['Null']) && strtoupper($club_col_row['Null']) === 'NO') {
        mysql_query("ALTER TABLE players MODIFY club_id INT NULL DEFAULT NULL", $db);
    }
}

// Игрок
$res = mysql_query("SELECT id, name, club_id, salary FROM players WHERE id = $player_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res) === 0) {
    rp_redirect($player_id, 'Игрок не найден.');
}
$player = mysql_fetch_assoc($res);

// Только владелец может уволить своего игрока
if ($club_id <= 0 || intval($player['club_id']) !== $club_id) {
    rp_redirect($player_id, 'Уволить можно только игрока своего клуба.');
}

// Нельзя увольнять игрока на активном аукционе
$lot = mysql_query("SELECT id FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
if ($lot && mysql_num_rows($lot) > 0) {
    rp_redirect($player_id, 'Сначала снимите игрока с аукциона.');
}

// Нельзя увольнять игрока, выставленного в аренду или участвующего в активной аренде
$loan_listing = mysql_query("SELECT id FROM transfer_loan_listings WHERE player_id = $player_id AND status = 'active' LIMIT 1", $db);
if ($loan_listing && mysql_num_rows($loan_listing) > 0) {
    rp_redirect($player_id, 'Сначала снимите игрока с аренды.');
}
$active_loan = mysql_query("SELECT id FROM transfer_loans WHERE player_id = $player_id AND status = 'active' LIMIT 1", $db);
if ($active_loan && mysql_num_rows($active_loan) > 0) {
    rp_redirect($player_id, 'Нельзя уволить игрока, участвующего в активной аренде.');
}

// Увольнять можно только в течение 3 суток после закрытия ТО (как смена зарплат).
$period = pm5_release_period($db);
if (!$period['active']) {
    rp_redirect($player_id, 'Уволить игрока можно только в течение 3 суток после закрытия ТО.');
}
// Окно периода (последнее закрытое ТО) — для правила «нельзя купить в том же ТО» и метки.
$win_id  = $period['window'] ? intval($period['window']['id']) : 0;
$win_sql = $win_id > 0 ? $win_id : 'NULL';

// Зарплата на момент увольнения (для стартовой цены аукциона уволенного)
$released_salary = intval($player['salary']);

// Увольнение → свободный агент + метки
$ok = mysql_query("UPDATE players
    SET club_id = NULL,
        released_at = NOW(),
        released_from_club_id = $club_id,
        released_window_id = $win_sql,
        released_salary = $released_salary,
        released_club_number = club_number,
        club_number = NULL
    WHERE id = $player_id LIMIT 1", $db);

if (!$ok) {
    rp_redirect($player_id, 'Ошибка увольнения: ' . mysql_error($db));
}

rp_redirect($player_id, 'Игрок уволен и переведён в свободные агенты.');
