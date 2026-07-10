<?php
require_once '../includes/auth.php';
require_once '../includes/national_team_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

pm5_nt_ensure_match_nationality_column($pdo);

$message = '';
$error = '';

$STAGES = array('group', 'round16', 'quarter', 'semi', 'final', 'champion');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    try {
        if ($action === 'create') {
            $name    = isset($_POST['name']) ? trim($_POST['name']) : '';
            $country = isset($_POST['country']) ? trim($_POST['country']) : '';
            $logo    = isset($_POST['logo']) ? trim($_POST['logo']) : '';
            $goal    = isset($_POST['goal_stage']) ? trim($_POST['goal_stage']) : '';
            if ($name === '' || $country === '') {
                throw new Exception('Название и страна обязательны.');
            }
            if ($goal !== '' && !in_array($goal, $STAGES, true)) {
                throw new Exception('Некорректная стадия цели.');
            }
            // Уникальность country
            $chk = $pdo->prepare("SELECT id FROM national_teams WHERE LOWER(TRIM(country)) = LOWER(TRIM(?))");
            $chk->execute(array($country));
            if ($chk->fetch()) {
                throw new Exception('Сборная с такой страной уже существует.');
            }
            $match = isset($_POST['match_nationality']) ? trim($_POST['match_nationality']) : '';
            $ofn   = isset($_POST['option_file_nation']) ? trim($_POST['option_file_nation']) : '';
            $stmt = $pdo->prepare("INSERT INTO national_teams (name, country, match_nationality, option_file_nation, logo, goal_stage, created_at)
                                   VALUES (?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute(array($name, $country, ($match !== '' ? $match : null), ($ofn !== '' ? $ofn : null), ($logo !== '' ? $logo : null), ($goal !== '' ? $goal : null)));
            $message = 'Сборная создана.';

        } elseif ($action === 'update') {
            $id      = intval($_POST['id']);
            $name    = isset($_POST['name']) ? trim($_POST['name']) : '';
            $country = isset($_POST['country']) ? trim($_POST['country']) : '';
            $logo    = isset($_POST['logo']) ? trim($_POST['logo']) : '';
            $goal    = isset($_POST['goal_stage']) ? trim($_POST['goal_stage']) : '';
            if ($name === '' || $country === '') {
                throw new Exception('Название и страна обязательны.');
            }
            if ($goal !== '' && !in_array($goal, $STAGES, true)) {
                throw new Exception('Некорректная стадия цели.');
            }
            $chk = $pdo->prepare("SELECT id FROM national_teams WHERE LOWER(TRIM(country)) = LOWER(TRIM(?)) AND id <> ?");
            $chk->execute(array($country, $id));
            if ($chk->fetch()) {
                throw new Exception('Другая сборная с такой страной уже существует.');
            }
            $match = isset($_POST['match_nationality']) ? trim($_POST['match_nationality']) : '';
            $ofn   = isset($_POST['option_file_nation']) ? trim($_POST['option_file_nation']) : '';
            $stmt = $pdo->prepare("UPDATE national_teams SET name = ?, country = ?, match_nationality = ?, option_file_nation = ?, logo = ?, goal_stage = ? WHERE id = ?");
            $stmt->execute(array($name, $country, ($match !== '' ? $match : null), ($ofn !== '' ? $ofn : null), ($logo !== '' ? $logo : null), ($goal !== '' ? $goal : null), $id));
            $message = 'Сборная обновлена.';

        } elseif ($action === 'delete') {
            $id = intval($_POST['id']);
            // Защита: не удалять сборную со связанными данными. Помимо участия в
            // соревнованиях проверяем матчи (FK на matches = RESTRICT уронил бы DELETE
            // сырой ошибкой БД) и заявки игроков (иначе осиротеют). См. code-review #4.
            $chk = $pdo->prepare("SELECT COUNT(*) FROM competition_participants WHERE national_team_id = ?");
            $chk->execute(array($id));
            if ((int)$chk->fetchColumn() > 0) {
                throw new Exception('Нельзя удалить: сборная участвует в соревнованиях.');
            }
            $chkm = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE home_national_team_id = ? OR away_national_team_id = ?");
            $chkm->execute(array($id, $id));
            if ((int)$chkm->fetchColumn() > 0) {
                throw new Exception('Нельзя удалить: у сборной есть матчи. Сначала удалите соответствующие соревнования.');
            }
            $chks = $pdo->prepare("SELECT COUNT(*) FROM national_team_squads WHERE national_team_id = ?");
            $chks->execute(array($id));
            if ((int)$chks->fetchColumn() > 0) {
                throw new Exception('Нельзя удалить: у сборной есть заявки игроков. Сначала очистите состав.');
            }
            // Снять тренера (закрыть контракт) перед удалением
            pm5_nt_release_manager($pdo, $id, 'manual');
            $del = $pdo->prepare("DELETE FROM national_teams WHERE id = ?");
            $del->execute(array($id));
            $message = 'Сборная удалена.';

        } elseif ($action === 'assign_manager') {
            $id  = intval($_POST['id']);
            $uid = intval($_POST['manager_id']);
            if ($uid > 0) {
                $res = pm5_nt_assign_manager($pdo, $id, $uid);
            } else {
                $res = pm5_nt_release_manager($pdo, $id, 'manual');
            }
            if (!$res['ok']) throw new Exception($res['error']);
            $message = $uid > 0 ? 'Тренер назначен.' : 'Тренер снят.';

        } elseif ($action === 'set_deadline') {
            $sid = intval($_POST['season_id']);
            if ($sid <= 0) {
                throw new Exception('Не выбран сезон.');
            }
            $raw = isset($_POST['deadline']) ? trim($_POST['deadline']) : '';
            if ($raw === '') {
                // Очистить дедлайн — заявки снова открыты бессрочно
                $stmt = $pdo->prepare("UPDATE seasons SET nt_squad_deadline = NULL WHERE id = ?");
                $stmt->execute(array($sid));
                $message = 'Срок заявок снят (редактирование открыто).';
            } else {
                // datetime-local: 'Y-m-dTH:i' (опц. с секундами) → 'Y-m-d H:i:s' (МСК)
                $norm = str_replace('T', ' ', $raw);
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $norm)) {
                    throw new Exception('Некорректный формат даты/времени.');
                }
                if (strlen($norm) === 16) $norm .= ':00';
                $stmt = $pdo->prepare("UPDATE seasons SET nt_squad_deadline = ? WHERE id = ?");
                $stmt->execute(array($norm, $sid));
                $message = 'Срок подачи заявок сохранён.';
            }

        } elseif ($action === 'release_goal') {
            $id = intval($_POST['id']);
            $res = pm5_nt_release_manager($pdo, $id, 'goal_failed');
            if (!$res['ok']) throw new Exception($res['error']);
            // Снять флаг невыполненной цели после освобождения
            $pdo->prepare("UPDATE national_teams SET goal_failed = 0 WHERE id = ?")->execute(array($id));
            $message = 'Тренер сборной освобождён (невыполнение цели).';

        } elseif ($action === 'zero_intl_numbers') {
            // Чистый старт перед формированием сборных: INTERNATIONAL NUMBER = 0
            // у всех игроков. Дальше составы проставит экспорт по заявкам.
            $affected = $pdo->exec("UPDATE players SET international_number = 0");
            $message = 'INTERNATIONAL NUMBER обнулён у всех игроков'
                     . ($affected !== false ? ' (' . (int)$affected . ')' : '')
                     . '. Дальше: синхронизируй реестр и формируй заявки.';

        } elseif ($action === 'assign_intl_numbers') {
            // Проставить вызванным игрокам international_number 1..23 (уникально
            // внутри каждой сборной, вратарь — #1). Источник — заявки активного
            // сезона. Не обнуляет невызванных: сначала жми «Обнулить».
            $asid = pm5_nt_active_season_id($pdo);
            if (!$asid) throw new Exception('Нет активного сезона — заявок нет.');

            $sq = $pdo->prepare("
                SELECT nt.id AS team_id, s.player_id
                FROM national_team_squads s
                JOIN national_teams nt ON nt.id = s.national_team_id
                JOIN players p ON p.id = s.player_id
                WHERE s.season_id = ?
                ORDER BY nt.id, (p.position LIKE 'GK%') DESC, p.name ASC
            ");
            $sq->execute(array($asid));
            $upd = $pdo->prepare("UPDATE players SET international_number = ? WHERE id = ?");

            $cur = null; $num = 0; $count = 0; $teams = 0;
            foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['team_id'] !== $cur) { $cur = $r['team_id']; $num = 0; $teams++; }
                if ($num >= 23) continue;             // потолок 23 на сборную
                $num++;
                $upd->execute(array($num, (int)$r['player_id']));
                $count++;
            }
            $message = "Номера проставлены: $count игроков в $teams сборных (1..23, уникально внутри каждой). Дальше: синхронизируй реестр и экспортируй CSV.";
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Что редактируем (GET ?edit=id)
$edit_id = isset($_GET['edit']) ? intval($_GET['edit']) : 0;
$edit_team = $edit_id > 0 ? pm5_nt_get_team($pdo, $edit_id) : null;

$season_id = pm5_nt_active_season_id($pdo);

// Активный сезон + текущий дедлайн заявок
$active_season = null;
if ($season_id) {
    $ss = $pdo->prepare("SELECT id, name, nt_squad_deadline FROM seasons WHERE id = ?");
    $ss->execute(array($season_id));
    $active_season = $ss->fetch() ?: null;
}
$window_open = $season_id ? pm5_nt_squad_window_open($pdo, $season_id) : false;

// Список сборных + тренер + размер заявки активного сезона
$teams = $pdo->query("
    SELECT nt.*, u.username AS manager_name
    FROM national_teams nt
    LEFT JOIN users u ON u.id = nt.manager_id
    ORDER BY nt.name ASC
")->fetchAll();

// Размеры заявок по сезону одним запросом
$squad_counts = array();
if ($season_id) {
    $sc = $pdo->prepare("SELECT national_team_id, COUNT(*) AS cnt FROM national_team_squads WHERE season_id = ? GROUP BY national_team_id");
    $sc->execute(array($season_id));
    foreach ($sc->fetchAll() as $r) $squad_counts[(int)$r['national_team_id']] = (int)$r['cnt'];
}

// Пользователи для назначения тренера
$users = $pdo->query("SELECT id, username FROM users ORDER BY username ASC")->fetchAll();

admin_page_start('Сборные', 'Создание сборных, назначение тренеров, цели на сезон.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <h3><?php echo $edit_team ? 'Редактировать сборную' : 'Создать сборную'; ?></h3>
    <form method="post">
        <input type="hidden" name="action" value="<?php echo $edit_team ? 'update' : 'create'; ?>">
        <?php if ($edit_team): ?><input type="hidden" name="id" value="<?php echo (int)$edit_team['id']; ?>"><?php endif; ?>
        <div class="row">
            <div>
                <label for="name">Название</label>
                <input type="text" name="name" id="name" placeholder="Бразилия" required
                       value="<?php echo $edit_team ? admin_h($edit_team['name']) : ''; ?>">
            </div>
            <div>
                <label for="country">Страна (имя + флаг)</label>
                <input type="text" name="country" id="country" placeholder="Kazakhstan" required
                       value="<?php echo $edit_team ? admin_h($edit_team['country']) : ''; ?>">
            </div>
            <div>
                <label for="match_nationality">Нация подбора игроков (опц.)</label>
                <input type="text" name="match_nationality" id="match_nationality"
                       placeholder="если ≠ страны, напр. Free Nationality"
                       value="<?php echo ($edit_team && isset($edit_team['match_nationality'])) ? admin_h($edit_team['match_nationality']) : ''; ?>">
            </div>
            <div>
                <label for="option_file_nation">Слот сборной в option-файле (опц.)</label>
                <input type="text" name="option_file_nation" id="option_file_nation"
                       placeholder="реальная нация option-файла, напр. Wales"
                       value="<?php echo ($edit_team && isset($edit_team['option_file_nation'])) ? admin_h($edit_team['option_file_nation']) : ''; ?>">
            </div>
            <div>
                <label for="logo">Логотип (опц., переопределяет флаг)</label>
                <input type="text" name="logo" id="logo" placeholder="оставьте пустым — будет флаг страны"
                       value="<?php echo $edit_team ? admin_h($edit_team['logo']) : ''; ?>">
                <?php if ($edit_team): ?>
                    <div style="margin-top:6px;">
                        <span class="muted" style="font-size:11px;">Текущее лого:</span>
                        <?php echo pm5_nt_logo_html($edit_team, 32); ?>
                    </div>
                <?php endif; ?>
            </div>
            <div>
                <label for="goal_stage">Цель на сезон</label>
                <select name="goal_stage" id="goal_stage">
                    <option value="">— не задана —</option>
                    <?php foreach ($STAGES as $s): ?>
                        <option value="<?php echo $s; ?>"
                            <?php echo ($edit_team && $edit_team['goal_stage'] === $s) ? 'selected' : ''; ?>>
                            <?php echo admin_h(pm5_nt_stage_label($s)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><?php echo $edit_team ? 'Сохранить' : 'Создать'; ?></button>
            <?php if ($edit_team): ?><a class="btn" href="national_teams.php">Отмена</a><?php endif; ?>
        </div>
    </form>
    <p class="muted" style="margin-top:10px;">
        «Страна» — это имя и <strong>флаг</strong> сборной (флаг подтягивается по названию автоматически,
        как национальность в карточке игрока); «Логотип» переопределяет флаг кастомным гербом.
        Игроки по умолчанию вызываются по совпадению <code>players.nationality</code> со «Страной».
        Если в option-файле игроки числятся под другой нацией (напр. сборная
        <strong>Kazakhstan</strong>, а игроки — <strong>Free Nationality</strong>), укажите её в
        «Нация подбора игроков» — тогда страна/флаг остаются Kazakhstan, а кандидаты берутся
        по <code>Free Nationality</code>.
        «Слот сборной в option-файле» — если своей нации в игре нет: вызванные при экспорте лягут
        в ростер указанной реальной нации (напр. <strong>Wales</strong>) через колонку
        <code>ROSTER NATION</code>, сохранив своё гражданство (нужен редактор PESFan fix10+).
    </p>
</section>

<section class="panel">
    <h3>Срок подачи заявок</h3>
    <?php if (!$active_season): ?>
        <div class="muted">Нет активного сезона — срок задать нельзя.</div>
    <?php else:
        $dl = $active_season['nt_squad_deadline'];
        // Для input datetime-local нужен формат 'Y-m-dTH:i'
        $dl_input = $dl ? str_replace(' ', 'T', substr($dl, 0, 16)) : '';
    ?>
        <p class="muted" style="margin-bottom:10px;">
            Сезон: <strong><?php echo admin_h($active_season['name']); ?></strong>.
            Пока срок не наступил, тренеры могут редактировать заявку. После — заморозка.
            Пустое поле = редактирование открыто бессрочно. Время — МСК.
        </p>
        <form method="post">
            <input type="hidden" name="action" value="set_deadline">
            <input type="hidden" name="season_id" value="<?php echo (int)$active_season['id']; ?>">
            <div class="row">
                <div>
                    <label for="deadline">Дедлайн заявок (МСК)</label>
                    <input type="datetime-local" name="deadline" id="deadline" value="<?php echo admin_h($dl_input); ?>">
                </div>
                <div>
                    <label>Текущий статус</label>
                    <div style="padding:9px 0;">
                        <?php if (!$dl): ?>
                            <span class="muted">срок не задан — <span style="color:var(--accent);">открыто</span></span>
                        <?php else: ?>
                            <?php echo admin_h(pm5_format_dt($dl, 'd.m.Y H:i')); ?> —
                            <?php if ($window_open): ?>
                                <span style="color:var(--accent);">открыто</span>
                            <?php else: ?>
                                <span style="color:var(--danger);">закрыто (заморожено)</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="actions">
                <button class="btn btn-primary" type="submit">Сохранить срок</button>
            </div>
        </form>
        <?php if ($dl): ?>
        <form method="post" class="inline-form" style="margin-top:8px;">
            <input type="hidden" name="action" value="set_deadline">
            <input type="hidden" name="season_id" value="<?php echo (int)$active_season['id']; ?>">
            <input type="hidden" name="deadline" value="">
            <button class="btn" type="submit">Снять срок</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="panel">
    <h3>Подготовка к экспорту в option-файл</h3>
    <p class="muted" style="margin-bottom:12px;">
        Порядок: <strong>1)</strong> обнулить номера у всех → <strong>2)</strong> проставить номера
        вызванным → <strong>3)</strong> синхр. реестра → <strong>4)</strong> экспорт CSV.
        Номера пишутся прямо в <code>players.international_number</code>; в каждой сборной 1..23
        уникальны (вратарь — №1).
    </p>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <form method="post" class="inline-form" onsubmit="return confirm('Шаг 1: обнулить INTERNATIONAL NUMBER у ВСЕХ игроков базы?');">
            <input type="hidden" name="action" value="zero_intl_numbers">
            <button class="btn btn-danger" type="submit"><i class="fa fa-eraser"></i> 1. Обнулить у всех</button>
        </form>
        <form method="post" class="inline-form" onsubmit="return confirm('Шаг 2: проставить номера 1..23 вызванным игрокам активного сезона?');">
            <input type="hidden" name="action" value="assign_intl_numbers">
            <button class="btn btn-primary" type="submit"><i class="fa fa-list-ol"></i> 2. Проставить вызванным (1..23)</button>
        </form>
    </div>
