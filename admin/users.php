<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/db.php';
require_once '../includes/io_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    header('Location: ../index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['refresh_session'])) {
    $user_id = intval($_SESSION['user']['id']);
    $res = mysql_query("SELECT * FROM users WHERE id = $user_id", $db);
    if ($row = mysql_fetch_assoc($res)) {
        $_SESSION['user'] = $row;
        header('Location: users.php?session_refreshed=1');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['club'])) {
    foreach ($_POST['club'] as $user_id => $club_id) {
        $user_id = intval($user_id);
        $club_id = intval($club_id);
        // Прежний клуб тренера — для ведения истории контрактов (manager_contracts
        // → лента новостей «возглавил клуб»).
        $ocq = mysql_query("SELECT club_id FROM users WHERE id = $user_id", $db);
        $old_club = ($ocr = mysql_fetch_assoc($ocq)) ? intval($ocr['club_id']) : 0;
        if ($club_id <= 0) {
            mysql_query("UPDATE users SET club_id = NULL WHERE id = $user_id", $db);
            // Если этот пользователь был привязан как тренер к какому-то клубу — снимаем.
            mysql_query("UPDATE clubs SET manager_id = NULL WHERE manager_id = $user_id", $db);
            // Закрываем активный клубный контракт (увольнение).
            if ($old_club > 0) {
                mysql_query("UPDATE manager_contracts SET ended_at = NOW() WHERE user_id = $user_id AND club_id = $old_club AND ended_at IS NULL", $db);
            }
        } elseif ($club_id !== $old_club) {
            mysql_query("UPDATE users SET club_id = $club_id WHERE id = $user_id", $db);
            // История контрактов: закрыть прежний, открыть новый (попадёт в новости).
            if ($old_club > 0) {
                mysql_query("UPDATE manager_contracts SET ended_at = NOW() WHERE user_id = $user_id AND club_id = $old_club AND ended_at IS NULL", $db);
            }
            mysql_query("INSERT INTO manager_contracts (user_id, club_id, started_at, ended_at) VALUES ($user_id, $club_id, NOW(), NULL)", $db);
            // Тренер сел в клуб — снимаем замены (ИО), открытые из-за отсутствия тренера.
            pm5_io_revoke_on_manager_assigned(
                $pdo, $db, 'club', $club_id, $user_id, 0,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0
            );
        }
        // club_id === old_club → клуб не менялся, ничего не делаем
    }

    if (isset($_POST['role'])) {
        foreach ($_POST['role'] as $user_id => $role) {
            $user_id = intval($user_id);
            $role = in_array($role, array('user', 'moderator', 'admin'), true) ? $role : 'user';
            $role_sql = mysql_real_escape_string($role);
            mysql_query("UPDATE users SET role = '$role_sql' WHERE id = $user_id", $db);
        }
    }

    if (isset($_POST['vk'])) {
        foreach ($_POST['vk'] as $user_id => $url) {
            $user_id = intval($user_id);
            $url = trim($url);
            if ($url === '') {
                mysql_query("UPDATE users SET vk_url = NULL WHERE id = $user_id", $db);
            } else {
                // нормализуем: без схемы — добавляем https://
                if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
                $url_sql = mysql_real_escape_string($url);
                mysql_query("UPDATE users SET vk_url = '$url_sql' WHERE id = $user_id", $db);
            }
        }
    }

    header('Location: users.php?updated=1');
    exit;
}

$users = array();
$result = mysql_query('SELECT * FROM users ORDER BY id ASC', $db);
while ($row = mysql_fetch_assoc($result)) {
    $users[] = $row;
}

$clubs = array();
$res = mysql_query('SELECT * FROM clubs WHERE league_id IS NOT NULL ORDER BY name ASC', $db);
while ($club = mysql_fetch_assoc($res)) {
    $clubs[$club['id']] = $club['name'];
}

admin_page_start('Пользователи и роли', 'Привязка клубов и ролей пользователей.');
?>
<section class="panel">
    <?php if (isset($_GET['updated'])): ?><div class="notice notice-success">Изменения сохранены.</div><?php endif; ?>
    <?php if (isset($_GET['session_refreshed'])): ?><div class="notice notice-success">Сессия администратора обновлена.</div><?php endif; ?>

    <form method="post">
        <table>
            <tr>
                <th>ID</th>
                <th>Пользователь</th>
                <th>Клуб</th>
                <th>Ссылка VK</th>
                <th>Роль</th>
            </tr>
            <?php foreach ($users as $user): ?>
                <tr>
                    <td><?php echo intval($user['id']); ?></td>
                    <td><?php echo admin_h($user['username']); ?></td>
                    <td>
                        <select name="club[<?php echo intval($user['id']); ?>]">
                            <option value="0">— Не привязан —</option>
                            <?php foreach ($clubs as $id => $name): ?>
                                <option value="<?php echo intval($id); ?>" <?php echo intval($user['club_id']) === intval($id) ? 'selected' : ''; ?>>
                                    <?php echo admin_h($name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <?php if (intval($user['club_id']) > 0): ?>
                            <input type="url" name="vk[<?php echo intval($user['id']); ?>]"
                                   value="<?php echo admin_h(isset($user['vk_url']) ? $user['vk_url'] : ''); ?>"
                                   placeholder="https://vk.com/..." style="min-width:220px;">
                        <?php else: ?>
                            <span style="color:#888;">— нужен клуб —</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <label><input type="radio" name="role[<?php echo intval($user['id']); ?>]" value="user" <?php echo $user['role'] === 'user' ? 'checked' : ''; ?>> пользователь</label>
                        <label><input type="radio" name="role[<?php echo intval($user['id']); ?>]" value="moderator" <?php echo $user['role'] === 'moderator' ? 'checked' : ''; ?>> модератор</label>
                        <label><input type="radio" name="role[<?php echo intval($user['id']); ?>]" value="admin" <?php echo $user['role'] === 'admin' ? 'checked' : ''; ?>> админ</label>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Сохранить изменения</button>
        </div>
    </form>

    <form method="post" style="margin-top:8px;">
        <button class="btn" type="submit" name="refresh_session" value="1">Обновить мою сессию</button>
    </form>
</section>
<?php admin_page_end(); ?>
