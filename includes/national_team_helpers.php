<?php
/**
 * Ядро модуля «Сборные / ЧМ».
 * См. docs/NATIONAL_TEAMS.md (§2, §4, §5, §6).
 *
 * Принципы:
 *  - Вызов в сборную — строго по гражданству (players.nationality == national_teams.country).
 *  - Заявка ровно 23 игрока, минимум 2 вратаря (GK).
 *  - Состав привязан к сезону (national_team_squads.season_id), заморожен после старта ЧМ.
 *  - Тренер сборной — отдельная связка от клубной: users.club_id НЕ трогаем.
 *  - История контрактов — общая таблица manager_contracts (subject_type='national_team').
 *
 * Весь модуль работает через PDO ($pdo из includes/db.php).
 */

define('PM5_NT_SQUAD_SIZE', 23);   // ровно столько игроков в заявке
define('PM5_NT_MIN_GK', 2);        // минимум вратарей

/* ============================================================
 * Утилиты
 * ============================================================ */

/**
 * Является ли игрок вратарём по CSV-позиции (players.position).
 * GK считается, если 'GK' присутствует среди позиций (через запятую).
 */
function pm5_nt_is_gk($position_csv) {
    foreach (explode(',', (string)$position_csv) as $p) {
        if (strtoupper(trim($p)) === 'GK') return true;
    }
    return false;
}

/**
 * Основная (первая) позиция из CSV players.position.
 */
function pm5_nt_primary_position($csv) {
    $parts = explode(',', (string)$csv);
    return strtoupper(trim($parts[0]));
}

/**
 * Линия игрока: 'GK' | 'DEF' | 'MID' | 'ATT'.
 * Вратарь определяется по любому токену GK (как в валидации заявки),
 * остальные — по основной позиции. Неизвестное → полузащита.
 */
function pm5_nt_position_line($csv) {
    if (pm5_nt_is_gk($csv)) return 'GK';
    $p = pm5_nt_primary_position($csv);
    if (in_array($p, array('CB', 'CWP', 'CBT', 'SB', 'WB', 'RB', 'LB'), true)) return 'DEF';
    if (in_array($p, array('DMF', 'CMF', 'SMF', 'AMF', 'LMF', 'RMF', 'CM', 'DM', 'AM'), true)) return 'MID';
    if (in_array($p, array('WG', 'WF', 'LWG', 'RWG', 'LWF', 'RWF', 'SS', 'CF', 'ST'), true)) return 'ATT';
    return 'MID';
}

/**
 * Порядковый ранг линии для сортировки (GK→DEF→MID→ATT).
 */
function pm5_nt_line_rank($line) {
    $r = array('GK' => 0, 'DEF' => 1, 'MID' => 2, 'ATT' => 3);
    return isset($r[$line]) ? $r[$line] : 4;
}

/**
 * Короткая русская метка линии.
 */
function pm5_nt_line_label($line) {
    $m = array('GK' => 'Вратари', 'DEF' => 'Защитники', 'MID' => 'Полузащитники', 'ATT' => 'Нападающие');
    return isset($m[$line]) ? $m[$line] : $line;
}

/**
 * ID активного сезона (seasons.status='active'), либо null.
 */
function pm5_nt_active_season_id($pdo) {
    $id = $pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1")->fetchColumn();
    return $id ? (int)$id : null;
}

/**
 * Строка сборной по id (или null).
 */
function pm5_nt_get_team($pdo, $team_id) {
    $st = $pdo->prepare("SELECT * FROM national_teams WHERE id = ?");
    $st->execute(array((int)$team_id));
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Нация для ПОДБОРА игроков (сверяется с players.nationality).
 * По умолчанию = country. Если задан match_nationality (напр. сборная
 * «Kazakhstan», а игроки в option-файле числятся как «Free Nationality») —
 * берём его. Так страна/флаг (country) отделены от гражданства игроков.
 */
function pm5_nt_eligibility_nationality($team) {
    if (is_array($team) && isset($team['match_nationality'])) {
        $mn = trim((string)$team['match_nationality']);
        if ($mn !== '') return $mn;
    }
    return (is_array($team) && isset($team['country'])) ? (string)$team['country'] : '';
}

/**
 * Гарантирует доп. колонки national_teams (self-heal на хостинге без ручной
 * миграции). Вызывать там, где правится сборная.
 *  - match_nationality: нация для ПОДБОРА игроков (если ≠ country).
 *  - option_file_nation: реальная нация option-файла, в ростер которой класть
 *    вызванных при экспорте (напр. Kazakhstan → Wales). См. колонку ROSTER
 *    NATION в admin/export_roster_csv.php и CSVImporter редактора.
 */
function pm5_nt_ensure_match_nationality_column($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $c = $pdo->query("SHOW COLUMNS FROM national_teams LIKE 'match_nationality'");
        if ($c && $c->fetch() === false) {
            $pdo->exec("ALTER TABLE national_teams ADD COLUMN match_nationality VARCHAR(96) NULL AFTER country");
        }
        $c2 = $pdo->query("SHOW COLUMNS FROM national_teams LIKE 'option_file_nation'");
        if ($c2 && $c2->fetch() === false) {
            $pdo->exec("ALTER TABLE national_teams ADD COLUMN option_file_nation VARCHAR(96) NULL AFTER match_nationality");
        }
    } catch (Exception $e) {
        // нет прав/таблицы — фичи деградируют (eligibility -> country, без ROSTER NATION)
    }
}

