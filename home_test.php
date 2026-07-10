<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/check_transfer_window.php';
require_once 'includes/flag_helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

$user_id = $_SESSION['user']['id'];
$club_id = intval($_SESSION['user']['club_id']);
$now = date('Y-m-d H:i:s');

// Получаем бюджет
$club_query = mysql_query("SELECT budget FROM clubs WHERE id = $club_id", $db);
$club = mysql_fetch_assoc($club_query);

// Объявление о трансферном окне (активное или ближайшее)
$pm5_tw_announce = null;
$pm5_tw_active = pm5_get_current_window(); // активное (или живущее в 10-мин режиме)
$pm5_tw_now = time();
if ($pm5_tw_active && $pm5_tw_now >= $pm5_tw_active['start_ts']) {
    // Активное ТО
    $phase_now = '';
    if ($pm5_tw_now < pm5_buyout_draft_deadline_ts($pm5_tw_active)) {
        $phase_now = 'Драфты и выкупы (до ' . pm5_format_dt(pm5_buyout_draft_deadline_ts($pm5_tw_active), 'd.m H:i') . ')';
    } elseif ($pm5_tw_now < pm5_loan_exchange_deadline_ts($pm5_tw_active)) {
        $phase_now = 'Аренды и обмены (до ' . pm5_format_dt(pm5_loan_exchange_deadline_ts($pm5_tw_active), 'd.m H:i') . ')';
    } else {
        $phase_now = 'Завершается (10-минутный режим аукционов)';
    }
    $pm5_tw_announce = array(
        'state' => 'active',
        'name' => $pm5_tw_active['name'],
        'start_ts' => $pm5_tw_active['start_ts'],
        'end_ts' => $pm5_tw_active['end_ts'],
        'phase_now' => $phase_now,
    );
} else {
    // Ближайшее будущее ТО
    $res_next = mysql_query("SELECT id, name, start_time, end_time FROM transfer_windows WHERE start_time > NOW() ORDER BY start_time ASC LIMIT 1", $db);
    if ($res_next && mysql_num_rows($res_next) > 0) {
        $row_next = mysql_fetch_assoc($res_next);
        $st_ts = strtotime($row_next['start_time']);
        $en_ts = strtotime($row_next['end_time']);
        $secs = $st_ts - $pm5_tw_now;
        $days = (int)floor($secs / 86400);
        $hours = (int)floor(($secs % 86400) / 3600);
        $pm5_tw_announce = array(
            'state' => 'upcoming',
            'name' => $row_next['name'],
            'start_ts' => $st_ts,
            'end_ts' => $en_ts,
            'countdown' => ($days > 0 ? $days . ' д. ' : '') . $hours . ' ч.',
        );
    }
}

// Календарь активного сезона
$season_calendar = array();
$season_calendar_name = '';
$season_calendar_active_id = 0;
$sc_season_res = mysql_query("SELECT id, name FROM seasons WHERE status = 'active' ORDER BY id DESC LIMIT 1", $db);
if ($sc_season_res && mysql_num_rows($sc_season_res) > 0) {
    $sc_season = mysql_fetch_assoc($sc_season_res);
    $sc_season_id = intval($sc_season['id']);
    $season_calendar_name = $sc_season['name'];
    $sc_weeks_res = mysql_query("
        SELECT id, week_number, date_from, date_to, description
        FROM season_weeks
        WHERE season_id = $sc_season_id
        ORDER BY week_number ASC
    ", $db);
    $sc_today = date('Y-m-d');
    if ($sc_weeks_res) {
        while ($w = mysql_fetch_assoc($sc_weeks_res)) {
            $w['is_current'] = ($sc_today >= $w['date_from'] && $sc_today <= $w['date_to']);
            $w['is_past'] = ($sc_today > $w['date_to']);
            if ($w['is_current']) {
                $season_calendar_active_id = intval($w['id']);
            }
            $season_calendar[] = $w;
        }
    }
}

function pm5_format_week_range($from, $to) {
    static $months = array(
        1=>'янв',2=>'фев',3=>'мар',4=>'апр',5=>'мая',6=>'июн',
        7=>'июл',8=>'авг',9=>'сен',10=>'окт',11=>'ноя',12=>'дек'
    );
    $f = strtotime($from);
    $t = strtotime($to);
    if (!$f || !$t) return '';
    $df = (int)date('j', $f); $mf = (int)date('n', $f);
    $dt = (int)date('j', $t); $mt = (int)date('n', $t);
    if ($mf === $mt) return $df . '–' . $dt . ' ' . $months[$mt];
    return $df . ' ' . $months[$mf] . ' – ' . $dt . ' ' . $months[$mt];
}

function exchange_players_names($csv_ids, $db) {
    $ids = array();
    foreach (explode(',', (string)$csv_ids) as $id) {
        $id = intval(trim($id));
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    if (empty($ids)) return '—';

    $names = array();
    foreach ($ids as $id) {
        $r = mysql_query("SELECT name FROM players WHERE id = $id LIMIT 1", $db);
        if ($r && mysql_num_rows($r) > 0) {
            $row = mysql_fetch_assoc($r);
            $names[] = $row['name'];
        }
    }

    return empty($names) ? '—' : implode(', ', $names);
}

// 7.2 — Матч-центр: виджеты для главной
$home_next_match = null;
$home_recent_results = array();
$home_standing = null;
try {
    // 7.2.1 Ближайший матч
    $hm_stmt = $pdo->prepare("
        SELECT m.id, m.scheduled_date, m.status,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id,
               c.name AS comp_name, cr.name AS round_name, cr.deadline
        FROM matches m
        JOIN clubs h ON h.id = m.home_club_id
        JOIN clubs a ON a.id = m.away_club_id
        JOIN competitions c ON c.id = m.competition_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE (m.home_club_id = ? OR m.away_club_id = ?)
          AND m.status = 'scheduled'
        ORDER BY m.scheduled_date IS NULL, m.scheduled_date ASC, m.id ASC
        LIMIT 1
    ");
    $hm_stmt->execute(array($club_id, $club_id));
    $home_next_match = $hm_stmt->fetch();

    // 7.2.2 Последние 5 результатов
    $hr_stmt = $pdo->prepare("
        SELECT m.id, m.home_score, m.away_score, m.status,
               h.name AS home_name, h.id AS home_id, a.name AS away_name, a.id AS away_id
        FROM matches m
        JOIN clubs h ON h.id = m.home_club_id
        JOIN clubs a ON a.id = m.away_club_id
        WHERE (m.home_club_id = ? OR m.away_club_id = ?)
          AND m.status IN ('played','technical_home','technical_away','technical_both')
        ORDER BY m.played_date DESC, m.id DESC
        LIMIT 5
    ");
    $hr_stmt->execute(array($club_id, $club_id));
    $home_recent_results = $hr_stmt->fetchAll();

    // 7.2.3 Позиция в основном соревновании (первое активное лигового типа)
    $hs_stmt = $pdo->prepare("
        SELECT cs.position, cs.played, cs.points, cs.won, cs.drawn, cs.lost,
               cs.goals_for, cs.goals_against, cs.form,
               c.name AS comp_name, c.id AS comp_id,
               (SELECT COUNT(*) FROM competition_standings cs2 WHERE cs2.competition_id = cs.competition_id AND (cs2.group_name <=> cs.group_name)) AS total_teams
        FROM competition_standings cs
        JOIN competitions c ON c.id = cs.competition_id
        JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
        WHERE cs.club_id = ? AND c.status = 'active' AND c.type IN ('league','group_knockout')
        ORDER BY c.type = 'league' DESC, c.id ASC
        LIMIT 1
    ");
    $hs_stmt->execute(array($club_id));
    $home_standing = $hs_stmt->fetch();
} catch (Exception $e) {}

?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Центр управления клубом</title>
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

/* League links */
.league-links{margin:0 0 24px;display:flex;flex-wrap:wrap;justify-content:center;gap:10px;}
.league-link{
  display:inline-flex;align-items:center;justify-content:center;
  padding:10px 14px;border-radius:var(--radius-lg);
  background:var(--bg-glass-strong);backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  border:1px solid var(--border-subtle);
  transition:all .25s var(--ease-out);
}
.league-link img{height:42px;width:42px;object-fit:contain;display:block;}
.league-link:hover{transform:translateY(-2px);border-color:var(--border-glow);box-shadow:var(--shadow-accent);border-bottom-color:var(--border-glow) !important;}

/* Header bar */
.topbar{
  display:flex;align-items:flex-start;justify-content:space-between;gap:16px;
  padding:0 0 24px;border-bottom:1px solid var(--border-subtle);margin-bottom:24px;
}
h1{margin:0;font-size:26px;font-weight:800;letter-spacing:-0.01em;
  background:linear-gradient(135deg,var(--text-main)30%,var(--accent)100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.sub{margin:6px 0 0;color:var(--text-muted);font-size:13px;font-weight:400;}

/* Budget */
.budget-wrap{display:flex;align-items:center;gap:10px;}
.club-logo{width:48px;height:48px;border-radius:var(--radius-md);background:transparent;border:none;display:flex;align-items:center;justify-content:center;overflow:hidden;flex:0 0 auto;}
.club-logo img{width:100%;height:100%;object-fit:cover;display:block;}
.club-logo .fallback{color:var(--accent);font-size:20px;line-height:1;}
.budget{
  text-align:right;white-space:nowrap;padding:14px 16px;border-radius:var(--radius-lg);
  background:var(--bg-glass-strong);backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  border:1px solid var(--border-subtle);position:relative;overflow:hidden;
}
.budget::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.15),transparent);}
.budget .label{display:block;font-size:10px;text-transform:uppercase;letter-spacing:0.08em;color:var(--accent);font-weight:500;}
.budget .value{display:block;margin-top:4px;font-weight:700;font-size:15px;}
.budget .value b{color:var(--text-main);}

@media(max-width:900px){.topbar{flex-direction:column;align-items:stretch;}.budget-wrap{justify-content:flex-start;}.budget{text-align:left;}}

/* Grid */
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:24px;}
@media(max-width:900px){.grid{grid-template-columns:1fr;}}

/* Panels */
.panel{
  border-radius:var(--radius-xl);background:var(--bg-glass-strong);
  backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);
  border:1px solid var(--border-subtle);padding:20px;box-shadow:var(--shadow-card);
  position:relative;overflow:hidden;
}
.panel::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(181,255,59,0.15),transparent);}

