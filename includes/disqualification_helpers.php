<?php
/**
 * Расчёт дисквалификаций игроков (карточки и травмы).
 *
 * Правила (см. также pm5.md):
 *  - ЖК: при #2, #3, #4, ... — каждая отдельная ЖК даёт +1 игровую неделю бана в этом турнире.
 *  - КК / вторая ЖК в матче — +1 игровая неделя бана в этом турнире.
 *  - Лёгкая травма — +1 игровая неделя бана во всех турнирах сезона.
 *  - Две лёгких травмы в рамках одной календарной игровой недели → апгрейд до тяжёлой
 *    (т.е. суммарно 2 пропущенные следующие недели).
 *  - Тяжёлая травма — +2 игровые недели бана во всех турнирах сезона.
 *  - Стакинг карточки + любой травмы на одной неделе: максимум 2 недели бана.
 *  - Бан карточек действует только в турнире получения; бан травм — во всех турнирах.
 *  - Неделя события определяется по scheduled_date матча (либо deadline тура).
 *  - Бан начинается со СЛЕДУЮЩЕЙ игровой недели после события.
 */

/**
 * Возвращает запись season_weeks для матча по его расписанию.
 * @return array|null с полями id, season_id, week_number, date_from, date_to.
 */
function pm5_get_match_game_week($pdo, $match) {
    $date = null;
    if (!empty($match['scheduled_date'])) {
        $date = substr($match['scheduled_date'], 0, 10);
    }
    if (!$date && !empty($match['round_id'])) {
        $st = $pdo->prepare("SELECT deadline FROM competition_rounds WHERE id = ?");
        $st->execute(array((int)$match['round_id']));
        $d = $st->fetchColumn();
        if ($d) $date = substr($d, 0, 10);
    }
    if (!$date) return null;

    $st = $pdo->prepare("
        SELECT sw.id, sw.season_id, sw.week_number, sw.date_from, sw.date_to
        FROM season_weeks sw
        JOIN competitions c ON c.season_id = sw.season_id
        WHERE c.id = ? AND ? BETWEEN sw.date_from AND sw.date_to
        LIMIT 1
    ");
    $st->execute(array((int)$match['competition_id'], $date));
    $w = $st->fetch();
    return $w ?: null;
}

/**
 * Авто-определение двухматчевых противостояний.
 *
 * Пара — два матча между одной и той же парой клубов в одном соревновании,
 * в раундах type IN ('knockout','final','playoff'), В ОДНОЙ ИГРОВОЙ НЕДЕЛЕ
 * (season_weeks). Первый матч — с более ранним scheduled_date
 * (fallback round.deadline; в случае совпадения — меньший match.id).
 *
 * @return array match_id => { leg: 1|2, other_id: int, other_data: assoc,
 *                             competition_id: int, week_num: int, tie_key: string }
 */
function pm5_detect_ties($pdo, $season_id) {
    static $cache = array();
    $season_id = (int)$season_id;
    if (isset($cache[$season_id])) return $cache[$season_id];

    // Недели сезона для определения week_num каждого матча
    $w_st = $pdo->prepare("SELECT week_number, date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number ASC");
    $w_st->execute(array($season_id));
    $weeks = $w_st->fetchAll();
    $find_week = function($date) use ($weeks) {
        if (!$date) return null;
        $d = substr($date, 0, 10);
        foreach ($weeks as $w) {
            if ($d >= $w['date_from'] && $d <= $w['date_to']) return (int)$w['week_number'];
        }
        return null;
    };

    // Участник берётся агностично к типу: клуб → home_club_id, сборная →
    // home_national_team_id. Иначе у матчей сборных club_id = NULL → пара «0-0»,
    // и все NT-матчи competition+week ошибочно склеивались бы в один tie. (code-review #3)
    $sql = "
        SELECT m.id, m.competition_id,
               COALESCE(m.home_club_id, m.home_national_team_id) AS home_pid,
               COALESCE(m.away_club_id, m.away_national_team_id) AS away_pid,
               m.scheduled_date, cr.deadline AS round_deadline
        FROM matches m
        JOIN competitions c ON c.id = m.competition_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE c.season_id = ?
          AND cr.type IN ('knockout','final','playoff')
        ORDER BY COALESCE(m.scheduled_date, cr.deadline) ASC, m.id ASC
    ";
    $st = $pdo->prepare($sql);
    $st->execute(array($season_id));
    $rows = $st->fetchAll();

    // Группировка: (competition_id, club-pair-sorted, week_num) — пара должна быть в одной неделе
    $groups = array();
    foreach ($rows as $r) {
        $w = $find_week($r['scheduled_date'] ? $r['scheduled_date'] : $r['round_deadline']);
        if ($w === null) continue;
        $cid = (int)$r['competition_id'];
        $a = (int)$r['home_pid']; $b = (int)$r['away_pid'];
        $pair = $a < $b ? ($a . '-' . $b) : ($b . '-' . $a);
        $key = $cid . ':' . $pair . ':w' . $w;
        $r['_week_num'] = $w;
        $groups[$key][] = $r;
    }

    $map = array();
    foreach ($groups as $key => $pair_matches) {
        if (count($pair_matches) < 2) continue;
        usort($pair_matches, function($x, $y) {
            $dx = $x['scheduled_date'] ? $x['scheduled_date'] : ($x['round_deadline'] ? $x['round_deadline'] : '');
            $dy = $y['scheduled_date'] ? $y['scheduled_date'] : ($y['round_deadline'] ? $y['round_deadline'] : '');
            if ($dx !== $dy) return strcmp($dx, $dy);
            return (int)$x['id'] - (int)$y['id'];
        });
        $leg1 = $pair_matches[0];
        $leg2 = $pair_matches[1];
        $wn = (int)$leg1['_week_num'];
        $map[(int)$leg1['id']] = array(
            'leg' => 1, 'other_id' => (int)$leg2['id'], 'other_data' => $leg2,
            'competition_id' => (int)$leg1['competition_id'], 'week_num' => $wn, 'tie_key' => $key,
        );
        $map[(int)$leg2['id']] = array(
            'leg' => 2, 'other_id' => (int)$leg1['id'], 'other_data' => $leg1,
            'competition_id' => (int)$leg2['competition_id'], 'week_num' => $wn, 'tie_key' => $key,
        );
    }

    $cache[$season_id] = $map;
    return $map;
}

/**
 * Полный расчёт банов всех игроков сезона.
 * Возвращает: player_id => [ week_number => [ { scope: comp_id|null, match_id_only: int|null, reason: string, source_match_id: int|null }, ... ] ].
 *
 * Кешируется в статической переменной по $season_id в рамках одного запроса.
 */
function pm5_compute_season_player_bans($pdo, $season_id) {
    static $cache = array();
    $season_id = (int)$season_id;
    if (isset($cache[$season_id])) return $cache[$season_id];

    // Загружаем недели сезона
    $w_st = $pdo->prepare("SELECT week_number, date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number ASC");
    $w_st->execute(array($season_id));
    $weeks = $w_st->fetchAll();

    $find_week = function($date) use ($weeks) {
        if (!$date) return null;
        $d = substr($date, 0, 10);
        foreach ($weeks as $w) {
            if ($d >= $w['date_from'] && $d <= $w['date_to']) return (int)$w['week_number'];
        }
        return null;
    };

    $tie_map = pm5_detect_ties($pdo, $season_id);

    // Все релевантные события сезона
    $sql = "
        SELECT me.id, me.player_id, me.event_type, m.id AS match_id,
               m.competition_id, m.scheduled_date, cr.deadline AS round_deadline,
               c.participant_type AS ptype
        FROM match_events me
        JOIN matches m ON m.id = me.match_id
        JOIN competitions c ON c.id = m.competition_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE c.season_id = ?
          AND me.player_id IS NOT NULL
          AND me.event_type IN ('yellow_card','red_card','second_yellow','injury_light','injury_heavy')
          AND m.status IN ('played','technical_home','technical_away','technical_both')
        ORDER BY COALESCE(m.scheduled_date, cr.deadline) ASC, m.id ASC, me.id ASC
    ";
    $st = $pdo->prepare($sql);
    $st->execute(array($season_id));
    $events = $st->fetchAll();

    $raw = array();              // player_id => list of bans
    $yellow_count = array();     // [pid][comp_id] => int
    // Травмы считаются ПО КОНТЕКСТУ (клуб/сборная) — апгрейд «2 лёгких → тяжёлая»
    // не срабатывает на паре «клуб + сборная» на одной неделе (см. §10.1 NATIONAL_TEAMS.md).
    $light_ctx   = array();      // [pid][week][ctx] => int (лёгкие по контексту)
    $inj_w1_done = array();      // [pid][week] => bool (бан W+1 уже выставлен)
    $inj_up_done = array();      // [pid][week] => bool (апгрейд/W+2 уже выставлен)

    foreach ($events as $e) {
        $pid = (int)$e['player_id'];
        $cid = (int)$e['competition_id'];
        $type = $e['event_type'];
        $w = $find_week($e['scheduled_date'] ?: $e['round_deadline']);
        if ($w === null) continue;
        $smid = (int)$e['match_id'];

        // Информация о паре (если матч — часть двухматчевого противостояния)
        $tie = isset($tie_map[$smid]) ? $tie_map[$smid] : null;
        $is_leg1 = ($tie && $tie['leg'] === 1);
        $leg2_week = null; $leg2_id = null;
        if ($is_leg1) {
            $leg2_id = (int)$tie['other_id'];
            $leg2_date = $tie['other_data']['scheduled_date'] ? $tie['other_data']['scheduled_date'] : $tie['other_data']['round_deadline'];
            $leg2_week = $find_week($leg2_date);
        }

        if (!isset($raw[$pid])) $raw[$pid] = array();

        if ($type === 'yellow_card') {
            if (!isset($yellow_count[$pid])) $yellow_count[$pid] = array();
            $yellow_count[$pid][$cid] = (isset($yellow_count[$pid][$cid]) ? $yellow_count[$pid][$cid] : 0) + 1;
            $n = $yellow_count[$pid][$cid];
            if ($n >= 2) {
                if ($is_leg1 && $leg2_week !== null && $leg2_id !== null) {
                    // Двухматчевое: получил ЖК в первом матче → пропускает только ответный
                    $raw[$pid][] = array(
                        'week_num' => $leg2_week, 'scope' => $cid,
                        'match_id_only' => $leg2_id,
                        'reason' => 'yellow_accumulated', 'count' => $n,
                        'source_match_id' => $smid,
                    );
                } else {
                    // Обычный случай (включая КК/ЖК во втором матче пары — пропуск следующей недели)
                    $raw[$pid][] = array(
                        'week_num' => $w + 1, 'scope' => $cid,
                        'reason' => 'yellow_accumulated', 'count' => $n,
                        'source_match_id' => $smid,
                    );
                }
            }
        } elseif ($type === 'red_card' || $type === 'second_yellow') {
            if ($is_leg1 && $leg2_week !== null && $leg2_id !== null) {
                $raw[$pid][] = array(
                    'week_num' => $leg2_week, 'scope' => $cid,
                    'match_id_only' => $leg2_id,
                    'reason' => $type, 'source_match_id' => $smid,
                );
            } else {
                $raw[$pid][] = array(
                    'week_num' => $w + 1, 'scope' => $cid,
                    'reason' => $type, 'source_match_id' => $smid,
                );
            }
        } elseif ($type === 'injury_light') {
            // Контекст травмы: клуб или сборная (по participant_type соревнования)
            $ctx = ($e['ptype'] === 'national_team') ? 'nt' : 'club';
            if (!isset($light_ctx[$pid][$w][$ctx])) $light_ctx[$pid][$w][$ctx] = 0;
            $cnt_ctx = ++$light_ctx[$pid][$w][$ctx];

            // Первая травма недели (в любом контексте) → бан W+1 (все турниры)
            if (empty($inj_w1_done[$pid][$w])) {
                $raw[$pid][] = array(
                    'week_num' => $w + 1, 'scope' => null,
                    'reason' => 'injury_light', 'source_match_id' => $smid,
                );
                $inj_w1_done[$pid][$w] = true;
            }
            // Двухматчевое: травма именно в leg-1 → точечный бан на ответный матч.
            // Независимо от W+1-бана: его могла занять другая травма этой недели, и
            // тогда раньше бан на ответный матч терялся, а игрок выходил в leg-2,
            // получив травму в первом матче. Симметрично ветке injury_heavy. (code-review #3)
            if ($is_leg1 && $leg2_week !== null && $leg2_id !== null && $leg2_week !== ($w + 1)) {
                $raw[$pid][] = array(
                    'week_num' => $leg2_week, 'scope' => null,
                    'match_id_only' => $leg2_id,
                    'reason' => 'injury_light_tie_leg1', 'source_match_id' => $smid,
                );
            }
            // Апгрейд «2 лёгких → тяжёлая» — ТОЛЬКО внутри одного контекста (§10.1):
            // пара «лёгкая клуб + лёгкая сборная» НЕ апгрейдится.
            if ($cnt_ctx === 2 && empty($inj_up_done[$pid][$w])) {
                $raw[$pid][] = array(
                    'week_num' => $w + 2, 'scope' => null,
                    'reason' => 'injury_light_upgraded', 'source_match_id' => $smid,
                );
                $inj_up_done[$pid][$w] = true;
            }
        } elseif ($type === 'injury_heavy') {
            // Тяжёлая = max severity недели: W+1 и W+2 (если ещё не выставлены).
            if (empty($inj_w1_done[$pid][$w])) {
                $raw[$pid][] = array(
                    'week_num' => $w + 1, 'scope' => null,
                    'reason' => 'injury_heavy', 'source_match_id' => $smid,
                );
                $inj_w1_done[$pid][$w] = true;
            }
            if (empty($inj_up_done[$pid][$w])) {
                $raw[$pid][] = array(
                    'week_num' => $w + 2, 'scope' => null,
                    'reason' => 'injury_heavy', 'source_match_id' => $smid,
                );
                $inj_up_done[$pid][$w] = true;
            }
            if ($is_leg1 && $leg2_week !== null && $leg2_id !== null
                && $leg2_week !== ($w + 1) && $leg2_week !== ($w + 2)) {
                $raw[$pid][] = array(
                    'week_num' => $leg2_week, 'scope' => null,
                    'match_id_only' => $leg2_id,
                    'reason' => 'injury_heavy_tie_leg1', 'source_match_id' => $smid,
                );
            }
        }
    }

    // Стакинг 5.5/6.3: карточка + травма на одной неделе → max 2 недели.
    // Реализация: если на неделе W у игрока есть и причина-карточка и причина-травма,
    // добавляем бан на неделе W+1 (scope=null), если он ещё не покрыт.
    // Tie-баны (match_id_only) исключены — они уже точечные.
    foreach ($raw as $pid => $list) {
        $week_flags = array();
        foreach ($list as $b) {
            if (!empty($b['match_id_only'])) continue;
            $wn = $b['week_num'];
            if (!isset($week_flags[$wn])) $week_flags[$wn] = array('card' => false, 'injury' => false);
            if (in_array($b['reason'], array('yellow_accumulated','red_card','second_yellow'))) $week_flags[$wn]['card'] = true;
            if (in_array($b['reason'], array('injury_light','injury_light_upgraded','injury_heavy'))) $week_flags[$wn]['injury'] = true;
        }
        foreach ($week_flags as $wn => $f) {
            if (!$f['card'] || !$f['injury']) continue;
            $next = $wn + 1;
            $exists = false;
            foreach ($raw[$pid] as $b) {
                if ($b['week_num'] == $next && $b['scope'] === null) { $exists = true; break; }
            }
            if (!$exists) {
                $raw[$pid][] = array(
                    'week_num' => $next, 'scope' => null,
                    'reason' => 'stacked_card_injury', 'source_match_id' => null,
                );
            }
        }
    }

    // Свернуть в [pid][week_num] => list of bans
    $result = array();
    foreach ($raw as $pid => $list) {
        foreach ($list as $b) {
            $result[$pid][$b['week_num']][] = $b;
        }
    }

    // Ручные дисквалификации решением КДК (admin/kdk_bans.php): бан на N игровых
    // недель начиная с week_from, scope = турнир (или все при NULL). Семантика
    // week-бана та же, что у красной карточки (в т.ч. leg-2 пары пропускается).
    try {
        $k_st = $pdo->prepare("SELECT player_id, competition_id, week_from, weeks, reason
                               FROM kdk_bans WHERE season_id = ? AND revoked = 0");
        $k_st->execute(array($season_id));
        foreach ($k_st->fetchAll() as $k) {
            $pid = (int)$k['player_id'];
            $n = max(1, (int)$k['weeks']);
            for ($i = 0; $i < $n; $i++) {
                $wn = (int)$k['week_from'] + $i;
                $result[$pid][$wn][] = array(
                    'week_num' => $wn,
                    'scope' => ($k['competition_id'] !== null) ? (int)$k['competition_id'] : null,
                    'reason' => 'kdk',
                    'note' => (string)$k['reason'],
                    'source_match_id' => null,
                );
            }
        }
    } catch (PDOException $e) {
        // Таблица kdk_bans ещё не создана (миграция sql/kdk_bans.sql) — работаем без ручных банов.
    }

    $cache[$season_id] = $result;
    return $result;
}

/**
 * Список дисквалифицированных игроков для заданного матча.
 * @return array[] player_id => [ {reason, scope, source_match_id, count?}, ... ]
 */
function pm5_get_match_disqualified_players($pdo, $match) {
    $week = pm5_get_match_game_week($pdo, $match);
    if (!$week) return array();
    $season_id = (int)$week['season_id'];
    $bans = pm5_compute_season_player_bans($pdo, $season_id);
    $tie_map = pm5_detect_ties($pdo, $season_id);
    $wn  = (int)$week['week_number'];
    $cid = (int)$match['competition_id'];
    $mid = (int)$match['id'];

    // Если этот матч — leg-2 пары, обычные week-баны не применяются
    // (правила 5.6/6.5: в двухматчевом противостоянии пропускается только первый матч)
    $is_leg2 = isset($tie_map[$mid]) && $tie_map[$mid]['leg'] === 2;

    $out = array();
    foreach ($bans as $pid => $weeks_map) {
        if (!isset($weeks_map[$wn])) continue;
        foreach ($weeks_map[$wn] as $b) {
            if ($b['scope'] !== null && (int)$b['scope'] !== $cid) continue;
            if (!empty($b['match_id_only'])) {
                // Точечный бан — действует только на свой матч
                if ((int)$b['match_id_only'] !== $mid) continue;
            } else {
                // Обычный week-бан — на leg-2 пары не действует (игрок отбыл бан в leg-1)
                if ($is_leg2) continue;
            }
            if (!isset($out[$pid])) $out[$pid] = array();
            $out[$pid][] = $b;
        }
    }
    return $out;
}

/**
 * Человекочитаемая причина бана.
 */
function pm5_disq_reason_label($ban) {
    switch ($ban['reason']) {
        case 'yellow_accumulated':
            return isset($ban['count']) ? ('ЖК ×' . (int)$ban['count']) : 'перебор ЖК';
        case 'red_card':            return 'красная карточка';
        case 'second_yellow':       return 'вторая ЖК в матче';
        case 'injury_light':        return 'лёгкая травма';
        case 'injury_light_upgraded': return 'две лёгких травмы за неделю';
        case 'injury_heavy':        return 'тяжёлая травма';
        case 'injury_light_tie_leg1': return 'травма в первом матче пары';
        case 'injury_heavy_tie_leg1': return 'тяжёлая травма в первом матче пары';
        case 'stacked_card_injury': return 'стакинг (карточка + травма)';
        case 'kdk':
            return 'решение КДК' . (!empty($ban['note']) ? ' — ' . $ban['note'] : '');
    }
    return $ban['reason'];
}

/**
 * Значок причины бана (вместо текста): карточка или травма.
 * title = человекочитаемая причина (видна при наведении).
 */
function pm5_disq_reason_icon($ban) {
    $reason = $ban['reason'];
    $t = htmlspecialchars(pm5_disq_reason_label($ban), ENT_QUOTES, 'UTF-8');
    $yc = '<span title="' . $t . '" style="display:inline-block;width:9px;height:12px;border-radius:2px;background:#ffd866;vertical-align:middle;"></span>';
    $rc = '<span title="' . $t . '" style="display:inline-block;width:9px;height:12px;border-radius:2px;background:#ff5c5c;vertical-align:middle;"></span>';
    $inj_l = '<span title="' . $t . '" style="color:#ffd866;font-weight:900;">✚</span>';
    $inj_h = '<span title="' . $t . '" style="color:#ff5c5c;font-weight:900;">✚</span>';
    switch ($reason) {
        case 'yellow_accumulated':    return $yc;
        case 'red_card':
        case 'second_yellow':
        case 'kdk':                   return $rc;
        case 'injury_light':
        case 'injury_light_upgraded':
        case 'injury_light_tie_leg1': return $inj_l;
        case 'injury_heavy':
        case 'injury_heavy_tie_leg1': return $inj_h;
        case 'stacked_card_injury':   return $rc . '<span style="margin-left:2px;"></span>' . $inj_h;
    }
    return '<span title="' . $t . '">⛔</span>';
}

/**
 * HTML-строка значков по набору банов игрока, со схлопыванием одинаковых
 * категорий (жёлтая/красная карточка, лёгкая/тяжёлая травма).
 */
function pm5_disq_icons_html($bans) {
    $seen = array();
    $out = '';
    foreach ($bans as $b) {
        $r = $b['reason'];
        if (strpos($r, 'injury') === 0) {
            $cat = in_array($r, array('injury_heavy', 'injury_heavy_tie_leg1'), true) ? 'inj_h' : 'inj_l';
        } elseif ($r === 'yellow_accumulated') {
            $cat = 'yc';
        } elseif ($r === 'red_card' || $r === 'second_yellow' || $r === 'kdk') {
            $cat = 'rc';
        } else {
            $cat = $r;
        }
        if (isset($seen[$cat])) continue;
        $seen[$cat] = true;
        $out .= ($out !== '' ? ' ' : '') . pm5_disq_reason_icon($b);
    }
    return $out;
}

/**
 * Список дисквалифицированных игроков по матчу — обогащён именем и клубом.
 * Включает только тех, кто относится к клубам — участникам матча.
 * @return array[] [ {player_id, player_name, club_id, club_name, reasons[]} ]
 */
function pm5_get_match_disqualified_with_names($pdo, $match) {
    $by_pid = pm5_get_match_disqualified_players($pdo, $match);
    if (!$by_pid) return array();
    $pids = array_keys($by_pid);
    $ph = implode(',', array_fill(0, count($pids), '?'));

    // Тип участников матча (клуб/сборная)
    $ptype = 'club';
    if (!empty($match['competition_id']) && function_exists('pm5_comp_participant_type')) {
        $ptype = pm5_comp_participant_type($pdo, (int)$match['competition_id']);
    }

    // Id сторон. Для сборных читаем home/away_national_team_id напрямую, с фолбэком
    // на home/away_club_id (некоторые вызывающие алиасят NT-id в club-ключ). Иначе
    // «сырая» строка matches (club_id=NULL у NT) дала бы IN(0,0) и пустой список. (code-review #6)
    if ($ptype === 'national_team') {
        $home = isset($match['home_national_team_id']) && $match['home_national_team_id'] !== null
              ? (int)$match['home_national_team_id'] : (int)$match['home_club_id'];
        $away = isset($match['away_national_team_id']) && $match['away_national_team_id'] !== null
              ? (int)$match['away_national_team_id'] : (int)$match['away_club_id'];
    } else {
        $home = (int)$match['home_club_id'];
        $away = (int)$match['away_club_id'];
    }

    if ($ptype === 'national_team') {
        // Дисквалифицированные = игроки заявок двух сборных (на сезон соревнования).
        // Группируем по сборной (как «клуб» в выводе).
        $season = 0;
        $ss = $pdo->prepare("SELECT season_id FROM competitions WHERE id = ?");
        $ss->execute(array((int)$match['competition_id']));
        $season = (int)$ss->fetchColumn();
        $st = $pdo->prepare("
            SELECT p.id AS player_id, p.name AS player_name,
                   nt.id AS club_id, nt.name AS club_name
            FROM national_team_squads s
            JOIN players p ON p.id = s.player_id
            JOIN national_teams nt ON nt.id = s.national_team_id
            WHERE s.season_id = ? AND s.national_team_id IN (?, ?)
              AND p.id IN ($ph)
        ");
        $st->execute(array_merge(array($season, $home, $away), $pids));
        $rows = $st->fetchAll();
    } else {
        $st = $pdo->prepare("
            SELECT p.id AS player_id, p.name AS player_name, p.club_id, cl.name AS club_name
            FROM players p
            JOIN clubs cl ON cl.id = p.club_id
            WHERE p.id IN ($ph) AND p.club_id IN (?, ?)
        ");
        $st->execute(array_merge($pids, array($home, $away)));
        $rows = $st->fetchAll();
    }
    $out = array();
    foreach ($rows as $r) {
        $pid = (int)$r['player_id'];
        $reasons = array();
        foreach ($by_pid[$pid] as $b) $reasons[] = pm5_disq_reason_label($b);
        $reasons = array_values(array_unique($reasons));
        $out[] = array(
            'player_id'  => $pid,
            'player_name' => $r['player_name'],
            'club_id'    => (int)$r['club_id'],
            'club_name'  => $r['club_name'],
            'reasons'    => $reasons,
            'reasons_icons' => pm5_disq_icons_html($by_pid[$pid]),
        );
    }
    return $out;
}
