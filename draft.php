<?php
// ---- SOFIFA PROXY (same-origin, no CORS) ----
// Works even on older PHP (5.3+): no ?? / [] and no http_response_code().
if (isset($_GET['proxy']) && $_GET['proxy'] === '1') {
  header('Content-Type: application/json; charset=utf-8');
  header('Access-Control-Allow-Origin: *');

  $url = isset($_GET['url']) ? $_GET['url'] : '';

  // allow only sofifa player pages
  if (!preg_match('~^https?://sofifa\.com/player/\d+~i', $url)) {
    header('HTTP/1.1 400 Bad Request');
    echo json_encode(array('error' => 'Bad URL'));
    exit;
  }

  if (!function_exists('curl_init')) {
    header('HTTP/1.1 500 Internal Server Error');
    echo json_encode(array('error' => 'cURL is not enabled on server'));
    exit;
  }

  // Принудительный hl=en-US в URL — иначе Sofifa может отдать локализованную
  // страницу (нидерландскую/русскую/...), и парсер статов отвалится.
  $url_parts = parse_url($url);
  $query = array();
  if (isset($url_parts['query'])) parse_str($url_parts['query'], $query);
  $query['hl'] = 'en-US';
  $url_parts['query'] = http_build_query($query);
  $scheme = isset($url_parts['scheme']) ? $url_parts['scheme'] : 'https';
  $host = isset($url_parts['host']) ? $url_parts['host'] : 'sofifa.com';
  $path = isset($url_parts['path']) ? $url_parts['path'] : '/';
  $enforced_url = $scheme . '://' . $host . $path . '?' . $url_parts['query'];

  $ch = curl_init($enforced_url);
  curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_ENCODING       => '',
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => array(
      'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
      'Accept-Language: en-US,en;q=0.9',
      'Cache-Control: no-cache',
      'Pragma: no-cache',
      'Referer: https://sofifa.com/'
    ),
  ));

  $html = curl_exec($ch);
  $curlErr = curl_error($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($html === false || $httpCode >= 400) {
    header('HTTP/1.1 502 Bad Gateway');
    echo json_encode(array(
      'error' => 'Fetch failed',
      'http_code' => $httpCode,
      'curl_error' => $curlErr,
    ));
    exit;
  }

  echo json_encode(array('contents' => $html));
  exit;
}
?>
<?php
// ---- IMAGE PROXY (for sofifa CDN images, avoids hotlink/CSP issues) ----
// Делает fallback по версиям FIFA/FC: 26 → 25 → 24 → ... → 10.
// Если игрока нет в текущей версии (FC26), берёт фото из предыдущих.
// Найденный результат кэшируется на диск, чтобы не дёргать Sofifa повторно.
if (isset($_GET['img']) && $_GET['img'] === '1') {
  $imgUrl = isset($_GET['url']) ? $_GET['url'] : '';

  // allow only sofifa CDN player images
  if (!preg_match('~^https?://cdn\.sofifa\.net/players/(\d+)/(\d+)/(\d+)_(\d+)\.(png|jpg|jpeg|webp)$~i', $imgUrl, $m)) {
    header('HTTP/1.1 400 Bad Request');
    exit;
  }

  if (!function_exists('curl_init')) {
    header('HTTP/1.1 500 Internal Server Error');
    exit;
  }

  $aaa     = $m[1];
  $bbb     = $m[2];
  $reqVer  = (int)$m[3];
  $size    = (int)$m[4];
  $ext     = strtolower($m[5]);
  $sofifaId = $aaa . $bbb;

  // Кэш: img/players/sofifa_cache/<sofifa_id>_<size>.png
  $cacheDir  = __DIR__ . '/img/players/sofifa_cache';
  $cacheFile = $cacheDir . '/' . $sofifaId . '_' . $size . '.png';
  $missFile  = $cacheDir . '/' . $sofifaId . '_' . $size . '.miss';
  if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0775, true); }

  // Hit
  if (is_file($cacheFile)) {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=86400');
    readfile($cacheFile);
    exit;
  }

  // Miss-маркер: фото не нашлось ни в одной версии. Чтобы не долбить Sofifa каждую загрузку.
  // Перепроверка раз в неделю — вдруг добавят.
  if (is_file($missFile) && (time() - filemtime($missFile) < 7 * 86400)) {
    $defaultPath = __DIR__ . '/img/players/default.png';
    if (is_file($defaultPath)) {
      header('Content-Type: image/png');
      header('Cache-Control: public, max-age=3600');
      readfile($defaultPath);
      exit;
    }
    header('HTTP/1.1 502 Bad Gateway');
    exit;
  }

  $tryFetch = function($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_ENCODING       => '',
      CURLOPT_TIMEOUT        => 8,
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0 Safari/537.36',
      CURLOPT_HTTPHEADER     => array(
        'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
        'Accept-Language: ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7',
        'Referer: https://sofifa.com/'
      ),
    ));
    $bin = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $eff  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    $placeholder = (stripos($eff, '/player_0.png') !== false);
    return array('bin' => $bin, 'code' => $code, 'placeholder' => $placeholder);
  };

  // Fallback по версиям: запрошенная → 26 → 25 → ... → 10.
  $versions = array($reqVer);
  for ($v = 26; $v >= 10; $v--) {
    if ($v !== $reqVer) $versions[] = $v;
  }

  $found = null;
  foreach ($versions as $ver) {
    $tryUrl = "https://cdn.sofifa.net/players/$aaa/$bbb/{$ver}_{$size}.$ext";
    $res = $tryFetch($tryUrl);
    if ($res['bin'] !== false && $res['code'] < 400 && !$res['placeholder']) {
      $found = $res['bin'];
      break;
    }
  }

  if ($found === null) {
    // Записываем miss-маркер чтобы не повторять полный обход чаще раза в неделю.
    @file_put_contents($missFile, (string)time());
    $defaultPath = __DIR__ . '/img/players/default.png';
    if (is_file($defaultPath)) {
      header('Content-Type: image/png');
      header('Cache-Control: public, max-age=3600');
      readfile($defaultPath);
      exit;
    }
    header('HTTP/1.1 502 Bad Gateway');
    exit;
  }

  // Сохраняем в кэш.
  @file_put_contents($cacheFile, $found);
  // Если ранее был miss — удаляем его, теперь фото есть.
  if (is_file($missFile)) { @unlink($missFile); }

  header('Content-Type: image/png');
  header('Cache-Control: public, max-age=86400');
  echo $found;
  exit;
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Draft — PM5 Converter</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
  <style>
/* ═══════════════════════════════════════════════
   DESIGN SYSTEM — TOKENS
   ═══════════════════════════════════════════════ */
:root {
  --bg-page: #05060a;
  --bg-elevated: #101320;
  --bg-elevated-soft: #151827;
  --bg-glass: rgba(16, 19, 32, 0.55);
  --bg-glass-strong: rgba(16, 19, 32, 0.78);
  --border-subtle: rgba(255, 255, 255, 0.06);
  --border-glow: rgba(181, 255, 59, 0.25);
  --text-main: #f5f7ff;
  --text-muted: #8b90a0;
  --accent: #b5ff3b;
  --accent-soft: rgba(181, 255, 59, 0.18);
  --accent-glow: rgba(181, 255, 59, 0.08);
  --danger: #ff5c5c;
  --danger-soft: rgba(255, 92, 92, 0.12);
  --warn: #fbbf24;

  --shadow-deep: 0 24px 80px rgba(0, 0, 0, 0.6);
  --shadow-card: 0 8px 32px rgba(0, 0, 0, 0.4);
  --shadow-accent: 0 4px 30px rgba(181, 255, 59, 0.08);

  --radius-xl: 24px;
  --radius-lg: 18px;
  --radius-md: 12px;
  --radius-sm: 8px;
  --radius-pill: 999px;

  --ease-out: cubic-bezier(0.22, 1, 0.36, 1);
  --ease-spring: cubic-bezier(0.34, 1.56, 0.64, 1);

  --font-display: 'Outfit', system-ui, sans-serif;
  --font-mono: 'JetBrains Mono', monospace;
}

