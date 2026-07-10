<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
require_once '../includes/auth.php';

require_once '../includes/db.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!mod_is_allowed()) {
    die('Доступ запрещён.');
}

mod_page_start('Модерка', 'Инструменты модератора лиги.');
?>
<section class="panel">
    <h3>Доступные функции</h3>
    <ul style="list-style:none; padding:0; margin:0;">
        <li style="padding:10px 0; border-bottom: 1px solid rgba(255,255,255,0.05);">
            <a href="assign_io.php" style="display:flex; align-items:center; gap:10px;">
                <i class="fa-solid fa-user-clock" style="color:var(--accent);"></i>
                <strong>Назначение ИО</strong>
                <span class="muted">— замена тренеров на оформление матчей (чемпионат / ЕК / сборная)</span>
            </a>
        </li>
        <li style="padding:10px 0; border-bottom: 1px solid rgba(255,255,255,0.05);">
            <a href="edit_player_skin.php" style="display:flex; align-items:center; gap:10px;">
                <i class="fa-solid fa-droplet" style="color:var(--accent);"></i>
                <strong>Цвет кожи игроков</strong>
                <span class="muted">— поиск по фамилии и правка тона кожи (1–8)</span>
            </a>
        </li>
    </ul>
</section>
<?php mod_page_end(); ?>
