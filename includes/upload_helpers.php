<?php
/**
 * Match Center — загрузка скриншотов матчей.
 * Работает через PDO ($pdo), пишет в таблицу match_screenshots.
 */

if (!defined('PM5_SCREENSHOT_MAX_BYTES')) {
    define('PM5_SCREENSHOT_MAX_BYTES', 15 * 1024 * 1024); // 15 MB
}
if (!defined('PM5_SCREENSHOT_MAX_PER_MATCH')) {
    define('PM5_SCREENSHOT_MAX_PER_MATCH', 10);
}
if (!defined('PM5_SCREENSHOT_DIR')) {
    define('PM5_SCREENSHOT_DIR', 'uploads/screenshots');
}
if (!defined('PM5_SCREENSHOT_RATE_LIMIT')) {
    define('PM5_SCREENSHOT_RATE_LIMIT', 20);
}
if (!defined('PM5_SCREENSHOT_RATE_WINDOW')) {
    define('PM5_SCREENSHOT_RATE_WINDOW', 300);
}

/**
 * Определяет абсолютный путь к директории скриншотов относительно корня проекта.
 * Корень — родитель `includes/`.
 */
function pm5_screenshot_root_dir() {
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . PM5_SCREENSHOT_DIR;
}

/**
 * Определение типа изображения по сигнатуре (magic bytes).
 * Нужен как запасной путь, когда getimagesize не распознаёт формат
 * (на старом PHP это, в частности, WebP).
 *
 * @return string|null  'jpg' | 'png' | 'webp' | null
 */
