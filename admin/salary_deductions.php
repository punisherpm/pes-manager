<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/money_helpers.php';
require_once '../includes/budget_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

date_default_timezone_set('Europe/Moscow');

// Создаём таблицу при первом обращении
mysql_query("CREATE TABLE IF NOT EXISTS club_salary_snapshots (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    club_id INT NOT NULL,
    transfer_window_id INT NOT NULL,
    total_salary BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_club_window (club_id, transfer_window_id),
    KEY idx_window (transfer_window_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);

// Минимальный лаг после окончания ТО — чтобы успели закрыться слоты смены зарплат
$SNAPSHOT_LAG_DAYS = 3;

$message = '';
$error = '';
$preview = null;

// =============================================================
// POST: создать снапшот для одного ТО
// =============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'snapshot') {
    $wid = intval(isset($_POST['window_id']) ? $_POST['window_id'] : 0);
    $force = !empty($_POST['force']);
    if ($wid <= 0) {
        $error = 'Неверный ID ТО.';
    } else {
        $wres = mysql_query("SELECT id, name, end_time FROM transfer_windows WHERE id = $wid LIMIT 1", $db);
        if (!$wres || mysql_num_rows($wres) === 0) {
            $error = 'ТО не найдено.';
        } else {
            $w = mysql_fetch_assoc($wres);
            $end_ts = strtotime($w['end_time']);
            if ($end_ts >= time()) {
                $error = 'ТО ещё не закрылось.';
            } elseif (!$force && (time() - $end_ts) < $SNAPSHOT_LAG_DAYS * 86400) {
                $error = 'Прошло менее ' . $SNAPSHOT_LAG_DAYS . ' дней после закрытия ТО. У тренеров ещё может быть открыт слот изменения зарплат. Перепроверь через несколько дней или используй "форсированный снимок".';
            } else {
                // снапшот: SUM(salary) по каждому клубу
                $clubs_res = mysql_query("SELECT id FROM clubs", $db);
                $made = 0;
                while ($c = mysql_fetch_assoc($clubs_res)) {
                    $cid = intval($c['id']);
                    $sum_res = mysql_query("SELECT COALESCE(SUM(salary), 0) AS s FROM players WHERE club_id = $cid", $db);
                    $sum = $sum_res ? intval(mysql_result($sum_res, 0)) : 0;
                    $esc_sum = intval($sum);
                    mysql_query("INSERT INTO club_salary_snapshots (club_id, transfer_window_id, total_salary) VALUES ($cid, $wid, $esc_sum)
                                 ON DUPLICATE KEY UPDATE total_salary = $esc_sum, created_at = NOW()", $db);
                    $made++;
                }
                $message = 'Снимок зарплат для ТО "' . admin_h($w['name']) . '" зафиксирован (' . $made . ' клубов).';
            }
        }
    }
}

// =============================================================
// POST: удалить снапшот (для повторного снятия)
// =============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_snapshot') {
    $wid = intval(isset($_POST['window_id']) ? $_POST['window_id'] : 0);
    if ($wid > 0) {
        mysql_query("DELETE FROM club_salary_snapshots WHERE transfer_window_id = $wid", $db);
        $message = 'Снимок удалён.';
    }
}

// =============================================================
// POST: превью или применение списания
// =============================================================
$do_apply = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'apply');
$do_preview = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'preview') || $do_apply;

// Авто-детекция двух последних закрытых ТО
$pair = array('w1' => null, 'w2' => null);
$pair_res = mysql_query("SELECT id, name, end_time FROM transfer_windows WHERE end_time < NOW() ORDER BY end_time DESC LIMIT 2", $db);
if ($pair_res && mysql_num_rows($pair_res) >= 2) {
    $rows = array();
    while ($r = mysql_fetch_assoc($pair_res)) $rows[] = $r;
    // Хронологически: w1 = старший по времени (раньше), w2 = младший (позже)
    $pair['w1'] = $rows[1];
    $pair['w2'] = $rows[0];
}

if ($do_preview && (!$pair['w1'] || !$pair['w2'])) {
    $error = 'Нужно минимум 2 закрытых ТО.';
}