.panel-header{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;}
.panel-title{margin:0;font-size:15px;color:var(--text-main);font-weight:700;letter-spacing:0.01em;}

.clear-btn{
  padding:6px 10px;font-size:11px;font-family:var(--font-display);font-weight:600;
  border-radius:var(--radius-sm);border:1px solid rgba(181,255,59,0.25);
  background:rgba(181,255,59,0.06);color:var(--accent);cursor:pointer;
  transition:all .25s var(--ease-out);user-select:none;
}
.clear-btn:hover{background:rgba(181,255,59,0.12);box-shadow:var(--shadow-accent);border-color:rgba(181,255,59,0.4);}
.clear-btn:active{transform:scale(.97);}

/* List items */
.list{list-style:none;padding:0;margin:0;display:flex;flex-direction:column;gap:8px;}
.panel .list{max-height:320px;overflow-y:auto;padding-right:6px;}
.panel .list::-webkit-scrollbar{width:4px;}
.panel .list::-webkit-scrollbar-track{background:transparent;}
.panel .list::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.06);border-radius:4px;}
.panel .list::-webkit-scrollbar-thumb:hover{background:rgba(255,255,255,0.12);}
.panel .list{scrollbar-width:thin;scrollbar-color:rgba(255,255,255,0.06) transparent;}

.item{
  display:flex;align-items:flex-start;gap:10px;
  padding:12px 14px;border-radius:var(--radius-md);
  background:rgba(10,13,24,0.7);border:1px solid rgba(255,255,255,0.06);
  transition:all .25s var(--ease-out);
}
.item:hover{background:rgba(14,18,30,0.85);border-color:rgba(255,255,255,0.1);transform:translateX(2px);}

.icon{
  width:28px;height:28px;border-radius:var(--radius-sm);
  display:flex;align-items:center;justify-content:center;
  background:rgba(181,255,59,0.1);border:1px solid rgba(181,255,59,0.2);flex:0 0 auto;
}
.icon i{color:var(--accent);font-size:12px;}

