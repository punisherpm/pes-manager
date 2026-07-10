<?php
/**
 * Рейтинги — клубы, тренеры, лиги.
 * Табы: club | manager | league.
 * Scope: alltime | season (один) | multi (несколько сезонов).
 */
require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/flag_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$tab = isset($_GET['tab']) ? $_GET['tab'] : 'club';
if (!in_array($tab, array('club', 'manager', 'league', 'national_team'), true)) $tab = 'club';

$scope = isset($_GET['scope']) ? $_GET['scope'] : 'alltime';
if (!in_array($scope, array('alltime', 'season', 'multi'), true)) $scope = 'alltime';

// Список сезонов для селектора
$seasons = $pdo->query("SELECT id, name, status FROM seasons ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

$selected_season_id = isset($_GET['season_id']) ? intval($_GET['season_id']) : 0;
if (!$selected_season_id && $seasons) $selected_season_id = intval($seasons[0]['id']);

$selected_season_ids = array();
if (isset($_GET['season_ids']) && is_array($_GET['season_ids'])) {
    foreach ($_GET['season_ids'] as $sid) {
        $sid = intval($sid);
        if ($sid > 0) $selected_season_ids[] = $sid;
    }
}
if ($scope === 'multi' && !$selected_season_ids && $seasons) {
    // По умолчанию — все сезоны
    foreach ($seasons as $s) $selected_season_ids[] = intval($s['id']);
}

$opts = array('limit' => 200);
if ($scope === 'season') {
    $opts['scope'] = 'season';
    $opts['season_id'] = $selected_season_id;
} elseif ($scope === 'multi') {
    $opts['scope'] = 'multi';
    $opts['season_ids'] = $selected_season_ids;
} else {
    $opts['scope'] = 'alltime';
}

$rows = pm5_get_rating_top($pdo, $tab, $opts);

$tab_labels = array('club' => 'Клубы', 'manager' => 'Тренеры', 'league' => 'Лиги', 'national_team' => 'Сборные');
$tab_icons  = array('club' => 'fa-shield-halved', 'manager' => 'fa-user-tie', 'league' => 'fa-trophy', 'national_team' => 'fa-flag-checkered');

function ratings_url($params) {
    $base = $_GET;
    foreach ($params as $k => $v) $base[$k] = $v;
    // нормализация
    unset($base['season_ids']);
    if (isset($params['season_ids'])) $base['season_ids'] = $params['season_ids'];
    return 'ratings.php?' . http_build_query($base);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Рейтинги — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
.ratings-wrap { max-width: 1000px; margin: 30px auto; padding: 0 16px; }
.ratings-head { display: flex; align-items: baseline; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; }
.ratings-head h1 { font-family: 'Outfit', sans-serif; font-weight: 800; letter-spacing: -0.02em; color: #fff; margin: 0; font-size: 28px; }
.ratings-head .muted { color: #8b90a0; font-size: 13px; }
.ratings-tabs { display: flex; gap: 6px; margin-bottom: 14px; flex-wrap: wrap; }
.ratings-tab { padding: 10px 16px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.08); background: rgba(255,255,255,0.03); color: #c8ccd6; text-decoration: none; font-weight: 600; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; transition: all .15s; }
.ratings-tab:hover { background: rgba(255,255,255,0.06); color: #fff; }
.ratings-tab.active { background: rgba(181,255,59,0.12); color: #b6ff3b; border-color: rgba(181,255,59,0.3); }
.ratings-tab i { font-size: 13px; }

.ratings-filter { background: rgba(255,255,255,0.025); border: 1px solid rgba(255,255,255,0.06); border-radius: 12px; padding: 14px 16px; margin-bottom: 18px; display: flex; gap: 16px; flex-wrap: wrap; align-items: center; }
.ratings-filter label { font-size: 13px; color: #8b90a0; margin-right: 4px; }
.ratings-filter .scope-btns { display: inline-flex; gap: 4px; }
.ratings-filter .scope-btn { padding: 6px 12px; border-radius: 7px; border: 1px solid rgba(255,255,255,0.08); background: transparent; color: #c8ccd6; cursor: pointer; font-size: 13px; font-weight: 600; text-decoration: none; }
.ratings-filter .scope-btn.active { background: rgba(181,255,59,0.1); color: #b6ff3b; border-color: rgba(181,255,59,0.25); }
.ratings-filter select, .ratings-filter .multi-seasons { background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.1); color: #fff; padding: 6px 10px; border-radius: 7px; font-size: 13px; }
.ratings-filter .multi-seasons { display: inline-flex; gap: 8px; flex-wrap: wrap; max-width: 100%; }
.ratings-filter .multi-seasons label { color: #c8ccd6; cursor: pointer; user-select: none; display: inline-flex; align-items: center; gap: 4px; }
.ratings-filter button[type=submit] { background: rgba(181,255,59,0.15); border: 1px solid rgba(181,255,59,0.4); color: #b6ff3b; padding: 7px 14px; border-radius: 8px; font-weight: 600; cursor: pointer; font-size: 13px; }

.ratings-table { width: 100%; border-collapse: collapse; background: rgba(255,255,255,0.02); border-radius: 12px; overflow: hidden; }
.ratings-table th, .ratings-table td { padding: 12px 14px; text-align: left; border-bottom: 1px solid rgba(255,255,255,0.05); }
.ratings-table th { background: rgba(255,255,255,0.04); color: #8b90a0; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.05em; }
.ratings-table td { color: #e3e7ef; font-size: 14px; }
.ratings-table tr:last-child td { border-bottom: none; }
.ratings-table tr:hover td { background: rgba(255,255,255,0.025); }
.ratings-table .rank { font-family: 'JetBrains Mono', monospace; font-weight: 700; color: #b6ff3b; width: 50px; }
.ratings-table .rank.top1 { color: #ffd866; }
.ratings-table .rank.top2 { color: #c0c0c0; }
.ratings-table .rank.top3 { color: #cd7f32; }
.ratings-table .name { font-weight: 600; }
.ratings-table .name a { color: #e3e7ef; text-decoration: none; }
.ratings-table .name a:hover { color: #b6ff3b; }
.ratings-table .pts { font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 16px; color: #fff; }
.ratings-table .avg { font-family: 'JetBrains Mono', monospace; color: #8b90a0; }
.ratings-table .wdl { font-family: 'JetBrains Mono', monospace; color: #c8ccd6; font-size: 13px; }
.ratings-table .wdl .w { color: #b6ff3b; }
.ratings-table .wdl .d { color: #ffd866; }
.ratings-table .wdl .l { color: #ff5c5c; }
.ratings-table .logo { width: 28px; height: 28px; border-radius: 6px; object-fit: contain; vertical-align: middle; margin-right: 10px; }
.ratings-empty { padding: 40px; text-align: center; color: #8b90a0; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>

<div class="page">
<div class="ratings-wrap">

    <div class="ratings-head">
        <h1><i class="fas fa-ranking-star" style="color:#b6ff3b;margin-right:8px;"></i> Рейтинги</h1>
        <div class="muted">Чемпионат/кубок: победа +2, ничья +1 · ЕК: победа +3, ничья +2 · Тай-брейк: средние очки за матч</div>
    </div>

    <!-- Табы -->
    <div class="ratings-tabs">
        <?php foreach ($tab_labels as $key => $label):
            $url = ratings_url(array('tab' => $key));
            $cls = ($key === $tab) ? 'active' : '';
        ?>
            <a href="<?php echo htmlspecialchars($url); ?>" class="ratings-tab <?php echo $cls; ?>">
                <i class="fas <?php echo $tab_icons[$key]; ?>"></i>
                <?php echo htmlspecialchars($label); ?>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- Фильтр периода -->
    <form method="get" class="ratings-filter">
        <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
        <label>Период:</label>
        <div class="scope-btns">
            <?php foreach (array('alltime' => 'За всё время', 'season' => 'Один сезон', 'multi' => 'Несколько сезонов') as $sk => $sl):
                $u = ratings_url(array('scope' => $sk));
                $a = ($sk === $scope) ? 'active' : '';
            ?>
                <a href="<?php echo htmlspecialchars($u); ?>" class="scope-btn <?php echo $a; ?>"><?php echo htmlspecialchars($sl); ?></a>
            <?php endforeach; ?>
        </div>

        <?php if ($scope === 'season' && $seasons): ?>
            <label>Сезон:</label>
            <select name="season_id" onchange="this.form.submit()">
                <?php foreach ($seasons as $s): ?>
                    <option value="<?php echo intval($s['id']); ?>" <?php if (intval($s['id']) === $selected_season_id) echo 'selected'; ?>>
                        <?php echo htmlspecialchars($s['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($scope === 'multi' && $seasons): ?>
            <label>Сезоны:</label>
            <div class="multi-seasons">
                <?php foreach ($seasons as $s):
                    $sid = intval($s['id']);
                    $checked = in_array($sid, $selected_season_ids) ? 'checked' : '';
                ?>
                    <label>
                        <input type="checkbox" name="season_ids[]" value="<?php echo $sid; ?>" <?php echo $checked; ?>>
                        <?php echo htmlspecialchars($s['name']); ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <button type="submit">Применить</button>
        <?php endif; ?>
    </form>

    <!-- Таблица -->
    <?php if (!$rows): ?>
        <div class="ratings-empty">
            <i class="fas fa-chart-line" style="font-size: 40px; color: rgba(255,255,255,0.1); margin-bottom: 12px;"></i>
            <div>Нет данных за выбранный период.</div>
        </div>
    <?php else: ?>
        <table class="ratings-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th><?php echo htmlspecialchars($tab_labels[$tab]); ?></th>
                    <th style="text-align:right">Очки</th>
                    <th style="text-align:right">Матчи</th>
                    <th>В-Н-П</th>
                    <th style="text-align:right">Ср. очк.</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
                $rank = intval($r['rank']);
                $rank_cls = ($rank === 1) ? 'top1' : (($rank === 2) ? 'top2' : (($rank === 3) ? 'top3' : ''));
                $name = htmlspecialchars(isset($r['name']) ? $r['name'] : ('#' . intval($r['subject_id'])));
                $href = null;
                if ($tab === 'club')  $href = 'club.php?club_id=' . intval($r['subject_id']);
                if ($tab === 'league')$href = 'league.php?id=' . intval($r['subject_id']);
                if ($tab === 'national_team') $href = 'national_team.php?id=' . intval($r['subject_id']);
                // тренер — публичной страницы нет, ссылаемся в profile.php (только свой) — оставим без ссылки
            ?>
                <tr>
                    <td class="rank <?php echo $rank_cls; ?>"><?php echo $rank; ?></td>
                    <td class="name">
                        <?php if ($tab === 'club'): ?>
                            <img class="logo" src="uploads/logos/<?php echo intval($r['subject_id']); ?>.png" onerror="this.onerror=null;this.src='uploads/logos/default.png';" alt="">
                        <?php elseif ($tab === 'national_team'): ?>
                            <span style="margin-right:10px;vertical-align:middle;"><?php echo pm5_flag_html(isset($r['country']) ? $r['country'] : '', 'md'); ?></span>
                        <?php elseif ($tab === 'league'):
                            $league_logo = 'uploads/logos/league/' . intval($r['subject_id']) . '.png';
                            if (file_exists($league_logo)): ?>
                            <img class="logo" src="<?php echo htmlspecialchars($league_logo); ?>" onerror="this.style.display='none';" alt="">
                        <?php endif; endif; ?>
                        <?php if ($href): ?><a href="<?php echo htmlspecialchars($href); ?>"><?php echo $name; ?></a><?php else: ?><?php echo $name; ?><?php endif; ?>
                    </td>
                    <td style="text-align:right" class="pts"><?php echo intval($r['points']); ?></td>
                    <td style="text-align:right"><?php echo intval($r['matches_played']); ?></td>
                    <td class="wdl">
                        <span class="w"><?php echo intval($r['wins']); ?></span>-<span class="d"><?php echo intval($r['draws']); ?></span>-<span class="l"><?php echo intval($r['losses']); ?></span>
                    </td>
                    <td style="text-align:right" class="avg"><?php echo number_format((float)$r['avg_points'], 2, '.', ''); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

</div>
</div>
</body>
</html>
