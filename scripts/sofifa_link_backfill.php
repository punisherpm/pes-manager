<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('log_errors', '1');

$is_cli = (php_sapi_name() === 'cli');
$base_dir = dirname(__FILE__) . '/..';

if (!$is_cli) {
    require_once $base_dir . '/includes/auth.php';
    header('Content-Type: text/html; charset=UTF-8');
    if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role']) || $_SESSION['user']['role'] !== 'admin') {
        echo 'Доступ запрещён. Только для админа.';
        exit(1);
    }
}

require_once $base_dir . '/includes/db_old.php';

function arg_value($name, $default = null) {
    global $argv, $is_cli;
    if ($is_cli) {
        foreach ($argv as $i => $arg) {
            if ($arg === $name && isset($argv[$i + 1])) {
                return $argv[$i + 1];
            }
            if (strpos($arg, $name . '=') === 0) {
                return substr($arg, strlen($name) + 1);
            }
        }
    } else {
        $key = ltrim($name, '-');
        if (isset($_GET[$key])) {
            return $_GET[$key];
        }
    }
    return $default;
}

function has_flag($name) {
    global $argv, $is_cli;
    if ($is_cli) {
        return in_array($name, $argv, true);
    }
    $key = ltrim($name, '-');
    return isset($_GET[$key]);
}

function normalize_text($value) {
    $value = (string)$value;
    $value = trim($value);
    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value, 'UTF-8');
    } else {
        $value = strtolower($value);
    }
    // Убираем диакритику: ö→o, é→e, ü→u, etc.
    $from = array('à','á','â','ã','ä','å','æ','ç','č','ć','è','é','ê','ë','ě','ì','í','î','ï','ð','ď','ñ','ň','ń','ò','ó','ô','õ','ö','ø','ř','š','ś','ş','ù','ú','û','ü','ů','ý','ÿ','ž','ź','ż','ß','þ','đ','ł','ğ','ı');
    $to   = array('a','a','a','a','a','a','ae','c','c','c','e','e','e','e','e','i','i','i','i','d','d','n','n','n','o','o','o','o','o','o','r','s','s','s','u','u','u','u','u','y','y','z','z','z','ss','th','d','l','g','i');
    $value = str_replace($from, $to, $value);
    $value = str_replace(array('.', ',', '-', '_', '\'', '"', "\xe2\x80\x99", '`'), ' ', $value);
    $value = preg_replace('/\s+/u', ' ', $value);
    return trim($value);
}

function name_score($a, $b) {
    $a = normalize_text($a);
    $b = normalize_text($b);
    if ($a === '' || $b === '') {
        return 0;
    }

    // Точное совпадение
    if ($a === $b) {
        return 100;
    }

    similar_text($a, $b, $percent);
    $score = (int)round($percent);

    $partsA = array_filter(explode(' ', $a));
    $partsB = array_filter(explode(' ', $b));
    $lastA = end($partsA);
    $lastB = end($partsB);

    // Фамилия совпадает
    if ($lastA && $lastB && $lastA === $lastB) {
        $score = max($score, 92);
    }

    // Одно из имён — подстрока другого (короткое имя в БД, полное в Sofifa)
    if (strpos($b, $a) !== false || strpos($a, $b) !== false) {
        $score = max($score, 90);
    }

    // Любое слово из короткого имени совпадает с любым словом из длинного
    $commonWords = array_intersect($partsA, $partsB);
    if (count($commonWords) > 0) {
        // Бонус за каждое совпавшее слово длиной >= 4
        foreach ($commonWords as $w) {
            if (strlen($w) >= 4) {
                $score = max($score, 88);
            }
        }
    }

    return max(0, min(100, $score));
}

function digits_only_int($value) {
    $num = preg_replace('/[^0-9]/', '', (string)$value);
    return $num === '' ? 0 : (int)$num;
}

function parse_cm($value) {
    $n = digits_only_int($value);
    if ($n > 100 && $n < 260) {
        return $n;
    }
    return 0;
}

function parse_kg($value) {
    $n = digits_only_int($value);
    if ($n > 30 && $n < 180) {
        return $n;
    }
    return 0;
}

