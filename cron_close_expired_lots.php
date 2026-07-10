<?php
header('Content-Type: text/html; charset=UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db_old.php';
require_once 'includes/cron_observability.php';
require_once 'includes/finance_helpers.php';
require_once 'includes/helpers.php';

$run_id = pm5_cron_observe_start($db, 'cron_close_expired_lots', 'close expired transfer listings in active window');
$processed = 0;
$success = 0;
$errors = 0;
$final_message = '';

try {
    // Закрываем все истёкшие активные лоты — независимо от состояния ТО.
    // В 10-минутном режиме лоты живут после end_time, поэтому фильтр по
    // активному ТО здесь убран; expires_at — единственный критерий.
    $res_listings = mysql_query("\n        SELECT tl.*, p.id AS player_id, p.name AS player_name, p.club_id AS old_club_id, p.salary, u.id AS seller_user_id, u.club_id AS seller_club_id\n        FROM transfer_listings tl\n        JOIN players p ON tl.player_id = p.id\n        JOIN users u ON tl.seller_id = u.id\n        WHERE tl.active = 1 AND tl.expires_at <= NOW()\n    ", $db);

    if (!$res_listings || mysql_num_rows($res_listings) == 0) {
        $final_message = "Нет лотов для закрытия.";
        echo "✅ {$final_message}\n";
        pm5_cron_observe_finish($db, $run_id, 'ok', $processed, $success, $errors, $final_message);
        exit;
    }

    // 3. Обрабатываем каждый лот
    while ($lot = mysql_fetch_assoc($res_listings)) {
        $processed++;

        $lot_id      = intval($lot['id']);
        $player_id   = intval($lot['player_id']);
        $player_name = mysql_real_escape_string($lot['player_name']);
        $seller_club = intval($lot['seller_club_id']);
        $buyer_user  = intval($lot['current_bidder_id']);
        $price       = intval($lot['current_bid']);
        $old_club_id = intval($lot['old_club_id']);

        // Лот без ставок
        if ($buyer_user == 0 || $price == 0) {
            mysql_query("UPDATE transfer_listings SET active = 0 WHERE id = $lot_id", $db);
            mysql_query("UPDATE players SET is_on_transfer = 0, on_transfer = NULL WHERE id = $player_id", $db);
            echo "⏹ Лот #{$lot_id} — {$player_name}: ставок нет, лот снят.\n";
            $success++;
            continue;
        }

        // Покупатель
        $res_buyer = mysql_query("SELECT id, username, club_id FROM users WHERE id = $buyer_user LIMIT 1", $db);
        if (!$res_buyer || mysql_num_rows($res_buyer) == 0) {
            echo "❌ Лот #{$lot_id}: покупатель не найден.\n";
            $errors++;
            continue;
        }
        $buyer = mysql_fetch_assoc($res_buyer);
        $buyer_club = intval($buyer['club_id']);

        // Деньги уже были обработаны на этапе ставок (резерв/возвраты/начисления с налогом),
        // поэтому при закрытии лота бюджеты повторно не двигаем.

        // Если победитель — сам продавец (успешная защита выкупа),
        // игрок остаётся в клубе. Зарплата НЕ обнуляется — сохраняется текущая
        // как фолбэк, если тренер не выставит новую за 3 дня после ТО.
        $seller_user_id = intval($lot['seller_user_id']);
        if ($buyer_user == $seller_user_id) {
            mysql_query("UPDATE players SET is_on_transfer = 0, on_transfer = NULL, needs_salary_update = 1 WHERE id = $player_id", $db);
            mysql_query("UPDATE transfer_listings SET active = 0 WHERE id = $lot_id", $db);
            echo "🛡 Лот #{$lot_id} — {$player_name}: защита выкупа успешна, игрок остаётся в клубе #{$seller_club}.\n";
            $success++;
            continue;
        }

        // Перевод игрока. Зарплата НЕ обнуляется — она сохраняется как у предыдущего
        // клуба (фолбэк, если новый тренер не успеет выставить за 3 дня после ТО).
        // Флаг needs_salary_update подсказывает тренеру, что нужно выставить новую.
        //
        // Исключение — драфт: игрок создаётся без зарплаты, поэтому при покупке
        // ставим дефолт 1 млн, чтобы при пропуске дедлайна в БД не осталась 0.
        // needs_salary_update остаётся = 1: тренер всё ещё может выставить свою.
        $is_draft = (strpos((string)$lot['transfer_type'], 'draft') === 0);
        $is_released = ((string)$lot['transfer_type'] === 'released');
        $salary_set = $is_draft ? ', salary = 1000000' : '';
        // Уволенный: зарплата сохраняется (released_salary уже в salary),
        // needs_salary_update=1 — тренер сможет сменить. Метки увольнения чистим.
        $released_clear = $is_released ? ', released_at = NULL, released_from_club_id = NULL, released_window_id = NULL, released_salary = NULL, released_club_number = NULL' : '';

        // Номер игрока до увольнения — дефолт при назначении номера в новом клубе.
        $rcn = 0;
        if ($is_released) {
            $rcn_res = mysql_query("SELECT released_club_number FROM players WHERE id = $player_id LIMIT 1", $db);
            if ($rcn_res && mysql_num_rows($rcn_res) > 0) $rcn = intval(mysql_result($rcn_res, 0));
        }

        $update_player = mysql_query("\n            UPDATE players\n            SET club_id = $buyer_club, needs_salary_update = 1, is_on_transfer = 0, on_transfer = NULL{$salary_set}{$released_clear}\n            WHERE id = $player_id\n        ", $db);

        if (!$update_player) {
            echo "❌ Лот #{$lot_id}: ошибка перевода игрока ({$player_name}).\n";
            $errors++;
            continue;
        }

        // Авто-номер: пришедшему в клуб игроку без club_number даём номер. Для
        // уволенного дефолт — его номер до увольнения (если свободен), иначе случайный.
        pm5_assign_club_number_if_needed($db, $player_id, $buyer_club, $rcn);

        mysql_query("UPDATE transfer_listings SET active = 0 WHERE id = $lot_id", $db);
        // В лог выводим переход от ВЛАДЕЛЬЦА (seller_club), а не от физического
        // держателя — иначе для выкупа арендованного игрока было бы видно
        // борроуэра (B) вместо настоящего владельца (А, lender).
        echo "✅ Лот #{$lot_id} — {$player_name} перешёл из клуба #{$seller_club} в #{$buyer_club} за " . number_format($price, 0, ',', ' ') . "\n";
        $success++;
    }

    $status = ($errors > 0) ? (($success > 0) ? 'warning' : 'failed') : 'ok';
    $final_message = "Завершено лотов: {$success}, ошибок: {$errors}.";
    echo "\n✅ {$final_message}\n";
    pm5_cron_observe_finish($db, $run_id, $status, $processed, $success, $errors, $final_message);
} catch (Exception $e) {
    $errors++;
    $final_message = 'Исключение: ' . $e->getMessage();
    echo "❌ {$final_message}\n";
    pm5_cron_observe_finish($db, $run_id, 'failed', $processed, $success, $errors, $final_message);
}
