<?php
require_once '../includes/auth.php';
require_once '../includes/match_helpers.php';
require_once '../includes/helpers.php';
require_once '../includes/national_team_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$TYPE_LABELS = array(
    'league'         => 'Лига (круговой)',
    'cup'            => 'Кубок (плей-офф)',
    'group_knockout' => 'Группы + плей-офф',
    'european_cup'   => 'Европейский кубок (ЕК)',
    'super_cup'      => 'Суперкубок',
    'custom'         => 'Кастом',
);

if (!isset($_SESSION['comp_create'])) {
    $_SESSION['comp_create'] = array();
}
$state =& $_SESSION['comp_create'];

$message = '';
$error = '';
$step = isset($_GET['step']) ? intval($_GET['step']) : (isset($state['step']) ? $state['step'] : 1);

// Старт визарда — может быть пред-заполнение из шаблона
if (isset($_GET['template_id']) && (empty($state['from_template']) || (int)$state['from_template'] !== intval($_GET['template_id']))) {
    $tid = intval($_GET['template_id']);
    try {
        $stmt = $pdo->prepare("SELECT id, name, logo, trophy_image, type, COALESCE(category,'') AS category, CAST(settings AS CHAR) AS settings, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at FROM competition_templates WHERE id=?");
        $stmt->execute(array($tid));
        $tpl = $stmt->fetch();
        if ($tpl) {
            $tpl_clubs_stmt = $pdo->prepare("SELECT club_id, group_name, seed FROM competition_template_clubs WHERE template_id=? ORDER BY sort_order ASC");
            $tpl_clubs_stmt->execute(array($tid));
            $tpl_clubs = $tpl_clubs_stmt->fetchAll();

            // Копируем файл лого шаблона в новое имя для соревнования —
            // чтобы удаление шаблона не унесло лого соревнования.
            $tpl_logo_for_comp = null;
            if (!empty($tpl['logo'])) {
                $logo_dir = __DIR__ . '/../uploads/competitions/';
                $src = $logo_dir . $tpl['logo'];
                if (is_file($src)) {
                    $ext = strtolower(pathinfo($tpl['logo'], PATHINFO_EXTENSION));
                    $new_name = 'comp_' . time() . '_from_tpl_' . intval($tid) . '.' . $ext;
                    if (@copy($src, $logo_dir . $new_name)) {
                        $tpl_logo_for_comp = $new_name;
                    }
                }
            }

            $state = array(
                'step' => 2,
                'from_template' => $tid,
                'type' => $tpl['type'],
                'participant_type' => 'club',
                'logo' => $tpl_logo_for_comp,
                'trophy_image' => isset($tpl['trophy_image']) ? $tpl['trophy_image'] : null,
                'rounds_count' => (int)$tpl['rounds_count'],
                'win_points' => (int)$tpl['win_points'],
                'draw_points' => (int)$tpl['draw_points'],
                'loss_points' => (int)$tpl['loss_points'],
                'technical_win_score' => $tpl['technical_win_score'],
                'settings' => $tpl['settings'] ? json_decode($tpl['settings'], true) : array(),
                'category' => $tpl['category'],
                'template_clubs' => $tpl_clubs,
            );
            $step = 2;
        }
    } catch (Exception $e) {
        $error = 'Ошибка загрузки шаблона: ' . $e->getMessage();
    }
}

// Reset
if (isset($_GET['reset'])) {
    $_SESSION['comp_create'] = array();
    header('Location: competition_create.php');
    exit;
}

function build_settings_from_post($type, $post) {
    $s = array(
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
        $s['tiebreaker_order'] = $tb_order;
    } elseif ($type === 'cup' || $type === 'super_cup') {
        $s['two_legs'] = !empty($post['two_legs']);
        $s['extra_time'] = !empty($post['extra_time']);
        $s['away_goals_rule'] = !empty($post['away_goals_rule']);
        $s['penalty_shootout'] = !empty($post['penalty_shootout']);
        $s['third_place_match'] = !empty($post['third_place_match']);
        // Кубок лиги: квалификация + сетка из 8, формат каждой стадии отдельно.
        if ($type === 'cup' && !empty($post['league_cup'])) {
            $s['league_cup'] = true;
            $lc = array();
            foreach (array('qual', 'qf', 'sf', 'final') as $stg) {
                $lc[$stg] = (isset($post['lc_legs_' . $stg]) && $post['lc_legs_' . $stg] == '2') ? 2 : 1;
            }
            $s['lc_legs'] = $lc;
        }
    } elseif ($type === 'group_knockout') {
        $s['groups_count'] = max(1, intval($post['groups_count']));
        $s['teams_per_group'] = max(2, intval($post['teams_per_group']));
        $s['advance_count'] = max(1, intval($post['advance_count']));
        // Плей-офф ЧМ — всегда один матч (двухматчевый формат не поддерживается).
        $s['extra_time'] = !empty($post['extra_time']);
        $s['penalty_shootout'] = !empty($post['penalty_shootout']);
    } elseif ($type === 'european_cup') {
        // Формат фиксирован: разница мячей → забитые → победы
        $s['tiebreaker_order'] = array('goal_difference', 'goals_for', 'wins');
    }
    return $s;
}

