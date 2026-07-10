<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');

$file = dirname(__FILE__) . '/sofifa_link_backfill.php';
$lines = file($file);
echo "Total lines: " . count($lines) . "<br>\n";
echo "<pre>\n";
for ($i = 60; $i < 75 && $i < count($lines); $i++) {
    $ln = $i + 1;
    $hex = bin2hex($lines[$i]);
    echo "Line $ln: " . htmlspecialchars($lines[$i], ENT_QUOTES, 'UTF-8');
    echo "  HEX: " . substr($hex, 0, 120) . "<br>\n";
}
echo "</pre>\n";
