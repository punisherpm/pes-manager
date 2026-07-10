<?php
/**
 * Админское редактирование матча (Фаза 4.6)
 *
 * 4.6.1 — Полный доступ к редактированию (счёт, события, статистика, статус)
 * 4.6.2 — Ручное назначение тех. результата
 * 4.6.3 — Отмена тех. результата → scheduled
 * 4.6.4 — Удаление результата матча (сброс)
 * 4.6.5 — Перенос матча в другой тур
 * 4.6.6 — Лог изменений (edited_by / edited_at + match_edit_log)
 */

require_once '../includes/auth.php';
require_once '../includes/match_helpers.php';
require_once '../includes/rating_helpers.php';
require_once '../includes/upload_helpers.php';
require_once '../includes/io_premium_helpers.php'; // премии ИО/видео при правке результата
require_once '_layout.php';

if (!admin_is_allowed() && !(isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'moderator')) {
    die('Доступ запрещён');
}

$match_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($match_id <= 0) die('Не указан ID матча.');

// Тип участников матча (клуб/сборная). Без этого матчи сборных (ЧМ и т.п.)
// не загружаются, т.к. их участники лежат в national_team_id, а не club_id.
$pre = $pdo->prepare("SELECT c.participant_type FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
$pre->execute(array($match_id));
$ptype = $pre->fetchColumn();
if ($ptype === false) die('Матч не найден.');
$ptype = ($ptype === 'national_team') ? 'national_team' : 'club';
$is_nt = ($ptype === 'national_team');
$pcols = pm5_participant_cols($ptype);
$phcol = $pcols['home']; $pacol = $pcols['away']; $pentity = $pcols['entity'];
$side_col = $is_nt ? 'national_team_id' : 'club_id';

$message = '';
$error = '';

// ─── POST-обработка ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $admin_id = intval($_SESSION['user']['id']);

    try {
        // Загружаем матч для валидации
        $stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ?");
        $stmt->execute(array($match_id));
        $m = $stmt->fetch();
        if (!$m) throw new Exception('Матч не найден.');

        // ── 4.6.1 Сохранение счёта + метаданных ──
        if ($action === 'save_score') {
            $home_score = (isset($_POST['home_score']) && $_POST['home_score'] !== '') ? intval($_POST['home_score']) : null;
            $away_score = (isset($_POST['away_score']) && $_POST['away_score'] !== '') ? intval($_POST['away_score']) : null;
            $home_pen   = (isset($_POST['home_pen']) && $_POST['home_pen'] !== '')     ? intval($_POST['home_pen'])   : null;
            $away_pen   = (isset($_POST['away_pen']) && $_POST['away_pen'] !== '')     ? intval($_POST['away_pen'])   : null;
            $is_extra   = !empty($_POST['is_extra_time']) ? 1 : 0;
            $video_home = isset($_POST['video_url_home']) ? trim($_POST['video_url_home']) : '';
            $video_away = isset($_POST['video_url_away']) ? trim($_POST['video_url_away']) : '';
            $notes      = isset($_POST['notes']) ? trim($_POST['notes']) : '';
            $played     = isset($_POST['played_date']) ? trim($_POST['played_date']) : '';
            $new_status = isset($_POST['new_status']) ? $_POST['new_status'] : '';

            $allowed_statuses = array('scheduled','played','technical_home','technical_away','technical_both','cancelled');
            if (!in_array($new_status, $allowed_statuses)) throw new Exception('Недопустимый статус.');

            foreach (array('хозяев' => $video_home, 'гостей' => $video_away) as $who => $vu) {
                if ($vu !== '') {
                    if (!filter_var($vu, FILTER_VALIDATE_URL)
                        || (strpos($vu, 'http://') !== 0 && strpos($vu, 'https://') !== 0)) {
                        throw new Exception("Некорректный URL видеообзора {$who}: ссылка должна начинаться с http:// или https://");
                    }
                }
            }

            $old_status = $m['status'];

            $rating_statuses = array('played','technical_home','technical_away','technical_both');
            $was_in_ratings = in_array($old_status, $rating_statuses);
            $will_be_in_ratings = in_array($new_status, $rating_statuses);

            if ($was_in_ratings) {
                pm5_revert_match_from_ratings($pdo, $match_id);
            }

            $upd = $pdo->prepare("
                UPDATE matches
                SET home_score = ?, away_score = ?, home_pen = ?, away_pen = ?,
                    is_extra_time = ?, status = ?, video_url_home = ?, video_url_away = ?, notes = ?,
                    played_date = ?, edited_by = ?, edited_at = NOW()
                WHERE id = ?
            ");
            $upd->execute(array(
                $home_score, $away_score, $home_pen, $away_pen,
                $is_extra, $new_status, $video_home ?: null, $video_away ?: null, $notes ?: null,
                $played ?: null, $admin_id, $match_id
            ));

            if ($will_be_in_ratings) {
                if (!$was_in_ratings) {
                    // первичное оформление результата — снимаем снапшот тренеров
                    pm5_set_match_manager_snapshot($pdo, $match_id);
                }
                pm5_apply_match_to_ratings($pdo, $match_id);
            }

            // Записываем в лог
            pm5_match_edit_log($pdo, $match_id, $admin_id,
                "Счёт/статус: {$old_status} → {$new_status}, "
                . ($home_score !== null ? "{$home_score}:{$away_score}" : "без счёта")
            );

            pm5_recalculate_standings($pdo, intval($m['competition_id']));
            // Премии ИО/видео: модератор внёс/поправил результат с видеообзорами —
            // начисляем так же, как при обычном оформлении (идемпотентно).
            if ($will_be_in_ratings) {
                pm5_match_premiums_pay_match($pdo, $match_id, $admin_id);
            }
            $message = 'Счёт и данные матча сохранены.';

        // ── 4.6.2 Назначение тех. результата ──
        } elseif ($action === 'technical') {
            $type = isset($_POST['tech_type']) ? $_POST['tech_type'] : '';
            if (!in_array($type, array('home', 'away', 'both'))) throw new Exception('Недопустимый тип ТП.');

            // Если матч уже был с обычным результатом ('played') — откатить рейтинг.
            // Технический → технический откат сделает сам pm5_apply_technical_result через внутренний revert не идёт,
            // поэтому если статус уже технический — откатим вручную.
            if ($m['status'] === 'played'
                || in_array($m['status'], array('technical_home','technical_away','technical_both'))) {
                pm5_revert_match_from_ratings($pdo, $match_id);
            }

            // Очищаем события/статистику если были
            $pdo->prepare("DELETE FROM match_events WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_stats WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_lineups WHERE match_id = ?")->execute(array($match_id));

            // pm5_apply_technical_result внутри сделает snapshot тренеров и apply рейтинга
            pm5_apply_technical_result($pdo, $match_id, $type);

            $labels = array('home' => 'победа хозяевам', 'away' => 'победа гостям', 'both' => 'обоюдное');
            pm5_match_edit_log($pdo, $match_id, $admin_id, 'Назначен тех. результат: ' . $labels[$type]);
            $message = 'Технический результат назначен.';

        // ── 4.6.3 Отмена тех. результата ──
        } elseif ($action === 'revert_technical') {
            $tech = array('technical_home', 'technical_away', 'technical_both');
            if (!in_array($m['status'], $tech)) throw new Exception('Матч не имеет тех. результата.');

            // pm5_revert_technical_result сам откатит вклад в рейтинги
            pm5_revert_technical_result($pdo, $match_id);
            pm5_match_edit_log($pdo, $match_id, $admin_id, 'Тех. результат отменён → scheduled');
            $message = 'Технический результат отменён.';

        // ── 4.6.4 Удаление результата (полный сброс) ──
        } elseif ($action === 'reset') {
            $rating_statuses = array('played','technical_home','technical_away','technical_both');
            if (in_array($m['status'], $rating_statuses)) {
                pm5_revert_match_from_ratings($pdo, $match_id);
            }

            $pdo->prepare("DELETE FROM match_events WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_stats WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_lineups WHERE match_id = ?")->execute(array($match_id));

            $pdo->prepare("
                UPDATE matches
                SET home_score = NULL, away_score = NULL, home_pen = NULL, away_pen = NULL,
                    is_extra_time = 0, status = 'scheduled', played_date = NULL,
                    submitted_by = NULL, submitted_at = NULL,
                    edited_by = ?, edited_at = NOW()
                WHERE id = ?
            ")->execute(array($admin_id, $match_id));

            pm5_recalculate_standings($pdo, intval($m['competition_id']));
            pm5_match_edit_log($pdo, $match_id, $admin_id, 'Результат полностью сброшен → scheduled');
            $message = 'Результат удалён, матч возвращён в расписание.';

        // ── 4.6.5 Перенос в другой тур ──
        } elseif ($action === 'move_round') {
            $new_round_id = isset($_POST['new_round_id']) ? intval($_POST['new_round_id']) : 0;
            $check = $pdo->prepare("SELECT id, round_number, name FROM competition_rounds WHERE id = ? AND competition_id = ?");
            $check->execute(array($new_round_id, intval($m['competition_id'])));
            $nr = $check->fetch();
            if (!$nr) throw new Exception('Тур не найден в этом соревновании.');

            $pdo->prepare("UPDATE matches SET round_id = ?, edited_by = ?, edited_at = NOW() WHERE id = ?")
                ->execute(array($new_round_id, $admin_id, $match_id));

            pm5_match_edit_log($pdo, $match_id, $admin_id,
                'Перенос в тур #' . $nr['round_number'] . ' (' . $nr['name'] . ')');
            $message = 'Матч перенесён в тур ' . $nr['round_number'] . '.';

        // ── Сохранение событий матча ──
        } elseif ($action === 'save_events') {
            // Удаляем старые события и вставляем новые
            $pdo->prepare("DELETE FROM match_events WHERE match_id = ?")->execute(array($match_id));

            $evt_types   = isset($_POST['evt_type'])   ? $_POST['evt_type']   : array();
            $evt_clubs   = isset($_POST['evt_club'])   ? $_POST['evt_club']   : array();
            $evt_players = isset($_POST['evt_player']) ? $_POST['evt_player'] : array();
            $evt_minutes = isset($_POST['evt_minute']) ? $_POST['evt_minute'] : array();
            $evt_extra   = isset($_POST['evt_extra'])  ? $_POST['evt_extra']  : array();
            $evt_related = isset($_POST['evt_related'])? $_POST['evt_related']: array();

            $ins = $pdo->prepare("
                INSERT INTO match_events (match_id, $side_col, player_id, event_type, minute, extra_minute, related_player_id, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");

            $count = count($evt_types);
            for ($i = 0; $i < $count; $i++) {
                $et = $evt_types[$i];
                $valid_types = array('goal','own_goal','assist','yellow_card','red_card','second_yellow','substitution_in','substitution_out','mvp','injury_light','injury_heavy');
                if (!in_array($et, $valid_types)) continue;

                $ins->execute(array(
                    $match_id,
                    intval($evt_clubs[$i]),
                    intval($evt_players[$i]),
                    $et,
                    ($evt_minutes[$i] !== '') ? intval($evt_minutes[$i]) : null,
                    ($evt_extra[$i] !== '')   ? intval($evt_extra[$i])   : null,
                    ($evt_related[$i] !== '') ? intval($evt_related[$i]) : null,
                ));
            }

            $pdo->prepare("UPDATE matches SET edited_by = ?, edited_at = NOW() WHERE id = ?")
                ->execute(array($admin_id, $match_id));

            pm5_match_edit_log($pdo, $match_id, $admin_id, "События обновлены ({$count} записей)");
            $message = 'События матча сохранены.';

        // ── Сохранение командной статистики ──
        } elseif ($action === 'save_stats') {
            $pdo->prepare("DELETE FROM match_stats WHERE match_id = ?")->execute(array($match_id));

            foreach (array('home', 'away') as $side) {
                $club_id    = isset($_POST[$side . '_club_id'])    ? intval($_POST[$side . '_club_id']) : 0;
                $possession = (isset($_POST[$side . '_possession']) && $_POST[$side . '_possession'] !== '') ? floatval($_POST[$side . '_possession']) : null;
                $shots      = (isset($_POST[$side . '_shots'])      && $_POST[$side . '_shots'] !== '')      ? intval($_POST[$side . '_shots'])      : null;
                $sot        = (isset($_POST[$side . '_sot'])        && $_POST[$side . '_sot'] !== '')        ? intval($_POST[$side . '_sot'])        : null;
                $corners    = (isset($_POST[$side . '_corners'])    && $_POST[$side . '_corners'] !== '')    ? intval($_POST[$side . '_corners'])    : null;
                $fouls      = (isset($_POST[$side . '_fouls'])      && $_POST[$side . '_fouls'] !== '')      ? intval($_POST[$side . '_fouls'])      : null;
                $offsides   = (isset($_POST[$side . '_offsides'])   && $_POST[$side . '_offsides'] !== '')   ? intval($_POST[$side . '_offsides'])   : null;
                $saves      = (isset($_POST[$side . '_saves'])      && $_POST[$side . '_saves'] !== '')      ? intval($_POST[$side . '_saves'])      : null;

                $ins = $pdo->prepare("
                    INSERT INTO match_stats (match_id, $side_col, possession, shots, shots_on_target, corners, fouls, offsides, saves)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $ins->execute(array($match_id, $club_id, $possession, $shots, $sot, $corners, $fouls, $offsides, $saves));
            }

            $pdo->prepare("UPDATE matches SET edited_by = ?, edited_at = NOW() WHERE id = ?")
                ->execute(array($admin_id, $match_id));

            pm5_match_edit_log($pdo, $match_id, $admin_id, 'Командная статистика обновлена');
            $message = 'Статистика сохранена.';

        // ── Удаление скриншота ──
        } elseif ($action === 'delete_screenshot') {
            $sid = isset($_POST['screenshot_id']) ? intval($_POST['screenshot_id']) : 0;
            pm5_delete_screenshot($pdo, $sid);
            pm5_match_edit_log($pdo, $match_id, $admin_id, "Скриншот #{$sid} удалён");
            $message = 'Скриншот удалён.';
        }

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// ─── Загрузка данных матча ────────────────────────────────
$stmt = $pdo->prepare("
    SELECT m.*, m.$phcol AS home_club_id, m.$pacol AS away_club_id,
           h.name AS home_name, a.name AS away_name,
           c.name AS comp_name, c.type AS comp_type, c.id AS comp_id, c.season_id AS season_id,
           cr.round_number, cr.name AS round_name,
           sub_u.username AS submitted_by_name,
           edit_u.username AS edited_by_name
    FROM matches m
    JOIN $pentity h ON h.id = m.$phcol
    JOIN $pentity a ON a.id = m.$pacol
    JOIN competitions c ON c.id = m.competition_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    LEFT JOIN users sub_u ON sub_u.id = m.submitted_by
    LEFT JOIN users edit_u ON edit_u.id = m.edited_by
    WHERE m.id = ?
");
$stmt->execute(array($match_id));
$match = $stmt->fetch();
if (!$match) die('Матч не найден.');

$comp_id = intval($match['comp_id']);

// Туры для переноса
$rounds = $pdo->prepare("SELECT id, round_number, name FROM competition_rounds WHERE competition_id = ? ORDER BY round_number");
$rounds->execute(array($comp_id));
$rounds = $rounds->fetchAll();

// События
$events = $pdo->prepare("
    SELECT me.*, me.$side_col AS side_id, p.name AS player_name, rp.name AS related_player_name, cl.name AS club_name
    FROM match_events me
    JOIN players p ON p.id = me.player_id
    LEFT JOIN players rp ON rp.id = me.related_player_id
    JOIN $pentity cl ON cl.id = me.$side_col
    WHERE me.match_id = ?
    ORDER BY me.minute IS NULL, me.minute ASC, me.id ASC
");
$events->execute(array($match_id));
$events = $events->fetchAll();

// Командная статистика
$stats = $pdo->prepare("SELECT * FROM match_stats WHERE match_id = ?");
$stats->execute(array($match_id));
$stats_rows = array();
while ($r = $stats->fetch()) $stats_rows[intval($r[$side_col])] = $r;

$home_stats = isset($stats_rows[intval($match['home_club_id'])]) ? $stats_rows[intval($match['home_club_id'])] : array();
$away_stats = isset($stats_rows[intval($match['away_club_id'])]) ? $stats_rows[intval($match['away_club_id'])] : array();

// Скриншоты
$screenshots = $pdo->prepare("SELECT * FROM match_screenshots WHERE match_id = ? ORDER BY sort_order, id");
$screenshots->execute(array($match_id));
$screenshots = $screenshots->fetchAll();

// Игроки обеих команд (для выпадающих списков событий)
if ($is_nt) {
    // Ростер сборной = заявка на сезон (national_team_squads)
    $sid = (int)$match['season_id'];
    $nt_roster = $pdo->prepare("
        SELECT p.id, p.name, p.position
        FROM national_team_squads s JOIN players p ON p.id = s.player_id
        WHERE s.national_team_id = ? AND s.season_id = ?
        ORDER BY p.position, p.name
    ");
    $nt_roster->execute(array(intval($match['home_club_id']), $sid));
    $home_players = $nt_roster->fetchAll();
    $nt_roster->execute(array(intval($match['away_club_id']), $sid));
    $away_players = $nt_roster->fetchAll();
} else {
    $home_players = $pdo->prepare("SELECT id, name, position FROM players WHERE club_id = ? ORDER BY name");
    $home_players->execute(array(intval($match['home_club_id'])));
    $home_players = $home_players->fetchAll();

    $away_players = $pdo->prepare("SELECT id, name, position FROM players WHERE club_id = ? ORDER BY name");
    $away_players->execute(array(intval($match['away_club_id'])));
    $away_players = $away_players->fetchAll();
}

$all_players = array_merge($home_players, $away_players);

// Лог изменений (4.6.6)
$log = $pdo->prepare("
    SELECT mel.*, u.username
    FROM match_edit_log mel
    LEFT JOIN users u ON u.id = mel.user_id
    WHERE mel.match_id = ?
    ORDER BY mel.created_at DESC
    LIMIT 50
");
try {
    $log->execute(array($match_id));
    $log_entries = $log->fetchAll();
} catch (Exception $e) {
    $log_entries = array();
}

// Статусы
$STATUS_LABELS = array(
    'scheduled'       => 'Запланирован',
    'played'          => 'Сыгран',
    'technical_home'  => 'ТП хозяевам',
    'technical_away'  => 'ТП гостям',
    'technical_both'  => 'Обоюдное ТП',
    'cancelled'       => 'Отменён',
);

$EVENT_LABELS = array(
    'goal'             => 'Гол',
    'own_goal'         => 'Автогол',
    'assist'           => 'Ассист',
    'yellow_card'      => 'ЖК',
    'red_card'         => 'КК',
    'second_yellow'    => '2-я ЖК',
    'substitution_in'  => 'Замена (вход)',
    'substitution_out' => 'Замена (выход)',
    'mvp'              => 'MVP',
    'injury_light'     => 'Лёгкая травма',
    'injury_heavy'     => 'Тяжёлая травма',
);

$is_tech = in_array($match['status'], array('technical_home', 'technical_away', 'technical_both'));

admin_page_start(
    'Матч #' . $match_id,
    admin_h($match['home_name']) . ' vs ' . admin_h($match['away_name']) . ' — ' . admin_h($match['comp_name'])
);
?>
<style>
.match-header { display: flex; align-items: center; justify-content: center; gap: 20px; font-size: 24px; margin: 10px 0; }
.match-header .score { font-family: 'JetBrains Mono', monospace; font-size: 32px; font-weight: bold; letter-spacing: 2px; }
.match-header .team { flex: 1; text-align: center; }
.stat-pair { display: grid; grid-template-columns: 1fr 80px 1fr; gap: 6px; margin-bottom: 6px; align-items: center; }
.stat-pair .label { text-align: center; font-size: 12px; color: #a8b9dd; text-transform: uppercase; }
.stat-pair input { text-align: center; }
.evt-row { display: grid; grid-template-columns: 140px 100px 1fr 60px 40px 1fr 30px; gap: 4px; align-items: center; margin-bottom: 4px; font-size: 13px; }
.evt-row select, .evt-row input { padding: 4px; font-size: 12px; }
.remove-evt { cursor: pointer; color: #ff6e82; border: none; background: none; font-size: 16px; }
.thumb { width: 80px; height: 60px; object-fit: cover; border-radius: 6px; border: 1px solid rgba(124,182,255,.2); }
.log-table td { font-size: 12px; padding: 4px 6px; }
.log-table .action-text { max-width: 400px; word-break: break-word; }
</style>

<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>
    <div class="actions">
        <a class="btn" href="competition_edit.php?id=<?php echo $comp_id; ?>">← К соревнованию</a>
        <a class="btn" href="competitions.php">← К списку</a>
    </div>
</section>

<!-- Шапка матча -->
<section class="panel">
    <div class="match-header">
        <div class="team"><?php echo admin_h($match['home_name']); ?></div>
        <div class="score">
            <?php if ($match['home_score'] !== null): ?>
                <?php echo intval($match['home_score']); ?> : <?php echo intval($match['away_score']); ?>
                <?php if ($match['home_pen'] !== null): ?>
                    <div style="font-size:14px; color:#a8b9dd;">(пен. <?php echo intval($match['home_pen']); ?>:<?php echo intval($match['away_pen']); ?>)</div>
                <?php endif; ?>
            <?php else: ?>
                — : —
            <?php endif; ?>
        </div>
        <div class="team"><?php echo admin_h($match['away_name']); ?></div>
    </div>
    <table>
        <tr><td style="color:#a8b9dd; width:160px;">Соревнование</td><td><?php echo admin_h($match['comp_name']); ?> (<?php echo admin_h($match['comp_type']); ?>)</td></tr>
        <tr><td style="color:#a8b9dd;">Тур</td><td><?php echo intval($match['round_number']); ?> — <?php echo admin_h($match['round_name']); ?></td></tr>
        <tr><td style="color:#a8b9dd;">Статус</td><td><strong><?php echo admin_h(isset($STATUS_LABELS[$match['status']]) ? $STATUS_LABELS[$match['status']] : $match['status']); ?></strong></td></tr>
        <tr><td style="color:#a8b9dd;">Дата игры</td><td><?php echo $match['played_date'] ? admin_h($match['played_date']) : '—'; ?></td></tr>
        <tr><td style="color:#a8b9dd;">Оформил</td><td><?php echo $match['submitted_by_name'] ? admin_h($match['submitted_by_name']) . ' (' . admin_h($match['submitted_at']) . ')' : '—'; ?></td></tr>
        <tr><td style="color:#a8b9dd;">Посл. редактирование</td><td><?php echo $match['edited_by_name'] ? admin_h($match['edited_by_name']) . ' (' . admin_h($match['edited_at']) . ')' : '—'; ?></td></tr>
    </table>
</section>

<!-- 4.6.1 Редактирование счёта -->
<section class="panel">
    <h3>Счёт и данные матча</h3>
    <form method="post">
        <input type="hidden" name="action" value="save_score">
        <div class="row">
            <div>
                <label>Голы хозяев</label>
                <input type="number" name="home_score" min="0" value="<?php echo $match['home_score'] !== null ? intval($match['home_score']) : ''; ?>" placeholder="—">
            </div>
            <div>
                <label>Голы гостей</label>
                <input type="number" name="away_score" min="0" value="<?php echo $match['away_score'] !== null ? intval($match['away_score']) : ''; ?>" placeholder="—">
            </div>
            <div>
                <label>Пен. хозяев</label>
                <input type="number" name="home_pen" min="0" value="<?php echo $match['home_pen'] !== null ? intval($match['home_pen']) : ''; ?>" placeholder="—">
            </div>
            <div>
                <label>Пен. гостей</label>
                <input type="number" name="away_pen" min="0" value="<?php echo $match['away_pen'] !== null ? intval($match['away_pen']) : ''; ?>" placeholder="—">
            </div>
        </div>
        <div class="row">
            <div>
                <label>Статус</label>
                <select name="new_status">
                    <?php foreach ($STATUS_LABELS as $k => $v): ?>
                        <option value="<?php echo $k; ?>" <?php echo $match['status'] === $k ? 'selected' : ''; ?>><?php echo admin_h($v); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Дата проведения</label>
                <input type="datetime-local" name="played_date" value="<?php echo $match['played_date'] ? admin_h(str_replace(' ', 'T', substr($match['played_date'], 0, 16))) : ''; ?>">
            </div>
            <div>
                <label><input type="checkbox" name="is_extra_time" value="1" <?php echo intval($match['is_extra_time']) ? 'checked' : ''; ?>> Доп. время</label>
            </div>
        </div>
        <div class="row">
            <div>
                <label>Видеообзор — <?php echo admin_h($match['home_name']); ?> (хозяева)</label>
                <input type="url" name="video_url_home" value="<?php echo admin_h(isset($match['video_url_home']) ? $match['video_url_home'] : ''); ?>" placeholder="https://youtube.com/...">
                <label style="margin-top:8px;">Видеообзор — <?php echo admin_h($match['away_name']); ?> (гости)</label>
                <input type="url" name="video_url_away" value="<?php echo admin_h(isset($match['video_url_away']) ? $match['video_url_away'] : ''); ?>" placeholder="https://youtube.com/...">
            </div>
            <div>
                <label>Заметки</label>
                <input type="text" name="notes" value="<?php echo admin_h(isset($match['notes']) ? $match['notes'] : ''); ?>" placeholder="Комментарий админа">
            </div>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Сохранить счёт и данные</button></div>
    </form>
</section>

<!-- 4.6.2 / 4.6.3 / 4.6.4 Быстрые действия -->
<section class="panel">
    <h3>Быстрые действия</h3>
    <div class="actions" style="flex-wrap: wrap;">
        <!-- 4.6.2 Назначить ТП -->
        <form method="post" class="inline-form" onsubmit="return confirm('Назначить тех. результат? События/статистика будут удалены.');">
            <input type="hidden" name="action" value="technical">
            <select name="tech_type" style="width:auto; display:inline-block;">
                <option value="home">Тех. победа: хозяева (<?php echo admin_h($match['home_name']); ?>)</option>
                <option value="away">Тех. победа: гости (<?php echo admin_h($match['away_name']); ?>)</option>
                <option value="both">Обоюдное ТП (оба проигрывают)</option>
            </select>
            <button class="btn" type="submit">Назначить ТП</button>
        </form>

        <!-- 4.6.3 Отмена ТП -->
        <?php if ($is_tech): ?>
        <form method="post" class="inline-form" onsubmit="return confirm('Отменить тех. результат?');">
            <input type="hidden" name="action" value="revert_technical">
            <button class="btn" type="submit">Отменить ТП</button>
        </form>
        <?php endif; ?>

        <!-- 4.6.4 Сброс результата -->
        <form method="post" class="inline-form" onsubmit="return confirm('Удалить результат полностью? Все события, статистика и составы будут удалены.');">
            <input type="hidden" name="action" value="reset">
            <button class="btn btn-danger" type="submit">Сбросить результат</button>
        </form>

        <!-- 4.6.5 Перенос -->
        <form method="post" class="inline-form">
            <input type="hidden" name="action" value="move_round">
            <select name="new_round_id" style="width:auto; display:inline-block;">
                <?php foreach ($rounds as $r): ?>
                    <option value="<?php echo intval($r['id']); ?>" <?php echo intval($r['id']) === intval($match['round_id']) ? 'selected' : ''; ?>>
                        Тур <?php echo intval($r['round_number']); ?><?php echo $r['name'] ? ' — ' . admin_h($r['name']) : ''; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button class="btn" type="submit">Перенести</button>
        </form>
    </div>
</section>

<!-- 4.6.1 События матча -->
<section class="panel">
    <h3>События матча (<?php echo count($events); ?>)</h3>
    <?php if ($events): ?>
    <table style="font-size:13px;">
        <tr><th>Мин</th><th>Тип</th><th>Клуб</th><th>Игрок</th><th>Связанный</th></tr>
        <?php foreach ($events as $ev): ?>
        <tr>
            <td>
                <?php
                if ($ev['minute'] !== null) {
                    echo intval($ev['minute']);
                    if ($ev['extra_minute']) echo '+' . intval($ev['extra_minute']);
                    echo "'";
                } else { echo '—'; }
                ?>
            </td>
            <td><?php echo admin_h(isset($EVENT_LABELS[$ev['event_type']]) ? $EVENT_LABELS[$ev['event_type']] : $ev['event_type']); ?></td>
            <td><?php echo admin_h($ev['club_name']); ?></td>
            <td><?php echo admin_h($ev['player_name']); ?></td>
            <td><?php echo $ev['related_player_name'] ? admin_h($ev['related_player_name']) : '—'; ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php else: ?>
        <div class="muted">Нет событий.</div>
    <?php endif; ?>

    <details style="margin-top:14px;">
        <summary style="cursor:pointer;">Редактировать события</summary>
        <form method="post" id="events-form" style="margin-top:10px;">
            <input type="hidden" name="action" value="save_events">
            <div class="muted" style="margin-bottom:6px;">Тип | Клуб | Игрок | Мин | +мин | Связанный игрок</div>
            <div id="events-list">
                <?php foreach ($events as $i => $ev): ?>
                <div class="evt-row">
                    <select name="evt_type[]">
                        <?php foreach ($EVENT_LABELS as $k => $v): ?>
                            <option value="<?php echo $k; ?>" <?php echo $ev['event_type'] === $k ? 'selected' : ''; ?>><?php echo $v; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="evt_club[]">
                        <option value="<?php echo intval($match['home_club_id']); ?>" <?php echo intval($ev['side_id']) === intval($match['home_club_id']) ? 'selected' : ''; ?>><?php echo admin_h($match['home_name']); ?></option>
                        <option value="<?php echo intval($match['away_club_id']); ?>" <?php echo intval($ev['side_id']) === intval($match['away_club_id']) ? 'selected' : ''; ?>><?php echo admin_h($match['away_name']); ?></option>
                    </select>
                    <select name="evt_player[]">
                        <option value="">—</option>
                        <?php foreach ($all_players as $p): ?>
                            <option value="<?php echo intval($p['id']); ?>" <?php echo intval($p['id']) === intval($ev['player_id']) ? 'selected' : ''; ?>><?php echo admin_h($p['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="evt_minute[]" min="0" max="120" value="<?php echo $ev['minute'] !== null ? intval($ev['minute']) : ''; ?>" placeholder="мин">
                    <input type="number" name="evt_extra[]" min="0" max="30" value="<?php echo $ev['extra_minute'] !== null ? intval($ev['extra_minute']) : ''; ?>" placeholder="+">
                    <select name="evt_related[]">
                        <option value="">—</option>
                        <?php foreach ($all_players as $p): ?>
                            <option value="<?php echo intval($p['id']); ?>" <?php echo ($ev['related_player_id'] && intval($p['id']) === intval($ev['related_player_id'])) ? 'selected' : ''; ?>><?php echo admin_h($p['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="remove-evt" onclick="this.parentNode.remove()">×</button>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="actions">
                <button type="button" class="btn" onclick="addEventRow()">+ Событие</button>
                <button class="btn btn-primary" type="submit">Сохранить события</button>
            </div>
        </form>
    </details>
</section>

<!-- 4.6.1 Командная статистика -->
<section class="panel">
    <h3>Командная статистика</h3>
    <form method="post">
        <input type="hidden" name="action" value="save_stats">
        <input type="hidden" name="home_club_id" value="<?php echo intval($match['home_club_id']); ?>">
        <input type="hidden" name="away_club_id" value="<?php echo intval($match['away_club_id']); ?>">

        <?php
        $stat_fields = array(
            'possession' => 'Владение, %',
            'shots'      => 'Удары',
            'sot'        => 'Удары в створ',
            'corners'    => 'Угловые',
            'fouls'      => 'Фолы',
            'offsides'   => 'Офсайды',
            'saves'      => 'Сейвы',
        );
        $db_map = array(
            'possession' => 'possession',
            'shots'      => 'shots',
            'sot'        => 'shots_on_target',
            'corners'    => 'corners',
            'fouls'      => 'fouls',
            'offsides'   => 'offsides',
            'saves'      => 'saves',
        );
        ?>

        <div style="max-width:500px; margin:0 auto;">
            <div class="stat-pair">
                <div style="text-align:center; font-weight:600;"><?php echo admin_h($match['home_name']); ?></div>
                <div></div>
                <div style="text-align:center; font-weight:600;"><?php echo admin_h($match['away_name']); ?></div>
            </div>
            <?php foreach ($stat_fields as $key => $label): ?>
            <?php $dbk = $db_map[$key]; ?>
            <div class="stat-pair">
                <input type="<?php echo $key === 'possession' ? 'number' : 'number'; ?>"
                       name="home_<?php echo $key; ?>"
                       step="<?php echo $key === 'possession' ? '0.1' : '1'; ?>"
                       min="0"
                       value="<?php echo isset($home_stats[$dbk]) && $home_stats[$dbk] !== null ? admin_h($home_stats[$dbk]) : ''; ?>"
                       placeholder="—">
                <div class="label"><?php echo admin_h($label); ?></div>
                <input type="<?php echo $key === 'possession' ? 'number' : 'number'; ?>"
                       name="away_<?php echo $key; ?>"
                       step="<?php echo $key === 'possession' ? '0.1' : '1'; ?>"
                       min="0"
                       value="<?php echo isset($away_stats[$dbk]) && $away_stats[$dbk] !== null ? admin_h($away_stats[$dbk]) : ''; ?>"
                       placeholder="—">
            </div>
            <?php endforeach; ?>
        </div>
        <div class="actions" style="justify-content:center;"><button class="btn btn-primary" type="submit">Сохранить статистику</button></div>
    </form>
</section>

<!-- Скриншоты -->
<?php if ($screenshots): ?>
<section class="panel">
    <h3>Скриншоты (<?php echo count($screenshots); ?>)</h3>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <?php foreach ($screenshots as $ss): ?>
        <div style="position:relative;">
            <img class="thumb" src="../<?php echo admin_h($ss['file_path']); ?>" alt="screenshot">
            <form method="post" class="inline-form" style="position:absolute; top:2px; right:2px;" onsubmit="return confirm('Удалить скриншот?');">
                <input type="hidden" name="action" value="delete_screenshot">
                <input type="hidden" name="screenshot_id" value="<?php echo intval($ss['id']); ?>">
                <button type="submit" style="background:rgba(180,40,50,.8); color:#fff; border:none; border-radius:4px; width:20px; height:20px; cursor:pointer; font-size:12px; line-height:1;">×</button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- 4.6.6 Лог изменений -->
<section class="panel">
    <h3>Лог изменений</h3>
    <?php if ($log_entries): ?>
    <table class="log-table">
        <tr><th>Дата</th><th>Пользователь</th><th>Действие</th></tr>
        <?php foreach ($log_entries as $le): ?>
        <tr>
            <td><?php echo admin_h($le['created_at']); ?></td>
            <td><?php echo admin_h(isset($le['username']) ? $le['username'] : '?'); ?></td>
            <td class="action-text"><?php echo admin_h($le['action_text']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php else: ?>
        <div class="muted">Изменений ещё нет.</div>
    <?php endif; ?>
</section>

<script>
function addEventRow() {
    var list = document.getElementById('events-list');
    var row = document.createElement('div');
    row.className = 'evt-row';
    row.innerHTML = ''
        + '<select name="evt_type[]">'
        + <?php echo json_encode(implode('', array_map(function($k,$v){ return "<option value=\"{$k}\">{$v}</option>"; }, array_keys($EVENT_LABELS), $EVENT_LABELS))); ?>
        + '</select>'
        + '<select name="evt_club[]">'
        + '<option value="<?php echo intval($match['home_club_id']); ?>"><?php echo admin_h($match['home_name']); ?></option>'
        + '<option value="<?php echo intval($match['away_club_id']); ?>"><?php echo admin_h($match['away_name']); ?></option>'
        + '</select>'
        + '<select name="evt_player[]"><option value="">—</option>'
        + <?php
            $opts = '';
            foreach ($all_players as $p) {
                $pid = intval($p['id']);
                $pname = admin_h($p['name']);
                $opts .= "<option value=\"{$pid}\">{$pname}</option>";
            }
            echo json_encode($opts);
        ?>
        + '</select>'
        + '<input type="number" name="evt_minute[]" min="0" max="120" placeholder="мин">'
        + '<input type="number" name="evt_extra[]" min="0" max="30" placeholder="+">'
        + '<select name="evt_related[]"><option value="">—</option>'
        + <?php echo json_encode($opts); ?>
        + '</select>'
        + '<button type="button" class="remove-evt" onclick="this.parentNode.remove()">×</button>';
    list.appendChild(row);
}
</script>

<?php admin_page_end(); ?>
