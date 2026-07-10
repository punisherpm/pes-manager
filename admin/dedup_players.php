<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/flag_helpers.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);
@set_time_limit(0);

header('Content-Type: text/html; charset=utf-8');
echo '<style>body{font-family:Segoe UI,Arial,sans-serif;font-size:105%;padding:20px;}table{border-collapse:collapse;margin-bottom:20px;}td,th{border:1px solid #ccc;padding:4px 8px;vertical-align:top;}.keeper{background:#d4f4d4;}.match{color:#080;font-weight:bold;}button{padding:10px 20px;font-size:16px;background:#c00;color:#fff;border:none;cursor:pointer;}.skip{color:#888;}</style>';

if (session_id() === '') session_start();
if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die('Доступ запрещён');
}
if (!isset($pdo) || !($pdo instanceof PDO)) die('❌ PDO не найден');

function dh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function dout($s) { echo $s . '<br>'; if (function_exists('ob_flush')) @ob_flush(); flush(); }

function ddp_normalize_header($h) {
    $h = trim((string)$h);
    $h = str_replace(array("\xEF\xBB\xBF", "\r", "\n"), '', $h);
    $h = preg_replace('/\s+/u', ' ', $h);
    return strtoupper($h);
}
function ddp_club_key($name) {
    $name = trim((string)$name);
    $name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = preg_replace('/\b(fc|cf|fk|sc)\b\.?/u', '', $name);
    $name = preg_replace('/\s+/u', ' ', $name);
    return trim($name);
}
function ddp_detect_delimiter($line) {
    $best = ';'; $bc = 0;
    foreach (array(';', ',', "\t") as $d) {
        $p = str_getcsv($line, $d);
        $c = is_array($p) ? count($p) : 0;
        if ($c > $bc) { $bc = $c; $best = $d; }
        if ($c > 0) {
            $n = ddp_normalize_header($p[0]);
            if ($n === 'NAME' || $n === 'PLAYER NAME') return $d;
        }
    }
    return $best;
}

