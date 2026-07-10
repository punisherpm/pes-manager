<?php
/**
 * Правила прокачек — полный регламент модуля «Центр прокачек».
 * Все цифры (стоимости, коэффициенты, наделы, очки за турниры) берутся
 * из includes/upgrade_rules.php, поэтому страница всегда синхронна с движком.
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/html; charset=utf-8');
session_start();

require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/helpers.php';
require_once 'includes/upgrade_rules.php';

if (!is_logged_in()) { header('Location: index.php'); exit; }

function ur_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ur_x($m){ return '×' . rtrim(rtrim(number_format((float)$m, 1, '.', ''), '0'), '.'); }

/* ---- Данные для таблиц (из регламента) ---- */

// Цена +1 обычного скилла по целевому значению.
$ur_skill_ranges = array(
    array('до 80', 80), array('81–85', 85), array('86–88', 88),
    array('89–91', 91), array('92–93', 93), array('94 и выше', 94),
);

// Группировка скиллов по множителю стоимости.
$ur_mult2 = array(); $ur_mult15 = array(); $ur_mult1 = array();
foreach (pm5_upg_skill_fields() as $ur_f => $ur_label) {
    $ur_m = pm5_upg_skill_multiplier($ur_f);
    if ($ur_m >= 2.0) $ur_mult2[] = $ur_label;
    elseif ($ur_m >= 1.5) $ur_mult15[] = $ur_label;
    else $ur_mult1[] = $ur_label;
}

// Физические скиллы (запрещены игрокам старше 28).
$ur_phys = array();
foreach (pm5_upg_skill_fields() as $ur_f => $ur_label) {
    if (pm5_upg_is_physical($ur_f)) $ur_phys[] = $ur_label;
}

// Кондиции / слабая нога (шкала 1–8).
$ur_cond_ranges = array(
    array('до 4', 4), array('5–6', 6), array('7', 7), array('8', 8),
);

// Звёзды: стоимость по номеру включаемого умения.
$ur_star_costs = array();
for ($ur_n = 1; $ur_n <= 5; $ur_n++) $ur_star_costs[$ur_n] = pm5_upg_star_cost($ur_n - 1);

// Пре-реквизиты звёзд (синхронно с pm5_upg_star_prereq).
$ur_star_prereqs = array(
    array('Lines',            'Attack ≥ 84'),
    array('Playmaking',       'Short Pass Accuracy ≥ 85 и Long Pass Accuracy ≥ 85'),
    array('Middle Shooting',  'Shot Power ≥ 85'),
    array('Scoring',          'Shot Accuracy ≥ 84'),
    array('1-on-1 Scoring',   'Shot Accuracy ≥ 84'),
    array('Penalties',        'Shot Accuracy ≥ 84'),
    array('Marking',          'Defence ≥ 84'),
    array('D-Line Control',   'Defence ≥ 84 и возраст ≥ 28'),
    array('1-on-1 Stopper',   'Keeper Skills ≥ 84'),
);

// Коэффициент зарплаты клуба (границы диапазонов → значение из функции).
$ur_coeff_rows = array(
    array('до 35 млн включительно', 35), array('свыше 35 до 45 млн', 45),
    array('свыше 45 до 55 млн', 55), array('свыше 55 до 65 млн', 65),
    array('свыше 65 до 80 млн', 80),
);

// Чемпионат: место → очки.
$ur_league_rows = array();
for ($ur_p = 1; $ur_p <= 10; $ur_p++) $ur_league_rows[$ur_p] = pm5_upg_league_place_points($ur_p);
$ur_league_over = pm5_upg_league_place_points(11);

