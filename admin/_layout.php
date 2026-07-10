<?php
if (!function_exists('admin_h')) {
    function admin_h($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('admin_is_allowed')) {
    function admin_is_allowed() {
        return isset($_SESSION['user']) && isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin';
    }
}

/**
 * Единый источник структуры меню админки: группы → пункты.
 * Пункт: 'file.php' => array('fa-icon', 'Подпись').
 * Используется и сайдбаром (_layout), и дашбордом (index.php).
 */
if (!function_exists('admin_menu_groups')) {
    function admin_menu_groups() {
        return array(
            'Пользователи' => array('icon' => 'fa-users', 'items' => array(
                'users.php'           => array('fa-users',        'Пользователи и роли'),
                'add_user.php'        => array('fa-user-plus',    'Создать пользователя'),
                'assign_manager.php'  => array('fa-user-tie',     'Назначить тренера'),
                'change_password.php' => array('fa-key',          'Сменить пароль'),
                'change_username.php' => array('fa-id-badge',     'Сменить имя'),
            )),
            'Клубы и финансы' => array('icon' => 'fa-shield-halved', 'items' => array(
                'add_club.php'               => array('fa-shield-halved',     'Добавить клуб'),
                'assign_club_to_league.php'  => array('fa-layer-group',       'Клубы в лиги'),
                'edit_club_budgets.php'      => array('fa-sack-dollar',       'Бюджеты клубов'),
                'budget_history.php'         => array('fa-clock-rotate-left', 'История бюджетов'),
                'salary_deductions.php'      => array('fa-money-bill-wave',   'Списание зарплат'),
                'premiums.php'               => array('fa-award',             'Премии'),
                'premium_tenure.php'         => array('fa-hourglass-half',     'Стаж тренеров'),
                'premium_nt_tenure.php'      => array('fa-flag',               'Стаж в сборных'),
            )),
            'Трансферы' => array('icon' => 'fa-right-left', 'items' => array(
                'start_window.php' => array('fa-calendar-days',  'Трансферные окна'),
                'manual_loan.php'  => array('fa-arrows-rotate',  'Ручные аренды'),
            )),
            'Соревнования' => array('icon' => 'fa-futbol', 'items' => array(
                'seasons.php'               => array('fa-trophy',        'Сезоны'),
                'competitions.php'          => array('fa-futbol',        'Соревнования'),
                'competition_templates.php' => array('fa-file-lines',    'Шаблоны турниров'),
                'national_teams.php'        => array('fa-flag-checkered','Сборные'),
                'upgrade_points.php'        => array('fa-arrow-up-right-dots', 'Очки прокачек'),
                'ratings_recalc.php'        => array('fa-chart-line',    'Пересчёт рейтингов'),
            )),
            'Матчи' => array('icon' => 'fa-calendar-check', 'items' => array(
                'match_notifications.php' => array('fa-bell',            'Уведомления о неявке'),
                'match_disputes.php'      => array('fa-scale-balanced',  'Спорные матчи'),
                'kdk_bans.php'            => array('fa-gavel',           'Дисквалификации (КДК)'),
            )),
            'База игроков' => array('icon' => 'fa-user-group', 'items' => array(
                'add_player.php'            => array('fa-user-plus',        'Добавить игрока'),
                'edit_player_stats.php'     => array('fa-dumbbell',         'Прокачки и статы'),
                'update_players.php'        => array('fa-cloud-arrow-down', 'Обновление игроков'),
                'age_bump.php'              => array('fa-arrow-up-9-1',     'Возраст +1'),
                'fix_nationalities.php'     => array('fa-flag',             'Национальности'),
                'edit_player_sofifa.php'    => array('fa-id-card',          'Sofifa ID'),
                'edit_player_skin.php'      => array('fa-palette',          'Цвет кожи'),
                'assign_club_numbers.php'   => array('fa-hashtag',          'Номера игроков'),
                'dedup_players.php'         => array('fa-clone',            'Дубликаты игроков'),
                'export_csv.php'            => array('fa-file-export',      'Экспорт CSV'),
                'import_csv.php'            => array('fa-file-import',      'Импорт CSV'),
                'import_csv_filtered.php'   => array('fa-filter',           'Импорт CSV (фильтр)'),
                'sync_skin_from_roster.php' => array('fa-rotate',           'Цвет кожи из реестра'),
            )),
            'PES реестр' => array('icon' => 'fa-database', 'items' => array(
                'import_pes_roster.php'   => array('fa-database',     'Реестр PES (импорт)'),
                'sync_pes_roster.php'     => array('fa-rotate',       'Синхр. реестра из БД'),
                'import_pes_ids.php'      => array('fa-file-import',  'PES ID импорт'),
                'import_pes_styles.php'   => array('fa-sliders',      'Стили/номера PES'),
                'edit_released_id_pes.php'=> array('fa-user-tag',     'id_pes уволенных'),
            )),
            'Драфты' => array('icon' => 'fa-list-ol', 'items' => array(
                'list_drafts.php'             => array('fa-list-ol',              'Список драфтов'),
                'relocate_drafts.php'         => array('fa-arrows-turn-to-dots',  'Переселить драфты'),
                'fix_draft_id_pes.php'        => array('fa-eraser',               'Чистка id_pes'),
                'fix_homonym_id_pes.php'      => array('fa-people-arrows',        'Тёзки: id_pes'),
                'reassign_id_pes.php'         => array('fa-wand-magic-sparkles',  'Переназначить id_pes'),
                'fix_draft_foot_side.php'     => array('fa-shoe-prints',          'Нога драфтовых'),
                'fill_draft_style_defaults.php'=> array('fa-wand-magic-sparkles', 'Дефолты стилей'),
            )),
        );
    }
}

if (!function_exists('admin_page_start')) {
    function admin_page_start($title, $subtitle) {
        $current = basename($_SERVER['PHP_SELF']);
        $groups  = admin_menu_groups();
        ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo admin_h($title); ?> — Admin</title>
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
        --accent-glow:   rgba(181,255,59,0.07);
        --danger:        #ff5c5c;
        --danger-soft:   rgba(255,92,92,0.14);
        --shadow-card:   0 8px 32px rgba(0,0,0,0.45);
        --shadow-accent: 0 4px 30px rgba(181,255,59,0.08);
        --radius-xl:  22px;
        --radius-lg:  16px;
        --radius-md:  12px;
        --radius-sm:   8px;
        --radius-pill: 999px;
        --ease-out:    cubic-bezier(0.22,1,0.36,1);
        --font-display:'Outfit',system-ui,sans-serif;
        --font-mono:   'JetBrains Mono',monospace;
    }

    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { height: 100%; }

    body {
        font-family: var(--font-display);
        background: var(--bg-page);
        color: var(--text-main);
        overflow-x: hidden;
        -webkit-font-smoothing: antialiased;
    }

    /* Ambient */
    .ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
    .ambient::before {
        content: '';
        position: absolute; top: -30vh; left: -20vw;
        width: 80vw; height: 80vh;
        background: radial-gradient(ellipse, rgba(181,255,59,0.035) 0%, transparent 70%);
        animation: drift 20s ease-in-out infinite alternate;
    }
    .ambient::after {
        content: '';
        position: absolute; bottom: -20vh; right: -15vw;
        width: 60vw; height: 60vh;
        background: radial-gradient(ellipse, rgba(16,19,32,0.6) 0%, transparent 70%);
        animation: drift 26s ease-in-out infinite alternate-reverse;
    }
    @keyframes drift {
        0%   { transform: translate(0,0) scale(1); }
        100% { transform: translate(50px,35px) scale(1.06); }
    }
    .grain {
        position: fixed; inset: 0; z-index: 1; pointer-events: none;
        opacity: 0.022;
        background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
        background-size: 128px;
    }

    /* ── Shell: sidebar + main ── */
    .admin-shell { position: relative; z-index: 2; display: flex; min-height: 100vh; align-items: flex-start; }

    .admin-sidebar {
        width: 268px; flex-shrink: 0;
        position: sticky; top: 0; align-self: flex-start;
        height: 100vh; overflow-y: auto;
        padding: 18px 12px 30px;
        background: rgba(8,10,16,0.78);
        backdrop-filter: blur(26px) saturate(1.4); -webkit-backdrop-filter: blur(26px) saturate(1.4);
        border-right: 1px solid var(--border-subtle);
        scrollbar-width: thin; scrollbar-color: rgba(255,255,255,0.08) transparent;
    }
    .admin-sidebar::-webkit-scrollbar { width: 8px; }
    .admin-sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.08); border-radius: 8px; }

    .sb-brand {
        display: flex; align-items: center; gap: 10px;
        padding: 6px 8px 14px; margin-bottom: 8px;
        border-bottom: 1px solid var(--border-subtle);
        text-decoration: none; border-bottom: 1px solid var(--border-subtle) !important;
    }
    .sb-brand .logo-mark {
        width: 30px; height: 30px; border-radius: 8px;
        background: linear-gradient(135deg, var(--accent), #78c81f);
        display: grid; place-items: center;
        font-size: 11px; font-weight: 800; color: #05060a;
        box-shadow: 0 0 18px rgba(181,255,59,0.2);
    }
    .sb-brand .logo-text { font-weight: 700; font-size: 14px; letter-spacing: 0.06em; color: var(--text-main); }
    .sb-brand .logo-text small { display: block; font-size: 9px; letter-spacing: 0.16em; color: var(--accent); font-weight: 600; }

    .nav-group { margin-top: 12px; }
    .nav-group-title {
        display: flex; align-items: center; gap: 8px;
        font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.09em;
        color: var(--text-muted); opacity: 0.65;
        padding: 0 10px; margin-bottom: 5px;
    }
    .nav-item {
        display: flex; align-items: center; gap: 11px;
        padding: 8px 10px; border-radius: var(--radius-sm);
        color: var(--text-muted); font-size: 13px; font-weight: 500;
        text-decoration: none; border-bottom: none !important;
        transition: background .15s var(--ease-out), color .15s var(--ease-out);
    }
    .nav-item i { width: 16px; text-align: center; font-size: 13px; opacity: 0.85; }
    .nav-item:hover { background: rgba(255,255,255,0.05); color: var(--text-main); border-bottom: none !important; }
    .nav-item.active {
        background: var(--accent-soft); color: var(--accent);
        box-shadow: inset 0 0 0 1px var(--border-glow);
    }
    .nav-item.active i { opacity: 1; }

    .sb-back {
        display: inline-flex; align-items: center; gap: 7px;
        margin: 16px 6px 0; padding: 9px 12px;
        border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);
        background: var(--bg-glass); color: var(--text-muted);
        font-size: 12px; font-weight: 500; text-decoration: none; border-bottom: none !important;
        transition: all .2s var(--ease-out);
    }
    .sb-back:hover { color: var(--text-main); border-color: rgba(255,255,255,0.14); border-bottom: none !important; }

    /* Main */
    .admin-main {
        flex: 1; min-width: 0;
        padding: 28px clamp(16px, 3vw, 44px) 64px;
        animation: fadeUp .5s var(--ease-out) both;
    }
    @keyframes fadeUp {
        from { opacity: 0; transform: translateY(14px); }
        to   { opacity: 1; transform: translateY(0); }
    }
    .admin-main-inner { width: 100%; max-width: 1180px; margin: 0 auto; }

    /* Page header */
    .page-head { margin-bottom: 22px; }
    .page-head h1 {
        font-size: 26px; font-weight: 800; letter-spacing: -0.01em;
        background: linear-gradient(135deg, var(--text-main) 30%, var(--accent) 130%);
        -webkit-background-clip: text; -webkit-text-fill-color: transparent;
        background-clip: text;
        margin: 0 0 4px;
    }
    .page-head .sub { color: var(--text-muted); font-size: 13.5px; }

    /* Mobile */
    .sb-toggle { display: none; }
    @media (max-width: 900px) {
        .admin-shell { flex-direction: column; }
        .admin-sidebar {
            width: 100%; height: auto; position: sticky; top: 0;
            max-height: 60vh; border-right: none; border-bottom: 1px solid var(--border-subtle);
        }
        .admin-main { padding: 20px 16px 48px; }
        .nav-collapsible { display: none; }
        .admin-sidebar.open .nav-collapsible { display: block; }
        .sb-toggle {
            display: inline-flex; align-items: center; gap: 8px; cursor: pointer;
            margin: 8px 6px 0; padding: 9px 12px; width: calc(100% - 12px);
            border-radius: var(--radius-sm); border: 1px solid var(--border-subtle);
            background: var(--bg-glass); color: var(--text-main); font-size: 13px; font-weight: 600;
            font-family: var(--font-display);
        }
    }

    /* Panel */
    .panel {
        background: var(--bg-glass-strong);
        backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--border-subtle);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-card);
        padding: 22px;
        margin-bottom: 16px;
        position: relative; overflow: hidden;
    }
    .panel::before {
        content: '';
        position: absolute; top: 0; left: 0; right: 0; height: 1px;
        background: linear-gradient(90deg, transparent, rgba(181,255,59,0.12), transparent);
    }
    .panel h2 { font-size: 17px; font-weight: 700; margin: 0 0 14px; }
    .panel h3 {
        font-size: 15px; font-weight: 700; color: var(--text-main);
        margin: 0 0 16px; letter-spacing: 0.01em;
    }
    .panel h4 {
        font-size: 13px; font-weight: 600; color: var(--text-muted);
        margin: 16px 0 10px; text-transform: uppercase; letter-spacing: 0.06em;
    }

    /* Notices */
    .notice {
        border-radius: var(--radius-md);
        padding: 11px 14px; margin-bottom: 12px;
        font-size: 13px; line-height: 1.5;
    }
    .notice-success {
        background: rgba(62,187,129,0.12);
        border: 1px solid rgba(86,220,155,0.28);
        color: #a0f0c8;
    }
    .notice-error {
        background: rgba(255,92,92,0.10);
        border: 1px solid rgba(255,92,92,0.28);
        color: #ffb0b0;
    }
    .notice-warn {
        background: rgba(255,200,80,0.10);
        border: 1px solid rgba(255,200,80,0.28);
        color: #ffdf9b;
    }
    .notice-info {
        background: rgba(181,255,59,0.07);
        border: 1px solid rgba(181,255,59,0.2);
        color: #d4f5a0;
    }

    /* Buttons */
    .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
    .btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px;
        padding: 9px 16px; border-radius: var(--radius-md);
        border: 1px solid var(--border-subtle);
        background: var(--bg-glass-strong);
        color: var(--text-muted); font-family: var(--font-display);
        font-size: 13px; font-weight: 500;
        cursor: pointer; text-decoration: none; border-bottom: none !important;
        transition: all .2s var(--ease-out);
        white-space: nowrap;
    }
    .btn:hover { color: var(--text-main); border-color: rgba(255,255,255,0.16); border-bottom: none !important; }
    .btn-primary {
        background: var(--accent-soft);
        border-color: var(--border-glow);
        color: var(--accent);
    }
    .btn-primary:hover { background: rgba(181,255,59,0.22); box-shadow: var(--shadow-accent); border-bottom: none !important; color: var(--accent); }
    .btn-danger {
        background: var(--danger-soft);
        border-color: rgba(255,92,92,0.3);
        color: var(--danger);
    }
    .btn-danger:hover { background: rgba(255,92,92,0.22); border-bottom: none !important; color: var(--danger); }

    /* Forms */
    label {
        display: block; font-size: 12px; font-weight: 600;
        color: var(--text-muted); margin: 10px 0 5px;
        text-transform: uppercase; letter-spacing: 0.05em;
    }
    input[type="text"], input[type="number"], input[type="email"],
    input[type="password"], input[type="date"], input[type="datetime-local"],
    select, textarea {
        width: 100%;
        background: rgba(5,6,10,0.7);
        border: 1px solid rgba(255,255,255,0.09);
        border-radius: var(--radius-sm);
        color: var(--text-main);
        font-family: var(--font-display);
        font-size: 13px;
        padding: 9px 12px;
        transition: border-color .2s;
        outline: none;
        -webkit-appearance: none;
    }
    input:focus, select:focus, textarea:focus {
        border-color: rgba(181,255,59,0.35);
        box-shadow: 0 0 0 3px rgba(181,255,59,0.06);
    }
    select option { background: #0d0f1a; color: var(--text-main); }
    input[type="checkbox"] { width: auto; accent-color: var(--accent); }

    .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }

    /* Tables */
    table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 8px; }
    thead th {
        padding: 8px 10px; text-align: left;
        font-size: 11px; font-weight: 600; letter-spacing: 0.06em;
        text-transform: uppercase; color: var(--text-muted);
        border-bottom: 1px solid var(--border-subtle);
    }
    td {
        padding: 10px; border-bottom: 1px solid var(--border-subtle);
        color: var(--text-main); vertical-align: middle;
    }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: rgba(255,255,255,0.02); }
    th { padding: 8px 10px; text-align: left; font-size: 11px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); border-bottom: 1px solid var(--border-subtle); }

    /* Misc */
    .muted { color: var(--text-muted); font-size: 13px; }
    a { color: var(--text-main); text-decoration: none; border-bottom: 1px solid transparent; transition: border-color .2s; }
    a:hover { border-bottom-color: rgba(181,255,59,0.4); }
    .inline-form { display: inline; }
    .back { display: inline-flex; align-items: center; gap: 6px; color: var(--text-muted); font-size: 13px; margin-top: 12px; }
    .back:hover { color: var(--accent); }

    pre { font-family: var(--font-mono); font-size: 12px; color: var(--text-muted); }

    details summary { cursor: pointer; }
    details summary::-webkit-details-marker { color: var(--text-muted); }

    /* Dashboard cards (index.php) */
    .dash-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px,1fr)); gap: 12px; margin-bottom: 20px; }
    .stat-card {
        background: var(--bg-glass-strong); border: 1px solid var(--border-subtle);
        border-radius: var(--radius-lg); padding: 16px 18px; position: relative; overflow: hidden;
    }
    .stat-card .stat-ico { position: absolute; right: 12px; top: 12px; font-size: 20px; color: var(--accent); opacity: 0.35; }
    .stat-card .stat-val { font-size: 26px; font-weight: 800; font-family: var(--font-mono); }
    .stat-card .stat-lbl { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
    .stat-card.alert .stat-val { color: var(--accent); }

    .dash-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px,1fr)); gap: 14px; }
    .dash-card {
        background: var(--bg-glass-strong); border: 1px solid var(--border-subtle);
        border-radius: var(--radius-lg); padding: 18px; position: relative; overflow: hidden;
        transition: border-color .2s var(--ease-out), transform .2s var(--ease-out);
    }
    .dash-card:hover { border-color: var(--border-glow); transform: translateY(-2px); }
    .dash-card-head { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; }
    .dash-card-head .ic {
        width: 34px; height: 34px; border-radius: 9px; display: grid; place-items: center;
        background: var(--accent-soft); color: var(--accent); font-size: 15px;
    }
    .dash-card-head .t { font-size: 15px; font-weight: 700; }
    .dash-links { display: flex; flex-direction: column; gap: 2px; }
    .dash-link {
        display: flex; align-items: center; gap: 10px; padding: 7px 9px;
        border-radius: var(--radius-sm); color: var(--text-muted); font-size: 13px;
        text-decoration: none; border-bottom: none !important; transition: all .15s;
    }
    .dash-link i { width: 15px; text-align: center; font-size: 12px; opacity: 0.8; }
    .dash-link:hover { background: rgba(255,255,255,0.05); color: var(--text-main); border-bottom: none !important; }

    /* Chips (filters on some pages, e.g. budget_history) */
    .chip {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 7px 13px; border-radius: var(--radius-pill);
        background: var(--bg-glass-strong); border: 1px solid var(--border-subtle);
        color: var(--text-muted); font-size: 12px; font-weight: 500;
        text-decoration: none; border-bottom: none !important; transition: all .2s var(--ease-out);
    }
    .chip:hover { color: var(--text-main); border-color: rgba(255,255,255,0.14); border-bottom: none !important; }
    .chip.active { background: var(--accent-soft); border-color: var(--border-glow); color: var(--accent); }

    /* Steps wizard */
    .steps { display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; }
    .steps .pill { padding: 6px 14px; border-radius: var(--radius-pill); background: var(--bg-glass-strong); border: 1px solid var(--border-subtle); color: var(--text-muted); font-size: 12px; font-weight: 500; text-decoration: none; border-bottom: none !important; transition: all .2s; }
    .steps .pill.active { background: var(--accent-soft); border-color: var(--border-glow); color: var(--accent); }
    .steps .pill.done { background: rgba(62,187,129,0.12); color: #a0f0c8; border-color: rgba(86,220,155,0.25); }

    /* Club grid (participants picker) */
    .club-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px,1fr)); gap: 6px; max-height: 420px; overflow-y: auto; padding: 10px; border: 1px solid var(--border-subtle); border-radius: var(--radius-md); background: rgba(5,6,10,0.55); scrollbar-width: thin; scrollbar-color: rgba(255,255,255,0.06) transparent; }
    .club-row { display: flex; align-items: center; gap: 8px; padding: 6px 8px; border-radius: var(--radius-sm); transition: background .15s; }
    .club-row:hover { background: rgba(255,255,255,0.03); }
    .club-row input[type="text"], .club-row input[type="number"] { width: 80px; padding: 5px 8px; font-size: 12px; }
    .club-row label { display: flex; align-items: center; gap: 7px; flex: 1; font-weight: 400; margin: 0; cursor: pointer; font-size: 13px; text-transform: none; letter-spacing: 0; color: var(--text-main); }

    /* Preview table */
    .preview-table td:first-child { color: var(--text-muted); width: 200px; }

    /* Sortable list (tiebreaker) */
    .sortable-list { list-style: none; padding: 0; margin: 8px 0; max-width: 340px; }
    .sortable-list li { display: flex; align-items: center; gap: 10px; padding: 8px 12px; background: var(--bg-glass-strong); border: 1px solid var(--border-subtle); border-radius: var(--radius-sm); margin-bottom: 5px; cursor: grab; user-select: none; font-size: 13px; transition: border-color .15s; }
    .sortable-list li.drag-over { border-color: var(--border-glow); background: var(--accent-soft); }
    .drag-handle { color: var(--text-muted); font-size: 13px; }
    fieldset[disabled] .sortable-list li { cursor: default; opacity: 0.5; }
    </style>
