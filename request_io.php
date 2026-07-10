<?php
/**
 * Запрос ИО тренером (самообслуживание).
 * Тренер создаёт запрос (открытый или адресный); подходящий тренер принимает —
 * io_assignments создаётся автоматически, без модератора. Логика — io_helpers.php.
 */
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/helpers.php';
require_once 'includes/match_helpers.php';
require_once 'includes/national_team_helpers.php'; // pm5_nt_logo_html для лого сборных в списке ИО
require_once 'includes/io_helpers.php';
require_once 'includes/notification_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$user_id   = (int)$_SESSION['user']['id'];
$season_id = pm5_io_active_season_id($pdo);
$is_admin  = isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin';

// ── POST ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($season_id <= 0) throw new Exception('Нет активного сезона.');

        if ($action === 'create') {
            $context  = isset($_POST['context']) ? $_POST['context'] : '';
            $duration = isset($_POST['duration_type']) ? $_POST['duration_type'] : '';
            $mode     = isset($_POST['mode']) ? $_POST['mode'] : 'open';
            $match_id = isset($_POST['match_id']) ? (int)$_POST['match_id'] : 0;
            $target   = ($mode === 'specific' && isset($_POST['target_substitute_id'])) ? (int)$_POST['target_substitute_id'] : 0;
            $comment  = isset($_POST['comment']) ? $_POST['comment'] : '';
            if ($mode === 'specific' && $target <= 0) throw new Exception('Выберите конкретного тренера.');
            pm5_io_create_request($pdo, $db, $user_id, $context, $season_id, $duration, $match_id, $target, $comment);
            $_SESSION['io_flash'] = 'Запрос создан.';
        } elseif ($action === 'admin_create') {
            // Админ запускает открытый поиск ИО за выбранный клуб или сборную
            // (от имени их тренера).
            if (!$is_admin) throw new Exception('Недостаточно прав.');
            $target = isset($_POST['admin_target']) ? (string)$_POST['admin_target'] : '';
            if (!preg_match('/^(club|nt):(\d+)$/', $target, $mt)) throw new Exception('Выберите клуб или сборную.');
            $t_type = $mt[1]; $t_id = (int)$mt[2];
            $context  = isset($_POST['context']) ? $_POST['context'] : '';
            $duration = isset($_POST['duration_type']) ? $_POST['duration_type'] : '';
            $comment  = isset($_POST['comment']) ? $_POST['comment'] : '';
            if ($t_type === 'club') {
                $mst = $pdo->prepare("SELECT id FROM users WHERE club_id = ? ORDER BY id LIMIT 1");
                $mst->execute(array($t_id));
                $manager_id = (int)$mst->fetchColumn();
                if ($manager_id > 0) {
                    // У клуба есть тренер — открытый поиск от его имени.
                    pm5_io_create_request($pdo, $db, $manager_id, $context, $season_id, $duration, 0, 0, $comment);
                    if ($db && function_exists('pm5_add_notification')) {
                        pm5_add_notification($db, $manager_id, 'io_request',
                            'Администратор запустил поиск ИО для вашего клуба (' . pm5_io_context_label($context) . ').',
                            'request_io.php');
                    }
                } else {
                    // Клуб БЕЗ тренера — открытый поиск по клубу; уведомляем всех подходящих.
                    pm5_io_create_club_request($pdo, $db, $t_id, $context, $season_id, $duration, 0, $user_id, $comment);
                }
                $_SESSION['io_flash'] = 'Поиск ИО запущен для клуба.';
            } else {
                $mst = $pdo->prepare("SELECT manager_id FROM national_teams WHERE id = ?");
                $mst->execute(array($t_id));
                $manager_id = (int)$mst->fetchColumn();
                if ($manager_id <= 0) throw new Exception('У этой сборной нет тренера.');
                $context = 'national_team'; // сборная — не доверяем клиенту
                pm5_io_create_request($pdo, $db, $manager_id, $context, $season_id, $duration, 0, 0, $comment);
                if ($db && function_exists('pm5_add_notification')) {
                    pm5_add_notification($db, $manager_id, 'io_request',
                        'Администратор запустил поиск ИО для вашей сборной (' . pm5_io_context_label($context) . ').',
                        'request_io.php');
                }
                $_SESSION['io_flash'] = 'Поиск ИО запущен для сборной.';
            }
        } elseif ($action === 'cancel') {
            pm5_io_cancel_request($pdo, (int)$_POST['request_id'], $user_id);
            $_SESSION['io_flash'] = 'Запрос отменён.';
        } elseif ($action === 'accept') {
            pm5_io_accept_request($pdo, $db, (int)$_POST['request_id'], $user_id);
            $_SESSION['io_flash'] = 'Вы стали ИО по этому запросу.';
        } elseif ($action === 'decline') {
            pm5_io_decline_request($pdo, $db, (int)$_POST['request_id'], $user_id);
            $_SESSION['io_flash'] = 'Запрос отклонён.';
        } elseif ($action === 'revoke') {
            // Отмена действующего ИО — только админ/модератор.
            $role = isset($_SESSION['user']['role']) ? $_SESSION['user']['role'] : '';
            if (!in_array($role, array('admin', 'moderator'), true)) throw new Exception('Недостаточно прав.');
            $aid = (int)$_POST['assignment_id'];
            $upd = $pdo->prepare("UPDATE io_assignments SET revoked_at = NOW(), revoked_by = ? WHERE id = ? AND revoked_at IS NULL");
            $upd->execute(array($user_id, $aid));
            $_SESSION['io_flash'] = $upd->rowCount() > 0 ? 'Назначение ИО отменено.' : 'Назначение не найдено или уже отменено.';
        }
        header('Location: request_io.php' . (isset($_POST['ctx']) && $_POST['ctx'] !== '' ? ('?ctx=' . urlencode($_POST['ctx'])) : ''));
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$flash = '';
if (isset($_SESSION['io_flash'])) { $flash = $_SESSION['io_flash']; unset($_SESSION['io_flash']); }
$error = isset($error) ? $error : '';

