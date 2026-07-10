<?php
/**
 * Одноразовый бэкфилл: округляет clubs.budget до ближайшего 0,5 млн
 * по правилам математики (round half up). Логирует изменения в budget_history.
 *
 * Запуск:
 *   /scripts/budget_round_backfill.php?dry=1   — посмотреть что изменится
 *   /scripts/budget_round_backfill.php?run=1   — выполнить
 */

header('Content-Type: text/plain; charset=UTF-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_old.php';
require_once __DIR__ . '/../includes/money_helpers.php';
require_once __DIR__ . '/../includes/budget_helpers.php';

if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
    die("Только админ.\n");
}

$dry_run = !isset($_GET['run']);
$actor_user_id = intval($_SESSION['user']['id']);

echo $dry_run ? "=== DRY RUN (добавь ?run=1 для выполнения) ===\n\n" : "=== ВЫПОЛНЯЕТСЯ ОКРУГЛЕНИЕ ===\n\n";

$res = mysql_query("SELECT id, name, budget FROM clubs ORDER BY id ASC", $db);
if (!$res) die("Ошибка: " . mysql_error($db) . "\n");

$changed = 0;
$net_delta = 0;

while ($club = mysql_fetch_assoc($res)) {
    $club_id = intval($club['id']);
    $old_bud = intval($club['budget']);
    $new_bud = pm5_round_to_half_million($old_bud);

    if ($old_bud === $new_bud) continue;

    $delta = $new_bud - $old_bud;
    $delta_str = ($delta > 0 ? '+' : '') . number_format($delta / 1000000, 3, ',', '');

    echo str_pad($club['name'], 30) . " "
        . number_format($old_bud / 1000000, 3, ',', '') . " → "
        . number_format($new_bud / 1000000, 3, ',', '')
        . " (Δ " . $delta_str . " млн)\n";

    if (!$dry_run) {
        mysql_query("UPDATE clubs SET budget = $new_bud WHERE id = $club_id", $db);
        pm5_log_budget($db, $club_id, $old_bud, $new_bud, $actor_user_id,
            'Округление бюджета до 0,5 млн (бэкфилл)', 'budget_round_backfill');
    }

    $changed++;
    $net_delta += $delta;
}

echo "\nИтого клубов изменено: $changed\n";
echo "Суммарное изменение: " . number_format($net_delta / 1000000, 3, ',', '') . " млн\n";
echo $dry_run ? "(dry run — БД не менялась)\n" : "(округление выполнено)\n";