/* ═══════════════════════════════════════════════
   RESET & BASE
   ═══════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; }
body {
  font-family: var(--font-display);
  background: var(--bg-page);
  color: var(--text-main);
  overflow-x: hidden;
  -webkit-font-smoothing: antialiased;
}

/* ═══════════════════════════════════════════════
   AMBIENT BACKGROUND
   ═══════════════════════════════════════════════ */
.ambient {
  position: fixed;
  inset: 0;
  z-index: 0;
  pointer-events: none;
  overflow: hidden;
}
.ambient::before {
  content: '';
  position: absolute;
  top: -30vh;
  left: -20vw;
  width: 80vw;
  height: 80vh;
  background: radial-gradient(ellipse, rgba(181,255,59,0.04) 0%, transparent 70%);
  animation: drift 18s ease-in-out infinite alternate;
}
.ambient::after {
  content: '';
  position: absolute;
  bottom: -20vh;
  right: -15vw;
  width: 60vw;
  height: 60vh;
  background: radial-gradient(ellipse, rgba(16,19,32,0.7) 0%, transparent 70%);
  animation: drift 22s ease-in-out infinite alternate-reverse;
}
@keyframes drift {
  0% { transform: translate(0, 0) scale(1); }
  100% { transform: translate(60px, 40px) scale(1.08); }
}

/* Noise grain overlay */
.grain {
  position: fixed;
  inset: 0;
  z-index: 1;
  pointer-events: none;
  opacity: 0.025;
  background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size: 128px;
}

/* ═══════════════════════════════════════════════
   PAGE STRUCTURE
   ═══════════════════════════════════════════════ */
.page {
  position: relative;
  z-index: 2;
  min-height: 100vh;
  display: flex;
  flex-direction: column;
}

/* ═══════════════════════════════════════════════
   TOPBAR
   ═══════════════════════════════════════════════ */
.topbar {
  position: sticky;
  top: 0;
  z-index: 100;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 40px;
  height: 60px;
  backdrop-filter: blur(30px) saturate(1.4);
  -webkit-backdrop-filter: blur(30px) saturate(1.4);
  background: rgba(5, 6, 10, 0.7);
  border-bottom: 1px solid var(--border-subtle);
}
.logo {
  display: flex;
  align-items: center;
  gap: 10px;
  font-weight: 700;
  font-size: 15px;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--text-muted);
  transition: color 0.3s var(--ease-out);
}
.logo:hover { color: var(--text-main); }
.logo-mark {
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: linear-gradient(135deg, var(--accent), #78c81f);
  display: grid;
  place-items: center;
  font-size: 11px;
  font-weight: 800;
  color: #05060a;
  letter-spacing: -0.02em;
  box-shadow: 0 0 20px rgba(181,255,59,0.15);
}
.topbar-tag {
  font-family: var(--font-mono);
  font-size: 10px;
  font-weight: 500;
  color: var(--accent);
  padding: 3px 8px;
  border-radius: var(--radius-pill);
  border: 1px solid rgba(181,255,59,0.2);
  background: rgba(181,255,59,0.06);
  letter-spacing: 0.04em;
}

/* ═══════════════════════════════════════════════
   MAIN CONTENT
   ═══════════════════════════════════════════════ */
.main-layout {
  max-width: 1200px;
  width: 100%;
  margin: 0 auto;
  padding: 32px 24px 60px;
  animation: fadeUp 0.6s var(--ease-out) both;
}
@keyframes fadeUp {
  from { opacity: 0; transform: translateY(20px); }
  to { opacity: 1; transform: translateY(0); }
}

/* ═══════════════════════════════════════════════
   HERO / CONVERTER
   ═══════════════════════════════════════════════ */
.hero-section {
  text-align: center;
  margin-bottom: 40px;
}
.hero-title {
  font-size: clamp(28px, 4vw, 42px);
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1.15;
  margin-bottom: 10px;
  background: linear-gradient(135deg, var(--text-main) 30%, var(--accent) 100%);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
}
.hero-sub {
  font-size: 14px;
  color: var(--text-muted);
  font-weight: 400;
  margin-bottom: 28px;
}

.draft-hint {
  max-width: 680px;
  margin: 0 auto 18px;
  padding: 11px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(251, 191, 36, 0.32);
  background: rgba(251, 191, 36, 0.08);
  color: #f3d68a;
  font-size: 13px;
  font-weight: 500;
  line-height: 1.45;
  text-align: center;
}

.converter-bar {
  max-width: 680px;
  margin: 0 auto;
  position: relative;
}
.converter-inner {
  display: flex;
  gap: 0;
  align-items: stretch;
  background: var(--bg-glass-strong);
  backdrop-filter: blur(20px);
  -webkit-backdrop-filter: blur(20px);
  border-radius: 60px;
  border: 1px solid var(--border-subtle);
  padding: 5px;
  box-shadow: var(--shadow-card), inset 0 1px 0 rgba(255,255,255,0.04);
  transition: border-color 0.4s var(--ease-out), box-shadow 0.4s var(--ease-out);
}
.converter-inner:focus-within {
  border-color: var(--border-glow);
  box-shadow: var(--shadow-card), var(--shadow-accent), inset 0 1px 0 rgba(255,255,255,0.04);
}

.converter-inner input[type="text"] {
  flex: 1;
  min-width: 0;
  padding: 14px 22px;
  border-radius: 56px;
  border: none;
  background: transparent;
  color: var(--text-main);
  font-family: var(--font-display);
  font-size: 15px;
  font-weight: 400;
  outline: none;
}
.converter-inner input::placeholder {
  color: rgba(139, 144, 160, 0.7);
  font-weight: 300;
}

.convert-btn {
  flex-shrink: 0;
  padding: 14px 28px;
  border-radius: 56px;
  border: none;
  cursor: pointer;
  font-family: var(--font-display);
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: #05060a;
  background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 40%, #78c81f 100%);
  box-shadow: 0 4px 20px rgba(181,255,59,0.2);
  transition: transform 0.2s var(--ease-spring), box-shadow 0.3s var(--ease-out);
  position: relative;
  overflow: hidden;
}
.convert-btn::after {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(135deg, transparent 30%, rgba(255,255,255,0.2) 100%);
  opacity: 0;
  transition: opacity 0.3s;
}
.convert-btn:hover {
  transform: scale(1.03);
  box-shadow: 0 6px 30px rgba(181,255,59,0.3);
}
.convert-btn:hover::after { opacity: 1; }
.convert-btn:active { transform: scale(0.98); }

/* Loader */
.loader-overlay {
  display: none;
  justify-content: center;
  align-items: center;
  gap: 10px;
  margin-top: 20px;
  font-size: 13px;
  font-weight: 400;
  color: var(--text-muted);
  animation: fadeUp 0.3s var(--ease-out);
}
.loader-spinner {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 2px solid rgba(181,255,59,0.15);
  border-top-color: var(--accent);
  animation: spin 0.7s linear infinite;
}
@keyframes spin { to { transform: rotate(360deg); } }

/* ═══════════════════════════════════════════════
   PLAYER LAYOUT — TWO COLUMNS
   ═══════════════════════════════════════════════ */
.player-layout {
  display: flex;
  gap: 20px;
  align-items: flex-start;
  animation: fadeUp 0.5s var(--ease-out) 0.1s both;
}

/* LEFT PANEL — PLAYER CARD */
.player-left {
  flex: 0 0 38%;
  max-width: 38%;
  display: flex;
  flex-direction: column;
  gap: 16px;
  position: sticky;
  top: 80px;
}

.card {
  background: var(--bg-glass-strong);
  backdrop-filter: blur(24px);
  -webkit-backdrop-filter: blur(24px);
  border-radius: var(--radius-xl);
  border: 1px solid var(--border-subtle);
  padding: 22px;
  box-shadow: var(--shadow-card);
  position: relative;
  overflow: hidden;
  transition: border-color 0.4s var(--ease-out);
}
.card::before {
  content: '';
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 1px;
  background: linear-gradient(90deg, transparent 0%, rgba(181,255,59,0.2) 50%, transparent 100%);
}
.card:hover {
  border-color: rgba(255,255,255,0.1);
}

/* Photo & club row */
.photo-club-box {
  display: flex;
  gap: 14px;
  margin-bottom: 6px;
}
.player-photo, .club-logo {
  width: 110px;
  height: 140px;
  border-radius: var(--radius-lg);
  object-fit: cover;
  background: linear-gradient(145deg, #1d2235, #0b0d18);
  border: 1px solid rgba(255, 255, 255, 0.08);
  transition: transform 0.4s var(--ease-out), box-shadow 0.4s var(--ease-out);
}
.player-photo:hover, .club-logo:hover {
  transform: scale(1.03);
  box-shadow: 0 8px 32px rgba(0,0,0,0.5);
}

/* Player name */
.player-info h2 {
  font-size: 22px;
  font-weight: 700;
  letter-spacing: -0.01em;
  margin-bottom: 14px;
  line-height: 1.2;
}

/* Meta grid */
.player-meta-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 2px;
}
.player-meta-item {
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  font-size: 12px;
  color: var(--text-muted);
  line-height: 1.5;
  transition: background 0.25s var(--ease-out);
}
.player-meta-item:hover {
  background: rgba(255,255,255,0.03);
}
.player-meta-item strong {
  display: block;
  font-weight: 500;
  font-size: 10px;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  color: var(--accent);
  margin-bottom: 2px;
}

/* Abilities tags */
.abilities-card {
  padding: 14px 16px;
  border-radius: var(--radius-lg);
  background: var(--accent-glow);
  border: 1px solid var(--border-glow);
  position: relative;
}
.abilities-card::before {
  content: '';
  position: absolute;
  top: 0; left: 0; right: 0;
  height: 1px;
  background: linear-gradient(90deg, transparent, rgba(181,255,59,0.3), transparent);
}
.abilities-inline-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  list-style: none;
}
.abilities-inline-list li {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 5px 10px;
  border-radius: var(--radius-pill);
  border: 1px solid rgba(181, 255, 59, 0.35);
  background: rgba(5, 6, 10, 0.8);
  font-size: 11px;
  font-weight: 500;
  color: var(--text-main);
  transition: all 0.25s var(--ease-out);
  cursor: default;
}
.abilities-inline-list li span {
  color: var(--accent);
  font-size: 10px;
}
.abilities-inline-list li:hover {
  background: rgba(181, 255, 59, 0.12);
  border-color: rgba(181, 255, 59, 0.6);
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(181,255,59,0.1);
}

