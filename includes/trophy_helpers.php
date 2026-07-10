<?php
/**
 * Трофеи: победитель каждого завершённого соревнования получает трофей,
 * привязанный к КЛУБУ (или сборной) и ТРЕНЕРУ, со снапшотом сезона/названия.
 *
 * Победитель: лига → 1 место в таблице; кубок/суперкубок/плей-офф/ЕК →
 * победитель финального матча. Тренер: снапшот менеджера победившей стороны
 * финала (кто реально вёл), иначе текущий тренер клуба/сборной.
 *
 * Идемпотентно: UNIQUE(competition_id) — один трофей на соревнование.
 * Все функции принимают $pdo (PDO). Зависит только от него.
 */

function pm5_trophies_ensure_schema($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS trophies (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        competition_id INT NOT NULL,
        season_id INT NOT NULL,
        participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club',
        club_id INT DEFAULT NULL,
        national_team_id INT DEFAULT NULL,
        user_id INT DEFAULT NULL,
        comp_name VARCHAR(255) NOT NULL,
        comp_type VARCHAR(20) NOT NULL,
        comp_logo VARCHAR(120) DEFAULT NULL,
        trophy_image VARCHAR(160) DEFAULT NULL,
        awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uk_comp (competition_id),
        KEY idx_club (club_id),
        KEY idx_user (user_id),
        KEY idx_nt (national_team_id),
        KEY idx_season (season_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Текущий тренер сущности (fallback, если нет снапшота из финала). */
function _pm5_trophy_coach($pdo, $ptype, $club_id, $nt_id) {
    if ($ptype === 'national_team' && $nt_id > 0) {
        $q = $pdo->prepare("SELECT manager_id FROM national_teams WHERE id = ?");
        $q->execute(array((int)$nt_id));
        $v = $q->fetchColumn();
        return $v ? (int)$v : 0;
    }
    if ($club_id > 0) {
        $q = $pdo->prepare("SELECT id FROM users WHERE club_id = ? ORDER BY id LIMIT 1");
        $q->execute(array((int)$club_id));
        $v = $q->fetchColumn();
        return $v ? (int)$v : 0;
    }
    return 0;
}

/**
 * Победитель соревнования.
 * @return array|null ['club_id','national_team_id','user_id'] или null.
 */
function pm5_competition_winner($pdo, $comp) {
    $cid   = (int)$comp['id'];
    $ptype = $comp['participant_type'];
    $type  = $comp['type'];
    $played = "('played','technical_home','technical_away','technical_both')";

    if ($type === 'league') {
        $q = $pdo->prepare("SELECT club_id, national_team_id FROM competition_standings
                            WHERE competition_id = ? AND position = 1 ORDER BY id LIMIT 1");
        $q->execute(array($cid));
        $r = $q->fetch();
        if (!$r) return null;
        $club = !empty($r['club_id']) ? (int)$r['club_id'] : 0;
        $nt   = !empty($r['national_team_id']) ? (int)$r['national_team_id'] : 0;
        if ($club <= 0 && $nt <= 0) return null;
        return array('club_id' => $club ?: null, 'national_team_id' => $nt ?: null,
                     'user_id' => _pm5_trophy_coach($pdo, $ptype, $club, $nt) ?: null);
    }

    // Кубковые: финальный раунд (type='final'), иначе самый последний раунд.
    $fr = $pdo->prepare("SELECT id FROM competition_rounds WHERE competition_id = ? AND type = 'final'
                         ORDER BY round_number DESC LIMIT 1");
    $fr->execute(array($cid));
    $round_id = (int)$fr->fetchColumn();
    if ($round_id <= 0) {
        $fr2 = $pdo->prepare("SELECT id FROM competition_rounds WHERE competition_id = ?
                              ORDER BY round_number DESC LIMIT 1");
        $fr2->execute(array($cid));
        $round_id = (int)$fr2->fetchColumn();
    }
    if ($round_id <= 0) return null;

    $mq = $pdo->prepare("SELECT * FROM matches WHERE round_id = ? AND status IN $played ORDER BY id");
    $mq->execute(array($round_id));
    $ms = $mq->fetchAll();
    if (!$ms) return null;

    $hcol = ($ptype === 'national_team') ? 'home_national_team_id' : 'home_club_id';
    $acol = ($ptype === 'national_team') ? 'away_national_team_id' : 'away_club_id';

    // Эффективный счёт с учётом тех. результата.
    $eff = function ($m) {
        if ($m['status'] === 'technical_home') return array(3, 0);
        if ($m['status'] === 'technical_away') return array(0, 3);
        if ($m['status'] === 'technical_both') return array(0, 0);
        return array((int)$m['home_score'], (int)$m['away_score']);
    };

    if (count($ms) === 1) {
        $m = $ms[0];
        list($hs, $as) = $eff($m);
        $winner_home = null;
        if ($hs > $as) $winner_home = true;
        elseif ($as > $hs) $winner_home = false;
        else {
            $hp = $m['home_pen'] !== null ? (int)$m['home_pen'] : 0;
            $ap = $m['away_pen'] !== null ? (int)$m['away_pen'] : 0;
            if ($hp > $ap) $winner_home = true;
            elseif ($ap > $hp) $winner_home = false;
            else return null; // ничья без серии — победитель не определён
        }
    } else {
        // Двухматчевый финал (редко): суммируем первые два, со сменой поля.
        $g1 = $eff($ms[0]); $g2 = $eff($ms[1]);
        $agg_home = $g1[0] + $g2[1]; // сторона дома 1-го матча
        $agg_away = $g1[1] + $g2[0];
        if ($agg_home > $agg_away) $winner_home = true;
        elseif ($agg_away > $agg_home) $winner_home = false;
        else {
            $hp = $ms[1]['home_pen'] !== null ? (int)$ms[1]['home_pen'] : 0;
            $ap = $ms[1]['away_pen'] !== null ? (int)$ms[1]['away_pen'] : 0;
            // во 2-м матче поля меняются: дом = сторона "away" 1-го матча
            if ($hp > $ap) $winner_home = false;
            elseif ($ap > $hp) $winner_home = true;
            else return null;
        }
        $m = $ms[0];
    }

    $win_entity = $winner_home ? (int)$m[$hcol] : (int)$m[$acol];
    if ($win_entity <= 0) return null;
    $win_mgr = $winner_home
        ? ($m['home_manager_id'] !== null ? (int)$m['home_manager_id'] : 0)
        : ($m['away_manager_id'] !== null ? (int)$m['away_manager_id'] : 0);

    $club = ($ptype === 'national_team') ? 0 : $win_entity;
    $nt   = ($ptype === 'national_team') ? $win_entity : 0;
    if ($win_mgr <= 0) $win_mgr = _pm5_trophy_coach($pdo, $ptype, $club, $nt);

    return array('club_id' => $club ?: null, 'national_team_id' => $nt ?: null,
                 'user_id' => $win_mgr ?: null);
}

/**
 * Выдать трофей победителю соревнования (идемпотентно).
 * @return bool true если трофей создан.
 */
function pm5_award_trophy($pdo, $competition_id) {
    $competition_id = (int)$competition_id;
    if ($competition_id <= 0) return false;
    pm5_trophies_ensure_schema($pdo);

    $cq = $pdo->prepare("SELECT id, name, type, participant_type, season_id, logo, trophy_image, status FROM competitions WHERE id = ?");
    $cq->execute(array($competition_id));
    $comp = $cq->fetch();
    if (!$comp) return false;

    $chk = $pdo->prepare("SELECT 1 FROM trophies WHERE competition_id = ?");
    $chk->execute(array($competition_id));
    if ($chk->fetch()) return false; // уже выдан

    $w = pm5_competition_winner($pdo, $comp);
    if (!$w) return false;

    $ins = $pdo->prepare("INSERT INTO trophies
        (competition_id, season_id, participant_type, club_id, national_team_id, user_id, comp_name, comp_type, comp_logo, trophy_image, awarded_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
    $ins->execute(array(
        $competition_id, (int)$comp['season_id'], $comp['participant_type'],
        $w['club_id'], $w['national_team_id'], $w['user_id'],
        $comp['name'], $comp['type'], $comp['logo'],
        isset($comp['trophy_image']) ? $comp['trophy_image'] : null
    ));

    // Уведомление тренеру-победителю (через PDO, без legacy $db).
    if (!empty($w['user_id'])) {
        try {
            $msg = 'Поздравляем! Ваша команда выиграла «' . $comp['name'] . '» — трофей в коллекции.';
            $pdo->prepare("INSERT INTO user_notifications (user_id, type, message, link, created_at)
                           VALUES (?, 'trophy', ?, 'hall_of_fame.php', NOW())")
                ->execute(array((int)$w['user_id'], $msg));
        } catch (Exception $ne) { /* уведомление не критично */ }
    }
    return true;
}

/** Папка с картинками трофеев. */
function pm5_trophy_image_dir() { return dirname(__FILE__) . '/../uploads/trophy/'; }

/** Доступные картинки трофеев (имена файлов в uploads/trophy/). */
function pm5_trophy_image_options() {
    $dir = pm5_trophy_image_dir();
    $out = array();
    if (is_dir($dir)) {
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            if (preg_match('~\.(png|jpg|jpeg|gif|webp|svg)$~i', $f)) $out[] = $f;
        }
    }
    sort($out);
    return $out;
}

/** Сохранить загруженную картинку трофея в uploads/trophy/. @return string|null имя файла. */
function pm5_save_trophy_image($file) {
    if (!function_exists('pm5_save_competition_logo')) return null;
    $dir = pm5_trophy_image_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return pm5_save_competition_logo($file, 'trophy', $dir);
}

/** Трофеи сборной (новейшие сверху). */
function pm5_trophies_for_nt($pdo, $nt_id) {
    pm5_trophies_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT t.*, se.name AS season_name, u.username AS coach_name
                        FROM trophies t
                        LEFT JOIN seasons se ON se.id = t.season_id
                        LEFT JOIN users u ON u.id = t.user_id
                        WHERE t.national_team_id = ?
                        ORDER BY t.season_id DESC, t.awarded_at DESC");
    $q->execute(array((int)$nt_id));
    return $q->fetchAll();
}

/** Путь к картинке трофея для <img src>: выбранный трофей → лого соревнования → ''. */
function pm5_trophy_img($t) {
    if (!empty($t['trophy_image'])) {
        return 'uploads/trophy/' . basename((string)$t['trophy_image']);
    }
    if (!empty($t['comp_logo'])) {
        if (function_exists('pm5_competition_logo_url')) return pm5_competition_logo_url($t['comp_logo'], null);
        return 'uploads/competitions/' . basename((string)$t['comp_logo']);
    }
    return '';
}

/** Трофеи клуба (новейшие сверху). */
function pm5_trophies_for_club($pdo, $club_id) {
    pm5_trophies_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT t.*, se.name AS season_name, u.username AS coach_name
                        FROM trophies t
                        LEFT JOIN seasons se ON se.id = t.season_id
                        LEFT JOIN users u ON u.id = t.user_id
                        WHERE t.club_id = ?
                        ORDER BY t.season_id DESC, t.awarded_at DESC");
    $q->execute(array((int)$club_id));
    return $q->fetchAll();
}

/** Трофеи тренера (по клубам и сборным). */
function pm5_trophies_for_user($pdo, $user_id) {
    pm5_trophies_ensure_schema($pdo);
    $q = $pdo->prepare("SELECT t.*, se.name AS season_name, c.name AS club_name, nt.name AS nt_name
                        FROM trophies t
                        LEFT JOIN seasons se ON se.id = t.season_id
                        LEFT JOIN clubs c ON c.id = t.club_id
                        LEFT JOIN national_teams nt ON nt.id = t.national_team_id
                        WHERE t.user_id = ?
                        ORDER BY t.season_id DESC, t.awarded_at DESC");
    $q->execute(array((int)$user_id));
    return $q->fetchAll();
}
