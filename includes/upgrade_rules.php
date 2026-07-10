<?php
/**
 * Регламент прокачек игроков — конфиг + чистые функции (без БД).
 * Источник: pm5online.ru/showthread.php?616
 *
 * PHP 5.3-совместимо: только array(), без [] и стрелочных функций.
 *
 * Все суммы зарплат тут — в МЛН (как в premium_calc), значения скиллов — как в players.*.
 */

if (!defined('PM5_UPG_MILLION')) define('PM5_UPG_MILLION', 1000000);

/* Порог зарплаты игрока для права на прокачку (абсолютные значения, руб). */
if (!defined('PM5_UPG_SALARY_CAP'))     define('PM5_UPG_SALARY_CAP', 5000000);      // 22+
if (!defined('PM5_UPG_SALARY_CAP_U21')) define('PM5_UPG_SALARY_CAP_U21', 3000000);  // ≤21

/* Лимиты регламента. */
if (!defined('PM5_UPG_MAX_SPENT_PER_PLAYER')) define('PM5_UPG_MAX_SPENT_PER_PLAYER', 50); // макс. потратить на 1 игрока
if (!defined('PM5_UPG_MAX_SKILL_STEP'))       define('PM5_UPG_MAX_SKILL_STEP', 2);        // +не более 2 за операцию
if (!defined('PM5_UPG_AGE_PHYSICAL_LOCK'))    define('PM5_UPG_AGE_PHYSICAL_LOCK', 28);    // >28 → нельзя физику

/* ---------- Наборы колонок players.* по категориям ---------- */

if (!function_exists('pm5_upg_skill_fields')) {
function pm5_upg_skill_fields() {
    // Обычные скиллы (label — для UI).
    return array(
        'attack'=>'Attack','defence'=>'Defence','balance'=>'Balance','stamina'=>'Stamina',
        'speed'=>'Top Speed','acceleration'=>'Acceleration','response'=>'Response','agility'=>'Agility',
        'dribble_accuracy'=>'Dribble Accuracy','dribble_speed'=>'Dribble Speed',
        'short_pass_accuracy'=>'Short Pass Accuracy','short_pass_speed'=>'Short Pass Speed',
        'long_pass_accuracy'=>'Long Pass Accuracy','long_pass_speed'=>'Long Pass Speed',
        'shot_accuracy'=>'Shot Accuracy','shot_power'=>'Shot Power','shot_technique'=>'Shot Technique',
        'free_kick'=>'Free Kick Accuracy','curling'=>'Curling','header'=>'Header','jump'=>'Jump',
        'technique'=>'Technique','aggression'=>'Aggression','mentality'=>'Mentality',
        'gk_ability'=>'GK Ability','teamwork'=>'Teamwork',
    );
}}

if (!function_exists('pm5_upg_ability_fields')) {
function pm5_upg_ability_fields() {
    // Спец-умения (звёзды). Включены = значение > 0.
    return array(
        'dribbling'=>'Dribbling','tactical_dribble'=>'Tactical Dribble','positioning'=>'Positioning',
        'reaction'=>'Reaction','playmaking'=>'Playmaking','passing'=>'Passing','scoring'=>'Scoring',
        'one_on_one'=>'1-on-1 Scoring','post_player'=>'Post Player','lines'=>'Lines',
        'middle_shooting'=>'Middle Shooting','side'=>'Side','centre'=>'Centre',
        'penalties'=>'Penalties','one_touch_pass'=>'One-touch Pass','outside'=>'Outside',
        'marking'=>'Marking','sliding'=>'Sliding','covering'=>'Covering',
        'd_line_control'=>'D-Line Control','penalty_stopper'=>'Penalty Stopper',
        'one_on_one_stopper'=>'1-on-1 Stopper','long_throw'=>'Long Throw',
    );
}}

if (!function_exists('pm5_upg_condition_fields')) {
function pm5_upg_condition_fields() {
    return array('consistency'=>'Consistency', 'condition'=>'Condition');
}}

if (!function_exists('pm5_upg_weakfoot_fields')) {
function pm5_upg_weakfoot_fields() {
    return array('weak_foot_acc'=>'Weak Foot Accuracy', 'weak_foot_freq'=>'Weak Foot Frequency');
}}

/* Физические скиллы — запрещены к прокачке игрокам старше 28. */
if (!function_exists('pm5_upg_is_physical')) {
function pm5_upg_is_physical($field) {
    $phys = array('stamina','acceleration','speed','dribble_speed','agility');
    return in_array($field, $phys, true);
}}

/* Множитель стоимости скилла. */
if (!function_exists('pm5_upg_skill_multiplier')) {
function pm5_upg_skill_multiplier($field) {
    if (in_array($field, array('attack','defence','balance','shot_power'), true)) return 2.0;
    if (in_array($field, array('speed','acceleration','agility','dribble_speed'), true)) return 1.5;
    return 1.0;
}}

