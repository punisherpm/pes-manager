<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Импорт ТОЛЬКО недостающих полей PES (стили + номера) из admin/ids.csv.
// Ключ сопоставления — id_pes (= колонка ID в CSV, см. import_pes_ids.php).
// Остальные поля игрока НЕ трогаются. Все спорные ситуации показываются в UI.
// ─────────────────────────────────────────────────────────────────────────

// CSV выбирает сам админ (загрузка с компа). Между шагами «анализ» и «применить»
// файл хранится во временной папке сервера, ключ — токен в скрытом поле формы.

// db_col => нормализованный заголовок в CSV
$field_map = array(
    'dribble_style'       => 'DRIBBLE STYLE',
    'free_kick_style'     => 'FREE KICK STYLE',
    'pk_style'            => 'PK STYLE',
    'drop_kick_style'     => 'DROP KICK STYLE',
    'international_number' => 'INTERNATIONAL NUMBER',
    'classic_number'      => 'CLASSIC NUMBER',
);

// Определения колонок для само-миграции (если их ещё нет в таблице).
$column_ddl = array(
    'dribble_style'       => 'TINYINT UNSIGNED NULL DEFAULT NULL',
    'free_kick_style'     => 'TINYINT UNSIGNED NULL DEFAULT NULL',
    'pk_style'            => 'TINYINT UNSIGNED NULL DEFAULT NULL',
    'drop_kick_style'     => 'TINYINT UNSIGNED NULL DEFAULT NULL',
    'international_number' => 'TINYINT UNSIGNED NULL DEFAULT NULL',
    'classic_number'      => 'TINYINT UNSIGNED NULL DEFAULT NULL',
);

$message = '';
$message_type = '';
$fatal = '';

// ── Хелперы ───────────────────────────────────────────────────────────────
function ips_normalize_header($h) {
    $h = trim((string)$h);
    $h = str_replace("\xEF\xBB\xBF", '', $h);  // BOM
    $h = str_replace(array("\r", "\n"), '', $h);
    $h = preg_replace('/\s+/u', ' ', $h);
    return strtoupper($h);
}

// Целое >= 0 или NULL. Нечисловое (например пусто) -> NULL.
function ips_int_or_null($raw, &$warn) {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    if (ctype_digit($raw)) {
        $v = intval($raw);
        if ($v > 255) { $warn = true; return 255; } // TINYINT UNSIGNED предел
        return $v;
    }
    $warn = true;
    return null;
}

function ips_sql_val($v) {
    return ($v === null) ? 'NULL' : intval($v);
}

// ── Временный файл загруженного CSV (между шагами анализ → применить) ──────
// PHP 5.x (mysql_*), поэтому без random_bytes — токен через md5(uniqid()).
function ips_make_token() {
    return md5(uniqid((string)mt_rand(), true));
}
function ips_valid_token($t) {
    return is_string($t) && preg_match('/^[a-f0-9]{16,64}$/', $t);
}
function ips_tmp_path($token) {
    // Только проверенный токен; имя жёстко формируется здесь — обхода каталога нет.
    return rtrim(sys_get_temp_dir(), "/\\") . DIRECTORY_SEPARATOR . 'pes_styles_' . $token . '.csv';
}

// Гарантируем наличие колонок. Возвращает список реально созданных.
function ips_ensure_columns($db, $column_ddl, &$err) {
    $existing = array();
    $res = mysql_query("SHOW COLUMNS FROM players", $db);
    if (!$res) { $err = 'SHOW COLUMNS FROM players: ' . mysql_error($db); return array(); }
    while ($r = mysql_fetch_assoc($res)) {
        $existing[$r['Field']] = true;
    }
    $created = array();
    foreach ($column_ddl as $col => $ddl) {
        if (isset($existing[$col])) continue;
        $ok = mysql_query("ALTER TABLE players ADD COLUMN `$col` $ddl", $db);
        if (!$ok) { $err = "ALTER ADD `$col`: " . mysql_error($db); return $created; }
        $created[] = $col;
    }
    return $created;
}

