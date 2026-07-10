<?php
/**
 * Match Center — ядро модуля.
 * Все функции используют PDO ($pdo).
 */

/**
 * Тип участников соревнования: 'club' | 'national_team'.
 * См. docs/NATIONAL_TEAMS.md §1.4.
 */
if (!function_exists('pm5_comp_participant_type')) {
    function pm5_comp_participant_type($pdo, $competition_id) {
        static $cache = array();
        $cid = (int)$competition_id;
        if (isset($cache[$cid])) return $cache[$cid];
        $st = $pdo->prepare("SELECT participant_type FROM competitions WHERE id = ?");
        $st->execute(array($cid));
        $t = $st->fetchColumn();
        $cache[$cid] = ($t === 'national_team') ? 'national_team' : 'club';
        return $cache[$cid];
    }
}

/**
 * Логотип участника матча/таблицы как HTML: клуб → pm5_club_logo, сборная → флаг.
 * Кеширует строки сборных в статике. Требует helpers.php (pm5_club_logo) и
 * national_team_helpers.php (pm5_nt_logo_html) — подключаются на страницах-вызовах.
 */
if (!function_exists('pm5_participant_logo_html')) {
    function pm5_participant_logo_html($pdo, $ptype, $id, $size) {
        if ($ptype === 'national_team') {
            static $nt_cache = array();
            $id = (int)$id;
            if (!array_key_exists($id, $nt_cache)) {
                $st = $pdo->prepare("SELECT id, name, country, logo FROM national_teams WHERE id = ?");
                $st->execute(array($id));
                $nt_cache[$id] = $st->fetch() ?: null;
            }
            return $nt_cache[$id] ? pm5_nt_logo_html($nt_cache[$id], $size) : '';
        }
        return pm5_club_logo($id, $size);
    }
}

/**
 * Имена колонок участника для заданного типа.
 * Возвращает: id (в competition_participants/standings), home/away (в matches),
 * entity (таблица сущности), name_col (колонка имени).
 * Имена — внутренний whitelist, безопасны для подстановки в SQL.
 */
if (!function_exists('pm5_participant_cols')) {
    function pm5_participant_cols($participant_type) {
        if ($participant_type === 'national_team') {
            return array(
                'id'     => 'national_team_id',
                'home'   => 'home_national_team_id',
                'away'   => 'away_national_team_id',
                'entity' => 'national_teams',
                'name'   => 'name',
            );
        }
        return array(
            'id'     => 'club_id',
            'home'   => 'home_club_id',
            'away'   => 'away_club_id',
            'entity' => 'clubs',
            'name'   => 'name',
        );
    }
}

/**
 * Распознаёт стадию плейоффа ЕК по фрагменту описания недели.
 * Возвращает тип тура (ec_playoff/ec_qf/ec_sf/ec_final) или null.
 * Требует упоминания ЕК, чтобы не ловить финалы Кубка/ЧМ.
 */
if (!function_exists('pm5_detect_ec_stage')) {
    function pm5_detect_ec_stage($part) {
        $t = mb_strtolower(trim((string)$part), 'UTF-8');
        if (mb_strpos($t, 'ек', 0, 'UTF-8') === false
            && mb_strpos($t, 'еврокуб', 0, 'UTF-8') === false) {
            return null;
        }
        if (mb_strpos($t, '1/2', 0, 'UTF-8') !== false) return 'ec_sf';
        if (mb_strpos($t, '1/4', 0, 'UTF-8') !== false) return 'ec_qf';
        if (mb_strpos($t, 'плей', 0, 'UTF-8') !== false
            || mb_strpos($t, '1/8', 0, 'UTF-8') !== false) return 'ec_playoff';
        if (mb_strpos($t, 'финал', 0, 'UTF-8') !== false) return 'ec_final';
        return null;
    }
}

/**
 * Распознаёт стадию плей-офф ЧМ по фрагменту описания недели.
 * Возвращает 'playin'|'r16'|'qf'|'sf'|'final' или null.
 * Требует упоминания «ЧМ» (чтобы не ловить финалы Кубка/ЕК). Привязка идёт ПО ИМЕНИ
 * раунда, т.к. у всех плей-офф раундов ЧМ одинаковый type ('playoff'/'final').
 */
if (!function_exists('pm5_detect_wc_stage')) {
    function pm5_detect_wc_stage($part) {
        $t = mb_strtolower(trim((string)$part), 'UTF-8');
        if (mb_strpos($t, 'чм', 0, 'UTF-8') === false) return null;
        if (mb_strpos($t, 'стык', 0, 'UTF-8') !== false) return 'playin';
        if (mb_strpos($t, '1/8', 0, 'UTF-8') !== false) return 'r16';
        if (mb_strpos($t, '1/4', 0, 'UTF-8') !== false) return 'qf';
        if (mb_strpos($t, '1/2', 0, 'UTF-8') !== false) return 'sf';
        if (mb_strpos($t, 'финал', 0, 'UTF-8') !== false) return 'final';
        return null;
    }
}

/**
 * Имя раунда соревнования для стадии плей-офф ЧМ (как создаёт pm5_generate_group_stage).
 */
if (!function_exists('pm5_wc_stage_round_name')) {
    function pm5_wc_stage_round_name($stage) {
        switch ($stage) {
            case 'playin': return 'Стыковые матчи';
            case 'r16':    return '1/8 финала';
            case 'qf':     return '1/4 финала';
            case 'sf':     return '1/2 финала';
            case 'final':  return 'Финал';
        }
        return null;
    }
}

/**
 * Распознаёт стадию Кубка лиги по фрагменту описания недели.
 * Возвращает 'qual'|'qf'|'sf'|'final' или null. Требует упоминания «кубок(а) лиги»
 * (чтобы не ловить финалы Кубка/ЕК/ЧМ). Привязка идёт ПО ИМЕНИ раунда, т.к. стадии
 * кубка лиги имеют общий type ('playoff'/'knockout'/'final').
 */
if (!function_exists('pm5_detect_lc_stage')) {
    function pm5_detect_lc_stage($part) {
        $t = mb_strtolower(trim((string)$part), 'UTF-8');
        if (mb_strpos($t, 'кубок лиги', 0, 'UTF-8') === false
            && mb_strpos($t, 'кубка лиги', 0, 'UTF-8') === false) {
            return null;
        }
        if (mb_strpos($t, 'квал', 0, 'UTF-8') !== false)  return 'qual';
        if (mb_strpos($t, '1/4', 0, 'UTF-8') !== false)   return 'qf';
        if (mb_strpos($t, '1/2', 0, 'UTF-8') !== false)   return 'sf';
        if (mb_strpos($t, 'финал', 0, 'UTF-8') !== false) return 'final';
        return null;
    }
}

/**
 * Имя раунда Кубка лиги для стадии (как создаёт pm5_generate_league_cup).
 */
if (!function_exists('pm5_lc_stage_round_name')) {
    function pm5_lc_stage_round_name($stage) {
        switch ($stage) {
            case 'qual':  return 'Квалификация';
            case 'qf':    return '1/4 финала';
            case 'sf':    return '1/2 финала';
            case 'final': return 'Финал';
        }
        return null;
    }
}

/**
 * Парсит описание недели сезона и возвращает список целей привязки.
 * Каждый элемент: array('category' => ..., 'round_number' => N)  — туры по номеру,
 *            либо: array('category' => 'ЕК', 'stage_type' => 'ec_*') — стадии плейоффа ЕК,
 *            либо: array('category' => 'ЧМ', 'wc_stage' => 'playin'|...) — стадии ЧМ по имени,
 *            либо: array('category' => 'Кубок лиги', 'lc_stage' => 'qual'|...) — стадии КЛ по имени.
 * Поддерживает форматы "1-2 туры чемпионатов", "1 тур ЧМ", "9-10-11 туры чемпионатов",
 * теги стадий ЕК ("Плей-офф ЕК", "1/4 ЕК", "1/2 ЕК", "Финал ЕК"),
 * теги стадий ЧМ ("Стыки ЧМ", "1/8 ЧМ", "1/4 ЧМ", "1/2 ЧМ", "Финал ЧМ"),
 * а также теги стадий Кубка лиги ("Квалификация кубка лиги", "1/4 Кубка лиги", …).
 */
if (!function_exists('pm5_parse_week_description')) {
    function pm5_parse_week_description($desc) {
        $matches = array();
        $parts = preg_split('/\s*[|\n\r]+\s*/u', trim((string)$desc));
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') continue;

            // 1) Числовой формат "N туры <категория>" → привязка по round_number
            if (preg_match('/^(\d+(?:[-–]\d+)*)\s*тур[ыа]?\s+(.+)$/iu', $part, $m)) {
                $nums_str = $m[1];
                $tail = mb_strtolower(trim($m[2]), 'UTF-8');

                $cat = null;
                if (mb_strpos($tail, 'кубок лиги', 0, 'UTF-8') !== false)      $cat = 'Кубок лиги';
                elseif (mb_strpos($tail, 'чемпионат', 0, 'UTF-8') !== false)   $cat = 'Чемпионат';
                elseif (mb_strpos($tail, 'еврокуб', 0, 'UTF-8') !== false)     $cat = 'ЕК';
                elseif (mb_strpos($tail, 'ек', 0, 'UTF-8') !== false)          $cat = 'ЕК';
                elseif (mb_strpos($tail, 'чм', 0, 'UTF-8') !== false)          $cat = 'ЧМ';
                elseif (mb_strpos($tail, 'кубок', 0, 'UTF-8') !== false)       $cat = 'Кубок';

                if ($cat === null) continue;

                $nums = preg_split('/[-–]/u', $nums_str);
                foreach ($nums as $n) {
                    $n = intval($n);
                    if ($n > 0) $matches[] = array('category' => $cat, 'round_number' => $n);
                }
                continue;
            }

            // 2) Стадии плейоффа ЕК → привязка по type (оба матча стадии в одну неделю)
            $stage = pm5_detect_ec_stage($part);
            if ($stage !== null) {
                $matches[] = array('category' => 'ЕК', 'stage_type' => $stage);
                continue;
            }

            // 3) Стадии плей-офф ЧМ (стыки/1-8/1-4/1-2/финал) → привязка по имени раунда
            $wc = pm5_detect_wc_stage($part);
            if ($wc !== null) {
                $matches[] = array('category' => 'ЧМ', 'wc_stage' => $wc);
                continue;
            }

            // 4) Стадии Кубка лиги (квалы/1-4/1-2/финал) → привязка по имени раунда
            $lc = pm5_detect_lc_stage($part);
            if ($lc !== null) {
                $matches[] = array('category' => 'Кубок лиги', 'lc_stage' => $lc);
            }
        }
        return $matches;
    }
}

/**
 * Авто-привязывает туры соревнования к неделям сезона по описаниям недель.
 * Заполняет opens_at и deadline в competition_rounds. Возвращает кол-во назначенных туров.
 */
if (!function_exists('pm5_auto_assign_rounds_to_weeks')) {
    function pm5_auto_assign_rounds_to_weeks($pdo, $competition_id) {
        $competition_id = intval($competition_id);
        if ($competition_id <= 0) return 0;

        // Проверяем наличие колонки opens_at
        try { $pdo->query("SELECT opens_at FROM competition_rounds LIMIT 1"); }
        catch (Exception $e) { return 0; }

        $stmt = $pdo->prepare("SELECT season_id, COALESCE(category,'') AS category FROM competitions WHERE id = ?");
        $stmt->execute(array($competition_id));
        $comp = $stmt->fetch();
        if (!$comp || empty($comp['season_id']) || $comp['category'] === '') return 0;

        $season_id = intval($comp['season_id']);
        $category  = $comp['category'];

        $wks_stmt = $pdo->prepare("SELECT week_number, date_from, date_to, description FROM season_weeks WHERE season_id = ? ORDER BY week_number");
        $wks_stmt->execute(array($season_id));
        $weeks = $wks_stmt->fetchAll();
        if (empty($weeks)) return 0;

        $upd_num  = $pdo->prepare("UPDATE competition_rounds SET opens_at = ?, deadline = ? WHERE competition_id = ? AND round_number = ?");
        $upd_type = $pdo->prepare("UPDATE competition_rounds SET opens_at = ?, deadline = ? WHERE competition_id = ? AND type = ?");
        $upd_name = $pdo->prepare("UPDATE competition_rounds SET opens_at = ?, deadline = ? WHERE competition_id = ? AND name = ?");
        $assigned = 0;
        foreach ($weeks as $w) {
            $parsed = pm5_parse_week_description($w['description']);
            foreach ($parsed as $p) {
                if ($p['category'] !== $category) continue;
                if (isset($p['stage_type'])) {
                    // Стадия плейоффа ЕК: оба тура-leg одного type привязываются к этой неделе.
                    $upd_type->execute(array($w['date_from'], $w['date_to'] . ' 23:59:59', $competition_id, $p['stage_type']));
                    $assigned += $upd_type->rowCount();
                } elseif (isset($p['wc_stage'])) {
                    // Стадия плей-офф ЧМ: привязка по имени раунда (тип не различает стадии).
                    $rn = pm5_wc_stage_round_name($p['wc_stage']);
                    if ($rn !== null) {
                        $upd_name->execute(array($w['date_from'], $w['date_to'] . ' 23:59:59', $competition_id, $rn));
                        $assigned += $upd_name->rowCount();
                    }
                } elseif (isset($p['lc_stage'])) {
                    // Стадия Кубка лиги: привязка по имени раунда.
                    $rn = pm5_lc_stage_round_name($p['lc_stage']);
                    if ($rn !== null) {
                        $upd_name->execute(array($w['date_from'], $w['date_to'] . ' 23:59:59', $competition_id, $rn));
                        $assigned += $upd_name->rowCount();
                    }
                } else {
                    $upd_num->execute(array($w['date_from'], $w['date_to'] . ' 23:59:59', $competition_id, $p['round_number']));
                    $assigned += $upd_num->rowCount();
                }
            }
        }
        return $assigned;
    }
}

// ─────────────────────────────────────────────
// 2.1.16  Настройки соревнования
// ─────────────────────────────────────────────
function pm5_get_competition_settings($pdo, $competition_id) {
    $defaults = array(
        'deadline_hours'   => 168,
        'tiebreaker_order' => array('goal_difference', 'goals_for', 'wins', 'head_to_head'),
        'two_legs'         => false,
        'extra_time'            => false,
        'away_goals_rule'       => false,
        'penalty_shootout'      => true,
        'groups_count'          => 4,
        'teams_per_group'       => 4,
        'advance_count'         => 2,
        'third_place_match'     => false,
    );

    $stmt = $pdo->prepare("SELECT CAST(settings AS CHAR) AS settings, type, rounds_count, win_points, draw_points, loss_points, technical_win_score FROM competitions WHERE id = ?");
    $stmt->execute(array($competition_id));
    $row = $stmt->fetch();
    if (!$row) return $defaults;

    $saved = $row['settings'] ? json_decode($row['settings'], true) : array();
    if (!is_array($saved)) $saved = array();

    return array_merge($defaults, $saved, array(
        'type'                => $row['type'],
        'rounds_count'        => intval($row['rounds_count']),
        'win_points'          => intval($row['win_points']),
        'draw_points'         => intval($row['draw_points']),
        'loss_points'         => intval($row['loss_points']),
        'technical_win_score' => $row['technical_win_score'],
    ));
}

