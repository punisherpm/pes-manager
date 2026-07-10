<?php
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

$user = $_SESSION['user'];
$user_id = intval($user['id']);
$club_id = intval($user['club_id']);
$is_admin = ($user['role'] === 'admin');
$is_admin_or_moderator = in_array($user['role'], array('admin', 'moderator'));

// ── Помощники ────────────────────────────────────────────────────────────────
function st_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function st_club_logo($cid) { $p = 'uploads/logos/' . intval($cid) . '.png'; return (intval($cid) > 0 && file_exists($p)) ? $p : ''; }
function st_player_photo($id_sofifa, $pid) {
    if (!empty($id_sofifa) && strlen((string)$id_sofifa) >= 4) {
        $sf = str_pad((string)$id_sofifa, 6, '0', STR_PAD_LEFT);
        return "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf, 0, 3) . "/" . substr($sf, 3) . "/26_120.png");
    }
    if (file_exists('img/players/' . intval($pid) . '.png')) return 'img/players/' . intval($pid) . '.png';
    return 'img/players/default.png';
}
function st_q($db, $sql) { $r = mysql_query($sql, $db); $out = array(); if ($r) { while ($a = mysql_fetch_assoc($r)) $out[] = $a; } return $out; }
$PLAYED = "('played','technical_home','technical_away','technical_both')";

