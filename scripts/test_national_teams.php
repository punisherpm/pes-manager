<?php
/**
 * PM5 Сборные / ЧМ — test suite.
 * Standalone, без PHPUnit, PHP 5.x-совместимо.
 *
 * Usage:  php scripts/test_national_teams.php
 *
 * Создаёт временные строки (_TEST_NT_), чистит на выходе.
 * Покрывает: классификацию позиций, стадии, eligibility, валидацию заявки,
 * окно заявки, контракты тренера, правило §10.1 (не-стакинг травм клуб+сборная),
 * достигнутую стадию/цели, начисление рейтинга сборной+тренера.
 */
header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/match_helpers.php';
require_once __DIR__ . '/../includes/rating_helpers.php';
require_once __DIR__ . '/../includes/disqualification_helpers.php';
require_once __DIR__ . '/../includes/national_team_helpers.php';

$fail = 0; $pass = 0;
function ok($m)   { global $pass; $pass++; echo "[OK]   $m\n"; }
function bad($m)  { global $fail; $fail++; echo "[FAIL] $m\n"; }
function at($cond, $ok, $f) { if ($cond) ok($ok); else bad($f); }
function aeq($exp, $act, $label) {
    if ($exp === $act) ok("$label => " . var_export($act, true));
    else bad("$label: expected " . var_export($exp, true) . ", got " . var_export($act, true));
}

$C = array('seasons'=>array(), 'comps'=>array(), 'teams'=>array(),
           'clubs'=>array(), 'users'=>array(), 'players'=>array(), 'roster'=>array());

function safe($sql) { global $pdo; try { $pdo->exec($sql); } catch (Exception $e) {} }

function cleanup() {
    global $pdo, $C;
    if (!$pdo) return;
    foreach ($C['comps'] as $cid) {
        safe("DELETE FROM match_events WHERE match_id IN (SELECT id FROM matches WHERE competition_id=$cid)");
        safe("DELETE FROM matches WHERE competition_id=$cid");
        safe("DELETE FROM competition_standings WHERE competition_id=$cid");
        safe("DELETE FROM competition_rounds WHERE competition_id=$cid");
        safe("DELETE FROM competition_participants WHERE competition_id=$cid");
        safe("DELETE FROM competitions WHERE id=$cid");
    }
    foreach ($C['teams'] as $tid) {
        safe("DELETE FROM national_team_squads WHERE national_team_id=$tid");
        safe("DELETE FROM manager_contracts WHERE national_team_id=$tid");
        safe("DELETE FROM ratings WHERE subject_type='national_team' AND subject_id=$tid");
        safe("DELETE FROM national_teams WHERE id=$tid");
    }
    foreach ($C['users'] as $uid) {
        safe("DELETE FROM ratings WHERE subject_type='manager' AND subject_id=$uid");
        safe("DELETE FROM manager_contracts WHERE user_id=$uid");
        safe("DELETE FROM users WHERE id=$uid");
    }
    foreach ($C['roster'] as $idp) safe("DELETE FROM pes_roster WHERE id_pes=$idp");
    foreach ($C['players'] as $pid) safe("DELETE FROM players WHERE id=$pid");
    foreach ($C['clubs'] as $cid)  safe("DELETE FROM clubs WHERE id=$cid");
    foreach ($C['seasons'] as $sid) {
        safe("DELETE FROM season_weeks WHERE season_id=$sid");
        safe("DELETE FROM seasons WHERE id=$sid");
    }
}
register_shutdown_function('cleanup');

$now = date('Y-m-d H:i:s');
$today = date('Y-m-d');

