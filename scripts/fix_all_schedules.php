<?php
/**
 * Массовая пересборка расписания у соревнований под фиксы движка:
 *   - league / group_knockout: «2-й круг = зеркало 1-го», параллельные группы, стыки;
 *   - cup / super_cup: двухматчевые пары (финал — один матч).
 *
 * Обрабатываются типы: league, group_knockout, cup, super_cup.
 * european_cup НЕ трогается (своя захардкоженная логика и плейсхолдеры).
 *
 * Для каждого соревнования: если НЕТ сыгранных матчей — удаляет туры/матчи и
 * генерирует заново (pm5_generate_* + pm5_auto_assign_rounds_to_weeks). Участники
 * и группы сохраняются. Соревнования с сыгранными матчами ПРОПУСКАЮТСЯ.
 *
 * Запуск (CLI):
 *   php scripts/fix_all_schedules.php                    — отчёт (dry-run) по всем
 *   php scripts/fix_all_schedules.php confirm            — пересобрать все подходящие
 *   php scripts/fix_all_schedules.php confirm season=3   — только сезон #3
 *   php scripts/fix_all_schedules.php confirm ids=23,24,25 — только эти соревнования
 *
 * Запуск (браузер):
 *   .../scripts/fix_all_schedules.php
 *   .../scripts/fix_all_schedules.php?confirm=1
 *   .../scripts/fix_all_schedules.php?confirm=1&season=3
 *   .../scripts/fix_all_schedules.php?confirm=1&ids=23,24,25
 */
header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/match_helpers.php';

$is_cli = (php_sapi_name() === 'cli');

$confirm = false; $season_filter = 0; $id_filter = array();
$parse_ids = function($raw) {
    $out = array();
    foreach (explode(',', (string)$raw) as $p) {
        $n = intval(trim($p));
        if ($n > 0) $out[] = $n;
    }
    return array_values(array_unique($out));
};
if ($is_cli) {
    for ($i = 1; $i < $argc; $i++) {
        if ($argv[$i] === 'confirm') $confirm = true;
        elseif (strpos($argv[$i], 'season=') === 0) $season_filter = intval(substr($argv[$i], 7));
        elseif (strpos($argv[$i], 'ids=') === 0) $id_filter = $parse_ids(substr($argv[$i], 4));
    }
} else {
    $confirm = !empty($_GET['confirm']);
    if (isset($_GET['season'])) $season_filter = intval($_GET['season']);
    if (isset($_GET['ids'])) $id_filter = $parse_ids($_GET['ids']);
}

// Типы, затронутые фиксами движка.
$sql = "SELECT id, name, slug, type, status, season_id FROM competitions WHERE type IN ('league','group_knockout','cup','super_cup')";
$params = array();
if ($id_filter) {
    $sql .= " AND id IN (" . implode(',', array_fill(0, count($id_filter), '?')) . ")";
    foreach ($id_filter as $fid) $params[] = $fid;
}
if ($season_filter > 0) { $sql .= " AND season_id = ?"; $params[] = $season_filter; }
$sql .= " ORDER BY season_id DESC, id ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$comps = $stmt->fetchAll();

if ($id_filter) {
    echo "Фильтр по id: " . implode(', ', $id_filter) . "\n";
    $found_ids = array();
    foreach ($comps as $c) $found_ids[] = intval($c['id']);
    $missing = array_diff($id_filter, $found_ids);
    if ($missing) {
        echo "⚠ Не найдены (или неподходящий тип) id: " . implode(', ', $missing) . "\n";
    }
    echo "\n";
}

if (!$comps) {
    echo "Подходящих соревнований (league / group_knockout / cup / super_cup) не найдено"
        . ($id_filter ? " среди указанных id" : ($season_filter ? " в сезоне #{$season_filter}" : "")) . ".\n";
    exit;
}

echo $confirm ? "РЕЖИМ: ПЕРЕСБОРКА\n\n" : "РЕЖИМ: ОТЧЁТ (dry-run, ничего не меняется)\n\n";

$to_process = array();
$skipped = array();

foreach ($comps as $c) {
    $cid = intval($c['id']);
    $played = $pdo->prepare("
        SELECT COUNT(*) FROM matches
        WHERE competition_id = ? AND status IN ('played','technical_home','technical_away','technical_both')
    ");
    $played->execute(array($cid));
    $played_cnt = intval($played->fetchColumn());

    $line = sprintf("#%-3d %-30s [%s, %s]", $cid, $c['name'], $c['type'], $c['status']);
    if ($played_cnt > 0) {
        $skipped[] = $line . "  → ПРОПУСК: сыграно матчей {$played_cnt}";
    } else {
        $to_process[] = $c;
        echo $line . "  → будет пересобрано\n";
    }
}

if ($skipped) {
    echo "\nПропущены (есть сыгранные матчи):\n";
    foreach ($skipped as $s) echo "  " . $s . "\n";
}

if (!$confirm) {
    echo "\nК пересборке готово: " . count($to_process) . ", пропущено: " . count($skipped) . ".\n";
    echo "Для применения добавьте 'confirm':\n";
    echo $is_cli ? "   php scripts/fix_all_schedules.php confirm\n" : "   ?confirm=1\n";
    exit;
}

echo "\n── Пересборка ──\n";
$done = 0; $errors = 0;
foreach ($to_process as $c) {
    $cid = intval($c['id']);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM matches WHERE competition_id = ?")->execute(array($cid));
        $pdo->prepare("DELETE FROM competition_rounds WHERE competition_id = ?")->execute(array($cid));

        if ($c['type'] === 'league') {
            pm5_generate_league_schedule($pdo, $cid);
        } elseif ($c['type'] === 'group_knockout') {
            pm5_generate_group_stage($pdo, $cid);
        } elseif ($c['type'] === 'cup' || $c['type'] === 'super_cup') {
            pm5_generate_cup_bracket($pdo, $cid);
        }
        $assigned = pm5_auto_assign_rounds_to_weeks($pdo, $cid);

        $pdo->commit();

        $rcnt = intval($pdo->query("SELECT COUNT(*) FROM competition_rounds WHERE competition_id = " . $cid)->fetchColumn());
        $mcnt = intval($pdo->query("SELECT COUNT(*) FROM matches WHERE competition_id = " . $cid)->fetchColumn());
        echo sprintf("  ✅ #%-3d %-30s туров=%d матчей=%d недель-привязок=%d\n",
            $cid, $c['name'], $rcnt, $mcnt, $assigned);
        $done++;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo sprintf("  ❌ #%-3d %-30s ошибка: %s\n", $cid, $c['name'], $e->getMessage());
        $errors++;
    }
}

echo "\nГотово. Пересобрано: {$done}, ошибок: {$errors}, пропущено (сыграны): " . count($skipped) . ".\n";
echo "Проверьте привязку туров к неделям — там, где недели задавались вручную (не через\n";
echo "описания недель), привязку нужно проставить заново в admin/season_schedule.php.\n";
