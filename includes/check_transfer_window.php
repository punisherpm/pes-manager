<?php
require_once 'db_old.php';

function get_active_transfer_window_id() {
    $res = mysql_query("SELECT id FROM transfer_windows WHERE NOW() BETWEEN start_time AND end_time LIMIT 1");
    if ($res && mysql_num_rows($res) > 0) {
        $row = mysql_fetch_assoc($res);
        return intval($row['id']);
    }
    return null;
}

// Возвращает текущее ТО, считая его «живым» вплоть до 23:59 последнего дня
// (end_time обычно 20:00 — но аренды/обмены доступны до 23:59 последнего дня,
// а аукционы могут продолжаться в 10-минутном режиме после end_time).
// Возвращает array с полями id, start_time, end_time, end_ts, last_day_2359_ts
// или null, если такого окна нет.
function pm5_get_current_window() {
    $res = mysql_query("
        SELECT id, name, start_time, end_time
        FROM transfer_windows
        WHERE start_time <= NOW()
        ORDER BY start_time DESC
        LIMIT 1
    ");
    if (!$res || mysql_num_rows($res) == 0) {
        return null;
    }
    $row = mysql_fetch_assoc($res);
    $end_ts = strtotime($row['end_time']);
    // 23:59:59 того же календарного дня, что и end_time
    $last_day_2359_ts = strtotime(date('Y-m-d', $end_ts) . ' 23:59:59');
    if (time() > $last_day_2359_ts) {
        return null;
    }
    return array(
        'id' => intval($row['id']),
        'name' => $row['name'],
        'start_time' => $row['start_time'],
        'end_time' => $row['end_time'],
        'start_ts' => strtotime($row['start_time']),
        'end_ts' => $end_ts,
        'last_day_2359_ts' => $last_day_2359_ts,
    );
}

// Дедлайн на создание новых аукционных лотов: 15:00 последнего дня ТО
function pm5_auction_listing_deadline_ts($window) {
    if (!$window) return 0;
    return strtotime(date('Y-m-d', $window['end_ts']) . ' 15:00:00');
}

// Дедлайн на инициирование выкупов и драфтов: start_time + 48ч
function pm5_buyout_draft_deadline_ts($window) {
    if (!$window) return 0;
    return $window['start_ts'] + 48 * 3600;
}

// Дедлайн на аренды и обмены: 23:59 последнего дня ТО
function pm5_loan_exchange_deadline_ts($window) {
    if (!$window) return 0;
    return $window['last_day_2359_ts'];
}

// Старт периода аренд и обменов: после закрытия выкупов (start_time + 48ч).
// До этого момента аренды/обмены недоступны — действует только период выкупов и драфтов.
function pm5_loan_exchange_open_ts($window) {
    if (!$window) return 0;
    return $window['start_ts'] + 48 * 3600;
}

// Возвращает true, если сейчас разрешено создавать/принимать аренды и обмены.
function pm5_is_loan_exchange_open($window) {
    if (!$window) return false;
    $now = time();
    return ($now >= pm5_loan_exchange_open_ts($window) && $now <= pm5_loan_exchange_deadline_ts($window));
}

function pm5_require_active_transfer_window($message = null) {
    $window_id = get_active_transfer_window_id();
    if ($window_id) {
        return $window_id;
    }
    if ($message === null) {
        $message = "Сейчас трансферное окно не активно. Действия с игроками недоступны.";
    }
    if (!function_exists('pm5_error_page')) {
        require_once __DIR__ . '/helpers.php';
    }
    pm5_error_page($message, 'transfer_market.php');
}

// Проверка для аренды/обмена — разрешено с 48-го часа ТО (после периода выкупов)
// и до 23:59 последнего дня ТО.
function pm5_require_loan_exchange_window($message = null) {
    $w = pm5_get_current_window();
    if (pm5_is_loan_exchange_open($w)) {
        return $w['id'];
    }
    if ($message === null) {
        if ($w && time() < pm5_loan_exchange_open_ts($w)) {
            $message = "Аренды и обмены откроются после закрытия периода выкупов (через 48 часов от начала ТО).";
        } else {
            $message = "Период аренд и обменов завершён (доступно до 23:59 последнего дня ТО).";
        }
    }
    if (!function_exists('pm5_error_page')) {
        require_once __DIR__ . '/helpers.php';
    }
    pm5_error_page($message, 'transfer_market.php');
}

// Проверка для создания нового аукциона — до 15:00 последнего дня
function pm5_require_auction_listing_window($message = null) {
    $w = pm5_get_current_window();
    if ($w && time() <= pm5_auction_listing_deadline_ts($w) && time() >= $w['start_ts']) {
        return $w['id'];
    }
    if ($message === null) {
        $message = "Выставление игроков на аукцион доступно до 15:00 последнего дня ТО.";
    }
    if (!function_exists('pm5_error_page')) {
        require_once __DIR__ . '/helpers.php';
    }
    pm5_error_page($message, 'transfer_market.php');
}

// ─────────────────────────────────────────────
// Период прокачек игроков: 72 часа ДО старта ближайшего ТО.
// ─────────────────────────────────────────────

// Есть ли в transfer_windows колонка window_kind (явный тип окна). Кешируется.
function pm5_tw_has_window_kind() {
    static $has = null;
    if ($has === null) {
        $r = @mysql_query("SHOW COLUMNS FROM transfer_windows LIKE 'window_kind'");
        $has = ($r && mysql_num_rows($r) > 0);
    }
    return $has;
}

// Ближайшее предстоящее ТО (start_time в будущем). null — если такого нет.
function pm5_get_next_window() {
    $has_kind = pm5_tw_has_window_kind();
    $cols = "id, name, start_time, end_time" . ($has_kind ? ", window_kind" : "");
    $res = mysql_query("
        SELECT $cols
        FROM transfer_windows
        WHERE start_time > NOW()
        ORDER BY start_time ASC
        LIMIT 1
    ");
    if (!$res || mysql_num_rows($res) == 0) {
        return null;
    }
    $row = mysql_fetch_assoc($res);
    return array(
        'id'          => intval($row['id']),
        'name'        => $row['name'],
        'start_time'  => $row['start_time'],
        'end_time'    => $row['end_time'],
        'start_ts'    => strtotime($row['start_time']),
        'window_kind' => ($has_kind && isset($row['window_kind'])) ? $row['window_kind'] : null,
    );
}

// Тип ТО по имени окна и охват прокачек:
//   x.0 (целое, напр. 5.0) — БОЛЬШОЕ ТО (после второго круга) → 'all' (все прокачки)
//   x.5 (дробное, напр. 4.5) — МАЛОЕ ТО (после первого круга) → 'loan_returns'
//     (только игроки, вернувшиеся из аренды). Неизвестный формат → 'all' (не ограничиваем).
function pm5_upg_window_scope_from_name($name) {
    if (preg_match('/(\d+)[.,](\d+)/', (string)$name, $m)) {
        return ((int)$m[2] === 0) ? 'all' : 'loan_returns';
    }
    return 'all';
}

// Охват окна: приоритет — явный window_kind ('small'→loan_returns, 'big'→all),
// иначе фолбэк по имени (x.0→all, x.5→loan_returns).
function pm5_upg_window_scope_for($next) {
    $kind = isset($next['window_kind']) ? strtolower(trim((string)$next['window_kind'])) : '';
    if ($kind === 'small') return 'loan_returns';
    if ($kind === 'big')   return 'all';
    return pm5_upg_window_scope_from_name(isset($next['name']) ? $next['name'] : '');
}

// Состояние периода прокачек. Возвращает array со статусом, привязанным к ближайшему ТО.
// active = открыто (за 72ч до старта ТО и до самого старта).
//   scope:  'all' (большое ТО) | 'loan_returns' (малое ТО — только вернувшиеся из аренды)
//   to_type:'big' | 'small'
function pm5_upgrade_window() {
    $next = pm5_get_next_window();
    if (!$next) {
        return array('active' => false, 'next' => null, 'open_ts' => 0, 'close_ts' => 0,
                     'scope' => 'all', 'to_type' => '');
    }
    $close_ts = $next['start_ts'];
    $open_ts  = $close_ts - 72 * 3600;
    $now = time();
    $scope = pm5_upg_window_scope_for($next);
    return array(
        'active'   => ($now >= $open_ts && $now < $close_ts),
        'next'     => $next,
        'open_ts'  => $open_ts,
        'close_ts' => $close_ts,
        'scope'    => $scope,
        'to_type'  => ($scope === 'all') ? 'big' : 'small',
    );
}

// Гард: разрешить прокачки только в окне (72ч до ТО).
function pm5_require_upgrade_window($message = null) {
    $w = pm5_upgrade_window();
    if ($w['active']) {
        return $w;
    }
    if ($message === null) {
        if ($w['next'] && time() < $w['open_ts']) {
            $message = "Период прокачек ещё не начался. Прокачки доступны за 72 часа до старта ближайшего ТО ("
                . htmlspecialchars($w['next']['name'], ENT_QUOTES, 'UTF-8') . ", старт "
                . date('d.m.Y H:i', $w['open_ts']) . ").";
        } elseif ($w['next']) {
            $message = "Период прокачек завершён — ТО уже стартует.";
        } else {
            $message = "Период прокачек недоступен: нет предстоящего трансферного окна.";
        }
    }
    if (!function_exists('pm5_error_page')) {
        require_once __DIR__ . '/helpers.php';
    }
    pm5_error_page($message, 'upgrade_center.php');
}

// Проверка для драфтов — start_time + 48ч
function pm5_require_draft_window($message = null) {
    $w = pm5_get_current_window();
    if ($w && time() <= pm5_buyout_draft_deadline_ts($w) && time() >= $w['start_ts']) {
        return $w['id'];
    }
    if ($message === null) {
        $message = "Драфт доступен только в первые 48 часов с начала ТО.";
    }
    if (!function_exists('pm5_error_page')) {
        require_once __DIR__ . '/helpers.php';
    }
    pm5_error_page($message, 'transfer_market.php');
}
