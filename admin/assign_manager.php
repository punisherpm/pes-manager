<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/db_old.php';
require_once '../includes/io_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $club_id = isset($_POST['club_id']) ? intval($_POST['club_id']) : 0;
    $manager_id = isset($_POST['manager_id']) ? intval($_POST['manager_id']) : 0;

    // Текущий тренер клуба (для определения, изменился ли он)
    $cur = $pdo->prepare("SELECT manager_id FROM clubs WHERE id = ?");
    $cur->execute(array($club_id));
    $old_manager_id = intval($cur->fetchColumn());

    $res1 = mysql_query("UPDATE clubs SET manager_id = $manager_id WHERE id = $club_id", $db);
    if ($manager_id > 0) {
        $res2 = mysql_query("UPDATE users SET club_id = $club_id WHERE id = $manager_id", $db);
    } else {
        $res2 = mysql_query("UPDATE users SET club_id = NULL WHERE club_id = $club_id", $db);
    }

    if ($res1 && $res2) {
        // Ведение истории контрактов: закрыть прежний активный контракт и открыть новый
        if ($old_manager_id !== $manager_id) {
            if ($old_manager_id > 0) {
                $close = $pdo->prepare("
                    UPDATE manager_contracts
                    SET ended_at = NOW()
                    WHERE club_id = ? AND user_id = ? AND ended_at IS NULL
                ");
                $close->execute(array($club_id, $old_manager_id));
            }
            if ($manager_id > 0) {
                $open = $pdo->prepare("
                    INSERT INTO manager_contracts (user_id, club_id, started_at, ended_at)
                    VALUES (?, ?, NOW(), NULL)
                ");
                $open->execute(array($manager_id, $club_id));
            }
        }
        // Тренер появился — снимаем замены (ИО), открытые из-за его отсутствия.
        $io_cancelled = 0;
        if ($manager_id > 0) {
            $io_cancelled = pm5_io_revoke_on_manager_assigned(
                $pdo, $db, 'club', $club_id, $manager_id, $old_manager_id,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0
            );
        }
        $success = 'Тренер успешно ' . ($manager_id ? 'назначен.' : 'снят.');
        if ($io_cancelled > 0) $success .= ' Отменено замен (ИО): ' . $io_cancelled . '.';
    } else {
        $error = 'Ошибка при обновлении данных: ' . mysql_error($db);
    }
}

$clubs_res = mysql_query('SELECT clubs.id, clubs.name, clubs.manager_id, users.username FROM clubs LEFT JOIN users ON clubs.manager_id = users.id WHERE clubs.league_id IS NOT NULL ORDER BY clubs.name', $db);
$users_res = mysql_query('SELECT id, username FROM users ORDER BY username', $db);
$users = array();
while ($user = mysql_fetch_assoc($users_res)) {
    $users[] = $user;
}

admin_page_start('Назначение тренера', 'Назначение или снятие тренера для выбранного клуба.');
?>
<section class="panel">
    <?php if ($success): ?><div class="notice notice-success"><?php echo admin_h($success); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <form method="post">
        <div class="row">
            <div>
                <label for="club_id">Клуб</label>
                <select name="club_id" id="club_id" required>
                    <?php while ($club = mysql_fetch_assoc($clubs_res)): ?>
                        <option value="<?php echo intval($club['id']); ?>">
                            <?php
                            $club_text = $club['name'];
                            if (!empty($club['username'])) {
                                $club_text .= ' — Тренер: ' . $club['username'];
                            } else {
                                $club_text .= ' — Без тренера';
                            }
                            echo admin_h($club_text);
                            ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div>
                <label for="manager_id">Новый тренер</label>
                <select name="manager_id" id="manager_id" required>
                    <option value="0">— Снять тренера —</option>
                    <?php foreach ($users as $user): ?>
                        <option value="<?php echo intval($user['id']); ?>"><?php echo admin_h($user['username']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Применить</button></div>
    </form>
</section>
<?php admin_page_end(); ?>
