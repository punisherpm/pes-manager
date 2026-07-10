<?php
/**
 * Система ИО (исполняющих обязанности).
 *
 * Модератор назначает тренера-заместителя (ИО) на матчи другого тренера.
 * Контексты замены и правила пригодности:
 *   - championship — заменять может тренер ИЗ ДРУГОГО чемпионата (другая лига).
 *   - ec           — той же лиги, но не из ЛЧ (т.е. ЛЕ или вне ЕК).
 *   - national_team — тренер, у которого нет сборной.
 * Правила enforce-ятся мягко (предупреждение, не блок) — см. assign_io.php.
 *
 * Деление ЕК на ЛЧ/ЛЕ — через competitions.ec_tier (ucl/uel/none).
 * Категория соревнования (competitions.category): 'Чемпионат' / 'ЕК' / 'ЧМ' /
 * 'Кубок лиги' / ... — домашние кубки ИО не покрывает.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * Идемпотентно досоздаёт схему ИО (колонка ec_tier + таблица io_assignments).
 * Вызывается из публичных функций — работает даже до прогона SQL-миграций.
 */
function pm5_io_ensure_schema($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;

    if (!pm5_has_column($pdo, 'competitions', 'ec_tier')) {
        try {
            $pdo->exec("ALTER TABLE competitions ADD COLUMN ec_tier ENUM('none','ucl','uel') NOT NULL DEFAULT 'none'");
        } catch (Exception $e) { /* нет прав ALTER — оставляем как есть */ }
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS io_assignments (
              id INT NOT NULL AUTO_INCREMENT,
              substitute_user_id INT NOT NULL,
              target_user_id INT NOT NULL,
              context ENUM('championship','ec','national_team') NOT NULL,
              season_id INT NOT NULL,
              duration_type ENUM('match','week','2weeks','3weeks','first_leg','second_leg','season') NOT NULL,
              match_id INT NULL,
              valid_from DATETIME NULL,
              valid_until DATETIME NULL,
              created_by INT NOT NULL,
              created_at DATETIME NOT NULL,
              revoked_by INT NULL,
              revoked_at DATETIME NULL,
              PRIMARY KEY (id),
              KEY idx_io_sub (substitute_user_id),
              KEY idx_io_target (target_user_id),
              KEY idx_io_context (context),
              KEY idx_io_season (season_id),
              KEY idx_io_match (match_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
        ");
    } catch (Exception $e) { /* таблица уже есть или нет прав */ }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS io_requests (
              id INT NOT NULL AUTO_INCREMENT,
              requester_user_id INT NOT NULL,
              context ENUM('championship','ec','national_team') NOT NULL,
              season_id INT NOT NULL,
              duration_type ENUM('match','week','2weeks','3weeks','first_leg','second_leg','season') NOT NULL,
              match_id INT NULL,
              target_substitute_user_id INT NULL,
              comment VARCHAR(500) NULL,
              status ENUM('open','fulfilled','cancelled','declined','expired') NOT NULL DEFAULT 'open',
              fulfilled_by_user_id INT NULL,
              fulfilled_assignment_id INT NULL,
              created_at DATETIME NOT NULL,
              resolved_at DATETIME NULL,
              PRIMARY KEY (id),
              KEY idx_ior_requester (requester_user_id),
              KEY idx_ior_target (target_substitute_user_id),
              KEY idx_ior_status (status),
              KEY idx_ior_season (season_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
        ");
    } catch (Exception $e) { /* таблица уже есть или нет прав */ }

    // Персональное «скрытие» запроса в всплывающем окне: попап показывается
    // один раз — после принятия/отклонения/закрытия запись сюда и больше не
    // всплывает у этого пользователя.
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS io_request_dismissals (
              request_id INT NOT NULL,
              user_id INT NOT NULL,
              created_at DATETIME NOT NULL,
              PRIMARY KEY (request_id, user_id),
              KEY idx_iord_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci
        ");
    } catch (Exception $e) { /* таблица уже есть или нет прав */ }

    // Миграция: ИО для клуба БЕЗ тренера. Цель назначения/запроса может быть
    // клубом (target_club_id), а не пользователем — тогда target_user_id /
    // requester_user_id пусты. Добавляем колонки и ослабляем NOT NULL.
    foreach (array('io_assignments', 'io_requests') as $_iot) {
        if (!pm5_has_column($pdo, $_iot, 'target_club_id')) {
            try { $pdo->exec("ALTER TABLE $_iot ADD COLUMN target_club_id INT NULL"); } catch (Exception $e) {}
        }
    }
    if (!pm5_has_column($pdo, 'io_requests', 'created_by')) {
        try { $pdo->exec("ALTER TABLE io_requests ADD COLUMN created_by INT NULL"); } catch (Exception $e) {}
    }
    // Ослабляем NOT NULL только если колонка ещё NOT NULL — иначе не гоняем
    // тяжёлый ALTER на каждом запросе (ensure_schema вызывается повсюду).
    $_io_is_notnull = function ($pdo, $table, $col) {
        try {
            $st = $pdo->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute(array($table, $col));
            return ($st->fetchColumn() === 'NO');
        } catch (Exception $e) { return false; }
    };
    if ($_io_is_notnull($pdo, 'io_assignments', 'target_user_id')) {
        try { $pdo->exec("ALTER TABLE io_assignments MODIFY target_user_id INT NULL"); } catch (Exception $e) {}
    }
    if ($_io_is_notnull($pdo, 'io_requests', 'requester_user_id')) {
        try { $pdo->exec("ALTER TABLE io_requests MODIFY requester_user_id INT NULL"); } catch (Exception $e) {}
    }
}

/** Клуб по id: array('id','league_id','name') или false. */
function pm5_io_club_by_id($pdo, $club_id) {
    $club_id = (int)$club_id;
    if ($club_id <= 0) return false;
    try {
        $st = $pdo->prepare("SELECT id, league_id, name FROM clubs WHERE id = ?");
        $st->execute(array($club_id));
        $r = $st->fetch();
        return $r ? $r : false;
    } catch (Exception $e) { return false; }
}

/**
 * Клуб-цель строки назначения/запроса: по target_club_id (клуб без тренера),
 * иначе клуб target_user'а. Возвращает array('id','league_id'[,'name']) или false.
 */
function pm5_io_row_club($pdo, $row) {
    if (!empty($row['target_club_id'])) return pm5_io_club_by_id($pdo, (int)$row['target_club_id']);
    $uid = isset($row['target_user_id']) ? (int)$row['target_user_id'] : 0;
    return $uid > 0 ? pm5_io_user_club($pdo, $uid) : false;
}

/** Клубы БЕЗ тренера (нет ни одного users.club_id == c.id) — для админ/модер-форм. */
function pm5_io_clubs_without_managers($pdo) {
    pm5_io_ensure_schema($pdo);
    try {
        return $pdo->query("
            SELECT c.id AS club_id, c.name AS club_name, c.league_id
            FROM clubs c LEFT JOIN users u ON u.club_id = c.id
            WHERE u.id IS NULL ORDER BY c.name
        ")->fetchAll();
    } catch (Exception $e) { return array(); }
}

/** id активного сезона (0, если нет). */
function pm5_io_active_season_id($pdo) {
    static $sid = null;
    if ($sid !== null) return $sid;
    try {
        $sid = (int)$pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn();
    } catch (Exception $e) { $sid = 0; }
    return $sid;
}

/**
 * Клуб тренера: array('id','league_id') или false.
 * Источник истины — users.club_id (как в оформлении матчей). Фоллбэк —
 * clubs.manager_id, на случай рассинхрона данных.
 */
function pm5_io_user_club($pdo, $uid) {
    static $cache = array();
    $uid = (int)$uid;
    if (isset($cache[$uid])) return $cache[$uid];
    $st = $pdo->prepare("SELECT c.id, c.league_id FROM users u JOIN clubs c ON c.id = u.club_id WHERE u.id = ? LIMIT 1");
    $st->execute(array($uid));
    $row = $st->fetch();
    if (!$row) {
        $st = $pdo->prepare("SELECT id, league_id FROM clubs WHERE manager_id = ? LIMIT 1");
        $st->execute(array($uid));
        $row = $st->fetch();
    }
    $cache[$uid] = $row;
    return $cache[$uid];
}

/** Сборная тренера: array('id','name') или false. */
function pm5_io_user_nt($pdo, $uid) {
    static $cache = array();
    $uid = (int)$uid;
    if (isset($cache[$uid])) return $cache[$uid];
    try {
        $st = $pdo->prepare("SELECT id, name FROM national_teams WHERE manager_id = ? LIMIT 1");
        $st->execute(array($uid));
        $cache[$uid] = $st->fetch();
    } catch (Exception $e) { $cache[$uid] = false; }
    return $cache[$uid];
}

/** Ярус ЕК тренера в сезоне: 'ucl' / 'uel' / 'none'. */
function pm5_io_user_ec_tier($pdo, $uid, $season_id) {
    pm5_io_ensure_schema($pdo);
    $club = pm5_io_user_club($pdo, $uid);
    if (!$club) return 'none';
    try {
        $st = $pdo->prepare("
            SELECT c.ec_tier
            FROM competition_participants cp
            JOIN competitions c ON c.id = cp.competition_id
            WHERE cp.club_id = ? AND c.season_id = ? AND c.category = 'ЕК'
            ORDER BY FIELD(c.ec_tier,'ucl','uel','none')
            LIMIT 1
        ");
        $st->execute(array((int)$club['id'], (int)$season_id));
        $t = $st->fetchColumn();
    } catch (Exception $e) { $t = false; }
    return ($t === 'ucl' || $t === 'uel') ? $t : 'none';
}

/**
 * Соревнование замещаемого тренера в данном контексте (id или 0).
 * championship → category 'Чемпионат', ec → 'ЕК', national_team → 'ЧМ'.
 */
function pm5_io_target_competition($pdo, $context, $target_id, $season_id, $target_club_id = 0) {
    if ($context === 'national_team') {
        $nt = pm5_io_user_nt($pdo, $target_id);
        if (!$nt) return 0;
        try {
            $st = $pdo->prepare("
                SELECT c.id FROM competition_participants cp
                JOIN competitions c ON c.id = cp.competition_id
                WHERE cp.national_team_id = ? AND c.season_id = ?
                  AND (c.category = 'ЧМ' OR c.participant_type = 'national_team') LIMIT 1
            ");
            $st->execute(array((int)$nt['id'], (int)$season_id));
            return (int)$st->fetchColumn();
        } catch (Exception $e) { return 0; }
    }
    pm5_io_ensure_schema($pdo);
    $club = ($target_club_id > 0) ? pm5_io_club_by_id($pdo, $target_club_id) : pm5_io_user_club($pdo, $target_id);
    if (!$club) return 0;
    // Предпочитаем явную категорию, но если она не проставлена — определяем по
    // типу соревнования (league = чемпионат) или ярусу ЕК.
    $cond = ($context === 'championship')
        ? "(c.category = 'Чемпионат' OR c.type = 'league')"
        : "(c.category = 'ЕК' OR c.ec_tier IN ('ucl','uel'))";
    $order = ($context === 'championship') ? "(c.category = 'Чемпионат')" : "(c.category = 'ЕК')";
    try {
        $st = $pdo->prepare("
            SELECT c.id FROM competition_participants cp
            JOIN competitions c ON c.id = cp.competition_id
            WHERE cp.club_id = ? AND c.season_id = ? AND $cond
            ORDER BY $order DESC LIMIT 1
        ");
        $st->execute(array((int)$club['id'], (int)$season_id));
        return (int)$st->fetchColumn();
    } catch (Exception $e) { return 0; }
}

/**
 * Проверка пригодности кандидата на роль ИО (мягкая, для подсказок).
 * Возвращает array(bool $ok, string $reason).
 */
function pm5_io_eligibility($pdo, $context, $target_id, $cand_id, $season_id, $target_club_id = 0) {
    $target_id = (int)$target_id; $cand_id = (int)$cand_id;
    if ($target_id > 0 && $cand_id === $target_id) return array(false, 'Это тот же тренер');
    // Цель — клуб без тренера (target_club_id) или клуб замещаемого тренера.
    $tc = ($target_club_id > 0) ? pm5_io_club_by_id($pdo, $target_club_id) : pm5_io_user_club($pdo, $target_id);

    if ($context === 'championship') {
        $cc = pm5_io_user_club($pdo, $cand_id);
        if (!$cc) return array(false, 'Без клуба — не играет в чемпионате');
        if ($tc && (int)$cc['league_id'] === (int)$tc['league_id']) {
            return array(false, 'Из того же чемпионата');
        }
        return array(true, '');
    }

    if ($context === 'ec') {
        $cc = pm5_io_user_club($pdo, $cand_id);
        if (!$cc) return array(false, 'Без клуба');
        if ($tc && (int)$cc['league_id'] !== (int)$tc['league_id']) {
            return array(false, 'Из другой лиги (для ЕК нужна та же лига)');
        }
        if (pm5_io_user_ec_tier($pdo, $cand_id, $season_id) === 'ucl') {
            return array(false, 'Играет в ЛЧ');
        }
        return array(true, '');
    }

    if ($context === 'national_team') {
        if (pm5_io_user_nt($pdo, $cand_id)) return array(false, 'У кандидата есть сборная');
        return array(true, '');
    }

    return array(true, '');
}

/** Окно недель из season_weeks: [from, to] на $n недель от текущей/ближайшей. */
function pm5_io_week_window($pdo, $season_id, $n) {
    try {
        $st = $pdo->prepare("SELECT week_number, date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number");
        $st->execute(array((int)$season_id));
        $weeks = $st->fetchAll();
    } catch (Exception $e) { return null; }
    if (!$weeks) return null;
    $today = date('Y-m-d');
    $start = null;
    foreach ($weeks as $i => $w) {
        if ($today <= $w['date_to']) { $start = $i; break; }
    }
    if ($start === null) return null;
    $end = min($start + $n - 1, count($weeks) - 1);
    return array($weeks[$start]['date_from'] . ' 00:00:00', $weeks[$end]['date_to'] . ' 23:59:59');
}

/** Окно круга (first_leg/second_leg) по турам соревнования замещаемого. */
function pm5_io_leg_window($pdo, $context, $target_id, $season_id, $which, $target_club_id = 0) {
    $comp_id = pm5_io_target_competition($pdo, $context, $target_id, $season_id, $target_club_id);
    if (!$comp_id) return null;
    $opens_sel = pm5_has_column($pdo, 'competition_rounds', 'opens_at') ? 'opens_at' : 'NULL AS opens_at';
    try {
        $st = $pdo->prepare("SELECT round_number, $opens_sel, deadline FROM competition_rounds WHERE competition_id = ? ORDER BY round_number");
        $st->execute(array($comp_id));
        $rounds = $st->fetchAll();
    } catch (Exception $e) { return null; }
    if (!$rounds) return null;
    $half = (int)ceil(count($rounds) / 2);
    $sel = ($which === 'first_leg') ? array_slice($rounds, 0, $half) : array_slice($rounds, $half);
    if (!$sel) return null;
    $froms = array(); $tos = array();
    foreach ($sel as $r) {
        if (!empty($r['opens_at'])) $froms[] = $r['opens_at'];
        if (!empty($r['deadline'])) $tos[] = $r['deadline'];
    }
    $from = $froms ? min($froms) : date('Y-m-d H:i:s');
    $to   = $tos ? max($tos) : null;
    return array($from, $to);
}

/**
 * Вычисляет окно [valid_from, valid_until] по типу срока.
 * Для 'match' окно не важно (покрытие пинится match_id).
 */
function pm5_io_compute_window($pdo, $duration_type, $context, $target_id, $season_id, $target_club_id = 0) {
    $now = date('Y-m-d H:i:s');
    switch ($duration_type) {
        case 'match':
        case 'season':
            return array($now, null);
        case 'week':
        case '2weeks':
        case '3weeks':
            $n = ($duration_type === 'week') ? 1 : (($duration_type === '2weeks') ? 2 : 3);
            $w = pm5_io_week_window($pdo, $season_id, $n);
            if ($w) return $w;
            return array($now, date('Y-m-d H:i:s', strtotime("+" . ($n * 7) . " days")));
        case 'first_leg':
        case 'second_leg':
            $w = pm5_io_leg_window($pdo, $context, $target_id, $season_id, $duration_type, $target_club_id);
            if ($w) return $w;
            return array($now, null);
    }
    return array($now, null);
}

/** Сторона матча (home/away/null), которую покрывает назначение для замещаемого. */
function pm5_io_match_side_for_target($pdo, $assignment, $m, $ctx) {
    if ($ctx === 'national_team') {
        $nt = pm5_io_user_nt($pdo, (int)$assignment['target_user_id']);
        if (!$nt) return null;
        if ((int)$m['home_national_team_id'] === (int)$nt['id']) return 'home';
        if ((int)$m['away_national_team_id'] === (int)$nt['id']) return 'away';
        return null;
    }
    $club = pm5_io_row_club($pdo, $assignment); // target_club_id (клуб без тренера) или клуб target_user
    if (!$club) return null;
    if ((int)$m['home_club_id'] === (int)$club['id']) return 'home';
    if ((int)$m['away_club_id'] === (int)$club['id']) return 'away';
    return null;
}

/**
 * Контекст ИО по соревнованию. Предпочитает явную категорию, но если она не
 * проставлена — определяет по типу/типу участника/ярусу ЕК. Возвращает
 * 'championship'/'ec'/'national_team' или null (домашние кубки — замен нет).
 */
function pm5_io_comp_context($category, $type, $participant_type, $ec_tier) {
    if ($participant_type === 'national_team' || $category === 'ЧМ') return 'national_team';
    if ($category === 'ЕК' || $ec_tier === 'ucl' || $ec_tier === 'uel') return 'ec';
    // Домашние кубки исключаем явно, даже если category пуста.
    if (in_array($category, array('Кубок лиги', 'Кубок', 'Суперкубок'), true)) return null;
    if ($category === 'Чемпионат' || $type === 'league') return 'championship';
    return null;
}

/** Совместимость: контекст только по категории. */
function pm5_io_category_to_context($category) {
    return pm5_io_comp_context($category, null, null, 'none');
}

/**
 * Загружает матч с полями соревнования и определяет контекст ИО.
 * Возвращает array('m'=>..., 'ctx'=>..., 'mdate_access'=>..., 'mdate_play'=>...) или null.
 *   mdate_access — плановая дата (дедлайн тура → расписание → сейчас): для ДОСТУПА.
 *   mdate_play   — фактическая дата игры (played → submitted → расписание → сейчас):
 *                  для АТРИБУЦИИ рейтинга (кто реально играл в период назначения).
 */
function pm5_io_load_match_ctx($pdo, $match_id) {
    pm5_io_ensure_schema($pdo);
    $match_id = (int)$match_id;
    if ($match_id <= 0) return null;
    $ec_sel = pm5_has_column($pdo, 'competitions', 'ec_tier') ? "COALESCE(c.ec_tier,'none')" : "'none'";
    try {
        $st = $pdo->prepare("
            SELECT m.id, m.competition_id, m.round_id, m.scheduled_date, m.played_date, m.submitted_at,
                   m.home_club_id, m.away_club_id, m.home_national_team_id, m.away_national_team_id,
                   COALESCE(c.category,'') AS category, c.type AS comp_type,
                   COALESCE(c.participant_type,'club') AS participant_type, $ec_sel AS ec_tier,
                   c.season_id, cr.deadline AS round_deadline
            FROM matches m
            JOIN competitions c ON c.id = m.competition_id
            JOIN competition_rounds cr ON cr.id = m.round_id
            WHERE m.id = ?
        ");
        $st->execute(array($match_id));
        $m = $st->fetch();
    } catch (Exception $e) { return null; }
    if (!$m) return null;
    $ctx = pm5_io_comp_context($m['category'], $m['comp_type'], $m['participant_type'], $m['ec_tier']);
    if ($ctx === null) return null;
    $now = date('Y-m-d H:i:s');
    $mdate_access = !empty($m['round_deadline']) ? $m['round_deadline']
                  : (!empty($m['scheduled_date']) ? $m['scheduled_date'] : $now);
    $mdate_play = !empty($m['played_date']) ? $m['played_date']
                : (!empty($m['submitted_at']) ? $m['submitted_at']
                : (!empty($m['scheduled_date']) ? $m['scheduled_date'] : $now));
    return array('m' => $m, 'ctx' => $ctx, 'mdate_access' => $mdate_access, 'mdate_play' => $mdate_play);
}

/** Попадает ли матч в окно действия назначения (без проверки стороны). */
function pm5_io_assignment_covers($a, $m, $match_id, $mdate) {
    if ($a['duration_type'] === 'match') {
        return ((int)$a['match_id'] === (int)$match_id);
    }
    if ((int)$a['season_id'] !== (int)$m['season_id']) return false;
    $vf = $a['valid_from']; $vu = $a['valid_until'];
    if ($vf !== null && $mdate < $vf) return false;
    if ($vu !== null && $mdate > $vu) return false;
    return true;
}

/**
 * Покрывает ли активное назначение ИО данный матч для пользователя.
 * Возвращает сторону ('home'/'away'), за которую он оформляет, или null.
 */
function pm5_io_covered_side($pdo, $user_id, $match_id) {
    $user_id = (int)$user_id; $match_id = (int)$match_id;
    if ($user_id <= 0 || $match_id <= 0) return null;
    $info = pm5_io_load_match_ctx($pdo, $match_id);
    if (!$info) return null;
    $m = $info['m']; $ctx = $info['ctx']; $mdate = $info['mdate_access'];

    try {
        $st2 = $pdo->prepare("
            SELECT * FROM io_assignments
            WHERE substitute_user_id = ? AND context = ? AND revoked_at IS NULL
        ");
        $st2->execute(array($user_id, $ctx));
        $assigns = $st2->fetchAll();
    } catch (Exception $e) { return null; }
    if (!$assigns) return null;

    foreach ($assigns as $a) {
        if (!pm5_io_assignment_covers($a, $m, $match_id, $mdate)) continue;
        $side = pm5_io_match_side_for_target($pdo, $a, $m, $ctx);
        if ($side) return $side;
    }
    return null;
}

/**
 * Кто фактически оформляет каждую сторону матча: id тренера-ИО, если на эту
 * сторону есть активное назначение, покрывающее матч; иначе null (сторону ведёт
 * оригинальный тренер). Используется для атрибуции ТРЕНЕРСКОГО рейтинга — он
 * идёт ИО, который играл матч, а не оригинальному тренеру клуба.
 * Возвращает array('home'=>uid|null, 'away'=>uid|null).
 */
function pm5_io_acting_managers($pdo, $match_id) {
    $out = array('home' => null, 'away' => null);
    $match_id = (int)$match_id;
    $info = pm5_io_load_match_ctx($pdo, $match_id);
    if (!$info) return $out;
    // Для рейтинга — фактическая дата игры (период, когда реально играл ИО).
    $m = $info['m']; $ctx = $info['ctx']; $mdate = $info['mdate_play'];

    try {
        $st = $pdo->prepare("
            SELECT * FROM io_assignments
            WHERE context = ? AND revoked_at IS NULL
        ");
        $st->execute(array($ctx));
        $assigns = $st->fetchAll();
    } catch (Exception $e) { return $out; }

    foreach ($assigns as $a) {
        if (!pm5_io_assignment_covers($a, $m, $match_id, $mdate)) continue;
        $side = pm5_io_match_side_for_target($pdo, $a, $m, $ctx);
        if ($side && $out[$side] === null) {
            $out[$side] = (int)$a['substitute_user_id'];
        }
    }
    return $out;
}

/**
 * ИО, покрывающий конкретную сторону матча (по окну ДОСТУПА — кто сейчас
 * отвечает за оформление этой стороны). $side = 'home'|'away'.
 * Возвращает id пользователя-ИО или null (сторону ведёт оригинальный тренер).
 */
function pm5_io_side_substitute($pdo, $match_id, $side) {
    $info = pm5_io_load_match_ctx($pdo, (int)$match_id);
    if (!$info) return null;
    $m = $info['m']; $ctx = $info['ctx']; $mdate = $info['mdate_access'];
    try {
        $st = $pdo->prepare("SELECT * FROM io_assignments WHERE context = ? AND revoked_at IS NULL");
        $st->execute(array($ctx));
        $rows = $st->fetchAll();
    } catch (Exception $e) { return null; }
    foreach ($rows as $a) {
        if (!pm5_io_assignment_covers($a, $m, $match_id, $mdate)) continue;
        if (pm5_io_match_side_for_target($pdo, $a, $m, $ctx) === $side) {
            return (int)$a['substitute_user_id'];
        }
    }
    return null;
}

/**
 * Клубы/сборные/соревнования, за которые пользователь сейчас ИО.
 * Для подсветки «мои матчи» в матч-центре. Возвращает массивы-множества
 * (ключ = id, значение = true).
 */
function pm5_io_covered_entities($pdo, $user_id) {
    pm5_io_ensure_schema($pdo);
    $out = array('club_ids' => array(), 'nt_ids' => array(), 'comp_ids' => array());
    $user_id = (int)$user_id;
    if ($user_id <= 0) return $out;
    try {
        $st = $pdo->prepare("SELECT * FROM io_assignments WHERE substitute_user_id = ? AND revoked_at IS NULL");
        $st->execute(array($user_id));
        $rows = $st->fetchAll();
    } catch (Exception $e) { return $out; }
    foreach ($rows as $a) {
        $sid = (int)$a['season_id'];
        if ($a['context'] === 'national_team') {
            $nt = pm5_io_user_nt($pdo, (int)$a['target_user_id']);
            if ($nt) $out['nt_ids'][(int)$nt['id']] = true;
        } else {
            $club = pm5_io_row_club($pdo, $a);
            if ($club) $out['club_ids'][(int)$club['id']] = true;
        }
        $tcid = !empty($a['target_club_id']) ? (int)$a['target_club_id'] : 0;
        $cid = pm5_io_target_competition($pdo, $a['context'], (int)$a['target_user_id'], $sid, $tcid);
        if ($cid) $out['comp_ids'][$cid] = true;
    }
    return $out;
}

/** Человекочитаемая метка срока для списков. */
function pm5_io_duration_label($duration_type) {
    $labels = array(
        'match' => 'Один матч', 'week' => '1 неделя', '2weeks' => '2 недели',
        '3weeks' => '3 недели', 'first_leg' => '1-й круг', 'second_leg' => '2-й круг',
        'season' => 'Весь сезон',
    );
    return isset($labels[$duration_type]) ? $labels[$duration_type] : $duration_type;
}

/** Метка контекста. */
function pm5_io_context_label($context) {
    $labels = array('championship' => 'Чемпионат', 'ec' => 'Еврокубки (ЕК)', 'national_team' => 'Сборная');
    return isset($labels[$context]) ? $labels[$context] : $context;
}

/** Контексты, в которых участвует тренер (для формы запроса). */
function pm5_io_request_contexts($pdo, $user_id, $season_id) {
    $out = array();
    if (pm5_io_target_competition($pdo, 'championship', $user_id, $season_id) > 0) $out[] = 'championship';
    if (pm5_io_target_competition($pdo, 'ec', $user_id, $season_id) > 0) $out[] = 'ec';
    if (pm5_io_user_nt($pdo, $user_id)) $out[] = 'national_team';
    return $out;
}

/**
 * Клубы с их тренером — для админ-формы «запустить поиск ИО за клуб».
 * Источник тренера — users.club_id (как в pm5_io_user_club). Один тренер на клуб.
 * @return array[] [ {club_id, club_name, manager_id, manager_name}, ... ]
 */
function pm5_io_clubs_with_managers($pdo) {
    pm5_io_ensure_schema($pdo);
    try {
        $rows = $pdo->query("
            SELECT c.id AS club_id, c.name AS club_name,
                   u.id AS manager_id, u.username AS manager_name
            FROM clubs c
            JOIN users u ON u.club_id = c.id
            ORDER BY c.name, u.id
        ")->fetchAll();
    } catch (Exception $e) { return array(); }
    $out = array(); $seen = array();
    foreach ($rows as $r) {
        $cid = (int)$r['club_id'];
        if (isset($seen[$cid])) continue;   // один тренер на клуб (на случай дублей)
        $seen[$cid] = true;
        $out[] = $r;
    }
    return $out;
}

/**
 * Сборные с их тренером — для админ-формы «запустить поиск ИО за сборную».
 * Источник тренера — national_teams.manager_id (как в pm5_io_user_nt).
 * @return array[] [ {nt_id, nt_name, manager_id, manager_name}, ... ]
 */
function pm5_io_national_teams_with_managers($pdo) {
    pm5_io_ensure_schema($pdo);
    try {
        $rows = $pdo->query("
            SELECT n.id AS nt_id, n.name AS nt_name,
                   u.id AS manager_id, u.username AS manager_name
            FROM national_teams n
            JOIN users u ON u.id = n.manager_id
            WHERE n.manager_id IS NOT NULL AND n.manager_id > 0
            ORDER BY n.name, u.id
        ")->fetchAll();
    } catch (Exception $e) { return array(); }
    return $rows ? $rows : array();
}

/**
 * Подходящие кандидаты в ИО для запроса (жёсткий фильтр по правилам).
 * @return array[] [ {id, username}, ... ]
 */
function pm5_io_eligible_candidates($pdo, $context, $requester_id, $season_id, $target_club_id = 0) {
    $st = $pdo->query("SELECT id, username FROM users ORDER BY username");
    $out = array();
    foreach ($st->fetchAll() as $u) {
        $uid = (int)$u['id'];
        if ($requester_id > 0 && $uid === (int)$requester_id) continue;
        list($ok, ) = pm5_io_eligibility($pdo, $context, $requester_id, $uid, $season_id, $target_club_id);
        if ($ok) $out[] = array('id' => $uid, 'username' => $u['username']);
    }
    return $out;
}

/** Ближайшие матчи тренера в данном контексте (для duration_type='match' в запросе). */
function pm5_io_requester_matches($pdo, $context, $requester_id, $season_id, $target_club_id = 0) {
    if ($context === 'national_team') {
        $nt = pm5_io_user_nt($pdo, $requester_id);
        if (!$nt) return array();
        $cat_cond = "(c.category = 'ЧМ' OR c.participant_type = 'national_team')";
        $where = "(m.home_national_team_id = ? OR m.away_national_team_id = ?)";
        $params = array($season_id, (int)$nt['id'], (int)$nt['id']);
    } else {
        $club = ($target_club_id > 0) ? pm5_io_club_by_id($pdo, $target_club_id) : pm5_io_user_club($pdo, $requester_id);
        if (!$club) return array();
        $cat_cond = ($context === 'championship')
            ? "(c.category = 'Чемпионат' OR c.type = 'league')"
            : "(c.category = 'ЕК' OR c.ec_tier IN ('ucl','uel'))";
        $where = "(m.home_club_id = ? OR m.away_club_id = ?)";
        $params = array($season_id, (int)$club['id'], (int)$club['id']);
    }
    try {
        $sql = "SELECT m.id, m.scheduled_date, cr.deadline AS round_deadline,
                       COALESCE(hc.name, hn.name) AS home_name, COALESCE(ac.name, an.name) AS away_name
                FROM matches m
                JOIN competitions c ON c.id = m.competition_id
                LEFT JOIN competition_rounds cr ON cr.id = m.round_id
                LEFT JOIN clubs hc ON hc.id = m.home_club_id
                LEFT JOIN clubs ac ON ac.id = m.away_club_id
                LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
                LEFT JOIN national_teams an ON an.id = m.away_national_team_id
                WHERE c.season_id = ? AND m.status = 'scheduled' AND $cat_cond AND $where
                ORDER BY cr.deadline IS NULL, cr.deadline, m.scheduled_date, m.id";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (Exception $e) { return array(); }
}

/** Может ли пользователь закрыть запрос (жёсткая проверка пригодности + адресность). */
function pm5_io_user_can_fulfill($pdo, $req, $user_id) {
    $user_id = (int)$user_id;
    if ($req['requester_user_id'] !== null && (int)$req['requester_user_id'] === $user_id) return false;
    // Инициатор поиска (админ/модератор, запустивший запрос по клубу) не может
    // сам стать ИО — иначе он автоматически «заменяет» клуб, который искал.
    if (isset($req['created_by']) && $req['created_by'] !== null && (int)$req['created_by'] === $user_id) return false;
    if ($req['status'] !== 'open') return false;
    if ($req['target_substitute_user_id'] !== null && (int)$req['target_substitute_user_id'] !== $user_id) return false;
    $club_target = !empty($req['target_club_id']) ? (int)$req['target_club_id'] : 0;
    list($ok, ) = pm5_io_eligibility($pdo, $req['context'], (int)$req['requester_user_id'], $user_id, (int)$req['season_id'], $club_target);
    return $ok;
}

/** Открытые запросы, которые данный пользователь может закрыть. */
function pm5_io_open_requests_for_user($pdo, $user_id) {
    pm5_io_ensure_schema($pdo);
    $user_id = (int)$user_id;
    try {
        $st = $pdo->prepare("
            SELECT r.*, u.username AS requester_name
            FROM io_requests r LEFT JOIN users u ON u.id = r.requester_user_id
            WHERE r.status = 'open' AND (r.requester_user_id IS NULL OR r.requester_user_id <> ?)
              AND (r.target_substitute_user_id IS NULL OR r.target_substitute_user_id = ?)
            ORDER BY r.created_at DESC
        ");
        $st->execute(array($user_id, $user_id));
        $rows = $st->fetchAll();
    } catch (Exception $e) { return array(); }
    $out = array();
    foreach ($rows as $r) {
        if (pm5_io_user_can_fulfill($pdo, $r, $user_id)) $out[] = $r;
    }
    return $out;
}

/** Кол-во запросов, которые пользователь может закрыть (для бейджа). */
function pm5_io_pending_requests_count($pdo, $user_id) {
    return count(pm5_io_open_requests_for_user($pdo, $user_id));
}

/** Скрыть запрос во всплывающем окне для пользователя (идемпотентно). */
function pm5_io_dismiss_popup($pdo, $request_id, $user_id) {
    pm5_io_ensure_schema($pdo);
    try {
        $st = $pdo->prepare("INSERT IGNORE INTO io_request_dismissals (request_id, user_id, created_at) VALUES (?, ?, NOW())");
        $st->execute(array((int)$request_id, (int)$user_id));
    } catch (Exception $e) { /* нет таблицы/прав — попап просто всплывёт снова */ }
}

/**
 * Команда (клуб/сборная) замещаемого тренера: array('type','id','name').
 */
function pm5_io_target_entity($pdo, $context, $target_id, $target_club_id = 0) {
    if ($context === 'national_team') {
        $nt = pm5_io_user_nt($pdo, $target_id);
        return array('type' => 'national_team', 'id' => $nt ? (int)$nt['id'] : 0, 'name' => $nt ? $nt['name'] : '');
    }
    $club = ($target_club_id > 0) ? pm5_io_club_by_id($pdo, $target_club_id) : pm5_io_user_club($pdo, $target_id);
    $name = '';
    if ($club) {
        if (isset($club['name'])) {
            $name = (string)$club['name'];
        } else {
            try {
                $cn = $pdo->prepare("SELECT name FROM clubs WHERE id = ?");
                $cn->execute(array((int)$club['id']));
                $name = (string)$cn->fetchColumn();
            } catch (Exception $e) {}
        }
    }
    return array('type' => 'club', 'id' => $club ? (int)$club['id'] : 0, 'name' => $name);
}

/**
 * Матчи замещаемого тренера в зоне покрытия запроса (для показа «какие матчи»).
 * Для duration_type='match' — один выбранный матч; иначе запланированные матчи
 * в контексте, попадающие в окно [valid_from, valid_until]. Ограничено 12.
 */
function pm5_io_request_scope_matches($pdo, $req, $vf, $vu) {
    if ($req['duration_type'] === 'match') {
        $mid = (int)$req['match_id'];
        if ($mid <= 0) return array();
        try {
            $st = $pdo->prepare("
                SELECT m.id, m.scheduled_date,
                       COALESCE(hc.name, hn.name) AS home_name,
                       COALESCE(ac.name, an.name) AS away_name
                FROM matches m
                LEFT JOIN clubs hc ON hc.id = m.home_club_id
                LEFT JOIN clubs ac ON ac.id = m.away_club_id
                LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
                LEFT JOIN national_teams an ON an.id = m.away_national_team_id
                WHERE m.id = ?
            ");
            $st->execute(array($mid));
            $row = $st->fetch();
            return $row ? array($row) : array();
        } catch (Exception $e) { return array(); }
    }
    $all = pm5_io_requester_matches($pdo, $req['context'], (int)$req['requester_user_id'], (int)$req['season_id'],
                                    !empty($req['target_club_id']) ? (int)$req['target_club_id'] : 0);
    $out = array();
    foreach ($all as $m) {
        // Дата покрытия = дедлайн тура (как в pm5_io_assignment_covers), фоллбэк —
        // плановая дата матча. Так матчи фильтруются по окну запроса, а не по
        // (часто пустой) дате матча.
        $d = !empty($m['round_deadline']) ? $m['round_deadline']
           : (!empty($m['scheduled_date']) ? $m['scheduled_date'] : null);
        if ($d === null) {
            // Без даты не можем отнести к ограниченному окну — пропускаем
            // (для бессрочного срока «весь сезон», где $vu === null, оставляем).
            if ($vu !== null) continue;
        } else {
            if ($vf !== null && $d < $vf) continue;
            if ($vu !== null && $d > $vu) continue;
        }
        $out[] = $m;
        if (count($out) >= 12) break;
    }
    return $out;
}

/**
 * Дополняет запрос деталями для показа: команда замещаемого (тип/id/имя),
 * окно срока (valid_from/until) и матчи в зоне покрытия.
 */
function pm5_io_enrich_request($pdo, $r) {
    $ruid = (int)$r['requester_user_id'];
    $club_target = !empty($r['target_club_id']) ? (int)$r['target_club_id'] : 0;
    $ent = pm5_io_target_entity($pdo, $r['context'], $ruid, $club_target);
    list($vf, $vu) = pm5_io_compute_window($pdo, $r['duration_type'], $r['context'], $ruid, (int)$r['season_id'], $club_target);
    $r['entity_type'] = $ent['type'];
    $r['entity_id']   = $ent['id'];
    $r['entity_name'] = $ent['name'];
    $r['valid_from']  = $vf;
    $r['valid_until'] = $vu;
    $r['matches']     = pm5_io_request_scope_matches($pdo, $r, $vf, $vu);
    return $r;
}

/**
 * Запросы для всплывающего окна ИО: открытые, которые пользователь может
 * закрыть (жёсткая пригодность) и которые он ещё не скрывал. Каждый дополнен
 * деталями: команда замещаемого, срок/окно, матчи в зоне покрытия.
 */
function pm5_io_popup_requests_for_user($pdo, $user_id) {
    pm5_io_ensure_schema($pdo);
    $user_id = (int)$user_id;
    $reqs = pm5_io_open_requests_for_user($pdo, $user_id);
    if (!$reqs) return array();

    $dismissed = array();
    try {
        $st = $pdo->prepare("SELECT request_id FROM io_request_dismissals WHERE user_id = ?");
        $st->execute(array($user_id));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $dismissed[(int)$rid] = true;
    } catch (Exception $e) {}

    $out = array();
    foreach ($reqs as $r) {
        if (isset($dismissed[(int)$r['id']])) continue;
        $out[] = pm5_io_enrich_request($pdo, $r);
    }
    return $out;
}

/** Запросы, созданные пользователем (открытые сверху). */
function pm5_io_my_requests($pdo, $user_id) {
    pm5_io_ensure_schema($pdo);
    try {
        $st = $pdo->prepare("
            SELECT r.*, t.username AS target_name, f.username AS fulfilled_name
            FROM io_requests r
            LEFT JOIN users t ON t.id = r.target_substitute_user_id
            LEFT JOIN users f ON f.id = r.fulfilled_by_user_id
            WHERE r.requester_user_id = ?
            ORDER BY (r.status = 'open') DESC, r.created_at DESC
        ");
        $st->execute(array((int)$user_id));
        return $st->fetchAll();
    } catch (Exception $e) { return array(); }
}

/** Создать запрос на ИО. Возвращает id или бросает Exception. */
function pm5_io_create_request($pdo, $db, $requester_id, $context, $season_id, $duration, $match_id, $target_sub_id, $comment) {
    pm5_io_ensure_schema($pdo);
    $requester_id = (int)$requester_id; $season_id = (int)$season_id;
    if (!in_array($context, array('championship', 'ec', 'national_team'), true)) throw new Exception('Неверный контекст.');
    $valid_dur = array('match', 'week', '2weeks', '3weeks', 'first_leg', 'second_leg', 'season');
    if (!in_array($duration, $valid_dur, true)) throw new Exception('Неверный срок.');
    if (!in_array($context, pm5_io_request_contexts($pdo, $requester_id, $season_id), true)) {
        throw new Exception('Вы не участвуете в этом контексте в текущем сезоне.');
    }
    $match_id = (int)$match_id;
    if ($duration === 'match') {
        if ($match_id <= 0) throw new Exception('Выберите матч.');
    } else {
        $match_id = 0;
    }
    $target_sub_id = (int)$target_sub_id;
    if ($target_sub_id > 0) {
        if ($target_sub_id === $requester_id) throw new Exception('Нельзя адресовать запрос себе.');
        list($ok, $reason) = pm5_io_eligibility($pdo, $context, $requester_id, $target_sub_id, $season_id);
        if (!$ok) throw new Exception('Этот тренер не подходит по правилам: ' . $reason);
    }
    // Защита от дублей: один открытый запрос на контекст.
    $dup = $pdo->prepare("SELECT id FROM io_requests WHERE requester_user_id = ? AND context = ? AND status = 'open' LIMIT 1");
    $dup->execute(array($requester_id, $context));
    if ($dup->fetchColumn()) throw new Exception('У вас уже есть открытый запрос на этот контекст.');

    $comment = ($comment !== null && $comment !== '') ? mb_substr(trim($comment), 0, 500, 'UTF-8') : null;
    $ins = $pdo->prepare("
        INSERT INTO io_requests
            (requester_user_id, context, season_id, duration_type, match_id, target_substitute_user_id, comment, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'open', NOW())
    ");
    $ins->execute(array($requester_id, $context, $season_id, $duration, $match_id ?: null, $target_sub_id ?: null, $comment));
    $rid = (int)$pdo->lastInsertId();

    // Адресный запрос — уведомляем кандидата.
    if ($target_sub_id > 0 && $db && function_exists('pm5_add_notification')) {
        $rname = pm5_io_username($pdo, $requester_id);
        pm5_add_notification($db, $target_sub_id, 'io_request',
            'Тренер ' . $rname . ' просит вас стать ИО (' . pm5_io_context_label($context) . ').',
            'io_requests.php');
    }
    return $rid;
}

/**
 * Открытый поиск ИО для клуба БЕЗ тренера (запускает админ/модератор).
 * Цель — клуб (target_club_id), requester_user_id пуст. Уведомляет ВСЕХ
 * подходящих кандидатов. Контексты — только championship/ec. Возвращает id.
 */
function pm5_io_create_club_request($pdo, $db, $club_id, $context, $season_id, $duration, $match_id, $created_by, $comment) {
    pm5_io_ensure_schema($pdo);
    $club_id = (int)$club_id; $season_id = (int)$season_id;
    if (!in_array($context, array('championship', 'ec'), true)) {
        throw new Exception('Для клуба без тренера доступны только Чемпионат и ЕК.');
    }
    $valid_dur = array('match', 'week', '2weeks', '3weeks', 'first_leg', 'second_leg', 'season');
    if (!in_array($duration, $valid_dur, true)) throw new Exception('Неверный срок.');
    $club = pm5_io_club_by_id($pdo, $club_id);
    if (!$club) throw new Exception('Клуб не найден.');
    $hm = $pdo->prepare("SELECT 1 FROM users WHERE club_id = ? LIMIT 1");
    $hm->execute(array($club_id));
    if ($hm->fetchColumn()) throw new Exception('У этого клуба есть тренер — используйте обычный запрос.');
    if (pm5_io_target_competition($pdo, $context, 0, $season_id, $club_id) <= 0) {
        throw new Exception('Клуб не участвует в этом контексте в текущем сезоне.');
    }
    $match_id = ($duration === 'match') ? (int)$match_id : 0;
    if ($duration === 'match' && $match_id <= 0) throw new Exception('Выберите матч.');

    $dup = $pdo->prepare("SELECT id FROM io_requests WHERE target_club_id = ? AND context = ? AND status = 'open' LIMIT 1");
    $dup->execute(array($club_id, $context));
    if ($dup->fetchColumn()) throw new Exception('По этому клубу уже есть открытый запрос на этот контекст.');

    $comment = ($comment !== null && $comment !== '') ? mb_substr(trim($comment), 0, 500, 'UTF-8') : null;
    $ins = $pdo->prepare("
        INSERT INTO io_requests
            (requester_user_id, target_club_id, context, season_id, duration_type, match_id, target_substitute_user_id, comment, status, created_by, created_at)
        VALUES (NULL, ?, ?, ?, ?, ?, NULL, ?, 'open', ?, NOW())
    ");
    $ins->execute(array($club_id, $context, $season_id, $duration, $match_id ?: null, $comment, (int)$created_by ?: null));
    $rid = (int)$pdo->lastInsertId();

    // Уведомляем всех подходящих кандидатов (открытый запрос — тренера у клуба нет).
    if ($db && function_exists('pm5_add_notification')) {
        $cands = pm5_io_eligible_candidates($pdo, $context, 0, $season_id, $club_id);
        $msg = 'Открыт поиск ИО для клуба «' . $club['name'] . '» (' . pm5_io_context_label($context) . '). Вы подходите — можно принять.';
        foreach ($cands as $c) {
            if ((int)$c['id'] === (int)$created_by) continue; // инициатора не зовём в кандидаты
            pm5_add_notification($db, (int)$c['id'], 'io_request', $msg, 'request_io.php');
        }
    }
    return $rid;
}

/** Принять запрос (стать ИО). Создаёт io_assignments. Возвращает assignment_id. */
function pm5_io_accept_request($pdo, $db, $request_id, $accepter_id) {
    pm5_io_ensure_schema($pdo);
    $accepter_id = (int)$accepter_id;
    $st = $pdo->prepare("SELECT * FROM io_requests WHERE id = ?");
    $st->execute(array((int)$request_id));
    $req = $st->fetch();
    if (!$req) throw new Exception('Запрос не найден.');
    if ($req['status'] !== 'open') throw new Exception('Запрос уже закрыт.');
    if (!pm5_io_user_can_fulfill($pdo, $req, $accepter_id)) {
        throw new Exception('Вы не можете закрыть этот запрос (правила пригодности).');
    }
    // Атомарный захват: только один принявший.
    $claim = $pdo->prepare("UPDATE io_requests SET status = 'fulfilled', fulfilled_by_user_id = ?, resolved_at = NOW() WHERE id = ? AND status = 'open'");
    $claim->execute(array($accepter_id, (int)$request_id));
    if ($claim->rowCount() !== 1) throw new Exception('Запрос только что закрыли.');

    $club_target = !empty($req['target_club_id']) ? (int)$req['target_club_id'] : 0;
    $req_uid = (int)$req['requester_user_id']; // 0 для запроса по клубу без тренера
    list($vf, $vu) = pm5_io_compute_window($pdo, $req['duration_type'], $req['context'], $req_uid, (int)$req['season_id'], $club_target);
    $ins = $pdo->prepare("
        INSERT INTO io_assignments
            (substitute_user_id, target_user_id, target_club_id, context, season_id, duration_type, match_id, valid_from, valid_until, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $ins->execute(array(
        $accepter_id, ($club_target ? null : ($req_uid ?: null)), ($club_target ?: null),
        $req['context'], (int)$req['season_id'],
        $req['duration_type'], $req['match_id'] ? (int)$req['match_id'] : null, $vf, $vu, $accepter_id
    ));
    $aid = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE io_requests SET fulfilled_assignment_id = ? WHERE id = ?")->execute(array($aid, (int)$request_id));

    // Уведомляем заказчика: тренера (если был) либо админа/модератора, создавшего запрос по клубу.
    $notify_uid = $req_uid ?: (isset($req['created_by']) ? (int)$req['created_by'] : 0);
    if ($db && $notify_uid > 0 && function_exists('pm5_add_notification')) {
        $aname = pm5_io_username($pdo, $accepter_id);
        // Контекст без суффикса «(ЕК)»: «Еврокубки (ЕК)» → «Еврокубки».
        $ctx = str_replace(' (ЕК)', '', pm5_io_context_label($req['context']));
        $term = function_exists('mb_strtolower')
            ? mb_strtolower(pm5_io_duration_label($req['duration_type']), 'UTF-8')
            : strtolower(pm5_io_duration_label($req['duration_type']));
        if ($club_target) {
            $club_name = (string)$pdo->query("SELECT name FROM clubs WHERE id = " . $club_target)->fetchColumn();
            $msg  = $aname . ' стал ИО для клуба «' . $club_name . '» (' . $ctx . ') на ' . $term . '.';
            $link = 'request_io.php?coach=' . (int)$accepter_id . '&club=' . (int)$club_target;
        } else {
            $msg  = $aname . ' стал вашим ИО (' . $ctx . ') на ' . $term . '.';
            $link = 'request_io.php?coach=' . (int)$accepter_id;
        }
        pm5_add_notification($db, $notify_uid, 'io_request', $msg, $link);
    }
    return $aid;
}

/** Отклонить адресный запрос. */
function pm5_io_decline_request($pdo, $db, $request_id, $user_id) {
    pm5_io_ensure_schema($pdo);
    $user_id = (int)$user_id;
    $st = $pdo->prepare("SELECT * FROM io_requests WHERE id = ?");
    $st->execute(array((int)$request_id));
    $req = $st->fetch();
    if (!$req || $req['status'] !== 'open') throw new Exception('Запрос недоступен.');
    if ((int)$req['target_substitute_user_id'] !== $user_id) throw new Exception('Это не ваш адресный запрос.');
    $pdo->prepare("UPDATE io_requests SET status = 'declined', resolved_at = NOW() WHERE id = ? AND status = 'open'")
        ->execute(array((int)$request_id));
    if ($db && function_exists('pm5_add_notification')) {
        $uname = pm5_io_username($pdo, $user_id);
        pm5_add_notification($db, (int)$req['requester_user_id'], 'io_request',
            'Тренер ' . $uname . ' отклонил ваш запрос на ИО (' . pm5_io_context_label($req['context']) . ').',
            'request_io.php');
    }
}

/** Отменить свой открытый запрос. */
function pm5_io_cancel_request($pdo, $request_id, $requester_id) {
    pm5_io_ensure_schema($pdo);
    $pdo->prepare("UPDATE io_requests SET status = 'cancelled', resolved_at = NOW() WHERE id = ? AND requester_user_id = ? AND status = 'open'")
        ->execute(array((int)$request_id, (int)$requester_id));
}

/**
 * Авто-отмена замен (ИО) при назначении тренера клубу или сборной.
 *
 * Замену открывали, потому что у клуба/сборной не было тренера (либо меняли
 * прежнего). С приходом постоянного тренера она больше не нужна — гасим и
 * действующие назначения (io_assignments), и ещё открытые запросы (io_requests);
 * замещающих уведомляем (если передан $db).
 *
 * Клуб без тренера: запрос/назначение привязаны к target_club_id.
 * Смена тренера: дополнительно гасим назначения/запросы на бывшего тренера.
 * Сборная без тренера ИО не имеет (запрос требует тренера), поэтому для неё
 * работает только ветка смены тренера ($old_manager_id > 0).
 *
 * @param PDO         $pdo
 * @param resource    $db          legacy mysql-хэндл для уведомлений (можно null)
 * @param string      $entity_type 'club' | 'national_team'
 * @param int         $entity_id   id клуба (для сборной не используется)
 * @param int         $new_manager_id назначаемый тренер (0 = снятие, тогда no-op)
 * @param int         $old_manager_id прежний тренер (0, если был без тренера)
 * @param int         $actor_id    кто инициировал (для revoked_by)
 * @return int сколько назначений отменено
 */
function pm5_io_revoke_on_manager_assigned($pdo, $db, $entity_type, $entity_id, $new_manager_id, $old_manager_id, $actor_id) {
    pm5_io_ensure_schema($pdo);
    $new_manager_id = (int)$new_manager_id;
    if ($new_manager_id <= 0) return 0; // тренера сняли, а не назначили — замена остаётся
    $entity_id      = (int)$entity_id;
    $old_manager_id = (int)$old_manager_id;
    $actor_id       = ((int)$actor_id > 0) ? (int)$actor_id : $new_manager_id;

    // Условия выборки по сущности (для io_assignments и io_requests).
    if ($entity_type === 'club') {
        $a_where = "target_club_id = ?"; $a_params = array($entity_id);
        $r_where = "target_club_id = ?"; $r_params = array($entity_id);
        if ($old_manager_id > 0) {
            $a_where  = "(target_club_id = ? OR (target_user_id = ? AND context IN ('championship','ec')))";
            $a_params = array($entity_id, $old_manager_id);
            $r_where  = "(target_club_id = ? OR (requester_user_id = ? AND context IN ('championship','ec')))";
            $r_params = array($entity_id, $old_manager_id);
        }
    } elseif ($entity_type === 'national_team') {
        if ($old_manager_id <= 0) return 0; // у сборной без тренера ИО не бывает
        $a_where = "(target_user_id = ? AND context = 'national_team')"; $a_params = array($old_manager_id);
        $r_where = "(requester_user_id = ? AND context = 'national_team')"; $r_params = array($old_manager_id);
    } else {
        return 0;
    }

    try {
        // Кого уведомить (замещающие действующих назначений) — до отмены.
        $sel = $pdo->prepare("SELECT substitute_user_id FROM io_assignments WHERE revoked_at IS NULL AND $a_where");
        $sel->execute($a_params);
        $subs = $sel->fetchAll();

        $upd = $pdo->prepare("UPDATE io_assignments SET revoked_at = NOW(), revoked_by = ? WHERE revoked_at IS NULL AND $a_where");
        $upd->execute(array_merge(array($actor_id), $a_params));
        $cancelled = $upd->rowCount();

        $pdo->prepare("UPDATE io_requests SET status = 'cancelled', resolved_at = NOW() WHERE status = 'open' AND $r_where")
            ->execute($r_params);

        if ($db && function_exists('pm5_add_notification')) {
            $seen = array();
            foreach ($subs as $s) {
                $sid = (int)$s['substitute_user_id'];
                if ($sid <= 0 || isset($seen[$sid])) continue;
                $seen[$sid] = true;
                pm5_add_notification($db, $sid, 'io_request',
                    'Ваша замена (ИО) завершена: команде назначен постоянный тренер.', 'request_io.php');
            }
        }
        return $cancelled;
    } catch (Exception $e) { return 0; }
}

/** Окно недель сезона с опорой на произвольную дату (не «сегодня»). */
function pm5_io_week_window_anchored($pdo, $season_id, $n, $anchor_date) {
    try {
        $st = $pdo->prepare("SELECT date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number");
        $st->execute(array((int)$season_id));
        $weeks = $st->fetchAll();
    } catch (Exception $e) { return null; }
    if (!$weeks) return null;
    $start = null;
    foreach ($weeks as $i => $w) {
        if ($anchor_date <= $w['date_to']) { $start = $i; break; }
    }
    if ($start === null) return null;
    $end = min($start + $n - 1, count($weeks) - 1);
    return array($weeks[$start]['date_from'] . ' 00:00:00', $weeks[$end]['date_to'] . ' 23:59:59');
}

/**
 * Конец окна покрытия запроса (datetime) с опорой на created_at — т.е.
 * последний дедлайн, который запрос должен был покрыть. NULL — окно бессрочно
 * (season) или не определимо. В отличие от pm5_io_compute_window не «съезжает»
 * вперёд со временем (week-окно там считается от «сегодня»).
 */
function pm5_io_request_coverage_end($pdo, $r) {
    $dur = $r['duration_type'];
    if ($dur === 'match' || $dur === 'season') return null;
    $season_id = (int)$r['season_id'];
    $anchor = !empty($r['created_at']) ? date('Y-m-d', strtotime($r['created_at'])) : date('Y-m-d');
    if ($dur === 'week' || $dur === '2weeks' || $dur === '3weeks') {
        $n = ($dur === 'week') ? 1 : (($dur === '2weeks') ? 2 : 3);
        $w = pm5_io_week_window_anchored($pdo, $season_id, $n, $anchor);
        if ($w) return $w[1];
        // Фоллбэк: нет таблицы недель — окно от created_at на n*7 дней.
        return date('Y-m-d H:i:s', strtotime($anchor . ' 23:59:59') + $n * 7 * 86400);
    }
    if ($dur === 'first_leg' || $dur === 'second_leg') {
        // Окно круга детерминировано (по дедлайнам туров) — берём как есть.
        $ruid = (int)$r['requester_user_id'];
        $club_target = !empty($r['target_club_id']) ? (int)$r['target_club_id'] : 0;
        $w = pm5_io_leg_window($pdo, $r['context'], $ruid, $season_id, $dur, $club_target);
        return ($w && $w[1] !== null) ? $w[1] : null;
    }
    return null;
}

/**
 * Гасит открытые запросы ИО, по которым замещать уже нечего: матчи получили
 * окончательное тех. поражение (после дедлайна тура + сутки на доигровку счёт
 * меняет только админ — замещающему делать нечего) либо сыграны реальным счётом.
 *
 * duration_type='match' — по статусу конкретного матча; week/leg — по концу окна
 * покрытия (+ сутки). 'season' и бессрочные окна не трогаем.
 * Запускать из крона (см. cron_match_deadlines.php), $db — для уведомлений.
 *
 * @return int сколько запросов помечено 'expired'
 */
function pm5_io_expire_obsolete_requests($pdo, $db = null) {
    pm5_io_ensure_schema($pdo);
    $REPLAY = 86400; // окно доигровки после дедлайна тура (сек), см. match_submit.php
    $tech = array('technical_home', 'technical_away', 'technical_both');
    try {
        $rows = $pdo->query("SELECT * FROM io_requests WHERE status = 'open'")->fetchAll();
    } catch (Exception $e) { return 0; }

    $now = time();
    $expired = 0;
    foreach ($rows as $r) {
        $ruid = (int)$r['requester_user_id'];
        $obsolete = false;

        if ($r['duration_type'] === 'match') {
            $mid = (int)$r['match_id'];
            if ($mid <= 0) {
                $obsolete = true; // битый запрос на матч без id
            } else {
                try {
                    $ms = $pdo->prepare("
                        SELECT m.status, cr.deadline
                        FROM matches m LEFT JOIN competition_rounds cr ON cr.id = m.round_id
                        WHERE m.id = ?
                    ");
                    $ms->execute(array($mid));
                    $mm = $ms->fetch();
                } catch (Exception $e) { $mm = false; }
                if (!$mm) {
                    $obsolete = true; // матча больше нет
                } elseif ($mm['status'] === 'scheduled') {
                    $obsolete = false; // ещё можно сыграть → ищем дальше
                } elseif (in_array($mm['status'], $tech, true)) {
                    // ТП: окончательно, когда окно доигровки закрыто.
                    $dl = !empty($mm['deadline']) ? strtotime($mm['deadline']) : 0;
                    $obsolete = ($dl > 0) ? (($dl + $REPLAY) < $now) : true;
                } else {
                    $obsolete = true; // completed/сыгран реальным счётом
                }
            }
        } else {
            // Окно по сроку: гасим, когда конец покрытия + сутки уже позади.
            $end = pm5_io_request_coverage_end($pdo, $r);
            if ($end !== null) {
                $obsolete = ((strtotime($end) + $REPLAY) < $now);
            }
        }

        if (!$obsolete) continue;

        $upd = $pdo->prepare("UPDATE io_requests SET status = 'expired', resolved_at = NOW() WHERE id = ? AND status = 'open'");
        $upd->execute(array((int)$r['id']));
        if ($upd->rowCount() > 0) {
            $expired++;
            $notify_uid = $ruid ? $ruid : (isset($r['created_by']) ? (int)$r['created_by'] : 0);
            if ($db && $notify_uid > 0 && function_exists('pm5_add_notification')) {
                pm5_add_notification($db, $notify_uid, 'io_request',
                    'Поиск ИО завершён: матчи уже закрыты (тех. результат), замена больше не требуется.',
                    'request_io.php');
            }
        }
    }
    return $expired;
}

/** Имя пользователя по id. */
function pm5_io_username($pdo, $user_id) {
    $st = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $st->execute(array((int)$user_id));
    return (string)$st->fetchColumn();
}

/**
 * Действующие назначения ИО (срок ещё не истёк): для информационного списка.
 * Возвращает строки io_assignments + sub_name, target_name, entity_name
 * (клуб/сборная замещаемого). По окончании срока запись выпадает.
 */
function pm5_io_active_assignments_list($pdo) {
    pm5_io_ensure_schema($pdo);
    $sid = pm5_io_active_season_id($pdo);
    try {
        $st = $pdo->prepare("
            SELECT a.*, su.username AS sub_name, tu.username AS target_name
            FROM io_assignments a
            JOIN users su ON su.id = a.substitute_user_id
            LEFT JOIN users tu ON tu.id = a.target_user_id
            WHERE a.revoked_at IS NULL
              AND (? = 0 OR a.season_id = ?)
              AND (a.duration_type = 'match' OR a.valid_until IS NULL OR a.valid_until >= NOW())
            ORDER BY a.created_at DESC
        ");
        $st->execute(array($sid, $sid));
        $rows = $st->fetchAll();
    } catch (Exception $e) { return array(); }

    $out = array();
    foreach ($rows as $a) {
        // Клуб ИО — для кликабельного ника.
        $sub_club = pm5_io_user_club($pdo, (int)$a['substitute_user_id']);
        $a['sub_club_id'] = $sub_club ? (int)$sub_club['id'] : 0;

        // Клуб/сборная замещаемого тренера (id + тип + имя — для лого и ссылки).
        if ($a['context'] === 'national_team') {
            $nt = pm5_io_user_nt($pdo, (int)$a['target_user_id']);
            $a['entity_type'] = 'national_team';
            $a['entity_id']   = $nt ? (int)$nt['id'] : 0;
            $a['entity_name'] = $nt ? $nt['name'] : '';
        } else {
            $club = pm5_io_row_club($pdo, $a);
            $a['entity_type'] = 'club';
            $a['entity_id']   = $club ? (int)$club['id'] : 0;
            $a['entity_name'] = '';
            if ($club) {
                if (isset($club['name'])) {
                    $a['entity_name'] = (string)$club['name'];
                } else {
                    $cn = $pdo->prepare("SELECT name FROM clubs WHERE id = ?");
                    $cn->execute(array((int)$club['id']));
                    $a['entity_name'] = (string)$cn->fetchColumn();
                }
            }
            // Клуб без тренера: показываем имя клуба вместо (пустого) ника замещаемого.
            if (empty($a['target_name'])) $a['target_name'] = $a['entity_name'];
        }
        // Разовая замена: показываем, пока матч не сыгран (иначе срок истёк).
        if ($a['duration_type'] === 'match') {
            $ms = $pdo->prepare("SELECT status FROM matches WHERE id = ?");
            $ms->execute(array((int)$a['match_id']));
            $status = $ms->fetchColumn();
            if ($status === false || $status !== 'scheduled') continue;
        }
        $out[] = $a;
    }
    return $out;
}

/** Текст срока действия назначения для списка: «1 неделя — до 20.06» и т.п. */
function pm5_io_assignment_term_text($a) {
    $label = pm5_io_duration_label($a['duration_type']);
    if ($a['duration_type'] === 'match') return $label;
    if (empty($a['valid_until'])) return $label; // весь сезон
    return $label . ' — до ' . date('d.m.Y', strtotime($a['valid_until']));
}