// ── Фабрики ──────────────────────────────────────
function mk_season() {
    global $pdo, $C, $now, $today;
    $pdo->exec("INSERT INTO seasons (name,status,start_date,created_at) VALUES ('_TEST_NT_S','active','$today','$now')");
    $id = (int)$pdo->lastInsertId(); $C['seasons'][] = $id;
    // одна игровая неделя, покрывающая сегодня (±3 дня)
    $from = date('Y-m-d', strtotime('-3 day'));
    $to   = date('Y-m-d', strtotime('+3 day'));
    $pdo->exec("INSERT INTO season_weeks (season_id,week_number,date_from,date_to,created_at) VALUES ($id,1,'$from','$to','$now')");
    $next_from = date('Y-m-d', strtotime('+4 day'));
    $next_to   = date('Y-m-d', strtotime('+10 day'));
    $pdo->exec("INSERT INTO season_weeks (season_id,week_number,date_from,date_to,created_at) VALUES ($id,2,'$next_from','$next_to','$now')");
    return $id;
}
function mk_user($name) {
    global $pdo, $C;
    $pdo->exec("INSERT INTO users (username,password,salt,role) VALUES ('$name','x','y','user')");
    $id = (int)$pdo->lastInsertId(); $C['users'][] = $id; return $id;
}
function mk_club($name) {
    global $pdo, $C;
    $pdo->exec("INSERT INTO clubs (name) VALUES ('$name')");
    $id = (int)$pdo->lastInsertId(); $C['clubs'][] = $id; return $id;
}
function mk_team($name, $country, $manager_id = null, $goal = null) {
    global $pdo, $C, $now;
    $st = $pdo->prepare("INSERT INTO national_teams (name,country,manager_id,goal_stage,created_at) VALUES (?,?,?,?,?)");
    $st->execute(array($name, $country, $manager_id, $goal, $now));
    $id = (int)$pdo->lastInsertId(); $C['teams'][] = $id; return $id;
}
function mk_player($name, $nat, $pos, $club_id = null) {
    global $pdo, $C;
    $st = $pdo->prepare("INSERT INTO players (name,age,nationality,position,club_id,salary) VALUES (?,25,?,?,?,5000000)");
    $st->execute(array($name, $nat, $pos, $club_id));
    $id = (int)$pdo->lastInsertId(); $C['players'][] = $id; return $id;
}
// Незаигранный игрок в реестре (pes_roster) — без записи в players.
function mk_roster($name, $nat, $pos) {
    global $pdo, $C, $now;
    $id_pes = 900000 + mt_rand(0, 99999);
    $st = $pdo->prepare("INSERT INTO pes_roster (id_pes,name,nationality,position,positions_all,age,source,updated_at)
                         VALUES (?,?,?,?,?,26,'roster',?)");
    $st->execute(array($id_pes, $name, $nat, $pos, $pos, $now));
    $C['roster'][] = $id_pes; return $id_pes;
}
function mk_comp($ptype, $season_id, $type = 'group_knockout') {
    global $pdo, $C, $now;
    $slug = '_test_nt_' . time() . '_' . mt_rand(1000,9999);
    $st = $pdo->prepare("INSERT INTO competitions (name,slug,type,participant_type,season_id,status,rounds_count,win_points,draw_points,loss_points,technical_win_score,created_by,created_at,updated_at)
                         VALUES ('_TEST_NT_C',?,?,?,?,'active',1,3,1,0,'3:0',1,?,?)");
    $st->execute(array($slug, $type, $ptype, $season_id, $now, $now));
    $id = (int)$pdo->lastInsertId(); $C['comps'][] = $id; return $id;
}
function mk_round($comp_id, $num, $name, $type) {
    global $pdo, $now;
    $st = $pdo->prepare("INSERT INTO competition_rounds (competition_id,round_number,name,type,status,created_at) VALUES (?,?,?,?,'active',?)");
    $st->execute(array($comp_id, $num, $name, $type, $now));
    return (int)$pdo->lastInsertId();
}
function mk_nt_match($comp_id, $round_id, $home_nt, $away_nt, $hs, $as, $date, $status='played') {
    global $pdo, $now;
    $st = $pdo->prepare("INSERT INTO matches (competition_id,round_id,home_participant_type,away_participant_type,home_national_team_id,away_national_team_id,home_score,away_score,status,scheduled_date,played_date,created_at)
                         VALUES (?,?, 'national_team','national_team', ?,?,?,?,?,?,?,?)");
    $st->execute(array($comp_id, $round_id, $home_nt, $away_nt, $hs, $as, $status, $date, $date, $now));
    return (int)$pdo->lastInsertId();
}
function mk_club_match($comp_id, $round_id, $home_c, $away_c, $hs, $as, $date) {
    global $pdo, $now;
    $st = $pdo->prepare("INSERT INTO matches (competition_id,round_id,home_club_id,away_club_id,home_score,away_score,status,scheduled_date,played_date,created_at)
                         VALUES (?,?,?,?,?,?, 'played',?,?,?)");
    $st->execute(array($comp_id, $round_id, $home_c, $away_c, $hs, $as, $date, $date, $now));
    return (int)$pdo->lastInsertId();
}
function mk_event($match_id, $side_col, $side_id, $player_id, $type) {
    global $pdo, $now;
    $st = $pdo->prepare("INSERT INTO match_events (match_id,$side_col,player_id,event_type,minute,created_at) VALUES (?,?,?,?,10,?)");
    $st->execute(array($match_id, $side_id, $player_id, $type, $now));
    return (int)$pdo->lastInsertId();
}

echo "=== PM5 Сборные / ЧМ — тесты ===\n\n";

// ══ 1. Классификация позиций (pure) ══
echo "--- 1. Позиции и линии ---\n";
aeq('GK',  pm5_nt_position_line('GK'), 'line(GK)');
aeq('DEF', pm5_nt_position_line('CB'), 'line(CB)');
aeq('DEF', pm5_nt_position_line('SB,WB'), 'line(SB,WB)');
aeq('MID', pm5_nt_position_line('DMF'), 'line(DMF)');
aeq('MID', pm5_nt_position_line('AMF'), 'line(AMF)');
aeq('ATT', pm5_nt_position_line('CF'), 'line(CF)');
aeq('ATT', pm5_nt_position_line('WG'), 'line(WG)');
at(pm5_nt_is_gk('GK'), 'is_gk(GK)=true', 'is_gk(GK) should be true');
at(pm5_nt_is_gk('CB,GK'), 'is_gk(CB,GK)=true', 'is_gk(CB,GK) should be true');
at(!pm5_nt_is_gk('CB'), 'is_gk(CB)=false', 'is_gk(CB) should be false');

// ══ 2. Стадии ══
echo "\n--- 2. Стадии ---\n";
aeq(0, pm5_nt_stage_rank('group'), 'rank(group)');
aeq(5, pm5_nt_stage_rank('champion'), 'rank(champion)');
aeq('quarter', pm5_nt_stage_by_rank(2), 'by_rank(2)');
aeq('round16', pm5_nt_round_stage('1/8 финала'), 'round_stage(1/8)');
aeq('quarter', pm5_nt_round_stage('1/4 финала'), 'round_stage(1/4)');
aeq('semi', pm5_nt_round_stage('1/2 финала'), 'round_stage(1/2)');
aeq('final', pm5_nt_round_stage('Финал'), 'round_stage(Финал)');
aeq(null, pm5_nt_round_stage('Группа A — Тур 1'), 'round_stage(group)');

// ══ 3. Eligibility + валидация заявки ══
echo "\n--- 3. Eligibility и валидация заявки ---\n";
$country = '_TEST_NT_Land';
$team = mk_team('_TEST_NT_Team', $country);
$elig_players = array();
// 2 вратаря + 23 полевых того же гражданства
for ($i = 0; $i < 2; $i++) $elig_players[] = mk_player("_TEST_NT_GK_$i", $country, 'GK');
for ($i = 0; $i < 23; $i++) $elig_players[] = mk_player("_TEST_NT_P_$i", $country, ($i%2? 'CB':'CMF'));
// чужое гражданство — не должен попасть
$foreign = mk_player('_TEST_NT_Foreign', '_TEST_NT_Other', 'CF');

$elig = pm5_nt_eligible_players($pdo, $team);
$elig_ids = array(); foreach ($elig as $e) $elig_ids[] = (int)$e['pid'];
at(!in_array($foreign, $elig_ids), 'eligible исключает чужое гражданство', 'foreign попал в eligible');
aeq(25, count($elig), 'eligible count (2 GK + 23)');

// ровно 23, ≥2 GK
$squad23 = array_slice($elig_players, 0, 23); // 2 GK + 21 поле
$v = pm5_nt_validate_squad($pdo, $team, $squad23);
at($v['ok'], 'валидна заявка 23 с 2 GK', 'заявка 23/2GK должна быть валидна: '.implode('; ', $v['errors']));
// 22 игрока — невалидно
$v2 = pm5_nt_validate_squad($pdo, $team, array_slice($squad23, 0, 22));
at(!$v2['ok'], 'невалидна заявка из 22', 'заявка 22 должна быть невалидна');
// без вратарей
$no_gk = array_slice($elig_players, 2, 23); // пропускаем 2 GK
$v3 = pm5_nt_validate_squad($pdo, $team, $no_gk);
at(!$v3['ok'], 'невалидна заявка без 2 GK', 'заявка без GK должна быть невалидна');

// ══ 4. Окно заявки (дедлайн на сезон) ══
echo "\n--- 4. Окно заявки ---\n";
$season = mk_season();
at(pm5_nt_squad_window_open($pdo, $season), 'окно открыто без дедлайна', 'окно должно быть открыто без дедлайна');
$past = date('Y-m-d H:i:s', strtotime('-1 day'));
$pdo->exec("UPDATE seasons SET nt_squad_deadline='$past' WHERE id=$season");
at(!pm5_nt_squad_window_open($pdo, $season), 'окно закрыто после дедлайна', 'окно должно быть закрыто');
$future = date('Y-m-d H:i:s', strtotime('+1 day'));
$pdo->exec("UPDATE seasons SET nt_squad_deadline='$future' WHERE id=$season");
at(pm5_nt_squad_window_open($pdo, $season), 'окно открыто до дедлайна', 'окно должно быть открыто до дедлайна');

// set/get заявки
$set = pm5_nt_set_squad($pdo, $team, $season, $squad23, null);
at($set['ok'], 'заявка сохранена', 'заявка не сохранилась: '.implode('; ', $set['errors']));
aeq(23, count(pm5_nt_get_squad($pdo, $team, $season)), 'get_squad возвращает 23');

// ── Незаигранные из реестра (pes_roster) ──
echo "\n--- 4b. Вызов незаигранного из реестра ---\n";
$rpes = mk_roster('_TEST_NT_Roster_GK', $country, 'GK'); // вратарь только в реестре
$elig2 = pm5_nt_eligible_players($pdo, $team);
$roster_in = null;
foreach ($elig2 as $e) if (empty($e['registered']) && (int)$e['pes'] === $rpes) $roster_in = $e;
at($roster_in !== null, 'eligible включает незаигранного из реестра', 'ростер-игрок не попал в eligible');
at($roster_in && $roster_in['club_name'] === null, 'у незаигранного клуб не показан', 'у ростер-игрока показан клуб');
at($roster_in && $roster_in['key'] === 'roster:'.$rpes, 'ключ незаигранного = roster:<id_pes>', 'неверный ключ выбора у ростер-игрока');

// Смешанная заявка: 22 заигранных (1 GK + 21 поле) + 1 GK из реестра = 23, 2 GK
$reg22 = array_slice($elig_players, 1, 22);
$mix = pm5_nt_set_squad_mixed($pdo, $team, $season, $reg22, array($rpes), null);
at($mix['ok'], 'смешанная заявка сохранена', 'смешанная заявка не сохранилась: '.implode('; ', $mix['errors']));
// игрок реестра перенесён в players (тот же id_pes), без клуба
$row = $pdo->prepare("SELECT id, club_id FROM players WHERE id_pes=?"); $row->execute(array($rpes));
$mat = $row->fetch();
at($mat !== false, 'ростер-игрок перенесён в players', 'ростер-игрок не появился в players');
if ($mat) { $C['players'][] = (int)$mat['id']; at($mat['club_id'] === null, 'перенесённый игрок без клуба', 'у перенесённого игрока есть клуб'); }
aeq(23, count(pm5_nt_get_squad($pdo, $team, $season)), 'get_squad после смешанной заявки = 23');
// повторный вызов того же id_pes идемпотентен (не плодит дублей в players)
$mix2 = pm5_nt_set_squad_mixed($pdo, $team, $season, $reg22, array($rpes), null);
$dupq = $pdo->prepare("SELECT COUNT(*) FROM players WHERE id_pes=?"); $dupq->execute(array($rpes));
at($mix2['ok'] && (int)$dupq->fetchColumn() === 1, 'повторный вызов не дублирует игрока в players', 'дубль игрока в players при повторном вызове');

// ══ 5. Назначение/снятие тренера + контракты ══
echo "\n--- 5. Контракты тренера ---\n";
$mgr = mk_user('_TEST_NT_Mgr');
$a = pm5_nt_assign_manager($pdo, $team, $mgr);
at($a['ok'], 'тренер назначен', 'назначение не удалось: '.$a['error']);
$cnt = $pdo->prepare("SELECT COUNT(*) FROM manager_contracts WHERE national_team_id=? AND user_id=? AND subject_type='national_team' AND ended_at IS NULL");
$cnt->execute(array($team, $mgr));
aeq(1, (int)$cnt->fetchColumn(), 'активный контракт сборной создан');
$rel = pm5_nt_release_manager($pdo, $team, 'goal_failed');
at($rel['ok'], 'тренер освобождён', 'освобождение не удалось: '.$rel['error']);
$cnt2 = $pdo->prepare("SELECT end_reason FROM manager_contracts WHERE national_team_id=? AND user_id=? ORDER BY id DESC LIMIT 1");
$cnt2->execute(array($team, $mgr));
aeq('goal_failed', $cnt2->fetchColumn(), 'контракт закрыт с причиной goal_failed');

// ══ 6. §10.1 — не-стакинг травм клуб+сборная ══
echo "\n--- 6. §10.1 не-стакинг травм ---\n";
$club = mk_club('_TEST_NT_Club');
$pl = mk_player('_TEST_NT_Injured', $country, 'CF', $club);
$tA = $team; // сборная (создана выше)
// клубное соревнование + матч сегодня, лёгкая травма игрока
$club_comp = mk_comp('club', $season, 'league');
$rc = mk_round($club_comp, 1, 'Тур 1', 'league_round');
$cm = mk_club_match($club_comp, $rc, $club, mk_club('_TEST_NT_Club2'), 1, 0, $today);
mk_event($cm, 'club_id', $club, $pl, 'injury_light');
// сборная: соревнование + матч сегодня, ещё одна лёгкая травма того же игрока
$nt_comp = mk_comp('national_team', $season, 'group_knockout');
$rn = mk_round($nt_comp, 1, 'Группа A — Тур 1', 'group_round');
$tB = mk_team('_TEST_NT_TeamB', '_TEST_NT_LandB');
$nm = mk_nt_match($nt_comp, $rn, $tA, $tB, 2, 1, $today);
mk_event($nm, 'national_team_id', $tA, $pl, 'injury_light');

$bans = pm5_compute_season_player_bans($pdo, $season);
$weeks = isset($bans[$pl]) ? $bans[$pl] : array();
// W=1 → бан на W+1=2; апгрейда (W+3? нет — heavy дал бы и неделю 3) быть НЕ должно
$has_w2 = isset($weeks[2]);
$has_w3 = isset($weeks[3]);
at($has_w2, 'лёгкая травма → бан на следующую неделю', 'нет бана на W+1');
at(!$has_w3, '§10.1: пара клуб+сборная НЕ апгрейдится (нет W+2)', '§10.1 нарушено: появился апгрейд до тяжёлой');

echo "\n=== Итог: $pass OK, $fail FAIL ===\n";
exit($fail > 0 ? 1 : 0);