/* ---------- Стоимость одного шага (+1) скилла по ЦЕЛЕВОМУ значению ---------- */
if (!function_exists('pm5_upg_skill_step_cost')) {
function pm5_upg_skill_step_cost($target_value) {
    $v = (int)$target_value;
    if ($v <= 80) return 2;
    if ($v <= 85) return 4;   // 81-85
    if ($v <= 88) return 5;   // 86-88
    if ($v <= 91) return 7;   // 89-91
    if ($v <= 93) return 8;   // 92-93
    return 10;                // 94-95 и выше
}}

/**
 * Полная стоимость прокачки скилла с $from до $to (с множителем).
 * Цена per-step по целевому значению каждого шага.
 */
if (!function_exists('pm5_upg_skill_cost')) {
function pm5_upg_skill_cost($field, $from, $to) {
    $from = (int)$from; $to = (int)$to;
    if ($to <= $from) return 0;
    $mult = pm5_upg_skill_multiplier($field);
    $sum = 0;
    for ($v = $from + 1; $v <= $to; $v++) {
        $sum += pm5_upg_skill_step_cost($v);
    }
    // Множитель применяется к суммарной базовой стоимости; округляем вверх.
    return (int)ceil($sum * $mult);
}}

/* ---------- Кондиции / точность слабой ноги (шкала 1..8) ----------
 * 22+: 1-4 = 5, 5-6 = 10, 6-7 = 14, 8 = 20 (исходник с перекрытием 6/7 —
 * приведено к монотонной шкале: 1-4→5, 5-6→10, 7→14, 8→20). Цена per-step по
 * целевому значению.
 * ≤21 (ветка u21): фиксированно 4 очка за каждый +1 (вся шкала 1-8).
 * Единая шкала для consistency/condition и weak_foot_*.
 */
if (!function_exists('pm5_upg_cond8_step_cost')) {
function pm5_upg_cond8_step_cost($target_value, $branch = 'a22') {
    if ($branch === 'u21') return 4;
    $v = (int)$target_value;
    if ($v <= 4) return 5;
    if ($v <= 6) return 10;
    if ($v <= 7) return 14;
    return 20; // 8
}}

if (!function_exists('pm5_upg_cond8_cost')) {
function pm5_upg_cond8_cost($from, $to, $branch = 'a22') {
    $from = (int)$from; $to = (int)$to;
    if ($to <= $from) return 0;
    $sum = 0;
    for ($v = $from + 1; $v <= $to; $v++) $sum += pm5_upg_cond8_step_cost($v, $branch);
    return (int)$sum;
}}

/* ---------- Травма (C → B → A) ---------- */
if (!function_exists('pm5_upg_injury_rank')) {
function pm5_upg_injury_rank($letter) {
    $l = strtoupper(trim((string)$letter));
    if ($l === 'C') return 1;
    if ($l === 'B') return 2;
    if ($l === 'A') return 3;
    return 0;
}}
if (!function_exists('pm5_upg_injury_letter')) {
function pm5_upg_injury_letter($rank) {
    $rank = (int)$rank;
    if ($rank <= 1) return 'C';
    if ($rank === 2) return 'B';
    return 'A';
}}
/** Стоимость улучшения травмы от буквы $from до буквы $to.
 *  22+: C→B=40, B→A=30. ≤21 (ветка u21): любая ступень = 16. */
if (!function_exists('pm5_upg_injury_cost')) {
function pm5_upg_injury_cost($from, $to, $branch = 'a22') {
    $rf = pm5_upg_injury_rank($from);
    $rt = pm5_upg_injury_rank($to);
    if ($rf <= 0 || $rt <= 0 || $rt <= $rf) return 0;
    $sum = 0;
    for ($r = $rf; $r < $rt; $r++) {
        if ($branch === 'u21') { $sum += 16; continue; }
        if ($r == 1) $sum += 40;       // C -> B
        elseif ($r == 2) $sum += 30;   // B -> A
    }
    return $sum;
}}

/* ---------- Спец-умения (звёзды) ---------- */
/** Стоимость следующей звезды по текущему КОЛИЧЕСТВУ уже включённых умений. */
if (!function_exists('pm5_upg_star_cost')) {
function pm5_upg_star_cost($current_star_count) {
    $n = (int)$current_star_count + 1; // номер новой звезды
    if ($n == 1) return 10;
    if ($n == 2) return 12;
    if ($n == 3) return 14;
    if ($n == 4) return 18;
    return 20; // 5-я и каждая последующая
}}

