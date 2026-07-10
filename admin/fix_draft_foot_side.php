<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Починка foot_side/pitch_side у драфтовых игроков:
//  1) перенос foot_side -> pitch_side (там лежала сторона) для драфтовых,
//     у кого pitch_side пуст; foot_side при этом очищается;
//  2) ручная простановка ноги (R/L) — список с ссылками на sofifa.
// Только задрафтованные: transfer_type LIKE 'draft%'.
// ─────────────────────────────────────────────────────────────────────────

$DRAFT_IN = "id IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')";

$message = '';
$message_type = '';

// ── Действие 1: перенос foot_side -> pitch_side ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['backfill'])) {
    $ok = mysql_query("
        UPDATE players
        SET pitch_side = foot_side, foot_side = NULL
        WHERE (pitch_side IS NULL OR pitch_side = '')
          AND foot_side IS NOT NULL AND foot_side <> ''
          AND $DRAFT_IN
    ", $db);
    if ($ok) {
        $message = 'Перенесено foot_side → pitch_side у ' . mysql_affected_rows($db) . ' драфтовых игроков. Теперь проставь ногу.';
        $message_type = 'success';
    } else {
        $message = 'Ошибка переноса: ' . mysql_error($db);
        $message_type = 'error';
    }
}

// ── Действие 2: сохранение ноги (R/L) ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_foot']) && isset($_POST['foot']) && is_array($_POST['foot'])) {
    $saved = 0; $bad = 0;
    mysql_query("START TRANSACTION", $db);
    foreach ($_POST['foot'] as $pid => $val) {
        $pid = intval($pid);
        $v = strtoupper(trim((string)$val));
        if ($v === '') continue;            // пустые — пропускаем
        if ($v !== 'R' && $v !== 'L') { $bad++; continue; }
        // обновляем только драфтового игрока
        mysql_query("UPDATE players SET foot_side = '$v' WHERE id = $pid AND $DRAFT_IN", $db);
        if (mysql_affected_rows($db) > 0) $saved++;
    }
    mysql_query("COMMIT", $db);
    $message = "Сохранено ног: $saved." . ($bad > 0 ? " Пропущено некорректных (не R/L): $bad." : '');
    $message_type = $bad > 0 ? 'info' : 'success';
}

