<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

// ─────────────────────────────────────────────────────────────────────────────
// Прокачки — полное редактирование характеристик игрока.
// Финансовые/трансферные/системные поля сюда НЕ входят (club_id, salary,
// is_on_transfer, on_transfer, needs_salary_update, id_sofifa, id_pes) — у них
// свои разделы админки, а правка отсюда сломала бы денежную/трансферную логику.
// ─────────────────────────────────────────────────────────────────────────────

// Реальные колонки таблицы players (страхует от расхождений схемы на хостинге).
$player_columns = array();      // имя => мета (Null, Type)
$res = mysql_query("SHOW COLUMNS FROM players", $db);
if ($res) {
    while ($c = mysql_fetch_assoc($res)) {
        $player_columns[$c['Field']] = $c;
    }
}
function ps_has_col($name) {
    global $player_columns;
    return isset($player_columns[$name]);
}
function ps_col_nullable($name) {
    global $player_columns;
    return isset($player_columns[$name]) && strtoupper($player_columns[$name]['Null']) === 'YES';
}

// ── Описание полей формы ─────────────────────────────────────────────────────
// type: text | int | check | pos
// Числовые поля прокачки клампуются в [min,max].

$IDENTITY = array(
    'name'          => array('label' => 'Имя',            'type' => 'text'),
    'nationality'   => array('label' => 'Национальность', 'type' => 'text'),
    'age'           => array('label' => 'Возраст',        'type' => 'int', 'min' => 14, 'max' => 55),
    'height'        => array('label' => 'Рост, см',       'type' => 'int', 'min' => 140, 'max' => 220),
    'weight'        => array('label' => 'Вес, кг',        'type' => 'int', 'min' => 40, 'max' => 130),
    'foot_side'     => array('label' => 'Сильная нога',   'type' => 'text', 'list' => array('Right', 'Left')),
    'pitch_side'    => array('label' => 'Сторона',        'type' => 'text', 'list' => array('Right', 'Left', 'Both', 'Center')),
    'position'      => array('label' => 'Лучшая позиция', 'type' => 'text', 'list' => array('GK','CB','SB','WB','DMF','CMF','AMF','WG','WF','SS','CF')),
    'positions_all' => array('label' => 'Все позиции (через запятую)', 'type' => 'text', 'wide' => true),
    'injury'        => array('label' => 'Травматичность (A/B/C)', 'type' => 'text', 'list' => array('A', 'B', 'C')),
    'weak_foot_acc' => array('label' => 'Слабая нога: точность', 'type' => 'int', 'min' => 1, 'max' => 8),
    'weak_foot_freq'=> array('label' => 'Слабая нога: частота',  'type' => 'int', 'min' => 1, 'max' => 8),
    'consistency'   => array('label' => 'Стабильность',   'type' => 'int', 'min' => 1, 'max' => 8),
    'condition'     => array('label' => 'Форма/Кондиция', 'type' => 'int', 'min' => 1, 'max' => 8),
    'skin_color'    => array('label' => 'Цвет кожи',      'type' => 'int', 'min' => 1, 'max' => 4),
);

// Скиллы — 27 числовых атрибутов 1..99 (как в player.php).
$SKILLS = array(
    'attack'=>'Attack','defence'=>'Defence','balance'=>'Balance','stamina'=>'Stamina',
    'speed'=>'Speed','acceleration'=>'Acceleration','response'=>'Response','agility'=>'Agility',
    'dribble_accuracy'=>'Dribble Accuracy','dribble_speed'=>'Dribble Speed',
    'short_pass_accuracy'=>'Short Pass Accuracy','short_pass_speed'=>'Short Pass Speed',
    'long_pass_accuracy'=>'Long Pass Accuracy','long_pass_speed'=>'Long Pass Speed',
    'shot_accuracy'=>'Shot Accuracy','shot_power'=>'Shot Power','shot_technique'=>'Shot Technique',
    'free_kick'=>'Free Kick Accuracy','curling'=>'Curling','header'=>'Header','jump'=>'Jump',
    'technique'=>'Technique','aggression'=>'Aggression','mentality'=>'Mentality',
    'gk_ability'=>'GK Ability','teamwork'=>'Teamwork'
);

// Спецспособности — 23 флага 0/1 (как в player.php $abilities; buildAbilityFlags = 1/0).
$ABILITIES = array(
    'dribbling'=>'Dribbling','tactical_dribble'=>'Tactical Dribble','positioning'=>'Positioning',
    'reaction'=>'Reaction','playmaking'=>'Playmaking','passing'=>'Passing','scoring'=>'Scoring',
    'one_on_one'=>'1-on-1 Scoring','post_player'=>'Post Player','lines'=>'Lines',
    'middle_shooting'=>'Middle Shooting','side'=>'Side','centre'=>'Centre',
    'penalties'=>'Penalties','one_touch_pass'=>'One-touch Pass','outside'=>'Outside',
    'marking'=>'Marking','sliding'=>'Sliding','covering'=>'Covering',
    'd_line_control'=>'D-Line Control','penalty_stopper'=>'Penalty Stopper',
    'one_on_one_stopper'=>'1-on-1 Stopper','long_throw'=>'Long Throw'
);

