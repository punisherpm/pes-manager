<?php
// Чат: общий для всех залогиненных пользователей.
// Эндпоинты:
//   GET  ?action=fetch&since=<id>  → JSON со всеми сообщениями id > since (макс 50)
//   POST ?action=post              → создать сообщение (поле body)
//   POST ?action=edit              → редактировать (id, body) — свои или admin/moderator
//   POST ?action=delete            → удалить (id) — свои или admin/moderator
//   POST ?action=clear             → очистить весь чат — только admin/moderator

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once 'includes/auth.php';
require_once 'includes/db.php';

if (!is_logged_in()) {
    echo json_encode(array('ok' => false, 'error' => 'not_logged_in'));
    exit;
}

$user_id = intval($_SESSION['user']['id']);
$role = isset($_SESSION['user']['role']) ? (string)$_SESSION['user']['role'] : '';
$is_priv = in_array($role, array('admin', 'moderator'), true);

// Lazy-создание таблицы (на случай если миграция не применялась)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        body VARCHAR(500) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        edited_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_created (created_at),
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Exception $e) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            body VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            edited_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_created (created_at),
            KEY idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    } catch (Exception $e2) {}
}

// Кодировка соединения — нужна для корректной записи emoji (4-байтовых UTF-8 символов)
try { $pdo->exec("SET NAMES utf8mb4"); } catch (Exception $e) {}

// Однократная проверка/миграция кодировки таблицы на utf8mb4 (раз в сессию)
if (empty($_SESSION['chat_charset_checked'])) {
    try {
        $row = $pdo->query("SHOW TABLE STATUS LIKE 'chat_messages'")->fetch();
        $collation = isset($row['Collation']) ? (string)$row['Collation'] : '';
        if ($collation && stripos($collation, 'utf8mb4') === false) {
            $pdo->exec("ALTER TABLE chat_messages CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        $_SESSION['chat_charset_checked'] = 1;
    } catch (Exception $e) {
        // не критично — просто пропускаем
    }
}

// Однократная миграция: добавить reply_to_id если ещё нет
if (empty($_SESSION['chat_reply_col_checked'])) {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM chat_messages LIKE 'reply_to_id'")->fetch();
        if (!$cols) {
            $pdo->exec("ALTER TABLE chat_messages ADD COLUMN reply_to_id INT UNSIGNED NULL DEFAULT NULL AFTER body, ADD KEY idx_reply (reply_to_id)");
        }
        $_SESSION['chat_reply_col_checked'] = 1;
    } catch (Exception $e) {}
}

function chat_clean_body($raw) {
    $b = trim((string)$raw);
    // Убрать управляющие символы (кроме переноса строк)
    $b = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $b);
    // Нормализовать пробельные последовательности (не убираем — пользователь мог захотеть)
    return $b;
}

function chat_validate_body($body) {
    // Стикер-сообщения: body = ":sticker:filename.ext"
    if (preg_match('~^:sticker:([A-Za-z0-9._\-]+\.(?:png|jpg|jpeg|gif|webp))$~i', $body, $m)) {
        $fname = $m[1];
        if (strpos($fname, '..') !== false) return 'bad_sticker';
        $path = __DIR__ . '/img/stickers/' . $fname;
        if (!is_file($path)) return 'sticker_not_found';
        return null;
    }
    $len = function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') : strlen($body);
    if ($len < 1) return 'too_short';
    if ($len > 500) return 'too_long';
    return null;
}

$action = isset($_REQUEST['action']) ? (string)$_REQUEST['action'] : '';

