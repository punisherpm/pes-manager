<?php
/**
 * Юнит-тесты чистых функций регламента прокачек (без БД).
 * Запуск: php scripts/test_upgrades.php
 */
require_once dirname(__FILE__) . '/../includes/upgrade_rules.php';

$tests = 0; $fail = 0;
function check($label, $got, $exp) {
    global $tests, $fail;
    $tests++;
    $ok = ($got === $exp);
    if (!$ok) {
        $fail++;
        echo "  FAIL: $label — got " . var_export($got, true) . ", expected " . var_export($exp, true) . "\n";
    }
}

echo "== Стоимость шага скилла ==\n";
check('step 80', pm5_upg_skill_step_cost(80), 2);
check('step 81', pm5_upg_skill_step_cost(81), 4);
check('step 85', pm5_upg_skill_step_cost(85), 4);
check('step 86', pm5_upg_skill_step_cost(86), 5);
check('step 88', pm5_upg_skill_step_cost(88), 5);
check('step 89', pm5_upg_skill_step_cost(89), 7);
check('step 91', pm5_upg_skill_step_cost(91), 7);
check('step 92', pm5_upg_skill_step_cost(92), 8);
check('step 93', pm5_upg_skill_step_cost(93), 8);
check('step 94', pm5_upg_skill_step_cost(94), 10);
check('step 99', pm5_upg_skill_step_cost(99), 10);

echo "== Полная стоимость скилла с множителем ==\n";
check('header 84->86 (x1)', pm5_upg_skill_cost('header', 84, 86), 9);          // 4+5
check('shot_power 84->86 (x2)', pm5_upg_skill_cost('shot_power', 84, 86), 18); // (4+5)*2
check('speed 84->86 (x1.5 ceil)', pm5_upg_skill_cost('speed', 84, 86), 14);    // 9*1.5=13.5->14
check('attack 80->81 (x2)', pm5_upg_skill_cost('attack', 80, 81), 8);          // 4*2
check('no-op', pm5_upg_skill_cost('header', 86, 86), 0);

echo "== Множители ==\n";
check('mult attack', pm5_upg_skill_multiplier('attack'), 2.0);
check('mult agility', pm5_upg_skill_multiplier('agility'), 1.5);
check('mult header', pm5_upg_skill_multiplier('header'), 1.0);

echo "== Кондиции / слабая нога (1..8) ==\n";
check('cond 4->6', pm5_upg_cond8_cost(4, 6), 20);  // 10+10
check('cond 6->8', pm5_upg_cond8_cost(6, 8), 34);  // 14+20
check('cond 1->4', pm5_upg_cond8_cost(1, 4), 15);  // 5+5+5
check('cond u21 4->6', pm5_upg_cond8_cost(4, 6, 'u21'), 8);   // 4+4
check('cond u21 6->8', pm5_upg_cond8_cost(6, 8, 'u21'), 8);   // 4+4
check('cond u21 1->8', pm5_upg_cond8_cost(1, 8, 'u21'), 28);  // 7 шагов по 4

echo "== Травма ==\n";
check('inj C->A', pm5_upg_injury_cost('C', 'A'), 70);
check('inj C->B', pm5_upg_injury_cost('C', 'B'), 40);
check('inj B->A', pm5_upg_injury_cost('B', 'A'), 30);
check('inj A->A', pm5_upg_injury_cost('A', 'A'), 0);
check('inj u21 C->B', pm5_upg_injury_cost('C', 'B', 'u21'), 16);
check('inj u21 B->A', pm5_upg_injury_cost('B', 'A', 'u21'), 16);
check('inj u21 C->A', pm5_upg_injury_cost('C', 'A', 'u21'), 32);

echo "== Звёзды ==\n";
check('star #1', pm5_upg_star_cost(0), 10);
check('star #2', pm5_upg_star_cost(1), 12);
check('star #3', pm5_upg_star_cost(2), 14);
check('star #4', pm5_upg_star_cost(3), 18);
check('star #5', pm5_upg_star_cost(4), 20);
check('star #6', pm5_upg_star_cost(5), 20);

echo "== Коэффициент зарплаты клуба ==\n";
check('coeff 35', pm5_upg_salary_coeff(35), 3.0);
check('coeff 36', pm5_upg_salary_coeff(36), 2.5);
check('coeff 45', pm5_upg_salary_coeff(45), 2.5);
check('coeff 46', pm5_upg_salary_coeff(46), 2.0);
check('coeff 55', pm5_upg_salary_coeff(55), 2.0);
check('coeff 56', pm5_upg_salary_coeff(56), 1.5);
check('coeff 65', pm5_upg_salary_coeff(65), 1.5);
check('coeff 66', pm5_upg_salary_coeff(66), 1.0);
check('coeff 80', pm5_upg_salary_coeff(80), 1.0);
check('coeff 80.1 forbidden', pm5_upg_salary_coeff(80.1), 0.0);
check('coeff 99 forbidden', pm5_upg_salary_coeff(99), 0.0);

