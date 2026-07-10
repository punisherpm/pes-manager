<?php
// ---- SOFIFA PROXY (same-origin, no CORS) ----
if (isset($_GET['proxy']) && $_GET['proxy'] === '1') {
  header('Content-Type: application/json; charset=utf-8');
  header('Access-Control-Allow-Origin: *');

  $url = isset($_GET['url']) ? $_GET['url'] : '';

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

  $html = null;
  $httpCode = 0;
  $curlErr = '';
  $method = '';

  // --- Method 1: direct cURL with HTTP/2 ---
  $cookieFile = sys_get_temp_dir() . '/sofifa_cookies.txt';
  $ch = curl_init($url);
  curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_ENCODING       => 'gzip, deflate, br',
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_COOKIEFILE     => $cookieFile,
    CURLOPT_COOKIEJAR      => $cookieFile,
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => array(
      'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
      'Accept-Language: en-US,en;q=0.9',
      'Cache-Control: no-cache',
      'Referer: https://sofifa.com/',
      'Sec-Ch-Ua: "Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
      'Sec-Ch-Ua-Mobile: ?0',
      'Sec-Ch-Ua-Platform: "Windows"',
      'Sec-Fetch-Dest: document',
      'Sec-Fetch-Mode: navigate',
      'Sec-Fetch-Site: same-origin',
      'Sec-Fetch-User: ?1',
      'Upgrade-Insecure-Requests: 1',
    ),
    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0,
  ));
  $html = curl_exec($ch);
  $curlErr = curl_error($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($html !== false && $httpCode === 200) {
    $method = 'direct';
  }

  // --- Method 2: allorigins.win proxy ---
  if (!$method) {
    $proxyUrl = 'https://api.allorigins.win/raw?url=' . urlencode($url);
    $ch = curl_init($proxyUrl);
    curl_setopt_array($ch, array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT        => 20,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_ENCODING       => '',
      CURLOPT_USERAGENT      => 'Mozilla/5.0',
    ));
    $html = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html !== false && $httpCode === 200) {
      $method = 'allorigins';
    }
  }

  // --- Method 3: corsproxy.io ---
  if (!$method) {
    $proxyUrl = 'https://corsproxy.io/?' . urlencode($url);
    $ch = curl_init($proxyUrl);
    curl_setopt_array($ch, array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT        => 20,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_ENCODING       => '',
      CURLOPT_USERAGENT      => 'Mozilla/5.0',
    ));
    $html = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html !== false && $httpCode === 200) {
      $method = 'corsproxy';
    }
  }

  if (!$method) {
    header('HTTP/1.1 502 Bad Gateway');
    echo json_encode(array(
      'error' => 'All fetch methods failed',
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
// ---- IMAGE PROXY ----
if (isset($_GET['img']) && $_GET['img'] === '1') {
  $imgUrl = isset($_GET['url']) ? $_GET['url'] : '';

  if (!preg_match('~^https?://cdn\.sofifa\.net/players/\d+/\d+/\d+_\d+\.(png|jpg|jpeg|webp)$~i', $imgUrl)) {
    header('HTTP/1.1 400 Bad Request');
    exit;
  }

  if (!function_exists('curl_init')) {
    header('HTTP/1.1 500 Internal Server Error');
    exit;
  }

  $ch = curl_init($imgUrl);
  curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_ENCODING       => 'gzip, deflate, br',
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => array(
      'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
      'Accept-Language: en-US,en;q=0.9',
      'Referer: https://sofifa.com/',
      'Sec-Fetch-Dest: image',
      'Sec-Fetch-Mode: no-cors',
      'Sec-Fetch-Site: cross-site'
    ),
  ));

  $bin = curl_exec($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
  curl_close($ch);

  if ($bin === false || $httpCode >= 400) {
    header('HTTP/1.1 502 Bad Gateway');
    exit;
  }

  if (!$contentType) { $contentType = 'image/png'; }
  header('Content-Type: ' . $contentType);
  header('Cache-Control: public, max-age=86400');
  echo $bin;
  exit;
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>PM5-Converter (PES)</title>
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

.converter-bar {
  max-width: 680px;
  margin: 0 auto;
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

/* LEFT PANEL */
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

.player-info h2 {
  font-size: 22px;
  font-weight: 700;
  letter-spacing: -0.01em;
  margin-bottom: 14px;
  line-height: 1.2;
}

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

/* Primary position */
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

@keyframes barGrow {
  from { width: 0% !important; }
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
      <p class="hero-sub">Вставьте ссылку SoFIFA — получите готовый профиль</p>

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
  var resultEl = document.getElementById('result');
  if (!resultEl || !resultEl.children.length) return;

  var origText = btn.textContent;
  btn.textContent = 'Capturing…';
  btn.disabled = true;

  try {
    var nameEl = resultEl.querySelector('.player-info h2');
    var metaItems = resultEl.querySelectorAll('.player-meta-item');
    var abilityItems = resultEl.querySelectorAll('.abilities-inline-list li');
    var skillRows = resultEl.querySelectorAll('.skill-row');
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

    var S = 2;
    var PAD = 28;
    var LEFT_W = 340;
    var GAP = 20;
    var SKILL_ROW_H = 28;
    var SKILL_GAP = 3;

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
    var metaRows = Math.ceil(metaItems.length / 2);
    var leftContentH = 150 + 10 + (metaRows * 28) + 20 + 40 + 20 + 36;
    var totalH = Math.max(leftContentH, skillsH) + PAD * 2 + 20;
    var totalW = PAD + LEFT_W + GAP + RIGHT_W + PAD;

    var canvas = document.createElement('canvas');
    canvas.width = totalW * S;
    canvas.height = totalH * S;
    var ctx = canvas.getContext('2d');
    ctx.scale(S, S);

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

    // Background
    ctx.fillStyle = '#05060a';
    ctx.fillRect(0, 0, totalW, totalH);

    // ---- LEFT PANEL ----
    var lx = PAD;
    var ly = PAD;

    roundRect(lx, ly, LEFT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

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

    ctx.fillStyle = '#f5f7ff';
    ctx.font = '600 18px Outfit, system-ui, sans-serif';
    ctx.fillText(nameEl ? nameEl.textContent : '', cx, cy + 14);
    cy += 30;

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

    // ---- RIGHT PANEL ----
    var rx = PAD + LEFT_W + GAP;
    var ry = PAD;

    roundRect(rx, ry, RIGHT_W, totalH - PAD * 2, 18);
    ctx.fillStyle = '#101320';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.08)';
    ctx.lineWidth = 1;
    ctx.stroke();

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

      roundRect(sx, rowY, sW, SKILL_ROW_H, 6);
      ctx.fillStyle = '#0e1124';
      ctx.fill();

      ctx.fillStyle = '#8b90a0';
      ctx.font = '500 9px Outfit, system-ui, sans-serif';
      ctx.textAlign = 'left';
      ctx.fillText(sk.name.toUpperCase(), sx + 8, rowY + 13);

      ctx.fillStyle = col;
      ctx.font = '600 11px JetBrains Mono, monospace';
      ctx.textAlign = 'right';
      ctx.fillText(sk.val.toString(), sx + sW - 8, rowY + 13);
      ctx.textAlign = 'left';

      var barX = sx + NAME_COL;
      var barW = sW - NAME_COL - VAL_COL;
      var barY = rowY + 18;
      roundRect(barX, barY, barW, BAR_H, 2);
      ctx.fillStyle = 'rgba(255,255,255,0.04)';
      ctx.fill();

      var fillW = Math.max(0, (sk.val / 100) * barW);
      if (fillW > 0) {
        roundRect(barX, barY, fillW, BAR_H, 2);
        ctx.fillStyle = col;
        ctx.globalAlpha = 0.8;
        ctx.fill();
        ctx.globalAlpha = 1;
      }
    });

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

// Принудительно добавляет hl=en-US к URL Sofifa — иначе CF-воркер получает
// локализованную версию страницы (например, нидерландскую) по геолокации edge-ноды,
// и парсер не находит английские названия статов.
function forceEnglishSofifaUrl(url) {
  try {
    var u = new URL(url);
    u.searchParams.set('hl', 'en-US');
    return u.toString();
  } catch (e) {
    return url + (url.indexOf('?') === -1 ? '?' : '&') + 'hl=en-US';
  }
}

async function fetchSofifa(url) {
  var enUrl = forceEnglishSofifaUrl(url);

  // Method 1: Cloudflare Worker (most reliable)
  try {
    var resp = await fetch('https://converter.henryvsmessi.workers.dev/?url=' + encodeURIComponent(enUrl), { cache: 'no-store' });
    if (resp.ok) {
      var data = await resp.json();
      if (data.contents && data.contents.indexOf('</html>') !== -1) return data.contents;
    }
  } catch(e) {}

  // Method 2: server-side proxy (fallback)
  try {
    var resp = await fetch('?proxy=1&url=' + encodeURIComponent(enUrl), { cache: 'no-store' });
    if (resp.ok) {
      var data = await resp.json();
      if (data.contents && data.contents.indexOf('</html>') !== -1) return data.contents;
    }
  } catch(e) {}

  return null; // all auto-methods failed
}

function showManualPaste(url) {
  var resultEl = document.getElementById('result');
  var loaderEl = document.getElementById('loader');
  loaderEl.style.display = 'none';

  resultEl.innerHTML = `
    <div style="padding:24px;">
      <div style="background:rgba(255,92,92,0.08);border:1px solid rgba(255,92,92,0.25);border-radius:var(--radius-md);padding:16px 20px;margin-bottom:20px;">
        <div style="color:#ff5c5c;font-weight:600;font-size:14px;margin-bottom:6px;">SoFIFA заблокировал автозагрузку</div>
        <div style="color:var(--text-muted);font-size:13px;">Cloudflare не пропускает серверные запросы. Используй ручной режим ниже — это занимает 10 секунд.</div>
      </div>

      <div style="background:var(--bg-elevated);border:1px solid var(--border-subtle);border-radius:var(--radius-md);padding:20px;">
        <div style="font-weight:600;font-size:14px;margin-bottom:14px;color:var(--text-main);">Инструкция:</div>
        <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:18px;">
          <div style="display:flex;align-items:flex-start;gap:10px;">
            <span style="background:var(--accent);color:#000;font-weight:700;font-size:11px;min-width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;">1</span>
            <span style="color:var(--text-muted);font-size:13px;">Открой страницу игрока: <a href="${url}" target="_blank" style="color:var(--accent);text-decoration:underline;">${url}</a></span>
          </div>
          <div style="display:flex;align-items:flex-start;gap:10px;">
            <span style="background:var(--accent);color:#000;font-weight:700;font-size:11px;min-width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;">2</span>
            <span style="color:var(--text-muted);font-size:13px;">Нажми <kbd style="background:rgba(255,255,255,0.08);padding:2px 6px;border-radius:4px;font-family:var(--font-mono);font-size:11px;">Ctrl+U</kbd> чтобы открыть исходный код страницы</span>
          </div>
          <div style="display:flex;align-items:flex-start;gap:10px;">
            <span style="background:var(--accent);color:#000;font-weight:700;font-size:11px;min-width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;">3</span>
            <span style="color:var(--text-muted);font-size:13px;">Нажми <kbd style="background:rgba(255,255,255,0.08);padding:2px 6px;border-radius:4px;font-family:var(--font-mono);font-size:11px;">Ctrl+A</kbd> затем <kbd style="background:rgba(255,255,255,0.08);padding:2px 6px;border-radius:4px;font-family:var(--font-mono);font-size:11px;">Ctrl+C</kbd></span>
          </div>
          <div style="display:flex;align-items:flex-start;gap:10px;">
            <span style="background:var(--accent);color:#000;font-weight:700;font-size:11px;min-width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;">4</span>
            <span style="color:var(--text-muted);font-size:13px;">Вставь сюда (<kbd style="background:rgba(255,255,255,0.08);padding:2px 6px;border-radius:4px;font-family:var(--font-mono);font-size:11px;">Ctrl+V</kbd>) и нажми кнопку</span>
          </div>
        </div>

        <textarea id="manualHtml" placeholder="Вставь HTML-код страницы сюда..." style="width:100%;height:120px;background:var(--bg-page);color:var(--text-main);border:1px solid var(--border-subtle);border-radius:var(--radius-sm);padding:12px;font-family:var(--font-mono);font-size:11px;resize:vertical;"></textarea>
        <button onclick="convertFromPaste()" style="margin-top:12px;width:100%;padding:12px;border-radius:var(--radius-md);border:1px solid var(--border-glow);background:rgba(181,255,59,0.08);color:var(--accent);font-family:var(--font-display);font-size:13px;font-weight:600;letter-spacing:0.04em;text-transform:uppercase;cursor:pointer;transition:all 0.2s;">Convert from Paste</button>
      </div>
    </div>
  `;
}

function convertFromPaste() {
  var ta = document.getElementById('manualHtml');
  if (!ta) return;
  var html = ta.value.trim();
  if (!html || html.indexOf('</html>') === -1) {
    alert('HTML-код пуст или некорректен. Убедись, что скопировал весь исходный код страницы.');
    return;
  }
  var url = document.getElementById('sofifa_url').value.trim();
  var loaderEl = document.getElementById('loader');
  var resultEl = document.getElementById('result');
  loaderEl.style.display = 'flex';
  resultEl.innerHTML = '';
  try {
    processHtml(html, url);
  } catch(e) {
    resultEl.innerHTML = '<p style="color:var(--danger);padding:20px;font-size:14px;">Ошибка: ' + e + '</p>';
    loaderEl.style.display = 'none';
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

  loaderEl.style.display = 'flex';
  resultEl.innerHTML = '';
  try {
    var html = await fetchSofifa(url);
    if (!html) {
      showManualPaste(url);
      return;
    }
    processHtml(html, url);
  } catch (e) {
    document.getElementById('result').innerHTML = '<p style="color:var(--danger);padding:20px;font-size:14px;">Ошибка: ' + e + '</p>';
    document.getElementById('loader').style.display = 'none';
  }
}

function processHtml(html, url) {
  var loaderEl = document.getElementById('loader');
  var resultEl = document.getElementById('result');

  var res = window.PM5Converter.convertFromHtml(html, url);

  window.__pm5CopiedStatsText = res.copyText || '';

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
}
</script>

</body>
</html>