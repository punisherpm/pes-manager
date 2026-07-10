<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $league_id = isset($_POST['league_id']) ? intval($_POST['league_id']) : 0;
    $club_name = isset($_POST['club_name']) ? trim($_POST['club_name']) : '';

    if ($league_id > 0 && $club_name !== '') {
        $club_name_sql = mysql_real_escape_string($club_name);
        $res = mysql_query("INSERT INTO clubs (name, league_id) VALUES ('$club_name_sql', $league_id)", $db);
        if ($res) {
            $success = 'Клуб "' . $club_name . '" успешно добавлен.';
        } else {
            $error = 'Ошибка при добавлении клуба: ' . mysql_error($db);
        }
    } else {
        $error = 'Пожалуйста, заполните все поля.';
    }
}

$leagues_res = mysql_query('SELECT id, name FROM leagues ORDER BY name', $db);

admin_page_start('Добавить клуб', 'Создание нового клуба и привязка к лиге.');
?>
<section class="panel">
    <?php if ($success): ?><div class="notice notice-success"><?php echo admin_h($success); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <form method="post">
        <div class="row">
            <div>
                <label for="league_id">Лига</label>
                <select name="league_id" id="league_id" required>
                    <option value="">-- Выберите лигу --</option>
                    <?php while ($league = mysql_fetch_assoc($leagues_res)): ?>
                        <option value="<?php echo intval($league['id']); ?>"><?php echo admin_h($league['name']); ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div>
                <label for="club_name">Название клуба</label>
                <input type="text" name="club_name" id="club_name" required>
            </div>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Добавить клуб</button></div>
    </form>
</section>
<?php admin_page_end(); ?>