function group_letter($i) {
    return chr(ord('A') + $i);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'step1') {
            $type = isset($_POST['type']) ? $_POST['type'] : '';
            if (!isset($TYPE_LABELS[$type])) throw new Exception('Выберите тип соревнования.');
            $ptype = (isset($_POST['participant_type']) && $_POST['participant_type'] === 'national_team')
                ? 'national_team' : 'club';
            if ($ptype === 'national_team' && $type !== 'group_knockout') {
                throw new Exception('Сборные (ЧМ) доступны только для формата «Группы + плей-офф».');
            }
            $state['type'] = $type;
            $state['participant_type'] = $ptype;
            $state['step'] = 2;
            $step = 2;

        } elseif ($action === 'step2') {
            $name = trim($_POST['name']);
            $slug = trim($_POST['slug']);
            $season_id = intval($_POST['season_id']);
            $rounds_count = max(1, intval($_POST['rounds_count']));
            $win_points = intval($_POST['win_points']);
            $draw_points = intval($_POST['draw_points']);
            $loss_points = intval($_POST['loss_points']);
            $tw = trim($_POST['technical_win_score']);

            if ($name === '' || $slug === '' || $season_id <= 0) {
                throw new Exception('Название, slug и сезон обязательны.');
            }
            if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
                throw new Exception('Slug — только латиница, цифры, дефис.');
            }
            if (!preg_match('/^\d+:\d+$/', $tw)) {
                throw new Exception('Счёт тех. победы должен быть в формате X:Y.');
            }
            $check = $pdo->prepare("SELECT COUNT(*) FROM competitions WHERE slug=?");
            $check->execute(array($slug));
            if ((int)$check->fetchColumn() > 0) throw new Exception('Slug уже занят.');

            $state['name'] = $name;
            $state['slug'] = $slug;
            $state['season_id'] = $season_id;
            $state['rounds_count'] = $rounds_count;
            $state['win_points'] = $win_points;
            $state['draw_points'] = $draw_points;
            $state['loss_points'] = $loss_points;
            $state['technical_win_score'] = $tw;
            $state['category'] = trim(isset($_POST['category']) ? $_POST['category'] : '');
            $state['settings'] = build_settings_from_post($state['type'], $_POST);

            // Логотип (необязательно)
            $logo_dir = __DIR__ . '/../uploads/competitions/';
            $new_logo = pm5_save_competition_logo(isset($_FILES['logo']) ? $_FILES['logo'] : null, 'comp', $logo_dir);
            if ($new_logo !== null) {
                // Если уже был ранее загруженный — удалим, чтобы не плодить файлы
                if (!empty($state['logo']) && file_exists($logo_dir . $state['logo'])) {
                    @unlink($logo_dir . $state['logo']);
                }
                $state['logo'] = $new_logo;
            } elseif (!empty($_POST['clear_logo'])) {
                if (!empty($state['logo']) && file_exists($logo_dir . $state['logo'])) {
                    @unlink($logo_dir . $state['logo']);
                }
                $state['logo'] = null;
            }

            // Трофей (необязательно): выбор из uploads/trophy/ или загрузка нового
            require_once __DIR__ . '/../includes/trophy_helpers.php';
            $tr_up = pm5_save_trophy_image(isset($_FILES['trophy_file']) ? $_FILES['trophy_file'] : null);
            if ($tr_up !== null) {
                $state['trophy_image'] = $tr_up;
            } elseif (isset($_POST['trophy_image'])) {
                $tr_sel = basename(trim($_POST['trophy_image']));
                $state['trophy_image'] = $tr_sel !== '' ? $tr_sel : null;
            }

            $state['step'] = 3;
            $step = 3;

        } elseif ($action === 'step3') {
            $ptype = isset($state['participant_type']) ? $state['participant_type'] : 'club';
            $is_nt = ($ptype === 'national_team');

            $ids = isset($_POST['club_ids']) ? array_map('intval', $_POST['club_ids']) : array();
            $ids = array_unique(array_filter($ids));
            if (count($ids) < 2) throw new Exception($is_nt ? 'Нужно минимум 2 сборные.' : 'Нужно минимум 2 клуба.');

            $participants = array();
            foreach ($ids as $pid) {
                $g = isset($_POST['group_' . $pid]) ? trim($_POST['group_' . $pid]) : null;
                $seed = isset($_POST['seed_' . $pid]) ? intval($_POST['seed_' . $pid]) : null;
                $row = array(
                    'group_name' => ($g === '' ? null : $g),
                    'seed' => ($seed > 0 ? $seed : null),
                );
                if ($is_nt) $row['national_team_id'] = $pid;
                else        $row['club_id'] = $pid;
                $participants[] = $row;
            }

            // Валидация для группового
            if ($state['type'] === 'group_knockout') {
                $expected_total = (int)$state['settings']['groups_count'] * (int)$state['settings']['teams_per_group'];
                if (count($participants) !== $expected_total) {
                    throw new Exception("Для группового этапа нужно ровно $expected_total клубов (групп × команд в группе).");
                }
                foreach ($participants as $p) {
                    if (!$p['group_name']) throw new Exception('Каждому клубу нужно назначить группу.');
                }
            }
            // Валидация для суперкубка: ровно 2 (один матч) или 4 (Финал четырёх)
            if ($state['type'] === 'super_cup') {
                $cnt = count($participants);
                if ($cnt !== 2 && $cnt !== 4) {
                    throw new Exception('Суперкубок: нужно ровно 2 участника (один матч) или 4 (Финал четырёх). Добавлено: ' . $cnt . '.');
                }
            }
            // Валидация для ЕК
            if ($state['type'] === 'european_cup') {
                if (count($participants) !== 20) {
                    throw new Exception('ЕК: нужно ровно 20 участников. Добавлено: ' . count($participants) . '.');
                }
                $champ_counts = array();
                foreach ($participants as $p) {
                    $gn = $p['group_name'] ?: '';
                    if ($gn === '') throw new Exception('ЕК: каждому клубу укажите группу = название чемпионата.');
                    $champ_counts[$gn] = isset($champ_counts[$gn]) ? $champ_counts[$gn] + 1 : 1;
                }
                if (count($champ_counts) !== 5) {
                    throw new Exception('ЕК: нужно ровно 5 чемпионатов (group_name). Найдено: ' . count($champ_counts) . '.');
                }
                foreach ($champ_counts as $gn => $cnt) {
                    if ($cnt !== 4) throw new Exception("ЕК: в чемпионате «{$gn}» должно быть 4 команды (найдено {$cnt}).");
                }
            }

            $state['participants'] = $participants;
            $state['step'] = 4;
            $step = 4;

        } elseif ($action === 'confirm') {
            // Финальное создание
            $pdo->beginTransaction();
            try {
                $ptype = isset($state['participant_type']) ? $state['participant_type'] : 'club';
                $is_nt = ($ptype === 'national_team');

                $stmt = $pdo->prepare("
                    INSERT INTO competitions
                        (name, slug, logo, trophy_image, type, participant_type, category, season_id, status, settings, template_id, rounds_count,
                         win_points, draw_points, loss_points, technical_win_score, created_by, created_at, updated_at)
                    VALUES (?,?,?,?,?,?,?,?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                ");
                $stmt->execute(array(
                    $state['name'], $state['slug'],
                    !empty($state['logo']) ? $state['logo'] : null,
                    !empty($state['trophy_image']) ? $state['trophy_image'] : null,
                    $state['type'],
                    $ptype,
                    (isset($state['category']) && $state['category'] !== '') ? $state['category'] : null,
                    (int)$state['season_id'],
                    json_encode($state['settings']),
                    !empty($state['from_template']) ? (int)$state['from_template'] : null,
                    (int)$state['rounds_count'],
                    (int)$state['win_points'], (int)$state['draw_points'], (int)$state['loss_points'],
                    $state['technical_win_score'],
                    (int)$_SESSION['user']['id'],
                ));
                $cid = (int)$pdo->lastInsertId();

                if ($is_nt) {
                    $insP = $pdo->prepare("INSERT INTO competition_participants
                        (competition_id, participant_type, national_team_id, group_name, seed, status, joined_at)
                        VALUES (?, 'national_team', ?, ?, ?, 'active', NOW())");
                    foreach ($state['participants'] as $p) {
                        $insP->execute(array($cid, (int)$p['national_team_id'], $p['group_name'], $p['seed']));
                    }
                } else {
                    $insP = $pdo->prepare("INSERT INTO competition_participants
                        (competition_id, club_id, group_name, seed, status, joined_at)
                        VALUES (?, ?, ?, ?, 'active', NOW())");
                    foreach ($state['participants'] as $p) {
                        $insP->execute(array($cid, (int)$p['club_id'], $p['group_name'], $p['seed']));
                    }
                }

                // Генерация расписания
                if ($state['type'] === 'league') {
                    pm5_generate_league_schedule($pdo, $cid);
                } elseif ($state['type'] === 'cup' || $state['type'] === 'super_cup') {
                    if ($state['type'] === 'cup' && !empty($state['settings']['league_cup'])) {
                        pm5_generate_league_cup($pdo, $cid);
                    } else {
                        pm5_generate_cup_bracket($pdo, $cid);
                    }
                } elseif ($state['type'] === 'european_cup') {
                    pm5_generate_ec_schedule($pdo, $cid);
                } elseif ($state['type'] === 'group_knockout') {
                    pm5_generate_group_stage($pdo, $cid);
                }

                // Авто-привязка туров к неделям сезона по описаниям недель.
                // Если описания недель содержат «1-2 туры чемпионатов» и т.п. —
                // даты туров проставятся сразу, без ручного захода в season_schedule.
                pm5_auto_assign_rounds_to_weeks($pdo, $cid);

                // Сохранить как шаблон, если попросили
                if (!empty($_POST['save_as_template'])) {
                    $tplName = trim(isset($_POST['template_name']) ? $_POST['template_name'] : '');
                    if ($tplName !== '') {
                        $insT = $pdo->prepare("INSERT INTO competition_templates
                            (name, type, settings, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at)
                            VALUES (?,?,?,?,?,?,?,?,?,NOW())");
                        $insT->execute(array(
                            $tplName, $state['type'], json_encode($state['settings']),
                            (int)$state['rounds_count'], (int)$state['win_points'],
                            (int)$state['draw_points'], (int)$state['loss_points'],
                            $state['technical_win_score'], (int)$_SESSION['user']['id'],
                        ));
                    }
                }

                $pdo->commit();
                $_SESSION['comp_create'] = array();
                // Сборные: страница редактирования матчей ещё не адаптирована (шаг 6) —
                // направляем в список соревнований, где запись отображается корректно.
                if ($is_nt) {
                    header('Location: competitions.php?created=' . $cid);
                } else {
                    header('Location: competition_edit.php?id=' . $cid . '&created=1');
                }
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
        } elseif ($action === 'back') {
            $step = max(1, intval($_POST['target_step']));
            $state['step'] = $step;
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Подгружаем данные для шагов
$seasons = $pdo->query("SELECT id, name, status FROM seasons WHERE status='active' ORDER BY start_date DESC")->fetchAll();
$all_clubs = $pdo->query("SELECT c.id, c.name, l.name AS league_name FROM clubs c JOIN leagues l ON l.id = c.league_id ORDER BY c.name ASC")->fetchAll();
$all_nteams = $pdo->query("SELECT id, name, country FROM national_teams ORDER BY name ASC")->fetchAll();

// Тип участников текущего визарда
$wizard_ptype = isset($state['participant_type']) ? $state['participant_type'] : 'club';
$wizard_is_nt = ($wizard_ptype === 'national_team');

admin_page_start('Создание соревнования', 'Шаг ' . $step . ' из 4');
?>

<section class="panel">
    <div class="steps">
        <span class="pill <?php echo $step === 1 ? 'active' : ($step > 1 ? 'done' : ''); ?>">1. Тип</span>
        <span class="pill <?php echo $step === 2 ? 'active' : ($step > 2 ? 'done' : ''); ?>">2. Настройки</span>
        <span class="pill <?php echo $step === 3 ? 'active' : ($step > 3 ? 'done' : ''); ?>">3. Участники</span>
        <span class="pill <?php echo $step === 4 ? 'active' : ''; ?>">4. Подтверждение</span>
        <a class="pill" href="?reset=1" style="text-decoration:none;">↺ Сбросить</a>
    </div>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>
</section>

<?php if ($step === 1): ?>
<section class="panel">
    <h3>Шаг 1. Выбор типа</h3>
    <form method="post">
        <input type="hidden" name="action" value="step1">
        <div class="row">
            <?php foreach ($TYPE_LABELS as $k => $v): ?>
                <label style="cursor:pointer; padding:14px; border:1px solid rgba(124,182,255,0.25); border-radius:10px;">
                    <input type="radio" name="type" value="<?php echo $k; ?>" required>
                    <strong><?php echo admin_h($v); ?></strong>
                </label>
            <?php endforeach; ?>
        </div>
        <h4 style="margin-top:18px;">Участники</h4>
        <div class="row">
            <label style="cursor:pointer; padding:12px; border:1px solid rgba(124,182,255,0.25); border-radius:10px;">
                <input type="radio" name="participant_type" value="club" checked>
                <strong>Клубы</strong>
            </label>
            <label style="cursor:pointer; padding:12px; border:1px solid rgba(181,255,59,0.28); border-radius:10px;">
                <input type="radio" name="participant_type" value="national_team">
                <strong>Сборные (ЧМ)</strong>
            </label>
        </div>
        <div class="muted" style="margin-top:6px;">
            «Сборные (ЧМ)» доступны только с форматом <strong>«Группы + плей-офф»</strong>.
        </div>
        <div class="muted" style="margin-top:10px;">Можно начать с шаблона: <a href="competition_templates.php">Шаблоны →</a></div>
        <div class="actions"><button class="btn btn-primary" type="submit">Далее →</button></div>
    </form>
</section>

<?php elseif ($step === 2): ?>
<section class="panel">
    <h3>Шаг 2. Настройки <?php echo admin_h($TYPE_LABELS[$state['type']]); ?></h3>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="action" value="step2">

        <?php $cur_logo_url = pm5_competition_logo_url(isset($state['logo']) ? $state['logo'] : null); ?>
        <div class="row">
            <div style="display:flex;align-items:center;gap:14px;">
                <?php if ($cur_logo_url): ?>
                    <img src="../<?php echo admin_h($cur_logo_url); ?>" alt="" style="width:48px;height:48px;object-fit:contain;border-radius:8px;background:rgba(255,255,255,0.05);padding:4px;">
                <?php else: ?>
                    <div style="width:48px;height:48px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(255,255,255,0.05);color:rgba(255,255,255,0.3);font-size:11px;">нет</div>
                <?php endif; ?>
                <div style="flex:1;">
                    <label>Логотип соревнования (png/jpg/svg/webp, до 2 МБ)</label>
                    <input type="file" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/webp">
                    <?php if (!empty($state['logo'])): ?>
                        <label style="display:block;margin-top:6px;font-weight:normal;font-size:12px;">
                            <input type="checkbox" name="clear_logo" value="1"> Удалить загруженный логотип
                        </label>
                    <?php endif; ?>
                    <?php if (!empty($state['from_template']) && empty($state['logo'])): ?>
                        <div class="muted" style="font-size:12px;margin-top:4px;">Если не загружать — будет использован логотип шаблона.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="row">
            <?php require_once __DIR__ . '/../includes/trophy_helpers.php';
            $cur_ct = !empty($state['trophy_image']) ? $state['trophy_image'] : '';
            $ct_opts = pm5_trophy_image_options(); ?>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <?php if ($cur_ct): ?>
                    <img src="../uploads/trophy/<?php echo admin_h($cur_ct); ?>" alt="" style="width:48px;height:48px;object-fit:contain;border-radius:8px;background:rgba(246,201,74,0.08);padding:4px;">
                <?php else: ?>
                    <div style="width:48px;height:48px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(246,201,74,0.1);color:#f6c94a;font-size:18px;"><i class="fa-solid fa-trophy"></i></div>
                <?php endif; ?>
                <div style="flex:1;min-width:200px;">
                    <label>Трофей (вручается победителю)</label>
                    <select name="trophy_image">
                        <option value="">— нет —</option>
                        <?php foreach ($ct_opts as $tf): ?>
                        <option value="<?php echo admin_h($tf); ?>" <?php echo $cur_ct === $tf ? 'selected' : ''; ?>><?php echo admin_h($tf); ?></option>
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
                <input type="text" name="name" value="<?php echo admin_h(isset($state['name']) ? $state['name'] : ''); ?>" required>
            </div>
            <div>
                <label>Slug (URL)</label>
                <input type="text" name="slug" value="<?php echo admin_h(isset($state['slug']) ? $state['slug'] : ''); ?>" placeholder="championship-s1" required>
            </div>
            <div>
                <label>Категория</label>
                <select name="category">
                    <option value="">— не указана —</option>
                    <?php
                    $cat_options = array('Чемпионат', 'ЕК', 'ЧМ', 'Кубок лиги', 'Суперкубок', 'Другое');
                    $cur_cat = isset($state['category']) ? $state['category'] : '';
                    foreach ($cat_options as $co):
                    ?>
                    <option value="<?php echo admin_h($co); ?>" <?php echo $cur_cat === $co ? 'selected' : ''; ?>><?php echo admin_h($co); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Сезон</label>
                <select name="season_id" required>
                    <option value="">— выберите —</option>
                    <?php foreach ($seasons as $s): ?>
                        <option value="<?php echo (int)$s['id']; ?>" <?php echo ((isset($state['season_id']) ? $state['season_id'] : 0) == $s['id']) ? 'selected' : ''; ?>><?php echo admin_h($s['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$seasons): ?><div class="muted">Нет активных сезонов. <a href="seasons.php">Создать →</a></div><?php endif; ?>
            </div>
        </div>

        <div class="row">
            <div>
                <label>Кругов (для лиги/группы)</label>
                <input type="number" name="rounds_count" min="1" max="4" value="<?php echo (int)(isset($state['rounds_count']) ? $state['rounds_count'] : 2); ?>">
            </div>
            <div>
                <label>Счёт тех. победы</label>
                <input type="text" name="technical_win_score" value="<?php echo admin_h(isset($state['technical_win_score']) ? $state['technical_win_score'] : '3:0'); ?>">
            </div>
            <div>
                <label>Дедлайн на тур (часов)</label>
                <input type="number" name="deadline_hours" min="1" value="<?php echo (int)(isset($state['settings']['deadline_hours']) ? $state['settings']['deadline_hours'] : 168); ?>">
            </div>
        </div>

        <div class="row">
            <div>
                <label>Очки за победу</label>
                <input type="number" name="win_points" value="<?php echo (int)(isset($state['win_points']) ? $state['win_points'] : 3); ?>">
            </div>
            <div>
                <label>Очки за ничью</label>
                <input type="number" name="draw_points" value="<?php echo (int)(isset($state['draw_points']) ? $state['draw_points'] : 1); ?>">
            </div>
            <div>
                <label>Очки за поражение</label>
                <input type="number" name="loss_points" value="<?php echo (int)(isset($state['loss_points']) ? $state['loss_points'] : 0); ?>">
            </div>
        </div>

        <?php if ($state['type'] === 'league'):
            $tb_labels_c = array(
                'goal_difference' => 'Разница мячей',
                'goals_for'       => 'Забитые мячи',
                'wins'            => 'Победы',
                'head_to_head'    => 'Личные встречи',
            );
            $tb_default_c = array('goal_difference', 'goals_for', 'wins', 'head_to_head');
            $tb_order_c = isset($state['settings']['tiebreaker_order']) && is_array($state['settings']['tiebreaker_order'])
                ? $state['settings']['tiebreaker_order'] : $tb_default_c;
            foreach ($tb_default_c as $tb) { if (!in_array($tb, $tb_order_c)) $tb_order_c[] = $tb; }
        ?>
            <h4>Лига</h4>
            <label style="margin-bottom:4px; display:block;">Приоритет критериев при равенстве очков (перетащите для изменения):</label>
            <ul class="sortable-list" id="tiebreaker-list-c">
                <?php foreach ($tb_order_c as $tb_key): if (!isset($tb_labels_c[$tb_key])) continue; ?>
                <li class="sort-item" draggable="true" data-val="<?php echo $tb_key; ?>">
                    <span class="drag-handle">⠿</span> <?php echo $tb_labels_c[$tb_key]; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <input type="hidden" name="tiebreaker_order" id="tiebreaker_order_c" value="<?php echo implode(',', $tb_order_c); ?>">
        <?php elseif ($state['type'] === 'european_cup'): ?>
            <h4>Европейский кубок (ЕК)</h4>
            <div class="notice" style="background:rgba(124,182,255,0.08); border:1px solid rgba(124,182,255,0.25); border-radius:6px; padding:10px 14px; font-size:13px; color:#a8c8ff; margin:8px 0;">
                <strong>Фиксированный формат:</strong> 20 участников (по 4 из каждого из 5 чемпионатов) · 10 туров, каждая команда играет 8 матчей · Без матчей с командами своего чемпионата · Топ-4 выходят в 1/4, места 5-12 — плей-офф-раунд · 1/8, 1/4, 1/2 — два матча; финал — один.<br>
                <strong>На шаге «Участники»</strong> укажите в поле «Группа» название чемпионата (например: РПЛ, АПЛ, Серия А, Бундеслига, Ла Лига).
            </div>
        <?php elseif ($state['type'] === 'cup' || $state['type'] === 'super_cup'): ?>
            <h4><?php echo $state['type'] === 'super_cup' ? 'Суперкубок' : 'Кубок'; ?></h4>
            <?php if ($state['type'] === 'super_cup'): ?>
            <div class="muted" style="margin-bottom:8px;">2 участника → один матч (финал); 4 участника → 2 полуфинала + финал.</div>
            <?php endif; ?>
            <?php if ($state['type'] === 'cup'):
                $lc_on = !empty($state['settings']['league_cup']);
                $lc_legs = (isset($state['settings']['lc_legs']) && is_array($state['settings']['lc_legs'])) ? $state['settings']['lc_legs'] : array();
                $lc_stage_labels = array('qual' => 'Квалификация', 'qf' => '1/4 финала', 'sf' => '1/2 финала', 'final' => 'Финал');
            ?>
            <div style="border:1px solid rgba(181,255,59,0.28); border-radius:10px; padding:12px 14px; margin:6px 0;">
                <label style="font-weight:600;"><input type="checkbox" id="league_cup_toggle" name="league_cup" value="1" <?php echo $lc_on ? 'checked' : ''; ?>> Кубок лиги (с квалификацией)</label>
                <div class="muted" style="font-size:12px; margin:4px 0 8px;">Худшие по посеву команды играют квалификацию, победители + прямые участники образуют сетку из 8 (1/4 → 1/2 → Финал). Число квалов зависит от размера лиги: 10 команд → 4, 12 команд → 8. Посев задаётся на шаге «Участники».</div>
                <div id="lc_legs_box" style="<?php echo $lc_on ? '' : 'display:none;'; ?>">
                    <div class="muted" style="font-size:12px; margin-bottom:4px;">Формат каждой стадии:</div>
                    <div class="row">
                        <?php foreach ($lc_stage_labels as $stg => $lbl):
                            $cur = (isset($lc_legs[$stg]) && intval($lc_legs[$stg]) === 2) ? 2 : 1; ?>
                        <div>
                            <label><?php echo $lbl; ?></label>
                            <select name="lc_legs_<?php echo $stg; ?>">
                                <option value="1" <?php echo $cur === 1 ? 'selected' : ''; ?>>Один матч</option>
                                <option value="2" <?php echo $cur === 2 ? 'selected' : ''; ?>>Два матча</option>
                            </select>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="muted" style="font-size:12px; margin-top:4px;">«Два матча» — противостояние в 2 игры со сменой поля, победитель по сумме. Для кубка лиги действует этот формат по стадиям (флаг «Двухматчевые противостояния» ниже игнорируется).</div>
                </div>
            </div>
            <?php endif; ?>
            <label><input type="checkbox" name="two_legs" value="1" <?php echo !empty($state['settings']['two_legs']) ? 'checked' : ''; ?>> Двухматчевые противостояния</label>
            <label><input type="checkbox" name="extra_time" value="1" <?php echo !empty($state['settings']['extra_time']) ? 'checked' : ''; ?>> Дополнительное время</label>
            <label><input type="checkbox" name="away_goals_rule" value="1" <?php echo !empty($state['settings']['away_goals_rule']) ? 'checked' : ''; ?>> Правило выездного гола</label>
            <label><input type="checkbox" name="penalty_shootout" value="1" <?php echo !empty($state['settings']['penalty_shootout']) ? 'checked' : ''; ?>> Серия пенальти</label>
            <label><input type="checkbox" name="third_place_match" value="1" <?php echo !empty($state['settings']['third_place_match']) ? 'checked' : ''; ?>> Матч за 3-е место</label>
            <?php if ($state['type'] === 'cup'): ?>
            <script>
            (function(){
                var t = document.getElementById('league_cup_toggle'), b = document.getElementById('lc_legs_box');
                if (t && b) t.addEventListener('change', function(){ b.style.display = this.checked ? '' : 'none'; });
            })();
            </script>
            <?php endif; ?>
        <?php elseif ($state['type'] === 'group_knockout'): ?>
            <h4>Группы + плей-офф</h4>
            <div class="row">
                <div><label>Кол-во групп</label><input type="number" name="groups_count" min="1" value="<?php echo (int)(isset($state['settings']['groups_count']) ? $state['settings']['groups_count'] : 8); ?>"></div>
                <div><label>Команд в группе</label><input type="number" name="teams_per_group" min="2" value="<?php echo (int)(isset($state['settings']['teams_per_group']) ? $state['settings']['teams_per_group'] : 4); ?>"></div>
                <div><label>Выходят из группы</label><input type="number" name="advance_count" min="1" value="<?php echo (int)(isset($state['settings']['advance_count']) ? $state['settings']['advance_count'] : 2); ?>"></div>
            </div>
            <label><input type="checkbox" name="extra_time" value="1" <?php echo !empty($state['settings']['extra_time']) ? 'checked' : ''; ?>> Доп. время в плей-офф</label>
            <label><input type="checkbox" name="penalty_shootout" value="1" <?php echo !empty($state['settings']['penalty_shootout']) ? 'checked' : ''; ?>> Пенальти в плей-офф</label>
        <?php endif; ?>

        <div class="actions">
            <button class="btn" type="submit" formaction="?step=1" formmethod="get">← Назад</button>
            <button class="btn btn-primary" type="submit">Далее →</button>
        </div>
    </form>
</section>

<?php elseif ($step === 3): ?>
<section class="panel">
    <h3>Шаг 3. Участники</h3>
    <form method="post">
        <input type="hidden" name="action" value="step3">
        <?php
        $is_group = $state['type'] === 'group_knockout';
        $is_cup = ($state['type'] === 'cup' || $state['type'] === 'super_cup');
        $is_ec = $state['type'] === 'european_cup';
        $groups_count = $is_group ? (int)$state['settings']['groups_count'] : 0;
        $teams_per_group = $is_group ? (int)$state['settings']['teams_per_group'] : 0;
        ?>
        <?php if ($is_group): ?>
            <div class="muted">Нужно ровно <?php echo $groups_count * $teams_per_group; ?> клубов (<?php echo $groups_count; ?> групп × <?php echo $teams_per_group; ?>).
            Для каждого выбранного клуба укажите букву группы (A, B, C...).</div>
        <?php elseif ($is_cup): ?>
            <div class="muted">Можно указать seed (посев) для жеребьёвки. Чем меньше число — тем выше посев.</div>
        <?php elseif ($is_ec): ?>
            <div class="muted">Нужно ровно <strong>20 клубов</strong> — по 4 из каждого из 5 чемпионатов. Чемпионат подставляется автоматически из лиги клуба.</div>
        <?php endif; ?>

        <?php
        $tpl_club_map = array();
        if (!empty($state['template_clubs'])) {
            foreach ($state['template_clubs'] as $tc) {
                $tpl_club_map[(int)$tc['club_id']] = $tc;
            }
        }
        ?>
        <?php if ($wizard_is_nt): ?>
        <div class="muted">Отметьте сборные-участницы и укажите букву группы (A, B, C…) для каждой.</div>
        <div class="club-grid">
            <?php if (!$all_nteams): ?>
                <div class="muted">Сборных пока нет. <a href="national_teams.php">Создать →</a></div>
            <?php endif; ?>
            <?php foreach ($all_nteams as $t): $cid = (int)$t['id']; ?>
                <div class="club-row">
                    <label>
                        <input type="checkbox" name="club_ids[]" value="<?php echo $cid; ?>">
                        <?php echo pm5_nt_logo_html($t, 20); ?> <?php echo admin_h($t['name']); ?>
                    </label>
                    <input type="text" name="group_<?php echo $cid; ?>" maxlength="2" placeholder="A">
                </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="club-grid">
            <?php foreach ($all_clubs as $c): ?>
                <?php $cid = (int)$c['id']; $from_tpl = isset($tpl_club_map[$cid]) ? $tpl_club_map[$cid] : null; ?>
                <div class="club-row">
                    <label>
                        <input type="checkbox" name="club_ids[]" value="<?php echo $cid; ?>"<?php echo $from_tpl ? ' checked' : ''; ?>>
                        <?php echo admin_h($c['name']); ?>
                    </label>
                    <?php if ($is_group): ?>
                        <input type="text" name="group_<?php echo $cid; ?>" maxlength="2" placeholder="A" value="<?php echo $from_tpl ? admin_h($from_tpl['group_name']) : ''; ?>">
                    <?php elseif ($is_cup): ?>
                        <input type="number" name="seed_<?php echo $cid; ?>" placeholder="seed" min="1" value="<?php echo $from_tpl && $from_tpl['seed'] ? (int)$from_tpl['seed'] : ''; ?>">
                    <?php elseif ($is_ec): ?>
                        <input type="hidden" name="group_<?php echo $cid; ?>" value="<?php echo admin_h($c['league_name']); ?>">
                        <?php if ($c['league_name']): ?><span class="muted" style="font-size:12px;"><?php echo admin_h($c['league_name']); ?></span><?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="actions">
            <button class="btn" type="submit" formaction="?step=2" formmethod="get">← Назад</button>
            <button class="btn btn-primary" type="submit">Далее →</button>
        </div>
    </form>
</section>

<?php elseif ($step === 4): ?>
<?php
$club_names = array();
foreach ($all_clubs as $c) $club_names[(int)$c['id']] = $c['name'];
$nt_names = array();
foreach ($all_nteams as $t) $nt_names[(int)$t['id']] = $t['name'];
$season_name = '';
foreach ($seasons as $s) if ((int)$s['id'] === (int)$state['season_id']) $season_name = $s['name'];
$participants = isset($state['participants']) ? $state['participants'] : array();
$confirm_is_nt = (isset($state['participant_type']) && $state['participant_type'] === 'national_team');
// Имя участника независимо от типа
$participant_name = function($p) use ($confirm_is_nt, $club_names, $nt_names) {
    if ($confirm_is_nt) {
        $id = (int)(isset($p['national_team_id']) ? $p['national_team_id'] : 0);
        return isset($nt_names[$id]) ? $nt_names[$id] : '?';
    }
    $id = (int)(isset($p['club_id']) ? $p['club_id'] : 0);
    return isset($club_names[$id]) ? $club_names[$id] : '?';
};
?>
<section class="panel">
    <h3>Шаг 4. Подтверждение</h3>
    <?php $confirm_logo_url = pm5_competition_logo_url(isset($state['logo']) ? $state['logo'] : null); ?>
    <?php if ($confirm_logo_url): ?>
        <div style="margin-bottom:14px;display:flex;align-items:center;gap:14px;">
            <img src="../<?php echo admin_h($confirm_logo_url); ?>" alt="" style="width:64px;height:64px;object-fit:contain;border-radius:8px;background:rgba(255,255,255,0.05);padding:6px;">
            <span class="muted">Логотип соревнования</span>
        </div>
    <?php endif; ?>
    <table class="preview-table">
        <tr><td>Название</td><td><strong><?php echo admin_h($state['name']); ?></strong></td></tr>
        <tr><td>Slug</td><td><?php echo admin_h($state['slug']); ?></td></tr>
        <tr><td>Тип</td><td><?php echo admin_h($TYPE_LABELS[$state['type']]); ?></td></tr>
        <tr><td>Участники</td><td><?php echo $confirm_is_nt ? 'Сборные (ЧМ)' : 'Клубы'; ?></td></tr>
        <tr><td>Сезон</td><td><?php echo admin_h($season_name); ?></td></tr>
        <tr><td>Кругов</td><td><?php echo (int)$state['rounds_count']; ?></td></tr>
        <tr><td>Очки (П/Н/П)</td><td><?php echo (int)$state['win_points'] . ' / ' . (int)$state['draw_points'] . ' / ' . (int)$state['loss_points']; ?></td></tr>
        <tr><td>Тех. победа</td><td><?php echo admin_h($state['technical_win_score']); ?></td></tr>
        <tr><td>Дедлайн на тур</td><td><?php echo (int)(isset($state['settings']['deadline_hours']) ? $state['settings']['deadline_hours'] : 168); ?> ч</td></tr>
        <tr><td>Доп. настройки</td><td><pre style="margin:0; white-space:pre-wrap;"><?php
$_json_flags = 0;
if (defined('JSON_UNESCAPED_UNICODE')) $_json_flags |= JSON_UNESCAPED_UNICODE;
if (defined('JSON_PRETTY_PRINT'))      $_json_flags |= JSON_PRETTY_PRINT;
echo admin_h(json_encode($state['settings'], $_json_flags));
?></pre></td></tr>
        <tr><td>Участников</td><td><?php echo count($participants); ?></td></tr>
    </table>

    <h4>Список участников</h4>
    <table>
        <tr><th><?php echo $confirm_is_nt ? 'Сборная' : 'Клуб'; ?></th><?php if ($state['type'] === 'group_knockout'): ?><th>Группа</th><?php endif; ?><?php if ($state['type'] === 'cup' || $state['type'] === 'super_cup'): ?><th>Seed</th><?php endif; ?></tr>
        <?php foreach ($participants as $p): ?>
            <tr>
                <td><?php echo admin_h($participant_name($p)); ?></td>
                <?php if ($state['type'] === 'group_knockout'): ?><td><?php echo admin_h(isset($p['group_name']) ? $p['group_name'] : ''); ?></td><?php endif; ?>
                <?php if ($state['type'] === 'cup' || $state['type'] === 'super_cup'): ?><td><?php echo $p['seed'] ? (int)$p['seed'] : '—'; ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>

    <form method="post" style="margin-top:20px;">
        <input type="hidden" name="action" value="confirm">
        <label><input type="checkbox" id="save-tpl" name="save_as_template" value="1"> Сохранить как шаблон</label>
        <input type="text" name="template_name" id="tpl-name" placeholder="Название шаблона" style="display:none; margin-top:6px;">
        <div class="actions">
            <button class="btn" type="submit" formaction="?step=3" formmethod="get">← Назад</button>
            <button class="btn btn-primary" type="submit">✓ Создать соревнование</button>
        </div>
    </form>
</section>
<script>
document.getElementById('save-tpl').addEventListener('change', function () {
    document.getElementById('tpl-name').style.display = this.checked ? 'block' : 'none';
});
</script>
<?php endif; ?>

<script>
(function() {
    function initSortable(listId, inputId) {
        var list = document.getElementById(listId);
        var input = document.getElementById(inputId);
        if (!list || !input) return;
        var dragging = null;
        list.addEventListener('dragstart', function(e) {
            dragging = e.target.closest('li');
            setTimeout(function() { if (dragging) dragging.style.opacity = '0.5'; }, 0);
        });
        list.addEventListener('dragend', function() {
            if (dragging) dragging.style.opacity = '';
            dragging = null;
            syncInput();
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
        function syncInput() {
            var vals = [];
            list.querySelectorAll('li[data-val]').forEach(function(li) { vals.push(li.getAttribute('data-val')); });
            input.value = vals.join(',');
        }
    }
    initSortable('tiebreaker-list-c', 'tiebreaker_order_c');
})();
</script>
<?php admin_page_end(); ?>
