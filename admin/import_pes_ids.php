<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ── Шаг 2: подтверждение из формы (применить выбор) ────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $assignments = isset($_POST['assign']) ? $_POST['assign'] : array();
    $applied = 0;
    $cleared = 0;
    $skipped = 0;
    foreach ($assignments as $player_id => $pes_id) {
        $player_id = intval($player_id);
        $pes_id_raw = trim((string)$pes_id);
        if ($player_id <= 0) { $skipped++; continue; }
        if ($pes_id_raw === '' || $pes_id_raw === '0' || $pes_id_raw === 'skip') {
            $skipped++; continue;
        }
        if ($pes_id_raw === 'clear') {
            mysql_query("UPDATE players SET id_pes = NULL WHERE id = $player_id", $db);
            $cleared++;
            continue;
        }
        if (!ctype_digit($pes_id_raw)) { $skipped++; continue; }
        $pes_id = intval($pes_id_raw);
        mysql_query("UPDATE players SET id_pes = $pes_id WHERE id = $player_id", $db);
        $applied++;
    }
    $message = "Привязано: $applied. Очищено: $cleared. Пропущено: $skipped.";
    $message_type = 'success';
}

// ── Шаг 1: загрузка CSV → анализ ───────────────────────────────────────
$rows = array();  // Распарсенные строки CSV
$analysis = array(); // Результат анализа
$upload_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file']) && empty($_POST['apply'])) {
    if ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $upload_error = 'Ошибка загрузки файла (код ' . intval($_FILES['csv_file']['error']) . ').';
    } else {
        $tmp = $_FILES['csv_file']['tmp_name'];
        $fh = fopen($tmp, 'r');
        if (!$fh) {
            $upload_error = 'Не удалось открыть файл.';
        } else {
            $line_num = 0;
            while (($line = fgets($fh)) !== false) {
                $line_num++;
                $line = rtrim($line, "\r\n");
                if ($line === '') continue;
                $fields = explode(',', $line);
                if (count($fields) < 2) continue;
                $first = trim($fields[0]);
                $second = isset($fields[1]) ? trim($fields[1]) : '';
                // Заголовок: "ID,NAME,..." — пропускаем
                if ($line_num === 1 && !ctype_digit($first)) continue;
                if (!ctype_digit($first)) continue;
                $pes_id = intval($first);
                $name = $second;
                // Дополнительные колонки для матчинга:
                // По формату CSVMaker: позиция 76 = NATIONALITY (если есть ID, сдвиг +1 = 77)
                // Колонка 80 = CLUB TEAM (с ID = 81)
                $nation = '';
                $club = '';
                if (count($fields) >= 83) {
                    // С ID
                    $nation = isset($fields[78]) ? trim($fields[78]) : '';
                    $club   = isset($fields[81]) ? trim($fields[81]) : '';
                } else if (count($fields) >= 82) {
                    // Без ID (старый формат, не должно сюда попасть, но на всякий)
                    $nation = isset($fields[77]) ? trim($fields[77]) : '';
                    $club   = isset($fields[80]) ? trim($fields[80]) : '';
                }
                $rows[] = array(
                    'pes_id' => $pes_id,
                    'name'   => $name,
                    'nation' => $nation,
                    'club'   => $club,
                );
            }
            fclose($fh);

            if (empty($rows)) {
                $upload_error = 'CSV пуст или не содержит валидных строк (требуется первая колонка — ID).';
            }
        }
    }
}

