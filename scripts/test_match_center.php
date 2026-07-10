<?php
/**
 * PM5 Match Center — test suite.
 * Standalone script, no PHPUnit. PHP 5.x compatible.
 *
 * Usage:  php scripts/test_match_center.php
 *
 * Creates temporary rows (prefixed _TEST_MC_), cleans up on exit.
 */
header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/match_helpers.php';
require_once __DIR__ . '/../includes/upload_helpers.php';

$fail = 0;
$pass = 0;

function smoke_ok($msg)   { global $pass; $pass++; echo "[OK]   $msg\n"; }
function smoke_fail($msg) { global $fail; $fail++; echo "[FAIL] $msg\n"; }

function assert_true($cond, $msg_ok, $msg_fail) {
    if ($cond) smoke_ok($msg_ok); else smoke_fail($msg_fail);
}

function assert_eq($expected, $actual, $label) {
    if ($expected === $actual) {
        smoke_ok("$label => $actual");
    } else {
        smoke_fail("$label: expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

// ── Cleanup on shutdown ──────────────────────────
$cleanup_ids = array(
    'season'      => null,
    'competition' => null,
    'clubs'       => array(),
    'users'       => array(),
    'players'     => array(),
);

function safe_exec($sql) {
    global $pdo;
    try { $pdo->exec($sql); } catch (Exception $e) {}
}

function cleanup() {
    global $pdo, $cleanup_ids;
    if (!$pdo) return;

    $comp = $cleanup_ids['competition'];
    if ($comp) {
        safe_exec("DELETE FROM match_events     WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $comp)");
        safe_exec("DELETE FROM match_lineups    WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $comp)");
        safe_exec("DELETE FROM match_screenshots WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $comp)");
        safe_exec("DELETE FROM match_edit_log   WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $comp)");
        safe_exec("DELETE FROM technical_result_notifications WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $comp)");
        safe_exec("DELETE FROM matches           WHERE competition_id = $comp");
        safe_exec("DELETE FROM competition_standings    WHERE competition_id = $comp");
        safe_exec("DELETE FROM competition_rounds       WHERE competition_id = $comp");
        safe_exec("DELETE FROM competition_participants WHERE competition_id = $comp");
        safe_exec("DELETE FROM competitions WHERE id = $comp");
    }

    if ($cleanup_ids['season']) {
        safe_exec("DELETE FROM seasons WHERE id = " . $cleanup_ids['season']);
    }

    foreach ($cleanup_ids['players'] as $pid) {
        safe_exec("DELETE FROM players WHERE id = $pid");
    }
    foreach ($cleanup_ids['users'] as $uid) {
        safe_exec("DELETE FROM users WHERE id = $uid");
    }
    foreach ($cleanup_ids['clubs'] as $cid) {
        safe_exec("DELETE FROM clubs WHERE id = $cid");
    }
}

register_shutdown_function('cleanup');

echo "=== PM5 Match Center Tests ===\n\n";

// ── Helper: create test season ───────────────────
$now = date('Y-m-d H:i:s');

$pdo->exec("INSERT INTO seasons (name, status, start_date, created_at) VALUES ('_TEST_MC_Season', 'active', CURDATE(), '$now')");
$season_id = intval($pdo->lastInsertId());
$cleanup_ids['season'] = $season_id;

// ── Helper: create test clubs ────────────────────
function create_test_clubs($count) {
    global $pdo, $cleanup_ids, $now;
    $ids = array();
    for ($i = 1; $i <= $count; $i++) {
        $name = '_TEST_MC_Club_' . $i;
        $pdo->exec("INSERT INTO clubs (name) VALUES ('$name')");
        $id = intval($pdo->lastInsertId());
        $ids[] = $id;
        $cleanup_ids['clubs'][] = $id;
    }
    return $ids;
}

// ── Helper: create competition ───────────────────
function create_competition($type, $rounds_count, $extra_settings = array()) {
    global $pdo, $cleanup_ids, $season_id, $now;

    if ($cleanup_ids['competition']) {
        $old = $cleanup_ids['competition'];
        safe_exec("DELETE FROM match_events     WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $old)");
        safe_exec("DELETE FROM match_lineups    WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $old)");
        safe_exec("DELETE FROM match_screenshots WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $old)");
        safe_exec("DELETE FROM match_edit_log   WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $old)");
        safe_exec("DELETE FROM technical_result_notifications WHERE match_id IN (SELECT id FROM matches WHERE competition_id = $old)");
        safe_exec("DELETE FROM matches           WHERE competition_id = $old");
        safe_exec("DELETE FROM competition_standings    WHERE competition_id = $old");
        safe_exec("DELETE FROM competition_rounds       WHERE competition_id = $old");
        safe_exec("DELETE FROM competition_participants WHERE competition_id = $old");
        safe_exec("DELETE FROM competitions WHERE id = $old");
    }

    $settings_json = !empty($extra_settings) ? json_encode($extra_settings) : null;
    $stmt = $pdo->prepare("
        INSERT INTO competitions (name, slug, type, season_id, status, settings, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_at)
        VALUES (?, ?, ?, ?, 'active', ?, ?, 3, 1, 0, '3:0', ?)
    ");
    $slug = '_test_mc_' . time() . '_' . mt_rand(1000, 9999);
    $stmt->execute(array('_TEST_MC_Comp', $slug, $type, $season_id, $settings_json, $rounds_count, $now));
    $id = intval($pdo->lastInsertId());
    $cleanup_ids['competition'] = $id;
    return $id;
}

// ── Helper: add participants ─────────────────────
function add_participants($comp_id, $club_ids, $group_name = null) {
    global $pdo, $now;
    $seed = 0;
    foreach ($club_ids as $cid) {
        $seed++;
        $stmt = $pdo->prepare("INSERT INTO competition_participants (competition_id, club_id, group_name, seed, status, joined_at) VALUES (?, ?, ?, ?, 'active', ?)");
        $stmt->execute(array($comp_id, $cid, $group_name, $seed, $now));
    }
}

// ── Helper: count matches in competition ─────────
function count_matches($comp_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE competition_id = ?");
    $stmt->execute(array($comp_id));
    return intval($stmt->fetchColumn());
}

function count_rounds($comp_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM competition_rounds WHERE competition_id = ?");
    $stmt->execute(array($comp_id));
    return intval($stmt->fetchColumn());
}

// ══════════════════════════════════════════════════
// 10.2  League schedule generation
// ══════════════════════════════════════════════════
echo "--- 10.2 League schedule generation ---\n";

$test_cases_league = array(
    array('teams' => 4,  'rounds' => 1, 'expected_matches' => 6,   'expected_rounds' => 3),
    array('teams' => 4,  'rounds' => 2, 'expected_matches' => 12,  'expected_rounds' => 6),
    array('teams' => 8,  'rounds' => 1, 'expected_matches' => 28,  'expected_rounds' => 7),
    array('teams' => 8,  'rounds' => 2, 'expected_matches' => 56,  'expected_rounds' => 14),
    array('teams' => 12, 'rounds' => 1, 'expected_matches' => 66,  'expected_rounds' => 11),
    array('teams' => 12, 'rounds' => 2, 'expected_matches' => 132, 'expected_rounds' => 22),
    array('teams' => 16, 'rounds' => 1, 'expected_matches' => 120, 'expected_rounds' => 15),
    array('teams' => 16, 'rounds' => 2, 'expected_matches' => 240, 'expected_rounds' => 30),
);

$all_clubs = create_test_clubs(16);

foreach ($test_cases_league as $tc) {
    $n = $tc['teams'];
    $r = $tc['rounds'];
    $club_subset = array_slice($all_clubs, 0, $n);
    $comp_id = create_competition('league', $r);
    add_participants($comp_id, $club_subset);

    $result = pm5_generate_league_schedule($pdo, $comp_id);
    assert_true($result === true, "league {$n}t x{$r}r: generated OK", "league {$n}t x{$r}r: generation failed");

    $mc = count_matches($comp_id);
    assert_eq($tc['expected_matches'], $mc, "league {$n}t x{$r}r: match count");

    $rc = count_rounds($comp_id);
    assert_eq($tc['expected_rounds'], $rc, "league {$n}t x{$r}r: round count");

    // Check no team plays itself
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE competition_id = ? AND home_club_id = away_club_id");
    $stmt->execute(array($comp_id));
    assert_eq(0, intval($stmt->fetchColumn()), "league {$n}t x{$r}r: no self-matches");
}

echo "\n";

// ══════════════════════════════════════════════════
// 10.3  Cup bracket generation
// ══════════════════════════════════════════════════
echo "--- 10.3 Cup bracket generation ---\n";

// 4 teams = bracket_size 4, 2 first-round matches, total_rounds = 2
$comp_id = create_competition('cup', 1);
$club_subset = array_slice($all_clubs, 0, 4);
add_participants($comp_id, $club_subset);
$result = pm5_generate_cup_bracket($pdo, $comp_id);
assert_true($result === true, "cup 4t: generated OK", "cup 4t: generation failed");
$mc = count_matches($comp_id);
assert_eq(2, $mc, "cup 4t: first-round matches");
$rc = count_rounds($comp_id);
assert_eq(2, $rc, "cup 4t: total rounds");

// 8 teams = bracket_size 8, 4 first-round matches, 3 rounds
$comp_id = create_competition('cup', 1);
$club_subset = array_slice($all_clubs, 0, 8);
add_participants($comp_id, $club_subset);
pm5_generate_cup_bracket($pdo, $comp_id);
$mc = count_matches($comp_id);
assert_eq(4, $mc, "cup 8t: first-round matches");
$rc = count_rounds($comp_id);
assert_eq(3, $rc, "cup 8t: total rounds");

// 16 teams = bracket_size 16, 8 first-round matches, 4 rounds
$comp_id = create_competition('cup', 1);
$club_subset = array_slice($all_clubs, 0, 16);
add_participants($comp_id, $club_subset);
pm5_generate_cup_bracket($pdo, $comp_id);
$mc = count_matches($comp_id);
assert_eq(8, $mc, "cup 16t: first-round matches");
$rc = count_rounds($comp_id);
assert_eq(4, $rc, "cup 16t: total rounds");

// Odd count (5 teams) — bracket_size 8, only matches with real teams
$comp_id = create_competition('cup', 1);
$club_subset = array_slice($all_clubs, 0, 5);
add_participants($comp_id, $club_subset);
pm5_generate_cup_bracket($pdo, $comp_id);
// With 5 teams + 3 byes: pairs are (1 vs bye), (2 vs 5), (3 vs bye), (4 vs bye)
// Only pairs where both are real get matches -> depends on seeding
// At minimum we expect fewer than 4 matches and 3 rounds
$mc = count_matches($comp_id);
assert_true($mc > 0 && $mc <= 4, "cup 5t (odd): has $mc first-round matches", "cup 5t: unexpected match count $mc");
$rc = count_rounds($comp_id);
assert_eq(3, $rc, "cup 5t (odd): 3 rounds (bracket_size=8)");

echo "\n";

// ══════════════════════════════════════════════════
// 10.1  Standings calculation
// ══════════════════════════════════════════════════
echo "--- 10.1 Standings calculation ---\n";

$clubs4 = array_slice($all_clubs, 0, 4);
$comp_id = create_competition('league', 1);
add_participants($comp_id, $clubs4);
pm5_generate_league_schedule($pdo, $comp_id);

// Simulate results: team 0 wins all, team 1 draws all remaining, etc.
$stmt = $pdo->prepare("SELECT id, home_club_id, away_club_id FROM matches WHERE competition_id = ? ORDER BY id ASC");
$stmt->execute(array($comp_id));
$matches = $stmt->fetchAll();

// Play all matches with specific scores
foreach ($matches as $m) {
    $home = intval($m['home_club_id']);
    $away = intval($m['away_club_id']);

    // clubs4[0] always wins 2:0
    if ($home === $clubs4[0]) {
        $hs = 2; $as = 0;
    } elseif ($away === $clubs4[0]) {
        $hs = 0; $as = 2;
    } else {
        // Others draw 1:1
        $hs = 1; $as = 1;
    }

    $upd = $pdo->prepare("UPDATE matches SET status = 'played', home_score = ?, away_score = ?, played_date = ? WHERE id = ?");
    $upd->execute(array($hs, $as, $now, $m['id']));
}

pm5_recalculate_standings($pdo, $comp_id);

// Check standings
$stmt = $pdo->prepare("SELECT club_id, points, won, drawn, lost, goals_for, goals_against, goal_difference, position FROM competition_standings WHERE competition_id = ? ORDER BY position ASC");
$stmt->execute(array($comp_id));
$standings = $stmt->fetchAll();

assert_eq(4, count($standings), "standings: 4 rows");

// Club 0 should be 1st with 9 pts (3 wins x 3pts)
$first = $standings[0];
assert_eq($clubs4[0], intval($first['club_id']), "standings: club_0 is 1st");
assert_eq(9, intval($first['points']), "standings: club_0 has 9 pts");
assert_eq(3, intval($first['won']), "standings: club_0 has 3 wins");
assert_eq(0, intval($first['lost']), "standings: club_0 has 0 losses");
assert_eq(6, intval($first['goals_for']), "standings: club_0 GF=6");
assert_eq(0, intval($first['goals_against']), "standings: club_0 GA=0");
assert_eq(6, intval($first['goal_difference']), "standings: club_0 GD=6");

// Other 3 clubs: each has 1 win vs club_0? No — club_0 wins all.
// Others play 2 matches among themselves (all draws 1:1), so 2 pts each + 0 pts from loss to club_0
// = 2 pts, 0 won, 2 drawn, 1 lost
$second = $standings[1];
assert_eq(2, intval($second['points']), "standings: 2nd place has 2 pts");
assert_eq(0, intval($second['won']), "standings: 2nd place 0 wins");
assert_eq(2, intval($second['drawn']), "standings: 2nd place 2 draws");
assert_eq(1, intval($second['lost']), "standings: 2nd place 1 loss");

// Form check — last 3 results
assert_true(strlen($first['form']) === 3, "standings: club_0 form length = 3", "standings: club_0 form length != 3, got " . strlen($first['form']));

echo "\n";

// ══════════════════════════════════════════════════
// 10.4  Technical results
// ══════════════════════════════════════════════════
echo "--- 10.4 Technical results ---\n";

$clubs2 = array_slice($all_clubs, 0, 2);
$comp_id = create_competition('league', 1);
add_participants($comp_id, $clubs2);
pm5_generate_league_schedule($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT id, home_club_id, away_club_id FROM matches WHERE competition_id = ? ORDER BY id ASC LIMIT 1");
$stmt->execute(array($comp_id));
$m = $stmt->fetch();
$match_id = intval($m['id']);

// 10.4a: One-sided TP (home wins)
pm5_apply_technical_result($pdo, $match_id, 'home');

$stmt = $pdo->prepare("SELECT status, home_score, away_score FROM matches WHERE id = ?");
$stmt->execute(array($match_id));
$row = $stmt->fetch();
assert_eq('technical_home', $row['status'], "TP home: status");
assert_eq(3, intval($row['home_score']), "TP home: home_score=3");
assert_eq(0, intval($row['away_score']), "TP home: away_score=0");

// Check standings after TP
$stmt = $pdo->prepare("SELECT points, technical_wins FROM competition_standings WHERE competition_id = ? AND club_id = ?");
$stmt->execute(array($comp_id, $clubs2[0]));
$st = $stmt->fetch();
assert_eq(3, intval($st['points']), "TP home: winner has 3 pts");
assert_eq(1, intval($st['technical_wins']), "TP home: technical_wins=1");

// 10.4b: Revert TP
pm5_revert_technical_result($pdo, $match_id);
$stmt = $pdo->prepare("SELECT status, home_score, away_score FROM matches WHERE id = ?");
$stmt->execute(array($match_id));
$row = $stmt->fetch();
assert_eq('scheduled', $row['status'], "revert TP: status=scheduled");
assert_true($row['home_score'] === null, "revert TP: home_score=NULL", "revert TP: home_score not NULL");

// 10.4c: Mutual TP
pm5_apply_technical_result($pdo, $match_id, 'both');
$stmt = $pdo->prepare("SELECT status, home_score, away_score FROM matches WHERE id = ?");
$stmt->execute(array($match_id));
$row = $stmt->fetch();
assert_eq('technical_both', $row['status'], "mutual TP: status");
assert_eq(0, intval($row['home_score']), "mutual TP: home_score=0");
assert_eq(0, intval($row['away_score']), "mutual TP: away_score=0");

// Standings: both should have 0 pts, 1 loss each
$stmt = $pdo->prepare("SELECT points, lost, technical_losses FROM competition_standings WHERE competition_id = ? AND club_id = ?");
$stmt->execute(array($comp_id, $clubs2[0]));
$st = $stmt->fetch();
assert_eq(0, intval($st['points']), "mutual TP: 0 pts");
assert_eq(1, intval($st['lost']), "mutual TP: 1 loss");
assert_eq(1, intval($st['technical_losses']), "mutual TP: tech_losses=1");

// 10.4d: Replace TP with real result
pm5_revert_technical_result($pdo, $match_id);
$upd = $pdo->prepare("UPDATE matches SET status = 'played', home_score = 2, away_score = 1, played_date = ? WHERE id = ?");
$upd->execute(array($now, $match_id));
pm5_recalculate_standings($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT points, won, technical_wins FROM competition_standings WHERE competition_id = ? AND club_id = ?");
$stmt->execute(array($comp_id, $clubs2[0]));
$st = $stmt->fetch();
assert_eq(3, intval($st['points']), "replace TP: winner 3 pts");
assert_eq(1, intval($st['won']), "replace TP: 1 won");
assert_eq(0, intval($st['technical_wins']), "replace TP: no tech wins");

echo "\n";

// ══════════════════════════════════════════════════
// 10.5  Match submission validation
// ══════════════════════════════════════════════════
echo "--- 10.5 Match submission validation ---\n";

// Create test users linked to clubs
$clubs_sub = array_slice($all_clubs, 0, 2);
$test_users = array();
foreach ($clubs_sub as $idx => $cid) {
    $uname = '_TEST_MC_User_' . ($idx + 1);
    $pdo->exec("INSERT INTO users (username, club_id) VALUES ('$uname', $cid)");
    $uid = intval($pdo->lastInsertId());
    $test_users[] = $uid;
    $cleanup_ids['users'][] = $uid;
}

$comp_id = create_competition('league', 1);
add_participants($comp_id, $clubs_sub);
pm5_generate_league_schedule($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT id FROM matches WHERE competition_id = ? LIMIT 1");
$stmt->execute(array($comp_id));
$match_id = intval($stmt->fetchColumn());

// Home user can submit
$v = pm5_validate_match_submission($pdo, $match_id, $test_users[0]);
assert_true($v['ok'] === true, "submit validation: home user OK", "submit validation: home user rejected");
assert_eq($clubs_sub[0], $v['user_club_id'], "submit validation: correct user_club_id");

// Away user can submit
$v = pm5_validate_match_submission($pdo, $match_id, $test_users[1]);
assert_true($v['ok'] === true, "submit validation: away user OK", "submit validation: away user rejected");

// Non-participant user cannot submit (use user ID 999999)
$v = pm5_validate_match_submission($pdo, $match_id, 999999);
assert_true($v['ok'] === false, "submit validation: non-participant rejected", "submit validation: non-participant accepted");

// Already played match
$pdo->prepare("UPDATE matches SET status = 'played', home_score = 1, away_score = 0, played_date = ? WHERE id = ?")->execute(array($now, $match_id));
$v = pm5_validate_match_submission($pdo, $match_id, $test_users[0]);
assert_true($v['ok'] === false, "submit validation: played match rejected", "submit validation: played match accepted");
assert_true(strpos($v['error'], 'уже оформлен') !== false, "submit validation: correct error msg", "submit validation: wrong error msg");

// TP match can be re-submitted
$pdo->prepare("UPDATE matches SET status = 'technical_home', home_score = 3, away_score = 0 WHERE id = ?")->execute(array($match_id));
$v = pm5_validate_match_submission($pdo, $match_id, $test_users[0]);
assert_true($v['ok'] === true, "submit validation: TP match can be re-submitted", "submit validation: TP match rejected");

echo "\n";

// ══════════════════════════════════════════════════
// 10.6  Standings recalculation after changes
// ══════════════════════════════════════════════════
echo "--- 10.6 Standings recalculation after changes ---\n";

$clubs3 = array_slice($all_clubs, 0, 3);
$comp_id = create_competition('league', 1);
add_participants($comp_id, $clubs3);
pm5_generate_league_schedule($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT id, home_club_id, away_club_id FROM matches WHERE competition_id = ? ORDER BY id ASC");
$stmt->execute(array($comp_id));
$matches = $stmt->fetchAll();

// Play all: home wins 1:0
foreach ($matches as $m) {
    $pdo->prepare("UPDATE matches SET status='played', home_score=1, away_score=0, played_date=? WHERE id=?")->execute(array($now, $m['id']));
}
pm5_recalculate_standings($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT club_id, points FROM competition_standings WHERE competition_id = ? ORDER BY position ASC");
$stmt->execute(array($comp_id));
$before = $stmt->fetchAll();
$first_before = intval($before[0]['club_id']);

// Now delete one match result (revert to scheduled)
$revert_id = intval($matches[0]['id']);
$pdo->prepare("UPDATE matches SET status='scheduled', home_score=NULL, away_score=NULL, played_date=NULL WHERE id=?")->execute(array($revert_id));
pm5_recalculate_standings($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT club_id, played FROM competition_standings WHERE competition_id = ? ORDER BY position ASC");
$stmt->execute(array($comp_id));
$after = $stmt->fetchAll();

// Total played across all clubs should be 2 less (one match = 2 played entries removed)
$total_played = 0;
foreach ($after as $a) $total_played += intval($a['played']);
// 3 matches total, 1 reverted => 2 played, each gives 2 "played" entries => 4
assert_eq(4, $total_played, "recalc after revert: total played = 4");

// Modify a result: change 1:0 to 0:1 and recalculate
$modify_id = intval($matches[1]['id']);
$pdo->prepare("UPDATE matches SET home_score=0, away_score=1 WHERE id=?")->execute(array($modify_id));
pm5_recalculate_standings($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT club_id, points, won, lost FROM competition_standings WHERE competition_id = ? ORDER BY position ASC");
$stmt->execute(array($comp_id));
$modified = $stmt->fetchAll();
assert_eq(3, count($modified), "recalc after modify: still 3 rows");

echo "\n";

// ══════════════════════════════════════════════════
// 10.7  Validation edge cases
// ══════════════════════════════════════════════════
echo "--- 10.7 Validation edge cases ---\n";

// pm5_validate_match_submission with invalid match_id
$v = pm5_validate_match_submission($pdo, 999999, $test_users[0]);
assert_true($v['ok'] === false, "validation: invalid match_id rejected", "validation: invalid match_id accepted");

// pm5_validate_match_submission with invalid user_id
$v = pm5_validate_match_submission($pdo, $match_id, 0);
assert_true($v['ok'] === false, "validation: user_id=0 rejected", "validation: user_id=0 accepted");

// pm5_apply_technical_result with invalid type
$result = pm5_apply_technical_result($pdo, $match_id, 'invalid_type');
assert_eq(false, $result, "validation: invalid TP type returns false");

// pm5_revert_technical_result on non-TP match
$pdo->prepare("UPDATE matches SET status='played' WHERE id=?")->execute(array($match_id));
$result = pm5_revert_technical_result($pdo, $match_id);
assert_eq(false, $result, "validation: revert on played match returns false");

// pm5_generate_league_schedule with non-existent competition
$result = pm5_generate_league_schedule($pdo, 999999);
assert_eq(false, $result, "validation: schedule gen with bad comp_id returns false");

// pm5_generate_cup_bracket with non-existent competition
$result = pm5_generate_cup_bracket($pdo, 999999);
assert_eq(false, $result, "validation: cup gen with bad comp_id returns false");

// pm5_recalculate_standings with no participants (should not crash)
$empty_comp = create_competition('league', 1);
pm5_recalculate_standings($pdo, $empty_comp);
smoke_ok("validation: recalculate_standings on empty comp did not crash");

echo "\n";

// ══════════════════════════════════════════════════
// 10.8  Upload helpers / smoke checks
// ══════════════════════════════════════════════════
echo "--- 10.8 Upload helpers & smoke checks ---\n";

// pm5_upload_screenshot: invalid match_id
$r = pm5_upload_screenshot($pdo, 0, array(), 1);
assert_true($r['ok'] === false, "upload: match_id=0 rejected", "upload: match_id=0 accepted");

// pm5_upload_screenshot: invalid user
$r = pm5_upload_screenshot($pdo, 1, array(), 0);
assert_true($r['ok'] === false, "upload: uploaded_by=0 rejected", "upload: uploaded_by=0 accepted");

// pm5_upload_screenshot: no file
$r = pm5_upload_screenshot($pdo, 1, array(), 1);
assert_true($r['ok'] === false, "upload: empty file rejected", "upload: empty file accepted");

// pm5_upload_screenshot: upload error code
$r = pm5_upload_screenshot($pdo, 1, array('tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 100), 1);
assert_true($r['ok'] === false && strpos($r['error'], 'лимит') !== false, "upload: INI_SIZE error handled", "upload: INI_SIZE not handled");

// pm5_delete_screenshot: non-existent
$r = pm5_delete_screenshot($pdo, 999999);
assert_eq(false, $r, "upload: delete non-existent returns false");

// Check screenshot dir constant
assert_eq('uploads/screenshots', PM5_SCREENSHOT_DIR, "upload: PM5_SCREENSHOT_DIR correct");

// Check rate limit constants
assert_eq(20, PM5_SCREENSHOT_RATE_LIMIT, "upload: rate limit = 20");
assert_eq(300, PM5_SCREENSHOT_RATE_WINDOW, "upload: rate window = 300s");

// Core tables presence
$mc_tables = array('competitions', 'seasons', 'competition_templates', 'competition_participants',
                   'competition_rounds', 'competition_standings', 'matches', 'match_events',
                   'match_lineups', 'match_screenshots');
foreach ($mc_tables as $t) {
    $stmt = $pdo->query("SHOW TABLES LIKE '$t'");
    assert_true($stmt->rowCount() > 0, "table $t exists", "table $t MISSING");
}

// PHP limits smoke
$max_upload = ini_get('upload_max_filesize');
$post_max   = ini_get('post_max_size');
smoke_ok("PHP upload_max_filesize = $max_upload, post_max_size = $post_max");

// Check uploads dir is writable (or can be created)
$upload_root = pm5_screenshot_root_dir();
if (is_dir($upload_root)) {
    assert_true(is_writable($upload_root), "uploads dir writable: $upload_root", "uploads dir NOT writable: $upload_root");
} else {
    smoke_ok("uploads dir does not exist yet (will be created on first upload): $upload_root");
}

echo "\n";

// ══════════════════════════════════════════════════
// Bonus: match edit log
// ══════════════════════════════════════════════════
echo "--- Bonus: match_edit_log ---\n";

$comp_id = create_competition('league', 1);
$clubs2b = array_slice($all_clubs, 0, 2);
add_participants($comp_id, $clubs2b);
pm5_generate_league_schedule($pdo, $comp_id);

$stmt = $pdo->prepare("SELECT id FROM matches WHERE competition_id = ? LIMIT 1");
$stmt->execute(array($comp_id));
$mid = intval($stmt->fetchColumn());

pm5_match_edit_log($pdo, $mid, 1, '_TEST_MC_ action');
$stmt = $pdo->prepare("SELECT COUNT(*) FROM match_edit_log WHERE match_id = ? AND action_text = '_TEST_MC_ action'");
$stmt->execute(array($mid));
$cnt = intval($stmt->fetchColumn());
assert_true($cnt >= 1, "edit log: entry created", "edit log: entry NOT found");

echo "\n";

// ══════════════════════════════════════════════════
echo "=== Result: PASS=$pass  FAIL=$fail ===\n";
exit($fail > 0 ? 1 : 0);
