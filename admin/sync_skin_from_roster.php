<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Перенос ТОЛЬКО skin_color из pes_roster в players по совпадению id_pes.
// Остальные поля игроков не трогаются.
// ─────────────────────────────────────────────────────────────────────────

$fatal = '';

// Колонка players.skin_color должна существовать — создаём при отсутствии.
$res = mysql_query("SHOW COLUMNS FROM players LIKE 'skin_color'", $db);
if ($res === false) {
    $fatal = 'Ошибка чтения схемы players: ' . mysql_error($db);
} elseif (mysql_num_rows($res) === 0) {
    if (!mysql_query("ALTER TABLE players ADD COLUMN skin_color TINYINT NULL DEFAULT NULL", $db)) {
        $fatal = 'Не удалось добавить колонку players.skin_color: ' . mysql_error($db);
    }
}

// Реестр должен существовать.
if ($fatal === '') {
    $r = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
    if (!$r || mysql_num_rows($r) === 0) {
        $fatal = 'Таблица pes_roster не найдена. Сначала импортируй ids.csv в реестр.';
    }
}

$message = '';
$message_type = '';

// ── Применение ──────────────────────────────────────────────────────────────
if ($fatal === '' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $sql = "UPDATE players p
            JOIN pes_roster r ON r.id_pes = p.id_pes
            SET p.skin_color = r.skin_color
            WHERE p.id_pes IS NOT NULL AND r.skin_color IS NOT NULL";
    if (mysql_query($sql, $db)) {
        $affected = mysql_affected_rows($db);
        $message = 'Перенесено skin_color игрокам: ' . intval($affected) . '.';
        $message_type = 'success';
    } else {
        $message = 'Ошибка переноса: ' . mysql_error($db);
        $message_type = 'error';
    }
}

// ── Предпросмотр ──────────────────────────────────────────────────────────
function sc($db, $sql) {
    $r = mysql_query($sql, $db);
    if ($r && ($row = mysql_fetch_row($r))) return intval($row[0]);
    return 0;
}
$cnt_with_idpes = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players WHERE id_pes IS NOT NULL") : 0;
$cnt_match      = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players p JOIN pes_roster r ON r.id_pes = p.id_pes WHERE p.id_pes IS NOT NULL AND r.skin_color IS NOT NULL") : 0;
$cnt_no_idpes   = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players WHERE id_pes IS NULL") : 0;
$cnt_no_skin    = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players p JOIN pes_roster r ON r.id_pes = p.id_pes WHERE p.id_pes IS NOT NULL AND r.skin_color IS NULL") : 0;

admin_page_start('Перенос цвета кожи из реестра', 'pes_roster.skin_color → players.skin_color по id_pes (только это поле).');
?>
<style>
.s-summary { display:flex; gap:10px; flex-wrap:wrap; margin:6px 0 16px; }
.s-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.s-badge b { display:block; font-size:18px; margin-top:2px; }
.s-badge.ok b { color:#9cff7a; }
.s-badge.warn b { color:#ffb84d; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <?php if ($fatal !== ''): ?>
        <div class="notice notice-error"><?php echo admin_h($fatal); ?></div>
    <?php else: ?>

        <div class="s-summary">
            <div class="s-badge">Игроков с id_pes<b><?php echo $cnt_with_idpes; ?></b></div>
            <div class="s-badge ok">Получат цвет кожи<b><?php echo $cnt_match; ?></b></div>
            <div class="s-badge <?php echo $cnt_no_skin > 0 ? 'warn' : ''; ?>">Совпали, но в реестре skin пуст<b><?php echo $cnt_no_skin; ?></b></div>
            <div class="s-badge <?php echo $cnt_no_idpes > 0 ? 'warn' : ''; ?>">Без id_pes (пропуск)<b><?php echo $cnt_no_idpes; ?></b></div>
        </div>
        <p class="muted" style="font-size:12px;margin-top:-6px;">
            Переносится только <b>skin_color</b> по совпадению <span style="font-family:var(--font-mono)">id_pes</span>.
            Прочие поля игроков не затрагиваются. Если в реестре skin пуст — игрок пропускается (старое значение сохраняется).
        </p>

        <form method="post" style="margin:8px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Перенести цвет кожи <?php echo $cnt_match; ?> игрокам?');">
                <i class="fa-solid fa-droplet"></i> Перенести (<?php echo $cnt_match; ?>)
            </button>
        </form>

    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