</section>

<?php
// Сборные с невыполненной целью (флаг + есть тренер для освобождения)
$goal_failed_teams = array();
foreach ($teams as $t) {
    if ((int)$t['goal_failed'] === 1 && (int)$t['manager_id'] > 0) $goal_failed_teams[] = $t;
}
?>
<?php if ($goal_failed_teams): ?>
<section class="panel" style="border-color:rgba(255,92,92,0.3);">
    <h3 style="color:var(--danger);"><i class="fa fa-flag"></i> Невыполненные цели</h3>
    <p class="muted" style="margin-bottom:10px;">
        Эти сборные не достигли поставленной цели. Освобождение снимает тренера (manager_id = NULL)
        с записью в контракты (причина — невыполнение цели).
    </p>
    <table>
        <tr><th>Сборная</th><th>Тренер</th><th>Цель</th><th>Действие</th></tr>
        <?php foreach ($goal_failed_teams as $t): ?>
            <tr>
                <td style="white-space:nowrap;"><?php echo pm5_nt_logo_html($t, 22); ?> <?php echo admin_h($t['name']); ?></td>
                <td><?php echo admin_h($t['manager_name']); ?></td>
                <td><?php echo $t['goal_stage'] ? admin_h(pm5_nt_stage_label($t['goal_stage'])) : '—'; ?></td>
                <td>
                    <form method="post" class="inline-form" onsubmit="return confirm('Освободить тренера сборной «<?php echo admin_h($t['name']); ?>»?');">
                        <input type="hidden" name="action" value="release_goal">
                        <input type="hidden" name="id" value="<?php echo (int)$t['id']; ?>">
                        <button class="btn btn-danger" type="submit" style="padding:5px 10px;">Освободить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
