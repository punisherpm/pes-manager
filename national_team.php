<?php
/**
 * Карточка сборной (§8/§10): флаг, тренер, цель, состав сезона, рейтинг, путь по турнирам.
 */
require_once 'includes/auth.php';
require_once 'includes/helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/national_team_helpers.php';
require_once 'includes/flag_helpers.php';
require_once 'includes/money_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

$team_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($team_id <= 0) { pm5_error_page('Ошибка', 'Не указан ID сборной.'); exit; }

$team = pm5_nt_get_team($pdo, $team_id);
if (!$team) { pm5_error_page('Сборная не найдена', 'Сборная с таким ID не существует.'); exit; }

$user_id = (int)$_SESSION['user']['id'];
$is_admin = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');
$is_manager = ((int)$team['manager_id'] === $user_id);

// Тренер
$manager_name = '';
if ((int)$team['manager_id'] > 0) {
    $mst = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $mst->execute(array((int)$team['manager_id']));
    $manager_name = (string)$mst->fetchColumn();
}

$season_id = pm5_nt_active_season_id($pdo);
$squad = ($season_id) ? pm5_nt_get_squad($pdo, $team_id, $season_id) : array();

// Состав по линиям
$squad_by_line = array('GK' => array(), 'DEF' => array(), 'MID' => array(), 'ATT' => array());
foreach ($squad as $p) {
    $line = pm5_nt_position_line($p['position']);
    if (!isset($squad_by_line[$line])) $line = 'MID';
    $squad_by_line[$line][] = $p;
}

// Рейтинг (alltime + сезон)
$rt_all = pm5_get_rating_for($pdo, 'national_team', $team_id, array('scope' => 'alltime'));
$rt_season = $season_id ? pm5_get_rating_for($pdo, 'national_team', $team_id, array('scope' => 'season', 'season_id' => $season_id)) : null;

