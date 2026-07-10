<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    header('Location: ../index.php');
    exit;
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user_id  = intval(isset($_POST['user_id'])  ? $_POST['user_id']  : 0);
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $confirm  = isset($_POST['confirm'])  ? $_POST['confirm']  : '';

    if ($user_id <= 0) {
        $error = 'Выберите пользователя.';
    } elseif (strlen($password) < 6) {
        $error = 'Пароль должен содержать минимум 6 символов.';
    } elseif ($password !== $confirm) {
        $error = 'Пароли не совпадают.';
    } else {
        $res = mysql_query("SELECT id, username, salt FROM users WHERE id = $user_id LIMIT 1", $db);
        $user = $res ? mysql_fetch_assoc($res) : null;

        if (!$user) {
            $error = 'Пользователь не найден.';
        } else {
            $new_hash = md5(md5($password) . $user['salt']);
            $new_hash_sql = mysql_real_escape_string($new_hash);
            mysql_query("UPDATE users SET password = '$new_hash_sql' WHERE id = $user_id", $db);
            $success = 'Пароль пользователя «' . htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') . '» успешно изменён.';
        }
    }
}

$users = array();
$result = mysql_query('SELECT id, username FROM users ORDER BY username ASC', $db);
while ($row = mysql_fetch_assoc($result)) {
    $users[] = $row;
}

$selected_id = intval(isset($_POST['user_id']) ? $_POST['user_id'] : 0);

admin_page_start('Смена пароля', 'Установить новый пароль для любого пользователя.');
?>
<section class="panel">
    <?php if ($error): ?>
        <div class="notice notice-error"><?php echo admin_h($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="notice notice-success"><?php echo admin_h($success); ?></div>
    <?php endif; ?>

    <form method="post">
        <label for="user_id">Пользователь</label>
        <select id="user_id" name="user_id">
            <option value="0">— Выберите пользователя —</option>
            <?php foreach ($users as $u): ?>
                <option value="<?php echo intval($u['id']); ?>" <?php echo $selected_id === intval($u['id']) ? 'selected' : ''; ?>>
                    #<?php echo intval($u['id']); ?> — <?php echo admin_h($u['username']); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="password">Новый пароль</label>
        <input type="password" id="password" name="password" autocomplete="new-password">

        <label for="confirm">Подтвердить пароль</label>
        <input type="password" id="confirm" name="confirm" autocomplete="new-password">

        <div class="actions">
            <button class="btn btn-primary" type="submit">Сменить пароль</button>
        </div>
    </form>
</section>
<?php admin_page_end(); ?>
