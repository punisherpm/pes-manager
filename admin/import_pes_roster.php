<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';
require_once '_pes_roster_fields.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Импорт ПОЛНОГО ростера option-файла (ids.csv) в pes_roster — со всеми
// скиллами/позициями/стилями. disposable у существующих строк сохраняется.
// ─────────────────────────────────────────────────────────────────────────

function roster_esc($db, $v) { return mysql_real_escape_string((string)$v, $db); }
function roster_int_or_null($raw) {
    $raw = trim((string)$raw);
    if ($raw === '' || !is_numeric($raw)) return null;
    return intval(round(floatval($raw)));
}

$message = '';
$message_type = '';

// ── 1. Схема ──────────────────────────────────────────────────────────────
$schema_err = '';
$added_cols = roster_ensure_schema($db, $schema_err);
$fatal = ($schema_err !== '') ? ('Ошибка схемы pes_roster: ' . $schema_err) : '';

// ── 2. Загрузка CSV → upsert ──────────────────────────────────────────────
if ($fatal === '' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    $f = $_FILES['csv_file'];
    if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
        $message = 'Ошибка загрузки файла (код ' . (isset($f['error']) ? intval($f['error']) : -1) . ').';
        $message_type = 'error';
    } else {
        $fh = fopen($f['tmp_name'], 'r');
        if (!$fh) {
            $message = 'Не удалось открыть файл.'; $message_type = 'error';
        } else {
            $raw = fgetcsv($fh, 0, ',');
            if ($raw === false) {
                fclose($fh); $message = 'Пустой CSV.'; $message_type = 'error';
            } else {
                $idx = array();
                foreach ($raw as $i => $h) $idx[roster_nh($h)] = $i;

                $miss = array();
                foreach (array('ID', 'NAME') as $c) if (!isset($idx[$c])) $miss[] = $c;

                if (!empty($miss)) {
                    fclose($fh);
                    $message = 'В CSV нет колонок: ' . implode(', ', $miss);
                    $message_type = 'error';
                } else {
                    // Индексы аптитюд-колонок (GK 0, CWP 2, ...) и код->текст позиции.
                    $apt_idx = array();
                    foreach ($ROSTER_POSITION_CODES as $pos => $code) {
                        $hkey = $pos . ' ' . $code;
                        if (isset($idx[$hkey])) $apt_idx[$pos] = $idx[$hkey];
                    }
                    $code_to_pos = array_flip($ROSTER_POSITION_CODES);
                    $idx_reg = isset($idx['REGISTERED POSITION']) ? $idx['REGISTERED POSITION'] : null;

                    // Список колонок для upsert (data-колонки, без disposable/linked).
                    $data_cols = array_merge(
                        array('name','nationality','club_team','foot_side','pitch_side','injury','position','positions_all'),
                        array_keys($ROSTER_INT_COLS)
                    );

                    $ins = 0; $upd = 0; $bad = 0; $total = 0; $err = '';
                    $wipe = !empty($_POST['wipe']);
                    mysql_query("START TRANSACTION", $db);

                    // Полная перезапись: стираем старый реестр (включая осиротевшие
                    // строки драфтов), затем заливаем заново только из ids.csv.
                    $wiped = 0;
                    if ($wipe) {
                        mysql_query("DELETE FROM pes_roster", $db);
                        $wiped = mysql_affected_rows($db);
                    }

                    while (($d = fgetcsv($fh, 0, ',')) !== false) {
                        if (count($d) <= $idx['ID']) { $bad++; continue; }
                        $idr = trim((string)$d[$idx['ID']]);
                        if (!ctype_digit($idr)) { $bad++; continue; }
                        $pes = intval($idr);
                        if ($pes <= 0) { $bad++; continue; }
                        $name = trim((string)$d[$idx['NAME']]);
                        if ($name === '') { $bad++; continue; }

                        // строковые
                        $vals = array();
                        foreach ($ROSTER_STR_COLS as $col => $hdr) {
                            $v = (isset($idx[$hdr]) && isset($d[$idx[$hdr]])) ? trim((string)$d[$idx[$hdr]]) : '';
                            $vals[$col] = ($v === '') ? 'NULL' : "'" . roster_esc($db, $v) . "'";
                        }
                        // числовые
                        foreach ($ROSTER_INT_COLS as $col => $hdr) {
                            $iv = (isset($idx[$hdr]) && isset($d[$idx[$hdr]])) ? roster_int_or_null($d[$idx[$hdr]]) : null;
                            $vals[$col] = ($iv === null) ? 'NULL' : intval($iv);
                        }

                        // позиции
                        $positions_all = array();
                        foreach ($apt_idx as $pos => $ci) {
                            if (isset($d[$ci]) && intval($d[$ci]) > 0) $positions_all[] = $pos;
                        }
                        $position = null;
                        if ($idx_reg !== null && isset($d[$idx_reg])) {
                            $rp = strtoupper(trim(str_replace(' ', '', (string)$d[$idx_reg])));
                            if (isset($ROSTER_POSITION_CODES[$rp])) $position = $rp;
                            elseif (is_numeric($rp) && isset($code_to_pos[intval($rp)])) $position = $code_to_pos[intval($rp)];
                        }
                        if ($position !== null && !in_array($position, $positions_all, true)) $positions_all[] = $position;
                        $pa = implode(',', $positions_all);

                        $vals['position'] = ($position === null) ? 'NULL' : "'" . roster_esc($db, $position) . "'";
                        $vals['positions_all'] = ($pa === '') ? 'NULL' : "'" . roster_esc($db, $pa) . "'";

                        // сборка INSERT ... ON DUPLICATE KEY UPDATE
                        $cols_sql = array('`id_pes`');
                        $vals_sql = array($pes);
                        foreach ($data_cols as $col) {
                            $cols_sql[] = "`$col`";
                            $vals_sql[] = $vals[$col];
                        }
                        $cols_sql[] = '`source`';  $vals_sql[] = "'roster'";
                        $cols_sql[] = '`updated_at`'; $vals_sql[] = 'NOW()';

                        $upd_sql = array();
                        foreach ($data_cols as $col) $upd_sql[] = "`$col` = VALUES(`$col`)";
                        $upd_sql[] = "`source` = 'roster'";
                        $upd_sql[] = "`updated_at` = NOW()";

                        $q = "INSERT INTO pes_roster (" . implode(',', $cols_sql) . ") VALUES (" . implode(',', $vals_sql) . ") "
                           . "ON DUPLICATE KEY UPDATE " . implode(', ', $upd_sql);
                        if (!mysql_query($q, $db)) { $err = mysql_error($db); break; }
                        $aff = mysql_affected_rows($db);
                        if ($aff === 1) $ins++; else $upd++;
                        $total++;
                    }
                    fclose($fh);

                    if ($err !== '') {
                        mysql_query("ROLLBACK", $db);
                        $message = 'Импорт прерван, изменения откатаны: ' . $err;
                        $message_type = 'error';
                    } else {
                        mysql_query("UPDATE pes_roster SET linked_player_id = NULL", $db);
                        mysql_query("UPDATE pes_roster r JOIN players p ON p.id_pes = r.id_pes AND p.name = r.name SET r.linked_player_id = p.id", $db);
                        mysql_query("COMMIT", $db);
                        $message = ($wipe ? "Реестр стёрт ($wiped строк) и залит заново. " : "Реестр обновлён (полный). ")
                                 . "Строк: $total · добавлено: $ins · обновлено: $upd · пропущено: $bad.";
                        $message_type = 'success';
                    }
                }
            }
        }
    }
}

