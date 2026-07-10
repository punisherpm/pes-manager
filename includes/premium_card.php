<?php
/**
 * Компактная карточка премии клуба (для club.php и dashboard.php).
 * Показывает сезонную премию по статьям + уже зачисленную активность (ИО/видео/трансляции).
 */
require_once __DIR__ . '/premium_calc.php';
require_once __DIR__ . '/premium_results.php';
require_once __DIR__ . '/io_premium_helpers.php';
require_once __DIR__ . '/broadcast_helpers.php';

function pm5_render_premium_card($pdo, $db, $season_id, $club_id) {
    $season_id = (int)$season_id; $club_id = (int)$club_id;
    if ($season_id <= 0 || $club_id <= 0) return;
    try {
        $proj = pm5_club_premium_projection($pdo, $db, $season_id, $club_id);
        if (!$proj) return;
        $io  = pm5_io_paid_by_club($pdo, $season_id);
        $vid = pm5_video_paid_by_club($pdo, $season_id);
        $bc  = pm5_broadcast_paid_by_club($pdo, $season_id);
    } catch (Exception $e) { return; }

    $pc = $proj['calc']; $i = $pc['items'];
    $euro = $i['ucl'] + $i['uel'] + $i['cup'] + $i['scup_league'] + $i['scup_cup'];
    $io_m  = isset($io[$club_id])           ? $io[$club_id] / 1000000          : 0;
    $vid_m = isset($vid[$club_id])          ? $vid[$club_id] / 1000000         : 0;
    $str_m = isset($bc['stream'][$club_id]) ? $bc['stream'][$club_id] / 1000000 : 0;
    $com_m = isset($bc['comm'][$club_id])   ? $bc['comm'][$club_id] / 1000000   : 0;
    $act = $io_m + $vid_m + $str_m + $com_m;

    $f = function ($v) { return number_format((float)$v, ($v == (int)$v ? 0 : 1), ',', ' '); };
    $rowS = 'display:flex;justify-content:space-between;align-items:baseline;padding:3px 0;font-size:13px;';
    $lbl  = 'color:var(--text-muted,#8b90a0);';
    $val  = 'font-weight:600;font-variant-numeric:tabular-nums;';

    ob_start(); ?>
    <div class="card" style="border:1px solid rgba(182,255,59,.22);background:linear-gradient(135deg,rgba(182,255,59,.05),rgba(182,255,59,.01));">
      <div onclick="pm5PremToggle()" style="display:flex;justify-content:space-between;align-items:center;padding:13px 16px 9px;cursor:pointer;user-select:none;">
        <div style="font-weight:700;font-size:15px;"><i class="fa-solid fa-award" style="color:var(--accent,#b5ff3b);margin-right:6px;"></i>Премия за сезон</div>
        <div style="display:flex;align-items:center;gap:10px;">
          <div style="font-weight:800;font-size:19px;color:var(--accent,#b5ff3b);font-variant-numeric:tabular-nums;"><?php echo $f($pc['total']); ?> <span style="font-size:12px;opacity:.7;">млн</span></div>
          <i id="pm5-prem-chevron" class="fa-solid fa-chevron-up" style="font-size:12px;color:var(--text-muted,#8b90a0);transition:transform .2s;"></i>
        </div>
      </div>
      <div id="pm5-prem-body" style="padding:0 16px 14px;">
        <div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Чемпионат<?php echo $proj['place'] ? ' · ' . (int)$proj['place'] . '-е место' : ''; ?></span><span style="<?php echo $val; ?>"><?php echo $f($i['championship']); ?></span></div>
        <?php if ($i['ucl']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Лига Чемпионов</span><span style="<?php echo $val; ?>"><?php echo $f($i['ucl']); ?></span></div><?php endif; ?>
        <?php if ($i['uel']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Лига Европы</span><span style="<?php echo $val; ?>"><?php echo $f($i['uel']); ?></span></div><?php endif; ?>
        <?php if ($i['cup']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Кубок лиги</span><span style="<?php echo $val; ?>"><?php echo $f($i['cup']); ?></span></div><?php endif; ?>
        <?php if ($i['scup_league']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Суперкубок лиги</span><span style="<?php echo $val; ?>"><?php echo $f($i['scup_league']); ?></span></div><?php endif; ?>
        <?php if ($i['scup_cup']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Суперкубок УЕФА</span><span style="<?php echo $val; ?>"><?php echo $f($i['scup_cup']); ?></span></div><?php endif; ?>
        <?php if ($i['wc']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Чемпионат мира</span><span style="<?php echo $val; ?>"><?php echo $f($i['wc']); ?></span></div><?php endif; ?>
        <?php if ($i['media']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Медиа</span><span style="<?php echo $val; ?>"><?php echo $f($i['media']); ?></span></div><?php endif; ?>
        <?php if ($i['bonus']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Бонус</span><span style="<?php echo $val; ?>"><?php echo $f($i['bonus']); ?></span></div><?php endif; ?>
        <?php if ($i['penalty']): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Штраф</span><span style="<?php echo $val; ?>color:#f3a0a0;">−<?php echo $f($i['penalty']); ?></span></div><?php endif; ?>

        <?php if ($act > 0): ?>
        <div style="margin-top:10px;padding-top:9px;border-top:1px dashed rgba(255,255,255,.1);">
          <div style="font-size:10px;letter-spacing:.06em;text-transform:uppercase;color:#7fbfff;margin-bottom:3px;"><i class="fa-solid fa-circle-check"></i> Уже зачислено в бюджет</div>
          <?php if ($io_m):  ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">ИО</span><span style="<?php echo $val; ?>color:#7fbfff;"><?php echo $f($io_m); ?></span></div><?php endif; ?>
          <?php if ($vid_m): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Видеообзоры</span><span style="<?php echo $val; ?>color:#7fbfff;"><?php echo $f($vid_m); ?></span></div><?php endif; ?>
          <?php if ($str_m): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Трансляции</span><span style="<?php echo $val; ?>color:#7fbfff;"><?php echo $f($str_m); ?></span></div><?php endif; ?>
          <?php if ($com_m): ?><div style="<?php echo $rowS; ?>"><span style="<?php echo $lbl; ?>">Комментирование</span><span style="<?php echo $val; ?>color:#7fbfff;"><?php echo $f($com_m); ?></span></div><?php endif; ?>
        </div>
        <?php endif; ?>

        <div style="margin-top:9px;font-size:10.5px;color:var(--text-muted,#8b90a0);line-height:1.4;">
          Зависит от средней ЗП за сезон · <a href="premium_calculator.php" style="color:var(--accent,#b5ff3b);border-bottom:1px dashed;">калькулятор</a>
        </div>
      </div>
    </div>
    <script>
    (function(){
      var body = document.getElementById('pm5-prem-body'), chev = document.getElementById('pm5-prem-chevron');
      if (!body) return;
      function apply(c){ body.style.display = c ? 'none' : ''; if (chev) chev.style.transform = c ? 'rotate(180deg)' : ''; }
      var collapsed = false;
      try { collapsed = localStorage.getItem('pm5_prem_collapsed') === '1'; } catch (e) {}
      apply(collapsed);
      window.pm5PremToggle = function(){
        collapsed = !collapsed;
        try { localStorage.setItem('pm5_prem_collapsed', collapsed ? '1' : '0'); } catch (e) {}
        apply(collapsed);
      };
    })();
    </script>
    <?php
    echo ob_get_clean();
}
