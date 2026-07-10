<?php
require_once 'includes/auth.php';      // $pdo + сессия
require_once 'includes/db_old.php';    // $db (для авто-всплывашек в хедере)
require_once 'includes/helpers.php';
require_once 'includes/trophy_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

function hf_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

pm5_trophies_ensure_schema($pdo);
$rows = $pdo->query("
    SELECT t.*, se.name AS season_name,
           c.name AS club_name, nt.name AS nt_name, nt.logo AS nt_logo, nt.country AS nt_country,
           u.username AS coach_name, u.id AS coach_id
    FROM trophies t
    LEFT JOIN seasons se ON se.id = t.season_id
    LEFT JOIN clubs c ON c.id = t.club_id
    LEFT JOIN national_teams nt ON nt.id = t.national_team_id
    LEFT JOIN users u ON u.id = t.user_id
    ORDER BY t.season_id DESC, t.comp_type, t.comp_name
")->fetchAll();

$by_season = array();
foreach ($rows as $r) {
    $k = (int)$r['season_id'];
    if (!isset($by_season[$k])) $by_season[$k] = array('name' => $r['season_name'] ? $r['season_name'] : ('Сезон ' . $k), 'items' => array());
    $by_season[$k]['items'][] = $r;
}
$page_title = 'Зал славы';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Зал славы — PM5</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*{box-sizing:border-box;}
body{margin:0;font-family:'Outfit',system-ui,sans-serif;color:#f3f6ff;}
.hf-wrap{max-width:1200px;margin:0 auto;padding:34px 24px 70px;position:relative;z-index:1;}
.hf-title{display:flex;align-items:center;gap:12px;font-size:26px;font-weight:800;margin:0 0 6px;}
.hf-title i{color:#f6c94a;}
.hf-lead{color:#8b93a7;font-size:14px;margin-bottom:26px;}
.hf-empty{color:#8b93a7;padding:40px;text-align:center;border:1px solid rgba(255,255,255,.07);border-radius:14px;background:rgba(255,255,255,.03);}
.hf-season{font-size:13px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#b5ff3b;margin:26px 0 12px;padding-bottom:8px;border-bottom:1px solid rgba(255,255,255,.08);}
.hf-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:14px;}
.hf-card{display:flex;flex-direction:column;align-items:center;text-align:center;gap:8px;padding:20px 16px;border:1px solid rgba(255,255,255,.07);border-radius:16px;background:linear-gradient(180deg,rgba(20,24,34,.7),rgba(12,16,24,.8));}
.hf-ic{width:64px;height:64px;display:grid;place-items:center;color:#f6c94a;font-size:30px;text-decoration:none;cursor:pointer;transition:transform .15s;}
.hf-ic:hover{transform:translateY(-2px);}
.hf-ic img{width:52px;height:52px;object-fit:contain;}
.hf-team-logo{height:42px;max-width:130px;object-fit:contain;vertical-align:middle;}
.hf-name{font-weight:800;font-size:15px;}
.hf-team a,.hf-team{font-size:13px;color:#f3f6ff;font-weight:600;text-decoration:none;}
.hf-team a:hover{color:#b5ff3b;}
.hf-coach{font-size:12px;color:#8b93a7;}
.hf-coach a{color:#8b93a7;text-decoration:none;}
.hf-coach a:hover{color:#b5ff3b;}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="hf-wrap">
  <h1 class="hf-title"><i class="fa-solid fa-trophy"></i> Зал славы</h1>
  <div class="hf-lead">Все трофеи лиги — по сезонам, с командой и тренером-победителем.</div>

  <?php if (empty($rows)): ?>
    <div class="hf-empty">Трофеев пока нет. Они появятся, когда соревнования завершатся.</div>
  <?php else: foreach ($by_season as $s): ?>
    <div class="hf-season"><?php echo hf_h($s['name']); ?></div>
    <div class="hf-grid">
      <?php foreach ($s['items'] as $t):
          $img = pm5_trophy_img($t);
          $team_logo_html = '';
          if ($t['club_name']) {
              $team_name = $t['club_name']; $team_link = 'club.php?club_id=' . (int)$t['club_id'];
              $clogo = 'uploads/logos/' . (int)$t['club_id'] . '.png';
              if (is_file(__DIR__ . '/' . $clogo)) $team_logo_html = '<img class="hf-team-logo" src="' . hf_h($clogo) . '" alt="' . hf_h($team_name) . '" title="' . hf_h($team_name) . '">';
          } elseif ($t['nt_name']) {
              $team_name = $t['nt_name']; $team_link = 'national_team.php?id=' . (int)$t['national_team_id'];
              if (function_exists('pm5_nt_logo_html')) $team_logo_html = pm5_nt_logo_html(array('name' => $t['nt_name'], 'logo' => $t['nt_logo'], 'country' => $t['nt_country']), 42);
          } else { $team_name = '—'; $team_link = ''; }
      ?>
      <div class="hf-card">
        <a class="hf-ic" href="competition.php?id=<?php echo (int)$t['competition_id']; ?>" title="Открыть «<?php echo hf_h($t['comp_name']); ?>»"><?php if ($img !== ''): ?><img src="<?php echo hf_h($img); ?>" alt=""><?php else: ?><i class="fa-solid fa-trophy"></i><?php endif; ?></a>
        <div class="hf-name"><?php echo hf_h($t['comp_name']); ?></div>
        <div class="hf-team">
          <?php if ($team_link): ?>
            <a href="<?php echo hf_h($team_link); ?>" title="<?php echo hf_h($team_name); ?>"><?php echo $team_logo_html !== '' ? $team_logo_html : hf_h($team_name); ?></a>
          <?php else: echo $team_logo_html !== '' ? $team_logo_html : hf_h($team_name); endif; ?>
        </div>
        <?php if (!empty($t['coach_name'])): ?>
          <div class="hf-coach"><a href="profile.php?user_id=<?php echo (int)$t['coach_id']; ?>"><?php echo hf_h($t['coach_name']); ?></a></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; endif; ?>
</div>
</body>
</html>