/* Draft action bar */
.draft-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 16px;
  border-radius: var(--radius-lg);
  background: linear-gradient(135deg, rgba(181,255,59,0.06), rgba(5,6,10,0.6));
  border: 1px solid var(--border-glow);
}
.draft-price { display: flex; flex-direction: column; gap: 2px; min-width: 100px; }
.draft-price-label {
  font-size: 10px;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  color: var(--text-muted);
}
.draft-price-value {
  font-family: var(--font-display);
  font-size: 16px;
  font-weight: 700;
  color: var(--text-main);
}

.draft-btn {
  font-family: var(--font-display);
  padding: 10px 16px;
  border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.04);
  color: var(--text-main);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.25s var(--ease-out);
}
.draft-btn:hover {
  transform: translateY(-1px);
  border-color: rgba(255,255,255,0.15);
}
.draft-btn.primary {
  border-color: rgba(181,255,59,0.3);
  background: rgba(181,255,59,0.1);
  color: var(--accent);
}
.draft-btn.primary:hover {
  border-color: rgba(181,255,59,0.55);
  box-shadow: 0 4px 20px rgba(181,255,59,0.12);
  background: rgba(181,255,59,0.16);
}
.draft-btn.primary:disabled {
  opacity: 0.4;
  cursor: not-allowed;
  transform: none;
  box-shadow: none;
}
.draft-btn.danger {
  border-color: rgba(255,92,92,0.35);
  background: rgba(255,92,92,0.08);
  color: #ff8080;
}
.draft-btn.danger:hover {
  border-color: rgba(255,92,92,0.6);
  box-shadow: 0 4px 16px rgba(255,92,92,0.1);
}

/* Copy stats */
.copy-stats-btn {
  width: 100%;
  margin-top: auto;
  padding: 12px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(3, 5, 12, 0.7);
  color: var(--text-main);
  font-family: var(--font-display);
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  cursor: pointer;
  transition: all 0.25s var(--ease-out);
}
.copy-stats-btn:hover {
  border-color: var(--border-glow);
  background: rgba(181,255,59,0.06);
  box-shadow: var(--shadow-accent);
  transform: translateY(-1px);
}
.copy-stats-btn:active { transform: translateY(0); }
.copy-stats-btn:disabled {
  cursor: not-allowed;
  opacity: 0.4;
  transform: none;
  box-shadow: none;
}
.share-btn {
  border-color: rgba(181,255,59,0.15);
  background: rgba(181,255,59,0.04);
}

/* ═══════════════════════════════════════════════
   RIGHT PANEL — STATS
   ═══════════════════════════════════════════════ */
.player-right {
  flex: 1 1 0;
  min-width: 0;
  position: sticky;
  top: 80px;
  max-height: calc(100vh - 100px);
}
.player-right > .card {
  height: 100%;
  display: flex;
  flex-direction: column;
}

.stats-grid {
  display: flex;
  flex-direction: column;
  gap: 4px;
  overflow-y: auto;
  flex: 1;
  padding-right: 4px;
}
.stats-grid::-webkit-scrollbar { width: 4px; }
.stats-grid::-webkit-scrollbar-track { background: transparent; }
.stats-grid::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.06); border-radius: 4px; }
.stats-grid::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.12); }

.skill-row {
  padding: 6px 10px;
  border-radius: var(--radius-sm);
  background: rgba(16, 19, 32, 0.5);
  border: 1px solid rgba(255,255,255,0.03);
  display: grid;
  grid-template-columns: 140px 1fr 36px;
  align-items: center;
  gap: 10px;
  transition: all 0.3s var(--ease-out);
  cursor: default;
}
.skill-row:hover {
  background: rgba(16, 19, 32, 0.85);
  border-color: rgba(181,255,59,0.2);
  transform: translateX(3px);
}

