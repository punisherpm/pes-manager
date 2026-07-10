<?php
require_once '../includes/auth.php';
require_once '../includes/match_helpers.php';
require_once '../includes/helpers.php';
require_once '../includes/national_team_helpers.php';
require_once '../includes/io_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

// Гарантируем наличие колонки competitions.ec_tier (ярус ЕК для ИО).
pm5_io_ensure_schema($pdo);

$TYPE_LABELS = array(
    'league'         => 'Лига',
    'cup'            => 'Кубок',
    'group_knockout' => 'Группы + плей-офф',
    'european_cup'   => 'Европейский кубок (ЕК)',
    'super_cup'      => 'Суперкубок',
    'custom'         => 'Кастом',
);
$STATUS_LABELS = array(
    'draft' => 'Черновик',
    'active' => 'Активно',
    'finished' => 'Завершено',
    'archived' => 'В архиве',
);

$cid = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($cid <= 0) die('Не указан ID соревнования.');

// Тип участников (клуб/сборная)
$ptype  = pm5_comp_participant_type($pdo, $cid);
$is_nt  = ($ptype === 'national_team');
$pcols  = pm5_participant_cols($ptype);
$pidcol = $pcols['id']; $phcol = $pcols['home']; $pacol = $pcols['away']; $pentity = $pcols['entity'];

$message = '';
$error = '';
$created = !empty($_GET['created']);

