<?php
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/budget_helpers.php';
require_once 'includes/auth.php';

$club_id = intval($_POST['club_id']);
$new_budget = pm5_parse_million_input(isset($_POST['budget']) ? $_POST['budget'] : 0);
$user_id = intval($_SESSION['user']['id']);

$old = mysql_fetch_assoc(mysql_query("SELECT budget FROM clubs WHERE id = $club_id"));
$old_budget = intval($old['budget']);

mysql_query("UPDATE clubs SET budget = $new_budget WHERE id = $club_id");
pm5_log_budget($db, $club_id, $old_budget, $new_budget, $user_id, 'Ручная корректировка бюджета', 'manual');

header("Location: dashboard.php");
exit;
?>
