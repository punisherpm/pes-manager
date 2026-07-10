<?php
/**
 * Модуль «Пресса» — хелперы: санитизация HTML (HTMLPurifier), загрузка
 * картинок/аудио, права, выборки. PHP 5.3-совместимо, PDO.
 */

if (!defined('PM5_PRESS_DIR'))            define('PM5_PRESS_DIR', 'uploads/press');
if (!defined('PM5_PRESS_IMG_MAX_BYTES'))  define('PM5_PRESS_IMG_MAX_BYTES', 4 * 1024 * 1024);   // 4 MB
if (!defined('PM5_PRESS_AUDIO_MAX_BYTES'))define('PM5_PRESS_AUDIO_MAX_BYTES', 15 * 1024 * 1024); // 15 MB
if (!defined('PM5_PRESS_MAX_AUDIO'))      define('PM5_PRESS_MAX_AUDIO', 5);   // аудио на статью
if (!defined('PM5_PRESS_RATE_LIMIT'))     define('PM5_PRESS_RATE_LIMIT', 30); // загрузок за окно
if (!defined('PM5_PRESS_RATE_WINDOW'))    define('PM5_PRESS_RATE_WINDOW', 600);
if (!defined('PM5_PRESS_COMMENT_COOLDOWN')) define('PM5_PRESS_COMMENT_COOLDOWN', 15); // сек между комментариями

function pm5_press_root_dir() {
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . PM5_PRESS_DIR;
}

/* ---------- Санитизация HTML статьи ---------- */

/**
 * Чистит HTML из TinyMCE: белый список тегов/атрибутов, разрешены iframe
 * только с YouTube/VK/Rutube (видео-эмбеды), <img> и <audio> — по src.
 */
function pm5_press_sanitize_html($html) {
    require_once dirname(__FILE__) . '/lib/htmlpurifier/HTMLPurifier.auto.php';

    $config = HTMLPurifier_Config::createDefault();
    $config->set('Core.Encoding', 'UTF-8');
    $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
    $config->set('Cache.SerializerPath', pm5_press_purifier_cache_dir());
    // Базовый набор + картинки. HTML5-теги (audio/iframe) добавляем вручную ниже.
    $config->set('HTML.Allowed',
        'p,br,strong,b,em,i,u,s,blockquote,q,code,pre,hr,'
        . 'h2,h3,h4,ul,ol,li,a[href|title],img[src|alt|title|width|height],'
        . 'table,thead,tbody,tr,th,td,span[style],div[style],figure,figcaption,iframe[src|width|height|allowfullscreen|frameborder]');
    $config->set('CSS.AllowedProperties', 'text-align,font-weight,font-style,text-decoration');
    $config->set('AutoFormat.RemoveEmpty', true);
    $config->set('HTML.SafeIframe', true);
    $config->set('URI.SafeIframeRegexp',
        '%^(https?:)?//(www\.youtube(-nocookie)?\.com/embed/|player\.vk\.com/|vk\.com/video_ext\.php|rutube\.ru/play/embed/)%');
    $config->set('Attr.AllowedFrameTargets', array('_blank'));

    // Кастомизация определения (аудио-тег) требует DefinitionID; при ЛЮБОМ
    // изменении настроек HTML.* выше — увеличить DefinitionRev, иначе
    // возьмётся закэшированное старое определение.
    $config->set('HTML.DefinitionID', 'pm5-press-article');
    $config->set('HTML.DefinitionRev', 1);

    // <audio> в HTMLPurifier из коробки нет — регистрируем.
    // null = определение уже в кэше (модифицировать не нужно).
    $def = $config->maybeGetRawHTMLDefinition();
    if ($def) {
        $audio = $def->addElement('audio', 'Block', 'Optional: #PCDATA | Flow', 'Common', array(
            'src' => 'URI', 'controls' => 'Bool#controls', 'preload' => 'Enum#auto,metadata,none',
        ));
        $audio->excludes = array('audio' => true);
    }

    $purifier = new HTMLPurifier($config);
    return $purifier->purify((string)$html);
}

/* Кэш-директория HTMLPurifier (иначе он пишет в свою папку внутри lib). */
function pm5_press_purifier_cache_dir() {
    $dir = dirname(__FILE__) . '/lib/htmlpurifier_cache';
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    return is_dir($dir) ? $dir : null;
}

/* ---------- Права ---------- */

function pm5_press_is_modadmin($role) {
    return in_array((string)$role, array('admin', 'moderator'), true);
}

