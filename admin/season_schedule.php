<?php
require_once '../includes/auth.php';
require_once '../includes/match_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

$season_id = isset($_GET['season_id']) ? intval($_GET['season_id']) : 0;
if (!$season_id) {
    header('Location: seasons.php');
    exit;
}

$s_stmt = $pdo->prepare("SELECT * FROM seasons WHERE id = ?");
$s_stmt->execute(array($season_id));
$season = $s_stmt->fetch();
if (!$season) {
    header('Location: seasons.php');
    exit;
}

$message = '';
$error   = '';
$table_missing   = false;
$opens_at_exists = false;

// Проверяем наличие колонки opens_at
try {
    $pdo->query("SELECT opens_at FROM competition_rounds LIMIT 1");
    $opens_at_exists = true;
} catch (Exception $e) {}

function _weeks_word($n) {
    $n = abs($n) % 100; $n1 = $n % 10;
    if ($n >= 11 && $n <= 19) return 'недель';
    if ($n1 === 1) return 'неделя';
    if ($n1 >= 2 && $n1 <= 4) return 'недели';
    return 'недель';
}

function _find_week_num($weeks, $opens_at) {
    if (!$opens_at) return 0;
    foreach ($weeks as $w) {
        if ($opens_at >= $w['date_from'] && $opens_at <= $w['date_to']) {
            return intval($w['week_number']);
        }
    }
    return 0;
}

/**
 * Парсит описание недели и возвращает список пар (category, round_number).
 * Поддерживает: "1-2 туры чемпионатов", "1 тур ЧМ", "9-10-11 туры чемпионатов".
 * Не распознаются "Квалификация", "1/8 ЕК", "Суперкубки", "ТРАНСФЕРНОЕ ОКНО" и т.п. —
 * туда round_number не извлекается, такие фрагменты возвращаются как unmatched.
 */
function _parse_week_description($desc) {
    $matches = array();
    $unmatched = array();

    $parts = preg_split('/\s*[|\n\r]+\s*/u', trim((string)$desc));
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') continue;

        // 1) Числовой формат "N туры <категория>" → привязка по round_number
        if (preg_match('/^(\d+(?:[-–]\d+)*)\s*тур[ыа]?\s+(.+)$/iu', $part, $m)) {
            $nums_str = $m[1];
            $tail = mb_strtolower(trim($m[2]), 'UTF-8');

            $cat = null;
            if (mb_strpos($tail, 'кубок лиги', 0, 'UTF-8') !== false) {
                $cat = 'Кубок лиги';
            } elseif (mb_strpos($tail, 'чемпионат', 0, 'UTF-8') !== false) {
                $cat = 'Чемпионат';
            } elseif (mb_strpos($tail, 'еврокуб', 0, 'UTF-8') !== false) {
                $cat = 'ЕК';
            } elseif (mb_strpos($tail, 'ек', 0, 'UTF-8') !== false) {
                $cat = 'ЕК';
            } elseif (mb_strpos($tail, 'чм', 0, 'UTF-8') !== false) {
                $cat = 'ЧМ';
            } elseif (mb_strpos($tail, 'кубок', 0, 'UTF-8') !== false) {
                $cat = 'Кубок';
            }

            if ($cat === null) {
                $unmatched[] = $part;
                continue;
            }

            $nums = preg_split('/[-–]/u', $nums_str);
            foreach ($nums as $n) {
                $n = intval($n);
                if ($n > 0) {
                    $matches[] = array('category' => $cat, 'round_number' => $n);
                }
            }
            continue;
        }

        // 2) Стадии плейоффа ЕК → привязка по type (оба матча стадии в одну неделю)
        $stage = function_exists('pm5_detect_ec_stage') ? pm5_detect_ec_stage($part) : null;
        if ($stage !== null) {
            $matches[] = array('category' => 'ЕК', 'stage_type' => $stage);
            continue;
        }

        // 3) Стадии плей-офф ЧМ (стыки/1-8/1-4/1-2/финал) → привязка по имени раунда
        $wc = function_exists('pm5_detect_wc_stage') ? pm5_detect_wc_stage($part) : null;
        if ($wc !== null) {
            $matches[] = array('category' => 'ЧМ', 'wc_stage' => $wc);
            continue;
        }

        // 4) Стадии Кубка лиги (квалы/1-4/1-2/финал) → привязка по имени раунда
        $lc = function_exists('pm5_detect_lc_stage') ? pm5_detect_lc_stage($part) : null;
        if ($lc !== null) {
            $matches[] = array('category' => 'Кубок лиги', 'lc_stage' => $lc);
            continue;
        }

        $unmatched[] = $part;
    }
    return array('matches' => $matches, 'unmatched' => $unmatched);
}

$auto_assign_log = array(); // (week_num, category, round_number, rows_updated)
$auto_assign_unmatched = array();

