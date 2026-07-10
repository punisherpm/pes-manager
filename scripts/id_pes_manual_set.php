<?php
/**
 * Одноразовый: ручное назначение id_pes конкретным игрокам по их player.id.
 * Список редактируется ниже в массиве $assignments.
 *
 * Запуск: /scripts/id_pes_manual_set.php?dry=1 или ?run=1
 */

header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_old.php';

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die("Только админ.\n");
}

// player.id => id_pes
$assignments = array(
    70451 => 2131,  // Simeone
    70933 => 4462,  // Joao Mario
);

$dry_run = !isset($_GET['run']);
echo $dry_run ? "=== DRY RUN (?run=1 для выполнения) ===\n\n" : "=== ВЫПОЛНЯЕТСЯ ===\n\n";

$applied = 0; $errors = 0;
foreach ($assignments as $pid => $id_pes) {
    $pid = intval($pid);
    $id_pes = intval($id_pes);

    if ($id_pes < 1 || $id_pes > 4999) {
        echo "[#$pid] ❌ id_pes=$id_pes вне диапазона 1..4999\n";
        $errors++;
        continue;
    }

    // Проверка существования игрока
    $r = mysql_query("SELECT name, id_pes FROM players WHERE id = $pid LIMIT 1", $db);
    if (!$r || mysql_num_rows($r) === 0) {
        echo "[#$pid] ❌ игрок не найден\n";
        $errors++;
        continue;
    }
    $p = mysql_fetch_assoc($r);

    // Проверка занятости id_pes другим игроком
    $busy_r = mysql_query("SELECT id, name FROM players WHERE id_pes = $id_pes AND id != $pid LIMIT 1", $db);
    if ($busy_r && mysql_num_rows($busy_r) > 0) {
        $busy = mysql_fetch_assoc($busy_r);
        echo "[#$pid {$p['name']}] ⚠ id_pes=$id_pes уже занят игроком #{$busy['id']} {$busy['name']} — пропуск\n";
        $errors++;
        continue;
    }

    $old = $p['id_pes'] !== null ? intval($p['id_pes']) : 0;

    if ($dry_run) {
        echo "[#$pid {$p['name']}] " . ($old > 0 ? $old : 'NULL') . " → $id_pes (dry)\n";
    } else {
        mysql_query("UPDATE players SET id_pes = $id_pes WHERE id = $pid", $db);
        echo "[#$pid {$p['name']}] " . ($old > 0 ? $old : 'NULL') . " → $id_pes ✓\n";
    }
    $applied++;
}

echo "\nИтого: $applied " . ($dry_run ? '(dry)' : 'применено') . ", ошибок $errors\n";
