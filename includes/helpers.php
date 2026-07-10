<?php

// Подбирает id_pes самого слабого НЕЗАИГРАННОГО игрока реестра (в диапазоне
// $lo..$hi, чей слот не занят ни одним игроком БД) — драфт «замещает» этого
// игрока. Возвращает 0, если реестра нет или кандидатов нет (тогда фолбэк).
if (!function_exists('pm5_pick_weak_roster_slot')) {
    function pm5_pick_weak_roster_slot($db, $lo = 1500, $hi = 4800) {
        if (!function_exists('pm5_pes_roster_exists') || !pm5_pes_roster_exists($db)) return 0;
        $lo = intval($lo); $hi = intval($hi);
        $rating = "(COALESCE(attack,0)+COALESCE(defence,0)+COALESCE(balance,0)+COALESCE(stamina,0)+COALESCE(speed,0)+COALESCE(acceleration,0)+COALESCE(response,0)+COALESCE(agility,0)+COALESCE(technique,0)+COALESCE(teamwork,0))";
        $q = mysql_query("SELECT id_pes FROM pes_roster
            WHERE id_pes BETWEEN $lo AND $hi
              AND id_pes NOT IN (SELECT id_pes FROM players WHERE id_pes IS NOT NULL)
            ORDER BY $rating ASC, id_pes ASC
            LIMIT 1", $db);
        if ($q && mysql_num_rows($q) > 0) { $r = mysql_fetch_assoc($q); return intval($r['id_pes']); }
        return 0;
    }
}

// Есть ли таблица pes_roster (полный ростер option-файла). Кэшируется на запрос.
if (!function_exists('pm5_pes_roster_exists')) {
    function pm5_pes_roster_exists($db) {
        static $exists = null;
        if ($exists === null) {
            $r = mysql_query("SHOW TABLES LIKE 'pes_roster'", $db);
            $exists = ($r && mysql_num_rows($r) > 0);
        }
        return $exists;
    }
}

// Генерирует уникальный id_pes для нового игрока (3- или 4-значный, 100..4999).
// Слот считается свободным, только если он НЕ занят ни в players.id_pes, ни
// реальным (disposable=0) игроком из реестра pes_roster — иначе драфт сел бы на
// слот игрока option-файла, которого нет в БД (например, сборника), и затёр бы
// его при правке option-файла. Слоты, помеченные disposable=1, переиспользуемы.
// Использует legacy mysql_* для совместимости с draft_create / sofifa_import_save.
// Возвращает int или 0 если свободных слотов не осталось.
if (!function_exists('pm5_generate_unique_id_pes')) {
    function pm5_generate_unique_id_pes($db) {
        $min = 100;
        $max = 4999;

        // Собираем занятые слоты в диапазоне одним-двумя запросами (быстрее, чем
        // тысячи точечных SELECT при почти заполненном диапазоне).
        $used = array();
        $r = mysql_query("SELECT id_pes FROM players WHERE id_pes BETWEEN $min AND $max", $db);
        if ($r) {
            while ($row = mysql_fetch_row($r)) $used[intval($row[0])] = true;
        }
        if (pm5_pes_roster_exists($db)) {
            $r2 = mysql_query("SELECT id_pes FROM pes_roster WHERE disposable = 0 AND id_pes BETWEEN $min AND $max", $db);
            if ($r2) {
                while ($row = mysql_fetch_row($r2)) $used[intval($row[0])] = true;
            }
        }

        // Случайная стартовая точка + последовательный скан до первого свободного.
        $span  = $max - $min + 1;
        $start = mt_rand($min, $max);
        for ($n = 0; $n < $span; $n++) {
            $candidate = $min + (($start - $min + $n) % $span);
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }
        return 0; // свободных слотов нет — нужно освободить через disposable
    }
}

// Присваивает игроку случайный свободный club_number (1..99) в его клубе, если
// у игрока номера ещё нет (NULL или 0). «Свободный» = не занят другим игроком
// этого клуба. Вызывается при переходе игрока в клуб (выкуп/драфт/аукцион/обмен).
// Безопасно — если номер уже есть или свободных нет, ничего не делает.
if (!function_exists('pm5_assign_club_number_if_needed')) {
    function pm5_assign_club_number_if_needed($db, $player_id, $club_id, $preferred = 0) {
        $player_id = intval($player_id);
        $club_id   = intval($club_id);
        if ($player_id <= 0 || $club_id <= 0) return;

        // Уже есть номер?
        $r = mysql_query("SELECT club_number FROM players WHERE id = $player_id LIMIT 1", $db);
        if (!$r || mysql_num_rows($r) === 0) return;
        $row = mysql_fetch_assoc($r);
        if ($row['club_number'] !== null && $row['club_number'] !== '' && intval($row['club_number']) > 0) return;

        // Занятые номера в клубе.
        $used = array();
        $ur = mysql_query("SELECT club_number FROM players WHERE club_id = $club_id AND club_number BETWEEN 1 AND 99", $db);
        if ($ur) while ($u = mysql_fetch_row($ur)) $used[intval($u[0])] = true;

        // Предпочтительный номер (заданный тренером или номер до увольнения), если свободен.
        $preferred = intval($preferred);
        if ($preferred >= 1 && $preferred <= 99 && !isset($used[$preferred])) {
            $num = $preferred;
        } else {
            $free = array();
            for ($n = 1; $n <= 99; $n++) if (!isset($used[$n])) $free[] = $n;
            if (empty($free)) return; // в клубе нет свободных номеров
            $num = $free[mt_rand(0, count($free) - 1)];
        }
        mysql_query("UPDATE players SET club_number = $num WHERE id = $player_id AND (club_number IS NULL OR club_number = 0)", $db);
    }
}

// ── Простые настройки (key-value), напр. оверрайд дедлайна смены номеров ──
if (!function_exists('pm5_settings_ensure')) {
    function pm5_settings_ensure($db) {
        mysql_query("CREATE TABLE IF NOT EXISTS app_settings (
            name VARCHAR(64) NOT NULL PRIMARY KEY,
            value TEXT NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", $db);
    }
}
if (!function_exists('pm5_setting_get')) {
    function pm5_setting_get($db, $name, $default = null) {
        $name_e = mysql_real_escape_string((string)$name, $db);
        $r = mysql_query("SELECT value FROM app_settings WHERE name = '$name_e' LIMIT 1", $db);
        if ($r && mysql_num_rows($r) > 0) { $row = mysql_fetch_assoc($r); return $row['value']; }
        return $default;
    }
}
if (!function_exists('pm5_setting_set')) {
    function pm5_setting_set($db, $name, $value) {
        $name_e = mysql_real_escape_string((string)$name, $db);
        if ($value === null) {
            mysql_query("DELETE FROM app_settings WHERE name = '$name_e'", $db);
            return;
        }
        $val_e = mysql_real_escape_string((string)$value, $db);
        mysql_query("INSERT INTO app_settings (name, value, updated_at) VALUES ('$name_e', '$val_e', NOW())
                     ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()", $db);
    }
}

// Период «после ТО»: 3 суток после закрытия последнего закрытого ТО (та же логика,
// что у смены зарплат). В этот период разрешены увольнение и его отмена.
// Возвращает array('window'=>row|null, 'deadline'=>int ts, 'active'=>bool).
if (!function_exists('pm5_release_period')) {
    function pm5_release_period($db) {
        $res = mysql_query("SELECT id, name, end_time FROM transfer_windows
                            WHERE end_time IS NOT NULL AND end_time <= NOW()
                            ORDER BY end_time DESC LIMIT 1", $db);
        if (!$res || mysql_num_rows($res) === 0) {
            return array('window' => null, 'deadline' => 0, 'active' => false);
        }
        $w = mysql_fetch_assoc($res);
        $end_ts   = strtotime($w['end_time']);
        $last_day = strtotime(date('Y-m-d', $end_ts) . ' 23:59:59');
        $deadline = $last_day + 3 * 86400; // +3 суток
        return array('window' => $w, 'deadline' => $deadline, 'active' => (time() <= $deadline));
    }
}

function pm5_error_page($message, $detail_or_back = 'home.php', $back_url = null) {
    // Исторически функцию зовут двумя способами:
    //   A) pm5_error_page($message, $back_url)            — арг2 это URL «Назад»
    //   B) pm5_error_page($title, $detail [, $back_url])  — арг2 это текст
    // Различаем по виду арг2: ссылка (без пробелов, .php/слэш/http) → форма A.
    $title  = 'Что-то пошло не так';
    $detail = '';
    $back   = 'home.php';

    if ($back_url !== null) {
        $title  = $message;
        $detail = $detail_or_back;
        $back   = $back_url;
    } else {
        $looks_like_url = is_string($detail_or_back) && $detail_or_back !== ''
            && strpos($detail_or_back, ' ') === false
            && (preg_match('~\.php($|[?#])~i', $detail_or_back)
                || preg_match('~^https?://~i', $detail_or_back)
                || strpos($detail_or_back, '/') !== false);
        if ($looks_like_url) {
            $detail = $message;
            $back   = $detail_or_back;
        } else {
            $title  = $message;
            $detail = $detail_or_back;
        }
    }

    $safe_title = htmlspecialchars($title,  ENT_QUOTES, 'UTF-8');
    $safe_msg   = htmlspecialchars($detail, ENT_QUOTES, 'UTF-8');
    $safe_back  = htmlspecialchars($back,   ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Ошибка</title>'
       . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">'
       . '<style>'
       . '*{box-sizing:border-box}'
       . 'body{margin:0;min-height:100vh;font-family:"Segoe UI",system-ui,Arial,sans-serif;color:#EAF1FF;'
       . 'background:radial-gradient(900px 560px at 14% 14%,rgba(182,255,59,.08),transparent 60%),'
       . 'radial-gradient(760px 460px at 88% 18%,rgba(0,180,255,.08),transparent 60%),'
       . 'linear-gradient(180deg,#070A0F,#0B1220);'
       . 'display:flex;align-items:center;justify-content:center;padding:24px}'
       . '.card{max-width:460px;width:100%;padding:32px 28px;border-radius:18px;'
       . 'background:linear-gradient(180deg,rgba(14,22,37,.90),rgba(10,16,28,.90));'
       . 'border:1px solid #1F2A40;box-shadow:0 30px 80px rgba(0,0,0,.6);text-align:center}'
       . '.ico{width:56px;height:56px;border-radius:18px;background:rgba(255,77,109,.10);'
       . 'border:1px solid rgba(255,77,109,.28);display:flex;align-items:center;justify-content:center;'
       . 'margin:0 auto 18px;font-size:22px;color:rgba(255,77,109,.9)}'
       . 'h1{margin:0 0 10px;font-size:18px;font-weight:900}'
       . 'p{margin:0 0 22px;color:#8FA3C7;font-size:14px;line-height:1.5}'
       . '.btn{display:inline-flex;align-items:center;gap:8px;padding:11px 18px;border-radius:13px;'
       . 'border:1px solid rgba(182,255,59,.35);background:linear-gradient(180deg,rgba(182,255,59,.18),rgba(182,255,59,.10));'
       . 'color:#EAF1FF;font-weight:800;font-size:13px;text-decoration:none;transition:.15s ease}'
       . '.btn:hover{transform:translateY(-1px);box-shadow:0 0 24px rgba(182,255,59,.14)}'
       . '</style></head><body>'
       . '<div class="card">'
       . '<div class="ico"><i class="fas fa-circle-exclamation"></i></div>'
       . '<h1>' . $safe_title . '</h1>'
       . '<p>' . $safe_msg . '</p>'
       . '<a class="btn" href="' . $safe_back . '"><i class="fas fa-arrow-left"></i> Назад</a>'
       . '</div></body></html>';
    exit;
}

function pm5_display_position($pos) {
    static $map = array(
        'GK'=>'GK','CWP'=>'CB','CBT'=>'CB','SB'=>'SB','DMF'=>'DM',
        'WB'=>'WB','CMF'=>'CM','SMF'=>'SM','AMF'=>'AM','WG'=>'WG',
        'SS'=>'SS','CF'=>'CF'
    );
    $pos = trim($pos);
    return isset($map[$pos]) ? $map[$pos] : $pos;
}

function pm5_display_positions($csv) {
    $parts = explode(',', $csv);
    $result = array();
    foreach ($parts as $p) {
        $result[] = pm5_display_position(trim($p));
    }
    return implode(', ', array_unique($result));
}

/**
 * Палитра тона кожи PES (1 = самый светлый ... 4 = самый тёмный).
 * В option-файле сырое значение 0..3 (биты 1-2 байта 90); на сайте/в CSV 1..4 —
 * ровно как редактируемый «Skin Colour» в игре.
 * Значения зашиты в текстуры игры, поэтому это репрезентативный градиент
 * (приближение), а не точный пиксельный цвет.
 */
function pm5_skin_palette() {
    return array(
        1 => '#f3d6bb',
        2 => '#dca87f',
        3 => '#a56f49',
        4 => '#3b2414',
    );
}

// HEX тона кожи по номеру (или '' если значение не задано/вне диапазона).
function pm5_skin_hex($n) {
    if ($n === null || $n === '') return '';
    $n = (int)$n;
    $p = pm5_skin_palette();
    return isset($p[$n]) ? $p[$n] : '';
}

// Маленький свотч-кружок с подписью номера. $size — диаметр в px.
function pm5_skin_swatch($n, $size = 16) {
    $hex = pm5_skin_hex($n);
    if ($hex === '') {
        return '<span class="pm5-skin-swatch pm5-skin-na" title="Цвет кожи не задан" '
             . 'style="display:inline-block;width:' . (int)$size . 'px;height:' . (int)$size . 'px;'
             . 'border-radius:50%;border:1px dashed rgba(255,255,255,0.3);vertical-align:middle;"></span>';
    }
    $n = (int)$n;
    return '<span class="pm5-skin-swatch" title="Цвет кожи: ' . $n . ' (1 светлый — 4 тёмный)" '
         . 'style="display:inline-block;width:' . (int)$size . 'px;height:' . (int)$size . 'px;'
         . 'border-radius:50%;background:' . $hex . ';border:1px solid rgba(0,0,0,0.35);'
         . 'box-shadow:0 0 0 1px rgba(255,255,255,0.12);vertical-align:middle;"></span>';
}

/**
 * Скачивает фото игрока с Sofifa CDN (headshot, по умолчанию 120px) и возвращает
 * бинарь PNG, либо null если фото нет/не получилось.
 *
 * Переиспользует тот же кэш, что и прокси в draft.php (img/players/sofifa_cache/
 * <id>_<size>.png) и его miss-маркеры. В обычном потоке драфта фото уже показано
 * пользователю в форме → лежит в кэше → сеть не дёргается. Сетевой фолбэк
 * ограничен 3 версиями, чтобы не тормозить создание драфта. Miss-маркер НЕ пишем,
 * чтобы не мешать логике прокси (у него свой полный перебор версий).
 */
function pm5_fetch_sofifa_photo($sofifaId, $size = 120) {
    $sofifaId = (int)$sofifaId;
    if ($sofifaId <= 0) return null;

    $idStr = (string)$sofifaId;
    if (strlen($idStr) < 4) return null; // sofifa id всегда >= 4 цифр (aaa/bbb)
    $aaa = substr($idStr, 0, 3);
    $bbb = substr($idStr, 3);

    $root      = dirname(__DIR__);
    $cacheDir  = $root . '/img/players/sofifa_cache';
    $cacheFile = $cacheDir . '/' . $sofifaId . '_' . (int)$size . '.png';
    $missFile  = $cacheDir . '/' . $sofifaId . '_' . (int)$size . '.miss';

    // Кэш-хит: фото уже скачано (например, при показе в форме драфта).
    if (is_file($cacheFile)) {
        $bin = @file_get_contents($cacheFile);
        return ($bin !== false && $bin !== '') ? $bin : null;
    }
    // Свежий miss-маркер от прокси — фото нет, сеть не трогаем.
    if (is_file($missFile) && (time() - filemtime($missFile) < 7 * 86400)) {
        return null;
    }
    if (!function_exists('curl_init')) return null;
    if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0775, true); }

    foreach (array(26, 25, 24) as $ver) {
        $url = "https://cdn.sofifa.net/players/$aaa/$bbb/{$ver}_" . (int)$size . ".png";
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => array(
                'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
                'Referer: https://sofifa.com/'
            ),
        ));
        $bin  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $eff  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        // /player_0.png — плейсхолдер sofifa «фото нет».
        if ($bin !== false && $bin !== '' && $code < 400 && stripos($eff, '/player_0.png') === false) {
            @file_put_contents($cacheFile, $bin); // тот же формат кэша, что у прокси
            return $bin;
        }
    }
    return null;
}

/**
 * Определяет skin_color (1..4) по фото игрока с Sofifa.
 * Возвращает int 1..8; если фото нет/не распозналось — $default (по умолчанию 1).
 *
 * Sofifa-фото — headshot с прозрачным фоном, лицо стабильно кадрировано в верхне-
 * центральной части. Берём пиксели этой области, фильтруем по skin-классификатору
 * (YCbCr + проверка RGB), усредняем и маппим в ближайший из 4 эталонных тонов
 * pm5_skin_palette(). Это приближение-дефолт: модерка edit_player_skin.php правит.
 */
function pm5_detect_skin_color_from_sofifa($sofifaId, $default = 1) {
    $default = (int)$default;
    if (!function_exists('imagecreatefromstring')) return $default;

    $bin = pm5_fetch_sofifa_photo($sofifaId, 120);
    if ($bin === null) return $default;

    $img = @imagecreatefromstring($bin);
    if (!$img) return $default;

    $w = imagesx($img);
    $h = imagesy($img);
    if ($w < 10 || $h < 10) { imagedestroy($img); return $default; }

    // Область лица: верхне-центральный прямоугольник кадра.
    $x0 = (int)floor($w * 0.30); $x1 = (int)ceil($w * 0.70);
    $y0 = (int)floor($h * 0.10); $y1 = (int)ceil($h * 0.55);

    $sumR = 0; $sumG = 0; $sumB = 0; $cnt = 0;
    for ($y = $y0; $y < $y1; $y++) {
        for ($x = $x0; $x < $x1; $x++) {
            $rgba = imagecolorat($img, $x, $y);
            $a = ($rgba >> 24) & 0x7F;       // 0 непрозрачный .. 127 прозрачный
            if ($a > 64) continue;           // прозрачный фон — мимо
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;

            // skin-классификатор в YCbCr
            $Y  = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            $Cb = 128 - 0.168736 * $r - 0.331264 * $g + 0.5 * $b;
            $Cr = 128 + 0.5 * $r - 0.418688 * $g - 0.081312 * $b;
            if ($Cr < 135 || $Cr > 180 || $Cb < 85 || $Cb > 135) continue;
            if ($Y < 40 || $Y > 250) continue;   // отсекаем тени/блики
            if ($r < 50 || $g < 30 || $b < 15) continue;
            if ($r <= $g) continue;               // у кожи R доминирует над G

            $sumR += $r; $sumG += $g; $sumB += $b; $cnt++;
        }
    }
    imagedestroy($img);

    if ($cnt < 20) return $default; // кожи нашли слишком мало — не угадываем

    $avgR = $sumR / $cnt; $avgG = $sumG / $cnt; $avgB = $sumB / $cnt;

    // Ближайший из 4 эталонных тонов (взвешенно по восприятию яркости).
    $best = $default; $bestDist = null;
    foreach (pm5_skin_palette() as $n => $hex) {
        $pr = hexdec(substr($hex, 1, 2));
        $pg = hexdec(substr($hex, 3, 2));
        $pb = hexdec(substr($hex, 5, 2));
        $dr = $avgR - $pr; $dg = $avgG - $pg; $db = $avgB - $pb;
        $dist = 0.30 * $dr * $dr + 0.59 * $dg * $dg + 0.11 * $db * $db;
        if ($bestDist === null || $dist < $bestDist) { $bestDist = $dist; $best = (int)$n; }
    }
    return $best;
}

/**
 * Проверка наличия колонки в таблице (кэш в статике).
 * Нужна, т.к. opens_at у туров появилась миграцией и может отсутствовать.
 */
function pm5_has_column($pdo, $table, $column) {
    static $cache = array();
    $key = $table . '.' . $column;
    if (isset($cache[$key])) { return $cache[$key]; }
    $ok = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "` LIKE " . $pdo->quote($column));
        $ok = ($stmt && $stmt->fetch() !== false);
    } catch (Exception $e) {
        $ok = false;
    }
    $cache[$key] = $ok;
    return $ok;
}

