<?php
require_once '../includes/auth.php';
require_once '../includes/helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$TYPE_LABELS = array(
    'league' => 'Лига',
    'cup' => 'Кубок',
    'group_knockout' => 'Группы + плей-офф',
    'european_cup' => 'Европейский кубок (ЕК)',
    'super_cup' => 'Суперкубок',
    'custom' => 'Кастом',
);
$STATUS_LABELS = array(
    'draft' => 'Черновик',
    'active' => 'Активно',
    'finished' => 'Завершено',
    'archived' => 'В архиве',
);

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $cid = intval(isset($_POST['competition_id']) ? $_POST['competition_id'] : 0);
    try {
        if ($cid <= 0) throw new Exception('Не указан ID.');
        $stmt = $pdo->prepare("SELECT id, name, slug, type, season_id, status, CAST(settings AS CHAR) AS settings, template_id, rounds_count, win_points, draw_points, loss_points, technical_win_score, created_by, created_at, updated_at FROM competitions WHERE id=?");
        $stmt->execute(array($cid));
        $c = $stmt->fetch();
        if (!$c) throw new Exception('Соревнование не найдено.');

        if ($action === 'activate') {
            if ($c['status'] !== 'draft') throw new Exception('Активировать можно только черновик.');
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM competition_participants WHERE competition_id=?");
            $cnt->execute(array($cid));
            if ((int)$cnt->fetchColumn() < 2) throw new Exception('Нужно минимум 2 участника.');
            $rcnt = $pdo->prepare("SELECT COUNT(*) FROM competition_rounds WHERE competition_id=?");
            $rcnt->execute(array($cid));
            if ((int)$rcnt->fetchColumn() === 0) throw new Exception('Расписание не сгенерировано.');

            $upd = $pdo->prepare("UPDATE competitions SET status='active', updated_at=NOW() WHERE id=?");
            $upd->execute(array($cid));
            // Активируем первый тур
            $pdo->prepare("UPDATE competition_rounds SET status='active' WHERE competition_id=? AND round_number=1")
                ->execute(array($cid));
            $message = 'Соревнование активировано.';

        } elseif ($action === 'finish') {
            $unp = $pdo->prepare("SELECT COUNT(*) FROM matches
                WHERE competition_id=? AND status NOT IN ('played','technical_home','technical_away','technical_both','cancelled')");
            $unp->execute(array($cid));
            if ((int)$unp->fetchColumn() > 0) throw new Exception('Есть несыгранные матчи. Используйте принудительное завершение из карточки.');
            $upd = $pdo->prepare("UPDATE competitions SET status='finished', updated_at=NOW() WHERE id=?");
            $upd->execute(array($cid));
            require_once '../includes/trophy_helpers.php';
            pm5_award_trophy($pdo, $cid);
            $message = 'Соревнование завершено.';

        } elseif ($action === 'archive') {
            if ($c['status'] !== 'finished') throw new Exception('Архивировать можно только завершённое.');
            $upd = $pdo->prepare("UPDATE competitions SET status='archived', updated_at=NOW() WHERE id=?");
            $upd->execute(array($cid));
            $message = 'В архиве.';

        } elseif ($action === 'delete') {
            if ($c['status'] !== 'draft') throw new Exception('Удалить можно только черновик.');
            $del = $pdo->prepare("DELETE FROM competitions WHERE id=?");
            $del->execute(array($cid));
            $message = 'Удалено.';

        } elseif ($action === 'force_delete') {
            $del = $pdo->prepare("DELETE FROM competitions WHERE id=?");
            $del->execute(array($cid));
            $message = 'Соревнование и вся его статистика удалены.';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$f_season = isset($_GET['season']) ? intval($_GET['season']) : 0;
$f_type = isset($_GET['type']) && isset($TYPE_LABELS[$_GET['type']]) ? $_GET['type'] : '';
$f_status = isset($_GET['status']) && isset($STATUS_LABELS[$_GET['status']]) ? $_GET['status'] : '';

$where = array();
$params = array();
if ($f_season > 0) { $where[] = 'c.season_id = ?'; $params[] = $f_season; }
if ($f_type !== '') { $where[] = 'c.type = ?'; $params[] = $f_type; }
if ($f_status !== '') { $where[] = 'c.status = ?'; $params[] = $f_status; }
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$sql = "
    SELECT c.id, c.name, c.slug, c.logo, c.type, c.season_id, c.status, CAST(c.settings AS CHAR) AS settings,
           c.template_id, c.rounds_count, c.win_points, c.draw_points, c.loss_points,
           c.technical_win_score, c.created_by, c.created_at, c.updated_at,
           s.name AS season_name, t.logo AS template_logo,
           (SELECT COUNT(*) FROM competition_participants p WHERE p.competition_id = c.id) AS participants,
           (SELECT COUNT(*) FROM matches m WHERE m.competition_id = c.id) AS matches_total,
           (SELECT COUNT(*) FROM matches m WHERE m.competition_id = c.id
              AND m.status IN ('played','technical_home','technical_away','technical_both')) AS matches_done
    FROM competitions c
    LEFT JOIN seasons s ON s.id = c.season_id
    LEFT JOIN competition_templates t ON t.id = c.template_id
    $where_sql
    ORDER BY c.created_at DESC, c.id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$comps = $stmt->fetchAll();

$seasons = $pdo->query("SELECT id, name FROM seasons ORDER BY start_date DESC")->fetchAll();

admin_page_start('Соревнования', 'Управление турнирами и кубками.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>
    <div class="actions">
        <a class="btn btn-primary" href="competition_create.php">+ Создать соревнование</a>
        <a class="btn" href="competition_templates.php">Шаблоны</a>
        <a class="btn" href="seasons.php">Сезоны</a>
    </div>
</section>

<section class="panel">
    <form method="get">
        <div class="row">
            <div>
                <label>Сезон</label>
                <select name="season">
                    <option value="0">— все —</option>
                    <?php foreach ($seasons as $s): ?>
                        <option value="<?php echo (int)$s['id']; ?>" <?php echo $f_season === (int)$s['id'] ? 'selected' : ''; ?>><?php echo admin_h($s['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Тип</label>
                <select name="type">
                    <option value="">— все —</option>
                    <?php foreach ($TYPE_LABELS as $k => $v): ?>
                        <option value="<?php echo $k; ?>" <?php echo $f_type === $k ? 'selected' : ''; ?>><?php echo $v; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Статус</label>
                <select name="status">
                    <option value="">— все —</option>
                    <?php foreach ($STATUS_LABELS as $k => $v): ?>
                        <option value="<?php echo $k; ?>" <?php echo $f_status === $k ? 'selected' : ''; ?>><?php echo $v; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="actions"><button class="btn" type="submit">Применить фильтры</button></div>
    </form>
</section>

<section class="panel">
    <h3>Список соревнований (<?php echo count($comps); ?>)</h3>
    <?php if (!$comps): ?>
        <div class="muted">Ничего не найдено.</div>
    <?php else: ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Название</th>
            <th>Тип</th>
            <th>Сезон</th>
            <th>Статус</th>
            <th>Участников</th>
            <th>Прогресс</th>
            <th>Действия</th>
        </tr>
        <?php foreach ($comps as $c): ?>
            <?php
            $progress = (int)$c['matches_total'] > 0
                ? round(100 * $c['matches_done'] / $c['matches_total'])
                : 0;
            ?>
            <tr>
                <td><?php echo (int)$c['id']; ?></td>
                <td>
                    <?php $ac_logo = pm5_competition_logo_url(isset($c['logo']) ? $c['logo'] : null, isset($c['template_logo']) ? $c['template_logo'] : null); ?>
                    <a href="competition_edit.php?id=<?php echo (int)$c['id']; ?>" style="color:#dce8ff;display:inline-flex;align-items:center;gap:8px;">
                        <?php if ($ac_logo): ?>
                            <img src="../<?php echo admin_h($ac_logo); ?>" alt="" style="width:24px;height:24px;object-fit:contain;">
                        <?php endif; ?>
                        <?php echo admin_h($c['name']); ?>
                    </a>
                    <div class="muted" style="font-size:12px;"><?php echo admin_h($c['slug']); ?></div>
                </td>
                <td><?php echo admin_h(isset($TYPE_LABELS[$c['type']]) ? $TYPE_LABELS[$c['type']] : $c['type']); ?></td>
                <td><?php echo admin_h(isset($c['season_name']) ? $c['season_name'] : '—'); ?></td>
                <td><?php echo admin_h(isset($STATUS_LABELS[$c['status']]) ? $STATUS_LABELS[$c['status']] : $c['status']); ?></td>
                <td><?php echo (int)$c['participants']; ?></td>
                <td><?php echo (int)$c['matches_done'] . ' / ' . (int)$c['matches_total']; ?> (<?php echo $progress; ?>%)</td>
                <td>
                    <a class="btn" href="competition_edit.php?id=<?php echo (int)$c['id']; ?>">Открыть</a>
                    <?php if ($c['status'] === 'draft'): ?>
                        <form method="post" class="inline-form">
                            <input type="hidden" name="action" value="activate">
                            <input type="hidden" name="competition_id" value="<?php echo (int)$c['id']; ?>">
                            <button class="btn btn-primary" type="submit">▶ Старт</button>
                        </form>
                        <form method="post" class="inline-form" onsubmit="return confirm('Удалить черновик безвозвратно?');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="competition_id" value="<?php echo (int)$c['id']; ?>">
                            <button class="btn btn-danger" type="submit">×</button>
                        </form>
                    <?php elseif ($c['status'] === 'active'): ?>
                        <form method="post" class="inline-form" onsubmit="return confirm('Завершить соревнование?');">
                            <input type="hidden" name="action" value="finish">
                            <input type="hidden" name="competition_id" value="<?php echo (int)$c['id']; ?>">
                            <button class="btn" type="submit">✓ Завершить</button>
                        </form>
                    <?php elseif ($c['status'] === 'finished'): ?>
                        <form method="post" class="inline-form">
                            <input type="hidden" name="action" value="archive">
                            <input type="hidden" name="competition_id" value="<?php echo (int)$c['id']; ?>">
                            <button class="btn" type="submit">В архив</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($c['status'] !== 'draft'): ?>
                        <form method="post" class="inline-form" onsubmit="return confirm('УДАЛИТЬ «<?php echo addslashes(htmlspecialchars($c['name'])); ?>» со всей статистикой? Это действие необратимо!');">
                            <input type="hidden" name="action" value="force_delete">
                            <input type="hidden" name="competition_id" value="<?php echo (int)$c['id']; ?>">
                            <button class="btn btn-danger" type="submit">🗑 Удалить</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>
