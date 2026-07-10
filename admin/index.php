<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

// Живая статистика (безопасно — при любой ошибке просто не показываем)
$stats = array('users' => null, 'clubs' => null, 'players' => null, 'disputes' => null);
try {
    $stats['users']   = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $stats['clubs']   = (int)$pdo->query("SELECT COUNT(*) FROM clubs")->fetchColumn();
    $stats['players'] = (int)$pdo->query("SELECT COUNT(*) FROM players")->fetchColumn();
    $stats['disputes'] = (int)$pdo->query("
        SELECT COUNT(*) FROM matches m
        JOIN competitions c ON c.id = m.competition_id
        JOIN competition_rounds cr ON cr.id = m.round_id
        WHERE m.status = 'scheduled' AND cr.deadline IS NOT NULL
          AND cr.deadline <= NOW() AND c.status = 'active'
    ")->fetchColumn();
} catch (Exception $e) { /* таблицы могут отличаться — пропускаем */ }

$groups = admin_menu_groups();

admin_page_start('Админ-панель PM5', 'Управление проектом — пользователи, клубы, соревнования, база игроков.');
?>

<div class="dash-stats">
    <div class="stat-card">
        <i class="fa-solid fa-users stat-ico"></i>
        <div class="stat-val"><?php echo $stats['users'] !== null ? $stats['users'] : '—'; ?></div>
        <div class="stat-lbl">Пользователей</div>
    </div>
    <div class="stat-card">
        <i class="fa-solid fa-shield-halved stat-ico"></i>
        <div class="stat-val"><?php echo $stats['clubs'] !== null ? $stats['clubs'] : '—'; ?></div>
        <div class="stat-lbl">Клубов</div>
    </div>
    <div class="stat-card">
        <i class="fa-solid fa-user-group stat-ico"></i>
        <div class="stat-val"><?php echo $stats['players'] !== null ? number_format($stats['players'], 0, '', ' ') : '—'; ?></div>
        <div class="stat-lbl">Игроков</div>
    </div>
    <div class="stat-card <?php echo (!empty($stats['disputes'])) ? 'alert' : ''; ?>">
        <i class="fa-solid fa-scale-balanced stat-ico"></i>
        <div class="stat-val"><?php echo $stats['disputes'] !== null ? $stats['disputes'] : '—'; ?></div>
        <div class="stat-lbl">
            Спорных матчей
            <?php if (!empty($stats['disputes'])): ?>· <a href="match_disputes.php" style="color:var(--accent);">разобрать</a><?php endif; ?>
        </div>
    </div>
</div>

<div class="dash-grid">
    <?php foreach ($groups as $gname => $g): ?>
    <div class="dash-card">
        <div class="dash-card-head">
            <span class="ic"><i class="fa-solid <?php echo $g['icon']; ?>"></i></span>
            <span class="t"><?php echo admin_h($gname); ?></span>
        </div>
        <div class="dash-links">
            <?php foreach ($g['items'] as $file => $it): ?>
            <a class="dash-link" href="<?php echo admin_h($file); ?>">
                <i class="fa-solid <?php echo $it[0]; ?>"></i> <?php echo admin_h($it[1]); ?>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php admin_page_end(); ?>