// Стили и номера — мелкие целые.
$STYLES = array(
    'dribble_style'       => array('label' => 'Стиль дриблинга',   'type' => 'int', 'min' => 0, 'max' => 30),
    'free_kick_style'     => array('label' => 'Стиль штрафных',    'type' => 'int', 'min' => 0, 'max' => 30),
    'pk_style'            => array('label' => 'Стиль пенальти',    'type' => 'int', 'min' => 0, 'max' => 30),
    'drop_kick_style'     => array('label' => 'Стиль вбрасывания', 'type' => 'int', 'min' => 0, 'max' => 30),
    'club_number'         => array('label' => 'Номер в клубе',     'type' => 'int', 'min' => 0, 'max' => 99),
    'international_number' => array('label' => 'Номер в сборной',   'type' => 'int', 'min' => 0, 'max' => 99),
    'classic_number'      => array('label' => 'Классический номер', 'type' => 'int', 'min' => 0, 'max' => 99),
);

// Собираем единую карту мета по всем редактируемым полям (для валидации POST).
$FIELD_META = array();
foreach ($IDENTITY as $f => $m) { $FIELD_META[$f] = $m; }
foreach ($SKILLS as $f => $lbl) { $FIELD_META[$f] = array('label' => $lbl, 'type' => 'int', 'min' => 1, 'max' => 99); }
foreach ($ABILITIES as $f => $lbl) { $FIELD_META[$f] = array('label' => $lbl, 'type' => 'check'); }
foreach ($STYLES as $f => $m) { $FIELD_META[$f] = $m; }

$message = '';
$message_type = '';

// ── Сохранение ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player_id'])) {
    $pid = intval($_POST['player_id']);
    if ($pid <= 0) {
        $message = 'Не указан игрок.';
        $message_type = 'error';
    } else {
        $sets = array();
        foreach ($FIELD_META as $field => $meta) {
            if (!ps_has_col($field)) continue;   // колонки нет в таблице — пропускаем

            $type = $meta['type'];

            if ($type === 'check') {
                // Чекбоксы шлются только когда отмечены; флаг 1/0.
                $val = (isset($_POST['f'][$field]) && $_POST['f'][$field] !== '') ? 1 : 0;
                $sets[] = "`$field` = $val";
                continue;
            }

            if (!isset($_POST['f'][$field])) continue;
            $raw = trim((string)$_POST['f'][$field]);

            if ($type === 'int') {
                if ($raw === '') {
                    if (ps_col_nullable($field)) {
                        $sets[] = "`$field` = NULL";
                    }
                    continue;
                }
                if (!preg_match('/^-?\d+$/', $raw)) continue;
                $v = intval($raw);
                if (isset($meta['min']) && $v < $meta['min']) $v = $meta['min'];
                if (isset($meta['max']) && $v > $meta['max']) $v = $meta['max'];
                $sets[] = "`$field` = $v";
            } else { // text
                if ($raw === '') {
                    $sets[] = ps_col_nullable($field) ? "`$field` = NULL" : "`$field` = ''";
                } else {
                    $sets[] = "`$field` = '" . mysql_real_escape_string($raw, $db) . "'";
                }
            }
        }

        if (empty($sets)) {
            $message = 'Нет полей для сохранения.';
            $message_type = 'info';
        } else {
            $sql = "UPDATE players SET " . implode(', ', $sets) . " WHERE id = $pid LIMIT 1";
            if (mysql_query($sql, $db)) {
                $message = 'Характеристики сохранены (игрок #' . $pid . ').';
                $message_type = 'success';
            } else {
                $message = 'Ошибка БД: ' . admin_h(mysql_error($db));
                $message_type = 'error';
            }
        }
    }
}

// ── Какой игрок выбран ───────────────────────────────────────────────────────
$edit_id = 0;
if (isset($_POST['player_id'])) $edit_id = intval($_POST['player_id']);
if (isset($_GET['id']))         $edit_id = intval($_GET['id']);

$player = null;
if ($edit_id > 0) {
    $r = mysql_query("SELECT * FROM players WHERE id = $edit_id LIMIT 1", $db);
    if ($r && mysql_num_rows($r) > 0) {
        $player = mysql_fetch_assoc($r);
    }
}