function ips_norm_name($n) {
    $n = trim((string)$n);
    $n = function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
    return preg_replace('/\s+/u', ' ', $n);
}

// Парсинг CSV + сопоставление по id_pes С ОБЯЗАТЕЛЬНОЙ сверкой имени:
// id_pes задрафченных игроков назначается случайно (pm5_generate_unique_id_pes)
// и может совпасть с чужой строкой CSV, поэтому одного id_pes недостаточно.
function ips_analyze($csv_path, $db, $field_map) {
    $out = array(
        'to_update'     => array(), // [player_id, pes_id, name, values=>[col=>val]]
        'unmatched'     => array(), // строка CSV без своего игрока: [pes_id, name, occupied_by]
        'ambiguous'     => array(), // несколько игроков id_pes+имя: [pes_id, name, ids[]]
        'db_missing'    => array(), // игрок в БД без своей строки CSV: [id, name, id_pes, reason]
        'value_warns'   => 0,
        'invalid_rows'  => 0,
        'name_mismatch' => 0,       // строк CSV, где слот занят игроком с другим именем
        'csv_rows'      => 0,
        'error'         => '',
    );

    if (!file_exists($csv_path)) { $out['error'] = 'Файл ids.csv не найден: ' . $csv_path; return $out; }
    $fh = fopen($csv_path, 'r');
    if (!$fh) { $out['error'] = 'Не удалось открыть ids.csv'; return $out; }

    $raw_header = fgetcsv($fh, 0, ',');
    if ($raw_header === false) { fclose($fh); $out['error'] = 'Пустой CSV'; return $out; }

    // Индексы колонок по нормализованным заголовкам
    $idx = array();
    foreach ($raw_header as $i => $h) {
        $idx[ips_normalize_header($h)] = $i;
    }
    if (!isset($idx['ID'])) { fclose($fh); $out['error'] = 'В CSV нет колонки ID'; return $out; }
    $idx_id   = $idx['ID'];
    $idx_name = isset($idx['NAME']) ? $idx['NAME'] : (isset($idx['PLAYER NAME']) ? $idx['PLAYER NAME'] : null);

    $missing_cols = array();
    foreach ($field_map as $col => $hdr) {
        if (!isset($idx[$hdr])) $missing_cols[] = $hdr;
    }
    if (!empty($missing_cols)) {
        fclose($fh);
        $out['error'] = 'В CSV отсутствуют ожидаемые колонки: ' . implode(', ', $missing_cols);
        return $out;
    }

    // Игроки БД: карта id_pes -> [игроки] (+ нормализованное имя), и полный список.
    $by_pes = array();
    $all_players = array();
    $pres = mysql_query("SELECT id, name, id_pes FROM players", $db);
    if (!$pres) { fclose($fh); $out['error'] = 'SELECT players: ' . mysql_error($db); return $out; }
    while ($pr = mysql_fetch_assoc($pres)) {
        $pr['_norm'] = ips_norm_name($pr['name']);
        $all_players[] = $pr;
        if ($pr['id_pes'] !== null && $pr['id_pes'] !== '') {
            $pes = intval($pr['id_pes']);
            if (!isset($by_pes[$pes])) $by_pes[$pes] = array();
            $by_pes[$pes][] = $pr;
        }
    }

    // pes_id -> имя из CSV (нормализованное для сверки, оригинал для показа).
    $csv_name_by_id = array();
    $csv_orig_by_id = array();

    while (($data = fgetcsv($fh, 0, ',')) !== false) {
        if (count($data) <= $idx_id) { $out['invalid_rows']++; continue; }
        $id_raw = trim((string)$data[$idx_id]);
        if (!ctype_digit($id_raw)) { $out['invalid_rows']++; continue; }
        $pes_id = intval($id_raw);
        if ($pes_id <= 0) { $out['invalid_rows']++; continue; }
        $out['csv_rows']++;

        $name = isset($data[$idx_name]) ? trim((string)$data[$idx_name]) : '';
        $name_norm = ips_norm_name($name);
        $csv_name_by_id[$pes_id] = $name_norm;
        $csv_orig_by_id[$pes_id] = $name;

        // Значения 6 полей
        $values = array();
        foreach ($field_map as $col => $hdr) {
            $cell = isset($data[$idx[$hdr]]) ? $data[$idx[$hdr]] : '';
            $warn = false;
            $values[$col] = ips_int_or_null($cell, $warn);
            if ($warn) $out['value_warns']++;
        }

        // Кандидаты в БД с таким id_pes, среди них — совпадающие по ИМЕНИ.
        $cands = isset($by_pes[$pes_id]) ? $by_pes[$pes_id] : array();
        $name_matches = array();
        foreach ($cands as $c) {
            if ($c['_norm'] === $name_norm) $name_matches[] = $c;
        }

        if (count($name_matches) === 1) {
            $player = $name_matches[0];
            $out['to_update'][] = array(
                'player_id' => intval($player['id']),
                'pes_id'    => $pes_id,
                'name'      => $player['name'],
                'values'    => $values,
            );
        } elseif (count($name_matches) > 1) {
            $ids = array();
            foreach ($name_matches as $c) $ids[] = intval($c['id']);
            $out['ambiguous'][] = array('pes_id' => $pes_id, 'name' => $name, 'ids' => $ids);
        } else {
            // По имени не совпал никто. Если слот занят другим игроком — это
            // коллизия случайного id_pes (на слоте сидит задрафченный игрок).
            $occupied_by = '';
            if (!empty($cands)) {
                $names = array();
                foreach ($cands as $c) $names[] = $c['name'] . ' (#' . intval($c['id']) . ')';
                $occupied_by = implode(', ', $names);
                $out['name_mismatch']++;
            }
            $out['unmatched'][] = array('pes_id' => $pes_id, 'name' => $name, 'occupied_by' => $occupied_by);
        }
    }
    fclose($fh);

    // Игроки в БД без СВОЕЙ строки в CSV: нет id_pes, либо строки с таким id нет,
    // либо строка CSV с этим id описывает другого игрока (имя не совпадает).
    foreach ($all_players as $pr) {
        $has_pes = ($pr['id_pes'] !== null && $pr['id_pes'] !== '');
        $pes = $has_pes ? intval($pr['id_pes']) : 0;
        $reason = '';
        if (!$has_pes) {
            $reason = 'нет id_pes';
        } elseif (!isset($csv_name_by_id[$pes])) {
            $reason = 'нет строки CSV с id=' . $pes;
        } elseif ($csv_name_by_id[$pes] !== $pr['_norm']) {
            $csv_who = isset($csv_orig_by_id[$pes]) ? $csv_orig_by_id[$pes] : '';
            $reason = 'строка CSV id=' . $pes . ' — другой игрок: «' . $csv_who . '»';
        }
        if ($reason !== '') {
            $out['db_missing'][] = array(
                'id'     => intval($pr['id']),
                'name'   => $pr['name'],
                'id_pes' => $has_pes ? $pes : null,
                'reason' => $reason,
            );
        }
    }

    return $out;
}

