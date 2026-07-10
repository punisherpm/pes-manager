<?php
require_once '../includes/auth.php';
require_once '_layout.php';

if (!isset($_SESSION['user']) || !in_array($_SESSION['user']['role'], array('admin', 'moderator'))) {
    die('Доступ запрещён.');
}

$filter_comp = isset($_GET['comp']) ? intval($_GET['comp']) : 0;

// Участниками матча могут быть клубы или сборные (ЧМ). Имена берём из нужной
// таблицы по participant_type соревнования — условные LEFT JOIN защищают от
// коллизии ID (id клуба и сборной могут совпадать).
$sql = "
    SELECT trn.id, trn.match_id, trn.notifier_club_id, trn.reason, trn.created_at,
           CASE WHEN c.participant_type = 'national_team' THEN ntn.name ELSE cl.name END AS club_name,
           u.username,
           CASE WHEN c.participant_type = 'national_team' THEN hn.name ELSE hc.name END AS home_name,
           CASE WHEN c.participant_type = 'national_team' THEN an.name ELSE ac.name END AS away_name,
           m.status AS match_status, m.home_score, m.away_score,
           c.name AS comp_name, c.id AS comp_id,
           cr.name AS round_name, cr.round_number, cr.deadline
    FROM technical_result_notifications trn
    JOIN users u ON u.id = trn.notifier_user_id
    JOIN matches m ON m.id = trn.match_id
    JOIN competitions c ON c.id = m.competition_id
    LEFT JOIN competition_rounds cr ON cr.id = m.round_id
    LEFT JOIN clubs cl          ON cl.id = trn.notifier_club_id AND c.participant_type <> 'national_team'
    LEFT JOIN national_teams ntn ON ntn.id = trn.notifier_club_id AND c.participant_type = 'national_team'
    LEFT JOIN clubs hc          ON hc.id = m.home_club_id
    LEFT JOIN clubs ac          ON ac.id = m.away_club_id
    LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
    LEFT JOIN national_teams an ON an.id = m.away_national_team_id
";
$params = array();

if ($filter_comp > 0) {
    $sql .= " WHERE c.id = ?";
    $params[] = $filter_comp;
}

$sql .= " ORDER BY trn.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$notifications = $stmt->fetchAll();

$comps = $pdo->query("
    SELECT c.id, c.name FROM competitions c
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    WHERE c.status IN ('active','finished')
    ORDER BY c.name
")->fetchAll();

$pending_count = 0;
$resolved_count = 0;
foreach ($notifications as $n) {
    if ($n['match_status'] === 'scheduled') {
        $pending_count++;
    } else {
        $resolved_count++;
    }
}

admin_page_start('Уведомления о неявке', 'Все уведомления от менеджеров о невозможности сыграть матч');
?>

<section class="panel">
    <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:16px;">
        <div style="font-size:14px;">
            <span style="color:#ffd866;">&#9888; Ожидают:</span> <strong><?php echo $pending_count; ?></strong>
            &nbsp;&nbsp;
            <span style="color:#7fffb0;">&#10003; Обработаны:</span> <strong><?php echo $resolved_count; ?></strong>
            &nbsp;&nbsp;
            Всего: <strong><?php echo count($notifications); ?></strong>
        </div>
        <form method="get" style="display:flex;gap:8px;align-items:center;margin-left:auto;">
            <select name="comp" style="width:auto;min-width:200px;">
                <option value="0">Все соревнования</option>
                <?php foreach ($comps as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>" <?php echo $filter_comp === (int)$c['id'] ? 'selected' : ''; ?>><?php echo admin_h($c['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Фильтр</button>
        </form>
    </div>

    <?php if (empty($notifications)): ?>
    <div class="notice notice-success">Уведомлений нет.</div>
    <?php else: ?>
    <table>
        <thead>
            <tr>
                <th>Матч</th>
                <th>Соревнование / Тур</th>
                <th>Кто уведомил</th>
                <th>Причина</th>
                <th>Когда</th>
                <th>Статус матча</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($notifications as $n):
            $is_pending = ($n['match_status'] === 'scheduled');
            $match_label = admin_h($n['home_name']) . ' — ' . admin_h($n['away_name']);
            $status_labels = array(
                'scheduled' => 'Ожидает',
                'played' => 'Сыгран',
                'technical_home' => 'ТП хозяевам',
                'technical_away' => 'ТП гостям',
                'technical_both' => 'Обоюдный ТП',
                'cancelled' => 'Отменён',
            );
            $status_text = isset($status_labels[$n['match_status']]) ? $status_labels[$n['match_status']] : $n['match_status'];
        ?>
        <tr style="<?php echo $is_pending ? 'background:rgba(255,200,50,0.04);' : ''; ?>">
            <td>
                <a href="../match.php?id=<?php echo (int)$n['match_id']; ?>" style="color:#9fc2ff;font-weight:600;">
                    <?php echo $match_label; ?>
                </a>
            </td>
            <td>
                <div><?php echo admin_h($n['comp_name']); ?></div>
                <div style="font-size:12px;color:#a8b9dd;">
                    <?php echo admin_h($n['round_name'] ? $n['round_name'] : 'Тур ' . $n['round_number']); ?>
                    <?php if ($n['deadline']): ?>
                        &middot; дедлайн: <?php echo admin_h(substr($n['deadline'], 0, 16)); ?>
                    <?php endif; ?>
                </div>
            </td>
            <td>
                <div style="font-weight:600;"><?php echo admin_h($n['club_name']); ?></div>
                <div style="font-size:12px;color:#a8b9dd;"><?php echo admin_h($n['username']); ?></div>
            </td>
            <td style="max-width:250px;">
                <?php if ($n['reason']): ?>
                    <div style="font-size:13px;"><?php echo admin_h($n['reason']); ?></div>
                <?php else: ?>
                    <span style="color:#666;">—</span>
                <?php endif; ?>
            </td>
            <td style="font-size:12px;white-space:nowrap;"><?php echo admin_h(substr($n['created_at'], 0, 16)); ?></td>
            <td>
                <?php if ($is_pending): ?>
                    <span style="color:#ffd866;font-weight:600;">&#9888; <?php echo admin_h($status_text); ?></span>
                <?php else: ?>
                    <span style="color:#7fffb0;"><?php echo admin_h($status_text); ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<?php admin_page_end(); ?>