$my_contexts = ($season_id > 0) ? pm5_io_request_contexts($pdo, $user_id, $season_id) : array();
$sel_ctx = isset($_GET['ctx']) ? $_GET['ctx'] : (count($my_contexts) ? $my_contexts[0] : '');
if (!in_array($sel_ctx, $my_contexts, true)) $sel_ctx = count($my_contexts) ? $my_contexts[0] : '';

$candidates = ($sel_ctx !== '') ? pm5_io_eligible_candidates($pdo, $sel_ctx, $user_id, $season_id) : array();
$req_matches = ($sel_ctx !== '') ? pm5_io_requester_matches($pdo, $sel_ctx, $user_id, $season_id) : array();

$my_requests = pm5_io_my_requests($pdo, $user_id);
$available   = pm5_io_open_requests_for_user($pdo, $user_id);
foreach ($available as $i => $r) { $available[$i] = pm5_io_enrich_request($pdo, $r); }
$active_io   = pm5_io_active_assignments_list($pdo);

// ── Данные для админ-формы (только для админа) ────────────────────────────
$admin_clubs = array();        // [ {club_id, club_name, manager_id, manager_name}, ... ]
$admin_clubs_no_mgr = array(); // клубы без тренера [ {club_id, club_name, league_id}, ... ]
$admin_nts   = array();        // [ {nt_id, nt_name, manager_id, manager_name}, ... ]
$admin_target_ctx = array();   // 'club:<id>' / 'nt:<id>' => ['championship', ...] (контексты в сезоне)
if ($is_admin && $season_id > 0) {
    $admin_clubs = pm5_io_clubs_with_managers($pdo);
    foreach ($admin_clubs as $c) {
        $mid = (int)$c['manager_id'];
        $ctxs = array();
        if (pm5_io_target_competition($pdo, 'championship', $mid, $season_id) > 0) $ctxs[] = 'championship';
        if (pm5_io_target_competition($pdo, 'ec', $mid, $season_id) > 0) $ctxs[] = 'ec';
        $admin_target_ctx['club:' . (int)$c['club_id']] = $ctxs;
    }
    // Клубы БЕЗ тренера — контексты считаем напрямую по клубу.
    $admin_clubs_no_mgr = pm5_io_clubs_without_managers($pdo);
    foreach ($admin_clubs_no_mgr as $c) {
        $cid = (int)$c['club_id'];
        $ctxs = array();
        if (pm5_io_target_competition($pdo, 'championship', 0, $season_id, $cid) > 0) $ctxs[] = 'championship';
        if (pm5_io_target_competition($pdo, 'ec', 0, $season_id, $cid) > 0) $ctxs[] = 'ec';
        $admin_target_ctx['club:' . $cid] = $ctxs;
    }
    // Сборные: контекст всегда national_team (отдельно от клубных контекстов их тренера).
    $admin_nts = pm5_io_national_teams_with_managers($pdo);
    foreach ($admin_nts as $n) {
        $admin_target_ctx['nt:' . (int)$n['nt_id']] = array('national_team');
    }
}