.item .text{line-height:1.5;font-size:13px;color:#dde2f0;}
.item .text a{color:#fff;font-weight:600;border-bottom-color:rgba(181,255,59,0.25);}
.item .text a:hover{border-bottom-color:rgba(181,255,59,0.6);}
.muted{color:#9ba3b8;}

.item.exchange-incoming{border-color:rgba(181,255,59,0.35);box-shadow:inset 0 0 0 1px rgba(181,255,59,0.06);}
.item.exchange-incoming .icon{background:rgba(181,255,59,0.12);border-color:rgba(181,255,59,0.3);}
.item.exchange-incoming .text b{color:var(--accent);}

/* Buyout alert — critical, eye-catching */
.item.buyout-alert{
  position:relative;
  align-items:center;
  padding:14px 16px;
  background:linear-gradient(135deg,rgba(255,92,92,0.18) 0%,rgba(255,159,67,0.12) 100%);
  border:1px solid rgba(255,92,92,0.55);
  box-shadow:0 0 0 1px rgba(255,92,92,0.18) inset,0 0 24px rgba(255,92,92,0.18);
  animation:buyoutPulse 2.2s ease-in-out infinite;
}
.item.buyout-alert:hover{transform:translateX(2px);}
.item.buyout-alert .icon{
  width:36px;height:36px;
  background:radial-gradient(circle at 30% 30%,#ff7a5c,#ff5c5c 70%);
  border:1px solid rgba(255,92,92,0.7);
  box-shadow:0 0 14px rgba(255,92,92,0.55);
  animation:buyoutIconPulse 1.6s ease-in-out infinite;
}
.item.buyout-alert .icon i{color:#fff;font-size:14px;text-shadow:0 0 8px rgba(255,255,255,0.4);}
.item.buyout-alert .text{font-size:13px;color:#fff;line-height:1.5;}
.item.buyout-alert .text b{
  display:block;font-size:11px;font-weight:800;letter-spacing:0.14em;text-transform:uppercase;
  color:#ff9f43;margin-bottom:4px;text-shadow:0 0 12px rgba(255,159,67,0.5);
}
.item.buyout-alert .text a{color:#fff;font-weight:700;border-bottom-color:rgba(255,159,67,0.6);}
.item.buyout-alert .text a:hover{border-bottom-color:#ff9f43;}
.item.buyout-alert .muted{color:#ffd8a8;}
@keyframes buyoutPulse{
  0%,100%{box-shadow:0 0 0 1px rgba(255,92,92,0.18) inset,0 0 24px rgba(255,92,92,0.18);}
  50%{box-shadow:0 0 0 1px rgba(255,92,92,0.35) inset,0 0 32px rgba(255,92,92,0.4);}
}
@keyframes buyoutIconPulse{
  0%,100%{transform:scale(1);box-shadow:0 0 14px rgba(255,92,92,0.55);}
  50%{transform:scale(1.08);box-shadow:0 0 22px rgba(255,92,92,0.85);}
}

.exchange-actions{margin-top:8px;}
.exchange-actions .btn{padding:7px 12px;font-size:11px;}

.empty{
  padding:14px;border-radius:var(--radius-md);
  background:rgba(10,13,24,0.5);border:1px dashed rgba(255,255,255,0.08);
  color:#9ba3b8;font-size:13px;
}

.fade-out{opacity:0;transform:translateY(6px);filter:blur(1px);}

/* Navigation tiles */
.nav{margin-bottom:24px;display:grid;grid-template-columns:repeat(12,1fr);gap:10px;}
.nav a{
  grid-column:span 4;position:relative;border-radius:var(--radius-lg);
  padding:16px;background:var(--bg-glass-strong);
  backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  border:1px solid var(--border-subtle);overflow:hidden;
  display:flex;align-items:center;gap:12px;
  transition:all .3s var(--ease-out);border-bottom:1px solid var(--border-subtle) !important;
}
.nav a::before{
  content:"";position:absolute;inset:-1px;
  background:radial-gradient(220px 140px at 20% 20%,rgba(181,255,59,0.1),transparent 60%);
  opacity:0;transition:opacity .3s;pointer-events:none;
}
.nav a:hover{transform:translateY(-2px);border-color:var(--border-glow) !important;box-shadow:var(--shadow-accent);}
.nav a:hover::before{opacity:1;}

.nav .tile-ico{
  width:40px;height:40px;border-radius:var(--radius-md);
  display:flex;align-items:center;justify-content:center;
  background:var(--accent-glow);border:1px solid rgba(181,255,59,0.15);flex:0 0 auto;
}
.nav .tile-ico i{color:var(--accent);font-size:16px;}
.nav .tile-text{min-width:0;display:flex;flex-direction:column;gap:3px;}
.nav .tile-title{font-weight:700;font-size:13px;letter-spacing:0.01em;color:var(--text-main);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.nav .tile-sub{font-size:11px;color:var(--text-muted);font-weight:400;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}

.nav a.admin{border-color:rgba(255,92,92,0.2) !important;background:rgba(255,92,92,0.04);}
.nav a.admin .tile-ico{background:rgba(255,92,92,0.06);border-color:rgba(255,92,92,0.18);}
.nav a.admin .tile-ico i{color:#ff5c5c;}
.nav a.admin:hover{box-shadow:0 4px 20px rgba(255,92,92,0.1);border-color:rgba(255,92,92,0.4) !important;}

@media(max-width:1100px){.nav a{grid-column:span 6;}}
@media(max-width:720px){.nav a{grid-column:span 12;}}

/* Search */
.search{border-top:1px solid var(--border-subtle);padding-top:16px;}
.search form{display:flex;gap:10px;align-items:center;justify-content:flex-end;flex-wrap:wrap;}
.input{
  padding:12px 16px;width:min(360px,100%);border-radius:var(--radius-md);
  border:1px solid var(--border-subtle);background:rgba(255,255,255,0.03);
  color:var(--text-main);font-family:var(--font-display);font-size:14px;
  outline:none;transition:border-color .3s,box-shadow .3s;
}
.input::placeholder{color:rgba(139,144,160,0.5);font-weight:300;}
.input:focus{border-color:var(--border-glow);box-shadow:0 0 0 3px var(--accent-soft);}

.btn{
  padding:12px 16px;border-radius:var(--radius-md);
  border:1px solid rgba(181,255,59,0.3);background:rgba(181,255,59,0.1);
  color:var(--accent);font-family:var(--font-display);font-weight:600;font-size:12px;
  letter-spacing:0.04em;cursor:pointer;transition:all .25s var(--ease-out);
}
.btn:hover{transform:translateY(-1px);border-color:rgba(181,255,59,0.55);box-shadow:0 4px 20px rgba(181,255,59,0.12);}
.btn:active{transform:translateY(0);}

/* Modal */
.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,0.6);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);z-index:9999;}
.modal-card{
  width:min(520px,calc(100% - 28px));margin:90px auto;
  border-radius:var(--radius-xl);
  background:linear-gradient(180deg,rgba(16,19,32,0.96),rgba(10,12,20,0.98));
  border:1px solid rgba(255,255,255,0.08);
  box-shadow:0 24px 80px rgba(0,0,0,0.6);padding:24px;
  animation:modalPop .35s var(--ease-spring) both;
}
@keyframes modalPop{from{opacity:0;transform:scale(0.92)translateY(10px);}to{opacity:1;transform:scale(1)translateY(0);}}
.modal-title{margin:0;font-size:18px;font-weight:700;}
.modal-sub{margin-top:8px;color:var(--text-muted);font-size:13px;}
.modal-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:16px;}

/* Transfer window announcement */
.tw-announce{
  --tw-accent: var(--accent);
  background:var(--bg-glass-strong);
  border:1px solid var(--border-subtle);
  border-left:2px solid var(--tw-accent);
  border-radius:var(--radius-lg);
  backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  box-shadow:var(--shadow-card);
  margin-bottom:16px;padding:14px 18px;
  max-width:560px;
}
.tw-announce.is-upcoming{--tw-accent:#7cb6ff;}
.tw-announce-head{
  display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;
  padding-bottom:10px;margin-bottom:10px;cursor:pointer;user-select:none;
  border-bottom:1px solid rgba(255,255,255,0.05);
}
.tw-announce.is-collapsed .tw-announce-head{padding-bottom:0;margin-bottom:0;border-bottom-color:transparent;}
.tw-announce.is-collapsed .tw-announce-phase-now,
.tw-announce.is-collapsed .tw-phases{display:none;}
.tw-chevron{margin-left:6px;color:var(--text-muted);font-size:10px;transition:transform .3s var(--ease-out);}
.tw-announce.is-collapsed .tw-chevron{transform:rotate(-90deg);}
.tw-announce-state{
  font-size:9px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;
  color:var(--tw-accent);opacity:0.85;
}
.tw-announce-name{font-size:18px;font-weight:700;color:var(--text-main);letter-spacing:0.01em;}
.tw-announce-meta{margin-left:auto;font-size:11px;color:var(--text-muted);font-family:var(--font-mono);letter-spacing:0.02em;}
.tw-announce-phase-now{
  font-size:12px;color:var(--text-muted);margin-bottom:10px;
  display:flex;align-items:center;gap:8px;
}
.tw-announce-phase-now::before{content:'';width:6px;height:6px;border-radius:50%;background:var(--tw-accent);box-shadow:0 0 8px var(--tw-accent);}
.tw-announce-phase-now b{color:var(--text-main);font-weight:600;}
.tw-phases{display:flex;flex-direction:column;gap:6px;}
.tw-phase-row{
  display:flex;align-items:baseline;justify-content:space-between;gap:14px;
  font-size:12px;line-height:1.4;
}
.tw-phase-label{color:var(--text-muted);}
.tw-phase-time{color:var(--text-main);font-family:var(--font-mono);font-size:11.5px;letter-spacing:0.02em;white-space:nowrap;}
.tw-phase-note{font-size:10px;color:var(--text-muted);opacity:0.7;margin-left:6px;}

/* Top row: TO announcement + season calendar side by side */
.home-top-row{
  display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px;align-items:stretch;
}
.home-top-row .tw-announce{margin-bottom:0;flex:1 1 320px;max-width:none;}
.home-top-row .season-calendar{margin-bottom:0;flex:1 1 320px;}

/* Season calendar — same style as tw-announce */
.season-calendar{
  --sc-accent:#7cb6ff;
  background:var(--bg-glass-strong);
  border:1px solid var(--border-subtle);
  border-left:2px solid var(--sc-accent);
  border-radius:var(--radius-lg);
  backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);
  box-shadow:var(--shadow-card);
  padding:14px 18px;display:flex;flex-direction:column;
}
.sc-header{
  display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;
  padding-bottom:10px;margin-bottom:10px;cursor:pointer;user-select:none;
  border-bottom:1px solid rgba(255,255,255,0.05);
}
.season-calendar.is-collapsed .sc-header{padding-bottom:0;margin-bottom:0;border-bottom-color:transparent;}
.season-calendar.is-collapsed .sc-body{display:none;}
.sc-chevron{margin-left:6px;color:var(--text-muted);font-size:10px;transition:transform .3s var(--ease-out);}
.season-calendar.is-collapsed .sc-chevron{transform:rotate(-90deg);}
.sc-label{font-size:9px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;color:var(--sc-accent);opacity:0.85;}
.sc-name{font-size:18px;font-weight:700;color:var(--text-main);letter-spacing:0.01em;}
.sc-meta{margin-left:auto;font-size:11px;color:var(--text-muted);font-family:var(--font-mono);letter-spacing:0.02em;}
.sc-body{max-height:240px;overflow-y:auto;}
.sc-body::-webkit-scrollbar{width:6px;}
.sc-body::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.08);border-radius:3px;}
.sc-list{list-style:none;padding:0;margin:0;display:flex;flex-direction:column;gap:6px;}
.sc-week{
  display:flex;align-items:baseline;gap:10px;
  font-size:12px;line-height:1.4;padding:0;
}
.sc-week-num{
  font-family:var(--font-mono);font-size:11px;font-weight:600;
  color:var(--text-muted);min-width:54px;white-space:nowrap;
}
.sc-week-range{
  font-family:var(--font-mono);font-size:11.5px;color:var(--text-main);
  white-space:nowrap;letter-spacing:0.02em;
}
.sc-week-desc{
  font-size:11.5px;color:var(--text-muted);flex:1;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
}
.sc-week.is-past{opacity:0.4;}
.sc-week.is-current .sc-week-num{color:var(--sc-accent);font-weight:700;}
.sc-week.is-current .sc-week-range{color:var(--sc-accent);font-weight:700;}
.sc-week.is-current::before{
  content:'';width:6px;height:6px;border-radius:50%;
  background:var(--sc-accent);box-shadow:0 0 8px var(--sc-accent);
  align-self:center;margin-right:-4px;
}
.sc-empty{color:var(--text-muted);font-size:12px;text-align:center;padding:10px 0;}

@media(max-width:820px){
  .topbar-nav{padding:0 16px;height:52px;}
  .container{padding:20px 14px 40px;}
}
</style>
</head>

<body>
<?php require_once 'includes/nav.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">
  <header class="topbar-nav">
    <div class="logo">
      <div class="logo-mark">PM5</div>
      pm5online.ru
    </div>
    <span class="topbar-tag">home</span>
  </header>

  <div class="container">

    <div class="league-links" aria-label="Лиги">
      <a class="league-link" href="https://pm5online.ru/pes-manager/league.php?id=1" title="Английская Премьер-лига">
        <img src="https://pm5online.ru/files/epl.png" alt="EPL">
      </a>
      <a class="league-link" href="https://pm5online.ru/pes-manager/league.php?id=2" title="Ла Лига">
        <img src="https://pm5online.ru/files/laliga.png" alt="LaLiga">
      </a>
      <a class="league-link" href="https://pm5online.ru/pes-manager/league.php?id=3" title="РПЛ">
        <img src="https://pm5online.ru/files/rpl.png" alt="RPL">
      </a>
      <a class="league-link" href="https://pm5online.ru/pes-manager/league.php?id=4" title="Серия A">
        <img src="https://pm5online.ru/files/seriea.png" alt="Serie A">
      </a>
      <a class="league-link" href="https://pm5online.ru/pes-manager/league.php?id=5" title="Евролига">
        <img src="https://pm5online.ru/files/euro.png" alt="Euro">
      </a>
    </div>

    <div class="topbar">
      <div>
        <h1>Центр управления клубом</h1>
        <div class="sub muted">Уведомления, события и быстрые действия</div>
      </div>

      <div class="budget-wrap">
        <div class="club-logo" title="Логотип клуба">
          <img
            src="uploads/logos/<?php echo intval($club_id); ?>.png"
            alt="Club logo"
            onerror="this.remove(); this.parentNode.innerHTML = '<span class=&quot;fallback&quot;>⚽</span>';"
          >
        </div>

        <div class="budget">
          <span class="label">Ваш бюджет</span>
          <span class="value"><b><?php echo pm5_format_millions($club['budget']); ?></b> млн</span>
        </div>
      </div>
    </div>

    <?php
    $has_tw = ($pm5_tw_announce !== null);
    $has_sc = !empty($season_calendar);
    if ($has_tw || $has_sc):
        if ($has_tw) {
            $is_active = $pm5_tw_announce['state'] === 'active';
            $st = $pm5_tw_announce['start_ts'];
            $en = $pm5_tw_announce['end_ts'];
            $last_day_2359 = strtotime(date('Y-m-d', $en) . ' 23:59:59');
            $auction_deadline = strtotime(date('Y-m-d', $en) . ' 15:00:00');
            $loan_open = $st + 48 * 3600;
        }
    ?>
    <div class="home-top-row">
    <?php if ($has_tw): ?>
    <section class="tw-announce<?php echo $is_active ? '' : ' is-upcoming'; ?>" id="twAnnounce">
      <div class="tw-announce-head">
        <span class="tw-announce-state"><?php echo $is_active ? 'идёт ТО' : 'следующее ТО'; ?></span>
        <span class="tw-announce-name"><?php echo htmlspecialchars($pm5_tw_announce['name']); ?></span>
        <span class="tw-announce-meta">
          <?php if ($is_active): ?>
            до <?php echo htmlspecialchars(pm5_format_dt($en, 'd.m H:i')); ?>
          <?php else: ?>
            через <?php echo htmlspecialchars($pm5_tw_announce['countdown']); ?>
          <?php endif; ?>
        </span>
        <i class="fas fa-chevron-down tw-chevron"></i>
      </div>
      <?php if ($is_active): ?>
        <div class="tw-announce-phase-now">Сейчас <b><?php echo htmlspecialchars($pm5_tw_announce['phase_now']); ?></b></div>
      <?php endif; ?>
      <div class="tw-phases">
        <div class="tw-phase-row">
          <span class="tw-phase-label">Драфты и выкупы</span>
          <span class="tw-phase-time"><?php echo htmlspecialchars(pm5_format_dt($st, 'd.m H:i')); ?> → <?php echo htmlspecialchars(pm5_format_dt($loan_open, 'd.m H:i')); ?></span>
        </div>
        <div class="tw-phase-row">
          <span class="tw-phase-label">Аренды и обмены</span>
          <span class="tw-phase-time"><?php echo htmlspecialchars(pm5_format_dt($loan_open, 'd.m H:i')); ?> → <?php echo htmlspecialchars(pm5_format_dt($last_day_2359, 'd.m H:i')); ?></span>
        </div>
        <div class="tw-phase-row">
          <span class="tw-phase-label">Создание лотов</span>
          <span class="tw-phase-time">до <?php echo htmlspecialchars(pm5_format_dt($auction_deadline, 'd.m H:i')); ?></span>
        </div>
        <div class="tw-phase-row">
          <span class="tw-phase-label">Торги</span>
          <span class="tw-phase-time">до <?php echo htmlspecialchars(pm5_format_dt($en, 'd.m H:i')); ?><span class="tw-phase-note">+10 мин</span></span>
        </div>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($has_sc):
        $sc_total = count($season_calendar);
        $sc_current_num = 0;
        foreach ($season_calendar as $w) {
            if (!empty($w['is_current'])) { $sc_current_num = (int)$w['week_number']; break; }
        }
    ?>
    <section class="season-calendar" id="seasonCalendar">
      <div class="sc-header">
        <span class="sc-label">сезон</span>
        <?php if ($season_calendar_name !== ''): ?>
          <span class="sc-name"><?php echo htmlspecialchars($season_calendar_name); ?></span>
        <?php endif; ?>
        <span class="sc-meta">
          <?php if ($sc_current_num > 0): ?>
            нед. <?php echo $sc_current_num; ?> / <?php echo $sc_total; ?>
          <?php else: ?>
            <?php echo $sc_total; ?> нед.
          <?php endif; ?>
        </span>
        <i class="fas fa-chevron-down sc-chevron"></i>
      </div>
      <div class="sc-body">
        <ul class="sc-list">
          <?php foreach ($season_calendar as $w):
            $cls = '';
            if (!empty($w['is_current'])) $cls .= ' is-current';
            elseif (!empty($w['is_past'])) $cls .= ' is-past';
            $range = pm5_format_week_range($w['date_from'], $w['date_to']);
            $desc = trim((string)$w['description']);
          ?>
            <li class="sc-week<?php echo $cls; ?>"<?php if (!empty($w['is_current'])) echo ' id="scCurrentWeek"'; ?> title="<?php echo htmlspecialchars($desc); ?>">
              <span class="sc-week-range"><?php echo htmlspecialchars($range); ?></span>
              <span class="sc-week-desc"><?php echo $desc !== '' ? htmlspecialchars($desc) : '—'; ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </section>
    <?php endif; ?>
    </div>
    <script>
    (function(){
      // Восстановление collapsed-состояния + клик по шапке
      function bindCollapse(rootSel, headSel, storageKey){
        var root = document.querySelector(rootSel);
        if (!root) return;
        var head = root.querySelector(headSel);
        if (!head) return;
        try { if (localStorage.getItem(storageKey) === '1') root.classList.add('is-collapsed'); } catch(e){}
        head.addEventListener('click', function(){
          root.classList.toggle('is-collapsed');
          try { localStorage.setItem(storageKey, root.classList.contains('is-collapsed') ? '1' : '0'); } catch(e){}
          // При раскрытии календаря — доскроллить к текущей неделе
          if (rootSel === '#seasonCalendar' && !root.classList.contains('is-collapsed')) {
            var cur = document.getElementById('scCurrentWeek');
            var body = root.querySelector('.sc-body');
            if (cur && body) body.scrollTop = Math.max(0, cur.offsetTop - body.clientHeight/2 + cur.clientHeight/2);
          }
        });
      }
      bindCollapse('#twAnnounce', '.tw-announce-head', 'tw_collapsed');
      bindCollapse('#seasonCalendar', '.sc-header', 'sc_collapsed');
      // Автоскролл к текущей неделе при старте (если календарь не свёрнут)
      var sc = document.getElementById('seasonCalendar');
      if (sc && !sc.classList.contains('is-collapsed')) {
        var cur = document.getElementById('scCurrentWeek');
        var body = sc.querySelector('.sc-body');
        if (cur && body) body.scrollTop = Math.max(0, cur.offsetTop - body.clientHeight/2 + cur.clientHeight/2);
      }
    })();
    </script>
    <?php endif; ?>

    <?php require_once 'includes/chat_panel.php'; ?>

    <div class="grid">

      <section class="panel">
        <div class="panel-header">
          <h2 class="panel-title">Уведомления</h2>
          <button type="button" class="clear-btn" onclick="clearPanel('notifications')">Очистить</button>
        </div>

        <ul class="list notifications">
          <?php
          $found = false;

          // КРИТИЧЕСКОЕ УВЕДОМЛЕНИЕ: у тренера выкупают игрока
          $buyouts_against_me = mysql_query("
              SELECT t.id AS listing_id, p.name AS player_name, t.current_bid, t.expires_at,
                     c.name AS buyer_club_name
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              LEFT JOIN users bu ON bu.id = t.buyout_initiator_id
              LEFT JOIN clubs c ON c.id = bu.club_id
              WHERE t.seller_id = $user_id AND t.active = 1 AND t.is_buyout = 1
              ORDER BY t.expires_at ASC
          ", $db);

          while ($bo = mysql_fetch_assoc($buyouts_against_me)) {
              $found = true;
              $buyer_label = !empty($bo['buyer_club_name'])
                  ? htmlspecialchars($bo['buyer_club_name'])
                  : 'другой клуб';
              echo "<li class='item buyout-alert' data-key='notif-buyout-{$bo['listing_id']}'>
                      <span class='icon'><i class='fas fa-triangle-exclamation'></i></span>
                      <div class='text'>
                        <b>Выкуп игрока!</b>
                        Клуб <span class='muted'>" . $buyer_label . "</span> инициировал выкуп
                        вашего игрока&nbsp;<a href='lot.php?id={$bo['listing_id']}'>"
                        . htmlspecialchars($bo['player_name']) .
                        "</a> за <span class='muted'>" . pm5_format_millions($bo['current_bid']) . " млн</span>
                      </div>
                    </li>";
          }

          $bids = mysql_query("
              SELECT t.id AS listing_id, p.name AS player_name, t.current_bid
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.current_bidder_id = $user_id AND t.active = 1
              ORDER BY t.expires_at ASC
          ", $db);

          while ($b = mysql_fetch_assoc($bids)) {
              $found = true;
              echo "<li class='item' data-key='notif-bid-{$b['listing_id']}'>
                      <span class='icon'><i class='fas fa-gavel'></i></span>
                      <div class='text'>
                        Вы участвуете в ставке на&nbsp;<a href='lot.php?id={$b['listing_id']}'>"
                        . htmlspecialchars($b['player_name']) .
                        "</a>&nbsp;<span class='muted'>(ставка: " . pm5_format_millions($b['current_bid']) . " млн)</span>
                      </div>
                    </li>";
          }

          $incoming_bids = mysql_query("
              SELECT t.id AS listing_id, p.name AS player_name, b.id AS bid_id, b.bid_amount
              FROM transfer_bids b
              JOIN transfer_listings t ON b.listing_id = t.id
              JOIN players p ON p.id = t.player_id
              WHERE t.seller_id = $user_id AND t.active = 1 AND t.is_buyout = 0
              ORDER BY b.bid_time DESC
              LIMIT 5
          ", $db);

          while ($b = mysql_fetch_assoc($incoming_bids)) {
              $found = true;
              echo "<li class='item' data-key='notif-incbid-{$b['bid_id']}'>
                      <span class='icon'><i class='fas fa-hand-holding-dollar'></i></span>
                      <div class='text'>
                        На вашего игрока&nbsp;<a href='lot.php?id={$b['listing_id']}'>"
                        . htmlspecialchars($b['player_name']) .
                        "</a>&nbsp;сделана ставка: <span class='muted'>" . pm5_format_millions($b['bid_amount']) . " млн</span>
                      </div>
                    </li>";
          }

          $sold = mysql_query("
              SELECT t.id AS listing_id, p.name, t.current_bid
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.seller_id = $user_id AND t.active = 0 AND t.current_bidder_id IS NOT NULL
              ORDER BY t.expires_at DESC
              LIMIT 5
          ", $db);

          while ($s = mysql_fetch_assoc($sold)) {
              $found = true;
              echo "<li class='item' data-key='notif-sold-{$s['listing_id']}'>
                      <span class='icon'><i class='fas fa-check-circle'></i></span>
                      <div class='text'>
                        Продан&nbsp;<a href='lot.php?id={$s['listing_id']}'>"
                        . htmlspecialchars($s['name']) .
                        "</a>&nbsp;за <span class='muted'>" . pm5_format_millions($s['current_bid']) . " млн</span>
                      </div>
                    </li>";
          }

          $purchased = mysql_query("
              SELECT t.id AS listing_id, p.name, t.current_bid
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.current_bidder_id = $user_id AND t.active = 0
              ORDER BY t.expires_at DESC
              LIMIT 5
          ", $db);

          while ($p = mysql_fetch_assoc($purchased)) {
              $found = true;
              echo "<li class='item' data-key='notif-purchased-{$p['listing_id']}'>
                      <span class='icon'><i class='fas fa-cart-arrow-down'></i></span>
                      <div class='text'>
                        Куплен&nbsp;<a href='lot.php?id={$p['listing_id']}'>"
                        . htmlspecialchars($p['name']) .
                        "</a>&nbsp;за <span class='muted'>" . pm5_format_millions($p['current_bid']) . " млн</span>
                      </div>
                    </li>";
          }



          $incoming_exchanges = mysql_query("
              SELECT te.id, te.created_at, te.expires_at, te.players_from, te.players_to, te.extra_payment, cf.name AS from_club_name
              FROM transfer_exchanges te
              JOIN clubs cf ON cf.id = te.club_from_id
              WHERE te.club_to_id = $club_id AND te.status = 'pending'
              ORDER BY te.created_at DESC
              LIMIT 5
          ", $db);

          while ($ex = mysql_fetch_assoc($incoming_exchanges)) {
              $found = true;
              $from_names = htmlspecialchars(exchange_players_names($ex['players_from'], $db));
              $to_names = htmlspecialchars(exchange_players_names($ex['players_to'], $db));
              $extra_payment = intval($ex['extra_payment']);
              $payment_txt = 'без доплаты';
              if ($extra_payment > 0) {
                  $payment_txt = 'доплата: ' . pm5_format_millions($extra_payment) . ' млн';
              }
              echo "<li class='item exchange-incoming' data-key='notif-incex-" . intval($ex['id']) . "'>
                      <span class='icon'><i class='fas fa-right-left'></i></span>
                      <div class='text'>
                        <b><a href='exchange_lot.php?id=" . intval($ex['id']) . "'>Вам предложен обмен</a></b> от " . htmlspecialchars($ex['from_club_name']) . "<br>
                        <span class='muted'>Отдают: " . $from_names . " · Хотят: " . $to_names . " · " . $payment_txt . "</span>
                        <div class='exchange-actions'>
                          <button type='button' class='btn' onclick='openExchangeConfirmModal(" . intval($ex['id']) . ")'>Подтвердить</button>
                        </div>
                      </div>
                    </li>";
          }

          $incoming_loan_bids = mysql_query("\n              SELECT ll.id AS loan_listing_id, p.name AS player_name, MAX(lb.bid_amount) AS max_bid, COUNT(lb.id) AS bids_cnt\n              FROM transfer_loan_listings ll\n              JOIN players p ON p.id = ll.player_id\n              JOIN transfer_loan_bids lb ON lb.listing_id = ll.id\n              WHERE ll.lender_club_id = $club_id AND ll.status = 'active'\n              GROUP BY ll.id, p.name\n              ORDER BY MAX(lb.bid_amount) DESC, MAX(lb.bid_time) DESC\n              LIMIT 5\n          ", $db);

          while ($loan_n = mysql_fetch_assoc($incoming_loan_bids)) {
              $found = true;
              echo "<li class='item' data-key='notif-incloanbid-" . intval($loan_n['loan_listing_id']) . "-" . intval($loan_n['bids_cnt']) . "'>
                      <span class='icon'><i class='fas fa-handshake'></i></span>
                      <div class='text'>
                        По аренде игрока <a href='loan_lot.php?id=" . intval($loan_n['loan_listing_id']) . "'>" . htmlspecialchars($loan_n['player_name']) . "</a>
                        получено <span class='muted'>" . intval($loan_n['bids_cnt']) . "</span> ставок,
                        максимум: <span class='muted'>" . pm5_format_millions($loan_n['max_bid']) . " млн</span>
                      </div>
                    </li>";
          }

          $my_active_loans = mysql_query("\n              SELECT tl.id, p.name AS player_name, lc.name AS lender_club_name, bc.name AS borrower_club_name, tl.compensation\n              FROM transfer_loans tl\n              JOIN players p ON p.id = tl.player_id\n              JOIN clubs lc ON lc.id = tl.lender_club_id\n              JOIN clubs bc ON bc.id = tl.borrower_club_id\n              WHERE tl.status = 'active' AND (tl.lender_club_id = $club_id OR tl.borrower_club_id = $club_id)\n              ORDER BY tl.started_at DESC\n              LIMIT 3\n          ", $db);

          while ($loan_a = mysql_fetch_assoc($my_active_loans)) {
              $found = true;
              echo "<li class='item' data-key='notif-myloan-" . intval($loan_a['id']) . "'>
                      <span class='icon'><i class='fas fa-user-clock'></i></span>
                      <div class='text'>
                        Активная аренда: <span class='muted'>" . htmlspecialchars($loan_a['player_name']) . "</span>
                        (<span class='muted'>" . htmlspecialchars($loan_a['lender_club_name']) . " ⇄ " . htmlspecialchars($loan_a['borrower_club_name']) . "</span>)
                      </div>
                    </li>";
          }

          if (!$found) {
              echo "<li class='empty'>Нет новых уведомлений.</li>";
          }
          ?>
        </ul>
      </section>

      <section class="panel">
        <div class="panel-header">
          <h2 class="panel-title">Последние события</h2>
          <button type="button" class="clear-btn" onclick="clearPanel('events')">Очистить</button>
        </div>

        <ul class="list events">
          <?php
          // event_order — tie-breaker для событий с одинаковым event_time
          // (например выкуп: listing.created_at == bid.bid_time при одном $now).
          // Сортировка DESC: более позднее логически событие (bid=2) встаёт выше listing=1.
          $events = mysql_query("
              SELECT 'listing' AS type, t.created_at AS event_time, 1 AS event_order, p.name AS player_name, t.id AS listing_id, NULL AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     NULL AS loan_listing_id, NULL AS loan_from_club, NULL AS loan_to_club
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.active = 1
              UNION ALL
              SELECT 'bid' AS type, b.bid_time AS event_time, 2 AS event_order, p.name AS player_name, t.id AS listing_id, b.bid_amount AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     NULL AS loan_listing_id, NULL AS loan_from_club, NULL AS loan_to_club
              FROM transfer_bids b
              JOIN transfer_listings t ON b.listing_id = t.id
              JOIN players p ON p.id = t.player_id
              UNION ALL
              SELECT 'sold' AS type, t.expires_at AS event_time, 3 AS event_order, p.name AS player_name, t.id AS listing_id, t.current_bid AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     NULL AS loan_listing_id, NULL AS loan_from_club, NULL AS loan_to_club
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.active = 0 AND t.current_bidder_id IS NOT NULL
              UNION ALL
              SELECT 'price_change' AS type, t.last_price_change_at AS event_time, 2 AS event_order, p.name AS player_name, t.id AS listing_id, t.start_price AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     NULL AS loan_listing_id, NULL AS loan_from_club, NULL AS loan_to_club
              FROM transfer_listings t
              JOIN players p ON p.id = t.player_id
              WHERE t.active = 1 AND t.last_price_change_at IS NOT NULL
              UNION ALL
              SELECT 'exchange_approved' AS type, COALESCE(te.confirmed_at, te.expires_at) AS event_time, 3 AS event_order, NULL AS player_name, NULL AS listing_id, te.extra_payment AS amount,
                     te.id AS exchange_id, cf.name AS from_club_name, ct.name AS to_club_name, te.players_from, te.players_to, cp.name AS payer_club_name,
                     NULL AS loan_listing_id, NULL AS loan_from_club, NULL AS loan_to_club
              FROM transfer_exchanges te
              JOIN clubs cf ON cf.id = te.club_from_id
              JOIN clubs ct ON ct.id = te.club_to_id
              LEFT JOIN clubs cp ON cp.id = te.payment_from_club_id
              WHERE te.status = 'approved'
              UNION ALL
              SELECT 'loan_listing' AS type, ll.created_at AS event_time, 1 AS event_order, p.name AS player_name, NULL AS listing_id, ll.start_price AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     ll.id AS loan_listing_id, lc.name AS loan_from_club, NULL AS loan_to_club
              FROM transfer_loan_listings ll
              JOIN players p ON p.id = ll.player_id
              JOIN clubs lc ON lc.id = ll.lender_club_id
              UNION ALL
              SELECT 'loan_bid' AS type, lb.bid_time AS event_time, 2 AS event_order, p.name AS player_name, NULL AS listing_id, lb.bid_amount AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     ll.id AS loan_listing_id, lc.name AS loan_from_club, bc.name AS loan_to_club
              FROM transfer_loan_bids lb
              JOIN transfer_loan_listings ll ON ll.id = lb.listing_id
              JOIN players p ON p.id = ll.player_id
              JOIN clubs lc ON lc.id = ll.lender_club_id
              JOIN clubs bc ON bc.id = lb.bidder_club_id
              UNION ALL
              SELECT 'loan_started' AS type, tl.started_at AS event_time, 3 AS event_order, p.name AS player_name, NULL AS listing_id, tl.compensation AS amount,
                     NULL AS exchange_id, NULL AS from_club_name, NULL AS to_club_name, NULL AS players_from, NULL AS players_to, NULL AS payer_club_name,
                     tl.listing_id AS loan_listing_id, lc.name AS loan_from_club, bc.name AS loan_to_club
              FROM transfer_loans tl
              JOIN players p ON p.id = tl.player_id
              JOIN clubs lc ON lc.id = tl.lender_club_id
              JOIN clubs bc ON bc.id = tl.borrower_club_id
              ORDER BY event_time DESC, event_order DESC
              LIMIT 14
          ", $db) or die(mysql_error());

          if ($events && mysql_num_rows($events) > 0) {
              while ($e = mysql_fetch_assoc($events)) {
                  $time = pm5_format_dt($e['event_time'], 'd.m H:i');
                  $event_ts = intval(strtotime($e['event_time']));
                  $key_id = intval($e['listing_id']) ?: intval($e['exchange_id']) ?: intval($e['loan_listing_id']);
                  $event_key = "evt-" . $e['type'] . "-" . $key_id . "-" . $event_ts;
                  $name = "<a href='lot.php?id=" . intval($e['listing_id']) . "'>" . htmlspecialchars($e['player_name']) . "</a>";

                  if ($e['type'] == 'listing') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-thumbtack'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> $name <span class='muted'>выставлен на рынок</span></div>
                            </li>";
                  } elseif ($e['type'] == 'bid') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-hand-holding-dollar'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> Сделана ставка на&nbsp;$name: <span class='muted'>" . pm5_format_millions($e['amount']) . " млн</span></div>
                            </li>";
                  } elseif ($e['type'] == 'sold') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-upload'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> $name <span class='muted'>продан за</span> <span class='muted'>" . pm5_format_millions($e['amount']) . " млн</span></div>
                            </li>";
                  } elseif ($e['type'] == 'price_change') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-tag'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> Изменена стартовая цена $name: <span class='muted'>" . pm5_format_millions($e['amount']) . " млн</span></div>
                            </li>";
                  } elseif ($e['type'] == 'exchange_approved') {
                      $from_names = htmlspecialchars(exchange_players_names($e['players_from'], $db));
                      $to_names = htmlspecialchars(exchange_players_names($e['players_to'], $db));
                      $payment_text = 'без доплаты';
                      if (intval($e['amount']) > 0) {
                          if (!empty($e['payer_club_name'])) {
                              $payment_text = 'доплата от ' . htmlspecialchars($e['payer_club_name']) . ': ' . pm5_format_millions($e['amount']) . ' млн';
                          } else {
                              $payment_text = 'доплата: ' . pm5_format_millions($e['amount']) . ' млн';
                          }
                      }
                      $title = 'Обмен подтверждён';
                      $icon  = 'fa-circle-check';
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas " . $icon . "'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> <a href='exchange_lot.php?id=" . intval($e['exchange_id']) . "'>" . $title . "</a>: <span class='muted'>" . htmlspecialchars($e['from_club_name']) . " ⇄ " . htmlspecialchars($e['to_club_name']) . "</span><br>
                              <span class='muted'>Игроки: " . $from_names . " ⇄ " . $to_names . " · " . $payment_text . "</span></div>
                            </li>";
                  } elseif ($e['type'] == 'loan_listing') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-user-clock'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> Игрок " . htmlspecialchars($e['player_name']) . " выставлен в аренду
                              <span class='muted'>(мин. компенсация " . pm5_format_millions($e['amount']) . " млн)</span></div>
                            </li>";
                  } elseif ($e['type'] == 'loan_bid') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-hand-holding-dollar'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> Ставка по аренде на " . htmlspecialchars($e['player_name']) . ":
                              <span class='muted'>" . pm5_format_millions($e['amount']) . " млн</span> (" . htmlspecialchars($e['loan_from_club']) . " ⇄ " . htmlspecialchars($e['loan_to_club']) . ")</div>
                            </li>";
                  } elseif ($e['type'] == 'loan_started') {
                      echo "<li class='item' data-key='$event_key'>
                              <span class='icon'><i class='fas fa-circle-check'></i></span>
                              <div class='text'><span class='muted'>[$time]</span> Аренда оформлена: " . htmlspecialchars($e['player_name']) . "
                              <span class='muted'>" . htmlspecialchars($e['loan_from_club']) . " ⇄ " . htmlspecialchars($e['loan_to_club']) . " · компенсация " . pm5_format_millions($e['amount']) . " млн</span></div>
                            </li>";
                  }
              }
          } else {
              echo "<li class='empty'>Нет событий</li>";
          }
          ?>
        </ul>
      </section>

    </div>

    <!-- 7.2 Матч-центр виджеты -->
    <?php if ($home_next_match || $home_recent_results || $home_standing): ?>
    <div class="grid" style="margin-top:0;">
      <?php if ($home_next_match || $home_standing): ?>
      <section class="panel">
        <div class="panel-header">
          <h2 class="panel-title"><i class="fas fa-futbol" style="color:#b5ff3b;margin-right:4px;"></i>Матч-центр</h2>
        </div>
        <ul class="list" style="max-height:none;">
          <?php if ($home_next_match): ?>
          <li class="item" style="flex-direction:column;align-items:stretch;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
              <span class="icon" style="background:rgba(181,255,59,0.12);"><i class="fas fa-calendar" style="color:#b5ff3b;"></i></span>
              <span style="font-weight:700;font-size:13px;">Ближайший матч</span>
            </div>
            <a href="match.php?id=<?php echo (int)$home_next_match['id']; ?>" style="display:flex;align-items:center;justify-content:center;gap:8px;padding:8px;border-radius:8px;background:rgba(255,255,255,0.03);text-decoration:none;">
              <span style="font-weight:700;font-size:14px;<?php echo (int)$home_next_match['home_id']===$club_id?'color:#b5ff3b;':'color:#eaf1ff;'; ?>"><?php echo htmlspecialchars($home_next_match['home_name']); ?></span>
              <span style="color:#8b90a0;font-size:13px;">vs</span>
              <span style="font-weight:700;font-size:14px;<?php echo (int)$home_next_match['away_id']===$club_id?'color:#b5ff3b;':'color:#eaf1ff;'; ?>"><?php echo htmlspecialchars($home_next_match['away_name']); ?></span>
            </a>
            <div style="text-align:center;font-size:11px;color:#8b90a0;margin-top:4px;">
              <?php echo htmlspecialchars($home_next_match['comp_name']); ?> · <?php echo htmlspecialchars($home_next_match['round_name']); ?>
              <?php if ($home_next_match['deadline']): ?>
                · дедлайн: <?php echo htmlspecialchars(substr($home_next_match['deadline'], 0, 16)); ?>
              <?php endif; ?>
            </div>
            <div style="display:flex;gap:6px;justify-content:center;margin-top:6px;">
              <a href="match_submit.php?id=<?php echo (int)$home_next_match['id']; ?>" style="font-size:12px;font-weight:600;padding:4px 10px;border-radius:6px;background:rgba(181,255,59,0.15);border:1px solid rgba(181,255,59,0.25);color:#b5ff3b;text-decoration:none;"><i class="fas fa-edit"></i> Оформить</a>
              <a href="match_notify.php?id=<?php echo (int)$home_next_match['id']; ?>" style="font-size:12px;font-weight:600;padding:4px 10px;border-radius:6px;background:rgba(255,92,92,0.08);border:1px solid rgba(255,92,92,0.2);color:#ff5c5c;text-decoration:none;"><i class="fas fa-triangle-exclamation"></i> Не могу</a>
            </div>
          </li>
          <?php endif; ?>

          <?php if ($home_standing): ?>
          <li class="item" style="flex-direction:column;align-items:stretch;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
              <span class="icon" style="background:rgba(181,255,59,0.12);"><i class="fas fa-trophy" style="color:#b5ff3b;"></i></span>
              <span style="font-weight:700;font-size:13px;">Позиция в таблице</span>
            </div>
            <a href="competition.php?id=<?php echo (int)$home_standing['comp_id']; ?>&tab=table" style="display:flex;align-items:center;justify-content:center;gap:16px;padding:8px 12px;border-radius:8px;background:rgba(255,255,255,0.03);text-decoration:none;">
              <div style="text-align:center;">
                <div style="font-family:'JetBrains Mono',monospace;font-size:28px;font-weight:800;color:#b5ff3b;"><?php echo (int)$home_standing['position']; ?></div>
                <div style="font-size:10px;color:#8b90a0;">из <?php echo (int)$home_standing['total_teams']; ?></div>
              </div>
              <div style="font-size:12px;color:#8b90a0;line-height:1.6;">
                <div><span style="color:#eaf1ff;font-weight:600;"><?php echo (int)$home_standing['points']; ?></span> очков</div>
                <div><?php echo (int)$home_standing['won']; ?>В <?php echo (int)$home_standing['drawn']; ?>Н <?php echo (int)$home_standing['lost']; ?>П</div>
                <div><?php echo (int)$home_standing['goals_for']; ?>:<?php echo (int)$home_standing['goals_against']; ?></div>
              </div>
              <div style="font-size:12px;">
                <?php if ($home_standing['form']): ?>
                <?php for ($fi = 0; $fi < strlen($home_standing['form']); $fi++):
                  $fc = $home_standing['form'][$fi];
                  $fcol = $fc === 'W' ? '#7fffb0' : ($fc === 'D' ? '#ffd866' : '#ff8a8a');
                  $fbg = $fc === 'W' ? 'rgba(62,187,129,0.3)' : ($fc === 'D' ? 'rgba(255,200,50,0.2)' : 'rgba(255,92,92,0.2)');
                ?>
                <span style="display:inline-block;width:16px;height:16px;border-radius:3px;text-align:center;font-size:10px;font-weight:700;line-height:16px;background:<?php echo $fbg; ?>;color:<?php echo $fcol; ?>;margin-right:1px;"><?php echo $fc; ?></span>
                <?php endfor; endif; ?>
              </div>
            </a>
            <div style="text-align:center;font-size:11px;color:#8b90a0;margin-top:4px;"><?php echo htmlspecialchars($home_standing['comp_name']); ?></div>
          </li>
          <?php endif; ?>
        </ul>
      </section>
      <?php endif; ?>

      <?php if ($home_recent_results): ?>
      <section class="panel">
        <div class="panel-header">
          <h2 class="panel-title"><i class="fas fa-flag-checkered" style="margin-right:4px;"></i>Результаты</h2>
        </div>
        <ul class="list" style="max-height:none;">
          <?php foreach ($home_recent_results as $hrm):
            $is_tech = in_array($hrm['status'], array('technical_home','technical_away','technical_both'));
            $hs = intval($hrm['home_score']); $as = intval($hrm['away_score']);
            // Определяем W/D/L для нашего клуба
            $is_home = ((int)$hrm['home_id'] === $club_id);
            if ($hrm['status'] === 'technical_both') { $result_class = 'L'; }
            elseif ($is_home) { $result_class = ($hs > $as ? 'W' : ($hs < $as ? 'L' : 'D')); }
            else { $result_class = ($as > $hs ? 'W' : ($as < $hs ? 'L' : 'D')); }
            $rcol = $result_class === 'W' ? '#7fffb0' : ($result_class === 'D' ? '#ffd866' : '#ff8a8a');
            $rbg = $result_class === 'W' ? 'rgba(62,187,129,0.15)' : ($result_class === 'D' ? 'rgba(255,200,50,0.1)' : 'rgba(255,92,92,0.1)');
          ?>
          <li class="item">
            <span class="icon" style="background:<?php echo $rbg; ?>;width:24px;height:24px;min-width:24px;border-radius:4px;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;color:<?php echo $rcol; ?>;"><?php echo $result_class; ?></span>
            <div class="text">
              <a href="match.php?id=<?php echo (int)$hrm['id']; ?>" style="font-weight:600;font-size:13px;">
                <span<?php echo $is_home ? ' style="color:#b5ff3b;"' : ''; ?>><?php echo htmlspecialchars($hrm['home_name']); ?></span>
                <span style="font-family:monospace;font-weight:700;margin:0 4px;"><?php echo $hs.':'.$as; ?></span>
                <span<?php echo !$is_home ? ' style="color:#b5ff3b;"' : ''; ?>><?php echo htmlspecialchars($hrm['away_name']); ?></span>
                <?php if ($is_tech): ?><span style="color:#ff5c5c;font-size:11px;"> ТП</span><?php endif; ?>
              </a>
            </div>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>

      <!-- Виджет рейтингов -->
      <section class="panel" id="ratings-widget" style="grid-column: 1 / -1;">
        <div class="panel-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
          <h2 class="panel-title"><i class="fas fa-ranking-star" style="margin-right:4px;color:#b5ff3b;"></i>Рейтинги (топ-10)</h2>
          <div class="rw-tabs" style="display:flex;gap:4px;">
            <button type="button" class="rw-tab active" data-type="club">Клубы</button>
            <button type="button" class="rw-tab" data-type="manager">Тренеры</button>
            <button type="button" class="rw-tab" data-type="league">Лиги</button>
            <button type="button" class="rw-tab" data-type="national_team">Сборные</button>
          </div>
        </div>
        <div id="rw-body" style="padding:6px 0;">
          <div style="text-align:center;color:#8b90a0;padding:18px;font-size:13px;">Загрузка…</div>
        </div>
        <div style="text-align:right;margin-top:6px;">
          <a href="ratings.php" style="font-size:12px;color:#b5ff3b;text-decoration:none;">Полный рейтинг <i class="fas fa-arrow-right"></i></a>
        </div>
      </section>
      <style>
        #ratings-widget .rw-tab { padding:5px 11px;border-radius:6px;background:transparent;color:#c8ccd6;border:1px solid rgba(255,255,255,0.08);cursor:pointer;font-size:12px;font-weight:600;font-family:'Outfit',sans-serif; }
        #ratings-widget .rw-tab:hover { background:rgba(255,255,255,0.05); }
        #ratings-widget .rw-tab.active { background:rgba(181,255,59,0.12);color:#b6ff3b;border-color:rgba(181,255,59,0.3); }
        #ratings-widget .rw-row { display:grid;grid-template-columns:32px 1fr auto auto;gap:10px;align-items:center;padding:7px 4px;border-bottom:1px solid rgba(255,255,255,0.04);font-size:13px; }
        #ratings-widget .rw-row:last-child { border-bottom:none; }
        #ratings-widget .rw-rank { font-family:'JetBrains Mono',monospace;font-weight:700;color:#b6ff3b;text-align:center; }
        #ratings-widget .rw-rank.top1 { color:#ffd866; }
        #ratings-widget .rw-rank.top2 { color:#c0c0c0; }
        #ratings-widget .rw-rank.top3 { color:#cd7f32; }
        #ratings-widget .rw-name { color:#e3e7ef;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap; }
        #ratings-widget .rw-name a { color:inherit;text-decoration:none; }
        #ratings-widget .rw-name a:hover { color:#b6ff3b; }
        #ratings-widget .rw-pts { font-family:'JetBrains Mono',monospace;font-weight:700;color:#fff; }
        #ratings-widget .rw-mp { font-family:'JetBrains Mono',monospace;color:#8b90a0;font-size:11px; }
        #ratings-widget .rw-logo { width:20px;height:20px;border-radius:4px;background:rgba(255,255,255,0.05);object-fit:cover;vertical-align:middle;margin-right:6px; }
      </style>
      <script>
      (function () {
        var widget = document.getElementById('ratings-widget');
        if (!widget) return;
        var body = document.getElementById('rw-body');
        var tabs = widget.querySelectorAll('.rw-tab');
        function escapeHtml(s) {
          return String(s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; });
        }
        function load(type) {
          body.innerHTML = '<div style="text-align:center;color:#8b90a0;padding:18px;font-size:13px;">Загрузка…</div>';
          fetch('ratings_data.php?type=' + encodeURIComponent(type) + '&scope=alltime&limit=10', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
              if (!d || !d.rows || !d.rows.length) {
                body.innerHTML = '<div style="text-align:center;color:#8b90a0;padding:18px;font-size:13px;">Пока нет данных.</div>';
                return;
              }
              var html = '';
              d.rows.forEach(function(r){
                var topCls = r.rank === 1 ? 'top1' : (r.rank === 2 ? 'top2' : (r.rank === 3 ? 'top3' : ''));
                var nameHtml = escapeHtml(r.name);
                if (type === 'club') {
                  var logo = 'uploads/logos/' + r.subject_id + '.png';
                  nameHtml = '<img class="rw-logo" src="' + logo + '" onerror="this.src=\'uploads/logos/default.png\'">' +
                             '<a href="club.php?club_id=' + r.subject_id + '">' + escapeHtml(r.name) + '</a>';
                } else if (type === 'league') {
                  nameHtml = '<a href="league.php?id=' + r.subject_id + '">' + escapeHtml(r.name) + '</a>';
                } else if (type === 'national_team') {
                  var flag = r.flag ? '<img class="rw-logo" src="' + escapeHtml(r.flag) + '" style="object-fit:cover;">' : '';
                  nameHtml = flag + '<a href="national_team.php?id=' + r.subject_id + '">' + escapeHtml(r.name) + '</a>';
                }
                html += '<div class="rw-row">' +
                          '<div class="rw-rank ' + topCls + '">' + r.rank + '</div>' +
                          '<div class="rw-name">' + nameHtml + '</div>' +
                          '<div class="rw-pts">' + r.points + '</div>' +
                          '<div class="rw-mp">' + r.matches_played + ' м.</div>' +
                        '</div>';
              });
              body.innerHTML = html;
            })
            .catch(function(){
              body.innerHTML = '<div style="text-align:center;color:#ff5c5c;padding:18px;font-size:13px;">Ошибка загрузки.</div>';
            });
        }
        tabs.forEach(function(btn){
          btn.addEventListener('click', function(){
            tabs.forEach(function(b){ b.classList.remove('active'); });
            btn.classList.add('active');
            load(btn.getAttribute('data-type'));
          });
        });
        load('club');
      })();
      </script>

    </div>
    <?php endif; ?>

    <!-- Panel navigation -->
    <div class="nav">
      <a href="dashboard.php">
        <div class="tile-ico"><i class="fas fa-coins"></i></div>
        <div class="tile-text">
          <div class="tile-title">Управление клубом</div>
          <div class="tile-sub">Бюджет, уведомления, события</div>
        </div>
      </a>

      <a href="transfer_market.php">
        <div class="tile-ico"><i class="fas fa-exchange-alt"></i></div>
        <div class="tile-text">
          <div class="tile-title">Трансферный рынок</div>
          <div class="tile-sub">Поиск и ставки</div>
        </div>
      </a>

      <a href="my_listings.php">
        <div class="tile-ico"><i class="fas fa-tags"></i></div>
        <div class="tile-text">
          <div class="tile-title">Мои лоты</div>
          <div class="tile-sub">Продажи и статусы</div>
        </div>
      </a>

      <a href="my_bids.php">
        <div class="tile-ico"><i class="fas fa-gavel"></i></div>
        <div class="tile-text">
          <div class="tile-title">Мои ставки</div>
          <div class="tile-sub">Активные и завершённые</div>
        </div>
      </a>

      <a href="transfer_history.php">
        <div class="tile-ico"><i class="fas fa-history"></i></div>
        <div class="tile-text">
          <div class="tile-title">История сделок</div>
          <div class="tile-sub">Покупки и продажи</div>
        </div>
      </a>

      <a href="converter.php">
        <div class="tile-ico"><i class="fas fa-wand-magic-sparkles"></i></div>
        <div class="tile-text">
          <div class="tile-title">Конвертер</div>
          <div class="tile-sub">Импорт игроков с SoFIFA</div>
        </div>
      </a>


      <a href="match_center.php">
        <div class="tile-ico"><i class="fas fa-futbol"></i></div>
        <div class="tile-text">
          <div class="tile-title">Матч-центр</div>
          <div class="tile-sub">Соревнования и расписание</div>
        </div>
      </a>

      <a href="my_matches.php">
        <div class="tile-ico"><i class="fas fa-calendar-check"></i></div>
        <div class="tile-text">
          <div class="tile-title">Мои матчи</div>
          <div class="tile-sub">Оформление и результаты</div>
        </div>
      </a>

<a href="rules.php">
        <div class="tile-ico"><i class="fas fa-book"></i></div>
        <div class="tile-text">
          <div class="tile-title">Правила ТО</div>
          <div class="tile-sub">Регламент и FAQ</div>
        </div>
      </a>

      <a href="profile.php">
        <div class="tile-ico"><i class="fas fa-user"></i></div>
        <div class="tile-text">
          <div class="tile-title">Личный кабинет</div>
          <div class="tile-sub">Профиль и настройки</div>
        </div>
      </a>

      <?php if (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] == 'admin'): ?>
        <a class="admin" href="admin/index.php">
          <div class="tile-ico"><i class="fas fa-user-shield"></i></div>
          <div class="tile-text">
            <div class="tile-title">Админка</div>
            <div class="tile-sub">Управление системой</div>
          </div>
        </a>
      <?php endif; ?>
    </div>

  </div>

</div>

<script>
// Персистентное скрытие через localStorage.
// Каждый <li> имеет data-key (стабильный идентификатор пункта).
// При «Очистить» все ключи видимых пунктов сохраняются.
// При следующей загрузке такие пункты скрываются.
// GC: ключи, которых больше нет в DOM, удаляются — если состояние повторится,
// пункт снова покажется (например, новая ставка после закрытия лота).

function pm5LoadClearedKeys(panelClass){
  try {
    const raw = localStorage.getItem('pm5_cleared_' + panelClass);
    if (!raw) return new Set();
    const arr = JSON.parse(raw);
    return new Set(Array.isArray(arr) ? arr : []);
  } catch(e) { return new Set(); }
}
function pm5SaveClearedKeys(panelClass, set){
  try { localStorage.setItem('pm5_cleared_' + panelClass, JSON.stringify(Array.from(set))); } catch(e){}
}

function pm5ApplyClearedFilter(panelClass){
  const list = document.querySelector('.' + panelClass);
  if (!list) return;
  const cleared = pm5LoadClearedKeys(panelClass);
  if (cleared.size === 0) return;

  const presentKeys = new Set();
  const items = Array.from(list.querySelectorAll('li[data-key]'));
  items.forEach(li => {
    const key = li.getAttribute('data-key');
    presentKeys.add(key);
    if (cleared.has(key)) li.remove();
  });

  // GC: удаляем из cleared ключи, которых больше нет на странице
  let changed = false;
  cleared.forEach(k => { if (!presentKeys.has(k)) { cleared.delete(k); changed = true; } });
  if (changed) pm5SaveClearedKeys(panelClass, cleared);

  // Если после фильтрации пусто — показываем заглушку
  const remaining = list.querySelectorAll('li');
  if (remaining.length === 0) {
    list.innerHTML = '<li class="empty">Нет новых событий</li>';
  }
}

function clearPanel(className){
  const list = document.querySelector('.' + className);
  if (!list) return;

  const items = Array.from(list.querySelectorAll('li'));
  if (items.length === 0 || (items.length === 1 && items[0].classList.contains('empty'))) {
    list.innerHTML = '<li class="empty">Список очищен</li>';
    return;
  }

  // Запоминаем ключи в localStorage
  const cleared = pm5LoadClearedKeys(className);
  items.forEach(li => {
    const key = li.getAttribute('data-key');
    if (key) cleared.add(key);
  });
  pm5SaveClearedKeys(className, cleared);

  // Плавное исчезновение (stagger)
  const delayStep = 35;
  items.forEach((li, i) => {
    li.style.transitionDelay = (i * delayStep) + 'ms';
    li.classList.add('fade-out');
  });
  const total = 220 + (items.length * delayStep);
  window.setTimeout(() => {
    list.innerHTML = '<li class="empty">Список очищен</li>';
  }, total);
}

// Применяем сохранённый фильтр сразу при загрузке
document.addEventListener('DOMContentLoaded', function(){
  pm5ApplyClearedFilter('notifications');
  pm5ApplyClearedFilter('events');
});
</script>



<div id="exchangeConfirmModal" class="modal" onclick="exchangeModalBackdropClose(event)">
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="exchangeConfirmTitle">
    <h2 id="exchangeConfirmTitle" class="modal-title">Подтвердить обмен</h2>
    <div class="modal-sub" id="exchangeConfirmText">Вы уверены, что хотите подтвердить этот обмен?</div>
    <div class="modal-actions">
      <button class="btn" type="button" onclick="submitExchangeConfirm()">Подтвердить</button>
      <button class="btn" type="button" onclick="closeExchangeConfirmModal()">Отмена</button>
    </div>
  </div>
</div>

<script>
let exchangeConfirmId = 0;
function openExchangeConfirmModal(exchangeId){
  exchangeConfirmId = parseInt(exchangeId, 10) || 0;
  const m = document.getElementById('exchangeConfirmModal');
  const t = document.getElementById('exchangeConfirmText');
  if (!m || !t || exchangeConfirmId <= 0) return;
  t.textContent = 'Вы уверены, что хотите подтвердить этот обмен?';
  m.style.display = 'block';
}
function closeExchangeConfirmModal(){
  const m = document.getElementById('exchangeConfirmModal');
  if (m) m.style.display = 'none';
}
function exchangeModalBackdropClose(e){
  if (e.target && e.target.id === 'exchangeConfirmModal') closeExchangeConfirmModal();
}
function submitExchangeConfirm(){
  const t = document.getElementById('exchangeConfirmText');
  if (!t || exchangeConfirmId <= 0) return;
  t.textContent = 'Подтверждаем обмен...';
  fetch('exchange_confirm.php?id=' + encodeURIComponent(exchangeConfirmId), { credentials: 'same-origin' })
    .then(r => r.text())
    .then(msg => {
      t.textContent = (msg || 'Готово').replace(/\s+/g, ' ').trim();
      setTimeout(() => window.location.reload(), 900);
    })
    .catch(() => {
      t.textContent = 'Ошибка при подтверждении обмена. Попробуйте ещё раз.';
    });
}
</script>

</body>
</html>