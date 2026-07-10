<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) die('Доступ запрещён.');

// ─────────────────────────────────────────────────────────────────────────
// Дефолты PES-стилей/номеров для драфтовых игроков, которых нет в ids.csv:
//   dribble_style/free_kick_style/pk_style/drop_kick_style = 1,
//   international_number/classic_number = 0.
// Только драфтовые (transfer_type LIKE 'draft%'), только пустые поля (COALESCE).
// ─────────────────────────────────────────────────────────────────────────

$DRAFT_IN  = "id IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')";
$NULL_COND = "(dribble_style IS NULL OR free_kick_style IS NULL OR pk_style IS NULL OR drop_kick_style IS NULL OR international_number IS NULL OR classic_number IS NULL)";
$SET_DEFAULTS =
    "dribble_style = COALESCE(dribble_style, 1), " .
    "free_kick_style = COALESCE(free_kick_style, 1), " .
    "pk_style = COALESCE(pk_style, 1), " .
    "drop_kick_style = COALESCE(drop_kick_style, 1), " .
    "international_number = COALESCE(international_number, 0), " .
    "classic_number = COALESCE(classic_number, 0)";

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $ok = mysql_query("UPDATE players SET $SET_DEFAULTS WHERE $DRAFT_IN AND $NULL_COND", $db);
    if ($ok) {
        $message = 'Проставлены дефолты у ' . mysql_affected_rows($db) . ' драфтовых игроков (стили=1, номера=0).';
        $message_type = 'success';
    } else {
        $message = 'Ошибка: ' . mysql_error($db);
        $message_type = 'error';
    }
}

// список кандидатов
$rows = array();
$q = mysql_query("SELECT id, name, dribble_style, international_number, classic_number FROM players WHERE $DRAFT_IN AND $NULL_COND ORDER BY name", $db);
if ($q) while ($r = mysql_fetch_assoc($q)) $rows[] = $r;

admin_page_start('Дефолты стилей драфтов', 'Драфтовым без стилей/номеров: стили=1, international/classic=0.');
?>
<style>
.fd-list { max-height:360px; overflow:auto; border:1px solid var(--border-subtle); border-radius:10px; margin-top:10px; }
.fd-list td, .fd-list th { padding:6px 10px; font-size:13px; }
.mono { font-family:var(--font-mono); }
.count-pill { display:inline-block; padding:4px 10px; border-radius:8px; background:rgba(181,255,59,0.12); color:#b5ff3b; font-size:12px; font-weight:700; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>"><?php echo admin_h($message); ?></div>
    <?php endif; ?>

    <p class="muted" style="font-size:13px;">
        Драфтовые игроки (<span class="mono">transfer_type LIKE 'draft%'</span>), которых нет в <span class="mono">ids.csv</span>,
        остаются без стилей и номеров. Проставляем дефолты — только пустые поля (через <span class="mono">COALESCE</span>),
        существующие значения не трогаются.
        <span class="count-pill">кандидатов: <?php echo count($rows); ?></span>
    </p>

    <?php if (count($rows) > 0): ?>
        <form method="post" style="margin:8px 0;">
            <input type="hidden" name="apply" value="1">
            <button type="submit" class="btn btn-primary"
                onclick="return confirm('Проставить дефолты <?php echo count($rows); ?> драфтовым игрокам?');">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Проставить дефолты (<?php echo count($rows); ?>)
            </button>
        </form>
        <div class="fd-list">
            <table>
                <thead><tr><th>player.id</th><th>Имя</th><th>dribble_style</th><th>intl #</th><th>classic #</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="mono">#<?php echo intval($r['id']); ?></td>
                        <td><?php echo admin_h($r['name']); ?></td>
                        <td class="mono"><?php echo ($r['dribble_style'] === null) ? '—' : intval($r['dribble_style']); ?></td>
                        <td class="mono"><?php echo ($r['international_number'] === null) ? '—' : intval($r['international_number']); ?></td>
                        <td class="mono"><?php echo ($r['classic_number'] === null) ? '—' : intval($r['classic_number']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="muted">✅ Драфтовых без стилей/номеров нет — всё проставлено.</p>
    <?php endif; ?>

    <p class="muted" style="font-size:12px;margin-top:14px;">
        Новые драфты получают эти дефолты автоматически (см. <span class="mono">draft_create.php</span>).
    </p>
</section>

<?php admin_page_end(); ?>
