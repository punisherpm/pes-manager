<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';
require_once '_pes_roster_fields.php';   // roster_nh, $ROSTER_POSITION_CODES

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Ручное исправление id_pes для тёзок: игрок БД сел на слот option-файла,
// занятый ДРУГИМ игроком с тем же именем. Сверяем players с ИСХОДНЫМ ids.csv
// (pes_roster уже затёрт синком), показываем пары и кандидатов, даём ввод id_pes.
// ─────────────────────────────────────────────────────────────────────────

$csv_path = __DIR__ . '/ids.csv';
$code_to_pos = array_flip($ROSTER_POSITION_CODES);

function homo_norm_name($n) {
    $n = trim((string)$n);
    $n = function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
    return preg_replace('/\s+/u', ' ', $n);
}
function homo_reg_to_text($raw, $code_to_pos, $codes) {
    $rp = strtoupper(trim(str_replace(' ', '', (string)$raw)));
    if (isset($codes[$rp])) return $rp;
    if (is_numeric($rp) && isset($code_to_pos[intval($rp)])) return $code_to_pos[intval($rp)];
    return '';
}

$message = '';
$message_type = '';

// ── Сохранение введённых id_pes ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['newid']) && is_array($_POST['newid'])) {
    $saved = 0; $bad = 0;
    mysql_query("START TRANSACTION", $db);
    foreach ($_POST['newid'] as $pid => $val) {
        $pid = intval($pid);
        $val = trim((string)$val);
        if ($val === '') continue;
        if (!ctype_digit($val) || intval($val) <= 0) { $bad++; continue; }
        $newid = intval($val);
        mysql_query("UPDATE players SET id_pes = $newid WHERE id = $pid", $db);
        if (mysql_affected_rows($db) >= 0) $saved++;
    }
    mysql_query("COMMIT", $db);
    $message = "Обновлён id_pes у $saved игроков." . ($bad > 0 ? " Пропущено некорректных: $bad." : '')
             . " Дальше: переимпортируй ids.csv в реестр и пересинхронизируй.";
    $message_type = 'success';
}

// ── Читаем исходный ids.csv ───────────────────────────────────────────────
$fatal = '';
$csv_by_id = array();   // id_pes => [name, nat, age, pos, club]
$by_name   = array();   // normname => list of [id_pes, name, nat, age, pos, club]
if (!file_exists($csv_path)) {
    $fatal = 'Не найден исходный ids.csv: ' . $csv_path . ' — положи его в admin/.';
} else {
    $fh = fopen($csv_path, 'r');
    $raw = fgetcsv($fh, 0, ',');
    $idx = array();
    foreach ($raw as $i => $h) $idx[roster_nh($h)] = $i;
    $need = array('ID','NAME','NATIONALITY','AGE','REGISTERED POSITION','CLUB TEAM');
    $miss = array();
    foreach ($need as $c) if (!isset($idx[$c])) $miss[] = $c;
    if (!empty($miss)) {
        $fatal = 'В ids.csv нет колонок: ' . implode(', ', $miss);
    } else {
        while (($d = fgetcsv($fh, 0, ',')) !== false) {
            if (!isset($d[$idx['ID']])) continue;
            $id = trim((string)$d[$idx['ID']]);
            if (!ctype_digit($id)) continue;
            $id = intval($id);
            $rec = array(
                'id_pes' => $id,
                'name'   => trim((string)$d[$idx['NAME']]),
                'nat'    => trim((string)$d[$idx['NATIONALITY']]),
                'age'    => intval($d[$idx['AGE']]),
                'pos'    => homo_reg_to_text($d[$idx['REGISTERED POSITION']], $code_to_pos, $ROSTER_POSITION_CODES),
                'club'   => trim((string)$d[$idx['CLUB TEAM']]),
            );
            $csv_by_id[$id] = $rec;
            $nn = homo_norm_name($rec['name']);
            if (!isset($by_name[$nn])) $by_name[$nn] = array();
            $by_name[$nn][] = $rec;
        }
    }
    fclose($fh);
}