// ── Само-миграция колонок ─────────────────────────────────────────────────
$migrate_err = '';
$created_columns = ips_ensure_columns($db, $column_ddl, $migrate_err);
if ($migrate_err !== '') {
    $fatal = 'Ошибка миграции колонок: ' . $migrate_err;
}

// ── Определяем источник CSV (загрузка с компа или токен временного файла) ──
$csv_path     = '';
$token        = '';
$source_name  = '';      // оригинальное имя файла для показа
$upload_error = '';

if ($fatal === '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply']) && isset($_POST['token'])) {
        // Шаг «применить»: берём ранее загруженный временный файл по токену.
        $t = trim((string)$_POST['token']);
        if (!ips_valid_token($t)) {
            $upload_error = 'Некорректный токен загруженного файла.';
        } else {
            $p = ips_tmp_path($t);
            if (!file_exists($p)) {
                $upload_error = 'Загруженный файл больше недоступен (истёк). Загрузите CSV заново.';
            } else {
                $token = $t;
                $csv_path = $p;
                $source_name = isset($_POST['source_name']) ? trim((string)$_POST['source_name']) : '';
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
        // Шаг «анализ»: пришёл файл с компа — сохраняем во временную папку.
        $f = $_FILES['csv_file'];
        if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
            $codes = array(
                UPLOAD_ERR_INI_SIZE   => 'файл больше upload_max_filesize',
                UPLOAD_ERR_FORM_SIZE  => 'файл больше MAX_FILE_SIZE',
                UPLOAD_ERR_PARTIAL    => 'файл загружен частично',
                UPLOAD_ERR_NO_FILE    => 'файл не выбран',
                UPLOAD_ERR_NO_TMP_DIR => 'нет временной папки на сервере',
                UPLOAD_ERR_CANT_WRITE => 'не удалось записать на диск',
            );
            $ec = isset($f['error']) ? intval($f['error']) : -1;
            $upload_error = 'Ошибка загрузки: ' . (isset($codes[$ec]) ? $codes[$ec] : ('код ' . $ec)) . '.';
        } else {
            $token = ips_make_token();
            $dest  = ips_tmp_path($token);
            if (!move_uploaded_file($f['tmp_name'], $dest)) {
                $upload_error = 'Не удалось сохранить загруженный файл во временную папку.';
                $token = '';
            } else {
                $csv_path = $dest;
                $source_name = isset($f['name']) ? (string)$f['name'] : '';
            }
        }
    }
}

