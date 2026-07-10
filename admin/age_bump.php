<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

$message = '';
$message_type = '';

// Применяем +1 только по явному подтверждению (POST с галочкой), чтобы случайно
// не прибавить возраст дважды при перезагрузке страницы.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm']) && $_POST['confirm'] === 'yes') {
    if (mysql_query("UPDATE players SET age = age + 1 WHERE age IS NOT NULL", $db)) {
        $affected = mysql_affected_rows($db);
        $message = "Готово. Возраст +1 применён к строкам: {$affected}.";
        $message_type = 'success';
    } else {
        $message = 'Ошибка БД: ' . admin_h(mysql_error($db));
        $message_type = 'error';
    }
}

// Сводка по таблице
$total = 0; $null_age = 0;
$r = mysql_query("SELECT COUNT(*) AS c FROM players", $db);
if ($r && ($row = mysql_fetch_assoc($r))) $total = intval($row['c']);
$r = mysql_query("SELECT COUNT(*) AS c FROM players WHERE age IS NULL", $db);
if ($r && ($row = mysql_fetch_assoc($r))) $null_age = intval($row['c']);

admin_page_start('Возраст +1', 'Массовое увеличение возраста всех игроков на 1 год.');
?>
<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'error' ? 'error' : ($message_type === 'success' ? 'success' : 'info'); ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <div class="notice notice-info">
        Запрос: <code>UPDATE players SET age = age + 1 WHERE age IS NOT NULL</code><br>
        Затронет <b><?php echo $total - $null_age; ?></b> игроков с заполненным возрастом.
        <?php if ($null_age > 0): ?>
            Ещё <b><?php echo $null_age; ?></b> с пустым возрастом будут пропущены.
        <?php endif; ?>
        Всего в таблице: <b><?php echo $total; ?></b>.
    </div>

    <div class="notice notice-error" style="margin-top:8px;">
        ⚠️ Действие необратимо и применяется ко <b>всем</b> игрокам. Откатить нельзя — запускай один раз.
    </div>

    <form method="post" onsubmit="return confirm('Точно прибавить +1 к возрасту всех игроков? Это нельзя отменить.');" style="margin-top:14px;">
        <label style="display:flex; align-items:center; gap:8px; text-transform:none; letter-spacing:0; font-weight:500; color:var(--text-main);">
            <input type="checkbox" name="confirm" value="yes" required>
            Подтверждаю: прибавить +1 к возрасту всех игроков
        </label>
        <div class="actions">
            <button class="btn btn-danger" type="submit"><i class="fa-solid fa-arrow-up-9-1"></i> Применить возраст +1</button>
            <a class="btn" href="index.php">Отмена</a>
        </div>
    </form>
</section>

<?php admin_page_end(); ?>
