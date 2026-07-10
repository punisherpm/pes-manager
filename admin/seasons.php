<?php
require_once '../includes/auth.php';
require_once '../includes/premium_results.php';
require_once '../includes/upgrade_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    try {
        if ($action === 'create') {
            $name = isset($_POST['name']) ? trim($_POST['name']) : '';
            $start_date = isset($_POST['start_date']) ? trim($_POST['start_date']) : '';

            if ($name === '' || $start_date === '') {
                throw new Exception('Название и дата начала обязательны.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
                throw new Exception('Некорректный формат даты.');
            }

            $stmt = $pdo->prepare("INSERT INTO seasons (name, status, start_date, created_at)
                                   VALUES (?, 'active', ?, NOW())");
            $stmt->execute(array($name, $start_date));
            $new_id = intval($pdo->lastInsertId());
            // Засчитать сезон в стаж тренеров клубов и сборных
            pm5_advance_tenure($pdo, $new_id);
            pm5_advance_nt_tenure($pdo, $new_id);
            header('Location: season_schedule.php?season_id=' . $new_id . '&created=1');
            exit;

        } elseif ($action === 'finish') {
            $season_id = intval($_POST['season_id']);

            $check = $pdo->prepare("SELECT COUNT(*) FROM competitions
                                    WHERE season_id = ? AND status NOT IN ('finished','archived')");
            $check->execute(array($season_id));
            $unfinished = (int)$check->fetchColumn();

            if ($unfinished > 0) {
                throw new Exception('Нельзя закрыть сезон: есть ' . $unfinished
                    . ' незавершённых соревнований. Сначала завершите их.');
            }

            $stmt = $pdo->prepare("UPDATE seasons SET status='finished', end_date=CURDATE()
                                   WHERE id = ? AND status='active'");
            $stmt->execute(array($season_id));
            $message = 'Сезон закрыт.';
            // Сгорание неиспользованных очков прокачек этого сезона.
            $burned = pm5_upg_burn_season($pdo, $season_id, intval($_SESSION['user']['id']));
            if ($burned > 0) {
                $message .= ' Сожжены неиспользованные очки прокачек у ' . $burned . ' субъектов.';
            }

        } elseif ($action === 'archive') {
            $season_id = intval($_POST['season_id']);
            $stmt = $pdo->prepare("UPDATE seasons SET status='archived'
                                   WHERE id = ? AND status='finished'");
            $stmt->execute(array($season_id));
            $message = 'Сезон архивирован.';

        } elseif ($action === 'reactivate') {
            $season_id = intval($_POST['season_id']);
            $stmt = $pdo->prepare("UPDATE seasons SET status='active', end_date=NULL
                                   WHERE id = ? AND status='finished'");
            $stmt->execute(array($season_id));
            $message = 'Сезон возвращён в активные.';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$seasons = $pdo->query("
    SELECT s.*,
           (SELECT COUNT(*) FROM competitions c WHERE c.season_id = s.id) AS competitions_count,
           (SELECT COUNT(*) FROM competitions c WHERE c.season_id = s.id AND c.status='active') AS active_count,
           (SELECT MAX(sw.date_to) FROM season_weeks sw WHERE sw.season_id = s.id) AS planned_end_date
    FROM seasons s
    ORDER BY s.start_date DESC, s.id DESC
")->fetchAll();

admin_page_start('Сезоны', 'Создание, закрытие и архивация сезонов матч-центра.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <h3>Создать сезон</h3>
    <form method="post">
        <input type="hidden" name="action" value="create">
        <div class="row">
            <div>
                <label for="name">Название</label>
                <input type="text" name="name" id="name" placeholder="Сезон 1 / 2025/26" required>
            </div>
            <div>
                <label for="start_date">Дата начала</label>
                <input type="date" name="start_date" id="start_date" value="<?php echo date('Y-m-d'); ?>" required>
            </div>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Создать сезон</button></div>
    </form>
</section>

<section class="panel">
    <h3>Список сезонов</h3>
    <?php if (!$seasons): ?>
        <div class="muted">Сезонов пока нет.</div>
    <?php else: ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Название</th>
            <th>Статус</th>
            <th>Начало</th>
            <th>Окончание</th>
            <th>Соревнований</th>
            <th>Действия</th>
        </tr>
        <?php foreach ($seasons as $s): ?>
            <tr>
                <td><?php echo (int)$s['id']; ?></td>
                <td><?php echo admin_h($s['name']); ?></td>
                <td><?php echo admin_h($s['status']); ?></td>
                <td><?php echo admin_h($s['start_date']); ?></td>
                <td>
                    <?php if ($s['end_date']): ?>
                        <?php echo admin_h($s['end_date']); ?>
                    <?php elseif (!empty($s['planned_end_date'])): ?>
                        <?php echo admin_h($s['planned_end_date']); ?>
                        <span class="muted" style="font-size:11px;">(план)</span>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
                <td>
                    <?php echo (int)$s['competitions_count']; ?>
                    <?php if ((int)$s['active_count'] > 0): ?>
                        <span class="muted">(активных: <?php echo (int)$s['active_count']; ?>)</span>
                    <?php endif; ?>
                </td>
                <td>
                    <a class="btn" style="padding:5px 10px; font-size:13px;" href="season_schedule.php?season_id=<?php echo (int)$s['id']; ?>">Расписание</a>
                    <a class="btn" style="padding:5px 10px; font-size:13px;" href="upgrade_points.php?season_id=<?php echo (int)$s['id']; ?>"><i class="fa-solid fa-arrow-up-right-dots"></i> Очки прокачек</a>
                    <?php if ($s['status'] === 'active'): ?>
                        <form method="post" class="inline-form" onsubmit="return confirm('Закрыть сезон? Все соревнования должны быть завершены.');">
                            <input type="hidden" name="action" value="finish">
                            <input type="hidden" name="season_id" value="<?php echo (int)$s['id']; ?>">
                            <button class="btn" type="submit">Закрыть</button>
                        </form>
                    <?php elseif ($s['status'] === 'finished'): ?>
                        <form method="post" class="inline-form">
                            <input type="hidden" name="action" value="reactivate">
                            <input type="hidden" name="season_id" value="<?php echo (int)$s['id']; ?>">
                            <button class="btn" type="submit">Реактивировать</button>
                        </form>
                        <form method="post" class="inline-form" onsubmit="return confirm('Архивировать сезон?');">
                            <input type="hidden" name="action" value="archive">
                            <input type="hidden" name="season_id" value="<?php echo (int)$s['id']; ?>">
                            <button class="btn btn-danger" type="submit">В архив</button>
                        </form>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>
