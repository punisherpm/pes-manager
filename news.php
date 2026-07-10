<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/national_team_helpers.php';
require_once 'includes/trophy_helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

$user = $_SESSION['user'];
$club_id = intval($user['club_id']);
$is_admin = ($user['role'] === 'admin');
$is_admin_or_moderator = in_array($user['role'], array('admin', 'moderator'));

// ── Помощники ────────────────────────────────────────────────────────────────
function ne_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function ne_time_ago($dt) {
    $ts = is_int($dt) ? $dt : strtotime((string)$dt);
    if (!$ts) return '';
    $diff = time() - $ts;
    if ($diff < 0) $diff = 0;
    if ($diff < 60)    return 'только что';
    if ($diff < 3600)  return floor($diff / 60) . ' мин. назад';
    if ($diff < 86400) return floor($diff / 3600) . ' ч. назад';
    if ($diff < 604800) return floor($diff / 86400) . ' д. назад';
    return date('d.m.Y', $ts);
}

// Логотип клуба (герб) — uploads/logos/{id}.png
function ne_club_logo($cid) {
    $cid = intval($cid);
    if ($cid <= 0) return '';
    $p = 'uploads/logos/' . $cid . '.png';
    return file_exists($p) ? $p : '';
}
// Фото игрока — Sofifa CDN через прокси, либо локальное.
function ne_player_photo($id_sofifa, $pid) {
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf, 0, 3) . "/" . substr($sf, 3) . "/26_120.png");
    }
    if (file_exists('img/players/' . intval($pid) . '.png')) return 'img/players/' . intval($pid) . '.png';
    return '';
}
// Мини-герб стороны матча (клуб → герб, сборная → флаг/лого).
function ne_side_crest($is_nt, $club_id, $nt_name, $nt_logo, $nt_country) {
    if ($is_nt) {
        return '<span class="ntflag">' . pm5_nt_logo_html(array('name' => $nt_name, 'logo' => $nt_logo, 'country' => $nt_country), 18) . '</span>';
    }
    $l = ne_club_logo($club_id);
    return $l !== '' ? '<img class="mini" src="' . ne_h($l) . '" alt="">' : '';
}

