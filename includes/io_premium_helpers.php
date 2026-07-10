<?php
/**
 * Премии за ИО (исполняющего обязанности).
 * Тренер получает 1.5 млн в бюджет за каждый сыгранный матч, оформленный как ИО
 * (снапшот matches.home/away_manager_id = заместитель, а не владелец стороны).
 * Лимит: 12 млн за круг (недели 1-5 = круг 1, 6-10 = круг 2). Снимается, если у
 * тренера есть сезонное ИО-назначение (io_assignments.duration_type='season').
 * Начисляется СРАЗУ при оформлении матча; повторно не засчитывается (uk match+side).
 */

if (!defined('PM5_IO_RATE'))     define('PM5_IO_RATE', 1500000);     // 1.5 млн за матч
if (!defined('PM5_IO_CAP_KRUG')) define('PM5_IO_CAP_KRUG', 12000000); // 12 млн за круг

function pm5_io_premium_ensure_schema($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS io_premium_payments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        match_id INT NOT NULL,
        side ENUM('home','away') NOT NULL,
        user_id INT NOT NULL,        -- ИО (кому начислено)
        club_id INT NOT NULL,        -- клуб ИО (куда зачислено)
        season_id INT NOT NULL,
        krug TINYINT NOT NULL,
        amount BIGINT NOT NULL,      -- начислено, руб (0 если лимит исчерпан)
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uk_match_side (match_id, side),
        KEY idx_user_season_krug (user_id, season_id, krug),
        KEY idx_club_season (club_id, season_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

/** Круг матча по неделям сезона: недели 1-5 → 1, 6-10 → 2. */
function pm5_io_match_krug($pdo, $season_id, $row) {
    $d = !empty($row['played_date']) ? $row['played_date'] : (!empty($row['scheduled_date']) ? $row['scheduled_date'] : null);
    $date = $d ? substr($d, 0, 10) : date('Y-m-d');
    $q = $pdo->prepare("SELECT week_number FROM season_weeks
                        WHERE season_id = ? AND ? BETWEEN date_from AND date_to ORDER BY week_number LIMIT 1");
    $q->execute(array((int)$season_id, $date));
    $w = $q->fetch(PDO::FETCH_ASSOC);
    if ($w) return ((int)$w['week_number'] <= 5) ? 1 : 2;
    // запасной вариант: сравнить с концом 5-й недели
    $b = $pdo->prepare("SELECT date_to FROM season_weeks WHERE season_id = ? AND week_number = 5 LIMIT 1");
    $b->execute(array((int)$season_id));
    $br = $b->fetch(PDO::FETCH_ASSOC);
    if ($br && $date > $br['date_to']) return 2;
    return 1;
}

/** Реальный владелец стороны (user_id) — клуб по users.club_id или сборная по manager_id. */
function pm5_io_side_owner($pdo, $row, $side) {
    $ptype = ($side === 'home') ? $row['home_participant_type'] : $row['away_participant_type'];
    if ($ptype === 'national_team') {
        $nt = ($side === 'home') ? $row['home_national_team_id'] : $row['away_national_team_id'];
        if (!$nt) return 0;
        $q = $pdo->prepare("SELECT manager_id FROM national_teams WHERE id = ?");
        $q->execute(array((int)$nt));
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return ($r && $r['manager_id'] !== null) ? (int)$r['manager_id'] : 0;
    }
    $club = ($side === 'home') ? $row['home_club_id'] : $row['away_club_id'];
    if (!$club) return 0;
    $q = $pdo->prepare("SELECT id FROM users WHERE club_id = ? ORDER BY id LIMIT 1");
    $q->execute(array((int)$club));
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ? (int)$r['id'] : 0;
}

/** Есть ли у тренера сезонное ИО-назначение (снимает лимит). */
function pm5_io_has_season_assignment($pdo, $user_id, $season_id) {
    $q = $pdo->prepare("SELECT 1 FROM io_assignments
                        WHERE substitute_user_id = ? AND season_id = ?
                          AND duration_type = 'season' AND revoked_at IS NULL LIMIT 1");
    $q->execute(array((int)$user_id, (int)$season_id));
    return (bool)$q->fetch();
}

/**
 * Начислить премии ИО за матч (идемпотентно). Вызывать ПОСЛЕ коммита матча.
 * @param int $changed_by кто инициировал (для budget_history), необяз.
 */
function pm5_io_pay_match($pdo, $match_id, $changed_by = null) {
    $match_id = (int)$match_id;
    pm5_io_premium_ensure_schema($pdo);

    $m = $pdo->prepare("SELECT m.*, c.season_id FROM matches m
                        JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
    $m->execute(array($match_id));
    $row = $m->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    if ($row['status'] !== 'played') return; // технические результаты премий не дают (реальной игры не было)

    $season_id = (int)$row['season_id'];
    $krug = pm5_io_match_krug($pdo, $season_id, $row);

    foreach (array('home', 'away') as $side) {
        $mgr = ($side === 'home') ? $row['home_manager_id'] : $row['away_manager_id'];
        $mgr = ($mgr !== null) ? (int)$mgr : 0;
        if ($mgr <= 0) continue;

        $owner = pm5_io_side_owner($pdo, $row, $side);
        if ($owner === $mgr) continue; // свой матч, не ИО

        $chk = $pdo->prepare("SELECT 1 FROM io_premium_payments WHERE match_id = ? AND side = ?");
        $chk->execute(array($match_id, $side));
        if ($chk->fetch()) continue; // уже обработан

        $cu = $pdo->prepare("SELECT club_id FROM users WHERE id = ?");
        $cu->execute(array($mgr));
        $crow = $cu->fetch(PDO::FETCH_ASSOC);
        $club_id = ($crow && $crow['club_id'] !== null) ? (int)$crow['club_id'] : 0;
        if ($club_id <= 0) continue; // некуда начислять

        $amount = PM5_IO_RATE;
        if (!pm5_io_has_season_assignment($pdo, $mgr, $season_id)) {
            $sumq = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM io_premium_payments
                                   WHERE user_id = ? AND season_id = ? AND krug = ?");
            $sumq->execute(array($mgr, $season_id, $krug));
            $paid = (int)$sumq->fetchColumn();
            $remaining = PM5_IO_CAP_KRUG - $paid;
            if ($remaining <= 0) $amount = 0;
            elseif ($remaining < PM5_IO_RATE) $amount = $remaining;
        }

        // запись платежа (даже amount=0 — чтобы не переобрабатывать матч)
        $pdo->prepare("INSERT INTO io_premium_payments
            (match_id, side, user_id, club_id, season_id, krug, amount, created_at)
            VALUES (?,?,?,?,?,?,?,NOW())")
            ->execute(array($match_id, $side, $mgr, $club_id, $season_id, $krug, $amount));

        if ($amount > 0) {
            $bq = $pdo->prepare("SELECT budget FROM clubs WHERE id = ?");
            $bq->execute(array($club_id));
            $brow = $bq->fetch(PDO::FETCH_ASSOC);
            if ($brow) {
                $old = (int)$brow['budget']; $new = $old + (int)$amount;
                $pdo->prepare("UPDATE clubs SET budget = ? WHERE id = ?")->execute(array($new, $club_id));
                $by = ($changed_by !== null) ? (int)$changed_by : $mgr;
                $pdo->prepare("INSERT INTO budget_history
                    (club_id, old_budget, new_budget, changed_by, changed_at, reason, reference_type, reference_id)
                    VALUES (?,?,?,?,NOW(),?,?,?)")
                    ->execute(array($club_id, $old, $new, $by, 'Премия ИО за матч #' . $match_id, 'io_premium', $match_id));
            }
        }
    }
}

/**
 * Добор премий ИО за все сыгранные матчи сезона (для уже сыгранных до внедрения хука).
 * Идемпотентно (uk match+side). Матчи в хронологическом порядке — для корректного лимита круга.
 * @return int обработано матчей
 */
function pm5_io_pay_season($pdo, $season_id, $changed_by = null) {
    pm5_io_premium_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT m.id FROM matches m JOIN competitions c ON c.id = m.competition_id
                        WHERE c.season_id = ? AND m.status = 'played'
                        ORDER BY m.played_date IS NULL, m.played_date, m.id");
    $q->execute(array((int)$season_id));
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $mid) pm5_io_pay_match($pdo, (int)$mid, $changed_by);
    pm5_io_pay_assignments($pdo, $season_id, $changed_by); // ИО по назначениям (матчи до даты назначения)
    return count($ids);
}

/**
 * Премии ИО по НАЗНАЧЕНИЯМ (io_assignments): закрывает пропуски, когда матч подопечного
 * сыгран/оформлен ДО создания назначения (снапшот тогда на владельце).
 *   season            — весь сезон в этом контексте (без лимита, без даты);
 *   week/2weeks/legs  — матчи в пределах окна [valid_from..valid_until] (с лимитом круга);
 *   match             — конкретный матч.
 * Идемпотентно (uk match+side). Контекст → категория: championship→Чемпионат, ec→ЕК, national_team→ЧМ.
 */
function pm5_io_pay_assignments($pdo, $season_id, $changed_by = null) {
    pm5_io_premium_ensure_schema($pdo);
    $season_id = (int)$season_id;
    $cat_map = array('championship'=>'Чемпионат', 'ec'=>'ЕК', 'national_team'=>'ЧМ');

    // Поддержка цели-клуба без тренера (target_club_id) — колонка добавляется
    // pm5_io_ensure_schema; детектим её наличие, чтобы не падать на старой схеме.
    $has_tc = false;
    try { $pdo->query("SELECT target_club_id FROM io_assignments LIMIT 0"); $has_tc = true; } catch (Exception $e) {}
    $cols = "substitute_user_id, target_user_id, context, duration_type, match_id, valid_from, valid_until"
          . ($has_tc ? ", target_club_id" : "");
    $aq = $pdo->prepare("SELECT $cols FROM io_assignments WHERE revoked_at IS NULL AND season_id = ?");
    $aq->execute(array($season_id));
    foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $ctx = $a['context']; if (!isset($cat_map[$ctx])) continue;
        $cat = $cat_map[$ctx];
        $sub = (int)$a['substitute_user_id']; $target = (int)$a['target_user_id'];
        $tcid = ($has_tc && !empty($a['target_club_id'])) ? (int)$a['target_club_id'] : 0;
        $sub_club = (int)$pdo->query("SELECT club_id FROM users WHERE id = $sub")->fetchColumn();
        if ($sub_club <= 0) continue;

        if ($ctx === 'national_team') {
            $ent = (int)$pdo->query("SELECT id FROM national_teams WHERE manager_id = $target")->fetchColumn();
            $hc = 'home_national_team_id'; $ac = 'away_national_team_id';
        } else {
            // Клуб-цель: напрямую target_club_id (клуб без тренера) либо клуб target_user'а.
            $ent = $tcid ?: (int)$pdo->query("SELECT club_id FROM users WHERE id = $target")->fetchColumn();
            $hc = 'home_club_id'; $ac = 'away_club_id';
        }
        if ($ent <= 0) continue;

        // Платим ТОЛЬКО за сторону, которую реально вёл (сыграл) заместитель:
        // снапшот home/away_manager_id = $sub. Снапшот ставится в ИО, если на момент
        // оформления назначение покрывало дату матча (pm5_io_acting_managers) —
        // НЕЗАВИСИМО от того, кто внёс результат (ИО или соперник). Матчи, сыгранные
        // ДО назначения, вёл прежний тренер (снапшот = он) — за них ИО не платится.
        $sql = "SELECT m.id, m.played_date, m.scheduled_date, (m.$hc = ?) AS is_home
                FROM matches m JOIN competitions c ON c.id = m.competition_id
                WHERE c.season_id = ? AND c.category = ?
                  AND m.status = 'played'
                  AND ((m.$hc = ? AND m.home_manager_id = ?) OR (m.$ac = ? AND m.away_manager_id = ?))";
        $params = array($ent, $season_id, $cat, $ent, $sub, $ent, $sub);
        $dur = $a['duration_type'];
        if ($dur === 'match' && $a['match_id']) {
            $sql .= " AND m.id = ?"; $params[] = (int)$a['match_id'];
        } else {
            // Окно действия ИО: матч должен быть сыгран в период [valid_from..valid_until]
            // (для 'season' верхней границы нет). Так платим именно тому ИО, который
            // действовал на дату матча — у клуба за сезон могут быть разные ИО.
            if ($a['valid_from'] !== null) {
                $sql .= " AND COALESCE(m.played_date, m.scheduled_date) >= ?";
                $params[] = $a['valid_from'];
            }
            if ($a['valid_until'] !== null) {
                $sql .= " AND COALESCE(m.played_date, m.scheduled_date) <= ?";
                $params[] = $a['valid_until'];
            }
        }

        $mq = $pdo->prepare($sql); $mq->execute($params);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $mid = (int)$m['id']; $side = $m['is_home'] ? 'home' : 'away';
            $chk = $pdo->prepare("SELECT 1 FROM io_premium_payments WHERE match_id = ? AND side = ?");
            $chk->execute(array($mid, $side));
            if ($chk->fetch()) continue; // уже учтено

            $krug = pm5_io_match_krug($pdo, $season_id, $m);
            $amount = PM5_IO_RATE;
            if ($dur !== 'season') { // несезонные — с лимитом круга
                $sumq = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM io_premium_payments WHERE user_id = ? AND season_id = ? AND krug = ?");
                $sumq->execute(array($sub, $season_id, $krug));
                $rem = PM5_IO_CAP_KRUG - (int)$sumq->fetchColumn();
                if ($rem <= 0) $amount = 0; elseif ($rem < PM5_IO_RATE) $amount = $rem;
            }
            $pdo->prepare("INSERT INTO io_premium_payments (match_id, side, user_id, club_id, season_id, krug, amount, created_at)
                           VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute(array($mid, $side, $sub, $sub_club, $season_id, $krug, $amount));
            $by = ($changed_by !== null) ? (int)$changed_by : $sub;
            pm5_premium_credit($pdo, $sub_club, $amount, $by, 'Премия ИО (назначение), матч #' . $mid, 'io_premium', $mid);
        }
    }
}

/** Сумма начисленных премий ИО по клубам за сезон (руб). @return array club_id => amount */
function pm5_io_paid_by_club($pdo, $season_id) {
    $out = array();
    try {
        $q = $pdo->prepare("SELECT club_id, COALESCE(SUM(amount),0) AS s FROM io_premium_payments
                            WHERE season_id = ? GROUP BY club_id");
        $q->execute(array((int)$season_id));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['club_id']] = (int)$r['s'];
    } catch (Exception $e) {}
    return $out;
}

/* ---------- Премии за видеообзоры ---------- */

if (!defined('PM5_VIDEO_RATE'))     define('PM5_VIDEO_RATE', 1500000);      // 1.5 млн за матч
if (!defined('PM5_VIDEO_CAP_KRUG')) define('PM5_VIDEO_CAP_KRUG', 15000000); // 15 млн за круг

function pm5_video_premium_ensure_schema($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS video_premium_payments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        match_id INT NOT NULL,
        side ENUM('home','away') NOT NULL,
        user_id INT NOT NULL,        -- тренер, оформивший сторону (кому начислено)
        club_id INT NOT NULL,        -- клуб получателя
        season_id INT NOT NULL,
        krug TINYINT NOT NULL,
        amount BIGINT NOT NULL,      -- начислено, руб (0 если лимит круга исчерпан)
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uk_match_side (match_id, side),
        KEY idx_user_season_krug (user_id, season_id, krug),
        KEY idx_club_season (club_id, season_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

/** Зачислить сумму в бюджет клуба + запись в budget_history. */
function pm5_premium_credit($pdo, $club_id, $amount, $by, $reason, $ref_type, $ref_id) {
    $amount = (int)$amount;
    if ($amount <= 0) return;
    $bq = $pdo->prepare("SELECT budget FROM clubs WHERE id = ?");
    $bq->execute(array((int)$club_id));
    $brow = $bq->fetch(PDO::FETCH_ASSOC);
    if (!$brow) return;
    $old = (int)$brow['budget']; $new = $old + $amount;
    $pdo->prepare("UPDATE clubs SET budget = ? WHERE id = ?")->execute(array($new, (int)$club_id));
    $pdo->prepare("INSERT INTO budget_history
        (club_id, old_budget, new_budget, changed_by, changed_at, reason, reference_type, reference_id)
        VALUES (?,?,?,?,NOW(),?,?,?)")
        ->execute(array((int)$club_id, $old, $new, (int)$by, $reason, $ref_type, (int)$ref_id));
}

/**
 * Начислить премии за видеообзоры за матч (идемпотентно). Вызывать ПОСЛЕ коммита.
 * Сторона с прикреплённым видео → 1.5 млн клубу тренера, оформившего сторону
 * (при ИО — клубу заместителя). Лимит 15 млн/круг.
 */
function pm5_video_pay_match($pdo, $match_id, $changed_by = null) {
    $match_id = (int)$match_id;
    pm5_video_premium_ensure_schema($pdo);

    $m = $pdo->prepare("SELECT m.*, c.season_id FROM matches m
                        JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
    $m->execute(array($match_id));
    $row = $m->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    if ($row['status'] !== 'played') return; // технические результаты премий не дают (реальной игры не было)

    $season_id = (int)$row['season_id'];
    $krug = pm5_io_match_krug($pdo, $season_id, $row);

    foreach (array('home', 'away') as $side) {
        $video = ($side === 'home') ? $row['video_url_home'] : $row['video_url_away'];
        if ($video === null || trim($video) === '') continue;

        $mgr = ($side === 'home') ? $row['home_manager_id'] : $row['away_manager_id'];
        $mgr = ($mgr !== null) ? (int)$mgr : 0;
        if ($mgr <= 0) continue;

        // взаимоисключение: если тренер получает премию за трансляцию этого матча — видео не платим
        try {
            $bx = $pdo->prepare("SELECT 1 FROM broadcast_premium_payments bp JOIN broadcasts b ON b.id = bp.broadcast_id
                                 WHERE b.match_id = ? AND bp.user_id = ? LIMIT 1");
            $bx->execute(array($match_id, $mgr));
            if ($bx->fetch()) continue;
        } catch (Exception $e) {}

        $cu = $pdo->prepare("SELECT club_id FROM users WHERE id = ?");
        $cu->execute(array($mgr));
        $crow = $cu->fetch(PDO::FETCH_ASSOC);
        $club_id = ($crow && $crow['club_id'] !== null) ? (int)$crow['club_id'] : 0;
        if ($club_id <= 0) continue;

        $chk = $pdo->prepare("SELECT 1 FROM video_premium_payments WHERE match_id = ? AND side = ?");
        $chk->execute(array($match_id, $side));
        if ($chk->fetch()) continue;

        $sumq = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM video_premium_payments
                               WHERE user_id = ? AND season_id = ? AND krug = ?");
        $sumq->execute(array($mgr, $season_id, $krug));
        $paid = (int)$sumq->fetchColumn();
        $remaining = PM5_VIDEO_CAP_KRUG - $paid;
        $amount = PM5_VIDEO_RATE;
        if ($remaining <= 0) $amount = 0;
        elseif ($remaining < PM5_VIDEO_RATE) $amount = $remaining;

        $pdo->prepare("INSERT INTO video_premium_payments
            (match_id, side, user_id, club_id, season_id, krug, amount, created_at)
            VALUES (?,?,?,?,?,?,?,NOW())")
            ->execute(array($match_id, $side, $mgr, $club_id, $season_id, $krug, $amount));

        $by = ($changed_by !== null) ? (int)$changed_by : $mgr;
        pm5_premium_credit($pdo, $club_id, $amount, $by, 'Премия за видеообзор, матч #' . $match_id, 'video_premium', $match_id);
    }
}

/** Сумма начисленных премий за видео по клубам за сезон (руб). */
function pm5_video_paid_by_club($pdo, $season_id) {
    $out = array();
    try {
        $q = $pdo->prepare("SELECT club_id, COALESCE(SUM(amount),0) AS s FROM video_premium_payments
                            WHERE season_id = ? GROUP BY club_id");
        $q->execute(array((int)$season_id));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['club_id']] = (int)$r['s'];
    } catch (Exception $e) {}
    return $out;
}

/** Добор премий за видео за все сыгранные матчи сезона (идемпотентно). @return int матчей */
function pm5_video_pay_season($pdo, $season_id, $changed_by = null) {
    pm5_video_premium_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT m.id FROM matches m JOIN competitions c ON c.id = m.competition_id
                        WHERE c.season_id = ? AND m.status = 'played'
                        ORDER BY m.played_date IS NULL, m.played_date, m.id");
    $q->execute(array((int)$season_id));
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $mid) pm5_video_pay_match($pdo, (int)$mid, $changed_by);
    return count($ids);
}

/**
 * Начислить премии ИО + видео за ОДИН матч (идемпотентно). Единая точка входа для
 * всех путей оформления (match_submit, admin/match_edit, cron). Потоки независимы:
 * сбой одного не блокирует другой, ошибки логируются (а не глотаются молча).
 */
function pm5_match_premiums_pay_match($pdo, $match_id, $changed_by = null) {
    try { pm5_io_pay_match($pdo, $match_id, $changed_by); }
    catch (Exception $e) { error_log('pm5_io_pay_match #' . (int)$match_id . ': ' . $e->getMessage()); }
    try { pm5_video_pay_match($pdo, $match_id, $changed_by); }
    catch (Exception $e) { error_log('pm5_video_pay_match #' . (int)$match_id . ': ' . $e->getMessage()); }
}

/** Добор премий ИО и видео за все сыгранные матчи сезона (идемпотентно). @return int матчей */
function pm5_match_premiums_pay_season($pdo, $season_id, $changed_by = null) {
    pm5_io_premium_ensure_schema($pdo);
    pm5_video_premium_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT m.id FROM matches m JOIN competitions c ON c.id = m.competition_id
                        WHERE c.season_id = ? AND m.status = 'played'
                        ORDER BY m.played_date IS NULL, m.played_date, m.id");
    $q->execute(array((int)$season_id));
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $mid) {
        pm5_match_premiums_pay_match($pdo, (int)$mid, $changed_by);
    }
    // ИО по назначениям (матчи, сыгранные ДО создания назначения).
    try { pm5_io_pay_assignments($pdo, (int)$season_id, $changed_by); }
    catch (Exception $e) { error_log('pm5_io_pay_assignments season ' . (int)$season_id . ': ' . $e->getMessage()); }
    return count($ids);
}