/**
 * Период проведения тура: «d.m.Y — d.m.Y» (даты, без времени).
 * opens_at — дата открытия тура, deadline — крайний срок.
 * Возвращает '' если обе даты пусты.
 */
function pm5_round_period($opens_at, $deadline) {
    $fmt = function ($v) {
        if (empty($v) || $v === '0000-00-00' || $v === '0000-00-00 00:00:00') { return ''; }
        $ts = strtotime($v);
        return $ts ? date('d.m.Y', $ts) : '';
    };
    $o = $fmt($opens_at);
    $d = $fmt($deadline);
    if ($o !== '' && $d !== '' && $o !== $d) { return $o . ' — ' . $d; }
    if ($d !== '') { return 'до ' . $d; }
    if ($o !== '') { return 'с ' . $o; }
    return '';
}

function get_position_name($code) {
    $positions = array(
        1 => 'GK',
        2 => 'CB',
        3 => 'SB',
        4 => 'WB',
        5 => 'DMF',
        6 => 'CMF',
        7 => 'AMF',
        8 => 'WF',
        9 => 'SS',
        10 => 'CF'
    );

    return isset($positions[$code]) ? $positions[$code] : '???';
}

function render_positions($csv_string) {
    $codes = explode(',', $csv_string);
    $names = array();
    foreach ($codes as $code) {
        $names[] = get_position_name((int)trim($code));
    }
    return implode(', ', $names);
}

