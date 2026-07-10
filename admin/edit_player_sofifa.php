<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sofifa'])) {
    $updated = 0;
    $cleared = 0;
    $errors = array();

    foreach ($_POST['sofifa'] as $player_id => $value) {
        $player_id = intval($player_id);
        if ($player_id <= 0) continue;

        $raw = trim((string)$value);

        if ($raw === '') {
            // Очистка sofifa_id
            $res = mysql_query("UPDATE players SET id_sofifa = NULL WHERE id = $player_id", $db);
            if ($res) $cleared++;
            continue;
        }

        // Если вставили ссылку — извлекаем id (https://sofifa.com/player/239085/... → 239085)
        if (preg_match('~sofifa\.com/player/(\d+)~i', $raw, $m)) {
            $sofifa_id = intval($m[1]);
        } elseif (ctype_digit($raw)) {
            $sofifa_id = intval($raw);
        } else {
            $errors[] = "Игрок #$player_id: некорректное значение «" . admin_h($raw) . "».";
            continue;
        }

        if ($sofifa_id <= 0) {
            $errors[] = "Игрок #$player_id: sofifa_id должен быть положительным.";
            continue;
        }

        $res = mysql_query("UPDATE players SET id_sofifa = $sofifa_id WHERE id = $player_id", $db);
        if ($res) {
            $updated++;
            // Сбросим кэш фото для этого sofifa_id (если был)
            $sf_padded = str_pad((string)$sofifa_id, 6, '0', STR_PAD_LEFT);
            $cache_dir = __DIR__ . '/../img/players/sofifa_cache';
            foreach (array('120', '240', '60') as $size) {
                $miss_file = $cache_dir . '/' . $sf_padded . '_' . $size . '.miss';
                if (is_file($miss_file)) @unlink($miss_file);
            }
        } else {
            $errors[] = "Игрок #$player_id: ошибка БД — " . admin_h(mysql_error($db));
        }
    }

    if ($updated > 0 || $cleared > 0) {
        $message = "Обновлено sofifa_id: $updated, очищено: $cleared.";
        $message_type = 'success';
    }
    if (!empty($errors)) {
        $message .= ($message ? ' ' : '') . implode(' ', $errors);
        $message_type = 'error';
    }
    if (!$message) {
        $message = 'Нет изменений.';
        $message_type = 'info';
    }
}

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$show_missing = isset($_GET['missing']) && $_GET['missing'] === '1';

$players = array();
$where = array();

if ($query !== '') {
    $q_esc = mysql_real_escape_string($query, $db);
    $where[] = "p.name LIKE '%$q_esc%'";
}
if ($show_missing) {
    $where[] = "(p.id_sofifa IS NULL OR p.id_sofifa = 0)";
}

if (!empty($where) || $query !== '' || $show_missing) {
    $where_sql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $sql = "
        SELECT p.id, p.name, p.age, p.position, p.id_sofifa, c.name AS club_name
        FROM players p
        LEFT JOIN clubs c ON c.id = p.club_id
        $where_sql
        ORDER BY p.name ASC
        LIMIT 200
    ";
    $res = mysql_query($sql, $db);
    if ($res) {
        while ($row = mysql_fetch_assoc($res)) {
            $players[] = $row;
        }
    }
}

