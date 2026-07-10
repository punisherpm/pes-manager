<?php
/**
 * Расчёт премий PM5. Реверс формул Google-таблицы «Премии общие» (лист gid=0).
 *
 * Мастер-формула (ячейка D):
 *   K       = множ_ЗП(ступенчатый) * (1 + 0.05*(стаж-1))   // общий множитель игровой части
 *             множ_ЗП: ЗП≤40 →2; ≤60 →1.5; ≤80 →1.2; >80 →1
 *   ПРЕМИЯ  = K * (15 + 85*E) + ЧМ + надбавки - штраф
 *   E       = 0.45*(размер-место)/(размер-1) + (ЛЧ+ЛЕ+Кубок+СКЛ+СКУ)/100
 *
 * Т.к. E входит линейно, премия раскладывается по статьям:
 *   база = K*15;  место = K*85*0.45*(размер-место)/(размер-1);  ЛЧ = K*85*ЛЧ/100;  (и т.д.)
 */

// Весовые коэффициенты «стоимости» турниров (тюнинг премий, по умолчанию 1.0).
// Применяются к денежной части соответствующего столбца.
if (!defined('PM5_W_UCL')) define('PM5_W_UCL', 1.15);  // ЛЧ приподнят на 15%
if (!defined('PM5_W_UEL')) define('PM5_W_UEL', 1.1);   // ЛЕ приподнят на 10%
if (!defined('PM5_W_CUP')) define('PM5_W_CUP', 1.0);   // Кубок лиги
if (!defined('PM5_W_SCL')) define('PM5_W_SCL', 1.0);   // Суперкубок лиги
if (!defined('PM5_W_SCU')) define('PM5_W_SCU', 1.0);   // Суперкубок УЕФА

/* ---------- Очки за турниры по посеву и стадиям ---------- */

/**
 * Очки за посев (место в группе/сетке).
 * @param string $t  ucl|uel|cup|wc
 */
function pm5_seed_points($t, $seed_place) {
    $p = (int)$seed_place;
    if ($t === 'ucl') {
        if ($p >= 1 && $p <= 7) return 9 - $p;   // 1→8, 2→7, ..., 7→2
        if ($p >= 8 && $p <= 20) return 1;
        return 0;
    }
    if ($t === 'wc') {
        if ($p === 1) return 5;
        if ($p === 2) return 4;
        if ($p === 3) return 3;
        if ($p === 4) return 2;
        return 0;
    }
    if ($t === 'uel') {
        if ($p >= 1 && $p <= 4) return 6 - $p;   // 1→5, 2→4, 3→3, 4→2
        if ($p >= 5 && $p <= 20) return 1;
        return 0;
    }
    return 0; // cup — без посева
}

/**
 * Очки за турнир. $stages — массив достигнутых стадий (булевы ключи):
 *   group (только ЧМ), quarter, semi, final, win.
 */
function pm5_tournament_points($t, $seed_place, $stages) {
    static $S = array(
        'ucl' => array('quarter'=>8, 'semi'=>9, 'final'=>10, 'win'=>12),
        'uel' => array('quarter'=>5, 'semi'=>6, 'final'=>7, 'win'=>9),
        'cup' => array('quarter'=>4, 'semi'=>4, 'final'=>5, 'win'=>7),
        'wc'  => array('group'=>5, 'quarter'=>6, 'semi'=>7, 'final'=>8, 'win'=>9),
    );
    if (!isset($S[$t])) return 0;
    $pts = pm5_seed_points($t, $seed_place);
    foreach ($S[$t] as $stage => $v) {
        if (!empty($stages[$stage])) $pts += $v;
    }
    return $pts;
}

/* ---------- Главный расчёт ---------- */

/**
 * @param array $in keys:
 *   avg_salary, tenure_seasons, league_place,
 *   pts_ucl, pts_uel, pts_cup, pts_scup_league, pts_scup_cup, pts_wc,
 *   manual_bonus (медиа/пресса), penalty (AL)
 * @return array постатейная разбивка + total (целые рубли/млн)
 */
