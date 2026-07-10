<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Шаг 3a: обнулить id_pes у драфтовых игроков, чей слот конфликтует с реальным
// игроком option-файла (pes_roster, disposable=0, другое имя). Только такие —
// сидящие на своём/свободном/мусорном слоте не трогаем.
// ─────────────────────────────────────────────────────────────────────────

function fdp_norm_name($n) {
    $n = trim((string)$n);
    $n = function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
    return preg_replace('/\s+/u', ' ', $n);
}

// pes_roster есть?
$roster_exists = false;
$r = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
if ($r && mysql_num_rows($r) > 0) $roster_exists = true;

$roster_count = 0;
if ($roster_exists) {
    $rc = mysql_query("SELECT COUNT(*) c FROM pes_roster", $db);
    if ($rc && ($row = mysql_fetch_assoc($rc))) $roster_count = intval($row['c']);
}

// ── Сбор и классификация драфтовых игроков с непустым id_pes ───────────────
// collision / own / free_slot / reusable
function fdp_collect($db) {
    $out = array(
        'collision' => array(), // [id, name, id_pes, roster_name]  -> сброс
        'own'       => array(), // [id, name, id_pes]
        'free_slot' => array(), // [id, name, id_pes]
        'reusable'  => array(), // [id, name, id_pes, roster_name]
        'total_draft' => 0,     // всего драфтовых (с id_pes или без)
    );

    // всего драфтовых игроков (существующих)
    $tot = mysql_query("
        SELECT COUNT(DISTINCT p.id) c
        FROM players p
        JOIN transfer_listings tl ON tl.player_id = p.id AND tl.transfer_type LIKE 'draft%'
    ", $db);
    if ($tot && ($row = mysql_fetch_assoc($tot))) $out['total_draft'] = intval($row['c']);

    $q = mysql_query("
        SELECT p.id, p.name, p.id_pes, r.name AS roster_name, r.disposable
        FROM players p
        JOIN transfer_listings tl ON tl.player_id = p.id AND tl.transfer_type LIKE 'draft%'
        LEFT JOIN pes_roster r ON r.id_pes = p.id_pes
        WHERE p.id_pes IS NOT NULL
        GROUP BY p.id
    ", $db);
    if ($q) {
        while ($row = mysql_fetch_assoc($q)) {
            $rec = array(
                'id'     => intval($row['id']),
                'name'   => $row['name'],
                'id_pes' => intval($row['id_pes']),
            );
            if ($row['roster_name'] === null) {
                $out['free_slot'][] = $rec;                 // нет такого слота в реестре
            } elseif (intval($row['disposable']) === 1) {
                $rec['roster_name'] = $row['roster_name'];
                $out['reusable'][] = $rec;                  // слот помечен «можно затереть»
            } elseif (fdp_norm_name($row['roster_name']) === fdp_norm_name($row['name'])) {
                $out['own'][] = $rec;                        // это он же — корректный слот
            } else {
                $rec['roster_name'] = $row['roster_name'];
                $out['collision'][] = $rec;                  // чужой реальный слот — сброс
            }
        }
    }
    return $out;
}

// ── Не-драфтовые с коллизией (sofifa-«свободный агент» или дрейф имени) ────
function fdp_nondraft_collisions($db) {
    $list = array();
    $q = mysql_query("
        SELECT p.id, p.name, p.id_pes, r.name AS roster_name
        FROM players p
        JOIN pes_roster r ON r.id_pes = p.id_pes AND r.disposable = 0
        LEFT JOIN transfer_listings tl ON tl.player_id = p.id AND tl.transfer_type LIKE 'draft%'
        WHERE p.id_pes IS NOT NULL AND tl.id IS NULL
        GROUP BY p.id
    ", $db);
    if ($q) {
        while ($row = mysql_fetch_assoc($q)) {
            if (fdp_norm_name($row['roster_name']) !== fdp_norm_name($row['name'])) {
                $list[] = array(
                    'id' => intval($row['id']),
                    'name' => $row['name'],
                    'id_pes' => intval($row['id_pes']),
                    'roster_name' => $row['roster_name'],
                );
            }
        }
    }
    return $list;
}

$message = '';
$message_type = '';

$data = $roster_exists ? fdp_collect($db) : null;
$nondraft = $roster_exists ? fdp_nondraft_collisions($db) : array();

// ── Применение: обнулить id_pes у конфликтующих драфтовых ──────────────────
if ($roster_exists && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    // Пересобираем множество на сервере (не доверяем клиенту).
    $ids = array();
    foreach ($data['collision'] as $row) $ids[] = intval($row['id']);
    if (empty($ids)) {
        $message = 'Конфликтующих драфтовых игроков не найдено — обнулять нечего.';
        $message_type = 'info';
    } else {
        mysql_query("START TRANSACTION", $db);
        $ok = mysql_query("UPDATE players SET id_pes = NULL WHERE id IN (" . implode(',', $ids) . ")", $db);
        if (!$ok) {
            mysql_query("ROLLBACK", $db);
            $message = 'Ошибка: ' . mysql_error($db);
            $message_type = 'error';
        } else {
            $affected = mysql_affected_rows($db);
            mysql_query("COMMIT", $db);
            $message = "Обнулён id_pes у $affected конфликтующих драфтовых игроков. "
                     . "Теперь их можно переназначить (следующий шаг).";
            $message_type = 'success';
            // перечитываем после изменения
            $data = fdp_collect($db);
            $nondraft = fdp_nondraft_collisions($db);
        }
    }
}

admin_page_start('Чистка id_pes драфтов', 'Обнуление конфликтующих id_pes у драфтовых игроков перед повторной выдачей.');
?>
<style>
.fdp-summary { display:flex; gap:10px; flex-wrap:wrap; margin:6px 0 16px; }
.fdp-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.fdp-badge b { display:block; font-size:18px; margin-top:2px; }
.fdp-badge.danger b { color:#ff8a96; }
.fdp-badge.ok b     { color:#9cff7a; }
.fdp-list { max-height:340px; overflow:auto; border:1px solid var(--border-subtle); border-radius:10px; margin-top:8px; }
.fdp-list td, .fdp-list th { padding:6px 10px; font-size:12.5px; }
.mono { font-family:var(--font-mono); }
details { margin-top:12px; }
details > summary { padding:8px 0; font-size:13px; font-weight:600; cursor:pointer; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : ($message_type === 'error' ? 'error' : 'info'); ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <?php if (!$roster_exists): ?>
        <div class="notice notice-error">
            Реестр <span class="mono">pes_roster</span> не найден. Сначала импортируй ростер на странице
            <a href="import_pes_roster.php">«Реестр PES»</a>.
        </div>
    <?php elseif ($roster_count === 0): ?>
        <div class="notice notice-error">
            Реестр <span class="mono">pes_roster</span> пуст. Загрузи <span class="mono">ids.csv</span> на странице
            <a href="import_pes_roster.php">«Реестр PES»</a>.
        </div>
    <?php else: ?>

        <div class="fdp-summary">
            <div class="fdp-badge">Всего драфтовых<b><?php echo $data['total_draft']; ?></b></div>
            <div class="fdp-badge danger">🔴 Конфликт (к сбросу)<b><?php echo count($data['collision']); ?></b></div>
            <div class="fdp-badge ok">✅ На своём слоте<b><?php echo count($data['own']); ?></b></div>
            <div class="fdp-badge ok">✅ На свободном слоте<b><?php echo count($data['free_slot']); ?></b></div>
            <div class="fdp-badge">На «мусорном» (disposable)<b><?php echo count($data['reusable']); ?></b></div>
        </div>
        <p class="muted" style="font-size:12px;margin-top:-6px;">
            Обнуляются только 🔴 конфликтующие — драфтовые, чей <span class="mono">id_pes</span> занят в реестре
            <b>другим</b> реальным игроком. Сидящих на своём/свободном/мусорном слоте не трогаем.
        </p>

        <?php if (count($data['collision']) > 0): ?>
        <form method="post" style="margin:8px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-danger"
                onclick="return confirm('Обнулить id_pes у <?php echo count($data['collision']); ?> конфликтующих драфтовых игроков?');">
                <i class="fa-solid fa-eraser"></i> Обнулить id_pes у конфликтующих (<?php echo count($data['collision']); ?>)
            </button>
        </form>
        <?php else: ?>
        <p class="muted">Конфликтующих драфтовых сейчас нет.</p>
        <?php endif; ?>

        <?php if (count($data['collision']) > 0): ?>
        <details open>
            <summary>🔴 Конфликтующие драфтовые — <?php echo count($data['collision']); ?> (будут обнулены)</summary>
            <div class="fdp-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя (БД)</th><th>id_pes</th><th>Кто на этом слоте в реестре</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['collision'] as $row): ?>
                        <tr>
                            <td class="mono">#<?php echo $row['id']; ?></td>
                            <td><?php echo admin_h($row['name']); ?></td>
                            <td class="mono"><?php echo $row['id_pes']; ?></td>
                            <td class="muted"><?php echo admin_h($row['roster_name']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($data['own'])): ?>
        <details>
            <summary>✅ На своём слоте — <?php echo count($data['own']); ?> (id_pes корректен, не трогаем)</summary>
            <div class="fdp-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя (БД)</th><th>id_pes</th><th>Слот в реестре</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['own'] as $row): ?>
                        <tr>
                            <td class="mono">#<?php echo $row['id']; ?></td>
                            <td><?php echo admin_h($row['name']); ?></td>
                            <td class="mono"><?php echo $row['id_pes']; ?></td>
                            <td class="muted">он же (имя совпадает)</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($data['free_slot'])): ?>
        <details>
            <summary>✅ На свободном слоте — <?php echo count($data['free_slot']); ?> (слота нет в реестре, конфликта нет)</summary>
            <div class="fdp-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя (БД)</th><th>id_pes</th><th>Слот в реестре</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['free_slot'] as $row): ?>
                        <tr>
                            <td class="mono">#<?php echo $row['id']; ?></td>
                            <td><?php echo admin_h($row['name']); ?></td>
                            <td class="mono"><?php echo $row['id_pes']; ?></td>
                            <td class="muted">пусто (нет такой строки)</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($data['reusable'])): ?>
        <details>
            <summary>На «мусорном» слоте — <?php echo count($data['reusable']); ?> (disposable=1, не трогаем)</summary>
            <div class="fdp-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя (БД)</th><th>id_pes</th><th>Кто числился на слоте</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['reusable'] as $row): ?>
                        <tr>
                            <td class="mono">#<?php echo $row['id']; ?></td>
                            <td><?php echo admin_h($row['name']); ?></td>
                            <td class="mono"><?php echo $row['id_pes']; ?></td>
                            <td class="muted"><?php echo admin_h(isset($row['roster_name']) ? $row['roster_name'] : ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($nondraft)): ?>
        <details>
            <summary>⚠ Не-драфтовые с коллизией — <?php echo count($nondraft); ?> (НЕ трогаем автоматически, на проверку)</summary>
            <p class="muted" style="font-size:12px;">
                У этих игроков нет драфт-записи, но их <span class="mono">id_pes</span> занят в реестре другим именем.
                Это либо добавленные через sofifa-«свободный агент» (тоже случайный id_pes), либо настоящие игроки,
                чьё имя в БД разошлось с реестром. Реши вручную — поэтому авто-сброс их не касается.
            </p>
            <div class="fdp-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя (БД)</th><th>id_pes</th><th>Кто на слоте в реестре</th></tr></thead>
                    <tbody>
                    <?php foreach ($nondraft as $row): ?>
                        <tr>
                            <td class="mono">#<?php echo $row['id']; ?></td>
                            <td><?php echo admin_h($row['name']); ?></td>
                            <td class="mono"><?php echo $row['id_pes']; ?></td>
                            <td class="muted"><?php echo admin_h($row['roster_name']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <p class="muted" style="font-size:12px;margin-top:16px;">
            После обнуления — следующий шаг: <a href="reassign_id_pes.php">переназначить id_pes</a> заново
            (аллокатор уже учитывает реестр). При нехватке свободных слотов понадобится пометить «мусорные»
            слоты как <span class="mono">disposable</span>.
        </p>

    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