admin_page_start('Sofifa ID игроков', 'Поиск по фамилии и массовое обновление id_sofifa.');
?>
<style>
.sofifa-search { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:18px; }
.sofifa-search input[type=text] { flex:1; min-width:220px; padding:10px 14px; border-radius:12px; border:1px solid rgba(255,255,255,0.08); background:rgba(0,0,0,0.25); color:var(--text-main); font-size:14px; outline:0; }
.sofifa-search input[type=text]:focus { border-color:var(--accent); }
.sofifa-search label { display:flex; align-items:center; gap:6px; font-size:13px; color:var(--text-muted); cursor:pointer; }
.sofifa-table { width:100%; border-collapse:collapse; font-size:13px; }
.sofifa-table th, .sofifa-table td { padding:8px 10px; border-bottom:1px solid rgba(255,255,255,0.05); text-align:left; vertical-align:middle; }
.sofifa-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); font-weight:600; }
.sofifa-table tr:hover td { background:rgba(255,255,255,0.02); }
.sofifa-photo { width:44px; height:44px; object-fit:contain; background:rgba(0,0,0,0.18); border-radius:6px; }
.sofifa-input { width:170px; padding:6px 8px; border-radius:8px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); color:var(--text-main); font-family:var(--font-mono); font-size:13px; outline:0; }
.sofifa-input:focus { border-color:var(--accent); }
.sofifa-input.changed { border-color:#ffb84d; background:rgba(255,184,77,0.08); }
.sofifa-link { color:var(--accent); text-decoration:none; font-size:11px; }
.sofifa-link:hover { text-decoration:underline; }
.sofifa-actions { position:sticky; bottom:0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); padding:18px 0 8px; display:flex; gap:10px; align-items:center; margin-top:10px; }
.sofifa-empty { padding:24px; text-align:center; color:var(--text-muted); }
.sofifa-pill { display:inline-block; padding:2px 8px; border-radius:999px; background:rgba(255,184,77,0.15); color:#ffb84d; font-size:10px; font-weight:700; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'error' ? 'error' : ($message_type === 'success' ? 'success' : 'info'); ?>"
             style="margin-bottom:16px; padding:10px 14px; border-radius:10px; border:1px solid rgba(255,255,255,0.08);">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <form method="get" class="sofifa-search">
        <input type="text" name="q" placeholder="Поиск по фамилии или имени игрока..." value="<?php echo admin_h($query); ?>" autofocus>
        <label><input type="checkbox" name="missing" value="1" <?php echo $show_missing ? 'checked' : ''; ?>> Только без sofifa_id</label>
        <button class="btn btn-primary" type="submit">Найти</button>
        <?php if ($query !== '' || $show_missing): ?>
            <a class="btn btn-ghost" href="edit_player_sofifa.php">Сброс</a>
        <?php endif; ?>
    </form>

    <?php if ($query === '' && !$show_missing): ?>
        <div class="sofifa-empty">Введите фамилию/имя или включите фильтр «Только без sofifa_id».</div>
    <?php elseif (empty($players)): ?>
        <div class="sofifa-empty">Ничего не найдено.</div>
    <?php else: ?>
        <form method="post">
            <div style="margin-bottom:10px; color:var(--text-muted); font-size:12px;">
                Найдено: <b><?php echo count($players); ?></b>. Можно вставить полную ссылку <code>https://sofifa.com/player/239085/...</code> — ID выберется автоматически. Очистить поле = удалить sofifa_id.
            </div>
            <table class="sofifa-table">
                <thead>
                    <tr>
                        <th></th>
                        <th>Игрок</th>
                        <th>Клуб</th>
                        <th>Возр.</th>
                        <th>Поз.</th>
                        <th>Sofifa ID</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($players as $p): ?>
                    <?php
                        $pid = intval($p['id']);
                        $sf = trim((string)$p['id_sofifa']);
                        $photo = 'img/players/default.png';
                        if ($sf !== '' && strlen($sf) >= 4) {
                            $sf_padded = str_pad($sf, 6, '0', STR_PAD_LEFT);
                            $photo = '../draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf_padded, 0, 3) . '/' . substr($sf_padded, 3) . '/26_120.png');
                        } elseif (is_file(__DIR__ . '/../img/players/' . $pid . '.png')) {
                            $photo = '../img/players/' . $pid . '.png';
                        } else {
                            $photo = '../img/players/default.png';
                        }
                    ?>
                    <tr>
                        <td><img class="sofifa-photo" src="<?php echo admin_h($photo); ?>" alt=""></td>
                        <td>
                            <a class="sofifa-link" href="../player.php?id=<?php echo $pid; ?>" target="_blank" style="color:var(--text-main); font-weight:600; font-size:13px;">
                                <?php echo admin_h($p['name']); ?>
                            </a>
                            <?php if ($sf === '' || $sf === '0'): ?>
                                <span class="sofifa-pill">нет ID</span>
                            <?php endif; ?>
                            <div style="font-size:10px; color:var(--text-muted); font-family:var(--font-mono);">#<?php echo $pid; ?></div>
                        </td>
                        <td><?php echo admin_h($p['club_name'] !== null ? $p['club_name'] : '—'); ?></td>
                        <td><?php echo intval($p['age']); ?></td>
                        <td style="font-family:var(--font-mono); font-size:11px;"><?php echo admin_h($p['position']); ?></td>
                        <td>
                            <input class="sofifa-input"
                                   type="text"
                                   name="sofifa[<?php echo $pid; ?>]"
                                   value="<?php echo admin_h($sf); ?>"
                                   data-original="<?php echo admin_h($sf); ?>"
                                   placeholder="ID или ссылка sofifa.com"
                                   oninput="this.classList.toggle('changed', this.value.trim() !== this.dataset.original)">
                        </td>
                        <td>
                            <a class="sofifa-link" href="https://sofifa.com/players?keyword=<?php echo urlencode($p['name']); ?>" target="_blank" rel="noopener">🔍 поиск на sofifa</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="sofifa-actions">
                <button class="btn btn-primary" type="submit">💾 Сохранить изменения</button>
                <span style="color:var(--text-muted); font-size:12px;">Только изменённые поля будут отправлены на сервер.</span>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