// ── Анализ ────────────────────────────────────────────────────────────────
$analysis = null;
if ($fatal === '' && $upload_error === '' && $csv_path !== '') {
    $analysis = ips_analyze($csv_path, $db, $field_map);
    if ($analysis['error'] !== '') {
        $fatal = $analysis['error'];
        // битый CSV — временный файл больше не нужен
        if ($token !== '') { @unlink($csv_path); }
    }
}

// ── Применение ────────────────────────────────────────────────────────────
$applied = false;
if ($fatal === '' && $analysis && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $updated = 0;
    $upd_err = '';
    mysql_query("START TRANSACTION", $db);
    foreach ($analysis['to_update'] as $row) {
        $sets = array();
        foreach ($field_map as $col => $hdr) {
            $sets[] = "`$col` = " . ips_sql_val($row['values'][$col]);
        }
        $sql = "UPDATE players SET " . implode(', ', $sets) . " WHERE id = " . intval($row['player_id']) . " LIMIT 1";
        if (!mysql_query($sql, $db)) {
            $upd_err = mysql_error($db);
            break;
        }
        $updated++;
    }
    if ($upd_err !== '') {
        mysql_query("ROLLBACK", $db);
        $message = 'Импорт прерван, изменения откатаны. Ошибка: ' . $upd_err;
        $message_type = 'error';
    } else {
        mysql_query("COMMIT", $db);
        $applied = true;
        $message = "Импорт завершён. Обновлено игроков: $updated. "
                 . "Не сопоставлено строк CSV: " . count($analysis['unmatched']) . ". "
                 . "Неоднозначных id_pes: " . count($analysis['ambiguous']) . ".";
        $message_type = 'success';
    }
    // Временный файл больше не нужен — анализ уже в памяти для отчёта.
    if ($token !== '') { @unlink($csv_path); $token = ''; }
}