// ─────────────────────────────────────────────
// 2.1.15  Валидация: может ли юзер оформить матч
// ─────────────────────────────────────────────
function pm5_validate_match_submission($pdo, $match_id, $user_id) {
    $stmt = $pdo->prepare("
        SELECT m.status, m.competition_id,
               m.home_club_id, m.away_club_id,
               m.home_national_team_id, m.away_national_team_id,
               u.club_id AS user_club_id
        FROM matches m
        JOIN users u ON u.id = ?
        WHERE m.id = ?
    ");
    $stmt->execute(array($user_id, $match_id));
    $row = $stmt->fetch();

    if (!$row) return array('ok' => false, 'error' => 'Матч или пользователь не найден.');

    // Проверяем окно доступности тура (opens_at / deadline)
    try {
        $timing = $pdo->prepare("
            SELECT cr.opens_at, cr.deadline
            FROM matches m
            LEFT JOIN competition_rounds cr ON cr.id = m.round_id
            WHERE m.id = ?
        ");
        $timing->execute(array($match_id));
        $t = $timing->fetch();
        if ($t) {
            $today = date('Y-m-d');
            if (!empty($t['opens_at']) && $t['opens_at'] > $today) {
                return array('ok' => false, 'error' => 'Этот тур ещё не начался. Ожидайте начала игровой недели.');
            }
            if (!empty($t['deadline']) && $t['deadline'] < date('Y-m-d H:i:s')) {
                return array('ok' => false, 'error' => 'Дедлайн этого тура истёк.');
            }
        }
    } catch (Exception $e) {
        // Колонка opens_at ещё не создана — пропускаем проверку
    }

    $status = $row['status'];
    $ptype  = pm5_comp_participant_type($pdo, (int)$row['competition_id']);
    $allowed = array('scheduled', 'technical_home', 'technical_away', 'technical_both');

    if ($ptype === 'national_team') {
        // Сторона матча — сборная; «участник» = тренер сборной.
        $home = intval($row['home_national_team_id']);
        $away = intval($row['away_national_team_id']);
        $mgr = $pdo->prepare("SELECT id, manager_id FROM national_teams WHERE id IN (?, ?)");
        $mgr->execute(array($home, $away));
        $managers = array();
        foreach ($mgr->fetchAll() as $r) $managers[(int)$r['id']] = (int)$r['manager_id'];
        $is_home = isset($managers[$home]) && $managers[$home] === (int)$user_id;
        $is_away = isset($managers[$away]) && $managers[$away] === (int)$user_id;
        if (!$is_home && !$is_away) {
            return array('ok' => false, 'error' => 'Вы не являетесь тренером сборной — участника этого матча.');
        }
        if (!in_array($status, $allowed)) {
            return array('ok' => false, 'error' => 'Этот матч уже оформлен.');
        }
        $side = $is_home ? $home : $away;
        return array('ok' => true, 'participant_type' => 'national_team',
                     'user_club_id' => $side, 'home_club_id' => $home, 'away_club_id' => $away, 'status' => $status);
    }

    $user_club = intval($row['user_club_id']);
    $home      = intval($row['home_club_id']);
    $away      = intval($row['away_club_id']);

    if ($user_club !== $home && $user_club !== $away) {
        return array('ok' => false, 'error' => 'Вы не являетесь участником этого матча.');
    }

    if (!in_array($status, $allowed)) {
        return array('ok' => false, 'error' => 'Этот матч уже оформлен.');
    }

    return array('ok' => true, 'participant_type' => 'club', 'user_club_id' => $user_club, 'home_club_id' => $home, 'away_club_id' => $away, 'status' => $status);
}

// ─────────────────────────────────────────────
// 2.1.0  Вспомогательная: личные встречи двух клубов
// ─────────────────────────────────────────────
function _pm5_h2h_compare($pdo, $competition_id, $club_a, $club_b, $win_pts, $draw_pts, $loss_pts, &$h2h_cache) {
    $cols = pm5_participant_cols(pm5_comp_participant_type($pdo, $competition_id));
    $hc = $cols['home']; $ac = $cols['away'];
    $lo = min($club_a, $club_b);
    $hi = max($club_a, $club_b);
    $key = $competition_id . '_' . $lo . '_' . $hi;
    if (!isset($h2h_cache[$key])) {
        $stmt = $pdo->prepare("
            SELECT $hc AS home_id, $ac AS away_id, home_score, away_score FROM matches
            WHERE competition_id=?
              AND (($hc=? AND $ac=?) OR ($hc=? AND $ac=?))
              AND status IN ('played','technical_home','technical_away')
        ");
        $stmt->execute(array($competition_id, $lo, $hi, $hi, $lo));
        $pts = array($lo => 0, $hi => 0);
        $gf  = array($lo => 0, $hi => 0);
        foreach ($stmt->fetchAll() as $m) {
            $home = intval($m['home_id']); $away = intval($m['away_id']);
            $hs = intval($m['home_score']); $as = intval($m['away_score']);
            $gf[$home] += $hs; $gf[$away] += $as;
            if ($hs > $as)      { $pts[$home] += $win_pts;  $pts[$away] += $loss_pts; }
            elseif ($hs < $as)  { $pts[$away] += $win_pts;  $pts[$home] += $loss_pts; }
            else                { $pts[$home] += $draw_pts; $pts[$away] += $draw_pts; }
        }
        $h2h_cache[$key] = array('pts' => $pts, 'gf' => $gf);
    }
    $d = $h2h_cache[$key];
    $pts_a = $d['pts'][$club_a]; $pts_b = $d['pts'][$club_b];
    if ($pts_a !== $pts_b) return $pts_b - $pts_a;
    $gd_a = $d['gf'][$club_a] - $d['gf'][$club_b]; // +ve = a better GD in H2H
    if ($gd_a !== 0) return -$gd_a; // a better → negative → a first
    return $d['gf'][$club_b] - $d['gf'][$club_a];
}

// ─────────────────────────────────────────────
// 2.1.1  Пересчёт турнирной таблицы
// ─────────────────────────────────────────────
function pm5_recalculate_standings($pdo, $competition_id, $group_name = null) {
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $win_pts  = $settings['win_points'];
    $draw_pts = $settings['draw_points'];
    $loss_pts = $settings['loss_points'];
    $tech_score = $settings['technical_win_score'];

    // Парсим счёт тех. победы
    $tech_parts = explode(':', $tech_score);
    $tech_win_goals  = intval($tech_parts[0]);
    $tech_loss_goals = isset($tech_parts[1]) ? intval($tech_parts[1]) : 0;

    // Тип участников (клуб/сборная) → имена колонок
    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);
    $idcol = $cols['id']; $hcol = $cols['home']; $acol = $cols['away'];

    // Для ЕК все команды — одна глобальная таблица (group_name = null в standings)
    $is_ec = ($settings['type'] === 'european_cup');

    // Получаем участников (фильтр по группе если задана)
    $sql = "SELECT cp.$idcol AS pid, cp.group_name FROM competition_participants cp WHERE cp.competition_id = ?";
    $params = array($competition_id);
    if (!$is_ec && $group_name !== null) {
        $sql .= " AND cp.group_name = ?";
        $params[] = $group_name;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $participants = $stmt->fetchAll();

    if (empty($participants)) return;

    // Получаем все завершённые матчи
    $match_sql = "SELECT m.$hcol AS home_id, m.$acol AS away_id, m.home_score, m.away_score, m.status, m.played_date
                  FROM matches m
                  WHERE m.competition_id = ? AND m.status IN ('played','technical_home','technical_away','technical_both')";
    $match_params = array($competition_id);

    // Фильтруем по участникам группы если нужно
    if ($group_name !== null) {
        $club_ids = array();
        foreach ($participants as $p) $club_ids[] = intval($p['pid']);
        if (empty($club_ids)) return;
        $placeholders = implode(',', array_fill(0, count($club_ids), '?'));
        $match_sql .= " AND (m.$hcol IN ($placeholders) AND m.$acol IN ($placeholders))";
        $match_params = array_merge($match_params, $club_ids, $club_ids);
    }

    $match_sql .= " ORDER BY m.played_date ASC, m.id ASC";
    $stmt = $pdo->prepare($match_sql);
    $stmt->execute($match_params);
    $matches = $stmt->fetchAll();

    // Инициализация статистики (ключ — id участника: клуб или сборная)
    $stats = array();
    foreach ($participants as $p) {
        $cid = intval($p['pid']);
        $grp = $is_ec ? null : $p['group_name']; // ЕК: единая таблица без групп
        $stats[$cid] = array(
            'club_id' => $cid, 'group_name' => $grp,
            'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
            'goals_for' => 0, 'goals_against' => 0, 'goal_difference' => 0,
            'points' => 0, 'technical_wins' => 0, 'technical_losses' => 0,
            'results' => array(),
        );
    }

    // Обработка матчей
    foreach ($matches as $m) {
        $home = intval($m['home_id']);
        $away = intval($m['away_id']);
        if (!isset($stats[$home]) || !isset($stats[$away])) continue;

        $status = $m['status'];
        $hs = intval($m['home_score']);
        $as = intval($m['away_score']);

        if ($status === 'technical_both') {
            // Обоюдное ТП — 0:0, 0 очков обоим
            $stats[$home]['played']++;
            $stats[$away]['played']++;
            $stats[$home]['lost']++;
            $stats[$away]['lost']++;
            $stats[$home]['technical_losses']++;
            $stats[$away]['technical_losses']++;
            $stats[$home]['results'][] = 'L';
            $stats[$away]['results'][] = 'L';
            continue;
        }

        if ($status === 'technical_home') {
            // ТП в пользу хозяев
            $hs = $tech_win_goals;
            $as = $tech_loss_goals;
            $stats[$home]['technical_wins']++;
            $stats[$away]['technical_losses']++;
        } elseif ($status === 'technical_away') {
            // ТП в пользу гостей
            $hs = $tech_loss_goals;
            $as = $tech_win_goals;
            $stats[$away]['technical_wins']++;
            $stats[$home]['technical_losses']++;
        }

        $stats[$home]['played']++;
        $stats[$away]['played']++;
        $stats[$home]['goals_for'] += $hs;
        $stats[$home]['goals_against'] += $as;
        $stats[$away]['goals_for'] += $as;
        $stats[$away]['goals_against'] += $hs;

        if ($hs > $as) {
            $stats[$home]['won']++;
            $stats[$away]['lost']++;
            $stats[$home]['points'] += $win_pts;
            $stats[$away]['points'] += $loss_pts;
            $stats[$home]['results'][] = 'W';
            $stats[$away]['results'][] = 'L';
        } elseif ($hs < $as) {
            $stats[$away]['won']++;
            $stats[$home]['lost']++;
            $stats[$away]['points'] += $win_pts;
            $stats[$home]['points'] += $loss_pts;
            $stats[$home]['results'][] = 'L';
            $stats[$away]['results'][] = 'W';
        } else {
            $stats[$home]['drawn']++;
            $stats[$away]['drawn']++;
            $stats[$home]['points'] += $draw_pts;
            $stats[$away]['points'] += $draw_pts;
            $stats[$home]['results'][] = 'D';
            $stats[$away]['results'][] = 'D';
        }
    }

    // Вычисляем goal_difference и form
    foreach ($stats as &$s) {
        $s['goal_difference'] = $s['goals_for'] - $s['goals_against'];
        $last5 = array_slice($s['results'], -5);
        $s['form'] = implode('', $last5);
    }
    unset($s);

    // Сортировка: очки → настраиваемые доп. критерии
    $tb_order = isset($settings['tiebreaker_order']) && is_array($settings['tiebreaker_order'])
        ? $settings['tiebreaker_order']
        : array('goal_difference', 'goals_for', 'wins', 'head_to_head');
    $h2h_cache   = array();
    $win_pts_s   = $win_pts;
    $draw_pts_s  = $draw_pts;
    $loss_pts_s  = $loss_pts;
    usort($stats, function($a, $b) use ($tb_order, $pdo, $competition_id, $win_pts_s, $draw_pts_s, $loss_pts_s, &$h2h_cache) {
        if ($b['points'] !== $a['points']) return $b['points'] - $a['points'];
        foreach ($tb_order as $criterion) {
            switch ($criterion) {
                case 'goal_difference':
                    if ($b['goal_difference'] !== $a['goal_difference']) return $b['goal_difference'] - $a['goal_difference'];
                    break;
                case 'goals_for':
                    if ($b['goals_for'] !== $a['goals_for']) return $b['goals_for'] - $a['goals_for'];
                    break;
                case 'wins':
                    if ($b['won'] !== $a['won']) return $b['won'] - $a['won'];
                    break;
                case 'head_to_head':
                    $cmp = _pm5_h2h_compare($pdo, $competition_id, $a['club_id'], $b['club_id'], $win_pts_s, $draw_pts_s, $loss_pts_s, $h2h_cache);
                    if ($cmp !== 0) return $cmp;
                    break;
            }
        }
        return 0;
    });

    // Присваиваем позиции
    $position = 1;
    foreach ($stats as &$s) {
        $s['position'] = $position++;
    }
    unset($s);

    // Сохраняем в БД
    $now = date('Y-m-d H:i:s');
    foreach ($stats as $s) {
        $grp = $s['group_name'];

        // Удаляем старую запись (по колонке участника соответствующего типа)
        $del = $pdo->prepare("DELETE FROM competition_standings WHERE competition_id = ? AND $idcol = ? AND (group_name = ? OR (group_name IS NULL AND ? IS NULL))");
        $del->execute(array($competition_id, $s['club_id'], $grp, $grp));

        // Вставляем новую
        $ins = $pdo->prepare("
            INSERT INTO competition_standings
            (competition_id, participant_type, $idcol, group_name, played, won, drawn, lost, goals_for, goals_against, goal_difference, points, position, form, technical_wins, technical_losses, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute(array(
            $competition_id, $ptype, $s['club_id'], $grp,
            $s['played'], $s['won'], $s['drawn'], $s['lost'],
            $s['goals_for'], $s['goals_against'], $s['goal_difference'],
            $s['points'], $s['position'], $s['form'],
            $s['technical_wins'], $s['technical_losses'], $now
        ));
    }
}

// ─────────────────────────────────────────────
// 2.1.2a Балансировщик серий Д/Г для round-robin
// ─────────────────────────────────────────────
function pm5_assign_home_away_balanced($rounds_pairs, $max_consec = 3) {
    $home_streak  = array();
    $away_streak  = array();
    $home_balance = array();
    $result       = array();

    foreach ($rounds_pairs as $pairs) {
        $round_matches = array();
        foreach ($pairs as $pair) {
            $t1 = $pair[0]; // желаемый хозяин
            $t2 = $pair[1]; // желаемый гость

            $hs1 = isset($home_streak[$t1])  ? $home_streak[$t1]  : 0;
            $as1 = isset($away_streak[$t1])  ? $away_streak[$t1]  : 0;
            $hs2 = isset($home_streak[$t2])  ? $home_streak[$t2]  : 0;
            $as2 = isset($away_streak[$t2])  ? $away_streak[$t2]  : 0;
            $b1  = isset($home_balance[$t1]) ? $home_balance[$t1] : 0;
            $b2  = isset($home_balance[$t2]) ? $home_balance[$t2] : 0;

            $swap = false;
            if ($hs1 >= $max_consec) {
                $swap = true; // t1 не может снова дома
            } elseif ($as2 >= $max_consec) {
                $swap = true; // t2 не может снова в гостях
            } elseif ($b1 > $b2 + 1 && $hs2 < $max_consec && $as1 < $max_consec) {
                $swap = true; // t1 значительно переперекошен — дать дом t2
            }
            // Нельзя менять, если меняя создадим новую проблему
            if ($swap && ($hs2 >= $max_consec || $as1 >= $max_consec)) {
                $swap = false;
            }

            $home = $swap ? $t2 : $t1;
            $away = $swap ? $t1 : $t2;

            foreach (array($home, $away) as $cid) {
                if (!isset($home_streak[$cid]))  $home_streak[$cid]  = 0;
                if (!isset($away_streak[$cid]))  $away_streak[$cid]  = 0;
                if (!isset($home_balance[$cid])) $home_balance[$cid] = 0;
            }

            $home_streak[$home]++;
            $away_streak[$home] = 0;
            $away_streak[$away]++;
            $home_streak[$away] = 0;
            $home_balance[$home]++;
            $home_balance[$away]--;

            $round_matches[] = array($home, $away);
        }
        $result[] = $round_matches;
    }

    return $result;
}

// ─────────────────────────────────────────────
// 2.1.2b Назначение Д/Г с ЖЁСТКИМ лимитом серий (не более $max_consec подряд
// дома или в гостях). В отличие от pm5_assign_home_away_balanced (мягкая
// эвристика, может растянуть серию когда обе команды зажаты), здесь идут
// рандомизированные попытки: каждая строит ориентацию пар жадно и НИКОГДА не
// допускает серию > $max_consec (упёрлись в тупик → следующая попытка). Среди
// валидных по сериям попыток берём самую сбалансированную по числу Д/Г.
// «Подряд» считается по сыгранным матчам команды — байв серию не сбрасывает.
// Если за $attempts валидной раскладки не нашлось — откат к мягкому
// балансировщику (лучше выдать что-то, чем сорвать генерацию).
// ─────────────────────────────────────────────
function pm5_assign_home_away_constrained($rounds_pairs, $max_consec = 2, $balance = true, $attempts = 3000) {
    // Сколько матчей сыграет каждая команда — для оценки баланса Д/Г.
    $games = array();
    foreach ($rounds_pairs as $pairs) {
        foreach ($pairs as $pair) {
            foreach (array($pair[0], $pair[1]) as $cid) {
                if (!isset($games[$cid])) $games[$cid] = 0;
                $games[$cid]++;
            }
        }
    }
    // Теоретический минимум суммарного дисбаланса: у команд с нечётным числом
    // игр |дома - в гостях| не может быть меньше 1.
    $min_imbalance = 0;
    foreach ($games as $g) { if ($g % 2 === 1) $min_imbalance++; }

    $best = null;
    $best_imbalance = PHP_INT_MAX;
    $no_improve = 0;          // сколько попыток подряд без улучшения баланса
    $patience   = 800;        // плато: дальше искать нет смысла, отдаём лучшее

    for ($try = 0; $try < $attempts; $try++) {
        $home_streak = array();
        $away_streak = array();
        $home_count  = array();
        $result      = array();
        $dead        = false;

        foreach ($rounds_pairs as $pairs) {
            $order = $pairs;
            shuffle($order); // разнообразие между попытками (на серии порядок не влияет)
            $round_matches = array();

            foreach ($order as $pair) {
                $a = $pair[0];
                $b = $pair[1];
                $hsa = isset($home_streak[$a]) ? $home_streak[$a] : 0;
                $asa = isset($away_streak[$a]) ? $away_streak[$a] : 0;
                $hsb = isset($home_streak[$b]) ? $home_streak[$b] : 0;
                $asb = isset($away_streak[$b]) ? $away_streak[$b] : 0;

                // A дома можно, если A не превысит серию дома, а B — серию в гостях.
                $a_home_ok = ($hsa < $max_consec) && ($asb < $max_consec);
                $b_home_ok = ($hsb < $max_consec) && ($asa < $max_consec);

                if (!$a_home_ok && !$b_home_ok) { $dead = true; break; }

                if ($a_home_ok && $b_home_ok) {
                    // Свободный выбор. Чтобы реже попадать в тупик (most-constrained-
                    // first), дом отдаём команде с более длинной ГОСТЕВОЙ серией —
                    // ей домашний матч нужнее, иначе позже её зажмёт. При равенстве —
                    // тому, у кого пока меньше домашних (баланс Д/Г), иначе рандом.
                    if ($asa > $asb)        $home = $a;
                    elseif ($asb > $asa)    $home = $b;
                    else {
                        $ha = isset($home_count[$a]) ? $home_count[$a] : 0;
                        $hb = isset($home_count[$b]) ? $home_count[$b] : 0;
                        if ($ha < $hb)     $home = $a;
                        elseif ($hb < $ha) $home = $b;
                        else               $home = (mt_rand(0, 1) === 0) ? $a : $b;
                    }
                } elseif ($a_home_ok) {
                    $home = $a;
                } else {
                    $home = $b;
                }
                $away = ($home === $a) ? $b : $a;

                foreach (array($a, $b) as $cid) {
                    if (!isset($home_streak[$cid])) $home_streak[$cid] = 0;
                    if (!isset($away_streak[$cid])) $away_streak[$cid] = 0;
                    if (!isset($home_count[$cid]))  $home_count[$cid]  = 0;
                }
                $home_streak[$home]++;
                $away_streak[$home] = 0;
                $away_streak[$away]++;
                $home_streak[$away] = 0;
                $home_count[$home]++;

                $round_matches[] = array($home, $away);
            }
            if ($dead) break;
            $result[] = $round_matches;
        }

        if ($dead) continue;        // эта попытка упёрлась — пробуем заново
        if (!$balance) return $result;

        $imbalance = 0;
        foreach ($games as $cid => $g) {
            $h = isset($home_count[$cid]) ? $home_count[$cid] : 0;
            $imbalance += abs($h - ($g - $h));
        }

        if ($imbalance <= $min_imbalance) return $result; // идеальный баланс
        if ($imbalance < $best_imbalance) {
            $best_imbalance = $imbalance;
            $best = $result;
            $no_improve = 0;
        } else {
            $no_improve++;
            if ($best !== null && $no_improve >= $patience) return $best;
        }
    }

    if ($best !== null) return $best;

    // Не нашли валидной по сериям раскладки — откатываемся к мягкой эвристике.
    return pm5_assign_home_away_balanced($rounds_pairs, $max_consec);
}

// ─────────────────────────────────────────────
// 2.1.2  Генерация расписания лиги (Round-robin)
// ─────────────────────────────────────────────
function pm5_generate_league_schedule($pdo, $competition_id) {
    $comp = $pdo->prepare("SELECT rounds_count FROM competitions WHERE id = ?");
    $comp->execute(array($competition_id));
    $row = $comp->fetch();
    if (!$row) return false;
    $rounds_count = intval($row['rounds_count']);

    // Получаем участников в случайном порядке
    $stmt = $pdo->prepare("SELECT club_id FROM competition_participants WHERE competition_id = ? AND status = 'active' ORDER BY RAND()");
    $stmt->execute(array($competition_id));
    $clubs = array();
    while ($r = $stmt->fetch()) {
        $clubs[] = intval($r['club_id']);
    }

    $n = count($clubs);
    if ($n < 2) return false;

    if ($n % 2 !== 0) {
        $clubs[] = 0; // bye
        $n++;
    }

    $now        = date('Y-m-d H:i:s');
    $num_rounds = $n - 1;

    // Проход 1: ОДИН круг round-robin (pair[0] = желаемый хозяин, pair[1] = гость).
    $single_pairs = array();
    $fixed    = $clubs[0];
    $rotating = array_slice($clubs, 1);
    for ($r = 0; $r < $num_rounds; $r++) {
        $current = array_merge(array($fixed), $rotating);
        $half    = $n / 2;
        $pairs   = array();
        for ($i = 0; $i < $half; $i++) {
            $t1 = $current[$i];
            $t2 = $current[$n - 1 - $i];
            if ($t1 === 0 || $t2 === 0) continue;
            $pairs[] = array($t1, $t2);
        }
        $single_pairs[] = $pairs;

        $last = array_pop($rotating);
        array_unshift($rotating, $last);
    }

    // Проход 2: назначаем Д/Г ОДНОМУ кругу (макс 2 подряд).
    $balanced_single = pm5_assign_home_away_constrained($single_pairs, 2, true);

    // Проход 3: сохраняем круги. Чётный круг — как есть; нечётный — ЗЕРКАЛО:
    // хозяин и гость меняются местами, чтобы ответный матч игрался на чужом поле.
    // Это даёт и зеркальность пар, и идеальный общий баланс Д/Г по двум кругам.
    for ($circle = 0; $circle < $rounds_count; $circle++) {
        $mirror = ($circle % 2 === 1);
        foreach ($balanced_single as $r => $round_matches) {
            $round_num  = $circle * $num_rounds + $r + 1;
            $round_name = "Тур {$round_num}";
            $ins_round = $pdo->prepare("
                INSERT INTO competition_rounds (competition_id, round_number, name, type, deadline, status, created_at)
                VALUES (?, ?, ?, 'league_round', NULL, 'scheduled', ?)
            ");
            $ins_round->execute(array($competition_id, $round_num, $round_name, $now));
            $round_id = intval($pdo->lastInsertId());

            foreach ($round_matches as $match) {
                $home = $mirror ? $match[1] : $match[0];
                $away = $mirror ? $match[0] : $match[1];
                $ins_match = $pdo->prepare("
                    INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at)
                    VALUES (?, ?, ?, ?, 'scheduled', ?)
                ");
                $ins_match->execute(array($competition_id, $round_id, $home, $away, $now));
            }
        }
    }

    return true;
}

// ═══════════════════════════════════════════════════════════════
// ЕВРОПЕЙСКИЙ КУБОК (ЕК) — 20 команд, 10 туров группового этапа
// ═══════════════════════════════════════════════════════════════

// ─────────────────────────────────────────────
// EC: Фиксированное расписание байвов
// Каждая команда из 20 пропускает ровно 2 тура из 10.
// 4 тима на байве каждый тур (→ 16 играют = 8 матчей).
// Команды 0-3=чемп0, 4-7=чемп1, 8-11=чемп2, 12-15=чемп3, 16-19=чемп4
// ─────────────────────────────────────────────
function _pm5_ec_bye_schedule() {
    return array(
        0  => array(0, 5),   1  => array(1, 6),   2  => array(2, 7),   3  => array(3, 8),
        4  => array(4, 9),   5  => array(0, 9),   6  => array(1, 5),   7  => array(2, 6),
        8  => array(3, 7),   9  => array(4, 8),   10 => array(0, 9),   11 => array(1, 9),
        12 => array(2, 5),   13 => array(3, 6),   14 => array(4, 7),   15 => array(0, 8),
        16 => array(1, 7),   17 => array(2, 8),   18 => array(3, 5),   19 => array(4, 6),
    );
}

// ─────────────────────────────────────────────
// EC: Подбор пар для одного тура
// Нет матчей между командами одного чемпионата.
// Предпочитает новые пары, при неудаче допускает повторы.
// ─────────────────────────────────────────────
function _pm5_ec_match_round($active, $champ_of, &$used_pairs, $attempts = 400) {
    $n = count($active);
    for ($phase = 0; $phase < 2; $phase++) { // phase 0: no repeats; phase 1: allow repeats
        for ($t = 0; $t < $attempts; $t++) {
            $pool = $active;
            shuffle($pool);
            $remaining = array_values($pool);
            $matched = array();
            $ok = true;
            while (!empty($remaining)) {
                $a = array_shift($remaining);
                $cands = $remaining;
                shuffle($cands);
                $found = false;
                foreach ($cands as $b) {
                    if ($champ_of[$a] === $champ_of[$b]) continue;
                    if ($phase === 0) {
                        $key = min($a,$b).'_'.max($a,$b);
                        if (isset($used_pairs[$key])) continue;
                    }
                    $matched[] = array($a, $b);
                    $remaining = array_values(array_filter($remaining, function($x) use ($b) { return $x !== $b; }));
                    $found = true;
                    break;
                }
                if (!$found) { $ok = false; break; }
            }
            if ($ok && count($matched) * 2 === $n) {
                foreach ($matched as $p) {
                    $used_pairs[min($p[0],$p[1]).'_'.max($p[0],$p[1])] = true;
                }
                return $matched;
            }
        }
    }
    throw new Exception('ЕК: не удалось построить расписание тура. Проверьте, что 20 участников разбиты по 5 чемпионатам.');
}

// ─────────────────────────────────────────────
// EC: Пост-коррекция баланса Д/Г — гарантирует ровно 4 дома и 4 в гостях каждой команде.
// Делает проходы по всем парам: если home-команда имеет > 4 домашних, а away < 4 — меняет.
// УСТАРЕЛО / НЕ ВЫЗЫВАЕТСЯ: выравнивало Д/Г без учёта серий и давало 3 матча подряд.
// Баланс теперь держит pm5_assign_home_away_constrained. Оставлено для истории.
function _pm5_ec_fix_home_away(&$balanced) {
    $home = array();
    foreach ($balanced as $pairs) {
        foreach ($pairs as $p) {
            if (!isset($home[$p[0]])) $home[$p[0]] = 0;
            if (!isset($home[$p[1]])) $home[$p[1]] = 0;
            $home[$p[0]]++;
        }
    }
    for ($pass = 0; $pass < 30; $pass++) {
        $changed = false;
        foreach ($balanced as $ri => &$pairs) {
            foreach ($pairs as $pi => &$pair) {
                $h = $pair[0]; $a = $pair[1];
                if ($home[$h] > 4 && $home[$a] < 4) {
                    $pair = array($a, $h);
                    $home[$h]--;
                    $home[$a]++;
                    $changed = true;
                }
            }
            unset($pair);
        }
        unset($pairs);
        if (!$changed) break;
    }
}

// EC: Генерация группового этапа (10 туров, 8 матчей каждый)
// Участники должны иметь group_name = название чемпионата (5 групп по 4 команды)
// ─────────────────────────────────────────────
function pm5_generate_ec_schedule($pdo, $competition_id) {
    $stmt = $pdo->prepare("SELECT club_id, group_name FROM competition_participants WHERE competition_id=? AND status='active' ORDER BY group_name, club_id");
    $stmt->execute(array($competition_id));
    $participants = $stmt->fetchAll();

    if (count($participants) !== 20) {
        throw new Exception('ЕК: нужно ровно 20 участников, найдено ' . count($participants) . '.');
    }

    $champ_clubs = array();
    foreach ($participants as $p) {
        $gn = $p['group_name'] !== null ? $p['group_name'] : 'default';
        $champ_clubs[$gn][] = intval($p['club_id']);
    }
    if (count($champ_clubs) !== 5) {
        throw new Exception('ЕК: нужно 5 чемпионатов (5 разных group_name). Найдено: ' . count($champ_clubs) . '.');
    }

    foreach ($champ_clubs as &$cl) shuffle($cl);
    unset($cl);

    $teams = array();
    $champ_of = array();
    $ci = 0;
    foreach ($champ_clubs as $clubs) {
        foreach ($clubs as $club_id) { $teams[] = $club_id; $champ_of[] = $ci; }
        $ci++;
    }

    $byes = _pm5_ec_bye_schedule();
    $round_byes = array_fill(0, 10, array());
    foreach ($byes as $tidx => $bye_rounds) {
        foreach ($bye_rounds as $r) $round_byes[$r][] = $tidx;
    }

    $used_pairs = array();
    $rounds_pairs = array();
    for ($r = 0; $r < 10; $r++) {
        $bye_set = $round_byes[$r];
        $active = array();
        for ($i = 0; $i < 20; $i++) {
            if (!in_array($i, $bye_set)) $active[] = $i;
        }
        $pairs_idx = _pm5_ec_match_round($active, $champ_of, $used_pairs);
        $rounds_pairs[$r] = array();
        foreach ($pairs_idx as $p) {
            $rounds_pairs[$r][] = array($teams[$p[0]], $teams[$p[1]]);
        }
    }

    // Жёсткий лимит серий (макс 2 подряд) + баланс 4 дома / 4 в гостях.
    // Раньше тут был pm5_assign_home_away_balanced + _pm5_ec_fix_home_away,
    // но fix-проход выравнивал Д/Г не глядя на серии и давал 3 игры подряд.
    $balanced = pm5_assign_home_away_constrained($rounds_pairs, 2, true);

    $now = date('Y-m-d H:i:s');
    $settings = pm5_get_competition_settings($pdo, $competition_id);

    foreach ($balanced as $r => $matches) {
        $rnum = $r + 1;
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at) VALUES (?,?,'Тур ".$rnum." ЕК','ec_group','scheduled',?)")->execute(array($competition_id, $rnum, $now));
        $rid = intval($pdo->lastInsertId());
        foreach ($matches as $m) {
            $pdo->prepare("INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at) VALUES (?,?,?,?,'scheduled',?)")->execute(array($competition_id, $rid, $m[0], $m[1], $now));
        }
    }

    // Плейсхолдер-туры для плей-офф стадий — без матчей. Будут заполнены
    // pm5_advance_ec_from_* после закрытия предыдущей стадии.
    $placeholder_rounds = array(
        array(11, 'Плей-офф (1 матч)',   'ec_playoff', array('ec_leg' => 1)),
        array(12, 'Плей-офф (2 матч)',   'ec_playoff', array('ec_leg' => 2)),
        array(13, '1/4 финала (1 матч)', 'ec_qf',      array('ec_leg' => 1)),
        array(14, '1/4 финала (2 матч)', 'ec_qf',      array('ec_leg' => 2)),
        array(15, '1/2 финала (1 матч)', 'ec_sf',      array('ec_leg' => 1)),
        array(16, '1/2 финала (2 матч)', 'ec_sf',      array('ec_leg' => 2)),
        array(17, 'Финал ЕК',            'ec_final',   null),
    );
    $ins_round = $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,?,?,'scheduled',?,?)");
    foreach ($placeholder_rounds as $pr) {
        $ins_round->execute(array($competition_id, $pr[0], $pr[1], $pr[2], $pr[3] !== null ? json_encode($pr[3]) : null, $now));
    }
    return true;
}

// Возвращает id тура по round_number в данном соревновании, либо 0.
function _pm5_ec_round_id_by_number($pdo, $competition_id, $round_number) {
    $stmt = $pdo->prepare("SELECT id FROM competition_rounds WHERE competition_id = ? AND round_number = ? LIMIT 1");
    $stmt->execute(array(intval($competition_id), intval($round_number)));
    $row = $stmt->fetch();
    return $row ? intval($row['id']) : 0;
}

// Создаёт недостающие туры-плейсхолдеры плей-офф для ЕК (11-17).
// Безопасно вызывать многократно: проверяет существование каждого тура.
function pm5_ensure_ec_placeholders($pdo, $competition_id) {
    $competition_id = intval($competition_id);
    $check = $pdo->prepare("SELECT type FROM competitions WHERE id = ? LIMIT 1");
    $check->execute(array($competition_id));
    $row = $check->fetch();
    if (!$row || $row['type'] !== 'european_cup') return 0;

    $placeholders = array(
        array(11, 'Плей-офф (1 матч)',   'ec_playoff', array('ec_leg' => 1)),
        array(12, 'Плей-офф (2 матч)',   'ec_playoff', array('ec_leg' => 2)),
        array(13, '1/4 финала (1 матч)', 'ec_qf',      array('ec_leg' => 1)),
        array(14, '1/4 финала (2 матч)', 'ec_qf',      array('ec_leg' => 2)),
        array(15, '1/2 финала (1 матч)', 'ec_sf',      array('ec_leg' => 1)),
        array(16, '1/2 финала (2 матч)', 'ec_sf',      array('ec_leg' => 2)),
        array(17, 'Финал ЕК',            'ec_final',   null),
    );
    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,?,?,'scheduled',?,?)");
    $added = 0;
    foreach ($placeholders as $p) {
        if (_pm5_ec_round_id_by_number($pdo, $competition_id, $p[0]) > 0) continue;
        $ins->execute(array($competition_id, $p[0], $p[1], $p[2], $p[3] !== null ? json_encode($p[3]) : null, $now));
        $added++;
    }
    return $added;
}

// ─────────────────────────────────────────────
// EC: Определение победителей двухматчевого противостояния
// Матчи в leg1 и leg2 сопоставляются по порядку создания (id ASC).
// При равенстве агрегата играются доп. время и пенальти во 2-м матче —
// победитель определяется по home_pen/away_pen 2-го матча.
// ─────────────────────────────────────────────
function _pm5_ec_two_leg_winners($pdo, $leg1_id, $leg2_id, $tw_score) {
    $parts = explode(':', $tw_score);
    $tw_w = intval($parts[0]);
    $tw_l = isset($parts[1]) ? intval($parts[1]) : 0;

    $load = function($rid) use ($pdo) {
        $st = $pdo->prepare("SELECT home_club_id, away_club_id, home_score, away_score, home_pen, away_pen, status FROM matches WHERE round_id=? ORDER BY id ASC");
        $st->execute(array($rid));
        return $st->fetchAll();
    };
    $goals = function($m) use ($tw_w, $tw_l) {
        $s = $m['status'];
        if ($s === 'technical_home') return array($tw_w, $tw_l);
        if ($s === 'technical_away') return array($tw_l, $tw_w);
        return array(intval($m['home_score']), intval($m['away_score']));
    };

    $leg1 = $load($leg1_id);
    $leg2 = $load($leg2_id);
    $winners = array();
    for ($i = 0; $i < count($leg1); $i++) {
        if (!isset($leg2[$i])) break;
        $g1 = $goals($leg1[$i]);
        $g2 = $goals($leg2[$i]);
        // Club A = home in leg1 = away in leg2
        $club_a = intval($leg1[$i]['home_club_id']);
        $club_b = intval($leg1[$i]['away_club_id']);
        $agg_a = $g1[0] + $g2[1];
        $agg_b = $g1[1] + $g2[0];
        if ($agg_a > $agg_b) {
            $winners[] = $club_a;
        } elseif ($agg_b > $agg_a) {
            $winners[] = $club_b;
        } else {
            // Ничья по сумме — играются доп. время и пенальти во 2-м матче.
            // Победитель = тот, у кого больше пенальти в leg2.
            // leg2 home = club_b (сеяный), leg2 away = club_a (несеяный).
            $hp = isset($leg2[$i]['home_pen']) && $leg2[$i]['home_pen'] !== null ? intval($leg2[$i]['home_pen']) : null;
            $ap = isset($leg2[$i]['away_pen']) && $leg2[$i]['away_pen'] !== null ? intval($leg2[$i]['away_pen']) : null;
            if ($hp !== null && $ap !== null && $hp !== $ap) {
                $winners[] = ($hp > $ap) ? intval($leg2[$i]['home_club_id']) : intval($leg2[$i]['away_club_id']);
            } else {
                // Пенальти не введены или равны — пара ещё не разрешена.
                // Возвращаем неполный список, вызывающая функция увидит count() < ожидаемого.
                return $winners;
            }
        }
    }
    return $winners;
}

// ─────────────────────────────────────────────
// EC: Продвижение из группового этапа → плей-офф 1/8
// Топ-4 → напрямую в 1/4; места 5-12 → жеребьёвка 1/8
// ─────────────────────────────────────────────
function pm5_advance_ec_from_groups($pdo, $competition_id) {
    pm5_recalculate_standings($pdo, $competition_id);

    $stmt = $pdo->prepare("SELECT club_id FROM competition_standings WHERE competition_id=? ORDER BY position ASC LIMIT 12");
    $stmt->execute(array($competition_id));
    $top12 = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
    if (count($top12) < 12) throw new Exception('ЕК: недостаточно команд в таблице.');

    $top4      = array_slice($top12, 0, 4);   // места 1-4
    $seeded    = array_slice($top12, 4, 4);   // места 5-8 (сеяные)
    $unseeded  = array_slice($top12, 8, 4);   // места 9-12 (несеяные)

    // Группа A (сеяные 5,6 vs несеяные 11,12) → победители в 1/4 против мест 3,4
    // Группа B (сеяные 7,8 vs несеяные 9,10)  → победители в 1/4 против мест 1,2
    $sA = array($seeded[0], $seeded[1]);     shuffle($sA);
    $uA = array($unseeded[2], $unseeded[3]); shuffle($uA);
    $sB = array($seeded[2], $seeded[3]);     shuffle($sB);
    $uB = array($unseeded[0], $unseeded[1]); shuffle($uB);

    $ties = array(
        array('ec_group' => 'A', 'seeded' => $sA[0], 'unseeded' => $uA[0]),
        array('ec_group' => 'A', 'seeded' => $sA[1], 'unseeded' => $uA[1]),
        array('ec_group' => 'B', 'seeded' => $sB[0], 'unseeded' => $uB[0]),
        array('ec_group' => 'B', 'seeded' => $sB[1], 'unseeded' => $uB[1]),
    );

    $now = date('Y-m-d H:i:s');
    // Туры-плейсхолдеры уже созданы pm5_generate_ec_schedule. Если их нет
    // (старое соревнование без плейсхолдеров) — создаём на лету.
    $leg1_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 11);
    if (!$leg1_id) {
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'Плей-офф (1 матч)','ec_playoff','scheduled',?,?)")->execute(array($competition_id, 11, json_encode(array('ec_leg' => 1)), $now));
        $leg1_id = intval($pdo->lastInsertId());
    }
    $leg2_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 12);
    if (!$leg2_id) {
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'Плей-офф (2 матч)','ec_playoff','scheduled',?,?)")->execute(array($competition_id, 12, json_encode(array('ec_leg' => 2)), $now));
        $leg2_id = intval($pdo->lastInsertId());
    }
    // На случай повторного запуска — чистим возможные старые матчи в этих турах.
    $pdo->prepare("DELETE FROM matches WHERE competition_id = ? AND round_id IN (?, ?)")->execute(array($competition_id, $leg1_id, $leg2_id));

    $ins = $pdo->prepare("INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at) VALUES (?,?,?,?,'scheduled',?)");
    foreach ($ties as $tie) {
        $ins->execute(array($competition_id, $leg1_id, $tie['unseeded'], $tie['seeded'],   $now)); // несеяный дома в 1-м матче
        $ins->execute(array($competition_id, $leg2_id, $tie['seeded'],   $tie['unseeded'], $now)); // сеяный дома во 2-м матче
    }

    _pm5_ec_save_bracket($pdo, $competition_id, array(
        'top4'             => $top4,
        'playoff_ties'     => $ties,
        'playoff_leg1_id'  => $leg1_id,
        'playoff_leg2_id'  => $leg2_id,
    ));
    return true;
}