// ── Статистика ────────────────────────────────────────────────────────────
$st = array('total'=>0,'disposable'=>0,'linked'=>0,'occ_base'=>0,'with_attrs'=>0);
if ($fatal === '') {
    $r = mysql_query("SELECT COUNT(*) c, SUM(disposable=1) d, SUM(linked_player_id IS NOT NULL) l, SUM(attack IS NOT NULL) a FROM pes_roster", $db);
    if ($r && ($row = mysql_fetch_assoc($r))) {
        $st['total'] = intval($row['c']); $st['disposable'] = intval($row['d']);
        $st['linked'] = intval($row['l']); $st['with_attrs'] = intval($row['a']);
    }
    $r2 = mysql_query("SELECT COUNT(*) c FROM pes_roster WHERE disposable = 0 AND id_pes BETWEEN 1 AND 4999", $db);
    if ($r2 && ($row = mysql_fetch_assoc($r2))) $st['occ_base'] = intval($row['c']);
}
$free_base_est = 4999 - $st['occ_base'];

admin_page_start('Реестр PES (ростер)', 'Полное зеркало option-файла (со скиллами) — карта слотов и источник для обратного экспорта.');
?>
<style>
.r-summary { display:flex; gap:10px; flex-wrap:wrap; margin:4px 0 16px; }
.r-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.r-badge b { display:block; font-size:18px; margin-top:2px; }
.r-badge.ok b   { color:#9cff7a; }
.r-badge.warn b { color:#ffb84d; }
.mono { font-family:var(--font-mono); }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <?php if (!empty($added_cols)): ?>
        <div class="notice notice-info">Доращены колонки реестра: <span class="mono"><?php echo admin_h(implode(', ', $added_cols)); ?></span></div>
    <?php endif; ?>

    <?php if ($fatal !== ''): ?>
        <div class="notice notice-error"><?php echo admin_h($fatal); ?></div>
    <?php else: ?>

        <div class="r-summary">
            <div class="r-badge">Всего в реестре<b><?php echo $st['total']; ?></b></div>
            <div class="r-badge">Со скиллами<b><?php echo $st['with_attrs']; ?></b></div>
            <div class="r-badge">Связано с БД<b><?php echo $st['linked']; ?></b></div>
            <div class="r-badge warn">Можно затереть<b><?php echo $st['disposable']; ?></b></div>
            <div class="r-badge ok">Свободно базовых ~<b><?php echo $free_base_est; ?></b></div>
        </div>

        <h4 style="margin-top:14px;">Загрузить полный ростер (ids.csv)</h4>
        <form method="post" enctype="multipart/form-data" style="margin:6px 0 4px;">
            <input type="file" name="csv_file" accept=".csv,text/csv" required
                   style="display:inline-block; width:auto; margin-right:8px;">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-database"></i> Импортировать в реестр</button>
            <label style="display:block; margin-top:10px; font-size:12.5px; color:rgba(255,184,77,.95);">
                <input type="checkbox" name="wipe" value="1">
                Полностью стереть старый реестр перед заливкой (удалит и осиротевшие слоты драфтов)
            </label>
        </form>
        <p class="muted" style="font-size:12px;">
            Полный экспорт из PESFan Editor (галка «Column Headings»). Заливаются <b>все</b> поля: позиции, скиллы, стили, номера.
            Без галки «стереть» повторный импорт обновляет данные и <b>сохраняет</b> отметки disposable.
            С галкой — реестр очищается и заполняется только из ids.csv (надёжно убирает старые/осиротевшие строки), затем сделай синк из БД.
            Поштучные аптитюды позиций (бинарные 0/1) хранятся как <span class="mono">positions_all</span>.
        </p>

        <p class="muted" style="font-size:12px;margin-top:14px;">
            Дальше: синхронизация <span class="mono">players → pes_roster</span> (обновить своих + добавить драфтов),
            затем экспорт реестра в CSV формата ids.csv.
        </p>

    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
