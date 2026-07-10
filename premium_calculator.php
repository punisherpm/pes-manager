<?php
/**
 * Калькулятор премий — тренер подставляет переменные и видит точный расчёт.
 * Использует те же функции, что и реальный расчёт (premium_calc / broadcast).
 */
require_once 'includes/auth.php';
require_once 'includes/helpers.php';
require_once 'includes/premium_calc.php';
require_once 'includes/broadcast_helpers.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

function gi($k, $d = 0) { return isset($_GET[$k]) ? (int)$_GET[$k] : $d; }
function gf($k, $d = 0) { return isset($_GET[$k]) ? (float)str_replace(',', '.', $_GET[$k]) : $d; }
function gs($k, $d = '') { return isset($_GET[$k]) ? $_GET[$k] : $d; }
function cm($v) { return number_format((float)$v, ($v == (int)$v ? 0 : 1), ',', ' '); }

function calc_stage_flags($stage) {
    $order = array('group','quarter','semi','final','win');
    $idx = array_search($stage, $order, true);
    $f = array();
    if ($idx === false) return $f;
    for ($i = 0; $i <= $idx; $i++) $f[$order[$i]] = 1;
    return $f;
}

$has = isset($_GET['calc']);

// входные значения (с дефолтами для примера)
$salary = gf('salary', 60);
$tenure = max(1, gi('tenure', 1));
$place  = gi('place', 0);
$size   = max(2, gi('size', 12));

$ucl_seed = gi('ucl_seed', 0); $ucl_stage = gs('ucl_stage', 'none');
$uel_seed = gi('uel_seed', 0); $uel_stage = gs('uel_stage', 'none');
$cup_stage = gs('cup_stage', 'none');
$scl_win = gi('scl_win', 0); $scu_win = gi('scu_win', 0);
$wc_seed = gi('wc_seed', 0); $wc_stage = gs('wc_stage', 'none'); $wc_tenure = max(1, gi('wc_tenure', 1));

$bonus = gf('bonus', 0); $penalty = gf('penalty', 0); $media = gf('media', 0);

// очки турниров
$pts_ucl = pm5_tournament_points('ucl', $ucl_seed, calc_stage_flags($ucl_stage));
$pts_uel = pm5_tournament_points('uel', $uel_seed, calc_stage_flags($uel_stage));
$pts_cup = pm5_tournament_points('cup', 0, calc_stage_flags($cup_stage));
$pts_scl = $scl_win ? 7 : 0;
$pts_scu = $scu_win ? 10 : 0;
$pts_wc  = pm5_tournament_points('wc', $wc_seed, calc_stage_flags($wc_stage));

$calc = pm5_calc_premium(array(
    'avg_salary'=>$salary, 'tenure_seasons'=>$tenure, 'league_place'=>$place, 'league_size'=>$size,
    'pts_ucl'=>$pts_ucl, 'pts_uel'=>$pts_uel, 'pts_cup'=>$pts_cup,
    'pts_scup_league'=>$pts_scl, 'pts_scup_cup'=>$pts_scu, 'pts_wc'=>$pts_wc,
    'wc_tenure'=>$wc_tenure, 'manual_media'=>$media, 'manual_bonus'=>$bonus, 'penalty'=>$penalty,
));
$i = $calc['items'];

// активность
$io_n = gi('io_n', 0); $io_season = gi('io_season', 0);
$io_sum = $io_n * 1.5; if (!$io_season) $io_sum = min($io_sum, 24);

$vid_n = gi('vid_n', 0);
$vid_sum = min($vid_n * 1.5, 30);

$bc_reg=gi('bc_reg',0); $bc_reg_c=gi('bc_reg_c',0); $bc_po=gi('bc_po',0); $bc_po_c=gi('bc_po_c',0); $bc_fin=gi('bc_fin',0); $bc_fin_c=gi('bc_fin_c',0);
$bc_sum = min($bc_reg*1.5 + $bc_reg_c*3 + $bc_po*4 + $bc_po_c*5 + $bc_fin*6 + $bc_fin_c*8, 40);

