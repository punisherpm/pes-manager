<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';

if (!is_logged_in() || $_SESSION['user']['role'] !== 'admin') {
    die("Доступ запрещён");
}

if (isset($_POST['player_id']) && is_numeric($_POST['player_id']) && isset($_POST['salary'])) {
    $player_id = intval($_POST['player_id']);
    $salary = pm5_parse_million_input_precise($_POST['salary']);

    if ($salary < 500000 || $salary % 100000 !== 0) {
        die("Некорректная зарплата");
    }

    $update = mysql_query("UPDATE players SET salary = $salary WHERE id = $player_id", $db);

    if ($update) {
        header("Location: player.php?id=" . $player_id);
        exit;
    } else {
        echo "Ошибка обновления зарплаты: " . mysql_error($db);
    }
} else {
    echo "Неверные данные";
}