admin_page_start('Импорт стилей/номеров PES', 'Заполнение dribble/FK/PK/drop-kick стилей и international/classic номеров из выбранного CSV по ключу id_pes.');
?>
<style>
.ips-summary { display:flex; gap:10px; flex-wrap:wrap; margin:4px 0 16px; }
.ips-badge { padding:8px 13px; border-radius:10px; font-size:13px; font-weight:600; border:1px solid rgba(255,255,255,0.08); }
.ips-badge.ok       { background:rgba(100,200,100,0.14); color:#9cff7a; }
.ips-badge.warn     { background:rgba(255,184,77,0.14);  color:#ffb84d; }
.ips-badge.danger   { background:rgba(255,107,107,0.14); color:#ff8a96; }
.ips-badge.muted    { background:rgba(160,160,170,0.12); color:#aab; }
.ips-list { max-height:340px; overflow:auto; border:1px solid var(--border-subtle); border-radius:10px; margin-top:8px; }
.ips-list table { margin:0; }
.ips-list td, .ips-list th { padding:6px 10px; font-size:12.5px; }
.mono { font-family:var(--font-mono); }
details { margin-top:12px; }
details > summary { padding:8px 0; font-size:13px; font-weight:600; color:var(--text-main); }
.field-pills { display:flex; gap:6px; flex-wrap:wrap; margin:6px 0 0; }
.field-pills .fp { font-family:var(--font-mono); font-size:11px; padding:3px 8px; border-radius:999px; background:rgba(181,255,59,0.12); color:#b5ff3b; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : ($message_type === 'error' ? 'error' : 'info'); ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($created_columns)): ?>
        <div class="notice notice-info">
            Созданы недостающие колонки в <span class="mono">players</span>:
            <span class="mono"><?php echo admin_h(implode(', ', $created_columns)); ?></span>
        </div>
    <?php endif; ?>

    <?php if ($upload_error): ?>
        <div class="notice notice-error"><?php echo admin_h($upload_error); ?></div>
    <?php endif; ?>

    <?php if ($fatal !== ''): ?>
        <div class="notice notice-error"><?php echo admin_h($fatal); ?></div>
    <?php endif; ?>

    <?php if ($fatal === ''): ?>

        <h3>Импортируемые поля</h3>
        <div class="field-pills">
            <?php foreach ($field_map as $col => $hdr): ?>
                <span class="fp"><?php echo admin_h($col); ?> ← <?php echo admin_h($hdr); ?></span>
            <?php endforeach; ?>
        </div>
        <p class="muted" style="margin-top:10px;">
            Сопоставление строго по <span class="mono">id_pes</span> = колонка <span class="mono">ID</span> в CSV.
            Обновляются только перечисленные 6 полей, остальные данные игрока не затрагиваются.
        </p>

        <?php if (!$applied): ?>
        <h4>Выбрать CSV-файл с компьютера</h4>
        <form method="post" enctype="multipart/form-data" style="margin:6px 0 4px;">
            <input type="file" name="csv_file" accept=".csv,text/csv" required
                   style="display:inline-block; width:auto; margin-right:8px;">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Анализировать</button>
        </form>
        <p class="muted" style="font-size:12px;">
            CSV из PESFan Editor с заголовками (галка «Column Headings»). Первая колонка — <span class="mono">ID</span> (= id_pes),
            вторая — NAME, далее атрибуты. Файл нигде не сохраняется в репозитории — обрабатывается на лету.
        </p>
        <?php endif; ?>

        <?php if ($analysis): ?>

        <?php if ($source_name !== ''): ?>
        <p class="muted" style="margin-top:14px;">Файл: <span class="mono"><?php echo admin_h($source_name); ?></span> &middot; строк в CSV: <?php echo intval($analysis['csv_rows']); ?></p>
        <?php endif; ?>

        <div class="ips-summary">
            <span class="ips-badge ok">✓ К обновлению: <?php echo count($analysis['to_update']); ?></span>
            <span class="ips-badge warn">⚠ CSV без игрока в БД: <?php echo count($analysis['unmatched']); ?></span>
            <span class="ips-badge danger">⚠ Неоднозначный id_pes: <?php echo count($analysis['ambiguous']); ?></span>
            <span class="ips-badge muted">ℹ В БД, но нет в CSV: <?php echo count($analysis['db_missing']); ?></span>
            <?php if ($analysis['name_mismatch'] > 0): ?>
                <span class="ips-badge danger">⚠ Коллизий id_pes (слот занят другим): <?php echo intval($analysis['name_mismatch']); ?></span>
            <?php endif; ?>
            <?php if ($analysis['value_warns'] > 0): ?>
                <span class="ips-badge warn">⚠ Спорных значений: <?php echo intval($analysis['value_warns']); ?></span>
            <?php endif; ?>
            <?php if ($analysis['invalid_rows'] > 0): ?>
                <span class="ips-badge muted">Битых строк CSV: <?php echo intval($analysis['invalid_rows']); ?></span>
            <?php endif; ?>
        </div>

        <?php if (!$applied): ?>
        <form method="post" style="margin:6px 0 4px;">
            <input type="hidden" name="apply" value="1">
            <input type="hidden" name="token" value="<?php echo admin_h($token); ?>">
            <input type="hidden" name="source_name" value="<?php echo admin_h($source_name); ?>">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Обновить <?php echo count($analysis['to_update']); ?> игроков (только 6 полей PES)?');">
                💾 Применить импорт (<?php echo count($analysis['to_update']); ?>)
            </button>
        </form>
        <?php endif; ?>

        <!-- ВОПРОСЫ: игроки в БД, которых нет в ids.csv (например, задрафченные с SOFIFA) -->
        <?php if (!empty($analysis['db_missing'])): ?>
        <details open>
            <summary>ℹ Игроки в БД, которых нет в ids.csv — <?php echo count($analysis['db_missing']); ?> (поля PES им не заполнятся)</summary>
            <div class="ips-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя</th><th>id_pes</th><th>Причина</th></tr></thead>
                    <tbody>
                    <?php foreach ($analysis['db_missing'] as $m): ?>
                        <tr>
                            <td class="mono">#<?php echo intval($m['id']); ?></td>
                            <td><?php echo admin_h($m['name']); ?></td>
                            <td class="mono"><?php echo $m['id_pes'] === null ? '—' : intval($m['id_pes']); ?></td>
                            <td class="muted"><?php echo admin_h(isset($m['reason']) ? $m['reason'] : ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($analysis['unmatched'])): ?>
        <details>
            <summary>⚠ Строки CSV без своего игрока в БД (нет совпадения id_pes + имя) — <?php echo count($analysis['unmatched']); ?></summary>
            <div class="ips-list">
                <table>
                    <thead><tr><th>id_pes (CSV)</th><th>Имя из CSV</th><th>Слот занят в БД</th></tr></thead>
                    <tbody>
                    <?php foreach ($analysis['unmatched'] as $u): ?>
                        <tr>
                            <td class="mono"><?php echo intval($u['pes_id']); ?></td>
                            <td><?php echo admin_h($u['name']); ?></td>
                            <td class="muted"><?php echo (isset($u['occupied_by']) && $u['occupied_by'] !== '') ? admin_h($u['occupied_by']) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($analysis['ambiguous'])): ?>
        <details>
            <summary>⚠ Неоднозначный id_pes (несколько игроков на один id) — <?php echo count($analysis['ambiguous']); ?> (пропущены)</summary>
            <div class="ips-list">
                <table>
                    <thead><tr><th>id_pes</th><th>Имя из CSV</th><th>player.id кандидатов</th></tr></thead>
                    <tbody>
                    <?php foreach ($analysis['ambiguous'] as $a): ?>
                        <tr>
                            <td class="mono"><?php echo intval($a['pes_id']); ?></td>
                            <td><?php echo admin_h($a['name']); ?></td>
                            <td class="mono"><?php echo admin_h(implode(', ', $a['ids'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php endif; // analysis ?>

    <?php endif; // fatal === '' ?>
</section>

<?php admin_page_end(); ?>
