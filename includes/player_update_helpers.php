<?php
// ─────────────────────────────────────────────────────────────────────────────
// Помощники фичи «Обновление игроков» для тренеров.
//
// Тренер выбирает игроков в 3-дневном окне после ТО; в момент выбора браузер
// тянет свежие характеристики с Sofifa и кладёт снимок (payload) в
// player_update_selections. БД игрока НЕ меняется до дедлайна — на дедлайне
// cron_apply_player_updates.php переносит снимок в players.
//
// Whitelist полей и логика записи — зеркало admin/update_players.php (api=apply):
// пишем ТОЛЬКО игровые характеристики, экономику/имя/id/стили/цвет кожи не трогаем.
// ─────────────────────────────────────────────────────────────────────────────

if (!function_exists('pu_skill_cols')) {

// Колонки-навыки (intval без клампа).
function pu_skill_cols() {
    return array(
        'attack','defence','balance','stamina','speed','acceleration','response','agility',
        'dribble_accuracy','dribble_speed','short_pass_accuracy','short_pass_speed',
        'long_pass_accuracy','long_pass_speed','shot_accuracy','shot_power','shot_technique',
        'free_kick','curling','header','jump','technique','aggression','mentality',
        'gk_ability','teamwork'
    );
}
// Колонки-способности (всегда 0/1).
function pu_ability_cols() {
    return array(
        'dribbling','tactical_dribble','positioning','reaction','playmaking','passing','scoring',
        'one_on_one','post_player','lines','middle_shooting','side','centre','penalties',
        'one_touch_pass','outside','marking','sliding','covering','d_line_control',
        'penalty_stopper','one_on_one_stopper','long_throw'
    );
}
// Физические целые.
function pu_phys_int_cols() {
    return array('age','height','weight','weak_foot_acc','weak_foot_freq','consistency','condition');
}
// Строковые.
function pu_str_cols() {
    return array('foot_side','pitch_side','injury','position','positions_all');
}
// Все whitelist-колонки (для фильтра снимка/чтения текущих значений). nationality — отдельно.
function pu_all_cols() {
    return array_merge(pu_skill_cols(), pu_ability_cols(), pu_phys_int_cols(), pu_str_cols(), array('nationality'));
}

// Существует ли колонка в players (кэш SHOW COLUMNS).
function pu_has_col($db, $name) {
    static $cols = null;
    if ($cols === null) {
        $cols = array();
        $r = mysql_query("SHOW COLUMNS FROM players", $db);
        if ($r) {
            while ($row = mysql_fetch_assoc($r)) { $cols[$row['Field']] = true; }
        }
    }
    return isset($cols[$name]);
}

// Оставить в массиве полей только whitelist-ключи (для безопасного хранения снимка).
function pu_filter_payload($fields) {
    if (!is_array($fields)) return array();
    $allow = array_fill_keys(pu_all_cols(), true);
    $out = array();
    foreach ($fields as $k => $v) {
        if (isset($allow[$k])) $out[$k] = $v;
    }
    return $out;
}

// Применить снимок полей к игроку (та же санитизация, что admin/update_players.php api=apply).
// Возвращает array('ok'=>bool, 'changed'=>array(колонки), 'error'=>string|null, 'note'=>string|null).
function pu_apply_fields($db, $player_id, $fields) {
    $pid = intval($player_id);
    if ($pid <= 0 || !is_array($fields)) {
        return array('ok' => false, 'changed' => array(), 'error' => 'bad_request', 'note' => null);
    }

    $cur = null;
    $cr = mysql_query("SELECT * FROM players WHERE id = $pid LIMIT 1", $db);
    if ($cr && mysql_num_rows($cr) > 0) $cur = mysql_fetch_assoc($cr);
    if ($cur === null) {
        return array('ok' => false, 'changed' => array(), 'error' => 'not_found', 'note' => null);
    }

    $sets = array();
    $changed = array();

    // Способности: всегда 0/1 (в т.ч. сброс в 0).
    foreach (pu_ability_cols() as $col) {
        if (!pu_has_col($db, $col)) continue;
        if (!array_key_exists($col, $fields)) continue;
        $v = (intval($fields[$col]) > 0) ? 1 : 0;
        $sets[] = "`$col` = $v";
        if (intval($cur[$col]) !== $v) $changed[] = $col;
    }
    // Скиллы: intval, пустое — пропуск.
    foreach (pu_skill_cols() as $col) {
        if (!pu_has_col($db, $col)) continue;
        if (!array_key_exists($col, $fields)) continue;
        $raw_v = $fields[$col];
        if ($raw_v === '' || $raw_v === null || !is_numeric($raw_v)) continue;
        $v = intval($raw_v);
        $sets[] = "`$col` = $v";
        if (intval($cur[$col]) !== $v) $changed[] = $col;
    }
    // Физические целые: вытащить число ("187 cm"/"80 kg"), пустое — пропуск.
    foreach (pu_phys_int_cols() as $col) {
        if (!pu_has_col($db, $col)) continue;
        if (!array_key_exists($col, $fields)) continue;
        $raw_v = $fields[$col];
        if ($raw_v === '' || $raw_v === null) continue;
        if (!preg_match('/-?\d+/', (string)$raw_v, $mm)) continue;
        $v = intval($mm[0]);
        $sets[] = "`$col` = $v";
        if (intval($cur[$col]) !== $v) $changed[] = $col;
    }
    // Строковые: trim, пустое — пропуск; у позиции убираем звёздочку лучшей.
    foreach (pu_str_cols() as $col) {
        if (!pu_has_col($db, $col)) continue;
        if (!array_key_exists($col, $fields)) continue;
        $val = trim((string)$fields[$col]);
        if ($col === 'position') $val = trim(str_replace('*', '', $val));
        if ($val === '') continue;
        $sets[] = "`$col` = '" . mysql_real_escape_string($val, $db) . "'";
        if ((string)$cur[$col] !== $val) $changed[] = $col;
    }
    // Национальность: только если отличается.
    if (pu_has_col($db, 'nationality') && array_key_exists('nationality', $fields)) {
        $nat = trim((string)$fields['nationality']);
        if ($nat !== '') {
            $curNat = trim((string)$cur['nationality']);
            if (strcasecmp($curNat, $nat) !== 0) {
                $sets[] = "`nationality` = '" . mysql_real_escape_string($nat, $db) . "'";
                $changed[] = 'nationality';
            }
        }
    }

    if (empty($sets)) {
        return array('ok' => true, 'changed' => array(), 'error' => null, 'note' => 'no_changes');
    }
    $sql = "UPDATE players SET " . implode(', ', $sets) . " WHERE id = $pid LIMIT 1";
    if (mysql_query($sql, $db)) {
        return array('ok' => true, 'changed' => array_values(array_unique($changed)), 'error' => null, 'note' => null);
    }
    return array('ok' => false, 'changed' => array(), 'error' => mysql_error($db), 'note' => null);
}

// Последнее ТО, которое уже закрылось (end_time <= NOW()), + временные метки окна
// обновлений (как в salary_changes / cron_finalize_salaries):
//   deadline = 23:59:59 последнего дня ТО + 3 суток.
// max_slots: малое ТО (дробное имя) = 3, большое (целое) = 5.
// Возвращает array|null.
function pu_post_window($db) {
    $res = mysql_query("
        SELECT id, name, start_time, end_time
        FROM transfer_windows
        WHERE end_time IS NOT NULL AND end_time <= NOW()
        ORDER BY end_time DESC
        LIMIT 1
    ", $db);
    if (!$res || mysql_num_rows($res) === 0) return null;
    $w = mysql_fetch_assoc($res);
    $end_ts = strtotime($w['end_time']);
    $last_day_2359 = $end_ts ? strtotime(date('Y-m-d', $end_ts) . ' 23:59:59') : 0;
    $deadline = $last_day_2359 ? ($last_day_2359 + 3 * 86400) : 0;
    $name_num = floatval($w['name']);
    $max_slots = (fmod($name_num, 1.0) != 0) ? 3 : 5;
    return array(
        'id'            => intval($w['id']),
        'name'          => $w['name'],
        'start_time'    => $w['start_time'],
        'end_time'      => $w['end_time'],
        'end_ts'        => $end_ts,
        'last_day_2359' => $last_day_2359,
        'deadline'      => $deadline,
        'max_slots'     => $max_slots,
    );
}

} // function_exists guard
