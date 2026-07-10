<?php
/**
 * Полный пересчёт рейтингов (admin-only).
 * Запускает pm5_recalculate_all_ratings — очищает таблицу ratings и
 * применяет вклад всех завершённых матчей с нуля.
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/rating_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$result_msg = '';
$result_err = '';
$processed  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'recalc' && isset($_POST['confirm']) && $_POST['confirm'] === 'yes') {
            $t0 = microtime(true);
            $processed = pm5_recalculate_all_ratings($pdo);
            $elapsed = round((microtime(true) - $t0) * 1000);
            $result_msg = "Пересчёт завершён. Обработано матчей: {$processed}. Длительность: {$elapsed} мс.";
        } elseif ($action === 'reset' && isset($_POST['confirm']) && $_POST['confirm'] === 'yes') {
            $deleted = $pdo->exec("DELETE FROM ratings");
            $result_msg = "Таблица рейтингов очищена. Удалено записей: " . intval($deleted) . ".";
        }
    } catch (Exception $e) {
        $result_err = 'Ошибка: ' . $e->getMessage();
    }
}

// Текущее состояние
$counts = $pdo->query("
    SELECT subject_type, scope, COUNT(*) AS cnt
    FROM ratings
    GROUP BY subject_type, scope
    ORDER BY subject_type, scope
")->fetchAll(PDO::FETCH_ASSOC);

admin_page_start('Пересчёт рейтингов', 'Полная регенерация таблицы ratings из истории матчей.');
?>
<section class="panel">
    <?php if ($result_msg): ?>
        <div class="notice notice-success"><?php echo admin_h($result_msg); ?></div>
    <?php endif; ?>
    <?php if ($result_err): ?>
        <div class="notice notice-error"><?php echo admin_h($result_err); ?></div>
    <?php endif; ?>

    <h3>Текущее состояние таблицы <code>ratings</code></h3>
    <?php if (!$counts): ?>
        <p>Таблица пуста.</p>
    <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Сущность</th><th>Scope</th><th>Записей</th></tr></thead>
            <tbody>
            <?php foreach ($counts as $c): ?>
                <tr>
                    <td><?php echo admin_h($c['subject_type']); ?></td>
                    <td><?php echo admin_h($c['scope']); ?></td>
                    <td><?php echo intval($c['cnt']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h3 style="margin-top:24px;">Запуск полного пересчёта</h3>
    <p>
        Действие очищает таблицу <code>ratings</code> и заново применяет
        вклад всех матчей со статусом <code>played</code>, <code>technical_home</code>,
        <code>technical_away</code>, <code>technical_both</code>.
        Это безопасно (включая снапшоты тренеров в <code>matches.home_manager_id/away_manager_id</code>),
        но требует времени пропорционально количеству матчей.
    </p>
    <form method="post" onsubmit="return confirm('Запустить полный пересчёт рейтингов?');" style="display:inline-block;margin-right:8px;">
        <input type="hidden" name="action" value="recalc">
        <input type="hidden" name="confirm" value="yes">
        <button class="btn btn-primary" type="submit">
            <i class="fas fa-rotate"></i> Пересчитать все рейтинги
        </button>
    </form>

    <form method="post" onsubmit="return confirm('Внимание! Это полностью очистит таблицу рейтингов. Восстановить можно через «Пересчитать». Продолжить?');" style="display:inline-block;">
        <input type="hidden" name="action" value="reset">
        <input type="hidden" name="confirm" value="yes">
        <button class="btn" style="background:rgba(255,92,92,0.15);border-color:rgba(255,92,92,0.4);color:#ff5c5c;" type="submit">
            <i class="fas fa-trash"></i> Обнулить рейтинги
        </button>
    </form>
</section>
<?php admin_page_end(); ?>