// =====================================================================
// ВКЛАДКА «ЛИГА» — выбор турнира (по умолчанию чемпионат клуба)
// =====================================================================
$lg_comps = st_q($db, "
    SELECT c.id, c.name, c.category
    FROM competitions c
    JOIN seasons s ON s.id = c.season_id AND s.status = 'active'
    WHERE c.status = 'active' AND c.type = 'league'
      AND EXISTS (SELECT 1 FROM competition_standings cs WHERE cs.competition_id = c.id)
    ORDER BY c.name
");
$lg = isset($_GET['lg']) ? intval($_GET['lg']) : 0;
if ($lg <= 0 && $club_id > 0) {
    $d = st_q($db, "SELECT cs.competition_id cid FROM competition_standings cs JOIN competitions c ON c.id=cs.competition_id JOIN seasons s ON s.id=c.season_id AND s.status='active' WHERE cs.club_id=$club_id AND c.status='active' AND c.type='league' LIMIT 1");
    if ($d) $lg = (int)$d[0]['cid'];
}
if ($lg <= 0 && !empty($lg_comps)) $lg = (int)$lg_comps[0]['id'];

$lg_card = array('n' => 0, 'g' => 0, 'hw' => 0, 'dr' => 0, 'aw' => 0);
$lg_scorers = array(); $lg_goals = array();
$lg_table = array(); $lg_agg = array(); $streak_w = array(); $streak_u = array();
$lg_extra = array('btts' => 0, 'csm' => 0, 'bigm' => '—', 'hightot' => '—', 'avg_home' => 0, 'avg_away' => 0);
if ($lg > 0) {
    $c = st_q($db, "SELECT COUNT(*) n, COALESCE(SUM(home_score+away_score),0) g,
                           SUM(home_score>away_score) hw, SUM(home_score=away_score) dr, SUM(away_score>home_score) aw
                    FROM matches WHERE competition_id=$lg AND status IN $PLAYED");
    if ($c) $lg_card = array('n'=>(int)$c[0]['n'],'g'=>(int)$c[0]['g'],'hw'=>(int)$c[0]['hw'],'dr'=>(int)$c[0]['dr'],'aw'=>(int)$c[0]['aw']);
    $lg_scorers = st_q($db, "
        SELECT p.id, p.name, p.id_sofifa, cl.name club, cl.id club_id, COUNT(*) goals
        FROM match_events e JOIN matches m ON m.id=e.match_id
        JOIN players p ON p.id=e.player_id LEFT JOIN clubs cl ON cl.id=p.club_id
        WHERE e.event_type='goal' AND m.competition_id=$lg
        GROUP BY e.player_id ORDER BY goals DESC, p.name LIMIT 10");
    $lg_goals = st_q($db, "
        SELECT cl.id club_id, cl.name, cs.points pts, cs.goals_for gf, cs.goals_against ga, cs.goal_difference gd
        FROM competition_standings cs JOIN clubs cl ON cl.id=cs.club_id
        WHERE cs.competition_id=$lg ORDER BY cs.position ASC, cl.name LIMIT 20");

    // ── Детальная сводка по клубам + общие метрики лиги (из сыгранных матчей) ──
    $mm = st_q($db, "SELECT home_club_id h, away_club_id a, home_score hs, away_score as2
                     FROM matches
                     WHERE competition_id=$lg AND status IN $PLAYED
                       AND home_club_id IS NOT NULL AND away_club_id IS NOT NULL
                     ORDER BY COALESCE(played_date, scheduled_date) ASC, id ASC");
    $seq = array();
    $big_margin = -1; $high_total = -1;
    foreach ($mm as $r) {
        $h=(int)$r['h']; $a=(int)$r['a']; $hs=(int)$r['hs']; $as=(int)$r['as2'];
        foreach (array($h, $a) as $cid) {
            if (!isset($lg_agg[$cid])) $lg_agg[$cid]=array('p'=>0,'w'=>0,'d'=>0,'l'=>0,'gf'=>0,'ga'=>0,'cs'=>0,'fts'=>0,'pts'=>0,
                'hw'=>0,'hd'=>0,'hl'=>0,'aw'=>0,'ad'=>0,'al'=>0);
            if (!isset($seq[$cid])) $seq[$cid]=array();
        }
        $lg_agg[$h]['p']++; $lg_agg[$h]['gf']+=$hs; $lg_agg[$h]['ga']+=$as; if($as==0)$lg_agg[$h]['cs']++; if($hs==0)$lg_agg[$h]['fts']++;
        $lg_agg[$a]['p']++; $lg_agg[$a]['gf']+=$as; $lg_agg[$a]['ga']+=$hs; if($hs==0)$lg_agg[$a]['cs']++; if($as==0)$lg_agg[$a]['fts']++;
        if ($hs>$as)      { $lg_agg[$h]['w']++; $lg_agg[$h]['pts']+=3; $lg_agg[$h]['hw']++; $lg_agg[$a]['l']++; $lg_agg[$a]['al']++; $seq[$h][]='W'; $seq[$a][]='L'; }
        elseif ($as>$hs)  { $lg_agg[$a]['w']++; $lg_agg[$a]['pts']+=3; $lg_agg[$a]['aw']++; $lg_agg[$h]['l']++; $lg_agg[$h]['hl']++; $seq[$a][]='W'; $seq[$h][]='L'; }
        else              { $lg_agg[$h]['d']++; $lg_agg[$a]['d']++; $lg_agg[$h]['pts']++; $lg_agg[$a]['pts']++; $lg_agg[$h]['hd']++; $lg_agg[$a]['ad']++; $seq[$h][]='D'; $seq[$a][]='D'; }
        if ($hs>0 && $as>0) $lg_extra['btts']++;
        if ($hs==0 || $as==0) $lg_extra['csm']++;
        $marg = abs($hs-$as); if ($marg>$big_margin) { $big_margin=$marg; $lg_extra['bigm'] = ($hs>=$as) ? ($hs.':'.$as) : ($as.':'.$hs); }
        $tot = $hs+$as; if ($tot>$high_total) { $high_total=$tot; $lg_extra['hightot'] = max($hs,$as).':'.min($hs,$as); }
    }
    if (!empty($lg_agg)) {
        $ids = implode(',', array_map('intval', array_keys($lg_agg)));
        $nm = array();
        foreach (st_q($db, "SELECT id, name FROM clubs WHERE id IN ($ids)") as $c2) { $nm[(int)$c2['id']]=$c2['name']; }
        foreach ($lg_agg as $cid=>$s) {
            $p = $s['p'];
            $sq = isset($seq[$cid]) ? $seq[$cid] : array();
            $form = array_slice($sq, -5); // последние 5 (хронологически)
            // лучшие серии за сезон
            $best_w=0; $best_unb=0; $run_w=0; $run_unb=0;
            foreach ($sq as $res) {
                $run_w = ($res==='W') ? $run_w+1 : 0;
                $run_unb = ($res!=='L') ? $run_unb+1 : 0;
                if ($run_w>$best_w) $best_w=$run_w;
                if ($run_unb>$best_unb) $best_unb=$run_unb;
            }
            // текущие серии (с конца)
            $cur_w=0; for ($i=count($sq)-1; $i>=0; $i--){ if($sq[$i]==='W') $cur_w++; else break; }
            $cur_unb=0; for ($i=count($sq)-1; $i>=0; $i--){ if($sq[$i]!=='L') $cur_unb++; else break; }
            $lg_table[] = array(
                'cid'=>$cid, 'name'=>isset($nm[$cid])?$nm[$cid]:('#'.$cid),
                'p'=>$p, 'w'=>$s['w'], 'd'=>$s['d'], 'l'=>$s['l'],
                'gf'=>$s['gf'], 'ga'=>$s['ga'], 'gd'=>$s['gf']-$s['ga'],
                'cs'=>$s['cs'], 'fts'=>$s['fts'], 'pts'=>$s['pts'],
                'avgf'=>$p?$s['gf']/$p:0, 'avga'=>$p?$s['ga']/$p:0,
                'ppg'=>$p?$s['pts']/$p:0, 'winp'=>$p?$s['w']*100/$p:0,
                'hw'=>$s['hw'],'hd'=>$s['hd'],'hl'=>$s['hl'],
                'aw'=>$s['aw'],'ad'=>$s['ad'],'al'=>$s['al'],
                'form'=>$form, 'cur_w'=>$cur_w, 'cur_unb'=>$cur_unb,
                'best_w'=>$best_w, 'best_unb'=>$best_unb,
            );
        }
        usort($lg_table, function($x,$y){
            if ($x['pts']!=$y['pts']) return $y['pts']-$x['pts'];
            if ($x['gd']!=$y['gd'])   return $y['gd']-$x['gd'];
            return $y['gf']-$x['gf'];
        });
        $streak_w = $lg_table;
        usort($streak_w, function($x,$y){ if($y['best_w']!=$x['best_w']) return $y['best_w']-$x['best_w']; return $y['pts']-$x['pts']; });
        $streak_w = array_slice($streak_w, 0, 8);
        $streak_u = $lg_table;
        usort($streak_u, function($x,$y){ if($y['best_unb']!=$x['best_unb']) return $y['best_unb']-$x['best_unb']; return $y['pts']-$x['pts']; });
        $streak_u = array_slice($streak_u, 0, 8);
    }
    if ($lg_card['n'] > 0) {
        $hg = st_q($db, "SELECT COALESCE(SUM(home_score),0) hs, COALESCE(SUM(away_score),0) as2 FROM matches WHERE competition_id=$lg AND status IN $PLAYED");
        if ($hg) { $lg_extra['avg_home'] = (int)$hg[0]['hs']/$lg_card['n']; $lg_extra['avg_away'] = (int)$hg[0]['as2']/$lg_card['n']; }
    }
}

// Гонка за очки по турам (накопительно, топ-6 клубов)
$race = array('rounds'=>array(), 'series'=>array());
if ($lg > 0) {
    $rmatches = st_q($db, "
        SELECT cr.round_number rn, m.home_club_id h, m.away_club_id a, m.home_score hs, m.away_score asc2
        FROM matches m JOIN competition_rounds cr ON cr.id=m.round_id
        WHERE m.competition_id=$lg AND m.status IN $PLAYED
          AND m.home_club_id IS NOT NULL AND m.away_club_id IS NOT NULL
        ORDER BY cr.round_number ASC, m.id ASC");
    $maxr = 0; $per = array();
    foreach ($rmatches as $r) {
        $rn=(int)$r['rn']; if($rn>$maxr)$maxr=$rn;
        $h=(int)$r['h']; $a=(int)$r['a']; $hs=(int)$r['hs']; $as=(int)$r['asc2'];
        $hp=0; $ap=0; if($hs>$as){$hp=3;}elseif($as>$hs){$ap=3;}else{$hp=1;$ap=1;}
        if(!isset($per[$h]))$per[$h]=array(); if(!isset($per[$a]))$per[$a]=array();
        $per[$h][$rn]=(isset($per[$h][$rn])?$per[$h][$rn]:0)+$hp;
        $per[$a][$rn]=(isset($per[$a][$rn])?$per[$a][$rn]:0)+$ap;
    }
    $cum=array(); $final=array();
    foreach ($per as $cid=>$rounds) { $c=0; $arr=array();
        for($i=1;$i<=$maxr;$i++){ $c += isset($rounds[$i])?$rounds[$i]:0; $arr[]=$c; }
        $cum[$cid]=$arr; $final[$cid]=$c; }
    arsort($final);
    $top = array_slice(array_keys($final), 0, 6);
    $names=array();
    if (!empty($top)) {
        $ids = implode(',', array_map('intval', $top));
        foreach (st_q($db, "SELECT id,name FROM clubs WHERE id IN ($ids)") as $cr2) $names[(int)$cr2['id']]=$cr2['name'];
    }
    for($i=1;$i<=$maxr;$i++) $race['rounds'][]=$i;
    foreach ($top as $cid) $race['series'][] = array('name'=>isset($names[$cid])?$names[$cid]:('#'.$cid), 'data'=>$cum[$cid]);
}

// Голы по минутам (распределение)
$gmin = array(0,0,0,0,0,0,0);
foreach (st_q($db, "SELECT minute FROM match_events WHERE event_type='goal' AND minute IS NOT NULL AND minute>0") as $r) {
    $m=(int)$r['minute'];
    if($m<=15)$gmin[0]++; elseif($m<=30)$gmin[1]++; elseif($m<=45)$gmin[2]++;
    elseif($m<=60)$gmin[3]++; elseif($m<=75)$gmin[4]++; elseif($m<=90)$gmin[5]++; else $gmin[6]++;
}

// =====================================================================
// ВКЛАДКА «ИГРОКИ»
// =====================================================================
$top_scorers = st_q($db, "
    SELECT p.id, p.name, p.id_sofifa, cl.name club, COUNT(*) goals
    FROM match_events e JOIN players p ON p.id=e.player_id LEFT JOIN clubs cl ON cl.id=p.club_id
    WHERE e.event_type='goal' GROUP BY e.player_id ORDER BY goals DESC, p.name LIMIT 12");
$top_mvp = st_q($db, "
    SELECT p.id, p.name, p.id_sofifa, cl.name club, COUNT(*) mvp
    FROM match_events e JOIN players p ON p.id=e.player_id LEFT JOIN clubs cl ON cl.id=p.club_id
    WHERE e.event_type='mvp' GROUP BY e.player_id ORDER BY mvp DESC, p.name LIMIT 12");
$age_rows = st_q($db, "SELECT age, COUNT(*) c FROM players WHERE age IS NOT NULL AND age BETWEEN 15 AND 45 AND club_id IS NOT NULL GROUP BY age ORDER BY age");

// Лидеры по характеристикам (переключатель). Колонки — из белого списка.
$attr_map = array('speed'=>'Скорость','shot_accuracy'=>'Удар','technique'=>'Техника',
                  'short_pass_accuracy'=>'Пас','defence'=>'Защита','stamina'=>'Выносливость','dribble_accuracy'=>'Дриблинг');
$attr_lead = array();
foreach ($attr_map as $col => $lab) {
    $rows = st_q($db, "SELECT name, $col v FROM players WHERE $col IS NOT NULL AND club_id IS NOT NULL ORDER BY $col DESC, name LIMIT 10");
    $L = array(); $V = array();
    foreach ($rows as $r) { $L[] = $r['name']; $V[] = (int)$r['v']; }
    $attr_lead[$col] = array('label'=>$lab, 'labels'=>$L, 'data'=>$V);
}
$nat_rows = st_q($db, "SELECT nationality, COUNT(*) c FROM players WHERE nationality IS NOT NULL AND nationality<>'' AND club_id IS NOT NULL GROUP BY nationality ORDER BY c DESC LIMIT 12");

// Радар: игроки клуба тренера (или топ-бомбардиры, если клуба нет)
$radar_where = ($club_id > 0) ? "p.club_id = $club_id" : "p.id IN (SELECT player_id FROM match_events WHERE event_type='goal' GROUP BY player_id ORDER BY COUNT(*) DESC LIMIT 20)";
$radar_rows = st_q($db, "
    SELECT p.id, p.name, p.attack, p.defence, p.speed, p.acceleration, p.technique, p.dribble_accuracy,
           p.short_pass_accuracy, p.long_pass_accuracy, p.shot_accuracy, p.shot_power, p.stamina, p.balance, p.mentality, p.teamwork
    FROM players p WHERE $radar_where ORDER BY p.name LIMIT 40");
$radar = array();
foreach ($radar_rows as $p) {
    $avg = function() { $s=0;$n=0; foreach (func_get_args() as $v){ if ($v!==null){$s+=(int)$v;$n++;} } return $n? round($s/$n):0; };
    $radar[] = array(
        'id'   => (int)$p['id'], 'name' => $p['name'],
        'vals' => array(
            (int)$p['attack'],
            (int)$p['defence'],
            $avg($p['speed'], $p['acceleration']),
            $avg($p['technique'], $p['dribble_accuracy']),
            $avg($p['short_pass_accuracy'], $p['long_pass_accuracy']),
            $avg($p['shot_accuracy'], $p['shot_power']),
            $avg($p['stamina'], $p['balance']),
            $avg($p['mentality'], $p['teamwork']),
        ),
    );
}

// =====================================================================
// ВКЛАДКА «ТРАНСФЕРЫ И ФИНАНСЫ»
// =====================================================================
$deals = st_q($db, "
    SELECT tl.current_bid price, p.name player, p.id_sofifa, p.id player_id,
           bc.name buyer_club, sc.name seller_club
    FROM transfer_listings tl
    JOIN players p ON p.id = tl.player_id
    LEFT JOIN users bu ON bu.id = tl.current_bidder_id LEFT JOIN clubs bc ON bc.id = bu.club_id
    LEFT JOIN users su ON su.id = tl.seller_id LEFT JOIN clubs sc ON sc.id = su.club_id
    WHERE tl.active = 0 AND tl.current_bidder_id IS NOT NULL AND tl.current_bid IS NOT NULL
    ORDER BY tl.current_bid DESC LIMIT 10");
$deal_types = st_q($db, "
    SELECT transfer_type t, COUNT(*) c, COALESCE(SUM(current_bid),0) s
    FROM transfer_listings WHERE active=0 AND current_bidder_id IS NOT NULL
    GROUP BY transfer_type ORDER BY c DESC");
$budgets = st_q($db, "
    SELECT cl.name, cl.budget, COALESCE((SELECT SUM(p.salary) FROM players p WHERE p.club_id=cl.id),0) fot
    FROM clubs cl WHERE cl.league_id IS NOT NULL ORDER BY cl.budget DESC LIMIT 12");
$spend_rows = st_q($db, "
    SELECT bc.name, COALESCE(SUM(tl.current_bid),0) spend
    FROM transfer_listings tl JOIN users bu ON bu.id=tl.current_bidder_id JOIN clubs bc ON bc.id=bu.club_id
    WHERE tl.active=0 AND tl.current_bidder_id IS NOT NULL
    GROUP BY bc.id ORDER BY spend DESC LIMIT 12");
// ФОТ vs очки
$fot_rows = st_q($db, "
    SELECT cl.name, COALESCE(SUM(p.salary),0) fot,
           (SELECT cs.points FROM competition_standings cs JOIN competitions c ON c.id=cs.competition_id
            WHERE cs.club_id=cl.id AND c.type='league' AND c.status='active' LIMIT 1) pts
    FROM clubs cl LEFT JOIN players p ON p.club_id=cl.id
    WHERE cl.league_id IS NOT NULL GROUP BY cl.id HAVING pts IS NOT NULL ORDER BY fot DESC LIMIT 30");

// =====================================================================
// ВКЛАДКА «ДИСЦИПЛИНА И ТРЕНЕРЫ»
// =====================================================================
$cards_top = st_q($db, "
    SELECT p.name, p.id_sofifa, p.id,
           SUM(e.event_type='yellow_card') y, SUM(e.event_type IN('red_card','second_yellow')) r
    FROM match_events e JOIN players p ON p.id=e.player_id
    WHERE e.event_type IN('yellow_card','red_card','second_yellow')
    GROUP BY e.player_id ORDER BY (SUM(e.event_type='yellow_card')+SUM(e.event_type IN('red_card','second_yellow'))*2) DESC LIMIT 10");
$cards_club = st_q($db, "
    SELECT cl.name,
           SUM(e.event_type='yellow_card') y, SUM(e.event_type IN('red_card','second_yellow')) r
    FROM match_events e JOIN clubs cl ON cl.id=e.club_id
    WHERE e.event_type IN('yellow_card','red_card','second_yellow')
    GROUP BY e.club_id ORDER BY (SUM(e.event_type='yellow_card')+SUM(e.event_type IN('red_card','second_yellow'))*2) DESC LIMIT 10");
$injuries = st_q($db, "
    SELECT cl.name, SUM(e.event_type='injury_light') light, SUM(e.event_type='injury_heavy') heavy
    FROM match_events e JOIN clubs cl ON cl.id=e.club_id
    WHERE e.event_type IN('injury_light','injury_heavy')
    GROUP BY e.club_id ORDER BY (SUM(e.event_type='injury_light')+SUM(e.event_type='injury_heavy')) DESC LIMIT 10");
$tenure = st_q($db, "
    SELECT u.username coach, cl.name club, mc.started_at
    FROM manager_contracts mc JOIN users u ON u.id=mc.user_id LEFT JOIN clubs cl ON cl.id=mc.club_id
    WHERE mc.ended_at IS NULL AND (mc.subject_type IS NULL OR mc.subject_type <> 'national_team') AND cl.name IS NOT NULL
    ORDER BY mc.started_at ASC LIMIT 12");

// ── данные для Chart.js ──────────────────────────────────────────────
$CH = array(
    'lgOutcome'  => array('hw'=>$lg_card['hw'], 'dr'=>$lg_card['dr'], 'aw'=>$lg_card['aw']),
    'lgGoals'    => array('labels'=>array(), 'pts'=>array(), 'gf'=>array(), 'ga'=>array(), 'gd'=>array(), 'w'=>array()),
    'clubs'      => array(),
    'age'        => array('labels'=>array(), 'data'=>array()),
    'radar'      => $radar,
    'attr'       => $attr_lead,
    'dealTypes'  => array('labels'=>array(), 'count'=>array(), 'sum'=>array()),
    'budgets'    => array('labels'=>array(), 'budget'=>array(), 'fot'=>array(), 'free'=>array()),
    'fot'        => array(),
    'injuries'   => array('labels'=>array(), 'light'=>array(), 'heavy'=>array()),
    'cards'      => array('labels'=>array(), 'y'=>array(), 'r'=>array()),
    'cardsClub'  => array('labels'=>array(), 'y'=>array(), 'r'=>array()),
    'race'       => $race,
    'gmin'       => array('labels'=>array('1–15','16–30','31–45','46–60','61–75','76–90','90+'), 'data'=>$gmin),
    'nat'        => array('labels'=>array(), 'data'=>array()),
    'spend'      => array('labels'=>array(), 'data'=>array()),
);
foreach ($lg_goals as $r) { $cid=(int)$r['club_id']; $CH['lgGoals']['labels'][] = $r['name']; $CH['lgGoals']['pts'][] = (int)$r['pts']; $CH['lgGoals']['gf'][] = (int)$r['gf']; $CH['lgGoals']['ga'][] = (int)$r['ga']; $CH['lgGoals']['gd'][] = (int)$r['gd']; $CH['lgGoals']['w'][] = isset($lg_agg[$cid]) ? (int)$lg_agg[$cid]['w'] : 0; }
foreach ($lg_table as $t) { $CH['clubs'][] = array('name'=>$t['name'], 'pts'=>$t['pts'], 'p'=>$t['p'], 'w'=>$t['w'], 'd'=>$t['d'], 'l'=>$t['l'], 'gf'=>$t['gf'], 'ga'=>$t['ga'], 'gd'=>$t['gd'], 'avgf'=>round($t['avgf'],2), 'avga'=>round($t['avga'],2), 'ppg'=>round($t['ppg'],2), 'winp'=>(int)round($t['winp']), 'cs'=>$t['cs'], 'fts'=>$t['fts'], 'bw'=>$t['best_w'], 'bu'=>$t['best_unb'], 'csr'=>($t['p']?(int)round($t['cs']*100/$t['p']):0)); }
foreach ($age_rows as $r) { $CH['age']['labels'][] = (int)$r['age']; $CH['age']['data'][] = (int)$r['c']; }
$tt = array('auction'=>'Аукцион','buyout'=>'Выкуп','swap'=>'Обмен','loan'=>'Аренда','draft'=>'Драфт');
foreach ($deal_types as $r) { $CH['dealTypes']['labels'][] = isset($tt[$r['t']])?$tt[$r['t']]:$r['t']; $CH['dealTypes']['count'][] = (int)$r['c']; $CH['dealTypes']['sum'][] = round((float)$r['s']/1000000, 1); }
foreach ($budgets as $r) { $b=round((float)$r['budget']/1000000,1); $f=round((float)$r['fot']/1000000,1); $CH['budgets']['labels'][] = $r['name']; $CH['budgets']['budget'][] = $b; $CH['budgets']['fot'][] = $f; $CH['budgets']['free'][] = round($b-$f,1); }
foreach ($fot_rows as $r) { $CH['fot'][] = array('x'=>round((float)$r['fot']/1000000,1), 'y'=>(int)$r['pts'], 'name'=>$r['name']); }
foreach ($injuries as $r) { $CH['injuries']['labels'][] = $r['name']; $CH['injuries']['light'][] = (int)$r['light']; $CH['injuries']['heavy'][] = (int)$r['heavy']; }
foreach ($cards_top as $r) { $CH['cards']['labels'][] = $r['name']; $CH['cards']['y'][] = (int)$r['y']; $CH['cards']['r'][] = (int)$r['r']; }
foreach ($cards_club as $r) { $CH['cardsClub']['labels'][] = $r['name']; $CH['cardsClub']['y'][] = (int)$r['y']; $CH['cardsClub']['r'][] = (int)$r['r']; }
foreach ($nat_rows as $r) { $CH['nat']['labels'][] = $r['nationality']; $CH['nat']['data'][] = (int)$r['c']; }
foreach ($spend_rows as $r) { $CH['spend']['labels'][] = $r['name']; $CH['spend']['data'][] = round((float)$r['spend']/1000000, 1); }

// JSON для графиков. Сайт на PHP 5.3 — флагов JSON_UNESCAPED_UNICODE/PARTIAL нет,
// поэтому чистим строки в валидный UTF-8 (иначе json_encode вернёт false → CH={}).
function st_utf8_fix($v) {
    if (is_array($v)) { $o = array(); foreach ($v as $k => $x) $o[$k] = st_utf8_fix($x); return $o; }
    if (is_string($v)) {
        if (function_exists('mb_check_encoding') && mb_check_encoding($v, 'UTF-8')) return $v;
        if (function_exists('iconv')) { $r = @iconv('UTF-8', 'UTF-8//IGNORE', $v); if ($r !== false) return $r; }
        return preg_replace('/[\x80-\xFF]/', '', $v);
    }
    return $v;
}
$CH_JSON = json_encode(st_utf8_fix($CH));
if (!is_string($CH_JSON) || $CH_JSON === '') { $CH_JSON = '{}'; }

// рендер лидерборда
function st_leader($rows, $valkey, $vallabel, $accent = true) {
    if (empty($rows)) { echo '<div class="empty">Нет данных.</div>'; return; }
    echo '<div class="lb">';
    $i = 0;
    foreach ($rows as $r) {
        $i++;
        $photo = st_player_photo(isset($r['id_sofifa'])?$r['id_sofifa']:'', isset($r['id'])?$r['id']:(isset($r['player_id'])?$r['player_id']:0));
        $sub = isset($r['club']) ? $r['club'] : (isset($r['buyer_club']) ? $r['buyer_club'] : '');
        echo '<div class="lb-row">'
           . '<span class="lb-rank">' . $i . '</span>'
           . '<img class="lb-photo" src="' . st_h($photo) . '" alt="" loading="lazy">'
           . '<span class="lb-main"><span class="lb-name">' . st_h($r['name']) . '</span>'
           . ($sub !== '' ? '<span class="lb-sub">' . st_h($sub) . '</span>' : '') . '</span>'
           . '<span class="lb-val' . ($accent ? ' acc' : '') . '">' . st_h($r[$valkey]) . '<small>' . st_h($vallabel) . '</small></span>'
           . '</div>';
    }
    echo '</div>';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Статистика</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<script src="js/chart.umd.min.js"></script>
<style>
:root{
  --panel:rgba(15,20,30,.78);--stroke:rgba(255,255,255,.07);
  --accent:#b5ff3b;--accent2:#78c81f;--text:#f3f6ff;--muted:#8b93a7;--danger:#ff5c5c;
  --font-display:'Outfit',system-ui,sans-serif;--font-mono:'JetBrains Mono',monospace;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html,body{min-height:100%;}
body{font-family:var(--font-display);color:var(--text);
  background:linear-gradient(180deg,rgba(4,6,10,.30),rgba(4,6,10,.52)) center/cover no-repeat fixed,
    url('img/stadium_bg.jpg') center top/cover no-repeat fixed,#04060a;-webkit-font-smoothing:antialiased;}
.bg-fx{position:fixed;inset:0;z-index:0;pointer-events:none;background:radial-gradient(130% 90% at 50% 0%,transparent 52%,rgba(0,0,0,.5) 100%);}
a{color:inherit;text-decoration:none;}
.wrap{max-width:1380px;margin:0 auto;padding:0 28px;position:relative;z-index:1;}
.nav{height:78px;border-bottom:1px solid var(--stroke);position:sticky;top:0;z-index:50;background:rgba(5,7,11,.72);backdrop-filter:blur(18px);}
.nav-inner{display:flex;align-items:center;justify-content:space-between;height:100%;width:100%;padding:0 24px;}
.brand{display:flex;align-items:center;gap:12px;}
.brand-mark{width:46px;height:46px;border-radius:12px;display:grid;place-items:center;background:linear-gradient(135deg,var(--accent),var(--accent2));color:#05070b;font-size:15px;font-weight:800;box-shadow:0 0 24px rgba(181,255,59,.25);}
.nav-links{display:flex;gap:30px;align-items:center;}
.nav-links a{font-size:13px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);padding:6px 0;position:relative;transition:color .2s;}
.nav-links a:hover,.nav-links a.active{color:var(--text);}
.nav-links a.active::after{content:'';position:absolute;left:0;right:0;bottom:-6px;height:2px;border-radius:2px;background:var(--accent);box-shadow:0 0 10px var(--accent);}
.back{display:inline-flex;align-items:center;gap:8px;font-size:13px;color:var(--muted);}
.back:hover{color:var(--accent);}

.head{display:flex;align-items:flex-end;justify-content:space-between;padding:44px 0 18px;flex-wrap:wrap;gap:14px;}
.head h1{font-size:44px;font-weight:800;letter-spacing:-.02em;text-transform:uppercase;}
.head h1 .lime{color:var(--accent);}

.tabs{display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid var(--stroke);margin-bottom:26px;}
.tab{padding:13px 20px;font-size:13px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:var(--muted);cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-1px;transition:color .2s,border-color .2s;}
.tab:hover{color:var(--text);}
.tab.active{color:var(--text);border-color:var(--accent);}
.tabpane{display:none;}
.tabpane.active{display:block;}

.grid{display:grid;gap:20px;margin-bottom:24px;}
.g2{grid-template-columns:repeat(2,1fr);}
.g4{grid-template-columns:repeat(4,1fr);}
.card{border-radius:18px;border:1px solid var(--stroke);background:linear-gradient(160deg,rgba(16,21,31,.72),rgba(9,12,18,.82));backdrop-filter:blur(9px);padding:20px 22px;}
.card h3{font-size:13px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;gap:10px;}
.statc .v{font-size:34px;font-weight:800;color:var(--accent);font-variant-numeric:tabular-nums;line-height:1;}
.statc .l{font-size:12px;color:var(--muted);margin-top:8px;letter-spacing:.06em;text-transform:uppercase;}
.chart-box{position:relative;height:300px;}
.empty{color:var(--muted);font-size:13px;padding:24px 0;text-align:center;}
.sel{font-family:var(--font-display);font-size:13px;font-weight:600;color:var(--text);background:rgba(255,255,255,.04);border:1px solid var(--stroke);border-radius:9px;padding:8px 12px;cursor:pointer;outline:none;}
.sel option,.sel optgroup{background:#0c1018;color:var(--text);}
.seg{display:inline-flex;gap:0;border:1px solid var(--stroke);border-radius:9px;overflow:hidden;background:rgba(255,255,255,.03);}
.seg button{font-family:var(--font-display);font-size:11px;font-weight:700;letter-spacing:.03em;text-transform:uppercase;color:var(--muted);background:none;border:none;padding:7px 12px;cursor:pointer;transition:all .15s;}
.seg button:hover{color:var(--text);}
.seg button.on{background:rgba(181,255,59,.14);color:var(--accent);}

.ctable-wrap{overflow-x:auto;margin:0 -4px;}
.ctable{width:100%;border-collapse:collapse;font-size:13px;font-variant-numeric:tabular-nums;white-space:nowrap;}
.ctable th{font-size:10px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);padding:8px 9px;text-align:center;border-bottom:1px solid var(--stroke);position:sticky;top:0;}
.ctable td{padding:9px 9px;text-align:center;border-bottom:1px solid rgba(255,255,255,.04);}
.ctable .lft{text-align:left;}
.ctable tbody tr:hover{background:rgba(255,255,255,.03);}
.ctable tr.mine{background:rgba(181,255,59,.07);}
.ctable tr.mine td{border-bottom-color:rgba(181,255,59,.15);}
.ctable .b{font-weight:800;color:var(--text);}
.ctable .acc{color:var(--accent);font-weight:700;}
.ctable .mut{color:var(--muted);}
.ctable .pos{color:#b5ff3b;}
.ctable .neg{color:#ff5c5c;}
.ctable a.pm5-link{font-weight:700;}
.ctable .club-cell{display:inline-flex;align-items:center;gap:9px;}
.ctable .club-logo{width:22px;height:22px;object-fit:contain;border-radius:5px;flex:0 0 auto;}
.ctable .club-logo.ph{display:grid;place-items:center;background:rgba(255,255,255,.05);color:var(--muted);font-size:11px;}
.ctable-note{font-size:11px;color:var(--muted);margin-top:12px;line-height:1.5;}
.ctable .split{color:var(--muted);}
.form-chain{display:inline-flex;gap:3px;}
.form-chain .fc{width:18px;height:18px;border-radius:5px;font-size:10px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;}
.form-chain .fc.w{background:#b5ff3b;color:#06120a;}
.form-chain .fc.d{background:rgba(255,255,255,.22);color:#fff;}
.form-chain .fc.l{background:#ff5c5c;color:#fff;}
.strk-cur{font-size:10px;font-weight:700;color:var(--accent);background:rgba(181,255,59,.12);border:1px solid rgba(181,255,59,.3);border-radius:999px;padding:1px 8px;margin-left:8px;}
.cmp-table{display:flex;flex-direction:column;}
.cmp-head{display:grid;grid-template-columns:1fr auto 1fr;gap:12px;padding-bottom:10px;font-size:13px;font-weight:800;color:var(--text);}
.cmp-head .av{text-align:right;} .cmp-head .bv{text-align:left;} .cmp-head .lbl{width:0;}
.cmp-row{display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:12px;padding:8px 0;border-top:1px solid rgba(255,255,255,.05);}
.cmp-row .av{text-align:right;font-weight:700;font-variant-numeric:tabular-nums;color:var(--text);}
.cmp-row .bv{text-align:left;font-weight:700;font-variant-numeric:tabular-nums;color:var(--text);}
.cmp-row .lbl{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);white-space:nowrap;}
.cmp-row .win{color:var(--accent);}
.lb{display:flex;flex-direction:column;}
.lb-row{display:flex;align-items:center;gap:12px;padding:9px 0;border-top:1px solid rgba(255,255,255,.05);}
.lb-row:first-child{border-top:none;}
.lb-rank{width:20px;font-family:var(--font-mono);color:var(--muted);font-size:13px;text-align:center;}
.lb-photo{width:34px;height:34px;object-fit:contain;flex:0 0 auto;}
.lb-main{flex:1;min-width:0;display:flex;flex-direction:column;}
.lb-name{font-size:14px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.lb-sub{font-size:11px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.lb-val{font-size:17px;font-weight:800;font-variant-numeric:tabular-nums;}
.lb-val.acc{color:var(--accent);}
.lb-val small{font-size:11px;font-weight:600;color:var(--muted);margin-left:3px;}

.tlist{display:flex;flex-direction:column;}
.tlist .row{display:flex;align-items:center;gap:12px;padding:10px 0;border-top:1px solid rgba(255,255,255,.05);font-size:14px;}
.tlist .row:first-child{border-top:none;}
.tlist .logo{width:28px;height:28px;object-fit:contain;flex:0 0 auto;}
.tlist .nm{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.tlist .vv{font-family:var(--font-mono);color:var(--accent);font-weight:700;}

@media(max-width:1100px){.nav-links{display:none;}.g4{grid-template-columns:repeat(2,1fr);}.g2{grid-template-columns:1fr;}}
@media(max-width:600px){.wrap{padding:0 16px;}.nav-inner{padding:0 16px;}.head h1{font-size:30px;}.g4{grid-template-columns:1fr;}}
</style>
</head>
<body>
<div class="bg-fx"></div>

<?php require_once 'includes/topheader.php'; ?>

<div class="wrap">
  <div class="head"><h1>Стат<span class="lime">истика</span></h1></div>

  <div class="tabs">
    <div class="tab active" data-tab="league">Лига и матчи</div>
    <div class="tab" data-tab="players">Игроки</div>
    <div class="tab" data-tab="market">Трансферы и финансы</div>
    <div class="tab" data-tab="disc">Дисциплина и тренеры</div>
    <div class="tab" data-tab="compare">Сравнение клубов</div>
  </div>

  <!-- ЛИГА -->
  <div class="tabpane active" id="tab-league">
    <div style="margin-bottom:20px;">
      <?php if (!empty($lg_comps)): ?>
      <select class="sel" onchange="location.href='statistics.php?lg='+this.value+'#league'">
        <?php foreach ($lg_comps as $c): ?>
        <option value="<?php echo (int)$c['id']; ?>" <?php echo ((int)$c['id']===$lg?'selected':''); ?>><?php echo st_h($c['name']); ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
    </div>
    <div class="grid g4">
      <div class="card statc"><div class="v"><?php echo $lg_card['n']; ?></div><div class="l">Матчей сыграно</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['g']; ?></div><div class="l">Голов забито</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?number_format($lg_card['g']/$lg_card['n'],2,',',''):'0'; ?></div><div class="l">Голов за матч</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?round($lg_card['hw']*100/$lg_card['n']):0; ?>%</div><div class="l">Домашних побед</div></div>
    </div>
    <div class="grid g4">
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?round($lg_card['dr']*100/$lg_card['n']):0; ?>%</div><div class="l">Ничьих</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?round($lg_card['aw']*100/$lg_card['n']):0; ?>%</div><div class="l">Побед гостей</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?round($lg_extra['btts']*100/$lg_card['n']):0; ?>%</div><div class="l">Обе забивали</div></div>
      <div class="card statc"><div class="v"><?php echo st_h($lg_extra['bigm']); ?></div><div class="l">Крупнейший счёт</div></div>
    </div>
    <div class="grid g4">
      <div class="card statc"><div class="v"><?php echo number_format($lg_extra['avg_home'],2,',',''); ?></div><div class="l">Ø голов хозяев</div></div>
      <div class="card statc"><div class="v"><?php echo number_format($lg_extra['avg_away'],2,',',''); ?></div><div class="l">Ø голов гостей</div></div>
      <div class="card statc"><div class="v"><?php echo $lg_card['n']?round($lg_extra['csm']*100/$lg_card['n']):0; ?>%</div><div class="l">Матчей «на ноль»</div></div>
      <div class="card statc"><div class="v"><?php echo (int)count($lg_table); ?></div><div class="l">Клубов в лиге</div></div>
    </div>
    <div class="grid g2">
      <div class="card"><h3>Бомбардиры турнира</h3><?php st_leader($lg_scorers, 'goals', 'гол'); ?></div>
      <div class="card"><h3>Исходы матчей</h3><div class="chart-box"><canvas id="cOutcome"></canvas></div></div>
    </div>
    <div class="card">
      <h3>Показатели клубов
        <span class="seg" data-for="cGoals">
          <button class="on" data-m="pts">Очки</button><button data-m="w">Победы</button><button data-m="gf">Забито</button><button data-m="ga">Пропущено</button><button data-m="gd">Разница</button>
        </span>
      </h3>
      <div class="chart-box" style="height:380px;"><canvas id="cGoals"></canvas></div>
    </div>

    <div class="card">
      <h3>Сводка по клубам · детально</h3>
      <?php if (empty($lg_table)): ?>
        <div class="empty">Нет сыгранных матчей в этой лиге.</div>
      <?php else: ?>
      <div class="ctable-wrap">
        <table class="ctable">
          <thead>
            <tr>
              <th class="lft">#</th><th class="lft">Клуб</th>
              <th title="Игры">И</th><th title="Победы">В</th><th title="Ничьи">Н</th><th title="Поражения">П</th>
              <th title="Забито">ЗМ</th><th title="Пропущено">ПМ</th><th title="Разница мячей">±</th>
              <th title="Среднее забитых за матч">Ø&nbsp;ЗМ</th><th title="Среднее пропущенных за матч">Ø&nbsp;ПМ</th>
              <th title="Матчей «на ноль» (не пропустил)">СМ</th><th title="Матчей без забитых">БЗ</th>
              <th title="Дома: победы-ничьи-поражения">Дома</th><th title="В гостях: победы-ничьи-поражения">Гости</th>
              <th title="Процент побед">%В</th><th title="Очки">О</th><th title="Очков за игру">О/И</th>
              <th class="lft" title="Последние 5 матчей (новые — справа)">Форма</th>
            </tr>
          </thead>
          <tbody>
            <?php $pos=0; foreach ($lg_table as $t): $pos++; $mine = ((int)$t['cid']===$club_id); ?>
            <tr<?php echo $mine?' class="mine"':''; ?>>
              <td class="lft mut"><?php echo $pos; ?></td>
              <td class="lft"><a class="pm5-link club-cell" href="club.php?club_id=<?php echo (int)$t['cid']; ?>"><?php $clogo=st_club_logo($t['cid']); if($clogo): ?><img class="club-logo" src="<?php echo st_h($clogo); ?>" alt=""><?php else: ?><span class="club-logo ph"><i class="fa-solid fa-shield-halved"></i></span><?php endif; ?><span><?php echo st_h($t['name']); ?></span></a></td>
              <td><?php echo (int)$t['p']; ?></td>
              <td class="pos"><?php echo (int)$t['w']; ?></td>
              <td><?php echo (int)$t['d']; ?></td>
              <td class="neg"><?php echo (int)$t['l']; ?></td>
              <td><?php echo (int)$t['gf']; ?></td>
              <td><?php echo (int)$t['ga']; ?></td>
              <td class="<?php echo $t['gd']>0?'pos':($t['gd']<0?'neg':''); ?>"><?php echo ($t['gd']>0?'+':'').(int)$t['gd']; ?></td>
              <td class="acc"><?php echo number_format($t['avgf'],2,',',''); ?></td>
              <td><?php echo number_format($t['avga'],2,',',''); ?></td>
              <td><?php echo (int)$t['cs']; ?></td>
              <td><?php echo (int)$t['fts']; ?></td>
              <td class="split"><?php echo (int)$t['hw'].'-'.(int)$t['hd'].'-'.(int)$t['hl']; ?></td>
              <td class="split"><?php echo (int)$t['aw'].'-'.(int)$t['ad'].'-'.(int)$t['al']; ?></td>
              <td><?php echo round($t['winp']); ?>%</td>
              <td class="b"><?php echo (int)$t['pts']; ?></td>
              <td class="mut"><?php echo number_format($t['ppg'],2,',',''); ?></td>
              <td class="lft"><span class="form-chain"><?php $fl=array('W'=>'В','D'=>'Н','L'=>'П'); foreach($t['form'] as $f){ echo '<span class="fc '.strtolower($f).'" title="'.$fl[$f].'">'.$fl[$f].'</span>'; } ?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="ctable-note">Победы/ничьи/поражения и средние — по сыгранным матчам лиги (вкл. технические результаты). Сортировка: очки → разница → забитые. «Форма» — последние 5 матчей, новые справа.</div>
      <?php endif; ?>
    </div>

    <?php if (!empty($lg_table)): ?>
    <div class="grid g2">
      <div class="card">
        <h3>Серии побед</h3>
        <div class="tlist">
          <?php foreach ($streak_w as $t): ?>
          <div class="row">
            <span class="nm"><b><?php echo st_h($t['name']); ?></b><?php if ($t['cur_w']>0): ?> <span class="strk-cur" title="Текущая серия побед">сейчас <?php echo (int)$t['cur_w']; ?></span><?php endif; ?></span>
            <span class="vv"><?php echo (int)$t['best_w']; ?> подряд</span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="card">
        <h3>Серии без поражений</h3>
        <div class="tlist">
          <?php foreach ($streak_u as $t): ?>
          <div class="row">
            <span class="nm"><b><?php echo st_h($t['name']); ?></b><?php if ($t['cur_unb']>0): ?> <span class="strk-cur" title="Текущая серия без поражений">сейчас <?php echo (int)$t['cur_unb']; ?></span><?php endif; ?></span>
            <span class="vv"><?php echo (int)$t['best_unb']; ?> подряд</span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <div class="card"><h3>Гонка за очки · по турам</h3><div class="chart-box" style="height:340px;"><canvas id="cRace"></canvas></div></div>
    <div class="card"><h3>Голы по минутам</h3><div class="chart-box" style="height:300px;"><canvas id="cMin"></canvas></div></div>
  </div>

  <!-- ИГРОКИ -->
  <div class="tabpane" id="tab-players">
    <div class="grid g2">
      <div class="card"><h3>Лучшие бомбардиры</h3><?php st_leader($top_scorers, 'goals', 'гол'); ?></div>
      <div class="card"><h3>Лучшие игроки матчей (MVP)</h3><?php st_leader($top_mvp, 'mvp', 'MVP'); ?></div>
    </div>
    <div class="grid g2">
      <div class="card">
        <h3>Лидеры по характеристике
          <?php if (!empty($attr_lead)): ?>
          <select class="sel" id="attrSel" style="font-size:12px;padding:6px 9px;">
            <?php foreach ($attr_lead as $col=>$a): ?><option value="<?php echo st_h($col); ?>"><?php echo st_h($a['label']); ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
        </h3>
        <div class="chart-box" style="height:340px;"><canvas id="cAttr"></canvas></div>
      </div>
      <div class="card">
        <h3>Радар · сравнение</h3>
        <?php if (!empty($radar)): ?>
        <div style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
          <select class="sel" id="radarSel" style="font-size:12px;padding:6px 9px;">
            <?php foreach ($radar as $idx=>$p): ?><option value="<?php echo $idx; ?>"><?php echo st_h($p['name']); ?></option><?php endforeach; ?>
          </select>
          <select class="sel" id="radarSel2" style="font-size:12px;padding:6px 9px;">
            <option value="-1">— сравнить с… —</option>
            <?php foreach ($radar as $idx=>$p): ?><option value="<?php echo $idx; ?>"><?php echo st_h($p['name']); ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="chart-box"><canvas id="cRadar"></canvas></div>
      </div>
    </div>
    <div class="grid g2">
      <div class="card"><h3>Возраст игроков лиги</h3><div class="chart-box"><canvas id="cAge"></canvas></div></div>
      <div class="card"><h3>География · национальности</h3><div class="chart-box" style="height:340px;"><canvas id="cNat"></canvas></div></div>
    </div>
  </div>

  <!-- ТРАНСФЕРЫ И ФИНАНСЫ -->
  <div class="tabpane" id="tab-market">
    <div class="grid g2">
      <div class="card"><h3>Самые дорогие сделки</h3>
        <?php if (empty($deals)): ?><div class="empty">Завершённых сделок нет.</div><?php else: ?>
        <div class="lb"><?php $i=0; foreach($deals as $d): $i++; ?>
          <div class="lb-row">
            <span class="lb-rank"><?php echo $i; ?></span>
            <img class="lb-photo" src="<?php echo st_h(st_player_photo($d['id_sofifa'],$d['player_id'])); ?>" alt="" loading="lazy">
            <span class="lb-main"><span class="lb-name"><?php echo st_h($d['player']); ?></span><span class="lb-sub"><?php echo st_h($d['buyer_club']?$d['buyer_club']:'—'); ?></span></span>
            <span class="lb-val acc"><?php echo st_h(pm5_format_millions($d['price'])); ?><small>млн</small></span>
          </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
      </div>
      <div class="card">
        <h3>Типы сделок
          <span class="seg" data-for="cDeals">
            <button class="on" data-m="count">Кол-во</button><button data-m="sum">Сумма</button>
          </span>
        </h3>
        <div class="chart-box"><canvas id="cDeals"></canvas></div>
      </div>
    </div>
    <div class="grid g2">
      <div class="card">
        <h3>Клубы · млн
          <span class="seg" data-for="cBudget">
            <button class="on" data-m="budget">Бюджет</button><button data-m="fot">ФОТ</button><button data-m="free">Свободно</button>
          </span>
        </h3>
        <div class="chart-box" style="height:360px;"><canvas id="cBudget"></canvas></div>
      </div>
      <div class="card"><h3>Зарплатный фонд vs очки</h3><div class="chart-box" style="height:360px;"><canvas id="cFot"></canvas></div></div>
    </div>
    <div class="card"><h3>Расходы клубов на трансферы · млн</h3><div class="chart-box" style="height:340px;"><canvas id="cSpend"></canvas></div></div>
  </div>

  <!-- ДИСЦИПЛИНА И ТРЕНЕРЫ -->
  <div class="tabpane" id="tab-disc">
    <div class="grid g2">
      <div class="card">
        <h3>Антирейтинг · карточки
          <span class="seg" data-for="cCards">
            <button class="on" data-m="players">Игроки</button><button data-m="clubs">Клубы</button>
          </span>
        </h3>
        <div class="chart-box" style="height:360px;"><canvas id="cCards"></canvas></div>
      </div>
      <div class="card"><h3>Травмы по клубам</h3><div class="chart-box" style="height:360px;"><canvas id="cInj"></canvas></div></div>
    </div>
    <div class="card"><h3>Дольше всех у руля</h3>
      <?php if (empty($tenure)): ?><div class="empty">Нет данных.</div><?php else: ?>
      <div class="tlist"><?php foreach($tenure as $t): $days=max(0,floor((time()-strtotime($t['started_at']))/86400)); $lg2=st_club_logo(0); ?>
        <div class="row">
          <span class="nm"><b><?php echo st_h($t['coach']); ?></b> <span style="color:var(--muted);">· <?php echo st_h($t['club']); ?></span></span>
          <span class="vv"><?php echo (int)$days; ?> дн.</span>
        </div>
      <?php endforeach; ?></div>
      <?php endif; ?>
    </div>
  </div>

  <!-- СРАВНЕНИЕ КЛУБОВ -->
  <div class="tabpane" id="tab-compare">
    <?php if (count($lg_table) < 2): ?>
      <div class="card"><div class="empty">Для сравнения нужно минимум два клуба с сыгранными матчами в выбранной лиге. Выберите лигу на вкладке «Лига и матчи».</div></div>
    <?php else: ?>
    <div class="card">
      <h3>Сравнение клубов · выбранная лига</h3>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
        <select class="sel" id="cmpA"></select>
        <span style="color:var(--muted);font-weight:800;">vs</span>
        <select class="sel" id="cmpB"></select>
      </div>
    </div>
    <div class="grid g2">
      <div class="card"><h3>Профиль · нормировано к лидерам лиги</h3><div class="chart-box" style="height:360px;"><canvas id="cCompare"></canvas></div></div>
      <div class="card"><h3>Показатели лицом к лицу</h3><div id="cmpTable" class="cmp-table"></div></div>
    </div>
    <?php endif; ?>
  </div>
</div>

<script>
var CH = <?php echo $CH_JSON; ?>;
var AX = ['Атака','Защита','Скорость','Техника','Пас','Удар','Физика','Ментал.'];
var LIME='#b5ff3b', LIME2='rgba(181,255,59,.55)', RED='#ff5c5c', GREY='rgba(255,255,255,.18)', MUT='#8b93a7';
var PAL=['#b5ff3b','#5ad1c9','#f6c94a','#9b8cff','#ff8f6b','#6bbcff'];
if (window.Chart){
  Chart.defaults.color = MUT;
  Chart.defaults.font.family = "'Outfit',system-ui,sans-serif";
  Chart.defaults.borderColor = 'rgba(255,255,255,.06)';
}

var built = {}, charts = {};
function gridX(){return {grid:{color:'rgba(255,255,255,.05)'}};}
// безопасное создание графика: getElementById + видимое сообщение об ошибке
function mk(id, cfg){
  var el = document.getElementById(id);
  if (!el) return;
  var box = el.parentNode;
  if (!window.Chart){ box.innerHTML = '<div class="empty">Chart.js не загрузился</div>'; return; }
  try { return new Chart(el, cfg); }
  catch(e){ box.innerHTML = '<div class="empty">Ошибка графика: ' + (e && e.message ? e.message : e) + '</div>'; }
}
function ds1(data,label,color,bd){return {label:label,data:data,backgroundColor:color||LIME2,borderColor:bd||LIME,borderWidth:1};}
function goalMeta(m){return ({pts:['Очки',LIME2,LIME],w:['Победы','rgba(246,201,74,.45)','#f6c94a'],gf:['Забито',LIME2,LIME],ga:['Пропущено','rgba(255,92,92,.4)',RED],gd:['Разница','rgba(90,209,201,.4)','#5ad1c9']})[m];}

function build(tab){
  if (built[tab]) return; built[tab]=1;
  if (tab==='league'){
    charts.cOutcome = mk('cOutcome',{type:'doughnut',data:{labels:['Победа хозяев','Ничья','Победа гостей'],
      datasets:[{data:[CH.lgOutcome.hw,CH.lgOutcome.dr,CH.lgOutcome.aw],backgroundColor:[LIME,MUT,RED],borderWidth:0}]},
      options:{plugins:{legend:{position:'bottom'}},cutout:'60%',maintainAspectRatio:false}});
    var gm=goalMeta('pts');
    charts.cGoals = mk('cGoals',{type:'bar',data:{labels:CH.lgGoals.labels,datasets:[ds1(CH.lgGoals.pts,gm[0],gm[1],gm[2])]},
      options:{maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
    var rds=[];
    for(var i=0;i<(CH.race.series||[]).length;i++){var s=CH.race.series[i];rds.push({label:s.name,data:s.data,borderColor:PAL[i%PAL.length],backgroundColor:PAL[i%PAL.length],tension:.25,borderWidth:2,pointRadius:2});}
    charts.cRace = mk('cRace',{type:'line',data:{labels:CH.race.rounds,datasets:rds},
      options:{maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{position:'bottom'}},scales:{x:Object.assign({title:{display:true,text:'Тур'}},gridX()),y:gridX()}}});
    charts.cMin = mk('cMin',{type:'bar',data:{labels:CH.gmin.labels,datasets:[ds1(CH.gmin.data,'Голы')]},
      options:{maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
  }
  if (tab==='players'){
    var ak = Object.keys(CH.attr||{});
    if (ak.length){ var a=CH.attr[ak[0]];
      charts.cAttr = mk('cAttr',{type:'bar',data:{labels:a.labels,datasets:[ds1(a.data,a.label)]},
        options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:Object.assign({min:0,max:99},gridX()),y:gridX()}}});
    }
    if (CH.radar && CH.radar.length){
      charts.cRadar = mk('cRadar',{type:'radar',data:{labels:AX,datasets:[{label:CH.radar[0].name,data:CH.radar[0].vals,
        backgroundColor:'rgba(181,255,59,.18)',borderColor:LIME,pointBackgroundColor:LIME}]},
        options:{maintainAspectRatio:false,scales:{r:{min:0,max:99,grid:{color:'rgba(255,255,255,.08)'},angleLines:{color:'rgba(255,255,255,.08)'},pointLabels:{color:'#f3f6ff',font:{size:12}},ticks:{display:false}}},plugins:{legend:{display:false,position:'bottom'}}}});
    }
    charts.cAge = mk('cAge',{type:'bar',data:{labels:CH.age.labels,datasets:[ds1(CH.age.data,'Игроков')]},
      options:{maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
    charts.cNat = mk('cNat',{type:'bar',data:{labels:CH.nat.labels,datasets:[ds1(CH.nat.data,'Игроков','rgba(90,209,201,.5)','#5ad1c9')]},
      options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
  }
  if (tab==='market'){
    charts.cDeals = mk('cDeals',{type:'doughnut',data:{labels:CH.dealTypes.labels,datasets:[{data:CH.dealTypes.count,
      backgroundColor:[LIME,'#5ad1c9','#f6c94a','#9b8cff','#ff8f6b'],borderWidth:0}]},
      options:{maintainAspectRatio:false,plugins:{legend:{position:'bottom'}},cutout:'58%'}});
    charts.cBudget = mk('cBudget',{type:'bar',data:{labels:CH.budgets.labels,datasets:[ds1(CH.budgets.budget,'Бюджет')]},
      options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
    charts.cFot = mk('cFot',{type:'scatter',data:{datasets:[{data:CH.fot,backgroundColor:LIME,pointRadius:6,pointHoverRadius:8}]},
      options:{maintainAspectRatio:false,plugins:{legend:{display:false},tooltip:{callbacks:{label:function(c){return c.raw.name+': ФОТ '+c.raw.x+' млн, '+c.raw.y+' очк.';}}}},
      scales:{x:Object.assign({title:{display:true,text:'ФОТ, млн'}},gridX()),y:Object.assign({title:{display:true,text:'Очки'}},gridX())}}});
    charts.cSpend = mk('cSpend',{type:'bar',data:{labels:CH.spend.labels,datasets:[ds1(CH.spend.data,'Потрачено, млн','rgba(155,140,255,.5)','#9b8cff')]},
      options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:gridX(),y:gridX()}}});
  }
  if (tab==='disc'){
    charts.cCards = mk('cCards',{type:'bar',data:{labels:CH.cards.labels,datasets:[
      {label:'Жёлтые',data:CH.cards.y,backgroundColor:'rgba(246,201,74,.6)',borderColor:'#f6c94a',borderWidth:1},
      {label:'Красные',data:CH.cards.r,backgroundColor:'rgba(255,92,92,.6)',borderColor:RED,borderWidth:1}]},
      options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{position:'bottom'}},scales:{x:Object.assign({stacked:true},gridX()),y:Object.assign({stacked:true},gridX())}}});
    charts.cInj = mk('cInj',{type:'bar',data:{labels:CH.injuries.labels,datasets:[
      {label:'Лёгкие',data:CH.injuries.light,backgroundColor:LIME2,borderColor:LIME,borderWidth:1},
      {label:'Тяжёлые',data:CH.injuries.heavy,backgroundColor:'rgba(255,92,92,.5)',borderColor:RED,borderWidth:1}]},
      options:{indexAxis:'y',maintainAspectRatio:false,plugins:{legend:{position:'bottom'}},scales:{x:Object.assign({stacked:true},gridX()),y:Object.assign({stacked:true},gridX())}}});
  }
  if (tab==='compare'){ cmpInit(); }
}

/* ── сравнение клубов ── */
var CMP_AX=['Атака','Оборона','Очки/игра','Победы %','«Сухие» %'];
var cmpMax=null;
function cmpAxes(c){ return [c.avgf, (cmpMax.avga - c.avga), c.ppg, c.winp, c.csr]; }
function cmpNorm(raw){ var mx=[cmpMax.avgf, cmpMax.avga, cmpMax.ppg, cmpMax.winp, cmpMax.csr]; var o=[]; for(var i=0;i<raw.length;i++){ o.push(Math.max(0,Math.round(raw[i]/(mx[i]||1)*100))); } return o; }
function cmpFmt(x){ return (Math.round(x*100)/100).toFixed(2).replace('.',','); }
function cmpEsc(s){ return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
function cmpInit(){
  var cl=CH.clubs||[]; if(cl.length<2) return;
  cmpMax={avgf:0,avga:0,ppg:0,winp:0,csr:0};
  for(var i=0;i<cl.length;i++){ var c=cl[i];
    if(c.avgf>cmpMax.avgf)cmpMax.avgf=c.avgf; if(c.avga>cmpMax.avga)cmpMax.avga=c.avga;
    if(c.ppg>cmpMax.ppg)cmpMax.ppg=c.ppg; if(c.winp>cmpMax.winp)cmpMax.winp=c.winp; if(c.csr>cmpMax.csr)cmpMax.csr=c.csr; }
  var sa=document.getElementById('cmpA'), sb=document.getElementById('cmpB'); if(!sa||!sb) return;
  if(!sa.options.length){
    for(var j=0;j<cl.length;j++){ sa.add(new Option(cl[j].name,j)); sb.add(new Option(cl[j].name,j)); }
    sa.value='0'; sb.value='1';
    sa.addEventListener('change',cmpRender); sb.addEventListener('change',cmpRender);
  }
  charts.cCompare = mk('cCompare',{type:'radar',data:{labels:CMP_AX,datasets:[]},
    options:{maintainAspectRatio:false,scales:{r:{min:0,max:100,grid:{color:'rgba(255,255,255,.08)'},angleLines:{color:'rgba(255,255,255,.08)'},pointLabels:{color:'#f3f6ff',font:{size:12}},ticks:{display:false}}},plugins:{legend:{position:'bottom'}}}});
  cmpRender();
}
function cmpRender(){
  var cl=CH.clubs||[]; var sa=document.getElementById('cmpA'), sb=document.getElementById('cmpB'); if(!sa||!sb) return;
  var A=cl[+sa.value], B=cl[+sb.value]; if(!A||!B) return;
  var c=charts.cCompare;
  if(c){ c.data.datasets=[
    {label:A.name,data:cmpNorm(cmpAxes(A)),backgroundColor:'rgba(181,255,59,.18)',borderColor:LIME,pointBackgroundColor:LIME},
    {label:B.name,data:cmpNorm(cmpAxes(B)),backgroundColor:'rgba(90,209,201,.16)',borderColor:'#5ad1c9',pointBackgroundColor:'#5ad1c9'}]; c.update(); }
  var rows=[
    ['Очки',A.pts,B.pts,1],['Игры',A.p,B.p,0],
    ['Победы',A.w,B.w,1],['Ничьи',A.d,B.d,0],['Поражения',A.l,B.l,-1],
    ['Забито',A.gf,B.gf,1],['Пропущено',A.ga,B.ga,-1],['Разница',(A.gd>0?'+':'')+A.gd,(B.gd>0?'+':'')+B.gd,1],
    ['Ø забито',cmpFmt(A.avgf),cmpFmt(B.avgf),1],['Ø пропущено',cmpFmt(A.avga),cmpFmt(B.avga),-1],
    ['% побед',A.winp+'%',B.winp+'%',1],['«Сухие» %',A.csr+'%',B.csr+'%',1],
    ['Серия побед',A.bw,B.bw,1],['Без поражений',A.bu,B.bu,1]];
  var h='<div class="cmp-head"><div class="av">'+cmpEsc(A.name)+'</div><div class="lbl"></div><div class="bv">'+cmpEsc(B.name)+'</div></div>';
  for(var i=0;i<rows.length;i++){ var r=rows[i], aw='', bw='';
    var an=parseFloat((''+r[1]).replace(',','.').replace('%','').replace('+','')), bn=parseFloat((''+r[2]).replace(',','.').replace('%','').replace('+',''));
    if(r[3]!==0 && !isNaN(an) && !isNaN(bn) && an!==bn){ var aB=(r[3]>0)?(an>bn):(an<bn); if(aB)aw='win'; else bw='win'; }
    h+='<div class="cmp-row"><div class="av '+aw+'">'+r[1]+'</div><div class="lbl">'+r[0]+'</div><div class="bv '+bw+'">'+r[2]+'</div></div>'; }
  document.getElementById('cmpTable').innerHTML=h;
}

// ── переключатели графиков ──
function setGoals(m){var c=charts.cGoals;if(!c)return;var g=goalMeta(m);c.data.datasets=[ds1(CH.lgGoals[m],g[0],g[1],g[2])];c.update();}
function setDeals(m){var c=charts.cDeals;if(!c)return;c.data.datasets[0].data=CH.dealTypes[m];c.update();}
function setBudget(m){var c=charts.cBudget;if(!c)return;var l=({budget:'Бюджет',fot:'ФОТ',free:'Свободно'})[m];c.data.datasets[0].data=CH.budgets[m];c.data.datasets[0].label=l;c.update();}
function setCards(m){var c=charts.cCards;if(!c)return;var s=(m==='clubs')?CH.cardsClub:CH.cards;c.data.labels=s.labels;c.data.datasets[0].data=s.y;c.data.datasets[1].data=s.r;c.update();}
function setAttr(col){var c=charts.cAttr,a=(CH.attr||{})[col];if(!c||!a)return;c.data.labels=a.labels;c.data.datasets[0].data=a.data;c.data.datasets[0].label=a.label;c.update();}
function updateRadar(){var c=charts.cRadar;if(!c)return;
  var i1=document.getElementById('radarSel').value, s2=document.getElementById('radarSel2'), i2=s2?s2.value:'-1';
  var p1=CH.radar[i1], dsx=[{label:p1.name,data:p1.vals,backgroundColor:'rgba(181,255,59,.18)',borderColor:LIME,pointBackgroundColor:LIME}];
  if(i2!=='-1'&&CH.radar[i2]){var p2=CH.radar[i2];dsx.push({label:p2.name,data:p2.vals,backgroundColor:'rgba(90,209,201,.16)',borderColor:'#5ad1c9',pointBackgroundColor:'#5ad1c9'});}
  c.data.datasets=dsx;c.options.plugins.legend.display=(i2!=='-1');c.update();}

// вкладки
document.querySelectorAll('.tab').forEach(function(t){
  t.addEventListener('click',function(){
    document.querySelectorAll('.tab').forEach(function(x){x.classList.remove('active');});
    document.querySelectorAll('.tabpane').forEach(function(x){x.classList.remove('active');});
    t.classList.add('active');
    document.getElementById('tab-'+t.dataset.tab).classList.add('active');
    build(t.dataset.tab);
  });
});
// сегментные переключатели графиков
document.querySelectorAll('.seg').forEach(function(seg){
  seg.addEventListener('click',function(e){
    var b = e.target.closest ? e.target.closest('button') : null;
    if (!b || !seg.contains(b)) return;
    var bs = seg.querySelectorAll('button');
    for (var i=0;i<bs.length;i++) bs[i].classList.remove('on');
    b.classList.add('on');
    var m=b.getAttribute('data-m'), f=seg.getAttribute('data-for');
    if(f==='cGoals')setGoals(m); else if(f==='cDeals')setDeals(m);
    else if(f==='cBudget')setBudget(m); else if(f==='cCards')setCards(m);
  });
});
// радар: выбор и сравнение
var rs1=document.getElementById('radarSel'), rs2=document.getElementById('radarSel2');
if(rs1) rs1.addEventListener('change',updateRadar);
if(rs2) rs2.addEventListener('change',updateRadar);
// лидеры по характеристике
var as=document.getElementById('attrSel');
if(as) as.addEventListener('change',function(){setAttr(this.value);});

build('league');
if (location.hash==='#players') document.querySelector('[data-tab=players]').click();
</script>
</body>
</html>