</section>
<?php endif; ?>

<section class="panel">
    <h3>Список сборных</h3>
    <?php if (!$teams): ?>
        <div class="muted">Сборных пока нет.</div>
    <?php else: ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Название</th>
            <th>Страна</th>
            <th>Тренер</th>
            <th>Цель</th>
            <th>Заявка (сезон)</th>
            <th>Действия</th>
        </tr>
        <?php foreach ($teams as $t):
            $tid = (int)$t['id'];
            $cnt = isset($squad_counts[$tid]) ? $squad_counts[$tid] : 0;
        ?>
            <tr>
                <td><?php echo $tid; ?></td>
                <td style="white-space:nowrap;"><?php echo pm5_nt_logo_html($t, 26); ?> <?php echo admin_h($t['name']); ?></td>
                <td>
                    <?php echo admin_h($t['country']); ?>
                    <?php if (!empty($t['match_nationality'])): ?>
                        <div class="muted" style="font-size:11px;">подбор: <?php echo admin_h($t['match_nationality']); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($t['option_file_nation'])): ?>
                        <div class="muted" style="font-size:11px;">слот OF: <?php echo admin_h($t['option_file_nation']); ?></div>
                    <?php endif; ?>
                </td>
                <td>
                    <form method="post" class="inline-form" style="display:flex; gap:6px; align-items:center;">
                        <input type="hidden" name="action" value="assign_manager">
                        <input type="hidden" name="id" value="<?php echo $tid; ?>">
                        <select name="manager_id" style="width:auto; min-width:140px;">
                            <option value="0">— без тренера —</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?php echo (int)$u['id']; ?>"
                                    <?php echo ((int)$t['manager_id'] === (int)$u['id']) ? 'selected' : ''; ?>>
                                    <?php echo admin_h($u['username']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn" type="submit" style="padding:5px 10px;">OK</button>
                    </form>
                </td>
                <td>
                    <?php echo $t['goal_stage'] ? admin_h(pm5_nt_stage_label($t['goal_stage'])) : '<span class="muted">—</span>'; ?>
                    <?php if ((int)$t['goal_failed'] === 1): ?>
                        <span class="muted" style="color:var(--danger); font-size:11px;">(не выполнена)</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php echo $cnt; ?>/<?php echo PM5_NT_SQUAD_SIZE; ?>
                    <?php if ($cnt !== PM5_NT_SQUAD_SIZE): ?>
                        <span class="muted" style="font-size:11px;">(неполная)</span>
                    <?php endif; ?>
                </td>
                <td>
                    <a class="btn" style="padding:5px 10px;" href="../national_squad.php?team_id=<?php echo $tid; ?>">Вызов</a>
                    <a class="btn" style="padding:5px 10px;" href="national_teams.php?edit=<?php echo $tid; ?>">Изменить</a>
                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить сборную? Действие необратимо.');">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?php echo $tid; ?>">
                        <button class="btn btn-danger" type="submit" style="padding:5px 10px;">Удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <p class="muted" style="margin-top:10px;">
        Заявка считается по активному сезону<?php echo $season_id ? '' : ' (нет активного сезона)'; ?>.
        Вызов игроков — на странице сборной, пока ЧМ сезона не стартовал.
    </p>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>
