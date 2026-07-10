<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Переселение драфтов с id_pes >= 4800 в диапазон 1500..4800.
// Цель: свободный слот (нет в pes_roster и у игроков БД) — приоритет; иначе
// слабый незаигранный игрок реестра (не в БД), которого драфт заместит.
// ─────────────────────────────────────────────────────────────────────────

$LO = 1500; $HI = 4800;
$RATING_SQL = "(COALESCE(attack,0)+COALESCE(defence,0)+COALESCE(balance,0)+COALESCE(stamina,0)+COALESCE(speed,0)+COALESCE(acceleration,0)+COALESCE(response,0)+COALESCE(agility,0)+COALESCE(technique,0)+COALESCE(teamwork,0))";

$roster_exists = false;
$rr = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
if ($rr && mysql_num_rows($rr) > 0) $roster_exists = true;

$DRAFT_IN = "id IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')";

$apply_msg = '';
if ($roster_exists && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['target']) && is_array($_POST['target'])) {
    $done = 0; $skip = 0; $errs = array(); $usedT = array();
    mysql_query("START TRANSACTION", $db);
    foreach ($_POST['target'] as $pid => $t) {
        $pid = intval($pid); $t = intval($t);
        if ($pid <= 0 || $t <= 0) continue;                                  // «не менять»
        if ($t < $LO || $t > $HI) { $skip++; $errs[] = "#$pid: слот $t вне $LO..$HI"; continue; }
        if (isset($usedT[$t])) { $skip++; $errs[] = "#$pid: слот $t выбран дважды"; continue; }
        // слот не занят другим игроком БД
        $cf = mysql_query("SELECT id, name FROM players WHERE id_pes = $t AND id <> $pid LIMIT 1", $db);
        if ($cf && mysql_num_rows($cf) > 0) { $c = mysql_fetch_assoc($cf); $skip++; $errs[] = "#$pid: слот $t занят " . $c['name'] . " (#" . intval($c['id']) . ")"; continue; }
        // старый id_pes (>=4800)
        $old = 0; $oq = mysql_query("SELECT id_pes FROM players WHERE id = $pid LIMIT 1", $db);
        if ($oq && mysql_num_rows($oq) > 0) { $orow = mysql_fetch_assoc($oq); $old = intval($orow['id_pes']); }
        if (!mysql_query("UPDATE players SET id_pes = $t WHERE id = $pid AND $DRAFT_IN", $db)) { $errs[] = "#$pid: " . mysql_error($db); continue; }
        if (mysql_affected_rows($db) > 0) {
            $usedT[$t] = 1; $done++;
            if ($old > 0 && $old != $t) {
                mysql_query("DELETE FROM pes_roster WHERE id_pes = $old AND source = 'db' AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)", $db);
            }
        }
    }
    mysql_query("COMMIT", $db);
    $apply_msg = "Переселено: $done." . ($skip > 0 ? " Пропущено: $skip." : '') . ($done > 0 ? ' Прогони синк реестра из БД (слот заместится драфтом).' : '');
    if (!empty($errs)) $apply_msg .= ' ⚠ ' . implode('; ', array_slice($errs, 0, 8));
}