// ── Сбор ленты из всех источников ────────────────────────────────────────────
function ne_build_feed($db) {
    $feed = array();

    // A) Сыгранные матчи
    // Время события — момент оформления (submitted_at): played_date хранит только
    // дату без времени (полночь), и «N ч. назад» от неё считались бессмысленно.
    $rm = mysql_query("
        SELECT m.id, m.home_score, m.away_score, m.played_date, m.submitted_at,
               m.home_participant_type, m.away_participant_type,
               m.home_club_id, m.away_club_id,
               hc.name AS home_club, ac.name AS away_club,
               hnt.name AS home_nt, hnt.logo AS home_nt_logo, hnt.country AS home_nt_country,
               ant.name AS away_nt, ant.logo AS away_nt_logo, ant.country AS away_nt_country,
               c.name AS comp_name, c.logo AS comp_logo, t.logo AS template_logo
        FROM matches m
        LEFT JOIN clubs hc ON hc.id = m.home_club_id
        LEFT JOIN clubs ac ON ac.id = m.away_club_id
        LEFT JOIN national_teams hnt ON hnt.id = m.home_national_team_id
        LEFT JOIN national_teams ant ON ant.id = m.away_national_team_id
        LEFT JOIN competitions c ON c.id = m.competition_id
        LEFT JOIN competition_templates t ON t.id = c.template_id
        WHERE m.status IN ('played','technical_home','technical_away','technical_both')
        ORDER BY COALESCE(m.submitted_at, m.played_date) DESC, m.id DESC
        LIMIT 100
    ", $db);
    if ($rm) {
        while ($r = mysql_fetch_assoc($rm)) {
            $h_nt = ($r['home_participant_type'] === 'national_team');
            $a_nt = ($r['away_participant_type'] === 'national_team');
            $hn = $h_nt ? $r['home_nt'] : $r['home_club'];
            $an = $a_nt ? $r['away_nt'] : $r['away_club'];
            if ($hn === null && $an === null) continue;
            $hc = ne_side_crest($h_nt, $r['home_club_id'], $r['home_nt'], $r['home_nt_logo'], $r['home_nt_country']);
            $ac = ne_side_crest($a_nt, $r['away_club_id'], $r['away_nt'], $r['away_nt_logo'], $r['away_nt_country']);
            $comp = $r['comp_name'] ? ' <span class="muted">· ' . ne_h($r['comp_name']) . '</span>' : '';
            $html = $hc . '<b>' . ne_h($hn) . '</b> <span class="score">' . intval($r['home_score']) . ':' . intval($r['away_score'])
                  . '</span> ' . $ac . '<b>' . ne_h($an) . '</b>' . $comp;
            $feed[] = array(
                'ts'   => strtotime(!empty($r['submitted_at']) ? $r['submitted_at'] : $r['played_date']),
                'icon' => 'fa-futbol', 'cat' => 'Матч',
                'logo' => pm5_competition_logo_url($r['comp_logo'], $r['template_logo']),
                'html' => $html, 'link' => 'match.php?id=' . intval($r['id']),
            );
        }
    }

    // B) Найден ИО (для клуба без тренера или вместо конкретного тренера)
    $ri = mysql_query("
        SELECT a.id, a.created_at, a.target_club_id, a.target_user_id,
               u.username AS sub_name,
               cl.name AS club_name,
               tu.username AS target_name, tu.club_id AS target_club2, tcl.name AS target_club_name
        FROM io_assignments a
        LEFT JOIN users u   ON u.id  = a.substitute_user_id
        LEFT JOIN clubs cl  ON cl.id = a.target_club_id
        LEFT JOIN users tu  ON tu.id = a.target_user_id
        LEFT JOIN clubs tcl ON tcl.id = tu.club_id
        WHERE a.revoked_at IS NULL
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT 100
    ", $db);
    if ($ri) {
        while ($r = mysql_fetch_assoc($ri)) {
            if (!$r['sub_name']) continue;
            $logo_cid = 0;
            if ($r['target_club_id'] && $r['club_name']) {
                // ИО клуба без тренера
                $html = '<b>' . ne_h($r['sub_name']) . '</b> стал ИО <span class="muted">·</span> <b>«' . ne_h($r['club_name']) . '»</b>';
                $link = 'club.php?club_id=' . intval($r['target_club_id']);
                $logo_cid = intval($r['target_club_id']);
            } elseif ($r['target_name']) {
                // ИО вместо конкретного тренера
                $html = '<b>' . ne_h($r['sub_name']) . '</b> стал ИО <span class="muted">· за</span> <b>' . ne_h($r['target_name']) . '</b>'
                      . ($r['target_club_name'] ? ' <span class="muted">·</span> <b>«' . ne_h($r['target_club_name']) . '»</b>' : '');
                $link = $r['target_club2'] ? ('club.php?club_id=' . intval($r['target_club2'])) : ('profile.php?user_id=' . intval($r['target_user_id']));
                $logo_cid = intval($r['target_club2']);
            } else {
                continue; // нет внятной цели — пропускаем
            }
            $feed[] = array(
                'ts'   => strtotime($r['created_at']),
                'icon' => 'fa-user-shield', 'cat' => 'ИО',
                'logo' => ne_club_logo($logo_cid),
                'html' => $html, 'link' => $link,
            );
        }
    }

    // C) Ставки в ТО
    $rb = mysql_query("
        SELECT b.id, b.bid_amount, b.bid_time, b.listing_id,
               p.id AS player_id, p.name AS player_name, p.id_sofifa,
               bu.username AS bidder_name, bc.name AS bidder_club
        FROM transfer_bids b
        LEFT JOIN transfer_listings tl ON tl.id = b.listing_id
        LEFT JOIN players p  ON p.id = tl.player_id
        LEFT JOIN users   bu ON bu.id = b.bidder_id
        LEFT JOIN clubs   bc ON bc.id = bu.club_id
        WHERE COALESCE(b.is_protection,0) = 0
        ORDER BY b.bid_time DESC, b.id DESC
        LIMIT 100
    ", $db);
    if ($rb) {
        while ($r = mysql_fetch_assoc($rb)) {
            if (!$r['player_name']) continue;
            $who = $r['bidder_club'] ? $r['bidder_club'] : ($r['bidder_name'] ? $r['bidder_name'] : 'Клуб');
            $amt = pm5_format_millions($r['bid_amount']);
            $html = '<b>' . ne_h($who) . '</b> <span class="muted">· ставка</span> <b class="amt">' . ne_h($amt)
                  . ' млн</b> <span class="muted">на</span> <b>«' . ne_h($r['player_name']) . '»</b>';
            $feed[] = array(
                'ts'   => strtotime($r['bid_time']),
                'icon' => 'fa-gavel', 'cat' => 'ТО',
                'logo' => ne_player_photo($r['id_sofifa'], $r['player_id']),
                'html' => $html, 'link' => 'lot.php?id=' . intval($r['listing_id']),
            );
        }
    }

    // D) Назначения тренеров (история контрактов: клубы и сборные)
    $rc = mysql_query("
        SELECT mc.id, mc.started_at, mc.subject_type, mc.club_id, mc.national_team_id,
               u.username AS coach, cl.name AS club_name,
               nt.name AS nt_name, nt.logo AS nt_logo, nt.country AS nt_country
        FROM manager_contracts mc
        LEFT JOIN users u ON u.id = mc.user_id
        LEFT JOIN clubs cl ON cl.id = mc.club_id
        LEFT JOIN national_teams nt ON nt.id = mc.national_team_id
        ORDER BY mc.started_at DESC, mc.id DESC
        LIMIT 100
    ", $db);
    if (!$rc) {
        // Старая схема без subject_type/national_team_id — только клубы.
        $rc = mysql_query("
            SELECT mc.id, mc.started_at, 'club' AS subject_type, mc.club_id, 0 AS national_team_id,
                   u.username AS coach, cl.name AS club_name,
                   NULL AS nt_name, NULL AS nt_logo, NULL AS nt_country
            FROM manager_contracts mc
            LEFT JOIN users u ON u.id = mc.user_id
            LEFT JOIN clubs cl ON cl.id = mc.club_id
            ORDER BY mc.started_at DESC, mc.id DESC
            LIMIT 100
        ", $db);
    }
    if ($rc) {
        while ($r = mysql_fetch_assoc($rc)) {
            if (!$r['coach']) continue;
            if ($r['subject_type'] === 'national_team') {
                if (!$r['nt_name']) continue;
                $html = '<b>' . ne_h($r['coach']) . '</b> <span class="muted">возглавил сборную</span> <b>«' . ne_h($r['nt_name']) . '»</b>';
                $feed[] = array('ts' => strtotime($r['started_at']), 'icon' => 'fa-flag', 'cat' => 'Сборная',
                    'logo_html' => pm5_nt_logo_html(array('name' => $r['nt_name'], 'logo' => $r['nt_logo'], 'country' => $r['nt_country']), 26),
                    'html' => $html, 'link' => '');
            } else {
                if (!$r['club_name']) continue;
                $html = '<b>' . ne_h($r['coach']) . '</b> <span class="muted">возглавил</span> <b>«' . ne_h($r['club_name']) . '»</b>';
                $feed[] = array('ts' => strtotime($r['started_at']), 'icon' => 'fa-user-tie', 'cat' => 'Тренер',
                    'logo' => ne_club_logo($r['club_id']),
                    'html' => $html, 'link' => 'club.php?club_id=' . intval($r['club_id']));
            }
        }
    }

    // E) Трофеи (вручение победителю соревнования)
    $rt = mysql_query("
        SELECT t.awarded_at, t.comp_name, t.comp_logo, t.trophy_image, t.club_id, t.national_team_id,
               u.username AS coach, c.name AS club_name, nt.name AS nt_name
        FROM trophies t
        LEFT JOIN users u ON u.id = t.user_id
        LEFT JOIN clubs c ON c.id = t.club_id
        LEFT JOIN national_teams nt ON nt.id = t.national_team_id
        ORDER BY t.awarded_at DESC, t.id DESC
        LIMIT 100
    ", $db);
    if ($rt) {
        while ($r = mysql_fetch_assoc($rt)) {
            $team = $r['club_name'] ? $r['club_name'] : ($r['nt_name'] ? $r['nt_name'] : '');
            if ($r['coach']) {
                $html = '<b>' . ne_h($r['coach']) . '</b> <span class="muted">выиграл трофей</span> <b>«' . ne_h($r['comp_name']) . '»</b>'
                      . ($team ? ' <span class="muted">·</span> ' . ne_h($team) : '');
            } elseif ($team) {
                $html = '<b>' . ne_h($team) . '</b> <span class="muted">выиграл трофей</span> <b>«' . ne_h($r['comp_name']) . '»</b>';
            } else {
                continue;
            }
            if ($r['club_id']) { $link = 'club.php?club_id=' . (int)$r['club_id']; }
            elseif ($r['national_team_id']) { $link = 'national_team.php?id=' . (int)$r['national_team_id']; }
            else { $link = 'hall_of_fame.php'; }
            $timg = function_exists('pm5_trophy_img') ? pm5_trophy_img($r) : '';
            $item = array('ts' => strtotime($r['awarded_at']), 'icon' => 'fa-trophy', 'cat' => 'Трофей', 'html' => $html, 'link' => $link);
            if ($timg !== '') { $item['logo'] = $timg; }
            $feed[] = $item;
        }
    }

    usort($feed, function ($a, $b) {
        if ($a['ts'] === $b['ts']) return 0;
        return ($a['ts'] < $b['ts']) ? 1 : -1;
    });
    return array_slice($feed, 0, 200);
}

function ne_avatar($it) {
    if (!empty($it['logo'])) {
        return '<span class="fico fimg"><img src="' . ne_h($it['logo']) . '" alt="" loading="lazy"></span>';
    }
    if (!empty($it['logo_html'])) {
        return '<span class="fico fimg">' . $it['logo_html'] . '</span>';
    }
    return '<span class="fico"><i class="fa-solid ' . ne_h($it['icon']) . '"></i></span>';
}

function ne_render_items($items) {
    foreach ($items as $it) {
        $tag = ($it['link'] !== '') ? 'a' : 'div';
        $href = ($it['link'] !== '') ? (' href="' . ne_h($it['link']) . '"') : '';
        echo '<' . $tag . ' class="frow"' . $href . '>'
           . ne_avatar($it)
           . '<span class="fbody"><span class="fcat">' . ne_h($it['cat']) . '</span>'
           . '<span class="ftext">' . $it['html'] . '</span></span>'
           . '<span class="ftime">' . ne_h(ne_time_ago($it['ts'])) . '</span>'
           . '</' . $tag . '>';
    }
}

define('NE_PAGE', 15); // событий за одну подгрузку

// ── AJAX: срез ленты по offset/limit (автообновление и «показать ещё») ───────
if (isset($_GET['ajax'])) {
    $offset = max(0, intval(isset($_GET['offset']) ? $_GET['offset'] : 0));
    $limit  = max(1, min(100, intval(isset($_GET['limit']) ? $_GET['limit'] : NE_PAGE)));
    $all = ne_build_feed($db);
    $slice = array_slice($all, $offset, $limit);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Has-More: ' . ((($offset + $limit) < count($all)) ? '1' : '0'));
    ne_render_items($slice);
    exit;
}

$feed = ne_build_feed($db);
$feed_total = count($feed);
$feed_init = array_slice($feed, 0, NE_PAGE);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Новости · онлайн-сводка</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg0:#05070b; --bg1:#0a0e15;
  --panel:rgba(15,20,30,.78); --panel2:rgba(12,16,24,.9);
  --stroke:rgba(255,255,255,.07);
  --accent:#b5ff3b; --accent2:#78c81f;
  --text:#f3f6ff; --muted:#8b93a7; --danger:#ff5c5c;
  --font-display:'Outfit',system-ui,sans-serif; --font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{min-height:100%;}
body{
  font-family:var(--font-display); color:var(--text);
  background:
    linear-gradient(180deg, rgba(4,6,10,.30) 0%, rgba(4,6,10,.52) 100%) center / cover no-repeat fixed,
    url('img/stadium_bg.jpg') center top / cover no-repeat fixed,
    #04060a;
  -webkit-font-smoothing:antialiased;
}
/* Стадионная фактура: зерно + виньетка по краям */
.bg-fx{position:fixed;inset:0;z-index:0;pointer-events:none;
  background:radial-gradient(130% 90% at 50% 0%, transparent 52%, rgba(0,0,0,.5) 100%);}
.bg-fx::before{content:'';position:absolute;inset:0;opacity:.045;
  background-image:url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size:150px;}
a{color:inherit;text-decoration:none;}
.wrap{max-width:960px;margin:0 auto;padding:0 24px;position:relative;z-index:1;}

/* ── Top bar ── */
.nav{height:78px;border-bottom:1px solid var(--stroke);position:sticky;top:0;z-index:50;
  background:rgba(5,7,11,.72);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);}
.nav-inner{display:flex;align-items:center;justify-content:space-between;height:100%;width:100%;padding:0 24px;}
.brand{display:flex;align-items:center;gap:12px;}
.brand-mark{width:46px;height:46px;border-radius:12px;display:grid;place-items:center;
  background:linear-gradient(135deg,var(--accent),var(--accent2));color:#05070b;font-size:15px;font-weight:800;letter-spacing:-.03em;
  box-shadow:0 0 24px rgba(181,255,59,.25);}
.nav-links{display:flex;gap:30px;align-items:center;}
.nav-links a{font-size:13px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);padding:6px 0;position:relative;transition:color .2s;}
.nav-links a:hover{color:var(--text);}
.nav-links a.active{color:var(--text);}
.nav-links a.active::after{content:'';position:absolute;left:0;right:0;bottom:-6px;height:2px;border-radius:2px;background:var(--accent);box-shadow:0 0 10px var(--accent);}
.nav-right{display:flex;align-items:center;gap:12px;}
.icon-btn{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;border:1px solid var(--stroke);background:rgba(255,255,255,.03);color:var(--muted);font-size:16px;cursor:pointer;transition:all .2s;}
.icon-btn:hover{color:var(--accent);border-color:rgba(181,255,59,.35);background:rgba(181,255,59,.06);}
.role-pill{display:inline-flex;align-items:center;gap:10px;padding:9px 14px;border-radius:12px;font-size:13px;font-weight:600;border:1px solid var(--stroke);background:rgba(255,255,255,.03);color:var(--text);}
.role-pill .ava{width:24px;height:24px;border-radius:50%;display:grid;place-items:center;background:rgba(181,255,59,.12);color:var(--accent);font-size:12px;}
.role-pill .chev{color:var(--muted);font-size:11px;}

/* header */
.head{display:flex;align-items:center;justify-content:space-between;padding:40px 0 22px;flex-wrap:wrap;gap:14px;}
.head h1{font-size:40px;font-weight:800;letter-spacing:-.02em;text-transform:uppercase;}
.head h1 .lime{color:var(--accent);}
.live{display:inline-flex;align-items:center;gap:9px;font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);}
.live .dot{width:9px;height:9px;border-radius:50%;background:var(--accent);box-shadow:0 0 0 0 rgba(181,255,59,.6);animation:pulse 1.8s infinite;}
@keyframes pulse{0%{box-shadow:0 0 0 0 rgba(181,255,59,.5);}70%{box-shadow:0 0 0 10px rgba(181,255,59,0);}100%{box-shadow:0 0 0 0 rgba(181,255,59,0);}}

/* feed */
.feed{display:flex;flex-direction:column;gap:10px;padding-bottom:60px;}
.frow{display:flex;align-items:center;gap:16px;padding:16px 18px;border:1px solid var(--stroke);border-radius:14px;
  background:linear-gradient(160deg,rgba(16,21,31,.72),rgba(9,12,18,.82));
  backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px);transition:border-color .2s,transform .2s;}
a.frow:hover{border-color:rgba(181,255,59,.35);transform:translateX(3px);}
.fico{width:46px;height:46px;flex:0 0 auto;border-radius:12px;display:grid;place-items:center;font-size:16px;
  background:rgba(181,255,59,.08);border:1px solid rgba(181,255,59,.2);color:var(--accent);}
.fico.fimg{background:none;border:none;padding:0;overflow:visible;}
.fico.fimg img{width:100%;height:100%;object-fit:contain;display:block;}
.ftext .mini{width:18px;height:18px;object-fit:contain;vertical-align:middle;margin-right:5px;}
.ftext .ntflag{display:inline-flex;vertical-align:middle;margin-right:6px;}
.fbody{flex:1;min-width:0;display:flex;flex-direction:column;gap:3px;}
.fcat{font-size:10px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);}
.ftext{font-size:14px;line-height:1.4;color:#dfe5f2;}
.ftext b{color:var(--text);font-weight:700;}
.ftext .muted{color:var(--muted);font-weight:400;}
.ftext .score{font-family:var(--font-mono);font-weight:700;color:var(--accent);padding:0 2px;}
.ftext .amt{color:var(--accent);}
.ftime{flex:0 0 auto;font-size:12px;color:var(--muted);white-space:nowrap;font-variant-numeric:tabular-nums;}
.empty{color:var(--muted);font-size:14px;padding:40px 0;text-align:center;}

/* «показать ещё» */
.more-wrap{display:flex;justify-content:center;padding:6px 0 70px;}
.more-btn{display:inline-flex;align-items:center;gap:10px;cursor:pointer;
  padding:13px 28px;border-radius:12px;font-family:var(--font-display);
  font-size:13px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--text);
  border:1px solid var(--stroke);background:rgba(255,255,255,.03);transition:all .2s;}
.more-btn:hover{border-color:rgba(181,255,59,.4);color:var(--accent);background:rgba(181,255,59,.06);}
.more-btn:disabled{opacity:.6;cursor:default;}
.more-btn i{color:var(--accent);}

@media(max-width:1100px){
  .nav-links{display:none;}
}
@media(max-width:700px){
  .nav-inner{padding:0 16px;}
  .wrap{padding:0 16px;}
  .role-pill{display:none;}
  .head h1{font-size:30px;}
  .ftime{display:none;}
}
</style>
</head>
<body>

<div class="bg-fx"></div>

<?php require_once 'includes/topheader.php'; ?>

<div class="wrap">
  <div class="head">
    <h1>Лента <span class="lime">событий</span></h1>
    <span class="live"><span class="dot"></span> Online</span>
  </div>

  <div class="feed" id="feed">
    <?php if ($feed_total === 0) { echo '<div class="empty">Событий пока нет.</div>'; } else { ne_render_items($feed_init); } ?>
  </div>

  <?php if ($feed_total > NE_PAGE): ?>
  <div class="more-wrap">
    <button type="button" class="more-btn" id="moreBtn" data-offset="<?php echo (int)count($feed_init); ?>">
      <i class="fa-solid fa-arrow-down"></i> Посмотреть ещё
    </button>
  </div>
  <?php endif; ?>
</div>

<script>
(function(){
  var feed = document.getElementById('feed');
  var btn  = document.getElementById('moreBtn');
  var PAGE = <?php echo (int)NE_PAGE; ?>;
  if (!feed) return;

  // Кол-во уже показанных событий (сколько обновлять/с какого грузить дальше).
  var loaded = feed.querySelectorAll('.frow').length;

  // «Посмотреть ещё» — догружаем следующий блок и добавляем в конец.
  if (btn) {
    btn.addEventListener('click', function(){
      var offset = parseInt(btn.getAttribute('data-offset'), 10) || loaded;
      btn.disabled = true;
      btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Загрузка…';
      fetch('news.php?ajax=1&offset=' + offset + '&limit=' + PAGE, {credentials:'same-origin'})
        .then(function(r){ return r.ok ? r.text().then(function(t){ return {t:t, more:r.headers.get('X-Has-More')}; }) : null; })
        .then(function(res){
          if (res === null) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-arrow-down"></i> Посмотреть ещё'; return; }
          feed.insertAdjacentHTML('beforeend', res.t);
          loaded = feed.querySelectorAll('.frow').length;
          btn.setAttribute('data-offset', String(loaded));
          if (res.more === '1') {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-arrow-down"></i> Посмотреть ещё';
          } else {
            btn.parentNode.removeChild(btn);
          }
        })
        .catch(function(){ btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-arrow-down"></i> Посмотреть ещё'; });
    });
  }

  // Автообновление: освежаем весь видимый диапазон (offset=0, limit=loaded).
  setInterval(function(){
    var cnt = feed.querySelectorAll('.frow').length || PAGE;
    fetch('news.php?ajax=1&offset=0&limit=' + cnt, {credentials:'same-origin'})
      .then(function(r){ return r.ok ? r.text() : null; })
      .then(function(html){ if (html !== null && html.indexOf('frow') !== -1) feed.innerHTML = html; })
      .catch(function(){});
  }, 20000);
})();
</script>
</body>
</html>
