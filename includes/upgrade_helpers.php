<?php
/**
 * Движок прокачек игроков (PDO). Балансы очков, валидация регламента,
 * применение прокачки в транзакции, откат, распределение пула клуба.
 *
 * Требует includes/upgrade_rules.php (чистые правила) и includes/db.php ($pdo).
 * Период прокачек проверяется через includes/check_transfer_window.php (legacy mysql_*).
 *
 * PHP 5.3-совместимо.
 */

require_once dirname(__FILE__) . '/upgrade_rules.php';

/* ---------- Активный сезон ---------- */
if (!function_exists('pm5_upg_active_season_id')) {
function pm5_upg_active_season_id($pdo) {
    $row = $pdo->query("SELECT id FROM seasons WHERE status='active' ORDER BY start_date DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $row ? (int)$row['id'] : 0;
}}

/* ---------- Балансы (баланс = SUM(delta)) ---------- */
if (!function_exists('pm5_upg_balance')) {
function pm5_upg_balance($pdo, $subject_type, $subject_id, $season_id) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(delta),0) FROM upgrade_point_ledger
                         WHERE subject_type = ? AND subject_id = ? AND season_id = ?");
    $st->execute(array($subject_type, (int)$subject_id, (int)$season_id));
    return (int)$st->fetchColumn();
}}

if (!function_exists('pm5_upg_player_balance')) {
function pm5_upg_player_balance($pdo, $player_id, $season_id) {
    return pm5_upg_balance($pdo, 'player', $player_id, $season_id);
}}

if (!function_exists('pm5_upg_club_pool')) {
function pm5_upg_club_pool($pdo, $club_id, $season_id) {
    return pm5_upg_balance($pdo, 'club', $club_id, $season_id);
}}

/* Сколько очков уже потрачено на игрока (по неотменённым записям лога). */
if (!function_exists('pm5_upg_player_spent')) {
function pm5_upg_player_spent($pdo, $player_id, $season_id) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(points_spent),0) FROM upgrade_log
                         WHERE player_id = ? AND season_id = ? AND reverted = 0");
    $st->execute(array((int)$player_id, (int)$season_id));
    return (int)$st->fetchColumn();
}}

/* ref_type ЛИЧНЫХ очков игрока (идут СВЕРХ лимита 50): бомбардир,
 * ассисты, ЧМ, прочие персональные начисления. Новые типы — добавлять сюда. */
if (!function_exists('pm5_upg_personal_ref_types')) {
function pm5_upg_personal_ref_types() {
    return array('scorer', 'assist', 'wc', 'personal');
}}
/* Тот же список строкой для IN (...) — значения фиксированные, без юзер-ввода. */
if (!function_exists('pm5_upg_personal_ref_sql')) {
function pm5_upg_personal_ref_sql() {
    return "'" . implode("','", pm5_upg_personal_ref_types()) . "'";
}}

/* Начисленные игроку очки по «корзинам»:
 *   individual — личные (pm5_upg_personal_ref_types), идут СВЕРХ лимита 50.
 *   regular    — общие пула / база / аренда / ручные (base/distribute/manual), под лимитом 50.
 */