/* Редактировать статью может автор, модератор и админ. */
function pm5_press_can_edit($article, $user_id, $role) {
    if (pm5_press_is_modadmin($role)) return true;
    return ((int)$article['author_id'] === (int)$user_id);
}

/* ---------- Загрузки ---------- */

/* Общая проверка $_FILES-элемента. Возвращает null или текст ошибки. */
function pm5_press__file_error($file, $max_bytes) {
    if (!is_array($file) || empty($file['tmp_name'])) return 'Файл не получен.';
    $err = isset($file['error']) ? intval($file['error']) : UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return 'Файл превышает лимит сервера.';
        if ($err === UPLOAD_ERR_NO_FILE) return 'Файл не выбран.';
        return 'Ошибка загрузки файла (код ' . $err . ').';
    }
    if (!is_uploaded_file($file['tmp_name'])) return 'Подозрительный источник файла.';
    $size = isset($file['size']) ? intval($file['size']) : intval(@filesize($file['tmp_name']));
    if ($size <= 0) return 'Файл пуст.';
    if ($size > $max_bytes) return 'Файл больше ' . round($max_bytes / 1048576) . ' МБ.';
    return null;
}

/* Rate limit по press_media. */
function pm5_press__rate_limited($pdo, $user_id) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM press_media WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL " . (int)PM5_PRESS_RATE_WINDOW . " SECOND)");
    $st->execute(array((int)$user_id));
    return ((int)$st->fetchColumn() >= PM5_PRESS_RATE_LIMIT);
}

/**
 * Загрузка картинки (в статью или обложка). kind: 'image'|'cover'.
 * Возвращает array(ok, error?, media_id?, file_path?).
 */
function pm5_press_upload_image($pdo, $file, $user_id, $kind, $article_id) {
    $kind = ($kind === 'cover') ? 'cover' : 'image';
    $e = pm5_press__file_error($file, PM5_PRESS_IMG_MAX_BYTES);
    if ($e !== null) return array('ok' => false, 'error' => $e);
    if (pm5_press__rate_limited($pdo, $user_id)) return array('ok' => false, 'error' => 'Слишком много загрузок — подождите немного.');

    $info = @getimagesize($file['tmp_name']);
    $ext = null;
    if ($info && isset($info[2])) {
        if ($info[2] === IMAGETYPE_JPEG) $ext = 'jpg';
        elseif ($info[2] === IMAGETYPE_PNG) $ext = 'png';
        elseif ($info[2] === IMAGETYPE_GIF) $ext = 'gif';
    }
    if ($ext === null && function_exists('pm5_detect_image_signature')) {
        $sig = pm5_detect_image_signature($file['tmp_name']);
        if ($sig === 'webp') $ext = 'webp';
        elseif ($sig !== null) $ext = $sig;
    }
    if ($ext === null) return array('ok' => false, 'error' => 'Не картинка (нужны JPG/PNG/GIF/WebP).');

    return pm5_press__store($pdo, $file, $user_id, $kind, $article_id, $ext);
}

/** Загрузка аудио (mp3). */
function pm5_press_upload_audio($pdo, $file, $user_id, $article_id) {
    $e = pm5_press__file_error($file, PM5_PRESS_AUDIO_MAX_BYTES);
    if ($e !== null) return array('ok' => false, 'error' => $e);
    if (pm5_press__rate_limited($pdo, $user_id)) return array('ok' => false, 'error' => 'Слишком много загрузок — подождите немного.');

    // mp3: сигнатура ID3 или MPEG-фрейм (0xFFEx/0xFFFx)
    $fh = @fopen($file['tmp_name'], 'rb');
    if (!$fh) return array('ok' => false, 'error' => 'Не удалось прочитать файл.');
    $head = fread($fh, 3);
    fclose($fh);
    $is_mp3 = ($head === 'ID3');
    if (!$is_mp3 && strlen($head) >= 2) {
        $b0 = ord($head[0]); $b1 = ord($head[1]);
        $is_mp3 = ($b0 === 0xFF && ($b1 & 0xE0) === 0xE0);
    }
    $ext_ok = preg_match('/\.mp3$/i', isset($file['name']) ? $file['name'] : '');
    if (!$is_mp3 || !$ext_ok) return array('ok' => false, 'error' => 'Аудио принимается только в MP3.');

    if ($article_id > 0) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM press_media WHERE article_id = ? AND kind = 'audio'");
        $st->execute(array((int)$article_id));
        if ((int)$st->fetchColumn() >= PM5_PRESS_MAX_AUDIO) {
            return array('ok' => false, 'error' => 'Лимит аудио на статью: ' . PM5_PRESS_MAX_AUDIO . '.');
        }
    }
    return pm5_press__store($pdo, $file, $user_id, 'audio', $article_id, 'mp3');
}