if ($do_preview && $pair['w1'] && $pair['w2']) {
    $w1_id = intval($pair['w1']['id']);
    $w2_id = intval($pair['w2']['id']);

    // Проверяем что снапшоты есть
    $check = mysql_query("SELECT transfer_window_id, COUNT(*) c FROM club_salary_snapshots WHERE transfer_window_id IN ($w1_id, $w2_id) GROUP BY transfer_window_id", $db);
    $has = array();
    while ($r = mysql_fetch_assoc($check)) $has[intval($r['transfer_window_id'])] = intval($r['c']);
    if (empty($has[$w1_id]) || empty($has[$w2_id])) {
        $error = 'Не для всех ТО есть снимок. Сначала зафиксируй снимки для "' . admin_h($pair['w1']['name']) . '" и "' . admin_h($pair['w2']['name']) . '".';
    } else {
        // Собираем превью
        $sql = "
            SELECT c.id, c.name, c.budget,
                   s1.total_salary AS s1, s2.total_salary AS s2
            FROM clubs c
            LEFT JOIN club_salary_snapshots s1 ON s1.club_id = c.id AND s1.transfer_window_id = $w1_id
            LEFT JOIN club_salary_snapshots s2 ON s2.club_id = c.id AND s2.transfer_window_id = $w2_id
            ORDER BY c.name ASC
        ";
        $res = mysql_query($sql, $db);
        $preview = array('w1' => $pair['w1'], 'w2' => $pair['w2'], 'rows' => array(), 'total_deduction' => 0);
        while ($row = mysql_fetch_assoc($res)) {
            $s1 = intval($row['s1']);
            $s2 = intval($row['s2']);
            $ded = intval(floor($s1 / 2) + floor($s2 / 2));
            $preview['rows'][] = array(
                'id' => intval($row['id']),
                'name' => $row['name'],
                'budget' => intval($row['budget']),
                's1' => $s1, 's2' => $s2, 'ded' => $ded,
                'new_budget' => intval($row['budget']) - $ded,
            );
            $preview['total_deduction'] += $ded;
        }

        // Применение
        if ($do_apply) {
            $admin_id = isset($_SESSION['user']['id']) ? intval($_SESSION['user']['id']) : 0;
            $applied = 0;
            foreach ($preview['rows'] as $r) {
                $cid = intval($r['id']);
                $ded = intval($r['ded']);
                if ($ded <= 0) continue;
                $old_res = mysql_query("SELECT budget FROM clubs WHERE id = $cid LIMIT 1", $db);
                if (!$old_res || mysql_num_rows($old_res) === 0) continue;
                $old_bud = intval(mysql_result($old_res, 0));
                mysql_query("UPDATE clubs SET budget = budget - $ded WHERE id = $cid", $db);
                $new_bud = $old_bud - $ded;
                $reason = 'Списание зарплат (½ ТО ' . $pair['w1']['name'] . ' + ½ ТО ' . $pair['w2']['name'] . ')';
                pm5_log_budget($db, $cid, $old_bud, $new_bud, $admin_id, $reason, 'salary_deduction');
                $applied++;
            }
            $message = 'Списание применено для ' . $applied . ' клубов. Итого снято: ' . pm5_format_millions_precise($preview['total_deduction']) . ' млн.';
            $preview = null; // спрячем превью после успешного применения
        }
    }
}

// =============================================================
// Список закрытых ТО + статус снапшотов
// =============================================================
$windows = array();
$wres = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows ORDER BY start_time DESC", $db);
while ($w = mysql_fetch_assoc($wres)) {
    $windows[] = $w;
}