$cm_reg=gi('cm_reg',0); $cm_po=gi('cm_po',0); $cm_fin=gi('cm_fin',0);
$cm_sum = min($cm_reg*3 + $cm_po*4 + $cm_fin*5, 25);

$act_total = $io_sum + $vid_sum + $bc_sum + $cm_sum;
$grand = $calc['total'] + $act_total;

function stage_opts($sel, $with_group = false) {
    $opts = array('none'=>'не участвовал');
    if ($with_group) $opts['group'] = 'группа';
    $opts += array('quarter'=>'дошёл до 1/4','semi'=>'дошёл до 1/2','final'=>'финал','win'=>'победа');
    $h = '';
    foreach ($opts as $v=>$t) $h .= '<option value="'.$v.'"'.($sel===$v?' selected':'').'>'.$t.'</option>';
    return $h;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Калькулятор премий — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
  .calc-wrap { max-width: 900px; margin: 20px auto; padding: 0 14px; }
  .calc-grid { display:grid; grid-template-columns: repeat(auto-fit, minmax(220px,1fr)); gap:10px; }
  .calc-wrap label { font-size:13px; color:var(--text-muted); display:block; }
  .calc-wrap input, .calc-wrap select { width:100%; margin-top:3px; }
  .calc-sec { margin:16px 0 6px; font-size:15px; font-weight:700; color:var(--accent,#b5ff3b); }
  .res-row { display:flex; justify-content:space-between; padding:5px 0; border-bottom:1px solid rgba(255,255,255,.05); font-size:14px; }
  .res-row.total { border-top:1px solid rgba(255,255,255,.15); border-bottom:none; font-weight:800; font-size:16px; margin-top:6px; }
  .t-blocks { display:grid; grid-template-columns: repeat(auto-fit, minmax(250px,1fr)); gap:12px; }
  .t-block { border:1px solid rgba(255,255,255,.08); border-radius:10px; padding:12px; background:rgba(255,255,255,.02); }
  .t-title { font-weight:700; font-size:14px; margin-bottom:8px; color:var(--text-main,#f5f7ff); }
  .t-block label { margin-bottom:8px; }
  .t-block label.chk { display:flex; align-items:center; gap:6px; margin-top:4px; }
  .t-block label.chk input { width:auto; margin-top:0; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="calc-wrap">
  <h1 style="font-size:22px;"><i class="fa-solid fa-calculator" style="color:var(--accent);"></i> Калькулятор премий</h1>
  <p style="color:var(--text-muted);font-size:13px;">Подставь свои значения — расчёт по тем же формулам, что на сайте.</p>

  <form method="get" class="card" style="padding:16px;">
    <input type="hidden" name="calc" value="1">

    <div class="calc-sec">Базовое</div>
    <div class="calc-grid">
      <label>Средняя ЗП (млн)<input type="text" name="salary" value="<?php echo htmlspecialchars($salary); ?>"></label>
      <label>Стаж в клубе (сезонов)<input type="number" name="tenure" min="1" value="<?php echo $tenure; ?>"></label>
      <label>Место в лиге (0 — нет)<input type="number" name="place" min="0" value="<?php echo $place; ?>"></label>
      <label>Команд в лиге<input type="number" name="size" min="2" value="<?php echo $size; ?>"></label>
    </div>

    <div class="calc-sec">Турниры</div>
    <div class="t-blocks">
      <div class="t-block">
        <div class="t-title">🏆 Лига Чемпионов</div>
        <label>Место в таблице (0 — не уч.)<input type="number" name="ucl_seed" min="0" max="20" value="<?php echo $ucl_seed; ?>"></label>
        <label>Стадия<select name="ucl_stage"><?php echo stage_opts($ucl_stage); ?></select></label>
      </div>
      <div class="t-block">
        <div class="t-title">🏅 Лига Европы</div>
        <label>Место в таблице (0 — не уч.)<input type="number" name="uel_seed" min="0" max="20" value="<?php echo $uel_seed; ?>"></label>
        <label>Стадия<select name="uel_stage"><?php echo stage_opts($uel_stage); ?></select></label>
      </div>
      <div class="t-block">
        <div class="t-title">🥉 Кубок лиги</div>
        <label>Стадия<select name="cup_stage"><?php echo stage_opts($cup_stage); ?></select></label>
      </div>
      <div class="t-block">
        <div class="t-title">🌍 Чемпионат мира</div>
        <label>Место в группе (0 — не уч.)<input type="number" name="wc_seed" min="0" max="6" value="<?php echo $wc_seed; ?>"></label>
        <label>Стадия<select name="wc_stage"><?php echo stage_opts($wc_stage, true); ?></select></label>
        <label>Стаж в сборной (сезонов)<input type="number" name="wc_tenure" min="1" value="<?php echo $wc_tenure; ?>"></label>
      </div>
      <div class="t-block">
        <div class="t-title">⭐ Суперкубок лиги</div>
        <label class="chk"><input type="checkbox" name="scl_win" value="1" <?php echo $scl_win?'checked':''; ?>> Выиграл (7 очков)</label>
      </div>
      <div class="t-block">
        <div class="t-title">⭐ Суперкубок УЕФА</div>
        <label class="chk"><input type="checkbox" name="scu_win" value="1" <?php echo $scu_win?'checked':''; ?>> Выиграл (10 очков)</label>
      </div>
    </div>

    <div class="calc-sec">Активность (за сезон)</div>
    <div class="t-blocks">
      <div class="t-block">
        <div class="t-title">⚽ ИО</div>
        <label>Матчей оформлено как ИО<input type="number" name="io_n" min="0" value="<?php echo $io_n; ?>"></label>
        <label class="chk"><input type="checkbox" name="io_season" value="1" <?php echo $io_season?'checked':''; ?>> Сезонный ИО (без лимита)</label>
      </div>
      <div class="t-block">
        <div class="t-title">🎥 Видеообзоры</div>
        <label>Обзоров прикреплено<input type="number" name="vid_n" min="0" value="<?php echo $vid_n; ?>"></label>
      </div>
      <div class="t-block">
        <div class="t-title">📺 Трансляции</div>
        <label>Обычных туров<input type="number" name="bc_reg" min="0" value="<?php echo $bc_reg; ?>"></label>
        <label>Обычных с комментатором<input type="number" name="bc_reg_c" min="0" value="<?php echo $bc_reg_c; ?>"></label>
        <label>Плей-офф ЕК/ЧМ<input type="number" name="bc_po" min="0" value="<?php echo $bc_po; ?>"></label>
        <label>Плей-офф с комментатором<input type="number" name="bc_po_c" min="0" value="<?php echo $bc_po_c; ?>"></label>
        <label>Финалов<input type="number" name="bc_fin" min="0" value="<?php echo $bc_fin; ?>"></label>
        <label>Финалов с комментатором<input type="number" name="bc_fin_c" min="0" value="<?php echo $bc_fin_c; ?>"></label>
        <div class="t-title" style="margin-top:10px;font-size:13px;">🎙 Как комментатор</div>
        <label>Обычных туров<input type="number" name="cm_reg" min="0" value="<?php echo $cm_reg; ?>"></label>
        <label>Плей-офф<input type="number" name="cm_po" min="0" value="<?php echo $cm_po; ?>"></label>
        <label>Финалов<input type="number" name="cm_fin" min="0" value="<?php echo $cm_fin; ?>"></label>
      </div>
    </div>

    <div class="calc-sec">Ручное (если есть)</div>
    <div class="calc-grid">
      <label>Медиа (млн)<input type="text" name="media" value="<?php echo htmlspecialchars($media); ?>"></label>
      <label>Бонус (млн)<input type="text" name="bonus" value="<?php echo htmlspecialchars($bonus); ?>"></label>
      <label>Штраф (млн)<input type="text" name="penalty" value="<?php echo htmlspecialchars($penalty); ?>"></label>
    </div>

    <div style="margin-top:14px;"><button class="btn btn-primary" type="submit">Рассчитать</button></div>
  </form>

  <div class="card" style="padding:16px;margin-top:16px;">
    <h2 style="font-size:18px;margin-top:0;">Результат</h2>
    <div style="font-size:12px;color:var(--text-muted);margin-bottom:8px;">
      Множитель ЗП ×<?php echo cm($calc['salary_mult']); ?> · стаж ×<?php echo cm($calc['tenure_mult']); ?> · K=<?php echo cm(round($calc['K'],3)); ?> ·
      очки: ЛЧ <?php echo $pts_ucl; ?>, ЛЕ <?php echo $pts_uel; ?>, Кубок <?php echo $pts_cup; ?>, ЧМ <?php echo $pts_wc; ?>
    </div>

    <div style="font-weight:700;margin:8px 0 2px;">Сезонная премия</div>
    <div class="res-row"><span>Чемпионат<?php echo $place?' ('.$place.'-е из '.$size.')':''; ?></span><span><?php echo cm($i['championship']); ?> млн</span></div>
    <?php if ($i['ucl']): ?><div class="res-row"><span>Лига Чемпионов</span><span><?php echo cm($i['ucl']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['uel']): ?><div class="res-row"><span>Лига Европы</span><span><?php echo cm($i['uel']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['cup']): ?><div class="res-row"><span>Кубок лиги</span><span><?php echo cm($i['cup']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['scup_league']): ?><div class="res-row"><span>Суперкубок лиги</span><span><?php echo cm($i['scup_league']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['scup_cup']): ?><div class="res-row"><span>Суперкубок УЕФА</span><span><?php echo cm($i['scup_cup']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['wc']): ?><div class="res-row"><span>Чемпионат мира</span><span><?php echo cm($i['wc']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['media']): ?><div class="res-row"><span>Медиа</span><span><?php echo cm($i['media']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['bonus']): ?><div class="res-row"><span>Бонус</span><span><?php echo cm($i['bonus']); ?> млн</span></div><?php endif; ?>
    <?php if ($i['penalty']): ?><div class="res-row"><span>Штраф</span><span style="color:#f3a0a0;">−<?php echo cm($i['penalty']); ?> млн</span></div><?php endif; ?>
    <div class="res-row total"><span>Итого за сезон</span><span><?php echo cm($calc['total']); ?> млн</span></div>

    <div style="font-weight:700;margin:14px 0 2px;">Активность (начисляется сразу в бюджет)</div>
    <div class="res-row"><span>ИО (<?php echo $io_n; ?> матчей<?php echo $io_season?', без лимита':''; ?>)</span><span><?php echo cm($io_sum); ?> млн</span></div>
    <div class="res-row"><span>Видеообзоры (<?php echo $vid_n; ?>)</span><span><?php echo cm($vid_sum); ?> млн</span></div>
    <div class="res-row"><span>Трансляции</span><span><?php echo cm($bc_sum); ?> млн</span></div>
    <div class="res-row"><span>Комментирование</span><span><?php echo cm($cm_sum); ?> млн</span></div>
    <div class="res-row total"><span>Итого активность</span><span><?php echo cm($act_total); ?> млн</span></div>

    <div class="res-row total" style="font-size:18px;color:var(--accent,#b5ff3b);"><span>ВСЕГО за сезон</span><span><?php echo cm($grand); ?> млн</span></div>
    <div style="font-size:11px;color:var(--text-muted);margin-top:8px;">
      Лимиты: ИО 12/круг (24/сезон), видео 15/круг (30/сезон), трансляции 40/сезон, комментирование 25/сезон.
      Здесь активность считается с сезонными лимитами; на сайте ИО/видео ограничены ещё и по кругам.
    </div>
  </div>
</div>
</div>
</body>
</html>