/* Сохранение файла на диск + запись в press_media. */
function pm5_press__store($pdo, $file, $user_id, $kind, $article_id, $ext) {
    $root = pm5_press_root_dir();
    $sub  = date('Y_m');
    $dir  = $root . DIRECTORY_SEPARATOR . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return array('ok' => false, 'error' => 'Не удалось создать директорию загрузок.');
    }
    $rand = function_exists('random_bytes') ? bin2hex(random_bytes(4)) : sprintf('%08x', mt_rand());
    $basename = (int)$user_id . '_' . time() . '_' . $rand . '.' . $ext;
    if (!@move_uploaded_file($file['tmp_name'], $dir . DIRECTORY_SEPARATOR . $basename)) {
        return array('ok' => false, 'error' => 'Не удалось сохранить файл.');
    }
    $rel = PM5_PRESS_DIR . '/' . $sub . '/' . $basename;
    $orig = isset($file['name']) ? mb_substr((string)$file['name'], 0, 200, 'UTF-8') : null;
    $ins = $pdo->prepare("INSERT INTO press_media (article_id, user_id, kind, file_path, bytes, orig_name, created_at)
                          VALUES (?, ?, ?, ?, ?, ?, NOW())");
    $ins->execute(array($article_id > 0 ? (int)$article_id : null, (int)$user_id, $kind, $rel,
                        (int)$file['size'], $orig));
    return array('ok' => true, 'error' => '', 'media_id' => (int)$pdo->lastInsertId(), 'file_path' => $rel);
}

/* ---------- Выборки ---------- */

function pm5_press_categories($pdo) {
    return $pdo->query("SELECT id, name FROM press_categories ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC);
}

/** Теги статьи (array имён). */
function pm5_press_article_tags($pdo, $article_id) {
    $st = $pdo->prepare("SELECT t.name FROM press_article_tags at
                         JOIN press_tags t ON t.id = at.tag_id WHERE at.article_id = ? ORDER BY t.name");
    $st->execute(array((int)$article_id));
    $out = array();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = $r['name'];
    return $out;
}

/** Перезаписывает теги статьи из строки «тег1, тег2, ...» (макс 8). */
function pm5_press_save_tags($pdo, $article_id, $tags_str) {
    $article_id = (int)$article_id;
    $names = array();
    foreach (explode(',', (string)$tags_str) as $t) {
        $t = trim(mb_substr(trim($t), 0, 60, 'UTF-8'));
        if ($t !== '' && !in_array($t, $names, true)) $names[] = $t;
        if (count($names) >= 8) break;
    }
    $pdo->prepare("DELETE FROM press_article_tags WHERE article_id = ?")->execute(array($article_id));
    if (!$names) return;
    $sel = $pdo->prepare("SELECT id FROM press_tags WHERE name = ?");
    $insT = $pdo->prepare("INSERT INTO press_tags (name) VALUES (?)");
    $insA = $pdo->prepare("INSERT IGNORE INTO press_article_tags (article_id, tag_id) VALUES (?, ?)");
    foreach ($names as $n) {
        $sel->execute(array($n));
        $tid = (int)$sel->fetchColumn();
        if ($tid <= 0) { $insT->execute(array($n)); $tid = (int)$pdo->lastInsertId(); }
        $insA->execute(array($article_id, $tid));
    }
}

/** Аудио-приложения статьи. */
function pm5_press_article_audio($pdo, $article_id) {
    $st = $pdo->prepare("SELECT id, file_path, orig_name, bytes FROM press_media
                         WHERE article_id = ? AND kind = 'audio' ORDER BY id");
    $st->execute(array((int)$article_id));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Привязка «висячих» медиа (загруженных из редактора до сохранения) к статье. */
function pm5_press_claim_media($pdo, $article_id, $user_id, $media_ids) {
    if (!is_array($media_ids) || !$media_ids) return;
    $upd = $pdo->prepare("UPDATE press_media SET article_id = ?
                          WHERE id = ? AND user_id = ? AND article_id IS NULL");
    foreach ($media_ids as $mid) {
        $mid = (int)$mid;
        if ($mid > 0) $upd->execute(array((int)$article_id, $mid, (int)$user_id));
    }
}
