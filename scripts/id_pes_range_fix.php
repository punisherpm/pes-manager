<?php
/**
 * Одноразовый фикс: переназначает id_pes игрокам, у которых текущее значение
 * больше 4999 (новый диапазон: 100..4999). Новые id_pes гарантированно
 * уникальны и попадают в правильный диапазон.
 *
 * Запуск:
 *   /scripts/id_pes_range_fix.php?dry=1   — посмотреть план
 *   /scripts/id_pes_range_fix.php?run=1   — выполнить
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

$res = mysql_query("SELECT id, name, id_pes FROM players WHERE id_pes > 4999 ORDER BY id ASC", $db);
if (!$res) die("Ошибка: " . mysql_error($db) . "\n");

$count = mysql_num_rows($res);
echo "Игроков с id_pes > 4999: $count\n\n";

if ($count === 0) {
    echo "Всё в порядке, никого исправлять не нужно.\n";
    exit;
}

$fixed = 0; $failed = 0;
while ($p = mysql_fetch_assoc($res)) {
    $pid = intval($p['id']);
    $old = intval($p['id_pes']);

    if (!$dry_run) {
        // Сначала освобождаем старый id_pes (чтобы новый генератор мог
        // случайно его получить, если потребуется — но это не критично).
        mysql_query("UPDATE players SET id_pes = NULL WHERE id = $pid", $db);
    }

    $new = pm5_generate_unique_id_pes($db);
    if ($new <= 0) {
        echo "[#$pid {$p['name']}] $old → ❌ не удалось подобрать новый id_pes\n";
        if (!$dry_run) {
            // Вернём старое чтобы не потерять связь
            mysql_query("UPDATE players SET id_pes = $old WHERE id = $pid", $db);
        }
        $failed++;
        continue;
    }

    if ($dry_run) {
        echo "[#$pid {$p['name']}] $old → ~$new (dry, фактически не сохраняется)\n";
    } else {
        mysql_query("UPDATE players SET id_pes = $new WHERE id = $pid", $db);
        echo "[#$pid {$p['name']}] $old → $new ✓\n";
    }
    $fixed++;
}

echo "\nИтого: исправлено $fixed, ошибок $failed\n";
echo $dry_run ? "(dry run — БД не менялась)\n" : "(выполнено)\n";