if (!function_exists('pm5_upg_player_granted')) {
function pm5_upg_player_granted($pdo, $player_id, $season_id) {
    $st = $pdo->prepare("
        SELECT
          COALESCE(SUM(CASE WHEN ref_type IN (" . pm5_upg_personal_ref_sql() . ") THEN delta ELSE 0 END), 0) AS individual,
          COALESCE(SUM(CASE WHEN ref_type IN ('base','distribute','manual') THEN delta ELSE 0 END), 0) AS regular,
          COALESCE(SUM(CASE WHEN ref_type = 'burn' THEN -delta ELSE 0 END), 0) AS burned
        FROM upgrade_point_ledger
        WHERE subject_type = 'player' AND subject_id = ? AND season_id = ?");
    $st->execute(array((int)$player_id, (int)$season_id));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return array('individual' => (int)$r['individual'], 'regular' => (int)$r['regular'], 'burned' => (int)$r['burned']);
}}

/* Личные начисления игрока за сезон (для отображения «за что выданы»):
 * положительные записи ledger с личным ref_type. */
if (!function_exists('pm5_upg_player_personal_grants')) {
function pm5_upg_player_personal_grants($pdo, $player_id, $season_id) {
    $st = $pdo->prepare("
        SELECT delta, reason, ref_type, created_at
        FROM upgrade_point_ledger
        WHERE subject_type = 'player' AND subject_id = ? AND season_id = ?
          AND ref_type IN (" . pm5_upg_personal_ref_sql() . ") AND delta > 0
        ORDER BY id");
    $st->execute(array((int)$player_id, (int)$season_id));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}}

/* Общие начисления игрока за сезон (база молодым/арендным, распределение из пула,
 * ручные правки) — для отображения «за что начислены». Для distribute подтягиваем
 * имя клуба (ref_id = клуб-источник пула). */
if (!function_exists('pm5_upg_player_regular_grants')) {
function pm5_upg_player_regular_grants($pdo, $player_id, $season_id) {
    $st = $pdo->prepare("
        SELECT ul.delta, ul.reason, ul.ref_type, ul.created_at, c.name AS club_name
        FROM upgrade_point_ledger ul
        LEFT JOIN clubs c ON (ul.ref_type = 'distribute' AND c.id = ul.ref_id)
        WHERE ul.subject_type = 'player' AND ul.subject_id = ? AND ul.season_id = ?
          AND ul.ref_type IN ('base','distribute','manual') AND ul.delta > 0
        ORDER BY ul.id");
    $st->execute(array((int)$player_id, (int)$season_id));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}}

/* Доступно к трате: личные (без лимита) + min(общие+аренда, 50) − потрачено − сгоревшие.
 * Лимит 50 действует только на «общие+аренда»; личные очки тратятся сверх. */
if (!function_exists('pm5_upg_player_available')) {
function pm5_upg_player_available($pdo, $player_id, $season_id) {
    $g = pm5_upg_player_granted($pdo, $player_id, $season_id);
    $spent = pm5_upg_player_spent($pdo, $player_id, $season_id);
    $cap_reg = min($g['regular'], PM5_UPG_MAX_SPENT_PER_PLAYER);
    return ($g['individual'] + $cap_reg) - $spent - $g['burned'];
}}

/* ---------- Авто-материализация базового надела ----------
 * Начисляет игроку «базовый надел» сезона в ledger, если его там ещё нет (или значение
 * устарело — напр. у нападающего выросли голы). Нужно, чтобы очки появлялись АВТОМАТИЧЕСКИ
 * (в т.ч. у возвращающихся из аренды — их качают в окне за 72ч до ТО, когда аренда ещё
 * активна и cron_finish_loans ещё не отработал), без ручного пересчёта сезона админом.
 *
 * Право (как в pm5_upg_calc_season): ≤21 — все; 22+ — только арендованные.
 * Идемпотентно и согласовано с авто-пересчётом (source='auto', ref_type='base'):
 * pm5_upg_calc_season удаляет source='auto' и начисляет то же значение — конфликта нет.
 * Возвращает итоговый размер надела (int).
 */
if (!function_exists('pm5_upg_ensure_base_allotment')) {
function pm5_upg_ensure_base_allotment($pdo, $player, $season_id) {
    $season_id = (int)$season_id;
    $pid = isset($player['id']) ? (int)$player['id'] : 0;
    if ($season_id <= 0 || $pid <= 0) return 0;

    $branch = pm5_upg_age_branch(isset($player['age']) ? $player['age'] : 0);
    // 22+ получают базу только если сейчас в активной аренде.
    if ($branch === 'a22') {
        $ls = $pdo->prepare("SELECT 1 FROM transfer_loans WHERE player_id = ? AND status='active' LIMIT 1");
        $ls->execute(array($pid));
        if (!$ls->fetchColumn()) return 0;
    }

    // Голы сезона игрока (для нападающих — база = голы×N). Логика как в pm5_upg_season_player_goals.
    $gs = $pdo->prepare("
        SELECT COUNT(*) FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN competitions c ON c.id = m.competition_id
        WHERE c.season_id = ? AND me.event_type = 'goal' AND m.status = 'played' AND me.player_id = ?");
    $gs->execute(array($season_id, $pid));
    $goals = (int)$gs->fetchColumn();

    $posc = pm5_upg_position_class(isset($player['position']) ? $player['position'] : '');
    $base = (int)pm5_upg_base_allotment($posc, $branch, $goals);

    // Сколько базы уже начислено (source='auto', ref_type='base').
    $cur = $pdo->prepare("SELECT COALESCE(SUM(delta),0) FROM upgrade_point_ledger
        WHERE subject_type='player' AND subject_id=? AND season_id=? AND source='auto' AND ref_type='base'");
    $cur->execute(array($pid, $season_id));
    $have = (int)$cur->fetchColumn();

    if ($have === $base) return $base; // уже актуально — ничего не делаем

    // Приводим к текущему значению: убираем старые base-строки и, если надо, начисляем заново.
    $del = $pdo->prepare("DELETE FROM upgrade_point_ledger
        WHERE subject_type='player' AND subject_id=? AND season_id=? AND source='auto' AND ref_type='base'");
    $del->execute(array($pid, $season_id));
    if ($base > 0) {
        $why = ($branch === 'u21')
            ? 'Базовый надел: молодой игрок (до 21)'
            : 'Базовый надел: возвращение из аренды';
        pm5_upg_grant($pdo, 'player', $pid, $season_id, $base, $why, 'auto', null, 'base', null);
    }
    return $base;
}}

/* Убирает преждевременно авто-начисленный базовый надел у игрока, которого в ТЕКУЩЕМ
 * окне качать нельзя (напр. свой ≤21 перед МАЛЫМ ТО — там качают только возвращенцев).
 * Безопасно: не трогает, если по игроку в сезоне уже были траты (иначе available < 0).
 * Чистит только авто-базу (source='auto', ref_type='base') — ручные/распределённые/
 * бомбардирские очки не затрагиваются.
 */
if (!function_exists('pm5_upg_clear_unused_auto_base')) {
function pm5_upg_clear_unused_auto_base($pdo, $player_id, $season_id) {
    $pid = (int)$player_id; $season_id = (int)$season_id;
    if ($pid <= 0 || $season_id <= 0) return;
    $sp = $pdo->prepare("SELECT COUNT(*) FROM upgrade_log WHERE player_id=? AND season_id=? AND reverted=0");
    $sp->execute(array($pid, $season_id));
    if ((int)$sp->fetchColumn() > 0) return; // были траты — не вмешиваемся
    $del = $pdo->prepare("DELETE FROM upgrade_point_ledger
        WHERE subject_type='player' AND subject_id=? AND season_id=? AND source='auto' AND ref_type='base'");
    $del->execute(array($pid, $season_id));
}}

/* Сжечь неиспользованные очки сезона (конец сезона): обнуляет положительные
 * остатки игроков и клубов. Идемпотентно (после сжигания остатков нет → no-op).
 * Возвращает число субъектов, у которых сожгли очки (или -1 при ошибке). */
if (!function_exists('pm5_upg_burn_season')) {
function pm5_upg_burn_season($pdo, $season_id, $by_user_id) {
    $season_id = (int)$season_id;
    $rows = $pdo->prepare("SELECT subject_type, subject_id, SUM(delta) AS bal
                           FROM upgrade_point_ledger WHERE season_id = ?
                           GROUP BY subject_type, subject_id HAVING bal > 0");
    $rows->execute(array($season_id));
    $list = $rows->fetchAll(PDO::FETCH_ASSOC);
    if (!$list) return 0;
    $burned = 0;
    $pdo->beginTransaction();
    try {
        foreach ($list as $r) {
            $bal = (int)$r['bal'];
            if ($bal <= 0) continue;
            pm5_upg_grant($pdo, $r['subject_type'], (int)$r['subject_id'], $season_id, -$bal,
                'Сгорание неиспользованных очков (конец сезона)', 'admin', $by_user_id, 'burn', null);
            $burned++;
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return -1;
    }
    return $burned;
}}

/* Суммарная зарплата клуба в МЛН (для коэффициента). */
if (!function_exists('pm5_upg_club_salary_mln')) {
function pm5_upg_club_salary_mln($pdo, $club_id) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(salary),0) FROM players WHERE club_id = ?");
    $st->execute(array((int)$club_id));
    return (float)$st->fetchColumn() / PM5_UPG_MILLION;
}}

/* Кол-во включённых спец-умений у игрока (звёзд). */
if (!function_exists('pm5_upg_star_count')) {
function pm5_upg_star_count($player) {
    $n = 0;
    foreach (pm5_upg_ability_fields() as $f => $label) {
        if (!empty($player[$f])) $n++;
    }
    return $n;
}}

/* ---------- Владелец игрока (с учётом активной аренды) ----------
 * Для игрока, отданного В АРЕНДУ, физический club_id = клуб-арендатор, а реальный
 * владелец = lender_club_id. Для остальных — физический club_id.
 */
if (!function_exists('pm5_upg_owner_club')) {
function pm5_upg_owner_club($pdo, $player) {
    $st = $pdo->prepare("SELECT lender_club_id FROM transfer_loans WHERE player_id = ? AND status='active' ORDER BY id DESC LIMIT 1");
    $st->execute(array((int)$player['id']));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r) return (int)$r['lender_club_id'];
    return isset($player['club_id']) ? (int)$player['club_id'] : 0;
}}

/* Возвращается ли аренда в ближайшее ТО — СОГЛАСОВАНО с cron_finish_loans:
 * возврат по return_window_name (float) <= имя ближайшего ТО (float). Фолбэк для
 * старых аренд без имени — по end_window_id <= id ближайшего ТО. */
if (!function_exists('pm5_upg_loan_is_returning')) {
function pm5_upg_loan_is_returning($loan, $next) {
    if (!$next) return false;
    $rwn = isset($loan['return_window_name']) ? trim((string)$loan['return_window_name']) : '';
    if ($rwn !== '') {
        return (float)$rwn <= (float)$next['name'];
    }
    return isset($loan['end_window_id']) && (int)$loan['end_window_id'] > 0
        && isset($next['id']) && (int)$loan['end_window_id'] <= (int)$next['id'];
}}

/* ---------- Может ли тренер клуба $club_id прокачивать игрока ----------
 * Свои игроки = (физически в клубе И не арендованы СЮДА) ИЛИ (отданы в аренду этим
 * клубом и возвращаются в ближайшее ТО). Возвращает array(can(bool), reason, is_returning(bool)).
 * is_returning = игрок возвращается из аренды в ближайшее ТО (для охвата малого ТО).
 */
if (!function_exists('pm5_upg_can_manage')) {
function pm5_upg_can_manage($pdo, $player, $club_id) {
    $club_id = (int)$club_id;
    if ($club_id <= 0) return array(false, 'У вас нет клуба.', false);
    $st = $pdo->prepare("SELECT lender_club_id, borrower_club_id, end_window_id, return_window_name
                         FROM transfer_loans WHERE player_id = ? AND status='active' ORDER BY id DESC LIMIT 1");
    $st->execute(array((int)$player['id']));
    $loan = $st->fetch(PDO::FETCH_ASSOC);
    if ($loan) {
        if ((int)$loan['lender_club_id'] === $club_id) {
            // Свой игрок, отданный в аренду — можно качать, только если возвращается в ближайшее ТО.
            $next = function_exists('pm5_get_next_window') ? pm5_get_next_window() : null;
            if (pm5_upg_loan_is_returning($loan, $next)) {
                return array(true, '', true);
            }
            return array(false, 'Игрок в аренде и вернётся не в ближайшее ТО.', false);
        }
        // Игрок арендован у другого клуба (мы арендатор) — прокачка недоступна.
        return array(false, 'Игрок арендован у другого клуба — прокачка недоступна.', false);
    }
    // Не в аренде — свой, если физически в клубе.
    if (isset($player['club_id']) && (int)$player['club_id'] === $club_id) return array(true, '', false);
    return array(false, 'Это не ваш игрок.', false);
}}

/* ---------- Игроки, которых тренер клуба может прокачивать ----------
 * Свои в клубе (минус арендованные сюда) + свои, отданные в аренду и возвращающиеся в ближайшее ТО.
 */
if (!function_exists('pm5_upg_manageable_players')) {
function pm5_upg_manageable_players($pdo, $club_id) {
    $club_id = (int)$club_id;
    // Колонки квалифицируем алиасом p: во втором запросе есть JOIN transfer_loans,
    // и неквалифицированный `id` стал бы ambiguous (он есть и в transfer_loans).
    $cols = "p.id, p.name, p.position, p.age, p.salary, p.club_id";
    $out = array();
    // 1) Свои в клубе, исключая арендованных СЮДА
    $a = $pdo->prepare("SELECT $cols FROM players p
        WHERE p.club_id = ?
          AND p.id NOT IN (SELECT player_id FROM transfer_loans WHERE status='active' AND borrower_club_id = ?)
        ORDER BY name ASC");
    $a->execute(array($club_id, $club_id));
    foreach ($a->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = $r;
    // 2) Свои, отданные в аренду и возвращающиеся в ближайшее ТО
    //    (согласовано с cron_finish_loans: по return_window_name <= имя ТО, фолбэк по end_window_id).
    $next = function_exists('pm5_get_next_window') ? pm5_get_next_window() : null;
    if ($next) {
        $b = $pdo->prepare("SELECT $cols FROM players p
            JOIN transfer_loans tl ON tl.player_id = p.id AND tl.status='active'
            WHERE tl.lender_club_id = ?
              AND (
                (tl.return_window_name IS NOT NULL AND tl.return_window_name <> '' AND CAST(tl.return_window_name AS DECIMAL(10,2)) <= ?)
                OR ((tl.return_window_name IS NULL OR tl.return_window_name = '') AND tl.end_window_id IS NOT NULL AND tl.end_window_id <= ?)
              )");
        $b->execute(array($club_id, (float)$next['name'], (int)$next['id']));
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) { $r['_returning'] = 1; $out[(int)$r['id']] = $r; }
    }
    return array_values($out);
}}

/* Состояние периода прокачек с кэшем на запрос (validate зовётся на каждую кнопку). */
if (!function_exists('pm5_upg__window_cached')) {
function pm5_upg__window_cached() {
    static $w = false;
    if ($w === false) {
        $w = function_exists('pm5_upgrade_window') ? pm5_upgrade_window() : null;
    }
    return $w;
}}

/* Суммарный прогресс прокачек игрока в ТЕКУЩЕМ периоде (неотменённые записи с открытия
 * периода) — для лимитов регламента «за одну прокачку»: скилл суммарно не более +2,
 * звезда не более одной. skills: field => суммарное повышение; stars: добавлено звёзд. */
if (!function_exists('pm5_upg_period_progress')) {
function pm5_upg_period_progress($pdo, $player_id, $season_id, $open_ts) {
    static $cache = array();
    $key = (int)$player_id . ':' . (int)$season_id . ':' . (int)$open_ts;
    if (isset($cache[$key])) return $cache[$key];
    $out = array('skills' => array(), 'stars' => 0);
    $st = $pdo->prepare("
        SELECT change_type, field_name,
               SUM(CAST(new_value AS SIGNED) - CAST(old_value AS SIGNED)) AS d, COUNT(*) AS n
        FROM upgrade_log
        WHERE player_id = ? AND season_id = ? AND reverted = 0 AND created_at >= ?
        GROUP BY change_type, field_name");
    $st->execute(array((int)$player_id, (int)$season_id, date('Y-m-d H:i:s', (int)$open_ts)));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['change_type'] === 'skill')     $out['skills'][$r['field_name']] = (int)$r['d'];
        elseif ($r['change_type'] === 'star')  $out['stars'] += (int)$r['n'];
    }
    $cache[$key] = $out;
    return $out;
}}

/* ---------- Право игрока на прокачку (зарплата игрока / коэффициент клуба-ВЛАДЕЛЬЦА) ----------
 * $bypass_club_salary = true (админ) снимает лимит «зарплата клуба > 80 млн».
 * Лимит зарплаты самого игрока (≤5/≤3 млн) и «без клуба» действуют для всех.
 */
if (!function_exists('pm5_upg_player_eligibility')) {
function pm5_upg_player_eligibility($pdo, $player, $bypass_club_salary = false) {
    $branch = pm5_upg_age_branch(isset($player['age']) ? $player['age'] : 0);
    $cap = ($branch === 'u21') ? PM5_UPG_SALARY_CAP_U21 : PM5_UPG_SALARY_CAP;
    $salary = isset($player['salary']) ? (int)$player['salary'] : 0;
    if ($salary > $cap) {
        return array(false, 'Зарплата игрока выше лимита прокачки ('
            . number_format($cap / PM5_UPG_MILLION, 1, '.', ' ') . ' млн).');
    }
    // Коэффициент считается по клубу-ВЛАДЕЛЬЦУ (для отданных в аренду — lender, не арендатор).
    $owner_club = pm5_upg_owner_club($pdo, $player);
    if ($owner_club <= 0) {
        return array(false, 'Игрок без клуба — прокачка недоступна.');
    }
    if (!$bypass_club_salary) {
        $coeff = pm5_upg_salary_coeff(pm5_upg_club_salary_mln($pdo, $owner_club));
        if ($coeff <= 0) {
            return array(false, 'Зарплата клуба выше 80 млн — прокачка запрещена.');
        }
    }
    return array(true, '');
}}

/* ---------- Валидация одной операции ----------
 * $change = array('type'=>'skill|star|condition|weak_foot|injury', 'field'=>..., 'to'=>...)
 * Возвращает array('ok'=>bool, 'cost'=>int, 'error'=>str, 'from'=>mixed, 'to'=>mixed)
 */
if (!function_exists('pm5_upg_validate_change')) {
function pm5_upg_validate_change($pdo, $player, $change, $season_id, $bypass_club_salary = false) {
    $type  = isset($change['type']) ? $change['type'] : '';
    $field = isset($change['field']) ? $change['field'] : '';
    $out = array('ok'=>false, 'cost'=>0, 'error'=>'', 'from'=>null, 'to'=>null);

    // Базовое право игрока (админ обходит лимит зарплаты клуба >80 млн)
    list($elig_ok, $elig_err) = pm5_upg_player_eligibility($pdo, $player, $bypass_club_salary);
    if (!$elig_ok) { $out['error'] = $elig_err; return $out; }

    $age    = isset($player['age']) ? (int)$player['age'] : 0;
    $branch = pm5_upg_age_branch($age);
    $posc   = pm5_upg_position_class(isset($player['position']) ? $player['position'] : '');
    $cost   = 0;

    if ($type === 'skill') {
        $skills = pm5_upg_skill_fields();
        if (!isset($skills[$field])) { $out['error'] = 'Неизвестный скилл.'; return $out; }
        $from = (int)(isset($player[$field]) ? $player[$field] : 0);
        $to   = (int)(isset($change['to']) ? $change['to'] : 0);
        if ($to <= $from) { $out['error'] = 'Новое значение должно быть выше текущего.'; return $out; }
        if (($to - $from) > PM5_UPG_MAX_SKILL_STEP) {
            $out['error'] = 'За одну прокачку скилл можно поднять не более чем на ' . PM5_UPG_MAX_SKILL_STEP . '.'; return $out;
        }
        if (pm5_upg_is_physical($field) && $age > PM5_UPG_AGE_PHYSICAL_LOCK) {
            $out['error'] = 'Игроку старше 28 нельзя качать физические скиллы (stamina, acceleration, top speed, dribble speed, agility).'; return $out;
        }
        if ($branch === 'u21') {
            $cap = pm5_upg_u21_skill_cap($field, $posc);
            if ($from >= $cap) { $out['error'] = 'Для игрока ≤21 этот скилл достиг потолка (' . $cap . ').'; return $out; }
            if ($to > $cap)    { $out['error'] = 'Для игрока ≤21 этот скилл нельзя качать выше ' . $cap . '.'; return $out; }
        }
        // Лимит регламента «за одну прокачку»: скилл за ПЕРИОД суммарно не более +2
        // (несколько операций +1/+2 по одному скиллу складываются).
        $w = pm5_upg__window_cached();
        if ($w && !empty($w['active'])) {
            $prog = pm5_upg_period_progress($pdo, (int)$player['id'], $season_id, (int)$w['open_ts']);
            $done = isset($prog['skills'][$field]) ? (int)$prog['skills'][$field] : 0;
            if ($done + ($to - $from) > PM5_UPG_MAX_SKILL_STEP) {
                $out['error'] = 'За один период прокачек скилл можно поднять суммарно не более чем на +'
                    . PM5_UPG_MAX_SKILL_STEP . ($done > 0 ? ' (этот скилл уже поднят на +' . $done . ')' : '') . '.';
                return $out;
            }
        }
        $cost = pm5_upg_skill_cost($field, $from, $to);
        $out['from'] = $from; $out['to'] = $to;

    } elseif ($type === 'star') {
        if ($branch === 'u21') { $out['error'] = 'Игрокам ≤21 нельзя добавлять спец-умения (звёзды).'; return $out; }
        $abilities = pm5_upg_ability_fields();
        if (!isset($abilities[$field])) { $out['error'] = 'Неизвестное спец-умение.'; return $out; }
        if (!empty($player[$field])) { $out['error'] = 'Это спец-умение уже есть у игрока.'; return $out; }
        list($pq_ok, $pq_err) = pm5_upg_star_prereq($player, $field);
        if (!$pq_ok) { $out['error'] = $pq_err; return $out; }
        // Лимит регламента «за одну прокачку»: не более ОДНОЙ звезды за период.
        $w = pm5_upg__window_cached();
        if ($w && !empty($w['active'])) {
            $prog = pm5_upg_period_progress($pdo, (int)$player['id'], $season_id, (int)$w['open_ts']);
            if ((int)$prog['stars'] >= 1) {
                $out['error'] = 'За один период прокачек можно добавить только одну звезду спец-умения.';
                return $out;
            }
        }
        $cost = pm5_upg_star_cost(pm5_upg_star_count($player));
        $out['from'] = 0; $out['to'] = 1;

    } elseif ($type === 'condition' || $type === 'weak_foot') {
        $allowed = ($type === 'condition') ? pm5_upg_condition_fields() : pm5_upg_weakfoot_fields();
        if (!isset($allowed[$field])) { $out['error'] = 'Неизвестное поле.'; return $out; }
        $from = (int)(isset($player[$field]) ? $player[$field] : 0);
        $to   = (int)(isset($change['to']) ? $change['to'] : 0);
        if ($to <= $from) { $out['error'] = 'Новое значение должно быть выше текущего.'; return $out; }
        if ($to > 8) { $out['error'] = 'Максимум по этой шкале — 8.'; return $out; }
        $cost = pm5_upg_cond8_cost($from, $to, $branch);
        $out['from'] = $from; $out['to'] = $to;

    } elseif ($type === 'injury') {
        $from = isset($player['injury']) ? strtoupper(trim((string)$player['injury'])) : '';
        $to   = isset($change['to']) ? strtoupper(trim((string)$change['to'])) : '';
        $rf = pm5_upg_injury_rank($from); $rt = pm5_upg_injury_rank($to);
        if ($rf <= 0) { $out['error'] = 'У игрока не задана травмоустойчивость.'; return $out; }
        if ($rt <= 0 || $rt <= $rf) { $out['error'] = 'Травмоустойчивость можно только улучшать (C→B→A).'; return $out; }
        if ($rt > 3) { $out['error'] = 'Максимум — A.'; return $out; }
        $cost = pm5_upg_injury_cost($from, $to, $branch);
        $out['from'] = $from; $out['to'] = $to;

    } else {
        $out['error'] = 'Неизвестный тип прокачки.'; return $out;
    }

    if ($cost <= 0) { $out['error'] = 'Нулевая стоимость — нечего применять.'; return $out; }

    // Баланс игрока и лимит 50 очков на игрока
    // Доступно с учётом лимита 50 на «общие+аренда»; личные (бомбардир/ассисты/ЧМ) — сверх лимита.
    $available = pm5_upg_player_available($pdo, (int)$player['id'], $season_id);
    if ($cost > $available) {
        $g = pm5_upg_player_granted($pdo, (int)$player['id'], $season_id);
        $spent = pm5_upg_player_spent($pdo, (int)$player['id'], $season_id);
        $raw = ($g['individual'] + $g['regular']) - $spent; // без лимита 50
        if ($cost <= $raw) {
            $out['error'] = 'Достигнут лимит ' . PM5_UPG_MAX_SPENT_PER_PLAYER
                . ' очков (общие+аренда) на игрока — остальное только личными очками.';
        } else {
            $out['error'] = 'Недостаточно очков прокачки (нужно ' . $cost . ', доступно ' . max(0, $available) . ').';
        }
        return $out;
    }

    $out['ok'] = true; $out['cost'] = (int)$cost;
    return $out;
}}

/* ---------- Применение прокачки (в транзакции) ----------
 * Проверяет период прокачек, валидирует, меняет players.*, пишет ledger(-cost) и upgrade_log.
 * Возвращает array('ok'=>bool, 'error'=>str, 'cost'=>int).
 */
if (!function_exists('pm5_upg_apply_change')) {
function pm5_upg_apply_change($pdo, $player, $change, $season_id, $manager_id, $bypass_window = false) {
    // Период прокачек (legacy mysql_* хелпер). Админ (bypass_window=true) применяет в любое время.
    if (!$bypass_window && function_exists('pm5_upgrade_window')) {
        $w = pm5_upgrade_window();
        if (empty($w['active'])) {
            return array('ok'=>false, 'error'=>'Период прокачек сейчас не активен.', 'cost'=>0);
        }
    }

    $player_id = (int)$player['id'];
    $type  = $change['type'];
    $field = $change['field'];

    $pdo->beginTransaction();
    try {
        // Блокируем строку игрока — сериализует параллельные прокачки одного игрока
        // (двойной клик / две вкладки). Все последующие чтения баланса/лимита и UPDATE
        // идут уже под блокировкой, на актуальных данных.
        $lock = $pdo->prepare("SELECT * FROM players WHERE id = ? FOR UPDATE");
        $lock->execute(array($player_id));
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$locked) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>'Игрок не найден.', 'cost'=>0);
        }

        // Валидация на ЗАБЛОКИРОВАННОЙ (актуальной) строке. Админ обходит лимит ЗП клуба.
        $v = pm5_upg_validate_change($pdo, $locked, $change, $season_id, $bypass_window);
        if (!$v['ok']) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>$v['error'], 'cost'=>0);
        }
        $cost = (int)$v['cost'];

        // Новое/старое значение в БД
        if ($type === 'star') {
            $new_db = 1; $old_db = 0; $change_type = 'star';
        } elseif ($type === 'injury') {
            $new_db = pm5_upg_injury_letter(pm5_upg_injury_rank($v['to']));
            $old_db = $v['from']; $change_type = 'injury';
        } else {
            $new_db = (int)$v['to']; $old_db = (int)$v['from'];
            $change_type = ($type === 'skill') ? 'skill' : (($type === 'weak_foot') ? 'weak_foot' : 'condition');
        }

        // 1. Оптимистичный UPDATE: значение должно совпадать с проверенным под блокировкой.
        if ($type === 'star') {
            $up = $pdo->prepare("UPDATE players SET `$field` = 1 WHERE id = ? AND (`$field` = 0 OR `$field` IS NULL)");
            $up->execute(array($player_id));
        } else {
            $up = $pdo->prepare("UPDATE players SET `$field` = ? WHERE id = ? AND `$field` = ?");
            $up->execute(array($new_db, $player_id, $old_db));
        }
        if ($up->rowCount() !== 1) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>'Значение изменилось — обновите страницу и повторите.', 'cost'=>0);
        }

        // 2. Списание очков игрока
        $led = $pdo->prepare("INSERT INTO upgrade_point_ledger
            (season_id, subject_type, subject_id, delta, reason, source, ref_type, ref_id, created_by, created_at)
            VALUES (?, 'player', ?, ?, ?, 'spend', 'upgrade', NULL, ?, NOW())");
        $reason = 'Прокачка: ' . $field . ' ' . $old_db . '→' . $new_db;
        $led->execute(array((int)$season_id, $player_id, -$cost, $reason, (int)$manager_id));
        $ledger_id = (int)$pdo->lastInsertId();

        // 3. Запись в журнал прокачек
        $log = $pdo->prepare("INSERT INTO upgrade_log
            (player_id, season_id, manager_id, change_type, field_name, old_value, new_value, points_spent, ledger_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $log->execute(array($player_id, (int)$season_id, (int)$manager_id, $change_type, $field,
            (string)$old_db, (string)$new_db, $cost, $ledger_id));

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return array('ok'=>false, 'error'=>'Ошибка применения: ' . $e->getMessage(), 'cost'=>0);
    }
    return array('ok'=>true, 'error'=>'', 'cost'=>$cost);
}}

/* ---------- Откат прокачки (админ) ---------- */
if (!function_exists('pm5_upg_revert_log')) {
function pm5_upg_revert_log($pdo, $log_id, $admin_id) {
    $pdo->beginTransaction();
    try {
        // Блокируем строку лога — параллельный второй откат увидит reverted=1 и не задвоит возврат.
        $st = $pdo->prepare("SELECT * FROM upgrade_log WHERE id = ? AND reverted = 0 FOR UPDATE");
        $st->execute(array((int)$log_id));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>'Запись не найдена или уже отменена.');
        }

        $field = $row['field_name'];
        $player_id = (int)$row['player_id'];
        $old_value = $row['old_value'];
        $cost = (int)$row['points_spent'];

        // Вернуть старое значение скилла
        $up = $pdo->prepare("UPDATE players SET `$field` = ? WHERE id = ?");
        $up->execute(array($old_value, $player_id));

        // Вернуть очки игроку
        $led = $pdo->prepare("INSERT INTO upgrade_point_ledger
            (season_id, subject_type, subject_id, delta, reason, source, ref_type, ref_id, created_by, created_at)
            VALUES (?, 'player', ?, ?, ?, 'admin', 'revert', ?, ?, NOW())");
        $led->execute(array((int)$row['season_id'], $player_id, $cost,
            'Откат прокачки #' . (int)$row['id'] . ' (' . $field . ')', (int)$row['id'], (int)$admin_id));

        // Пометить лог как отменённый
        $mk = $pdo->prepare("UPDATE upgrade_log SET reverted = 1, reverted_by = ?, reverted_at = NOW() WHERE id = ?");
        $mk->execute(array((int)$admin_id, (int)$row['id']));

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return array('ok'=>false, 'error'=>$e->getMessage());
    }
    return array('ok'=>true, 'error'=>'');
}}

/* ---------- Распределение пула клуба на игрока ---------- */
if (!function_exists('pm5_upg_distribute')) {
function pm5_upg_distribute($pdo, $club_id, $player_id, $amount, $season_id, $by_user_id) {
    $club_id = (int)$club_id; $player_id = (int)$player_id;
    $amount = (int)$amount; $season_id = (int)$season_id;
    if ($amount <= 0) return array('ok'=>false, 'error'=>'Количество должно быть положительным.');

    // Игрок управляется этим тренером (свой в клубе или возвращающийся из аренды)?
    $st = $pdo->prepare("SELECT id, club_id, age FROM players WHERE id = ?");
    $st->execute(array($player_id));
    $pl = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pl) return array('ok'=>false, 'error'=>'Игрок не найден.');
    list($can, $why) = pm5_upg_can_manage($pdo, $pl, $club_id);
    if (!$can) {
        return array('ok'=>false, 'error'=>$why);
    }
    // Общие очки клуба тратятся только на игроков 22+ (у молодых ≤21 свои очки).
    if ((int)$pl['age'] <= 21) {
        return array('ok'=>false, 'error'=>'Общие очки клуба можно распределять только на игроков 22+ (у молодых свои очки).');
    }

    $pdo->beginTransaction();
    try {
        // Блокируем строку клуба — сериализует параллельные раздачи из одного пула,
        // чтобы пул не ушёл в минус. Чтение пула — уже под блокировкой.
        $lk = $pdo->prepare("SELECT id FROM clubs WHERE id = ? FOR UPDATE");
        $lk->execute(array($club_id));
        if (!$lk->fetch()) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>'Клуб не найден.');
        }
        $pool = pm5_upg_club_pool($pdo, $club_id, $season_id);
        if ($amount > $pool) {
            $pdo->rollBack();
            return array('ok'=>false, 'error'=>'В пуле клуба недостаточно очков (есть ' . $pool . ').');
        }

        $ins = $pdo->prepare("INSERT INTO upgrade_point_ledger
            (season_id, subject_type, subject_id, delta, reason, source, ref_type, ref_id, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, 'distribute', 'distribute', ?, ?, NOW())");
        // -X из пула клуба
        $ins->execute(array($season_id, 'club', $club_id, -$amount,
            'Распределение на игрока #' . $player_id, $player_id, (int)$by_user_id));
        // +X игроку
        $ins->execute(array($season_id, 'player', $player_id, $amount,
            'Из пула клуба #' . $club_id, $club_id, (int)$by_user_id));
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return array('ok'=>false, 'error'=>$e->getMessage());
    }
    return array('ok'=>true, 'error'=>'');
}}

/* ---------- Универсальное начисление очков в ledger (админ/авто) ---------- */
if (!function_exists('pm5_upg_grant')) {
function pm5_upg_grant($pdo, $subject_type, $subject_id, $season_id, $delta, $reason, $source, $by_user_id, $ref_type, $ref_id) {
    $ins = $pdo->prepare("INSERT INTO upgrade_point_ledger
        (season_id, subject_type, subject_id, delta, reason, source, ref_type, ref_id, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $ins->execute(array((int)$season_id, $subject_type, (int)$subject_id, (int)$delta,
        (string)$reason, $source, $ref_type, ($ref_id !== null ? (int)$ref_id : null),
        ($by_user_id !== null ? (int)$by_user_id : null)));
    return (int)$pdo->lastInsertId();
}}
