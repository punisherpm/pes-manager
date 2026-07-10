<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

// Колонка players.skin_color может отсутствовать — создаём при первом заходе,
// иначе SELECT с p.skin_color упадёт и список будет пустым.
$col = mysql_query("SHOW COLUMNS FROM players LIKE 'skin_color'", $db);
if ($col !== false && mysql_num_rows($col) === 0) {
    mysql_query("ALTER TABLE players ADD COLUMN skin_color TINYINT NULL DEFAULT NULL", $db);
}

$message = '';
$message_type = '';

// ── Сохранение ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['skin']) && is_array($_POST['skin'])) {
    $updated = 0;
    $cleared = 0;
    foreach ($_POST['skin'] as $player_id => $value) {
        $player_id = intval($player_id);
        if ($player_id <= 0) continue;
        $raw = trim((string)$value);

        if ($raw === '') {
            if (mysql_query("UPDATE players SET skin_color = NULL WHERE id = $player_id", $db)) $cleared++;
            continue;
        }
        if (!ctype_digit($raw)) continue;
        $skin = intval($raw);
        if ($skin < 1) $skin = 1;
        if ($skin > 4) $skin = 4;
        if (mysql_query("UPDATE players SET skin_color = $skin WHERE id = $player_id", $db)) $updated++;
    }

    if ($updated > 0 || $cleared > 0) {
        $message = "Обновлено: $updated, очищено: $cleared.";
        $message_type = 'success';
    } else {
        $message = 'Нет изменений.';
        $message_type = 'info';
    }
}

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$show_missing = isset($_GET['missing']) && $_GET['missing'] === '1';

$players = array();
$is_search = ($query !== '');
$where = array();
if ($is_search) {
    $q_esc = mysql_real_escape_string($query, $db);
    $where[] = "p.name LIKE '%$q_esc%'";
} else {
    // По умолчанию — все задрафченные игроки (критерий как в list_drafts.php).
    $where[] = "p.id IN (SELECT player_id FROM transfer_listings WHERE transfer_type LIKE 'draft%')";
}
if ($show_missing) {
    $where[] = "p.skin_color IS NULL";
}
$where_sql = 'WHERE ' . implode(' AND ', $where);
$limit = $is_search ? 300 : 2000;
$sql = "
    SELECT p.id, p.name, p.age, p.position, p.nationality, p.skin_color, p.id_sofifa, p.id_pes, c.name AS club_name
    FROM players p
    LEFT JOIN clubs c ON c.id = p.club_id
    $where_sql
    ORDER BY p.name ASC
    LIMIT $limit
";
$res = mysql_query($sql, $db);
if ($res) {
    while ($row = mysql_fetch_assoc($res)) $players[] = $row;
}

$palette = pm5_skin_palette();

