<?php
require_once '../includes/auth.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

if (isset($_POST['player_id'])) {
    $player_id = intval($_POST['player_id']);
} elseif (isset($_GET['id'])) {
    $player_id = intval($_GET['id']);
} else {
    die('Не указан ID игрока');
}

$upload_dir = '../img/players/';
$message = '';
$error = '';

if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true)) {
    $error = 'Не удалось создать директорию для загрузки фото.';
}

$target_file = $upload_dir . $player_id . '.png';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === 0) {
        $type = mime_content_type($_FILES['photo']['tmp_name']);
        if ($type === 'image/png') {
            if (move_uploaded_file($_FILES['photo']['tmp_name'], $target_file)) {
                $message = 'Фото успешно загружено.';
            } else {
                $error = 'Ошибка при сохранении файла.';
            }
        } else {
            $error = 'Только PNG-файлы допустимы.';
        }
    } else {
        $error = 'Файл не выбран или произошла ошибка загрузки.';
    }
}

admin_page_start('Загрузка фото игрока', 'Загрузка PNG-фото для карточки игрока.');
?>
<section class="panel">
    <h3>Игрок ID: <?php echo intval($player_id); ?></h3>
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="player_id" value="<?php echo intval($player_id); ?>">
        <label for="photo">PNG-файл</label>
        <input type="file" name="photo" id="photo" accept="image/png" required>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Загрузить</button>
            <a class="btn" href="../player.php?id=<?php echo intval($player_id); ?>">Назад к игроку</a>
        </div>
    </form>
</section>
<?php admin_page_end(); ?>