// ── Находим коллизии среди игроков БД ─────────────────────────────────────
$collisions = array();
if ($fatal === '') {
    $q = mysql_query("
        SELECT p.id, p.name, p.position, p.nationality, p.age, p.id_pes, c.name AS club
        FROM players p LEFT JOIN clubs c ON c.id = p.club_id
        WHERE p.id_pes IS NOT NULL
        ORDER BY p.name
    ", $db);
    if ($q) {
        while ($p = mysql_fetch_assoc($q)) {
            $pes = intval($p['id_pes']);
            if (!isset($csv_by_id[$pes])) continue; // слот вне ids.csv (драфт 4896+) — не коллизия
            $slot = $csv_by_id[$pes];
            // кандидаты: строки ids.csv с тем же именем
            $cands = isset($by_name[homo_norm_name($p['name'])]) ? $by_name[homo_norm_name($p['name'])] : array();

            $natDiff = strcasecmp(trim($p['nationality']), $slot['nat']) !== 0;
            $ageDiff = abs(intval($p['age']) - $slot['age']) >= 3;

            // Признак по клубу: текущий слот по клубу не совпадает с клубом игрока БД,
            // а среди одноимённых есть слот с нужным клубом — туда игрок и должен сесть.
            // Ловит дубли тёзок одной нации/возраста (Froholdt, Vitinha, Trafford, Nypan).
            $dbclub = trim((string)$p['club']);
            $clubMismatch = false;
            if ($dbclub !== '' && strcasecmp(trim($slot['club']), $dbclub) !== 0) {
                foreach ($cands as $cc) {
                    if (intval($cc['id_pes']) != $pes && strcasecmp(trim($cc['club']), $dbclub) === 0) { $clubMismatch = true; break; }
                }
            }

            if (!$natDiff && !$ageDiff && !$clubMismatch) continue; // тот же игрок, верный слот
            $collisions[] = array('p' => $p, 'slot' => $slot, 'cands' => $cands);
        }
    }
}

admin_page_start('Тёзки: исправление id_pes', 'Игрок БД на чужом слоте option-файла — вручную проставь правильный id_pes.');
?>
<style>
.hm-card { border:1px solid var(--border-subtle); border-radius:12px; padding:14px; margin-bottom:12px; background:rgba(5,6,10,0.4); }
.hm-pair { display:flex; gap:14px; flex-wrap:wrap; }
.hm-box { flex:1; min-width:260px; padding:10px 12px; border-radius:10px; }
.hm-db { background:rgba(181,255,59,0.07); border:1px solid rgba(181,255,59,0.2); }
.hm-slot { background:rgba(255,107,107,0.07); border:1px solid rgba(255,107,107,0.22); }
.hm-box .ttl { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); margin-bottom:4px; }
.hm-box .nm { font-weight:700; font-size:14px; }
.hm-box .meta { font-size:12px; color:var(--text-muted); margin-top:3px; }
.hm-cands { margin-top:10px; }
.hm-cands table { width:100%; font-size:12px; }
.hm-cands td, .hm-cands th { padding:4px 8px; }
.hm-input { width:90px; text-align:center; font-family:var(--font-mono); font-weight:700; }
.mono { font-family:var(--font-mono); }
.pick { cursor:pointer; color:#b5ff3b; text-decoration:underline; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <?php if ($fatal !== ''): ?>
        <div class="notice notice-error"><?php echo admin_h($fatal); ?></div>
    <?php elseif (empty($collisions)): ?>
        <p class="muted">✅ Коллизий тёзок не найдено (по нации/возрасту).</p>
    <?php else: ?>
        <p class="muted" style="font-size:13px;">
            Найдено <b><?php echo count($collisions); ?></b>. Слева — игрок БД (ему нужен правильный <span class="mono">id_pes</span>),
            справа — кто сейчас на этом слоте в <span class="mono">ids.csv</span> (другой игрок). Ниже — кандидаты с такой же
            фамилией: впиши <span class="mono">id_pes</span> настоящего слота игрока (или свободный слот, если его нет в файле).
            Клик по кандидату подставит его id.
        </p>

        <form method="post">
            <input type="hidden" name="apply" value="1">
            <?php foreach ($collisions as $i => $col):
                $p = $col['p']; $slot = $col['slot']; $pid = intval($p['id']);
            ?>
            <div class="hm-card">
                <div class="hm-pair">
                    <div class="hm-box hm-db">
                        <div class="ttl">Игрок БД (player.id #<?php echo $pid; ?>, сейчас id_pes=<?php echo intval($p['id_pes']); ?>)</div>
                        <div class="nm"><?php echo admin_h($p['name']); ?></div>
                        <div class="meta"><?php echo admin_h($p['position']); ?> · <?php echo admin_h($p['club'] !== null ? $p['club'] : '—'); ?> · <?php echo admin_h($p['nationality']); ?> · <?php echo intval($p['age']); ?> лет</div>
                    </div>
                    <div class="hm-box hm-slot">
                        <div class="ttl">Сейчас на слоте id_pes=<?php echo intval($p['id_pes']); ?> в ids.csv (ДРУГОЙ)</div>
                        <div class="nm"><?php echo admin_h($slot['name']); ?></div>
                        <div class="meta"><?php echo admin_h($slot['pos']); ?> · <?php echo admin_h($slot['club'] !== '' ? $slot['club'] : '—'); ?> · <?php echo admin_h($slot['nat']); ?> · <?php echo intval($slot['age']); ?> лет</div>
                    </div>
                </div>

                <div class="hm-cands">
                    <div class="ttl" style="font-size:11px;color:var(--text-muted);text-transform:uppercase;margin-bottom:4px;">Кандидаты в ids.csv (та же фамилия)</div>
                    <table>
                        <thead><tr><th>id_pes</th><th>Имя</th><th>Позиция</th><th>Клуб</th><th>Нация</th><th>Возр.</th></tr></thead>
                        <tbody>
                        <?php foreach ($col['cands'] as $c): ?>
                            <tr>
                                <td><span class="pick" onclick="document.getElementById('ni<?php echo $pid; ?>').value=<?php echo intval($c['id_pes']); ?>;"><?php echo intval($c['id_pes']); ?></span></td>
                                <td><?php echo admin_h($c['name']); ?></td>
                                <td><?php echo admin_h($c['pos']); ?></td>
                                <td><?php echo admin_h($c['club'] !== '' ? $c['club'] : '—'); ?></td>
                                <td><?php echo admin_h($c['nat']); ?></td>
                                <td><?php echo intval($c['age']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div style="margin-top:10px;">
                    Правильный id_pes для <b><?php echo admin_h($p['name']); ?></b> (БД):
                    <input type="text" id="ni<?php echo $pid; ?>" name="newid[<?php echo $pid; ?>]" class="input hm-input" placeholder="id_pes" autocomplete="off">
                </div>
            </div>
            <?php endforeach; ?>

            <div style="position:sticky;bottom:0;padding:14px 0;background:linear-gradient(180deg,rgba(5,6,10,0),rgba(5,6,10,0.95) 35%);">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Сохранить id_pes</button>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