// ── POST-обработка ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'save_weeks') {
            $dates_from = isset($_POST['date_from'])    ? $_POST['date_from']    : array();
            $dates_to   = isset($_POST['date_to'])      ? $_POST['date_to']      : array();
            $descs      = isset($_POST['description'])  ? $_POST['description']  : array();

            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM season_weeks WHERE season_id = ?")->execute(array($season_id));

            $ins = $pdo->prepare("
                INSERT INTO season_weeks (season_id, week_number, date_from, date_to, description, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $week_num = 0;
            for ($i = 0; $i < count($dates_from); $i++) {
                $df   = trim($dates_from[$i]);
                $dt   = trim($dates_to[$i]);
                $desc = trim(isset($descs[$i]) ? $descs[$i] : '');
                if ($df && $dt) {
                    $week_num++;
                    $ins->execute(array($season_id, $week_num, $df, $dt, $desc));
                }
            }
            $pdo->commit();
            $message = 'Расписание сохранено (' . $week_num . ' ' . _weeks_word($week_num) . ').';

        } elseif ($action === 'save_assignments' && $opens_at_exists) {
            $round_weeks = isset($_POST['round_week']) ? $_POST['round_week'] : array();

            // Загружаем недели для подстановки дат
            $wks_stmt = $pdo->prepare("SELECT week_number, date_from, date_to FROM season_weeks WHERE season_id = ? ORDER BY week_number");
            $wks_stmt->execute(array($season_id));
            $week_lookup = array();
            foreach ($wks_stmt->fetchAll() as $w) {
                $week_lookup[intval($w['week_number'])] = $w;
            }

            $upd = $pdo->prepare("UPDATE competition_rounds SET opens_at = ?, deadline = ? WHERE id = ?");
            foreach ($round_weeks as $round_id => $week_num) {
                $round_id = intval($round_id);
                $week_num = intval($week_num);
                if ($week_num > 0 && isset($week_lookup[$week_num])) {
                    $w = $week_lookup[$week_num];
                    $upd->execute(array($w['date_from'], $w['date_to'] . ' 23:59:59', $round_id));
                } else {
                    $upd->execute(array(null, null, $round_id));
                }
            }
            $message = 'Привязка туров к неделям сохранена.';

        } elseif ($action === 'auto_assign_rounds' && $opens_at_exists) {
            // Авто-привязка туров к неделям по описаниям
            $wks_stmt = $pdo->prepare("
                SELECT week_number, date_from, date_to, description
                FROM season_weeks WHERE season_id = ? ORDER BY week_number
            ");
            $wks_stmt->execute(array($season_id));
            $all_weeks_rows = $wks_stmt->fetchAll();

            $upd_auto = $pdo->prepare("
                UPDATE competition_rounds cr
                JOIN competitions c ON c.id = cr.competition_id
                SET cr.opens_at = ?, cr.deadline = ?
                WHERE c.season_id = ? AND c.category = ? AND cr.round_number = ?
            ");
            // Стадии плейоффа ЕК: оба тура-leg одного type → в одну неделю.
            $upd_auto_type = $pdo->prepare("
                UPDATE competition_rounds cr
                JOIN competitions c ON c.id = cr.competition_id
                SET cr.opens_at = ?, cr.deadline = ?
                WHERE c.season_id = ? AND c.category = ? AND cr.type = ?
            ");
            // Стадии плей-офф ЧМ: тип не различает стадии → привязка по имени раунда.
            $upd_auto_name = $pdo->prepare("
                UPDATE competition_rounds cr
                JOIN competitions c ON c.id = cr.competition_id
                SET cr.opens_at = ?, cr.deadline = ?
                WHERE c.season_id = ? AND c.category = ? AND cr.name = ?
            ");
            $stage_labels = array(
                'ec_playoff' => 'Плей-офф',
                'ec_qf'      => '1/4 финала',
                'ec_sf'      => '1/2 финала',
                'ec_final'   => 'Финал',
            );

            $assigned_total = 0;
            $champ_ref = array(); // reference-карта: round_number → даты недели (для чемпионатов)
            $pdo->beginTransaction();
            foreach ($all_weeks_rows as $w) {
                $parsed = _parse_week_description($w['description']);
                foreach ($parsed['unmatched'] as $u) {
                    $auto_assign_unmatched[] = array(
                        'week' => intval($w['week_number']),
                        'text' => $u,
                    );
                }
                foreach ($parsed['matches'] as $a) {
                    if (isset($a['stage_type'])) {
                        $upd_auto_type->execute(array(
                            $w['date_from'],
                            $w['date_to'] . ' 23:59:59',
                            $season_id,
                            $a['category'],
                            $a['stage_type'],
                        ));
                        $rows = $upd_auto_type->rowCount();
                        $label = isset($stage_labels[$a['stage_type']]) ? $stage_labels[$a['stage_type']] : $a['stage_type'];
                    } elseif (isset($a['wc_stage'])) {
                        $rn = function_exists('pm5_wc_stage_round_name') ? pm5_wc_stage_round_name($a['wc_stage']) : null;
                        if ($rn === null) { continue; }
                        $upd_auto_name->execute(array(
                            $w['date_from'],
                            $w['date_to'] . ' 23:59:59',
                            $season_id,
                            $a['category'],
                            $rn,
                        ));
                        $rows = $upd_auto_name->rowCount();
                        $label = $rn;
                    } elseif (isset($a['lc_stage'])) {
                        $rn = function_exists('pm5_lc_stage_round_name') ? pm5_lc_stage_round_name($a['lc_stage']) : null;
                        if ($rn === null) { continue; }
                        $upd_auto_name->execute(array(
                            $w['date_from'],
                            $w['date_to'] . ' 23:59:59',
                            $season_id,
                            $a['category'],
                            $rn,
                        ));
                        $rows = $upd_auto_name->rowCount();
                        $label = $rn;
                    } elseif ($a['category'] === 'Чемпионат') {
                        // Чемпионаты обрабатываем отдельным круг-aware проходом
                        // после цикла: описание недель составлено под максимальный
                        // размер лиги, а в лигах с меньшим числом команд круг короче,
                        // и последний тур круга должен попадать в «оконную» неделю
                        // (конец круга), а не тащить туры следующего круга в неё.
                        $champ_ref[intval($a['round_number'])] = array(
                            'date_from' => $w['date_from'],
                            'date_to'   => $w['date_to'],
                        );
                        continue;
                    } else {
                        $upd_auto->execute(array(
                            $w['date_from'],
                            $w['date_to'] . ' 23:59:59',
                            $season_id,
                            $a['category'],
                            $a['round_number'],
                        ));
                        $rows = $upd_auto->rowCount();
                        $label = 'тур ' . intval($a['round_number']);
                    }
                    $assigned_total += $rows;
                    $auto_assign_log[] = array(
                        'week' => intval($w['week_number']),
                        'category' => $a['category'],
                        'label' => $label,
                        'rows' => $rows,
                    );
                }
            }

            // ── Круг-aware привязка туров чемпионатов ──────────────────────
            // $champ_ref[round_number] = неделя reference-лиги (макс. размер, под
            // который написано описание). Для каждой лиги пересчитываем неделю
            // тура по длине её круга: последний тур круга 1 и круга 2 обязан
            // попасть в «оконную» неделю (конец круга), иначе лига на 10 команд
            // получает в неделю 5 туры 9,10,11 вместо одного тура 9.
            if (!empty($champ_ref)) {
                $ref_max = 0;
                foreach (array_keys($champ_ref) as $rn) {
                    if ($rn > $ref_max) $ref_max = $rn;
                }
                $L_ref = (int) floor($ref_max / 2); // длина круга reference-лиги (двойной круг)

                $champ_stmt = $pdo->prepare("
                    SELECT c.id, c.name, COALESCE(c.rounds_count, 2) AS rounds_count,
                           COUNT(cr.id) AS rcount
                    FROM competitions c
                    JOIN competition_rounds cr ON cr.competition_id = c.id
                    WHERE c.season_id = ? AND c.category = 'Чемпионат'
                    GROUP BY c.id, c.name, c.rounds_count
                ");
                $champ_stmt->execute(array($season_id));
                $champ_comps = $champ_stmt->fetchAll();

                $upd_champ = $pdo->prepare("
                    UPDATE competition_rounds SET opens_at = ?, deadline = ?
                    WHERE competition_id = ? AND round_number = ?
                ");

                foreach ($champ_comps as $cc) {
                    $R  = intval($cc['rcount']);
                    $rc = intval($cc['rounds_count']);
                    // Длина круга: двойной круг → R/2, иначе весь турнир = один круг.
                    $L  = ($rc === 2) ? (int) floor($R / 2) : $R;
                    if ($L <= 0) { continue; }

                    for ($r = 1; $r <= $R; $r++) {
                        // Какому reference-туру (и его неделе) соответствует тур $r лиги.
                        if ($rc === 2 && $L_ref > 0) {
                            if ($r <= $L) {
                                // Круг 1: последний тур → оконная неделя reference (L_ref).
                                $ref = ($r < $L) ? $r : $L_ref;
                            } else {
                                // Круг 2: сдвиг на разницу длин кругов; последний → 2*L_ref.
                                $q   = $r - $L;
                                $ref = ($q < $L) ? ($L_ref + $q) : (2 * $L_ref);
                            }
                        } else {
                            $ref = $r; // одинарный круг или нет reference — прямое соответствие
                        }

                        if (isset($champ_ref[$ref])) {
                            $wk = $champ_ref[$ref];
                            $upd_champ->execute(array(
                                $wk['date_from'],
                                $wk['date_to'] . ' 23:59:59',
                                intval($cc['id']),
                                $r,
                            ));
                            $assigned_total += $upd_champ->rowCount();
                        } else {
                            // Нет соответствующей недели — снимаем привязку тура.
                            $upd_champ->execute(array(null, null, intval($cc['id']), $r));
                        }
                    }

                    $auto_assign_log[] = array(
                        'week'     => 0,
                        'category' => 'Чемпионат',
                        'label'    => $cc['name'] . ' (круг ' . $L . ' ' . ($L === 1 ? 'тур' : 'туров') . ')',
                        'rows'     => $R,
                    );
                }
            }

            $pdo->commit();

            $message = 'Авто-привязка завершена. Обновлено туров: ' . $assigned_total
                     . ($auto_assign_unmatched ? '. Не распознано фрагментов: ' . count($auto_assign_unmatched) : '');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

// ── Загрузка недель ───────────────────────────────────────────────────
$weeks = array();
try {
    $w_stmt = $pdo->prepare("SELECT * FROM season_weeks WHERE season_id = ? ORDER BY week_number ASC");
    $w_stmt->execute(array($season_id));
    $weeks = $w_stmt->fetchAll();
} catch (Exception $e) {
    $table_missing = true;
}

// Авто-генерация 10 недель если расписание ещё пустое
$weeks_prefilled = false;
if (!$table_missing && empty($weeks)) {
    $weeks_prefilled = true;
    $d = new DateTime($season['start_date']);
    for ($i = 0; $i < 10; $i++) {
        $from = $d->format('Y-m-d');
        $d->modify('+6 days');
        $to = $d->format('Y-m-d');
        $d->modify('+1 day');
        $weeks[] = array(
            'id' => null, 'week_number' => $i + 1,
            'date_from' => $from, 'date_to' => $to, 'description' => '',
        );
    }
}

// ── Соревнования и туры для секции привязки ───────────────────────────
$season_comps = array();
$rounds_map   = array();
if (!$table_missing && $opens_at_exists && !$weeks_prefilled && !empty($weeks)) {
    try {
        $comp_stmt = $pdo->prepare("
            SELECT id, name, type, COALESCE(category,'') AS category FROM competitions
            WHERE season_id = ? ORDER BY FIELD(category,'Чемпионат','ЕК','ЧМ','Кубок лиги','Кубок','Суперкубок','Другое',''), name ASC
        ");
        $comp_stmt->execute(array($season_id));
        $season_comps = $comp_stmt->fetchAll();
    } catch (Exception $e) {
        $comp_stmt = $pdo->prepare("SELECT id, name, type, '' AS category FROM competitions WHERE season_id = ? ORDER BY name ASC");
        $comp_stmt->execute(array($season_id));
        $season_comps = $comp_stmt->fetchAll();
    }

    foreach ($season_comps as $comp) {
        $r_stmt = $pdo->prepare("
            SELECT id, round_number, name, opens_at, deadline
            FROM competition_rounds
            WHERE competition_id = ?
            ORDER BY round_number ASC
        ");
        $r_stmt->execute(array(intval($comp['id'])));
        $rounds_map[intval($comp['id'])] = $r_stmt->fetchAll();
    }
}

$created = isset($_GET['created']) && $_GET['created'] == '1';

// Тип соревнования → метка
$type_labels = array(
    'league'          => 'Лига',
    'cup'             => 'Кубок',
    'group_knockout'  => 'Группы+ПО',
    'european_cup'    => 'ЕК',
    'super_cup'       => 'Суперкубок',
    'custom'          => 'Кастом',
);

$schedule_subtitle = admin_h($season['name']) . ' · начало ' . admin_h($season['start_date']);
$_sub_end = '';
if (!empty($season['end_date'])) {
    $_sub_end = $season['end_date'];
} elseif (!empty($weeks)) {
    $_last = end($weeks);
    if (!empty($_last['date_to'])) $_sub_end = $_last['date_to'];
}
if ($_sub_end !== '') $schedule_subtitle .= ' · окончание ' . admin_h($_sub_end);
admin_page_start('Расписание сезона', $schedule_subtitle);
?>
<style>
.sched-wrap { overflow-x: auto; }
.sched-table { width: 100%; border-collapse: collapse; min-width: 700px; }
.sched-table th { color: #b7ccf5; font-size: 12px; text-transform: uppercase; letter-spacing:.04em; padding: 8px 6px; border-bottom: 1px solid rgba(124,182,255,.25); white-space: nowrap; }
.sched-table td { padding: 6px 4px; border-bottom: 1px solid rgba(124,182,255,.1); vertical-align: middle; }
.sched-table .td-num  { width: 42px; text-align: center; color: #7a96cc; font-size: 13px; font-weight: 700; }
.sched-table .td-date { width: 145px; }
.sched-table .td-del  { width: 36px; text-align: center; }
.sched-table input[type="date"] {
    width: 100%; padding: 7px 8px; border-radius: 8px;
    border: 1px solid rgba(124,182,255,.22);
    background: rgba(7,13,23,.9); color: #e8eefc; font-size: 13px;
}
.sched-table textarea {
    width: 100%; padding: 7px 8px; border-radius: 8px;
    border: 1px solid rgba(124,182,255,.22);
    background: rgba(7,13,23,.9); color: #e8eefc; font-size: 13px;
    resize: vertical; min-height: 46px; max-height: 120px;
    font-family: inherit; line-height: 1.45;
}
.sched-table input[type="date"]:focus,
.sched-table textarea:focus { outline: none; border-color: #75a8ff; box-shadow: 0 0 0 2px rgba(47,112,246,.25); }
.btn-del {
    background: none; border: 1px solid rgba(255,110,130,.3);
    border-radius: 7px; color: #ff8a96; cursor: pointer;
    width: 28px; height: 28px; font-size: 14px; line-height: 1;
    display: inline-flex; align-items: center; justify-content: center;
}
.btn-del:hover { background: rgba(180,40,50,.25); border-color: rgba(255,110,130,.6); }
.week-hint { color: #6a84b0; font-size: 12px; margin-top: 4px; }
.tag-bar { display: flex; flex-wrap: wrap; gap: 5px; }
.tag-group { margin-bottom: 8px; }
.tag-group-label { font-size: 11px; color: #6a84b0; text-transform: uppercase; letter-spacing:.06em; margin-bottom: 5px; }
.tag { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 12px; cursor: pointer;
       border: 1px solid rgba(124,182,255,.3); color: #a8c0f0; background: rgba(255,255,255,.03);
       user-select: none; transition: background .15s; white-space: nowrap; }
.tag:hover { background: rgba(47,112,246,.2); border-color: #75a8ff; }
.season-meta { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 4px; }
.season-meta span { font-size: 13px; color: #a8b9dd; }
.season-meta strong { color: #e8eefc; }
.sched-empty { text-align: center; padding: 30px; color: #6a84b0; }

/* Секция привязки туров */
.comp-block { margin-bottom: 20px; }
.comp-block h4 { margin: 0 0 8px; font-size: 15px; color: #c8deff; display: flex; align-items: center; gap: 8px; }
.type-badge { font-size: 11px; padding: 2px 8px; border-radius: 999px; background: rgba(47,112,246,.2); border: 1px solid rgba(114,170,255,.3); color: #9fc2ff; }
.assign-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.assign-table th { color: #8099c0; font-size: 11px; text-transform: uppercase; letter-spacing:.04em; padding: 6px 8px; border-bottom: 1px solid rgba(124,182,255,.2); }
.assign-table td { padding: 5px 8px; border-bottom: 1px solid rgba(124,182,255,.08); vertical-align: middle; }
.assign-table select {
    padding: 5px 8px; border-radius: 7px; font-size: 13px;
    border: 1px solid rgba(124,182,255,.25);
    background: rgba(7,13,23,.9); color: #e8eefc; width: 100%;
}
.assign-table select:focus { outline: none; border-color: #75a8ff; }
.week-cur { font-size: 12px; color: #6a9fd8; }
.no-assign { font-size: 12px; color: #4a6080; }
.assign-table .td-rnum { width: 44px; text-align: center; color: #5a78a0; font-weight: 700; }
.assign-table .td-rname { min-width: 140px; }
.assign-table .td-cur { width: 180px; }
.assign-table .td-sel { width: 220px; }
.section-toggle { cursor: pointer; user-select: none; display: flex; align-items: center; gap: 8px; }
.section-toggle::after { content: '▾'; font-size: 14px; color: #6a84b0; transition: transform .2s; }
.section-toggle.collapsed::after { transform: rotate(-90deg); }
</style>

<?php if ($created): ?>
<div class="notice notice-success">Сезон «<?php echo admin_h($season['name']); ?>» создан. Заполните расписание по неделям, затем привяжите туры к неделям.</div>
<?php endif; ?>
<?php if ($message): ?><div class="notice notice-success"><?php echo admin_h($message); ?></div><?php endif; ?>
<?php if ($error):   ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

<?php if ($table_missing): ?>
<section class="panel">
    <div class="notice notice-error">
        Таблица <code>season_weeks</code> не найдена. Выполните миграцию:<br>
        <code>sql/season_weeks.sql</code>
    </div>
</section>
<?php else: ?>

<!-- ─── Мета-информация ─── -->
<section class="panel">
    <div class="season-meta">
        <?php
            // Дата окончания сезона = date_to последней недели (если расписание заполнено).
            // Если сезон уже завершён — берём seasons.end_date.
            $season_end_date = '';
            if (!empty($season['end_date'])) {
                $season_end_date = $season['end_date'];
            } elseif (!empty($weeks)) {
                $last_week = end($weeks);
                if (!empty($last_week['date_to'])) {
                    $season_end_date = $last_week['date_to'];
                }
            }
        ?>
        <span>Сезон: <strong><?php echo admin_h($season['name']); ?></strong></span>
        <span>Начало: <strong><?php echo admin_h($season['start_date']); ?></strong></span>
        <span>Окончание: <strong><?php echo $season_end_date !== '' ? admin_h($season_end_date) : '—'; ?></strong></span>
        <span>Статус: <strong><?php echo admin_h($season['status']); ?></strong></span>
        <span>Недель: <strong id="weeks-count"><?php echo count($weeks); ?></strong></span>
    </div>
    <div class="muted" style="font-size:13px; margin-top:6px;">
        <?php if ($weeks_prefilled): ?>
            Даты рассчитаны автоматически (10 недель × 7 дней). Заполните описания и нажмите «Сохранить расписание».
        <?php else: ?>
            Шаг 1 — настройте недели. Шаг 2 — привяжите туры соревнований к неделям, чтобы управлять доступом тренеров.
        <?php endif; ?>
    </div>
</section>

<!-- ─── Быстрые теги ─── -->
<section class="panel">
    <?php
    $tag_groups = array(
        'Чемпионат' => array(
            '1-2 туры чемпионатов', '3-4 туры чемпионатов', '5-6 туры чемпионатов',
            '7-8 туры чемпионатов', '9-10-11 туры чемпионатов', '12-13 туры чемпионатов',
            '14-15 туры чемпионатов', '16-17 туры чемпионатов', '18-19 туры чемпионатов',
            '20-21-22 туры чемпионатов',
        ),
        'ЕК' => array(
            '1-2 туры ЕК', '3-4 туры ЕК', '5-6 туры ЕК', '7-8 туры ЕК', '9-10 туры ЕК',
            'Плей-офф ЕК', '1/4 ЕК', '1/2 ЕК', 'Финал ЕК',
        ),
        'Кубок лиги' => array(
            'Суперкубки лиг', 'Квалификация кубка лиги',
            '1/4 Кубка лиги', '1/2 Кубка лиги', 'Финал Кубка лиги',
        ),
        'ЧМ' => array(
            '1-2 тур ЧМ', '3-4 тур ЧМ', '5-6 тур ЧМ', '7-8 тур ЧМ', '9-10 тур ЧМ',
            'Стыки ЧМ', '1/8 ЧМ', '1/4 ЧМ', '1/2 ЧМ', 'Финал ЧМ',
        ),
        'Спец. события' => array(
            'ТРАНСФЕРНОЕ ОКНО', 'ДРАФТЫ', 'ПРОКАЧКИ', 'ОБНОВЫ', 'Итоги сезона',
        ),
    );
    foreach ($tag_groups as $group_name => $tags):
    ?>
    <div class="tag-group">
        <div class="tag-group-label"><?php echo admin_h($group_name); ?></div>
        <div class="tag-bar">
            <?php foreach ($tags as $tag): ?>
            <span class="tag" onclick="insertTag(this)"><?php echo admin_h($tag); ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
    <div class="week-hint">Кликните на тег — он вставится в последнее активное поле описания</div>
</section>

<!-- ─── Недели ─── -->
<form method="post" id="sched-form">
    <input type="hidden" name="action" value="save_weeks">
    <section class="panel">
        <h3>Шаг 1. Игровые недели</h3>
        <div class="sched-wrap">
            <table class="sched-table">
                <thead>
                    <tr>
                        <th class="td-num">#</th>
                        <th class="td-date">Начало недели</th>
                        <th class="td-date">Конец недели</th>
                        <th>Содержание</th>
                        <th class="td-del"></th>
                    </tr>
                </thead>
                <tbody id="weeks-body">
                    <?php if (empty($weeks)): ?>
                    <tr id="empty-row">
                        <td colspan="5" class="sched-empty">Недель нет. Нажмите «+ Добавить неделю».</td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($weeks as $i => $w): ?>
                    <tr class="week-row">
                        <td class="td-num week-num"><?php echo $i + 1; ?></td>
                        <td class="td-date"><input type="date" name="date_from[]" value="<?php echo admin_h($w['date_from']); ?>" required></td>
                        <td class="td-date"><input type="date" name="date_to[]"   value="<?php echo admin_h($w['date_to']);   ?>" required></td>
                        <td><textarea name="description[]" rows="2" placeholder="1-2 туры чемпионата | ЕК | Кубок"><?php echo admin_h($w['description']); ?></textarea></td>
                        <td class="td-del"><button type="button" class="btn-del" title="Удалить неделю" onclick="delRow(this)">✕</button></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="actions">
            <button type="button" class="btn" id="btn-add">+ Добавить неделю</button>
            <button type="submit" class="btn btn-primary">Сохранить расписание</button>
            <a class="btn" href="seasons.php">← Назад к сезонам</a>
        </div>
    </section>
</form>

<!-- ─── Привязка туров к неделям ─── -->
<?php if (!$opens_at_exists): ?>
<section class="panel">
    <div class="notice notice-error">
        Колонка <code>opens_at</code> не найдена. Выполните миграцию:<br>
        <code>sql/alter_rounds_opens_at.sql</code>
    </div>
</section>
<?php elseif ($weeks_prefilled): ?>
<section class="panel">
    <div class="muted">Сначала сохраните расписание недель, затем здесь появится привязка туров.</div>
</section>
<?php elseif (empty($season_comps)): ?>
<section class="panel">
    <h3>Шаг 2. Привязка туров к неделям</h3>
    <div class="muted">В этом сезоне пока нет соревнований. <a href="competition_create.php">Создать соревнование →</a></div>
</section>
<?php else: ?>
<section class="panel">
    <h3 class="section-toggle" id="assign-toggle" onclick="toggleAssign()">Шаг 2. Привязка туров к неделям</h3>
    <div id="assign-body">
        <div class="muted" style="font-size:13px; margin-bottom:14px;">
            Выберите неделю для каждого тура. Тренеры не смогут оформлять матчи из будущих недель.
            По истечении недели туры закрываются автоматически (cron).
        </div>

        <form method="post" style="margin-bottom:14px;"
              onsubmit="return confirm('Автоматически привязать туры к неделям по описаниям? Текущие привязки соревнований по категориям (Чемпионат, ЕК, ЧМ, Кубок, Кубок лиги) будут перезаписаны.');">
            <input type="hidden" name="action" value="auto_assign_rounds">
            <button type="submit" class="btn btn-primary">
                ⚡ Авто-привязка по описаниям недель
            </button>
            <span class="muted" style="font-size:12px; margin-left:10px;">
                Распознаёт «N тур …», «N-M туры …», «N-M-K туры …» с категориями
                «чемпионат», «ЕК», «ЧМ», «Кубок», «Кубок лиги»,
                а также стадии плей-офф: «Плей-офф/1-4/1-2/Финал ЕК» и «Стыки/1-8/1-4/1-2/Финал ЧМ»
            </span>
        </form>

        <?php if (!empty($auto_assign_log) || !empty($auto_assign_unmatched)): ?>
        <div class="notice" style="margin-bottom:14px; background:rgba(47,112,246,.08); border:1px solid rgba(124,182,255,.25);">
            <?php if (!empty($auto_assign_log)): ?>
            <div style="font-size:13px; margin-bottom:6px;"><strong>Результаты привязки:</strong></div>
            <ul style="font-size:12px; color:#a8c0f0; margin:0 0 8px 16px; line-height:1.6;">
                <?php foreach ($auto_assign_log as $L): ?>
                <li>
                    Неделя <strong><?php echo intval($L['week']); ?></strong>:
                    <?php echo admin_h($L['category']); ?> · <?php echo admin_h($L['label']); ?>
                    → обновлено: <strong style="color:<?php echo $L['rows'] > 0 ? '#9cff7a' : '#ff8a96'; ?>;"><?php echo intval($L['rows']); ?></strong>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if (!empty($auto_assign_unmatched)): ?>
            <div style="font-size:13px; margin:8px 0 6px;"><strong>Не распознано (нужно привязать вручную):</strong></div>
            <ul style="font-size:12px; color:#ffb88a; margin:0 0 0 16px; line-height:1.6;">
                <?php foreach ($auto_assign_unmatched as $U): ?>
                <li>Неделя <strong><?php echo intval($U['week']); ?></strong>: «<?php echo admin_h($U['text']); ?>»</li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="action" value="save_assignments">

            <?php
            // Строим опции недель
            $week_opts = array();
            foreach ($weeks as $w) {
                $from_fmt = date('d.m', strtotime($w['date_from']));
                $to_fmt   = date('d.m', strtotime($w['date_to']));
                $week_opts[intval($w['week_number'])] = 'Нед. ' . $w['week_number'] . ' · ' . $from_fmt . ' – ' . $to_fmt;
            }
            ?>

            <?php foreach ($season_comps as $comp): ?>
            <?php
            $cid = intval($comp['id']);
            $comp_rounds = isset($rounds_map[$cid]) ? $rounds_map[$cid] : array();
            ?>
            <div class="comp-block">
                <h4>
                    <?php echo admin_h($comp['name']); ?>
                    <?php if ($comp['category'] !== ''): ?>
                    <span class="type-badge"><?php echo admin_h($comp['category']); ?></span>
                    <?php else: ?>
                    <span class="type-badge" style="opacity:.5;"><?php echo admin_h(isset($type_labels[$comp['type']]) ? $type_labels[$comp['type']] : $comp['type']); ?></span>
                    <?php endif; ?>
                </h4>
                <?php if (empty($comp_rounds)): ?>
                <div class="muted" style="font-size:12px; padding:8px 0;">
                    Туры ещё не сгенерированы. Перейдите в <a href="competition_edit.php?id=<?php echo $cid; ?>">соревнование</a> и сгенерируйте расписание.
                </div>
                <?php else: ?>
                <table class="assign-table">
                    <thead>
                        <tr>
                            <th class="td-rnum">#</th>
                            <th class="td-rname">Тур</th>
                            <th class="td-cur">Текущая привязка</th>
                            <th class="td-sel">Назначить на неделю</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($comp_rounds as $round): ?>
                        <?php
                        $cur_week = _find_week_num($weeks, $round['opens_at']);
                        ?>
                        <tr>
                            <td class="td-rnum"><?php echo intval($round['round_number']); ?></td>
                            <td class="td-rname"><?php echo admin_h($round['name']); ?></td>
                            <td class="td-cur">
                                <?php if ($cur_week > 0 && isset($week_opts[$cur_week])): ?>
                                    <span class="week-cur"><?php echo admin_h($week_opts[$cur_week]); ?></span>
                                <?php else: ?>
                                    <span class="no-assign">не назначен</span>
                                <?php endif; ?>
                            </td>
                            <td class="td-sel">
                                <select name="round_week[<?php echo intval($round['id']); ?>]">
                                    <option value="0">— без привязки —</option>
                                    <?php foreach ($week_opts as $wn => $wlabel): ?>
                                    <option value="<?php echo $wn; ?>" <?php echo $cur_week === $wn ? 'selected' : ''; ?>>
                                        <?php echo admin_h($wlabel); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div class="actions">
                <button type="submit" class="btn btn-primary">Сохранить привязку туров</button>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<script>
var seasonStart = <?php echo json_encode($season['start_date']); ?>;
var lastFocused = null;

document.addEventListener('focusin', function(e) {
    if (e.target.tagName === 'TEXTAREA') lastFocused = e.target;
});

function insertTag(el) {
    var text = el.textContent;
    if (!lastFocused) {
        var areas = document.querySelectorAll('#weeks-body textarea');
        if (areas.length) lastFocused = areas[areas.length - 1];
    }
    if (!lastFocused) return;
    var ta = lastFocused;
    var val = ta.value;
    var pos = ta.selectionStart;
    var sep = (val.length > 0 && pos > 0 && val[pos-1] !== ' ' && val[pos-1] !== '|') ? ' | ' : '';
    ta.value = val.slice(0, pos) + sep + text + val.slice(pos);
    ta.focus();
    var np = pos + sep.length + text.length;
    ta.setSelectionRange(np, np);
}

function delRow(btn) {
    btn.closest('tr').remove();
    renumber();
    var remaining = document.querySelectorAll('#weeks-body .week-row').length;
    if (!remaining) {
        var empty = document.createElement('tr');
        empty.id = 'empty-row';
        empty.innerHTML = '<td colspan="5" class="sched-empty">Недель нет. Нажмите «+ Добавить неделю».</td>';
        document.getElementById('weeks-body').appendChild(empty);
    }
    document.getElementById('weeks-count').textContent = remaining;
}

function renumber() {
    document.querySelectorAll('#weeks-body .week-num').forEach(function(td, i) {
        td.textContent = i + 1;
    });
}

function addDay(dateStr, days) {
    var d = new Date(dateStr + 'T00:00:00');
    d.setDate(d.getDate() + days);
    return d.toISOString().split('T')[0];
}

document.getElementById('btn-add').addEventListener('click', function() {
    var emptyRow = document.getElementById('empty-row');
    if (emptyRow) emptyRow.remove();

    var rows = document.querySelectorAll('#weeks-body .week-row');
    var nextFrom, nextTo;

    if (rows.length > 0) {
        var lastTo = rows[rows.length-1].querySelector('[name="date_to[]"]').value;
        nextFrom = lastTo ? addDay(lastTo, 1) : '';
        nextTo   = nextFrom ? addDay(nextFrom, 6) : '';
    } else {
        nextFrom = seasonStart;
        nextTo   = seasonStart ? addDay(seasonStart, 6) : '';
    }

    var num = rows.length + 1;
    var tr = document.createElement('tr');
    tr.className = 'week-row';
    tr.innerHTML =
        '<td class="td-num week-num">' + num + '</td>' +
        '<td class="td-date"><input type="date" name="date_from[]" value="' + (nextFrom||'') + '" required></td>' +
        '<td class="td-date"><input type="date" name="date_to[]"   value="' + (nextTo||'')   + '" required></td>' +
        '<td><textarea name="description[]" rows="2" placeholder="1-2 туры чемпионата | ЕК | Кубок"></textarea></td>' +
        '<td class="td-del"><button type="button" class="btn-del" title="Удалить неделю" onclick="delRow(this)">✕</button></td>';
    document.getElementById('weeks-body').appendChild(tr);
    tr.querySelector('textarea').focus();
    lastFocused = tr.querySelector('textarea');
    document.getElementById('weeks-count').textContent = num;
});

function toggleAssign() {
    var toggle = document.getElementById('assign-toggle');
    var body   = document.getElementById('assign-body');
    var hidden = body.style.display === 'none';
    body.style.display = hidden ? '' : 'none';
    toggle.classList.toggle('collapsed', !hidden);
}
</script>

<?php endif; ?>

<?php admin_page_end(); ?>
