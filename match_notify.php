<?php
/**
 * Уведомление о невозможности сыграть матч (5.8)
 *
 * 5.8.1 — Доступ: участник матча, матч в статусе scheduled
 * 5.8.2 — Форма: причина (textarea, опционально)
 * 5.8.3 — Сохранение в technical_result_notifications
 * 5.8.4 — Показать текущие уведомления по матчу
 */

require_once 'includes/auth.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$match_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($match_id <= 0) {
    require_once 'includes/helpers.php';
    pm5_error_page('Ошибка', 'Не указан ID матча.');
    exit;
}

$user_id = intval($_SESSION['user']['id']);
$user_club_id = intval($_SESSION['user']['club_id']);

require_once 'includes/match_helpers.php';
require_once 'includes/upload_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/national_team_helpers.php';

// Фича C (типы заявок + скрины-доказательства) — только если применена миграция.
$claims_enabled = pm5_table_has_column($pdo, 'technical_result_notifications', 'claim_type');
$files_enabled  = $claims_enabled; // таблица файлов создаётся той же миграцией
$claim_options = array(
    'opponent_silent' => 'Соперник не выходит на связь (прошу засчитать победу)',
    'cannot_play'     => 'Не могу сыграть сам (сдаю матч)',
    'no_agreement'    => 'Не смогли согласовать время (никто не виноват)',
);

