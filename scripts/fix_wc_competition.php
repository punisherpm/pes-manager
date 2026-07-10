<?php
/**
 * Пересборка расписания соревнования «Группы + плей-офф» по исправленной логике:
 *   - группы играют ПАРАЛЛЕЛЬНО (один round_number на «Тур k» во всех группах);
 *   - добавляется СТЫКОВОЙ раунд за последние путёвки (ЧМ: места 4-5 → 1/8).
 *
 * Удаляет старые туры и матчи соревнования и генерирует их заново
 * (pm5_generate_group_stage + pm5_auto_assign_rounds_to_weeks). Участники и группы
 * НЕ трогаются. Отказывается работать, если хоть один матч уже сыгран.
 *
 * Запуск (CLI):
 *   php scripts/fix_wc_competition.php                       — список соревнований
 *   php scripts/fix_wc_competition.php 12                    — отчёт (dry-run) по #12
 *   php scripts/fix_wc_competition.php 12 confirm            — пересобрать #12
 *   php scripts/fix_wc_competition.php 12 confirm advance=3  — то же + выставить выход=3
 *
 * Запуск (браузер):
 *   .../scripts/fix_wc_competition.php
 *   .../scripts/fix_wc_competition.php?id=12
 *   .../scripts/fix_wc_competition.php?id=12&confirm=1&advance=3
 *
 * Стыковой раунд создаётся автоматически, когда «выход напрямую» × «групп» не равен
 * степени двойки. ЧМ (4 группы): стыки появляются только при выходе = 3 (12 → сетка 16).
 */
header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/match_helpers.php';

$is_cli = (php_sapi_name() === 'cli');

// --- разбор аргументов ---
$cid = 0; $confirm = false; $advance_override = null;
if ($is_cli) {
    if (isset($argv[1])) $cid = intval($argv[1]);
    for ($i = 2; $i < $argc; $i++) {
        if ($argv[$i] === 'confirm') $confirm = true;
        elseif (strpos($argv[$i], 'advance=') === 0) $advance_override = intval(substr($argv[$i], 8));
    }
} else {
    if (isset($_GET['id']))   $cid = intval($_GET['id']);
    if (isset($_GET['slug']) && $cid === 0) {
        $st = $pdo->prepare("SELECT id FROM competitions WHERE slug = ?");
        $st->execute(array($_GET['slug']));
        $cid = intval($st->fetchColumn());
    }
    $confirm = !empty($_GET['confirm']);
    if (isset($_GET['advance']) && $_GET['advance'] !== '') $advance_override = intval($_GET['advance']);
}

