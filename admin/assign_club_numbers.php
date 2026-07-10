<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Назначение club_number игрокам без номера (NULL или 0):
// случайный 1..99, свободный в пределах клуба (нет другого игрока клуба с тем
// же номером). Игроки без клуба пропускаются (правило требует клуб).
// ─────────────────────────────────────────────────────────────────────────

$message = '';
$message_type = '';
$report = array();   // [name, club, num] — что назначили
$skipped_full = 0;   // клубы, где не осталось свободных номеров

// Занятые номера по клубам.
function acn_used_map($db) {
    $used = array();
    $r = mysql_query("SELECT club_id, club_number FROM players WHERE club_id > 0 AND club_number BETWEEN 1 AND 99", $db);
    if ($r) while ($row = mysql_fetch_assoc($r)) {
        $cid = intval($row['club_id']); $n = intval($row['club_number']);
        if (!isset($used[$cid])) $used[$cid] = array();
        $used[$cid][$n] = true;
    }
    return $used;
}

// Игроки без номера, у которых есть клуб.
function acn_targets($db) {
    $t = array();
    $r = mysql_query("
        SELECT p.id, p.name, p.club_id, c.name AS club
        FROM players p JOIN clubs c ON c.id = p.club_id
        WHERE (p.club_number IS NULL OR p.club_number = 0) AND p.club_id > 0
        ORDER BY c.name, p.name
    ", $db);
    if ($r) while ($row = mysql_fetch_assoc($r)) {
        $t[] = array('id' => intval($row['id']), 'name' => $row['name'], 'club_id' => intval($row['club_id']), 'club' => $row['club']);
    }
    return $t;
}

// Без клуба — только посчитать (пропускаем).
$clubless = 0;
$cl = mysql_query("SELECT COUNT(*) c FROM players WHERE (club_number IS NULL OR club_number = 0) AND (club_id IS NULL OR club_id = 0)", $db);
if ($cl && ($row = mysql_fetch_assoc($cl))) $clubless = intval($row['c']);

$targets = acn_targets($db);

// ── Применение ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $used = acn_used_map($db);
    $assigned = 0;
    mysql_query("START TRANSACTION", $db);
    foreach ($targets as $t) {
        $cid = $t['club_id'];
        if (!isset($used[$cid])) $used[$cid] = array();
        // свободные номера 1..99 в этом клубе
        $free = array();
        for ($n = 1; $n <= 99; $n++) if (!isset($used[$cid][$n])) $free[] = $n;
        if (empty($free)) { $skipped_full++; continue; }
        $num = $free[mt_rand(0, count($free) - 1)];
        $ok = mysql_query("UPDATE players SET club_number = $num WHERE id = " . intval($t['id']) . " AND (club_number IS NULL OR club_number = 0)", $db);
        if ($ok && mysql_affected_rows($db) > 0) {
            $used[$cid][$num] = true;
            $assigned++;
            $report[] = array('name' => $t['name'], 'club' => $t['club'], 'num' => $num);
        }
    }
    mysql_query("COMMIT", $db);
    $message = "Назначены номера: $assigned." . ($skipped_full > 0 ? " Пропущено (в клубе нет свободных номеров): $skipped_full." : '');
    $message_type = 'success';

    // перечитываем остаток
    $targets = acn_targets($db);
}

admin_page_start('Номера игроков (club_number)', 'Случайный свободный номер 1–99 в пределах клуба тем, у кого его нет.');
?>
<style>
.acn-summary { display:flex; gap:10px; flex-wrap:wrap; margin:6px 0 14px; }
.acn-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.acn-badge b { display:block; font-size:18px; margin-top:2px; }
.acn-badge.warn b { color:#ffb84d; }
.acn-list { max-height:340px; overflow:auto; border:1px solid var(--border-subtle); border-radius:10px; margin-top:8px; }
.acn-list td, .acn-list th { padding:6px 10px; font-size:13px; }
.mono { font-family:var(--font-mono); }
.num { font-family:var(--font-mono); font-weight:700; color:#b5ff3b; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <div class="acn-summary">
        <div class="acn-badge">Без номера (с клубом)<b><?php echo count($targets); ?></b></div>
        <div class="acn-badge <?php echo $clubless > 0 ? 'warn' : ''; ?>">Без клуба (пропуск)<b><?php echo $clubless; ?></b></div>
    </div>
    <p class="muted" style="font-size:12px;margin-top:-4px;">
        Номер случайный 1–99, но <b>уникальный в клубе</b> — не пересекается с уже занятыми. Заполняются только пустые (NULL или 0).
        Игроки без клуба пропускаются — для них правило «свободно в клубе» неприменимо.
    </p>

    <?php if (!empty($report)): ?>
    <details open>
        <summary style="cursor:pointer;font-weight:600;padding:8px 0;">Назначено в этот раз — <?php echo count($report); ?></summary>
        <div class="acn-list">
            <table>
                <thead><tr><th>Игрок</th><th>Клуб</th><th>Номер</th></tr></thead>
                <tbody>
                <?php foreach ($report as $r): ?>
                    <tr><td><?php echo admin_h($r['name']); ?></td><td class="muted"><?php echo admin_h($r['club']); ?></td><td class="num"><?php echo intval($r['num']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php endif; ?>

    <?php if (count($targets) > 0): ?>
        <form method="post" style="margin:10px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Назначить случайные свободные номера <?php echo count($targets); ?> игрокам?');">
                <i class="fa-solid fa-hashtag"></i> Назначить номера (<?php echo count($targets); ?>)
            </button>
        </form>
        <div class="acn-list">
            <table>
                <thead><tr><th>player.id</th><th>Игрок</th><th>Клуб</th></tr></thead>
                <tbody>
                <?php foreach ($targets as $t): ?>
                    <tr><td class="mono">#<?php echo $t['id']; ?></td><td><?php echo admin_h($t['name']); ?></td><td class="muted"><?php echo admin_h($t['club']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="muted">✅ Игроков с клубом без номера нет.</p>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
