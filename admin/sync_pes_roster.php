<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';
require_once '_pes_roster_fields.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Стадия 2: синхронизация players -> pes_roster.
// Обновляет всех игроков БД с id_pes (все поля ids.csv) и вставляет тех,
// кого в ростере нет (драфты). source='db', disposable сбрасывается в 0
// (слот теперь занят реальным игроком). Roster-only строки не трогаются.
// ─────────────────────────────────────────────────────────────────────────

$schema_err = '';
roster_ensure_schema($db, $schema_err);
$fatal = ($schema_err !== '') ? ('Ошибка схемы pes_roster: ' . $schema_err) : '';

// Колонки с одинаковыми именами в players и pes_roster (без club_team — он из clubs).
$same_cols = array_merge(
    array('name','nationality','foot_side','pitch_side','injury','position','positions_all'),
    array_keys($ROSTER_INT_COLS)
);

$message = '';
$message_type = '';

// ── Применение ────────────────────────────────────────────────────────────
if ($fatal === '' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $insert_cols = array('`id_pes`', '`club_team`');
    $select_vals = array('p.`id_pes`', 'c.name');
    $dup_set     = array('`club_team` = VALUES(`club_team`)');
    foreach ($same_cols as $col) {
        $insert_cols[] = "`$col`";
        $select_vals[] = "p.`$col`";
        $dup_set[]     = "`$col` = VALUES(`$col`)";
    }
    $insert_cols[] = '`source`';     $select_vals[] = "'db'";
    $insert_cols[] = '`updated_at`'; $select_vals[] = 'NOW()';
    $dup_set[] = "`source` = 'db'";
    $dup_set[] = "`disposable` = 0";
    $dup_set[] = "`updated_at` = NOW()";

    $sql = "INSERT INTO pes_roster (" . implode(',', $insert_cols) . ")\n"
         . "SELECT " . implode(',', $select_vals) . "\n"
         . "FROM players p LEFT JOIN clubs c ON c.id = p.club_id\n"
         . "WHERE p.id_pes IS NOT NULL\n"
         . "ON DUPLICATE KEY UPDATE " . implode(', ', $dup_set);

    mysql_query("START TRANSACTION", $db);
    $ok = mysql_query($sql, $db);
    if (!$ok) {
        mysql_query("ROLLBACK", $db);
        $message = 'Ошибка синхронизации, откат: ' . mysql_error($db);
        $message_type = 'error';
    } else {
        // Чистим осиротевшие db-строки: слоты, что когда-то были у игроков БД
        // (драфты со старым id_pes), но игрок сменил id_pes/удалён. Оригиналы
        // option-файла (source='roster') НЕ трогаем.
        mysql_query("DELETE FROM pes_roster WHERE source = 'db' AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)", $db);
        $orphans_removed = mysql_affected_rows($db);
        // перелинковка roster -> players
        mysql_query("UPDATE pes_roster SET linked_player_id = NULL", $db);
        mysql_query("UPDATE pes_roster r JOIN players p ON p.id_pes = r.id_pes AND p.name = r.name SET r.linked_player_id = p.id", $db);
        mysql_query("COMMIT", $db);
        $message = 'Синхронизация выполнена: данные игроков БД перенесены в реестр.'
                 . ($orphans_removed > 0 ? ' Удалено осиротевших слотов: ' . intval($orphans_removed) . '.' : '');
        $message_type = 'success';
    }
}

// ── Предпросмотр (счётчики) ───────────────────────────────────────────────
function sc($db, $sql) {
    $r = mysql_query($sql, $db);
    if ($r && ($row = mysql_fetch_row($r))) return intval($row[0]);
    return 0;
}
$cnt_syncable = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players WHERE id_pes IS NOT NULL") : 0;
$cnt_skipped  = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM players WHERE id_pes IS NULL") : 0;
$cnt_update   = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM pes_roster r WHERE r.id_pes IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)") : 0;
$cnt_insert   = $fatal === '' ? sc($db, "SELECT COUNT(*) FROM (SELECT DISTINCT p.id_pes FROM players p WHERE p.id_pes IS NOT NULL AND p.id_pes NOT IN (SELECT id_pes FROM pes_roster)) x") : 0;

