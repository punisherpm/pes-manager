<?php
/**
 * Оформление матча — пользовательский интерфейс
 * Одностраничная форма: счёт, события, статистика, медиа
 */

require_once 'includes/auth.php';
require_once 'includes/match_helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/upload_helpers.php';
require_once 'includes/helpers.php';
require_once 'includes/disqualification_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$match_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($match_id <= 0) {
    require_once 'includes/helpers.php';
    pm5_error_page('Ошибка', 'Не указан ID матча.');
    exit;
}

$user_id = intval($_SESSION['user']['id']);
$user_club_id = intval($_SESSION['user']['club_id']);
$user_role = $_SESSION['user']['role'];

// Тип участников матча (клуб/сборная)
$pre = $pdo->prepare("SELECT c.participant_type FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
$pre->execute(array($match_id));
$ptype = $pre->fetchColumn();
if ($ptype === false) {
    require_once 'includes/helpers.php';
    pm5_error_page('Матч не найден', 'Матч с таким ID не существует.');
    exit;
}
$ptype = ($ptype === 'national_team') ? 'national_team' : 'club';
$is_nt = ($ptype === 'national_team');
$pcols = pm5_participant_cols($ptype);
$phcol = $pcols['home']; $pacol = $pcols['away']; $pentity = $pcols['entity'];

$stmt = $pdo->prepare("
    SELECT m.*, m.$phcol AS home_club_id, m.$pacol AS away_club_id,
           h.name AS home_name, a.name AS away_name,
           c.name AS comp_name, c.type AS comp_type, c.id AS comp_id, c.season_id AS season_id,
           cr.round_number, cr.name AS round_name, cr.deadline AS round_deadline
    FROM matches m
    JOIN $pentity h ON h.id = m.$phcol
    JOIN $pentity a ON a.id = m.$pacol
    JOIN competitions c ON c.id = m.competition_id
    JOIN competition_rounds cr ON cr.id = m.round_id
    WHERE m.id = ?
");
$stmt->execute(array($match_id));
$match = $stmt->fetch();

if (!$match) {
    require_once 'includes/helpers.php';
    pm5_error_page('Матч не найден', 'Матч с таким ID не существует.');
    exit;
}

$home_id = intval($match['home_club_id']);
$away_id = intval($match['away_club_id']);
$is_admin = ($user_role === 'admin' || $user_role === 'moderator');
if ($is_nt) {
    // Участник матча сборных = тренер сборной-стороны
    $mgrs = $pdo->prepare("SELECT id, manager_id FROM national_teams WHERE id IN (?, ?)");
    $mgrs->execute(array($home_id, $away_id));
    $nt_mgr = array();
    foreach ($mgrs->fetchAll() as $r) $nt_mgr[(int)$r['id']] = (int)$r['manager_id'];
    $is_participant = (isset($nt_mgr[$home_id]) && $nt_mgr[$home_id] === $user_id)
                   || (isset($nt_mgr[$away_id]) && $nt_mgr[$away_id] === $user_id);
} else {
    $is_participant = ($user_club_id === $home_id || $user_club_id === $away_id);
}

// ИО (исполняющий обязанности): получает доступ к оформлению матчей
// замещаемого тренера в рамках назначения модератора.
require_once 'includes/io_helpers.php';
$io_side = pm5_io_covered_side($pdo, $user_id, $match_id);
$is_io = ($io_side !== null);

if (!$is_participant && !$is_admin && !$is_io) {
    require_once 'includes/helpers.php';
    pm5_error_page('Доступ запрещён', 'Вы не являетесь участником этого матча.');
    exit;
}

// Сторона тренера, оформляющего матч: его видеообзор пишется в video_url_<side>,
// не затирая ссылку соперника. Для админ-правки (не участник) сторона неизвестна —
// видео отсюда не трогаем (правится на странице матча или в admin/match_edit.php).
if ($is_nt) {
    $my_home_side = (isset($nt_mgr[$home_id]) && $nt_mgr[$home_id] === $user_id);
    $my_away_side = (isset($nt_mgr[$away_id]) && $nt_mgr[$away_id] === $user_id);
} else {
    $my_home_side = ($user_club_id === $home_id);
    $my_away_side = ($user_club_id === $away_id);
}
// Для ИО (не прямого участника) сторона берётся из назначения.
if (!$my_home_side && !$my_away_side && $io_side !== null) {
    $my_home_side = ($io_side === 'home');
    $my_away_side = ($io_side === 'away');
}
$submitter_side = $my_home_side ? 'home' : ($my_away_side ? 'away' : null);

// Режим редактирования: матч уже оформлён ('played'). Править может только тот,
// кто его оформил (submitted_by), или админ/модератор.
$is_editing  = ($match['status'] === 'played');
$is_submitter = ($match['submitted_by'] !== null && (int)$match['submitted_by'] === $user_id);
if ($is_editing) {
    if (!$is_admin && !$is_submitter && !$is_io) {
        require_once 'includes/helpers.php';
        pm5_error_page('Редактирование недоступно', 'Этот матч уже оформлен. Изменить его может только тренер, который его оформил, ИО или администратор.');
        exit;
    }
} else {
    $allowed_statuses = array('scheduled', 'technical_home', 'technical_away', 'technical_both');
    if (!in_array($match['status'], $allowed_statuses)) {
        require_once 'includes/helpers.php';
        pm5_error_page('Матч недоступен', 'Этот матч нельзя оформить (возможно, он отменён).');
        exit;
    }
}

$is_cup = in_array($match['comp_type'], array('cup', 'group_knockout', 'super_cup'));

if ($is_nt) {
    // Ростер сборной = заявка на сезон (national_team_squads)
    $sid = (int)$match['season_id'];
    $nt_roster = $pdo->prepare("
        SELECT p.id, p.name, p.position
        FROM national_team_squads s JOIN players p ON p.id = s.player_id
        WHERE s.national_team_id = ? AND s.season_id = ?
        ORDER BY p.position, p.name
    ");
    $nt_roster->execute(array($home_id, $sid));
    $home_players = $nt_roster->fetchAll();
    $nt_roster->execute(array($away_id, $sid));
    $away_players = $nt_roster->fetchAll();
} else {
    $home_players = $pdo->prepare("SELECT id, name, position FROM players WHERE club_id = ? ORDER BY position, name");
    $home_players->execute(array($home_id));
    $home_players = $home_players->fetchAll();

    $away_players = $pdo->prepare("SELECT id, name, position FROM players WHERE club_id = ? ORDER BY position, name");
    $away_players->execute(array($away_id));
    $away_players = $away_players->fetchAll();
}

// При редактировании оформленного матча — текущие данные для предзаполнения формы
$edit_events  = array();
$edit_stats   = array('home' => array(), 'away' => array());
$edit_screens = array();
$edit_mvp     = array('home' => 0, 'away' => 0);
if ($is_editing) {
    $sc_col = $is_nt ? 'national_team_id' : 'club_id';
    $ev = $pdo->prepare("SELECT event_type, $sc_col AS side_id, player_id, minute, extra_minute, related_player_id
                         FROM match_events WHERE match_id = ? ORDER BY minute IS NULL, minute, id");
    $ev->execute(array($match_id));
    foreach ($ev->fetchAll() as $row) {
        if ($row['event_type'] === 'mvp') {
            $side = ((int)$row['side_id'] === $home_id) ? 'home' : 'away';
            $edit_mvp[$side] = (int)$row['player_id'];
        } else {
            $edit_events[] = $row;
        }
    }
    $st = $pdo->prepare("SELECT $sc_col AS side_id, possession, shots, shots_on_target, corners, fouls, offsides
                         FROM match_stats WHERE match_id = ?");
    $st->execute(array($match_id));
    foreach ($st->fetchAll() as $row) {
        $side = ((int)$row['side_id'] === $home_id) ? 'home' : 'away';
        $edit_stats[$side] = $row;
    }
    $ss = $pdo->prepare("SELECT id, file_path FROM match_screenshots WHERE match_id = ? ORDER BY sort_order, id");
    $ss->execute(array($match_id));
    $edit_screens = $ss->fetchAll();
}

$error = '';

// ─── POST: Финальное оформление ───────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_match') {
    try {
        // Замена ТП на реальный счёт доступна сторонам только в течение суток
        // после дедлайна тура; затем менять может только администратор.
        if (in_array($match['status'], array('technical_home', 'technical_away', 'technical_both'), true) && !$is_admin) {
            $dl = $match['round_deadline'];
            if ($dl && (strtotime($dl) + 86400) < time()) {
                throw new Exception('Заменить технический результат на счёт можно только в течение суток после дедлайна тура. Сейчас это может сделать только администратор.');
            }
        }

        $home_score = intval($_POST['home_score']);
        $away_score = intval($_POST['away_score']);
        $played_date = trim($_POST['played_date']);
        $is_extra_time = !empty($_POST['is_extra_time']) ? 1 : 0;
        $home_pen = (isset($_POST['home_pen']) && $_POST['home_pen'] !== '') ? intval($_POST['home_pen']) : null;
        $away_pen = (isset($_POST['away_pen']) && $_POST['away_pen'] !== '') ? intval($_POST['away_pen']) : null;
        $video_url = trim($_POST['video_url']);
        $notes = trim($_POST['notes']);

        if ($played_date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $played_date)) {
            throw new Exception('Укажите корректную дату проведения матча.');
        }

        if ($video_url !== '') {
            if (!filter_var($video_url, FILTER_VALIDATE_URL)) {
                throw new Exception('Некорректный URL видеообзора.');
            }
            if (strpos($video_url, 'http://') !== 0 && strpos($video_url, 'https://') !== 0) {
                throw new Exception('URL видеообзора должен начинаться с http:// или https://');
            }
        }

        // Валидация голов vs счёт
        $goal_types = isset($_POST['evt_type']) ? $_POST['evt_type'] : array();
        $goal_clubs = isset($_POST['evt_club']) ? $_POST['evt_club'] : array();
        $home_goals_count = 0;
        $away_goals_count = 0;
        for ($i = 0; $i < count($goal_types); $i++) {
            if ($goal_types[$i] === 'goal') {
                if (intval($goal_clubs[$i]) === $home_id) $home_goals_count++;
                else $away_goals_count++;
            } elseif ($goal_types[$i] === 'own_goal') {
                if (intval($goal_clubs[$i]) === $home_id) $away_goals_count++;
                else $home_goals_count++;
            }
        }

        if ($home_goals_count !== $home_score || $away_goals_count !== $away_score) {
            throw new Exception(
                "Количество голов не совпадает со счётом. " .
                "Счёт: {$home_score}:{$away_score}, голы: {$home_goals_count}:{$away_goals_count}. " .
                "Проверьте события."
            );
        }

        // ─── Проверка дисквалификаций ────────────────────────────
        // Если в событиях фигурирует игрок, которому запрещено играть в этом матче — блок.
        $evt_players_raw = isset($_POST['evt_player']) ? $_POST['evt_player'] : array();
        $appearing_pids = array();
        foreach ($evt_players_raw as $idx => $pid_str) {
            $pid = intval($pid_str);
            if ($pid > 0) $appearing_pids[$pid] = true;
        }
        if ($appearing_pids) {
            $disq = pm5_get_match_disqualified_players($pdo, $match);
            $blocked = array();
            foreach ($appearing_pids as $pid => $_) {
                if (isset($disq[$pid])) $blocked[$pid] = $disq[$pid];
            }
            if ($blocked) {
                $names_ph = implode(',', array_fill(0, count($blocked), '?'));
                $name_st = $pdo->prepare("SELECT id, name FROM players WHERE id IN ($names_ph)");
                $name_st->execute(array_keys($blocked));
                $names = array();
                foreach ($name_st->fetchAll() as $r) $names[(int)$r['id']] = $r['name'];
                $msgs = array();
                foreach ($blocked as $pid => $bans) {
                    $reasons = array();
                    foreach ($bans as $b) $reasons[] = pm5_disq_reason_label($b);
                    $reasons = array_values(array_unique($reasons));
                    $nm = isset($names[$pid]) ? $names[$pid] : ('#' . $pid);
                    $msgs[] = $nm . ' (' . implode(', ', $reasons) . ')';
                }
                throw new Exception(
                    'Нельзя оформить матч: следующие игроки дисквалифицированы на эту игровую неделю — '
                    . implode('; ', $msgs) . '. Уберите их из событий состава.'
                );
            }
        }

        $pdo->beginTransaction();

        if (in_array($match['status'], array('technical_home', 'technical_away', 'technical_both'))) {
            // pm5_revert_technical_result сам откатит вклад в рейтинги
            pm5_revert_technical_result($pdo, $match_id);
        } elseif ($match['status'] === 'played') {
            // Повторное оформление (правка автором/админом): откатываем прежний вклад
            // в рейтинги по СТАРОЙ строке матча и чистим старые события/статистику,
            // чтобы не задвоить при повторной вставке ниже.
            pm5_revert_match_from_ratings($pdo, $match_id);
            $pdo->prepare("DELETE FROM match_events WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_stats WHERE match_id = ?")->execute(array($match_id));
            $pdo->prepare("DELETE FROM match_lineups WHERE match_id = ?")->execute(array($match_id));
        }

        $upd = $pdo->prepare("
            UPDATE matches
            SET home_score = ?, away_score = ?, home_pen = ?, away_pen = ?,
                is_extra_time = ?, status = 'played',
                submitted_by = ?, submitted_at = NOW(),
                played_date = ?, notes = ?
            WHERE id = ?
        ");
        // При правке сохраняем исходного автора оформления (админ-правка не «угоняет» владельца).
        $submitter_id = ($is_editing && $match['submitted_by'] !== null) ? (int)$match['submitted_by'] : $user_id;
        $upd->execute(array(
            $home_score, $away_score, $home_pen, $away_pen,
            $is_extra_time, $submitter_id,
            $played_date, $notes ?: null,
            $match_id
        ));

        // Видеообзор оформляющего тренера → ссылка ЕГО стороны (соперника не трогаем).
        if ($submitter_side !== null) {
            $vcol = ($submitter_side === 'away') ? 'video_url_away' : 'video_url_home';
            $pdo->prepare("UPDATE matches SET {$vcol} = ? WHERE id = ?")
                ->execute(array($video_url ?: null, $match_id));
        }

        // Снапшот тренеров на момент оформления + применение рейтингов
        pm5_set_match_manager_snapshot($pdo, $match_id);
        pm5_apply_match_to_ratings($pdo, $match_id);

        // INSERT match_events
        $evt_types   = isset($_POST['evt_type'])   ? $_POST['evt_type']   : array();
        $evt_clubs   = isset($_POST['evt_club'])   ? $_POST['evt_club']   : array();
        $evt_players = isset($_POST['evt_player']) ? $_POST['evt_player'] : array();
        $evt_minutes = isset($_POST['evt_minute']) ? $_POST['evt_minute'] : array();
        $evt_extra   = isset($_POST['evt_extra'])  ? $_POST['evt_extra']  : array();
        $evt_related = isset($_POST['evt_related'])? $_POST['evt_related']: array();

        // Сторона события: для сборных — national_team_id, иначе club_id
        $evt_side_col = $is_nt ? 'national_team_id' : 'club_id';
        $ins_ev = $pdo->prepare("
            INSERT INTO match_events (match_id, $evt_side_col, player_id, event_type, minute, extra_minute, related_player_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $valid_types = array('goal','own_goal','assist','yellow_card','red_card','second_yellow','substitution_in','substitution_out','mvp','injury_light','injury_heavy');
        for ($i = 0; $i < count($evt_types); $i++) {
            $et = $evt_types[$i];
            if (!in_array($et, $valid_types)) continue;
            if (intval($evt_players[$i]) <= 0) continue;

            $ins_ev->execute(array(
                $match_id,
                intval($evt_clubs[$i]),
                intval($evt_players[$i]),
                $et,
                ($evt_minutes[$i] !== '') ? intval($evt_minutes[$i]) : null,
                (isset($evt_extra[$i]) && $evt_extra[$i] !== '') ? intval($evt_extra[$i]) : null,
                (isset($evt_related[$i]) && $evt_related[$i] !== '') ? intval($evt_related[$i]) : null,
            ));
        }

        // INSERT match_stats — сторона по club_id ИЛИ national_team_id (parity с клубами)
        $stat_side_col = $is_nt ? 'national_team_id' : 'club_id';
        foreach (array('home' => $home_id, 'away' => $away_id) as $side => $club) {
            $poss = (isset($_POST[$side . '_possession']) && $_POST[$side . '_possession'] !== '') ? floatval($_POST[$side . '_possession']) : null;
            $shots = (isset($_POST[$side . '_shots']) && $_POST[$side . '_shots'] !== '') ? intval($_POST[$side . '_shots']) : null;
            $sot = (isset($_POST[$side . '_sot']) && $_POST[$side . '_sot'] !== '') ? intval($_POST[$side . '_sot']) : null;
            $corners = (isset($_POST[$side . '_corners']) && $_POST[$side . '_corners'] !== '') ? intval($_POST[$side . '_corners']) : null;
            $fouls = (isset($_POST[$side . '_fouls']) && $_POST[$side . '_fouls'] !== '') ? intval($_POST[$side . '_fouls']) : null;
            $offsides = (isset($_POST[$side . '_offsides']) && $_POST[$side . '_offsides'] !== '') ? intval($_POST[$side . '_offsides']) : null;
            $has_any = ($poss !== null || $shots !== null || $sot !== null || $corners !== null || $fouls !== null || $offsides !== null);
            if ($has_any) {
                $ins_st = $pdo->prepare("
                    INSERT INTO match_stats (match_id, $stat_side_col, possession, shots, shots_on_target, corners, fouls, offsides)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $ins_st->execute(array($match_id, $club, $poss, $shots, $sot, $corners, $fouls, $offsides));
            }
        }

        pm5_recalculate_standings($pdo, intval($match['comp_id']));
        $pdo->commit();

        // Премии ИО + за видеообзор: сразу в бюджет (идемпотентно; потоки независимы,
        // ошибки логируются внутри — сбой не ломает оформление и не блокирует второй поток).
        require_once 'includes/io_premium_helpers.php';
        pm5_match_premiums_pay_match($pdo, $match_id, $user_id);

        // Кубок/суперкубок: если этим результатом тур полностью доигран,
        // продвигаем победителей в следующий раунд сразу, не дожидаясь
        // дедлайна (его обычно ждёт cron_match_deadlines.php). Отдельной
        // транзакцией — сбой продвижения не должен откатывать результат.
        if ($is_cup) {
            try {
                pm5_try_complete_cup_round_early($pdo, (int)$match['round_id']);
            } catch (Exception $adv_e) {
                // Тихо игнорируем: cron доберёт продвижение по дедлайну.
            }
        }

        // Авто-завершение соревнования, если все матчи сыграны (league/cup/super_cup).
        // После продвижения по сетке: у кубка финал уже создан, у лиги стадий нет.
        try {
            pm5_competition_autocomplete($pdo, (int)$match['comp_id']);
        } catch (Exception $ac_e) {
            // Не критично — не должно ломать сохранение результата.
        }

        // ── Скриншоты: ПОСЛЕ commit, чтобы их ошибки не откатывали сохранённый
        //    результат, а файлы-сироты не оставались при откате. Ошибки показываем.
        $shot_errors = array();

        // Удаление отмеченных существующих скриншотов (режим правки)
        if (!empty($_POST['del_screenshot']) && is_array($_POST['del_screenshot'])) {
            $del_ids = array_values(array_filter(array_map('intval', $_POST['del_screenshot']), function ($v) { return $v > 0; }));
            if ($del_ids) {
                $ph = implode(',', array_fill(0, count($del_ids), '?'));
                $own = $pdo->prepare("SELECT id FROM match_screenshots WHERE match_id = ? AND id IN ($ph)");
                $own->execute(array_merge(array($match_id), $del_ids));
                foreach ($own->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                    pm5_delete_screenshot($pdo, (int)$sid);
                }
            }
        }

        // Загрузка новых скриншотов
        if (!empty($_FILES['screenshots']['tmp_name'][0])) {
            $count = count($_FILES['screenshots']['tmp_name']);
            for ($i = 0; $i < $count; $i++) {
                if ((int)$_FILES['screenshots']['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                $file = array(
                    'tmp_name' => $_FILES['screenshots']['tmp_name'][$i],
                    'name'     => $_FILES['screenshots']['name'][$i],
                    'size'     => $_FILES['screenshots']['size'][$i],
                    'error'    => $_FILES['screenshots']['error'][$i],
                    'type'     => $_FILES['screenshots']['type'][$i],
                );
                $res = pm5_upload_screenshot($pdo, $match_id, $file, $user_id);
                if (!is_array($res) || empty($res['ok'])) {
                    $nm = (string)$_FILES['screenshots']['name'][$i];
                    $shot_errors[] = (is_array($res) && !empty($res['error']) ? $res['error'] : 'Не удалось загрузить скриншот')
                                   . ($nm !== '' ? ' — ' . $nm : '');
                }
            }
        }

        if ($shot_errors) {
            $_SESSION['flash_shot_errors'] = $shot_errors;
        }

        header('Location: match.php?id=' . $match_id . '&submitted=1');
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Оформление матча — <?php echo htmlspecialchars($match['home_name']); ?> vs <?php echo htmlspecialchars($match['away_name']); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
.evt-buttons { gap: 6px; }
.evt-btn {
  width: 44px; height: 44px; padding: 0;
  display: inline-flex; align-items: center; justify-content: center;
  position: relative; font-size: 18px;
}
.evt-btn--goal { color: var(--accent); border-color: rgba(181,255,59,0.25); }
.evt-btn--goal:hover { background: rgba(181,255,59,0.1); }
.evt-btn--og { color: #8b90a0; border-color: rgba(255,255,255,0.1); }
.evt-btn--og:hover { background: rgba(255,255,255,0.06); }
.evt-btn-sub {
  position: absolute; bottom: 2px; right: 3px;
  font-size: 8px; font-weight: 800; letter-spacing: -0.02em;
  color: #8b90a0; line-height: 1;
}
.evt-btn--yc { border-color: rgba(255,216,102,0.3); }
.evt-btn--yc:hover { background: rgba(255,216,102,0.1); }
.evt-btn--rc { border-color: rgba(255,92,92,0.3); }
.evt-btn--rc:hover { background: rgba(255,92,92,0.1); }
.evt-btn--2yc { border-color: rgba(255,216,102,0.3); }
.evt-btn--2yc:hover { background: rgba(255,216,102,0.08); }
.evt-card {
  display: inline-block; width: 12px; height: 16px; border-radius: 2px;
}
.evt-card--y { background: #ffd866; }
.evt-card--r { background: #ff5c5c; }
.evt-btn--inj-l { border-color: rgba(255,216,102,0.3); }
.evt-btn--inj-l:hover { background: rgba(255,216,102,0.1); }
.evt-btn--inj-h { border-color: rgba(255,92,92,0.3); }
.evt-btn--inj-h:hover { background: rgba(255,92,92,0.1); }
.evt-cross { font-size: 20px; font-weight: 900; line-height: 1; }
.evt-cross--y { color: #ffd866; }
.evt-cross--r { color: #ff5c5c; }
.existing-shots { display: flex; flex-wrap: wrap; gap: 8px; }
.exist-shot { position: relative; display: inline-block; cursor: pointer; }
.exist-shot img { display: block; width: 90px; height: 64px; object-fit: cover; border-radius: 6px; border: 2px solid transparent; }
.exist-shot input { position: absolute; opacity: 0; pointer-events: none; }
.exist-shot-x {
  position: absolute; top: 3px; right: 3px;
  width: 20px; height: 20px; border-radius: 50%;
  background: rgba(20,22,30,.75); color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15px; line-height: 1; font-weight: 700;
}
.exist-shot input:checked ~ img { border-color: #ff5c5c; opacity: .45; }
.exist-shot input:checked ~ .exist-shot-x { background: #ff5c5c; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>

<div class="page">
<div class="mc-container mc-container--mid">

<!-- Шапка матча -->
<div class="card">
    <div class="match-header">
        <div class="match-teams">
            <span><?php echo pm5_participant_logo_html($pdo, $ptype, $home_id, 28); ?><?php echo htmlspecialchars($match['home_name']); ?></span>
            <span class="match-vs">vs</span>
            <span><?php echo pm5_participant_logo_html($pdo, $ptype, $away_id, 28); ?><?php echo htmlspecialchars($match['away_name']); ?></span>
        </div>
        <div class="match-meta">
            <?php echo htmlspecialchars($match['comp_name']); ?> — <?php echo htmlspecialchars($match['round_name']); ?>
            <?php if (in_array($match['status'], array('technical_home','technical_away','technical_both'))): ?>
                <br><span style="color:var(--danger);">Имеет тех. результат — будет заменён реальным</span>
            <?php elseif ($is_editing): ?>
                <br><span style="color:var(--accent);">Редактирование оформленного матча — рейтинги и статистика будут пересчитаны</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($error): ?>
<div class="notice notice-error"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" id="match-form">
<input type="hidden" name="action" value="submit_match">

<!-- ═══ Счёт ═══ -->
<div class="card">
    <h3><i class="fas fa-futbol"></i> Счёт матча</h3>
    <div class="row">
        <div>
            <label><?php echo htmlspecialchars($match['home_name']); ?> (хозяева)</label>
            <input type="number" name="home_score" id="home_score" min="0" value="<?php echo $is_editing ? intval($match['home_score']) : 0; ?>" required>
        </div>
        <div>
            <label><?php echo htmlspecialchars($match['away_name']); ?> (гости)</label>
            <input type="number" name="away_score" id="away_score" min="0" value="<?php echo $is_editing ? intval($match['away_score']) : 0; ?>" required>
        </div>
    </div>
    <div class="row" style="margin-top:12px;">
        <div>
            <label>Дата проведения</label>
            <input type="date" name="played_date" value="<?php echo ($is_editing && $match['played_date']) ? htmlspecialchars(substr($match['played_date'], 0, 10)) : date('Y-m-d'); ?>" required>
        </div>
        <div>
            <label>Заметки (необязательно)</label>
            <input type="text" name="notes" placeholder="Комментарий..." value="<?php echo $is_editing ? htmlspecialchars((string)$match['notes']) : ''; ?>">
        </div>
    </div>
    <?php if ($is_cup): ?>
    <?php $et_checked = ($is_editing && intval($match['is_extra_time'])); ?>
    <div style="margin-top:12px;">
        <label><input type="checkbox" name="is_extra_time" value="1" id="extra-time-check" style="width:auto;accent-color:var(--accent);" <?php echo $et_checked ? 'checked' : ''; ?>> Играли дополнительное время</label>
    </div>
    <div class="row" id="pen-row" style="margin-top:8px;display:<?php echo $et_checked ? 'grid' : 'none'; ?>;">
        <div>
            <label>Серия пенальти — <?php echo htmlspecialchars($match['home_name']); ?></label>
            <input type="number" name="home_pen" min="0" placeholder="—" value="<?php echo ($is_editing && $match['home_pen'] !== null) ? intval($match['home_pen']) : ''; ?>">
        </div>
        <div>
            <label>Серия пенальти — <?php echo htmlspecialchars($match['away_name']); ?></label>
            <input type="number" name="away_pen" min="0" placeholder="—" value="<?php echo ($is_editing && $match['away_pen'] !== null) ? intval($match['away_pen']) : ''; ?>">
        </div>
    </div>
    <?php endif; ?>
</div>

<?php
// ─── Дисквалифицированные на этот матч (по обеим командам, все турниры) ───
$mt_disq = function_exists('pm5_get_match_disqualified_with_names')
    ? pm5_get_match_disqualified_with_names($pdo, $match) : array();
if ($mt_disq):
    $mt_by_club = array();
    foreach ($mt_disq as $row) { $mt_by_club[$row['club_name']][] = $row; }
?>
<div class="card" style="border:1px solid rgba(255,92,92,.4);background:rgba(255,92,92,.06);">
    <h3 style="color:#ff8d8d;"><i class="fas fa-ban"></i> Дисквалифицированы на этот матч</h3>
    <div class="notice notice-info" style="margin-bottom:10px;">Этим игрокам запрещено играть в этом матче (карточки/травмы за эту игровую неделю). Не выпускайте их в составе и не добавляйте в события — иначе матч не оформится.</div>
    <?php foreach ($mt_by_club as $cname => $rows): ?>
    <div style="margin:6px 0;line-height:1.6;">
        <strong><?php echo htmlspecialchars($cname); ?>:</strong>
        <?php $f = true; foreach ($rows as $row): echo $f ? '' : ', '; $f = false; ?>
            <?php echo htmlspecialchars($row['player_name']); ?><span style="color:var(--text-muted,#8b90a0);font-size:12px;"> (<?php echo htmlspecialchars(implode(', ', $row['reasons'])); ?>)</span>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ═══ События ═══ -->
<div class="card">
    <h3><i class="fas fa-list-check"></i> События матча</h3>
    <div class="notice notice-info">Добавьте голы, карточки, замены. Количество голов должно совпадать со счётом. Каждый указанный игрок попадёт в статистику.</div>
    <div id="events-list"></div>
    <div class="actions evt-buttons" style="margin-bottom:16px;">
        <button type="button" class="btn evt-btn evt-btn--goal" onclick="addEvent('goal')" title="Гол"><i class="fas fa-futbol"></i></button>
        <button type="button" class="btn evt-btn evt-btn--og" onclick="addEvent('own_goal')" title="Автогол"><i class="fas fa-futbol"></i><span class="evt-btn-sub">AG</span></button>
        <button type="button" class="btn evt-btn evt-btn--yc" onclick="addEvent('yellow_card')" title="ЖК"><span class="evt-card evt-card--y"></span></button>
        <button type="button" class="btn evt-btn evt-btn--rc" onclick="addEvent('red_card')" title="КК"><span class="evt-card evt-card--r"></span></button>
        <button type="button" class="btn evt-btn evt-btn--2yc" onclick="addEvent('second_yellow')" title="2-я ЖК"><span class="evt-card evt-card--y"></span><span class="evt-card evt-card--r" style="margin-left:-4px;"></span></button>
        <button type="button" class="btn evt-btn evt-btn--inj-l" onclick="addEvent('injury_light')" title="Лёгкая травма"><span class="evt-cross evt-cross--y">✚</span></button>
        <button type="button" class="btn evt-btn evt-btn--inj-h" onclick="addEvent('injury_heavy')" title="Тяжёлая травма"><span class="evt-cross evt-cross--r">✚</span></button>
    </div>

    <h4 style="margin-top:16px;">MVP матча</h4>
    <div class="row">
        <div>
            <label>MVP — <?php echo htmlspecialchars($match['home_name']); ?></label>
            <select name="mvp_home" id="mvp-home">
                <option value="">— не выбран —</option>
                <?php foreach ($home_players as $p): ?>
                <option value="<?php echo intval($p['id']); ?>" <?php echo ($edit_mvp['home'] === intval($p['id'])) ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label>MVP — <?php echo htmlspecialchars($match['away_name']); ?></label>
            <select name="mvp_away" id="mvp-away">
                <option value="">— не выбран —</option>
                <?php foreach ($away_players as $p): ?>
                <option value="<?php echo intval($p['id']); ?>" <?php echo ($edit_mvp['away'] === intval($p['id'])) ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
</div>

<!-- ═══ Командная статистика ═══ -->
<div class="card">
    <h3><i class="fas fa-chart-bar"></i> Командная статистика</h3>
    <div class="notice notice-info">Все поля необязательные.</div>
    <div style="max-width:480px;margin:0 auto;">
        <div class="stat-pair">
            <div style="text-align:center;font-weight:700;"><?php echo htmlspecialchars($match['home_name']); ?></div>
            <div></div>
            <div style="text-align:center;font-weight:700;"><?php echo htmlspecialchars($match['away_name']); ?></div>
        </div>
        <?php
        $stat_fields = array(
            array('possession', 'Владение, %', '1', 'possession'),
            array('shots', 'Удары', '1', 'shots'),
            array('sot', 'В створ', '1', 'shots_on_target'),
            array('corners', 'Угловые', '1', 'corners'),
            array('fouls', 'Фолы', '1', 'fouls'),
            array('offsides', 'Офсайды', '1', 'offsides'),
        );
        foreach ($stat_fields as $sf):
            $hv = ($is_editing && isset($edit_stats['home'][$sf[3]]) && $edit_stats['home'][$sf[3]] !== null) ? htmlspecialchars((string)($sf[0] === 'possession' ? (float)$edit_stats['home'][$sf[3]] : (int)$edit_stats['home'][$sf[3]])) : '';
            $av = ($is_editing && isset($edit_stats['away'][$sf[3]]) && $edit_stats['away'][$sf[3]] !== null) ? htmlspecialchars((string)($sf[0] === 'possession' ? (float)$edit_stats['away'][$sf[3]] : (int)$edit_stats['away'][$sf[3]])) : '';
        ?>
        <div class="stat-pair">
            <input type="number" name="home_<?php echo $sf[0]; ?>" step="<?php echo $sf[2]; ?>" min="0" placeholder="—" value="<?php echo $hv; ?>"
                   <?php if ($sf[0] === 'possession'): ?>id="home-poss" oninput="syncPoss('home')"<?php endif; ?>>
            <div class="stat-label"><?php echo htmlspecialchars($sf[1]); ?></div>
            <input type="number" name="away_<?php echo $sf[0]; ?>" step="<?php echo $sf[2]; ?>" min="0" placeholder="—" value="<?php echo $av; ?>"
                   <?php if ($sf[0] === 'possession'): ?>id="away-poss" oninput="syncPoss('away')"<?php endif; ?>>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- ═══ Медиа ═══ -->
<div class="card">
    <h3><i class="fas fa-camera"></i> Медиа</h3>
    <label>Скриншоты (до 10 файлов, JPEG/PNG, макс. 15 МБ каждый)</label>
    <div class="upload-zone" id="upload-zone" onclick="document.getElementById('file-input').click();">
        <i class="fas fa-cloud-upload-alt" style="font-size:28px;margin-bottom:8px;"></i>
        <div>Перетащите файлы сюда или нажмите для выбора</div>
    </div>
    <input type="file" name="screenshots[]" id="file-input" multiple accept="image/jpeg,image/png" style="display:none;" onchange="previewFiles(this)">
    <div class="upload-preview" id="upload-preview"></div>

    <?php if ($is_editing && $edit_screens): ?>
    <div style="margin-top:12px;">
        <div class="notice notice-info">Ранее загруженные скриншоты сохранятся. Отметьте крестиком, какие удалить (лимит — 10 на матч).</div>
        <div class="upload-preview existing-shots">
            <?php foreach ($edit_screens as $es): ?>
            <label class="exist-shot">
                <img src="<?php echo htmlspecialchars($es['file_path']); ?>" alt="">
                <input type="checkbox" name="del_screenshot[]" value="<?php echo (int)$es['id']; ?>">
                <span class="exist-shot-x" title="Удалить">×</span>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <div style="margin-top:16px;">
        <label>URL видеообзора <span style="font-weight:400;color:var(--text-muted);font-size:12px;">— ссылка вашей команды</span></label>
        <?php
        // Префилл — ссылка стороны оформляющего тренера (для админ-правки — легаси-поле).
        $submit_video_prefill = '';
        if ($is_editing) {
            if ($submitter_side === 'home')      $submit_video_prefill = (string)$match['video_url_home'];
            elseif ($submitter_side === 'away')  $submit_video_prefill = (string)$match['video_url_away'];
            else                                 $submit_video_prefill = (string)$match['video_url'];
        }
        ?>
        <input type="url" name="video_url" id="video-url" placeholder="https://youtube.com/watch?v=..." value="<?php echo htmlspecialchars($submit_video_prefill); ?>">
        <div id="video-embed" style="margin-top:8px;"></div>
    </div>
</div>

<!-- ═══ Отправка ═══ -->
<div class="card" style="text-align:center;">
    <div id="mvp-events-container"></div>
    <div class="actions" style="justify-content:center;">
        <a class="btn" href="javascript:history.back();">← Назад</a>
        <button type="submit" class="btn btn-primary" id="submit-btn" onclick="injectMvpEvents();" style="font-size:16px;padding:14px 32px;">
            <i class="fas fa-check"></i> <?php echo $is_editing ? 'Сохранить изменения' : 'Оформить матч'; ?>
        </button>
    </div>
</div>

</form>
</div>
</div>

<script>
var HOME_ID = <?php echo $home_id; ?>;
var AWAY_ID = <?php echo $away_id; ?>;
var HOME_NAME = <?php echo json_encode($match['home_name']); ?>;
var AWAY_NAME = <?php echo json_encode($match['away_name']); ?>;
var HOME_PLAYERS = <?php echo json_encode($home_players); ?>;
var AWAY_PLAYERS = <?php echo json_encode($away_players); ?>;
var ALL_PLAYERS = HOME_PLAYERS.concat(AWAY_PLAYERS);

var EVENT_LABELS = {
    'goal':'Гол','own_goal':'Автогол','assist':'Ассист',
    'yellow_card':'ЖК','red_card':'КК','second_yellow':'2-я ЖК',
    'substitution_in':'Замена (вход)','substitution_out':'Замена (выход)','mvp':'MVP',
    'injury_light':'Лёгкая травма','injury_heavy':'Тяжёлая травма'
};

<?php if ($is_cup): ?>
document.getElementById('extra-time-check').addEventListener('change', function() {
    document.getElementById('pen-row').style.display = this.checked ? 'grid' : 'none';
});
<?php endif; ?>

var eventCounter = 0;
function addEvent(type) {
    if (type === 'goal') {
        addSingleEvent('goal');
        return;
    }
    addSingleEvent(type);
}

function addSingleEvent(type) {
    eventCounter++;
    var list = document.getElementById('events-list');
    var row = document.createElement('div');
    row.className = 'evt-row';

    var clubOpts = '<option value="' + HOME_ID + '">' + escH(HOME_NAME) + '</option>'
                 + '<option value="' + AWAY_ID + '">' + escH(AWAY_NAME) + '</option>';

    row.innerHTML = ''
        + '<select name="evt_type[]"><option value="' + type + '">' + (EVENT_LABELS[type] || type) + '</option></select>'
        + '<select name="evt_club[]" onchange="filterPlayers(this)">' + clubOpts + '</select>'
        + '<select name="evt_player[]">' + buildPlayerOpts(HOME_ID) + '</select>'
        + '<input type="number" name="evt_minute[]" min="0" max="120" placeholder="мин">'
        + '<input type="hidden" name="evt_extra[]" value="">'
        + '<input type="hidden" name="evt_related[]" value="">'
        + '<button type="button" class="remove-btn" onclick="this.parentNode.remove();">×</button>';

    list.appendChild(row);
}

function buildPlayerOpts(clubId) {
    var players = (parseInt(clubId) === HOME_ID) ? HOME_PLAYERS : AWAY_PLAYERS;
    var opts = '<option value="">— игрок —</option>';
    players.forEach(function(p) {
        opts += '<option value="' + p.id + '">' + escH(p.name) + ' (' + escH(p.position) + ')</option>';
    });
    return opts;
}

function filterPlayers(clubSelect) {
    var row = clubSelect.closest('.evt-row');
    var playerSelect = row.querySelector('select[name="evt_player[]"]');
    playerSelect.innerHTML = buildPlayerOpts(clubSelect.value);
}

function escH(s) {
    var d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
}

function syncPoss(from) {
    var hEl = document.getElementById('home-poss');
    var aEl = document.getElementById('away-poss');
    if (!hEl || !aEl) return;
    if (from === 'home' && hEl.value !== '') {
        aEl.value = Math.round((100 - parseFloat(hEl.value)) * 10) / 10;
    } else if (from === 'away' && aEl.value !== '') {
        hEl.value = Math.round((100 - parseFloat(aEl.value)) * 10) / 10;
    }
}

var uploadZone = document.getElementById('upload-zone');
if (uploadZone) {
    uploadZone.addEventListener('dragover', function(e) { e.preventDefault(); this.classList.add('dragover'); });
    uploadZone.addEventListener('dragleave', function() { this.classList.remove('dragover'); });
    uploadZone.addEventListener('drop', function(e) {
        e.preventDefault();
        this.classList.remove('dragover');
        document.getElementById('file-input').files = e.dataTransfer.files;
        previewFiles(document.getElementById('file-input'));
    });
}

function previewFiles(input) {
    var preview = document.getElementById('upload-preview');
    preview.innerHTML = '';
    if (!input.files) return;
    var max = Math.min(input.files.length, 10);
    for (var i = 0; i < max; i++) {
        var reader = new FileReader();
        reader.onload = function(e) {
            var img = document.createElement('img');
            img.src = e.target.result;
            preview.appendChild(img);
        };
        reader.readAsDataURL(input.files[i]);
    }
}

document.getElementById('video-url').addEventListener('input', function() {
    var url = this.value;
    var embed = document.getElementById('video-embed');
    var yt = url.match(/(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/);
    if (yt) {
        embed.innerHTML = '<iframe width="100%" height="260" src="https://www.youtube.com/embed/' + yt[1] + '" frameborder="0" allowfullscreen style="border-radius:var(--radius-sm);"></iframe>';
    } else {
        embed.innerHTML = '';
    }
});

function injectMvpEvents() {
    var container = document.getElementById('mvp-events-container');
    container.innerHTML = '';
    var mvpH = document.getElementById('mvp-home').value;
    var mvpA = document.getElementById('mvp-away').value;
    if (mvpH) {
        container.innerHTML += '<input type="hidden" name="evt_type[]" value="mvp">'
            + '<input type="hidden" name="evt_club[]" value="' + HOME_ID + '">'
            + '<input type="hidden" name="evt_player[]" value="' + mvpH + '">'
            + '<input type="hidden" name="evt_minute[]" value="">'
            + '<input type="hidden" name="evt_extra[]" value="">'
            + '<input type="hidden" name="evt_related[]" value="">';
    }
    if (mvpA) {
        container.innerHTML += '<input type="hidden" name="evt_type[]" value="mvp">'
            + '<input type="hidden" name="evt_club[]" value="' + AWAY_ID + '">'
            + '<input type="hidden" name="evt_player[]" value="' + mvpA + '">'
            + '<input type="hidden" name="evt_minute[]" value="">'
            + '<input type="hidden" name="evt_extra[]" value="">'
            + '<input type="hidden" name="evt_related[]" value="">';
    }
}

// Предзаполнение событий при редактировании оформленного матча
var EDIT_EVENTS = <?php echo json_encode($edit_events); ?>;
function prefillEvents() {
    if (!EDIT_EVENTS || !EDIT_EVENTS.length) return;
    var list = document.getElementById('events-list');
    EDIT_EVENTS.forEach(function(ev) {
        addSingleEvent(ev.event_type);
        var row = list.lastElementChild;
        if (!row) return;
        var clubSel = row.querySelector('select[name="evt_club[]"]');
        if (clubSel) { clubSel.value = String(ev.side_id); filterPlayers(clubSel); }
        var pSel = row.querySelector('select[name="evt_player[]"]');
        if (pSel && ev.player_id) pSel.value = String(ev.player_id);
        var minIn = row.querySelector('input[name="evt_minute[]"]');
        if (minIn && ev.minute !== null && ev.minute !== undefined && ev.minute !== '') minIn.value = ev.minute;
        var exIn = row.querySelector('input[name="evt_extra[]"]');
        if (exIn && ev.extra_minute !== null && ev.extra_minute !== undefined && ev.extra_minute !== '') exIn.value = ev.extra_minute;
        var relIn = row.querySelector('input[name="evt_related[]"]');
        if (relIn && ev.related_player_id !== null && ev.related_player_id !== undefined && ev.related_player_id !== '') relIn.value = ev.related_player_id;
    });
}
prefillEvents();
// если при редактировании задан URL видео — сразу показать превью
(function(){ var v = document.getElementById('video-url'); if (v && v.value) v.dispatchEvent(new Event('input')); })();
</script>
</body>
</html>
