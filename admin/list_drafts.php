<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// Нормализация имени для матчинга: транслит в ASCII, нижний регистр, без пунктуации.
function dnorm($n) {
    $n = trim((string)$n);
    if ($n !== '' && function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $n);
        if ($t !== false) $n = $t;
    }
    $n = strtolower($n);
    $n = preg_replace('/[^a-z0-9 ]+/', ' ', $n);
    $n = preg_replace('/\s+/', ' ', $n);
    return trim($n);
}
function dtokens($norm) {
    if ($norm === '') return array();
    return array_values(array_filter(explode(' ', $norm), 'strlen'));
}

// Есть ли реестр.
$roster_exists = false;
$rr = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
if ($rr && mysql_num_rows($rr) > 0) $roster_exists = true;

// ── Применение: переименование драфтов + привязка id_pes к слоту реестра ───
$apply_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['newpes']) || isset($_POST['dname']))) {
    $done = 0; $skip = 0; $renamed = 0; $errs = array();
    $DRAFT_IN = "id IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')";
    mysql_query("START TRANSACTION", $db);

    // Переименование (только драфтовых).
    if (isset($_POST['dname']) && is_array($_POST['dname'])) {
        foreach ($_POST['dname'] as $pid => $nm) {
            $pid = intval($pid); $nm = trim((string)$nm);
            if ($pid <= 0 || $nm === '') continue;
            $nm_e = mysql_real_escape_string($nm, $db);
            mysql_query("UPDATE players SET name = '$nm_e' WHERE id = $pid AND $DRAFT_IN", $db);
            if (mysql_affected_rows($db) > 0) $renamed++;
        }
    }

    // Привязка id_pes к выбранному слоту.
    if ($roster_exists && isset($_POST['newpes']) && is_array($_POST['newpes']))
    foreach ($_POST['newpes'] as $pid => $np) {
        $pid = intval($pid); $np = intval($np);
        if ($pid <= 0 || $np <= 0) continue;                         // «не менять»
        if ($np < 1 || $np > 4895) { $skip++; $errs[] = "#$pid: слот $np вне 1..4895"; continue; }
        $cr = mysql_query("SELECT 1 FROM pes_roster WHERE id_pes = $np LIMIT 1", $db);
        if (!$cr || mysql_num_rows($cr) === 0) { $skip++; $errs[] = "#$pid: слота $np нет в реестре"; continue; }
        // Слот уже занят другим игроком в БД?
        $cf = mysql_query("SELECT id, name FROM players WHERE id_pes = $np AND id <> $pid LIMIT 1", $db);
        if ($cf && mysql_num_rows($cf) > 0) { $c = mysql_fetch_assoc($cf); $skip++; $errs[] = "#$pid: слот $np уже у " . $c['name'] . " (#" . intval($c['id']) . ")"; continue; }
        // Старый id_pes
        $old = 0; $oq = mysql_query("SELECT id_pes FROM players WHERE id = $pid LIMIT 1", $db);
        if ($oq && mysql_num_rows($oq) > 0) { $orow = mysql_fetch_assoc($oq); $old = intval($orow['id_pes']); }
        mysql_query("UPDATE players SET id_pes = $np WHERE id = $pid", $db);
        // Чистим осиротевшую строку реестра на старом слоте (только db-строки без игрока).
        if ($old > 0 && $old != $np) {
            mysql_query("DELETE FROM pes_roster WHERE id_pes = $old AND source = 'db' AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)", $db);
        }
        $done++;
    }
    mysql_query("COMMIT", $db);
    $apply_msg = "Переименовано: $renamed · привязано id_pes: $done." . ($skip > 0 ? " Пропущено привязок: $skip." : '') . ($done > 0 ? ' Не забудь синк реестра из БД для обновления данных слота.' : '');
    if (!empty($errs)) $apply_msg .= ' ⚠ ' . implode('; ', array_slice($errs, 0, 8));
}

