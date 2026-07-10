<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Шаг 3b: переназначить id_pes драфтовым игрокам с пустым id_pes.
// Пул свободных слотов = 100..4999, не занятые ни players.id_pes, ни реальными
// (disposable=0) игроками реестра. Слоты disposable=1 считаются свободными.
// Раздаём по возрастанию. Если слотов меньше, чем игроков — остаток показываем.
// ─────────────────────────────────────────────────────────────────────────

$MINP = 100;
$MAXP = 4999;

$roster_exists = false;
$r = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
if ($r && mysql_num_rows($r) > 0) $roster_exists = true;

// Собираем занятые слоты и свободный пул.
function rid_free_pool($db, $min, $max, $roster_exists) {
    $used = array();
    $r = mysql_query("SELECT id_pes FROM players WHERE id_pes BETWEEN $min AND $max", $db);
    if ($r) while ($row = mysql_fetch_row($r)) $used[intval($row[0])] = true;
    if ($roster_exists) {
        $r2 = mysql_query("SELECT id_pes FROM pes_roster WHERE disposable = 0 AND id_pes BETWEEN $min AND $max", $db);
        if ($r2) while ($row = mysql_fetch_row($r2)) $used[intval($row[0])] = true;
    }
    $free = array();
    for ($s = $min; $s <= $max; $s++) {
        if (!isset($used[$s])) $free[] = $s;
    }
    return $free;
}