// ── Поиск ────────────────────────────────────────────────────────────────────
$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$found = array();
if ($query !== '') {
    $q_esc = mysql_real_escape_string($query, $db);
    $by_id = ctype_digit($query) ? " OR p.id = " . intval($query) : '';
    $sql = "
        SELECT p.id, p.name, p.age, p.position, c.name AS club_name
        FROM players p
        LEFT JOIN clubs c ON c.id = p.club_id
        WHERE p.name LIKE '%$q_esc%' $by_id
        ORDER BY p.name ASC
        LIMIT 100
    ";
    $r = mysql_query($sql, $db);
    if ($r) {
        while ($row = mysql_fetch_assoc($r)) $found[] = $row;
    }
}

// Хелпер для значения поля
function ps_val($field) {
    global $player;
    return ($player !== null && isset($player[$field])) ? $player[$field] : '';
}

admin_page_start('Прокачки', 'Полное редактирование характеристик игрока — имя, скиллы, спецспособности, стили и номера.');
?>
<style>
.ps-search { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:8px; }
.ps-search input[type=text] { flex:1; min-width:240px; padding:10px 14px; border-radius:12px; border:1px solid rgba(255,255,255,0.08); background:rgba(0,0,0,0.25); color:var(--text-main); font-size:14px; outline:0; }
.ps-search input[type=text]:focus { border-color:var(--accent); }
.ps-results { list-style:none; margin:6px 0 0; padding:0; display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:6px; }
.ps-results li a { display:flex; justify-content:space-between; gap:10px; align-items:center; padding:9px 12px; border-radius:10px; border:1px solid var(--border-subtle); background:var(--bg-glass); color:var(--text-main); border-bottom:1px solid var(--border-subtle); }
.ps-results li a:hover { border-color:var(--border-glow); }
.ps-results .meta { color:var(--text-muted); font-size:11px; font-family:var(--font-mono); }

.ps-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:12px 14px; }
.ps-grid .wide { grid-column:1 / -1; }
.ps-field label { display:block; font-size:11px; font-weight:600; color:var(--text-muted); margin:0 0 4px; text-transform:uppercase; letter-spacing:.04em; }
.ps-field input[type=text], .ps-field input[type=number] { width:100%; padding:8px 10px; border-radius:8px; border:1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); color:var(--text-main); font-size:13px; outline:0; }
.ps-field input:focus { border-color:var(--accent); }

.ps-abilities { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:8px 14px; }
.ps-ability { display:flex; align-items:center; gap:9px; padding:8px 11px; border-radius:10px; border:1px solid var(--border-subtle); background:var(--bg-glass); cursor:pointer; font-size:13px; transition:border-color .15s, background .15s; }
.ps-ability:hover { border-color:rgba(255,255,255,0.16); }
.ps-ability.on { border-color:var(--border-glow); background:var(--accent-soft); color:var(--accent); }
.ps-ability input { width:auto; }

.ps-head { display:flex; align-items:center; gap:14px; margin-bottom:6px; }
.ps-head img { width:52px; height:52px; object-fit:contain; background:rgba(0,0,0,0.2); border-radius:8px; }
.ps-head .nm { font-size:16px; font-weight:700; }
.ps-head .id { font-family:var(--font-mono); font-size:11px; color:var(--text-muted); }
.ps-save { position:sticky; bottom:0; background:linear-gradient(180deg, rgba(5,6,10,0), rgba(5,6,10,0.95) 35%); padding:16px 0 6px; display:flex; gap:10px; align-items:center; margin-top:14px; }
</style>

<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'error' ? 'error' : ($message_type === 'success' ? 'success' : 'info'); ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <form method="get" class="ps-search">
        <input type="text" name="q" placeholder="Поиск игрока по имени или ID..." value="<?php echo admin_h($query); ?>" autofocus>
        <button class="btn btn-primary" type="submit">Найти</button>
        <?php if ($query !== ''): ?><a class="btn" href="edit_player_stats.php">Сброс</a><?php endif; ?>
    </form>

    <?php if ($query !== ''): ?>
        <?php if (empty($found)): ?>
            <div class="muted" style="padding:10px 0;">Ничего не найдено.</div>
        <?php else: ?>
            <ul class="ps-results">
                <?php foreach ($found as $f): ?>
                    <li>
                        <a href="edit_player_stats.php?id=<?php echo intval($f['id']); ?>">
                            <span><?php echo admin_h($f['name']); ?></span>
                            <span class="meta">#<?php echo intval($f['id']); ?> · <?php echo admin_h($f['position']); ?> · <?php echo intval($f['age']); ?> · <?php echo admin_h($f['club_name'] !== null ? $f['club_name'] : 'св. агент'); ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($player !== null): ?>
