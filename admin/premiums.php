<?php
require_once '../includes/auth.php';        // даёт $pdo
require_once '../includes/db_old.php';       // даёт $db (mysql_*)
require_once '../includes/money_helpers.php';
require_once '../includes/budget_helpers.php';
require_once '../includes/premium_calc.php';
require_once '../includes/premium_results.php';
require_once '../includes/io_premium_helpers.php';
require_once '../includes/broadcast_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) { die('Доступ запрещён'); }
date_default_timezone_set('Europe/Moscow');

/* ---------- Таблицы раздела (создаются при первом обращении) ---------- */
mysql_query("CREATE TABLE IF NOT EXISTS premiums (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT, season_id INT NOT NULL, club_id INT NOT NULL,
  avg_salary INT NOT NULL DEFAULT 0, tenure_seasons INT NOT NULL DEFAULT 1,
  league_place SMALLINT NOT NULL DEFAULT 0,
  pts_ucl INT NOT NULL DEFAULT 0, pts_uel INT NOT NULL DEFAULT 0, pts_cup INT NOT NULL DEFAULT 0,
  pts_scup_league INT NOT NULL DEFAULT 0, pts_scup_cup INT NOT NULL DEFAULT 0, pts_wc INT NOT NULL DEFAULT 0,
  e_coef DECIMAL(8,5) NOT NULL DEFAULT 0,
  amt_base INT NOT NULL DEFAULT 0, amt_place INT NOT NULL DEFAULT 0, amt_ucl INT NOT NULL DEFAULT 0,
  amt_uel INT NOT NULL DEFAULT 0, amt_cup INT NOT NULL DEFAULT 0, amt_scup INT NOT NULL DEFAULT 0,
  amt_wc INT NOT NULL DEFAULT 0, amt_manual INT NOT NULL DEFAULT 0, amt_penalty INT NOT NULL DEFAULT 0,
  total_amount INT NOT NULL DEFAULT 0, status ENUM('draft','applied') NOT NULL DEFAULT 'draft',
  applied_at DATETIME NULL, applied_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uniq_season_club (season_id, club_id), KEY idx_season (season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);
mysql_query("CREATE TABLE IF NOT EXISTS premium_adjustments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT, season_id INT NOT NULL, club_id INT NOT NULL,
  kind VARCHAR(20) NOT NULL, amount INT NOT NULL, comment VARCHAR(255) NOT NULL DEFAULT '',
  created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_season_club (season_id, club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);
@mysql_query("ALTER TABLE premium_adjustments MODIFY kind VARCHAR(20) NOT NULL", $db); // upgrade со старого ENUM
mysql_query("CREATE TABLE IF NOT EXISTS club_manager_tenure (
  club_id INT NOT NULL, user_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
  last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8", $db);

/* ---------- Выбор сезона ---------- */
$seasons = $pdo->query("SELECT id, name, status, start_date, end_date FROM seasons ORDER BY start_date DESC")->fetchAll(PDO::FETCH_ASSOC);
$season_id = isset($_GET['season']) ? (int)$_GET['season'] : (isset($_POST['season']) ? (int)$_POST['season'] : 0);
$season = null;
$apply_message = ''; $apply_error = '';
foreach ($seasons as $s) { if ((int)$s['id'] === $season_id) { $season = $s; break; } }
if (!$season && $seasons) {
    foreach ($seasons as $s) { if ($s['status'] === 'active') { $season = $s; break; } }
    if (!$season) $season = $seasons[0];
    $season_id = (int)$season['id'];
}

$premium_status = array();
if ($season) {
    $ps = mysql_query("SELECT club_id, status FROM premiums WHERE season_id = $season_id", $db);
    while ($ps && ($psr = mysql_fetch_assoc($ps))) $premium_status[(int)$psr['club_id']] = $psr['status'];
}

$rows = array();
$totals = array('total' => 0);
$used_current_salary = false;

if ($season) {
    /* Корзины соревнований и кэш результатов */
    $buckets = pm5_season_competition_buckets($pdo, $season_id);
    $results_cache = array();
    foreach (array('ucl','uel','cup','scup_league','scup_cup') as $bk) {
        foreach ($buckets[$bk] as $cid) {
            if (!isset($results_cache[$cid])) $results_cache[$cid] = pm5_competition_results($pdo, $cid);
        }
    }
    // ЧМ считается отдельно (участники — сборные → клуб тренера)
    $wc_by_club = pm5_season_wc_points_by_club($pdo, $buckets['wc']);
    // ИО и видео — уже начислено в бюджет автоматически (показываем, в «Итог» не входит)
    $io_admin = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pay_io') {
        $io_cnt = pm5_io_pay_season($pdo, $season_id, $io_admin);
        $apply_message = "Премии ИО добраны (обработано матчей: $io_cnt). Уже начисленные не дублируются.";
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pay_video') {
        $v_cnt = pm5_video_pay_season($pdo, $season_id, $io_admin);
        $apply_message = "Премии за видео добраны (обработано матчей: $v_cnt). Уже начисленные не дублируются.";
    }
    $io_paid = pm5_io_paid_by_club($pdo, $season_id);
    $video_paid = pm5_video_paid_by_club($pdo, $season_id);
    $bc_paid = pm5_broadcast_paid_by_club($pdo, $season_id); // ['stream'=>[club=>amt],'comm'=>[club=>amt]]

    /* Множество клубов = участники любых соревнований сезона */
    $all_comp_ids = array();
    foreach ($buckets as $arr) foreach ($arr as $cid) $all_comp_ids[(int)$cid] = true;
    $club_ids = array();
    if ($all_comp_ids) {
        $in = implode(',', array_keys($all_comp_ids));
        $cp = $pdo->query("SELECT DISTINCT club_id FROM competition_participants WHERE competition_id IN ($in)");
        foreach ($cp->fetchAll(PDO::FETCH_ASSOC) as $r) $club_ids[] = (int)$r['club_id'];
    }

    /* Имена клубов и тренеры */
    $club_name = array(); $club_manager = array();
    if ($club_ids) {
        $in = implode(',', array_map('intval', $club_ids));
        foreach ($pdo->query("SELECT id, name FROM clubs WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $c)
            $club_name[(int)$c['id']] = $c['name'];
        foreach ($pdo->query("SELECT club_id, username FROM users WHERE club_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $u)
            $club_manager[(int)$u['club_id']] = $u['username'];
    }

    /* Окна ТО сезона (для средней ЗП) — по датам расписания */
    $win_ids = array();
    $start = $season['start_date'];
    $end = !empty($season['end_date']) ? $season['end_date'] : date('Y-m-d H:i:s');
    $wq = $pdo->prepare("SELECT id FROM transfer_windows WHERE end_time BETWEEN ? AND ?");
    $wq->execute(array($start . ' 00:00:00', $end . ' 23:59:59'));
    foreach ($wq->fetchAll(PDO::FETCH_ASSOC) as $w) $win_ids[] = (int)$w['id'];

    /* Ручные правки сезона по категориям (медиа/ио/бонус/штраф) */
    $adj = array(); // club_id => ['media'=>,'io'=>,'bonus'=>,'penalty'=>]
    $aq = $pdo->prepare("SELECT club_id, kind, SUM(amount) AS s FROM premium_adjustments WHERE season_id = ? GROUP BY club_id, kind");
    $aq->execute(array($season_id));
    foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $cid = (int)$a['club_id'];
        if (!isset($adj[$cid])) $adj[$cid] = array('media'=>0,'io'=>0,'bonus'=>0,'penalty'=>0);
        if (isset($adj[$cid][$a['kind']])) $adj[$cid][$a['kind']] = (int)$a['s'];
    }

    /* Расчёт по каждому клубу */
    foreach ($club_ids as $cid) {
        if ($cid <= 0 || !isset($club_name[$cid])) continue; // пропускаем не-клубы (сборные, пустые)
        $place = pm5_club_league_place($pdo, $buckets['league'], $cid);
        $lsize = pm5_club_league_size($pdo, $buckets['league'], $cid);
        $pts   = pm5_club_tournament_points($cid, $buckets, $results_cache);
        $pts['pts_wc'] = isset($wc_by_club[$cid]) ? $wc_by_club[$cid]['points'] : 0;
        $wc_ten = isset($wc_by_club[$cid]) ? $wc_by_club[$cid]['nt_tenure'] : 1;
        $avg   = pm5_avg_season_salary($db, $cid, $win_ids);
        $salary_estimated = false;
        if ($avg <= 0) { $avg = pm5_current_salary($db, $cid); $salary_estimated = true; $used_current_salary = true; }
        $tenure = pm5_club_tenure($db, $cid);

        $a = isset($adj[$cid]) ? $adj[$cid] : array('media'=>0,'io'=>0,'bonus'=>0,'penalty'=>0);
        $calc = pm5_calc_premium(array_merge($pts, array(
            'avg_salary'   => $avg,
            'tenure_seasons' => $tenure,
            'league_place' => $place,
            'league_size'  => $lsize,
            'wc_tenure'    => $wc_ten,
            'manual_media' => $a['media'],
            'manual_bonus' => $a['bonus'],
            'penalty'      => $a['penalty'],
        )));

        $rows[] = array(
            'club_id' => $cid,
            'club'    => isset($club_name[$cid]) ? $club_name[$cid] : ('#' . $cid),
            'manager' => isset($club_manager[$cid]) ? $club_manager[$cid] : '—',
            'place'   => $place,
            'salary'  => $avg,
            'salary_estimated' => $salary_estimated,
            'tenure'  => $tenure,
            'pts'     => $pts,
            'calc'    => $calc,
        );
        $totals['total'] += $calc['total'];
    }

    /* ---------- Применение премий в бюджет ---------- */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'apply') {
        if (!in_array($season['status'], array('finished','archived'), true)) {
            $apply_error = 'Применять премии можно только для завершённого сезона.';
        } else {
            $admin_id = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0;
            $applied = 0; $skipped = 0;
            foreach ($rows as $r) {
                $cid = (int)$r['club_id'];
                if (isset($premium_status[$cid]) && $premium_status[$cid] === 'applied') { $skipped++; continue; }
                $c = $r['calc']; $i = $c['items']; $p = $r['pts'];
                $premium_raw = (int)round($c['total'] * PM5_MILLION);
                $bres = mysql_query("SELECT budget FROM clubs WHERE id = $cid LIMIT 1", $db);
                if (!$bres || !mysql_num_rows($bres)) continue;
                $old = (int)mysql_result($bres, 0);
                $new = $old + $premium_raw;
                mysql_query("UPDATE clubs SET budget = $new WHERE id = $cid", $db);
                pm5_log_budget($db, $cid, $old, $new, $admin_id, 'Премия сезона: ' . $season['name'], 'premium', $season_id);

                $avg = (int)round($r['salary']); $ten = (int)$r['tenure']; $place = (int)$r['place'];
                $e = sprintf('%.5f', $c['e']);
                $scup_amt = (int)$i['scup_league'] + (int)$i['scup_cup'];
                $manual_amt = (int)$i['media'] + (int)$i['io'] + (int)$i['bonus'];
                mysql_query("INSERT INTO premiums (season_id,club_id,avg_salary,tenure_seasons,league_place,
                    pts_ucl,pts_uel,pts_cup,pts_scup_league,pts_scup_cup,pts_wc,e_coef,
                    amt_base,amt_place,amt_ucl,amt_uel,amt_cup,amt_scup,amt_wc,amt_manual,amt_penalty,total_amount,
                    status,applied_at,applied_by,created_at)
                    VALUES ($season_id,$cid,$avg,$ten,$place,
                    {$p['pts_ucl']},{$p['pts_uel']},{$p['pts_cup']},{$p['pts_scup_league']},{$p['pts_scup_cup']},{$p['pts_wc']},$e,
                    {$i['base']},{$i['place']},{$i['ucl']},{$i['uel']},{$i['cup']},$scup_amt,{$i['wc']},$manual_amt,{$i['penalty']},{$c['total']},
                    'applied',NOW(),$admin_id,NOW())
                    ON DUPLICATE KEY UPDATE avg_salary=VALUES(avg_salary),tenure_seasons=VALUES(tenure_seasons),
                    league_place=VALUES(league_place),pts_ucl=VALUES(pts_ucl),pts_uel=VALUES(pts_uel),pts_cup=VALUES(pts_cup),
                    pts_scup_league=VALUES(pts_scup_league),pts_scup_cup=VALUES(pts_scup_cup),pts_wc=VALUES(pts_wc),e_coef=VALUES(e_coef),
                    amt_base=VALUES(amt_base),amt_place=VALUES(amt_place),amt_ucl=VALUES(amt_ucl),amt_uel=VALUES(amt_uel),
                    amt_cup=VALUES(amt_cup),amt_scup=VALUES(amt_scup),amt_wc=VALUES(amt_wc),amt_manual=VALUES(amt_manual),
                    amt_penalty=VALUES(amt_penalty),total_amount=VALUES(total_amount),status='applied',applied_at=NOW(),applied_by=$admin_id", $db);
                $premium_status[$cid] = 'applied';
                $applied++;
            }
            $apply_message = "Применено: $applied клубов" . ($skipped ? ", пропущено уже применённых: $skipped" : "") . ".";
        }
    }

    usort($rows, function ($a, $b) { return $b['calc']['total'] - $a['calc']['total']; });
}

function pmn($v) { return number_format((float)$v, ($v == (int)$v ? 0 : 1), ',', ' '); }

admin_page_start('Премии', 'Расчёт премий клубам по итогам сезона. Реверс старой Google-таблицы.');
?>
<div class="card">
  <form method="get" style="margin-bottom:12px;">
    <label>Сезон:
      <select name="season" onchange="this.form.submit()">
        <?php foreach ($seasons as $s): ?>
          <option value="<?php echo (int)$s['id']; ?>" <?php echo ((int)$s['id'] === $season_id ? 'selected' : ''); ?>>
            <?php echo admin_h($s['name']); ?><?php echo $s['status'] === 'active' ? ' (активный)' : ''; ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>

  <?php if ($apply_message): ?><div class="notice notice-success" style="margin-bottom:10px;"><?php echo admin_h($apply_message); ?></div><?php endif; ?>
  <?php if ($apply_error): ?><div class="notice notice-error" style="margin-bottom:10px;"><?php echo admin_h($apply_error); ?></div><?php endif; ?>

  <?php if ($season && $rows && in_array($season['status'], array('finished','archived'), true)): ?>
  <form method="post" onsubmit="return confirm('Применить премии всех клубов сезона в бюджет? Уже применённые клубы пропускаются.');" style="margin-bottom:12px;">
    <input type="hidden" name="season" value="<?php echo $season_id; ?>">
    <input type="hidden" name="action" value="apply">
    <button class="btn btn-primary" type="submit">Применить премии в бюджет</button>
  </form>
  <?php elseif ($season && $rows): ?>
  <div class="notice notice-info" style="margin-bottom:10px;">Сезон не завершён — суммы показаны как проекция. Применение в бюджет доступно после закрытия сезона.</div>
  <?php endif; ?>

  <?php if ($season && $rows): ?>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
    <form method="post" onsubmit="return confirm('Добрать премии ИО за сыгранные матчи? Уже начисленные не дублируются.');" style="margin:0;">
      <input type="hidden" name="season" value="<?php echo $season_id; ?>">
      <input type="hidden" name="action" value="pay_io">
      <button class="btn" type="submit">Добрать премии ИО</button>
    </form>
    <form method="post" onsubmit="return confirm('Добрать премии за видео за сыгранные матчи? Уже начисленные не дублируются.');" style="margin:0;">
      <input type="hidden" name="season" value="<?php echo $season_id; ?>">
      <input type="hidden" name="action" value="pay_video">
      <button class="btn" type="submit">Добрать премии за видео</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($used_current_salary): ?>
  <div class="notice" style="margin-bottom:10px;">
    Для части клубов снимков средней ЗП за сезон ещё нет — взята <strong>текущая ЗП</strong> (помечена *).
    Премии считаются от <strong>средней ЗП за сезон</strong>; точные суммы появятся после ближайшего малого ТО.
  </div>
  <?php endif; ?>

  <?php if (!$rows): ?>
    <div style="color:var(--text-muted);">Нет данных по сезону (нет участников соревнований).</div>
  <?php else: ?>
  <div style="overflow-x:auto;">
  <table style="font-size:13px;">
    <thead>
      <tr>
        <th>Клуб</th><th>Тренер</th><th>ЗП</th><th>Стаж</th>
        <th>Чемпионат</th><th>ЛЧ</th><th>ЛЕ</th><th>Кубок лиги</th>
        <th>Суперкубок лиги</th><th>Суперкубок УЕФА</th><th>ЧМ</th>
        <th>Медиа</th><th>ИО</th><th>Видео</th><th>Трансляции</th><th>Коммент.</th><th>Бонус</th><th>Штраф</th><th>Итог</th>
        <th>Статус</th><th></th>
      </tr>
    </thead>
    <tbody>
      <?php
      function pmc($v) { return $v ? pmn($v) : '—'; }
      foreach ($rows as $r): $i = $r['calc']['items']; ?>
      <tr>
        <td><strong><?php echo admin_h($r['club']); ?></strong></td>
        <td style="color:var(--text-muted);"><?php echo admin_h($r['manager']); ?></td>
        <td><?php echo pmn($r['salary']); ?><?php echo $r['salary_estimated'] ? '*' : ''; ?></td>
        <td><?php echo (int)$r['tenure']; ?></td>
        <td><?php echo pmc($i['championship']); ?></td>
        <td><?php echo pmc($i['ucl']); ?></td>
        <td><?php echo pmc($i['uel']); ?></td>
        <td><?php echo pmc($i['cup']); ?></td>
        <td><?php echo pmc($i['scup_league']); ?></td>
        <td><?php echo pmc($i['scup_cup']); ?></td>
        <td><?php echo pmc($i['wc']); ?></td>
        <td><?php echo pmc($i['media']); ?></td>
        <td title="Начислено автоматически за матчи ИО (в «Итог» не входит — уже в бюджете)"><?php
            $io_m = isset($io_paid[$r['club_id']]) ? $io_paid[$r['club_id']] / 1000000 : 0;
            echo $io_m ? ('<span style="color:#7fbfff;">' . pmn($io_m) . '</span>') : '—'; ?></td>
        <td title="Начислено автоматически за видеообзоры (в «Итог» не входит — уже в бюджете)"><?php
            $vid_m = isset($video_paid[$r['club_id']]) ? $video_paid[$r['club_id']] / 1000000 : 0;
            echo $vid_m ? ('<span style="color:#7fbfff;">' . pmn($vid_m) . '</span>') : '—'; ?></td>
        <td title="Начислено за онлайн-трансляции (в «Итог» не входит — уже в бюджете)"><?php
            $str_m = isset($bc_paid['stream'][$r['club_id']]) ? $bc_paid['stream'][$r['club_id']] / 1000000 : 0;
            echo $str_m ? ('<span style="color:#7fbfff;">' . pmn($str_m) . '</span>') : '—'; ?></td>
        <td title="Начислено за комментирование трансляций (в «Итог» не входит — уже в бюджете)"><?php
            $com_m = isset($bc_paid['comm'][$r['club_id']]) ? $bc_paid['comm'][$r['club_id']] / 1000000 : 0;
            echo $com_m ? ('<span style="color:#7fbfff;">' . pmn($com_m) . '</span>') : '—'; ?></td>
        <td><?php echo pmc($i['bonus']); ?></td>
        <td><?php echo $i['penalty'] ? ('−' . pmn($i['penalty'])) : '—'; ?></td>
        <td><strong><?php echo pmn($r['calc']['total']); ?></strong></td>
        <td><?php echo (isset($premium_status[$r['club_id']]) && $premium_status[$r['club_id']] === 'applied')
              ? '<span style="color:#7fff7f;">применено</span>' : '<span style="color:var(--text-muted);">черновик</span>'; ?></td>
        <td><a href="premium_adjust.php?season=<?php echo $season_id; ?>&club=<?php echo (int)$r['club_id']; ?>">правки</a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><td colspan="18" style="text-align:right;"><strong>Всего премий:</strong></td>
          <td><strong><?php echo pmn($totals['total']); ?></strong></td><td colspan="2"></td></tr>
    </tfoot>
  </table>
  </div>
  <div style="margin-top:8px;color:var(--text-muted);font-size:12px;">
    Суммы в млн. «Чемпионат» = база + место в лиге. Стадии турниров определены автоматически по сетке.
    «ИО», «Видео», «Трансляции», «Коммент.» — начислено автоматически за матчи; уже в бюджете, в «Итог» не входят.
    Медиа / Бонус / Штраф — ручные правки (ссылка «правки» в строке).
  </div>
  <?php endif; ?>
</div>
<?php admin_page_end(); ?>