// ─────────────────────────────────────────────
// EC: Продвижение из плей-офф 1/8 → 1/4 финала
// ─────────────────────────────────────────────
function pm5_advance_ec_from_playoff($pdo, $competition_id) {
    $bracket = _pm5_ec_load_bracket($pdo, $competition_id);
    if (empty($bracket['playoff_leg1_id'])) throw new Exception('ЕК: данные плей-офф не найдены.');

    $_s = pm5_get_competition_settings($pdo, $competition_id); $tw = $_s['technical_win_score'];
    $winners = _pm5_ec_two_leg_winners($pdo, $bracket['playoff_leg1_id'], $bracket['playoff_leg2_id'], $tw);
    if (count($winners) !== 4) throw new Exception('ЕК: плей-офф не завершён (' . count($winners) . '/4 победителей).');

    // winners[0,1] = группа A → против мест 3,4; winners[2,3] = группа B → против мест 1,2
    $top4 = $bracket['top4'];
    $pool_A = array($winners[0], $winners[1]); shuffle($pool_A);
    $pool_B = array($winners[2], $winners[3]); shuffle($pool_B);
    $seed_A = array($top4[2], $top4[3]);       shuffle($seed_A); // места 3,4
    $seed_B = array($top4[0], $top4[1]);       shuffle($seed_B); // места 1,2

    $qf_ties = array(
        array('seeded' => $seed_A[0], 'unseeded' => $pool_A[0]),
        array('seeded' => $seed_A[1], 'unseeded' => $pool_A[1]),
        array('seeded' => $seed_B[0], 'unseeded' => $pool_B[0]),
        array('seeded' => $seed_B[1], 'unseeded' => $pool_B[1]),
    );

    $now = date('Y-m-d H:i:s');
    $qf1_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 13);
    if (!$qf1_id) {
        $next = _pm5_ec_next_round_number($pdo, $competition_id);
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'1/4 финала (1 матч)','ec_qf','scheduled',?,?)")->execute(array($competition_id, $next, json_encode(array('ec_leg' => 1)), $now));
        $qf1_id = intval($pdo->lastInsertId());
    }
    $qf2_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 14);
    if (!$qf2_id) {
        $next = _pm5_ec_next_round_number($pdo, $competition_id);
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'1/4 финала (2 матч)','ec_qf','scheduled',?,?)")->execute(array($competition_id, $next, json_encode(array('ec_leg' => 2)), $now));
        $qf2_id = intval($pdo->lastInsertId());
    }
    $pdo->prepare("DELETE FROM matches WHERE competition_id = ? AND round_id IN (?, ?)")->execute(array($competition_id, $qf1_id, $qf2_id));

    $ins = $pdo->prepare("INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at) VALUES (?,?,?,?,'scheduled',?)");
    foreach ($qf_ties as $tie) {
        $ins->execute(array($competition_id, $qf1_id, $tie['unseeded'], $tie['seeded'],   $now));
        $ins->execute(array($competition_id, $qf2_id, $tie['seeded'],   $tie['unseeded'], $now));
    }

    $bracket['qf_ties'] = $qf_ties; $bracket['qf_leg1_id'] = $qf1_id; $bracket['qf_leg2_id'] = $qf2_id;
    _pm5_ec_save_bracket($pdo, $competition_id, $bracket);
    return true;
}