function http_get($url) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 PM5Bot/1.0');
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Accept: text/html,application/json;q=0.9,*/*;q=0.8', 'Referer: https://sofifa.com/'));
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $http < 200 || $http >= 300) {
        return array(false, "HTTP $http $err", null);
    }

    return array(true, '', $body);
}

function extract_sofifa_ids_from_search_html($html) {
    $ids = array();
    if (preg_match_all('~href="/player/([0-9]+)(?:/[^"]*)?"~i', $html, $m)) {
        foreach ($m[1] as $idRaw) {
            $id = intval($idRaw);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
    }
    return array_keys($ids);
}

function pick_first_present($arr, $keys, $default = '') {
    foreach ($keys as $k) {
        if (isset($arr[$k]) && $arr[$k] !== '') {
            return $arr[$k];
        }
    }
    return $default;
}

function score_candidate($playerRow, $sofifa) {
    $score = 0;
    $breakdown = array();

    $dbName = isset($playerRow['name']) ? $playerRow['name'] : '';
    $sfName = pick_first_present($sofifa, array('commonName', 'name', 'short_name', 'long_name'), '');
    if ($sfName === '' && isset($sofifa['firstName']) && isset($sofifa['lastName'])) {
        $sfName = trim($sofifa['firstName'] . ' ' . $sofifa['lastName']);
    }
    $name = name_score($dbName, $sfName);
    $nameWeighted = (int)round($name * 0.55);
    $score += $nameWeighted;
    $breakdown[] = 'name=' . $nameWeighted;

    $dbAge = intval($playerRow['age']);
    $sfAge = intval(pick_first_present($sofifa, array('age'), 0));
    if ($dbAge > 0 && $sfAge > 0) {
        $delta = abs($dbAge - $sfAge);
        if ($delta === 0) {
            $score += 18;
            $breakdown[] = 'age=18';
        } elseif ($delta === 1) {
            $score += 10;
            $breakdown[] = 'age=10';
        }
    }

    $dbNat = normalize_text(isset($playerRow['nationality']) ? $playerRow['nationality'] : '');
    $sfNat = normalize_text((string)pick_first_present($sofifa, array('country', 'nationality', 'nation', 'nationality_name'), ''));
    if ($dbNat !== '' && $sfNat !== '' && $dbNat === $sfNat) {
        $score += 10;
        $breakdown[] = 'nat=10';
    }

    $dbPos = strtoupper(trim((string)$playerRow['position']));
    $sfPos = strtoupper(trim((string)pick_first_present($sofifa, array('position', 'best_position'), '')));
    if ($dbPos !== '' && $sfPos !== '' && strpos($sfPos, str_replace('*', '', $dbPos)) !== false) {
        $score += 10;
        $breakdown[] = 'pos=10';
    }

    $dbH = parse_cm(isset($playerRow['height']) ? $playerRow['height'] : '');
    $sfH = parse_cm((string)pick_first_present($sofifa, array('height_cm', 'height'), ''));
    if ($dbH > 0 && $sfH > 0 && abs($dbH - $sfH) <= 2) {
        $score += 8;
        $breakdown[] = 'height=8';
    }

    $dbW = parse_kg(isset($playerRow['weight']) ? $playerRow['weight'] : '');
    $sfW = parse_kg((string)pick_first_present($sofifa, array('weight_kg', 'weight'), ''));
    if ($dbW > 0 && $sfW > 0 && abs($dbW - $sfW) <= 2) {
        $score += 7;
        $breakdown[] = 'weight=7';
    }

    return array(max(0, min(100, $score)), implode(',', $breakdown), $sfName);
}

function fetch_sofifa_player($id) {
    $id = intval($id);
    if ($id <= 0) {
        return array(false, 'bad_id', null);
    }

    $url = 'https://sofifa.com/player/' . $id;
    list($ok, $err, $html) = http_get($url);
    if (!$ok) {
        return array(false, $err, null);
    }

    $data = array();

    // Имя из <title> или <h1>
    if (preg_match('~<title>\s*(.+?)\s*(?:FIFA|SoFIFA|\||-|$)~iu', $html, $m)) {
        $data['name'] = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
    }

    // JSON-LD (schema.org) — содержит имя, национальность, рост, вес, дату рождения, фото
    if (preg_match('~<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>~si', $html, $m)) {
        $ld = json_decode($m[1], true);
        if (is_array($ld)) {
            if (isset($ld['name'])) $data['name'] = $ld['name'];
            if (isset($ld['nationality']['name'])) $data['country'] = $ld['nationality']['name'];
            if (isset($ld['nationality'])) {
                if (is_string($ld['nationality'])) $data['country'] = $ld['nationality'];
            }
            if (isset($ld['height'])) $data['height'] = $ld['height'];
            if (isset($ld['weight'])) $data['weight'] = $ld['weight'];
            if (isset($ld['birthDate'])) {
                $ts = strtotime($ld['birthDate']);
                if ($ts) {
                    $data['age'] = (int)floor((time() - $ts) / 31557600);
                }
            }
        }
    }

    // Возраст из текста страницы (разные форматы Sofifa)
    if (!isset($data['age']) || $data['age'] <= 0) {
        // "Age 29" или "age\n29" или "(29)"
        if (preg_match('~[Aa]ge\s*[\s:]\s*(\d{1,2})~', $html, $m)) {
            $data['age'] = intval($m[1]);
        } elseif (preg_match('~(\d{1,2})\s*y(?:ears?\s*old|r)~i', $html, $m)) {
            $data['age'] = intval($m[1]);
        } elseif (preg_match('~\((\d{2})\)~', $html, $m)) {
            $data['age'] = intval($m[1]);
        }
    }

    // Дата рождения из мета-тегов или текста: "Jun 3, 1992" и подобные
    if (!isset($data['age']) || $data['age'] <= 0) {
        if (preg_match('~(?:Born|DOB|Date of Birth|birthday)[^<]{0,30}(\w+ \d{1,2},?\s*\d{4})~i', $html, $m)) {
            $ts2 = strtotime($m[1]);
            if ($ts2) {
                $data['age'] = (int)floor((time() - $ts2) / 31557600);
            }
        }
    }

    // Позиция
    if (preg_match_all('~<span[^>]*class="[^"]*pos[^"]*"[^>]*>\s*([A-Z]{2,4})\s*</span>~i', $html, $m)) {
        $data['position'] = $m[1][0];
    }

    if (empty($data['name'])) {
        return array(false, 'no_name_parsed', null);
    }

    return array(true, '', $data);
}


function table_exists($db, $tableName) {
    $tableName = mysql_real_escape_string($tableName, $db);
    $res = mysql_query("SHOW TABLES LIKE '" . $tableName . "'", $db);
    return ($res && mysql_num_rows($res) > 0);
}

function ensure_mapping_table($db) {
    $sql = "
    CREATE TABLE IF NOT EXISTS player_external_ids (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        player_id INT NOT NULL,
        source VARCHAR(32) NOT NULL,
        external_id INT NOT NULL,
        confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
        method VARCHAR(32) NOT NULL DEFAULT 'auto',
        matched_name VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_player_source (player_id, source),
        KEY idx_player (player_id),
        KEY idx_source_external (source, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ";
    $ok = mysql_query($sql, $db);
    // Fix: drop wrong unique key if exists
    mysql_query("ALTER TABLE player_external_ids DROP INDEX uniq_source_external", $db);
    return $ok;
}

function out($msg) {
    global $is_cli;
    if ($is_cli) {
        echo $msg . "\n";
    } else {
        echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "<br>\n";
        if (ob_get_level()) ob_flush();
        flush();
    }
}

function err($msg) {
    global $is_cli;
    if ($is_cli) {
        fwrite(STDERR, $msg . "\n");
    } else {
        echo "<b style='color:red'>" . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "</b><br>\n";
        if (ob_get_level()) ob_flush();
        flush();
    }
}

// Обработка ручного подтверждения (POST)
if (!$is_cli && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $action = $_POST['action'];
    $pid = intval($_POST['player_id']);
    $eid = intval($_POST['external_id']);
    $conf = intval($_POST['confidence']);
    $mname = isset($_POST['matched_name']) ? $_POST['matched_name'] : '';

    if (($action === 'approve' || $action === 'manual') && $pid > 0 && $eid > 0) {
        $safeName = mysql_real_escape_string($mname, $db);
        $method = ($action === 'manual') ? 'manual' : 'manual';
        $ins = mysql_query("REPLACE INTO player_external_ids (player_id, source, external_id, confidence, method, matched_name) VALUES ($pid, 'sofifa', $eid, $conf, '$method', '$safeName')", $db);
        if ($ins) {
            // также обновим players.id_sofifa, чтобы import_csv.php мог по нему матчить
            @mysql_query("UPDATE players SET id_sofifa = $eid WHERE id = $pid", $db);
            echo json_encode(array('ok' => true));
        } else {
            echo json_encode(array('ok' => false, 'error' => mysql_error($db)));
        }
    } elseif ($action === 'reject' && $pid > 0) {
        $ins = mysql_query("REPLACE INTO player_external_ids (player_id, source, external_id, confidence, method, matched_name) VALUES ($pid, 'sofifa', 0, 0, 'rejected', '')", $db);
        if ($ins) {
            echo json_encode(array('ok' => true));
        } else {
            echo json_encode(array('ok' => false, 'error' => mysql_error($db)));
        }
    } else {
        echo json_encode(array('ok' => false, 'error' => 'bad params'));
    }
    exit;
}

if (!$is_cli) {
    echo "<html><head><meta charset='UTF-8'><title>Sofifa Backfill</title></head><body style='font-family:monospace;background:#0a0a0a;color:#e0e0e0;padding:20px;'>";
    echo "<h2 style='color:#b5ff3b'>Sofifa Link Backfill</h2>";
    if (ob_get_level()) ob_flush();
    flush();
}

$limit = intval(arg_value('--limit', 100));
if ($limit <= 0) {
    $limit = 100;
}
$threshold = intval(arg_value('--threshold', 65));
if ($threshold < 1 || $threshold > 100) {
    $threshold = 65;
}
$apply = has_flag('--apply-auto');
$initTable = has_flag('--init-table');
$debug = has_flag('--debug');
$reviewThreshold = intval(arg_value('--review-threshold', 40));

if (!table_exists($db, 'player_external_ids')) {
    if (!$initTable) {
        err("Table player_external_ids does not exist. Add init-table param first.");
        exit(1);
    }
}

if ($initTable) {
    if (!ensure_mapping_table($db)) {
        err("Failed to create player_external_ids: " . mysql_error($db));
        exit(1);
    }
    out("Table player_external_ids is ready");
}

$includeRejected = has_flag('--include-rejected');
$whereClause = $includeRejected
    ? "WHERE (pe.id IS NULL OR pe.method = 'rejected')"
    : "WHERE pe.id IS NULL";

$clubId = intval(arg_value('--club-id', 0));
if ($clubId > 0) {
    $whereClause .= " AND p.club_id = " . $clubId;
}

$sqlPlayers = "
SELECT p.id, p.name, p.age, p.nationality, p.height, p.weight, p.position
FROM players p
LEFT JOIN player_external_ids pe
       ON pe.player_id = p.id AND pe.source = 'sofifa'
$whereClause
ORDER BY p.id ASC
LIMIT " . intval($limit);

if ($debug) {
    out("[debug] SQL where: $whereClause, limit=$limit");
}
if ($clubId > 0) {
    out("[info] Фильтр по club_id=" . $clubId);
}

$resPlayers = mysql_query($sqlPlayers, $db);
if (!$resPlayers) {
    err("players query failed: " . mysql_error($db));
    exit(1);
}

$total = 0;
$linked = 0;
$needsReview = 0;
$errors = 0;
$reviewItems = array();

while ($player = mysql_fetch_assoc($resPlayers)) {
    $total++;
    $queryName = trim((string)$player['name']);
    if ($queryName === '') {
        out("[skip] player_id=" . intval($player['id']) . " empty name");
        $needsReview++;
        continue;
    }

    $searchUrl = 'https://sofifa.com/players?keyword=' . rawurlencode($queryName);
    list($okSearch, $errSearch, $searchBody) = http_get($searchUrl);
    if (!$okSearch) {
        out("[error] player_id=" . intval($player['id']) . " search failed: " . $errSearch);
        $errors++;
        continue;
    }

    $candidateIds = extract_sofifa_ids_from_search_html($searchBody);
    if (!$candidateIds) {
        if ($debug) {
            out("[debug] search URL: " . $searchUrl);
            out("[debug] response length: " . strlen($searchBody));
        }
        out("[review] player_id=" . intval($player['id']) . " no candidates for `" . $queryName . "` — manual ID needed");
        $needsReview++;
        $reviewItems[] = array(
            'player_id' => intval($player['id']),
            'player_name' => $queryName,
            'sofifa_id' => 0,
            'sofifa_name' => '(нет кандидатов)',
            'score' => 0,
            'breakdown' => 'no candidates from search'
        );
        continue;
    }

    $best = null;
    $bestScore = -1;
    $bestBreakdown = '';
    $bestName = '';

    if ($debug) {
        out("[debug] found " . count($candidateIds) . " candidate IDs: " . implode(', ', array_slice($candidateIds, 0, 12)));
    }

    $candidateIds = array_slice($candidateIds, 0, 12);
    foreach ($candidateIds as $candId) {
        list($okCand, $errCand, $candData) = fetch_sofifa_player($candId);
        if (!$okCand) {
            if ($debug) {
                out("[debug] fetch_sofifa_player($candId) failed: " . $errCand);
            }
            continue;
        }

        if ($debug) {
            $parsedAge = isset($candData['age']) ? $candData['age'] : 'N/A';
            $parsedPos = isset($candData['position']) ? $candData['position'] : 'N/A';
            $parsedNat = isset($candData['country']) ? $candData['country'] : 'N/A';
            out("[debug] sofifa_id=$candId parsed: name=" . (isset($candData['name']) ? $candData['name'] : '?') . " age=$parsedAge nat=$parsedNat pos=$parsedPos");
        }

        list($score, $breakdown, $sfName) = score_candidate($player, $candData);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = intval($candId);
            $bestBreakdown = $breakdown;
            $bestName = $sfName;
        }
    }

    if ($best === null) {
        out("[review] player_id=" . intval($player['id']) . " no parsable candidates — manual ID needed");
        $needsReview++;
        $reviewItems[] = array(
            'player_id' => intval($player['id']),
            'player_name' => $queryName,
            'sofifa_id' => 0,
            'sofifa_name' => '(не распарсилось)',
            'score' => 0,
            'breakdown' => 'candidates returned but no usable data'
        );
        continue;
    }

    $line = "[match] player_id=" . intval($player['id']) . " `" . $queryName . "` => sofifa_id=" . $best . " `" . $bestName . "` score=" . $bestScore . " (" . $bestBreakdown . ")";

    if ($bestScore >= $threshold) {
        if ($apply) {
            $pid = intval($player['id']);
            $eid = intval($best);
            $conf = intval($bestScore);
            $safeName = mysql_real_escape_string((string)$bestName, $db);
            $ins = mysql_query("INSERT INTO player_external_ids (player_id, source, external_id, confidence, method, matched_name) VALUES ($pid, 'sofifa', $eid, $conf, 'auto', '$safeName')", $db);
            if ($ins) {
                $linked++;
                out($line . " [APPLIED]");
            } else {
                $errors++;
                out($line . " [DB_ERROR: " . mysql_error($db) . "]");
            }
        } else {
            $linked++;
            out($line . " [DRY-RUN]");
        }
    } elseif ($bestScore >= $reviewThreshold) {
        $needsReview++;
        $reviewItems[] = array(
            'player_id' => intval($player['id']),
            'player_name' => $queryName,
            'sofifa_id' => $best,
            'sofifa_name' => $bestName,
            'score' => $bestScore,
            'breakdown' => $bestBreakdown
        );
        out($line . " [PENDING REVIEW]");
    } else {
        $needsReview++;
        $reviewItems[] = array(
            'player_id' => intval($player['id']),
            'player_name' => $queryName,
            'sofifa_id' => $best,
            'sofifa_name' => $bestName,
            'score' => $bestScore,
            'breakdown' => $bestBreakdown . ' (low score)'
        );
        out($line . " [LOW SCORE — manual ID needed]");
    }

    usleep(250000);
}

out("");
out("Done: total=$total linked_or_candidate=$linked review=$needsReview errors=$errors");
if (!$apply) {
    out("Dry run mode. Add apply-auto param to persist links >= threshold.");
}

if (!$is_cli && count($reviewItems) > 0) {
    echo "<hr style='border-color:#333;margin:20px 0'>";
    echo "<h3 style='color:#ffb347'>Review: " . count($reviewItems) . " matches need confirmation</h3>";
    echo "<table style='border-collapse:collapse;width:100%;margin-top:10px'>";
    echo "<tr style='color:#b5ff3b;border-bottom:1px solid #333'>";
    echo "<th style='padding:8px;text-align:left'>DB Player</th>";
    echo "<th style='padding:8px;text-align:left'>Sofifa Match</th>";
    echo "<th style='padding:8px;text-align:center'>Score</th>";
    echo "<th style='padding:8px;text-align:left'>Breakdown</th>";
    echo "<th style='padding:8px;text-align:left'>Photo</th>";
    echo "<th style='padding:8px;text-align:center'>Action</th>";
    echo "</tr>";

    foreach ($reviewItems as $ri) {
        $pid = intval($ri['player_id']);
        $eid = intval($ri['sofifa_id']);
        $conf = intval($ri['score']);
        $pname = htmlspecialchars($ri['player_name'], ENT_QUOTES, 'UTF-8');
        $sname = htmlspecialchars($ri['sofifa_name'], ENT_QUOTES, 'UTF-8');
        $bd = htmlspecialchars($ri['breakdown'], ENT_QUOTES, 'UTF-8');
        $photoUrl = "https://cdn.sofifa.net/players/" . substr(str_pad((string)$eid, 6, '0', STR_PAD_LEFT), 0, 3) . "/" . substr(str_pad((string)$eid, 6, '0', STR_PAD_LEFT), 3) . "/26_120.png";

        echo "<tr id='row-$pid' style='border-bottom:1px solid #222'>";
        echo "<td style='padding:8px'><b>$pname</b><br><small style='color:#888'>id=$pid</small></td>";
        echo "<td style='padding:8px'><a href='https://sofifa.com/player/$eid' target='_blank' style='color:#7ecfff'>$sname</a><br><small style='color:#888'>sofifa=$eid</small></td>";
        echo "<td style='padding:8px;text-align:center;font-size:18px;" . ($conf >= 65 ? "color:#b5ff3b" : "color:#ffb347") . "'>$conf</td>";
        echo "<td style='padding:8px;color:#aaa'>$bd</td>";
        echo "<td style='padding:8px'><img src='$photoUrl' style='height:60px;border-radius:4px' onerror=\"this.src='data:image/svg+xml,<svg/>';\"></td>";
        echo "<td style='padding:8px;text-align:center;white-space:nowrap'>";
        if ($eid > 0) {
            echo "<button onclick=\"doAction('approve',$pid,$eid,$conf,'$sname')\" style='background:#2d5a1e;color:#b5ff3b;border:1px solid #b5ff3b;padding:6px 14px;cursor:pointer;border-radius:4px;margin:2px'>Yes</button> ";
        }
        echo "<button onclick=\"doAction('reject',$pid,0,0,'')\" style='background:#5a1e1e;color:#ff6b6b;border:1px solid #ff6b6b;padding:6px 14px;cursor:pointer;border-radius:4px;margin:2px'>No</button>";
        echo "<br><input type='number' id='manual-$pid' placeholder='sofifa_id' style='width:110px;background:#1a1a1a;color:#fff;border:1px solid #555;padding:4px;margin-top:6px'>";
        echo " <button onclick=\"doManual($pid)\" style='background:#1e3a5a;color:#7ecfff;border:1px solid #7ecfff;padding:6px 10px;cursor:pointer;border-radius:4px;margin-left:4px'>Применить</button>";
        echo "</td></tr>";
    }
    echo "</table>";

    echo "<script>
function doAction(action, pid, eid, conf, mname) {
    var row = document.getElementById('row-' + pid);
    var xhr = new XMLHttpRequest();
    xhr.open('POST', window.location.pathname, true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            var resp;
            try { resp = JSON.parse(xhr.responseText); } catch(e) { resp = {ok:false}; }
            if (resp.ok) {
                row.style.opacity = '0.4';
                var btns = row.getElementsByTagName('button');
                for (var i = 0; i < btns.length; i++) btns[i].disabled = true;
                var label = action === 'approve' ? 'APPROVED' : 'REJECTED';
                var color = action === 'approve' ? '#b5ff3b' : '#ff6b6b';
                btns[0].parentNode.innerHTML = '<b style=\"color:' + color + '\">' + label + '</b>';
            } else {
                alert('Error: ' + (resp.error || 'unknown'));
            }
        }
    };
    xhr.send('action=' + action + '&player_id=' + pid + '&external_id=' + eid + '&confidence=' + conf + '&matched_name=' + encodeURIComponent(mname));
}
function doManual(pid) {
    var inp = document.getElementById('manual-' + pid);
    var eid = parseInt(inp.value, 10);
    if (!eid || eid <= 0) { alert('Введи корректный sofifa_id'); return; }
    doAction('manual', pid, eid, 100, 'manual');
}
</script>";
}

if (!$is_cli) {
    echo "</body></html>";
}