/**
 * Лого сборной как HTML.
 * По умолчанию = флаг страны (авто-подтягивание через includes/flag_helpers.php,
 * так же как национальность в player.php). Если у сборной задан кастомный logo
 * (URL/путь) — он в приоритете (квадратный герб).
 *
 * @param array $team строка national_teams (нужны country, name, logo)
 * @param int   $px   ширина флага в px (высота = 2/3 от ширины, формат 4x3)
 */
function pm5_nt_logo_html($team, $px = 28) {
    if (!is_array($team)) return '';
    $px   = (int)$px;
    $name = isset($team['name']) ? (string)$team['name'] : '';
    $alt  = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

    // Кастомный герб (если админ задал logo вручную) — переопределяет флаг.
    $logo = isset($team['logo']) ? trim((string)$team['logo']) : '';
    if ($logo !== '') {
        $src = htmlspecialchars($logo, ENT_QUOTES, 'UTF-8');
        return '<img src="' . $src . '" alt="' . $alt . '" title="' . $alt . '" '
             . 'style="width:' . $px . 'px;height:' . $px . 'px;object-fit:contain;vertical-align:middle;">';
    }

    // Авто-флаг по стране.
    require_once __DIR__ . '/flag_helpers.php';
    $country = isset($team['country']) ? (string)$team['country'] : '';
    $iso = pm5_nationality_to_iso($country);
    $h = (int)round($px * 3 / 4);
    $style = 'width:' . $px . 'px;height:' . $h . 'px;object-fit:cover;border-radius:3px;'
           . 'vertical-align:middle;background:rgba(255,255,255,0.04);'
           . 'box-shadow:0 0 0 1px rgba(255,255,255,0.08);';
    if ($iso === '') {
        // Страна не распознана — мягкий плейсхолдер.
        return '<span title="' . htmlspecialchars($country, ENT_QUOTES, 'UTF-8') . '" '
             . 'style="display:inline-block;width:' . $px . 'px;height:' . $h . 'px;border-radius:3px;'
             . 'background:rgba(255,255,255,0.06);vertical-align:middle;"></span>';
    }
    return '<img src="https://cdn.jsdelivr.net/npm/flag-icons@7/flags/4x3/' . $iso . '.svg" '
         . 'alt="' . $alt . '" title="' . $alt . '" style="' . $style . '">';
}

/**
 * Источник фото игрока — та же логика, что в player.php:
 *  1) есть id_sofifa (≥4 симв.) → фото с Sofifa CDN через прокси draft.php?img=1
 *  2) иначе локальный файл img/players/{id}.png (если существует)
 *  3) иначе заглушка img/players/default.png
 * Пути относительные от корня (страницы сборных лежат в корне).
 */
function pm5_player_photo_src($id, $id_sofifa = null) {
    $id = (int)$id;
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf_id = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        $cdn_url = 'https://cdn.sofifa.net/players/' . substr($sf_id, 0, 3) . '/' . substr($sf_id, 3) . '/26_120.png';
        return 'draft.php?img=1&url=' . urlencode($cdn_url);
    }
    if (file_exists("img/players/{$id}.png")) {
        return "img/players/{$id}.png";
    }
    return 'img/players/default.png';
}

/* ============================================================
 * Eligibility (вызов по гражданству)
 * ============================================================ */

/**
 * Достроить производные поля строки кандидата (линия, фото, ключ выбора).
 * $registered=1 → заигран (есть в players, имеет players.id, можно показать клуб).
 * $registered=0 → только в реестре (pes_roster), клуба не показываем; вызов
 *   материализует игрока в players (см. pm5_nt_materialize_roster_player).
 */
function pm5_nt_build_candidate($base, $registered) {
    $pos        = (string)$base['position'];
    $line       = pm5_nt_position_line($pos);
    $registered = $registered ? 1 : 0;
    $pid        = isset($base['pid']) ? (int)$base['pid'] : 0;
    $pes        = isset($base['pes']) ? (int)$base['pes'] : 0;
    return array(
        'registered' => $registered,
        'pid'        => $pid,
        'pes'        => $pes,
        // Уникальный ключ строки и значение чекбокса: число (players.id) для
        // заигранных, 'roster:<id_pes>' для незаигранных.
        'key'        => $registered ? (string)$pid : ('roster:' . $pes),
        'name'       => $base['name'],
        'age'        => (int)$base['age'],
        'position'   => $pos,
        'club_id'    => isset($base['club_id']) ? $base['club_id'] : null,
        'club_name'  => isset($base['club_name']) ? $base['club_name'] : null,
        'is_gk'      => pm5_nt_is_gk($pos) ? 1 : 0,
        'line'       => $line,
        'line_rank'  => pm5_nt_line_rank($line),
        'pos_main'   => pm5_nt_primary_position($pos),
        'photo'      => $registered
            ? pm5_player_photo_src($pid, isset($base['id_sofifa']) ? $base['id_sofifa'] : null)
            : 'img/players/default.png',
    );
}