$snap_status = array();
$ssres = mysql_query("SELECT transfer_window_id, COUNT(*) c, MAX(created_at) ts, SUM(total_salary) sum_tot
                      FROM club_salary_snapshots GROUP BY transfer_window_id", $db);
while ($s = mysql_fetch_assoc($ssres)) {
    $snap_status[intval($s['transfer_window_id'])] = $s;
}

admin_page_start('Списание зарплат', 'Снимки зарплат по ТО и списание со всех клубов перед новым ТО.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo $message; ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <h3>1. Снимки зарплат по ТО</h3>
    <p class="muted">После закрытия каждого ТО (через ~<?php echo $SNAPSHOT_LAG_DAYS; ?> дня, когда закроются слоты редактирования зарплат) — нажми «Снять снимок» для нужного ТО. Снимок фиксирует сумму зарплат каждого клуба на момент создания.</p>
    <table>
        <tr>
            <th>ТО</th>
            <th>Окончание</th>
            <th>Статус</th>
            <th>Сумма зарплат всех клубов</th>
            <th>Действия</th>
        </tr>
        <?php foreach ($windows as $w):
            $wid = intval($w['id']);
            $end_ts = strtotime($w['end_time']);
            $closed = $end_ts < time();
            $has_snap = isset($snap_status[$wid]);
            $lag_ok = $closed && (time() - $end_ts) >= $SNAPSHOT_LAG_DAYS * 86400;
        ?>
            <tr>
                <td><strong><?php echo admin_h($w['name']); ?></strong></td>
                <td><?php echo admin_h($w['end_time']); ?></td>
                <td>
                    <?php if (!$closed): ?>
                        <span class="muted">Идёт / в будущем</span>
                    <?php elseif ($has_snap): ?>
                        <span style="color:#7fff7f;">✓ Снимок сделан <?php echo admin_h($snap_status[$wid]['ts']); ?></span>
                    <?php else: ?>
                        <span style="color:#ffb347;">Снимка нет</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($has_snap): echo pm5_format_millions_precise(intval($snap_status[$wid]['sum_tot'])); ?> млн<?php endif; ?>
                </td>
                <td style="white-space:nowrap;">
                    <?php if ($closed && !$has_snap): ?>
                        <form method="post" style="display:inline-block;" onsubmit="return confirm('Зафиксировать снимок зарплат для ТО <?php echo addslashes($w['name']); ?>?');">
                            <input type="hidden" name="action" value="snapshot">
                            <input type="hidden" name="window_id" value="<?php echo $wid; ?>">
                            <?php if (!$lag_ok): ?><input type="hidden" name="force" value="1"><?php endif; ?>
                            <button class="btn <?php echo $lag_ok ? 'btn-primary' : ''; ?>" type="submit" <?php echo !$lag_ok ? 'title="Можно сделать форсированный снимок, но слот зарплат ещё может быть открыт"' : ''; ?>>
                                <?php echo $lag_ok ? '📸 Снять снимок' : '⚠ Форсированный снимок'; ?>
                            </button>
                        </form>
                    <?php elseif ($has_snap): ?>
                        <form method="post" style="display:inline-block;" onsubmit="return confirm('Удалить снимок? Можно будет сделать заново.');">
                            <input type="hidden" name="action" value="delete_snapshot">
                            <input type="hidden" name="window_id" value="<?php echo $wid; ?>">
                            <button class="btn btn-danger" type="submit">🗑 Удалить снимок</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
</section>

<section class="panel">
    <h3>2. Списание зарплат с клубов</h3>
    <p class="muted">Используются два последних закрытых ТО. Списание = ½ суммы зарплат клуба на момент ТО *.0 + ½ на момент ТО *.5.</p>

    <?php if ($pair['w1'] && $pair['w2']): ?>
        <p>Будут использованы:</p>
        <ul>
            <li><strong>ТО <?php echo admin_h($pair['w1']['name']); ?></strong> (раньше, <?php echo admin_h($pair['w1']['end_time']); ?>)</li>
            <li><strong>ТО <?php echo admin_h($pair['w2']['name']); ?></strong> (позже, <?php echo admin_h($pair['w2']['end_time']); ?>)</li>
        </ul>

        <?php if (!$preview): ?>
            <form method="post">
                <input type="hidden" name="action" value="preview">
                <div class="actions"><button class="btn btn-primary" type="submit">👁 Показать превью</button></div>
            </form>
        <?php else: ?>
            <table>
                <tr>
                    <th>Клуб</th>
                    <th>Сейчас бюджет</th>
                    <th>Снимок <?php echo admin_h($pair['w1']['name']); ?></th>
                    <th>Снимок <?php echo admin_h($pair['w2']['name']); ?></th>
                    <th>Списание</th>
                    <th>Бюджет после</th>
                </tr>
                <?php foreach ($preview['rows'] as $r): ?>
                    <tr>
                        <td><?php echo admin_h($r['name']); ?></td>
                        <td><?php echo pm5_format_millions_precise($r['budget']); ?> млн</td>
                        <td><?php echo pm5_format_millions_precise($r['s1']); ?> млн</td>
                        <td><?php echo pm5_format_millions_precise($r['s2']); ?> млн</td>
                        <td style="color:#ff8866;">−<?php echo pm5_format_millions_precise($r['ded']); ?> млн</td>
                        <td style="color:<?php echo $r['new_budget'] < 0 ? '#ff5c5c' : 'inherit'; ?>"><strong><?php echo pm5_format_millions_precise($r['new_budget']); ?> млн</strong></td>
                    </tr>
                <?php endforeach; ?>
                <tr style="border-top:2px solid var(--border-glow);">
                    <td colspan="4"><strong>Итого списать со всех клубов:</strong></td>
                    <td colspan="2" style="color:#ff8866;"><strong>−<?php echo pm5_format_millions_precise($preview['total_deduction']); ?> млн</strong></td>
                </tr>
            </table>
            <form method="post" onsubmit="return confirm('Применить списание? Действие необратимо (но изменения попадут в лог бюджета).');">
                <input type="hidden" name="action" value="apply">
                <div class="actions" style="margin-top:14px;">
                    <button class="btn btn-danger" type="submit">💰 Применить списание</button>
                    <a class="btn" href="salary_deductions.php">Отмена</a>
                </div>
            </form>
        <?php endif; ?>
    <?php else: ?>
        <p class="muted">Нужно минимум 2 закрытых ТО.</p>
    <?php endif; ?>
</section>

<section class="panel">
    <a class="btn" href="edit_club_budgets.php">← К редактированию бюджетов</a>
</section>
<?php admin_page_end(); ?>