try {
    if ($action === 'fetch') {
        $since = isset($_GET['since']) ? intval($_GET['since']) : 0;
        $stmt = $pdo->prepare("
            SELECT m.id, m.user_id, m.body, m.created_at, m.edited_at, m.reply_to_id,
                   u.username,
                   c.id AS club_id, c.name AS club_name,
                   pm.body AS reply_body, pu.username AS reply_username
            FROM chat_messages m
            LEFT JOIN users u ON u.id = m.user_id
            LEFT JOIN clubs c ON c.id = u.club_id
            LEFT JOIN chat_messages pm ON pm.id = m.reply_to_id
            LEFT JOIN users pu ON pu.id = pm.user_id
            WHERE m.id > :since
            ORDER BY m.id DESC
            LIMIT 50
        ");
        $stmt->execute(array(':since' => $since));
        $rows = array_reverse($stmt->fetchAll());
        // Время хранится в МСК; отдаём клиенту уже в поясе пользователя,
        // чтобы JS-форматирование показывало его локальное время.
        foreach ($rows as &$_m) {
            if (!empty($_m['created_at'])) {
                $_m['created_at'] = pm5_format_dt($_m['created_at'], 'Y-m-d H:i:s');
            }
            if (!empty($_m['edited_at'])) {
                $_m['edited_at'] = pm5_format_dt($_m['edited_at'], 'Y-m-d H:i:s');
            }
        }
        unset($_m);
        echo json_encode(array(
            'ok' => true,
            'messages' => $rows,
            'me' => array('user_id' => $user_id, 'is_priv' => $is_priv)
        ));
        exit;
    }

    if ($action === 'post') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(array('ok' => false, 'error' => 'method'));
            exit;
        }
        $body = chat_clean_body(isset($_POST['body']) ? $_POST['body'] : '');
        $err = chat_validate_body($body);
        if ($err) { echo json_encode(array('ok' => false, 'error' => $err)); exit; }
        $reply_to = isset($_POST['reply_to_id']) ? intval($_POST['reply_to_id']) : 0;
        if ($reply_to > 0) {
            $chk = $pdo->prepare("SELECT id FROM chat_messages WHERE id = :id LIMIT 1");
            $chk->execute(array(':id' => $reply_to));
            if (!$chk->fetch()) $reply_to = 0; // родитель удалён — отбросим ссылку
        }
        $stmt = $pdo->prepare("INSERT INTO chat_messages (user_id, body, reply_to_id) VALUES (:uid, :body, :rid)");
        $stmt->execute(array(
            ':uid' => $user_id,
            ':body' => $body,
            ':rid' => ($reply_to > 0 ? $reply_to : null),
        ));
        echo json_encode(array('ok' => true, 'id' => intval($pdo->lastInsertId())));
        exit;
    }

    if ($action === 'edit') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(array('ok' => false, 'error' => 'method'));
            exit;
        }
        $id = intval(isset($_POST['id']) ? $_POST['id'] : 0);
        $body = chat_clean_body(isset($_POST['body']) ? $_POST['body'] : '');
        $err = chat_validate_body($body);
        if ($err || $id <= 0) { echo json_encode(array('ok' => false, 'error' => $err ? $err : 'bad_id')); exit; }

        // Проверим владельца
        $own = $pdo->prepare("SELECT user_id FROM chat_messages WHERE id = :id LIMIT 1");
        $own->execute(array(':id' => $id));
        $row = $own->fetch();
        if (!$row) { echo json_encode(array('ok' => false, 'error' => 'not_found')); exit; }
        if (intval($row['user_id']) !== $user_id && !$is_priv) {
            echo json_encode(array('ok' => false, 'error' => 'forbidden')); exit;
        }
        $upd = $pdo->prepare("UPDATE chat_messages SET body = :body, edited_at = NOW() WHERE id = :id");
        $upd->execute(array(':body' => $body, ':id' => $id));
        echo json_encode(array('ok' => true));
        exit;
    }

    if ($action === 'delete') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(array('ok' => false, 'error' => 'method'));
            exit;
        }
        $id = intval(isset($_POST['id']) ? $_POST['id'] : 0);
        if ($id <= 0) { echo json_encode(array('ok' => false, 'error' => 'bad_id')); exit; }
        $own = $pdo->prepare("SELECT user_id FROM chat_messages WHERE id = :id LIMIT 1");
        $own->execute(array(':id' => $id));
        $row = $own->fetch();
        if (!$row) { echo json_encode(array('ok' => false, 'error' => 'not_found')); exit; }
        if (intval($row['user_id']) !== $user_id && !$is_priv) {
            echo json_encode(array('ok' => false, 'error' => 'forbidden')); exit;
        }
        $del = $pdo->prepare("DELETE FROM chat_messages WHERE id = :id");
        $del->execute(array(':id' => $id));
        echo json_encode(array('ok' => true));
        exit;
    }

    if ($action === 'clear') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(array('ok' => false, 'error' => 'method'));
            exit;
        }
        if (!$is_priv) {
            echo json_encode(array('ok' => false, 'error' => 'forbidden')); exit;
        }
        $pdo->exec("DELETE FROM chat_messages");
        echo json_encode(array('ok' => true));
        exit;
    }

    echo json_encode(array('ok' => false, 'error' => 'unknown_action'));
} catch (PDOException $e) {
    echo json_encode(array('ok' => false, 'error' => 'db_error', 'message' => $e->getMessage()));
}