</head>
<body>
<?php require_once dirname(__FILE__) . '/../includes/topheader.php'; ?>
<style>
/* Сдвиг админ-сайдбара под единый липкий хедер (78px) */
.admin-sidebar { top: 78px; height: calc(100vh - 78px); }
@media (max-width: 900px) { .admin-sidebar { top: 78px; } }
</style>
<div class="ambient"></div>
<div class="grain"></div>
<div class="admin-shell">

<aside class="admin-sidebar" id="adminSidebar">
    <a class="sb-brand" href="index.php">
        <span class="logo-mark">PM</span>
        <span class="logo-text">PM5<small>ADMIN</small></span>
    </a>
    <button type="button" class="sb-toggle" onclick="document.getElementById('adminSidebar').classList.toggle('open')">
        <i class="fa-solid fa-bars"></i> Меню
    </button>
    <div class="nav-collapsible">
        <a class="nav-item <?php echo $current === 'index.php' ? 'active' : ''; ?>" href="index.php" style="margin-top:10px;">
            <i class="fa-solid fa-gauge"></i> Дашборд
        </a>
        <?php foreach ($groups as $gname => $g): ?>
        <div class="nav-group">
            <div class="nav-group-title"><i class="fa-solid <?php echo $g['icon']; ?>"></i> <?php echo admin_h($gname); ?></div>
            <?php foreach ($g['items'] as $file => $it): ?>
            <a class="nav-item <?php echo $file === $current ? 'active' : ''; ?>" href="<?php echo admin_h($file); ?>">
                <i class="fa-solid <?php echo $it[0]; ?>"></i> <?php echo admin_h($it[1]); ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        <a class="sb-back" href="../dashboard.php"><i class="fa fa-arrow-left"></i> В кабинет</a>
    </div>
</aside>

<main class="admin-main">
<div class="admin-main-inner">
    <div class="page-head">
        <h1><?php echo admin_h($title); ?></h1>
        <div class="sub"><?php echo admin_h($subtitle); ?></div>
    </div>
<?php
    }
}

if (!function_exists('admin_page_end')) {
    function admin_page_end() {
        ?>
</div><!-- /.admin-main-inner -->
</main>
</div><!-- /.admin-shell -->
</body>
</html>
<?php
    }
}
