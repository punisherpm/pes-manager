<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/db.php';
require_once '../includes/io_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    header('Location: ../index.php');
    exit;
}

$error   = '';
$success = '';

$form_username = '';
$form_role     = 'user';
$form_club_id  = 0;
$form_vk       = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form_username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $password      = isset($_POST['password']) ? $_POST['password'] : '';
    $confirm       = isset($_POST['confirm'])  ? $_POST['confirm']  : '';
    $form_role     = isset($_POST['role'])     ? $_POST['role']     : 'user';
    $form_club_id  = intval(isset($_POST['club_id']) ? $_POST['club_id'] : 0);
    $form_vk       = trim(isset($_POST['vk_url']) ? $_POST['vk_url'] : '');

    if (!in_array($form_role, array('user', 'moderator', 'admin'), true)) {
        $form_role = 'user';
    }

    if ($form_username === '' || !preg_match('/^[A-Za-z0-9_.\-]{3,32}$/u', $form_username)) {
        $error = 'Логин: 3–32 символа, латиница/цифры/«_.-».';
    } elseif (strlen($password) < 6) {
        $error = 'Пароль должен содержать минимум 6 символов.';
    } elseif ($password !== $confirm) {
        $error = 'Пароли не совпадают.';
    } else {
        $username_sql = mysql_real_escape_string($form_username);
        $dup_res = mysql_query("SELECT id FROM users WHERE username = '$username_sql' LIMIT 1", $db);
        if ($dup_res && mysql_num_rows($dup_res) > 0) {
            $error = 'Пользователь с таким логином уже существует.';
        } else {
            // Соль в стиле vBulletin: случайные печатаемые символы.
            $salt = '';
            for ($i = 0; $i < 10; $i++) {
                $salt .= chr(mt_rand(33, 126));
            }
            $hash = md5(md5($password) . $salt);
            $hash_sql = mysql_real_escape_string($hash);
            $salt_sql = mysql_real_escape_string($salt);
            $role_sql = mysql_real_escape_string($form_role);
            $club_sql = $form_club_id > 0 ? $form_club_id : 'NULL';

            $vk_sql = 'NULL';
            if ($form_vk !== '') {
                if (!preg_match('~^https?://~i', $form_vk)) $form_vk = 'https://' . $form_vk;
                $vk_sql = "'" . mysql_real_escape_string($form_vk) . "'";
            }

            $sql = "INSERT INTO users (username, password, salt, role, club_id, vk_url)
                    VALUES ('$username_sql', '$hash_sql', '$salt_sql', '$role_sql', $club_sql, $vk_sql)";
            if (mysql_query($sql, $db)) {
                $success = 'Пользователь «' . htmlspecialchars($form_username, ENT_QUOTES, 'UTF-8') . '» создан.';
                // Новый тренер сел в клуб — снимаем замены (ИО), открытые из-за отсутствия тренера.
                if ($form_club_id > 0) {
                    $new_uid = (int)mysql_insert_id($db);
                    if ($new_uid > 0) {
                        pm5_io_revoke_on_manager_assigned(
                            $pdo, $db, 'club', $form_club_id, $new_uid, 0,
                            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0
                        );
                    }
                }
                $form_username = '';
                $form_role     = 'user';
                $form_club_id  = 0;
                $form_vk       = '';
            } else {
                $error = 'Ошибка БД: ' . mysql_error($db);
            }
        }
    }
}

$clubs = array();
$res = mysql_query('SELECT id, name FROM clubs WHERE league_id IS NOT NULL ORDER BY name ASC', $db);
while ($club = mysql_fetch_assoc($res)) {
    $clubs[$club['id']] = $club['name'];
}

admin_page_start('Создать пользователя', 'Регистрация нового пользователя с привязкой клуба и ролью.');
?>
<section class="panel">
    <?php if ($error): ?>
        <div class="notice notice-error"><?php echo admin_h($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="notice notice-success"><?php echo admin_h($success); ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="off">
        <label for="username">Логин</label>
        <input type="text" id="username" name="username" value="<?php echo admin_h($form_username); ?>" autocomplete="off">

        <label for="password">Пароль</label>
        <input type="password" id="password" name="password" autocomplete="new-password">

        <label for="confirm">Подтвердить пароль</label>
        <input type="password" id="confirm" name="confirm" autocomplete="new-password">

        <label for="role">Роль</label>
        <select id="role" name="role">
            <option value="user"      <?php echo $form_role === 'user'      ? 'selected' : ''; ?>>пользователь</option>
            <option value="moderator" <?php echo $form_role === 'moderator' ? 'selected' : ''; ?>>модератор</option>
            <option value="admin"     <?php echo $form_role === 'admin'     ? 'selected' : ''; ?>>админ</option>
        </select>

        <label for="club_id">Клуб (необязательно)</label>
        <select id="club_id" name="club_id">
            <option value="0">— Не привязан —</option>
            <?php foreach ($clubs as $id => $name): ?>
                <option value="<?php echo intval($id); ?>" <?php echo $form_club_id === intval($id) ? 'selected' : ''; ?>>
                    <?php echo admin_h($name); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="vk_url">Ссылка ВКонтакте</label>
        <input type="url" id="vk_url" name="vk_url" value="<?php echo admin_h($form_vk); ?>" placeholder="https://vk.com/...">

        <div class="actions">
            <button class="btn btn-primary" type="submit">Создать пользователя</button>
        </div>
    </form>
</section>
<?php admin_page_end(); ?>