.skill-header {
  display: contents;
}
.skill-name {
  font-size: 10px;
  font-weight: 500;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  color: var(--text-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  order: 1;
}
.skill-value {
  font-family: var(--font-mono);
  font-size: 12px;
  font-weight: 600;
  color: var(--accent);
  flex-shrink: 0;
  text-align: right;
  order: 3;
}

/* Skill tier colors */
.skill-tier-white .skill-value { color: #c8cad0; }
.skill-tier-white .skill-bar-fill { background: linear-gradient(90deg, rgba(200,202,208,0.3), #c8cad0); box-shadow: 0 0 6px rgba(200,202,208,0.1); }

.skill-tier-green .skill-value { color: #6bd600; }
.skill-tier-green .skill-bar-fill { background: linear-gradient(90deg, rgba(107,214,0,0.4), #6bd600); box-shadow: 0 0 8px rgba(107,214,0,0.2); }

.skill-tier-yellow .skill-value { color: #ffff00; }
.skill-tier-yellow .skill-bar-fill { background: linear-gradient(90deg, rgba(255,255,0,0.35), #ffff00); box-shadow: 0 0 8px rgba(255,255,0,0.2); }
.skill-tier-yellow:hover { border-color: rgba(255,255,0,0.25); }

.skill-tier-orange .skill-value { color: #ff8c00; }
.skill-tier-orange .skill-bar-fill { background: linear-gradient(90deg, rgba(255,140,0,0.35), #ff8c00); box-shadow: 0 0 8px rgba(255,140,0,0.2); }
.skill-tier-orange:hover { border-color: rgba(255,140,0,0.25); }

.skill-tier-red .skill-value { color: #ff0000; }
.skill-tier-red .skill-bar-fill { background: linear-gradient(90deg, rgba(255,0,0,0.4), #ff0000); box-shadow: 0 0 8px rgba(255,0,0,0.25); }
.skill-tier-red:hover { border-color: rgba(255,0,0,0.25); }

/* Position tag colors */
.pos-tag {
  display: inline-block;
  padding: 2px 7px;
  border-radius: var(--radius-pill);
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.04em;
  line-height: 1.4;
  margin-right: 3px;
}
.pos-gk  { background: rgba(255,159,67,0.12); border: 1px solid rgba(255,159,67,0.35); color: #ff9f43; }
.pos-def { background: rgba(96,165,250,0.12); border: 1px solid rgba(96,165,250,0.35); color: #60a5fa; }
.pos-mid { background: rgba(181,255,59,0.12); border: 1px solid rgba(181,255,59,0.35); color: #b5ff3b; }
.pos-fwd { background: rgba(255,92,92,0.12); border: 1px solid rgba(255,92,92,0.35); color: #ff5c5c; }

/* Primary position — brighter fill + ring glow */
.pos-primary { font-weight: 700; }
.pos-primary.pos-gk  { background: rgba(255,159,67,0.25); border-color: #ff9f43; box-shadow: 0 0 8px rgba(255,159,67,0.2); }
.pos-primary.pos-def { background: rgba(96,165,250,0.25); border-color: #60a5fa; box-shadow: 0 0 8px rgba(96,165,250,0.2); }
.pos-primary.pos-mid { background: rgba(181,255,59,0.25); border-color: #b5ff3b; box-shadow: 0 0 8px rgba(181,255,59,0.2); }
.pos-primary.pos-fwd { background: rgba(255,92,92,0.25); border-color: #ff5c5c; box-shadow: 0 0 8px rgba(255,92,92,0.2); }

.skill-bar {
  position: relative;
  height: 4px;
  border-radius: var(--radius-pill);
  background: rgba(255, 255, 255, 0.04);
  overflow: hidden;
  order: 2;
}
.skill-bar-fill {
  position: absolute;
  inset: 0;
  width: 0%;
  border-radius: inherit;
  background: linear-gradient(90deg, rgba(181,255,59,0.4) 0%, var(--accent) 100%);
  box-shadow: 0 0 8px rgba(181,255,59,0.2);
  transition: width 0.6s var(--ease-out);
}

/* Animated bars on load */
@keyframes barGrow {
  from { width: 0% !important; }
}

/* ═══════════════════════════════════════════════
   DRAFT MODAL
   ═══════════════════════════════════════════════ */
.draft-modal-overlay {
  position: fixed;
  inset: 0;
  display: none;
  align-items: center;
  justify-content: center;
  background: rgba(0, 0, 0, 0.6);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  z-index: 9999;
  padding: 16px;
  animation: fadeIn 0.2s var(--ease-out);
}
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }

.draft-modal {
  width: min(520px, 100%);
  background: linear-gradient(180deg, rgba(16,19,32,0.96), rgba(10,12,20,0.98));
  border: 1px solid rgba(255,255,255,0.08);
  border-radius: var(--radius-xl);
  box-shadow: var(--shadow-deep);
  padding: 24px;
  animation: modalPop 0.35s var(--ease-spring) both;
}
@keyframes modalPop {
  from { opacity: 0; transform: scale(0.92) translateY(10px); }
  to { opacity: 1; transform: scale(1) translateY(0); }
}
.draft-modal h3 {
  margin: 0 0 16px;
  font-size: 18px;
  font-weight: 700;
  letter-spacing: -0.01em;
  color: var(--text-main);
}
.draft-field {
  margin-top: 14px;
}
.draft-field label {
  display: block;
  font-size: 11px;
  font-weight: 500;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--text-muted);
  margin-bottom: 6px;
}
.draft-input {
  width: 100%;
  padding: 12px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03);
  color: var(--text-main);
  font-family: var(--font-display);
  font-size: 14px;
  outline: none;
  transition: border-color 0.3s, box-shadow 0.3s;
}
.draft-input:focus {
  border-color: var(--border-glow);
  box-shadow: 0 0 0 3px var(--accent-soft);
}

/* modal actions override */
.draft-modal .draft-actions {
  margin-top: 20px;
  padding: 0;
  background: none;
  border: none;
  justify-content: flex-end;
}

/* ═══════════════════════════════════════════════
   DUPLICATES MODAL
   ═══════════════════════════════════════════════ */
.dup-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 340px;
  overflow-y: auto;
  padding-right: 4px;
  margin: 16px 0;
}
.dup-list::-webkit-scrollbar { width: 4px; }
.dup-list::-webkit-scrollbar-track { background: transparent; }
.dup-list::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.08); border-radius: 4px; }

.dup-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.02);
  transition: all 0.25s var(--ease-out);
}
.dup-row:hover {
  background: rgba(255,255,255,0.04);
  border-color: rgba(255,255,255,0.1);
}
.dup-photo {
  width: 44px;
  height: 44px;
  border-radius: var(--radius-sm);
  object-fit: cover;
  background: rgba(255,255,255,0.03);
  flex-shrink: 0;
  border: 1px solid rgba(255,255,255,0.06);
}
.dup-info { flex: 1; min-width: 0; }
.dup-name {
  font-size: 14px;
  font-weight: 600;
  color: var(--text-main);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.dup-meta { font-size: 11px; color: var(--text-muted); margin-top: 2px; }
.dup-score {
  font-family: var(--font-mono);
  font-size: 11px;
  font-weight: 600;
  padding: 4px 10px;
  border-radius: var(--radius-pill);
  white-space: nowrap;
  flex-shrink: 0;
}
.dup-score-warn { background: rgba(251,191,36,0.08); border: 1px solid rgba(251,191,36,0.3); color: #fbbf24; }
.dup-score-danger { background: rgba(255,92,92,0.08); border: 1px solid rgba(255,92,92,0.35); color: #ff6b6b; }
.dup-open-btn {
  flex-shrink: 0;
  padding: 7px 12px;
  font-size: 11px;
  font-weight: 500;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background: rgba(255,255,255,0.03);
  color: var(--text-main);
  text-decoration: none;
  white-space: nowrap;
  transition: all 0.2s var(--ease-out);
}
.dup-open-btn:hover {
  border-color: var(--border-glow);
  background: rgba(181,255,59,0.06);
}

/* ═══════════════════════════════════════════════
   DEBUG (hidden)
   ═══════════════════════════════════════════════ */
.debug-panel {
  display: none !important;
}

/* ═══════════════════════════════════════════════
   RESPONSIVE
   ═══════════════════════════════════════════════ */
@media (max-width: 820px) {
  .topbar { padding: 0 16px; height: 52px; }
  .main-layout { padding: 20px 14px 40px; }

  .hero-title { margin-bottom: 6px; }
  .hero-sub { margin-bottom: 20px; }

  .converter-inner {
    flex-direction: column;
    border-radius: var(--radius-xl);
    gap: 0;
  }
  .converter-inner input[type="text"] {
    border-radius: var(--radius-lg);
    padding: 14px 18px;
  }
  .convert-btn {
    border-radius: var(--radius-lg);
    padding: 14px;
    width: 100%;
  }

  .player-layout {
    flex-direction: column;
  }
  .player-left {
    flex: 1 1 auto;
    max-width: 100%;
    position: static;
  }
  .player-right {
    flex: 1 1 auto;
    position: static;
    max-height: none;
  }
  .stats-grid {
    max-height: 60vh;
  }
}
  </style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="ambient"></div>
<div class="grain"></div>

<div class="page">

  <!-- VPN notice for RU users -->
  <div id="vpn-notice" style="display:none;background:#1a1a2e;border:1px solid #e2b340;border-radius:10px;padding:12px 40px 12px 16px;margin:12px 20px 0;font-size:14px;color:#e0d6c2;position:relative;line-height:1.5;">
    &#9888; Для корректной работы конвертера (загрузка данных с SoFIFA) пользователям из РФ необходимо <b>включить VPN</b>.
    <button onclick="document.getElementById('vpn-notice').style.display='none';try{sessionStorage.setItem('vpnDismissed','1')}catch(e){}" style="position:absolute;top:8px;right:12px;background:none;border:none;color:#e2b340;font-size:20px;cursor:pointer;line-height:1;">&times;</button>
  </div>
  <script>try{if(!sessionStorage.getItem('vpnDismissed'))document.getElementById('vpn-notice').style.display='block'}catch(e){document.getElementById('vpn-notice').style.display='block'}</script>


  <main class="main-layout">
    <section class="hero-section">
      <h1 class="hero-title">Конвертер игроков</h1>
      <p class="hero-sub">Вставьте ссылку SoFIFA — получите готовый профиль для драфта</p>

      <div class="draft-hint">
        &#9888; Для драфта нужно выбрать самое последнее обновление SoFIFA, иначе драфт будет отменён!
      </div>

      <div class="converter-bar">
        <div class="converter-inner">
          <input
            type="text"
            id="sofifa_url"
            placeholder="https://sofifa.com/player/..."
            autocomplete="off"
            spellcheck="false"
          />
          <button class="convert-btn" onclick="convertSofifa()">Convert</button>
        </div>
        <div id="loader" class="loader-overlay">
          <div class="loader-spinner"></div>
          <span>Загрузка данных…</span>
        </div>
      </div>
    </section>

    <section id="result" class="player-layout"></section>

    <section id="debug" class="debug-panel"></section>
  </main>
</div>

<?php require_once 'includes/flag_helpers.php'; echo pm5_flag_css(); ?>
<script>
window.PM5_FLAG_MAP = <?php echo json_encode(pm5_nationality_iso_map()); ?>;
function pm5FlagHtml(name, size){
  name = (name == null ? '' : String(name)).trim();
  if (!name) return '';
  size = (size === 'sm' || size === 'lg') ? size : 'md';
  var key = name.toLowerCase().replace(/\s+/g,' ');
  var iso = window.PM5_FLAG_MAP[key];
  var title = name.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  if (!iso) return '<span class="pm5-flag-unknown" title="'+title+'">'+title+'</span>';
  return '<img src="https://cdn.jsdelivr.net/npm/flag-icons@7/flags/4x3/'+iso+'.svg" alt="'+title+'" title="'+title+'" class="pm5-flag pm5-flag-'+size+'">';
}
</script>
<script src="converter-core.js?v=2"></script>
<script>
// Shared converter logic is in converter-core.js
let lastPlayerData = null;
window.__pm5CopiedStatsText = '';

async function copyStats() {
  var text = window.__pm5CopiedStatsText || '';
  if (!text) return;
  try {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      await navigator.clipboard.writeText(text);
      return;
    }
  } catch (e) {}
  try {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    ta.style.top = '0';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
  } catch (e) {}
}

async function sharePlayer() {
  var btn = document.getElementById('sharePlayerBtn');
  if (!lastPlayerData) return;

  var origText = btn.textContent;
  btn.textContent = 'Capturing…';
  btn.disabled = true;

  try {
    // Gather data from DOM
    var resultEl = document.getElementById('result');
    var nameEl = resultEl.querySelector('.player-info h2');
    var metaItems = resultEl.querySelectorAll('.player-meta-item');
    var abilityItems = resultEl.querySelectorAll('.abilities-inline-list li');
    var skillRows = resultEl.querySelectorAll('.skill-row');
    var priceEl = resultEl.querySelector('.draft-price-value');

    // Load images
    var photoEl = resultEl.querySelector('.player-photo');
    var clubEl = resultEl.querySelector('.club-logo');

    function loadImg(src) {
      return new Promise(function(resolve) {
        if (!src) { resolve(null); return; }
        var img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = function() { resolve(img); };
        img.onerror = function() { resolve(null); };
        img.src = src;
      });
    }

    var photoImg = await loadImg(photoEl ? photoEl.src : '');
    var clubImg = await loadImg(clubEl ? clubEl.src : '');

    // Флаг национальности — отдельная картинка (SVG с flag-icons).
    var flagEl = resultEl.querySelector('.player-meta-item img.pm5-flag')
              || resultEl.querySelector('.player-meta-item img');
    var flagImg = await loadImg(flagEl ? flagEl.src : '');

    // Текст мета-поля без содержимого <style>/<script>.
    function metaText(item, labelEl) {
      var clone = item.cloneNode(true);
      var junk = clone.querySelectorAll('style, script');
      for (var k = 0; k < junk.length; k++) junk[k].parentNode.removeChild(junk[k]);
      var t = clone.textContent || '';
      if (labelEl) t = t.replace(labelEl.textContent, '');
      return t.trim();
    }

    // Dimensions
    var S = 2; // scale
    var PAD = 28;
    var LEFT_W = 340;
    var GAP = 20;
    var SKILL_ROW_H = 28;
    var SKILL_GAP = 3;

    // Collect skill data
    var skills = [];
    skillRows.forEach(function(row) {
      var nameSpan = row.querySelector('.skill-name');
      var valSpan = row.querySelector('.skill-value');
      if (nameSpan && valSpan) {
        skills.push({ name: nameSpan.textContent, val: parseInt(valSpan.textContent, 10) || 0 });
      }
    });

    var RIGHT_W = 420;
    var skillsH = skills.length * (SKILL_ROW_H + SKILL_GAP);

    // Calculate left panel height
    var metaRows = Math.ceil(metaItems.length / 2);
    var leftContentH = 150 + 10 + (metaRows * 28) + 20 + 40 + 20 + 36;
    var totalH = Math.max(leftContentH, skillsH) + PAD * 2 + 20;
    var totalW = PAD + LEFT_W + GAP + RIGHT_W + PAD;

    var canvas = document.createElement('canvas');
    canvas.width = totalW * S;
    canvas.height = totalH * S;
    var ctx = canvas.getContext('2d');
    ctx.scale(S, S);

    // Helpers
    function roundRect(x, y, w, h, r) {
      ctx.beginPath();
      ctx.moveTo(x + r, y);
      ctx.lineTo(x + w - r, y);
      ctx.quadraticCurveTo(x + w, y, x + w, y + r);
      ctx.lineTo(x + w, y + h - r);
      ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
      ctx.lineTo(x + r, y + h);
      ctx.quadraticCurveTo(x, y + h, x, y + h - r);
      ctx.lineTo(x, y + r);
      ctx.quadraticCurveTo(x, y, x + r, y);
      ctx.closePath();
    }

    function tierColor(v) {
      if (v >= 95) return '#ff0000';
      if (v >= 90) return '#ff8c00';
      if (v >= 80) return '#ffff00';
      if (v >= 75) return '#6bd600';
      return '#c8cad0';
    }

    function tierBarBg(v) {
      if (v >= 95) return 'rgba(255,92,92,0.25)';
      if (v >= 90) return 'rgba(249,115,22,0.25)';
      if (v >= 80) return 'rgba(232,212,77,0.25)';
      return 'rgba(181,255,59,0.25)';
    }

    // Background
    ctx.fillStyle = '#05060a';
    ctx.fillRect(0, 0, totalW, totalH);

    // ---- LEFT PANEL ----
    var lx = PAD;
    var ly = PAD;

    // Card bg
    roundRect(lx, ly, LEFT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    // Top glow line
    var grad = ctx.createLinearGradient(lx, ly, lx + LEFT_W, ly);
    grad.addColorStop(0, 'transparent');
    grad.addColorStop(0.5, 'rgba(181,255,59,0.2)');
    grad.addColorStop(1, 'transparent');
    ctx.strokeStyle = grad;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(lx + 18, ly + 0.5);
    ctx.lineTo(lx + LEFT_W - 18, ly + 0.5);
    ctx.stroke();

    var cx = lx + 18;
    var cy = ly + 18;

    // Photos
    var imgW = 100, imgH = 130, imgR = 12;
    if (photoImg) {
      ctx.save();
      roundRect(cx, cy, imgW, imgH, imgR);
      ctx.clip();
      ctx.drawImage(photoImg, cx, cy, imgW, imgH);
      ctx.restore();
    } else {
      roundRect(cx, cy, imgW, imgH, imgR);
      ctx.fillStyle = '#1a1e32';
      ctx.fill();
    }
    // Border on photo
    roundRect(cx, cy, imgW, imgH, imgR);
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    if (clubImg) {
      ctx.save();
      roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
      ctx.clip();
      ctx.drawImage(clubImg, cx + imgW + 12, cy, imgW, imgH);
      ctx.restore();
    } else {
      roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
      ctx.fillStyle = '#1a1e32';
      ctx.fill();
    }
    roundRect(cx + imgW + 12, cy, imgW, imgH, imgR);
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    cy += imgH + 16;

    // Player name
    ctx.fillStyle = '#f5f7ff';
    ctx.font = '600 18px Outfit, system-ui, sans-serif';
    ctx.fillText(nameEl ? nameEl.textContent : '', cx, cy + 14);
    cy += 30;

    // Meta grid — 2 columns
    var metaColW = (LEFT_W - 36) / 2;
    metaItems.forEach(function(item, i) {
      var col = i % 2;
      var row = Math.floor(i / 2);
      var mx = cx + col * metaColW;
      var my = cy + row * 28;

      var label = item.querySelector('strong');

      ctx.fillStyle = '#b5ff3b';
      ctx.font = '500 8px Outfit, system-ui, sans-serif';
      ctx.fillText((label ? label.textContent : '').toUpperCase(), mx, my + 8);

      ctx.fillStyle = '#8b90a0';
      ctx.font = '400 11px Outfit, system-ui, sans-serif';

      var imgInItem = item.querySelector('img');
      if (imgInItem) {
        var cname = imgInItem.getAttribute('title') || imgInItem.getAttribute('alt') || '';
        if (flagImg) {
          var fw = 20, fh = 15; // соотношение флага 4:3
          ctx.drawImage(flagImg, mx, my + 11, fw, fh);
          if (cname) ctx.fillText(cname, mx + fw + 6, my + 22);
        } else {
          ctx.fillText(cname, mx, my + 22);
        }
      } else {
        ctx.fillText(metaText(item, label), mx, my + 22);
      }
    });

    cy += Math.ceil(metaItems.length / 2) * 28 + 12;

    // Abilities
    if (abilityItems.length > 0) {
      var ax = cx;
      var ay = cy;
      var maxAx = lx + LEFT_W - 18;
      abilityItems.forEach(function(li) {
        var txt = li.textContent.trim();
        ctx.font = '500 10px Outfit, system-ui, sans-serif';
        var tw = ctx.measureText(txt).width + 16;
        if (ax + tw > maxAx) { ax = cx; ay += 22; }

        roundRect(ax, ay, tw, 20, 10);
        ctx.fillStyle = 'rgba(5,6,10,0.9)';
        ctx.fill();
        ctx.strokeStyle = 'rgba(181,255,59,0.4)';
        ctx.lineWidth = 1;
        ctx.stroke();

        ctx.fillStyle = '#f5f7ff';
        ctx.font = '500 10px Outfit, system-ui, sans-serif';
        ctx.fillText(txt, ax + 8, ay + 14);
        ax += tw + 6;
      });
      cy = ay + 32;
    }

    // Draft price
    if (priceEl) {
      roundRect(cx, cy, LEFT_W - 36, 36, 10);
      ctx.fillStyle = '#0d1020';
      ctx.fill();
      ctx.strokeStyle = 'rgba(181,255,59,0.2)';
      ctx.lineWidth = 1;
      ctx.stroke();

      ctx.fillStyle = '#f5f7ff';
      ctx.font = '700 14px Outfit, system-ui, sans-serif';
      ctx.fillText(priceEl.textContent, cx + 12, cy + 23);
    }

    // ---- RIGHT PANEL (skills) ----
    var rx = PAD + LEFT_W + GAP;
    var ry = PAD;

    // Card bg
    roundRect(rx, ry, RIGHT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

    // Top glow line
    var grad2 = ctx.createLinearGradient(rx, ry, rx + RIGHT_W, ry);
    grad2.addColorStop(0, 'transparent');
    grad2.addColorStop(0.5, 'rgba(181,255,59,0.2)');
    grad2.addColorStop(1, 'transparent');
    ctx.strokeStyle = grad2;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(rx + 18, ry + 0.5);
    ctx.lineTo(rx + RIGHT_W - 18, ry + 0.5);
    ctx.stroke();

    var sx = rx + 14;
    var sy = ry + 14;
    var sW = RIGHT_W - 28;
    var NAME_COL = 110;
    var VAL_COL = 36;
    var BAR_H = 4;

    skills.forEach(function(sk, i) {
      var rowY = sy + i * (SKILL_ROW_H + SKILL_GAP);
      var col = tierColor(sk.val);

      // Row bg
      roundRect(sx, rowY, sW, SKILL_ROW_H, 6);
      ctx.fillStyle = '#0e1124';
      ctx.fill();

      // Label
      ctx.fillStyle = '#8b90a0';
      ctx.font = '500 9px Outfit, system-ui, sans-serif';
      ctx.fillText(sk.name.toUpperCase(), sx + 8, rowY + 13);

      // Value
      ctx.fillStyle = col;
      ctx.font = '600 11px JetBrains Mono, monospace';
      ctx.textAlign = 'right';
      ctx.fillText(sk.val.toString(), sx + sW - 8, rowY + 13);
      ctx.textAlign = 'left';

      // Bar track
      var barX = sx + NAME_COL;
      var barW = sW - NAME_COL - VAL_COL;
      var barY = rowY + 18;
      roundRect(barX, barY, barW, BAR_H, 2);
      ctx.fillStyle = 'rgba(255,255,255,0.04)';
      ctx.fill();

      // Bar fill
      var fillW = Math.max(0, (sk.val / 100) * barW);
      if (fillW > 0) {
        roundRect(barX, barY, fillW, BAR_H, 2);
        ctx.fillStyle = col;
        ctx.globalAlpha = 0.8;
        ctx.fill();
        ctx.globalAlpha = 1;
      }
    });

    // Export
    canvas.toBlob(async function(blob) {
      if (!blob) {
        btn.textContent = 'Error';
        setTimeout(function() { btn.textContent = origText; btn.disabled = false; }, 1500);
        return;
      }
      try {
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        btn.textContent = 'Copied!';
      } catch (e) {
        var link = document.createElement('a');
        link.download = 'player.png';
        link.href = URL.createObjectURL(blob);
        link.click();
        URL.revokeObjectURL(link.href);
        btn.textContent = 'Saved!';
      }
      setTimeout(function() { btn.textContent = origText; btn.disabled = false; }, 2000);
    }, 'image/png');

  } catch (e) {
    console.error('Share error:', e);
    btn.textContent = 'Error';
    setTimeout(function() { btn.textContent = origText; btn.disabled = false; }, 1500);
  }
}

function openDraftModal() {
  if (!lastPlayerData || !lastPlayerData.on_transfer) {
    alert('Сначала загрузите игрока и его стоимость.');
    return;
  }
  var startEl = document.getElementById('draft_start_price');
  if (startEl) startEl.value = (lastPlayerData.playerValue || 0).toLocaleString('ru-RU') + ' €';
  var modal = document.getElementById('draft-modal');
  if (modal) {
    modal.style.display = 'flex';
    modal.setAttribute('aria-hidden', 'false');
  }
}

function closeDraftModal() {
  var modal = document.getElementById('draft-modal');
  if (modal) {
    modal.style.display = 'none';
    modal.setAttribute('aria-hidden', 'true');
  }
}

function sendCreateRequest(bodyPayload) {
  return fetch('draft_create.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(bodyPayload)
  }).then(function(r){ return r.json(); });
}

function handleCreateError(data) {
  if (data && data.error === 'no_active_window') {
    alert('Сейчас трансферное окно не активно. Оформление драфта недоступно.');
  } else if (data && data.error === 'insufficient_budget') {
    alert('Недостаточно бюджета для оформления драфта.');
  } else if (data && data.error === 'sofifa_duplicate') {
    alert(data.message || 'Игрок с таким Sofifa ID уже существует в базе.');
  } else if (data && data.error === 'active_listing_duplicate') {
    alert(data.message || 'Игрок уже находится на активном аукционе/драфте.');
  } else {
    alert('Ошибка: ' + ((data && data.error) ? data.error : 'неизвестная'));
  }
}

var _dupPayload = null;
var _draftSubmitting = false;

function openDupModal(dups, payload) {
  _dupPayload = payload;
  var list = document.getElementById('dup-list');
  list.innerHTML = dups.map(function(d) {
    var isSofifa = (d.reason === 'id_sofifa_match');
    var scoreClass = (isSofifa || d.score >= 90) ? 'dup-score dup-score-danger' : 'dup-score dup-score-warn';
    var scoreLabel = isSofifa ? '100% · SoFIFA ID' : (d.score + '%');
    var metaParts = [];
    if (d.position) metaParts.push(d.position);
    if (d.age)      metaParts.push(d.age + ' лет');
    if (d.club_name) metaParts.push(d.club_name);
    if (isSofifa)   metaParts.push('совпадение по SoFIFA ID');

    var leagueTag = '';
    var reuseBtn = '';
    if (d.in_league) {
      leagueTag = '<span style="font-size:10px;padding:2px 6px;border-radius:4px;background:rgba(255,92,92,0.12);color:#ff6b6b;white-space:nowrap;">в лиге</span>';
    } else if (d.is_on_transfer) {
      leagueTag = '<span style="font-size:10px;padding:2px 6px;border-radius:4px;background:rgba(251,191,36,0.12);color:#fbbf24;white-space:nowrap;">на трансфере</span>';
    } else {
      leagueTag = '<span style="font-size:10px;padding:2px 6px;border-radius:4px;background:rgba(74,222,128,0.12);color:#4ade80;white-space:nowrap;">вне лиги</span>';
      reuseBtn = '<button class="dup-open-btn" style="background:#22c55e;color:#fff;border:none;cursor:pointer;" onclick="reuseDraft(' + d.id + ')">Взять ↗</button>';
    }

    return '<div class="dup-row">' +
      '<img class="dup-photo" src="img/players/' + d.id + '.png" onerror="this.src=\'img/players/default.png\'" alt="">' +
      '<div class="dup-info">' +
        '<div class="dup-name">' + d.name + ' ' + leagueTag + '</div>' +
        '<div class="dup-meta">' + (metaParts.join(' · ') || '—') + '</div>' +
      '</div>' +
      '<span class="' + scoreClass + '">' + scoreLabel + '</span>' +
      reuseBtn +
      '<a class="dup-open-btn" href="player.php?id=' + d.id + '" target="_blank" rel="noopener">Открыть ↗</a>' +
    '</div>';
  }).join('');

  var modal = document.getElementById('dup-modal');
  modal.style.display = 'flex';
  modal.setAttribute('aria-hidden', 'false');
}

function closeDupModal() {
  var modal = document.getElementById('dup-modal');
  modal.style.display = 'none';
  modal.setAttribute('aria-hidden', 'true');
  _dupPayload = null;
}

function confirmDraft() {
  if (!_dupPayload || _draftSubmitting) return;
  _draftSubmitting = true;
  var payload = Object.assign({}, _dupPayload, { confirm_not_duplicate: 1 });
  closeDupModal();
  sendCreateRequest(payload).then(function(data) {
    _draftSubmitting = false;
    if (data && data.success) {
      alert('Драфт оформлен, ID игрока: ' + data.player_id);
      closeDraftModal();
    } else {
      handleCreateError(data);
    }
  }).catch(function(e) { _draftSubmitting = false; alert('Ошибка сети: ' + e); });
}

function reuseDraft(existingPlayerId) {
  if (!_dupPayload || _draftSubmitting) return;
  _draftSubmitting = true;
  var payload = Object.assign({}, _dupPayload, {
    reuse_player_id: existingPlayerId,
    confirm_not_duplicate: 1
  });
  closeDupModal();
  sendCreateRequest(payload).then(function(data) {
    _draftSubmitting = false;
    if (data && data.success) {
      alert('Драфт оформлен (существующий игрок), ID: ' + data.player_id);
      closeDraftModal();
    } else {
      handleCreateError(data);
    }
  }).catch(function(e) { _draftSubmitting = false; alert('Ошибка сети: ' + e); });
}

// Зеркало серверной pm5_parse_million_input: принимает "5", "5000000", "5 000 000".
function parseMillionInput(raw) {
  var s = String(raw == null ? '' : raw).replace(/[\s ']/g, '');
  var hasDecimal = (s.indexOf(',') !== -1 || s.indexOf('.') !== -1);
  s = s.replace(',', '.');
  if (s === '' || isNaN(Number(s))) return 0;
  var n = parseFloat(s);
  var amount;
  if (hasDecimal) amount = n * 1000000;
  else if (n >= 100000) amount = n;
  else amount = n * 1000000;
  return Math.round(amount / 500000) * 500000;
}

function submitDraft() {
  if (_draftSubmitting) return;
  var step = parseMillionInput(document.getElementById('draft_step').value);
  if (isNaN(step) || step < 1000000 || step > 5000000 || step % 1000000 !== 0) {
    alert('Шаг ставки должен быть от 1 до 5 млн (целое число миллионов).');
    return;
  }
  if (!lastPlayerData) {
    alert('Нет данных игрока.');
    return;
  }

  _draftSubmitting = true;
  var payload = Object.assign({}, lastPlayerData, { step: step });

  sendCreateRequest(payload)
    .then(function(data){
      _draftSubmitting = false;
      if (data && data.success) {
        alert('Драфт оформлен, ID игрока: ' + data.player_id);
        closeDraftModal();
      } else if (data && data.error === 'possible_duplicates' && Array.isArray(data.duplicates) && data.duplicates.length > 0) {
        closeDraftModal();
        openDupModal(data.duplicates, payload);
      } else {
        handleCreateError(data);
      }
    })
    .catch(function(e){ _draftSubmitting = false; alert('Ошибка сети: ' + e); });
}

function skillTierClass(val) {
  var v = parseInt(val, 10);
  if (isNaN(v)) return 'skill-tier-white';
  if (v >= 95) return 'skill-tier-red';
  if (v >= 90) return 'skill-tier-orange';
  if (v >= 80) return 'skill-tier-yellow';
  if (v >= 75) return 'skill-tier-green';
  return 'skill-tier-white';
}

function colorizePositions(text) {
  var posMap = {
    'GK': 'pos-gk',
    'CWP': 'pos-def', 'CBT': 'pos-def', 'SB': 'pos-def',
    'DMF': 'pos-mid', 'WB': 'pos-mid', 'CMF': 'pos-mid', 'SMF': 'pos-mid', 'AMF': 'pos-mid',
    'WG': 'pos-fwd', 'WF': 'pos-fwd', 'SS': 'pos-fwd', 'CF': 'pos-fwd'
  };
  var displayMap = {
    'GK':'GK','CWP':'CB','CBT':'CB','SB':'SB','DMF':'DM',
    'WB':'WB','CMF':'CM','SMF':'SM','AMF':'AM','WG':'WG',
    'SS':'SS','CF':'CF','WF':'WF'
  };
  var tokens = text.split(/[\s,]+/).filter(Boolean);
  return tokens.map(function(tok) {
    var isPrimary = tok.indexOf('*') !== -1;
    var clean = tok.replace(/\*/g, '').trim();
    var cls = posMap[clean] || '';
    var label = displayMap[clean] || clean;
    if (!cls) return label;
    return '<span class="pos-tag ' + cls + (isPrimary ? ' pos-primary' : '') + '">' + label + '</span>';
  }).join(' ');
}

function forceEnglishSofifaUrl(url) {
  try {
    var u = new URL(url);
    u.searchParams.set('hl', 'en-US');
    return u.toString();
  } catch (e) {
    return url + (url.indexOf('?') === -1 ? '?' : '&') + 'hl=en-US';
  }
}

async function convertSofifa() {
  var url = document.getElementById('sofifa_url').value.trim();
  var loaderEl = document.getElementById('loader');
  var resultEl = document.getElementById('result');

  if (!url.match(/^https?:\/\/sofifa\.com\/player\/\d+/)) {
    resultEl.innerHTML = '<p style="color:var(--text-muted);padding:20px;font-size:14px;">Введите корректный URL профиля игрока</p>';
    return;
  }

  url = forceEnglishSofifaUrl(url);
  loaderEl.style.display = 'flex';
  resultEl.innerHTML = '';
  try {
    var resp = await fetch('?proxy=1&url=' + encodeURIComponent(url), { cache: 'no-store' });
    var data = await resp.json();
    var html = data.contents;

    var res = window.PM5Converter.convertFromHtml(html, url);

    // price = half of Sofifa value
    var playerValueRaw = (typeof res.playerValueRaw === 'number') ? res.playerValueRaw : null;
    var playerValueHalf = (playerValueRaw !== null) ? Math.max(1000000, Math.round((playerValueRaw / 2) / 500000) * 500000) : null;

    // payload for DB
    lastPlayerData = res.basePayload || {};
    lastPlayerData.playerValueRaw = playerValueRaw || 0;
    lastPlayerData.playerValue = playerValueHalf || 0;
    lastPlayerData.on_transfer = 'draft';
    lastPlayerData.is_on_transfer = 1;

    // clipboard text
    window.__pm5CopiedStatsText = res.copyText || '';

    // vars for template
    var jsonLd = res.jsonLd;
    var playerPhotoDisplaySrc = res.playerPhotoDisplaySrc;
    var clubLogoSrc = res.clubLogoSrc;
    var fullName = res.fullName;
    var shirtName = res.shirtName;
    var nationality = res.nationality;
    var age = res.age;
    var foot = res.foot;
    var injuryTolerance = res.injuryTolerance;
    var positionsText = res.positionsText;
    var roleSide = res.roleSide;
    var weakFootAcc = res.weakFootAcc;
    var weakFootFreq = res.weakFootFreq;
    var consistency = res.consistency;
    var condition = res.condition;
    var abilitiesHtml = res.abilitiesHtml;
    var skillsMap = res.skillsMap;

    resultEl.innerHTML = `
    <div class="player-left">
      <div class="card">
        <div class="photo-club-box">
          <img class="player-photo" src="${playerPhotoDisplaySrc}" alt="" loading="lazy">
          <img class="club-logo" src="${clubLogoSrc}" alt="">
        </div>

        <div class="player-info">
          <h2>${fullName}</h2>

          <div class="player-meta-grid">
            <div class="player-meta-item">
              <strong>Shirt name</strong>${shirtName}
            </div>
            <div class="player-meta-item">
              <strong>Nationality</strong>${pm5FlagHtml(nationality, 'md')}
            </div>
            <div class="player-meta-item">
              <strong>Age</strong>${age}
            </div>
            <div class="player-meta-item">
              <strong>Height / Weight</strong>${jsonLd.height || "—"} / ${jsonLd.weight || "—"}
            </div>
            <div class="player-meta-item">
              <strong>Foot</strong>${foot}
            </div>
            <div class="player-meta-item">
              <strong>Injury tol.</strong>${injuryTolerance}
            </div>
            <div class="player-meta-item">
              <strong>Positions</strong>${colorizePositions(positionsText)}
            </div>
            <div class="player-meta-item">
              <strong>Side</strong>${roleSide}
            </div>
            <div class="player-meta-item">
              <strong>Weak foot acc.</strong>${weakFootAcc}
            </div>
            <div class="player-meta-item">
              <strong>Weak foot freq.</strong>${weakFootFreq}
            </div>
            <div class="player-meta-item">
              <strong>Consistency</strong>${consistency}
            </div>
            <div class="player-meta-item">
              <strong>Condition</strong>${condition}
            </div>
          </div>
        </div>
      </div>

      <div class="abilities-card">
        <ul class="abilities-inline-list">
          ${abilitiesHtml}
        </ul>
      </div>

      <div class="draft-actions">
        <div class="draft-price">
          <div class="draft-price-value">${playerValueHalf !== null ? playerValueHalf.toLocaleString('ru-RU') + ' €' : 'N/A'}</div>
        </div>
        <button class="draft-btn primary" type="button" onclick="openDraftModal()" ${playerValueHalf ? '' : 'disabled'}>Оформить драфт</button>
      </div>

      <button id="copyStatsBtn" class="copy-stats-btn" onclick="copyStats()" disabled>Copy Stats</button>
      <button id="sharePlayerBtn" class="copy-stats-btn share-btn" onclick="sharePlayer()" disabled>Share Player</button>
    </div>

    <div class="player-right">
      <div class="card" style="padding: 16px;">
        <div class="stats-grid">
          ${skillsMap
            .filter(([label, val]) => val !== null && val !== undefined && val !== "—")
            .map(
              ([label, val], i) => `
            <div class="skill-row ${skillTierClass(val)}" style="animation: fadeUp 0.3s var(--ease-out) ${0.02 * i}s both;">
              <div class="skill-header">
                <span class="skill-name">${label}</span>
                <span class="skill-value">${val}</span>
              </div>
              <div class="skill-bar">
                <div class="skill-bar-fill" style="width: ${val}%; animation: barGrow 0.8s var(--ease-out) ${0.03 * i}s both;"></div>
              </div>
            </div>
          `
            )
            .join("")}
        </div>
      </div>
    </div>
`;

    var copyBtn = document.getElementById('copyStatsBtn');
    if (copyBtn) copyBtn.disabled = !window.__pm5CopiedStatsText;
    var shareBtn = document.getElementById('sharePlayerBtn');
    if (shareBtn) shareBtn.disabled = false;

    loaderEl.style.display = 'none';
  } catch (e) {
    document.getElementById('result').innerHTML = '<p style="color:var(--danger);padding:20px;font-size:14px;">Ошибка: ' + e + '</p>';
    document.getElementById('loader').style.display = 'none';
  }
}
</script>

<!-- DRAFT MODAL -->
<div id="draft-modal" class="draft-modal-overlay" role="dialog" aria-modal="true" aria-hidden="true">
  <div class="draft-modal">
    <h3>Оформить драфт</h3>

    <div class="draft-field">
      <label>Стартовая цена выкупа</label>
      <input class="draft-input" type="text" id="draft_start_price" readonly>
    </div>

    <div class="draft-field">
      <label>Шаг ставки (1–5 млн)</label>
      <input class="draft-input" type="text" id="draft_step" inputmode="numeric" value="1" placeholder="напр. 1 или 1 000 000">
    </div>

    <div class="draft-actions">
      <button class="draft-btn" type="button" onclick="closeDraftModal()">Отмена</button>
      <button class="draft-btn primary" type="button" onclick="submitDraft()">Подтвердить</button>
    </div>
  </div>
</div>

<!-- DUPLICATES MODAL -->
<div id="dup-modal" class="draft-modal-overlay" role="dialog" aria-modal="true" aria-hidden="true" style="display:none;">
  <div class="draft-modal" style="width:min(600px,100%);">
    <div style="display:flex;align-items:flex-start;gap:12px;">
      <span style="font-size:24px;line-height:1;">⚠️</span>
      <div>
        <h3 style="margin:0 0 4px;font-size:16px;">Найдены похожие игроки</h3>
        <div style="font-size:12px;color:var(--text-muted);line-height:1.5;">
          Возможно, такой игрок уже есть в базе. Если игрок <b>вне лиги</b> — нажмите «Взять», чтобы переиспользовать его с обновлёнными скиллами. Если это другой человек — подтвердите создание нового.
        </div>
      </div>
    </div>

    <div class="dup-list" id="dup-list"></div>

    <div class="draft-actions" style="border-top:1px solid var(--border-subtle);padding-top:14px;">
      <button class="draft-btn danger" type="button" onclick="closeDupModal()">Отменить</button>
      <button class="draft-btn primary" type="button" onclick="confirmDraft()">Не дубль — создать драфт</button>
    </div>
  </div>
</div>

<script>
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeDraftModal();
    closeDupModal();
  }
});
</script>

</body>
</html>