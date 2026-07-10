<?php
// Часовые пояса PM5.
//
// Канонический пояс системы — Europe/Moscow. Всё время в БД хранится как
// московское настенное время, и вся бизнес-логика (трансферные окна,
// истечение лотов, дедлайны матчей, cron, зарплаты) считает в нём же.
// Персональный пояс тренера применяется ТОЛЬКО при отображении: хранимое
// московское время переводится в пояс пользователя через pm5_format_dt().

if (!defined('PM5_APP_TZ')) {
    define('PM5_APP_TZ', 'Europe/Moscow');
}

/**
 * Список поясов, доступных тренеру для выбора.
 * Ключ — идентификатор PHP DateTimeZone, значение — подпись для UI.
 */
function pm5_timezone_options() {
    return array(
        // Тихий океан / Америка (запад → восток)
        'Pacific/Midway'      => 'Мидуэй (UTC−11)',
        'Pacific/Honolulu'    => 'Гонолулу (UTC−10)',
        'America/Anchorage'   => 'Анкоридж (UTC−9)',
        'America/Los_Angeles' => 'Лос-Анджелес (UTC−8)',
        'America/Denver'      => 'Денвер (UTC−7)',
        'America/Chicago'     => 'Чикаго (UTC−6)',
        'America/New_York'    => 'Нью-Йорк (UTC−5)',
        'America/Caracas'     => 'Каракас (UTC−4)',
        'America/Sao_Paulo'   => 'Сан-Паулу (UTC−3)',
        'Atlantic/Azores'     => 'Азорские о-ва (UTC−1)',
        // Европа / Африка
        'UTC'                 => 'UTC (UTC+0)',
        'Europe/London'       => 'Лондон (UTC+0)',
        'Europe/Berlin'       => 'Берлин (UTC+1)',
        'Europe/Kaliningrad'  => 'Калининград (МСК−1)',
        'Europe/Kyiv'         => 'Киев (МСК−1)',
        'Europe/Minsk'        => 'Минск (МСК)',
        'Europe/Moscow'       => 'Москва (МСК)',
        // Кавказ / Средняя Азия
        'Asia/Tbilisi'        => 'Тбилиси (МСК+1)',
        'Asia/Yerevan'        => 'Ереван (МСК+1)',
        'Asia/Baku'           => 'Баку (МСК+1)',
        'Europe/Samara'       => 'Самара (МСК+1)',
        'Asia/Yekaterinburg'  => 'Екатеринбург (МСК+2)',
        'Asia/Almaty'         => 'Алматы (МСК+2)',
        'Asia/Tashkent'       => 'Ташкент (МСК+2)',
        // Сибирь / Дальний Восток
        'Asia/Omsk'           => 'Омск (МСК+3)',
        'Asia/Krasnoyarsk'    => 'Красноярск (МСК+4)',
        'Asia/Irkutsk'        => 'Иркутск (МСК+5)',
        'Asia/Yakutsk'        => 'Якутск (МСК+6)',
        'Asia/Vladivostok'    => 'Владивосток (МСК+7)',
        'Asia/Magadan'        => 'Магадан (МСК+8)',
        'Asia/Kamchatka'      => 'Камчатка (МСК+9)',
        // Прочее восточное полушарие
        'Asia/Dubai'          => 'Дубай (МСК+1)',
        'Asia/Kolkata'        => 'Дели (UTC+5:30)',
        'Asia/Shanghai'       => 'Пекин (UTC+8)',
        'Asia/Tokyo'          => 'Токио (UTC+9)',
        'Australia/Sydney'    => 'Сидней (UTC+10)',
        'Pacific/Auckland'    => 'Окленд (UTC+12)',
    );
}

/**
 * Проверка, что строка — допустимый для нас идентификатор пояса.
 */
function pm5_is_valid_timezone($tz) {
    if (!is_string($tz) || $tz === '') {
        return false;
    }
    $opts = pm5_timezone_options();
    return isset($opts[$tz]);
}

/**
 * Часовой пояс текущего пользователя для ОТОБРАЖЕНИЯ.
 * Берётся из сессии; если там нет (например, старая сессия до миграции) —
 * лениво подгружается из БД и кэшируется в сессии. Фолбэк — Europe/Moscow.
 */
function pm5_user_timezone() {
    global $pdo;

    if (isset($_SESSION['user']['timezone']) && pm5_is_valid_timezone($_SESSION['user']['timezone'])) {
        return $_SESSION['user']['timezone'];
    }

    if (isset($_SESSION['user']['id']) && isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT timezone FROM users WHERE id = ?");
            $stmt->execute(array(intval($_SESSION['user']['id'])));
            $tz = $stmt->fetchColumn();
            if (pm5_is_valid_timezone($tz)) {
                $_SESSION['user']['timezone'] = $tz;
                return $tz;
            }
        } catch (Exception $e) {
            // колонки ещё нет / ошибка БД — тихо используем канонический пояс
        }
    }

    return PM5_APP_TZ;
}

/**
 * Короткая метка пояса для подписи рядом со временем.
 * Для Москвы — «МСК», иначе — смещение вида «МСК+2» (если есть в подписи)
 * либо «UTC±N».
 */
function pm5_tz_label($tz = null) {
    if ($tz === null) {
        $tz = pm5_user_timezone();
    }
    if ($tz === 'Europe/Moscow') {
        return 'МСК';
    }
    try {
        $now = new DateTime('now', new DateTimeZone($tz));
        $offsetMin = (int)($now->getOffset() / 60);
        $sign = $offsetMin >= 0 ? '+' : '−';
        $abs = abs($offsetMin);
        $h = (int)($abs / 60);
        $m = $abs % 60;
        $label = 'UTC' . $sign . $h . ($m ? ':' . sprintf('%02d', $m) : '');
        return $label;
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Форматирует хранимое (московское) время в поясе текущего пользователя.
 *
 * @param mixed  $value         DATETIME-строка из БД, либо unix-timestamp (int),
 *                              либо null/'' (вернёт '').
 * @param string $format        Формат date() (по умолчанию 'd.m.Y H:i').
 * @param bool   $with_tz_label Добавить ли короткую метку пояса в конце.
 * @return string
 */
function pm5_format_dt($value, $format = 'd.m.Y H:i', $with_tz_label = false) {
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return '';
    }

    $user_tz = pm5_user_timezone();

    try {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            // unix-timestamp — абсолютный момент, пояс источника не нужен
            $dt = new DateTime('@' . intval($value));
        } else {
            // строка трактуется как московское настенное время
            $dt = new DateTime($value, new DateTimeZone(PM5_APP_TZ));
        }
        $dt->setTimezone(new DateTimeZone($user_tz));
        $out = $dt->format($format);
    } catch (Exception $e) {
        return is_string($value) ? $value : '';
    }

    if ($with_tz_label) {
        $lbl = pm5_tz_label($user_tz);
        if ($lbl !== '') {
            $out .= ' (' . $lbl . ')';
        }
    }
    return $out;
}
