<?php
/**
 * Назначает уникальный id_pes (3- или 4-значный) всем игрокам, у которых он
 * ещё не выставлен. Идемпотентно: уже выставленные id_pes не трогаются.
 *
 * Запуск:
 *   /scripts/id_pes_backfill.php?dry=1   — посмотреть план
 *   /scripts/id_pes_backfill.php?run=1   — выполнить
 */

header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_old.php';
require_once __DIR__ . '/../includes/helpers.php';

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die("Только админ.\n");
}

$dry_run = !isset($_GET['run']);
echo $dry_run ? "=== DRY RUN (?run=1 для выполнения) ===\n\n" : "=== ВЫПОЛНЯЕТСЯ ===\n\n";

$res = mysql_query("SELECT id, name FROM players WHERE id_pes IS NULL ORDER BY id ASC", $db);
if (!$res) die("Ошибка: " . mysql_error($db) . "\n");

$count = mysql_num_rows($res);
echo "Игроков без id_pes: $count\n\n";

if ($count === 0) {
    echo "Все игроки уже имеют id_pes. Ничего делать не нужно.\n";
    exit;
}

$assigned = 0;
$failed = 0;
while ($p = mysql_fetch_assoc($res)) {
    $pid = intval($p['id']);
    $name = $p['name'];

    $new_id_pes = pm5_generate_unique_id_pes($db);
    if ($new_id_pes <= 0) {
        echo "[#$pid $name] ❌ не удалось подобрать уникальный id_pes\n";
        $failed++;
        continue;
    }

    if ($dry_run) {
        echo "[#$pid $name] → id_pes=$new_id_pes (dry)\n";
        // В dry mode НЕ сохраняем — но и не ставим временно. Возможен повтор.
        // Для уникальности в dry-выводе достаточно того, что mt_rand даст разные значения.
    } else {
        mysql_query("UPDATE players SET id_pes = $new_id_pes WHERE id = $pid", $db);
        echo "[#$pid $name] → id_pes=$new_id_pes ✓\n";
    }
    $assigned++;
}

echo "\nИтого: назначено $assigned, ошибок $failed\n";
echo $dry_run ? "(dry run — БД не менялась)\n" : "(выполнено)\n";
