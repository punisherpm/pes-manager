<?php
require_once '../includes/auth.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$message = '';
$error = '';

$TYPE_LABELS = array(
    'league'         => 'Лига (круговой)',
    'cup'            => 'Кубок (плей-офф)',
    'group_knockout' => 'Группы + плей-офф',
    'european_cup'   => 'Европейский кубок (ЕК)',
    'super_cup'      => 'Суперкубок',
    'custom'         => 'Кастом',
);

function build_settings_from_post($type, $post) {
    $settings = array(
        'deadline_hours' => isset($post['deadline_hours']) ? max(1, intval($post['deadline_hours'])) : 168,
    );
    if ($type === 'league') {
        $valid_tb = array('goal_difference', 'goals_for', 'wins', 'head_to_head');
        $tb_raw = isset($post['tiebreaker_order']) ? explode(',', $post['tiebreaker_order']) : $valid_tb;
        $tb_order = array();
        foreach ($tb_raw as $tb) {
            $tb = trim($tb);
            if (in_array($tb, $valid_tb) && !in_array($tb, $tb_order)) $tb_order[] = $tb;
        }
        foreach ($valid_tb as $tb) { if (!in_array($tb, $tb_order)) $tb_order[] = $tb; }
        $settings['tiebreaker_order'] = $tb_order;
    } elseif ($type === 'cup' || $type === 'super_cup') {
        $settings['two_legs'] = !empty($post['two_legs']);
        $settings['extra_time'] = !empty($post['extra_time']);
        $settings['away_goals_rule'] = !empty($post['away_goals_rule']);
        $settings['penalty_shootout'] = !empty($post['penalty_shootout']);
        $settings['third_place_match'] = !empty($post['third_place_match']);
    } elseif ($type === 'group_knockout') {
        $settings['groups_count'] = max(1, intval($post['groups_count']));
        $settings['teams_per_group'] = max(2, intval($post['teams_per_group']));
        $settings['advance_count'] = max(1, intval($post['advance_count']));
        // Плей-офф ЧМ — всегда один матч (двухматчевый формат не поддерживается).
        $settings['extra_time'] = !empty($post['extra_time']);
        $settings['penalty_shootout'] = !empty($post['penalty_shootout']);
    }
    return $settings;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'save') {
            $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
            $name = trim($_POST['name']);
            $type = $_POST['type'];
            $rounds_count = max(1, intval($_POST['rounds_count']));
            $win_points = intval($_POST['win_points']);
            $draw_points = intval($_POST['draw_points']);
            $loss_points = intval($_POST['loss_points']);
            $tw = trim($_POST['technical_win_score']);

            if ($name === '' || !isset($TYPE_LABELS[$type])) {
                throw new Exception('Название и корректный тип обязательны.');
            }
            if (!preg_match('/^\d+:\d+$/', $tw)) {
                throw new Exception('Счёт тех. победы должен быть в формате X:Y.');
            }

            $settings = json_encode(build_settings_from_post($type, $_POST));
            $category = trim(isset($_POST['category']) ? $_POST['category'] : '') ?: null;
            $user_id = (int)$_SESSION['user']['id'];

            // --- Логотип (необязательно)
            require_once __DIR__ . '/../includes/helpers.php';
            $logo_dir = __DIR__ . '/../uploads/competitions/';
            $clear_logo = !empty($_POST['clear_logo']);
            $new_logo_name = pm5_save_competition_logo(isset($_FILES['logo']) ? $_FILES['logo'] : null, 'tpl', $logo_dir);

            if ($id > 0) {
                if ($new_logo_name !== null || $clear_logo) {
                    $logo_value = $clear_logo ? null : $new_logo_name;
                    $stmt = $pdo->prepare("UPDATE competition_templates
                        SET name=?, logo=?, type=?, category=?, settings=?, rounds_count=?, win_points=?, draw_points=?, loss_points=?, technical_win_score=?
                        WHERE id=?");
                    $stmt->execute(array($name, $logo_value, $type, $category, $settings, $rounds_count, $win_points, $draw_points, $loss_points, $tw, $id));
                } else {
                    $stmt = $pdo->prepare("UPDATE competition_templates
                        SET name=?, type=?, category=?, settings=?, rounds_count=?, win_points=?, draw_points=?, loss_points=?, technical_win_score=?
                        WHERE id=?");
                    $stmt->execute(array($name, $type, $category, $settings, $rounds_count, $win_points, $draw_points, $loss_points, $tw, $id));
                }
                $message = 'Шаблон обновлён.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO competition_templates
                    (name, logo, type, category, settings, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())");
                $stmt->execute(array($name, $new_logo_name, $type, $category, $settings, $rounds_count, $win_points, $draw_points, $loss_points, $tw, $user_id));
                $message = 'Шаблон создан.';
            }

            // --- Трофей шаблона (картинка из uploads/trophy/ или загрузка) ---
            require_once __DIR__ . '/../includes/trophy_helpers.php';
            $trophy_sel = isset($_POST['trophy_image']) ? basename(trim($_POST['trophy_image'])) : '';
            $trophy_up  = pm5_save_trophy_image(isset($_FILES['trophy_file']) ? $_FILES['trophy_file'] : null);
            $trophy_value = ($trophy_up !== null) ? $trophy_up : ($trophy_sel !== '' ? $trophy_sel : null);
            $tpl_id = $id > 0 ? $id : (int)$pdo->lastInsertId();
            if ($tpl_id > 0) {
                $pdo->prepare("UPDATE competition_templates SET trophy_image=? WHERE id=?")->execute(array($trophy_value, $tpl_id));
            }
        } elseif ($action === 'delete') {
            $id = intval($_POST['id']);
            $stmt = $pdo->prepare("DELETE FROM competition_templates WHERE id=?");
            $stmt->execute(array($id));
            $message = 'Шаблон удалён.';

        } elseif ($action === 'add_club') {
            $id = intval($_POST['id']);
            $club_ids_add = isset($_POST['club_ids']) ? array_map('intval', (array)$_POST['club_ids']) : array();
            $club_ids_add = array_unique(array_filter($club_ids_add));
            $group_name = trim(isset($_POST['group_name']) ? $_POST['group_name'] : '') ?: null;
            $seed = intval(isset($_POST['seed']) ? $_POST['seed'] : 0) ?: null;
            if ($id <= 0 || empty($club_ids_add)) throw new Exception('Выберите хотя бы один клуб.');
            $ord = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0) FROM competition_template_clubs WHERE template_id=?");
            $ord->execute(array($id));
            $sort = (int)$ord->fetchColumn();
            $ins = $pdo->prepare("INSERT IGNORE INTO competition_template_clubs (template_id, club_id, group_name, seed, sort_order) VALUES (?,?,?,?,?)");
            foreach ($club_ids_add as $cid_add) {
                $sort++;
                $ins->execute(array($id, $cid_add, $group_name, $seed, $sort));
            }
            header('Location: competition_templates.php?edit=' . $id . '&saved=1');
            exit;

        } elseif ($action === 'remove_club') {
            $id = intval($_POST['id']);
            $club_id = intval($_POST['club_id']);
            $del = $pdo->prepare("DELETE FROM competition_template_clubs WHERE template_id=? AND club_id=?");
            $del->execute(array($id, $club_id));
            header('Location: competition_templates.php?edit=' . $id . '&saved=1');
            exit;
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

if (!empty($_GET['saved'])) $message = $message ?: 'Сохранено.';

$edit_id = isset($_GET['edit']) ? intval($_GET['edit']) : 0;
$edit = null;
$edit_clubs = array();
$edit_club_ids = array();
if ($edit_id > 0) {
    $stmt = $pdo->prepare("SELECT id, name, logo, trophy_image, type, COALESCE(category,'') AS category, CAST(settings AS CHAR) AS settings, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at FROM competition_templates WHERE id=?");
    $stmt->execute(array($edit_id));
    $edit = $stmt->fetch();
    if ($edit) {
        $edit['_settings'] = $edit['settings'] ? json_decode($edit['settings'], true) : array();
        $cs = $pdo->prepare("SELECT tc.club_id, tc.group_name, tc.seed, tc.sort_order, cl.name AS club_name
                              FROM competition_template_clubs tc
                              JOIN clubs cl ON cl.id = tc.club_id
                              WHERE tc.template_id=? ORDER BY tc.sort_order ASC, cl.name ASC");
        $cs->execute(array($edit_id));
        $edit_clubs = $cs->fetchAll();
        foreach ($edit_clubs as $ec) $edit_club_ids[] = (int)$ec['club_id'];
    }
}
$all_clubs = $pdo->query("SELECT id, name FROM clubs WHERE league_id IS NOT NULL ORDER BY name ASC")->fetchAll();

$tpls = $pdo->query("SELECT t.id, t.name, t.logo, t.type, CAST(t.settings AS CHAR) AS settings, t.rounds_count, t.win_points, t.draw_points, t.loss_points, t.technical_win_score, t.created_by, t.created_at, u.username AS creator
                     FROM competition_templates t
                     LEFT JOIN users u ON u.id = t.created_by
                     ORDER BY t.id DESC")->fetchAll();
require_once __DIR__ . '/../includes/helpers.php';

function s_val($edit, $key, $default = '') {
    if (!$edit) return $default;
    return isset($edit['_settings'][$key]) ? $edit['_settings'][$key] : $default;
}

admin_page_start($edit ? 'Редактирование шаблона' : 'Шаблоны соревнований',
    'Заготовки настроек, чтобы не настраивать каждый сезон заново.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <h3><?php echo $edit ? 'Редактировать шаблон #' . (int)$edit['id'] : 'Создать шаблон'; ?></h3>
    <form method="post" id="tpl-form" enctype="multipart/form-data">
        <input type="hidden" name="action" value="save">
        <?php if ($edit): ?><input type="hidden" name="id" value="<?php echo (int)$edit['id']; ?>"><?php endif; ?>

        <?php
        $current_logo_name = isset($edit['logo']) ? $edit['logo'] : null;
        $current_logo_url = pm5_competition_logo_url($current_logo_name);
        ?>
        <div class="row">
            <div style="display:flex;align-items:center;gap:14px;">
                <?php if ($current_logo_url): ?>
                    <img src="../<?php echo admin_h($current_logo_url); ?>" alt="" style="width:48px;height:48px;object-fit:contain;border-radius:8px;background:rgba(255,255,255,0.05);padding:4px;">
                <?php else: ?>
                    <div style="width:48px;height:48px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(255,255,255,0.05);color:rgba(255,255,255,0.3);font-size:11px;">нет</div>
                <?php endif; ?>
                <div style="flex:1;">
                    <label>Логотип (png/jpg/svg/webp, до 2 МБ)</label>
                    <input type="file" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/webp">
                    <?php if ($edit && $current_logo_name): ?>
                        <label style="display:block;margin-top:6px;font-weight:normal;font-size:12px;">
                            <input type="checkbox" name="clear_logo" value="1"> Удалить текущий логотип
                        </label>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="row">
            <?php require_once __DIR__ . '/../includes/trophy_helpers.php';
            $cur_tpl_trophy = isset($edit['trophy_image']) ? $edit['trophy_image'] : '';
            $tpl_trophy_opts = pm5_trophy_image_options(); ?>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <?php if ($cur_tpl_trophy): ?>
                    <img src="../uploads/trophy/<?php echo admin_h($cur_tpl_trophy); ?>" alt="" style="width:48px;height:48px;object-fit:contain;border-radius:8px;background:rgba(246,201,74,0.08);padding:4px;">
                <?php else: ?>
                    <div style="width:48px;height:48px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(246,201,74,0.1);color:#f6c94a;font-size:18px;"><i class="fa-solid fa-trophy"></i></div>
                <?php endif; ?>
                <div style="flex:1;min-width:200px;">
                    <label>Трофей (наследуется соревнованиями из шаблона)</label>
                    <select name="trophy_image">
                        <option value="">— нет —</option>
                        <?php foreach ($tpl_trophy_opts as $tf): ?>
                        <option value="<?php echo admin_h($tf); ?>" <?php echo $cur_tpl_trophy === $tf ? 'selected' : ''; ?>><?php echo admin_h($tf); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label style="display:block;margin-top:6px;font-weight:normal;font-size:12px;">или загрузить новый:
                        <input type="file" name="trophy_file" accept="image/png,image/jpeg,image/svg+xml,image/webp">
                    </label>
                </div>
            </div>
        </div>

        <div class="row">
            <div>
                <label>Название</label>
                <input type="text" name="name" value="<?php echo admin_h(isset($edit['name']) ? $edit['name'] : ''); ?>" required>
            </div>
            <div>
                <label>Тип</label>
                <select name="type" id="type-select" required>
                    <?php foreach ($TYPE_LABELS as $k => $v): ?>
                        <option value="<?php echo $k; ?>" <?php echo ((isset($edit['type']) ? $edit['type'] : '') === $k) ? 'selected' : ''; ?>><?php echo $v; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Категория</label>
                <select name="category">
                    <option value="">— не указана —</option>
                    <?php
                    $cat_options_t = array('Чемпионат', 'ЕК', 'ЧМ', 'Кубок лиги', 'Другое');
                    $cur_cat_t = isset($edit['category']) ? $edit['category'] : '';
                    foreach ($cat_options_t as $co): ?>
                    <option value="<?php echo admin_h($co); ?>" <?php echo $cur_cat_t === $co ? 'selected' : ''; ?>><?php echo admin_h($co); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Кругов (для лиги/группы)</label>
                <input type="number" name="rounds_count" min="1" max="4" value="<?php echo (int)(isset($edit['rounds_count']) ? $edit['rounds_count'] : 2); ?>">
            </div>
            <div>
                <label>Счёт тех. победы</label>
                <input type="text" name="technical_win_score" value="<?php echo admin_h(isset($edit['technical_win_score']) ? $edit['technical_win_score'] : '3:0'); ?>">
            </div>
        </div>

        <div class="row">
            <div>
                <label>Очки за победу</label>
                <input type="number" name="win_points" value="<?php echo (int)(isset($edit['win_points']) ? $edit['win_points'] : 3); ?>">
            </div>
            <div>
                <label>Очки за ничью</label>
                <input type="number" name="draw_points" value="<?php echo (int)(isset($edit['draw_points']) ? $edit['draw_points'] : 1); ?>">
            </div>
            <div>
                <label>Очки за поражение</label>
                <input type="number" name="loss_points" value="<?php echo (int)(isset($edit['loss_points']) ? $edit['loss_points'] : 0); ?>">
            </div>
            <div>
                <label>Дедлайн на тур, часов</label>
                <input type="number" name="deadline_hours" min="1" value="<?php echo (int)s_val($edit, 'deadline_hours', 168); ?>">
            </div>
        </div>

        <div class="settings-block" data-for="league">
            <h4>Настройки лиги</h4>
            <label style="display:block; margin-bottom:4px;">Приоритет критериев при равенстве очков:</label>
            <?php
            $tb_labels_t = array(
                'goal_difference' => 'Разница мячей',
                'goals_for'       => 'Забитые мячи',
                'wins'            => 'Победы',
                'head_to_head'    => 'Личные встречи',
            );
            $tb_default_t = array('goal_difference', 'goals_for', 'wins', 'head_to_head');
            $tb_order_t = s_val($edit, 'tiebreaker_order', $tb_default_t);
            if (!is_array($tb_order_t)) $tb_order_t = $tb_default_t;
            foreach ($tb_default_t as $tb) { if (!in_array($tb, $tb_order_t)) $tb_order_t[] = $tb; }
            ?>
            <ul class="sortable-list" id="tiebreaker-list-t">
                <?php foreach ($tb_order_t as $tb_key): if (!isset($tb_labels_t[$tb_key])) continue; ?>
                <li class="sort-item" draggable="true" data-val="<?php echo $tb_key; ?>">
                    <span class="drag-handle">⠿</span> <?php echo $tb_labels_t[$tb_key]; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <input type="hidden" name="tiebreaker_order" id="tiebreaker_order_t" value="<?php echo implode(',', $tb_order_t); ?>">
        </div>

        <div class="settings-block" data-for="cup super_cup">
            <h4>Настройки кубка</h4>
            <label><input type="checkbox" name="two_legs" value="1" <?php echo s_val($edit, 'two_legs') ? 'checked' : ''; ?>> Двухматчевые противостояния</label>
            <label><input type="checkbox" name="extra_time" value="1" <?php echo s_val($edit, 'extra_time') ? 'checked' : ''; ?>> Дополнительное время</label>
            <label><input type="checkbox" name="away_goals_rule" value="1" <?php echo s_val($edit, 'away_goals_rule') ? 'checked' : ''; ?>> Правило выездного гола</label>
            <label><input type="checkbox" name="penalty_shootout" value="1" <?php echo s_val($edit, 'penalty_shootout') ? 'checked' : ''; ?>> Серия пенальти</label>
            <label><input type="checkbox" name="third_place_match" value="1" <?php echo s_val($edit, 'third_place_match') ? 'checked' : ''; ?>> Матч за 3-е место</label>
        </div>

        <div class="settings-block" data-for="group_knockout">
            <h4>Настройки группового этапа</h4>
            <div class="row">
                <div>
                    <label>Кол-во групп</label>
                    <input type="number" name="groups_count" min="1" value="<?php echo (int)s_val($edit, 'groups_count', 8); ?>">
                </div>
                <div>
                    <label>Команд в группе</label>
                    <input type="number" name="teams_per_group" min="2" value="<?php echo (int)s_val($edit, 'teams_per_group', 4); ?>">
                </div>
                <div>
                    <label>Выходят из группы (top-N)</label>
                    <input type="number" name="advance_count" min="1" value="<?php echo (int)s_val($edit, 'advance_count', 2); ?>">
                </div>
            </div>
            <label><input type="checkbox" name="extra_time" value="1" <?php echo s_val($edit, 'extra_time') ? 'checked' : ''; ?>> Доп. время в плей-офф</label>
            <label><input type="checkbox" name="penalty_shootout" value="1" <?php echo s_val($edit, 'penalty_shootout') ? 'checked' : ''; ?>> Пенальти в плей-офф</label>
        </div>

        <div class="actions">
            <button class="btn btn-primary" type="submit"><?php echo $edit ? 'Сохранить' : 'Создать шаблон'; ?></button>
            <?php if ($edit): ?>
                <a class="btn" href="competition_templates.php">Отмена</a>
            <?php endif; ?>
        </div>
    </form>
</section>

<?php if ($edit): ?>
<section class="panel">
    <h3>Клубы шаблона (<?php echo count($edit_clubs); ?>)</h3>
    <p class="muted">Эти клубы будут предзаполнены на шаге «Участники» при создании соревнования из этого шаблона.</p>

    <?php if ($edit_clubs): ?>
    <table>
        <tr><th>Клуб</th>
            <?php if ($edit['type'] === 'group_knockout'): ?><th>Группа</th><?php endif; ?>
            <?php if ($edit['type'] === 'cup' || $edit['type'] === 'super_cup'): ?><th>Seed</th><?php endif; ?>
            <th></th>
        </tr>
        <?php foreach ($edit_clubs as $ec): ?>
        <tr>
            <td><?php echo admin_h($ec['club_name']); ?></td>
            <?php if ($edit['type'] === 'group_knockout'): ?><td><?php echo admin_h($ec['group_name'] ?: '—'); ?></td><?php endif; ?>
            <?php if ($edit['type'] === 'cup' || $edit['type'] === 'super_cup'): ?><td><?php echo $ec['seed'] ? (int)$ec['seed'] : '—'; ?></td><?php endif; ?>
            <td>
                <form method="post" class="inline-form" onsubmit="return confirm('Убрать клуб из шаблона?');">
                    <input type="hidden" name="action" value="remove_club">
                    <input type="hidden" name="id" value="<?php echo (int)$edit['id']; ?>">
                    <input type="hidden" name="club_id" value="<?php echo (int)$ec['club_id']; ?>">
                    <button class="btn btn-danger" type="submit" style="padding:2px 8px;">×</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php else: ?>
    <div class="muted">Клубов нет — соревнование будет создаваться с пустым списком участников.</div>
    <?php endif; ?>

    <?php
    $available_clubs = array();
    foreach ($all_clubs as $ac) {
        if (!in_array((int)$ac['id'], $edit_club_ids)) $available_clubs[] = $ac;
    }
    ?>
    <?php if ($available_clubs): ?>
    <form method="post" style="margin-top:14px;">
        <input type="hidden" name="action" value="add_club">
        <input type="hidden" name="id" value="<?php echo (int)$edit['id']; ?>">
        <div style="display:flex; gap:8px; align-items:flex-start; flex-wrap:wrap;">
        <div>
            <label>Добавить клубы <span class="muted" style="font-weight:normal; font-size:12px;">(Ctrl/Cmd для множественного выбора)</span></label>
            <select name="club_ids[]" multiple size="<?php echo min(10, count($available_clubs)); ?>" style="min-width:220px;" required>
                <?php foreach ($available_clubs as $ac): ?>
                    <option value="<?php echo (int)$ac['id']; ?>"><?php echo admin_h($ac['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($edit['type'] === 'group_knockout'): ?>
        <div>
            <label>Группа <span class="muted" style="font-weight:normal; font-size:12px;">(для всех выбранных)</span></label>
            <input type="text" name="group_name" maxlength="2" placeholder="A" style="width:50px;">
        </div>
        <?php endif; ?>
        <?php if ($edit['type'] === 'cup' || $edit['type'] === 'super_cup'): ?>
        <div>
            <label>Seed</label>
            <input type="number" name="seed" min="1" placeholder="1" style="width:60px;">
        </div>
        <?php endif; ?>
        <div style="align-self:flex-end;">
            <button class="btn btn-primary" type="submit">+ Добавить</button>
        </div>
        </div>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel">
    <h3>Список шаблонов</h3>
    <?php if (!$tpls): ?>
        <div class="muted">Шаблонов нет.</div>
    <?php else: ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Название</th>
            <th>Тип</th>
            <th>Кругов</th>
            <th>Очки (П/Н/П)</th>
            <th>ТП</th>
            <th>Создал</th>
            <th>Действия</th>
        </tr>
        <?php foreach ($tpls as $t): ?>
            <tr>
                <td><?php echo (int)$t['id']; ?></td>
                <td>
                    <?php $tpl_logo_url = pm5_competition_logo_url(isset($t['logo']) ? $t['logo'] : null); ?>
                    <span style="display:inline-flex;align-items:center;gap:8px;">
                        <?php if ($tpl_logo_url): ?>
                            <img src="../<?php echo admin_h($tpl_logo_url); ?>" alt="" style="width:22px;height:22px;object-fit:contain;">
                        <?php endif; ?>
                        <?php echo admin_h($t['name']); ?>
                    </span>
                </td>
                <td><?php echo admin_h(isset($TYPE_LABELS[$t['type']]) ? $TYPE_LABELS[$t['type']] : $t['type']); ?></td>
                <td><?php echo (int)$t['rounds_count']; ?></td>
                <td><?php echo (int)$t['win_points'] . ' / ' . (int)$t['draw_points'] . ' / ' . (int)$t['loss_points']; ?></td>
                <td><?php echo admin_h($t['technical_win_score']); ?></td>
                <td><?php echo admin_h(isset($t['creator']) ? $t['creator'] : '—'); ?></td>
                <td>
                    <a class="btn" href="competition_templates.php?edit=<?php echo (int)$t['id']; ?>">Изменить</a>
                    <a class="btn btn-primary" href="competition_create.php?template_id=<?php echo (int)$t['id']; ?>">Создать соревнование</a>
                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить шаблон?');">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?php echo (int)$t['id']; ?>">
                        <button class="btn btn-danger" type="submit">Удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</section>

<style>
.sortable-list { list-style:none; padding:0; margin:8px 0; max-width:320px; }
.sortable-list li { display:flex; align-items:center; gap:8px; padding:7px 10px; background:rgba(255,255,255,0.07); border:1px solid rgba(255,255,255,0.12); border-radius:4px; margin-bottom:4px; cursor:grab; user-select:none; }
.drag-handle { color:rgba(255,255,255,0.4); font-size:14px; }
</style>
<script>
(function () {
    var sel = document.getElementById('type-select');
    var blocks = document.querySelectorAll('.settings-block');
    function refresh() {
        var t = sel.value;
        blocks.forEach(function (b) {
            var forTypes = (b.getAttribute('data-for') || '').split(' ');
            b.style.display = (forTypes.indexOf(t) !== -1) ? 'block' : 'none';
        });
    }
    sel.addEventListener('change', refresh);
    refresh();

    // Drag-and-drop tiebreaker
    var list = document.getElementById('tiebreaker-list-t');
    var input = document.getElementById('tiebreaker_order_t');
    if (list && input) {
        var dragging = null;
        list.addEventListener('dragstart', function(e) {
            dragging = e.target.closest('li');
            setTimeout(function() { if (dragging) dragging.style.opacity = '0.5'; }, 0);
        });
        list.addEventListener('dragend', function() {
            if (dragging) dragging.style.opacity = '';
            dragging = null;
            var vals = [];
            list.querySelectorAll('li[data-val]').forEach(function(li) { vals.push(li.getAttribute('data-val')); });
            input.value = vals.join(',');
        });
        list.addEventListener('dragover', function(e) {
            e.preventDefault();
            var target = e.target.closest('li');
            if (!target || target === dragging) return;
            var rect = target.getBoundingClientRect();
            if (e.clientY < rect.top + rect.height / 2) {
                list.insertBefore(dragging, target);
            } else {
                list.insertBefore(dragging, target.nextSibling);
            }
        });
    }
})();
</script>
<?php admin_page_end(); ?>
