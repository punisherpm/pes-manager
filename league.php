<?php
require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/db_old.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/money_helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die('Неверная лига');
}

$league_id = intval($_GET['id']);

$league_res = mysql_query("SELECT id, name FROM leagues WHERE id = $league_id", $db);
if (!$league_res || mysql_num_rows($league_res) == 0) {
    die('Неверная лига');
}
$league = mysql_fetch_assoc($league_res);

$res = mysql_query("
    SELECT c.id, c.name, c.budget, u.username AS manager_name,
           (SELECT COALESCE(SUM(p.salary), 0) FROM players p WHERE p.club_id = c.id) AS total_salary
    FROM clubs c
    LEFT JOIN users u ON u.club_id = c.id
    WHERE c.league_id = $league_id
    ORDER BY c.name
", $db);
$clubs = array();
if ($res) {
    while ($row = mysql_fetch_assoc($res)) {
        $clubs[] = $row;
    }
}

$league_logo = 'uploads/logos/league/' . $league_id . '.png';
$total = count($clubs);
$step = $total > 0 ? (360 / $total) : 0;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($league['name']); ?> — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root{
  --bg-page:#05060a;
  --bg-glass:rgba(16,19,32,0.55);
  --bg-glass-strong:rgba(16,19,32,0.78);
  --border-subtle:rgba(255,255,255,0.06);
  --border-glow:rgba(181,255,59,0.25);
  --text-main:#f5f7ff;
  --text-muted:#8b90a0;
  --muted:#8b90a0;
  --accent:#b5ff3b;
  --accent-soft:rgba(181,255,59,0.18);
  --accent-glow:rgba(181,255,59,0.08);
  --lime:#b5ff3b;
  --danger:#ff5c5c;
  --shadow-card:0 8px 32px rgba(0,0,0,0.4);
  --shadow-accent:0 4px 30px rgba(181,255,59,0.08);
  --radius-xl:24px;
  --radius-lg:18px;
  --radius-md:12px;
  --radius-sm:8px;
  --radius-pill:999px;
  --ease-out:cubic-bezier(0.22,1,0.36,1);
  --ease-spring:cubic-bezier(0.34,1.56,0.64,1);
  --font-display:'Outfit',system-ui,sans-serif;
  --font-mono:'JetBrains Mono',monospace;
}

*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{
  font-family:var(--font-display);
  background:var(--bg-page);
  color:var(--text-main);
  overflow-x:hidden;
  -webkit-font-smoothing:antialiased;
}

/* Ambient */
.ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden;}
.ambient::before{content:'';position:absolute;top:-30vh;left:-20vw;width:80vw;height:80vh;background:radial-gradient(ellipse,rgba(181,255,59,0.04)0%,transparent 70%);animation:drift 18s ease-in-out infinite alternate;}
.ambient::after{content:'';position:absolute;bottom:-20vh;right:-15vw;width:60vw;height:60vh;background:radial-gradient(ellipse,rgba(16,19,32,0.7)0%,transparent 70%);animation:drift 22s ease-in-out infinite alternate-reverse;}
@keyframes drift{0%{transform:translate(0,0)scale(1);}100%{transform:translate(60px,40px)scale(1.08);}}
.grain{position:fixed;inset:0;z-index:1;pointer-events:none;opacity:0.025;background-image:url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");background-size:128px;}

.page{position:relative;z-index:2;min-height:100vh;display:flex;flex-direction:column;}

/* Topbar nav */
.topbar-nav{
  position:sticky;top:0;z-index:100;
  display:flex;align-items:center;justify-content:space-between;
  padding:0 40px;height:60px;
  backdrop-filter:blur(30px)saturate(1.4);-webkit-backdrop-filter:blur(30px)saturate(1.4);
  background:rgba(5,6,10,0.7);border-bottom:1px solid var(--border-subtle);
}
.logo{display:flex;align-items:center;gap:10px;font-weight:700;font-size:15px;letter-spacing:0.08em;text-transform:uppercase;color:var(--text-muted);transition:color .3s var(--ease-out);text-decoration:none;border-bottom:none !important;}
.logo:hover{color:var(--text-main);border-bottom:none !important;}
.logo-mark{width:28px;height:28px;border-radius:8px;background:linear-gradient(135deg,var(--accent),#78c81f);display:grid;place-items:center;font-size:11px;font-weight:800;color:#05060a;letter-spacing:-0.02em;box-shadow:0 0 20px rgba(181,255,59,0.15);}
.topbar-tag{font-family:var(--font-mono);font-size:10px;font-weight:500;color:var(--accent);padding:3px 8px;border-radius:var(--radius-pill);border:1px solid rgba(181,255,59,0.2);background:rgba(181,255,59,0.06);letter-spacing:0.04em;}

a{color:var(--text-main);text-decoration:none;border-bottom:1px solid transparent;transition:border-color .2s;}
a:hover{border-bottom-color:rgba(181,255,59,0.45);}

.container{
  max-width:1200px;width:100%;margin:0 auto;padding:32px 24px 60px;
  animation:fadeUp .6s var(--ease-out) both;
}
@keyframes fadeUp{from{opacity:0;transform:translateY(20px);}to{opacity:1;transform:translateY(0);}}

/* Header */
.header{
  display:flex;align-items:center;justify-content:space-between;gap:16px;
  padding:0 0 24px;border-bottom:1px solid var(--border-subtle);margin-bottom:24px;
  flex-wrap:wrap;
}
h1{margin:0;font-size:26px;font-weight:800;letter-spacing:-0.01em;
  background:linear-gradient(135deg,var(--text-main)30%,var(--accent)100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.sub{margin:6px 0 0;color:var(--text-muted);font-size:13px;font-weight:400;}

.header-title-block{display:flex;align-items:center;gap:16px;}
.league-logo{width:64px;height:64px;object-fit:contain;filter:drop-shadow(0 6px 16px rgba(0,0,0,.4)) drop-shadow(0 0 24px rgba(181,255,59,0.08));flex-shrink:0;}
@media(max-width:820px){.league-logo{width:48px;height:48px;}}

.btn-back{
  display:inline-flex;align-items:center;gap:8px;
  padding:10px 16px;border-radius:var(--radius-md);
  border:1px solid var(--border-subtle);background:rgba(255,255,255,0.03);
  color:var(--text-muted);font-family:var(--font-display);font-weight:600;font-size:12px;
  cursor:pointer;transition:all .25s var(--ease-out);border-bottom:1px solid var(--border-subtle) !important;
}
.btn-back:hover{border-color:var(--border-glow) !important;border-bottom-color:var(--border-glow) !important;color:var(--text-main);background:rgba(181,255,59,0.04);transform:translateY(-1px);}
.btn-back i{font-size:11px;color:var(--accent);transition:transform .2s var(--ease-out);}
.btn-back:hover i{transform:translateX(-3px);}

/* Arena */
.arena-wrap{
  margin:0 auto;
  width:min(760px, 96vw);
  aspect-ratio:1/1;
  position:relative;
}
.center-league{
  position:absolute;left:50%;top:50%;transform:translate(-50%, -50%);
  width:124px;height:124px;
  display:flex;align-items:center;justify-content:center;
}
.center-league img{
  width:100%;height:100%;object-fit:contain;
  filter:drop-shadow(0 10px 24px rgba(0,0,0,.5)) drop-shadow(0 0 40px rgba(181,255,59,0.06));
}
.club-dot{
  position:absolute;
  width:74px;height:74px;
  display:flex;align-items:center;justify-content:center;flex-direction:column;gap:4px;
  text-decoration:none;border-bottom:none !important;
  transform:translate(-50%, -50%);
  transition:transform .3s var(--ease-spring);
}
.club-dot:hover{border-bottom:none !important;transform:translate(-50%, -50%) scale(1.1);}
.club-dot img{
  width:74px;height:74px;object-fit:contain;
  filter:drop-shadow(0 8px 16px rgba(0,0,0,.5));
  transition:filter .25s var(--ease-out);
}
.club-dot:hover img{
  filter:drop-shadow(0 10px 24px rgba(182,255,59,.2)) drop-shadow(0 0 12px rgba(182,255,59,.1));
}

/* Club list (below arena) */
.clubs-grid{
  display:grid;grid-template-columns:repeat(auto-fill, minmax(280px, 1fr));gap:12px;
  margin-top:32px;
}
.club-card{
  display:flex;align-items:center;gap:14px;
  padding:14px 16px;border-radius:var(--radius-lg);
  background:var(--bg-glass-strong);backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  border:1px solid var(--border-subtle);
  transition:all .25s var(--ease-out);position:relative;overflow:hidden;
  border-bottom:1px solid var(--border-subtle) !important;
}
.club-card::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.1),transparent);}
.club-card:hover{border-color:var(--border-glow) !important;border-bottom-color:var(--border-glow) !important;transform:translateY(-2px);box-shadow:var(--shadow-accent);}
.club-card-logo{width:42px;height:42px;flex:0 0 auto;display:flex;align-items:center;justify-content:center;}
.club-card-logo img{width:100%;height:100%;object-fit:contain;filter:drop-shadow(0 4px 8px rgba(0,0,0,.35));}
.club-card-info{min-width:0;flex:1;}
.club-card-name{font-weight:700;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.club-card-manager{font-size:12px;color:var(--text-muted);margin-top:2px;display:flex;align-items:center;gap:5px;}
.club-card-manager i{font-size:10px;color:var(--accent);opacity:.6;}
.no-manager{color:rgba(255,77,109,0.7);}
.club-card-finance{display:flex;gap:10px;margin-top:6px;font-size:11px;color:var(--text-muted);font-family:var(--font-mono);}
.club-card-finance .fin-item{display:inline-flex;align-items:center;gap:4px;}
.club-card-finance .fin-item i{font-size:9px;color:var(--accent);opacity:.7;}
.club-card-finance b{color:var(--text-main);font-weight:600;}

.empty{
  padding:32px;border-radius:var(--radius-lg);
  background:rgba(10,13,24,0.5);border:1px dashed rgba(255,255,255,0.08);
  color:var(--text-muted);font-size:14px;text-align:center;
}

@media(max-width:820px){
  .topbar-nav{padding:0 16px;height:52px;}
  .container{padding:20px 14px 40px;}
  .center-league{width:96px;height:96px;}
  .club-dot{width:56px;height:56px;}
  .club-dot img{width:56px;height:56px;}
  .clubs-grid{grid-template-columns:1fr;}
}
</style>
</head>

<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">

  <div class="container">
    <div class="header">
      <div class="header-title-block">
        <?php if (file_exists($league_logo)): ?>
          <img class="league-logo" src="<?php echo htmlspecialchars($league_logo); ?>" alt="<?php echo htmlspecialchars($league['name']); ?>">
        <?php endif; ?>
        <div>
          <h1><?php echo htmlspecialchars($league['name']); ?></h1>
          <?php
          $league_rating = pm5_get_rating_for($pdo, 'league', $league_id, array('scope' => 'alltime'));
          if ($league_rating):
          ?>
            <div class="sub">
              <a href="ratings.php?tab=league" style="color:#b5ff3b;text-decoration:none;">Рейтинг лиги: #<?php echo intval($league_rating['rank']); ?> из <?php echo intval($league_rating['total']); ?> · <?php echo intval($league_rating['points']); ?> очк.</a>
            </div>
          <?php endif; ?>
        </div>
      </div>
      <a class="btn-back" href="home.php">
        <i class="fas fa-arrow-left"></i>
        На главную
      </a>
    </div>

    <?php if ($total === 0): ?>
      <div class="empty">В этой лиге пока нет клубов.</div>
    <?php else: ?>
      <div class="clubs-grid">
        <?php foreach ($clubs as $club): ?>
          <a class="club-card" href="club.php?club_id=<?php echo intval($club['id']); ?>">
            <div class="club-card-logo">
              <img
                src="uploads/logos/<?php echo intval($club['id']); ?>.png"
                alt="<?php echo htmlspecialchars($club['name']); ?>"
                onerror="this.src='img/players/default.png'"
              >
            </div>
            <div class="club-card-info">
              <div class="club-card-name"><?php echo htmlspecialchars($club['name']); ?></div>
              <div class="club-card-manager <?php echo empty($club['manager_name']) ? 'no-manager' : ''; ?>">
                <i class="fas <?php echo empty($club['manager_name']) ? 'fa-user-slash' : 'fa-user-tie'; ?>"></i>
                <?php echo empty($club['manager_name']) ? 'Без тренера' : htmlspecialchars($club['manager_name']); ?>
              </div>
              <div class="club-card-finance">
                <span class="fin-item" title="Бюджет клуба">
                  <i class="fa-solid fa-sack-dollar"></i>
                  <b><?php echo pm5_format_millions($club['budget']); ?></b> млн
                </span>
                <span class="fin-item" title="Сумма зарплат">
                  <i class="fa-solid fa-money-bill-wave"></i>
                  <b><?php echo pm5_format_millions_precise(pm5_round_salary($club['total_salary'])); ?></b> млн
                </span>
              </div>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