function regen_schedule($pdo, $cid, $type) {
    // Удалить существующие туры/матчи (CASCADE удалит matches и события)
    $pdo->prepare("DELETE FROM competition_rounds WHERE competition_id=?")->execute(array($cid));
    $pdo->prepare("DELETE FROM competition_standings WHERE competition_id=?")->execute(array($cid));

    if ($type === 'league') pm5_generate_league_schedule($pdo, $cid);
    elseif ($type === 'cup' || $type === 'super_cup') pm5_generate_cup_bracket($pdo, $cid);
    elseif ($type === 'european_cup') pm5_generate_ec_schedule($pdo, $cid);
    elseif ($type === 'group_knockout') pm5_generate_group_stage($pdo, $cid);

    // После регенерации — повторно привязываем туры к неделям сезона.
    if (function_exists('pm5_auto_assign_rounds_to_weeks')) {
        pm5_auto_assign_rounds_to_weeks($pdo, $cid);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        $stmt = $pdo->prepare("SELECT id, name, slug, logo, type, COALESCE(category,'') AS category, COALESCE(ec_tier,'none') AS ec_tier, season_id, status, CAST(settings AS CHAR) AS settings, template_id, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at, updated_at FROM competitions WHERE id=?");
        $stmt->execute(array($cid));
        $c = $stmt->fetch();
        if (!$c) throw new Exception('Соревнование не найдено.');

        if ($action === 'save_settings') {
            if ($c['status'] !== 'draft') throw new Exception('Менять настройки можно только у черновика.');
            $name = trim($_POST['name']);
            $slug = trim($_POST['slug']);
            $rounds_count = max(1, intval($_POST['rounds_count']));
            $win = intval($_POST['win_points']);
            $draw = intval($_POST['draw_points']);
            $loss = intval($_POST['loss_points']);
            $tw = trim($_POST['technical_win_score']);
            $deadline_h = max(1, intval($_POST['deadline_hours']));

            if (!preg_match('/^[a-z0-9-]+$/', $slug)) throw new Exception('Slug — латиница/цифры/дефис.');
            if (!preg_match('/^\d+:\d+$/', $tw)) throw new Exception('ТП в формате X:Y.');

            $check = $pdo->prepare("SELECT COUNT(*) FROM competitions WHERE slug=? AND id<>?");
            $check->execute(array($slug, $cid));
            if ((int)$check->fetchColumn() > 0) throw new Exception('Slug уже занят.');

            $settings = $c['settings'] ? json_decode($c['settings'], true) : array();
            $settings['deadline_hours'] = $deadline_h;

            if ($c['type'] === 'league') {
                $valid_tb = array('goal_difference', 'goals_for', 'wins', 'head_to_head');
                $tb_raw = isset($_POST['tiebreaker_order']) ? explode(',', $_POST['tiebreaker_order']) : $valid_tb;
                $tb_order = array();
                foreach ($tb_raw as $tb) {
                    $tb = trim($tb);
                    if (in_array($tb, $valid_tb) && !in_array($tb, $tb_order)) $tb_order[] = $tb;
                }
                foreach ($valid_tb as $tb) { if (!in_array($tb, $tb_order)) $tb_order[] = $tb; }
                $settings['tiebreaker_order'] = $tb_order;
            }

            $upd = $pdo->prepare("UPDATE competitions
                SET name=?, slug=?, rounds_count=?, win_points=?, draw_points=?, loss_points=?,
                    technical_win_score=?, settings=?, updated_at=NOW()
                WHERE id=?");
            $upd->execute(array($name, $slug, $rounds_count, $win, $draw, $loss, $tw, json_encode($settings), $cid));
            $message = 'Настройки сохранены. Расписание перегенерировано (если изменилось кол-во кругов).';
            if ((int)$rounds_count !== (int)$c['rounds_count']) {
                regen_schedule($pdo, $cid, $c['type']);
            }

        } elseif ($action === 'add_participant') {
            if ($c['status'] !== 'draft') throw new Exception('Только в черновике.');
            // Поле формы исторически называется club_id, но для ЧМ это id сборной.
            $participant_id = intval($_POST['club_id']);
            $group = trim($_POST['group_name']);
            $seed = isset($_POST['seed']) ? intval($_POST['seed']) : null;
            if ($is_nt) {
                // Проверяем, что сборная существует, до вставки — иначе FK уронил бы
                // запрос сырой ошибкой БД, а через подделанный POST мог прийти любой id. (code-review #5)
                $chk = $pdo->prepare("SELECT COUNT(*) FROM national_teams WHERE id = ?");
                $chk->execute(array($participant_id));
                if ((int)$chk->fetchColumn() === 0) throw new Exception('Сборная не найдена.');
                $stmt = $pdo->prepare("INSERT INTO competition_participants
                    (competition_id, participant_type, national_team_id, group_name, seed, status, joined_at)
                    VALUES (?, 'national_team', ?, ?, ?, 'active', NOW())");
                $stmt->execute(array($cid, $participant_id, $group ?: null, $seed > 0 ? $seed : null));
            } else {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM clubs WHERE id = ?");
                $chk->execute(array($participant_id));
                if ((int)$chk->fetchColumn() === 0) throw new Exception('Клуб не найден.');
                $stmt = $pdo->prepare("INSERT INTO competition_participants
                    (competition_id, club_id, group_name, seed, status, joined_at)
                    VALUES (?,?,?,?,'active',NOW())");
                $stmt->execute(array($cid, $participant_id, $group ?: null, $seed > 0 ? $seed : null));
            }
            regen_schedule($pdo, $cid, $c['type']);
            $message = ($is_nt ? 'Сборная добавлена.' : 'Клуб добавлен.') . ' Расписание перегенерировано.';

        } elseif ($action === 'remove_participant') {
            if ($c['status'] !== 'draft') throw new Exception('Только в черновике.');
            $pid = intval($_POST['participant_id']);
            $pdo->prepare("DELETE FROM competition_participants WHERE id=? AND competition_id=?")
                ->execute(array($pid, $cid));
            regen_schedule($pdo, $cid, $c['type']);
            $message = 'Клуб удалён. Расписание перегенерировано.';

        } elseif ($action === 'update_round_deadline') {
            $rid = intval($_POST['round_id']);
            $deadline = trim($_POST['deadline']);
            if ($deadline === '') $deadline = null;
            $pdo->prepare("UPDATE competition_rounds SET deadline=? WHERE id=? AND competition_id=?")
                ->execute(array($deadline, $rid, $cid));
            $message = 'Дедлайн обновлён.';

        } elseif ($action === 'move_match') {
            $mid = intval($_POST['match_id']);
            $new_round = intval($_POST['new_round_id']);
            $check = $pdo->prepare("SELECT id FROM competition_rounds WHERE id=? AND competition_id=?");
            $check->execute(array($new_round, $cid));
            if (!$check->fetch()) throw new Exception('Тур не найден.');
            $pdo->prepare("UPDATE matches SET round_id=? WHERE id=? AND competition_id=?")
                ->execute(array($new_round, $mid, $cid));
            $message = 'Матч перенесён.';

        } elseif ($action === 'swap_match') {
            $mid = intval($_POST['match_id']);
            $m = $pdo->prepare("SELECT $phcol AS home_pid, $pacol AS away_pid FROM matches WHERE id=? AND competition_id=?");
            $m->execute(array($mid, $cid));
            $row = $m->fetch();
            if (!$row) throw new Exception('Матч не найден.');
            $pdo->prepare("UPDATE matches SET $phcol=?, $pacol=? WHERE id=?")
                ->execute(array((int)$row['away_pid'], (int)$row['home_pid'], $mid));
            $message = 'Хозяева/гости поменяны местами.';

        } elseif ($action === 'activate') {
            if ($c['status'] !== 'draft') throw new Exception('Активировать можно только черновик.');
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM competition_participants WHERE competition_id=?");
            $cnt->execute(array($cid));
            if ((int)$cnt->fetchColumn() < 2) throw new Exception('Нужно минимум 2 участника.');
            $rcnt = $pdo->prepare("SELECT COUNT(*) FROM competition_rounds WHERE competition_id=?");
            $rcnt->execute(array($cid));
            if ((int)$rcnt->fetchColumn() === 0) throw new Exception('Нет туров.');

            $pdo->prepare("UPDATE competitions SET status='active', updated_at=NOW() WHERE id=?")->execute(array($cid));
            $pdo->prepare("UPDATE competition_rounds SET status='active' WHERE competition_id=? AND round_number=1")
                ->execute(array($cid));
            $message = 'Соревнование активировано.';

        } elseif ($action === 'finish') {
            $unp = $pdo->prepare("SELECT COUNT(*) FROM matches
                WHERE competition_id=? AND status NOT IN ('played','technical_home','technical_away','technical_both','cancelled')");
            $unp->execute(array($cid));
            if ((int)$unp->fetchColumn() > 0) throw new Exception('Есть несыгранные матчи.');
            $pdo->prepare("UPDATE competitions SET status='finished', updated_at=NOW() WHERE id=?")->execute(array($cid));
            require_once '../includes/trophy_helpers.php';
            pm5_award_trophy($pdo, $cid);
            $message = 'Завершено.';
            if ($is_nt) {
                $nf = pm5_nt_check_goals_for_competition($pdo, $cid);
                $message .= ' Цели сборных проверены' . ($nf > 0 ? " (не выполнено: $nf)" : '') . '.';
            }

        } elseif ($action === 'force_finish') {
            $pdo->prepare("UPDATE matches SET status='cancelled' WHERE competition_id=? AND status='scheduled'")
                ->execute(array($cid));
            $pdo->prepare("UPDATE competitions SET status='finished', updated_at=NOW() WHERE id=?")->execute(array($cid));
            require_once '../includes/trophy_helpers.php';
            pm5_award_trophy($pdo, $cid);
            $message = 'Принудительно завершено. Несыгранные матчи помечены как cancelled.';
            if ($is_nt) {
                $nf = pm5_nt_check_goals_for_competition($pdo, $cid);
                $message .= ' Цели сборных проверены' . ($nf > 0 ? " (не выполнено: $nf)" : '') . '.';
            }

        } elseif ($action === 'regen_schedule') {
            if ($c['status'] !== 'draft') throw new Exception('Перегенерация — только в черновике.');
            regen_schedule($pdo, $cid, $c['type']);
            $message = 'Расписание перегенерировано.';

        } elseif ($action === 'save_logo') {
            $logo_dir = __DIR__ . '/../uploads/competitions/';
            $clear = !empty($_POST['clear_logo']);
            $new_name = pm5_save_competition_logo(isset($_FILES['logo']) ? $_FILES['logo'] : null, 'comp', $logo_dir);
            if ($new_name !== null) {
                // Удалить старый файл
                if (!empty($c['logo']) && file_exists($logo_dir . $c['logo'])) {
                    @unlink($logo_dir . $c['logo']);
                }
                $pdo->prepare("UPDATE competitions SET logo=?, updated_at=NOW() WHERE id=?")->execute(array($new_name, $cid));
                $message = 'Логотип обновлён.';
            } elseif ($clear) {
                if (!empty($c['logo']) && file_exists($logo_dir . $c['logo'])) {
                    @unlink($logo_dir . $c['logo']);
                }
                $pdo->prepare("UPDATE competitions SET logo=NULL, updated_at=NOW() WHERE id=?")->execute(array($cid));
                $message = 'Логотип удалён.';
            } else {
                $message = 'Файл не выбран.';
            }

        } elseif ($action === 'save_trophy') {
            require_once '../includes/trophy_helpers.php';
            $up = pm5_save_trophy_image(isset($_FILES['trophy_file']) ? $_FILES['trophy_file'] : null);
            $sel = isset($_POST['trophy_image']) ? basename(trim($_POST['trophy_image'])) : '';
            $tv = ($up !== null) ? $up : ($sel !== '' ? $sel : null);
            $pdo->prepare("UPDATE competitions SET trophy_image=?, updated_at=NOW() WHERE id=?")->execute(array($tv, $cid));
            // Синхронизируем уже выданный трофей (снапшот в trophies), чтобы зал
            // славы/страницы обновились без переигровки.
            $pdo->prepare("UPDATE trophies SET trophy_image=? WHERE competition_id=?")->execute(array($tv, $cid));
            $message = ($tv === null) ? 'Трофей снят.' : (($up !== null) ? 'Трофей обновлён (загружен).' : 'Трофей выбран.');

        } elseif ($action === 'save_ec_tier') {
            $tier = isset($_POST['ec_tier']) ? trim($_POST['ec_tier']) : 'none';
            if (!in_array($tier, array('none', 'ucl', 'uel'), true)) $tier = 'none';
            $pdo->prepare("UPDATE competitions SET ec_tier=?, updated_at=NOW() WHERE id=?")
                ->execute(array($tier, $cid));
            $message = 'Ярус ЕК сохранён.';

        } elseif ($action === 'save_category') {
            $category = trim(isset($_POST['category']) ? $_POST['category'] : '');
            $pdo->prepare("UPDATE competitions SET category=?, updated_at=NOW() WHERE id=?")
                ->execute(array($category !== '' ? $category : null, $cid));
            $message = 'Категория обновлена.';
        }

        // Reload after change
        $stmt = $pdo->prepare("SELECT id, name, slug, logo, trophy_image, type, COALESCE(category,'') AS category, COALESCE(ec_tier,'none') AS ec_tier, season_id, status, CAST(settings AS CHAR) AS settings, template_id, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at, updated_at FROM competitions WHERE id=?");
        $stmt->execute(array($cid));
        $c = $stmt->fetch();
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$stmt = $pdo->prepare("SELECT c.id, c.name, c.slug, c.logo, c.trophy_image, c.type, COALESCE(c.category,'') AS category, COALESCE(c.ec_tier,'none') AS ec_tier, c.season_id, c.status, CAST(c.settings AS CHAR) AS settings, c.template_id, c.rounds_count, c.win_points, c.draw_points, c.loss_points, c.technical_win_score, c.created_by, c.created_at, c.updated_at, s.name AS season_name, t.logo AS template_logo FROM competitions c
                       LEFT JOIN seasons s ON s.id=c.season_id
                       LEFT JOIN competition_templates t ON t.id=c.template_id
                       WHERE c.id=?");
$stmt->execute(array($cid));
$c = $stmt->fetch();
if (!$c) die('Соревнование не найдено.');

// Самолечение для существующих ЕК: если плейсхолдер-туры плей-офф ещё
// не созданы (старые соревнования до фикса) — создаём при первом открытии.
if ($c['type'] === 'european_cup' && function_exists('pm5_ensure_ec_placeholders')) {
    pm5_ensure_ec_placeholders($pdo, $cid);
}

$settings = $c['settings'] ? json_decode($c['settings'], true) : array();

$participants = $pdo->prepare("
    SELECT p.id, p.$pidcol AS club_id, p.group_name, p.seed, p.status, cl.name AS club_name
    FROM competition_participants p JOIN $pentity cl ON cl.id=p.$pidcol
    WHERE p.competition_id=?
    ORDER BY p.group_name IS NULL, p.group_name, p.seed IS NULL, p.seed, cl.name
");
$participants->execute(array($cid));
$participants = $participants->fetchAll();

$rounds = $pdo->prepare("SELECT id, competition_id, round_number, name, type, deadline, status, created_at, CAST(meta AS CHAR) AS meta FROM competition_rounds WHERE competition_id=? ORDER BY round_number");
$rounds->execute(array($cid));
$rounds = $rounds->fetchAll();

$matches_by_round = array();
$mst = $pdo->prepare("
    SELECT m.*, m.$phcol AS home_club_id, m.$pacol AS away_club_id,
           h.name AS home_name, a.name AS away_name
    FROM matches m
    JOIN $pentity h ON h.id=m.$phcol
    JOIN $pentity a ON a.id=m.$pacol
    WHERE m.competition_id=?
    ORDER BY m.round_id, m.id
");
$mst->execute(array($cid));
foreach ($mst->fetchAll() as $m) {
    $matches_by_round[(int)$m['round_id']][] = $m;
}

// Клубы для добавления (исключая уже добавленных)
$exist_ids = array_map(function ($p) { return (int)$p['club_id']; }, $participants);
if ($is_nt) {
    $all_clubs = $pdo->query("SELECT id, name FROM national_teams ORDER BY name")->fetchAll();
} else {
    $all_clubs = $pdo->query("SELECT id, name FROM clubs WHERE league_id IS NOT NULL ORDER BY name")->fetchAll();
}
$add_clubs = array_filter($all_clubs, function ($cl) use ($exist_ids) { return !in_array((int)$cl['id'], $exist_ids); });

$is_draft = $c['status'] === 'draft';
$is_active = $c['status'] === 'active';

admin_page_start('Соревнование: ' . $c['name'], $TYPE_LABELS[$c['type']] . ' • ' . (isset($c['season_name']) ? $c['season_name'] : '—') . ' • ' . $STATUS_LABELS[$c['status']]);
?>
<section class="panel">
    <?php if ($created): ?><div class="notice notice-success">Соревнование создано (черновик). Проверьте расписание и активируйте.</div><?php endif; ?>
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>
    <div class="actions">
        <a class="btn" href="competitions.php">← К списку</a>
        <?php if ($is_draft): ?>
            <form method="post" class="inline-form" onsubmit="return confirm('Активировать соревнование? После активации участников и расписание уже не отредактировать в черновом режиме.');">
                <input type="hidden" name="action" value="activate">
                <button class="btn btn-primary" type="submit">▶ Активировать</button>
            </form>
        <?php elseif ($is_active): ?>
            <form method="post" class="inline-form" onsubmit="return confirm('Завершить?');">
                <input type="hidden" name="action" value="finish">
                <button class="btn btn-primary" type="submit">✓ Завершить</button>
            </form>
            <form method="post" class="inline-form" onsubmit="return confirm('Принудительное завершение отменит все несыгранные матчи. Продолжить?');">
                <input type="hidden" name="action" value="force_finish">
                <button class="btn btn-danger" type="submit">⚠ Принудительное завершение</button>
            </form>
        <?php endif; ?>
    </div>
</section>

<section class="panel">
    <h3>Настройки</h3>
    <?php if (!$is_draft): ?>
        <div class="muted">Редактирование настроек доступно только в статусе «Черновик».</div>
    <?php endif; ?>

    <?php
    $cat_options_edit = array('Чемпионат', 'ЕК', 'ЧМ', 'Кубок лиги', 'Другое');
    ?>
    <?php
    $cur_logo_url = pm5_competition_logo_url(isset($c['logo']) ? $c['logo'] : null, isset($c['template_logo']) ? $c['template_logo'] : null);
    $own_logo_url = pm5_competition_logo_url(isset($c['logo']) ? $c['logo'] : null);
    ?>
    <form method="post" enctype="multipart/form-data" style="margin-bottom:14px;">
        <input type="hidden" name="action" value="save_logo">
        <div style="display:flex;align-items:center;gap:14px;">
            <?php if ($cur_logo_url): ?>
                <img src="../<?php echo admin_h($cur_logo_url); ?>" alt="" style="width:64px;height:64px;object-fit:contain;border-radius:8px;background:rgba(255,255,255,0.05);padding:6px;">
            <?php else: ?>
                <div style="width:64px;height:64px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(255,255,255,0.05);color:rgba(255,255,255,0.3);font-size:11px;">нет</div>
            <?php endif; ?>
            <div style="flex:1;">
                <label>Логотип соревнования (png/jpg/svg/webp, до 2 МБ)</label>
                <input type="file" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/webp">
                <?php if ($own_logo_url): ?>
                    <label style="display:block;margin-top:6px;font-weight:normal;font-size:12px;">
                        <input type="checkbox" name="clear_logo" value="1"> Удалить собственный логотип
                    </label>
                <?php elseif ($cur_logo_url): ?>
                    <div class="muted" style="font-size:12px;margin-top:4px;">Сейчас отображается логотип шаблона.</div>
                <?php endif; ?>
            </div>
            <button class="btn btn-primary" type="submit">Сохранить логотип</button>
        </div>
    </form>

    <?php
    require_once '../includes/trophy_helpers.php';
    $trophy_opts = pm5_trophy_image_options();
    $cur_trophy = isset($c['trophy_image']) ? $c['trophy_image'] : '';
    ?>
    <form method="post" enctype="multipart/form-data" style="display:flex;align-items:center;gap:14px;margin-bottom:14px;flex-wrap:wrap;">
        <input type="hidden" name="action" value="save_trophy">
        <?php if ($cur_trophy): ?>
            <img src="../uploads/trophy/<?php echo admin_h($cur_trophy); ?>" alt="" style="width:64px;height:64px;object-fit:contain;border-radius:8px;background:rgba(246,201,74,0.08);padding:6px;">
        <?php else: ?>
            <div style="width:64px;height:64px;display:flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(246,201,74,0.1);color:#f6c94a;font-size:22px;"><i class="fa-solid fa-trophy"></i></div>
        <?php endif; ?>
        <div style="flex:1;min-width:220px;">
            <label>Трофей (вручается победителю)</label>
            <select name="trophy_image">
                <option value="">— нет —</option>
                <?php foreach ($trophy_opts as $tf): ?>
                <option value="<?php echo admin_h($tf); ?>" <?php echo $cur_trophy === $tf ? 'selected' : ''; ?>><?php echo admin_h($tf); ?></option>
                <?php endforeach; ?>
            </select>
            <label style="display:block;margin-top:6px;font-weight:normal;font-size:12px;">или загрузить новый:
                <input type="file" name="trophy_file" accept="image/png,image/jpeg,image/svg+xml,image/webp">
            </label>
        </div>
        <button class="btn btn-primary" type="submit">Сохранить трофей</button>
    </form>

    <form method="post" style="display:flex; align-items:flex-end; gap:10px; margin-bottom:14px; flex-wrap:wrap;">
        <input type="hidden" name="action" value="save_category">
        <div>
            <label>Категория соревнования</label>
            <select name="category">
                <option value="">— не указана —</option>
                <?php foreach ($cat_options_edit as $co): ?>
                <option value="<?php echo admin_h($co); ?>" <?php echo $c['category'] === $co ? 'selected' : ''; ?>><?php echo admin_h($co); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">Сохранить категорию</button>
    </form>

    <?php
    // Ярус еврокубка (для системы ИО). Имеет смысл только для category='ЕК':
    // ЛЧ-тренера может замещать тренер той же лиги из ЛЕ/вне ЕК, но не из ЛЧ.
    $cur_tier = isset($c['ec_tier']) ? $c['ec_tier'] : 'none';
    $tier_opts = array('none' => '— не задан —', 'ucl' => 'Лига чемпионов (ЛЧ)', 'uel' => 'Лига Европы (ЛЕ)');
    ?>
    <form method="post" style="display:flex; align-items:flex-end; gap:10px; margin-bottom:14px; flex-wrap:wrap;">
        <input type="hidden" name="action" value="save_ec_tier">
        <div>
            <label>Ярус еврокубка <span class="muted" style="font-size:12px;">(для ИО; задавайте для категории «ЕК»)</span></label>
            <select name="ec_tier">
                <?php foreach ($tier_opts as $tv => $tl): ?>
                <option value="<?php echo admin_h($tv); ?>" <?php echo $cur_tier === $tv ? 'selected' : ''; ?>><?php echo admin_h($tl); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">Сохранить ярус ЕК</button>
    </form>

    <form method="post">
        <input type="hidden" name="action" value="save_settings">
        <fieldset <?php echo !$is_draft ? 'disabled' : ''; ?> style="border:none; padding:0;">
            <div class="row">
                <div><label>Название</label><input type="text" name="name" value="<?php echo admin_h($c['name']); ?>"></div>
                <div><label>Slug</label><input type="text" name="slug" value="<?php echo admin_h($c['slug']); ?>"></div>
                <div><label>Кругов</label><input type="number" name="rounds_count" min="1" max="4" value="<?php echo (int)$c['rounds_count']; ?>"></div>
                <div><label>Тех. победа</label><input type="text" name="technical_win_score" value="<?php echo admin_h($c['technical_win_score']); ?>"></div>
            </div>
            <div class="row">
                <div><label>Очки за победу</label><input type="number" name="win_points" value="<?php echo (int)$c['win_points']; ?>"></div>
                <div><label>Очки за ничью</label><input type="number" name="draw_points" value="<?php echo (int)$c['draw_points']; ?>"></div>
                <div><label>Очки за поражение</label><input type="number" name="loss_points" value="<?php echo (int)$c['loss_points']; ?>"></div>
                <div><label>Дедлайн на тур (часов)</label><input type="number" name="deadline_hours" min="1" value="<?php echo (int)(isset($settings['deadline_hours']) ? $settings['deadline_hours'] : 168); ?>"></div>
            </div>
            <?php if ($c['type'] === 'league'):
                $tb_labels_e = array(
                    'goal_difference' => 'Разница мячей',
                    'goals_for'       => 'Забитые мячи',
                    'wins'            => 'Победы',
                    'head_to_head'    => 'Личные встречи',
                );
                $tb_default_e = array('goal_difference', 'goals_for', 'wins', 'head_to_head');
                $tb_order_e = isset($settings['tiebreaker_order']) && is_array($settings['tiebreaker_order'])
                    ? $settings['tiebreaker_order'] : $tb_default_e;
                foreach ($tb_default_e as $tb) { if (!in_array($tb, $tb_order_e)) $tb_order_e[] = $tb; }
            ?>
            <div style="margin-top:12px;">
                <label style="display:block; margin-bottom:4px;">Приоритет критериев при равенстве очков:</label>
                <ul class="sortable-list" id="tiebreaker-list-e">
                    <?php foreach ($tb_order_e as $tb_key): if (!isset($tb_labels_e[$tb_key])) continue; ?>
                    <li class="sort-item" draggable="true" data-val="<?php echo $tb_key; ?>">
                        <span class="drag-handle">⠿</span> <?php echo $tb_labels_e[$tb_key]; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <input type="hidden" name="tiebreaker_order" id="tiebreaker_order_e" value="<?php echo implode(',', $tb_order_e); ?>">
            </div>
            <?php endif; ?>
            <?php if ($is_draft): ?>
                <div class="actions"><button class="btn btn-primary" type="submit">Сохранить</button></div>
            <?php endif; ?>
        </fieldset>
    </form>
    <?php if ($is_draft): ?>
        <form method="post" style="margin-top:10px;" onsubmit="return confirm('Перегенерировать расписание полностью?');">
            <input type="hidden" name="action" value="regen_schedule">
            <button class="btn" type="submit">↺ Перегенерировать расписание</button>
        </form>
    <?php endif; ?>
</section>

<section class="panel">
    <h3>Участники (<?php echo count($participants); ?>)</h3>
    <table>
        <tr>
            <th>Клуб</th>
            <?php if ($c['type'] === 'group_knockout'): ?><th>Группа</th><?php endif; ?>
            <?php if ($c['type'] === 'cup' || $c['type'] === 'super_cup'): ?><th>Seed</th><?php endif; ?>
            <th>Статус</th>
            <?php if ($is_draft): ?><th>—</th><?php endif; ?>
        </tr>
        <?php foreach ($participants as $p): ?>
            <tr>
                <td><?php echo admin_h($p['club_name']); ?></td>
                <?php if ($c['type'] === 'group_knockout'): ?><td><?php echo admin_h(isset($p['group_name']) ? $p['group_name'] : ''); ?></td><?php endif; ?>
                <?php if ($c['type'] === 'cup' || $c['type'] === 'super_cup'): ?><td><?php echo $p['seed'] ? (int)$p['seed'] : '—'; ?></td><?php endif; ?>
                <td><?php echo admin_h($p['status']); ?></td>
                <?php if ($is_draft): ?>
                <td>
                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить клуб? Расписание перегенерируется.');">
                        <input type="hidden" name="action" value="remove_participant">
                        <input type="hidden" name="participant_id" value="<?php echo (int)$p['id']; ?>">
                        <button class="btn btn-danger" type="submit">×</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php if ($is_draft && $add_clubs): ?>
    <form method="post" style="margin-top:14px;">
        <input type="hidden" name="action" value="add_participant">
        <div class="row">
            <div>
                <label>Добавить клуб</label>
                <select name="club_id" required>
                    <option value="">— выберите —</option>
                    <?php foreach ($add_clubs as $cl): ?>
                        <option value="<?php echo (int)$cl['id']; ?>"><?php echo admin_h($cl['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($c['type'] === 'group_knockout'): ?>
                <div><label>Группа</label><input type="text" name="group_name" maxlength="2" placeholder="A"></div>
            <?php endif; ?>
            <?php if ($c['type'] === 'cup' || $c['type'] === 'super_cup'): ?>
                <div><label>Seed</label><input type="number" name="seed" min="1"></div>
            <?php endif; ?>
        </div>
        <div class="actions"><button class="btn" type="submit">+ Добавить</button></div>
    </form>
    <?php endif; ?>
</section>

<section class="panel">
    <h3>Туры и матчи</h3>
    <?php if (!$rounds): ?><div class="muted">Туров нет.</div><?php endif; ?>
    <?php foreach ($rounds as $r): ?>
        <details <?php echo $r['status'] === 'active' ? 'open' : ''; ?> style="margin-bottom:10px;">
            <summary style="cursor:pointer; padding:6px 0;">
                <strong>Тур <?php echo (int)$r['round_number']; ?></strong>
                <?php if ($r['name']): ?>— <?php echo admin_h($r['name']); ?><?php endif; ?>
                — <?php echo admin_h($r['status']); ?>
                — матчей: <?php echo count(isset($matches_by_round[(int)$r['id']]) ? $matches_by_round[(int)$r['id']] : array()); ?>
            </summary>
            <form method="post" style="margin:8px 0; display:flex; gap:8px; align-items:end;">
                <input type="hidden" name="action" value="update_round_deadline">
                <input type="hidden" name="round_id" value="<?php echo (int)$r['id']; ?>">
                <div style="flex:1; max-width:260px;">
                    <label>Дедлайн</label>
                    <input type="datetime-local" name="deadline" value="<?php echo $r['deadline'] ? admin_h(str_replace(' ', 'T', substr($r['deadline'], 0, 16))) : ''; ?>">
                </div>
                <button class="btn" type="submit">Сохранить дедлайн</button>
            </form>
            <table>
                <tr><th>ID</th><th>Хозяева</th><th>Гости</th><th>Счёт</th><th>Статус</th><th>Действия</th></tr>
                <?php foreach ((isset($matches_by_round[(int)$r['id']]) ? $matches_by_round[(int)$r['id']] : array()) as $m): ?>
                    <tr>
                        <td><?php echo (int)$m['id']; ?></td>
                        <td><?php echo admin_h($m['home_name']); ?></td>
                        <td><?php echo admin_h($m['away_name']); ?></td>
                        <td>
                            <?php if ($m['home_score'] !== null): ?>
                                <?php echo (int)$m['home_score']; ?>:<?php echo (int)$m['away_score']; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td><?php echo admin_h($m['status']); ?></td>
                        <td>
                            <a class="btn" href="match_edit.php?id=<?php echo (int)$m['id']; ?>">Открыть</a>
                            <?php if ($m['status'] === 'scheduled'): ?>
                                <form method="post" class="inline-form" onsubmit="return confirm('Поменять хозяев и гостей?');">
                                    <input type="hidden" name="action" value="swap_match">
                                    <input type="hidden" name="match_id" value="<?php echo (int)$m['id']; ?>">
                                    <button class="btn" type="submit">⇄</button>
                                </form>
                                <form method="post" class="inline-form">
                                    <input type="hidden" name="action" value="move_match">
                                    <input type="hidden" name="match_id" value="<?php echo (int)$m['id']; ?>">
                                    <select name="new_round_id" onchange="this.form.submit()">
                                        <option value="">→ другой тур</option>
                                        <?php foreach ($rounds as $rr): ?>
                                            <?php if ((int)$rr['id'] !== (int)$r['id']): ?>
                                                <option value="<?php echo (int)$rr['id']; ?>">Тур <?php echo (int)$rr['round_number']; ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </details>
    <?php endforeach; ?>
</section>

<script>
(function() {
    function initSortable(listId, inputId) {
        var list = document.getElementById(listId);
        var input = document.getElementById(inputId);
        if (!list || !input) return;
        var fieldset = list.closest('fieldset');
        if (fieldset && fieldset.disabled) return;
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
    initSortable('tiebreaker-list-e', 'tiebreaker_order_e');
})();
</script>
<?php admin_page_end(); ?>
