<?php
if (!function_exists('mod_h')) {
    function mod_h($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('mod_is_allowed')) {
    function mod_is_allowed() {
        if (!isset($_SESSION['user']) || !isset($_SESSION['user']['role'])) return false;
        $r = $_SESSION['user']['role'];
        return ($r === 'moderator' || $r === 'admin');
    }
}

if (!function_exists('mod_page_start')) {
    function mod_page_start($title, $subtitle) {
        $current = basename($_SERVER['PHP_SELF']);
        $menu = array(
            'index.php'              => array('icon' => 'fa-gauge',    'label' => 'Панель'),
            'assign_io.php'          => array('icon' => 'fa-user-clock', 'label' => 'Назначение ИО'),
            'edit_player_skin.php'   => array('icon' => 'fa-droplet',  'label' => 'Цвет кожи'),
        );
        ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo mod_h($title); ?> — Moderator</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
    :root {
        --bg-page:       #05060a;
        --bg-glass:      rgba(16,19,32,0.55);
        --bg-glass-strong: rgba(16,19,32,0.82);
        --border-subtle: rgba(255,255,255,0.06);
        --border-glow:   rgba(181,255,59,0.28);
        --text-main:     #f5f7ff;
        --text-muted:    #8b90a0;
        --accent:        #b5ff3b;
        --accent-soft:   rgba(181,255,59,0.16);
        --danger:        #ff5c5c;
        --danger-soft:   rgba(255,92,92,0.14);
        --shadow-card:   0 8px 32px rgba(0,0,0,0.45);
        --shadow-accent: 0 4px 30px rgba(181,255,59,0.08);
        --radius-xl:  22px; --radius-lg: 16px; --radius-md: 12px;
        --radius-sm: 8px;   --radius-pill: 999px;
        --ease-out: cubic-bezier(0.22,1,0.36,1);
        --font-display: 'Outfit', system-ui, sans-serif;
        --font-mono: 'JetBrains Mono', monospace;
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { height: 100%; }
    body { font-family: var(--font-display); background: var(--bg-page); color: var(--text-main); overflow-x: hidden; -webkit-font-smoothing: antialiased; }

    .ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
    .ambient::before { content: ''; position: absolute; top: -30vh; left: -20vw; width: 80vw; height: 80vh; background: radial-gradient(ellipse, rgba(181,255,59,0.035) 0%, transparent 70%); }
    .ambient::after { content: ''; position: absolute; bottom: -20vh; right: -15vw; width: 60vw; height: 60vh; background: radial-gradient(ellipse, rgba(16,19,32,0.6) 0%, transparent 70%); }

    .page { position: relative; z-index: 2; min-height: 100vh; display: flex; flex-direction: column; }

    .topbar-nav { position: sticky; top: 0; z-index: 100; display: flex; align-items: center; justify-content: space-between; padding: 0 32px; height: 58px; backdrop-filter: blur(30px) saturate(1.4); background: rgba(5,6,10,0.75); border-bottom: 1px solid var(--border-subtle); }
    .topbar-left { display: flex; align-items: center; gap: 16px; }
    .topbar-right { display: flex; align-items: center; gap: 8px; }
    .logo { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 14px; letter-spacing: 0.07em; text-transform: uppercase; color: var(--text-muted); text-decoration: none; border-bottom: none !important; }
    .logo:hover { color: var(--text-main); border-bottom: none !important; }
    .logo-mark { width: 26px; height: 26px; border-radius: 7px; background: linear-gradient(135deg, var(--accent), #78c81f); display: grid; place-items: center; font-size: 10px; font-weight: 800; color: #05060a; box-shadow: 0 0 18px rgba(181,255,59,0.18); }
    .mod-badge { font-family: var(--font-mono); font-size: 10px; font-weight: 500; color: var(--accent); padding: 3px 8px; border-radius: var(--radius-pill); border: 1px solid rgba(181,255,59,0.22); background: rgba(181,255,59,0.06); letter-spacing: 0.04em; }
    .topbar-back { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-subtle); background: var(--bg-glass); color: var(--text-muted); font-size: 12px; font-weight: 500; text-decoration: none; border-bottom: none !important; }
    .topbar-back:hover { color: var(--text-main); border-color: rgba(255,255,255,0.14); border-bottom: none !important; }

    .wrap { width: min(1200px, 95vw); margin: 28px auto 52px; }
    .page-head { margin-bottom: 20px; padding-bottom: 18px; border-bottom: 1px solid var(--border-subtle); }
    .page-head h1 { font-size: 24px; font-weight: 800; letter-spacing: -0.01em; background: linear-gradient(135deg, var(--text-main) 30%, var(--accent) 100%); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; margin: 0 0 4px; }
    .page-head .sub { color: var(--text-muted); font-size: 13px; }

    .mod-nav { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 20px; }
    .chip { display: inline-flex; align-items: center; gap: 7px; padding: 7px 13px; border-radius: var(--radius-pill); background: var(--bg-glass-strong); border: 1px solid var(--border-subtle); color: var(--text-muted); font-size: 12px; font-weight: 500; text-decoration: none; border-bottom: none !important; }
    .chip:hover { color: var(--text-main); border-color: rgba(255,255,255,0.14); border-bottom: none !important; }
    .chip.active { background: var(--accent-soft); border-color: var(--border-glow); color: var(--accent); }

    .panel { background: var(--bg-glass-strong); backdrop-filter: blur(24px); border: 1px solid var(--border-subtle); border-radius: var(--radius-xl); box-shadow: var(--shadow-card); padding: 22px; margin-bottom: 16px; position: relative; overflow: hidden; }
    .panel::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px; background: linear-gradient(90deg, transparent, rgba(181,255,59,0.12), transparent); }
    .panel h3 { font-size: 15px; font-weight: 700; color: var(--text-main); margin: 0 0 16px; }

    .notice { border-radius: var(--radius-md); padding: 11px 14px; margin-bottom: 12px; font-size: 13px; line-height: 1.5; }
    .notice-success { background: rgba(62,187,129,0.12); border: 1px solid rgba(86,220,155,0.28); color: #a0f0c8; }
    .notice-error { background: rgba(255,92,92,0.10); border: 1px solid rgba(255,92,92,0.28); color: #ffb0b0; }
    .notice-info { background: rgba(181,255,59,0.07); border: 1px solid rgba(181,255,59,0.2); color: #d4f5a0; }

    .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 16px; border-radius: var(--radius-md); border: 1px solid var(--border-subtle); background: var(--bg-glass-strong); color: var(--text-muted); font-family: var(--font-display); font-size: 13px; font-weight: 500; cursor: pointer; text-decoration: none; border-bottom: none !important; }
    .btn:hover { color: var(--text-main); border-color: rgba(255,255,255,0.16); border-bottom: none !important; }
    .btn-primary { background: var(--accent-soft); border-color: var(--border-glow); color: var(--accent); }
    .btn-primary:hover { background: rgba(181,255,59,0.22); box-shadow: var(--shadow-accent); border-bottom: none !important; color: var(--accent); }

    label { display: block; font-size: 12px; font-weight: 600; color: var(--text-muted); margin: 10px 0 5px; text-transform: uppercase; letter-spacing: 0.05em; }
    input[type="text"], input[type="number"], select, textarea { width: 100%; background: rgba(5,6,10,0.7); border: 1px solid rgba(255,255,255,0.09); border-radius: var(--radius-sm); color: var(--text-main); font-family: var(--font-display); font-size: 13px; padding: 9px 12px; outline: none; -webkit-appearance: none; }
    input:focus, select:focus, textarea:focus { border-color: rgba(181,255,59,0.35); box-shadow: 0 0 0 3px rgba(181,255,59,0.06); }
    select option { background: #0d0f1a; color: var(--text-main); }

    .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }

    table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 8px; }
    thead th { padding: 8px 10px; text-align: left; font-size: 11px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); border-bottom: 1px solid var(--border-subtle); }
    td { padding: 10px; border-bottom: 1px solid var(--border-subtle); color: var(--text-main); vertical-align: middle; }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: rgba(255,255,255,0.02); }
    .salary-input { max-width: 120px; padding: 6px 10px; font-size: 13px; text-align: right; }
    .muted { color: var(--text-muted); font-size: 13px; }
    a { color: var(--text-main); text-decoration: none; }
    a:hover { color: var(--accent); }
    </style>
</head>
<body>
<?php require_once dirname(__FILE__) . '/../includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="page">

<div class="wrap">
    <div class="page-head">
        <h1><?php echo mod_h($title); ?></h1>
        <div class="sub"><?php echo mod_h($subtitle); ?></div>
    </div>
    <nav class="mod-nav">
        <?php foreach ($menu as $file => $item): ?>
            <a class="chip <?php echo $file === $current ? 'active' : ''; ?>" href="<?php echo mod_h($file); ?>">
                <i class="fa-solid <?php echo $item['icon']; ?>"></i>
                <?php echo mod_h($item['label']); ?>
            </a>
        <?php endforeach; ?>
    </nav>
<?php
    }
}

if (!function_exists('mod_page_end')) {
    function mod_page_end() {
        ?>
</div><!-- /.wrap -->
</div><!-- /.page -->
</body>
</html>
<?php
    }
}