// ── Драфтовые игроки ──────────────────────────────────────────────────────
$rows = array();
$q = mysql_query("
    SELECT p.id, p.name, p.id_pes, p.position, c.name AS club
    FROM players p
    JOIN (SELECT DISTINCT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%') d
      ON d.player_id = p.id
    LEFT JOIN clubs c ON c.id = p.club_id
    ORDER BY p.name ASC
", $db);
if ($q) while ($r = mysql_fetch_assoc($q)) $rows[] = $r;

// ── Реестр (исходные слоты 1..4895) + индекс по фамилии и полному имени ────
$roster = array();        // idx => [id_pes, name, nat, club, norm, tokens]
$by_surname = array();    // surname => [idx,...]
$by_fullnorm = array();   // norm => [idx,...]
if ($roster_exists) {
    $q2 = mysql_query("SELECT id_pes, name, nationality, club_team FROM pes_roster WHERE id_pes BETWEEN 1 AND 4895", $db);
    if ($q2) {
        while ($rw = mysql_fetch_assoc($q2)) {
            $norm = dnorm($rw['name']);
            $tok  = dtokens($norm);
            if ($norm === '') continue;
            $i = count($roster);
            $roster[$i] = array(
                'id_pes' => intval($rw['id_pes']),
                'name'   => $rw['name'],
                'nat'    => $rw['nationality'],
                'club'   => $rw['club_team'],
                'tokens' => $tok,
            );
            $sur = end($tok);
            if ($sur !== false) { if (!isset($by_surname[$sur])) $by_surname[$sur] = array(); $by_surname[$sur][] = $i; }
            if (!isset($by_fullnorm[$norm])) $by_fullnorm[$norm] = array();
            $by_fullnorm[$norm][] = $i;
        }
    }
}

// Кандидаты в реестре для драфтового игрока.
function find_roster_matches($name, $self_idpes, $roster, $by_surname, $by_fullnorm) {
    $norm = dnorm($name);
    $tok  = dtokens($norm);
    if (empty($tok)) return array();
    $sur  = end($tok);
    $seen = array();
    $out  = array(); // [id_pes, name, nat, club, strength]

    $add = function($idx, $strength) use (&$seen, &$out, $roster, $self_idpes) {
        $rec = $roster[$idx];
        if (intval($rec['id_pes']) === intval($self_idpes)) return;
        if (isset($seen[$rec['id_pes']])) { if ($strength > $seen[$rec['id_pes']]) $seen[$rec['id_pes']] = $strength; return; }
        $seen[$rec['id_pes']] = $strength;
        $out[$rec['id_pes']] = array('id_pes'=>$rec['id_pes'],'name'=>$rec['name'],'nat'=>$rec['nat'],'club'=>$rec['club'],'strength'=>$strength);
    };

    // Точное совпадение полного имени.
    if (isset($by_fullnorm[$norm])) foreach ($by_fullnorm[$norm] as $idx) $add($idx, 3);
    // Совпадение по фамилии (последнее слово). Сила 2, если один набор слов — подмножество другого.
    if (isset($by_surname[$sur])) foreach ($by_surname[$sur] as $idx) {
        $rt = $roster[$idx]['tokens'];
        $subset = (count(array_diff($tok, $rt)) === 0) || (count(array_diff($rt, $tok)) === 0);
        $add($idx, $subset ? 2 : 1);
    }
    // обновим strength у seen в out
    foreach ($out as $k => $v) $out[$k]['strength'] = $seen[$k];
    usort($out, function($a,$b){ return $b['strength'] - $a['strength']; });
    return $out;
}

// Считаем совпадения для каждого драфта.
$with_matches = 0;
foreach ($rows as &$r) {
    $r['matches'] = $roster_exists ? find_roster_matches($r['name'], $r['id_pes'], $roster, $by_surname, $by_fullnorm) : array();
    if (!empty($r['matches'])) $with_matches++;
}
unset($r);

admin_page_start('Драфты', 'Драфтовые игроки, их id_pes и похожие игроки в реестре.');
?>
<style>
.d-summary { display:flex; gap:10px; flex-wrap:wrap; margin:4px 0 14px; }
.d-badge { padding:9px 13px; border-radius:10px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.d-badge b { color:#b5ff3b; }
.d-badge.warn b { color:#ffb84d; }
.d-table { width:100%; border-collapse:collapse; font-size:13px; }
.d-table th, .d-table td { padding:8px 10px; text-align:left; border-bottom:1px solid rgba(255,255,255,0.05); vertical-align:top; }
.d-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); }
.mono { font-family:var(--font-mono); }
.idpes { font-family:var(--font-mono); font-weight:700; color:#b5ff3b; }
.idpes.none { color:#ffb84d; }
.flt { width:100%; max-width:320px; padding:9px 12px; margin:0 10px 12px 0; border-radius:8px; background:rgba(0,0,0,0.3); border:1px solid rgba(255,255,255,0.1); color:var(--text-main); font-size:13px; }
tr:hover td { background:rgba(255,255,255,0.02); }
tr.hasmatch td { background:rgba(255,184,77,0.05); }
.cand { display:inline-block; margin:2px 4px 2px 0; padding:2px 8px; border-radius:999px; font-size:11.5px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.25); }
.cand .ip { font-family:var(--font-mono); font-weight:700; }
.cand.s3 { border-color:rgba(255,107,107,0.4); background:rgba(255,107,107,0.08); }
.cand.s2 { border-color:rgba(255,184,77,0.4); background:rgba(255,184,77,0.08); }
.cand .ip { color:#9cc2ff; }
.muted2 { color:var(--text-muted); }
.psel { padding:5px 8px; border-radius:7px; background:rgba(0,0,0,0.3); border:1px solid rgba(255,255,255,0.12); color:var(--text-main); font-size:12px; max-width:220px; }
.nedit { padding:5px 8px; border-radius:7px; background:rgba(0,0,0,0.3); border:1px solid rgba(255,255,255,0.12); color:var(--text-main); font-size:13px; width:160px; }
.nedit:focus { outline:none; border-color:rgba(181,255,59,0.5); }
.apply-bar { position:sticky; bottom:0; padding:14px 0; background:linear-gradient(180deg,rgba(5,6,10,0),rgba(5,6,10,0.95) 35%); }
</style>

<section class="panel">
    <div class="d-summary">
        <div class="d-badge">Всего драфтовых: <b><?php echo count($rows); ?></b></div>
        <div class="d-badge warn">С совпадениями в реестре: <b><?php echo $with_matches; ?></b></div>
    </div>
    <?php if (!$roster_exists): ?>
        <div class="notice notice-info" style="margin-bottom:12px;">Реестр <span class="mono">pes_roster</span> не найден — поиск совпадений недоступен.</div>
    <?php endif; ?>
    <?php if ($apply_msg): ?>
        <div class="notice notice-success" style="margin-bottom:12px;border:1px solid rgba(86,220,155,.28);background:rgba(62,187,129,.12);color:#a0f0c8;padding:10px 14px;border-radius:10px;font-size:13px;"><?php echo admin_h($apply_msg); ?></div>
    <?php endif; ?>

    <?php if (empty($rows)): ?>
        <p class="muted">Драфтовых игроков нет.</p>
    <?php else: ?>
        <div>
            <input id="dflt" class="flt" type="text" placeholder="Фильтр по имени / клубу…" oninput="dFilter()">
            <label style="font-size:12px;color:var(--text-muted);"><input type="checkbox" id="onlym" onchange="dFilter()"> только с совпадениями</label>
        </div>
        <form method="post" id="dform">
        <table class="d-table" id="dtbl">
            <thead>
                <tr><th>player.id</th><th>Игрок (БД)</th><th>Позиция</th><th>Клуб</th><th>id_pes</th><th>Похожие в реестре (id · имя · нация)</th><th>Скопировать id_pes</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
                $pid = intval($r['id']);
                $has = ($r['id_pes'] !== null && intval($r['id_pes']) > 0);
                $hasm = !empty($r['matches']);
            ?>
                <tr class="<?php echo $hasm ? 'hasmatch' : ''; ?>" data-m="<?php echo $hasm ? '1' : '0'; ?>">
                    <td class="mono">#<?php echo $pid; ?></td>
                    <td style="white-space:nowrap;">
                        <input class="nedit" type="text" name="dname[<?php echo $pid; ?>]" value="<?php echo admin_h($r['name']); ?>" maxlength="32" autocomplete="off">
                        <a href="../player.php?id=<?php echo $pid; ?>" target="_blank" rel="noopener" title="Открыть карточку" style="margin-left:4px;"><i class="fa-solid fa-up-right-from-square" style="font-size:11px;"></i></a>
                    </td>
                    <td class="muted2"><?php echo admin_h($r['position']); ?></td>
                    <td class="muted2"><?php echo admin_h($r['club'] !== null ? $r['club'] : '—'); ?></td>
                    <td class="idpes<?php echo $has ? '' : ' none'; ?>"><?php echo $has ? intval($r['id_pes']) : '— нет'; ?></td>
                    <td>
                        <?php if (empty($r['matches'])): ?>
                            <span class="muted2">—</span>
                        <?php else: foreach (array_slice($r['matches'], 0, 8) as $m): ?>
                            <span class="cand s<?php echo intval($m['strength']); ?>" title="<?php echo admin_h($m['club'] !== null ? $m['club'] : ''); ?>">
                                <span class="ip"><?php echo intval($m['id_pes']); ?></span> · <?php echo admin_h($m['name']); ?><?php if ($m['nat']): ?> · <span class="muted2"><?php echo admin_h($m['nat']); ?></span><?php endif; ?>
                            </span>
                        <?php endforeach; if (count($r['matches']) > 8): ?><span class="muted2">+<?php echo count($r['matches']) - 8; ?></span><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($r['matches'])): ?>
                        <select name="newpes[<?php echo $pid; ?>]" class="psel">
                            <option value="">— не менять —</option>
                            <?php foreach ($r['matches'] as $m): ?>
                            <option value="<?php echo intval($m['id_pes']); ?>"><?php echo intval($m['id_pes']); ?> · <?php echo admin_h($m['name']); ?><?php echo $m['nat'] ? ' (' . admin_h($m['nat']) . ')' : ''; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?><span class="muted2">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="apply-bar"><button class="btn btn-primary" type="submit" onclick="return confirm('Сохранить изменения (имена драфтов + выбранные привязки id_pes)?');"><i class="fa-solid fa-floppy-disk"></i> Сохранить изменения</button></div>
        </form>
        <p class="muted2" style="font-size:11.5px;margin-top:10px;">
            Цвет совпадения: <span class="cand s3">красное</span> — точное имя · <span class="cand s2">оранжевое</span> — фамилия + одно имя ⊂ другого · серое — только фамилия.
        </p>
    <?php endif; ?>
</section>

<script>
function dFilter() {
    var q = (document.getElementById('dflt').value || '').toLowerCase().trim();
    var onlym = document.getElementById('onlym').checked;
    document.querySelectorAll('#dtbl tbody tr').forEach(function(tr) {
        var txt = tr.textContent.toLowerCase();
        var inp = tr.querySelector('input.nedit');
        if (inp) txt += ' ' + inp.value.toLowerCase();
        var okText = (q === '' || txt.indexOf(q) !== -1);
        var okM = (!onlym || tr.getAttribute('data-m') === '1');
        tr.style.display = (okText && okM) ? '' : 'none';
    });
}
</script>

<?php admin_page_end(); ?>