function rio_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$status_labels = array('open' => 'Открыт', 'fulfilled' => 'Закрыт (ИО назначен)', 'cancelled' => 'Отменён', 'declined' => 'Отклонён', 'expired' => 'Истёк');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Запрос ИО — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
.rio-field { margin-bottom:12px; }
.rio-field label { display:block; font-size:12px; color:var(--text-muted); margin-bottom:5px; text-transform:uppercase; letter-spacing:.04em; }
.rio-field select, .rio-field input[type=text], .rio-field textarea {
    width:100%; max-width:480px; background:rgba(5,6,10,.6); border:1px solid rgba(255,255,255,.1);
    border-radius:8px; color:var(--text-main); font-family:inherit; font-size:13px; padding:9px 12px;
}
.rio-ctx-tabs { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px; }
.rio-ctx-tabs a { padding:6px 13px; border-radius:999px; border:1px solid rgba(255,255,255,.1);
    color:var(--text-muted); font-size:13px; text-decoration:none; }
.rio-ctx-tabs a.active { background:rgba(181,255,59,.16); border-color:rgba(181,255,59,.4); color:var(--accent); }
.rio-row { padding:11px 0; border-bottom:1px solid rgba(255,255,255,.06); display:flex; flex-wrap:wrap; gap:8px 14px; align-items:center; }
.rio-row:last-child { border-bottom:none; }
.rio-badge { font-size:11px; padding:2px 9px; border-radius:999px; background:rgba(124,182,255,.16); border:1px solid rgba(124,182,255,.3); color:#9fc2ff; }
.rio-badge.open { background:rgba(181,255,59,.12); border-color:rgba(181,255,59,.35); color:var(--accent); }
.rio-muted { color:var(--text-muted); font-size:12px; }
.rio-btn-revoke { margin-left:auto; padding:6px 13px; font-size:12px; font-weight:600; cursor:pointer; border-radius:8px; border:1px solid rgba(255,92,92,.3); background:rgba(255,92,92,.08); color:#ff9a9a; transition:all .2s; }
.rio-btn-revoke:hover { background:rgba(255,92,92,.16); border-color:rgba(255,92,92,.55); }
.rio-radio { display:inline-flex; align-items:center; gap:6px; margin-right:16px; font-size:13px; color:var(--text-main); }
.rio-matches { list-style:none; margin:6px 0 0; padding:0; display:flex; flex-direction:column; gap:4px; max-width:480px; }
.rio-matches li { font-size:13px; color:var(--text-main); padding:6px 9px; border:1px solid rgba(255,255,255,.07); border-radius:8px; background:rgba(255,255,255,.03); }
.rio-admin { border:1px solid rgba(255,184,77,.3); background:rgba(255,184,77,.05); }
.rio-admin h2 { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.rio-admin-tag { font-size:11px; font-weight:500; padding:2px 9px; border-radius:999px; background:rgba(255,184,77,.16); border:1px solid rgba(255,184,77,.35); color:#ffd089; text-transform:uppercase; letter-spacing:.04em; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container mc-container--mid">

<h1><i class="fas fa-user-clock" style="color:var(--accent);"></i> Замены (ИО)</h1>
<div class="subtitle">Запросить исполняющего обязанности или закрыть чужой запрос</div>

<?php if ($flash): ?><div class="notice notice-success"><?php echo rio_h($flash); ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo rio_h($error); ?></div><?php endif; ?>
<?php if ($season_id <= 0): ?><div class="notice notice-error">Нет активного сезона.</div><?php endif; ?>

<!-- ── Админ: запустить поиск ИО за клуб ── -->
<?php if ($is_admin && $season_id > 0): ?>
<div class="card rio-admin">
    <h2><i class="fas fa-user-shield" style="color:#ffd089;"></i> Запустить поиск ИО за клуб или сборную <span class="rio-admin-tag">только админ</span></h2>
    <div class="rio-muted" style="margin-bottom:12px;">
        Создаёт <strong>открытый</strong> запрос от имени тренера выбранного клуба или сборной — подходящие тренеры увидят его и смогут стать ИО. Тренер получит уведомление. Для клуба <strong>без тренера</strong> запрос открывается на сам клуб, а уведомление получают все подходящие кандидаты (тренеры из других лиг).
    </div>
    <?php if (!$admin_clubs && !$admin_clubs_no_mgr && !$admin_nts): ?>
    <div class="rio-muted">Нет клубов или сборных для запуска поиска.</div>
    <?php else: ?>
    <form method="post">
        <input type="hidden" name="action" value="admin_create">
        <div class="rio-field">
            <label>Клуб или сборная</label>
            <select name="admin_target" id="rio-admin-target" onchange="rioAdminCtx()" required>
                <option value="">— выберите клуб или сборную —</option>
                <?php if ($admin_clubs): ?>
                <optgroup label="Клубы">
                    <?php foreach ($admin_clubs as $c): ?>
                    <option value="club:<?php echo (int)$c['club_id']; ?>"><?php echo rio_h($c['club_name']); ?> — <?php echo rio_h($c['manager_name']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
                <?php if ($admin_clubs_no_mgr): ?>
                <optgroup label="Клубы без тренера">
                    <?php foreach ($admin_clubs_no_mgr as $c): ?>
                    <option value="club:<?php echo (int)$c['club_id']; ?>"><?php echo rio_h($c['club_name']); ?> — без тренера</option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
                <?php if ($admin_nts): ?>
                <optgroup label="Сборные">
                    <?php foreach ($admin_nts as $n): ?>
                    <option value="nt:<?php echo (int)$n['nt_id']; ?>"><?php echo rio_h($n['nt_name']); ?> — <?php echo rio_h($n['manager_name']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
            </select>
        </div>
        <div class="rio-field">
            <label>Контекст</label>
            <select name="context" id="rio-admin-ctx" required>
                <option value="">— сначала выберите команду —</option>
            </select>
            <div class="rio-muted" id="rio-admin-ctx-empty" style="display:none;">У этой команды нет соревнований в текущем сезоне.</div>
        </div>
        <div class="rio-field">
            <label>Срок замены</label>
            <select name="duration_type">
                <option value="week">1 неделя</option>
                <option value="2weeks">2 недели</option>
                <option value="3weeks">3 недели</option>
                <option value="first_leg">1-й круг</option>
                <option value="second_leg">2-й круг</option>
                <option value="season">Весь сезон</option>
            </select>
        </div>
        <div class="rio-field">
            <label>Комментарий (необязательно)</label>
            <input type="text" name="comment" maxlength="500" placeholder="Напр.: тренер не выходит на связь">
        </div>
        <button class="btn btn-primary" type="submit"><i class="fas fa-magnifying-glass"></i> Запустить поиск ИО</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ── Доступные запросы (которые я могу закрыть) ── -->
<div class="card">
    <h2>Запросы, которые вы можете закрыть<?php echo $available ? ' (' . count($available) . ')' : ''; ?></h2>
    <?php if (!$available): ?>
    <div class="rio-muted">Сейчас нет подходящих вам запросов на замену.</div>
    <?php else: foreach ($available as $r):
        $a_link = ($r['entity_type'] === 'national_team') ? ('national_team.php?id=' . (int)$r['entity_id']) : ('club.php?club_id=' . (int)$r['entity_id']);
        $a_logo = (int)$r['entity_id'] > 0 ? pm5_participant_logo_html($pdo, $r['entity_type'], (int)$r['entity_id'], 16) : '';
    ?>
    <div class="rio-row">
        <div style="flex:1 1 320px;">
            <strong><?php echo rio_h($r['requester_name']); ?></strong>
            <span class="rio-badge"><?php echo rio_h(pm5_io_context_label($r['context'])); ?></span>
            <span class="rio-badge"><?php echo rio_h(pm5_io_assignment_term_text($r)); ?></span>
            <?php if ($r['target_substitute_user_id']): ?><span class="rio-badge" style="background:rgba(255,184,77,.14);border-color:rgba(255,184,77,.35);color:#ffd089;">лично вам</span><?php endif; ?>
            <?php if ($r['entity_name'] !== ''): ?>
            <div class="rio-muted" style="margin-top:5px;">
                Команда:
                <?php if ((int)$r['entity_id'] > 0): ?>
                <a href="<?php echo rio_h($a_link); ?>" style="display:inline-flex;align-items:center;gap:5px;color:var(--text-main);"><?php echo $a_logo; ?><strong><?php echo rio_h($r['entity_name']); ?></strong></a>
                <?php else: ?><strong><?php echo rio_h($r['entity_name']); ?></strong><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($r['matches'])): ?>
            <ul class="rio-matches">
                <?php foreach ($r['matches'] as $m): ?>
                <li><?php echo rio_h($m['home_name']); ?> — <?php echo rio_h($m['away_name']); ?><?php
                    if (!empty($m['scheduled_date']) && function_exists('pm5_format_dt')): ?> <span class="rio-muted"><?php echo rio_h(pm5_format_dt($m['scheduled_date'], 'd.m H:i')); ?></span><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($r['comment']): ?><div class="rio-muted" style="margin-top:5px;">«<?php echo rio_h($r['comment']); ?>»</div><?php endif; ?>
        </div>
        <div style="display:flex;gap:6px;align-self:flex-start;">
            <form method="post" style="margin:0;">
                <input type="hidden" name="action" value="accept">
                <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                <button class="btn btn-primary" type="submit">Стать ИО</button>
            </form>
            <?php if ($r['target_substitute_user_id']): ?>
            <form method="post" style="margin:0;" onsubmit="return confirm('Отклонить запрос?');">
                <input type="hidden" name="action" value="decline">
                <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                <button class="btn" type="submit">Отклонить</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; endif; ?>
</div>

<!-- ── Действующие ИО ── -->
<div class="card">
    <h2><i class="fas fa-people-arrows"></i> Действующие ИО<?php echo $active_io ? ' (' . count($active_io) . ')' : ''; ?></h2>
    <?php if (!$active_io): ?>
    <div class="rio-muted">Сейчас нет действующих замен.</div>
    <?php else: foreach ($active_io as $a):
        $ent_link = ($a['entity_type'] === 'national_team')
            ? ('national_team.php?id=' . (int)$a['entity_id'])
            : ('club.php?club_id=' . (int)$a['entity_id']);
        $ent_logo = (int)$a['entity_id'] > 0 ? pm5_participant_logo_html($pdo, $a['entity_type'], (int)$a['entity_id'], 18) : '';
    ?>
    <div class="rio-row">
        <div style="flex:1 1 240px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <?php if ((int)$a['sub_club_id'] > 0): ?>
                <a href="club.php?club_id=<?php echo (int)$a['sub_club_id']; ?>"><strong><?php echo rio_h($a['sub_name']); ?></strong></a>
            <?php else: ?>
                <strong><?php echo rio_h($a['sub_name']); ?></strong>
            <?php endif; ?>
            <span class="rio-muted">заменяет</span>
            <?php if ((int)$a['entity_id'] > 0 && $a['entity_name'] !== ''): ?>
                <a href="<?php echo rio_h($ent_link); ?>" style="display:inline-flex;align-items:center;gap:5px;"><?php echo $ent_logo; ?><strong><?php echo rio_h($a['entity_name']); ?></strong></a>
            <?php else: ?>
                <strong><?php echo rio_h($a['target_name']); ?></strong>
            <?php endif; ?>
            <span class="rio-badge"><?php echo rio_h(pm5_io_context_label($a['context'])); ?></span>
        </div>
        <div class="rio-muted"><?php echo rio_h(pm5_io_assignment_term_text($a)); ?></div>
        <?php
        $rio_role = isset($_SESSION['user']['role']) ? $_SESSION['user']['role'] : '';
        if (in_array($rio_role, array('admin', 'moderator'), true)):
        ?>
        <form method="post" onsubmit="return confirm('Отменить это назначение ИО?');" style="margin:0;">
            <input type="hidden" name="action" value="revoke">
            <input type="hidden" name="assignment_id" value="<?php echo (int)$a['id']; ?>">
            <button type="submit" class="rio-btn-revoke">Отменить</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; endif; ?>
</div>

<!-- ── Запросить ИО себе ── -->
<?php if ($my_contexts): ?>
<div class="card">
    <h2><i class="fas fa-user-plus"></i> Запросить замену себе</h2>
    <div class="rio-ctx-tabs">
        <?php foreach ($my_contexts as $c): ?>
        <a href="request_io.php?ctx=<?php echo rio_h($c); ?>" class="<?php echo $sel_ctx === $c ? 'active' : ''; ?>"><?php echo rio_h(pm5_io_context_label($c)); ?></a>
        <?php endforeach; ?>
    </div>
    <form method="post">
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="context" value="<?php echo rio_h($sel_ctx); ?>">
        <input type="hidden" name="ctx" value="<?php echo rio_h($sel_ctx); ?>">

        <div class="rio-field">
            <label>Срок замены</label>
            <select name="duration_type" id="rio-duration" onchange="rioToggleMatch()">
                <option value="week">1 неделя</option>
                <option value="2weeks">2 недели</option>
                <option value="3weeks">3 недели</option>
                <option value="first_leg">1-й круг</option>
                <option value="second_leg">2-й круг</option>
                <option value="season">Весь сезон</option>
                <?php if ($req_matches): ?><option value="match">Один конкретный матч</option><?php endif; ?>
            </select>
        </div>

        <?php if ($req_matches): ?>
        <div class="rio-field" id="rio-match-field" style="display:none;">
            <label>Матч</label>
            <select name="match_id">
                <option value="">— выберите матч —</option>
                <?php foreach ($req_matches as $m): ?>
                <option value="<?php echo (int)$m['id']; ?>"><?php echo rio_h($m['home_name']); ?> — <?php echo rio_h($m['away_name']); ?><?php echo $m['scheduled_date'] ? ' · ' . rio_h(substr($m['scheduled_date'], 0, 10)) : ''; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>

        <div class="rio-field">
            <label>Кому адресовать</label>
            <span class="rio-radio"><input type="radio" name="mode" value="open" checked onchange="rioToggleTarget()"> Открытый (любой подходящий тренер)</span>
            <span class="rio-radio"><input type="radio" name="mode" value="specific" onchange="rioToggleTarget()"> Конкретному тренеру</span>
        </div>

        <div class="rio-field" id="rio-target-field" style="display:none;">
            <label>Тренер-кандидат (только подходящие по правилам)</label>
            <select name="target_substitute_id">
                <option value="">— выберите тренера —</option>
                <?php foreach ($candidates as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>"><?php echo rio_h($c['username']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$candidates): ?><div class="rio-muted">Подходящих кандидатов нет.</div><?php endif; ?>
        </div>

        <div class="rio-field">
            <label>Комментарий (необязательно)</label>
            <input type="text" name="comment" maxlength="500" placeholder="Напр.: уезжаю на неделю">
        </div>

        <button class="btn btn-primary" type="submit"><i class="fas fa-paper-plane"></i> Создать запрос</button>
    </form>
    <div class="rio-muted" style="margin-top:8px;">
        Правило для контекста «<?php echo rio_h(pm5_io_context_label($sel_ctx)); ?>»:
        <?php
        if ($sel_ctx === 'championship') echo 'заменить может тренер из другого чемпионата.';
        elseif ($sel_ctx === 'ec') echo 'тренер той же лиги, играющий в ЛЕ или вне ЕК (не из ЛЧ).';
        else echo 'тренер, у которого нет сборной.';
        ?>
    </div>
</div>
<?php endif; ?>

<!-- ── Мои запросы ── -->
<div class="card">
    <h2><i class="fas fa-list"></i> Мои запросы</h2>
    <?php if (!$my_requests): ?>
    <div class="rio-muted">Вы ещё не создавали запросов.</div>
    <?php else: foreach ($my_requests as $r): ?>
    <div class="rio-row">
        <div style="flex:1 1 240px;">
            <span class="rio-badge <?php echo $r['status'] === 'open' ? 'open' : ''; ?>"><?php echo rio_h(isset($status_labels[$r['status']]) ? $status_labels[$r['status']] : $r['status']); ?></span>
            <span class="rio-badge"><?php echo rio_h(pm5_io_context_label($r['context'])); ?></span>
            <span class="rio-badge"><?php echo rio_h(pm5_io_duration_label($r['duration_type'])); ?></span>
            <?php if ($r['target_name']): ?><span class="rio-muted">→ <?php echo rio_h($r['target_name']); ?></span><?php endif; ?>
            <?php if ($r['status'] === 'fulfilled' && $r['fulfilled_name']): ?><span class="rio-muted">ИО: <strong><?php echo rio_h($r['fulfilled_name']); ?></strong></span><?php endif; ?>
            <?php if ($r['comment']): ?><div class="rio-muted">«<?php echo rio_h($r['comment']); ?>»</div><?php endif; ?>
        </div>
        <?php if ($r['status'] === 'open'): ?>
        <form method="post" style="margin:0;" onsubmit="return confirm('Отменить запрос?');">
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
            <button class="btn" type="submit">Отменить</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; endif; ?>
</div>

</div>
</div>
<script>
function rioToggleMatch() {
    var d = document.getElementById('rio-duration');
    var f = document.getElementById('rio-match-field');
    if (f) f.style.display = (d && d.value === 'match') ? '' : 'none';
}
function rioToggleTarget() {
    var spec = document.querySelector('input[name="mode"][value="specific"]');
    var f = document.getElementById('rio-target-field');
    if (f) f.style.display = (spec && spec.checked) ? '' : 'none';
}
rioToggleMatch(); rioToggleTarget();

// Админ-форма: контексты, доступные выбранной команде (клуб/сборная) в сезоне.
// Без JSON_FORCE_OBJECT: ключи строковые (club:/nt:) → верхний уровень и так
// объект, а вложенные массивы контекстов остаются массивами (нужен .length в JS).
var rioAdminTargetCtx = <?php echo json_encode($admin_target_ctx ? $admin_target_ctx : new stdClass()); ?>;
var rioAdminCtxLabels = {championship: 'Чемпионат', ec: 'Еврокубки (ЕК)', national_team: 'Сборная'};
function rioAdminCtx() {
    var club = document.getElementById('rio-admin-target');
    var sel  = document.getElementById('rio-admin-ctx');
    var empty = document.getElementById('rio-admin-ctx-empty');
    if (!club || !sel) return;
    var ctxs = rioAdminTargetCtx[club.value] || [];
    sel.innerHTML = '';
    if (!club.value) {
        sel.innerHTML = '<option value="">— сначала выберите команду —</option>';
        if (empty) empty.style.display = 'none';
        return;
    }
    if (!ctxs.length) {
        sel.innerHTML = '<option value="">—</option>';
        if (empty) empty.style.display = '';
        return;
    }
    if (empty) empty.style.display = 'none';
    for (var i = 0; i < ctxs.length; i++) {
        var o = document.createElement('option');
        o.value = ctxs[i];
        o.textContent = rioAdminCtxLabels[ctxs[i]] || ctxs[i];
        sel.appendChild(o);
    }
}
rioAdminCtx();
</script>
</body>
</html>
