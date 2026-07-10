<?php
/**
 * Страница соревнования (6.2)
 */
require_once 'includes/auth.php';
require_once 'includes/match_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/disqualification_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$comp_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($comp_id <= 0) { pm5_error_page('Не указан ID соревнова��ия.'); exit; }

$stmt = $pdo->prepare("
    SELECT c.id, c.name, c.logo AS comp_logo, c.slug, c.type, c.season_id, c.status, CAST(c.settings AS CHAR) AS settings,
           c.template_id, c.rounds_count, c.win_points, c.draw_points, c.loss_points,
           c.technical_win_score, c.created_by, c.created_at, c.updated_at,
           s.name AS season_name,
           t.logo AS template_logo
    FROM competitions c
    LEFT JOIN seasons s ON s.id = c.season_id
    LEFT JOIN competition_templates t ON t.id = c.template_id
    WHERE c.id = ?
");
$stmt->execute(array($comp_id));
$comp = $stmt->fetch();
if (!$comp) { pm5_error_page('Соревнование не найдено.'); exit; }
require_once 'includes/helpers.php';

// Самолечение для ЕК: создаём плейсхолдер-туры плей-офф, если их ещё нет.
if ($comp['type'] === 'european_cup' && function_exists('pm5_ensure_ec_placeholders')) {
    pm5_ensure_ec_placeholders($pdo, $comp_id);
}

$settings = $comp['settings'] ? json_decode($comp['settings'], true) : array();
$tab = isset($_GET['tab']) ? $_GET['tab'] : 'table';
// Совместимость со старыми ссылками: вкладка «Результаты» удалена, перенаправляем на «Расписание»
if ($tab === 'results') $tab = 'schedule';

$TYPE_LABELS = array('league'=>'Лига','cup'=>'Кубок','group_knockout'=>'Группы + плей-офф','super_cup'=>'Суперкубок','custom'=>'Кастом');
$TYPE_ICONS = array('league'=>'fa-trophy','cup'=>'fa-award','group_knockout'=>'fa-layer-group','super_cup'=>'fa-medal','custom'=>'fa-star');

// ── Абстракция участника (клуб / сборная) ────
$ptype   = pm5_comp_participant_type($pdo, $comp_id);
$is_nt   = ($ptype === 'national_team');
$pcols   = pm5_participant_cols($ptype);
$pidcol  = $pcols['id']; $phcol = $pcols['home']; $pacol = $pcols['away']; $pentity = $pcols['entity'];

// Карта сборных (для логотипов) — только для ЧМ
$nt_team_map = array();
if ($is_nt) {
    foreach ($pdo->query("SELECT id, name, country, logo, manager_id FROM national_teams")->fetchAll() as $t) {
        $nt_team_map[(int)$t['id']] = $t;
    }
}
// Логотип участника матча/таблицы (клуб → pm5_club_logo, сборная → флаг)
function cp_part_logo($id, $size) {
    global $is_nt, $nt_team_map;
    if ($is_nt) {
        $t = isset($nt_team_map[(int)$id]) ? $nt_team_map[(int)$id] : null;
        return $t ? pm5_nt_logo_html($t, $size) : '';
    }
    return pm5_club_logo($id, $size);
}
// Ссылка на карточку участника (клуб → club.php; сборная → national_team.php)
function cp_part_open($id) {
    global $is_nt;
    return $is_nt ? ('national_team.php?id=' . (int)$id) : ('club.php?club_id=' . (int)$id);
}

// ── Данные ───────────────────────────────────

// Таблица (standings)
$standings_all = $pdo->prepare("
    SELECT cs.*, cs.$pidcol AS club_id, cl.name AS club_name
    FROM competition_standings cs
    JOIN $pentity cl ON cl.id = cs.$pidcol
    WHERE cs.competition_id = ?
    ORDER BY cs.group_name IS NULL, cs.group_name, cs.position ASC
");
$standings_all->execute(array($comp_id));
$standings_all = $standings_all->fetchAll();

if (empty($standings_all)) {
    $p_stmt = $pdo->prepare("
        SELECT cp.$pidcol AS club_id, cp.group_name, cl.name AS club_name
        FROM competition_participants cp
        JOIN $pentity cl ON cl.id = cp.$pidcol
        WHERE cp.competition_id = ? AND cp.status = 'active'
        ORDER BY cl.name ASC
    ");
    $p_stmt->execute(array($comp_id));
    foreach ($p_stmt->fetchAll() as $p) {
        $standings_all[] = array(
            'club_id' => $p['club_id'], 'club_name' => $p['club_name'],
            'group_name' => $p['group_name'], 'position' => 0,
            'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
            'goals_for' => 0, 'goals_against' => 0, 'goal_difference' => 0,
            'points' => 0, 'form' => '',
        );
    }
}

// ЕК — единая таблица на 20 команд. group_name у участников хранит название
// чемпионата (для правила «не играть с земляками»), а не группу для отображения,
// поэтому при отсутствии standings (fallback на participants) не разбиваем по нему.
$is_ec_table = ($comp['type'] === 'european_cup');
$groups_list = array();
$standings_by_group = array();
foreach ($standings_all as $s) {
    $g = $is_ec_table ? '_' : ($s['group_name'] ?: '_');
    if (!isset($standings_by_group[$g])) { $standings_by_group[$g] = array(); $groups_list[] = $g; }
    $standings_by_group[$g][] = $s;
}

// Туры и матчи
$cp_opens_sel = pm5_has_column($pdo, 'competition_rounds', 'opens_at') ? 'opens_at' : 'NULL AS opens_at';
$rounds = $pdo->prepare("SELECT id, competition_id, round_number, name, type, deadline, $cp_opens_sel, status, created_at, CAST(meta AS CHAR) AS meta FROM competition_rounds WHERE competition_id = ? ORDER BY round_number");
$rounds->execute(array($comp_id));
$rounds = $rounds->fetchAll();

$matches_raw = $pdo->prepare("
    SELECT m.*, m.$phcol AS home_club_id, m.$pacol AS away_club_id,
           h.name AS home_name, a.name AS away_name,
           cr.round_number, cr.name AS round_name
    FROM matches m
    JOIN $pentity h ON h.id = m.$phcol JOIN $pentity a ON a.id = m.$pacol
    JOIN competition_rounds cr ON cr.id = m.round_id
    WHERE m.competition_id = ?
    ORDER BY cr.round_number, m.id
");
$matches_raw->execute(array($comp_id));
$all_matches = $matches_raw->fetchAll();

$matches_by_round = array();
foreach ($all_matches as $m) {
    $matches_by_round[(int)$m['round_id']][] = $m;
}

// Матчи для tooltip колонки "Форма" — последние сыгранные по каждому клубу
$form_matches_by_club = array();
$club_ids_for_form = array();
foreach ($standings_all as $s) {
    $cid = (int)$s['club_id'];
    if ($cid > 0) { $form_matches_by_club[$cid] = array(); $club_ids_for_form[] = $cid; }
}
if ($club_ids_for_form) {
    $ph = implode(',', array_fill(0, count($club_ids_for_form), '?'));
    $fm_stmt = $pdo->prepare("
        SELECT m.id, m.$phcol AS home_club_id, m.$pacol AS away_club_id, m.home_score, m.away_score,
               m.status, m.played_date,
               h.name AS home_name, a.name AS away_name,
               cr.round_number, cr.name AS round_name
        FROM matches m
        JOIN $pentity h ON h.id = m.$phcol
        JOIN $pentity a ON a.id = m.$pacol
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE m.competition_id = ?
          AND m.status IN ('played','technical_home','technical_away','technical_both')
          AND (m.$phcol IN ($ph) OR m.$pacol IN ($ph))
        ORDER BY m.played_date ASC, m.id ASC
    ");
    $fm_stmt->execute(array_merge(array($comp_id), $club_ids_for_form, $club_ids_for_form));
    foreach ($fm_stmt->fetchAll() as $fm) {
        $h = (int)$fm['home_club_id']; $a = (int)$fm['away_club_id'];
        if (isset($form_matches_by_club[$h])) $form_matches_by_club[$h][] = $fm;
        if (isset($form_matches_by_club[$a])) $form_matches_by_club[$a][] = $fm;
    }
}

// Бомбардиры, ассисты, дисциплина, травмы, MVP.
// Тянем все строки (большой лимит) — на странице показывается по 20 с кнопкой
// «Показать ещё» и клиентской сортировкой (см. скрипт внизу).
$STAT_LIMIT = 1000;
$scorers = pm5_get_top_scorers($pdo, $comp_id, $STAT_LIMIT);
$assists = pm5_get_top_assists($pdo, $comp_id, $STAT_LIMIT);
$discipline = pm5_get_discipline_table($pdo, $comp_id, $STAT_LIMIT);
$injuries = pm5_get_injuries_table($pdo, $comp_id, $STAT_LIMIT);
$mvps = pm5_get_mvp_table($pdo, $comp_id, $STAT_LIMIT);

// Определяем текущий активный тур
$active_round_id = 0;
foreach ($rounds as $r) { if ($r['status'] === 'active') { $active_round_id = (int)$r['id']; break; } }

// Уведомления о неявке для матчей ��того соревнования
$notif_stmt = $pdo->prepare("
    SELECT trn.match_id, trn.reason, trn.created_at, cl.name AS club_name
    FROM technical_result_notifications trn
    JOIN clubs cl ON cl.id = trn.notifier_club_id
    JOIN matches m ON m.id = trn.match_id
    WHERE m.competition_id = ?
    ORDER BY trn.created_at DESC
");
$notif_stmt->execute(array($comp_id));
$notif_rows = $notif_stmt->fetchAll();
$match_notifs = array();
foreach ($notif_rows as $nr) {
    $mid = (int)$nr['match_id'];
    if (!isset($match_notifs[$mid])) $match_notifs[$mid] = array();
    $match_notifs[$mid][] = $nr;
}

function cp_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function cp_notif_badge($match_id, $match_notifs) {
    if (!isset($match_notifs[$match_id])) return '';
    $notifs = $match_notifs[$match_id];
    $html = '<span class="notif-badge" onclick="event.preventDefault();event.stopPropagation();this.classList.toggle(\'open\');">';
    $html .= '<i class="fas fa-triangle-exclamation"></i>';
    $html .= '<span class="notif-popup">';
    foreach ($notifs as $n) {
        $html .= '<div class="notif-popup-entry">';
        $html .= '<span class="notif-popup-club">' . cp_h($n['club_name']) . '</span>';
        if ($n['reason']) {
            $html .= '<div class="notif-popup-reason">' . cp_h($n['reason']) . '</div>';
        }
        $html .= '<div class="notif-popup-time">' . cp_h(substr($n['created_at'], 0, 16)) . '</div>';
        $html .= '</div>';
    }
    $html .= '</span></span>';
    return $html;
}

$user_id = intval($_SESSION['user']['id']);
$user_club_id = intval($_SESSION['user']['club_id']);
// Идентификаторы участников, принадлежащих зрителю (для подсветки «моя игра»).
// Клуб → его club_id; сборная → id сборных, где он тренер (manager_id).
// Сравнивать $user_club_id с id участника напрямую нельзя: для ЧМ это id сборной
// (другое пространство id), что давало ложную подсветку при совпадении чисел.
$my_part_ids = array();
if ($is_nt) {
    foreach ($nt_team_map as $tid => $t) {
        if ((int)$t['manager_id'] === $user_id && $user_id > 0) $my_part_ids[$tid] = true;
    }
} elseif ($user_club_id > 0) {
    $my_part_ids[$user_club_id] = true;
}
$is_admin = ($_SESSION['user']['role'] === 'admin');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo cp_h($comp['name']); ?> — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
/* ── Дизайн страницы соревнования (scope .comp-skin, все форматы) ── */
.comp-skin{max-width:1240px;}
.cl-hero{position:relative;overflow:hidden;display:flex;align-items:center;gap:22px;
  border:1px solid var(--border-subtle);border-radius:20px;padding:26px 30px;margin-bottom:22px;
  background:linear-gradient(120deg, rgba(20,28,18,.55) 0%, rgba(12,16,24,.78) 55%, rgba(16,19,32,.78) 100%);
  box-shadow:var(--shadow-card);}
.cl-hero::after{content:'';position:absolute;inset:0;pointer-events:none;
  background:radial-gradient(130% 150% at 92% -25%, rgba(181,255,59,.12) 0%, transparent 55%);}
.cl-hero-logo{flex:0 0 auto;display:grid;place-items:center;position:relative;z-index:1;}
.cl-hero-logo img{width:76px;height:76px;object-fit:contain;}
.cl-hero-logo i{font-size:46px;color:var(--accent);}
.cl-hero-info{position:relative;z-index:1;min-width:0;}
.cl-hero-info h1{font-size:30px;font-weight:800;letter-spacing:-.01em;text-transform:uppercase;line-height:1.05;margin:0;}
.cl-hero-season{margin-left:auto;align-self:center;position:relative;z-index:1;display:inline-flex;align-items:center;gap:7px;
  padding:8px 15px;border-radius:var(--radius-pill);border:1px solid var(--border-subtle);background:rgba(255,255,255,.04);
  color:var(--text-muted);font-size:12.5px;font-weight:600;white-space:nowrap;}
.cl-hero-season i{color:var(--accent);}
@media(max-width:600px){ .cl-hero{padding:20px;gap:16px;flex-wrap:wrap;} .cl-hero-logo img{width:52px;height:52px;} .cl-hero-info h1{font-size:22px;} .cl-hero-season{margin-left:0;} }

/* Табы крупнее */
.comp-skin .tabs{margin-bottom:18px;gap:6px;}
.comp-skin .tab{padding:11px 18px;font-size:12px;}

/* Таблица — крупнее и чище */
.comp-skin .card{padding:10px 16px;}
.comp-skin .standings{font-size:14px;width:100%;table-layout:fixed;}
.comp-skin .standings thead th.pos{width:4.5%;}
.comp-skin .standings thead th:nth-child(2){width:25%;padding-left:42px;}  /* Клуб — над названиями */
.comp-skin .standings thead th.num{width:6.5%;}              /* И/В/Н/П/ГЗ/ГП/РМ/О */
.comp-skin .standings thead th:last-child{width:18%;text-align:center;}  /* Форма — над значками */
.comp-skin .standings .club-name{overflow:hidden;text-overflow:ellipsis;}
.comp-skin .standings .form-cell{white-space:nowrap;text-align:center;}
.comp-skin .standings th{padding:12px 10px;font-size:10.5px;}
.comp-skin .standings td{padding:13px 10px;border-bottom:1px solid rgba(255,255,255,.05);}
.comp-skin .standings tbody tr{transition:background .15s;}
.comp-skin .standings tbody tr:hover td{background:rgba(255,255,255,.04);}
.comp-skin .standings .pos{font-size:14px;}
.comp-skin .standings .pos .zone-slot{width:24px;}
.comp-skin .standings .euro-zone{height:18px;}
.comp-skin .standings .club-name a, .comp-skin .standings .club-name span{display:inline-flex;align-items:center;gap:9px;font-size:14.5px;}
.comp-skin .standings .club-name img{width:24px;height:24px;object-fit:contain;margin:0;}
.comp-skin .standings .num{min-width:32px;}
.comp-skin .standings .pts{font-size:15px;}
.comp-skin .standings .form-cell .form-W,
.comp-skin .standings .form-cell .form-D,
.comp-skin .standings .form-cell .form-L{width:22px;height:22px;line-height:22px;font-size:11px;border-radius:5px;margin-right:3px;}
.comp-skin .standings .form-cell .form-W{background:#34a06f;color:#eafff3;}
.comp-skin .standings .form-cell .form-D{background:#b89433;color:#fff;}
.comp-skin .standings .form-cell .form-L{background:#cf5454;color:#fff;}

/* Таблицы статистики (бомбардиры/карточки/травмы/MVP) — единый league-вид */
.comp-skin .card h3{font-size:15px;font-weight:800;letter-spacing:.02em;margin-bottom:14px;display:flex;align-items:center;gap:9px;}
.comp-skin .card h3 i{color:var(--accent);}
.comp-skin .stat-table{width:100%;font-size:14px;}
.comp-skin .stat-table th{padding:12px 10px;font-size:10.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--text-muted);border-bottom:1px solid var(--border-subtle);}
.comp-skin .stat-table td{padding:13px 10px;border-bottom:1px solid rgba(255,255,255,.05);vertical-align:middle;}
.comp-skin .stat-table tbody tr{transition:background .15s;}
.comp-skin .stat-table tbody tr:hover td{background:rgba(255,255,255,.04);}
.comp-skin .stat-table th:first-child,.comp-skin .stat-table td:first-child{width:54px;text-align:center;color:var(--text-muted);}
.comp-skin .stat-table td a{display:inline-flex;align-items:center;gap:9px;font-weight:600;}
.comp-skin .stat-table td img{width:24px;height:24px;object-fit:contain;}
.comp-skin .stat-table thead th.num{text-align:center;}
.comp-skin .stat-table td.num{min-width:48px;font-size:15px;}
.comp-skin .stat-sort{margin-bottom:14px;}

/* Расписание — ряды матчей в едином league-виде */
.comp-skin .match-list{gap:8px;}
.comp-skin .comp-match-row{padding:13px 16px;border-radius:var(--radius-md);background:rgba(255,255,255,.025);border:1px solid var(--border-subtle);gap:12px;}
.comp-skin .comp-match-row:hover{background:rgba(255,255,255,.05);border-color:var(--border-glow);}
.comp-skin .comp-match-row .team{font-size:14.5px;font-weight:600;}
.comp-skin .comp-match-row .score{font-size:16px;min-width:78px;font-weight:800;background:rgba(255,255,255,.05);border-radius:8px;padding:5px 0;}
.comp-skin .comp-match-row .tp-mark{left:14px;}
.comp-skin .round-disq{margin-top:14px;}

/* Сетка плей-офф (кубок/суперкубок/группы) */
.comp-skin .bracket{gap:28px;}
.comp-skin .bracket-round{min-width:230px;}
.comp-skin .bracket-round h4{font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--accent);}
.comp-skin .bracket-match{padding:12px 14px;border-radius:var(--radius-md);background:rgba(255,255,255,.03);}
.comp-skin .bracket-match:hover{border-color:var(--border-glow);background:rgba(255,255,255,.05);transform:none;}
.comp-skin .bracket-match .bm-team{padding:5px 0;font-size:13.5px;align-items:center;}
.comp-skin .bracket-match .bm-team > span:first-child{display:inline-flex;align-items:center;gap:8px;}
.comp-skin .bracket-match .bm-score{font-weight:800;font-size:14px;}
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container comp-skin">

<?php $comp_logo_url = pm5_competition_logo_url(isset($comp['comp_logo']) ? $comp['comp_logo'] : null, isset($comp['template_logo']) ? $comp['template_logo'] : null); ?>
<?php $season_lbl = (isset($comp['season_name']) && $comp['season_name'] !== '') ? $comp['season_name'] : ('Сезон #' . (int)$comp['season_id']); ?>
<!-- 6.2.1 Шапка -->
<div class="cl-hero">
    <div class="cl-hero-logo">
        <?php if ($comp_logo_url): ?><img src="<?php echo cp_h($comp_logo_url); ?>" alt=""><?php else: ?><i class="fas <?php echo isset($TYPE_ICONS[$comp['type']]) ? $TYPE_ICONS[$comp['type']] : 'fa-trophy'; ?>"></i><?php endif; ?>
    </div>
    <div class="cl-hero-info">
        <h1><?php echo cp_h($comp['name']); ?></h1>
    </div>
    <div class="cl-hero-season"><i class="fas fa-calendar-days"></i> <?php echo cp_h($season_lbl); ?></div>
</div>

<!-- 6.2.2 Табы -->
<div class="tabs">
    <?php
    $tabs = array();
    if (in_array($comp['type'], array('league','group_knockout'))) $tabs['table'] = 'Таблица';
    $tabs['schedule'] = 'Расписание';
    $tabs['scorers'] = 'Бомбардиры';
    $tabs['discipline'] = 'Карточки';
    $tabs['injuries'] = 'Травмы';
    $tabs['mvp'] = 'MVP';
    if (in_array($comp['type'], array('cup','group_knockout','super_cup'))) $tabs['bracket'] = 'Сетка';
    foreach ($tabs as $k => $v): ?>
    <a class="tab <?php echo $tab === $k ? 'active' : ''; ?>" href="?id=<?php echo $comp_id; ?>&tab=<?php echo $k; ?>"><?php echo $v; ?></a>
    <?php endforeach; ?>
</div>

<!-- ═══ Таблица ═══ -->
<?php if ($tab === 'table' && $standings_by_group): ?>
<?php $euro_zones = ($comp['type'] === 'league'); ?>
<?php
// Зоны выхода для формата «группы + плей-офф» (ЧМ). Прямой выход = места
// 1..advance_count; стыки (play-in) = места advance_count+1..+per_group.
// Логика зеркальна pm5_fill_playin_round: gap = nextpow2(direct) − direct.
$gk_zones = ($comp['type'] === 'group_knockout');
$gk_adv = ($gk_zones && isset($settings['advance_count'])) ? (int)$settings['advance_count'] : 0;
$gk_gap = 0; $gk_per_group = 0;
if ($gk_adv > 0) {
    $gk_ng     = count($standings_by_group);
    $gk_direct = $gk_adv * $gk_ng;
    $gk_br = 1; while ($gk_br < $gk_direct) $gk_br *= 2;
    $gk_gap = $gk_br - $gk_direct;
    if ($gk_gap > 0 && $gk_ng > 0) $gk_per_group = (int)ceil((2 * $gk_gap) / $gk_ng);
}
?>
<div class="card">
    <?php foreach ($standings_by_group as $g => $rows): ?>
    <?php if ($g !== '_'): ?><h3 style="margin-bottom:10px;">Группа <?php echo cp_h($g); ?></h3><?php endif; ?>
    <table class="standings">
        <thead><tr>
            <th class="pos"></th><th>Клуб</th><th class="num">И</th><th class="num">В</th><th class="num">Н</th><th class="num">П</th><th class="num">ГЗ</th><th class="num">ГП</th><th class="num">РМ</th><th class="num pts">О</th><th>Форма</th>
        </tr></thead>
        <tbody>
        <?php $grp_rank = 0; ?>
        <?php foreach ($rows as $s): $grp_rank++; ?>
        <tr>
            <td class="pos"><?php
                $pp = (int)$s['position'];
                $zone_icon = '';
                if ($euro_zones && $pp >= 1 && $pp <= 4) {
                    $zone_icon = '<img class="euro-zone" src="uploads/logos/league/cl.png" alt="ЛЧ" title="Лига чемпионов (места 1–4)">';
                } elseif ($euro_zones && $pp >= 5 && $pp <= 8) {
                    $zone_icon = '<img class="euro-zone" src="uploads/logos/league/el.png" alt="ЛЕ" title="Лига Европы (места 5–8)">';
                } elseif ($gk_zones && $gk_adv > 0 && $grp_rank <= $gk_adv) {
                    $zone_icon = '<i class="fas fa-circle-check zone-direct" title="Прямой выход в плей-офф"></i>';
                } elseif ($gk_zones && $gk_gap > 0 && $grp_rank >= $gk_adv + 1 && $grp_rank <= $gk_adv + $gk_per_group) {
                    $zone_icon = '<i class="fas fa-code-branch zone-playin" title="Стыковые матчи"></i>';
                }
                // В группах position глобальный (1..N по всему турниру) — показываем
                // место внутри группы; в лиге/ЕК position и так корректен.
                $disp_pos = $gk_zones ? $grp_rank : $pp;
                echo '<span class="zone-slot">' . $zone_icon . '</span><span class="pos-num">' . $disp_pos . '</span>';
            ?></td>
            <td class="club-name"><?php $cp_op = cp_part_open($s['club_id']); ?><?php if ($cp_op): ?><a href="<?php echo cp_h($cp_op); ?>"><?php echo cp_part_logo($s['club_id'], 22); ?><?php echo cp_h($s['club_name']); ?></a><?php else: ?><span><?php echo cp_part_logo($s['club_id'], 22); ?><?php echo cp_h($s['club_name']); ?></span><?php endif; ?></td>
            <td class="num"><?php echo (int)$s['played']; ?></td>
            <td class="num"><?php echo (int)$s['won']; ?></td>
            <td class="num"><?php echo (int)$s['drawn']; ?></td>
            <td class="num"><?php echo (int)$s['lost']; ?></td>
            <td class="num"><?php echo (int)$s['goals_for']; ?></td>
            <td class="num"><?php echo (int)$s['goals_against']; ?></td>
            <td class="num"><?php echo (int)$s['goal_difference']; ?></td>
            <td class="num pts"><?php echo (int)$s['points']; ?></td>
            <td class="form-cell">
                <?php
                $f_club_id = (int)$s['club_id'];
                $f_str = (string)$s['form'];
                $f_len = strlen($f_str);
                $f_club_matches = isset($form_matches_by_club[$f_club_id]) ? $form_matches_by_club[$f_club_id] : array();
                $f_last = $f_len > 0 ? array_slice($f_club_matches, -$f_len) : array();
                for ($i = 0; $i < $f_len; $i++):
                    $ch = $f_str[$i];
                    $fm = isset($f_last[$i]) ? $f_last[$i] : null;
                    $f_href = null;
                    $is_home_f = false; $is_tech_f = false;
                    $round_lbl = ''; $date_lbl = ''; $venue_lbl = '';
                    $score_lbl = ''; $hs = 0; $as = 0;
                    if ($fm) {
                        $is_home_f = ((int)$fm['home_club_id'] === $f_club_id);
                        $hs = (int)$fm['home_score']; $as = (int)$fm['away_score'];
                        $score_lbl = $hs . ':' . $as;
                        $venue_lbl = $is_home_f ? 'дома' : 'в гостях';
                        $is_tech_f = in_array($fm['status'], array('technical_home','technical_away','technical_both'));
                        $date_lbl = $fm['played_date'] ? date('d.m.Y', strtotime($fm['played_date'])) : '';
                        $round_lbl = $fm['round_name'] !== '' ? $fm['round_name'] : ('Тур ' . (int)$fm['round_number']);
                        $f_href = 'match.php?id=' . (int)$fm['id'];
                    }
                ?>
                <?php if ($f_href): ?>
                    <span class="form-badge-wrap">
                        <a class="form-<?php echo $ch; ?>" href="<?php echo cp_h($f_href); ?>"><?php echo $ch; ?></a>
                        <span class="form-tooltip" role="tooltip">
                            <span class="ft-round"><?php echo cp_h($round_lbl); ?><?php if ($venue_lbl): ?> <span class="ft-venue">· <?php echo cp_h($venue_lbl); ?></span><?php endif; ?></span>
                            <span class="ft-row">
                                <span class="ft-team home<?php echo $is_home_f ? ' me' : ''; ?>"><?php echo cp_h($fm['home_name']); ?><?php echo cp_part_logo((int)$fm['home_club_id'], 20); ?></span>
                                <span class="ft-score<?php echo $is_tech_f ? ' tech' : ''; ?>"><?php echo cp_h($score_lbl); ?><?php echo $is_tech_f ? ' ТП' : ''; ?></span>
                                <span class="ft-team away<?php echo !$is_home_f ? ' me' : ''; ?>"><?php echo cp_part_logo((int)$fm['away_club_id'], 20); ?><?php echo cp_h($fm['away_name']); ?></span>
                            </span>
                            <?php if ($date_lbl): ?><span class="ft-meta"><?php echo cp_h($date_lbl); ?></span><?php endif; ?>
                        </span>
                    </span>
                <?php else: ?>
                    <span class="form-<?php echo $ch; ?>"><?php echo $ch; ?></span>
                <?php endif; ?>
                <?php endfor; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($g !== '_'): ?><div style="margin-bottom:20px;"></div><?php endif; ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ═══ Расписание ═══ -->
<?php if ($tab === 'schedule'): ?>
<?php foreach ($rounds as $r): ?>
<div class="card" id="round-<?php echo (int)$r['id']; ?>">
    <h3 style="<?php echo (int)$r['id'] === $active_round_id ? 'color:var(--accent);' : ''; ?>">
        <?php echo cp_h($r['name'] ?: 'Тур ' . $r['round_number']); ?>
        <?php $r_period = pm5_round_period(isset($r['opens_at']) ? $r['opens_at'] : null, $r['deadline']); ?>
        <?php if ($r_period !== ''): ?><span style="font-size:12px;color:var(--text-muted);font-weight:400;"> · <?php echo cp_h($r_period); ?></span><?php endif; ?>
    </h3>
    <div class="match-list">
    <?php foreach ((isset($matches_by_round[(int)$r['id']]) ? $matches_by_round[(int)$r['id']] : array()) as $m): ?>
    <?php
    $is_tech = in_array($m['status'], array('technical_home','technical_away','technical_both'));
    $has_score = $m['home_score'] !== null;
    $score_txt = $has_score ? intval($m['home_score']).':'.intval($m['away_score']) : '— : —';
    $my_home = isset($my_part_ids[(int)$m['home_club_id']]);
    $my_away = isset($my_part_ids[(int)$m['away_club_id']]);
    ?>
    <a class="match-row comp-match-row <?php echo isset($match_notifs[(int)$m['id']]) ? 'has-notif' : ''; ?>" href="match.php?id=<?php echo (int)$m['id']; ?>">
        <?php if ($is_tech): ?><span class="tp-mark">ТП</span><?php endif; ?>
        <span class="team home <?php echo $my_home ? 'highlight' : ''; ?>" style="<?php echo $my_home ? 'color:var(--accent);' : ''; ?>"><?php echo cp_h($m['home_name']); ?><?php echo cp_part_logo($m['home_club_id'], 22); ?></span>
        <span class="score"><?php echo cp_h($score_txt); ?></span>
        <span class="team <?php echo $my_away ? 'highlight' : ''; ?>" style="<?php echo $my_away ? 'color:var(--accent);' : ''; ?>"><?php echo cp_part_logo($m['away_club_id'], 22); ?><?php echo cp_h($m['away_name']); ?></span>
        <?php echo cp_notif_badge((int)$m['id'], $match_notifs); ?>
    </a>
    <?php endforeach; ?>
    </div>
    <?php
    // Дисквалификации тура: агрегируем по матчам тура (одна игровая неделя)
    $round_disq_by_club = array();
    $round_match_ids_seen = array();
    foreach ((isset($matches_by_round[(int)$r['id']]) ? $matches_by_round[(int)$r['id']] : array()) as $rm) {
        // Сыгранные/технические матчи НЕ пропускаем: иначе команда, чей матч тура
        // уже сыгран, выпадала из списка дисквалификаций этого тура (в одном
        // турнире матч сыгран — игрока не видно, в другом не сыгран — виден).
        if ($rm['status'] === 'cancelled') continue;
        $rm_full = array(
            'id'             => (int)$rm['id'],
            'competition_id' => $comp_id,
            'home_club_id'   => (int)$rm['home_club_id'],
            'away_club_id'   => (int)$rm['away_club_id'],
            'round_id'       => (int)$r['id'],
            'scheduled_date' => isset($rm['scheduled_date']) ? $rm['scheduled_date'] : null,
        );
        $disq = pm5_get_match_disqualified_with_names($pdo, $rm_full);
        foreach ($disq as $row) {
            $cid_key = (int)$row['club_id'];
            if (!isset($round_disq_by_club[$cid_key])) {
                $round_disq_by_club[$cid_key] = array('name' => $row['club_name'], 'players' => array());
            }
            $round_disq_by_club[$cid_key]['players'][(int)$row['player_id']] = $row;
        }
    }
    ?>
    <?php if ($round_disq_by_club): ?>
    <div class="round-disq">
        <div class="round-disq-title"><i class="fa fa-ban"></i> Дисквалифицированы на этот тур</div>
        <div class="round-disq-list">
            <?php foreach ($round_disq_by_club as $cid_k => $blk): ?>
            <div class="round-disq-club">
                <span class="rdq-club"><?php echo cp_part_logo($cid_k, 16); ?><?php echo cp_h($blk['name']); ?>:</span>
                <?php $first = true; foreach ($blk['players'] as $pid => $row): ?>
                <?php if (!$first) echo ', '; $first = false; ?>
                <a class="rdq-player" href="player.php?id=<?php echo (int)$pid; ?>" title="<?php echo cp_h(implode(', ', $row['reasons'])); ?>">
                    <?php echo cp_h($row['player_name']); ?>
                    <span class="rdq-reason"><?php echo isset($row['reasons_icons']) ? $row['reasons_icons'] : ''; ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>

<!-- ═══ Бомбардиры ═══ -->
<?php if ($tab === 'scorers'): ?>
<div class="card">
    <h3><i class="fas fa-futbol"></i> Бомбардиры</h3>
    <?php if ($scorers): ?>
    <div class="stat-sort">
        <span class="stat-sort-label">Сортировка:</span>
        <button type="button" data-sort="metric" class="active">По голам</button>
        <button type="button" data-sort="club">По команде</button>
        <button type="button" data-sort="name">По алфавиту</button>
        <button type="button" data-sort="pos">По позиции</button>
    </div>
    <table class="stat-table">
        <thead><tr><th>#</th><th>Игрок</th><th>Клуб</th><th>Поз</th><th class="num">Голы</th></tr></thead>
        <tbody>
        <?php foreach ($scorers as $i => $s): ?>
        <tr data-metric="<?php echo (int)$s['goals']; ?>"
            data-name="<?php echo cp_h(mb_strtolower((string)$s['name'], 'UTF-8')); ?>"
            data-club="<?php echo cp_h(mb_strtolower((string)$s['club_name'], 'UTF-8')); ?>"
            data-pos="<?php echo cp_h((string)$s['position']); ?>">
            <td class="num"><?php echo $i + 1; ?></td>
            <td><a href="player.php?id=<?php echo (int)$s['player_id']; ?>"><?php echo cp_h($s['name']); ?></a></td>
            <td><a href="club.php?club_id=<?php echo (int)$s['club_id']; ?>"><?php echo pm5_club_logo($s['club_id'], 20); ?><?php echo cp_h($s['club_name']); ?></a></td>
            <td style="color:var(--text-muted);font-size:12px;"><?php echo cp_h($s['position']); ?></td>
            <td class="num" style="font-weight:700;color:var(--accent);"><?php echo (int)$s['goals']; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><div style="color:var(--text-muted);">Голов пока нет.</div><?php endif; ?>
</div>
<?php endif; ?>

<!-- ═══ Ассистенты ═══ -->
<?php if ($tab === 'assists'): ?>
<div class="card">
    <h3><i class="fas fa-hands-helping"></i> Ассистенты</h3>
    <?php if ($assists): ?>
    <div class="stat-sort">
        <span class="stat-sort-label">Сортировка:</span>
        <button type="button" data-sort="metric" class="active">По ассистам</button>
        <button type="button" data-sort="club">По команде</button>
        <button type="button" data-sort="name">По алфавиту</button>
        <button type="button" data-sort="pos">По позиции</button>
    </div>
    <table class="stat-table">
        <thead><tr><th>#</th><th>Игрок</th><th>Клуб</th><th>Поз</th><th class="num">Ассисты</th></tr></thead>
        <tbody>
        <?php foreach ($assists as $i => $s): ?>
        <tr data-metric="<?php echo (int)$s['assists']; ?>"
            data-name="<?php echo cp_h(mb_strtolower((string)$s['name'], 'UTF-8')); ?>"
            data-club="<?php echo cp_h(mb_strtolower((string)$s['club_name'], 'UTF-8')); ?>"
            data-pos="<?php echo cp_h((string)$s['position']); ?>">
            <td class="num"><?php echo $i + 1; ?></td>
            <td><a href="player.php?id=<?php echo (int)$s['player_id']; ?>"><?php echo cp_h($s['name']); ?></a></td>
            <td><a href="club.php?club_id=<?php echo (int)$s['club_id']; ?>"><?php echo pm5_club_logo($s['club_id'], 20); ?><?php echo cp_h($s['club_name']); ?></a></td>
            <td style="color:var(--text-muted);font-size:12px;"><?php echo cp_h($s['position']); ?></td>
            <td class="num" style="font-weight:700;color:var(--accent);"><?php echo (int)$s['assists']; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><div style="color:var(--text-muted);">Ассистов пока нет.</div><?php endif; ?>
</div>
<?php endif; ?>

<!-- ═══ Карточки ═══ -->
<?php if ($tab === 'discipline'): ?>
<div class="card">
    <h3><i class="fas fa-square" style="color:#ffd866;font-size:14px;"></i> Карточки</h3>
    <?php if ($discipline): ?>
    <div class="stat-sort">
        <span class="stat-sort-label">Сортировка:</span>
        <button type="button" data-sort="metric" class="active">По карточкам</button>
        <button type="button" data-sort="club">По команде</button>
        <button type="button" data-sort="name">По алфавиту</button>
        <button type="button" data-sort="pos">По позиции</button>
    </div>
    <table class="stat-table">
        <thead><tr><th>#</th><th>Игрок</th><th>Клуб</th><th>Поз</th><th class="num">ЖК</th><th class="num">КК</th></tr></thead>
        <tbody>
        <?php foreach ($discipline as $i => $s): ?>
        <tr data-metric="<?php echo (int)$s['reds'] * 1000 + (int)$s['yellows']; ?>"
            data-name="<?php echo cp_h(mb_strtolower((string)$s['name'], 'UTF-8')); ?>"
            data-club="<?php echo cp_h(mb_strtolower((string)$s['club_name'], 'UTF-8')); ?>"
            data-pos="<?php echo cp_h((string)$s['position']); ?>">
            <td class="num"><?php echo $i + 1; ?></td>
            <td><a href="player.php?id=<?php echo (int)$s['player_id']; ?>"><?php echo cp_h($s['name']); ?></a></td>
            <td><a href="club.php?club_id=<?php echo (int)$s['club_id']; ?>"><?php echo pm5_club_logo($s['club_id'], 20); ?><?php echo cp_h($s['club_name']); ?></a></td>
            <td style="color:var(--text-muted);font-size:12px;"><?php echo cp_h($s['position']); ?></td>
            <td class="num" style="color:#ffd866;"><?php echo (int)$s['yellows']; ?></td>
            <td class="num" style="color:var(--danger);"><?php echo (int)$s['reds']; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><div style="color:var(--text-muted);">Карточек пока нет.</div><?php endif; ?>
</div>
<?php endif; ?>

<!-- ═══ Травмы ═══ -->
<?php if ($tab === 'injuries'): ?>
<div class="card">
    <h3><i class="fas fa-briefcase-medical" style="color:#ff8c42;font-size:14px;"></i> Травмы</h3>
    <?php if ($injuries): ?>
    <div class="stat-sort">
        <span class="stat-sort-label">Сортировка:</span>
        <button type="button" data-sort="metric" class="active">По травмам</button>
        <button type="button" data-sort="club">По команде</button>
        <button type="button" data-sort="name">По алфавиту</button>
        <button type="button" data-sort="pos">По позиции</button>
    </div>
    <table class="stat-table">
        <thead><tr><th>#</th><th>Игрок</th><th>Клуб</th><th>Поз</th><th class="num">Лёгкие</th><th class="num">Тяжёлые</th></tr></thead>
        <tbody>
        <?php foreach ($injuries as $i => $s): ?>
        <tr data-metric="<?php echo (int)$s['heavy'] * 1000 + (int)$s['light']; ?>"
            data-name="<?php echo cp_h(mb_strtolower((string)$s['name'], 'UTF-8')); ?>"
            data-club="<?php echo cp_h(mb_strtolower((string)$s['club_name'], 'UTF-8')); ?>"
            data-pos="<?php echo cp_h((string)$s['position']); ?>">
            <td class="num"><?php echo $i + 1; ?></td>
            <td><a href="player.php?id=<?php echo (int)$s['player_id']; ?>"><?php echo cp_h($s['name']); ?></a></td>
            <td><a href="club.php?club_id=<?php echo (int)$s['club_id']; ?>"><?php echo pm5_club_logo($s['club_id'], 20); ?><?php echo cp_h($s['club_name']); ?></a></td>
            <td style="color:var(--text-muted);font-size:12px;"><?php echo cp_h($s['position']); ?></td>
            <td class="num" style="color:#ffd866;">✚ <?php echo (int)$s['light']; ?></td>
            <td class="num" style="color:var(--danger);">✚ <?php echo (int)$s['heavy']; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><div style="color:var(--text-muted);">Травм пока нет.</div><?php endif; ?>
</div>
<?php endif; ?>

<!-- ═══ MVP ═══ -->
<?php if ($tab === 'mvp'): ?>
<div class="card">
    <h3><i class="fas fa-star" style="color:var(--accent);"></i> MVP матчей</h3>
    <?php if ($mvps): ?>
    <div class="stat-sort">
        <span class="stat-sort-label">Сортировка:</span>
        <button type="button" data-sort="metric" class="active">По MVP</button>
        <button type="button" data-sort="club">По команде</button>
        <button type="button" data-sort="name">По алфавиту</button>
        <button type="button" data-sort="pos">По позиции</button>
    </div>
    <table class="stat-table">
        <thead><tr><th>#</th><th>Игрок</th><th>Клуб</th><th>Поз</th><th class="num">MVP</th></tr></thead>
        <tbody>
        <?php foreach ($mvps as $i => $s): ?>
        <tr data-metric="<?php echo (int)$s['mvp_count']; ?>"
            data-name="<?php echo cp_h(mb_strtolower((string)$s['name'], 'UTF-8')); ?>"
            data-club="<?php echo cp_h(mb_strtolower((string)$s['club_name'], 'UTF-8')); ?>"
            data-pos="<?php echo cp_h((string)$s['position']); ?>">
            <td class="num"><?php echo $i + 1; ?></td>
            <td><a href="player.php?id=<?php echo (int)$s['player_id']; ?>"><?php echo cp_h($s['name']); ?></a></td>
            <td><a href="club.php?club_id=<?php echo (int)$s['club_id']; ?>"><?php echo pm5_club_logo($s['club_id'], 20); ?><?php echo cp_h($s['club_name']); ?></a></td>
            <td style="color:var(--text-muted);font-size:12px;"><?php echo cp_h($s['position']); ?></td>
            <td class="num" style="font-weight:700;color:var(--accent);"><?php echo (int)$s['mvp_count']; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><div style="color:var(--text-muted);">MVP ещё не выбирались.</div><?php endif; ?>
</div>
<?php endif; ?>

<!-- ═══ Сетка плей-офф ═══ -->
<?php if ($tab === 'bracket'): ?>
<div class="card">
    <h3><i class="fas fa-sitemap"></i> Сетка плей-офф</h3>
    <?php
    $ko_rounds = array();
    foreach ($rounds as $r) {
        if (in_array($r['type'], array('knockout','playoff','final','third_place'))) {
            $ko_rounds[] = $r;
        }
    }
    ?>
    <?php if ($ko_rounds): ?>
    <div class="bracket">
        <?php foreach ($ko_rounds as $r): ?>
        <div class="bracket-round">
            <h4><?php echo cp_h($r['name'] ?: 'Раунд ' . $r['round_number']); ?></h4>
            <?php $r_period = pm5_round_period(isset($r['opens_at']) ? $r['opens_at'] : null, $r['deadline']); ?>
            <?php if ($r_period !== ''): ?><div style="font-size:11px;color:var(--text-muted);margin:-4px 0 8px;"><?php echo cp_h($r_period); ?></div><?php endif; ?>
            <?php foreach ((isset($matches_by_round[(int)$r['id']]) ? $matches_by_round[(int)$r['id']] : array()) as $m): ?>
            <?php
            $has_score = $m['home_score'] !== null;
            $hw = false; $aw = false;
            if ($has_score) {
                $hs = intval($m['home_score']); $as = intval($m['away_score']);
                if ($m['status'] === 'technical_home' || ($m['status'] === 'played' && $hs > $as)) $hw = true;
                elseif ($m['status'] === 'technical_away' || ($m['status'] === 'played' && $as > $hs)) $aw = true;
            }
            ?>
            <a class="bracket-match" href="match.php?id=<?php echo (int)$m['id']; ?>" style="position:relative;">
                <?php if (isset($match_notifs[(int)$m['id']])): ?>
                <div style="position:absolute;top:4px;right:4px;"><?php echo cp_notif_badge((int)$m['id'], $match_notifs); ?></div>
                <?php endif; ?>
                <div class="bm-team <?php echo $hw ? 'winner' : ''; ?>">
                    <span><?php echo cp_part_logo($m['home_club_id'], 20); ?><?php echo cp_h($m['home_name']); ?></span>
                    <span class="bm-score"><?php echo $has_score ? $hs : '—'; ?></span>
                </div>
                <div class="bm-team <?php echo $aw ? 'winner' : ''; ?>">
                    <span><?php echo cp_part_logo($m['away_club_id'], 20); ?><?php echo cp_h($m['away_name']); ?></span>
                    <span class="bm-score"><?php echo $has_score ? $as : '—'; ?></span>
                </div>
            </a>
            <?php endforeach; ?>
            <?php if (empty($matches_by_round[(int)$r['id']])): ?>
            <div style="color:var(--text-muted);font-size:12px;text-align:center;">Ожидание...</div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div style="color:var(--text-muted);">Сетка плей-офф ещё не сформирована.</div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div style="text-align:center;margin-top:10px;">
    <a href="match_center.php" style="color:var(--text-muted);font-size:13px;">← Матч-центр</a>
</div>

</div>
</div>
<script>
document.addEventListener('click', function(e) {
    if (!e.target.closest('.notif-badge')) {
        var open = document.querySelectorAll('.notif-badge.open');
        for (var i = 0; i < open.length; i++) open[i].classList.remove('open');
    }
});
</script>

<style>
.stat-sort { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin-bottom:12px; }
.stat-sort-label { font-size:12px; color:var(--text-muted); margin-right:2px; }
.stat-sort button {
    background:var(--bg-glass,rgba(16,19,32,.55)); border:1px solid rgba(255,255,255,.1);
    color:var(--text-muted); border-radius:999px; padding:5px 12px; font-size:12px;
    font-family:inherit; cursor:pointer;
}
.stat-sort button:hover { color:var(--text-main,#f5f7ff); border-color:rgba(255,255,255,.2); }
.stat-sort button.active { background:rgba(181,255,59,.16); border-color:rgba(181,255,59,.4); color:var(--accent,#b5ff3b); }
.stat-more-wrap { text-align:center; margin-top:12px; }
.stat-more-btn {
    background:rgba(181,255,59,.1); border:1px solid rgba(181,255,59,.3); color:var(--accent,#b5ff3b);
    border-radius:999px; padding:7px 18px; font-size:13px; font-family:inherit; cursor:pointer;
}
.stat-more-btn:hover { background:rgba(181,255,59,.2); }
</style>
<script>
// Статистические списки соревнования: показ по 20 + «Показать ещё»,
// и сортировка для списков с панелью .stat-sort.
(function(){
    var STEP = 20;
    var POS_ORDER = {'GK':0,'CB':1,'SB':2,'WB':3,'DMF':4,'CMF':5,'AMF':6,'WG':7,'WF':7,'SS':8,'CF':9};
    var tables = document.querySelectorAll('table.stat-table');
    Array.prototype.forEach.call(tables, function(table){
        var tbody = table.querySelector('tbody');
        if (!tbody) return;
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        if (!rows.length) return;
        var shown = STEP;

        var moreWrap = null, moreBtn = null;
        if (rows.length > STEP) {
            moreWrap = document.createElement('div');
            moreWrap.className = 'stat-more-wrap';
            moreBtn = document.createElement('button');
            moreBtn.type = 'button';
            moreBtn.className = 'stat-more-btn';
            moreWrap.appendChild(moreBtn);
            table.parentNode.insertBefore(moreWrap, table.nextSibling);
            moreBtn.addEventListener('click', function(){ shown += STEP; render(); });
        }

        function renumber(){
            var n = 1;
            rows.forEach(function(r){ var c = r.querySelector('td'); if (c) c.textContent = n++; });
        }
        function render(){
            rows.forEach(function(r,i){ r.style.display = (i < shown) ? '' : 'none'; });
            if (moreBtn) {
                if (shown >= rows.length) { moreWrap.style.display = 'none'; }
                else { moreWrap.style.display = ''; moreBtn.textContent = 'Показать ещё (' + (rows.length - shown) + ')'; }
            }
        }

        var card = table.closest('.card');
        var bar = card ? card.querySelector('.stat-sort') : null;
        if (bar) {
            var keyOf = function(r, mode){
                if (mode === 'metric') return -parseFloat(r.getAttribute('data-metric') || '0');
                if (mode === 'club')   return r.getAttribute('data-club') || '';
                if (mode === 'name')   return r.getAttribute('data-name') || '';
                if (mode === 'pos') {
                    var p = (r.getAttribute('data-pos') || '').split('/')[0].split(',')[0].trim().toUpperCase();
                    return (p in POS_ORDER) ? POS_ORDER[p] : 99;
                }
                return 0;
            };
            bar.addEventListener('click', function(e){
                var b = e.target.closest('button[data-sort]');
                if (!b) return;
                var mode = b.getAttribute('data-sort');
                Array.prototype.forEach.call(bar.querySelectorAll('button'), function(x){ x.classList.toggle('active', x === b); });
                rows.sort(function(a, c){
                    var ka = keyOf(a, mode), kc = keyOf(c, mode);
                    if (ka < kc) return -1;
                    if (ka > kc) return 1;
                    var na = a.getAttribute('data-name') || '', nc = c.getAttribute('data-name') || '';
                    return na < nc ? -1 : (na > nc ? 1 : 0);
                });
                rows.forEach(function(r){ tbody.appendChild(r); });
                renumber();
                shown = STEP;
                render();
            });
        }

        render();
    });
})();
</script>
</body>
</html>