function pm5_calc_premium($in) {
    $salary  = (float)(isset($in['avg_salary']) ? $in['avg_salary'] : 0);
    $tenure  = max(1, (int)(isset($in['tenure_seasons']) ? $in['tenure_seasons'] : 1));
    $place   = (int)(isset($in['league_place']) ? $in['league_place'] : 0);
    $lsize   = (int)(isset($in['league_size']) ? $in['league_size'] : 12);
    if ($lsize < 2) $lsize = 12;

    $ucl = (int)pm5_arr($in, 'pts_ucl');
    $uel = (int)pm5_arr($in, 'pts_uel');
    $cup = (int)pm5_arr($in, 'pts_cup');
    $scl = (int)pm5_arr($in, 'pts_scup_league');
    $scc = (int)pm5_arr($in, 'pts_scup_cup');
    $wc  = (int)pm5_arr($in, 'pts_wc');
    $wc_tenure = max(1, (int)(isset($in['wc_tenure']) ? $in['wc_tenure'] : 1)); // стаж в сборной
    // ручные категории (поверх множителя): медиа, ИО, бонус (+) и штраф (−)
    $m_media = (int)pm5_arr($in, 'manual_media');
    $m_io    = (int)pm5_arr($in, 'manual_io');
    $m_bonus = (int)pm5_arr($in, 'manual_bonus');
    $penalty = (int)pm5_arr($in, 'penalty');

    // множитель ЗП (ступенчатый): ≤40 ×2, ≤60 ×1.5, ≤80 ×1.2, выше ×1
    if      ($salary <= 40) $salary_mult = 2.0;
    elseif  ($salary <= 60) $salary_mult = 1.5;
    elseif  ($salary <= 80) $salary_mult = 1.2;
    else                    $salary_mult = 1.0;
    // множитель стажа: +5% за сезон сверх первого
    $tenure_mult = 1 + 0.05 * ($tenure - 1);
    $K = $salary_mult * $tenure_mult;

    // составляющие E (место нормируется на размер лиги; place=0 → нет данных → 0)
    $e_place  = ($place >= 1) ? 0.45 * ($lsize - $place) / ($lsize - 1) : 0.0;
    $e_points = ($ucl + $uel + $cup + $scl + $scc) / 100;
    $e = $e_place + $e_points;

    // постатейно (линейно по E)
    $f = $K * 85;
    $amt_base   = $K * 15;
    $amt_place  = $f * $e_place;
    $amt_champ  = $amt_base + $amt_place;          // премия за чемпионат (база + место)
    $amt_ucl    = $f * ($ucl / 100) * PM5_W_UCL;
    $amt_uel    = $f * ($uel / 100) * PM5_W_UEL;
    $amt_cup    = $f * ($cup / 100) * PM5_W_CUP;
    $amt_scupL  = $f * ($scl / 100) * PM5_W_SCL;   // суперкубок лиги
    $amt_scupU  = $f * ($scc / 100) * PM5_W_SCU;   // суперкубок УЕФА
    // ЧМ — плоско (1 очко = 1 млн), но с множителем стажа в сборной (+5% за сезон)
    $wc_ten_mult = 1 + 0.05 * ($wc_tenure - 1);
    $amt_wc     = $wc * $wc_ten_mult;

    $game  = $amt_champ + $amt_ucl + $amt_uel + $amt_cup + $amt_scupL + $amt_scupU; // = K*(15+85E)
    $total = $game + $amt_wc + $m_media + $m_io + $m_bonus - $penalty;

    return array(
        'K' => $K,
        'e' => $e,
        'salary_mult' => $salary_mult,
        'tenure_mult' => $tenure_mult,
        'wc_tenure_mult' => $wc_ten_mult,
        'points' => array(
            'ucl'=>$ucl, 'uel'=>$uel, 'cup'=>$cup,
            'scup_league'=>$scl, 'scup_cup'=>$scc, 'wc'=>$wc,
        ),
        'items' => array(
            'base'        => (int)round($amt_base),
            'place'       => (int)round($amt_place),
            'championship'=> (int)round($amt_champ),
            'ucl'         => (int)round($amt_ucl),
            'uel'         => (int)round($amt_uel),
            'cup'         => (int)round($amt_cup),
            'scup_league' => (int)round($amt_scupL),
            'scup_cup'    => (int)round($amt_scupU),
            'wc'          => (int)round($amt_wc),
            'media'       => (int)round($m_media),
            'io'          => (int)round($m_io),
            'bonus'       => (int)round($m_bonus),
            'penalty'     => (int)round($penalty),
        ),
        'total' => (int)round($total),
    );
}

function pm5_arr($a, $k) { return isset($a[$k]) ? $a[$k] : 0; }

/* ---------- Источники данных (mysql_* legacy) ---------- */

// Деньги в БД хранятся в рублях (1 млн = 1 000 000). Формула премий работает в млн.
if (!defined('PM5_MILLION')) define('PM5_MILLION', 1000000);

/**
 * Средняя ЗП клуба за сезон (в МЛН) = AVG(total_salary) по снимкам окон сезона.
 * $window_ids — массив id трансферных окон сезона. Возвращает float млн.
 */
function pm5_avg_season_salary($db, $club_id, $window_ids) {
    $club_id = (int)$club_id;
    $ids = array_map('intval', (array)$window_ids);
    if (!$ids) return 0.0;
    $in = implode(',', $ids);
    $res = mysql_query("
        SELECT AVG(total_salary) AS avg_sal
        FROM club_salary_snapshots
        WHERE club_id = $club_id AND transfer_window_id IN ($in)
    ", $db);
    $row = $res ? mysql_fetch_assoc($res) : null;
    return ($row && $row['avg_sal'] !== null) ? ((float)$row['avg_sal'] / PM5_MILLION) : 0.0;
}

/**
 * Текущая ЗП клуба (в МЛН) = SUM(players.salary). Для онлайн-проекции тренеру,
 * пока средняя за сезон ещё не набрана (появляется после малого ТО).
 */
function pm5_current_salary($db, $club_id) {
    $club_id = (int)$club_id;
    $res = mysql_query("SELECT COALESCE(SUM(salary),0) AS s FROM players WHERE club_id = $club_id", $db);
    $row = $res ? mysql_fetch_assoc($res) : null;
    return $row ? ((float)$row['s'] / PM5_MILLION) : 0.0;
}

/** Стаж тренера в клубе (AM). Если записи нет — 1. */
function pm5_club_tenure($db, $club_id) {
    $club_id = (int)$club_id;
    $res = mysql_query("SELECT seasons_count FROM club_manager_tenure WHERE club_id = $club_id", $db);
    $row = $res ? mysql_fetch_assoc($res) : null;
    return $row ? max(1, (int)$row['seasons_count']) : 1;
}