// ─────────────────────────────────────────────
// EC: Продвижение из 1/4 → 1/2 финала
// ─────────────────────────────────────────────
function pm5_advance_ec_from_qf($pdo, $competition_id) {
    $bracket = _pm5_ec_load_bracket($pdo, $competition_id);
    if (empty($bracket['qf_leg1_id'])) throw new Exception('ЕК: данные 1/4 финала не найдены.');

    $_s = pm5_get_competition_settings($pdo, $competition_id); $tw = $_s['technical_win_score'];
    $winners = _pm5_ec_two_leg_winners($pdo, $bracket['qf_leg1_id'], $bracket['qf_leg2_id'], $tw);
    if (count($winners) !== 4) throw new Exception('ЕК: 1/4 финала не завершён.');

    shuffle($winners);
    $now = date('Y-m-d H:i:s');
    $sf1_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 15);
    if (!$sf1_id) {
        $next = _pm5_ec_next_round_number($pdo, $competition_id);
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'1/2 финала (1 матч)','ec_sf','scheduled',?,?)")->execute(array($competition_id, $next, json_encode(array('ec_leg' => 1)), $now));
        $sf1_id = intval($pdo->lastInsertId());
    }
    $sf2_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 16);
    if (!$sf2_id) {
        $next = _pm5_ec_next_round_number($pdo, $competition_id);
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at) VALUES (?,?,'1/2 финала (2 матч)','ec_sf','scheduled',?,?)")->execute(array($competition_id, $next, json_encode(array('ec_leg' => 2)), $now));
        $sf2_id = intval($pdo->lastInsertId());
    }
    $pdo->prepare("DELETE FROM matches WHERE competition_id = ? AND round_id IN (?, ?)")->execute(array($competition_id, $sf1_id, $sf2_id));

    $ins = $pdo->prepare("INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at) VALUES (?,?,?,?,'scheduled',?)");
    // Пара 1: winners[0] vs winners[1]
    $ins->execute(array($competition_id, $sf1_id, $winners[0], $winners[1], $now));
    $ins->execute(array($competition_id, $sf2_id, $winners[1], $winners[0], $now)); // реверс для 2-го матча
    // Пара 2: winners[2] vs winners[3]
    $ins->execute(array($competition_id, $sf1_id, $winners[2], $winners[3], $now));
    $ins->execute(array($competition_id, $sf2_id, $winners[3], $winners[2], $now));

    $bracket['sf_leg1_id'] = $sf1_id; $bracket['sf_leg2_id'] = $sf2_id;
    _pm5_ec_save_bracket($pdo, $competition_id, $bracket);
    return true;
}

// ─────────────────────────────────────────────
// EC: Продвижение из 1/2 → Финал
// ─────────────────────────────────────────────
function pm5_advance_ec_from_sf($pdo, $competition_id) {
    $bracket = _pm5_ec_load_bracket($pdo, $competition_id);
    if (empty($bracket['sf_leg1_id'])) throw new Exception('ЕК: данные 1/2 финала не найдены.');

    $_s = pm5_get_competition_settings($pdo, $competition_id); $tw = $_s['technical_win_score'];
    $winners = _pm5_ec_two_leg_winners($pdo, $bracket['sf_leg1_id'], $bracket['sf_leg2_id'], $tw);
    if (count($winners) !== 2) throw new Exception('ЕК: 1/2 финала не завершён.');

    shuffle($winners);
    $now = date('Y-m-d H:i:s');
    $final_id = _pm5_ec_round_id_by_number($pdo, $competition_id, 17);
    if (!$final_id) {
        $next = _pm5_ec_next_round_number($pdo, $competition_id);
        $pdo->prepare("INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at) VALUES (?,?,'Финал ЕК','ec_final','scheduled',?)")->execute(array($competition_id, $next, $now));
        $final_id = intval($pdo->lastInsertId());
    }
    $pdo->prepare("DELETE FROM matches WHERE competition_id = ? AND round_id = ?")->execute(array($competition_id, $final_id));
    $pdo->prepare("INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at) VALUES (?,?,?,?,'scheduled',?)")->execute(array($competition_id, $final_id, $winners[0], $winners[1], $now));

    $bracket['final_id'] = $final_id;
    _pm5_ec_save_bracket($pdo, $competition_id, $bracket);
    return true;
}

// ─────────────────────────────────────────────
// EC: Вспомогательные функции работы с настройками
// ─────────────────────────────────────────────
function _pm5_ec_load_bracket($pdo, $competition_id) {
    $stmt = $pdo->prepare("SELECT CAST(settings AS CHAR) FROM competitions WHERE id=?");
    $stmt->execute(array($competition_id));
    $settings = json_decode($stmt->fetchColumn(), true);
    return isset($settings['ec_bracket']) ? $settings['ec_bracket'] : array();
}

function _pm5_ec_save_bracket($pdo, $competition_id, $bracket) {
    $stmt = $pdo->prepare("SELECT CAST(settings AS CHAR) FROM competitions WHERE id=?");
    $stmt->execute(array($competition_id));
    $settings = json_decode($stmt->fetchColumn(), true);
    if (!is_array($settings)) $settings = array();
    $settings['ec_bracket'] = $bracket;
    $pdo->prepare("UPDATE competitions SET settings=?, updated_at=NOW() WHERE id=?")->execute(array(json_encode($settings), $competition_id));
}

function _pm5_ec_next_round_number($pdo, $competition_id) {
    $stmt = $pdo->prepare("SELECT COALESCE(MAX(round_number), 0) + 1 FROM competition_rounds WHERE competition_id=?");
    $stmt->execute(array($competition_id));
    return intval($stmt->fetchColumn());
}

