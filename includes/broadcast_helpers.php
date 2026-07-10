<?php
/**
 * Онлайн-трансляции матчей + премии за них.
 * Транслирующий выбирает матч, ссылку (VK/Twitch/YouTube) и комментаторов.
 * Премия начисляется СРАЗУ в бюджет (как видео/ИО). Лимиты за сезон (без кругов):
 *   трансляции 40 млн, комментирование 25 млн (на человека, по ролям отдельно).
 * Взаимоисключение: за один матч человек получает ИЛИ видео, ИЛИ трансляцию.
 */

require_once __DIR__ . '/io_premium_helpers.php'; // pm5_premium_credit, video reversal

if (!defined('PM5_BC_STREAM_CAP')) define('PM5_BC_STREAM_CAP', 40000000); // 40 млн/сезон
if (!defined('PM5_BC_COMM_CAP'))   define('PM5_BC_COMM_CAP', 25000000);   // 25 млн/сезон

function pm5_broadcast_ensure_schema($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS broadcasts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, match_id INT NOT NULL, streamer_user_id INT NOT NULL,
        url VARCHAR(500) NOT NULL, platform VARCHAR(20) NOT NULL DEFAULT '', season_id INT NOT NULL,
        tier ENUM('regular','playoff','final') NOT NULL DEFAULT 'regular', created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uk_match (match_id), KEY idx_streamer (streamer_user_id), KEY idx_season (season_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    $pdo->exec("CREATE TABLE IF NOT EXISTS broadcast_commentators (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, broadcast_id INT NOT NULL, user_id INT NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uk_bc (broadcast_id, user_id), KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    $pdo->exec("CREATE TABLE IF NOT EXISTS broadcast_premium_payments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, broadcast_id INT NOT NULL, user_id INT NOT NULL,
        club_id INT NOT NULL, role ENUM('streamer','commentator') NOT NULL, season_id INT NOT NULL,
        amount BIGINT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uk_broadcast_user (broadcast_id, user_id), KEY idx_user_season_role (user_id, season_id, role)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

/** Тип матча для премии: regular | playoff | final. */
function pm5_broadcast_match_tier($pdo, $match_id) {
    $q = $pdo->prepare("SELECT cr.type AS rtype, cr.name AS rname, COALESCE(c.category,'') AS category
                        FROM matches m JOIN competition_rounds cr ON cr.id = m.round_id
                        JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
    $q->execute(array((int)$match_id));
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return 'regular';
    $type = $r['rtype'];
    $name = function_exists('mb_strtolower') ? mb_strtolower((string)$r['rname'], 'UTF-8') : strtolower((string)$r['rname']);
    $cat = $r['category'];
    $is_semi = (strpos($name, '1/2') !== false || strpos($name, 'полуфинал') !== false);
    if (!$is_semi && ($type === 'final' || $type === 'ec_final' || strpos($name, 'финал') !== false)) return 'final';
    if ($cat === 'ЕК' || $cat === 'ЧМ') {
        $ko = in_array($type, array('ec_qf','ec_sf','ec_playoff','playoff','knockout'), true)
            || strpos($name, '1/8') !== false || strpos($name, '1/4') !== false || strpos($name, '1/2') !== false;
        if ($ko) return 'playoff';
    }
    return 'regular';
}

function pm5_broadcast_platform($url) {
    $u = strtolower($url);
    if (strpos($u, 'vk.') !== false || strpos($u, 'vkvideo') !== false) return 'vk';
    if (strpos($u, 'twitch') !== false) return 'twitch';
    if (strpos($u, 'youtu') !== false) return 'youtube';
    return 'other';
}

function pm5_bc_streamer_amount($tier, $has_comm) {
    $t = array(
        'regular' => array(0 => 1500000, 1 => 3000000),
        'playoff' => array(0 => 4000000, 1 => 5000000),
        'final'   => array(0 => 6000000, 1 => 8000000),
    );
    $h = $has_comm ? 1 : 0;
    return isset($t[$tier]) ? $t[$tier][$h] : $t['regular'][$h];
}
function pm5_bc_commentator_amount($tier) {
    $t = array('regular' => 3000000, 'playoff' => 4000000, 'final' => 5000000);
    return isset($t[$tier]) ? $t[$tier] : 3000000;
}

/** Сколько уже начислено пользователю за сезон в роли (руб). */
function pm5_bc_role_paid($pdo, $user_id, $season_id, $role) {
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM broadcast_premium_payments
                        WHERE user_id = ? AND season_id = ? AND role = ?");
    $q->execute(array((int)$user_id, (int)$season_id, $role));
    return (int)$q->fetchColumn();
}

/** Отменить премию за видео у пользователя по матчу (трансляция вытесняет видео). */
function pm5_bc_reverse_video($pdo, $user_id, $match_id, $by) {
    try {
        $q = $pdo->prepare("SELECT id, club_id, amount FROM video_premium_payments
                            WHERE match_id = ? AND user_id = ? AND amount > 0");
        $q->execute(array((int)$match_id, (int)$user_id));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            pm5_premium_credit($pdo, (int)$r['club_id'], -(int)$r['amount'], $by,
                'Отмена премии за видео (есть трансляция), матч #' . (int)$match_id, 'video_premium_reversal', (int)$match_id);
            $pdo->prepare("UPDATE video_premium_payments SET amount = 0 WHERE id = ?")->execute(array((int)$r['id']));
        }
    } catch (Exception $e) {}
}

/**
 * Создать трансляцию и начислить премии (идемпотентно по match — одна трансляция на матч).
 * @return array ['ok'=>bool, 'error'=>string, 'broadcast_id'=>int]
 */
function pm5_broadcast_create($pdo, $streamer_id, $match_id, $url, $commentator_ids, $changed_by = null) {
    pm5_broadcast_ensure_schema($pdo);
    $streamer_id = (int)$streamer_id; $match_id = (int)$match_id;
    $url = trim($url);
    if ($url === '' || $match_id <= 0) return array('ok'=>false, 'error'=>'Укажите матч и ссылку.', 'broadcast_id'=>0);

    $mq = $pdo->prepare("SELECT m.id, c.season_id FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
    $mq->execute(array($match_id));
    $mrow = $mq->fetch(PDO::FETCH_ASSOC);
    if (!$mrow) return array('ok'=>false, 'error'=>'Матч не найден.', 'broadcast_id'=>0);
    $season_id = (int)$mrow['season_id'];

    $ex = $pdo->prepare("SELECT id FROM broadcasts WHERE match_id = ?");
    $ex->execute(array($match_id));
    if ($ex->fetch()) return array('ok'=>false, 'error'=>'У этого матча уже есть трансляция.', 'broadcast_id'=>0);

    $tier = pm5_broadcast_match_tier($pdo, $match_id);
    $platform = pm5_broadcast_platform($url);
    $by = ($changed_by !== null) ? (int)$changed_by : $streamer_id;

    // комментаторы: уникальные, не сам транслирующий
    $comms = array();
    foreach ((array)$commentator_ids as $cid) {
        $cid = (int)$cid;
        if ($cid > 0 && $cid !== $streamer_id) $comms[$cid] = true;
    }
    $comms = array_keys($comms);
    $has_comm = count($comms) > 0;

    $pdo->prepare("INSERT INTO broadcasts (match_id, streamer_user_id, url, platform, season_id, tier, created_by, created_at)
                   VALUES (?,?,?,?,?,?,?,NOW())")
        ->execute(array($match_id, $streamer_id, $url, $platform, $season_id, $tier, $by));
    $broadcast_id = (int)$pdo->lastInsertId();

    // --- премия транслирующему ---
    $samount = pm5_bc_streamer_amount($tier, $has_comm);
    pm5_bc_pay_role($pdo, $broadcast_id, $streamer_id, $season_id, 'streamer', $samount, PM5_BC_STREAM_CAP, $match_id, $by);

    // --- комментаторы ---
    $camount = pm5_bc_commentator_amount($tier);
    foreach ($comms as $cid) {
        $pdo->prepare("INSERT IGNORE INTO broadcast_commentators (broadcast_id, user_id) VALUES (?,?)")
            ->execute(array($broadcast_id, $cid));
        pm5_bc_pay_role($pdo, $broadcast_id, $cid, $season_id, 'commentator', $camount, PM5_BC_COMM_CAP, $match_id, $by);
    }

    return array('ok'=>true, 'error'=>'', 'broadcast_id'=>$broadcast_id);
}

/** Начислить премию роли с сезонным лимитом + вытеснить видео по матчу. */
function pm5_bc_pay_role($pdo, $broadcast_id, $user_id, $season_id, $role, $amount, $cap, $match_id, $by) {
    $user_id = (int)$user_id;
    // клуб получателя
    $cu = $pdo->prepare("SELECT club_id FROM users WHERE id = ?");
    $cu->execute(array($user_id));
    $crow = $cu->fetch(PDO::FETCH_ASSOC);
    $club_id = ($crow && $crow['club_id'] !== null) ? (int)$crow['club_id'] : 0;

    // сезонный лимит роли
    $paid = pm5_bc_role_paid($pdo, $user_id, $season_id, $role);
    $remaining = $cap - $paid;
    if ($remaining <= 0) $amount = 0;
    elseif ($remaining < $amount) $amount = $remaining;

    $pdo->prepare("INSERT INTO broadcast_premium_payments (broadcast_id, user_id, club_id, role, season_id, amount, created_at)
                   VALUES (?,?,?,?,?,?,NOW())")
        ->execute(array((int)$broadcast_id, $user_id, $club_id, $role, (int)$season_id, (int)$amount));

    if ($club_id > 0) {
        // взаимоисключение: трансляция вытесняет видео этого человека за матч
        pm5_bc_reverse_video($pdo, $user_id, $match_id, $by);
        if ($amount > 0) {
            $reason = ($role === 'streamer') ? 'Премия за трансляцию, матч #' . (int)$match_id
                                             : 'Премия за комментирование, матч #' . (int)$match_id;
            pm5_premium_credit($pdo, $club_id, $amount, $by, $reason, 'broadcast_premium', (int)$broadcast_id);
        }
    }
}

/** Суммы начислений за трансляции по клубам за сезон (руб): ['stream'=>[club=>amt], 'comm'=>[club=>amt]] */
function pm5_broadcast_paid_by_club($pdo, $season_id) {
    $out = array('stream' => array(), 'comm' => array());
    try {
        $q = $pdo->prepare("SELECT club_id, role, COALESCE(SUM(amount),0) AS s FROM broadcast_premium_payments
                            WHERE season_id = ? GROUP BY club_id, role");
        $q->execute(array((int)$season_id));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = ($r['role'] === 'streamer') ? 'stream' : 'comm';
            $out[$k][(int)$r['club_id']] = (int)$r['s'];
        }
    } catch (Exception $e) {}
    return $out;
}

/** HTML встроенного плеера по ссылке (VK/Twitch/YouTube) или кнопка-фолбэк. */
function pm5_broadcast_embed($url, $platform = '') {
    $url = trim($url);
    if ($platform === '') $platform = pm5_broadcast_platform($url);
    $src = '';
    if ($platform === 'youtube') {
        $id = '';
        if (preg_match('~youtu\.be/([A-Za-z0-9_\-]+)~', $url, $m)) $id = $m[1];
        elseif (preg_match('~[?&]v=([A-Za-z0-9_\-]+)~', $url, $m)) $id = $m[1];
        elseif (preg_match('~youtube\.com/(?:live|embed|shorts)/([A-Za-z0-9_\-]+)~', $url, $m)) $id = $m[1];
        if ($id !== '') $src = 'https://www.youtube.com/embed/' . $id;
    } elseif ($platform === 'twitch') {
        $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']) : 'localhost';
        if (preg_match('~twitch\.tv/videos/(\d+)~', $url, $m)) $src = 'https://player.twitch.tv/?video=' . $m[1] . '&parent=' . $host;
        elseif (preg_match('~twitch\.tv/([A-Za-z0-9_]+)~', $url, $m)) $src = 'https://player.twitch.tv/?channel=' . $m[1] . '&parent=' . $host;
    } elseif ($platform === 'vk') {
        if (preg_match('~video(-?\d+)_(\d+)~', $url, $m)) $src = 'https://vk.com/video_ext.php?oid=' . $m[1] . '&id=' . $m[2] . '&hd=2';
    }
    if ($src === '') {
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" class="btn btn-primary">Смотреть трансляцию</a>';
    }
    return '<div style="position:relative;padding-bottom:56.25%;height:0;overflow:hidden;border-radius:10px;">'
         . '<iframe src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" '
         . 'style="position:absolute;top:0;left:0;width:100%;height:100%;border:0;" '
         . 'allow="autoplay; fullscreen; encrypted-media; picture-in-picture" allowfullscreen></iframe></div>';
}

/** Трансляция матча (для плеера). @return array|null */
function pm5_broadcast_for_match($pdo, $match_id) {
    try {
        $q = $pdo->prepare("SELECT * FROM broadcasts WHERE match_id = ? LIMIT 1");
        $q->execute(array((int)$match_id));
        $b = $q->fetch(PDO::FETCH_ASSOC);
        return $b ?: null;
    } catch (Exception $e) { return null; }
}