// Еврокубки: раскладываем на составляющие через саму функцию.
$ur_ec = array('ucl' => array(), 'uel' => array());
foreach (array('ucl', 'uel') as $ur_t) {
    $ur_base = pm5_upg_ec_points($ur_t, 0, array());
    $ur_ec[$ur_t]['base']    = $ur_base;
    $ur_ec[$ur_t]['seed14']  = pm5_upg_ec_points($ur_t, 1, array()) - $ur_base;
    $ur_ec[$ur_t]['seed58']  = pm5_upg_ec_points($ur_t, 5, array()) - $ur_base;
    $ur_ec[$ur_t]['seed9']   = pm5_upg_ec_points($ur_t, 9, array()) - $ur_base;
    $ur_ec[$ur_t]['quarter'] = pm5_upg_ec_points($ur_t, 0, array('quarter'=>true)) - $ur_base;
    $ur_ec[$ur_t]['semi']    = pm5_upg_ec_points($ur_t, 0, array('semi'=>true)) - $ur_base;
    $ur_ec[$ur_t]['final']   = pm5_upg_ec_points($ur_t, 0, array('final'=>true)) - $ur_base;
    $ur_ec[$ur_t]['win']     = pm5_upg_ec_points($ur_t, 0, array('win'=>true)) - $ur_base;
}

// Кубок лиги по стадиям.
$ur_cup = array(
    '1/4 финала' => pm5_upg_cup_points(array('quarter'=>true)),
    '1/2 финала' => pm5_upg_cup_points(array('semi'=>true)),
    'Финал'      => pm5_upg_cup_points(array('final'=>true)),
    'Победа'     => pm5_upg_cup_points(array('win'=>true)),
);

// Суперкубки (за победу).
$ur_sc_league = pm5_upg_supercup_points(array('win'=>true), false);
$ur_sc_uefa   = pm5_upg_supercup_points(array('win'=>true), true);

// Бомбардиры.
$ur_scorers = array(1 => pm5_upg_scorer_points(1), 2 => pm5_upg_scorer_points(2), 3 => pm5_upg_scorer_points(3));

// Базовый надел.
$ur_base_u21_mid = pm5_upg_base_allotment('mid', 'u21', 0);
$ur_base_u21_fwd_cap = pm5_upg_base_allotment('fwd', 'u21', 99);
$ur_base_a22_mid = pm5_upg_base_allotment('mid', 'a22', 0);
$ur_base_a22_def = pm5_upg_base_allotment('def', 'a22', 0);
$ur_base_a22_fwd_cap = pm5_upg_base_allotment('fwd', 'a22', 99);

// Потолки ветки ≤21.
$ur_cap_balance = pm5_upg_u21_skill_cap('balance', 'mid');
$ur_cap_shotpow = pm5_upg_u21_skill_cap('shot_power', 'mid');
$ur_cap_def     = pm5_upg_u21_skill_cap('defence', 'def');
$ur_cap_gk      = pm5_upg_u21_skill_cap('attack', 'gk');
$ur_cap_other   = pm5_upg_u21_skill_cap('technique', 'mid');