// ─────────────────────────────────────────────
// 2.1.3  Генерация сетки плей-офф (кубок)
// ─────────────────────────────────────────────
function pm5_generate_cup_bracket($pdo, $competition_id) {
    // Участники по seed
    $stmt = $pdo->prepare("
        SELECT club_id, seed FROM competition_participants
        WHERE competition_id = ? AND status = 'active'
        ORDER BY seed ASC, RAND()
    ");
    $stmt->execute(array($competition_id));
    $clubs = array();
    while ($r = $stmt->fetch()) {
        $clubs[] = intval($r['club_id']);
    }

    $n = count($clubs);
    if ($n < 2) return false;

    // Расширяем до ближайшей степени двойки (bye)
    $bracket_size = 1;
    while ($bracket_size < $n) $bracket_size *= 2;

    // Заполняем bye (0)
    while (count($clubs) < $bracket_size) {
        $clubs[] = 0;
    }

    $now = date('Y-m-d H:i:s');
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $has_third = !empty($settings['third_place_match']);

    // Определяем названия раундов
    $total_rounds = intval(log($bracket_size, 2));
    $round_names = array();
    for ($i = 0; $i < $total_rounds; $i++) {
        $remaining = $bracket_size / pow(2, $i);
        if ($remaining == 2) $round_names[$i] = 'Финал';
        elseif ($remaining == 4) $round_names[$i] = '1/2 финала';
        elseif ($remaining == 8) $round_names[$i] = '1/4 финала';
        elseif ($remaining == 16) $round_names[$i] = '1/8 финала';
        elseif ($remaining == 32) $round_names[$i] = '1/16 финала';
        else $round_names[$i] = "Раунд " . ($i + 1);
    }

    // Создаём первый раунд
    $round_number = 1;
    $round_type = ($total_rounds === 1) ? 'final' : 'knockout';
    $ins_round = $pdo->prepare("
        INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?)
    ");
    $ins_round->execute(array($competition_id, $round_number, $round_names[0], $round_type, $now));
    $round_id = intval($pdo->lastInsertId());

    // Двухматчевые пары — только в НЕфинальных раундах (финал всегда один матч).
    $two_legs = !empty($settings['two_legs']);
    $first_two_legs = $two_legs && ($round_type !== 'final');

    // Создаём матчи первого раунда. При двухматчевых парах для каждой пары —
    // два матча подряд (1-й матч + ответный со сменой поля), победитель по сумме.
    $ins_match = $pdo->prepare("
        INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?)
    ");
    $half = $bracket_size / 2;
    for ($i = 0; $i < $half; $i++) {
        $home = $clubs[$i];
        $away = $clubs[$bracket_size - 1 - $i];

        if ($home === 0 && $away === 0) continue;

        // Bye — автоматическая победа, матч не создаём
        if ($away === 0 || $home === 0) continue;

        $ins_match->execute(array($competition_id, $round_id, $home, $away, $now));
        if ($first_two_legs) {
            $ins_match->execute(array($competition_id, $round_id, $away, $home, $now));
        }
    }

    // Создаём пустые раунды для следующих стадий
    for ($i = 1; $i < $total_rounds; $i++) {
        $round_number++;
        $round_type = ($i === $total_rounds - 1) ? 'final' : 'knockout';
        $ins_round = $pdo->prepare("
            INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at)
            VALUES (?, ?, ?, ?, 'scheduled', ?)
        ");
        $ins_round->execute(array($competition_id, $round_number, $round_names[$i], $round_type, $now));
    }

    // Матч за 3-е место
    if ($has_third && $total_rounds >= 2) {
        $round_number++;
        $ins_round = $pdo->prepare("
            INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at)
            VALUES (?, ?, 'Матч за 3-е место', 'third_place', 'scheduled', ?)
        ");
        $ins_round->execute(array($competition_id, $round_number, $now));
    }

    return true;
}

// ─────────────────────────────────────────────
// 2.1.3b  Кубок лиги (квалификация → 1/4 → 1/2 → Финал)
// ─────────────────────────────────────────────
// Формат: часть команд (худшие по посеву) играет Квалификацию, победители
// добавляются к прямым участникам и составляют сетку ровно из 8 команд
// (1/4 → 1/2 → Финал). Число квалов = 2*(команд−8): 10 команд → 4 (2 пары),
// 12 команд → 8 (4 пары). Формат каждой стадии (1 или 2 матча) задаётся
// в settings.lc_legs = {qual, qf, sf, final}. Финал всегда один матч, если
// явно не задано иное. Отбор в квалы — по seed (в след. сезоне: N последних
// команд таблицы прошлого сезона).

/** Кубок лиги? (флаг settings.league_cup) */
function pm5_is_league_cup($settings) {
    return !empty($settings['league_cup']);
}

/** Стадия ('qual'|'qf'|'sf'|'final'|null) по имени раунда кубка лиги. */
function pm5_lc_stage_of_round($name) {
    if ($name === 'Квалификация') return 'qual';
    if ($name === '1/4 финала')   return 'qf';
    if ($name === '1/2 финала')   return 'sf';
    if ($name === 'Финал')        return 'final';
    return null;
}

/** Число матчей стадии (1 или 2) из settings.lc_legs. По умолчанию 1. */
function pm5_lc_legs($settings, $stage) {
    $legs = (isset($settings['lc_legs']) && is_array($settings['lc_legs'])) ? $settings['lc_legs'] : array();
    if ($stage !== null && isset($legs[$stage]) && intval($legs[$stage]) === 2) return 2;
    return 1;
}

/**
 * Результат кубкового раунда (только клубы): победители/проигравшие с учётом
 * одно- и двухматчевого формата, тех. результата, выездного гола и пенальти.
 * Возвращает array('winners'=>[], 'losers'=>[], 'resolved'=>bool). resolved=true,
 * если ВСЕ пары/матчи раунда имеют определённого победителя.
 */
function pm5_cup_round_result($pdo, $round_id, $two_legs, $away_goals, $tw_w, $tw_l) {
    $eff = function($m) use ($tw_w, $tw_l) {
        $s = $m['status'];
        if ($s === 'technical_home') return array($tw_w, $tw_l);
        if ($s === 'technical_away') return array($tw_l, $tw_w);
        if ($s === 'technical_both') return array(0, 0);
        return array(intval($m['home_score']), intval($m['away_score']));
    };
    $out = array('winners' => array(), 'losers' => array(), 'resolved' => false);

    $stmt = $pdo->prepare("
        SELECT home_club_id AS home_id, away_club_id AS away_id,
               home_score, away_score, home_pen, away_pen, status
        FROM matches WHERE round_id = ? ORDER BY id ASC
    ");
    $stmt->execute(array($round_id));
    $ms = $stmt->fetchAll();
    if (empty($ms)) return $out;

    if ($two_legs) {
        $ties = (int)floor(count($ms) / 2);
        if ($ties < 1) return $out;
        $ok = true;
        for ($t = 0; $t < $ties; $t++) {
            $leg1 = $ms[$t * 2];
            $leg2 = $ms[$t * 2 + 1];
            $a = intval($leg1['home_id']); // дома в 1-м, в гостях во 2-м
            $b = intval($leg1['away_id']);
            $g1 = $eff($leg1);
            $g2 = $eff($leg2);
            $agg_a = $g1[0] + $g2[1];
            $agg_b = $g1[1] + $g2[0];
            $win = null;
            if     ($agg_a > $agg_b) $win = $a;
            elseif ($agg_b > $agg_a) $win = $b;
            else {
                if ($away_goals) {
                    $away_a = $g2[1]; $away_b = $g1[1];
                    if     ($away_a > $away_b) $win = $a;
                    elseif ($away_b > $away_a) $win = $b;
                }
                if ($win === null) {
                    $hp = ($leg2['home_pen'] !== null) ? intval($leg2['home_pen']) : null;
                    $ap = ($leg2['away_pen'] !== null) ? intval($leg2['away_pen']) : null;
                    if ($hp !== null && $ap !== null && $hp !== $ap) {
                        $win = ($hp > $ap) ? intval($leg2['home_id']) : intval($leg2['away_id']);
                    }
                }
            }
            if ($win === null) { $ok = false; continue; }
            $out['winners'][] = $win;
            $out['losers'][]  = ($win === $a) ? $b : $a;
        }
        $out['resolved'] = $ok && (count($out['winners']) === $ties);
    } else {
        $ok = true;
        foreach ($ms as $m) {
            if ($m['status'] === 'scheduled') { $ok = false; continue; }
            $g = $eff($m);
            $h = intval($m['home_id']); $aw = intval($m['away_id']);
            if     ($g[0] > $g[1]) { $out['winners'][] = $h;  $out['losers'][] = $aw; }
            elseif ($g[1] > $g[0]) { $out['winners'][] = $aw; $out['losers'][] = $h;  }
            else {
                $hp = ($m['home_pen'] !== null) ? intval($m['home_pen']) : null;
                $ap = ($m['away_pen'] !== null) ? intval($m['away_pen']) : null;
                if ($hp !== null && $ap !== null && $hp !== $ap) {
                    $out['winners'][] = ($hp > $ap) ? $h : $aw;
                    $out['losers'][]  = ($hp > $ap) ? $aw : $h;
                } else { $ok = false; }
            }
        }
        $out['resolved'] = $ok && (count($out['winners']) === count($ms));
    }
    return $out;
}

/** Разбор счёта тех. победы '3:0' → array($w, $l). */
function pm5_tw_parts($settings) {
    $p = explode(':', (string)$settings['technical_win_score']);
    return array(intval($p[0]), isset($p[1]) ? intval($p[1]) : 0);
}

/**
 * Генерация кубка лиги. Создаёт раунды Квалификация (если нужна) + сетку из 8.
 */
function pm5_generate_league_cup($pdo, $competition_id) {
    $competition_id = intval($competition_id);
    $stmt = $pdo->prepare("
        SELECT club_id FROM competition_participants
        WHERE competition_id = ? AND status = 'active'
        ORDER BY (seed IS NULL) ASC, seed ASC, RAND()
    ");
    $stmt->execute(array($competition_id));
    $ids = array();
    while ($r = $stmt->fetch()) $ids[] = intval($r['club_id']);
    $M = count($ids);
    if ($M < 2) return false;

    $settings = pm5_get_competition_settings($pdo, $competition_id);

    // Кол-во команд в квалификации: 2*(M-8). Победители (M-8) + прямые (16-M) = 8.
    $qual_count = 2 * ($M - 8);
    if ($qual_count < 0) $qual_count = 0;
    if ($qual_count > $M) return false;
    $direct_count = $M - $qual_count;
    $bracket = $direct_count + (int)($qual_count / 2);
    $p2 = 1; while ($p2 < $bracket) $p2 *= 2;
    if ($p2 !== $bracket || $bracket < 2) return false; // сетка должна быть степенью двойки

    $now = date('Y-m-d H:i:s');
    $ins_round = $pdo->prepare("
        INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?, ?)
    ");
    $ins_match = $pdo->prepare("
        INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?)
    ");
    $round_number = 0;

    // Квалификация: худшие qual_count по посеву.
    if ($qual_count >= 2) {
        $round_number++;
        $ins_round->execute(array($competition_id, $round_number, 'Квалификация', 'playoff',
            json_encode(array('stage' => 'lc_playin')), $now));
        $qr_id = intval($pdo->lastInsertId());
        $qual_teams = array_slice($ids, $direct_count);
        $two = (pm5_lc_legs($settings, 'qual') === 2);
        foreach (pm5_pair_high_low($qual_teams) as $pair) {
            $ins_match->execute(array($competition_id, $qr_id, $pair[0], $pair[1], $now));
            if ($two) $ins_match->execute(array($competition_id, $qr_id, $pair[1], $pair[0], $now));
        }
    }

    // Сетка (1/4 → 1/2 → Финал для bracket=8). Пустые раунды, заполняются позже.
    $ko = intval(log($bracket, 2));
    $first_ko_round_id = null;
    for ($i = 0; $i < $ko; $i++) {
        $round_number++;
        $remaining = $bracket / pow(2, $i);
        $stage = ($remaining == 2) ? 'final' : (($remaining == 4) ? 'sf' : (($remaining == 8) ? 'qf' : null));
        $name = pm5_lc_stage_round_name($stage);
        if ($name === null) $name = '1/' . ($remaining / 2) . ' финала';
        $type = ($i === $ko - 1) ? 'final' : 'knockout';
        $ins_round->execute(array($competition_id, $round_number, $name, $type, null, $now));
        if ($i === 0) $first_ko_round_id = intval($pdo->lastInsertId());
    }

    // Без квалификации (M=8) — заполняем первый раунд сразу по посеву.
    if ($qual_count < 2 && $first_ko_round_id !== null) {
        $stage0 = ($bracket == 2) ? 'final' : (($bracket == 4) ? 'sf' : 'qf');
        $two = (pm5_lc_legs($settings, $stage0) === 2);
        foreach (pm5_pair_high_low($ids) as $pair) {
            $ins_match->execute(array($competition_id, $first_ko_round_id, $pair[0], $pair[1], $now));
            if ($two) $ins_match->execute(array($competition_id, $first_ko_round_id, $pair[1], $pair[0], $now));
        }
    }
    return true;
}

/**
 * Достраивает 1/4 финала кубка лиги ПОСЛЕ квалификации: прямые участники
 * (все, кроме игравших квалы) + победители квалов → сетка из 8.
 */
function pm5_build_league_cup_qf($pdo, $competition_id) {
    $competition_id = intval($competition_id);
    $settings = pm5_get_competition_settings($pdo, $competition_id);

    // Квалификационный раунд (meta.stage = lc_playin).
    $stmt = $pdo->prepare("
        SELECT id, round_number, name FROM competition_rounds
        WHERE competition_id = ? AND type = 'playoff'
        ORDER BY round_number ASC LIMIT 1
    ");
    $stmt->execute(array($competition_id));
    $qr = $stmt->fetch();
    if (!$qr) return false;
    $qr_id = intval($qr['id']);

    // Команды, игравшие квалы.
    $qt = $pdo->prepare("
        SELECT home_club_id AS c FROM matches WHERE round_id = ?
        UNION SELECT away_club_id FROM matches WHERE round_id = ?
    ");
    $qt->execute(array($qr_id, $qr_id));
    $qual_teams = array();
    while ($r = $qt->fetch()) $qual_teams[] = intval($r['c']);
    if (empty($qual_teams)) return false;

    // Победители квалов (с учётом формата).
    list($tw_w, $tw_l) = pm5_tw_parts($settings);
    $legs_qual = (pm5_lc_legs($settings, 'qual') === 2);
    $res = pm5_cup_round_result($pdo, $qr_id, $legs_qual, !empty($settings['away_goals_rule']), $tw_w, $tw_l);
    if (!$res['resolved']) return false;
    $winners = $res['winners'];

    // Прямые участники: активные, не игравшие квалы, по посеву.
    $ph = implode(',', array_fill(0, count($qual_teams), '?'));
    $sql = "SELECT club_id FROM competition_participants
            WHERE competition_id = ? AND status = 'active' AND club_id NOT IN ($ph)
            ORDER BY (seed IS NULL) ASC, seed ASC, club_id ASC";
    $st = $pdo->prepare($sql);
    $st->execute(array_merge(array($competition_id), $qual_teams));
    $direct = array();
    while ($r = $st->fetch()) $direct[] = intval($r['club_id']);

    // Прямые (сильный пот) + победители квалов (слабый пот).
    $seeds = array_merge($direct, $winners);
    if (count($seeds) < 2 || count($seeds) % 2 !== 0) return false;

    // Целевой раунд — первый knockout/final после квалов.
    $tr = $pdo->prepare("
        SELECT id, name, type FROM competition_rounds
        WHERE competition_id = ? AND round_number > ? AND type IN ('knockout','final')
        ORDER BY round_number ASC LIMIT 1
    ");
    $tr->execute(array($competition_id, intval($qr['round_number'])));
    $target = $tr->fetch();
    if (!$target) return false;
    $target_id = intval($target['id']);

    $chk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE round_id = ?");
    $chk->execute(array($target_id));
    if (intval($chk->fetchColumn()) > 0) return false;

    $stage = pm5_lc_stage_of_round($target['name']);
    $two = (pm5_lc_legs($settings, $stage) === 2); // формат стадии из lc_legs (в т.ч. финал)

    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("
        INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?)
    ");
    foreach (pm5_pair_high_low($seeds) as $pair) {
        $ins->execute(array($competition_id, $target_id, $pair[0], $pair[1], $now));
        if ($two) $ins->execute(array($competition_id, $target_id, $pair[1], $pair[0], $now));
    }
    return true;
}

/**
 * Продвижение победителей кубка лиги в следующий раунд (1/4→1/2→Финал).
 * Формат каждой стадии (1/2 матча) берётся из settings.lc_legs.
 */
function pm5_advance_league_cup($pdo, $competition_id, $round_id) {
    $competition_id = intval($competition_id);
    $settings = pm5_get_competition_settings($pdo, $competition_id);

    $cur = $pdo->prepare("SELECT round_number, name, type FROM competition_rounds WHERE id = ?");
    $cur->execute(array($round_id));
    $current = $cur->fetch();
    if (!$current) return false;

    $nx = $pdo->prepare("
        SELECT id, name, type FROM competition_rounds
        WHERE competition_id = ? AND round_number > ? AND type IN ('knockout','final')
        ORDER BY round_number ASC LIMIT 1
    ");
    $nx->execute(array($competition_id, intval($current['round_number'])));
    $next = $nx->fetch();
    if (!$next) return false;
    $next_id = intval($next['id']);

    list($tw_w, $tw_l) = pm5_tw_parts($settings);
    $stage_cur  = pm5_lc_stage_of_round($current['name']);
    $stage_next = pm5_lc_stage_of_round($next['name']);
    $legs_cur   = (pm5_lc_legs($settings, $stage_cur) === 2);

    $res = pm5_cup_round_result($pdo, $round_id, $legs_cur, !empty($settings['away_goals_rule']), $tw_w, $tw_l);
    if (!$res['resolved']) return false;
    $winners = $res['winners'];
    if (count($winners) < 1) return false;

    $chk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE round_id = ?");
    $chk->execute(array($next_id));
    if (intval($chk->fetchColumn()) > 0) return false;

    $two_next = (pm5_lc_legs($settings, $stage_next) === 2); // формат стадии из lc_legs (в т.ч. финал)
    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("
        INSERT INTO matches (competition_id, round_id, home_club_id, away_club_id, status, created_at)
        VALUES (?, ?, ?, ?, 'scheduled', ?)
    ");
    for ($i = 0; $i + 1 < count($winners); $i += 2) {
        $ins->execute(array($competition_id, $next_id, $winners[$i], $winners[$i + 1], $now));
        if ($two_next) $ins->execute(array($competition_id, $next_id, $winners[$i + 1], $winners[$i], $now));
    }
    return true;
}

/**
 * Единая маршрутизация продвижения завершённого кубкового раунда.
 * Кубок лиги: квалы → достройка 1/4, иначе → advance_league_cup. Прочие кубки/
 * группы: playin → build_knockout_after_playin, иначе → advance_cup_round.
 */
function pm5_route_cup_round_advance($pdo, $competition_id, $round_id, $rmeta) {
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $is_playin = is_array($rmeta) && isset($rmeta['stage']);
    if (pm5_is_league_cup($settings)) {
        if ($is_playin && $rmeta['stage'] === 'lc_playin') {
            return pm5_build_league_cup_qf($pdo, $competition_id);
        }
        return pm5_advance_league_cup($pdo, $competition_id, $round_id);
    }
    if ($is_playin && $rmeta['stage'] === 'playin') {
        return pm5_build_knockout_after_playin($pdo, $competition_id);
    }
    return pm5_advance_cup_round($pdo, $competition_id, $round_id);
}

// ─────────────────────────────────────────────
// 2.1.4  Генерация группового этапа
// ─────────────────────────────────────────────
function pm5_generate_group_stage($pdo, $competition_id) {
    // Тип участников (клуб/сборная) → имена колонок
    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);
    $idcol = $cols['id'];

    // Получаем участников с группами
    $stmt = $pdo->prepare("
        SELECT $idcol AS pid, group_name FROM competition_participants
        WHERE competition_id = ? AND status = 'active' AND group_name IS NOT NULL
        ORDER BY group_name, RAND()
    ");
    $stmt->execute(array($competition_id));
    $groups = array();
    while ($r = $stmt->fetch()) {
        $g = $r['group_name'];
        if (!isset($groups[$g])) $groups[$g] = array();
        $groups[$g][] = intval($r['pid']);
    }

    if (empty($groups)) return false;

    $now = date('Y-m-d H:i:s');
    $comp = $pdo->prepare("SELECT rounds_count FROM competitions WHERE id = ?");
    $comp->execute(array($competition_id));
    $comp_row = $comp->fetch();
    $rounds_count = $comp_row ? intval($comp_row['rounds_count']) : 1;

    // ВАЖНО: все группы играют ПАРАЛЛЕЛЬНО. «Тур k» каждой группы получает один и тот
    // же round_number = k, поэтому привязка туров к неделям сезона (по описанию недели
    // «N туры ЧМ») цепляет сразу все 4 группы, а не только первую.
    $max_tour = 0;

    // Для каждой группы — мини round-robin
    foreach ($groups as $g_name => $clubs) {
        $n = count($clubs);
        if ($n < 2) continue;

        if ($n % 2 !== 0) {
            $clubs[] = 0;
            $n++;
        }

        $num_rounds = $n - 1;

        // Проход 1: ОДИН круг round-robin (pair[0] = желаемый хозяин, pair[1] = гость).
        $single_pairs = array();
        $fixed    = $clubs[0];
        $rotating = array_slice($clubs, 1);
        for ($r = 0; $r < $num_rounds; $r++) {
            $current = array_merge(array($fixed), $rotating);
            $half    = $n / 2;
            $pairs   = array();
            for ($i = 0; $i < $half; $i++) {
                $t1 = $current[$i];
                $t2 = $current[$n - 1 - $i];
                if ($t1 === 0 || $t2 === 0) continue;
                $pairs[] = array($t1, $t2);
            }
            $single_pairs[] = $pairs;

            $last = array_pop($rotating);
            array_unshift($rotating, $last);
        }

        // Проход 2: назначаем Д/Г ОДНОМУ кругу (макс 2 подряд).
        $balanced_single = pm5_assign_home_away_constrained($single_pairs, 2, true);

        // Проход 3: сохраняем круги. Чётный — как есть, нечётный — ЗЕРКАЛО (Д/Г меняются
        // местами), чтобы ответный матч игрался на чужом поле. round_number = номер тура
        // (одинаков во всех группах → группы идут параллельно).
        for ($circle = 0; $circle < $rounds_count; $circle++) {
            $mirror = ($circle % 2 === 1);
            foreach ($balanced_single as $r => $round_matches) {
                $tour_no = $circle * $num_rounds + $r + 1;
                if ($tour_no > $max_tour) $max_tour = $tour_no;
                $round_name_g = "Группа $g_name — Тур " . $tour_no;

                $ins_round = $pdo->prepare("
                    INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at)
                    VALUES (?, ?, ?, 'group_round', 'scheduled', ?)
                ");
                $ins_round->execute(array($competition_id, $tour_no, $round_name_g, $now));
                $round_id = intval($pdo->lastInsertId());

                foreach ($round_matches as $match) {
                    $home = $mirror ? $match[1] : $match[0];
                    $away = $mirror ? $match[0] : $match[1];
                    $ins = $pdo->prepare("
                        INSERT INTO matches (competition_id, round_id, {$cols['home']}, {$cols['away']},
                                             home_participant_type, away_participant_type, status, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)
                    ");
                    $ins->execute(array($competition_id, $round_id, $home, $away, $ptype, $ptype, $now));
                }
            }
        }
    }

    // Создаём заготовки раундов плей-офф (нумеруются ПОСЛЕ последнего группового тура).
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $advance = intval($settings['advance_count']);
    $total_advanced = $advance * count($groups);

    if ($total_advanced >= 2) {
        $bracket_size = 1;
        while ($bracket_size < $total_advanced) $bracket_size *= 2;

        // Разрыв между «вышли напрямую» и размером сетки добивается СТЫКОВЫМ раундом.
        // ЧМ: 4 группы × выход 3 = 12 напрямую, сетка 16 → нужно ещё 4 победителя
        // стыков, где играют по 2 команды от группы (места 4 и 5) = 8 команд.
        // gap == 0 (выход = степень двойки) → стыков нет, как в обычном кубке.
        $gap = $bracket_size - $total_advanced;

        $round_num = $max_tour;

        if ($gap > 0) {
            $round_num++;
            $ins = $pdo->prepare("
                INSERT INTO competition_rounds (competition_id, round_number, name, type, status, meta, created_at)
                VALUES (?, ?, 'Стыковые матчи', 'playoff', 'scheduled', ?, ?)
            ");
            $ins->execute(array($competition_id, $round_num, json_encode(array('stage' => 'playin')), $now));
        }

        $ko_rounds = intval(log($bracket_size, 2));
        for ($i = 0; $i < $ko_rounds; $i++) {
            $round_num++;
            $remaining = $bracket_size / pow(2, $i);
            if ($remaining == 2) $name = 'Финал';
            elseif ($remaining == 4) $name = '1/2 финала';
            elseif ($remaining == 8) $name = '1/4 финала';
            else $name = '1/' . ($remaining / 2) . ' финала';

            $type = ($i === $ko_rounds - 1) ? 'final' : 'playoff';
            $ins = $pdo->prepare("
                INSERT INTO competition_rounds (competition_id, round_number, name, type, status, created_at)
                VALUES (?, ?, ?, ?, 'scheduled', ?)
            ");
            $ins->execute(array($competition_id, $round_num, $name, $type, $now));
        }
    }

    return true;
}

// ─────────────────────────────────────────────
// 2.1.5  Продвижение из групп в плей-офф
// ─────────────────────────────────────────────
function pm5_advance_from_groups($pdo, $competition_id) {
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $advance_count = intval($settings['advance_count']);

    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);
    $idcol = $cols['id'];

    // Получаем все группы
    $stmt = $pdo->prepare("
        SELECT DISTINCT group_name FROM competition_participants
        WHERE competition_id = ? AND group_name IS NOT NULL
        ORDER BY group_name
    ");
    $stmt->execute(array($competition_id));
    $group_names = array();
    while ($r = $stmt->fetch()) $group_names[] = $r['group_name'];

    if (empty($group_names)) return false;

    // Если у соревнования есть СТЫКОВОЙ раунд (выход напрямую меньше размера сетки) —
    // заполняем его командами с мест ниже зоны прямого выхода (ЧМ: места 4-5).
    // Сетка 1/8 достраивается позже, когда стыки сыграны
    // (cron → pm5_build_knockout_after_playin), потому что в неё попадают и прямые
    // квалифаенты, и победители стыков одновременно.
    if (pm5_find_playin_round($pdo, $competition_id) !== null) {
        return pm5_fill_playin_round($pdo, $competition_id, $settings, $group_names);
    }

    // Собираем вышедших из каждой группы (id участника, тип-нейтрально)
    $advanced = array(); // [group_name => [participant_ids]]
    foreach ($group_names as $g) {
        $stmt = $pdo->prepare("
            SELECT $idcol AS pid FROM competition_standings
            WHERE competition_id = ? AND group_name = ?
            ORDER BY position ASC
            LIMIT ?
        ");
        $stmt->execute(array($competition_id, $g, $advance_count));
        $advanced[$g] = array();
        while ($r = $stmt->fetch()) {
            $advanced[$g][] = intval($r['pid']);
        }
    }

    // Формируем пары: 1A vs 2B, 1B vs 2A, 1C vs 2D, 1D vs 2C...
    $pairs = array();
    $num_groups = count($group_names);
    for ($i = 0; $i < $num_groups; $i += 2) {
        $g1 = $group_names[$i];
        $g2 = isset($group_names[$i + 1]) ? $group_names[$i + 1] : $group_names[$i];

        // 1-е место первой группы vs 2-е место второй и наоборот
        if (isset($advanced[$g1][0]) && isset($advanced[$g2][1])) {
            $pairs[] = array($advanced[$g1][0], $advanced[$g2][1]);
        }
        if ($g1 !== $g2 && isset($advanced[$g2][0]) && isset($advanced[$g1][1])) {
            $pairs[] = array($advanced[$g2][0], $advanced[$g1][1]);
        }
    }

    if (empty($pairs)) return false;

    // Находим первый плей-офф раунд
    $stmt = $pdo->prepare("
        SELECT id FROM competition_rounds
        WHERE competition_id = ? AND type IN ('knockout', 'playoff')
        ORDER BY round_number ASC LIMIT 1
    ");
    $stmt->execute(array($competition_id));
    $round = $stmt->fetch();
    if (!$round) return false;
    $round_id = intval($round['id']);

    $now = date('Y-m-d H:i:s');
    foreach ($pairs as $pair) {
        $ins = $pdo->prepare("
            INSERT INTO matches (competition_id, round_id, {$cols['home']}, {$cols['away']},
                                 home_participant_type, away_participant_type, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)
        ");
        $ins->execute(array($competition_id, $round_id, $pair[0], $pair[1], $ptype, $ptype, $now));
    }

    return true;
}

// ─────────────────────────────────────────────
// 2.1.5a  Стыковой раунд (плей-офф за последние путёвки)
// ─────────────────────────────────────────────

/**
 * Находит стыковой раунд соревнования (competition_rounds с meta.stage = 'playin').
 * Возвращает array('id' => ..., 'round_number' => ...) или null.
 */
function pm5_find_playin_round($pdo, $competition_id) {
    $stmt = $pdo->prepare("
        SELECT id, round_number, CAST(meta AS CHAR) AS meta
        FROM competition_rounds
        WHERE competition_id = ? AND type IN ('knockout', 'playoff')
        ORDER BY round_number ASC
    ");
    $stmt->execute(array($competition_id));
    foreach ($stmt->fetchAll() as $r) {
        $m = $r['meta'] ? json_decode($r['meta'], true) : array();
        if (is_array($m) && isset($m['stage']) && $m['stage'] === 'playin') {
            return array('id' => intval($r['id']), 'round_number' => intval($r['round_number']));
        }
    }
    return null;
}

/**
 * Посев «лучший против худшего»: seed[0] vs seed[N-1], seed[1] vs seed[N-2]...
 * Первым элементом пары идёт более высокий посев (становится «хозяином»).
 */
function pm5_pair_high_low($seeds) {
    $pairs = array();
    $lo = 0; $hi = count($seeds) - 1;
    while ($lo < $hi) {
        $pairs[] = array($seeds[$lo], $seeds[$hi]);
        $lo++; $hi--;
    }
    return $pairs;
}

/**
 * Определяет победителей всех завершённых матчей раунда (по счёту, пенальти или ТП).
 * Неразрешённые (ничья без пенальти) — пропускаются.
 */
function pm5_round_winners($pdo, $round_id, $cols) {
    $stmt = $pdo->prepare("
        SELECT id, {$cols['home']} AS home_id, {$cols['away']} AS away_id,
               home_score, away_score, home_pen, away_pen, status
        FROM matches
        WHERE round_id = ? AND status IN ('played','technical_home','technical_away')
        ORDER BY id ASC
    ");
    $stmt->execute(array($round_id));
    $winners = array();
    foreach ($stmt->fetchAll() as $m) {
        if ($m['status'] === 'technical_home') { $winners[] = intval($m['home_id']); continue; }
        if ($m['status'] === 'technical_away') { $winners[] = intval($m['away_id']); continue; }
        $hs = intval($m['home_score']); $as = intval($m['away_score']);
        if ($hs > $as)      { $winners[] = intval($m['home_id']); }
        elseif ($as > $hs)  { $winners[] = intval($m['away_id']); }
        else {
            $hp = ($m['home_pen'] !== null) ? intval($m['home_pen']) : null;
            $ap = ($m['away_pen'] !== null) ? intval($m['away_pen']) : null;
            if ($hp !== null && $ap !== null && $hp !== $ap) {
                $winners[] = ($hp > $ap) ? intval($m['home_id']) : intval($m['away_id']);
            }
            // иначе победитель не определён — пропускаем (cron повторит позже)
        }
    }
    return $winners;
}

/**
 * Заполняет стыковой раунд парами команд с мест ниже зоны прямого выхода.
 * ЧМ: выход напрямую 3 → стыки разыгрывают места 4-5 (8 команд → 4 пары → 4 путёвки).
 * Посев «лучший против худшего» по позиции (все «места 4», затем «места 5»).
 */
function pm5_fill_playin_round($pdo, $competition_id, $settings, $group_names) {
    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);
    $idcol = $cols['id'];

    $advance_count = intval($settings['advance_count']);
    $num_groups    = count($group_names);
    if ($num_groups < 1) return false;

    $direct = $advance_count * $num_groups;
    $bracket = 1; while ($bracket < $direct) $bracket *= 2;
    $gap = $bracket - $direct;
    if ($gap <= 0) return false;

    $playin_teams = 2 * $gap;
    $per_group    = (int)ceil($playin_teams / $num_groups);
    if ($per_group < 1) return false;

    // Места advance_count+1 .. advance_count+per_group из каждой группы, по уровням места.
    $by_level = array(); // 0 => все «места advance+1», 1 => «места advance+2», ...
    foreach ($group_names as $g) {
        $stmt = $pdo->prepare("
            SELECT $idcol AS pid FROM competition_standings
            WHERE competition_id = ? AND group_name = ?
            ORDER BY position ASC LIMIT ? OFFSET ?
        ");
        $stmt->bindValue(1, intval($competition_id), PDO::PARAM_INT);
        $stmt->bindValue(2, $g, PDO::PARAM_STR);
        $stmt->bindValue(3, $per_group, PDO::PARAM_INT);
        $stmt->bindValue(4, $advance_count, PDO::PARAM_INT);
        $stmt->execute();
        $lvl = 0;
        while ($row = $stmt->fetch()) {
            if (!isset($by_level[$lvl])) $by_level[$lvl] = array();
            $by_level[$lvl][] = intval($row['pid']);
            $lvl++;
        }
    }

    ksort($by_level);
    $seeds = array();
    foreach ($by_level as $pids) foreach ($pids as $pid) $seeds[] = $pid;
    $seeds = array_slice($seeds, 0, $playin_teams);
    if (count($seeds) < 2 || count($seeds) % 2 !== 0) return false;

    $playin = pm5_find_playin_round($pdo, $competition_id);
    if ($playin === null) return false;

    // Не дублируем, если матчи стыков уже созданы.
    $chk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE round_id = ?");
    $chk->execute(array($playin['id']));
    if (intval($chk->fetchColumn()) > 0) return false;

    $now = date('Y-m-d H:i:s');
    foreach (pm5_pair_high_low($seeds) as $pair) {
        $ins = $pdo->prepare("
            INSERT INTO matches (competition_id, round_id, {$cols['home']}, {$cols['away']},
                                 home_participant_type, away_participant_type, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)
        ");
        $ins->execute(array($competition_id, $playin['id'], $pair[0], $pair[1], $ptype, $ptype, $now));
    }
    return true;
}

/**
 * Достраивает первый «настоящий» раунд сетки (1/8) ПОСЛЕ стыков:
 * прямые квалифаенты (ЧМ: места 1-3 групп) + победители стыков → полная сетка.
 * Вызывается из cron, когда стыковой раунд завершён.
 */
function pm5_build_knockout_after_playin($pdo, $competition_id) {
    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $advance_count = intval($settings['advance_count']);

    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);
    $idcol = $cols['id'];

    $stmt = $pdo->prepare("
        SELECT DISTINCT group_name FROM competition_participants
        WHERE competition_id = ? AND group_name IS NOT NULL
        ORDER BY group_name
    ");
    $stmt->execute(array($competition_id));
    $group_names = array();
    while ($r = $stmt->fetch()) $group_names[] = $r['group_name'];
    if (empty($group_names)) return false;

    $playin = pm5_find_playin_round($pdo, $competition_id);
    if ($playin === null) return false;

    // Прямые квалифаенты: места 1..advance_count, посев по уровням (все 1-е, все 2-е, ...).
    $by_level = array();
    foreach ($group_names as $g) {
        $stmt = $pdo->prepare("
            SELECT $idcol AS pid FROM competition_standings
            WHERE competition_id = ? AND group_name = ?
            ORDER BY position ASC LIMIT ?
        ");
        $stmt->bindValue(1, intval($competition_id), PDO::PARAM_INT);
        $stmt->bindValue(2, $g, PDO::PARAM_STR);
        $stmt->bindValue(3, $advance_count, PDO::PARAM_INT);
        $stmt->execute();
        $lvl = 0;
        while ($row = $stmt->fetch()) {
            if (!isset($by_level[$lvl])) $by_level[$lvl] = array();
            $by_level[$lvl][] = intval($row['pid']);
            $lvl++;
        }
    }
    ksort($by_level);
    $seeds = array();
    foreach ($by_level as $pids) foreach ($pids as $pid) $seeds[] = $pid;

    // Победители стыков — в конец (слабейший пот).
    $winners = pm5_round_winners($pdo, $playin['id'], $cols);
    foreach ($winners as $w) $seeds[] = $w;

    if (count($seeds) < 2 || count($seeds) % 2 !== 0) return false;

    // Целевой раунд — первый knockout/playoff/final ПОСЛЕ стыкового.
    $stmt = $pdo->prepare("
        SELECT id FROM competition_rounds
        WHERE competition_id = ? AND round_number > ? AND type IN ('playoff','knockout','final')
        ORDER BY round_number ASC LIMIT 1
    ");
    $stmt->execute(array($competition_id, $playin['round_number']));
    $target = $stmt->fetch();
    if (!$target) return false;
    $target_id = intval($target['id']);

    // Не дублируем.
    $chk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE round_id = ?");
    $chk->execute(array($target_id));
    if (intval($chk->fetchColumn()) > 0) return false;

    $now = date('Y-m-d H:i:s');
    foreach (pm5_pair_high_low($seeds) as $pair) {
        $ins = $pdo->prepare("
            INSERT INTO matches (competition_id, round_id, {$cols['home']}, {$cols['away']},
                                 home_participant_type, away_participant_type, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)
        ");
        $ins->execute(array($competition_id, $target_id, $pair[0], $pair[1], $ptype, $ptype, $now));
    }
    return true;
}

// ─────────────────────────────────────────────
// 2.1.6  Продвижение победителей в следующий раунд кубка
// ─────────────────────────────────────────────
function pm5_advance_cup_round($pdo, $competition_id, $round_id) {
    $ptype = pm5_comp_participant_type($pdo, $competition_id);
    $cols  = pm5_participant_cols($ptype);

    // Текущий раунд (номер + тип)
    $stmt = $pdo->prepare("SELECT round_number, type FROM competition_rounds WHERE id = ?");
    $stmt->execute(array($round_id));
    $current = $stmt->fetch();
    if (!$current) return false;

    // Следующий раунд
    $stmt = $pdo->prepare("
        SELECT id, type FROM competition_rounds
        WHERE competition_id = ? AND round_number > ?
        ORDER BY round_number ASC LIMIT 1
    ");
    $stmt->execute(array($competition_id, $current['round_number']));
    $next_round = $stmt->fetch();
    if (!$next_round) return false;
    $next_round_id = intval($next_round['id']);

    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $two_legs        = !empty($settings['two_legs']);
    $away_goals_rule = !empty($settings['away_goals_rule']);
    $tw_parts = explode(':', (string)$settings['technical_win_score']);
    $tw_w = intval($tw_parts[0]);
    $tw_l = isset($tw_parts[1]) ? intval($tw_parts[1]) : 0;

    // Двухматчевые пары — только в НЕфинальных раундах кубка/суперкубка (type 'knockout').
    $cur_two_legs  = $two_legs && ($current['type'] === 'knockout');
    $next_two_legs = $two_legs && ($next_round['type'] === 'knockout');

    // Эффективный счёт матча с учётом тех. результата.
    $eff = function($m) use ($tw_w, $tw_l) {
        $s = $m['status'];
        if ($s === 'technical_home') return array($tw_w, $tw_l);
        if ($s === 'technical_away') return array($tw_l, $tw_w);
        if ($s === 'technical_both') return array(0, 0);
        return array(intval($m['home_score']), intval($m['away_score']));
    };

    $winners = array();
    $losers  = array();

    if ($cur_two_legs) {
        // Все матчи раунда по порядку; пары идут подряд: (1-й матч, ответный).
        $stmt = $pdo->prepare("
            SELECT {$cols['home']} AS home_id, {$cols['away']} AS away_id,
                   home_score, away_score, home_pen, away_pen, status
            FROM matches WHERE round_id = ? ORDER BY id ASC
        ");
        $stmt->execute(array($round_id));
        $ms = $stmt->fetchAll();
        $ties = (int)floor(count($ms) / 2);
        for ($t = 0; $t < $ties; $t++) {
            $leg1 = $ms[$t * 2];
            $leg2 = $ms[$t * 2 + 1];
            $a = intval($leg1['home_id']);  // дома в 1-м матче, в гостях во 2-м
            $b = intval($leg1['away_id']);  // в гостях в 1-м матче, дома во 2-м
            $g1 = $eff($leg1);
            $g2 = $eff($leg2);
            $agg_a = $g1[0] + $g2[1];
            $agg_b = $g1[1] + $g2[0];
            $win = null;
            if ($agg_a > $agg_b)     $win = $a;
            elseif ($agg_b > $agg_a) $win = $b;
            else {
                if ($away_goals_rule) {
                    $away_a = $g2[1]; // голы A на поле B (ответный, гости)
                    $away_b = $g1[1]; // голы B на поле A (1-й матч, гости)
                    if ($away_a > $away_b)     $win = $a;
                    elseif ($away_b > $away_a) $win = $b;
                }
                if ($win === null) {
                    // Серия пенальти во 2-м матче (дома = b, гости = a).
                    $hp = ($leg2['home_pen'] !== null) ? intval($leg2['home_pen']) : null;
                    $ap = ($leg2['away_pen'] !== null) ? intval($leg2['away_pen']) : null;
                    if ($hp !== null && $ap !== null && $hp !== $ap) {
                        $win = ($hp > $ap) ? intval($leg2['home_id']) : intval($leg2['away_id']);
                    }
                }
            }
            if ($win === null) continue; // пара ещё не разрешена — cron повторит позже
            $winners[] = $win;
            $losers[]  = ($win === $a) ? $b : $a;
        }
        if ($ties < 1 || count($winners) !== $ties) return false;
    } else {
        // Один матч = один результат.
        $stmt = $pdo->prepare("
            SELECT {$cols['home']} AS home_id, {$cols['away']} AS away_id,
                   home_score, away_score, home_pen, away_pen, status
            FROM matches
            WHERE round_id = ? AND status IN ('played','technical_home','technical_away')
            ORDER BY id ASC
        ");
        $stmt->execute(array($round_id));
        $matches = $stmt->fetchAll();
        foreach ($matches as $m) {
            $status = $m['status'];
            if ($status === 'technical_home') { $winners[] = intval($m['home_id']); $losers[] = intval($m['away_id']); continue; }
            if ($status === 'technical_away') { $winners[] = intval($m['away_id']); $losers[] = intval($m['home_id']); continue; }
            $hs = intval($m['home_score']); $as = intval($m['away_score']);
            if ($hs > $as)     { $winners[] = intval($m['home_id']); $losers[] = intval($m['away_id']); }
            elseif ($as > $hs) { $winners[] = intval($m['away_id']); $losers[] = intval($m['home_id']); }
            else {
                $hp = ($m['home_pen'] !== null) ? intval($m['home_pen']) : null;
                $ap = ($m['away_pen'] !== null) ? intval($m['away_pen']) : null;
                if ($hp !== null && $ap !== null && $hp !== $ap) {
                    $winners[] = ($hp > $ap) ? intval($m['home_id']) : intval($m['away_id']);
                    $losers[]  = ($hp > $ap) ? intval($m['away_id']) : intval($m['home_id']);
                }
            }
        }
        if (count($winners) < 2 || count($winners) !== count($matches)) return false;
    }

    // Не дублируем матчи следующего раунда (на случай повторного вызова).
    $chk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE round_id = ?");
    $chk->execute(array($next_round_id));
    if (intval($chk->fetchColumn()) > 0) return false;

    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("
        INSERT INTO matches (competition_id, round_id, {$cols['home']}, {$cols['away']},
                             home_participant_type, away_participant_type, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)
    ");

    // Матчи следующего раунда. Двухматчевый next → две игры на пару, иначе одна.
    for ($i = 0; $i + 1 < count($winners); $i += 2) {
        $x = $winners[$i];
        $y = $winners[$i + 1];
        $ins->execute(array($competition_id, $next_round_id, $x, $y, $ptype, $ptype, $now));
        if ($next_two_legs) {
            $ins->execute(array($competition_id, $next_round_id, $y, $x, $ptype, $ptype, $now));
        }
    }

    // Матч за 3-е место (всегда один матч) из проигравших полуфиналов.
    if (!empty($settings['third_place_match']) && $next_round['type'] === 'final') {
        $stmt = $pdo->prepare("SELECT id FROM competition_rounds WHERE competition_id = ? AND type = 'third_place' LIMIT 1");
        $stmt->execute(array($competition_id));
        $third_round = $stmt->fetch();
        if ($third_round && count($losers) >= 2) {
            $ins->execute(array($competition_id, intval($third_round['id']), $losers[0], $losers[1], $ptype, $ptype, $now));
        }
    }

    return true;
}

// ─────────────────────────────────────────────
// 2.1.6b  Досрочное завершение кубкового тура
// ─────────────────────────────────────────────
/**
 * Если все матчи кубкового/суперкубкового тура сыграны (нет 'scheduled'),
 * помечает тур 'completed' и продвигает победителей в следующий раунд —
 * не дожидаясь дедлайна. Вызывается из match_submit.php после сохранения
 * результата. Идемпотентна: повторный вызов на уже завершённом туре или при
 * наличии матчей следующего раунда ничего не делает.
 *
 * Охватывает обычные плей-офф раунды ('knockout'/'playoff') кубка, суперкубка
 * и стыков группового кубка. Стадии ЕК (ec_*) остаются на дедлайне cron —
 * их двухматчевая структура продвигается отдельной логикой.
 *
 * Возвращает true, если тур был завершён и продвижение выполнено.
 */
function pm5_try_complete_cup_round_early($pdo, $round_id) {
    $stmt = $pdo->prepare("
        SELECT id, competition_id, type, status, CAST(meta AS CHAR) AS meta
        FROM competition_rounds WHERE id = ?
    ");
    $stmt->execute(array($round_id));
    $round = $stmt->fetch();
    if (!$round) return false;

    // Только обычные плей-офф раунды кубка/суперкубка/стыков.
    if (!in_array($round['type'], array('knockout', 'playoff'), true)) return false;

    // Уже завершён — нечего делать.
    if (!in_array($round['status'], array('scheduled', 'active'), true)) return false;

    // Все ли матчи тура сыграны?
    $stc = $pdo->prepare("
        SELECT COUNT(*) AS total,
               SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) AS pending
        FROM matches WHERE round_id = ?
    ");
    $stc->execute(array($round_id));
    $cnt = $stc->fetch();
    $total   = intval($cnt['total']);
    $pending = intval($cnt['pending']);
    if ($total === 0 || $pending > 0) return false;

    $competition_id = intval($round['competition_id']);

    $upd = $pdo->prepare("UPDATE competition_rounds SET status = 'completed' WHERE id = ?");
    $upd->execute(array($round_id));

    // Продвижение: кубок лиги (квалы → 1/4, иначе следующий раунд), стыки
    // группового кубка (сетка из прямых + победителей) или обычный кубок.
    $rmeta = $round['meta'] ? json_decode($round['meta'], true) : array();
    pm5_route_cup_round_advance($pdo, $competition_id, $round_id, $rmeta);
    return true;
}

/**
 * Авто-завершение соревнования: если все матчи сыграны (нет 'scheduled'),
 * статус active → finished. Только для типов с синхронной структурой
 * (league/cup/super_cup): у league нет следующих стадий, у cup/super_cup финал
 * создаётся синхронно в pm5_try_complete_cup_round_early, поэтому отсутствие
 * 'scheduled' надёжно означает завершение. group_knockout/ec строят следующие
 * стадии на кроне — для них не трогаем (между стадиями «нет scheduled» неоднозначно).
 * Вызывать ПОСЛЕ продвижения по сетке. @return bool true если переведено в finished.
 */
function pm5_competition_autocomplete($pdo, $competition_id) {
    $competition_id = (int)$competition_id;
    if ($competition_id <= 0) return false;
    $st = $pdo->prepare("SELECT status, type FROM competitions WHERE id = ?");
    $st->execute(array($competition_id));
    $c = $st->fetch();
    if (!$c || $c['status'] !== 'active') return false;
    if (!in_array($c['type'], array('league', 'cup', 'super_cup'), true)) return false;
    $mc = $pdo->prepare("SELECT COUNT(*) AS total,
                                SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) AS pending
                         FROM matches WHERE competition_id = ?");
    $mc->execute(array($competition_id));
    $cnt = $mc->fetch();
    if (!$cnt || (int)$cnt['total'] === 0 || (int)$cnt['pending'] > 0) return false;
    $upd = $pdo->prepare("UPDATE competitions SET status = 'finished', updated_at = NOW()
                          WHERE id = ? AND status = 'active'");
    $upd->execute(array($competition_id));
    $finished = ($upd->rowCount() > 0);
    if ($finished) {
        // Выдать трофей победителю (идемпотентно).
        try {
            require_once dirname(__FILE__) . '/trophy_helpers.php';
            pm5_award_trophy($pdo, $competition_id);
        } catch (Exception $te) { error_log('pm5_award_trophy #' . $competition_id . ': ' . $te->getMessage()); }
    }
    return $finished;
}

// ─────────────────────────────────────────────
// 2.1.6b  Спорные матчи (вариант C): типы заявок и разрешение
// ─────────────────────────────────────────────

if (!defined('PM5_DISPUTE_EXTEND_DAYS')) {
    define('PM5_DISPUTE_EXTEND_DAYS', 3); // на сколько дней авто-продлевается матч при спорной ситуации
}

/**
 * Есть ли столбец в таблице (кэшируется). Нужно, чтобы код работал и до
 * применения миграции sql/dispute_claims.sql — тогда фича C отключается, а
 * логика откатывается к варианту B.
 */
if (!function_exists('pm5_table_has_column')) {
    function pm5_table_has_column($pdo, $table, $column) {
        static $cache = array();
        $key = $table . '.' . $column;
        if (isset($cache[$key])) return $cache[$key];
        $ok = false;
        try {
            // имена внутренние (не из пользовательского ввода) — безопасно
            $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
            $ok = ($st && $st->fetch()) ? true : false;
        } catch (Exception $e) {
            $ok = false;
        }
        $cache[$key] = $ok;
        return $ok;
    }
}

/**
 * Человекочитаемые метки типов заявки.
 */
if (!function_exists('pm5_claim_type_label')) {
    function pm5_claim_type_label($claim_type) {
        $map = array(
            'opponent_silent' => 'Соперник не выходит на связь',
            'cannot_play'     => 'Не могу сыграть сам',
            'no_agreement'    => 'Не смогли согласовать время',
        );
        if ($claim_type === null || $claim_type === '') return 'Уведомление о неявке';
        return isset($map[$claim_type]) ? $map[$claim_type] : $claim_type;
    }
}

/**
 * Тип заявки → внутреннее «состояние стороны» для матрицы разрешения.
 *   win     — претендует на победу (соперник молчит)
 *   concede — сдаёт матч (не может сыграть)
 *   neutral — не смогли согласовать время (никто не виноват)
 * Legacy (NULL) трактуется как 'win' (исторически уведомивший побеждал).
 */
if (!function_exists('pm5_claim_state')) {
    function pm5_claim_state($claim_type) {
        switch ($claim_type) {
            case 'cannot_play':  return 'concede';
            case 'no_agreement': return 'neutral';
            case 'opponent_silent':
            case null:
            case '':
            default:             return 'win';
        }
    }
}

/**
 * Матрица разрешения спора по состояниям сторон.
 * $home/$away ∈ {win, concede, neutral, silent}.
 * Возврат:
 *   'home'    — победа хозяев (ТП гостям)
 *   'away'    — победа гостей (ТП хозяевам)
 *   'both'    — обоюдное ТП
 *   'dispute' — нет однозначного исхода (проблема согласования) → перенос/затем обоюдное ТП
 */
if (!function_exists('pm5_resolve_dispute')) {
    function pm5_resolve_dispute($home, $away) {
        $ch = ($home === 'concede');
        $ca = ($away === 'concede');
        if ($ch && $ca) return 'both';   // оба сдались
        if ($ch) return 'away';          // хозяева сдались → победа гостям
        if ($ca) return 'home';          // гости сдались → победа хозяевам

        // Без сдачи: явная победа только если претензия против молчащего соперника
        if ($home === 'win' && $away === 'silent') return 'home';
        if ($away === 'win' && $home === 'silent') return 'away';

        // Остальное (win×win, win×neutral, neutral×*, silent×silent) — спор
        // согласования: переносим один раз, при повторе — обоюдное ТП.
        return 'dispute';
    }
}

// ─────────────────────────────────────────────
// 2.1.7  Проверка дедлайна тура (для cron)
// ─────────────────────────────────────────────
function pm5_check_round_deadline($pdo, $round_id) {
    $processed = 0;

    // Тип участников раунда → колонки сторон
    $cd_cid = $pdo->prepare("SELECT competition_id FROM competition_rounds WHERE id = ?");
    $cd_cid->execute(array($round_id));
    $cd_comp = (int)$cd_cid->fetchColumn();
    $cols = pm5_participant_cols(pm5_comp_participant_type($pdo, $cd_comp));

    // Фича C доступна только если применена миграция sql/dispute_claims.sql.
    $has_claim    = pm5_table_has_column($pdo, 'technical_result_notifications', 'claim_type');
    $has_deadline = pm5_table_has_column($pdo, 'matches', 'dispute_deadline');
    $c_enabled    = ($has_claim && $has_deadline);

    // Находим несыгранные матчи (с персональным дедлайном спора, если он есть)
    $dd_sel = $has_deadline ? ", m.dispute_deadline" : "";
    $stmt = $pdo->prepare("
        SELECT m.id, m.{$cols['home']} AS home_id, m.{$cols['away']} AS away_id{$dd_sel}
        FROM matches m
        WHERE m.round_id = ? AND m.status = 'scheduled'
    ");
    $stmt->execute(array($round_id));
    $matches = $stmt->fetchAll();

    $now_ts = time();

    foreach ($matches as $m) {
        $match_id = intval($m['id']);
        $home = intval($m['home_id']);
        $away = intval($m['away_id']);

        // Если матч в «окне доигровки» (персональный дедлайн ещё не истёк) —
        // не трогаем: даём сторонам сыграть.
        $dispute_deadline = ($has_deadline && !empty($m['dispute_deadline'])) ? $m['dispute_deadline'] : null;
        if ($dispute_deadline !== null && strtotime($dispute_deadline) > $now_ts) {
            continue;
        }

        // Заявки сторон. Берём последнюю заявку каждой стороны.
        $claim_sel = $has_claim ? ", claim_type" : "";
        $notif = $pdo->prepare("
            SELECT notifier_club_id{$claim_sel} FROM technical_result_notifications
            WHERE match_id = ? ORDER BY created_at ASC, id ASC
        ");
        $notif->execute(array($match_id));
        $side_claim = array(); // participant_id => claim_type
        while ($n = $notif->fetch()) {
            $side_claim[(int)$n['notifier_club_id']] = $has_claim ? (isset($n['claim_type']) ? $n['claim_type'] : null) : null;
        }

        $home_notified = array_key_exists($home, $side_claim);
        $away_notified = array_key_exists($away, $side_claim);

        if (!$c_enabled) {
            // ── Поведение варианта B (миграция C не применена) ──
            // type='home'/'away' = СТОРОНА-ПОБЕДИТЕЛЬ. Одностороннее уведомление →
            // победа уведомившему; спорные (оба/никто) оставляем модератору.
            if ($home_notified && !$away_notified) {
                pm5_apply_technical_result($pdo, $match_id, 'home');
                $processed++;
            } elseif (!$home_notified && $away_notified) {
                pm5_apply_technical_result($pdo, $match_id, 'away');
                $processed++;
            }
            continue;
        }

        // ── Вариант C: матрица по типам заявок ──
        $hs = $home_notified ? pm5_claim_state($side_claim[$home]) : 'silent';
        $as = $away_notified ? pm5_claim_state($side_claim[$away]) : 'silent';
        $outcome = pm5_resolve_dispute($hs, $as);

        // Несыгранный матч на дедлайне всегда получает ТП. Вид зависит от заявок:
        // 'dispute' (оба молчат / обе претензии / «не согласовали») → обоюдное ТП.
        // Заменить ТП на реальный счёт стороны могут в течение суток после дедлайна
        // (см. match_submit.php), затем — только администратор.
        $apply = ($outcome === 'home' || $outcome === 'away') ? $outcome : 'both';
        pm5_apply_technical_result($pdo, $match_id, $apply);
        $processed++;
    }

    return $processed;
}

// ─────────────────────────────────────────────
// 2.1.8  Применение тех. результата
// ─────────────────────────────────────────────
function pm5_apply_technical_result($pdo, $match_id, $type) {
    // Получаем competition_id для пересчёта
    $stmt = $pdo->prepare("SELECT competition_id FROM matches WHERE id = ?");
    $stmt->execute(array($match_id));
    $row = $stmt->fetch();
    if (!$row) return false;
    $competition_id = intval($row['competition_id']);

    $settings = pm5_get_competition_settings($pdo, $competition_id);
    $tech_parts = explode(':', $settings['technical_win_score']);
    $tw = intval($tech_parts[0]);
    $tl = isset($tech_parts[1]) ? intval($tech_parts[1]) : 0;

    $status_map = array(
        'home' => 'technical_home',
        'away' => 'technical_away',
        'both' => 'technical_both',
    );

    if (!isset($status_map[$type])) return false;
    $new_status = $status_map[$type];

    if ($type === 'home') {
        $hs = $tw; $as = $tl;
    } elseif ($type === 'away') {
        $hs = $tl; $as = $tw;
    } else {
        $hs = 0; $as = 0;
    }

    $now = date('Y-m-d H:i:s');
    $upd = $pdo->prepare("
        UPDATE matches SET status = ?, home_score = ?, away_score = ?, played_date = ? WHERE id = ?
    ");
    $upd->execute(array($new_status, $hs, $as, $now, $match_id));

    pm5_recalculate_standings($pdo, $competition_id);

    // Снапшот тренеров (если ещё нет) и применение рейтингов
    if (function_exists('pm5_apply_match_to_ratings')) {
        $snap = $pdo->prepare("SELECT home_manager_id, away_manager_id FROM matches WHERE id = ?");
        $snap->execute(array($match_id));
        $s = $snap->fetch(PDO::FETCH_ASSOC);
        if (!$s || (empty($s['home_manager_id']) && empty($s['away_manager_id']))) {
            pm5_set_match_manager_snapshot($pdo, $match_id);
        }
        pm5_apply_match_to_ratings($pdo, $match_id);
    }
    return true;
}

// ─────────────────────────────────────────────
// 2.1.9  Отмена тех. результата
// ─────────────────────────────────────────────
function pm5_revert_technical_result($pdo, $match_id) {
    $stmt = $pdo->prepare("SELECT competition_id, status FROM matches WHERE id = ?");
    $stmt->execute(array($match_id));
    $row = $stmt->fetch();
    if (!$row) return false;

    $tech_statuses = array('technical_home', 'technical_away', 'technical_both');
    if (!in_array($row['status'], $tech_statuses)) return false;

    // Откат вклада в рейтинги ДО изменения статуса
    if (function_exists('pm5_revert_match_from_ratings')) {
        pm5_revert_match_from_ratings($pdo, $match_id);
    }

    $upd = $pdo->prepare("
        UPDATE matches SET status = 'scheduled', home_score = NULL, away_score = NULL, played_date = NULL WHERE id = ?
    ");
    $upd->execute(array($match_id));

    pm5_recalculate_standings($pdo, intval($row['competition_id']));
    return true;
}

// ─────────────────────────────────────────────
// 2.1.10  Статистика игрока
// ─────────────────────────────────────────────
function pm5_get_player_season_stats($pdo, $player_id, $competition_id = null) {
    $where_comp = '';
    $params = array($player_id);
    if ($competition_id !== null) {
        $where_comp = 'AND m.competition_id = ?';
        $params[] = $competition_id;
    }

    $stmt = $pdo->prepare("
        SELECT
            COUNT(DISTINCT me.match_id) AS total_matches,
            SUM(CASE WHEN me.event_type = 'goal' THEN 1 ELSE 0 END) AS goals,
            SUM(CASE WHEN me.event_type = 'own_goal' THEN 1 ELSE 0 END) AS own_goals,
            SUM(CASE WHEN me.event_type = 'yellow_card' THEN 1 ELSE 0 END) AS yellow_cards,
            SUM(CASE WHEN me.event_type IN ('red_card','second_yellow') THEN 1 ELSE 0 END) AS red_cards,
            SUM(CASE WHEN me.event_type = 'mvp' THEN 1 ELSE 0 END) AS mvp_count,
            SUM(CASE WHEN me.event_type = 'injury_light' THEN 1 ELSE 0 END) AS injury_light,
            SUM(CASE WHEN me.event_type = 'injury_heavy' THEN 1 ELSE 0 END) AS injury_heavy
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        WHERE me.player_id = ? AND m.status = 'played' $where_comp
    ");
    $stmt->execute($params);
    $row = $stmt->fetch();

    return array(
        'matches'     => intval($row['total_matches']),
        'goals'       => intval($row['goals']),
        'own_goals'   => intval($row['own_goals']),
        'yellow_cards'=> intval($row['yellow_cards']),
        'red_cards'   => intval($row['red_cards']),
        'mvp'         => intval($row['mvp_count']),
        'injury_light'=> intval($row['injury_light']),
        'injury_heavy'=> intval($row['injury_heavy']),
    );
}

// ─────────────────────────────────────────────
// 2.1.11  Таблица бомбардиров
// ─────────────────────────────────────────────
function pm5_get_top_scorers($pdo, $competition_id, $limit = 20) {
    // Клуб берём по СТОРОНЕ события (за кого забил), с фоллбэком на текущий клуб
    // игрока (для матчей сборных event.club_id пуст). LEFT JOIN — чтобы голы
    // игроков без текущего клуба (проданных/уволенных) не выпадали из таблицы.
    $stmt = $pdo->prepare("
        SELECT me.player_id, p.name, p.position,
               COALESCE(ec.id, pc.id) AS club_id,
               COALESCE(ec.name, pc.name) AS club_name,
               COUNT(*) AS goals
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN players p ON p.id = me.player_id
        LEFT JOIN clubs ec ON ec.id = me.club_id
        LEFT JOIN clubs pc ON pc.id = p.club_id
        WHERE me.event_type = 'goal' AND m.competition_id = ? AND m.status = 'played'
        GROUP BY me.player_id, p.name, p.position, COALESCE(ec.id, pc.id), COALESCE(ec.name, pc.name)
        ORDER BY goals DESC, p.name ASC
        LIMIT " . intval($limit) . "
    ");
    $stmt->execute(array($competition_id));
    return $stmt->fetchAll();
}

// ─────────────────────────────────────────────
// 2.1.12  Таблица ассистентов
// ─────────────────────────────────────────────
function pm5_get_top_assists($pdo, $competition_id, $limit = 20) {
    $stmt = $pdo->prepare("
        SELECT me.player_id, p.name, p.position,
               COALESCE(ec.id, pc.id) AS club_id,
               COALESCE(ec.name, pc.name) AS club_name,
               COUNT(*) AS assists
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN players p ON p.id = me.player_id
        LEFT JOIN clubs ec ON ec.id = me.club_id
        LEFT JOIN clubs pc ON pc.id = p.club_id
        WHERE me.event_type = 'assist' AND m.competition_id = ? AND m.status = 'played'
        GROUP BY me.player_id, p.name, p.position, COALESCE(ec.id, pc.id), COALESCE(ec.name, pc.name)
        ORDER BY assists DESC, p.name ASC
        LIMIT " . intval($limit) . "
    ");
    $stmt->execute(array($competition_id));
    return $stmt->fetchAll();
}

// ─────────────────────────────────────────────
// 2.1.13  Таблица дисциплины
// ─────────────────────────────────────────────
function pm5_get_discipline_table($pdo, $competition_id, $limit = 20) {
    $stmt = $pdo->prepare("
        SELECT me.player_id, p.name, p.position,
               COALESCE(ec.id, pc.id) AS club_id,
               COALESCE(ec.name, pc.name) AS club_name,
               SUM(CASE WHEN me.event_type = 'yellow_card' THEN 1 ELSE 0 END) AS yellows,
               SUM(CASE WHEN me.event_type IN ('red_card','second_yellow') THEN 1 ELSE 0 END) AS reds
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN players p ON p.id = me.player_id
        LEFT JOIN clubs ec ON ec.id = me.club_id
        LEFT JOIN clubs pc ON pc.id = p.club_id
        WHERE me.event_type IN ('yellow_card','red_card','second_yellow')
              AND m.competition_id = ? AND m.status = 'played'
        GROUP BY me.player_id, p.name, p.position, COALESCE(ec.id, pc.id), COALESCE(ec.name, pc.name)
        ORDER BY reds DESC, yellows DESC, p.name ASC
        LIMIT " . intval($limit) . "
    ");
    $stmt->execute(array($competition_id));
    return $stmt->fetchAll();
}

// ─────────────────────────────────────────────
// 2.1.14  Таблица травм
// ─────────────────────────────────────────────
function pm5_get_injuries_table($pdo, $competition_id, $limit = 20) {
    $stmt = $pdo->prepare("
        SELECT me.player_id, p.name, p.position,
               COALESCE(ec.id, pc.id) AS club_id,
               COALESCE(ec.name, pc.name) AS club_name,
               SUM(CASE WHEN me.event_type = 'injury_light' THEN 1 ELSE 0 END) AS light,
               SUM(CASE WHEN me.event_type = 'injury_heavy' THEN 1 ELSE 0 END) AS heavy
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN players p ON p.id = me.player_id
        LEFT JOIN clubs ec ON ec.id = me.club_id
        LEFT JOIN clubs pc ON pc.id = p.club_id
        WHERE me.event_type IN ('injury_light','injury_heavy')
              AND m.competition_id = ? AND m.status = 'played'
        GROUP BY me.player_id, p.name, p.position, COALESCE(ec.id, pc.id), COALESCE(ec.name, pc.name)
        ORDER BY heavy DESC, light DESC, p.name ASC
        LIMIT " . intval($limit) . "
    ");
    $stmt->execute(array($competition_id));
    return $stmt->fetchAll();
}

// ─────────────────────────────────────────────
// 2.1.15  Таблица MVP
// ─────────────────────────────────────────────
function pm5_get_mvp_table($pdo, $competition_id, $limit = 20) {
    $stmt = $pdo->prepare("
        SELECT me.player_id, p.name, p.position,
               COALESCE(ec.id, pc.id) AS club_id,
               COALESCE(ec.name, pc.name) AS club_name,
               COUNT(*) AS mvp_count
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN players p ON p.id = me.player_id
        LEFT JOIN clubs ec ON ec.id = me.club_id
        LEFT JOIN clubs pc ON pc.id = p.club_id
        WHERE me.event_type = 'mvp' AND m.competition_id = ? AND m.status = 'played'
        GROUP BY me.player_id, p.name, p.position, COALESCE(ec.id, pc.id), COALESCE(ec.name, pc.name)
        ORDER BY mvp_count DESC, p.name ASC
        LIMIT " . intval($limit) . "
    ");
    $stmt->execute(array($competition_id));
    return $stmt->fetchAll();
}

// ─────────────────────────────────────────────
// Лог изменений матча (4.6.6)
// ─────────────────────────────────────────────
function pm5_match_edit_log($pdo, $match_id, $user_id, $action_text) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO match_edit_log (match_id, user_id, action_text, created_at)
            VALUES (?, ?, ?, NOW())
        ");
        $stmt->execute(array(intval($match_id), intval($user_id), $action_text));
    } catch (Exception $e) {
        // Таблица может ещё не существовать — молча пропускаем
    }
}