/**
 * Игроки, доступные для вызова в сборную: nationality == country (case-insensitive, trim).
 * Включает и заигранных (players), и незаигранных из реестра (pes_roster), у которых
 * нет записи в players. У незаигранных клуб НЕ показываем (см. pm5_nt_build_candidate).
 * @return array[] [ {key, registered, pid, pes, name, age, position, club_name, is_gk, line, photo, ...} ]
 */
function pm5_nt_eligible_players($pdo, $team_id) {
    $team = pm5_nt_get_team($pdo, $team_id);
    if (!$team) return array();
    $country = pm5_nt_eligibility_nationality($team);

    $rows = array();

    // 1) Заигранные (players) — с клубом.
    $st = $pdo->prepare("
        SELECT p.id, p.name, p.age, p.position, p.club_id, p.id_sofifa,
               c.name AS club_name
        FROM players p
        LEFT JOIN clubs c ON c.id = p.club_id
        WHERE LOWER(TRIM(p.nationality)) = LOWER(TRIM(?))
    ");
    $st->execute(array($country));
    foreach ($st->fetchAll() as $r) {
        $rows[] = pm5_nt_build_candidate(array(
            'pid'       => (int)$r['id'],
            'name'      => $r['name'],
            'age'       => $r['age'],
            'position'  => $r['position'],
            'club_id'   => $r['club_id'],
            'club_name' => $r['club_name'],
            'id_sofifa' => isset($r['id_sofifa']) ? $r['id_sofifa'] : null,
        ), 1);
    }

    // 2) Незаигранные из реестра (pes_roster), которых ещё нет в players (по id_pes).
    //    Позиция — positions_all (CSV всех позиций) при наличии, иначе одиночная position.
    //    Клуб (club_team) НЕ показываем — он остаётся в реестре до фактического вызова.
    $st2 = $pdo->prepare("
        SELECT r.id_pes, r.name, r.age, r.position, r.positions_all
        FROM pes_roster r
        LEFT JOIN players p ON p.id_pes = r.id_pes
        WHERE LOWER(TRIM(r.nationality)) = LOWER(TRIM(?)) AND p.id IS NULL
    ");
    $st2->execute(array($country));
    foreach ($st2->fetchAll() as $r) {
        $pos = ($r['positions_all'] !== null && $r['positions_all'] !== '')
             ? $r['positions_all']
             : (string)$r['position'];
        $rows[] = pm5_nt_build_candidate(array(
            'pes'      => (int)$r['id_pes'],
            'name'     => $r['name'],
            'age'      => $r['age'],
            'position' => $pos,
        ), 0);
    }

    // Сортировка по линиям (GK→DEF→MID→ATT), затем по основной позиции и имени.
    usort($rows, function ($a, $b) {
        if ($a['line_rank'] !== $b['line_rank']) return $a['line_rank'] - $b['line_rank'];
        $c = strcmp($a['pos_main'], $b['pos_main']);
        if ($c !== 0) return $c;
        return strcmp($a['name'], $b['name']);
    });
    return $rows;
}

/* ============================================================
 * Валидация и работа с заявкой
 * ============================================================ */

/**
 * Проверка заявки: ровно 23 игрока, ≥2 GK, все по гражданству, без дублей.
 * @param int[] $player_ids
 * @return array { ok: bool, errors: string[] }
 */
function pm5_nt_validate_squad($pdo, $team_id, $player_ids) {
    $errors = array();
    $team = pm5_nt_get_team($pdo, $team_id);
    if (!$team) {
        return array('ok' => false, 'errors' => array('Сборная не найдена.'));
    }

    // Нормализация + дубли
    $ids = array();
    foreach ($player_ids as $pid) {
        $pid = (int)$pid;
        if ($pid > 0) $ids[] = $pid;
    }
    $unique = array_values(array_unique($ids));
    if (count($unique) !== count($ids)) {
        $errors[] = 'В заявке есть повторяющиеся игроки.';
    }
    $ids = $unique;

    if (count($ids) !== PM5_NT_SQUAD_SIZE) {
        $errors[] = 'В заявке должно быть ровно ' . PM5_NT_SQUAD_SIZE . ' игроков (сейчас ' . count($ids) . ').';
    }

    if (empty($ids)) {
        return array('ok' => empty($errors), 'errors' => $errors);
    }

    // Подтягиваем игроков и сверяем гражданство + считаем вратарей
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name, position, nationality FROM players WHERE id IN ($ph)");
    $st->execute($ids);
    $found = array();
    foreach ($st->fetchAll() as $p) $found[(int)$p['id']] = $p;

    $gk = 0;
    $country = strtolower(trim(pm5_nt_eligibility_nationality($team)));
    foreach ($ids as $pid) {
        if (!isset($found[$pid])) {
            $errors[] = 'Игрок #' . $pid . ' не найден.';
            continue;
        }
        $p = $found[$pid];
        if (strtolower(trim((string)$p['nationality'])) !== $country) {
            $errors[] = 'Игрок «' . $p['name'] . '» не подходит по гражданству.';
        }
        if (pm5_nt_is_gk($p['position'])) $gk++;
    }
    if ($gk < PM5_NT_MIN_GK) {
        $errors[] = 'В заявке должно быть минимум ' . PM5_NT_MIN_GK . ' вратаря (GK), сейчас ' . $gk . '.';
    }

    return array('ok' => empty($errors), 'errors' => $errors);
}

/**
 * Текущий состав сборной на сезон (заявка).
 * @return array[] [ {squad_id, player_id, name, age, position, club_id, club_name, salary, is_gk, called_at} ]
 */
function pm5_nt_get_squad($pdo, $team_id, $season_id) {
    $st = $pdo->prepare("
        SELECT s.id AS squad_id, s.player_id, s.called_at,
               p.name, p.age, p.position, p.club_id, p.salary,
               p.id_sofifa, p.nationality,
               c.name AS club_name
        FROM national_team_squads s
        JOIN players p ON p.id = s.player_id
        LEFT JOIN clubs c ON c.id = p.club_id
        WHERE s.national_team_id = ? AND s.season_id = ?
        ORDER BY (p.position = 'GK') DESC, p.name ASC
    ");
    $st->execute(array((int)$team_id, (int)$season_id));
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['player_id'] = (int)$r['player_id'];
        $r['is_gk']     = pm5_nt_is_gk($r['position']) ? 1 : 0;
    }
    unset($r);
    return $rows;
}

/**
 * Сохранить заявку на сезон (полная замена). Валидирует перед записью.
 * Работает в транзакции: удаляет прежний состав сезона и пишет новый.
 * @return array { ok: bool, errors: string[] }
 */
function pm5_nt_set_squad($pdo, $team_id, $season_id, $player_ids, $called_by = null) {
    $team_id = (int)$team_id;
    $season_id = (int)$season_id;

    $valid = pm5_nt_validate_squad($pdo, $team_id, $player_ids);
    if (!$valid['ok']) return $valid;

    // Уникализируем (валидация уже это проверила, но на всякий случай)
    $ids = array_values(array_unique(array_map('intval', $player_ids)));

    try {
        $pdo->beginTransaction();
        $del = $pdo->prepare("DELETE FROM national_team_squads WHERE national_team_id = ? AND season_id = ?");
        $del->execute(array($team_id, $season_id));

        $ins = $pdo->prepare("
            INSERT INTO national_team_squads (national_team_id, player_id, season_id, called_at, called_by)
            VALUES (?, ?, ?, NOW(), ?)
        ");
        foreach ($ids as $pid) {
            $ins->execute(array($team_id, $pid, $season_id, $called_by ? (int)$called_by : null));
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return array('ok' => false, 'errors' => array('Ошибка сохранения заявки: ' . $e->getMessage()));
    }

    return array('ok' => true, 'errors' => array());
}

/* ============================================================
 * Перенос игрока из реестра (pes_roster) в players при вызове
 * ============================================================ */

/**
 * Колонки, общие для players и pes_roster (для переноса игрока при вызове).
 * Исключаются служебные поля реестра и поля, задаваемые отдельно (club_id = NULL).
 * id_pes входит — он связывает запись players с исходным слотом реестра.
 * @return string[] имена колонок (без обратных кавычек)
 */
function pm5_nt_player_roster_shared_cols($pdo) {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cols_of = function ($table) use ($pdo) {
        $out = array();
        foreach ($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll() as $c) {
            $out[$c['Field']] = true;
        }
        return $out;
    };
    $pcols = $cols_of('players');
    $rcols = $cols_of('pes_roster');

    // Не переносим: PK/служебные поля players и реестра, клуб (ставим NULL).
    $exclude = array(
        'id' => true, 'club_id' => true, 'club_team' => true,
        'disposable' => true, 'linked_player_id' => true, 'source' => true,
        'updated_at' => true,
    );

    $shared = array();
    foreach ($rcols as $col => $_) {
        if (isset($exclude[$col])) continue;
        if (isset($pcols[$col])) $shared[] = $col;
    }
    $cache = $shared;
    return $shared;
}

/**
 * Перенести (материализовать) незаигранного игрока из pes_roster в players.
 * Игрок появляется в players с тем же id_pes и всеми атрибутами реестра,
 * но БЕЗ клуба (club_id = NULL). Идемпотентна: если игрок с этим id_pes уже
 * есть в players — возвращает его id и просто чинит связь в реестре.
 *
 * ВАЖНО: не открывает собственную транзакцию — вызывается внутри транзакции
 * pm5_nt_set_squad_mixed, чтобы перенос и сохранение заявки были атомарны.
 *
 * @return int players.id перенесённого/существующего игрока
 * @throws PDOException
 */
function pm5_nt_materialize_roster_player($pdo, $id_pes) {
    $id_pes = (int)$id_pes;

    // Уже заигран? (есть в players с этим id_pes)
    $st = $pdo->prepare("SELECT id FROM players WHERE id_pes = ? LIMIT 1");
    $st->execute(array($id_pes));
    $existing = $st->fetchColumn();
    if ($existing) {
        $pdo->prepare("UPDATE pes_roster SET linked_player_id = ? WHERE id_pes = ?")
            ->execute(array((int)$existing, $id_pes));
        return (int)$existing;
    }

    // Перенос всех общих атрибутов реестра в players (club_id остаётся NULL).
    $shared = pm5_nt_player_roster_shared_cols($pdo);
    if (empty($shared)) {
        throw new PDOException('Не удалось определить колонки для переноса игрока из реестра.');
    }
    $collist = '`' . implode('`,`', $shared) . '`';
    $ins = $pdo->prepare("INSERT INTO players ($collist) SELECT $collist FROM pes_roster WHERE id_pes = ?");
    $ins->execute(array($id_pes));
    $new_id = (int)$pdo->lastInsertId();

    // Связь реестра с новой записью players (слот теперь занят реальным игроком).
    $pdo->prepare("UPDATE pes_roster SET linked_player_id = ?, source = 'db' WHERE id_pes = ?")
        ->execute(array($new_id, $id_pes));

    return $new_id;
}

/**
 * Сохранить заявку из смешанного набора: заигранные (players.id) + незаигранные
 * (id_pes из pes_roster). Незаигранные переносятся в players при сохранении.
 *
 * Сначала ПОЛНАЯ проверка (23 игрока, ≥2 GK, гражданство) ДО создания записей —
 * чтобы при ошибке не плодить осиротевших игроков. Перенос и запись заявки идут
 * в одной транзакции (атомарно).
 *
 * @param int[] $reg_ids    players.id заигранных
 * @param int[] $roster_pes id_pes незаигранных из реестра
 * @return array { ok: bool, errors: string[] }
 */
function pm5_nt_set_squad_mixed($pdo, $team_id, $season_id, $reg_ids, $roster_pes, $called_by = null) {
    $team_id   = (int)$team_id;
    $season_id = (int)$season_id;

    $team = pm5_nt_get_team($pdo, $team_id);
    if (!$team) return array('ok' => false, 'errors' => array('Сборная не найдена.'));
    $country = strtolower(trim(pm5_nt_eligibility_nationality($team)));

    $to_pos_ints = function ($arr) {
        $out = array();
        foreach ((array)$arr as $v) { $v = (int)$v; if ($v > 0) $out[] = $v; }
        return array_values(array_unique($out));
    };
    $reg_ids    = $to_pos_ints($reg_ids);
    $roster_pes = $to_pos_ints($roster_pes);

    $errors = array();
    $gk = 0;
    $total = 0;

    // --- Проверка заигранных ---
    if ($reg_ids) {
        $ph = implode(',', array_fill(0, count($reg_ids), '?'));
        $st = $pdo->prepare("SELECT id, name, position, nationality FROM players WHERE id IN ($ph)");
        $st->execute($reg_ids);
        $found = array();
        foreach ($st->fetchAll() as $p) $found[(int)$p['id']] = $p;
        foreach ($reg_ids as $pid) {
            if (!isset($found[$pid])) { $errors[] = 'Игрок #' . $pid . ' не найден.'; continue; }
            $p = $found[$pid];
            if (strtolower(trim((string)$p['nationality'])) !== $country) {
                $errors[] = 'Игрок «' . $p['name'] . '» не подходит по гражданству.';
            }
            if (pm5_nt_is_gk($p['position'])) $gk++;
            $total++;
        }
    }

    // --- Проверка незаигранных (реестр) ---
    if ($roster_pes) {
        $ph = implode(',', array_fill(0, count($roster_pes), '?'));
        $st = $pdo->prepare("SELECT id_pes, name, position, positions_all, nationality FROM pes_roster WHERE id_pes IN ($ph)");
        $st->execute($roster_pes);
        $found = array();
        foreach ($st->fetchAll() as $r) $found[(int)$r['id_pes']] = $r;
        foreach ($roster_pes as $rp) {
            if (!isset($found[$rp])) { $errors[] = 'Игрок реестра #' . $rp . ' не найден.'; continue; }
            $r = $found[$rp];
            if (strtolower(trim((string)$r['nationality'])) !== $country) {
                $errors[] = 'Игрок «' . $r['name'] . '» не подходит по гражданству.';
            }
            $pos = ($r['positions_all'] !== null && $r['positions_all'] !== '') ? $r['positions_all'] : (string)$r['position'];
            if (pm5_nt_is_gk($pos)) $gk++;
            $total++;
        }
    }

    if ($total !== PM5_NT_SQUAD_SIZE) {
        $errors[] = 'В заявке должно быть ровно ' . PM5_NT_SQUAD_SIZE . ' игроков (сейчас ' . $total . ').';
    }
    if ($gk < PM5_NT_MIN_GK) {
        $errors[] = 'В заявке должно быть минимум ' . PM5_NT_MIN_GK . ' вратаря (GK), сейчас ' . $gk . '.';
    }
    if ($errors) return array('ok' => false, 'errors' => $errors);

    // --- Перенос реестровых + запись заявки (атомарно) ---
    try {
        $pdo->beginTransaction();

        $all_ids = $reg_ids;
        foreach ($roster_pes as $rp) {
            $all_ids[] = pm5_nt_materialize_roster_player($pdo, $rp);
        }
        $all_ids = array_values(array_unique(array_map('intval', $all_ids)));

        $del = $pdo->prepare("DELETE FROM national_team_squads WHERE national_team_id = ? AND season_id = ?");
        $del->execute(array($team_id, $season_id));

        $ins = $pdo->prepare("
            INSERT INTO national_team_squads (national_team_id, player_id, season_id, called_at, called_by)
            VALUES (?, ?, ?, NOW(), ?)
        ");
        foreach ($all_ids as $pid) {
            $ins->execute(array($team_id, $pid, $season_id, $called_by ? (int)$called_by : null));
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return array('ok' => false, 'errors' => array('Ошибка сохранения заявки: ' . $e->getMessage()));
    }

    return array('ok' => true, 'errors' => array());
}

/* ============================================================
 * Окно заморозки состава
 * ============================================================ */

/**
 * Срок подачи заявок сезона (seasons.nt_squad_deadline) или null, если не задан.
 * Возвращается «как есть» — каноническое время Europe/Moscow.
 */
function pm5_nt_squad_deadline($pdo, $season_id) {
    $season_id = (int)$season_id;
    if ($season_id <= 0) return null;
    $st = $pdo->prepare("SELECT nt_squad_deadline FROM seasons WHERE id = ?");
    $st->execute(array($season_id));
    $d = $st->fetchColumn();
    return ($d !== false && $d !== null && $d !== '') ? $d : null;
}

/**
 * Открыт ли вызов в сборную для сезона.
 *
 * Правило (§6, выбранный вариант): окно открыто, пока NOW() < seasons.nt_squad_deadline.
 * Если дедлайн не задан (NULL) — окно открыто (редактировать можно свободно,
 * пока админ не установит срок). Сравнение через MySQL NOW() — единый часовой пояс.
 */
function pm5_nt_squad_window_open($pdo, $season_id) {
    $season_id = (int)$season_id;
    if ($season_id <= 0) return false;
    $st = $pdo->prepare("
        SELECT (nt_squad_deadline IS NULL OR NOW() < nt_squad_deadline) AS is_open
        FROM seasons WHERE id = ?
    ");
    $st->execute(array($season_id));
    $val = $st->fetchColumn();
    if ($val === false) return false; // сезон не найден
    return ((int)$val === 1);
}

/* ============================================================
 * Назначение / снятие тренера сборной (с историей контрактов)
 * ============================================================ */

/**
 * Назначить тренера сборной. users.club_id НЕ трогаем (связка отдельная).
 * По умолчанию один тренер ведёт максимум одну сборную (§11).
 * @return array { ok: bool, error: string }
 */
function pm5_nt_assign_manager($pdo, $team_id, $user_id) {
    $team_id = (int)$team_id;
    $user_id = (int)$user_id;

    $team = pm5_nt_get_team($pdo, $team_id);
    if (!$team) return array('ok' => false, 'error' => 'Сборная не найдена.');

    // Один тренер — одна сборная: проверяем, не ведёт ли он другую.
    if ($user_id > 0) {
        $chk = $pdo->prepare("SELECT id, name FROM national_teams WHERE manager_id = ? AND id <> ?");
        $chk->execute(array($user_id, $team_id));
        $other = $chk->fetch();
        if ($other) {
            return array('ok' => false, 'error' => 'Этот тренер уже ведёт сборную «' . $other['name'] . '». Сначала снимите его оттуда.');
        }
    }

    $old_manager_id = (int)$team['manager_id'];
    if ($old_manager_id === $user_id) {
        return array('ok' => true, 'error' => '');
    }

    try {
        $pdo->beginTransaction();

        $upd = $pdo->prepare("UPDATE national_teams SET manager_id = ? WHERE id = ?");
        $upd->execute(array($user_id > 0 ? $user_id : null, $team_id));

        // Закрыть прежний активный контракт сборной
        if ($old_manager_id > 0) {
            $close = $pdo->prepare("
                UPDATE manager_contracts
                SET ended_at = NOW(), end_reason = 'manual'
                WHERE subject_type = 'national_team' AND national_team_id = ?
                  AND user_id = ? AND ended_at IS NULL
            ");
            $close->execute(array($team_id, $old_manager_id));
        }
        // Открыть новый
        if ($user_id > 0) {
            $open = $pdo->prepare("
                INSERT INTO manager_contracts (user_id, subject_type, club_id, national_team_id, started_at, ended_at)
                VALUES (?, 'national_team', NULL, ?, NOW(), NULL)
            ");
            $open->execute(array($user_id, $team_id));
        }

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return array('ok' => false, 'error' => 'Ошибка назначения: ' . $e->getMessage());
    }

    // Появился тренер сборной — снимаем замены (ИО), открытые на прежнего тренера.
    if ($user_id > 0 && $old_manager_id > 0) {
        require_once __DIR__ . '/io_helpers.php';
        global $db; // legacy mysql-хэндл для уведомлений, если страница его подняла
        pm5_io_revoke_on_manager_assigned(
            $pdo, isset($db) ? $db : null, 'national_team', $team_id, $user_id, $old_manager_id, $user_id
        );
    }

    return array('ok' => true, 'error' => '');
}

/**
 * Снять тренера сборной (освобождение).
 * @param string $reason 'manual' | 'goal_failed' | 'season_end'
 * @return array { ok: bool, error: string }
 */
function pm5_nt_release_manager($pdo, $team_id, $reason = 'manual') {
    $team_id = (int)$team_id;
    $allowed = array('manual', 'goal_failed', 'season_end');
    if (!in_array($reason, $allowed, true)) $reason = 'manual';

    $team = pm5_nt_get_team($pdo, $team_id);
    if (!$team) return array('ok' => false, 'error' => 'Сборная не найдена.');

    $old_manager_id = (int)$team['manager_id'];
    if ($old_manager_id <= 0) {
        return array('ok' => true, 'error' => ''); // уже вакантна
    }

    try {
        $pdo->beginTransaction();
        $upd = $pdo->prepare("UPDATE national_teams SET manager_id = NULL WHERE id = ?");
        $upd->execute(array($team_id));

        $close = $pdo->prepare("
            UPDATE manager_contracts
            SET ended_at = NOW(), end_reason = ?
            WHERE subject_type = 'national_team' AND national_team_id = ?
              AND user_id = ? AND ended_at IS NULL
        ");
        $close->execute(array($reason, $team_id, $old_manager_id));
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return array('ok' => false, 'error' => 'Ошибка освобождения: ' . $e->getMessage());
    }

    return array('ok' => true, 'error' => '');
}

/* ============================================================
 * Стадии цели (enum goal_stage) — см. §5.1
 * ============================================================ */

/**
 * Числовой ранг стадии (для сравнения «достигнуто >= цель»).
 */
function pm5_nt_stage_rank($stage) {
    $map = array(
        'group'    => 0,
        'round16'  => 1,
        'quarter'  => 2,
        'semi'     => 3,
        'final'    => 4,
        'champion' => 5,
    );
    return isset($map[$stage]) ? $map[$stage] : -1;
}

/**
 * Человекочитаемое имя стадии.
 */
function pm5_nt_stage_label($stage) {
    $map = array(
        'group'    => 'Группа',
        'round16'  => '1/8 финала',
        'quarter'  => '1/4 финала',
        'semi'     => '1/2 финала',
        'final'    => 'Финал',
        'champion' => 'Чемпион',
    );
    return isset($map[$stage]) ? $map[$stage] : '—';
}

/**
 * Обратное отображение: ранг → строка стадии.
 */
function pm5_nt_stage_by_rank($rank) {
    $arr = array('group', 'round16', 'quarter', 'semi', 'final', 'champion');
    $rank = (int)$rank;
    return ($rank >= 0 && $rank <= 5) ? $arr[$rank] : 'group';
}

/**
 * Стадия плей-офф по названию тура ЧМ ('1/8 финала' → round16 и т.д.).
 * Возвращает строку стадии или null (если тур не является стадией плей-офф цели).
 */
function pm5_nt_round_stage($round_name) {
    $t = function_exists('mb_strtolower') ? mb_strtolower((string)$round_name, 'UTF-8') : (string)$round_name;
    if (strpos($t, '1/8') !== false)  return 'round16';
    if (strpos($t, '1/4') !== false)  return 'quarter';
    if (strpos($t, '1/2') !== false)  return 'semi';
    // Любая другая дробная стадия «1/N финала» (1/16, 1/32, стыковые за выход) —
    // НЕ целевая стадия ЧМ. Отсекаем до проверки финала, иначе подстрока «финал»
    // в «1/16 финала» ошибочно засчиталась бы как финал.
    if (strpos($t, '1/') !== false)   return null;
    // Чистый «Финал» (без дроби). Ищем подстроку «инал» — она одинакова в «Финал»
    // и «финал» (различается лишь регистр первой буквы Ф/ф), поэтому детект не
    // зависит от наличия mbstring (на части хостингов mb_strtolower недоступен).
    if (strpos($t, 'инал') !== false) return 'final';
    return null;
}

/**
 * Победитель матча (id участника) или 0, если ещё не определён.
 * Универсально по home/away_national_team_id (для ЧМ).
 */
function pm5_nt_match_winner($m) {
    $home = (int)$m['home_national_team_id'];
    $away = (int)$m['away_national_team_id'];
    if ($m['status'] === 'technical_home') return $home;
    if ($m['status'] === 'technical_away') return $away;
    if ($m['status'] !== 'played') return 0;
    $hs = (int)$m['home_score']; $as = (int)$m['away_score'];
    if ($hs > $as) return $home;
    if ($as > $hs) return $away;
    // Ничья → пенальти
    $hp = ($m['home_pen'] !== null) ? (int)$m['home_pen'] : null;
    $ap = ($m['away_pen'] !== null) ? (int)$m['away_pen'] : null;
    if ($hp !== null && $ap !== null && $hp !== $ap) return ($hp > $ap) ? $home : $away;
    return 0;
}

/**
 * Максимальная достигнутая сборной стадия в ЧМ (строка стадии).
 * Группа = не вышла в плей-офф; champion = победа в финале. См. §5.1.
 */
function pm5_nt_reached_stage($pdo, $team_id, $competition_id) {
    $team_id = (int)$team_id; $competition_id = (int)$competition_id;

    $rs = $pdo->prepare("
        SELECT id, name, type FROM competition_rounds
        WHERE competition_id = ? AND type IN ('playoff','final','knockout')
        ORDER BY round_number ASC
    ");
    $rs->execute(array($competition_id));
    $rounds = $rs->fetchAll();

    $max_rank = 0; // group
    $champion = false;

    foreach ($rounds as $r) {
        $stage = pm5_nt_round_stage($r['name']);
        if ($stage === null) continue;
        $rank = pm5_nt_stage_rank($stage);

        $mm = $pdo->prepare("
            SELECT id, status, home_score, away_score, home_pen, away_pen,
                   home_national_team_id, away_national_team_id
            FROM matches
            WHERE round_id = ? AND (home_national_team_id = ? OR away_national_team_id = ?)
        ");
        $mm->execute(array((int)$r['id'], $team_id, $team_id));
        $played = $mm->fetchAll();
        if (!$played) continue;

        if ($rank > $max_rank) $max_rank = $rank;

        if ($stage === 'final') {
            foreach ($played as $m) {
                if (pm5_nt_match_winner($m) === $team_id) $champion = true;
            }
        }
    }

    if ($champion) return 'champion';
    return pm5_nt_stage_by_rank($max_rank);
}

/**
 * Проверка целей всех сборных-участниц ЧМ: выставляет goal_failed/goal_checked_at.
 * Вызывать при завершении соревнования (см. §5.2).
 * @return int кол-во сборных с невыполненной целью
 */
function pm5_nt_check_goals_for_competition($pdo, $competition_id) {
    $competition_id = (int)$competition_id;

    $pt = $pdo->prepare("SELECT participant_type FROM competitions WHERE id = ?");
    $pt->execute(array($competition_id));
    if ($pt->fetchColumn() !== 'national_team') return 0;

    $ps = $pdo->prepare("
        SELECT national_team_id FROM competition_participants
        WHERE competition_id = ? AND participant_type = 'national_team' AND national_team_id IS NOT NULL
    ");
    $ps->execute(array($competition_id));
    $failed_count = 0;

    foreach ($ps->fetchAll() as $row) {
        $tid = (int)$row['national_team_id'];
        $team = pm5_nt_get_team($pdo, $tid);
        if (!$team) continue;

        if (empty($team['goal_stage'])) {
            // Цель не задана — фиксируем проверку, флаг не ставим
            $u = $pdo->prepare("UPDATE national_teams SET goal_failed = 0, goal_checked_at = NOW() WHERE id = ?");
            $u->execute(array($tid));
            continue;
        }

        $reached = pm5_nt_reached_stage($pdo, $tid, $competition_id);
        $failed = (pm5_nt_stage_rank($reached) < pm5_nt_stage_rank($team['goal_stage'])) ? 1 : 0;
        if ($failed) $failed_count++;

        $u = $pdo->prepare("UPDATE national_teams SET goal_failed = ?, goal_checked_at = NOW() WHERE id = ?");
        $u->execute(array($failed, $tid));
    }

    return $failed_count;
}
