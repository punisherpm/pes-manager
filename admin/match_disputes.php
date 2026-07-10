<?php
/**
 * Очередь спорных матчей (вариант B).
 *
 * Сюда попадают матчи, у которых истёк дедлайн тура, но они не были закрыты
 * автоматически, потому что ситуация спорная:
 *   • уведомили обе стороны («не смогли договориться»);
 *   • не уведомил никто («оба пропали / забыли»).
 * Односторонние неявки cron закрывает сам (победа уведомившему) — здесь они
 * обычно не задерживаются, но если cron ещё не отработал, тоже показываются.
 *
 * Модератор разрешает спор вручную: тех. победа одной из сторон, обоюдное ТП
 * или продление дедлайна тура (дать доиграть).
 */

require_once '../includes/auth.php';
require_once '_layout.php';
require_once '../includes/match_helpers.php';
require_once '../includes/rating_helpers.php';

if (!isset($_SESSION['user']) || !in_array($_SESSION['user']['role'], array('admin', 'moderator'))) {
    die('Доступ запрещён.');
}

$admin_id = intval($_SESSION['user']['id']);
$message = '';
$error   = '';

// Фича C (типы заявок, скрины, персональный перенос) — если применена миграция.
$claims_enabled = pm5_table_has_column($pdo, 'technical_result_notifications', 'claim_type');
$has_match_dd   = pm5_table_has_column($pdo, 'matches', 'dispute_deadline');

// ── Обработка действия модератора ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mid    = isset($_POST['match_id']) ? intval($_POST['match_id']) : 0;
    $action = isset($_POST['do']) ? $_POST['do'] : '';

    if ($mid <= 0) {
        $error = 'Не указан матч.';
    } else {
        $chk = $pdo->prepare("SELECT status, round_id FROM matches WHERE id = ?");
        $chk->execute(array($mid));
        $row = $chk->fetch();

        if (!$row) {
            $error = 'Матч не найден.';
        } elseif ($action === 'extend') {
            $days = isset($_POST['days']) ? max(1, intval($_POST['days'])) : 3;
            if ($has_match_dd) {
                // Персональный перенос по матчу — не трогаем остальные матчи тура.
                $u = $pdo->prepare("UPDATE matches SET dispute_deadline = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id = ?");
                $u->execute(array($days, $mid));
                pm5_match_edit_log($pdo, $mid, $admin_id, "Спор: матчу продлён срок на {$days} дн.");
                $message = "Матчу продлён срок на {$days} дн. — можно доиграть.";
            } else {
                // Без миграции C — продлеваем дедлайн всего тура.
                $u = $pdo->prepare("UPDATE competition_rounds SET deadline = DATE_ADD(NOW(), INTERVAL ? DAY), status = 'active' WHERE id = ?");
                $u->execute(array($days, intval($row['round_id'])));
                pm5_match_edit_log($pdo, $mid, $admin_id, "Спор: дедлайн тура продлён на {$days} дн.");
                $message = "Дедлайн тура продлён на {$days} дн. — матч(и) можно доиграть.";
            }
        } elseif ($row['status'] !== 'scheduled') {
            $error = 'Матч уже разрешён (статус: ' . admin_h($row['status']) . ').';
        } else {
            $tp_map = array(
                'tp_home' => array('home', 'тех. победа хозяевам'),
                'tp_away' => array('away', 'тех. победа гостям'),
                'tp_both' => array('both', 'обоюдное ТП'),
            );
            if (isset($tp_map[$action])) {
                pm5_apply_technical_result($pdo, $mid, $tp_map[$action][0]);
                pm5_match_edit_log($pdo, $mid, $admin_id, 'Спор разрешён: ' . $tp_map[$action][1]);
                $message = 'Решение применено: ' . $tp_map[$action][1] . '.';
            } else {
                $error = 'Неизвестное действие.';
            }
        }
    }
}

// ── Список спорных (overdue, нерешённых) матчей ──
$dd_sel = $has_match_dd ? "m.dispute_deadline," : "NULL AS dispute_deadline,";
$sql = "
    SELECT m.id, m.competition_id, m.round_id, m.scheduled_date, {$dd_sel}
           c.name AS comp_name, c.participant_type,
           cr.name AS round_name, cr.round_number, cr.deadline,
           CASE WHEN c.participant_type = 'national_team' THEN hn.name ELSE hc.name END AS home_name,
           CASE WHEN c.participant_type = 'national_team' THEN an.name ELSE ac.name END AS away_name,
           CASE WHEN c.participant_type = 'national_team' THEN m.home_national_team_id ELSE m.home_club_id END AS home_pid,
           CASE WHEN c.participant_type = 'national_team' THEN m.away_national_team_id ELSE m.away_club_id END AS away_pid
    FROM matches m
    JOIN competitions c ON c.id = m.competition_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    LEFT JOIN clubs hc          ON hc.id = m.home_club_id
    LEFT JOIN clubs ac          ON ac.id = m.away_club_id
    LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
    LEFT JOIN national_teams an ON an.id = m.away_national_team_id
    WHERE m.status = 'scheduled'
      AND cr.deadline IS NOT NULL
      AND cr.deadline <= NOW()
      AND c.status = 'active'
    ORDER BY cr.deadline ASC, m.id ASC