function pm5_club_logo($club_id, $size = 18) {
    $club_id = intval($club_id);
    $path = "uploads/logos/{$club_id}.png";
    if (!file_exists($path)) $path = "uploads/logos/default.png";
    $s = intval($size);
    return '<img src="' . htmlspecialchars($path) . '" alt="" style="width:' . $s . 'px;height:' . $s . 'px;object-fit:contain;vertical-align:middle;margin-right:3px;">';
}

// Возвращает URL логотипа соревнования/шаблона.
// $own — имя файла самого соревнования (или null), $template — имя файла шаблона.
// Если оба пусты — возвращает '' (вызывающий код может скрыть <img>).
function pm5_competition_logo_url($own = null, $template = null) {
    $base_rel = 'uploads/competitions/';
    // Проверяем существование файла по абсолютному пути (CWD может быть
    // admin/ или корень проекта — относительный путь даёт ложноотрицательный
    // file_exists в админке).
    $base_abs = __DIR__ . '/../' . $base_rel;
    foreach (array($own, $template) as $name) {
        if (is_string($name) && $name !== '' && file_exists($base_abs . $name)) {
            return $base_rel . $name;
        }
    }
    return '';
}

// HTML-тег <img> для логотипа соревнования. $size — px.
function pm5_competition_logo_img($own = null, $template = null, $size = 28, $extra_style = '') {
    $url = pm5_competition_logo_url($own, $template);
    if ($url === '') return '';
    $s = intval($size);
    $style = 'width:' . $s . 'px;height:' . $s . 'px;object-fit:contain;vertical-align:middle;' . $extra_style;
    return '<img src="' . htmlspecialchars($url) . '" alt="" style="' . htmlspecialchars($style) . '">';
}