// Участие в соревнованиях
$comps = $pdo->prepare("
    SELECT c.id, c.name, c.status, c.season_id, s.name AS season_name
    FROM competition_participants cp
    JOIN competitions c ON c.id = cp.competition_id
    LEFT JOIN seasons s ON s.id = c.season_id
    WHERE cp.national_team_id = ?
    ORDER BY c.created_at DESC
");
$comps->execute(array($team_id));
$comps = $comps->fetchAll();

function nt_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo nt_h($team['name']); ?> — Сборная — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
  .nt-head { display:flex; align-items:center; gap:16px; margin-bottom:8px; }
  .nt-title { font-size:26px; font-weight:800; }
  .nt-sub { color:var(--text-muted); font-size:14px; }
  .nt-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:10px; margin:6px 0 4px; }
  .nt-kpi { background:var(--bg-glass-strong); border:1px solid rgba(255,255,255,0.08); border-radius:14px; padding:14px; }
  .nt-kpi .k { font-size:11px; color:var(--text-muted); text-transform:uppercase; letter-spacing:.05em; }
  .nt-kpi .v { font-size:22px; font-weight:800; font-family:var(--font-mono); margin-top:4px; }
  .nt-kpi .v.accent { color:var(--accent); }
  .nt-sqcols { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:12px; }
  .nt-sqline h4 { margin:0 0 6px; font-size:12px; font-weight:700; color:var(--accent); text-transform:uppercase; letter-spacing:.06em; }
  .nt-pl { display:flex; align-items:center; gap:8px; padding:6px 8px; border-radius:8px; background:rgba(255,255,255,0.03); margin-bottom:3px; font-size:13px; }
  .nt-pl .pos { font-family:var(--font-mono); font-size:10.5px; color:var(--text-muted); min-width:34px; }
  .nt-pl a { color:var(--text-main); }
  .nt-pl a:hover { color:var(--accent); }
  .nt-pl .club { margin-left:auto; font-size:11px; color:var(--text-muted); }
  .nt-goal-failed { color:var(--danger); font-size:12px; }
  .nt-comp-row { display:flex; align-items:center; gap:10px; padding:8px 0; border-bottom:1px solid rgba(255,255,255,0.05); }
  .nt-badge { font-size:11px; padding:2px 8px; border-radius:999px; background:rgba(255,255,255,0.06); color:var(--text-muted); }

  /* Состав — карточный вид (как в club.php) */
  .squad-groups { display: flex; flex-direction: column; gap: 24px; }
  .squad-group-head { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; }
  .squad-group-title { font-size: 13px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--accent, #b5ff3b); }
  .squad-group-count { font-size: 11px; font-weight: 700; color: var(--text-muted, #8b90a0); background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08); border-radius: 999px; padding: 1px 9px; }
  .squad-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
  .ppro { position: relative; background: linear-gradient(180deg, rgba(20,26,42,0.85), rgba(12,16,28,0.92)); border: 1px solid rgba(255,255,255,0.06); border-radius: 20px; overflow: hidden; transition: border-color .2s, transform .2s; }
  .ppro:hover { border-color: var(--border-glow); transform: translateY(-2px); }
  .ppro-hero { position: relative; display: flex; align-items: flex-end; gap: 8px; padding: 12px 16px 8px; min-height: 152px; background: radial-gradient(150px 120px at 28% 55%, rgba(181,255,59,0.10), transparent 70%); }
  .ppro-photo-link { display: block; line-height: 0; position: relative; z-index: 1; }
  .ppro-photo { width: 118px; height: 150px; object-fit: contain; object-position: bottom center; display: block; }
  .ppro-hd { flex: 1; text-align: right; position: relative; z-index: 1; padding-bottom: 4px; min-width: 0; }
  .ppro-name { display: block; font-size: 18px; font-weight: 800; color: var(--text-main, #f5f7ff); text-decoration: none; line-height: 1.12; letter-spacing: .2px; }
  .ppro-name:hover { color: var(--accent); }
  .ppro-pos { font-size: 17px; font-weight: 800; color: var(--accent); letter-spacing: 1.5px; margin-top: 6px; }
  .ppro-stats { padding: 4px 16px 14px; display: flex; flex-direction: column; }
  .ppro-row { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.05); }
  .ppro-row:last-child { border-bottom: none; }
  .ppro-ic { width: 38px; height: 38px; flex: 0 0 38px; display: flex; align-items: center; justify-content: center; border-radius: 50%; background: var(--accent-glow, rgba(181,255,59,0.12)); border: 1px solid var(--border-glow, rgba(181,255,59,0.25)); color: var(--accent); font-size: 15px; font-weight: 800; line-height: 1; }
  .ppro-k { flex: 1; color: var(--text-muted, #8b90a0); text-transform: uppercase; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; }
  .ppro-val { font-weight: 800; font-size: 15px; color: var(--text-main, #f5f7ff); text-align: right; white-space: nowrap; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container mc-container--mid">

    <div class="nt-head">
        <?php echo pm5_nt_logo_html($team, 48); ?>
        <div>
            <div class="nt-title"><?php echo nt_h($team['name']); ?></div>
            <div class="nt-sub">
                <?php if ($manager_name): ?>
                    <a href="profile.php?user_id=<?php echo (int)$team['manager_id']; ?>" style="color:var(--accent);font-weight:600;"><?php echo nt_h($manager_name); ?></a>
                <?php else: ?>
                    без тренера
                <?php endif; ?>
            </div>
        </div>
        <?php if ($is_manager || $is_admin): ?>
        <a class="btn" style="margin-left:auto;" href="national_squad.php<?php echo $is_admin && !$is_manager ? '?team_id=' . $team_id : ''; ?>"><i class="fas fa-list-check"></i> Заявка</a>
        <?php endif; ?>
    </div>

    <!-- Цель и рейтинг -->
    <div class="card">
        <div class="nt-kpis">
            <div class="nt-kpi">
                <div class="k">Цель сезона</div>
                <div class="v" style="font-size:16px;"><?php echo $team['goal_stage'] ? nt_h(pm5_nt_stage_label($team['goal_stage'])) : '—'; ?></div>
                <?php if ((int)$team['goal_failed'] === 1): ?><div class="nt-goal-failed">не выполнена</div><?php endif; ?>
            </div>
            <div class="nt-kpi">
                <div class="k">Рейтинг (всё время)</div>
                <div class="v accent"><?php echo $rt_all ? (int)$rt_all['points'] : 0; ?></div>
                <div class="k"><?php echo $rt_all ? ('#' . (int)$rt_all['rank'] . ' из ' . (int)$rt_all['total']) : 'нет матчей'; ?></div>
            </div>
            <?php if ($rt_season): ?>
            <div class="nt-kpi">
                <div class="k">Рейтинг (сезон)</div>
                <div class="v accent"><?php echo (int)$rt_season['points']; ?></div>
                <div class="k">#<?php echo (int)$rt_season['rank']; ?> из <?php echo (int)$rt_season['total']; ?></div>
            </div>
            <?php endif; ?>
            <?php if ($rt_all): ?>
            <div class="nt-kpi">
                <div class="k">Матчи (В-Н-П)</div>
                <div class="v" style="font-size:16px;"><?php echo (int)$rt_all['wins']; ?>-<?php echo (int)$rt_all['draws']; ?>-<?php echo (int)$rt_all['losses']; ?></div>
                <div class="k"><?php echo (int)$rt_all['matches_played']; ?> матчей</div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Трофеи -->
    <?php
    require_once 'includes/trophy_helpers.php';
    $nt_trophies = pm5_trophies_for_nt($pdo, $team_id);
    ?>
    <div class="card">
        <h3><i class="fas fa-trophy" style="color:#f6c94a;"></i> Трофеи<?php echo $nt_trophies ? ' (' . count($nt_trophies) . ')' : ''; ?></h3>
        <?php if (empty($nt_trophies)): ?>
            <div class="nt-sub">Трофеев пока нет.</div>
        <?php else: ?>
        <div class="trophy-grid">
            <?php foreach ($nt_trophies as $t): $tlogo = pm5_trophy_img($t); ?>
            <div class="trophy-item">
                <div class="trophy-ic"><?php if ($tlogo !== ''): ?><img src="<?php echo nt_h($tlogo); ?>" alt=""><?php else: ?><i class="fas fa-trophy"></i><?php endif; ?></div>
                <div>
                    <div class="trophy-name"><?php echo nt_h($t['comp_name']); ?></div>
                    <div class="trophy-sub2"><?php echo nt_h($t['season_name'] ? $t['season_name'] : ('Сезон ' . $t['season_id'])); ?><?php if (!empty($t['coach_name'])): ?> · <?php echo nt_h($t['coach_name']); ?><?php endif; ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <style>
    .trophy-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px;}
    .trophy-item{display:flex;align-items:center;gap:12px;padding:11px 13px;border:1px solid rgba(255,255,255,.07);border-radius:12px;background:rgba(255,255,255,.03);}
    .trophy-ic{width:42px;height:42px;flex:0 0 auto;display:grid;place-items:center;border-radius:10px;background:rgba(246,201,74,.12);color:#f6c94a;font-size:18px;}
    .trophy-ic img{width:34px;height:34px;object-fit:contain;}
    .trophy-name{font-weight:700;font-size:14px;line-height:1.2;}
    .trophy-sub2{font-size:11.5px;color:var(--muted);margin-top:3px;}
    </style>

    <!-- Состав сезона -->
    <div class="card">
        <h3><i class="fas fa-users"></i> Состав<?php echo $squad ? ' (' . count($squad) . ')' : ''; ?></h3>
        <?php if (!$season_id): ?>
            <div class="nt-sub">Нет активного сезона.</div>
        <?php elseif (!$squad): ?>
            <div class="nt-sub">Заявка на сезон ещё не сформирована.</div>
        <?php else: ?>
        <div class="squad-groups">
            <?php foreach (array('GK','DEF','MID','ATT') as $line): if (!$squad_by_line[$line]) continue; ?>
            <div class="squad-group">
                <div class="squad-group-head">
                    <span class="squad-group-title"><?php echo nt_h(pm5_nt_line_label($line)); ?></span>
                    <span class="squad-group-count"><?php echo count($squad_by_line[$line]); ?></span>
                </div>
                <div class="squad-grid">
                    <?php foreach ($squad_by_line[$line] as $p): ?>
                    <?php
                        $pid = (int)$p['player_id'];
                        if (!empty($p['id_sofifa']) && strlen((string)$p['id_sofifa']) >= 4) {
                            $sf_id = str_pad((string)$p['id_sofifa'], 6, '0', STR_PAD_LEFT);
                            $photo_src = "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf_id, 0, 3) . "/" . substr($sf_id, 3) . "/26_120.png");
                        } elseif (file_exists("img/players/" . $pid . ".png")) {
                            $photo_src = "img/players/" . $pid . ".png";
                        } else {
                            $photo_src = "img/players/default.png";
                        }
                    ?>
                    <div class="ppro" onclick="location.href='player.php?id=<?php echo $pid; ?>'" style="cursor:pointer;">
                        <div class="ppro-hero">
                            <a class="ppro-photo-link" href="player.php?id=<?php echo $pid; ?>" onclick="event.stopPropagation();">
                                <img class="ppro-photo" src="<?php echo nt_h($photo_src); ?>" alt="<?php echo nt_h($p['name']); ?>">
                            </a>
                            <div class="ppro-hd">
                                <a class="ppro-name" href="player.php?id=<?php echo $pid; ?>" onclick="event.stopPropagation();"><?php echo nt_h($p['name']); ?></a>
                                <div class="ppro-pos"><?php echo nt_h(pm5_display_position($p['position'])); ?></div>
                            </div>
                        </div>
                        <div class="ppro-stats">
                            <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-flag"></i></span><span class="ppro-k">Национальность</span><span class="ppro-val"><?php echo pm5_flag_html($p['nationality'], 'lg'); ?></span></div>
                            <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-calendar-days"></i></span><span class="ppro-k">Возраст</span><span class="ppro-val"><?php echo (int)$p['age']; ?></span></div>
                            <div class="ppro-row"><span class="ppro-ic"><i class="fa-solid fa-shield-halved"></i></span><span class="ppro-k">Клуб</span><span class="ppro-val" style="font-size:13px;"><?php echo $p['club_name'] ? nt_h($p['club_name']) : '—'; ?></span></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Путь по турнирам -->
    <?php if ($comps): ?>
    <div class="card">
        <h3><i class="fas fa-trophy"></i> Участие в турнирах</h3>
        <?php foreach ($comps as $c):
            $reached = ($c['status'] === 'finished') ? pm5_nt_reached_stage($pdo, $team_id, (int)$c['id']) : null;
        ?>
        <div class="nt-comp-row">
            <a href="competition.php?id=<?php echo (int)$c['id']; ?>"><?php echo nt_h($c['name']); ?></a>
            <span class="nt-badge"><?php echo nt_h($c['season_name']); ?></span>
            <?php if ($reached): ?><span class="nt-badge" style="color:var(--accent);">Достигнуто: <?php echo nt_h(pm5_nt_stage_label($reached)); ?></span><?php endif; ?>
            <span class="nt-badge" style="margin-left:auto;"><?php echo nt_h($c['status']); ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</div><!-- /.mc-container -->
</div><!-- /.page -->
</body>
</html>
