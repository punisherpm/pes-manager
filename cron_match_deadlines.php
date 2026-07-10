<?php
/**
 * cron_match_deadlines.php
 * Обрабатывает истёкшие дедлайны туров:
 *   1. Находит туры с deadline < NOW() и status IN ('scheduled','active')
 *   2. Для каждого вызывает pm5_check_round_deadline() → проставляет ТП
 *   3. Если все матчи тура завершены (не 'scheduled') — помечает тур 'completed'
 *   4. Для кубковых: при завершении тура → pm5_advance_cup_round()
 *   5. Для групповых: если все групповые туры соревнования завершены → pm5_advance_from_groups()
 *
 * Рекомендуемый интервал: каждые 30 минут.
 */
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db.php';         // $pdo
require_once 'includes/db_old.php';     // $db (для observability)
require_once 'includes/cron_observability.php';
require_once 'includes/match_helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/io_helpers.php';
require_once 'includes/notification_helpers.php';

$run_id = pm5_cron_observe_start($db, 'cron_match_deadlines', 'auto technical results on round deadline');

// Гасим устаревшие запросы ИО (матчи уже закрыты окончательным тех. результатом —
// замещать нечего). Делаем до ранних выходов ниже, чтобы выполнялось каждый запуск.
try {
    $io_expired = pm5_io_expire_obsolete_requests($pdo, $db);
    if ($io_expired > 0) echo "Просрочено запросов ИО (нечего замещать): {$io_expired}\n\n";
} catch (Exception $e) {
    echo "⚠ Ошибка просрочки запросов ИО: " . $e->getMessage() . "\n\n";
}
$processed = 0;
$success   = 0;
$errors    = 0;
$final_message = '';