// Обработка загрузки логотипа соревнования/шаблона.
// $file — элемент $_FILES['logo']; $prefix — префикс имени файла (например 'comp', 'tpl').
// $dir — абсолютный путь к директории uploads/competitions/.
// Возвращает новое имя файла или null (если ничего не загружено). Бросает Exception при ошибке.
function pm5_save_competition_logo($file, $prefix, $dir) {
    if (!isset($file) || !is_array($file) || !isset($file['error'])) return null;
    if ($file['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Ошибка загрузки логотипа (код ' . (int)$file['error'] . ').');
    }
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $tmp = $file['tmp_name'];
    $orig = $file['name'];
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = array('png', 'jpg', 'jpeg', 'svg', 'webp');
    if (!in_array($ext, $allowed, true)) {
        throw new Exception('Логотип должен быть png/jpg/svg/webp.');
    }
    if (filesize($tmp) > 2 * 1024 * 1024) {
        throw new Exception('Логотип не больше 2 МБ.');
    }
    $base_name = preg_replace('/[^a-z0-9_-]/i', '_', pathinfo($orig, PATHINFO_FILENAME));
    if ($base_name === '') $base_name = 'logo';
    $new_name = $prefix . '_' . time() . '_' . $base_name . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . $new_name)) {
        throw new Exception('Не удалось сохранить логотип.');
    }
    return $new_name;
}