/** Пре-реквизиты звёзд: ability => условие. Возвращает array(ok, reason). */
if (!function_exists('pm5_upg_star_prereq')) {
function pm5_upg_star_prereq($player, $ability) {
    switch ($ability) {
        case 'lines':
            if (pm5_upg__pv($player,'attack') < 84) return array(false, 'Lines: нужен Attack ≥ 84');
            break;
        case 'playmaking':
            if (pm5_upg__pv($player,'short_pass_accuracy') < 85 || pm5_upg__pv($player,'long_pass_accuracy') < 85)
                return array(false, 'Playmaking: нужны Short Pass Acc. и Long Pass Acc. ≥ 85');
            break;
        case 'middle_shooting':
            if (pm5_upg__pv($player,'shot_power') < 85) return array(false, 'Middle Shooting: нужен Shot Power ≥ 85');
            break;
        case 'scoring':
            if (pm5_upg__pv($player,'shot_accuracy') < 84) return array(false, 'Scoring: нужен Shot Accuracy ≥ 84');
            break;
        case 'one_on_one':
            if (pm5_upg__pv($player,'shot_accuracy') < 84) return array(false, '1-on-1 Scoring: нужен Shot Accuracy ≥ 84');
            break;
        case 'penalties':
            if (pm5_upg__pv($player,'shot_accuracy') < 84) return array(false, 'Penalties: нужен Shot Accuracy ≥ 84');
            break;
        case 'marking':
            if (pm5_upg__pv($player,'defence') < 84) return array(false, 'Marking: нужен Defence ≥ 84');
            break;
        case 'd_line_control':
            if (pm5_upg__pv($player,'defence') < 84) return array(false, 'D-Line: нужен Defence ≥ 84');
            if ((int)pm5_upg__pv($player,'age') < 28) return array(false, 'D-Line: нужен возраст ≥ 28');
            break;
        case 'one_on_one_stopper':
            if (pm5_upg__pv($player,'gk_ability') < 84) return array(false, '1-on-1 GK: нужен Keeper Skills ≥ 84');
            break;
    }
    return array(true, '');
}}

/* Безопасное чтение числового поля игрока. */
if (!function_exists('pm5_upg__pv')) {
function pm5_upg__pv($player, $field) {
    if ($field === '') return 0;
    return isset($player[$field]) ? (int)$player[$field] : 0;
}}

/* ---------- Возраст / позиция / ветка ---------- */
if (!function_exists('pm5_upg_age_branch')) {
function pm5_upg_age_branch($age) {
    return ((int)$age <= 21) ? 'u21' : 'a22';
}}

/** Класс позиции: gk|def|mid|fwd (по основной позиции players.position). */
if (!function_exists('pm5_upg_position_class')) {
function pm5_upg_position_class($position) {
    $p = strtoupper(trim((string)$position));
    if ($p === 'GK') return 'gk';
    if (in_array($p, array('CWP','CBT','SB','CB'), true)) return 'def';
    if (in_array($p, array('DMF','WB','CMF','SMF','AMF'), true)) return 'mid';
    if (in_array($p, array('WF','SS','CF','WG'), true)) return 'fwd';
    return 'mid'; // дефолт — полузащита
}}

/* ---------- Коэффициент зарплаты клуба (множитель командных очков) ----------
 * Шкала откалибрована под реальную экономику лиги (зарплаты клубов 28–100 млн,
 * среднее ~53). Старые пороги (≤25…>65) были рассчитаны под другую экономику —
 * банд ×3 пустовал, а 8 топ-клубов были полностью заблокированы.
 */
/** $club_salary_mln — суммарная зарплата клуба в МЛН. 0.0 = прокачка запрещена (>80). */
if (!function_exists('pm5_upg_salary_coeff')) {
function pm5_upg_salary_coeff($club_salary_mln) {
    $s = (float)$club_salary_mln;
    if ($s <= 35) return 3.0;
    if ($s <= 45) return 2.5;
    if ($s <= 55) return 2.0;
    if ($s <= 65) return 1.5;
    if ($s <= 80) return 1.0;  // 66–80 млн
    return 0.0; // > 80 млн — прокачка запрещена
}}

/* ---------- Ветка «до 21»: потолки скиллов ----------
 * Возвращает максимально допустимое значение скилла для игрока (или null = нет
 * спец-ограничения сверх общих). Применяется поверх обычной логики.
 */
if (!function_exists('pm5_upg_u21_skill_cap')) {
function pm5_upg_u21_skill_cap($field, $position_class) {
    // Общие для всех ≤21:
    if ($field === 'balance')   return 82;
    if ($field === 'shot_power') return 83;
    // Защитники:
    if ($position_class === 'def' && $field === 'defence') return 82;
    // Вратари: любой скилл не выше 83
    if ($position_class === 'gk') return 83;
    // Прочие скиллы у ≤21: нельзя качать скилл, уже равный 85 (потолок 85)
    return 85;
}}