function pm5_detect_image_signature($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $head = fread($fh, 12);
    fclose($fh);
    if ($head === false || strlen($head) < 12) return null;

    if (substr($head, 0, 3) === "\xFF\xD8\xFF") return 'jpg';                 // JPEG
    if (substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") return 'png';           // PNG
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {  // WebP
        return 'webp';
    }
    return null;
}

/**
 * Загрузка одного скриншота.
 *
 * @param PDO   $pdo
 * @param int   $match_id
 * @param array $file         Элемент $_FILES['...'] (tmp_name, name, size, error, type)
 * @param int   $uploaded_by  users.id
 * @return array { ok, error?, screenshot_id?, file_path? }
 */
function pm5_upload_screenshot($pdo, $match_id, $file, $uploaded_by) {
    $match_id    = intval($match_id);
    $uploaded_by = intval($uploaded_by);

    if ($match_id <= 0) {
        return array('ok' => false, 'error' => 'Некорректный ID матча.');
    }
    if ($uploaded_by <= 0) {
        return array('ok' => false, 'error' => 'Не указан загружающий пользователь.');
    }
    if (!is_array($file) || empty($file['tmp_name'])) {
        return array('ok' => false, 'error' => 'Файл не получен.');
    }

    $err_code = isset($file['error']) ? intval($file['error']) : UPLOAD_ERR_NO_FILE;
    if ($err_code !== UPLOAD_ERR_OK) {
        $map = array(
            UPLOAD_ERR_INI_SIZE   => 'Файл превышает лимит сервера.',
            UPLOAD_ERR_FORM_SIZE  => 'Файл превышает лимит формы.',
            UPLOAD_ERR_PARTIAL    => 'Файл загружен частично.',
            UPLOAD_ERR_NO_FILE    => 'Файл не выбран.',
            UPLOAD_ERR_NO_TMP_DIR => 'Нет временной директории на сервере.',
            UPLOAD_ERR_CANT_WRITE => 'Не удалось записать файл на сервер.',
            UPLOAD_ERR_EXTENSION  => 'Загрузка файла заблокирована расширением PHP.',
        );
        $msg = isset($map[$err_code]) ? $map[$err_code] : 'Ошибка загрузки файла.';
        return array('ok' => false, 'error' => $msg);
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        return array('ok' => false, 'error' => 'Подозрительный источник файла.');
    }

    $size = isset($file['size']) ? intval($file['size']) : filesize($file['tmp_name']);
    if ($size <= 0) {
        return array('ok' => false, 'error' => 'Файл пуст.');
    }
    if ($size > PM5_SCREENSHOT_MAX_BYTES) {
        return array('ok' => false, 'error' => 'Файл больше ' . (PM5_SCREENSHOT_MAX_BYTES / (1024 * 1024)) . ' МБ.');
    }

    // Проверяем существование матча
    $stmt = $pdo->prepare("SELECT id FROM matches WHERE id = ?");
    $stmt->execute(array($match_id));
    if (!$stmt->fetch()) {
        return array('ok' => false, 'error' => 'Матч не найден.');
    }

    // Лимит скриншотов на матч
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM match_screenshots WHERE match_id = ?");
    $stmt->execute(array($match_id));
    $count = intval($stmt->fetchColumn());
    if ($count >= PM5_SCREENSHOT_MAX_PER_MATCH) {
        return array('ok' => false, 'error' => 'Достигнут лимит скриншотов: ' . PM5_SCREENSHOT_MAX_PER_MATCH . '.');
    }

    // 9.6 — Rate limiting: макс. PM5_SCREENSHOT_RATE_LIMIT загрузок за PM5_SCREENSHOT_RATE_WINDOW секунд
    $rl_stmt = $pdo->prepare("
        SELECT COUNT(*) FROM match_screenshots
        WHERE uploaded_by = ? AND uploaded_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)
    ");
    $rl_stmt->execute(array($uploaded_by, PM5_SCREENSHOT_RATE_WINDOW));
    $recent_uploads = intval($rl_stmt->fetchColumn());
    if ($recent_uploads >= PM5_SCREENSHOT_RATE_LIMIT) {
        return array('ok' => false, 'error' => 'Слишком много загрузок. Подождите несколько минут.');
    }

    // Определяем тип: сначала getimagesize, при неудаче — по сигнатуре файла.
    // Старый PHP (этот сервер) не распознаёт WebP через getimagesize, поэтому
    // картинки WebP (часто с расширением .jpg) иначе ошибочно отклоняются.
    $ext = null;
    $info = @getimagesize($file['tmp_name']);
    if ($info !== false) {
        $by_type = array(
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
        );
        if (defined('IMAGETYPE_WEBP')) {
            $by_type[IMAGETYPE_WEBP] = 'webp';
        }
        $type = intval($info[2]);
        if (isset($by_type[$type])) {
            $ext = $by_type[$type];
        }
    }
    if ($ext === null) {
        $ext = pm5_detect_image_signature($file['tmp_name']); // jpg|png|webp|null
    }
    if ($ext === null) {
        return array('ok' => false, 'error' => 'Допустимы только изображения JPEG, PNG или WebP.');
    }

    // Создаём директорию uploads/screenshots/{match_id}/
    $root = pm5_screenshot_root_dir();
    $match_dir = $root . DIRECTORY_SEPARATOR . $match_id;
    if (!is_dir($match_dir) && !@mkdir($match_dir, 0755, true)) {
        return array('ok' => false, 'error' => 'Не удалось создать директорию для скриншотов.');
    }

    // Уникальное имя файла
    $rand = '';
    if (function_exists('random_bytes')) {
        $rand = bin2hex(random_bytes(4));
    } else {
        $rand = sprintf('%08x', mt_rand());
    }
    $basename = $match_id . '_' . time() . '_' . $rand . '.' . $ext;
    $target_abs = $match_dir . DIRECTORY_SEPARATOR . $basename;

    if (!@move_uploaded_file($file['tmp_name'], $target_abs)) {
        return array('ok' => false, 'error' => 'Не удалось сохранить файл.');
    }

    // Относительный путь, пригодный для <img src="..."> из корня проекта
    $rel_path = PM5_SCREENSHOT_DIR . '/' . $match_id . '/' . $basename;

    // sort_order = текущий count (новые в конец)
    $sort_order = $count;
    $now = date('Y-m-d H:i:s');

    try {
        $stmt = $pdo->prepare("
            INSERT INTO match_screenshots (match_id, file_path, uploaded_by, uploaded_at, sort_order)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute(array($match_id, $rel_path, $uploaded_by, $now, $sort_order));
        $screenshot_id = intval($pdo->lastInsertId());
    } catch (Exception $e) {
        @unlink($target_abs);
        return array('ok' => false, 'error' => 'Ошибка базы данных при сохранении скриншота.');
    }

    return array(
        'ok'            => true,
        'screenshot_id' => $screenshot_id,
        'file_path'     => $rel_path,
    );
}

/**
 * Удаление скриншота (файл + запись).
 *
 * @param PDO $pdo
 * @param int $screenshot_id
 * @return bool true если удалено (файл мог отсутствовать — не ошибка)
 */
function pm5_delete_screenshot($pdo, $screenshot_id) {
    $screenshot_id = intval($screenshot_id);
    if ($screenshot_id <= 0) return false;

    $stmt = $pdo->prepare("SELECT file_path FROM match_screenshots WHERE id = ?");
    $stmt->execute(array($screenshot_id));
    $row = $stmt->fetch();
    if (!$row) return false;

    $rel = $row['file_path'];

    // Проверка: путь должен начинаться с PM5_SCREENSHOT_DIR (защита от произвольного unlink)
    $prefix = PM5_SCREENSHOT_DIR . '/';
    if (strpos($rel, $prefix) === 0) {
        $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($abs)) {
            @unlink($abs);
        }
    }

    $del = $pdo->prepare("DELETE FROM match_screenshots WHERE id = ?");
    $del->execute(array($screenshot_id));

    return true;
}

// ─────────────────────────────────────────────
//  Доказательства к заявке о проблеме с матчем (вариант C)
// ─────────────────────────────────────────────

if (!defined('PM5_DISPUTE_DIR')) {
    define('PM5_DISPUTE_DIR', 'uploads/disputes');
}
if (!defined('PM5_DISPUTE_MAX_PER_NOTIF')) {
    define('PM5_DISPUTE_MAX_PER_NOTIF', 6);
}

/**
 * Загрузка одного скрина-доказательства к заявке (technical_notification_files).
 * Хранится отдельно от публичных скриншотов матча. Та же валидация изображений,
 * что и у pm5_upload_screenshot (JPEG/PNG/WebP, лимит размера).
 *
 * @return array { ok, error?, file_id?, file_path? }
 */
function pm5_upload_dispute_file($pdo, $notification_id, $file, $uploaded_by) {
    $notification_id = intval($notification_id);
    $uploaded_by     = intval($uploaded_by);

    if ($notification_id <= 0) return array('ok' => false, 'error' => 'Некорректная заявка.');
    if ($uploaded_by <= 0)     return array('ok' => false, 'error' => 'Не указан пользователь.');
    if (!is_array($file) || empty($file['tmp_name'])) {
        return array('ok' => false, 'error' => 'Файл не получен.');
    }

    $err_code = isset($file['error']) ? intval($file['error']) : UPLOAD_ERR_NO_FILE;
    if ($err_code !== UPLOAD_ERR_OK) {
        return array('ok' => false, 'error' => 'Ошибка загрузки файла.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return array('ok' => false, 'error' => 'Подозрительный источник файла.');
    }

    $size = isset($file['size']) ? intval($file['size']) : filesize($file['tmp_name']);
    if ($size <= 0) return array('ok' => false, 'error' => 'Файл пуст.');
    if ($size > PM5_SCREENSHOT_MAX_BYTES) {
        return array('ok' => false, 'error' => 'Файл больше ' . (PM5_SCREENSHOT_MAX_BYTES / (1024 * 1024)) . ' МБ.');
    }

    // Лимит файлов на заявку
    $cnt_stmt = $pdo->prepare("SELECT COUNT(*) FROM technical_notification_files WHERE notification_id = ?");
    $cnt_stmt->execute(array($notification_id));
    $count = intval($cnt_stmt->fetchColumn());
    if ($count >= PM5_DISPUTE_MAX_PER_NOTIF) {
        return array('ok' => false, 'error' => 'Достигнут лимит файлов: ' . PM5_DISPUTE_MAX_PER_NOTIF . '.');
    }

    // Тип изображения: getimagesize, затем по сигнатуре (для WebP на старом PHP).
    $ext = null;
    $info = @getimagesize($file['tmp_name']);
    if ($info !== false) {
        $by_type = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png');
        if (defined('IMAGETYPE_WEBP')) $by_type[IMAGETYPE_WEBP] = 'webp';
        $type = intval($info[2]);
        if (isset($by_type[$type])) $ext = $by_type[$type];
    }
    if ($ext === null) $ext = pm5_detect_image_signature($file['tmp_name']);
    if ($ext === null) {
        return array('ok' => false, 'error' => 'Допустимы только изображения JPEG, PNG или WebP.');
    }

    $root  = dirname(__DIR__) . DIRECTORY_SEPARATOR . PM5_DISPUTE_DIR;
    $ndir  = $root . DIRECTORY_SEPARATOR . $notification_id;
    if (!is_dir($ndir) && !@mkdir($ndir, 0755, true)) {
        return array('ok' => false, 'error' => 'Не удалось создать директорию для файлов.');
    }

    $rand = function_exists('random_bytes') ? bin2hex(random_bytes(4)) : sprintf('%08x', mt_rand());
    $basename   = $notification_id . '_' . time() . '_' . $rand . '.' . $ext;
    $target_abs = $ndir . DIRECTORY_SEPARATOR . $basename;

    if (!@move_uploaded_file($file['tmp_name'], $target_abs)) {
        return array('ok' => false, 'error' => 'Не удалось сохранить файл.');
    }

    $rel_path = PM5_DISPUTE_DIR . '/' . $notification_id . '/' . $basename;
    $now = date('Y-m-d H:i:s');

    try {
        $ins = $pdo->prepare("
            INSERT INTO technical_notification_files (notification_id, file_path, uploaded_by, created_at)
            VALUES (?, ?, ?, ?)
        ");
        $ins->execute(array($notification_id, $rel_path, $uploaded_by, $now));
        $file_id = intval($pdo->lastInsertId());
    } catch (Exception $e) {
        @unlink($target_abs);
        return array('ok' => false, 'error' => 'Ошибка БД при сохранении файла.');
    }

    return array('ok' => true, 'file_id' => $file_id, 'file_path' => $rel_path);
}