";
$matches = $pdo->query($sql)->fetchAll();

// Уведомления по этим матчам (одним запросом)
$notif_by_match  = array();
$evidence_by_notif = array();
if ($matches) {
    $ids = array();
    foreach ($matches as $m) $ids[] = (int)$m['id'];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $claim_sel = $claims_enabled ? "trn.claim_type," : "NULL AS claim_type,";
    $ns = $pdo->prepare("
        SELECT trn.id, trn.match_id, trn.notifier_club_id, trn.notifier_user_id, trn.reason, {$claim_sel} trn.created_at,
               u.username
        FROM technical_result_notifications trn
        JOIN users u ON u.id = trn.notifier_user_id
        WHERE trn.match_id IN ($ph)
        ORDER BY trn.created_at ASC
    ");
    $ns->execute($ids);
    $notif_ids = array();
    while ($n = $ns->fetch()) {
        $notif_by_match[(int)$n['match_id']][] = $n;
        $notif_ids[] = (int)$n['id'];
    }
    // Скрины-доказательства
    if ($claims_enabled && $notif_ids) {
        $ph2 = implode(',', array_fill(0, count($notif_ids), '?'));
        try {
            $ef = $pdo->prepare("SELECT notification_id, file_path FROM technical_notification_files WHERE notification_id IN ($ph2) ORDER BY id ASC");
            $ef->execute($notif_ids);
            while ($r = $ef->fetch()) $evidence_by_notif[(int)$r['notification_id']][] = $r['file_path'];
        } catch (Exception $e) { /* таблицы может не быть */ }
    }
}

admin_page_start('Спорные матчи', 'Истёк дедлайн, требуется решение модератора (уведомили оба или никто)');
?>

<?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

<section class="panel">
    <div class="notice notice-info" style="margin-bottom:18px;">
        <strong>Как это работает.</strong> Если только одна сторона сообщила о проблеме с матчем —
        ей автоматически засчитывается победа, соперник получает ТП (это делает cron).
        Сюда попадают только спорные случаи: <em>уведомили обе стороны</em> или <em>никто не уведомил</em>.
        Тур не закрывается (и плей-офф/группы не продвигаются), пока вы не примете решение.
    </div>

    <?php if (empty($matches)): ?>
    <div class="notice notice-success">Спорных матчей нет — всё разрешено. 🎉</div>
    <?php else: ?>

    <div style="font-size:13px;margin-bottom:14px;">
        Ожидают решения: <strong><?php echo count($matches); ?></strong>
    </div>

    <?php foreach ($matches as $m):
        $mid = (int)$m['id'];
        $notifs = isset($notif_by_match[$mid]) ? $notif_by_match[$mid] : array();
        $home_pid = (int)$m['home_pid'];
        $away_pid = (int)$m['away_pid'];
        $home_notified = false; $away_notified = false;
        foreach ($notifs as $n) {
            if ((int)$n['notifier_club_id'] === $home_pid) $home_notified = true;
            if ((int)$n['notifier_club_id'] === $away_pid) $away_notified = true;
        }
        // Тип спора
        if ($home_notified && $away_notified) {
            $kind = 'both'; $kind_label = 'Уведомили оба'; $kind_color = '#ffd866';
        } elseif (!$home_notified && !$away_notified) {
            $kind = 'none'; $kind_label = 'Никто не уведомил'; $kind_color = '#ff9f6e';
        } else {
            // Одностороннее — обычно закрывает cron; показываем как «ждёт cron»
            $kind = 'one'; $kind_label = 'Одностороннее (закроется автоматически)'; $kind_color = '#7fffb0';
        }
        $home_label = admin_h($m['home_name'] ? $m['home_name'] : ('#' . $home_pid));
        $away_label = admin_h($m['away_name'] ? $m['away_name'] : ('#' . $away_pid));
    ?>
    <div style="border:1px solid var(--border-subtle);border-radius:var(--radius-lg);padding:16px;margin-bottom:14px;background:rgba(5,6,10,0.4);">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
            <div>
                <div style="font-size:16px;font-weight:700;">
                    <a href="../match.php?id=<?php echo $mid; ?>" style="color:#9fc2ff;">
                        <?php echo $home_label; ?> <span style="color:var(--text-muted);">—</span> <?php echo $away_label; ?>
                    </a>
                </div>
                <div style="font-size:12px;color:#a8b9dd;margin-top:3px;">
                    <?php echo admin_h($m['comp_name']); ?> ·
                    <?php echo admin_h($m['round_name'] ? $m['round_name'] : 'Тур ' . $m['round_number']); ?>
                    <?php if ($m['deadline']): ?> · дедлайн истёк: <?php echo admin_h(substr($m['deadline'], 0, 16)); ?><?php endif; ?>
                </div>
                <?php $in_window = (!empty($m['dispute_deadline']) && strtotime($m['dispute_deadline']) > time()); ?>
                <?php if ($in_window): ?>
                <div style="font-size:12px;color:#7fffb0;margin-top:3px;">
                    &#8987; Идёт доигровка — срок продлён до <?php echo admin_h(substr($m['dispute_deadline'], 0, 16)); ?>. Авто-ТП не применяется до этого момента.
                </div>
                <?php endif; ?>
            </div>
            <span style="font-size:12px;font-weight:600;color:<?php echo $kind_color; ?>;white-space:nowrap;">
                &#9888; <?php echo admin_h($kind_label); ?>
            </span>
        </div>

        <?php if ($notifs): ?>
        <div style="margin-top:10px;font-size:13px;">
            <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);margin-bottom:4px;">Уведомления</div>
            <?php foreach ($notifs as $n):
                $side = ((int)$n['notifier_club_id'] === $home_pid) ? $home_label
                      : (((int)$n['notifier_club_id'] === $away_pid) ? $away_label : '#' . (int)$n['notifier_club_id']);
                $files = isset($evidence_by_notif[(int)$n['id']]) ? $evidence_by_notif[(int)$n['id']] : array();
            ?>
            <div style="margin-bottom:8px;">
                <strong><?php echo $side; ?></strong>
                <span style="color:#a8b9dd;">(<?php echo admin_h($n['username']); ?>, <?php echo admin_h(substr($n['created_at'], 0, 16)); ?>)</span>
                <?php if ($claims_enabled && !empty($n['claim_type'])): ?>
                    <span style="color:#ffd866;"> · <?php echo admin_h(pm5_claim_type_label($n['claim_type'])); ?></span>
                <?php endif; ?>
                <?php if ($n['reason']): ?><div style="color:#a8b9dd;margin-top:2px;">«<?php echo admin_h($n['reason']); ?>»</div><?php endif; ?>
                <?php if ($files): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:5px;">
                    <?php foreach ($files as $fp): ?>
                        <a href="../<?php echo admin_h($fp); ?>" target="_blank" rel="noopener">
                            <img src="../<?php echo admin_h($fp); ?>" alt="скрин" style="height:60px;border-radius:6px;border:1px solid var(--border-subtle);object-fit:cover;">
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div style="margin-top:10px;font-size:13px;color:var(--text-muted);">Ни одна сторона не отправила уведомление.</div>
        <?php endif; ?>

        <div class="actions" style="margin-top:14px;">
            <form method="post" class="inline-form" onsubmit="return confirm('Тех. победа: <?php echo $home_label; ?>?');">
                <input type="hidden" name="match_id" value="<?php echo $mid; ?>">
                <input type="hidden" name="do" value="tp_home">
                <button class="btn" type="submit">Победа: <?php echo $home_label; ?></button>
            </form>
            <form method="post" class="inline-form" onsubmit="return confirm('Тех. победа: <?php echo $away_label; ?>?');">
                <input type="hidden" name="match_id" value="<?php echo $mid; ?>">
                <input type="hidden" name="do" value="tp_away">
                <button class="btn" type="submit">Победа: <?php echo $away_label; ?></button>
            </form>
            <form method="post" class="inline-form" onsubmit="return confirm('Обоюдное ТП (оба проигрывают)?');">
                <input type="hidden" name="match_id" value="<?php echo $mid; ?>">
                <input type="hidden" name="do" value="tp_both">
                <button class="btn btn-danger" type="submit">Обоюдное ТП</button>
            </form>
            <form method="post" class="inline-form" onsubmit="return confirm('Продлить дедлайн тура и дать доиграть? Затронет все матчи этого тура.');">
                <input type="hidden" name="match_id" value="<?php echo $mid; ?>">
                <input type="hidden" name="do" value="extend">
                <input type="number" name="days" value="3" min="1" max="60" style="width:64px;display:inline-block;" title="дней">
                <button class="btn btn-primary" type="submit">Дать доиграть (+дн.)</button>
            </form>
            <a class="btn" href="match_edit.php?id=<?php echo $mid; ?>">Открыть матч…</a>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
