<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

$message = '';
$message_type = '';

// Сохранение ручных правок id_pes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_ids'])) {
    $assignments = isset($_POST['id_pes']) ? $_POST['id_pes'] : array();
    $updated = 0; $cleared = 0; $errors = array(); $skipped = 0;

    // Сначала собираем все значения, проверяем уникальность ВНУТРИ формы
    $seen_in_form = array();
    foreach ($assignments as $player_id => $val) {
        $val = trim((string)$val);
        if ($val === '') continue;
        if (!ctype_digit($val)) continue;
        $iv = intval($val);
        if (isset($seen_in_form[$iv])) {
            $errors[] = "Значение id_pes=$iv дублируется в форме (игроки #" . intval($seen_in_form[$iv]) . " и #" . intval($player_id) . ").";
            continue;
        }
        $seen_in_form[$iv] = $player_id;
    }

    if (empty($errors)) {
        foreach ($assignments as $player_id => $val) {
            $pid = intval($player_id);
            if ($pid <= 0) continue;
            $val = trim((string)$val);

            if ($val === '') {
                // Очистка
                mysql_query("UPDATE players SET id_pes = NULL WHERE id = $pid", $db);
                $cleared++;
                continue;
            }
            if (!ctype_digit($val)) {
                $errors[] = "Игрок #$pid: некорректное значение «" . admin_h($val) . "» (нужно число).";
                continue;
            }
            $iv = intval($val);
            if ($iv < 1 || $iv > 4999) {
                $errors[] = "Игрок #$pid: id_pes=$iv вне диапазона 1..4999.";
                continue;
            }
            // Проверка уникальности в БД (исключая этого же игрока)
            $chk = mysql_query("SELECT id FROM players WHERE id_pes = $iv AND id != $pid LIMIT 1", $db);
            if ($chk && mysql_num_rows($chk) > 0) {
                $owner = mysql_fetch_assoc($chk);
                $errors[] = "Игрок #$pid: id_pes=$iv уже занят игроком #" . intval($owner['id']) . ".";
                continue;
            }
            mysql_query("UPDATE players SET id_pes = $iv WHERE id = $pid", $db);
            $updated++;
        }
    }

    $message = "Обновлено: $updated. Очищено: $cleared.";
    if (!empty($errors)) {
        $message .= ' Ошибки: ' . implode(' ', $errors);
        $message_type = 'error';
    } else {
        $message_type = 'success';
    }
}

// Bulk-генерация id_pes для всех уволенных без id_pes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_all'])) {
    $res = mysql_query("
        SELECT id FROM players
        WHERE released_at IS NOT NULL AND id_pes IS NULL
        ORDER BY id ASC
    ", $db);
    $generated = 0; $failed = 0;
    if ($res) {
        while ($row = mysql_fetch_assoc($res)) {
            $pid = intval($row['id']);
            $new = pm5_generate_unique_id_pes($db);
            if ($new > 0) {
                mysql_query("UPDATE players SET id_pes = $new WHERE id = $pid", $db);
                $generated++;
            } else {
                $failed++;
            }
        }
    }
    $message = "Сгенерировано id_pes: $generated. Ошибок: $failed.";
    $message_type = $failed > 0 ? 'error' : 'success';
}

// Загрузка списка уволенных
$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$only_missing = isset($_GET['missing']) && $_GET['missing'] === '1';

$where = array('p.released_at IS NOT NULL');
if ($query !== '') {
    $q_esc = mysql_real_escape_string($query, $db);
    $where[] = "p.name LIKE '%$q_esc%'";
}
if ($only_missing) {
    $where[] = '(p.id_pes IS NULL OR p.id_pes = 0)';
}
$where_sql = 'WHERE ' . implode(' AND ', $where);

$sql = "
    SELECT p.id, p.name, p.age, p.position, p.nationality, p.id_pes,
           p.released_at, p.released_salary,
           c.name AS released_from_club_name
    FROM players p
    LEFT JOIN clubs c ON c.id = p.released_from_club_id
    $where_sql
    ORDER BY p.released_at DESC, p.name ASC
    LIMIT 500