admin_page_start('Цвет кожи игроков', 'Поиск по фамилии и правка skin_color (1 светлый — 4 тёмный). Уходит в option-файл через реестр.');
?>
<style>
.skin-search { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
.skin-search input[type=text] { flex:1; min-width:220px; padding:10px 14px; border-radius:12px; border:1px solid rgba(255,255,255,0.08); background:rgba(0,0,0,0.25); color:var(--text-main); font-size:14px; outline:0; }
.skin-search input[type=text]:focus { border-color:var(--accent); }
.skin-search label { display:flex; align-items:center; gap:6px; font-size:13px; color:var(--text-muted); cursor:pointer; }
.skin-legend { display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin:0 0 16px; font-size:12px; color:var(--text-muted); }
.skin-legend .sw { display:flex; flex-direction:column; align-items:center; gap:3px; }
.skin-legend .dot { width:26px; height:26px; border-radius:50%; border:1px solid rgba(0,0,0,0.35); box-shadow:0 0 0 1px rgba(255,255,255,0.12); }
.skin-table { width:100%; border-collapse:collapse; font-size:13px; }
.skin-table th, .skin-table td { padding:8px 10px; border-bottom:1px solid rgba(255,255,255,0.05); text-align:left; vertical-align:middle; }
.skin-table th { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); font-weight:600; }
.skin-table tr:hover td { background:rgba(255,255,255,0.02); }
.skin-photo { width:40px; height:40px; object-fit:contain; background:rgba(0,0,0,0.18); border-radius:6px; display:block; }
.skin-cell { display:flex; align-items:center; gap:10px; }
.skin-prev { width:22px; height:22px; border-radius:50%; border:1px solid rgba(0,0,0,0.35); box-shadow:0 0 0 1px rgba(255,255,255,0.12); flex:0 0 auto; }
.skin-prev.na { border:1px dashed rgba(255,255,255,0.3); box-shadow:none; }
.skin-select { padding:6px 8px; border-radius:8px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); color:var(--text-main); font-family:var(--font-mono); font-size:13px; outline:0; }
.skin-select.changed { border-color:#ffb84d; background:rgba(255,184,77,0.08); }
.skin-actions { position:sticky; bottom:0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); padding:18px 0 8px; display:flex; gap:10px; align-items:center; margin-top:10px; }
.skin-empty { padding:24px; text-align:center; color:var(--text-muted); }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'error' ? 'error' : ($message_type === 'success' ? 'success' : 'info'); ?>"
             style="margin-bottom:16px; padding:10px 14px; border-radius:10px; border:1px solid rgba(255,255,255,0.08);">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <div class="skin-legend">
        <span style="margin-right:4px;">Шкала:</span>
        <?php foreach ($palette as $n => $hex): ?>
            <span class="sw"><span class="dot" style="background:<?php echo $hex; ?>;"></span><?php echo $n; ?></span>
        <?php endforeach; ?>
        <span style="margin-left:8px;">(1 = светлый, 4 = тёмный; оттенки приблизительные)</span>
    </div>

    <form method="get" class="skin-search">
        <input type="text" name="q" placeholder="Поиск по фамилии (пусто = все задрафченные)..." value="<?php echo admin_h($query); ?>">
        <label><input type="checkbox" name="missing" value="1" <?php echo $show_missing ? 'checked' : ''; ?>> Только без значения</label>
        <button class="btn btn-primary" type="submit">Найти</button>
        <?php if ($query !== '' || $show_missing): ?>
            <a class="btn btn-ghost" href="edit_player_skin.php">Сброс к драфтам</a>
        <?php endif; ?>
    </form>

    <?php if (empty($players)): ?>
        <div class="skin-empty"><?php echo $is_search ? 'Ничего не найдено.' : 'Задрафченных игроков не найдено.'; ?></div>
    <?php else: ?>
        <form method="post">
            <div style="margin-bottom:10px; color:var(--text-muted); font-size:12px;">
                <?php if ($is_search): ?>
                    Поиск «<?php echo admin_h($query); ?>»: найдено <b><?php echo count($players); ?></b>.
                <?php else: ?>
                    Задрафченные игроки: <b><?php echo count($players); ?></b>.
                <?php endif; ?>
                Пустое значение = очистить. Кнопка сохраняет все строки разом.
            </div>
            <table class="skin-table">
                <thead>
                    <tr><th></th><th>Игрок</th><th>Клуб</th><th>Нация</th><th>Возр.</th><th>Поз.</th><th>Цвет кожи</th></tr>
                </thead>
                <tbody>
                <?php foreach ($players as $p): ?>
                    <?php
                        $pid = intval($p['id']);
                        $cur = ($p['skin_color'] === null || $p['skin_color'] === '') ? '' : (string)intval($p['skin_color']);
                        $cur_hex = pm5_skin_hex($cur === '' ? null : (int)$cur);
                        $sf = trim((string)$p['id_sofifa']);
                        if ($sf !== '' && strlen($sf) >= 4) {
                            $sf_padded = str_pad($sf, 6, '0', STR_PAD_LEFT);
                            $photo = '../draft.php?img=1&url=' . urlencode('https://cdn.sofifa.net/players/' . substr($sf_padded, 0, 3) . '/' . substr($sf_padded, 3) . '/26_120.png');
                        } elseif (is_file(__DIR__ . '/../img/players/' . $pid . '.png')) {
                            $photo = '../img/players/' . $pid . '.png';
                        } else {
                            $photo = '../img/players/default.png';
                        }
                        $idpes = ($p['id_pes'] === null || $p['id_pes'] === '') ? '' : intval($p['id_pes']);
                    ?>
                    <tr>
                        <td><img class="skin-photo" src="<?php echo admin_h($photo); ?>" alt=""></td>
                        <td>
                            <a class="sofifa-link" href="../player.php?id=<?php echo $pid; ?>" target="_blank" style="color:var(--text-main); font-weight:600; font-size:13px; text-decoration:none;">
                                <?php echo admin_h($p['name']); ?>
                            </a>
                            <div style="font-size:10px; color:var(--text-muted); font-family:var(--font-mono);">id_pes: <?php echo $idpes === '' ? '—' : $idpes; ?></div>
                        </td>
                        <td><?php echo admin_h($p['club_name'] !== null ? $p['club_name'] : '—'); ?></td>
                        <td style="font-size:11px;"><?php echo admin_h($p['nationality'] !== null ? $p['nationality'] : '—'); ?></td>
                        <td><?php echo intval($p['age']); ?></td>
                        <td style="font-family:var(--font-mono); font-size:11px;"><?php echo admin_h($p['position']); ?></td>
                        <td>
                            <div class="skin-cell">
                                <span class="skin-prev <?php echo $cur_hex === '' ? 'na' : ''; ?>" style="<?php echo $cur_hex === '' ? '' : 'background:' . $cur_hex . ';'; ?>"></span>
                                <select class="skin-select" name="skin[<?php echo $pid; ?>]" data-original="<?php echo admin_h($cur); ?>"
                                        onchange="pm5SkinChange(this)">
                                    <option value="" <?php echo $cur === '' ? 'selected' : ''; ?>>—</option>
                                    <?php foreach ($palette as $n => $hex): ?>
                                        <option value="<?php echo $n; ?>" data-hex="<?php echo $hex; ?>" <?php echo ($cur !== '' && (int)$cur === $n) ? 'selected' : ''; ?>><?php echo $n; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="skin-actions">
                <button class="btn btn-primary" type="submit">💾 Сохранить изменения</button>
                <span style="color:var(--text-muted); font-size:12px;">После правок: Синхр. реестра из БД → Скачать ростер CSV → импорт в PESFan Editor.</span>
            </div>
        </form>
    <?php endif; ?>
</section>

<script>
function pm5SkinChange(sel) {
    sel.classList.toggle('changed', sel.value !== sel.dataset.original);
    var prev = sel.parentNode.querySelector('.skin-prev');
    var opt = sel.options[sel.selectedIndex];
    var hex = opt ? opt.getAttribute('data-hex') : '';
    if (hex) { prev.style.background = hex; prev.classList.remove('na'); }
    else { prev.style.background = ''; prev.classList.add('na'); }
}
</script>

<?php admin_page_end(); ?>