<?php
    $pid = intval($player['id']);
    $photo = '../img/players/default.png';
    if (is_file(__DIR__ . '/../img/players/' . $pid . '.png')) {
        $photo = '../img/players/' . $pid . '.png';
    }
?>
<form method="post">
    <input type="hidden" name="player_id" value="<?php echo $pid; ?>">

    <section class="panel">
        <div class="ps-head">
            <img src="<?php echo admin_h($photo); ?>" alt="">
            <div>
                <div class="nm"><?php echo admin_h($player['name']); ?></div>
                <div class="id">#<?php echo $pid; ?> · <a href="../player.php?id=<?php echo $pid; ?>" target="_blank" style="color:var(--accent);">открыть карточку</a></div>
            </div>
        </div>

        <h4>Идентификация и физика</h4>
        <div class="ps-grid">
            <?php foreach ($IDENTITY as $field => $meta): ?>
                <?php if (!ps_has_col($field)) continue; ?>
                <div class="ps-field<?php echo !empty($meta['wide']) ? ' wide' : ''; ?>">
                    <label for="f_<?php echo $field; ?>"><?php echo admin_h($meta['label']); ?></label>
                    <?php $listId = !empty($meta['list']) ? ('dl_' . $field) : ''; ?>
                    <?php if ($meta['type'] === 'int'): ?>
                        <input type="number" id="f_<?php echo $field; ?>" name="f[<?php echo $field; ?>]"
                               value="<?php echo admin_h(ps_val($field)); ?>"
                               <?php if (isset($meta['min'])) echo 'min="' . intval($meta['min']) . '"'; ?>
                               <?php if (isset($meta['max'])) echo 'max="' . intval($meta['max']) . '"'; ?>>
                    <?php else: ?>
                        <input type="text" id="f_<?php echo $field; ?>" name="f[<?php echo $field; ?>]"
                               value="<?php echo admin_h(ps_val($field)); ?>"
                               <?php if ($listId) echo 'list="' . $listId . '"'; ?>>
                        <?php if ($listId): ?>
                            <datalist id="<?php echo $listId; ?>">
                                <?php foreach ($meta['list'] as $opt): ?><option value="<?php echo admin_h($opt); ?>"><?php endforeach; ?>
                            </datalist>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel">
        <h4>Скиллы (1–99)</h4>
        <div class="ps-grid">
            <?php foreach ($SKILLS as $field => $label): ?>
                <?php if (!ps_has_col($field)) continue; ?>
                <div class="ps-field">
                    <label for="f_<?php echo $field; ?>"><?php echo admin_h($label); ?></label>
                    <input type="number" id="f_<?php echo $field; ?>" name="f[<?php echo $field; ?>]"
                           min="1" max="99" value="<?php echo admin_h(ps_val($field)); ?>">
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel">
        <h4>Спецспособности</h4>
        <div class="ps-abilities">
            <?php foreach ($ABILITIES as $field => $label): ?>
                <?php if (!ps_has_col($field)) continue; ?>
                <?php $on = (intval(ps_val($field)) > 0); ?>
                <label class="ps-ability<?php echo $on ? ' on' : ''; ?>">
                    <input type="checkbox" name="f[<?php echo $field; ?>]" value="1" <?php echo $on ? 'checked' : ''; ?>
                           onchange="this.closest('.ps-ability').classList.toggle('on', this.checked)">
                    <span><?php echo admin_h($label); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel">
        <h4>Стили и номера</h4>
        <div class="ps-grid">
            <?php foreach ($STYLES as $field => $meta): ?>
                <?php if (!ps_has_col($field)) continue; ?>
                <div class="ps-field">
                    <label for="f_<?php echo $field; ?>"><?php echo admin_h($meta['label']); ?></label>
                    <input type="number" id="f_<?php echo $field; ?>" name="f[<?php echo $field; ?>]"
                           <?php if (isset($meta['min'])) echo 'min="' . intval($meta['min']) . '"'; ?>
                           <?php if (isset($meta['max'])) echo 'max="' . intval($meta['max']) . '"'; ?>
                           value="<?php echo admin_h(ps_val($field)); ?>">
                </div>
            <?php endforeach; ?>
        </div>

        <div class="ps-save">
            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Сохранить характеристики</button>
            <a class="btn" href="edit_player_stats.php<?php echo $query !== '' ? ('?q=' . urlencode($query)) : ''; ?>">К поиску</a>
        </div>
    </section>
</form>
<?php elseif ($edit_id > 0): ?>
    <section class="panel"><div class="muted">Игрок #<?php echo $edit_id; ?> не найден.</div></section>
<?php endif; ?>

<?php admin_page_end(); ?>