// Драфтовые игроки без id_pes (кому раздаём).
function rid_targets($db) {
    $t = array();
    $q = mysql_query("
        SELECT p.id, p.name
        FROM players p
        JOIN transfer_listings tl ON tl.player_id = p.id AND tl.transfer_type LIKE 'draft%'
        WHERE p.id_pes IS NULL
        GROUP BY p.id
        ORDER BY p.id
    ", $db);
    if ($q) while ($row = mysql_fetch_assoc($q)) {
        $t[] = array('id' => intval($row['id']), 'name' => $row['name']);
    }
    return $t;
}

// Не-драфтовые без id_pes — на заметку (не трогаем).
function rid_nondraft_null_count($db) {
    $c = 0;
    $q = mysql_query("
        SELECT COUNT(*) c FROM players p
        WHERE p.id_pes IS NULL
          AND p.id NOT IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')
    ", $db);
    if ($q && ($row = mysql_fetch_assoc($q))) $c = intval($row['c']);
    return $c;
}

$message = '';
$message_type = '';

$free     = $roster_exists ? rid_free_pool($db, $MINP, $MAXP, $roster_exists) : array();
$targets  = $roster_exists ? rid_targets($db) : array();
$nd_null  = $roster_exists ? rid_nondraft_null_count($db) : 0;

// ── Применение ────────────────────────────────────────────────────────────
if ($roster_exists && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    // пересобираем на сервере
    $free    = rid_free_pool($db, $MINP, $MAXP, $roster_exists);
    $targets = rid_targets($db);
    if (empty($targets)) {
        $message = 'Драфтовых игроков без id_pes нет — раздавать некому.';
        $message_type = 'info';
    } elseif (empty($free)) {
        $message = 'Свободных слотов нет. Сначала освободи слоты (пометь «мусорные» как disposable).';
        $message_type = 'error';
    } else {
        $assigned = 0; $err = '';
        mysql_query("START TRANSACTION", $db);
        $i = 0;
        foreach ($targets as $t) {
            if ($i >= count($free)) break;
            $slot = intval($free[$i]);
            $ok = mysql_query("UPDATE players SET id_pes = $slot WHERE id = " . intval($t['id']) . " AND id_pes IS NULL", $db);
            if (!$ok) { $err = mysql_error($db); break; }
            // Слот занимаем (двигаем $i) только при реальном назначении; если игрок
            // вдруг уже не NULL (affected=0), слот не тратим — он достанется следующему.
            if (mysql_affected_rows($db) > 0) { $assigned++; $i++; }
        }
        if ($err !== '') {
            mysql_query("ROLLBACK", $db);
            $message = 'Ошибка, изменения откатаны: ' . $err;
            $message_type = 'error';
        } else {
            mysql_query("COMMIT", $db);
            $left = count($targets) - $assigned;
            $message = "Назначен id_pes: $assigned. Осталось без слота: $left."
                     . ($left > 0 ? ' Нужно освободить слоты (disposable), затем повторить.' : '');
            $message_type = $left > 0 ? 'info' : 'success';
            // перечитываем
            $free    = rid_free_pool($db, $MINP, $MAXP, $roster_exists);
            $targets = rid_targets($db);
            $nd_null = rid_nondraft_null_count($db);
        }
    }
}

$free_count  = count($free);
$need_count  = count($targets);
$will_assign = min($free_count, $need_count);
$will_left   = $need_count - $will_assign;

admin_page_start('Переназначение id_pes', 'Раздача свободных слотов option-файла драфтовым игрокам с пустым id_pes.');
?>
<style>
.rid-summary { display:flex; gap:10px; flex-wrap:wrap; margin:6px 0 16px; }
.rid-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.rid-badge b { display:block; font-size:18px; margin-top:2px; }
.rid-badge.ok b   { color:#9cff7a; }
.rid-badge.warn b { color:#ffb84d; }
.rid-list { max-height:340px; overflow:auto; border:1px solid var(--border-subtle); border-radius:10px; margin-top:8px; }
.rid-list td, .rid-list th { padding:6px 10px; font-size:12.5px; }
.mono { font-family:var(--font-mono); }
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
            Реестр <span class="mono">pes_roster</span> не найден. Сначала импортируй его на странице
            <a href="import_pes_roster.php">«Реестр PES»</a>.
        </div>
    <?php else: ?>

        <div class="rid-summary">
            <div class="rid-badge">Драфтовых без id_pes<b><?php echo $need_count; ?></b></div>
            <div class="rid-badge ok">Свободных слотов<b><?php echo $free_count; ?></b></div>
            <div class="rid-badge">Будет назначено<b><?php echo $will_assign; ?></b></div>
            <div class="rid-badge <?php echo $will_left > 0 ? 'warn' : ''; ?>">Останется без слота<b><?php echo $will_left; ?></b></div>
        </div>

        <?php if ($will_left > 0): ?>
        <div class="notice notice-info" style="font-size:12.5px;">
            Слотов меньше, чем игроков. Назначим <?php echo $will_assign; ?>, а <?php echo $will_left; ?> останутся без id_pes.
            Чтобы хватило всем — освободи «мусорные» слоты (пометь <span class="mono">disposable=1</span>) и повтори.
            <i>Инструмент освобождения — следующий шаг (пункт 4).</i>
        </div>
        <?php endif; ?>

        <?php if ($need_count > 0 && $free_count > 0): ?>
        <form method="post" style="margin:8px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Назначить id_pes <?php echo $will_assign; ?> игрокам?');">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Назначить id_pes (<?php echo $will_assign; ?>)
            </button>
        </form>
        <?php elseif ($need_count === 0): ?>
        <p class="muted">Драфтовых игроков без id_pes нет — всё назначено. ✅</p>
        <?php endif; ?>

        <?php if ($need_count > 0): ?>
        <details open>
            <summary>Предпросмотр раздачи — первые <?php echo min($need_count, 200); ?> из <?php echo $need_count; ?></summary>
            <div class="rid-list">
                <table>
                    <thead><tr><th>player.id</th><th>Имя</th><th>Получит id_pes</th></tr></thead>
                    <tbody>
                    <?php for ($i = 0; $i < $need_count && $i < 200; $i++):
                        $t = $targets[$i];
                        $slot = ($i < $free_count) ? $free[$i] : null;
                    ?>
                        <tr>
                            <td class="mono">#<?php echo $t['id']; ?></td>
                            <td><?php echo admin_h($t['name']); ?></td>
                            <td class="mono"><?php echo $slot === null ? '— (нет слота)' : intval($slot); ?></td>
                        </tr>
                    <?php endfor; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if ($nd_null > 0): ?>
        <p class="muted" style="font-size:12px;margin-top:14px;">
            ℹ Кроме того, <b><?php echo $nd_null; ?></b> не-драфтовых игроков тоже без <span class="mono">id_pes</span>
            (не нашлись в реестре при привязке). Их этот инструмент не трогает — разбери отдельно
            (возможно, они есть в option-файле под другим именем).
        </p>
        <?php endif; ?>

    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
