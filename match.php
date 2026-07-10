<?php
/**
 * Страница матча (6.3)
 *
 * 6.3.1 — Шапка: соревнование, тур, команды, счёт
 * 6.3.2 — Лента событий (голы, карточки, замены, MVP)
 * 6.3.3 — Составы обеих команд
 * 6.3.4 — Командная статистика
 * 6.3.5 — Скриншоты и видео
 * 6.3.6 — Действия (оформить, уведомить, редактировать)
 */
require_once 'includes/auth.php';
require_once 'includes/match_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$match_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($match_id <= 0) { pm5_error_page('Ошибка', 'Не указан ID матча.'); exit; }

$user_id = intval($_SESSION['user']['id']);
$user_club_id = intval($_SESSION['user']['club_id']);
$is_admin = ($_SESSION['user']['role'] === 'admin' || $_SESSION['user']['role'] === 'moderator');

// ── Тип участников матча (клуб/сборная) ──
$pre = $pdo->prepare("SELECT c.participant_type FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
$pre->execute(array($match_id));
$ptype = $pre->fetchColumn();
if ($ptype === false) { pm5_error_page('Матч не найден', 'Матч с таким ID не существует.'); exit; }
$ptype = ($ptype === 'national_team') ? 'national_team' : 'club';
$is_nt = ($ptype === 'national_team');
$pcols = pm5_participant_cols($ptype);
$phcol = $pcols['home']; $pacol = $pcols['away']; $pentity = $pcols['entity'];

// ── Загружаем матч ──
$stmt = $pdo->prepare("
    SELECT m.*, m.$phcol AS home_club_id, m.$pacol AS away_club_id,
           h.name AS home_name, a.name AS away_name,
           c.name AS comp_name, c.type AS comp_type, c.id AS comp_id,
           c.logo AS comp_logo, t.logo AS template_logo,
           cr.round_number, cr.name AS round_name, cr.deadline
    FROM matches m
    JOIN $pentity h ON h.id = m.$phcol
    JOIN $pentity a ON a.id = m.$pacol
    JOIN competitions c ON c.id = m.competition_id
    LEFT JOIN competition_templates t ON t.id = c.template_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    WHERE m.id = ?
");
$stmt->execute(array($match_id));
$match = $stmt->fetch();

if (!$match) { pm5_error_page('Матч не найден', 'Матч с таким ID не существует.'); exit; }

$home_id = intval($match['home_club_id']);
$away_id = intval($match['away_club_id']);

// Сторона события/состава (для сборных — national_team_id, иначе club_id)
$match_side_id = function($row) use ($is_nt) {
    return $is_nt ? intval(isset($row['national_team_id']) ? $row['national_team_id'] : 0)
                  : intval(isset($row['club_id']) ? $row['club_id'] : 0);
};

if ($is_nt) {
    // Участник матча сборных = тренер сборной-стороны
    $mgrs = $pdo->prepare("SELECT id, manager_id FROM national_teams WHERE id IN (?, ?)");
    $mgrs->execute(array($home_id, $away_id));
    $nt_mgr = array();
    foreach ($mgrs->fetchAll() as $r) $nt_mgr[(int)$r['id']] = (int)$r['manager_id'];
    $is_participant = (isset($nt_mgr[$home_id]) && $nt_mgr[$home_id] === $user_id)
                   || (isset($nt_mgr[$away_id]) && $nt_mgr[$away_id] === $user_id);
} else {
    $is_participant = ($user_club_id === $home_id || $user_club_id === $away_id);
}
// Принадлежит ли зрителю конкретная сторона (для подсветки имени). Для ЧМ нельзя
// сравнивать $user_club_id с $home_id/$away_id — это id сборной, а не клуба.
$my_home_side = $is_nt ? (isset($nt_mgr[$home_id]) && $nt_mgr[$home_id] === $user_id)
                       : ($user_club_id === $home_id);
$my_away_side = $is_nt ? (isset($nt_mgr[$away_id]) && $nt_mgr[$away_id] === $user_id)
                       : ($user_club_id === $away_id);
// ИО (исполняющий обязанности): доступ к действиям матча как у участника.
require_once 'includes/io_helpers.php';
$io_side = pm5_io_covered_side($pdo, $user_id, $match_id);
$is_io = ($io_side !== null);
if ($is_io) {
    $is_participant = true;
    if (!$my_home_side && !$my_away_side) {
        $my_home_side = ($io_side === 'home');
        $my_away_side = ($io_side === 'away');
    }
}

$is_played = ($match['status'] === 'played');
$is_tech = in_array($match['status'], array('technical_home','technical_away','technical_both'));
$has_result = $is_played || $is_tech;

// ── Прикрепление/замена видеообзора участником БЕЗ оформления матча ──
// Отдельно от match_submit.php: меняет только ссылку своей стороны, не трогая
// статус, счёт и submitted_by. У каждой стороны (хозяева/гости) — своя ссылка,
// поэтому тренеры не затирают обзоры друг друга. Тренер правит только свою
// сторону; админ/модератор — любую. Доступно при любом статусе, кроме отменённого.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'set_video') {
    $side = (isset($_POST['video_side']) && $_POST['video_side'] === 'away') ? 'away' : 'home';
    $can_edit_side = $is_admin
        || ($side === 'home' && $my_home_side)
        || ($side === 'away' && $my_away_side);

    if ($can_edit_side && $match['status'] !== 'cancelled') {
        $col = ($side === 'away') ? 'video_url_away' : 'video_url_home';
        $vu = isset($_POST['video_url']) ? trim($_POST['video_url']) : '';
        if (!empty($_POST['remove_video']) || $vu === '') {
            $pdo->prepare("UPDATE matches SET {$col} = NULL WHERE id = ?")->execute(array($match_id));
            $_SESSION['flash_video'] = 'Видеообзор удалён.';
        } elseif (!filter_var($vu, FILTER_VALIDATE_URL)
                  || (strpos($vu, 'http://') !== 0 && strpos($vu, 'https://') !== 0)) {
            $_SESSION['flash_video_err'] = 'Некорректный URL: ссылка должна начинаться с http:// или https://';
        } else {
            $pdo->prepare("UPDATE matches SET {$col} = ? WHERE id = ?")->execute(array($vu, $match_id));
            $_SESSION['flash_video'] = 'Видеообзор сохранён.';
        }
    } else {
        $_SESSION['flash_video_err'] = 'Недостаточно прав для изменения видеообзора.';
    }
    header('Location: match.php?id=' . $match_id . '#media-edit');
    exit;
}

// ── 6.3.2 События ──
$events = array();
if ($has_result) {
    $ev_stmt = $pdo->prepare("
        SELECT me.*, p.name AS player_name, rp.name AS related_name
        FROM match_events me
        LEFT JOIN players p ON p.id = me.player_id
        LEFT JOIN players rp ON rp.id = me.related_player_id
        WHERE me.match_id = ?
        ORDER BY me.minute IS NULL, me.minute ASC, me.id ASC
    ");
    $ev_stmt->execute(array($match_id));
    $events = $ev_stmt->fetchAll();
}

// ── 6.3.3 Составы ──
$lineups = array('home' => array('starters' => array(), 'subs' => array()), 'away' => array('starters' => array(), 'subs' => array()));
if ($has_result) {
    $lu_stmt = $pdo->prepare("
        SELECT ml.*, p.name AS player_name, p.position
        FROM match_lineups ml
        JOIN players p ON p.id = ml.player_id
        WHERE ml.match_id = ?
        ORDER BY ml.is_starter DESC, p.position, p.name
    ");
    $lu_stmt->execute(array($match_id));
    while ($lu = $lu_stmt->fetch()) {
        $side = ($match_side_id($lu) === $home_id) ? 'home' : 'away';
        $cat = $lu['is_starter'] ? 'starters' : 'subs';
        $lineups[$side][$cat][] = $lu;
    }
}

// ── 6.3.4 Статистика ──
$stats = array('home' => null, 'away' => null);
if ($has_result) {
    $st_stmt = $pdo->prepare("SELECT * FROM match_stats WHERE match_id = ?");
    $st_stmt->execute(array($match_id));
    while ($s = $st_stmt->fetch()) {
        $side = ($match_side_id($s) === $home_id) ? 'home' : 'away';
        $stats[$side] = $s;
    }
}

// ── 6.3.5 Скриншоты ──
$screenshots = array();
if ($has_result) {
    $sc_stmt = $pdo->prepare("SELECT * FROM match_screenshots WHERE match_id = ? ORDER BY sort_order, id");
    $sc_stmt->execute(array($match_id));
    $screenshots = $sc_stmt->fetchAll();
}

// ── Лог редактирования ──
$edit_log = array();
try {
    $log_stmt = $pdo->prepare("
        SELECT mel.*, u.username FROM match_edit_log mel
        JOIN users u ON u.id = mel.user_id
        WHERE mel.match_id = ? ORDER BY mel.created_at DESC LIMIT 20
    ");
    $log_stmt->execute(array($match_id));
    $edit_log = $log_stmt->fetchAll();
} catch (Exception $e) {}

// ── Подготовка отображения ──
$STATUS_LABELS = array(
    'scheduled' => 'Запланирован',
    'played' => 'Сыгран',
    'technical_home' => 'Техн. победа хозяев',
    'technical_away' => 'Техн. победа гостей',
    'technical_both' => 'Обоюдный ТП',
    'cancelled' => 'Отменён',
);

$EVENT_ICONS = array(
    'goal' => '<i class="fas fa-futbol" style="color:var(--accent);"></i>',
    'own_goal' => '<i class="fas fa-futbol" style="color:var(--danger);"></i>',
    'assist' => '<i class="fas fa-hands-helping" style="color:var(--text-muted);"></i>',
    'yellow_card' => '<i class="fas fa-square" style="color:#ffd866;font-size:12px;"></i>',
    'red_card' => '<i class="fas fa-square" style="color:var(--danger);font-size:12px;"></i>',
    'second_yellow' => '<i class="fas fa-square" style="color:var(--danger);font-size:12px;"></i>',
    'substitution_in' => '<i class="fas fa-arrow-right" style="color:#7fffb0;font-size:12px;"></i>',
    'substitution_out' => '<i class="fas fa-arrow-left" style="color:var(--danger);font-size:12px;"></i>',
    'mvp' => '<i class="fas fa-star" style="color:var(--accent);"></i>',
    'injury_light' => '<span style="color:#ffd866;font-weight:900;font-size:14px;line-height:1;">✚</span>',
    'injury_heavy' => '<span style="color:#ff5c5c;font-weight:900;font-size:14px;line-height:1;">✚</span>',
);

$EVENT_LABELS = array(
    'goal' => 'Гол', 'own_goal' => 'Автогол', 'assist' => 'Ассист',
    'yellow_card' => 'ЖК', 'red_card' => 'КК', 'second_yellow' => '2-я ЖК',
    'substitution_in' => 'Замена (вход)', 'substitution_out' => 'Замена (выход)', 'mvp' => 'MVP',
    'injury_light' => 'Лёгкая травма', 'injury_heavy' => 'Тяжёлая травма',
);

// Уведомления о неявке
// Имя стороны — из таблицы участников матча (клубы или сборные)
$match_notif_stmt = $pdo->prepare("
    SELECT trn.reason, trn.created_at, e.name AS club_name
    FROM technical_result_notifications trn
    JOIN $pentity e ON e.id = trn.notifier_club_id
    WHERE trn.match_id = ?
    ORDER BY trn.created_at DESC
");
$match_notif_stmt->execute(array($match_id));
$match_notifs = $match_notif_stmt->fetchAll();

$submitted = isset($_GET['submitted']);

function mh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo mh($match['home_name']); ?> vs <?php echo mh($match['away_name']); ?> — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container mc-container--narrow">

<?php if ($submitted): ?>
<div class="notice notice-success"><i class="fas fa-check-circle"></i> Матч успешно оформлен!</div>
<?php endif; ?>

<?php if (!empty($_SESSION['flash_shot_errors'])): ?>
<div class="notice notice-warn" style="display:flex;align-items:flex-start;gap:10px;">
    <i class="fas fa-triangle-exclamation" style="margin-top:2px;"></i>
    <div>
        <strong>Часть скриншотов не загрузилась:</strong>
        <ul style="margin:6px 0 0;padding-left:18px;">
            <?php foreach ($_SESSION['flash_shot_errors'] as $se): ?>
            <li><?php echo mh($se); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
<?php unset($_SESSION['flash_shot_errors']); ?>
<?php endif; ?>

<!-- 6.3.1 Шапка: счёт -->
<div class="card score-header">
    <div class="score-comp">
        <?php $mtch_logo = pm5_competition_logo_url(isset($match['comp_logo']) ? $match['comp_logo'] : null, isset($match['template_logo']) ? $match['template_logo'] : null); ?>
        <?php if ($mtch_logo): ?><img src="<?php echo mh($mtch_logo); ?>" alt="" style="height:22px;width:auto;max-width:28px;object-fit:contain;vertical-align:middle;margin-right:6px;"><?php endif; ?>
        <a href="competition.php?id=<?php echo (int)$match['comp_id']; ?>"><?php echo mh($match['comp_name']); ?></a>
        — <?php echo mh($match['round_name'] ?: 'Тур ' . $match['round_number']); ?>
    </div>

    <div class="score-teams">
        <span class="team-name home <?php echo $my_home_side ? 'highlight-name' : ''; ?>">
            <?php if ($is_nt): ?>
                <a href="national_team.php?id=<?php echo $home_id; ?>"><?php echo mh($match['home_name']); ?><?php echo pm5_participant_logo_html($pdo, $ptype, $home_id, 32); ?></a>
            <?php else: ?>
                <a href="club.php?club_id=<?php echo $home_id; ?>"><?php echo mh($match['home_name']); ?><?php echo pm5_club_logo($home_id, 32); ?></a>
            <?php endif; ?>
        </span>
        <?php if ($has_result): ?>
        <span class="score-box score-box-glow <?php echo $is_tech ? 'tech' : ''; ?>">
            <?php echo intval($match['home_score']); ?> : <?php echo intval($match['away_score']); ?>
        </span>
        <?php else: ?>
        <span class="score-box">— : —</span>
        <?php endif; ?>
        <span class="team-name away <?php echo $my_away_side ? 'highlight-name' : ''; ?>">
            <?php if ($is_nt): ?>
                <a href="national_team.php?id=<?php echo $away_id; ?>"><?php echo pm5_participant_logo_html($pdo, $ptype, $away_id, 32); ?><?php echo mh($match['away_name']); ?></a>
            <?php else: ?>
                <a href="club.php?club_id=<?php echo $away_id; ?>"><?php echo pm5_club_logo($away_id, 32); ?><?php echo mh($match['away_name']); ?></a>
            <?php endif; ?>
        </span>
    </div>

    <?php if ($match['home_pen'] !== null): ?>
    <div class="score-pen">(пен. <?php echo intval($match['home_pen']); ?> : <?php echo intval($match['away_pen']); ?>)</div>
    <?php endif; ?>

    <?php if ($match['is_extra_time']): ?>
    <div style="font-size:12px;color:var(--text-muted);">Доп. время</div>
    <?php endif; ?>

    <div>
        <?php
        $status_class = 'status-scheduled';
        if ($is_played) $status_class = 'status-played';
        elseif ($is_tech) $status_class = 'status-tech';
        ?>
        <span class="score-status <?php echo $status_class; ?>">
            <?php echo mh(isset($STATUS_LABELS[$match['status']]) ? $STATUS_LABELS[$match['status']] : $match['status']); ?>
        </span>
    </div>

    <div class="score-meta">
        <?php if ($match['played_date']): ?>
            Сыгран: <?php echo mh(substr($match['played_date'], 0, 10)); ?>
        <?php elseif ($match['scheduled_date']): ?>
            Дата: <?php echo mh(substr($match['scheduled_date'], 0, 10)); ?>
        <?php endif; ?>
        <?php if ($match['deadline']): ?>
            · Дедлайн: <?php echo mh(substr($match['deadline'], 0, 16)); ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($match_notifs): ?>
<div class="notice notice-warn" style="display:flex;align-items:flex-start;gap:10px;">
    <i class="fas fa-triangle-exclamation" style="margin-top:2px;"></i>
    <div>
        <strong>Уведомления о неявке:</strong>
        <?php foreach ($match_notifs as $mn): ?>
        <div style="margin-top:4px;">
            <span style="font-weight:600;"><?php echo mh($mn['club_name']); ?></span>
            <span style="font-size:11px;opacity:0.7;font-family:var(--font-mono);"><?php echo mh(pm5_format_dt($mn['created_at'], 'd.m.Y H:i')); ?></span>
            <?php if ($mn['reason']): ?>
                <div style="font-size:13px;opacity:0.8;"><?php echo mh($mn['reason']); ?></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php
require_once 'includes/broadcast_helpers.php';
$bc = pm5_broadcast_for_match($pdo, $match_id);
if ($bc):
    $cq = $pdo->prepare("SELECT u.username FROM broadcast_commentators bcom JOIN users u ON u.id = bcom.user_id WHERE bcom.broadcast_id = ?");
    $cq->execute(array((int)$bc['id']));
    $cnames = $cq->fetchAll(PDO::FETCH_COLUMN);
?>
<div class="card" style="padding:14px 20px;">
    <h3 style="margin-top:0;"><i class="fas fa-video"></i> Онлайн-трансляция</h3>
    <?php echo pm5_broadcast_embed($bc['url'], $bc['platform']); ?>
    <?php if ($cnames): ?>
    <div style="margin-top:8px;font-size:13px;color:var(--text-muted);">Комментаторы: <?php echo htmlspecialchars(implode(', ', $cnames)); ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- 6.3.6 Действия -->
<div class="card" style="padding:14px 20px;">
    <div class="actions" style="justify-content:center;">
        <?php if ($match['status'] === 'scheduled' && $is_participant): ?>
        <a class="btn btn-primary" href="match_submit.php?id=<?php echo $match_id; ?>"><i class="fas fa-edit"></i> Оформить матч</a>
        <?php if (!$is_nt): ?>
        <a class="btn btn-danger" href="match_notify.php?id=<?php echo $match_id; ?>"><i class="fas fa-triangle-exclamation"></i> Проблемы с матчем</a>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        // Заменить ТП на счёт стороны могут только в течение суток после дедлайна тура.
        $tp_replay_open = (!empty($match['deadline']) && (strtotime($match['deadline']) + 86400) >= time());
        ?>
        <?php if ($is_tech && $is_participant && ($tp_replay_open || $is_admin)): ?>
        <a class="btn btn-primary" href="match_submit.php?id=<?php echo $match_id; ?>"><i class="fas fa-edit"></i> Оформить (заменить ТП)</a>
        <?php elseif ($is_tech && $is_participant): ?>
        <span class="muted" style="font-size:12px;align-self:center;">Срок замены ТП (сутки после дедлайна) истёк — обратитесь к администратору</span>
        <?php endif; ?>

        <?php
        // Автор оформления может править свой оформленный матч (не админ — у админа своя кнопка ниже)
        $is_submitter = ($match['submitted_by'] !== null && (int)$match['submitted_by'] === $user_id);
        ?>
        <?php if ($match['status'] === 'played' && ($is_submitter || $is_io) && !$is_admin): ?>
        <a class="btn btn-primary" href="match_submit.php?id=<?php echo $match_id; ?>"><i class="fas fa-pen"></i> Редактировать матч</a>
        <?php endif; ?>

        <?php if ($is_admin && $has_result): ?>
        <a class="btn" href="admin/match_edit.php?id=<?php echo $match_id; ?>"><i class="fas fa-pen"></i> Редактировать</a>
        <?php endif; ?>

        <a class="btn" href="competition.php?id=<?php echo (int)$match['comp_id']; ?>&tab=schedule#round-<?php echo (int)$match['round_id']; ?>"><i class="fas fa-arrow-left"></i> К туру</a>
    </div>
</div>

<!-- Видеообзор: у каждой стороны своя ссылка, прикрепляется без оформления матча -->
<?php if (($is_participant || $is_admin) && $match['status'] !== 'cancelled'): ?>
<div class="card" id="media-edit">
    <h3><i class="fas fa-video"></i> Видеообзор</h3>
    <?php if (!empty($_SESSION['flash_video'])): ?>
        <div class="notice notice-info"><?php echo mh($_SESSION['flash_video']); unset($_SESSION['flash_video']); ?></div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_video_err'])): ?>
        <div class="notice notice-error"><?php echo mh($_SESSION['flash_video_err']); unset($_SESSION['flash_video_err']); ?></div>
    <?php endif; ?>
    <?php
    // У каждой стороны своя ссылка. Тренер видит редактируемое поле только своей
    // команды; чужую ссылку — как ссылку для просмотра. Админ правит обе.
    $video_sides = array(
        'home' => array('label' => $match['home_name'], 'url' => (string)$match['video_url_home'], 'editable' => ($is_admin || $my_home_side)),
        'away' => array('label' => $match['away_name'], 'url' => (string)$match['video_url_away'], 'editable' => ($is_admin || $my_away_side)),
    );
    foreach ($video_sides as $sk => $sv):
    ?>
        <div style="margin-bottom:12px;">
            <div style="font-size:13px;color:var(--text-muted);margin-bottom:4px;"><?php echo mh($sv['label']); ?></div>
            <?php if ($sv['editable']): ?>
            <form method="post" action="match.php?id=<?php echo $match_id; ?>" class="actions" style="gap:8px;flex-wrap:wrap;align-items:center;">
                <input type="hidden" name="action" value="set_video">
                <input type="hidden" name="video_side" value="<?php echo $sk; ?>">
                <input type="url" name="video_url" placeholder="https://youtube.com/watch?v=..."
                       value="<?php echo mh($sv['url']); ?>" style="flex:1;min-width:240px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-link"></i> Сохранить</button>
                <?php if ($sv['url'] !== ''): ?>
                <button type="submit" name="remove_video" value="1" class="btn btn-danger"><i class="fas fa-trash"></i> Убрать</button>
                <?php endif; ?>
            </form>
            <?php elseif ($sv['url'] !== ''): ?>
            <a href="<?php echo mh($sv['url']); ?>" target="_blank" rel="noopener" style="color:var(--accent);font-weight:600;font-size:14px;">
                <i class="fas fa-video"></i> Смотреть обзор
            </a>
            <?php else: ?>
            <span style="font-size:13px;color:var(--text-muted);">— нет ссылки —</span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Можно прикрепить, не оформляя матч — на статус и счёт не влияет. Каждый тренер указывает ссылку своей команды.</div>
</div>
<?php endif; ?>

<?php if ($has_result && !$is_tech): ?>

<!-- 6.3.2 События -->
<?php
$display_events = array();
$mvp_home = null;
$mvp_away = null;
foreach ($events as $e) {
    if ($e['event_type'] === 'assist') continue;
    if ($e['event_type'] === 'mvp') {
        if ($match_side_id($e) === $home_id) $mvp_home = $e;
        else $mvp_away = $e;
        continue;
    }
    $display_events[] = $e;
}
// Собираем ассисты по матчу для привязки к голам
$assists_map = array();
foreach ($events as $e) {
    if ($e['event_type'] === 'assist') {
        // Ассист привязан по minute + сторона
        $key = intval($e['minute']) . '_' . $match_side_id($e);
        $assists_map[$key] = $e;
    }
}
?>
<?php if ($display_events): ?>
<div class="card">
    <h3><i class="fas fa-bolt"></i> События матча</h3>
    <div class="event-list">
    <?php foreach ($display_events as $e):
        $is_home_event = ($match_side_id($e) === $home_id);
        $icon = isset($EVENT_ICONS[$e['event_type']]) ? $EVENT_ICONS[$e['event_type']] : '';
        $min_text = ($e['minute'] !== null) ? $e['minute'] . "'" : '';
        if ($e['extra_minute'] !== null) $min_text .= '+' . $e['extra_minute'] . "'";

        // Для голов — ищем ассист
        $assist_text = '';
        if ($e['event_type'] === 'goal') {
            $akey = intval($e['minute']) . '_' . $match_side_id($e);
            if (isset($assists_map[$akey])) {
                $assist_text = ' <span class="event-type">(' . mh($assists_map[$akey]['player_name']) . ')</span>';
            }
        }
        if ($e['event_type'] === 'own_goal') {
            $icon .= ' <span class="event-type">авт.</span>';
        }

        $player_html = '<a href="player.php?id=' . intval($e['player_id']) . '" class="event-player">' . mh($e['player_name']) . '</a>';
    ?>
    <div class="event-row">
        <div class="event-home"><?php if ($is_home_event): ?><?php echo $icon; ?> <?php echo $player_html . $assist_text; ?><?php endif; ?></div>
        <div class="event-mid"><span class="event-minute"><?php echo mh($min_text); ?></span></div>
        <div class="event-away"><?php if (!$is_home_event): ?><?php echo $player_html . $assist_text; ?> <?php echo $icon; ?><?php endif; ?></div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php if ($mvp_home || $mvp_away): ?>
    <div class="mvp-row">
        <div class="mvp-side mvp-home"><?php if ($mvp_home): ?><i class="fas fa-star" style="color:var(--accent);"></i> <a href="player.php?id=<?php echo intval($mvp_home['player_id']); ?>"><?php echo mh($mvp_home['player_name']); ?></a><?php endif; ?></div>
        <div class="mvp-label">MVP</div>
        <div class="mvp-side mvp-away"><?php if ($mvp_away): ?><a href="player.php?id=<?php echo intval($mvp_away['player_id']); ?>"><?php echo mh($mvp_away['player_name']); ?></a> <i class="fas fa-star" style="color:var(--accent);"></i><?php endif; ?></div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- 6.3.3 Составы -->
<?php if ($lineups['home']['starters'] || $lineups['away']['starters']): ?>
<div class="card">
    <h3><i class="fas fa-users"></i> Составы</h3>
    <div class="lineup-cols">
        <?php foreach (array('home' => $match['home_name'], 'away' => $match['away_name']) as $side => $team_name): ?>
        <div class="lineup-col">
            <h4><?php echo mh($team_name); ?></h4>
            <?php foreach ($lineups[$side]['starters'] as $pl): ?>
            <div class="lineup-player">
                <span class="pos"><?php echo mh($pl['position_played'] ?: $pl['position']); ?></span>
                <a href="player.php?id=<?php echo (int)$pl['player_id']; ?>"><?php echo mh($pl['player_name']); ?></a>
            </div>
            <?php endforeach; ?>
            <?php if ($lineups[$side]['subs']): ?>
            <div class="lineup-sub-label">Запасные</div>
            <?php foreach ($lineups[$side]['subs'] as $pl): ?>
            <div class="lineup-player">
                <span class="pos"><?php echo mh($pl['position_played'] ?: $pl['position']); ?></span>
                <a href="player.php?id=<?php echo (int)$pl['player_id']; ?>"><?php echo mh($pl['player_name']); ?></a>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- 6.3.4 Статистика -->
<?php if ($stats['home'] || $stats['away']): ?>
<?php
$stat_fields = array(
    'possession' => 'Владение (%)',
    'shots' => 'Удары',
    'shots_on_target' => 'В створ',
    'corners' => 'Угловые',
    'fouls' => 'Фолы',
    'offsides' => 'Офсайды',
    'saves' => 'Сейвы',
);
?>
<div class="card">
    <h3><i class="fas fa-chart-bar"></i> Статистика</h3>
    <?php foreach ($stat_fields as $field => $label):
        $hv = ($stats['home'] && $stats['home'][$field] !== null) ? floatval($stats['home'][$field]) : 0;
        $av = ($stats['away'] && $stats['away'][$field] !== null) ? floatval($stats['away'][$field]) : 0;
        $total = $hv + $av;
        $hp = ($total > 0) ? round(100 * $hv / $total) : 50;
        if ($stats['home'] === null && $stats['away'] === null) continue;
        if ($stats['home'] && $stats['home'][$field] === null && $stats['away'] && $stats['away'][$field] === null) continue;
    ?>
    <div class="stat-row">
        <span class="val home"><?php echo intval($hv); ?></span>
        <div>
            <div style="text-align:center;font-size:11px;color:var(--text-muted);margin-bottom:2px;"><?php echo mh($label); ?></div>
            <div class="stat-bar">
                <div class="home-bar" style="width:<?php echo $hp; ?>%;"></div>
                <div class="away-bar" style="width:<?php echo 100 - $hp; ?>%;"></div>
            </div>
        </div>
        <span class="val away"><?php echo intval($av); ?></span>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- 6.3.5 Скриншоты и видео -->
<?php
// Ссылки на обзоры по сторонам. Для старых матчей без сторон — фолбэк на легаси video_url.
$video_links = array();
if (!empty($match['video_url_home'])) $video_links[] = array($match['home_name'], $match['video_url_home']);
if (!empty($match['video_url_away'])) $video_links[] = array($match['away_name'], $match['video_url_away']);
if (!$video_links && !empty($match['video_url'])) $video_links[] = array('', $match['video_url']);
?>
<?php if ($screenshots || $video_links): ?>
<div class="card">
    <h3><i class="fas fa-camera"></i> Медиа</h3>
    <?php if ($video_links): ?>
    <div style="margin-bottom:12px;display:flex;flex-direction:column;gap:6px;">
        <?php foreach ($video_links as $vl): ?>
        <a href="<?php echo mh($vl[1]); ?>" target="_blank" rel="noopener" style="color:var(--accent);font-weight:600;font-size:14px;">
            <i class="fas fa-video"></i> Видеообзор<?php echo $vl[0] !== '' ? ' — ' . mh($vl[0]) : ''; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($screenshots): ?>
    <div class="screenshots">
        <?php foreach ($screenshots as $idx => $sc): ?>
        <img src="<?php echo mh($sc['file_path']); ?>" alt="Скриншот" loading="lazy" onclick="openLightbox(<?php echo $idx; ?>)" data-full="<?php echo mh($sc['file_path']); ?>">
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php endif; /* has_result && !is_tech */ ?>

<?php if ($is_tech): ?>
<div class="card" style="text-align:center;color:var(--text-muted);">
    <i class="fas fa-gavel" style="font-size:24px;color:var(--danger);margin-bottom:8px;display:block;"></i>
    Матчу присвоен технический результат: <strong style="color:var(--text-main);"><?php echo mh($STATUS_LABELS[$match['status']]); ?></strong>
</div>
<?php endif; ?>

<!-- Примечания -->
<?php if ($match['notes']): ?>
<div class="card">
    <h3><i class="fas fa-sticky-note"></i> Примечания</h3>
    <div style="font-size:14px;color:var(--text-muted);white-space:pre-wrap;"><?php echo mh($match['notes']); ?></div>
</div>
<?php endif; ?>

<!-- Лог редактирования (admin) -->
<?php if ($is_admin && $edit_log): ?>
<div class="card">
    <h3><i class="fas fa-history"></i> Лог изменений</h3>
    <div class="edit-log">
    <?php foreach ($edit_log as $log): ?>
    <div class="log-entry">
        <span class="log-time"><?php echo mh(pm5_format_dt($log['created_at'], 'd.m.Y H:i')); ?></span>
        — <?php echo mh($log['username']); ?>: <?php echo mh($log['action_text']); ?>
    </div>
    <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div style="text-align:center;margin-top:10px;">
    <a href="competition.php?id=<?php echo (int)$match['comp_id']; ?>" style="color:var(--text-muted);font-size:13px;">← <?php echo mh($match['comp_name']); ?></a>
    &nbsp;·&nbsp;
    <a href="match_center.php" style="color:var(--text-muted);font-size:13px;">Матч-центр</a>
</div>

</div>
</div>

<?php if ($screenshots): ?>
<div class="mc-lightbox" id="mc-lightbox">
    <button class="mc-lightbox-close" onclick="closeLightbox()">&times;</button>
    <button class="mc-lightbox-nav mc-lightbox-prev" onclick="navLightbox(-1)">&#8249;</button>
    <img id="mc-lightbox-img" src="" alt="">
    <button class="mc-lightbox-nav mc-lightbox-next" onclick="navLightbox(1)">&#8250;</button>
    <div class="mc-lightbox-counter" id="mc-lightbox-counter"></div>
</div>
<script>
var lbImages = [];
var lbIndex = 0;
(function() {
    var imgs = document.querySelectorAll('.screenshots img');
    for (var i = 0; i < imgs.length; i++) {
        lbImages.push(imgs[i].getAttribute('data-full'));
    }
})();
function openLightbox(idx) {
    lbIndex = idx;
    var lb = document.getElementById('mc-lightbox');
    document.getElementById('mc-lightbox-img').src = lbImages[idx];
    document.getElementById('mc-lightbox-counter').textContent = (idx + 1) + ' / ' + lbImages.length;
    lb.classList.add('active');
    document.body.style.overflow = 'hidden';
}
function closeLightbox() {
    document.getElementById('mc-lightbox').classList.remove('active');
    document.body.style.overflow = '';
}
function navLightbox(dir) {
    lbIndex = (lbIndex + dir + lbImages.length) % lbImages.length;
    document.getElementById('mc-lightbox-img').src = lbImages[lbIndex];
    document.getElementById('mc-lightbox-counter').textContent = (lbIndex + 1) + ' / ' + lbImages.length;
}
document.getElementById('mc-lightbox').addEventListener('click', function(e) {
    if (e.target === this) closeLightbox();
});
document.addEventListener('keydown', function(e) {
    var lb = document.getElementById('mc-lightbox');
    if (!lb || !lb.classList.contains('active')) return;
    if (e.key === 'Escape') closeLightbox();
    else if (e.key === 'ArrowLeft') navLightbox(-1);
    else if (e.key === 'ArrowRight') navLightbox(1);
});
</script>
<?php endif; ?>

</body>
</html>