// Анализ: для каждой CSV-строки ищем кандидатов в БД
if (!empty($rows) && empty($upload_error)) {
    foreach ($rows as $r) {
        $name_esc = mysql_real_escape_string($r['name'], $db);
        if ($name_esc === '') continue;

        // Кандидаты: точное совпадение имени (case-insensitive по умолчанию в MySQL).
        $q = mysql_query("
            SELECT p.id, p.name, p.nationality, p.id_pes, c.name AS club_name
            FROM players p
            LEFT JOIN clubs c ON c.id = p.club_id
            WHERE p.name = '$name_esc'
        ", $db);

        $candidates = array();
        if ($q) {
            while ($row = mysql_fetch_assoc($q)) {
                // Скор: 0 базовый, +2 за совпадение национальности, +1 за совпадение клуба
                $score = 0;
                $reason = array();
                if ($r['nation'] !== '' && strcasecmp($row['nationality'], $r['nation']) === 0) {
                    $score += 2;
                    $reason[] = 'нация';
                }
                if ($r['club'] !== '' && $row['club_name'] !== null
                    && strcasecmp($row['club_name'], $r['club']) === 0) {
                    $score += 1;
                    $reason[] = 'клуб';
                }
                $row['_score'] = $score;
                $row['_reason'] = implode('+', $reason);
                $candidates[] = $row;
            }
        }

        // Сортировка по score DESC
        usort($candidates, function($a, $b) {
            return intval($b['_score']) - intval($a['_score']);
        });

        // Решение:
        $decision = 'review';
        $auto_target_id = 0;
        if (count($candidates) === 0) {
            $decision = 'not_found';
        } elseif (count($candidates) === 1) {
            $decision = 'auto';
            $auto_target_id = intval($candidates[0]['id']);
        } else {
            // Несколько кандидатов: если top score уникален и > 0 — авто
            $top_score = intval($candidates[0]['_score']);
            $tied = 0;
            foreach ($candidates as $c) {
                if (intval($c['_score']) === $top_score) $tied++;
            }
            if ($top_score > 0 && $tied === 1) {
                $decision = 'auto';
                $auto_target_id = intval($candidates[0]['id']);
            } else {
                $decision = 'ambiguous';
            }
        }

        // Проверка конфликта: если у целевого игрока уже стоит id_pes отличный — review
        if ($decision === 'auto' && $auto_target_id > 0) {
            foreach ($candidates as $c) {
                if (intval($c['id']) === $auto_target_id) {
                    $current = intval($c['id_pes']);
                    if ($current > 0 && $current !== intval($r['pes_id'])) {
                        $decision = 'conflict_existing';
                    }
                    break;
                }
            }
        }

        $analysis[] = array(
            'csv'        => $r,
            'candidates' => $candidates,
            'decision'   => $decision,
            'target'     => $auto_target_id,
        );
    }
}

// ── Применение auto-решений из POST (когда юзер жмёт «Применить») ──────
// (см. блок наверху файла)

$show_review = !empty($analysis);
$message = isset($message) ? $message : '';
$message_type = isset($message_type) ? $message_type : '';

admin_page_start('PES ID импорт', 'Привязка id_pes игрокам по CSV из option-файла.');
?>
<style>
.pes-summary { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:14px; }
.pes-summary .badge { padding:6px 12px; border-radius:8px; font-size:13px; }
.pes-summary .badge.auto { background:rgba(100,200,100,0.15); color:#9cff7a; }
.pes-summary .badge.review { background:rgba(255,184,77,0.15); color:#ffb84d; }
.pes-summary .badge.conflict { background:rgba(255,107,107,0.15); color:#ff8a96; }
.pes-summary .badge.notfound { background:rgba(160,160,160,0.15); color:#999; }
.pes-table { width:100%; border-collapse:collapse; font-size:13px; }
.pes-table th, .pes-table td { padding:8px 10px; border-bottom:1px solid rgba(255,255,255,0.05); text-align:left; vertical-align:top; }
.pes-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); }
.pes-row.auto { background:rgba(100,200,100,0.03); }
.pes-row.review { background:rgba(255,184,77,0.04); }
.pes-row.conflict, .pes-row.conflict_existing { background:rgba(255,107,107,0.04); }
.pes-row.not_found { background:rgba(160,160,160,0.03); opacity:0.85; }
.pes-id { font-family:var(--font-mono); font-weight:600; color:var(--accent); }
.pes-cand { font-size:12px; padding:4px 0; }
.pes-cand .meta { color:var(--text-muted); font-size:11px; }
.pes-pill { display:inline-block; padding:1px 7px; border-radius:999px; font-size:10px; font-weight:700; margin-left:4px; }
.pes-pill.score { background:rgba(181,255,59,0.18); color:#b5ff3b; }
.pes-pill.existing { background:rgba(96,165,250,0.18); color:#60a5fa; }
.pes-radio-group label { display:block; cursor:pointer; padding:3px 4px; border-radius:6px; }
.pes-radio-group label:hover { background:rgba(255,255,255,0.04); }
.pes-radio-group input[type=radio] { margin-right:6px; }
.pes-manual { width:100px; padding:4px 6px; font-family:var(--font-mono); font-size:12px; background:rgba(0,0,0,0.3); border:1px solid rgba(255,255,255,0.1); color:var(--text-main); border-radius:6px; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'info'; ?>" style="margin-bottom:14px; padding:10px 14px; border-radius:10px; border:1px solid rgba(255,255,255,0.08);">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($upload_error): ?>
        <div class="notice notice-error" style="margin-bottom:14px; padding:10px 14px; border-radius:10px; border:1px solid rgba(255,92,92,0.3); background:rgba(255,92,92,0.08); color:#ffb3b3;">
            <?php echo admin_h($upload_error); ?>
        </div>
    <?php endif; ?>

    <?php if (!$show_review): ?>
        <h3>Загрузить CSV</h3>
        <p style="color:var(--text-muted); font-size:13px; margin-bottom:14px;">
            CSV должен быть экспортирован из PESFan Editor с включённой галкой «Column Headings».
            Первая колонка — <code>ID</code>, вторая — <code>NAME</code>, далее идут атрибуты.
            Из CSV берутся только <b>ID, NAME, NATIONALITY, CLUB TEAM</b> — остальное игнорируется.
            Матчинг: имя обязательно совпадает, национальность повышает скор, клуб — дополнительно.
        </p>
        <form method="post" enctype="multipart/form-data">
            <input type="file" name="csv_file" accept=".csv,text/csv" required>
            <button type="submit" class="btn btn-primary">Анализировать</button>
        </form>
    <?php else: ?>
        <?php
        $cnt_auto = 0; $cnt_review = 0; $cnt_conflict = 0; $cnt_notfound = 0;
        foreach ($analysis as $a) {
            if ($a['decision'] === 'auto') $cnt_auto++;
            elseif ($a['decision'] === 'ambiguous') $cnt_review++;
            elseif ($a['decision'] === 'conflict_existing') $cnt_conflict++;
            elseif ($a['decision'] === 'not_found') $cnt_notfound++;
        }
        ?>
        <div class="pes-summary">
            <span class="badge auto" title="Не отображаются в таблице ниже — будут применены автоматически">✓ Авто: <?php echo $cnt_auto; ?> (скрыты)</span>
            <span class="badge review">? Неоднозначно: <?php echo $cnt_review; ?></span>
            <span class="badge conflict">⚠ Конфликт id_pes: <?php echo $cnt_conflict; ?></span>
            <span class="badge notfound" title="Не отображаются в таблице ниже">— Не найдено в БД: <?php echo $cnt_notfound; ?> (скрыты)</span>
        </div>
        <p style="color:var(--text-muted); font-size:12px;">
            Для авто-строк предвыбран один кандидат. Для неоднозначных выбери вручную или впиши ID игрока БД.
            Для конфликтов проверь — в БД уже стоит другой id_pes.
        </p>
        <form method="post" style="margin-top:14px;">
            <input type="hidden" name="apply" value="1">
            <table class="pes-table">
                <thead>
                    <tr>
                        <th>PES ID</th>
                        <th>Имя из CSV</th>
                        <th>Нация / Клуб</th>
                        <th>Кандидаты в БД (выбрать)</th>
                        <th>Решение</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($analysis as $i => $a): ?>
                    <?php if ($a['decision'] === 'not_found' || $a['decision'] === 'auto') continue; ?>
                    <tr class="pes-row <?php echo admin_h($a['decision']); ?>">
                        <td><span class="pes-id"><?php echo intval($a['csv']['pes_id']); ?></span></td>
                        <td><b><?php echo admin_h($a['csv']['name']); ?></b></td>
                        <td>
                            <div style="font-size:12px;"><?php echo admin_h($a['csv']['nation']); ?></div>
                            <div class="meta"><?php echo admin_h($a['csv']['club']); ?></div>
                        </td>
                        <td>
                            <?php if (!empty($a['candidates'])): ?>
                            <div class="pes-radio-group">
                                <?php foreach ($a['candidates'] as $c):
                                    $cid = intval($c['id']);
                                    $is_target = ($cid === intval($a['target']));
                                ?>
                                <label>
                                    <input type="radio" name="cand_pick[<?php echo $i; ?>]" value="<?php echo $cid; ?>"
                                           data-pes-id="<?php echo intval($a['csv']['pes_id']); ?>"
                                           data-db-id="<?php echo $cid; ?>"
                                           onchange="onCandPick(this)"
                                           <?php echo $is_target && ($a['decision'] === 'auto') ? 'checked' : ''; ?>>
                                    #<?php echo $cid; ?> <b><?php echo admin_h($c['name']); ?></b>
                                    <span class="meta">— <?php echo admin_h($c['nationality']); ?> / <?php echo admin_h($c['club_name'] !== null ? $c['club_name'] : '—'); ?></span>
                                    <?php if (intval($c['_score']) > 0): ?>
                                        <span class="pes-pill score">+<?php echo intval($c['_score']); ?> <?php echo admin_h($c['_reason']); ?></span>
                                    <?php endif; ?>
                                    <?php if (intval($c['id_pes']) > 0): ?>
                                        <span class="pes-pill existing">уже id_pes=<?php echo intval($c['id_pes']); ?></span>
                                    <?php endif; ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                                <span class="meta">— нет кандидатов с таким именем</span>
                            <?php endif; ?>
                            <div style="margin-top:6px; font-size:11px; color:var(--text-muted);">
                                Или вручную ID игрока БД:
                                <input type="text" name="manual_db_id[<?php echo $i; ?>]" class="pes-manual"
                                       placeholder="player.id"
                                       data-pes-id="<?php echo intval($a['csv']['pes_id']); ?>"
                                       oninput="onManualInput(this)">
                            </div>
                        </td>
                        <td>
                            <?php
                            $dec_labels = array(
                                'auto' => '✓ авто',
                                'ambiguous' => '? выбери',
                                'conflict_existing' => '⚠ конфликт',
                                'not_found' => '— нет в БД',
                            );
                            ?>
                            <?php echo admin_h(isset($dec_labels[$a['decision']]) ? $dec_labels[$a['decision']] : $a['decision']); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <!-- Скрытые поля для авто-совпадений (строки скрыты из таблицы) -->
            <div id="assign-fields">
                <?php foreach ($analysis as $a): ?>
                    <?php if ($a['decision'] === 'auto' && intval($a['target']) > 0): ?>
                        <input type="hidden" name="assign[<?php echo intval($a['target']); ?>]"
                               value="<?php echo intval($a['csv']['pes_id']); ?>"
                               data-db-id="<?php echo intval($a['target']); ?>"
                               data-pes-id="<?php echo intval($a['csv']['pes_id']); ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <div style="position:sticky; bottom:0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); padding:18px 0; margin-top:14px;">
                <button type="submit" class="btn btn-primary">💾 Применить выбор</button>
                <a class="btn btn-ghost" href="import_pes_ids.php" style="margin-left:10px;">Отмена / новая загрузка</a>
            </div>
        </form>
        <script>
        // При выборе кандидата создаём/обновляем скрытое поле assign[db_id] = pes_id
        function setAssign(dbId, pesId) {
            var wrap = document.getElementById('assign-fields');
            var existing = wrap.querySelector('input[data-db-id="' + dbId + '"]');
            if (existing) existing.remove();
            // Также удаляем любое назначение, где этот pes_id уже используется
            wrap.querySelectorAll('input[data-pes-id="' + pesId + '"]').forEach(function(el){ el.remove(); });
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'assign[' + dbId + ']';
            inp.value = pesId;
            inp.setAttribute('data-db-id', dbId);
            inp.setAttribute('data-pes-id', pesId);
            wrap.appendChild(inp);
        }
        function onCandPick(radio) {
            var pesId = radio.getAttribute('data-pes-id');
            var dbId = radio.getAttribute('data-db-id');
            setAssign(dbId, pesId);
            // Сбрасываем manual input в этой же строке
            var row = radio.closest('tr');
            var manualInput = row.querySelector('.pes-manual');
            if (manualInput) manualInput.value = '';
        }
        function onManualInput(input) {
            var pesId = input.getAttribute('data-pes-id');
            var dbId = input.value.trim();
            // Снимаем radio в этой строке
            var row = input.closest('tr');
            row.querySelectorAll('input[type=radio]:checked').forEach(function(r){ r.checked = false; });
            // Удаляем старое назначение для этого pes_id
            var wrap = document.getElementById('assign-fields');
            wrap.querySelectorAll('input[data-pes-id="' + pesId + '"]').forEach(function(el){ el.remove(); });
            if (/^\d+$/.test(dbId) && parseInt(dbId, 10) > 0) {
                setAssign(dbId, pesId);
            }
        }
        // Инициализация: для каждого предвыбранного radio создаём assign
        document.querySelectorAll('input[type=radio]:checked').forEach(function(r){
            setAssign(r.getAttribute('data-db-id'), r.getAttribute('data-pes-id'));
        });
        </script>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
