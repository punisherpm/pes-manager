<?php
// Канонический пояс системы. Менять его на пояс пользователя НЕЛЬЗЯ: вся
// бизнес-логика и записи в БД считают в московском времени. Персональный
// пояс тренера применяется только при отображении (см. time_helpers.php).
date_default_timezone_set('Europe/Moscow');

// Срок жизни автовхода и сессии — 30 дней.
if (!defined('PM5_REMEMBER_LIFETIME')) {
    define('PM5_REMEMBER_LIFETIME', 60 * 60 * 24 * 30);
}

/**
 * Домен для cookie сессии и автовхода. Общий для pm5online.ru и
 * www.pm5online.ru (ведущая точка → cookie шарится между ними), иначе при
 * переходе www↔без-www пользователя выкидывает. На localhost/IP — пустая
 * строка (host-only), чтобы не ломать локальную отладку.
 */
function pm5_cookie_domain() {
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $host = preg_replace('/:\d+$/', '', $host);   // убрать порт
    $host = preg_replace('/^www\./i', '', $host); // убрать www.
    if ($host === '' || strtolower($host) === 'localhost'
        || filter_var($host, FILTER_VALIDATE_IP)) {
        return '';
    }
    return '.' . $host;
}

// Совместимость с PHP 5.3 — проверка, запущена ли сессия.
// Сессию делаем долгоживущей: иначе дефолтный gc_maxlifetime (~24 мин) и
// cookie_lifetime=0 (до закрытия браузера) разлогинивают пользователя слишком
// быстро. Параметры нужно выставлять ДО session_start().
if (!isset($_SESSION)) {
    if (session_id() === '') {
        ini_set('session.gc_maxlifetime', PM5_REMEMBER_LIFETIME);
        session_set_cookie_params(PM5_REMEMBER_LIFETIME, '/', pm5_cookie_domain());
    }
    session_start();
}

require_once 'db.php';
require_once 'time_helpers.php';

// Универсальный автовход. Восстанавливаем сессию из remember_token сразу при
// подключении auth.php, а не только при явном вызове is_logged_in(). Иначе
// страницы, которые проверяют $_SESSION['user'] напрямую, жёстко выкидывают
// пользователя, как только серверная сессия протухнет (на шаред-хостинге это
// бывает за ~24 мин из-за чужого GC), хотя 30-дневный remember-cookie ещё жив.
if (!isset($_SESSION['user']) && isset($_COOKIE['remember_token'])) {
    is_logged_in(); // function hoisting: определена ниже, но уже доступна
}

/**
 * Проверка, вошёл ли пользователь
 */
function is_logged_in() {
    global $pdo;

    // Если пользователь уже в сессии
    if (isset($_SESSION['user'])) {
        return true;
    }

    // Проверка cookie (автовход)
    if (isset($_COOKIE['remember_token'])) {
        $token = $_COOKIE['remember_token'];
        $stmt = $pdo->prepare("SELECT * FROM users WHERE remember_token = ?");
        $stmt->execute(array($token));
        $user = $stmt->fetch();

        if ($user) {
            $_SESSION['user'] = array(
                'id' => $user['id'],
                'username' => $user['username'],
                'role' => isset($user['role']) ? $user['role'] : null,
                'club_id' => isset($user['club_id']) ? $user['club_id'] : null,
                'timezone' => (isset($user['timezone']) && pm5_is_valid_timezone($user['timezone'])) ? $user['timezone'] : PM5_APP_TZ
            );
            // Продлеваем cookie на каждом автовходе — скользящие 30 дней,
            // чтобы токен не «протух» у активного пользователя.
            setcookie("remember_token", $token, time() + PM5_REMEMBER_LIFETIME, "/", pm5_cookie_domain(), false, true);
            return true;
        }
    }

    return false;
}

/**
 * Авторизация пользователя
 */
function login($username, $password_input, $remember = false) {
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
    $stmt->execute(array($username));
    $user = $stmt->fetch();

    if ($user) {
        // Авторизация в стиле vBulletin
        $input_md5 = md5($password_input);
        $vb_hash = md5($input_md5 . $user['salt']);

        if ($vb_hash === $user['password']) {
            $_SESSION['user'] = array(
                'id' => $user['id'],
                'username' => $user['username'],
                'role' => isset($user['role']) ? $user['role'] : null,
                'club_id' => isset($user['club_id']) ? $user['club_id'] : null,
                'timezone' => (isset($user['timezone']) && pm5_is_valid_timezone($user['timezone'])) ? $user['timezone'] : PM5_APP_TZ
            );

            // Если пользователь выбрал "Запомнить меня"
            if ($remember) {
                $token = md5($user['id'] . time() . rand());
                $update = $pdo->prepare("UPDATE users SET remember_token = ? WHERE id = ?");
                $update->execute(array($token, $user['id']));
                setcookie("remember_token", $token, time() + PM5_REMEMBER_LIFETIME, "/", pm5_cookie_domain(), false, true); // 30 дней, HttpOnly
            }

            return true;
        }
    }

    return false;
}

/**
 * Выход из системы
 */
function logout() {
    global $pdo;

    if (isset($_SESSION['user'])) {
        $user_id = $_SESSION['user']['id'];
        $stmt = $pdo->prepare("UPDATE users SET remember_token = NULL WHERE id = ?");
        $stmt->execute(array($user_id));
    }

    setcookie("remember_token", "", time() - 3600, "/", pm5_cookie_domain());
    session_destroy();
    header("Location: index.php");
    exit;
}
?>
