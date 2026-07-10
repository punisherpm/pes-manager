<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$message = '';
$error = '';

$selected_league_id = isset($_GET['league_id']) ? intval($_GET['league_id']) : 0;
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'all';
$allowed_filters = array('all', 'no_league', 'current_league');
if (!in_array($filter, $allowed_filters, true)) {
    $filter = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selected_league_id = isset($_POST['league_id']) ? intval($_POST['league_id']) : 0;
    $selected_clubs = isset($_POST['club_ids']) && is_array($_POST['club_ids']) ? $_POST['club_ids'] : array();

    if ($selected_league_id <= 0) {
        $error = 'Сначала выберите лигу.';
    } elseif (empty($selected_clubs)) {
        $error = 'Отметьте хотя бы один клуб.';
    } else {
        $updated_count = 0;

        foreach ($selected_clubs as $club_id_raw) {
            $club_id = intval($club_id_raw);
            if ($club_id <= 0) {
                continue;
            }

            $update = mysql_query("UPDATE clubs SET league_id = $selected_league_id WHERE id = $club_id", $db);
            if ($update) {
                $updated_count++;
            }
        }

        if ($updated_count > 0) {
            $message = 'Клубов добавлено в лигу: ' . intval($updated_count) . '.';
        } else {
            $error = 'Не удалось обновить клубы.';
        }
    }
}

$result_leagues = mysql_query('SELECT id, name FROM leagues ORDER BY name', $db);
$league_names = array();
while ($league_row = mysql_fetch_assoc($result_leagues)) {
    $league_names[intval($league_row['id'])] = $league_row['name'];
}

$where_parts = array();
if ($filter === 'no_league') {
    $where_parts[] = 'c.league_id IS NULL';
} elseif ($filter === 'current_league' && $selected_league_id > 0) {
    $where_parts[] = 'c.league_id = ' . intval($selected_league_id);
}
$where_sql = '';
if (!empty($where_parts)) {
    $where_sql = 'WHERE ' . implode(' AND ', $where_parts);
}

$clubs_query = "
    SELECT c.id, c.name, c.league_id, l.name AS league_name
    FROM clubs c
    LEFT JOIN leagues l ON l.id = c.league_id
    $where_sql
    ORDER BY c.name ASC
";
$result_clubs = mysql_query($clubs_query, $db);
$clubs = array();
while ($club = mysql_fetch_assoc($result_clubs)) {
    $clubs[] = $club;
}

admin_page_start('Назначить клубы в лигу', 'Выберите лигу, отметьте нужные клубы и сохраните изменения.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <form method="get" class="panel" style="margin-bottom:12px;">
        <div class="row">
            <div>
                <label for="league_id">Лига</label>
                <select name="league_id" id="league_id" required>
                    <option value="0">-- Выберите лигу --</option>
                    <?php foreach ($league_names as $league_id => $league_name): ?>
                        <option value="<?php echo intval($league_id); ?>" <?php echo $selected_league_id === intval($league_id) ? 'selected' : ''; ?>>
                            <?php echo admin_h($league_name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="filter">Показать клубы</label>
                <select name="filter" id="filter">
                    <option value="all" <?php echo $filter === 'all' ? 'selected' : ''; ?>>Все клубы</option>
                    <option value="no_league" <?php echo $filter === 'no_league' ? 'selected' : ''; ?>>Только без лиги</option>
                    <option value="current_league" <?php echo $filter === 'current_league' ? 'selected' : ''; ?>>Только из выбранной лиги</option>
                </select>
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit">Показать клубы</button>
        </div>
    </form>

    <?php if ($selected_league_id > 0): ?>
        <form method="post">
            <input type="hidden" name="league_id" value="<?php echo intval($selected_league_id); ?>">

            <table>
                <tr>
                    <th style="width:70px;">Выбор</th>
                    <th>Клуб</th>
                    <th>Текущая лига</th>
                </tr>
                <?php foreach ($clubs as $club): ?>
                    <tr>
                        <td>
                            <input
                                type="checkbox"
                                name="club_ids[]"
                                value="<?php echo intval($club['id']); ?>"
                                <?php echo intval($club['league_id']) === $selected_league_id ? 'checked' : ''; ?>
                            >
                        </td>
                        <td><?php echo admin_h($club['name']); ?></td>
                        <td><?php echo admin_h($club['league_name'] ? $club['league_name'] : 'Без лиги'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>

            <div class="actions">
                <button class="btn btn-primary" type="submit">Сохранить выбранные клубы в лигу</button>
            </div>
        </form>
    <?php else: ?>
        <div class="notice">Сначала выберите лигу и нажмите «Показать клубы».</div>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>