// ── Счётчики и список ─────────────────────────────────────────────────────
// Кандидаты на перенос: драфтовые с пустым pitch_side и непустым foot_side.
$backfill_count = 0;
$bc = mysql_query("
    SELECT COUNT(*) c FROM players
    WHERE (pitch_side IS NULL OR pitch_side = '')
      AND foot_side IS NOT NULL AND foot_side <> ''
      AND $DRAFT_IN
", $db);
if ($bc && ($row = mysql_fetch_assoc($bc))) $backfill_count = intval($row['c']);

// Список: драфтовые с пустой ногой (foot_side) — их и заполняем.
$rows = array();
$q = mysql_query("
    SELECT id, name, id_sofifa, pitch_side
    FROM players
    WHERE (foot_side IS NULL OR foot_side = '')
      AND $DRAFT_IN
    ORDER BY name ASC
", $db);
if ($q) {
    while ($r = mysql_fetch_assoc($q)) $rows[] = $r;
}

admin_page_start('Нога драфтовых (foot_side)', 'Перенос стороны в pitch_side и ручная простановка ноги R/L по sofifa.');
?>
<style>
.ffs-note { margin:0 0 14px; font-size:13px; color:var(--text-muted); }
.ffs-list { margin-top:10px; }
.ffs-list table { width:100%; }
.ffs-list td, .ffs-list th { padding:8px 10px; font-size:13px; }
.ffs-input {
    width:54px; text-align:center; text-transform:uppercase;
    font-family:var(--font-mono); font-weight:700; letter-spacing:1px;
}
.mono { font-family:var(--font-mono); }
.pill { display:inline-block; padding:2px 9px; border-radius:999px; font-size:11px; background:rgba(96,165,250,0.15); color:#9cc2ff; }
.sticky-save { position:sticky; bottom:0; padding:14px 0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); }
.count-pill { display:inline-block; padding:4px 10px; border-radius:8px; background:rgba(181,255,59,0.12); color:#b5ff3b; font-size:12px; font-weight:700; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : ($message_type === 'error' ? 'error' : 'info'); ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <!-- Шаг 1: перенос -->
    <h3>Шаг 1. Перенести foot_side → pitch_side</h3>
    <p class="ffs-note">
        У драфтовых игроков в <span class="mono">foot_side</span> ошибочно лежала сторона. Переносим её в
        <span class="mono">pitch_side</span> (только там, где <span class="mono">pitch_side</span> ещё пуст),
        а <span class="mono">foot_side</span> очищаем — ногу проставишь вручную ниже.
    </p>
    <?php if ($backfill_count > 0): ?>
        <form method="post" style="margin-bottom:6px;">
            <input type="hidden" name="backfill" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Перенести foot_side → pitch_side у <?php echo $backfill_count; ?> игроков?');">
                <i class="fa-solid fa-right-left"></i> Перенести (<?php echo $backfill_count; ?>)
            </button>
        </form>
    <?php else: ?>
        <p class="ffs-note">✅ Переносить нечего — у всех драфтовых <span class="mono">pitch_side</span> уже заполнен (или нет кандидатов).</p>
    <?php endif; ?>

    <!-- Шаг 2: простановка ноги -->
    <h3 style="margin-top:24px;">Шаг 2. Проставить ногу (R / L)</h3>
    <p class="ffs-note">
        Кликни по фамилии — откроется sofifa в новой вкладке. Посмотри игрока в конвертере, определи ногу и впиши
        <span class="mono">R</span> или <span class="mono">L</span>. Заполни сколько хочешь и жми «Сохранить».
        Сохранённые исчезнут из списка.
        <span class="count-pill">осталось: <?php echo count($rows); ?></span>
    </p>

    <?php if (empty($rows)): ?>
        <p class="ffs-note">✅ Драфтовых с пустой ногой нет — всё проставлено.</p>
    <?php else: ?>
    <form method="post">
        <input type="hidden" name="save_foot" value="1">
        <div class="ffs-list">
            <table>
                <thead>
                    <tr>
                        <th>Игрок (→ sofifa)</th>
                        <th>Сторона (pitch_side)</th>
                        <th>Нога (R / L)</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $pid = intval($r['id']);
                    $sofifa = intval($r['id_sofifa']);
                    $ps = ($r['pitch_side'] !== null && $r['pitch_side'] !== '') ? $r['pitch_side'] : '—';
                ?>
                    <tr>
                        <td>
                            <?php if ($sofifa > 0): ?>
                                <a href="https://sofifa.com/player/<?php echo $sofifa; ?>" target="_blank" rel="noopener">
                                    <?php echo admin_h($r['name']); ?>
                                    <i class="fa-solid fa-arrow-up-right-from-square" style="font-size:10px;opacity:.6;"></i>
                                </a>
                            <?php else: ?>
                                <?php echo admin_h($r['name']); ?>
                                <span class="ffs-note" style="font-size:11px;">(нет id_sofifa)</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="pill"><?php echo admin_h($ps); ?></span></td>
                        <td>
                            <input type="text" name="foot[<?php echo $pid; ?>]" maxlength="1"
                                   class="ffs-input" placeholder="—" autocomplete="off">
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="sticky-save">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Сохранить ноги</button>
        </div>
    </form>
    <?php endif; ?>
</section>

<script>
// Разрешаем вводить только R/L (любой регистр), приводим к верхнему.
document.querySelectorAll('.ffs-input').forEach(function(inp){
    inp.addEventListener('input', function(){
        var v = inp.value.toUpperCase().replace(/[^RL]/g, '');
        inp.value = v.slice(0, 1);
    });
});
</script>

<?php admin_page_end(); ?>
