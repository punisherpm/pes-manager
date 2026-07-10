<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';

require_once 'includes/db_old.php';
require_once 'includes/money_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/time_helpers.php';
require_once 'includes/check_transfer_window.php';

if (!isset($_SESSION['user'])) {
    echo '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>Ошибка</title></head><body>Доступ запрещён.</body></html>';
    exit;
}

$user    = $_SESSION['user'];
$user_id = intval($user['id']);
$club_id = intval($user['club_id']);

if ($club_id <= 0) {
    pm5_error_page('У вас нет клуба.', 'home.php');
}

// Ищем последнее ТО, у которого end_time уже прошёл
$window_res = mysql_query("
    SELECT id, name, end_time
    FROM transfer_windows
    WHERE end_time IS NOT NULL AND end_time <= NOW()
    ORDER BY end_time DESC
    LIMIT 1
", $db);

$window = null;
if ($window_res && mysql_num_rows($window_res) > 0) {
    $window = mysql_fetch_assoc($window_res);
}

$error   = '';
$success = '';

// Вычисляем временные метки для дедлайна (нужны и в логике, и в шаблоне)
$end_ts           = $window ? strtotime($window['end_time']) : 0;
$last_day_2359_ts = $end_ts ? strtotime(date('Y-m-d', $end_ts) . ' 23:59:59') : 0;
$deadline         = $last_day_2359_ts ? $last_day_2359_ts + 3 * 86400 : 0;
$now_ts           = time();

// Пока ТО «живёт» (аренды/обмены до 23:59) — смена зарплат ещё закрыта
if (pm5_get_current_window()) {
    $error = 'Период смены зарплат откроется в 23:59 — после окончательного закрытия ТО.';
} elseif (!$window) {
    $error = 'Нет закрытых трансферных окон.';
} elseif ($now_ts > $deadline) {
    $error = 'Период смены зарплат завершён. Он действовал 3 дня после закрытия ТО «' . htmlspecialchars($window['name']) . '» (до ' . pm5_format_dt($deadline, 'd.m.Y H:i', true) . ').';
}

$window_id   = $window ? intval($window['id']) : 0;
$window_name = $window ? $window['name'] : '';

// Определяем тип ТО: большое (целое: 1.0, 2.0) или малое (дробное: 1.5, 2.5)
$max_slots = 0;
if ($window && !$error) {
    $name_num = floatval($window_name);
    // Малое ТО — дробная часть != 0 (1.5, 2.5, 3.5...)
    if (fmod($name_num, 1.0) != 0) {
        $max_slots = 3;
    } else {
        $max_slots = 5;
    }
}

// Считаем уже использованные слоты
$used_slots      = 0;
$changed_ids     = array();
$changed_players = array(); // player_id => ['old_salary' => int, 'is_arrival' => int]
if ($window_id > 0) {
    // Слоты привязаны к клубу. GROUP BY player_id исключает двойной счёт,
    // если несколько пользователей клуба (тренер + админ) писали в одну запись.
    // MIN(changed_at) гарантирует что old_salary = оригинальная зарплата до первой правки.
    $slots_res = mysql_query("
        SELECT scs.player_id, scs.is_arrival, scs.old_salary
        FROM salary_change_slots scs
        JOIN users u ON u.id = scs.user_id
        INNER JOIN (
            SELECT sc2.player_id, MIN(sc2.changed_at) AS first_change
            FROM salary_change_slots sc2
            JOIN users u2 ON u2.id = sc2.user_id
            WHERE u2.club_id = $club_id AND sc2.transfer_window_id = $window_id
            GROUP BY sc2.player_id
        ) AS first ON first.player_id = scs.player_id AND first.first_change = scs.changed_at
        WHERE u.club_id = $club_id AND scs.transfer_window_id = $window_id
        GROUP BY scs.player_id
    ", $db);
    if ($slots_res) {
        while ($sr = mysql_fetch_assoc($slots_res)) {
            $sp = intval($sr['player_id']);
            $changed_ids[] = $sp;
            $changed_players[$sp] = array(
                'old_salary' => intval($sr['old_salary']),
                'is_arrival' => intval($sr['is_arrival']),
            );
            if (intval($sr['is_arrival']) === 0) {
                $used_slots++;
            }
        }
    }
}

$remaining = $max_slots - $used_slots;

// ID арендованных игроков этого клуба — менять им зарплату запрещено.
$loaned_player_ids = array();
$loan_ids_res = mysql_query("
    SELECT player_id FROM transfer_loans
    WHERE borrower_club_id = $club_id AND status = 'active'
", $db);
if ($loan_ids_res) {
    while ($lr = mysql_fetch_assoc($loan_ids_res)) {
        $loaned_player_ids[] = intval($lr['player_id']);
    }
}

// Игроки, защищённые от выкупа в этом ТО: продавец перебил собственный лот.
// cron_close_expired_lots.php не меняет players.salary при защите — текущая зарплата = до-выкупная.
// Новая зарплата не должна быть ниже до-выкупной.
$protected_player_ids = array();
if ($window_id > 0) {
    $prot_q = mysql_query("
        SELECT tl.player_id
        FROM transfer_listings tl
        JOIN users us ON us.id = tl.seller_id
        WHERE tl.is_buyout = 1
          AND tl.active = 0
          AND tl.transfer_window_id = $window_id
          AND us.club_id = $club_id
          AND tl.current_bidder_id = tl.seller_id
    ", $db);
    if ($prot_q) {
        while ($prow2 = mysql_fetch_assoc($prot_q)) {
            $protected_player_ids[] = intval($prow2['player_id']);
        }
    }
}

// POST: отмена изменения зарплаты (восстановление оригинальной, освобождение слота)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['undo_player_id']) && !$error) {
    $pid = intval($_POST['undo_player_id']);
    if (in_array($pid, $loaned_player_ids)) {
        $error = 'Нельзя изменять арендованного игрока.';
    } elseif (!isset($changed_players[$pid])) {
        $error = 'Изменение для этого игрока не найдено.';
    } else {
        $slot    = $changed_players[$pid];
        $old_sal = $slot['old_salary'];
        $is_arr  = intval($slot['is_arrival']);
        $check   = mysql_query("SELECT id, salary FROM players WHERE id = $pid AND club_id = $club_id LIMIT 1", $db);
        if (!$check || mysql_num_rows($check) === 0) {
            $error = 'Игрок не найден в вашем клубе.';
        } else {
            $prow    = mysql_fetch_assoc($check);
            $cur_sal = intval($prow['salary']);
            // Для «новичков» снова ставим флаг needs_salary_update при откате
            $needs_upd = $is_arr ? ', needs_salary_update = 1' : '';
            $ok = mysql_query("UPDATE players SET salary = $old_sal $needs_upd WHERE id = $pid AND club_id = $club_id", $db);
            if ($ok) {
                mysql_query("DELETE scs FROM salary_change_slots scs JOIN users u ON u.id = scs.user_id WHERE u.club_id = $club_id AND scs.player_id = $pid AND scs.transfer_window_id = $window_id", $db);
                mysql_query("INSERT INTO salary_history (player_id, old_salary, new_salary, changed_by, changed_at) VALUES ($pid, $cur_sal, $old_sal, $user_id, NOW())", $db);
                $success = 'Изменение зарплаты отменено, восстановлена прежняя зарплата.';
                unset($changed_players[$pid]);
                $changed_ids = array_values(array_diff($changed_ids, array($pid)));
                if ($is_arr === 0) { $used_slots--; $remaining++; }
            } else {
                $error = 'Ошибка при откате: ' . mysql_error($db);
            }
        }
    }
}

// POST: сохранение зарплаты
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player_id'], $_POST['new_salary']) && !$error) {
    $pid = intval($_POST['player_id']);
    $new_salary = pm5_parse_million_input_precise($_POST['new_salary']);

    // Пришёл ли игрок в это ТО: куплен (аукцион/выкуп/драфт) ИЛИ получен по обмену.
    // Таким зарплату менять можно, но это НЕ расходует слоты.
    $is_arrival = false;
    $bought_res = mysql_query("
        SELECT tl.id FROM transfer_listings tl
        JOIN users ub ON ub.id = tl.current_bidder_id
        WHERE tl.player_id = $pid
          AND tl.active = 0
          AND tl.current_bidder_id IS NOT NULL
          AND ub.club_id = $club_id
          AND tl.transfer_window_id = $window_id
        LIMIT 1
    ", $db);
    if ($bought_res && mysql_num_rows($bought_res) > 0) {
        $is_arrival = true;
    } else {
        $w_res = mysql_query("SELECT start_time, end_time FROM transfer_windows WHERE id = $window_id LIMIT 1", $db);
        if ($w_res && mysql_num_rows($w_res) > 0) {
            $w_row = mysql_fetch_assoc($w_res);
            $ws = mysql_real_escape_string($w_row['start_time'], $db);
            $we = mysql_real_escape_string($w_row['end_time'], $db);
            $exchanged_res = mysql_query("
                SELECT te.id FROM transfer_exchanges te
                WHERE te.status = 'approved'
                  AND COALESCE(te.confirmed_at, te.created_at) BETWEEN '$ws' AND '$we'
                  AND (
                    (te.club_from_id = $club_id AND (
                        te.players_to LIKE '%,$pid,%' OR te.players_to LIKE '$pid,%'
                        OR te.players_to LIKE '%,$pid' OR te.players_to = '$pid'
                    ))
                    OR
                    (te.club_to_id = $club_id AND (
                        te.players_from LIKE '%,$pid,%' OR te.players_from LIKE '$pid,%'
                        OR te.players_from LIKE '%,$pid' OR te.players_from = '$pid'
                    ))
                  )
                LIMIT 1
            ", $db);
            if ($exchanged_res && mysql_num_rows($exchanged_res) > 0) {
                $is_arrival = true;
            }
        }
    }

    if (in_array($pid, $loaned_player_ids)) {
        $error = 'Нельзя менять зарплату арендованному игроку.';
    } elseif (!$is_arrival && !in_array($pid, $changed_ids) && $remaining <= 0) {
        // Повторная смена уже-изменённому игроку слот не тратит — блокируем только новых при нулевом остатке
        $error = 'Все слоты смены зарплат уже использованы.';
    } elseif ($new_salary < 500000 || $new_salary % 100000 !== 0) {
        $error = 'Некорректная зарплата. Минимум 0,5 млн, шаг 0,1 млн.';
    } else {
        // Проверяем что игрок принадлежит клубу
        $check = mysql_query("SELECT id, salary FROM players WHERE id = $pid AND club_id = $club_id LIMIT 1", $db);
        if (!$check || mysql_num_rows($check) === 0) {
            $error = 'Игрок не найден в вашем клубе.';
        } else {
            $prow = mysql_fetch_assoc($check);
            $old_salary = intval($prow['salary']);

            if ($old_salary === $new_salary) {
                $error = 'Новая зарплата совпадает с текущей.';
            } else {
                // Защита от выкупа: зарплата не может быть ниже до-выкупной
                if (in_array($pid, $protected_player_ids)) {
                    $pre_buyout_sal = in_array($pid, $changed_ids) ? $changed_players[$pid]['old_salary'] : $old_salary;
                    if ($new_salary < $pre_buyout_sal) {
                        $error = 'После защиты от выкупа зарплата не может быть ниже ' . pm5_format_millions_precise($pre_buyout_sal) . ' млн.';
                    }
                }
            }
            if (!$error && $old_salary !== $new_salary) {
                $ok = mysql_query("UPDATE players SET salary = $new_salary, needs_salary_update = 0 WHERE id = $pid AND club_id = $club_id", $db);
                if ($ok) {
                    if (in_array($pid, $changed_ids)) {
                        // Повторная смена: обновляем только new_salary, old_salary в слоте остаётся оригинальным
                        mysql_query("UPDATE salary_change_slots scs JOIN users u ON u.id = scs.user_id
                                     SET scs.new_salary = $new_salary, scs.changed_at = NOW()
                                     WHERE u.club_id = $club_id AND scs.player_id = $pid AND scs.transfer_window_id = $window_id", $db);
                    } else {
                        $is_arrival_sql = $is_arrival ? 1 : 0;
                        mysql_query("INSERT INTO salary_change_slots (user_id, player_id, transfer_window_id, old_salary, new_salary, changed_at, is_arrival)
                                     VALUES ($user_id, $pid, $window_id, $old_salary, $new_salary, NOW(), $is_arrival_sql)", $db);
                        $changed_ids[] = $pid;
                        $changed_players[$pid] = array('old_salary' => $old_salary, 'is_arrival' => $is_arrival ? 1 : 0);
                        if (!$is_arrival) { $used_slots++; $remaining--; }
                    }
                    mysql_query("INSERT INTO salary_history (player_id, old_salary, new_salary, changed_by, changed_at)
                                 VALUES ($pid, $old_salary, $new_salary, $user_id, NOW())", $db);
                    $success = 'Зарплата обновлена.';
                } else {
                    $error = 'Ошибка при обновлении: ' . mysql_error($db);
                }
            }
        }
    }
}

// Загружаем игроков клуба
$players = array();
if ($window_id > 0 && !$error || $success) {
    // ID игроков, купленных в это ТО (трансферы)
    $bought_ids = array();
    $b_res = mysql_query("
        SELECT tl.player_id FROM transfer_listings tl
        JOIN users ub ON ub.id = tl.current_bidder_id
        WHERE tl.active = 0
          AND tl.current_bidder_id IS NOT NULL
          AND ub.club_id = $club_id
          AND tl.transfer_window_id = $window_id
    ", $db);
    if ($b_res) {
        while ($br = mysql_fetch_assoc($b_res)) {
            $bought_ids[] = intval($br['player_id']);
        }
    }

    // ID игроков, полученных по обмену в это ТО
    $w_res2 = mysql_query("SELECT start_time, end_time FROM transfer_windows WHERE id = $window_id LIMIT 1", $db);
    if ($w_res2 && mysql_num_rows($w_res2) > 0) {
        $w_row2 = mysql_fetch_assoc($w_res2);
        $ws2 = mysql_real_escape_string($w_row2['start_time'], $db);
        $we2 = mysql_real_escape_string($w_row2['end_time'], $db);
        $ex_res = mysql_query("
            SELECT players_from, players_to, club_from_id, club_to_id
            FROM transfer_exchanges
            WHERE status = 'approved'
              AND COALESCE(confirmed_at, created_at) BETWEEN '$ws2' AND '$we2'
              AND (club_from_id = $club_id OR club_to_id = $club_id)
        ", $db);
        if ($ex_res) {
            while ($er = mysql_fetch_assoc($ex_res)) {
                // Игроки, которых клуб ПОЛУЧИЛ
                $received = '';
                if (intval($er['club_from_id']) === $club_id) {
                    $received = $er['players_to'];
                } else {
                    $received = $er['players_from'];
                }
                if ($received) {
                    foreach (explode(',', $received) as $rpid) {
                        $rpid = intval(trim($rpid));
                        if ($rpid > 0) $bought_ids[] = $rpid;
                    }
                }
            }
        }
    }

    $bought_ids = array_unique($bought_ids);

    // Показываем ВСЕХ игроков клуба, включая арендованных:
    // арендованному нельзя менять зарплату, но нужно показать кнопку «Отменить»
    // если его зарплата была изменена до того, как его отдали в аренду.
    $p_res = mysql_query("
        SELECT id, name, position, salary, age
        FROM players
        WHERE club_id = $club_id
        ORDER BY position, name
    ", $db);
    if ($p_res) {
        while ($pr = mysql_fetch_assoc($p_res)) {
            $pid = intval($pr['id']);
            $pr['is_bought']       = in_array($pid, $bought_ids);
            $pr['is_changed']      = in_array($pid, $changed_ids);
            $pr['is_loaned']       = in_array($pid, $loaned_player_ids);
            $pr['is_protected']    = in_array($pid, $protected_player_ids);
            $pr['slot_old_salary'] = isset($changed_players[$pid]) ? $changed_players[$pid]['old_salary'] : 0;
            $players[] = $pr;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Смена зарплат</title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
*{ box-sizing:border-box; }
body{
  margin:0; min-height:100vh;
  font-family:var(--font-display);
  font-size:105%; color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
    radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
    radial-gradient(820px 520px at 50% 92%, rgba(182,255,59,.06), transparent 62%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  padding:24px;
}
.container{
  max-width:860px; margin:0 auto; padding:22px;
  border-radius:18px;
  background:linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border:1px solid var(--stroke);
  backdrop-filter:blur(16px); -webkit-backdrop-filter:blur(16px);
  box-shadow:var(--shadow);
}
h1{ margin:0; font-size:18px; font-weight:800; letter-spacing:.3px; }
.sub{ margin:6px 0 0; color:rgba(143,163,199,.85); font-size:12.5px; }
.topbar{
  display:flex; align-items:flex-start; justify-content:space-between; gap:16px;
  padding:4px 2px 18px; border-bottom:1px solid rgba(22,32,51,.9);
}
.kpis{ display:flex; align-items:center; gap:10px; flex-wrap:wrap; justify-content:flex-end; }
.kpi{
  padding:10px 12px; border-radius:14px;
  background:rgba(5,10,18,.45); border:1px solid var(--stroke2); min-width:150px;
}
.kpi .label{ display:block; font-size:12px; color:rgba(143,163,199,.85); }
.kpi .value{ display:block; margin-top:2px; font-weight:800; font-size:15px; letter-spacing:.2px; }
.kpi .value b{ color:var(--lime); text-shadow:0 0 18px rgba(182,255,59,.18); }

.msg-error{
  margin:14px 0; padding:12px 14px; border-radius:12px;
  background:rgba(255,77,109,.1); border:1px solid rgba(255,77,109,.3);
  color:rgba(255,77,109,.95); font-size:13px; font-weight:600;
}
.msg-success{
  margin:14px 0; padding:12px 14px; border-radius:12px;
  background:rgba(182,255,59,.08); border:1px solid rgba(182,255,59,.25);
  color:rgba(182,255,59,.95); font-size:13px; font-weight:600;
}

.section{ margin-top:16px; border-radius:16px; background:rgba(5,10,18,.35); border:1px solid rgba(22,32,51,.9); padding:14px; }
.section-title{ margin:0 0 10px; font-size:13px; color:rgba(143,163,199,.9); font-weight:750; letter-spacing:.25px; }

.table-wrap{ overflow:auto; border-radius:14px; border:1px solid rgba(22,32,51,.9); background:rgba(7,10,15,.28); }
table{ width:100%; border-collapse:collapse; min-width:600px; }
th,td{ padding:12px 10px; text-align:center; font-size:13.5px; border-bottom:1px solid rgba(22,32,51,.75); }
th{ position:sticky; top:0; z-index:1; background:rgba(10,16,28,.92); color:rgba(143,163,199,.92); font-weight:800; letter-spacing:.2px; }
tr:hover td{ background:rgba(182,255,59,.03); }
td.name-cell{ text-align:left; }

a{ color:rgba(234,241,255,.92); text-decoration:none; border-bottom:1px solid rgba(182,255,59,0); transition:.15s ease; }
a:hover{ border-bottom-color:rgba(182,255,59,.45); }

.input{
  padding:8px 8px; border-radius:10px; border:1px solid var(--stroke);
  background:rgba(5,10,18,.55); color:var(--text); font-size:13px;
  outline:none; transition:.15s ease; width:90px; text-align:center;
}
.input:focus{ border-color:rgba(182,255,59,.6); box-shadow:0 0 0 3px rgba(182,255,59,.15); }

.btn{
  appearance:none; border:none; cursor:pointer; user-select:none;
  padding:8px 14px; border-radius:12px; font-weight:800; font-size:12px;
  letter-spacing:.2px; color:rgba(234,241,255,.95);
  background:rgba(5,10,18,.35); border:1px solid rgba(22,32,51,.9); transition:.15s ease;
}
.btn:hover{ transform:translateY(-1px); border-color:rgba(182,255,59,.28); box-shadow:0 0 0 3px rgba(182,255,59,.07); }
.btn-primary{ border:1px solid rgba(182,255,59,.40); background:linear-gradient(180deg, rgba(182,255,59,.22), rgba(182,255,59,.12)); }
.btn-primary:hover{ box-shadow:0 0 30px rgba(182,255,59,.14); }
.btn-undo{ border:1px solid rgba(255,100,100,.35); background:rgba(255,80,80,.1); color:rgba(255,120,120,.9); }
.btn-undo:hover{ border-color:rgba(255,100,100,.6); box-shadow:0 0 20px rgba(255,80,80,.12); }
.btn-icon{ width:36px; height:36px; padding:0; display:inline-flex; align-items:center; justify-content:center; font-size:15px; flex-shrink:0; }

.tag{
  display:inline-block; padding:3px 8px; border-radius:8px; font-size:11px; font-weight:700;
}
.tag-bought{ background:rgba(0,180,255,.12); border:1px solid rgba(0,180,255,.3); color:rgba(100,200,255,.9); }
.tag-done{ background:rgba(182,255,59,.1); border:1px solid rgba(182,255,59,.25); color:rgba(182,255,59,.9); }
.tag-protected{ background:rgba(250,204,21,.1); border:1px solid rgba(250,204,21,.3); color:rgba(250,204,21,.9); }

.row-disabled td{ opacity:.45; }
.hint{ margin-top:5px; font-size:10.5px; color:rgba(100,200,255,.85); white-space:nowrap; }
.hint-protect{ color:rgba(250,204,21,.9); }
.hint i{ margin-right:4px; }

@media(max-width:700px){
  .topbar{ flex-direction:column; }
  .kpis{ justify-content:flex-start; }
  .kpi{ min-width:unset; width:100%; }
}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="container">
  <div class="topbar">
    <div>
      <h1><i class="fas fa-money-bill-transfer" style="color:var(--lime);margin-right:6px;font-size:16px;"></i>Смена зарплат</h1>
      <?php if ($window): ?>
      <p class="sub">После ТО «<?php echo htmlspecialchars($window_name); ?>» &middot; до <?php echo htmlspecialchars(pm5_format_dt($deadline, 'd.m.Y H:i', true)); ?></p>
      <?php endif; ?>
    </div>
    <?php if ($window && !$error): ?>
    <div class="kpis">
      <div class="kpi">
        <span class="label">Тип ТО</span>
        <span class="value"><?php echo $max_slots === 5 ? 'Большое' : 'Малое'; ?></span>
      </div>
      <div class="kpi">
        <span class="label">Осталось слотов</span>
        <span class="value"><b><?php echo $remaining; ?></b> / <?php echo $max_slots; ?></span>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($error): ?>
    <div class="msg-error"><i class="fas fa-circle-exclamation" style="margin-right:6px;"></i><?php echo $error; ?></div>
  <?php endif; ?>
  <?php if ($success): ?>
    <div class="msg-success"><i class="fas fa-circle-check" style="margin-right:6px;"></i><?php echo $success; ?></div>
  <?php endif; ?>

  <?php if (!empty($players)): ?>
  <div class="section">
    <h2 class="section-title">Игроки клуба</h2>
    <p class="sub" style="margin:-4px 0 10px;">Игрокам, пришедшим в это ТО, зарплату можно задать отдельно — слоты при этом не тратятся.</p>
    <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Игрок</th>
          <th>Позиция</th>
          <th>Возраст</th>
          <th>Текущая ЗП</th>
          <th>Новая ЗП (млн)</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($players as $p):
        $pid         = intval($p['id']);
        $is_arrival  = !empty($p['is_bought']);
        $is_changed  = !empty($p['is_changed']);
        $is_loaned   = !empty($p['is_loaned']);
        $is_protected = !empty($p['is_protected']);
        $slot_old    = intval($p['slot_old_salary']);
        // До-выкупная зарплата: если уже изменяли — slot_old_salary, иначе текущая
        $pre_buyout_display = $is_changed ? $slot_old : intval($p['salary']);
        // Арендованным нельзя менять зарплату; остальным — если есть слоты, или уже изменён, или новичок
        $can_edit    = !$is_loaned && ($is_changed || $is_arrival || $remaining > 0);
        $form_id     = 'form_' . $pid;
      ?>
        <tr class="<?php echo ($can_edit || $is_changed) ? '' : 'row-disabled'; ?>">
          <td class="name-cell">
            <a href="player.php?id=<?php echo $pid; ?>"><?php echo htmlspecialchars($p['name']); ?></a>
            <?php if ($is_loaned): ?>
              <span class="tag" style="background:rgba(251,146,60,.12);border:1px solid rgba(251,146,60,.3);color:rgba(251,146,60,.9);margin-left:5px;">аренда</span>
            <?php endif; ?>
            <?php if ($is_protected): ?>
              <span class="tag tag-protected" style="margin-left:5px;">защита</span>
            <?php endif; ?>
          </td>
          <td><?php echo htmlspecialchars($p['position']); ?></td>
          <td><?php echo intval($p['age']); ?></td>
          <td><?php echo pm5_format_millions_precise(intval($p['salary'])); ?> млн</td>
          <td>
            <?php if ($is_loaned && $is_changed): ?>
              <div class="hint"><i class="fas fa-rotate-left"></i> было <?php echo pm5_format_millions_precise($slot_old); ?> млн · слот занят, можно только отменить</div>
              <?php if ($is_protected): ?>
                <div class="hint hint-protect"><i class="fas fa-shield-halved"></i> защита · мин. <?php echo pm5_format_millions_precise($pre_buyout_display); ?> млн</div>
              <?php endif; ?>
            <?php elseif ($is_changed): ?>
              <form id="<?php echo $form_id; ?>" method="post" style="display:inline;" onsubmit="return confirmSalary(this, true);">
                <input type="hidden" name="player_id" value="<?php echo $pid; ?>">
                <input type="text" name="new_salary" class="input" placeholder="<?php echo pm5_format_millions_precise(intval($p['salary'])); ?>">
              </form>
              <div class="hint"><i class="fas fa-rotate-left"></i> было <?php echo pm5_format_millions_precise($slot_old); ?> млн · можно переназначить или отменить</div>
              <?php if ($is_protected): ?>
                <div class="hint hint-protect"><i class="fas fa-shield-halved"></i> защита · мин. <?php echo pm5_format_millions_precise($pre_buyout_display); ?> млн</div>
              <?php endif; ?>
            <?php elseif ($can_edit): ?>
              <form id="<?php echo $form_id; ?>" method="post" style="display:inline;" onsubmit="return confirmSalary(this, false);">
                <input type="hidden" name="player_id" value="<?php echo $pid; ?>">
                <input type="text" name="new_salary" class="input" placeholder="<?php echo pm5_format_millions_precise(intval($p['salary'])); ?>">
              </form>
              <?php if ($is_arrival): ?>
                <div class="hint"><i class="fas fa-arrow-right-to-bracket"></i> пришёл в это ТО · слот не тратится</div>
              <?php endif; ?>
              <?php if ($is_protected): ?>
                <div class="hint hint-protect"><i class="fas fa-shield-halved"></i> защита · мин. <?php echo pm5_format_millions_precise($pre_buyout_display); ?> млн</div>
              <?php endif; ?>
            <?php else: ?>
              &mdash;
              <?php if ($is_protected): ?>
                <div class="hint hint-protect"><i class="fas fa-shield-halved"></i> защита · мин. <?php echo pm5_format_millions_precise($pre_buyout_display); ?> млн</div>
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <td>
            <div style="display:flex; flex-direction:row; gap:6px; align-items:center; justify-content:center;">
              <?php if ($can_edit): ?>
                <button type="button" class="btn btn-icon btn-primary" title="Сохранить" onclick="document.getElementById('<?php echo $form_id; ?>').submit();">
                  <i class="fas fa-floppy-disk"></i>
                </button>
              <?php endif; ?>
              <?php if ($is_changed): ?>
                <form method="post" onsubmit="return confirmUndo(this);" style="display:contents;">
                  <input type="hidden" name="undo_player_id" value="<?php echo $pid; ?>">
                  <button type="submit" class="btn btn-icon btn-undo" title="Отменить изменение, восстановить прежнюю зарплату">
                    <i class="fas fa-arrow-rotate-left"></i>
                  </button>
                </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <?php endif; ?>
</div>

<script>
function confirmSalary(form, isRechange) {
  var val = form.querySelector('[name=new_salary]').value.trim();
  if (!val) { alert('Введите новую зарплату.'); return false; }
  var name = form.closest('tr').querySelector('.name-cell a').textContent;
  if (isRechange) {
    return confirm('Переназначить зарплату игроку ' + name + ' на ' + val + ' млн?\n\nСлот расходоваться не будет.');
  }
  return confirm('Изменить зарплату игроку ' + name + ' на ' + val + ' млн?');
}
function confirmUndo(form) {
  var name = form.closest('tr').querySelector('.name-cell a').textContent;
  return confirm('Отменить изменение зарплаты игрока ' + name + '?\n\nЗарплата вернётся к прежнему значению, слот освободится.');
}
</script>
</body>
</html>
