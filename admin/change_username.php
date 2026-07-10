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
    $user_id     = intval(isset($_POST['user_id'])     ? $_POST['user_id']     : 0);
    $new_username = trim(isset($_POST['new_username']) ? (string)$_POST['new_username'] : '');

    if ($user_id <= 0) {
        $error = 'Выберите пользователя.';
    } elseif (strlen($new_username) < 3) {
        $error = 'Имя должно содержать минимум 3 символа.';
    } elseif (strlen($new_username) > 50) {
        $error = 'Имя слишком длинное (максимум 50 символов).';
    } elseif (!preg_match('/^[A-Za-zА-Яа-яЁё0-9_\-\.\s]+$/u', $new_username)) {
        $error = 'Имя может содержать только буквы, цифры, пробел, точку, дефис и подчёркивание.';
    } else {
        $res = mysql_query("SELECT id, username FROM users WHERE id = $user_id LIMIT 1", $db);
        $user = $res ? mysql_fetch_assoc($res) : null;

        if (!$user) {
            $error = 'Пользователь не найден.';
        } else {
            $name_esc = mysql_real_escape_string($new_username);
            $dup_res = mysql_query("SELECT id FROM users WHERE username = '$name_esc' AND id <> $user_id LIMIT 1", $db);
            if ($dup_res && mysql_num_rows($dup_res) > 0) {
                $error = 'Пользователь с таким именем уже существует.';
            } else {
                $old_name = $user['username'];
                $ok = mysql_query("UPDATE users SET username = '$name_esc' WHERE id = $user_id", $db);
                if (!$ok) {
                    $error = 'Не удалось обновить имя: ' . mysql_error($db);
                } else {
                    // Если меняем самому себе — обновим сессию, чтобы новое имя показалось сразу.
                    if (isset($_SESSION['user']['id']) && intval($_SESSION['user']['id']) === $user_id) {
                        $_SESSION['user']['username'] = $new_username;
                    }
                    $success = 'Имя пользователя изменено: «' . htmlspecialchars($old_name, ENT_QUOTES, 'UTF-8') . '» → «' . htmlspecialchars($new_username, ENT_QUOTES, 'UTF-8') . '».';
                }
            }
        }
    }
}

$users = array();
$result = mysql_query('SELECT id, username FROM users ORDER BY username ASC', $db);
while ($row = mysql_fetch_assoc($result)) {
    $users[] = $row;
}

$selected_id = intval(isset($_POST['user_id']) ? $_POST['user_id'] : 0);

admin_page_start('Смена имени', 'Изменить username любого пользователя.');
?>
<section class="panel">
    <?php if ($error): ?>
        <div class="notice notice-error"><?php echo admin_h($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="notice notice-success"><?php echo $success; ?></div>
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

        <label for="new_username">Новое имя</label>
        <input type="text" id="new_username" name="new_username" maxlength="50" autocomplete="off">

        <div class="actions">
            <button class="btn btn-primary" type="submit"><i class="fa fa-id-badge"></i> Сменить имя</button>
        </div>

        <div class="muted" style="margin-top:10px; font-size:11px;">
            3–50 символов: буквы (латиница/кириллица), цифры, пробел, точка, дефис, подчёркивание.
            Логин для входа поменяется. Пароль не затрагивается.
        </div>
    </form>
</section>
<?php admin_page_end(); ?>