// Пример стоимости для иллюстрации множителя.
$ur_example_cost = pm5_upg_skill_cost('shot_power', 79, 81); // (2+4)×2 = 12
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Правила прокачек — PM5</title>
<link rel="stylesheet" href="css/upgrade-center.css?v=<?php echo @filemtime(__DIR__ . '/css/upgrade-center.css'); ?>">
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="upg-wrap upg-rules">
  <div class="upg-h">
    <div>
      <div class="upg-title"><span class="ic"><i class="fa-solid fa-book-open"></i></span>Правила прокачек</div>
      <div class="upg-sub">Полный регламент: окна, лимиты, стоимости, таблицы коэффициентов и начислений</div>
    </div>
    <a class="upg-back" href="upgrade_center.php"><i class="fa-solid fa-arrow-left"></i> Центр прокачек</a>
  </div>

  <div class="upg-toc">
    <a href="#windows">Периоды прокачек</a>
    <a href="#access">Кого можно качать</a>
    <a href="#eligibility">Право на прокачку</a>
    <a href="#limits">Лимиты</a>
    <a href="#points">Откуда берутся очки</a>
    <a href="#coeff">Коэффициент зарплаты</a>
    <a href="#skill-costs">Стоимость скиллов</a>
    <a href="#cond">Кондиции и слабая нога</a>
    <a href="#injury">Травма</a>
    <a href="#stars">Звёзды</a>
    <a href="#u21">Ветка «до 21»</a>
  </div>

  <div class="upg-sec" id="windows">Периоды прокачек</div>
  <div class="upg-rules-text">
    <ul>
      <li>Период прокачек начинается за <b>72 часа до старта</b> каждого трансферного окна (ТО) и заканчивается в момент старта ТО.</li>
      <li>Всего <b>два периода прокачек за сезон</b>, охват зависит от типа ТО:
        <ul>
          <li><b>Малое ТО</b> (после первого круга) — прокачки доступны <b>только игрокам, возвращающимся из аренды</b>.</li>
          <li><b>Большое ТО</b> (после второго круга) — доступны <b>все прокачки</b>.</li>
        </ul>
      </li>
      <li>Пока период прокачек идёт, тренер может <b>отменить свою прокачку текущего периода</b> — потраченные очки вернутся. После завершения периода изменения фиксируются.</li>
      <li>Очки действуют <b>в рамках одного сезона</b>: неистраченный остаток сгорает при закрытии сезона и на следующий не переносится.</li>
    </ul>
  </div>

  <div class="upg-sec" id="access">Кого можно качать</div>
  <div class="upg-rules-text">
    <ul>
      <li>Только <b>своих игроков</b>: тех, кто физически в вашем клубе (и не арендован к вам), а также <b>отданных в аренду, возвращающихся в ближайшее ТО</b>.</li>
      <li><b>Арендованных к вам игроков качать нельзя</b> — их прокачивает клуб-владелец.</li>
      <li>Для игрока, отданного в аренду, все клубные ограничения (коэффициент, лимит зарплаты клуба) считаются по <b>клубу-владельцу</b>.</li>
    </ul>
  </div>

  <div class="upg-sec" id="eligibility">Право на прокачку</div>
  <div class="upg-rules-text">
    <ul>
      <li>Зарплата игрока <b>22+</b> не выше <b><?php echo number_format(PM5_UPG_SALARY_CAP / PM5_UPG_MILLION, 0, '.', ' '); ?> млн</b>, игрока <b>до 21 включительно</b> — не выше <b><?php echo number_format(PM5_UPG_SALARY_CAP_U21 / PM5_UPG_MILLION, 0, '.', ' '); ?> млн</b>. Выше — прокачка запрещена.</li>
      <li>Суммарная зарплата клуба-владельца <b>выше 80 млн</b> — прокачка всех его игроков запрещена (см. <a class="upg-link" href="#coeff">коэффициент</a>).</li>
      <li>Игрокам <b>старше <?php echo (int)PM5_UPG_AGE_PHYSICAL_LOCK; ?> лет</b> нельзя качать физические скиллы: <b><?php echo ur_h(implode(', ', $ur_phys)); ?></b>.</li>
    </ul>
  </div>

  <div class="upg-sec" id="limits">Лимиты</div>
  <div class="upg-rules-text">
    <ul>
      <li>На одного игрока за сезон можно потратить не более <b><?php echo (int)PM5_UPG_MAX_SPENT_PER_PLAYER; ?> очков</b> из «общих» источников (базовый надел, распределение из пула клуба, ручные начисления).</li>
      <li><b>Личные очки</b> (персональные начисления игроку — например, за место в списке бомбардиров) тратятся <b>сверх</b> этого лимита.</li>
      <li>За один <b>период прокачек</b> один скилл можно поднять <b>суммарно не более чем на +<?php echo (int)PM5_UPG_MAX_SKILL_STEP; ?></b> (хоть одной операцией +2, хоть двумя по +1 — больше нельзя).</li>
      <li>За один период прокачек можно добавить <b>не более одной звезды</b> спец-умения.</li>
    </ul>
  </div>

  <div class="upg-sec" id="points">Откуда берутся очки</div>
  <div class="upg-rules-text">
    <p>Очки начисляются автоматически по итогам матч-центра. Учитываются <b>чемпионаты, кубки, еврокубки и суперкубки</b>; чемпионат мира <b>не учитывается</b>. Источника три:</p>
    <ol>
      <li><b>Базовый надел игрока</b> — персональные очки, начисляются автоматически:
        <table class="upg-table upg-rules-table">
          <thead><tr><th>Кому</th><th>ПЗ</th><th>ЗАЩ</th><th>ВР</th><th>Нападающие</th></tr></thead>
          <tbody>
            <tr>
              <td>Все игроки <b>до 21</b> (свои и арендованные)</td>
              <td class="num"><?php echo (int)$ur_base_u21_mid; ?></td>
              <td class="num"><?php echo (int)pm5_upg_base_allotment('def','u21',0); ?></td>
              <td class="num"><?php echo (int)pm5_upg_base_allotment('gk','u21',0); ?></td>
              <td>голы за сезон × 10 (макс. <?php echo (int)$ur_base_u21_fwd_cap; ?>)</td>
            </tr>
            <tr>
              <td>Игроки <b>22+ в аренде</b> (возвращающиеся владельцу)</td>
              <td class="num"><?php echo (int)$ur_base_a22_mid; ?></td>
              <td class="num"><?php echo (int)$ur_base_a22_def; ?></td>
              <td class="num"><?php echo (int)pm5_upg_base_allotment('gk','a22',0); ?></td>
              <td>голы за сезон × 4 (макс. <?php echo (int)$ur_base_a22_fwd_cap; ?>)</td>
            </tr>
          </tbody>
        </table>
        <p class="upg-note-block">Собственным игрокам 22+ (не бывшим в аренде) базовый надел не положен — им очки распределяет тренер из пула клуба.</p>
      </li>
      <li><b>Командный пул клуба</b> — очки за результаты сезона, умноженные на <a class="upg-link" href="#coeff">коэффициент зарплаты клуба</a>. Пул распределяется тренером <b>только на игроков 22+</b> (в Центре прокачек).
        <div class="upg-rules-cols">
          <div>
            <div class="upg-mini-h">Чемпионат (место)</div>
            <table class="upg-table upg-rules-table">
              <thead><tr><th>Место</th><th class="num">Очки</th></tr></thead>
              <tbody>
                <?php foreach ($ur_league_rows as $ur_p => $ur_pts): ?>
                <tr><td><?php echo (int)$ur_p; ?></td><td class="num"><?php echo (int)$ur_pts; ?></td></tr>
                <?php endforeach; ?>
                <tr><td>11 и ниже</td><td class="num"><?php echo (int)$ur_league_over; ?></td></tr>
              </tbody>
            </table>
          </div>
          <div>
            <div class="upg-mini-h">Лига чемпионов / Лига Европы</div>
            <table class="upg-table upg-rules-table">
              <thead><tr><th>Достижение</th><th class="num">ЛЧ</th><th class="num">ЛЕ</th></tr></thead>
              <tbody>
                <tr><td>Выход в групповой этап</td><td class="num"><?php echo (int)$ur_ec['ucl']['base']; ?></td><td class="num"><?php echo (int)$ur_ec['uel']['base']; ?></td></tr>
                <tr><td>Место в группе 1–4</td><td class="num">+<?php echo (int)$ur_ec['ucl']['seed14']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['seed14']; ?></td></tr>
                <tr><td>Место в группе 5–8</td><td class="num">+<?php echo (int)$ur_ec['ucl']['seed58']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['seed58']; ?></td></tr>
                <tr><td>Место в группе 9+</td><td class="num">+<?php echo (int)$ur_ec['ucl']['seed9']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['seed9']; ?></td></tr>
                <tr><td>Выход в 1/4</td><td class="num">+<?php echo (int)$ur_ec['ucl']['quarter']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['quarter']; ?></td></tr>
                <tr><td>Выход в 1/2</td><td class="num">+<?php echo (int)$ur_ec['ucl']['semi']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['semi']; ?></td></tr>
                <tr><td>Выход в финал</td><td class="num">+<?php echo (int)$ur_ec['ucl']['final']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['final']; ?></td></tr>
                <tr><td>Победа в турнире</td><td class="num">+<?php echo (int)$ur_ec['ucl']['win']; ?></td><td class="num">+<?php echo (int)$ur_ec['uel']['win']; ?></td></tr>
              </tbody>
            </table>
          </div>
          <div>
            <div class="upg-mini-h">Кубок лиги</div>
            <table class="upg-table upg-rules-table">
              <thead><tr><th>Стадия</th><th class="num">Очки</th></tr></thead>
              <tbody>
                <?php foreach ($ur_cup as $ur_st => $ur_pts): ?>
                <tr><td><?php echo ur_h($ur_st); ?></td><td class="num">+<?php echo (int)$ur_pts; ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            <div class="upg-mini-h" style="margin-top:14px;">Суперкубки (за победу)</div>
            <table class="upg-table upg-rules-table">
              <thead><tr><th>Турнир</th><th class="num">Очки</th></tr></thead>
              <tbody>
                <tr><td>Суперкубок лиги</td><td class="num"><?php echo (int)$ur_sc_league; ?></td></tr>
                <tr><td>Суперкубок УЕФА</td><td class="num"><?php echo (int)$ur_sc_uefa; ?></td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </li>
      <li><b>Личные очки игроку</b> — персональные начисления, тратятся сверх лимита <?php echo (int)PM5_UPG_MAX_SPENT_PER_PLAYER; ?>. Сейчас это очки бомбардирам (чемпионат, ЛЧ, ЛЕ):
        <table class="upg-table upg-rules-table">
          <thead><tr><th>Место в списке бомбардиров</th><th class="num">Очки</th></tr></thead>
          <tbody>
            <?php foreach ($ur_scorers as $ur_r => $ur_pts): ?>
            <tr><td><?php echo (int)$ur_r; ?>-е</td><td class="num"><?php echo (int)$ur_pts; ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </li>
    </ol>
  </div>

  <div class="upg-sec" id="coeff">Коэффициент зарплаты клуба</div>
  <div class="upg-rules-text">
    <p>Командные очки клуба умножаются на коэффициент, зависящий от суммарной зарплаты состава (у отданных в аренду — по клубу-владельцу):</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Зарплата клуба</th><th class="num">Коэффициент</th></tr></thead>
      <tbody>
        <?php foreach ($ur_coeff_rows as $ur_row): ?>
        <tr><td><?php echo ur_h($ur_row[0]); ?></td><td class="num"><?php echo ur_x(pm5_upg_salary_coeff($ur_row[1])); ?></td></tr>
        <?php endforeach; ?>
        <tr><td>выше 80 млн</td><td class="num upg-bad">прокачка запрещена</td></tr>
      </tbody>
    </table>
  </div>

  <div class="upg-sec" id="skill-costs">Стоимость прокачки скиллов (шкала 1–99)</div>
  <div class="upg-rules-text">
    <p>Цена каждого <b>+1</b> определяется <b>целевым</b> значением скилла (на которое поднимаетесь):</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Целевое значение</th><th class="num">Очков за +1</th></tr></thead>
      <tbody>
        <?php foreach ($ur_skill_ranges as $ur_row): ?>
        <tr><td><?php echo ur_h($ur_row[0]); ?></td><td class="num"><?php echo (int)pm5_upg_skill_step_cost($ur_row[1]); ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p>К сумме шагов применяется <b>множитель скилла</b> (итог округляется вверх):</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Множитель</th><th>Скиллы</th></tr></thead>
      <tbody>
        <tr><td class="num"><b><?php echo ur_x(2.0); ?></b></td><td><?php echo ur_h(implode(', ', $ur_mult2)); ?></td></tr>
        <tr><td class="num"><b><?php echo ur_x(1.5); ?></b></td><td><?php echo ur_h(implode(', ', $ur_mult15)); ?></td></tr>
        <tr><td class="num"><?php echo ur_x(1.0); ?></td><td>все остальные скиллы</td></tr>
      </tbody>
    </table>
    <p class="upg-note-block">Пример: Shot Power 79 → 81 = (2 + 4) × 2 = <b><?php echo (int)$ur_example_cost; ?> очков</b> (шаг на 80 стоит 2, шаг на 81 стоит 4, множитель ×2).</p>
  </div>

  <div class="upg-sec" id="cond">Кондиции и слабая нога (шкала 1–8)</div>
  <div class="upg-rules-text">
    <p>Единая шкала для <b>Consistency</b>, <b>Condition</b>, <b>Weak Foot Accuracy</b> и <b>Weak Foot Frequency</b>, без множителей. Для игроков <b>22+</b> цена каждого +1 зависит от целевого значения, для игроков <b>до 21 включительно</b> — фиксированная:</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Целевое значение</th><th class="num">22+, очков за +1</th><th class="num">≤21, очков за +1</th></tr></thead>
      <tbody>
        <?php foreach ($ur_cond_ranges as $ur_row): ?>
        <tr><td><?php echo ur_h($ur_row[0]); ?></td><td class="num"><?php echo (int)pm5_upg_cond8_step_cost($ur_row[1]); ?></td><td class="num"><?php echo (int)pm5_upg_cond8_step_cost($ur_row[1], 'u21'); ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="upg-sec" id="injury">Устойчивость к травмам</div>
  <div class="upg-rules-text">
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Улучшение</th><th class="num">22+, очков</th><th class="num">≤21, очков</th></tr></thead>
      <tbody>
        <tr><td>C → B</td><td class="num"><?php echo (int)pm5_upg_injury_cost('C', 'B'); ?></td><td class="num"><?php echo (int)pm5_upg_injury_cost('C', 'B', 'u21'); ?></td></tr>
        <tr><td>B → A</td><td class="num"><?php echo (int)pm5_upg_injury_cost('B', 'A'); ?></td><td class="num"><?php echo (int)pm5_upg_injury_cost('B', 'A', 'u21'); ?></td></tr>
      </tbody>
    </table>
  </div>

  <div class="upg-sec" id="stars">Спец-умения (звёзды)</div>
  <div class="upg-rules-text">
    <p>Доступны только игрокам <b>22+</b> (игрокам до 21 включительно звёзды добавлять нельзя). За один период прокачек можно добавить <b>только одну звезду</b>. Стоимость включения звезды растёт с количеством уже включённых у игрока умений:</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Какая по счёту звезда</th><th class="num">Очков</th></tr></thead>
      <tbody>
        <?php foreach ($ur_star_costs as $ur_n => $ur_pts): ?>
        <tr><td><?php echo (int)$ur_n; ?>-я<?php if ($ur_n === 5) echo ' и каждая следующая'; ?></td><td class="num"><?php echo (int)$ur_pts; ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p>Часть звёзд требует выполнения условий (остальные — без условий):</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Звезда</th><th>Условие</th></tr></thead>
      <tbody>
        <?php foreach ($ur_star_prereqs as $ur_row): ?>
        <tr><td><b><?php echo ur_h($ur_row[0]); ?></b></td><td><?php echo ur_h($ur_row[1]); ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="upg-sec" id="u21">Ветка «до 21» — особенности</div>
  <div class="upg-rules-text">
    <ul>
      <li>Лимит зарплаты для права на прокачку — <b><?php echo number_format(PM5_UPG_SALARY_CAP_U21 / PM5_UPG_MILLION, 0, '.', ' '); ?> млн</b> (вместо <?php echo number_format(PM5_UPG_SALARY_CAP / PM5_UPG_MILLION, 0, '.', ' '); ?> млн у 22+).</li>
      <li><b>Спец-умения (звёзды) добавлять нельзя.</b></li>
      <li>Свои цены на <a class="upg-link" href="#cond">кондиции и слабую ногу</a> (4 очка за +1 по всей шкале) и <a class="upg-link" href="#injury">травму</a> (16 очков за ступень).</li>
      <li>Базовый надел очков получают <b>все</b> молодые игроки (см. <a class="upg-link" href="#points">источники очков</a>).</li>
    </ul>
    <p>Плюс потолки прокачки скиллов (поверх общих правил):</p>
    <table class="upg-table upg-rules-table">
      <thead><tr><th>Что</th><th class="num">Потолок</th></tr></thead>
      <tbody>
        <tr><td>Balance (всем ≤21)</td><td class="num"><?php echo (int)$ur_cap_balance; ?></td></tr>
        <tr><td>Shot Power (всем ≤21)</td><td class="num"><?php echo (int)$ur_cap_shotpow; ?></td></tr>
        <tr><td>Defence — защитникам</td><td class="num"><?php echo (int)$ur_cap_def; ?></td></tr>
        <tr><td>Вратарям — любой скилл</td><td class="num"><?php echo (int)$ur_cap_gk; ?></td></tr>
        <tr><td>Остальные скиллы</td><td class="num"><?php echo (int)$ur_cap_other; ?></td></tr>
      </tbody>
    </table>
    <p class="upg-note-block">Классы позиций: ВР — GK; ЗАЩ — CWP, CBT, SB, CB; ПЗ — DMF, WB, CMF, SMF, AMF; НАП — WF, SS, CF, WG.</p>
  </div>

</div>
</body>
</html>