// Загружаем матч обобщённо: участниками могут быть как клубы, так и сборные
// (ЧМ). LEFT JOIN, чтобы матч сборных / без round_id не «терялся» из-за
// несовпадения INNER JOIN на clubs/competition_rounds.
$stmt = $pdo->prepare("
    SELECT m.*,
           COALESCE(hc.name, hn.name) AS home_name,
           COALESCE(ac.name, an.name) AS away_name,
           c.name AS comp_name, c.participant_type AS participant_type,
           c.id AS comp_id, c.logo AS comp_logo, t.logo AS template_logo,
           cr.name AS round_name, cr.round_number, cr.deadline
    FROM matches m
    LEFT JOIN clubs hc ON hc.id = m.home_club_id
    LEFT JOIN clubs ac ON ac.id = m.away_club_id
    LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
    LEFT JOIN national_teams an ON an.id = m.away_national_team_id
    LEFT JOIN competitions c ON c.id = m.competition_id
    LEFT JOIN competition_templates t ON t.id = c.template_id
    LEFT JOIN competition_rounds cr ON cr.id = m.round_id
    WHERE m.id = ?
");
$stmt->execute(array($match_id));
$match = $stmt->fetch();

if (!$match) {
    require_once 'includes/helpers.php';
    pm5_error_page('Матч не найден', 'Матч с таким ID не существует.');
    exit;
}

// Тип участников и колонки сторон (клуб или сборная).
$ptype = pm5_comp_participant_type($pdo, intval($match['competition_id']));
$cols  = pm5_participant_cols($ptype);
$home_id = intval($match[$cols['home']]);
$away_id = intval($match[$cols['away']]);

// 5.8.1 — Проверки доступа. notifier_club_id используется как обобщённый ID
// участника (клуб или сборная) — см. pm5_check_round_deadline().
$my_ids = array();
if ($ptype === 'national_team') {
    $nt = $pdo->prepare("SELECT id FROM national_teams WHERE manager_id = ?");
    $nt->execute(array($user_id));
    while ($r = $nt->fetch()) $my_ids[] = intval($r['id']);
} elseif ($user_club_id > 0) {
    $my_ids[] = $user_club_id;
}

$my_side = null;
if (in_array($home_id, $my_ids, true)) $my_side = 'home';
elseif (in_array($away_id, $my_ids, true)) $my_side = 'away';

// ИО получает доступ к уведомлению о неявке для матчей замещаемого тренера.
require_once 'includes/io_helpers.php';
if ($my_side === null) {
    $io_side = pm5_io_covered_side($pdo, $user_id, $match_id);
    if ($io_side !== null) $my_side = $io_side;
}

$is_participant = ($my_side !== null);
// ID участника, от лица которого отправляется уведомление.
$my_participant_id = ($my_side === 'home') ? $home_id : (($my_side === 'away') ? $away_id : 0);
$my_home_side = ($my_side === 'home');
$my_away_side = ($my_side === 'away');
$is_nt = ($ptype === 'national_team');

if (!$is_participant) {
    require_once 'includes/helpers.php';
    pm5_error_page('Доступ запрещён', 'Вы не являетесь участником этого матча.');
    exit;
}

if ($match['status'] !== 'scheduled') {
    require_once 'includes/helpers.php';
    pm5_error_page('Недоступно', 'Уведомление возможно только для запланированных матчей.');
    exit;
}

// «Соперник не выходит на связь» можно заявить только до 23:59 дня ПЕРЕД дедлайном
// тура (предпоследний день, напр. суббота при вс-дедлайне) — чтобы не нажимали
// кнопку в последний момент ради ТП. На прочие причины ограничение не действует.
$silent_cutoff  = !empty($match['deadline']) ? strtotime(date('Y-m-d', strtotime($match['deadline']))) : null;
$silent_allowed = ($silent_cutoff === null) || (time() < $silent_cutoff);

$message = '';
$error = '';

// 5.8.3 — Обработка POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'notify') {
    $reason = trim($_POST['reason']);

    // Тип заявки (вариант C). Без миграции — NULL (legacy = претензия на победу).
    $claim_type = null;
    if ($claims_enabled) {
        $ct = isset($_POST['claim_type']) ? $_POST['claim_type'] : '';
        if (!isset($claim_options[$ct])) {
            $error = 'Выберите причину обращения.';
        } elseif ($ct === 'opponent_silent' && !$silent_allowed) {
            $error = 'Заявить «соперник не выходит на связь» можно только до конца дня перед дедлайном тура.';
        } else {
            $claim_type = $ct;
        }
    }

    // Проверяем, не уведомляла ли уже эта сторона
    if ($error === '') {
        $check = $pdo->prepare("SELECT id FROM technical_result_notifications WHERE match_id = ? AND notifier_club_id = ?");
        $check->execute(array($match_id, $my_participant_id));
        if ($check->fetch()) {
            $error = 'Вы уже отправили уведомление по этому матчу.';
        }
    }

    if ($error === '') {
        if ($claims_enabled) {
            $ins = $pdo->prepare("
                INSERT INTO technical_result_notifications (match_id, notifier_user_id, notifier_club_id, reason, claim_type, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $ins->execute(array($match_id, $user_id, $my_participant_id, $reason ?: null, $claim_type));
        } else {
            $ins = $pdo->prepare("
                INSERT INTO technical_result_notifications (match_id, notifier_user_id, notifier_club_id, reason, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $ins->execute(array($match_id, $user_id, $my_participant_id, $reason ?: null));
        }
        $notif_id = intval($pdo->lastInsertId());

        // Скрины-доказательства (необязательно)
        $upload_errors = array();
        if ($files_enabled && !empty($_FILES['evidence']['tmp_name'][0])) {
            $fc = count($_FILES['evidence']['tmp_name']);
            for ($i = 0; $i < $fc; $i++) {
                if ((int)$_FILES['evidence']['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                $f = array(
                    'tmp_name' => $_FILES['evidence']['tmp_name'][$i],
                    'name'     => $_FILES['evidence']['name'][$i],
                    'size'     => $_FILES['evidence']['size'][$i],
                    'error'    => $_FILES['evidence']['error'][$i],
                    'type'     => $_FILES['evidence']['type'][$i],
                );
                $res = pm5_upload_dispute_file($pdo, $notif_id, $f, $user_id);
                if (!$res['ok']) {
                    $upload_errors[] = htmlspecialchars((string)$_FILES['evidence']['name'][$i]) . ': ' . $res['error'];
                }
            }
        }

        $message = 'Обращение отправлено.';
        if ($upload_errors) {
            $error = 'Часть файлов не загружена — ' . implode('; ', $upload_errors);
        }

        // Оповещаем сторону соперника всплывающим уведомлением (как о выкупе/ИО):
        // соперник должен узнать о проблеме сразу при входе и ответить.
        // $db (mysql_*) и pm5_add_notification нужны ТОЛЬКО здесь — подключаем
        // лениво, чтобы не открывать второе соединение на каждом GET страницы.
        require_once 'includes/db_old.php';
        require_once 'includes/notification_helpers.php';
        try {
            $opp_side = ($my_side === 'home') ? 'away' : 'home';
            $opp_id   = ($opp_side === 'home') ? $home_id : $away_id;
            $opp_user_ids = array();
            if ($opp_id > 0) {
                if ($ptype === 'national_team') {
                    $oq = $pdo->prepare("SELECT manager_id FROM national_teams WHERE id = ? AND manager_id IS NOT NULL AND manager_id > 0");
                    $oq->execute(array($opp_id));
                    foreach ($oq->fetchAll(PDO::FETCH_COLUMN) as $uid) $opp_user_ids[(int)$uid] = true;
                } else {
                    $oq = $pdo->prepare("SELECT id FROM users WHERE club_id = ?");
                    $oq->execute(array($opp_id));
                    foreach ($oq->fetchAll(PDO::FETCH_COLUMN) as $uid) $opp_user_ids[(int)$uid] = true;
                }
            }
            // ИО, оформляющий сторону соперника, тоже должен узнать.
            $opp_io = pm5_io_side_substitute($pdo, $match_id, $opp_side);
            if ($opp_io) $opp_user_ids[(int)$opp_io] = true;
            unset($opp_user_ids[$user_id]); // себя не уведомляем

            if ($opp_user_ids) {
                $mtitle = $match['home_name'] . ' — ' . $match['away_name'];
                $reason_label = ($claims_enabled && $claim_type && isset($claim_options[$claim_type]))
                    ? (' Причина: «' . $claim_options[$claim_type] . '».') : '';
                $notif_msg = 'Соперник сообщил о проблеме с матчем ' . $mtitle . '.' . $reason_label
                           . ' Откройте матч, чтобы ответить.';
                foreach (array_keys($opp_user_ids) as $uid) {
                    pm5_add_notification($db, $uid, 'match_dispute', $notif_msg, 'match_notify.php?id=' . $match_id);
                }
            }
        } catch (Exception $e) { /* уведомление не критично для подачи заявки */ }
    }
}

// 5.8.4 — Текущие уведомления
// Имя стороны берём из таблицы, соответствующей типу участников матча
// (id клуба и сборной могут совпадать — не объединяем обе).
$notif_entity = ($ptype === 'national_team') ? 'national_teams' : 'clubs';
$notifs = $pdo->prepare("
    SELECT trn.*, e.name AS club_name, u.username
    FROM technical_result_notifications trn
    JOIN {$notif_entity} e ON e.id = trn.notifier_club_id
    JOIN users u ON u.id = trn.notifier_user_id
    WHERE trn.match_id = ?
    ORDER BY trn.created_at DESC
");
$notifs->execute(array($match_id));
$notifs = $notifs->fetchAll();

// Скрины-доказательства по этим заявкам (если фича включена)
$evidence_by_notif = array();
if ($files_enabled && $notifs) {
    $nids = array();
    foreach ($notifs as $n) $nids[] = (int)$n['id'];
    $ph = implode(',', array_fill(0, count($nids), '?'));
    $ef = $pdo->prepare("SELECT id, notification_id, file_path FROM technical_notification_files WHERE notification_id IN ($ph) ORDER BY id ASC");
    $ef->execute($nids);
    while ($row = $ef->fetch()) {
        $evidence_by_notif[(int)$row['notification_id']][] = $row['file_path'];
    }
}

$already_notified = false;
foreach ($notifs as $n) {
    if (intval($n['notifier_club_id']) === $my_participant_id) $already_notified = true;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Уведомление о неявке</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>

<div class="page">
<div class="mc-container mc-container--xs">

<div class="card score-header">
    <div class="score-comp">
        <?php $mtch_logo = pm5_competition_logo_url(isset($match['comp_logo']) ? $match['comp_logo'] : null, isset($match['template_logo']) ? $match['template_logo'] : null); ?>
        <?php if ($mtch_logo): ?><img src="<?php echo htmlspecialchars($mtch_logo); ?>" alt="" style="height:22px;width:auto;max-width:28px;object-fit:contain;vertical-align:middle;margin-right:6px;"><?php endif; ?>
        <a href="competition.php?id=<?php echo (int)$match['comp_id']; ?>"><?php echo htmlspecialchars($match['comp_name']); ?></a>
        — <?php echo htmlspecialchars($match['round_name'] ?: 'Тур ' . $match['round_number']); ?>
    </div>

    <div class="score-teams">
        <span class="team-name home <?php echo $my_home_side ? 'highlight-name' : ''; ?>">
            <?php if ($is_nt): ?>
                <a href="national_team.php?id=<?php echo $home_id; ?>"><?php echo htmlspecialchars($match['home_name']); ?><?php echo pm5_participant_logo_html($pdo, $ptype, $home_id, 32); ?></a>
            <?php else: ?>
                <a href="club.php?club_id=<?php echo $home_id; ?>"><?php echo htmlspecialchars($match['home_name']); ?><?php echo pm5_club_logo($home_id, 32); ?></a>
            <?php endif; ?>
        </span>
        <span class="score-box">— : —</span>
        <span class="team-name away <?php echo $my_away_side ? 'highlight-name' : ''; ?>">
            <?php if ($is_nt): ?>
                <a href="national_team.php?id=<?php echo $away_id; ?>"><?php echo pm5_participant_logo_html($pdo, $ptype, $away_id, 32); ?><?php echo htmlspecialchars($match['away_name']); ?></a>
            <?php else: ?>
                <a href="club.php?club_id=<?php echo $away_id; ?>"><?php echo pm5_club_logo($away_id, 32); ?><?php echo htmlspecialchars($match['away_name']); ?></a>
            <?php endif; ?>
        </span>
    </div>

    <div class="score-meta">
        <?php if ($match['scheduled_date']): ?>Дата: <?php echo htmlspecialchars(substr($match['scheduled_date'], 0, 10)); ?><?php endif; ?>
        <?php if ($match['deadline']): ?> · Дедлайн: <?php echo htmlspecialchars(substr($match['deadline'], 0, 16)); ?><?php endif; ?>
    </div>
</div>

<?php if ($message): ?><div class="notice notice-success"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

<!-- 5.8.4 — Текущие уведомления -->
<?php if ($notifs): ?>
<div class="card">
    <h3><i class="fas fa-bell"></i> Уведомления по этому матчу</h3>
    <?php foreach ($notifs as $n): ?>
    <div class="notif-item">
        <span class="notif-club"><?php echo htmlspecialchars($n['club_name']); ?></span>
        (<?php echo htmlspecialchars($n['username']); ?>)
        <span class="notif-time"><?php echo htmlspecialchars(pm5_format_dt($n['created_at'], 'd.m.Y H:i')); ?></span>
        <?php if ($claims_enabled && !empty($n['claim_type'])): ?>
            <div style="margin-top:4px;font-weight:600;"><?php echo htmlspecialchars(pm5_claim_type_label($n['claim_type'])); ?></div>
        <?php endif; ?>
        <?php if ($n['reason']): ?>
            <div style="margin-top:4px;color:var(--text-muted);"><?php echo htmlspecialchars($n['reason']); ?></div>
        <?php endif; ?>
        <?php if (!empty($evidence_by_notif[(int)$n['id']])): ?>
            <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">
                <?php foreach ($evidence_by_notif[(int)$n['id']] as $fp): ?>
                    <a href="<?php echo htmlspecialchars($fp); ?>" target="_blank" rel="noopener">
                        <img src="<?php echo htmlspecialchars($fp); ?>" alt="скрин" style="height:54px;border-radius:6px;border:1px solid var(--border-subtle,rgba(255,255,255,.1));object-fit:cover;">
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- 5.8.2 — Форма уведомления -->
<?php if (!$already_notified): ?>
<div class="card">
    <h3><i class="fas fa-triangle-exclamation"></i> Сообщить о проблеме с матчем</h3>
    <?php if ($claims_enabled): ?>
    <div class="notice notice-warn">
        Опишите ситуацию — на дедлайне тура по ней проставится тех. результат:
        <ul style="margin:8px 0 0 18px;padding:0;">
            <li><strong>Соперник не выходит на связь</strong> — если он так и не ответит, вам засчитают победу.</li>
            <li><strong>Не могу сыграть сам</strong> — вы сдаёте матч, победа сопернику.</li>
            <li><strong>Не смогли согласовать время</strong> — обоюдное ТП.</li>
        </ul>
        Если до дедлайна так и не сыграли — матч получит ТП. Заменить его на реальный
        счёт можно ещё <strong>в течение суток после дедлайна</strong>, затем — только через администратора.
    </div>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="action" value="notify">
        <label>Что произошло?</label>
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:8px;">
            <?php $first_done = false; foreach ($claim_options as $val => $lbl): ?>
            <?php
                $disabled = ($val === 'opponent_silent' && !$silent_allowed);
                $check = (!$disabled && !$first_done);
                if ($check) $first_done = true;
            ?>
            <label style="display:flex;align-items:flex-start;gap:8px;font-weight:400;text-transform:none;letter-spacing:0;<?php echo $disabled ? 'opacity:.5;cursor:not-allowed;' : 'cursor:pointer;'; ?>">
                <input type="radio" name="claim_type" value="<?php echo htmlspecialchars($val); ?>" <?php echo $check ? 'checked' : ''; ?> <?php echo $disabled ? 'disabled' : ''; ?> style="margin-top:3px;">
                <span><?php echo htmlspecialchars($lbl); ?><?php if ($disabled): ?> <em style="color:var(--text-muted,#8b90a0);">— приём закрыт (только до дня перед дедлайном)</em><?php endif; ?></span>
            </label>
            <?php endforeach; ?>
        </div>
        <label>Комментарий (необязательно)</label>
        <textarea name="reason" rows="3" style="resize:vertical;min-height:80px;max-height:220px;" placeholder="Детали: договорённости, время, что пошло не так..."></textarea>
        <label>Скриншоты переписки (необязательно, JPG/PNG/WebP, до <?php echo PM5_DISPUTE_MAX_PER_NOTIF; ?> шт.)</label>
        <input type="file" name="evidence[]" id="evidence-input" multiple accept="image/jpeg,image/png,image/webp" style="display:none;" onchange="evShowFiles(this)">
        <label for="evidence-input" class="btn" style="cursor:pointer;width:auto;display:inline-flex;text-transform:none;letter-spacing:0;font-weight:500;">
            <i class="fas fa-paperclip"></i> Прикрепить скриншоты
        </label>
        <span id="evidence-files" style="margin-left:8px;color:var(--text-muted);font-size:13px;"></span>
        <div class="actions">
            <a class="btn" href="javascript:history.back();">← Назад</a>
            <button type="submit" class="btn btn-primary" onclick="return confirm('Отправить обращение по матчу?');">
                <i class="fas fa-paper-plane"></i> Отправить
            </button>
        </div>
    </form>
    <?php else: ?>
    <div class="notice notice-warn">
        Если вы не можете сыграть матч до дедлайна тура, отправьте уведомление.
        Если соперник так и не уведомит — вам будет засчитана техническая победа, ему — поражение.
        Если уведомление отправят обе стороны (или ни одна) — решение по матчу примет модератор.
    </div>
    <form method="post">
        <input type="hidden" name="action" value="notify">
        <label>Причина (необязательно)</label>
        <textarea name="reason" placeholder="Укажите причину, если хотите..."></textarea>
        <div class="actions">
            <a class="btn" href="javascript:history.back();">← Назад</a>
            <button type="submit" class="btn btn-primary" onclick="return confirm('Отправить уведомление о невозможности сыграть?');">
                <i class="fas fa-paper-plane"></i> Отправить уведомление
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="card">
    <div class="notice notice-warn">Вы уже отправили уведомление по этому матчу.</div>
    <div class="actions">
        <a class="btn" href="javascript:history.back();">← Назад</a>
    </div>
</div>
<?php endif; ?>

</div>
</div>
<script>
function evShowFiles(input){
    var s = document.getElementById('evidence-files');
    if(!s) return;
    if(!input.files || !input.files.length){ s.textContent = ''; return; }
    s.textContent = (input.files.length === 1)
        ? input.files[0].name
        : ('выбрано файлов: ' + input.files.length);
}
</script>
</body>
</html>