// --- без id: показать список подходящих соревнований ---
if ($cid <= 0) {
    echo "Соревнования формата «Группы + плей-офф»:\n\n";
    $rows = $pdo->query("
        SELECT id, name, slug, status, participant_type, COALESCE(category,'') AS category
        FROM competitions WHERE type = 'group_knockout' ORDER BY id DESC
    ")->fetchAll();
    if (!$rows) { echo "  (нет)\n"; exit; }
    foreach ($rows as $r) {
        echo sprintf("  #%-3d  %-30s  slug=%-20s  %s  %s  [%s]\n",
            $r['id'], $r['name'], $r['slug'], $r['participant_type'], $r['category'], $r['status']);
    }
    echo "\nДальше: php scripts/fix_wc_competition.php <id>            (отчёт)\n";
    echo "        php scripts/fix_wc_competition.php <id> confirm    (пересборка)\n";
    exit;
}

// --- загрузка соревнования ---
$st = $pdo->prepare("SELECT id, name, slug, type, status, CAST(settings AS CHAR) AS settings FROM competitions WHERE id = ?");
$st->execute(array($cid));
$comp = $st->fetch();
if (!$comp) { echo "Соревнование #{$cid} не найдено.\n"; exit; }
if ($comp['type'] !== 'group_knockout') {
    echo "Соревнование #{$cid} имеет тип «{$comp['type']}», ожидался «group_knockout». Прерываю.\n";
    exit;
}

$settings = $comp['settings'] ? json_decode($comp['settings'], true) : array();
$gc = isset($settings['groups_count']) ? intval($settings['groups_count']) : '?';
$tpg = isset($settings['teams_per_group']) ? intval($settings['teams_per_group']) : '?';
$adv = isset($settings['advance_count']) ? intval($settings['advance_count']) : '?';

echo "Соревнование #{$cid}: {$comp['name']} (slug={$comp['slug']}, статус={$comp['status']})\n";
echo "Формат: групп={$gc}, команд в группе={$tpg}, выход напрямую={$adv}\n";

// Эффективный «выход напрямую» (с учётом возможного переопределения).
$eff_adv = ($advance_override !== null && $advance_override > 0) ? $advance_override : (is_int($adv) ? $adv : 0);
if ($advance_override !== null) echo "Переопределение выхода напрямую: {$advance_override}\n";

// Предсказание структуры плей-офф.
if (is_int($gc) && $gc > 0 && $eff_adv > 0) {
    $direct = $eff_adv * $gc;
    $bracket = 1; while ($bracket < $direct) $bracket *= 2;
    $gap = $bracket - $direct;
    if ($gap > 0) {
        $pin_teams = 2 * $gap; $per = (int)ceil($pin_teams / $gc);
        echo "Прогноз: напрямую {$direct} → сетка {$bracket}. Будет СТЫКОВОЙ раунд: "
           . "{$pin_teams} команд ({$per} от группы, места " . ($eff_adv + 1) . "-" . ($eff_adv + $per) . ") → {$gap} путёвок.\n";
    } else {
        echo "Прогноз: напрямую {$direct} = размер сетки {$bracket}. Стыкового раунда НЕ будет.\n";
        echo "  (для ЧМ 4×6 со стыками поставьте выход напрямую = 3: confirm advance=3)\n";
    }
}
echo "\n";

// --- безопасность: нельзя пересобирать, если уже есть сыгранные матчи ---
$played = $pdo->prepare("
    SELECT COUNT(*) FROM matches
    WHERE competition_id = ? AND status IN ('played','technical_home','technical_away','technical_both')
");
$played->execute(array($cid));
$played_cnt = intval($played->fetchColumn());

$cur_rounds = intval($pdo->query("SELECT COUNT(*) FROM competition_rounds WHERE competition_id = " . $cid)->fetchColumn());
$cur_matches = intval($pdo->query("SELECT COUNT(*) FROM matches WHERE competition_id = " . $cid)->fetchColumn());
echo "Сейчас в БД: туров={$cur_rounds}, матчей={$cur_matches}, из них сыгранных={$played_cnt}\n\n";

if ($played_cnt > 0) {
    echo "❌ Есть сыгранные матчи — пересборка удалила бы результаты. Прерываю.\n";
    echo "   Если результаты не важны, удалите их вручную и повторите.\n";
    exit;
}

if (!$confirm) {
    echo "Это ОТЧЁТ (dry-run). Ничего не изменено.\n";
    echo "Для пересборки добавьте 'confirm':\n";
    echo $is_cli
        ? "   php scripts/fix_wc_competition.php {$cid} confirm\n"
        : "   ?id={$cid}&confirm=1\n";
    exit;
}

// --- пересборка в транзакции ---
$pdo->beginTransaction();
try {
    // При необходимости переопределяем «выход напрямую» в settings соревнования.
    if ($advance_override !== null && $advance_override > 0) {
        $settings['advance_count'] = $advance_override;
        $pdo->prepare("UPDATE competitions SET settings = ?, updated_at = NOW() WHERE id = ?")
            ->execute(array(json_encode($settings), $cid));
        echo "Выход напрямую обновлён на {$advance_override}.\n";
    }

    $pdo->prepare("DELETE FROM matches WHERE competition_id = ?")->execute(array($cid));
    $pdo->prepare("DELETE FROM competition_rounds WHERE competition_id = ?")->execute(array($cid));

    pm5_generate_group_stage($pdo, $cid);
    $assigned = pm5_auto_assign_rounds_to_weeks($pdo, $cid);

    $pdo->commit();

    $new_rounds = intval($pdo->query("SELECT COUNT(*) FROM competition_rounds WHERE competition_id = " . $cid)->fetchColumn());
    $new_matches = intval($pdo->query("SELECT COUNT(*) FROM matches WHERE competition_id = " . $cid)->fetchColumn());

    echo "✅ Пересобрано: туров={$new_rounds}, матчей={$new_matches}, привязано к неделям туров={$assigned}\n\n";

    echo "Раунды (round_number → name → type → даты):\n";
    $opens_sel = pm5_has_column($pdo, 'competition_rounds', 'opens_at') ? 'opens_at' : 'NULL AS opens_at';
    $rs = $pdo->prepare("
        SELECT round_number, name, type, $opens_sel, deadline, CAST(meta AS CHAR) AS meta
        FROM competition_rounds WHERE competition_id = ?
        ORDER BY round_number ASC, name ASC
    ");
    $rs->execute(array($cid));
    foreach ($rs->fetchAll() as $r) {
        $stage = '';
        if ($r['meta']) { $m = json_decode($r['meta'], true); if (isset($m['stage'])) $stage = " [{$m['stage']}]"; }
        $win = ($r['opens_at'] || $r['deadline'])
            ? ('  ' . ($r['opens_at'] ?: '—') . ' .. ' . ($r['deadline'] ?: '—'))
            : '  (неделя не назначена)';
        echo sprintf("  #%-2s  %-26s  %-12s%s%s\n",
            $r['round_number'], $r['name'], $r['type'], $stage, $win);
    }
    echo "\nГотово. Проверьте страницу соревнования.\n";
} catch (Exception $e) {
    $pdo->rollBack();
    echo "❌ Ошибка пересборки: " . $e->getMessage() . "\n";
}