// ── Драфты с id_pes >= 4800 ───────────────────────────────────────────────
$drafts = array();
$dq = mysql_query("
    SELECT p.id, p.name, p.id_pes, p.position, c.name AS club
    FROM players p
    JOIN (SELECT DISTINCT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%') d ON d.player_id = p.id
    LEFT JOIN clubs c ON c.id = p.club_id
    WHERE p.id_pes >= 4800
    ORDER BY p.id_pes DESC, p.name
", $db);
if ($dq) while ($r = mysql_fetch_assoc($dq)) $drafts[] = $r;
$ndraft = count($drafts);

// ── Пул целей в 1500..4800 ────────────────────────────────────────────────
$pool = array();        // [id_pes, kind('free'|'weak'), name, rating, club, nat]
$free_count = 0; $weak_total = 0;
if ($roster_exists && $ndraft > 0) {
    // Занятые игроками БД id_pes в диапазоне.
    $db_used = array();
    $u = mysql_query("SELECT id_pes FROM players WHERE id_pes BETWEEN $LO AND $HI", $db);
    if ($u) while ($ur = mysql_fetch_row($u)) $db_used[intval($ur[0])] = true;
    // id_pes реестра в диапазоне.
    $ros = array();
    $rq = mysql_query("SELECT id_pes FROM pes_roster WHERE id_pes BETWEEN $LO AND $HI", $db);
    if ($rq) while ($rrow = mysql_fetch_row($rq)) $ros[intval($rrow[0])] = true;
    // Свободные = нет ни в реестре, ни у игроков.
    for ($s = $LO; $s <= $HI; $s++) {
        if (!isset($ros[$s]) && !isset($db_used[$s])) {
            $pool[] = array('id_pes'=>$s, 'kind'=>'free', 'name'=>'', 'rating'=>null, 'club'=>'', 'nat'=>'');
            $free_count++;
        }
    }
    // Слабые незаигранные (в реестре, не у игроков БД), по возрастанию рейтинга.
    $lim = max(120, $ndraft + 60);
    $wq = mysql_query("
        SELECT id_pes, name, nationality, club_team, ROUND($RATING_SQL/10) AS rating
        FROM pes_roster
        WHERE id_pes BETWEEN $LO AND $HI
          AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)
        ORDER BY $RATING_SQL ASC
        LIMIT $lim
    ", $db);
    if ($wq) while ($wr = mysql_fetch_assoc($wq)) {
        $pool[] = array('id_pes'=>intval($wr['id_pes']), 'kind'=>'weak', 'name'=>$wr['name'], 'rating'=>intval($wr['rating']), 'club'=>$wr['club_team'], 'nat'=>$wr['nationality']);
    }
    // всего слабых доступно (для счётчика)
    $wc = mysql_query("SELECT COUNT(*) c FROM pes_roster WHERE id_pes BETWEEN $LO AND $HI AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)", $db);
    if ($wc && ($row = mysql_fetch_assoc($wc))) $weak_total = intval($row['c']);
}

// Предложение: распределяем пул по драфтам по порядку (свободные раньше слабых).
$proposal = array();
$pi = 0;
foreach ($drafts as $d) {
    if ($pi < count($pool)) { $proposal[intval($d['id'])] = $pool[$pi]['id_pes']; $pi++; }
}

admin_page_start('Переселение драфтов', 'Драфты с id_pes ≥ 4800 → свободный слот 1500–4800 или замена слабого незаигранного.');
?>
<style>
.r-summary { display:flex; gap:10px; flex-wrap:wrap; margin:4px 0 14px; }
.r-badge { padding:9px 13px; border-radius:10px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.r-badge b { color:#b5ff3b; }
.r-badge.warn b { color:#ffb84d; }
.r-table { width:100%; border-collapse:collapse; font-size:13px; }
.r-table th, .r-table td { padding:8px 10px; text-align:left; border-bottom:1px solid rgba(255,255,255,0.05); vertical-align:middle; }
.r-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); }
.mono { font-family:var(--font-mono); }
.tsel { padding:5px 8px; border-radius:7px; background:rgba(0,0,0,0.3); border:1px solid rgba(255,255,255,0.12); color:var(--text-main); font-size:12px; max-width:340px; }
.apply-bar { position:sticky; bottom:0; padding:14px 0; background:linear-gradient(180deg,rgba(5,6,10,0),rgba(5,6,10,0.95) 35%); }
.muted2 { color:var(--text-muted); }
</style>

<section class="panel">
    <?php if ($apply_msg): ?>
        <div class="notice" style="margin-bottom:12px;border:1px solid rgba(86,220,155,.28);background:rgba(62,187,129,.12);color:#a0f0c8;padding:10px 14px;border-radius:10px;font-size:13px;"><?php echo admin_h($apply_msg); ?></div>
    <?php endif; ?>
    <?php if (!$roster_exists): ?>
        <div class="notice notice-error">Реестр <span class="mono">pes_roster</span> не найден.</div>
    <?php else: ?>
        <div class="r-summary">
            <div class="r-badge">Драфтов с id_pes ≥ 4800: <b><?php echo $ndraft; ?></b></div>
            <div class="r-badge">Свободных слотов 1500–4800: <b><?php echo $free_count; ?></b></div>
            <div class="r-badge warn">Слабых незаигранных доступно: <b><?php echo $weak_total; ?></b></div>
        </div>

        <?php if ($ndraft === 0): ?>
            <p class="muted2">Драфтов с id_pes ≥ 4800 нет.</p>
        <?php elseif (empty($pool)): ?>
            <p class="muted2">В диапазоне 1500–4800 нет ни свободных слотов, ни незанятых игроков реестра для замены.</p>
        <?php else: ?>
            <p class="muted2" style="font-size:12px;margin-top:-4px;">Предложение проставлено автоматически (свободные слоты раньше, затем самые слабые). Проверь и при желании поменяй цель. «Слабый» игрок будет заменён драфтом после синка.</p>
            <form method="post">
            <table class="r-table">
                <thead><tr><th>Драфт (БД)</th><th>Сейчас id_pes</th><th>Новый слот (цель)</th></tr></thead>
                <tbody>
                <?php foreach ($drafts as $d):
                    $pid = intval($d['id']);
                    $cur_prop = isset($proposal[$pid]) ? $proposal[$pid] : 0;
                ?>
                    <tr>
                        <td><a href="../player.php?id=<?php echo $pid; ?>" target="_blank" rel="noopener"><?php echo admin_h($d['name']); ?></a> <span class="muted2"><?php echo admin_h(pm5_display_position($d['position'])); ?></span></td>
                        <td class="mono"><?php echo intval($d['id_pes']); ?></td>
                        <td>
                            <select name="target[<?php echo $pid; ?>]" class="tsel">
                                <option value="">— не менять —</option>
                                <?php foreach ($pool as $opt):
                                    $oid = intval($opt['id_pes']);
                                    if ($opt['kind'] === 'free') {
                                        $lbl = $oid . ' · (свободно)';
                                    } else {
                                        $lbl = $oid . ' · ' . $opt['name'] . ' · рейт ' . intval($opt['rating']) . ($opt['club'] !== '' ? ' · ' . $opt['club'] : ($opt['nat'] !== '' ? ' · ' . $opt['nat'] : ''));
                                    }
                                ?>
                                    <option value="<?php echo $oid; ?>"<?php echo ($oid === intval($cur_prop)) ? ' selected' : ''; ?>><?php echo admin_h($lbl); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="apply-bar">
                <button class="btn btn-primary" type="submit" onclick="return confirm('Переселить драфты на выбранные слоты?');"><i class="fa-solid fa-arrows-turn-to-dots"></i> Переселить</button>
                <button class="btn" type="button" onclick="rClear()">Сбросить все в «не менять»</button>
            </div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>

<script>
function rClear(){ document.querySelectorAll('select.tsel').forEach(function(s){ s.value=''; }); }
</script>

<?php admin_page_end(); ?>