echo "== Базовый надел ==\n";
// ≤21 — старшая таблица (все молодые); 22+ — младшая (только арендованные)
check('mid u21', pm5_upg_base_allotment('mid', 'u21', 0), 30);
check('def u21', pm5_upg_base_allotment('def', 'u21', 0), 30);
check('gk u21', pm5_upg_base_allotment('gk', 'u21', 0), 30);
check('fwd u21 3 гола', pm5_upg_base_allotment('fwd', 'u21', 3), 30);
check('fwd u21 7 голов (кап 50)', pm5_upg_base_allotment('fwd', 'u21', 7), 50);
check('mid 22+ (аренда)', pm5_upg_base_allotment('mid', 'a22', 0), 20);
check('def 22+ (аренда)', pm5_upg_base_allotment('def', 'a22', 0), 16);
check('gk 22+ (аренда)', pm5_upg_base_allotment('gk', 'a22', 0), 16);
check('fwd 22+ 3 гола', pm5_upg_base_allotment('fwd', 'a22', 3), 12);
check('fwd 22+ 6 голов (кап 20)', pm5_upg_base_allotment('fwd', 'a22', 6), 20);

echo "== Очки турниров ==\n";
check('лига 1', pm5_upg_league_place_points(1), 50);
check('лига 10', pm5_upg_league_place_points(10), 12);
check('лига 11', pm5_upg_league_place_points(11), 8);
$allst = array('group'=>true,'quarter'=>true,'semi'=>true,'final'=>true,'win'=>true);
check('ЛЧ макс (seed3)', pm5_upg_ec_points('ucl', 3, $allst), 52);
check('ЛЕ макс (seed3)', pm5_upg_ec_points('uel', 3, $allst), 33);
check('Кубок макс', pm5_upg_cup_points($allst), 26);
check('Суперкубок УЕФА', pm5_upg_supercup_points($allst, true), 26);
check('Суперкубок лиги', pm5_upg_supercup_points($allst, false), 20);
check('бомбардир 1', pm5_upg_scorer_points(1), 20);
check('бомбардир 3', pm5_upg_scorer_points(3), 5);
check('бомбардир 4', pm5_upg_scorer_points(4), 0);

echo "== Пре-реквизиты звёзд ==\n";
$pl_ok = array('attack'=>84,'defence'=>84,'shot_accuracy'=>84,'shot_power'=>85,
               'short_pass_accuracy'=>85,'long_pass_accuracy'=>85,'gk_ability'=>84,'age'=>30);
$pl_lo = array('attack'=>83,'defence'=>83,'shot_accuracy'=>83,'shot_power'=>84,
               'short_pass_accuracy'=>84,'long_pass_accuracy'=>84,'gk_ability'=>83,'age'=>20);
list($ok1,) = pm5_upg_star_prereq($pl_ok, 'lines');           check('lines ok', $ok1, true);
list($ok2,) = pm5_upg_star_prereq($pl_lo, 'lines');           check('lines fail', $ok2, false);
list($ok3,) = pm5_upg_star_prereq($pl_ok, 'playmaking');      check('playmaking ok', $ok3, true);
list($ok4,) = pm5_upg_star_prereq($pl_ok, 'd_line_control');  check('d_line ok (age30)', $ok4, true);
list($ok5,) = pm5_upg_star_prereq($pl_lo, 'd_line_control');  check('d_line fail (age20)', $ok5, false);
list($ok6,) = pm5_upg_star_prereq($pl_ok, 'dribbling');       check('dribbling no-prereq', $ok6, true);

echo "== Потолки ветки ≤21 ==\n";
check('cap balance', pm5_upg_u21_skill_cap('balance', 'mid'), 82);
check('cap shot_power', pm5_upg_u21_skill_cap('shot_power', 'mid'), 83);
check('cap gk any', pm5_upg_u21_skill_cap('attack', 'gk'), 83);
check('cap def defence', pm5_upg_u21_skill_cap('defence', 'def'), 82);
check('cap other', pm5_upg_u21_skill_cap('attack', 'mid'), 85);

echo "== Класс позиции / ветка ==\n";
check('GK', pm5_upg_position_class('GK'), 'gk');
check('CBT def', pm5_upg_position_class('CBT'), 'def');
check('CMF mid', pm5_upg_position_class('CMF'), 'mid');
check('CF fwd', pm5_upg_position_class('CF'), 'fwd');
check('age 21 u21', pm5_upg_age_branch(21), 'u21');
check('age 22 a22', pm5_upg_age_branch(22), 'a22');

echo "\n";
if ($fail === 0) {
    echo "✅ Все $tests тестов пройдены.\n";
    exit(0);
} else {
    echo "❌ Провалено $fail из $tests.\n";
    exit(1);
}