";
$res = mysql_query($sql, $db);
$players = array();
if ($res) {
    while ($row = mysql_fetch_assoc($res)) {
        $players[] = $row;
    }
}

// Подсчёт по статусам для шапки
$cnt_total = 0; $cnt_missing = 0;
$cnt_res = mysql_query("
    SELECT COUNT(*) AS total,
           SUM(CASE WHEN id_pes IS NULL OR id_pes = 0 THEN 1 ELSE 0 END) AS missing
    FROM players WHERE released_at IS NOT NULL
", $db);
if ($cnt_res && mysql_num_rows($cnt_res) > 0) {
    $r = mysql_fetch_assoc($cnt_res);
    $cnt_total = intval($r['total']);
    $cnt_missing = intval($r['missing']);
}

admin_page_start('id_pes для уволенных', 'Назначение PES ID игрокам с release_at.');
?>
<style>
.rel-summary { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:14px; align-items:center; }
.rel-summary .badge { padding:6px 12px; border-radius:8px; font-size:13px; }
.rel-summary .badge.total { background:rgba(181,255,59,0.12); color:#b5ff3b; }
.rel-summary .badge.missing { background:rgba(255,184,77,0.15); color:#ffb84d; }
.rel-search { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:14px; align-items:center; }
.rel-search input[type=text] { flex:1; min-width:200px; padding:8px 12px; border-radius:8px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.25); color:var(--text-main); font-size:13px; outline:0; }
.rel-search label { display:flex; align-items:center; gap:6px; font-size:13px; color:var(--text-muted); cursor:pointer; }
.rel-table { width:100%; border-collapse:collapse; font-size:13px; }
.rel-table th, .rel-table td { padding:8px 10px; border-bottom:1px solid rgba(255,255,255,0.05); text-align:left; vertical-align:middle; }
.rel-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); font-weight:600; }
.rel-table tr:hover td { background:rgba(255,255,255,0.02); }
.rel-input { width:90px; padding:4px 6px; border-radius:6px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); color:var(--text-main); font-family:var(--font-mono); font-size:13px; outline:0; text-align:center; }
.rel-input:focus { border-color:var(--accent); }
.rel-input.changed { border-color:#ffb84d; background:rgba(255,184,77,0.08); }
.rel-input.empty { border-color:rgba(255,107,107,0.4); }
.rel-gen-btn { padding:3px 8px; font-size:11px; border-radius:6px; border:1px solid rgba(181,255,59,0.3); background:rgba(181,255,59,0.08); color:#b5ff3b; cursor:pointer; font-weight:600; }
.rel-gen-btn:hover { background:rgba(181,255,59,0.18); }
.rel-actions { position:sticky; bottom:0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); padding:18px 0 8px; margin-top:10px; display:flex; gap:10px; flex-wrap:wrap; }
.rel-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:10px; font-weight:700; }
.rel-pill.has { background:rgba(100,200,100,0.15); color:#9cff7a; }
.rel-pill.missing { background:rgba(255,184,77,0.15); color:#ffb84d; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'error' ? 'error' : 'success'; ?>"
             style="margin-bottom:14px; padding:10px 14px; border-radius:10px; border:1px solid rgba(255,255,255,0.08);">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <div class="rel-summary">
        <span class="badge total">Уволенных: <?php echo $cnt_total; ?></span>
        <span class="badge missing">Без id_pes: <?php echo $cnt_missing; ?></span>

        <?php if ($cnt_missing > 0): ?>
        <form method="post" style="display:inline;" onsubmit="return confirm('Сгенерировать уникальные id_pes для всех <?php echo $cnt_missing; ?> уволенных без id_pes?');">
            <input type="hidden" name="generate_all" value="1">
            <button class="btn btn-primary" type="submit">⚡ Сгенерировать всем недостающим</button>
        </form>
        <?php endif; ?>
    </div>

    <form method="get" class="rel-search">
        <input type="text" name="q" placeholder="Поиск по имени" value="<?php echo admin_h($query); ?>">
        <label><input type="checkbox" name="missing" value="1" <?php echo $only_missing ? 'checked' : ''; ?>> Только без id_pes</label>
        <button class="btn btn-primary" type="submit">Найти</button>
        <?php if ($query !== '' || $only_missing): ?>
            <a class="btn btn-ghost" href="edit_released_id_pes.php">Сброс</a>
        <?php endif; ?>
    </form>

    <?php if (empty($players)): ?>
        <div style="padding:24px; text-align:center; color:var(--text-muted);">Игроков не найдено.</div>
    <?php else: ?>
        <form method="post">
            <div style="margin-bottom:8px; color:var(--text-muted); font-size:12px;">
                Найдено: <b><?php echo count($players); ?></b>. Введи id_pes (100..4999) или нажми «⚡» для случайного уникального. Очистить поле = удалить id_pes.
            </div>
            <table class="rel-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Игрок</th>
                        <th>Возр.</th>
                        <th>Поз.</th>
                        <th>Нация</th>
                        <th>Бывший клуб</th>
                        <th>Уволен</th>
                        <th>id_pes</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($players as $p):
                    $pid = intval($p['id']);
                    $id_pes = trim((string)$p['id_pes']);
                    $has_id = ($id_pes !== '' && $id_pes !== '0');
                ?>
                    <tr>
                        <td style="font-family:var(--font-mono); font-size:11px; color:var(--text-muted);">#<?php echo $pid; ?></td>
                        <td>
                            <a href="../player.php?id=<?php echo $pid; ?>" target="_blank" style="color:var(--text-main); font-weight:600;"><?php echo admin_h($p['name']); ?></a>
                            <?php if ($has_id): ?>
                                <span class="rel-pill has">id_pes</span>
                            <?php else: ?>
                                <span class="rel-pill missing">нет id_pes</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo intval($p['age']); ?></td>
                        <td style="font-family:var(--font-mono); font-size:11px;"><?php echo admin_h($p['position']); ?></td>
                        <td><?php echo admin_h($p['nationality']); ?></td>
                        <td><?php echo admin_h($p['released_from_club_name'] !== null ? $p['released_from_club_name'] : '—'); ?></td>
                        <td style="font-size:11px; color:var(--text-muted);">
                            <?php echo admin_h(substr((string)$p['released_at'], 0, 10)); ?>
                        </td>
                        <td>
                            <input class="rel-input <?php echo $has_id ? '' : 'empty'; ?>"
                                   type="text"
                                   name="id_pes[<?php echo $pid; ?>]"
                                   value="<?php echo admin_h($id_pes); ?>"
                                   data-original="<?php echo admin_h($id_pes); ?>"
                                   data-pid="<?php echo $pid; ?>"
                                   maxlength="4"
                                   oninput="onRelInput(this)">
                            <button type="button" class="rel-gen-btn" onclick="generateOne(<?php echo $pid; ?>)" title="Сгенерировать уникальный">⚡</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="rel-actions">
                <input type="hidden" name="save_ids" value="1">
                <button class="btn btn-primary" type="submit">💾 Сохранить изменения</button>
                <a class="btn btn-ghost" href="edit_released_id_pes.php">Отменить</a>
            </div>
        </form>

        <script>
        function onRelInput(input) {
            input.classList.toggle('changed', input.value.trim() !== input.dataset.original);
            input.classList.toggle('empty', input.value.trim() === '');
        }

        // Генерируем случайный уникальный id_pes на клиенте, проверяя что он
        // не занят ни в форме, ни (выборочно по ajax-у не делаем) — серверная
        // проверка при сабмите финальная. На клиенте только избегаем дублей в форме.
        function getUsedInForm() {
            var used = {};
            document.querySelectorAll('input.rel-input').forEach(function(inp){
                var v = inp.value.trim();
                if (/^\d+$/.test(v)) used[parseInt(v, 10)] = true;
            });
            return used;
        }
        function generateOne(pid) {
            var input = document.querySelector('input.rel-input[data-pid="' + pid + '"]');
            if (!input) return;
            var used = getUsedInForm();
            var attempts = 0;
            var val;
            do {
                val = Math.floor(Math.random() * 4900) + 100; // 100..4999
                attempts++;
            } while (used[val] && attempts < 100);
            input.value = String(val);
            onRelInput(input);
        }
        </script>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
