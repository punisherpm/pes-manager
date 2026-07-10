<?php
/**
 * Матч-центр — главная страница (хаб) (6.1)
 */
require_once 'includes/auth.php';
require_once 'includes/helpers.php';
require_once 'includes/match_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$user_club_id = intval($_SESSION['user']['club_id']);
// Сборные, которыми управляет зритель (для подсветки «моя игра» в NT-матчах:
// нельзя сравнивать club_id зрителя с id сборной — разные пространства id).
$user_id = intval($_SESSION['user']['id']);
$my_nt_ids = array();
if ($user_id > 0) {
    $mnt = $pdo->prepare("SELECT id FROM national_teams WHERE manager_id = ?");
    $mnt->execute(array($user_id));
    foreach ($mnt->fetchAll(PDO::FETCH_COLUMN) as $nid) $my_nt_ids[(int)$nid] = true;
}
// Клубы/сборные, за которые зритель сейчас ИО (исполняющий обязанности).
require_once 'includes/io_helpers.php';
$io_cov = pm5_io_covered_entities($pdo, $user_id);
$my_club_ids = array();
if ($user_club_id > 0) $my_club_ids[$user_club_id] = true;
foreach ($io_cov['club_ids'] as $cid => $_v) $my_club_ids[(int)$cid] = true;
foreach ($io_cov['nt_ids'] as $nid => $_v) $my_nt_ids[(int)$nid] = true;

// Принадлежит ли сторона матча зрителю (свой клуб/сборная или клуб/сборная под ИО).
$mc_is_my_side = function($m, $side_id) use ($my_club_ids, $my_nt_ids) {
    if ($m['participant_type'] === 'national_team') return isset($my_nt_ids[(int)$side_id]);
    return isset($my_club_ids[(int)$side_id]);
};
$mc_opens_sel = pm5_has_column($pdo, 'competition_rounds', 'opens_at') ? 'cr.opens_at' : 'NULL AS opens_at';

