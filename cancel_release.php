<?php
// Отмена увольнения: тренер возвращает своего уволенного игрока в клуб.
// Доступно только до конца периода (3 суток после закрытия ТО) — пока сам
// игрок ещё свободный агент и не выставлен на выкуп.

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

function cr_redirect($pid, $msg) {
    $to = $pid > 0
        ? ('player.php?id=' . intval($pid) . '&msg=' . urlencode($msg))
        : ('released.php?msg=' . urlencode($msg));
    header('Location: ' . $to);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $player_id <= 0) {
    cr_redirect($player_id, 'Некорректный запрос.');
}
if ($club_id <= 0) {
    cr_redirect($player_id, 'У вас нет клуба.');
}

// Период активен?
$period = pm5_release_period($db);
if (!$period['active']) {
    cr_redirect($player_id, 'Отменить увольнение можно только до конца периода (3 суток после ТО).');
}

// Игрок — уволенный свободный агент, уволенный ИМЕННО этим клубом.
$res = mysql_query("SELECT id, name, club_id, released_at, released_from_club_id, released_window_id, released_club_number
                    FROM players WHERE id = $player_id LIMIT 1", $db);
if (!$res || mysql_num_rows($res) === 0) {
    cr_redirect($player_id, 'Игрок не найден.');
}
$p = mysql_fetch_assoc($res);

if ($p['released_at'] === null || intval($p['released_from_club_id']) !== $club_id) {
    cr_redirect($player_id, 'Отменить можно только своего уволенного игрока.');
}
if (intval($p['club_id']) > 0) {
    cr_redirect($player_id, 'Игрок уже в клубе — отменять нечего.');
}

// Отмена только в рамках того же ТО: игрок уволен в текущем периоде (released_at
// не раньше закрытия окна периода). Нельзя уволить в одном ТО, а вернуть в следующем.
$period_end_ts = ($period['window'] && !empty($period['window']['end_time'])) ? strtotime($period['window']['end_time']) : 0;
if ($period_end_ts <= 0 || empty($p['released_at']) || strtotime($p['released_at']) < $period_end_ts) {
    cr_redirect($player_id, 'Отменить увольнение можно только в том же ТО, в котором игрок был уволен.');
}

// Не на активном лоте (кто-то уже запустил выкуп с аукциона).
$lot = mysql_query("SELECT id FROM transfer_listings WHERE player_id = $player_id AND active = 1 LIMIT 1", $db);
if ($lot && mysql_num_rows($lot) > 0) {
    cr_redirect($player_id, 'Игрок уже выставлен на выкуп — отмена невозможна.');
}

// Возвращаем игрока в клуб, чистим метки увольнения. Зарплата не менялась при
// увольнении — восстанавливать не нужно.
$restore_club = intval($p['released_from_club_id']);

// Номер: заданный тренером (1..99) или дефолт — номер до увольнения.
$input_num = isset($_POST['club_number']) ? intval($_POST['club_number']) : 0;
$pref_num  = ($input_num >= 1 && $input_num <= 99) ? $input_num : intval($p['released_club_number']);

$ok = mysql_query("UPDATE players
    SET club_id = $restore_club,
        released_at = NULL,
        released_from_club_id = NULL,
        released_window_id = NULL,
        released_salary = NULL,
        released_club_number = NULL
    WHERE id = $player_id AND club_id IS NULL LIMIT 1", $db);

if (!$ok) {
    cr_redirect($player_id, 'Ошибка отмены: ' . mysql_error($db));
}

// Проставляем номер: предпочтительный (если свободен), иначе случайный свободный.
pm5_assign_club_number_if_needed($db, $player_id, $restore_club, $pref_num);

cr_redirect($player_id, 'Увольнение отменено — игрок возвращён в клуб.');