try {
    // Проверка, что модуль матч-центра установлен (таблицы существуют)
    try {
        $pdo->query("SELECT 1 FROM competition_rounds LIMIT 1");
    } catch (Exception $e) {
        $final_message = 'Таблицы матч-центра отсутствуют — миграции не выполнены.';
        echo "❌ {$final_message}\n";
        pm5_cron_observe_finish($db, $run_id, 'warning', 0, 0, 0, $final_message);
        exit;
    }

    // 1. Истёкшие туры
    $stmt = $pdo->prepare("
        SELECT r.id, r.competition_id, r.round_number, r.name, r.type, r.deadline, r.status,
               CAST(r.meta AS CHAR) AS meta,
               c.type AS competition_type
        FROM competition_rounds r
        JOIN competitions c ON c.id = r.competition_id
        WHERE r.deadline IS NOT NULL
          AND r.deadline <= NOW()
          AND r.status IN ('scheduled', 'active')
          AND c.status = 'active'
        ORDER BY r.competition_id ASC, r.round_number ASC
    ");
    $stmt->execute();
    $rounds = $stmt->fetchAll();

    if (empty($rounds)) {
        $final_message = 'Нет истёкших туров для обработки.';
        echo "✅ {$final_message}\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', 0, 0, 0, $final_message);
        exit;
    }

    echo "Найдено туров: " . count($rounds) . "\n\n";

    $competitions_with_completed_groups = array();
    $competitions_with_ec_groups        = array();
    $ec_phases_to_advance               = array(); // competition_id => phase name

    foreach ($rounds as $r) {
        $processed++;
        $round_id       = intval($r['id']);
        $competition_id = intval($r['competition_id']);
        $round_name     = $r['name'] ? $r['name'] : ('Тур ' . $r['round_number']);
        $round_type     = $r['type'];

        echo "— Тур #{$round_id} ({$round_name}), соревнование #{$competition_id}\n";

        try {
            // 2. ТП для несыгранных матчей
            $applied = pm5_check_round_deadline($pdo, $round_id);
            echo "   Обработано матчей (ТП): {$applied}\n";

            // 3. Проверяем, завершён ли тур целиком
            $stc = $pdo->prepare("
                SELECT COUNT(*) AS total,
                       SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) AS pending
                FROM matches WHERE round_id = ?
            ");
            $stc->execute(array($round_id));
            $cnt = $stc->fetch();
            $total   = intval($cnt['total']);
            $pending = intval($cnt['pending']);

            $round_completed = ($total > 0 && $pending === 0);

            if ($round_completed) {
                $upd = $pdo->prepare("UPDATE competition_rounds SET status = 'completed' WHERE id = ?");
                $upd->execute(array($round_id));
                echo "   Тур помечен как completed.\n";

                // 4. Кубковые → продвижение победителей (кубок лиги / стыки / обычный кубок)
                if (in_array($round_type, array('knockout', 'playoff'), true)) {
                    $rmeta = $r['meta'] ? json_decode($r['meta'], true) : array();
                    pm5_route_cup_round_advance($pdo, $competition_id, $round_id, $rmeta);
                    echo "   Победители продвинуты в следующий раунд.\n";
                }

                // 5. Групповые → отложенно обрабатываем ниже (один раз на соревнование)
                if ($round_type === 'group_round') {
                    $competitions_with_completed_groups[$competition_id] = true;
                }

                // 6. ЕК: групповые туры и стадии плей-офф
                if ($round_type === 'ec_group') {
                    $competitions_with_ec_groups[$competition_id] = true;
                }
                if (in_array($round_type, array('ec_playoff', 'ec_qf', 'ec_sf'), true)) {
                    $meta = $r['meta'] ? json_decode($r['meta'], true) : array();
                    if (!empty($meta['ec_leg']) && intval($meta['ec_leg']) === 2) {
                        // Второй матч завершён — определяем победителей
                        if (!isset($ec_phases_to_advance[$competition_id])) {
                            $ec_phases_to_advance[$competition_id] = $round_type;
                        }
                    }
                }
            } else {
                echo "   Тур не закрыт: {$pending} из {$total} матчей ждут решения модератора (спорные: оба/никто не уведомили) → admin/match_disputes.php\n";
            }

            $success++;
        } catch (Exception $inner) {
            $errors++;
            echo "   ❌ Ошибка: " . $inner->getMessage() . "\n";
        }
    }

    // 5. Для каждого соревнования, где завершился хотя бы один групповой тур,
    //    проверяем: все ли group_round туры завершены. Если да → advance_from_groups.
    foreach (array_keys($competitions_with_completed_groups) as $competition_id) {
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) AS total,
                       SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS done
                FROM competition_rounds
                WHERE competition_id = ? AND type = 'group_round'
            ");
            $stmt->execute(array($competition_id));
            $row = $stmt->fetch();
            $total = intval($row['total']);
            $done  = intval($row['done']);

            if ($total > 0 && $total === $done) {
                // Проверяем, не создавали ли уже плей-офф матчи (чтобы не дублировать)
                $check = $pdo->prepare("
                    SELECT COUNT(*) FROM matches m
                    JOIN competition_rounds r ON r.id = m.round_id
                    WHERE m.competition_id = ? AND r.type IN ('playoff','knockout','final')
                ");
                $check->execute(array($competition_id));
                $already = intval($check->fetchColumn());

                if ($already === 0) {
                    pm5_advance_from_groups($pdo, $competition_id);
                    echo "\nСоревнование #{$competition_id}: групповой этап завершён, плей-офф сгенерирован.\n";
                } else {
                    echo "\nСоревнование #{$competition_id}: плей-офф уже создан, пропускаем.\n";
                }
            }
        } catch (Exception $e) {
            $errors++;
            echo "❌ Соревнование #{$competition_id}: ошибка продвижения из групп — " . $e->getMessage() . "\n";
        }
    }

    // 6. ЕК: если завершились все ec_group туры → формируем плей-офф
    foreach (array_keys($competitions_with_ec_groups) as $competition_id) {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS done FROM competition_rounds WHERE competition_id=? AND type='ec_group'");
            $stmt->execute(array($competition_id));
            $row = $stmt->fetch();
            if (intval($row['total']) > 0 && intval($row['total']) === intval($row['done'])) {
                $check = $pdo->prepare("SELECT COUNT(*) FROM competition_rounds WHERE competition_id=? AND type IN ('ec_playoff','ec_qf','ec_sf','ec_final')");
                $check->execute(array($competition_id));
                if (intval($check->fetchColumn()) === 0) {
                    pm5_advance_ec_from_groups($pdo, $competition_id);
                    echo "\nЕК #{$competition_id}: групповой этап завершён, плей-офф сформирован.\n";
                }
            }
        } catch (Exception $e) {
            $errors++;
            echo "❌ ЕК #{$competition_id} (групповой этап): " . $e->getMessage() . "\n";
        }
    }

    // 6b. ЕК: продвижение по стадиям плей-офф
    foreach ($ec_phases_to_advance as $competition_id => $phase) {
        try {
            if ($phase === 'ec_playoff') {
                pm5_advance_ec_from_playoff($pdo, $competition_id);
                echo "\nЕК #{$competition_id}: плей-офф завершён, 1/4 финала сформирован.\n";
            } elseif ($phase === 'ec_qf') {
                pm5_advance_ec_from_qf($pdo, $competition_id);
                echo "\nЕК #{$competition_id}: 1/4 завершён, 1/2 финала сформирован.\n";
            } elseif ($phase === 'ec_sf') {
                pm5_advance_ec_from_sf($pdo, $competition_id);
                echo "\nЕК #{$competition_id}: 1/2 завершён, финал сформирован.\n";
            }
        } catch (Exception $e) {
            $errors++;
            echo "❌ ЕК #{$competition_id} ({$phase}): " . $e->getMessage() . "\n";
        }
    }

    // Авто-завершение соревнований, где все матчи сыграны (league/cup/super_cup).
    // После продвижения сетки/проставления ТП выше — финал кубка уже создан/доигран.
    $ac_done = 0;
    try {
        $acq = $pdo->query("SELECT id FROM competitions WHERE status = 'active' AND type IN ('league','cup','super_cup')");
        foreach ($acq->fetchAll(PDO::FETCH_COLUMN) as $acid) {
            if (pm5_competition_autocomplete($pdo, (int)$acid)) {
                $ac_done++;
                echo "\n🏁 Соревнование #{$acid}: все матчи сыграны → завершено.\n";
            }
        }
    } catch (Exception $e) {
        echo "❌ Авто-завершение соревнований: " . $e->getMessage() . "\n";
    }

    $status = ($errors > 0) ? (($success > 0) ? 'warning' : 'failed') : 'ok';
    $final_message = "Обработано туров: {$processed}, успешно: {$success}, ошибок: {$errors}, завершено соревнований: {$ac_done}.";
    echo "\n✅ {$final_message}\n";
    pm5_cron_observe_finish($db, $run_id, $status, $processed, $success, $errors, $final_message);
} catch (Exception $e) {
    $errors++;
    $final_message = 'Исключение: ' . $e->getMessage();
    echo "❌ {$final_message}\n";
    pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors, $final_message);
}