// 6.1.1 — Активные соревнования текущего сезона
$comps = $pdo->query("
    SELECT c.id, c.name, c.slug, c.type, c.status, c.logo AS comp_logo, t.logo AS template_logo, s.name AS season_name,
           (SELECT COUNT(*) FROM competition_participants p WHERE p.competition_id = c.id) AS teams,
           (SELECT COUNT(*) FROM matches m WHERE m.competition_id = c.id AND m.status IN ('played','technical_home','technical_away','technical_both')) AS played,
           (SELECT COUNT(*) FROM matches m WHERE m.competition_id = c.id) AS total
    FROM competitions c
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    LEFT JOIN competition_templates t ON t.id = c.template_id
    WHERE c.status IN ('active','finished')
    ORDER BY c.status = 'active' DESC, c.created_at DESC
")->fetchAll();

// 6.1.2 / 6.1.3 — Ближайшие матчи и последние результаты.
// Тянем по каждому соревнованию отдельно с небольшим лимитом, иначе крупная
// лига (сотни матчей) забивает общий LIMIT и другие турниры не попадают в выборку.
$MC_PER_COMP = 20; // сколько матчей максимум брать с одного соревнования
$comp_ids = array();
foreach ($comps as $c) $comp_ids[] = (int)$c['id'];

$upcoming = array();
$recent = array();
if ($comp_ids) {
    $up_stmt = $pdo->prepare("
        SELECT m.id, m.scheduled_date, m.status,
               COALESCE(hc.name, hn.name) AS home_name, COALESCE(m.home_club_id, m.home_national_team_id) AS home_id,
               COALESCE(ac.name, an.name) AS away_name, COALESCE(m.away_club_id, m.away_national_team_id) AS away_id,
               c.participant_type,
               c.id AS comp_id, c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo,
               cr.name AS round_name, cr.round_number, cr.deadline, $mc_opens_sel
        FROM matches m
        LEFT JOIN clubs hc ON hc.id = m.home_club_id
        LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
        LEFT JOIN clubs ac ON ac.id = m.away_club_id
        LEFT JOIN national_teams an ON an.id = m.away_national_team_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE m.status = 'scheduled' AND m.competition_id = ?
        ORDER BY m.scheduled_date IS NULL, m.scheduled_date ASC, m.id ASC
        LIMIT $MC_PER_COMP
    ");
    $rec_stmt = $pdo->prepare("
        SELECT m.id, m.home_score, m.away_score, m.home_pen, m.away_pen, m.status, m.played_date,
               COALESCE(hc.name, hn.name) AS home_name, COALESCE(m.home_club_id, m.home_national_team_id) AS home_id,
               COALESCE(ac.name, an.name) AS away_name, COALESCE(m.away_club_id, m.away_national_team_id) AS away_id,
               c.participant_type,
               c.id AS comp_id, c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo,
               cr.name AS round_name, cr.round_number, cr.deadline, $mc_opens_sel
        FROM matches m
        LEFT JOIN clubs hc ON hc.id = m.home_club_id
        LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
        LEFT JOIN clubs ac ON ac.id = m.away_club_id
        LEFT JOIN national_teams an ON an.id = m.away_national_team_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE m.status IN ('played','technical_home','technical_away','technical_both') AND m.competition_id = ?
        ORDER BY m.played_date DESC, m.id DESC
        LIMIT $MC_PER_COMP
    ");
    foreach ($comp_ids as $cid) {
        $up_stmt->execute(array($cid));
        foreach ($up_stmt->fetchAll() as $r) $upcoming[] = $r;
        $rec_stmt->execute(array($cid));
        foreach ($rec_stmt->fetchAll() as $r) $recent[] = $r;
    }
    // Глобальная сортировка после сбора по турнирам
    usort($upcoming, function($a, $b) {
        $an = ($a['scheduled_date'] === null || $a['scheduled_date'] === ''); $bn = ($b['scheduled_date'] === null || $b['scheduled_date'] === '');
        if ($an !== $bn) return $an ? 1 : -1;
        if (!$an && $a['scheduled_date'] !== $b['scheduled_date']) return strcmp($a['scheduled_date'], $b['scheduled_date']);
        return (int)$a['id'] - (int)$b['id'];
    });
    usort($recent, function($a, $b) {
        if ($a['played_date'] !== $b['played_date']) return strcmp((string)$b['played_date'], (string)$a['played_date']);
        return (int)$b['id'] - (int)$a['id'];
    });
}

// Уведомления о неявке для ближайших и недавних матчей
$mc_match_ids = array();
foreach ($upcoming as $m) $mc_match_ids[] = (int)$m['id'];
foreach ($recent as $m) $mc_match_ids[] = (int)$m['id'];
$mc_notifs = array();
if ($mc_match_ids) {
    $ph = implode(',', array_fill(0, count($mc_match_ids), '?'));
    // Сторона уведомления — клуб или сборная (ЧМ); выбираем имя из нужной
    // таблицы по participant_type (условные LEFT JOIN — защита от коллизии ID).
    $ns = $pdo->prepare("
        SELECT trn.match_id, trn.reason, trn.created_at,
               CASE WHEN c.participant_type = 'national_team' THEN nt.name ELSE cl.name END AS club_name
        FROM technical_result_notifications trn
        JOIN matches m ON m.id = trn.match_id
        JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN clubs cl         ON cl.id = trn.notifier_club_id AND c.participant_type <> 'national_team'
        LEFT JOIN national_teams nt ON nt.id = trn.notifier_club_id AND c.participant_type = 'national_team'
        WHERE trn.match_id IN ($ph)
        ORDER BY trn.created_at DESC
    ");
    $ns->execute($mc_match_ids);
    while ($nr = $ns->fetch()) {
        $mid = (int)$nr['match_id'];
        if (!isset($mc_notifs[$mid])) $mc_notifs[$mid] = array();
        $mc_notifs[$mid][] = $nr;
    }
}

// Соревнования для переключателя отображения матчей.
// Берём все турниры из сетки выше, плюс любые, что встречаются в матчах.
$mc_match_comps = array();
foreach ($comps as $c) {
    $mc_match_comps[(int)$c['id']] = $c['name'];
}
foreach ($upcoming as $m) {
    $cid = (int)$m['comp_id'];
    if (!isset($mc_match_comps[$cid])) $mc_match_comps[$cid] = $m['comp_name'];
}
foreach ($recent as $m) {
    $cid = (int)$m['comp_id'];
    if (!isset($mc_match_comps[$cid])) $mc_match_comps[$cid] = $m['comp_name'];
}
asort($mc_match_comps, SORT_FLAG_CASE | SORT_NATURAL);

// Соревнования, в которых участвует клуб пользователя ИЛИ его сборная (для фильтра).
// Без учёта сборных ЧМ/турниры сборных не попадали в «Только мои».
$my_comp_ids = array();
if ($user_club_id > 0) {
    $mc_stmt = $pdo->prepare("SELECT competition_id FROM competition_participants WHERE club_id = ?");
    $mc_stmt->execute(array($user_club_id));
    while ($r = $mc_stmt->fetch()) {
        $my_comp_ids[(int)$r['competition_id']] = true;
    }
}
if ($my_nt_ids) {
    $nt_ph = implode(',', array_fill(0, count($my_nt_ids), '?'));
    $nt_stmt = $pdo->prepare("SELECT competition_id FROM competition_participants WHERE national_team_id IN ($nt_ph)");
    $nt_stmt->execute(array_keys($my_nt_ids));
    while ($r = $nt_stmt->fetch()) {
        $my_comp_ids[(int)$r['competition_id']] = true;
    }
}
// Соревнования, покрытые назначениями ИО.
foreach ($io_cov['comp_ids'] as $cid => $_v) $my_comp_ids[(int)$cid] = true;

// Свободные клубы — привязаны к лиге, но без тренера
$free_clubs = $pdo->query("
    SELECT c.id, c.name, l.name AS league_name
    FROM clubs c
    JOIN leagues l ON l.id = c.league_id
    LEFT JOIN users u ON u.club_id = c.id
    WHERE c.league_id IS NOT NULL AND u.id IS NULL
    ORDER BY l.name, c.name
")->fetchAll();

$TYPE_ICONS = array('league' => 'fa-trophy', 'cup' => 'fa-award', 'group_knockout' => 'fa-layer-group', 'super_cup' => 'fa-medal', 'custom' => 'fa-star');
$STATUS_LABELS = array('scheduled' => 'Запланирован', 'played' => 'Сыгран', 'technical_home' => 'ТП', 'technical_away' => 'ТП', 'technical_both' => 'ТП');

function mc_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function mc_round_label($name, $number) {
    $name = trim((string)$name);
    if ($name !== '') return $name;
    $n = (int)$number;
    return $n > 0 ? ('Тур ' . $n) : '';
}

function mc_notif_badge($match_id, $notifs) {
    if (!isset($notifs[$match_id])) return '';
    $list = $notifs[$match_id];
    $html = '<span class="notif-badge" onclick="event.preventDefault();event.stopPropagation();this.classList.toggle(\'open\');">';
    $html .= '<i class="fas fa-triangle-exclamation"></i>';
    $html .= '<span class="notif-popup">';
    foreach ($list as $n) {
        $html .= '<div class="notif-popup-entry">';
        $html .= '<span class="notif-popup-club">' . mc_h($n['club_name']) . '</span>';
        if ($n['reason']) {
            $html .= '<div class="notif-popup-reason">' . mc_h($n['reason']) . '</div>';
        }
        $html .= '<div class="notif-popup-time">' . mc_h(substr($n['created_at'], 0, 16)) . '</div>';
        $html .= '</div>';
    }
    $html .= '</span></span>';
    return $html;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Матч-центр — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container">

<h1><i class="fas fa-futbol" style="color:var(--accent);"></i> Матч-центр</h1>
<div class="subtitle">Соревнования, расписание и результаты</div>

<!-- 6.1.1 Активные соревнования -->
<?php if ($comps): ?>
<?php $has_my_comps = !empty($my_comp_ids); ?>
<div class="comp-filter-bar">
    <?php if ($user_club_id > 0 && $has_my_comps): ?>
    <button type="button" id="compFilterToggle" class="comp-filter-btn" aria-pressed="false">
        <i class="fas fa-filter"></i>
        <span class="cf-label-all">Только мои соревнования</span>
        <span class="cf-label-mine">Показать все</span>
    </button>
    <?php endif; ?>
    <button type="button" id="compFinishedToggle" class="comp-filter-btn" aria-pressed="false">
        <i class="fas fa-eye-slash"></i>
        <span class="cf-label-all">Скрыть завершённые</span>
        <span class="cf-label-mine">Показать завершённые</span>
    </button>
</div>
<div class="comp-grid mc-stagger" id="compGrid">
    <?php foreach ($comps as $c): ?>
    <?php $pct = (int)$c['total'] > 0 ? round(100 * $c['played'] / $c['total']) : 0; ?>
    <?php $c_logo_url = pm5_competition_logo_url(isset($c['comp_logo']) ? $c['comp_logo'] : null, isset($c['template_logo']) ? $c['template_logo'] : null); ?>
    <?php $is_mine = isset($my_comp_ids[(int)$c['id']]) ? 1 : 0; ?>
    <a class="comp-card" data-mine="<?php echo $is_mine; ?>" data-status="<?php echo $c['status'] === 'active' ? 'active' : 'finished'; ?>" href="competition.php?id=<?php echo (int)$c['id']; ?>" title="<?php echo mc_h($c['name']); ?>">
        <div class="comp-icon">
            <?php if ($c_logo_url): ?>
                <img src="<?php echo mc_h($c_logo_url); ?>" alt="" style="width:100%;height:100%;object-fit:contain;">
            <?php else: ?>
                <i class="fas <?php echo isset($TYPE_ICONS[$c['type']]) ? $TYPE_ICONS[$c['type']] : 'fa-trophy'; ?>"></i>
            <?php endif; ?>
        </div>
        <div class="comp-body">
            <div class="comp-name">
                <span class="comp-name-text"><?php echo mc_h($c['name']); ?></span>
                <span class="comp-badge <?php echo $c['status'] === 'active' ? 'badge-active' : 'badge-finished'; ?>" title="<?php echo $c['status'] === 'active' ? 'Активно' : 'Завершено'; ?>"></span>
            </div>
            <div class="comp-meta"><?php echo mc_h($c['season_name']); ?> · <?php echo (int)$c['teams']; ?> кмд · <?php echo (int)$c['played']; ?>/<?php echo (int)$c['total']; ?></div>
            <div class="comp-progress"><div class="comp-progress-fill" style="width:<?php echo $pct; ?>%;"></div></div>
        </div>
    </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (count($mc_match_comps) > 1): ?>
<div class="mc-comp-switch" id="mcCompSwitch">
    <span class="mc-cs-label"><i class="fas fa-bars-staggered"></i></span>
    <button type="button" class="mc-cs-chip active" data-comp="all">Все</button>
    <?php foreach ($mc_match_comps as $cid => $cname): ?>
    <button type="button" class="mc-cs-chip" data-comp="<?php echo (int)$cid; ?>"><?php echo mc_h($cname); ?></button>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="mc-with-sidebar <?php echo $free_clubs ? '' : 'no-sidebar'; ?>">

<div class="two-col">

<!-- 6.1.2 Ближайшие матчи -->
<div class="card mc-fade-in">
    <h2><i class="fas fa-calendar"></i> Ближайшие матчи</h2>
    <?php if ($upcoming): ?>
    <div class="match-list">
        <?php foreach ($upcoming as $m): ?>
        <?php $my_home = $mc_is_my_side($m, $m['home_id']); $my_away = $mc_is_my_side($m, $m['away_id']); ?>
        <a class="match-row <?php echo isset($mc_notifs[(int)$m['id']]) ? 'has-notif' : ''; ?>" data-comp="<?php echo (int)$m['comp_id']; ?>" href="match.php?id=<?php echo (int)$m['id']; ?>">
            <span class="team home <?php echo $my_home ? 'highlight' : ''; ?>" title="<?php echo mc_h($m['home_name']); ?>"><?php echo pm5_participant_logo_html($pdo, $m['participant_type'], $m['home_id'], 22); ?></span>
            <span class="score">— : —</span>
            <span class="team <?php echo $my_away ? 'highlight' : ''; ?>" title="<?php echo mc_h($m['away_name']); ?>"><?php echo pm5_participant_logo_html($pdo, $m['participant_type'], $m['away_id'], 22); ?></span>
            <span class="match-info">
                <?php $mu_logo = pm5_competition_logo_url(isset($m['comp_logo']) ? $m['comp_logo'] : null, isset($m['template_logo']) ? $m['template_logo'] : null); ?>
                <?php if ($mu_logo): ?><img src="<?php echo mc_h($mu_logo); ?>" alt="" style="width:14px;height:14px;object-fit:contain;vertical-align:middle;margin-right:4px;"><?php endif; ?>
                <?php echo mc_h($m['comp_name']); ?>
                <?php $u_round = mc_round_label($m['round_name'], $m['round_number']); ?>
                <?php if ($u_round !== ''): ?> · <span class="mc-round"><?php echo mc_h($u_round); ?></span><?php endif; ?>
                <?php $u_period = pm5_round_period(isset($m['opens_at']) ? $m['opens_at'] : null, $m['deadline']); ?>
                <?php if ($u_period !== ''): ?> · <span class="mc-deadline"><?php echo mc_h($u_period); ?></span><?php endif; ?>
                <br>
                <?php echo $m['scheduled_date'] ? mc_h(substr($m['scheduled_date'], 0, 10)) : '—'; ?>
            </span>
            <?php echo mc_notif_badge((int)$m['id'], $mc_notifs); ?>
        </a>
        <?php endforeach; ?>
    </div>
    <div class="mc-list-empty" style="display:none;">Нет матчей для выбранного соревнования.</div>
    <?php else: ?>
    <div style="color:var(--text-muted);font-size:14px;">Нет запланированных матчей.</div>
    <?php endif; ?>
</div>

<!-- 6.1.3 Последние результаты -->
<div class="card mc-fade-in">
    <h2><i class="fas fa-flag-checkered"></i> Последние результаты</h2>
    <?php if ($recent): ?>
    <div class="match-list">
        <?php foreach ($recent as $m): ?>
        <?php
        $is_tech = in_array($m['status'], array('technical_home','technical_away','technical_both'));
        $my_home = $mc_is_my_side($m, $m['home_id']); $my_away = $mc_is_my_side($m, $m['away_id']);
        $score_text = intval($m['home_score']) . ':' . intval($m['away_score']);
        if ($m['home_pen'] !== null) $score_text .= ' (' . intval($m['home_pen']) . ':' . intval($m['away_pen']) . ' пен.)';
        ?>
        <a class="match-row" data-comp="<?php echo (int)$m['comp_id']; ?>" href="match.php?id=<?php echo (int)$m['id']; ?>">
            <span class="team home <?php echo $my_home ? 'highlight' : ''; ?>" title="<?php echo mc_h($m['home_name']); ?>"><?php echo pm5_participant_logo_html($pdo, $m['participant_type'], $m['home_id'], 22); ?></span>
            <span class="score"><?php echo mc_h($score_text); ?></span>
            <span class="team <?php echo $my_away ? 'highlight' : ''; ?>" title="<?php echo mc_h($m['away_name']); ?>"><?php echo pm5_participant_logo_html($pdo, $m['participant_type'], $m['away_id'], 22); ?></span>
            <span class="match-info">
                <?php $mr_logo = pm5_competition_logo_url(isset($m['comp_logo']) ? $m['comp_logo'] : null, isset($m['template_logo']) ? $m['template_logo'] : null); ?>
                <?php if ($mr_logo): ?><img src="<?php echo mc_h($mr_logo); ?>" alt="" style="width:14px;height:14px;object-fit:contain;vertical-align:middle;margin-right:4px;"><?php endif; ?>
                <?php echo mc_h($m['comp_name']); ?>
                <?php $r_round = mc_round_label($m['round_name'], $m['round_number']); ?>
                <?php if ($r_round !== ''): ?> · <span class="mc-round"><?php echo mc_h($r_round); ?></span><?php endif; ?>
                <?php $r_period = pm5_round_period(isset($m['opens_at']) ? $m['opens_at'] : null, $m['deadline']); ?>
                <?php if ($r_period !== ''): ?> · <span class="mc-deadline"><?php echo mc_h($r_period); ?></span><?php endif; ?>
                <br>
                <?php echo $m['played_date'] ? mc_h(substr($m['played_date'], 0, 10)) : '—'; ?>
            </span>
        </a>
        <?php endforeach; ?>
    </div>
    <div class="mc-list-empty" style="display:none;">Нет матчей для выбранного соревнования.</div>
    <?php else: ?>
    <div style="color:var(--text-muted);font-size:14px;">Результатов пока нет.</div>
    <?php endif; ?>
</div>

</div><!-- two-col -->

<!-- Свободные клубы (без тренера) -->
<?php if ($free_clubs): ?>
<aside class="card mc-fade-in free-clubs-card">
    <h2>
        <i class="fas fa-user-slash"></i> Свободные клубы
        <span class="free-clubs-count"><?php echo count($free_clubs); ?></span>
    </h2>
    <ul class="free-clubs-list">
        <?php foreach ($free_clubs as $fc): ?>
            <li>
                <a class="free-club-item" href="club.php?club_id=<?php echo (int)$fc['id']; ?>">
                    <?php echo pm5_club_logo((int)$fc['id'], 24); ?>
                    <div class="fc-info">
                        <span class="fc-name"><?php echo mc_h($fc['name']); ?></span>
                        <span class="fc-league"><?php echo mc_h($fc['league_name']); ?></span>
                    </div>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</aside>
<?php endif; ?>

</div><!-- mc-with-sidebar -->

</div>
</div>
<script>
(function() {
    var els = document.querySelectorAll('.mc-fade-in');
    if (!els.length) return;
    if ('IntersectionObserver' in window) {
        var obs = new IntersectionObserver(function(entries) {
            for (var i = 0; i < entries.length; i++) {
                if (entries[i].isIntersecting) {
                    entries[i].target.classList.add('visible');
                    obs.unobserve(entries[i].target);
                }
            }
        }, { threshold: 0.1 });
        for (var i = 0; i < els.length; i++) obs.observe(els[i]);
    } else {
        for (var i = 0; i < els.length; i++) els[i].classList.add('visible');
    }
})();
</script>
<script>
document.addEventListener('click', function(e) {
    if (!e.target.closest('.notif-badge')) {
        var open = document.querySelectorAll('.notif-badge.open');
        for (var i = 0; i < open.length; i++) open[i].classList.remove('open');
    }
});
</script>
<script>
(function(){
    var btn = document.getElementById('compFilterToggle');
    var grid = document.getElementById('compGrid');
    if (!btn || !grid) return;
    var STORAGE_KEY = 'mc_show_only_mine';
    function apply(mine){
        grid.classList.toggle('show-only-mine', mine);
        btn.classList.toggle('active', mine);
        btn.setAttribute('aria-pressed', mine ? 'true' : 'false');
    }
    var initial = false;
    try { initial = localStorage.getItem(STORAGE_KEY) === '1'; } catch(e){}
    apply(initial);
    btn.addEventListener('click', function(){
        var next = !btn.classList.contains('active');
        apply(next);
        try { localStorage.setItem(STORAGE_KEY, next ? '1' : '0'); } catch(e){}
    });
})();
</script>
<script>
// Тумблер «скрыть завершённые соревнования». Выбор сохраняется per-браузер.
(function(){
    var btn = document.getElementById('compFinishedToggle');
    var grid = document.getElementById('compGrid');
    if (!btn || !grid) return;
    var STORAGE_KEY = 'mc_hide_finished';
    function apply(hide){
        grid.classList.toggle('hide-finished', hide);
        btn.classList.toggle('active', hide);
        btn.setAttribute('aria-pressed', hide ? 'true' : 'false');
    }
    var initial = false;
    try { initial = localStorage.getItem(STORAGE_KEY) === '1'; } catch(e){}
    apply(initial);
    btn.addEventListener('click', function(){
        var next = !btn.classList.contains('active');
        apply(next);
        try { localStorage.setItem(STORAGE_KEY, next ? '1' : '0'); } catch(e){}
    });
})();
</script>
<script>
// Переключатель соревнований для списков матчей. Выбор сохраняется per-тренер.
(function(){
    var sw = document.getElementById('mcCompSwitch');
    var lists = document.querySelectorAll('.match-list');
    if (!lists.length) return;
    var KEY = 'mc_match_comp';
    var MAX = 12; // не показываем больше N строк в каждом списке
    // В режиме «Все» чередуем матчи по турнирам, чтобы в первых строках были
    // видны разные соревнования, а не только самое крупное.
    function orderedRows(list, sel){
        var rows = Array.prototype.slice.call(list.querySelectorAll('.match-row'));
        if (sel !== 'all') return rows;
        var groups = {}, order = [];
        rows.forEach(function(r){
            var k = r.getAttribute('data-comp');
            if (!groups[k]) { groups[k] = []; order.push(k); }
            groups[k].push(r);
        });
        var result = [], idx = 0, added = true;
        while (added) {
            added = false;
            for (var i = 0; i < order.length; i++) {
                var g = groups[order[i]];
                if (idx < g.length) { result.push(g[idx]); added = true; }
            }
            idx++;
        }
        result.forEach(function(r){ list.appendChild(r); }); // переупорядочиваем DOM
        return result;
    }
    function applyList(list, sel){
        var rows = orderedRows(list, sel);
        var shown = 0;
        for (var i = 0; i < rows.length; i++) {
            var ok = (sel === 'all' || rows[i].getAttribute('data-comp') === sel);
            if (ok && shown < MAX) { rows[i].style.display = ''; shown++; }
            else rows[i].style.display = 'none';
        }
        var empty = list.parentNode.querySelector('.mc-list-empty');
        if (empty) empty.style.display = shown ? 'none' : '';
    }
    function apply(sel){
        for (var i = 0; i < lists.length; i++) applyList(lists[i], sel);
        if (sw) {
            var chips = sw.querySelectorAll('.mc-cs-chip');
            for (var j = 0; j < chips.length; j++) {
                chips[j].classList.toggle('active', chips[j].getAttribute('data-comp') === sel);
            }
        }
    }
    var initial = 'all';
    try { var s = localStorage.getItem(KEY); if (s) initial = s; } catch(e){}
    // Если сохранённое соревнование исчезло из списка — откатываемся на «Все»
    if (!sw || (initial !== 'all' && !sw.querySelector('.mc-cs-chip[data-comp="' + initial + '"]'))) initial = 'all';
    apply(initial);
    if (sw) {
        sw.addEventListener('click', function(e){
            var btn = e.target.closest('.mc-cs-chip');
            if (!btn) return;
            var sel = btn.getAttribute('data-comp');
            apply(sel);
            try { localStorage.setItem(KEY, sel); } catch(e){}
        });
    }
})();
</script>
</body>
</html>