// дубли id_pes среди игроков (рушат однозначность синка)
$dups = array();
if ($fatal === '') {
    $dq = mysql_query("SELECT id_pes, COUNT(*) c FROM players WHERE id_pes IS NOT NULL GROUP BY id_pes HAVING c > 1", $db);
    if ($dq) while ($row = mysql_fetch_assoc($dq)) $dups[] = $row;
}

admin_page_start('Синхр. реестра из БД', 'players → pes_roster: обновить своих и добавить драфтов (все поля ids.csv).');
?>
<style>
.s-summary { display:flex; gap:10px; flex-wrap:wrap; margin:6px 0 16px; }
.s-badge { padding:10px 14px; border-radius:12px; font-size:13px; border:1px solid rgba(255,255,255,0.08); background:rgba(5,6,10,0.45); }
.s-badge b { display:block; font-size:18px; margin-top:2px; }
.s-badge.ok b { color:#9cff7a; }
.s-badge.warn b { color:#ffb84d; }
.mono { font-family:var(--font-mono); }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <?php if ($fatal !== ''): ?>
        <div class="notice notice-error"><?php echo admin_h($fatal); ?></div>
    <?php else: ?>

        <div class="s-summary">
            <div class="s-badge">Игроков БД с id_pes<b><?php echo $cnt_syncable; ?></b></div>
            <div class="s-badge ok">Обновим в реестре<b><?php echo $cnt_update; ?></b></div>
            <div class="s-badge ok">Добавим в реестр<b><?php echo $cnt_insert; ?></b></div>
            <div class="s-badge <?php echo $cnt_skipped > 0 ? 'warn' : ''; ?>">Без id_pes (пропуск)<b><?php echo $cnt_skipped; ?></b></div>
        </div>
        <p class="muted" style="font-size:12px;margin-top:-6px;">
            Переносятся все поля ids.csv (позиции, скиллы, стили, номера, клуб/номер). Финансы и прочее, чего нет в ids.csv, — не входят.
            Roster-only игроки (которых нет в БД) не трогаются. <span class="mono">disposable</span> у занятых слотов сбрасывается в 0.
        </p>

        <?php if (!empty($dups)): ?>
        <div class="notice notice-error" style="font-size:12.5px;">
            ⚠ Найдены <b><?php echo count($dups); ?></b> дублирующихся id_pes среди игроков БД — синк по ним будет неоднозначным
            (победит произвольный). Стоит сначала разрулить. id_pes:
            <span class="mono"><?php
                $ids = array(); foreach ($dups as $d) $ids[] = intval($d['id_pes']) . '×' . intval($d['c']);
                echo admin_h(implode(', ', array_slice($ids, 0, 50)));
                if (count($dups) > 50) echo ' …';
            ?></span>
        </div>
        <?php endif; ?>

        <form method="post" style="margin:8px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Синхронизировать <?php echo $cnt_syncable; ?> игроков в реестр (обновить <?php echo $cnt_update; ?>, добавить <?php echo $cnt_insert; ?>)?');">
                <i class="fa-solid fa-rotate"></i> Синхронизировать (<?php echo $cnt_syncable; ?>)
            </button>
        </form>

        <p class="muted" style="font-size:12px;margin-top:14px;">
            После синка реестр содержит и roster-only игроков (из ids.csv), и всех своих/драфтов из БД.
            Готово к экспорту в CSV формата ids.csv:
        </p>
        <a class="btn btn-primary" href="export_roster_csv.php">
            <i class="fa-solid fa-file-arrow-down"></i> Скачать ростер в CSV (ids.csv формат)
        </a>

    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