// FK ссылки на players.id
$fk_stmt = $pdo->query("
    SELECT TABLE_NAME, COLUMN_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND REFERENCED_TABLE_NAME = 'players'
      AND REFERENCED_COLUMN_NAME = 'id'
");
$fk_refs = $fk_stmt->fetchAll(PDO::FETCH_ASSOC);

// === POST: выполнить удаление по выбору пользователя ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $keepers = isset($_POST['keep']) && is_array($_POST['keep']) ? $_POST['keep'] : array();
    $all_ids = isset($_POST['group_ids']) && is_array($_POST['group_ids']) ? $_POST['group_ids'] : array();

    if (empty($keepers)) die('❌ Не выбрано ни одного keeper');

    $deleted_players = 0;
    $deleted_fk_rows = 0;
    $skipped_groups = 0;

    try {
        $pdo->beginTransaction();
        foreach ($all_ids as $name => $ids_csv) {
            $ids = array_filter(array_map('intval', explode(',', $ids_csv)));
            $keeper_id = isset($keepers[$name]) ? intval($keepers[$name]) : 0;

            if ($keeper_id === -1) {
                // "пропустить группу" — ничего не делаем
                $skipped_groups++;
                continue;
            }

            // -2 = удалить ВСЕХ в группе; иначе оставить только $keeper_id
            $delete_all = ($keeper_id === -2);
            if (!$delete_all && !in_array($keeper_id, $ids, true)) continue;

            foreach ($ids as $id) {
                if (!$delete_all && $id === $keeper_id) continue;
                foreach ($fk_refs as $f) {
                    $st = $pdo->prepare('DELETE FROM `' . $f['TABLE_NAME'] . '` WHERE `' . $f['COLUMN_NAME'] . '` = ?');
                    $st->execute(array($id));
                    $deleted_fk_rows += $st->rowCount();
                }
                $st = $pdo->prepare('DELETE FROM players WHERE id = ? LIMIT 1');
                $st->execute(array($id));
                $deleted_players += $st->rowCount();
            }
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        die('❌ Ошибка: ' . dh($e->getMessage()));
    }

    echo '<h2>✅ Готово</h2>';
    dout('Удалено игроков: <b>' . $deleted_players . '</b>');
    dout('Удалено связанных FK-строк: <b>' . $deleted_fk_rows . '</b>');
    dout('Пропущено групп: ' . $skipped_groups);
    dout('Теперь перезапусти <a href="import_csv.php">import_csv.php</a>.');
    echo '<a href="dedup_players.php">← Назад к списку дублей</a>';
    exit;
}

// === GET: показать форму ===
echo '<h2>🔧 Дедупликация игроков</h2>';

$filename = __DIR__ . '/final_converted.csv';
if (!file_exists($filename)) die('❌ CSV не найден: ' . dh($filename));

$fh = fopen($filename, 'r');
$first = fgets($fh);
$delim = ddp_detect_delimiter($first);
rewind($fh);
$raw_header = fgetcsv($fh, 0, $delim);
$header = array();
foreach ($raw_header as $v) $header[] = ddp_normalize_header($v);

$csv_name_to_clubs = array();
while (($r = fgetcsv($fh, 0, $delim)) !== false) {
    if (count($r) !== count($header)) continue;
    $row = array_combine($header, $r);
    if ($row === false) continue;
    $nm = trim((string)(isset($row['NAME']) ? $row['NAME'] : (isset($row['PLAYER NAME']) ? $row['PLAYER NAME'] : '')));
    if ($nm === '') continue;
    $cl = trim((string)(isset($row['CLUB TEAM']) ? $row['CLUB TEAM'] : (isset($row['CLUB']) ? $row['CLUB'] : '')));
    if (!isset($csv_name_to_clubs[$nm])) $csv_name_to_clubs[$nm] = array();
    $csv_name_to_clubs[$nm][] = $cl;
}
fclose($fh);

$dup_rows = $pdo->query("
    SELECT p.id, p.name, p.club_id, p.age, p.nationality, p.position, c.name AS club_name
    FROM players p
    LEFT JOIN clubs c ON c.id = p.club_id
    WHERE p.name IN (SELECT name FROM players GROUP BY name HAVING COUNT(*) > 1)
    ORDER BY p.name, p.id
")->fetchAll(PDO::FETCH_ASSOC);

$groups = array();
foreach ($dup_rows as $r) $groups[$r['name']][] = $r;

function ddp_count_fk_refs($pdo, $fk_refs, $player_id) {
    $total = 0;
    foreach ($fk_refs as $f) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM `' . $f['TABLE_NAME'] . '` WHERE `' . $f['COLUMN_NAME'] . '` = ?');
        $st->execute(array($player_id));
        $total += intval($st->fetchColumn());
    }
    return $total;
}

dout('Найдено групп дублей: <b>' . count($groups) . '</b>');
dout('FK-таблицы со ссылками на players.id: ' . dh(implode(', ', array_map(function($r){return $r['TABLE_NAME'].'.'.$r['COLUMN_NAME'];}, $fk_refs))));
dout('Зелёным подсвечен авто-выбор (совпадение клуба с CSV). Можешь поменять выбор вручную.');

echo '<form method="post">';
echo '<table><tr><th>Name</th><th>CSV clubs</th><th>Keep?</th><th>id</th><th>Текущий клуб в БД</th><th>Возраст</th><th>Нац</th><th>Поз</th><th>FK refs</th></tr>';

foreach ($groups as $name => $rows) {
    $csv_clubs = isset($csv_name_to_clubs[$name]) ? $csv_name_to_clubs[$name] : array();
    $csv_keys = array_map('ddp_club_key', $csv_clubs);

    $scored = array();
    foreach ($rows as $r) {
        $db_key = ddp_club_key($r['club_name']);
        $match = ($db_key !== '' && in_array($db_key, $csv_keys, true)) ? 1 : 0;
        $fk_count = ddp_count_fk_refs($pdo, $fk_refs, $r['id']);
        $scored[] = array('row' => $r, 'match' => $match, 'fk' => $fk_count);
    }

    // авто-выбор: match DESC, fk DESC, id ASC
    $auto = $scored;
    usort($auto, function($a, $b) {
        if ($a['match'] !== $b['match']) return $b['match'] - $a['match'];
        if ($a['fk'] !== $b['fk']) return $b['fk'] - $a['fk'];
        return intval($a['row']['id']) - intval($b['row']['id']);
    });
    $auto_id = intval($auto[0]['row']['id']);

    $ids_list = array();
    foreach ($scored as $s) $ids_list[] = intval($s['row']['id']);
    echo '<input type="hidden" name="group_ids[' . dh($name) . ']" value="' . dh(implode(',', $ids_list)) . '">';

    $rowspan = count($scored) + 2; // +1 пропустить, +1 удалить всех
    $first = true;
    foreach ($scored as $s) {
        $r = $s['row'];
        $is_auto = (intval($r['id']) === $auto_id);
        echo '<tr' . ($is_auto ? ' class="keeper"' : '') . '>';
        if ($first) {
            echo '<td rowspan="' . $rowspan . '"><b>' . dh($name) . '</b></td>';
            echo '<td rowspan="' . $rowspan . '">' . dh(implode('<br>', $csv_clubs)) . '</td>';
            $first = false;
        }
        echo '<td><input type="radio" name="keep[' . dh($name) . ']" value="' . $r['id'] . '"' . ($is_auto ? ' checked' : '') . '></td>';
        echo '<td>' . $r['id'] . '</td>';
        echo '<td' . ($s['match'] ? ' class="match"' : '') . '>' . dh($r['club_name']) . '</td>';
        echo '<td>' . dh($r['age']) . '</td>';
        echo '<td>' . pm5_flag_html($r['nationality'], 'md') . '</td>';
        echo '<td>' . dh($r['position']) . '</td>';
        echo '<td>' . $s['fk'] . '</td>';
        echo '</tr>';
    }
    // строка "пропустить группу"
    echo '<tr class="skip"><td><input type="radio" name="keep[' . dh($name) . ']" value="-1"></td>';
    echo '<td colspan="6">— пропустить группу (ничего не удалять) —</td></tr>';
    // строка "удалить всех"
    echo '<tr style="background:#fee;"><td><input type="radio" name="keep[' . dh($name) . ']" value="-2"></td>';
    echo '<td colspan="6"><b>🗑️ Удалить ВСЕХ игроков в этой группе</b> (включая все их FK-ссылки)</td></tr>';
}

echo '</table>';
echo '<p><b>⚠️ Все НЕвыбранные записи в каждой группе будут удалены вместе со ссылками из других таблиц.</b></p>';
echo '<button type="submit" onclick="return confirm(\'Удалить НЕвыбранных игроков из всех групп? Это необратимо.\')">Применить удаление</button>';
echo '</form>';