/* ---------- Базовый («бесплатный») позиционный надел очков (за сезон, на игрока) ----------
 * Кто получает (право — в upgrade_points_calc.php):
 *   ≤21 — ВСЕ молодые игроки;  22+ — только АРЕНДОВАННЫЕ (собственным 22+ не положено).
 * Значения по ветке:
 *   ветка u21 (все ≤21):          ПЗ/ЗАЩ/ВР = 30; нападающие = голы×10 (кап 50).
 *   ветка a22 (арендованные 22+): ПЗ = 20, ЗАЩ/ВР = 16; нападающие = голы×4 (кап 20).
 */
if (!function_exists('pm5_upg_base_allotment')) {
function pm5_upg_base_allotment($position_class, $branch, $season_goals) {
    $goals = (int)$season_goals;
    if ($branch === 'u21') {
        // Все молодые ≤21 (и свои, и арендованные)
        if ($position_class === 'fwd') return min(50, $goals * 10);
        return 30; // mid / def / gk
    }
    // 22+ — только арендованные (право проверяется в upgrade_points_calc.php)
    if ($position_class === 'fwd') return min(20, $goals * 4);
    if ($position_class === 'mid') return 20;
    return 16; // def / gk
}}

/* ---------- Очки за места и стадии турниров (для авто-начисления, пул клуба) ---------- */

/** Чемпионат: место → очки (1=50 … 10=12). >10 → 8 (экстраполяция, правится админом). */
if (!function_exists('pm5_upg_league_place_points')) {
function pm5_upg_league_place_points($place) {
    $tbl = array(1=>50,2=>44,3=>40,4=>36,5=>32,6=>28,7=>24,8=>20,9=>16,10=>12);
    $p = (int)$place;
    if ($p <= 0) return 0;
    if (isset($tbl[$p])) return $tbl[$p];
    return 8;
}}

/**
 * Очки клуба за европейский кубок (ucl|uel) по seed (место в группе/таблице) и стадиям.
 * $t — 'ucl' | 'uel'. $seed — место в группе. $stages — group/quarter/semi/final/win (bool).
 * Включает «выход в групповой этап» (участие) как базовую составляющую.
 */
if (!function_exists('pm5_upg_ec_points')) {
function pm5_upg_ec_points($t, $seed, $stages) {
    $seed = (int)$seed;
    if ($t === 'ucl') {
        $pts = 14; // выход в групповой этап
        if ($seed >= 1 && $seed <= 4) $pts += 10;
        elseif ($seed >= 5 && $seed <= 8) $pts += 6;
        elseif ($seed >= 9) $pts += 4;
        if (!empty($stages['quarter'])) $pts += 6;
        if (!empty($stages['semi']))    $pts += 6;
        if (!empty($stages['final']))   $pts += 6;
        if (!empty($stages['win']))     $pts += 10;
        return $pts;
    }
    if ($t === 'uel') {
        $pts = 8; // выход в групповой этап
        if ($seed >= 1 && $seed <= 4) $pts += 5;
        elseif ($seed >= 5 && $seed <= 8) $pts += 3;
        elseif ($seed >= 9) $pts += 2;
        if (!empty($stages['quarter'])) $pts += 4;
        if (!empty($stages['semi']))    $pts += 4;
        if (!empty($stages['final']))   $pts += 4;
        if (!empty($stages['win']))     $pts += 8;
        return $pts;
    }
    return 0;
}}

/** Кубок лиги: стадии 1/4=4, 1/2=6, финал=8, победа=8. */
if (!function_exists('pm5_upg_cup_points')) {
function pm5_upg_cup_points($stages) {
    $pts = 0;
    if (!empty($stages['quarter'])) $pts += 4;
    if (!empty($stages['semi']))    $pts += 6;
    if (!empty($stages['final']))   $pts += 8;
    if (!empty($stages['win']))     $pts += 8;
    return $pts;
}}

/** Суперкубок: победа = 20 (лига) / 26 (УЕФА). $is_uefa — bool. */
if (!function_exists('pm5_upg_supercup_points')) {
function pm5_upg_supercup_points($stages, $is_uefa) {
    if (empty($stages['win'])) return 0;
    return $is_uefa ? 26 : 20;
}}

/** Индивидуальные очки бомбардиров (чемпионат/ЛЧ/ЛЕ): 1=20, 2=10, 3=5. */
if (!function_exists('pm5_upg_scorer_points')) {
function pm5_upg_scorer_points($rank) {
    $r = (int)$rank;
    if ($r === 1) return 20;
    if ($r === 2) return 10;
    if ($r === 3) return 5;
    return 0;
}}
