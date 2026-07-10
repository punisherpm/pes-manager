<?php
/**
 * Назначение ИО (исполняющих обязанности) — модератор/админ.
 *
 * Модератор выбирает замещаемого тренера и назначает заместителей по контекстам
 * (чемпионат / еврокубки / сборная) с указанием срока. Правила пригодности
 * проверяются мягко: неподходящий кандидат помечается, но назначить можно.
 * Логика — includes/io_helpers.php.
 */

require_once '../includes/auth.php';
require_once '../includes/io_helpers.php';
require_once '_layout.php';

if (!mod_is_allowed()) {
    die('Доступ запрещён.');
}
pm5_io_ensure_schema($pdo);

$me        = (int)$_SESSION['user']['id'];
$season_id = pm5_io_active_season_id($pdo);
$message = ''; $error = ''; $warning = '';

$CONTEXT_LABELS = array(
    'championship'  => 'Чемпионат',
    'ec'            => 'Еврокубки (ЕК)',
    'national_team' => 'Сборная',
);

// ── Список тренеров для выпадающих списков ───────────────────────────────
$users = $pdo->query("SELECT id, username FROM users ORDER BY username")->fetchAll();
$unames = array();
foreach ($users as $u) $unames[(int)$u['id']] = $u['username'];

// Рендер опций кандидатов с пометкой пригодности для контекста.
function io_render_candidates($pdo, $users, $context, $target_id, $season_id, $target_club_id = 0) {
    $html = '<option value="">— выберите ИО —</option>';
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        if ($target_id > 0 && $uid === (int)$target_id) continue;
        list($ok, $reason) = pm5_io_eligibility($pdo, $context, $target_id, $uid, $season_id, $target_club_id);
        $mark = $ok ? '✓ ' : '⚠ ';
        $suffix = $ok ? '' : ' — ' . $reason;
        $html .= '<option value="' . $uid . '">' . $mark . mod_h($u['username']) . mod_h($suffix) . '</option>';
    }
    return $html;
}

// Ближайшие матчи замещаемого (для разовой замены).
function io_target_matches($pdo, $target_id, $season_id) {
    $club = pm5_io_user_club($pdo, $target_id);
    $nt   = pm5_io_user_nt($pdo, $target_id);
    $conds = array(); $params = array($season_id);
    if ($club) {
        $conds[] = "(m.home_club_id = ? OR m.away_club_id = ?)";
        $params[] = (int)$club['id']; $params[] = (int)$club['id'];
    }
    if ($nt) {
        $conds[] = "(m.home_national_team_id = ? OR m.away_national_team_id = ?)";
        $params[] = (int)$nt['id']; $params[] = (int)$nt['id'];
    }
    if (!$conds) return array();
    $where = '(' . implode(' OR ', $conds) . ')';
    $sql = "SELECT m.id, m.scheduled_date, COALESCE(c.category,'') AS category, c.name AS comp_name,
                   COALESCE(hc.name, hn.name) AS home_name, COALESCE(ac.name, an.name) AS away_name,
                   cr.name AS round_name
            FROM matches m
            JOIN competitions c ON c.id = m.competition_id
            JOIN competition_rounds cr ON cr.id = m.round_id
            LEFT JOIN clubs hc ON hc.id = m.home_club_id
            LEFT JOIN clubs ac ON ac.id = m.away_club_id
            LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
            LEFT JOIN national_teams an ON an.id = m.away_national_team_id
            WHERE c.season_id = ? AND m.status = 'scheduled'
              AND (c.category IN ('Чемпионат','ЕК','ЧМ') OR c.type = 'league'
                   OR c.participant_type = 'national_team' OR c.ec_tier IN ('ucl','uel'))
              AND $where
            ORDER BY m.scheduled_date IS NULL, m.scheduled_date, m.id";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

// Ближайшие матчи клуба без тренера (для разовой замены).
function io_club_matches($pdo, $club_id, $season_id) {
    $sql = "SELECT m.id, m.scheduled_date, COALESCE(c.category,'') AS category, c.name AS comp_name,
                   COALESCE(hc.name, hn.name) AS home_name, COALESCE(ac.name, an.name) AS away_name
            FROM matches m
            JOIN competitions c ON c.id = m.competition_id
            JOIN competition_rounds cr ON cr.id = m.round_id
            LEFT JOIN clubs hc ON hc.id = m.home_club_id
            LEFT JOIN clubs ac ON ac.id = m.away_club_id
            LEFT JOIN national_teams hn ON hn.id = m.home_national_team_id
            LEFT JOIN national_teams an ON an.id = m.away_national_team_id
            WHERE c.season_id = ? AND m.status = 'scheduled'
              AND (c.category IN ('Чемпионат','ЕК') OR c.type = 'league' OR c.ec_tier IN ('ucl','uel'))
              AND (m.home_club_id = ? OR m.away_club_id = ?)
            ORDER BY m.scheduled_date IS NULL, m.scheduled_date, m.id";
    $st = $pdo->prepare($sql);
    $st->execute(array($season_id, (int)$club_id, (int)$club_id));
    return $st->fetchAll();
}

// ── POST ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($season_id <= 0) throw new Exception('Нет активного сезона.');

        if ($action === 'assign') {
            $target_id = isset($_POST['target_id']) ? (int)$_POST['target_id'] : 0;
            $target_club_id = isset($_POST['target_club_id']) ? (int)$_POST['target_club_id'] : 0;
            $context   = isset($_POST['context']) ? $_POST['context'] : '';
            $sub_id    = isset($_POST['substitute_id']) ? (int)$_POST['substitute_id'] : 0;
            $duration  = isset($_POST['duration_type']) ? $_POST['duration_type'] : '';
            $match_id  = isset($_POST['match_id']) ? (int)$_POST['match_id'] : 0;

            $valid_durations = array('match', 'week', '2weeks', '3weeks', 'first_leg', 'second_leg', 'season');
            if ($sub_id <= 0) throw new Exception('Укажите ИО.');
            if (!in_array($duration, $valid_durations, true)) throw new Exception('Неверный срок.');

            if ($target_club_id > 0) {
                // ── Клуб БЕЗ тренера ─────────────────────────────────────────
                $club = pm5_io_club_by_id($pdo, $target_club_id);
                if (!$club) throw new Exception('Клуб не найден.');
                $hm = $pdo->prepare("SELECT 1 FROM users WHERE club_id = ? LIMIT 1");
                $hm->execute(array($target_club_id));
                if ($hm->fetchColumn()) throw new Exception('У этого клуба есть тренер — выберите его в списке тренеров.');

                if ($duration === 'match') {
                    if ($match_id <= 0) throw new Exception('Выберите матч для разовой замены.');
                    $mc = $pdo->prepare("SELECT COALESCE(c.category,'') AS category, c.type AS comp_type, COALESCE(c.participant_type,'club') AS participant_type, COALESCE(c.ec_tier,'none') AS ec_tier FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
                    $mc->execute(array($match_id));
                    $mrow = $mc->fetch();
                    if (!$mrow) throw new Exception('Матч не найден.');
                    $context = pm5_io_comp_context($mrow['category'], $mrow['comp_type'], $mrow['participant_type'], $mrow['ec_tier']);
                } else {
                    $match_id = 0;
                }
                if (!in_array($context, array('championship', 'ec'), true)) {
                    throw new Exception('Для клуба без тренера доступны только Чемпионат и ЕК.');
                }

                list($ok, $reason) = pm5_io_eligibility($pdo, $context, 0, $sub_id, $season_id, $target_club_id);
                list($vf, $vu) = pm5_io_compute_window($pdo, $duration, $context, 0, $season_id, $target_club_id);

                $ins = $pdo->prepare("
                    INSERT INTO io_assignments
                        (substitute_user_id, target_user_id, target_club_id, context, season_id, duration_type, match_id, valid_from, valid_until, created_by, created_at)
                    VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $ins->execute(array($sub_id, $target_club_id, $context, $season_id, $duration, $match_id ?: null, $vf, $vu, $me));

                $message = 'Назначение создано: ' . mod_h($unames[$sub_id]) . ' играет за клуб «'
                         . mod_h($club['name']) . '» (' . mod_h($CONTEXT_LABELS[$context]) . ').';
                if (!$ok) {
                    $warning = 'Внимание: кандидат не проходит по правилам — «' . $reason . '». Назначение сохранено (мягкий режим).';
                }

            } else {
                // ── Замещаемый — тренер (как прежде) ─────────────────────────
                if ($target_id <= 0) throw new Exception('Укажите тренера или клуб.');
                if ($target_id === $sub_id) throw new Exception('ИО не может совпадать с замещаемым тренером.');

                if ($duration === 'match') {
                    if ($match_id <= 0) throw new Exception('Выберите матч для разовой замены.');
                    $mc = $pdo->prepare("SELECT COALESCE(c.category,'') AS category, c.type AS comp_type, COALESCE(c.participant_type,'club') AS participant_type, COALESCE(c.ec_tier,'none') AS ec_tier FROM matches m JOIN competitions c ON c.id = m.competition_id WHERE m.id = ?");
                    $mc->execute(array($match_id));
                    $mrow = $mc->fetch();
                    if (!$mrow) throw new Exception('Матч не найден.');
                    $context = pm5_io_comp_context($mrow['category'], $mrow['comp_type'], $mrow['participant_type'], $mrow['ec_tier']);
                    if ($context === null) throw new Exception('Для этого матча замена ИО не предусмотрена.');
                } else {
                    if (!in_array($context, array('championship', 'ec', 'national_team'), true)) {
                        throw new Exception('Неверный контекст.');
                    }
                    $match_id = 0;
                }

                list($ok, $reason) = pm5_io_eligibility($pdo, $context, $target_id, $sub_id, $season_id);
                list($vf, $vu) = pm5_io_compute_window($pdo, $duration, $context, $target_id, $season_id);

                $ins = $pdo->prepare("
                    INSERT INTO io_assignments
                        (substitute_user_id, target_user_id, context, season_id, duration_type, match_id, valid_from, valid_until, created_by, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $ins->execute(array($sub_id, $target_id, $context, $season_id, $duration, $match_id ?: null, $vf, $vu, $me));

                $message = 'Назначение создано: ' . mod_h($unames[$sub_id]) . ' замещает '
                         . mod_h($unames[$target_id]) . ' (' . mod_h($CONTEXT_LABELS[$context]) . ').';
                if (!$ok) {
                    $warning = 'Внимание: кандидат не проходит по правилам — «' . $reason . '». Назначение сохранено (мягкий режим).';
                }
            }

        } elseif ($action === 'revoke') {
            $aid = isset($_POST['assignment_id']) ? (int)$_POST['assignment_id'] : 0;
            $pdo->prepare("UPDATE io_assignments SET revoked_at = NOW(), revoked_by = ? WHERE id = ? AND revoked_at IS NULL")
                ->execute(array($me, $aid));
            $message = 'Назначение снято.';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// ── Выбранный замещаемый тренер ──────────────────────────────────────────
$target_id = isset($_GET['target']) ? (int)$_GET['target'] : (isset($_POST['target_id']) ? (int)$_POST['target_id'] : 0);

$t_has_champ = $t_has_ec = $t_has_nt = false;
$t_club = $t_nt = false; $t_ec_tier = 'none'; $t_league_name = '';
if ($target_id > 0 && $season_id > 0) {
    $t_club = pm5_io_user_club($pdo, $target_id);
    $t_nt   = pm5_io_user_nt($pdo, $target_id);
    $t_has_champ = (pm5_io_target_competition($pdo, 'championship', $target_id, $season_id) > 0);
    $t_has_ec    = (pm5_io_target_competition($pdo, 'ec', $target_id, $season_id) > 0);
    $t_has_nt    = ($t_nt !== false);
    $t_ec_tier   = pm5_io_user_ec_tier($pdo, $target_id, $season_id);
    if ($t_club) {
        $ln = $pdo->prepare("SELECT name FROM leagues WHERE id = ?");
        $ln->execute(array((int)$t_club['league_id']));
        $t_league_name = (string)$ln->fetchColumn();
    }
}

// ── Выбранный клуб БЕЗ тренера ────────────────────────────────────────────
$clubs_no_mgr = pm5_io_clubs_without_managers($pdo);
$target_club_id = isset($_GET['club']) ? (int)$_GET['club'] : 0;
$c_target = false; $c_has_champ = $c_has_ec = false; $c_league_name = '';
if ($target_club_id > 0 && $season_id > 0) {
    $c_target = pm5_io_club_by_id($pdo, $target_club_id);
    if ($c_target) {
        $c_has_champ = (pm5_io_target_competition($pdo, 'championship', 0, $season_id, $target_club_id) > 0);
        $c_has_ec    = (pm5_io_target_competition($pdo, 'ec', 0, $season_id, $target_club_id) > 0);
        $ln = $pdo->prepare("SELECT name FROM leagues WHERE id = ?");
        $ln->execute(array((int)$c_target['league_id']));
        $c_league_name = (string)$ln->fetchColumn();
    }
}

// ── Активные назначения ──────────────────────────────────────────────────
try {
    $active = $pdo->query("
        SELECT a.*, cl.name AS target_club_name
        FROM io_assignments a
        LEFT JOIN clubs cl ON cl.id = a.target_club_id
        WHERE a.revoked_at IS NULL ORDER BY a.created_at DESC
    ")->fetchAll();
} catch (Exception $e) {
    $active = $pdo->query("SELECT * FROM io_assignments WHERE revoked_at IS NULL ORDER BY created_at DESC")->fetchAll();
}

// Открытые запросы тренеров на ИО (для контроля; закрывают их сами тренеры).
$open_requests = array();
try {
    $open_requests = $pdo->query("
        SELECT r.*, u.username AS requester_name, t.username AS target_name, cl.name AS target_club_name
        FROM io_requests r
        LEFT JOIN users u ON u.id = r.requester_user_id
        LEFT JOIN users t ON t.id = r.target_substitute_user_id
        LEFT JOIN clubs cl ON cl.id = r.target_club_id
        WHERE r.status = 'open' ORDER BY r.created_at DESC
    ")->fetchAll();
} catch (Exception $e) { $open_requests = array(); }

$tier_label = array('ucl' => 'ЛЧ', 'uel' => 'ЛЕ', 'none' => '—');

mod_page_start('Назначение ИО', 'Исполняющие обязанности — замена тренеров на оформление матчей');
?>
<style>
.io-ctx { border:1px solid rgba(255,255,255,.07); border-radius:14px; padding:14px 16px; margin-bottom:14px; }
.io-ctx h4 { margin:0 0 6px; font-size:15px; color:var(--text-main); }
.io-meta { font-size:13px; color:var(--text-muted); margin-bottom:12px; }
.io-meta strong { color:var(--text-main); }
.io-rule { font-size:12px; color:var(--text-muted); margin-top:2px; }
.io-rule strong { color:var(--accent); }
.io-badge { font-size:11px; padding:2px 9px; border-radius:999px; background:var(--accent-soft); border:1px solid var(--border-glow); color:var(--accent); }
.io-row { display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-top:8px; }
.io-row > div { flex: 0 1 auto; }
.btn-danger { background:var(--danger-soft); border-color:rgba(255,92,92,.3); color:#ffb0b0; }
.btn-danger:hover { background:rgba(255,92,92,.22); color:#ffb0b0; }
</style>

<?php if ($message): ?><div class="notice notice-success"><?php echo $message; ?></div><?php endif; ?>
<?php if ($warning): ?><div class="notice" style="background:rgba(255,184,77,.1);border:1px solid rgba(255,184,77,.35);color:#ffd089;"><?php echo mod_h($warning); ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?php echo mod_h($error); ?></div><?php endif; ?>
<?php if ($season_id <= 0): ?><div class="notice notice-error">Нет активного сезона — назначения работают в рамках активного сезона.</div><?php endif; ?>

<!-- Выбор замещаемого тренера -->
<section class="panel">
    <h3>Кого заменяем</h3>
    <form method="get">
        <div class="io-row">
            <div style="min-width:300px;">
                <label for="target">Замещаемый тренер</label>
                <select name="target" id="target" onchange="this.form.submit()">
                    <option value="0">— выберите тренера —</option>
                    <?php foreach ($users as $u): ?>
                    <option value="<?php echo (int)$u['id']; ?>" <?php echo $target_id === (int)$u['id'] ? 'selected' : ''; ?>><?php echo mod_h($u['username']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><div><button class="btn btn-primary" type="submit">Выбрать</button></div></noscript>
        </div>
    </form>
    <?php if ($clubs_no_mgr): ?>
    <form method="get" style="margin-top:10px;">
        <div class="io-row">
            <div style="min-width:300px;">
                <label for="club">…или клуб без тренера</label>
                <select name="club" id="club" onchange="this.form.submit()">
                    <option value="0">— выберите клуб без тренера —</option>
                    <?php foreach ($clubs_no_mgr as $c): ?>
                    <option value="<?php echo (int)$c['club_id']; ?>" <?php echo $target_club_id === (int)$c['club_id'] ? 'selected' : ''; ?>><?php echo mod_h($c['club_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><div><button class="btn btn-primary" type="submit">Выбрать</button></div></noscript>
        </div>
        <div class="io-rule" style="margin-top:4px;">Заменять может тренер из <strong>другой</strong> лиги. Уведомление получат все подходящие кандидаты только при открытом поиске; здесь вы назначаете ИО напрямую.</div>
    </form>
    <?php endif; ?>
</section>

<?php if ($target_id > 0 && $season_id > 0): ?>
<section class="panel">
    <div class="io-meta">
        Тренер: <strong><?php echo mod_h($unames[$target_id]); ?></strong>
        <?php if ($t_club): ?> · Лига: <strong><?php echo mod_h($t_league_name !== '' ? $t_league_name : '—'); ?></strong><?php endif; ?>
        <?php if ($t_has_ec): ?> · Ярус ЕК: <strong><?php echo mod_h($tier_label[$t_ec_tier]); ?></strong><?php endif; ?>
        <?php if ($t_has_nt): ?> · Сборная: <strong><?php echo mod_h($t_nt['name']); ?></strong><?php endif; ?>
    </div>

    <?php if (!$t_has_champ && !$t_has_ec && !$t_has_nt): ?>
    <div class="muted">У этого тренера нет соревнований в активном сезоне (чемпионат / ЕК / сборная). Доступна только разовая замена на матч (если матчи есть).</div>
    <?php endif; ?>

    <?php
    $duration_select = function ($name) {
        $opts = array(
            'week' => '1 неделя', '2weeks' => '2 недели', '3weeks' => '3 недели',
            'first_leg' => '1-й круг', 'second_leg' => '2-й круг', 'season' => 'Весь сезон',
        );
        $h = '<select name="' . $name . '">';
        foreach ($opts as $v => $l) $h .= '<option value="' . $v . '">' . $l . '</option>';
        $h .= '</select>';
        return $h;
    };
    ?>

    <?php if ($t_has_champ): ?>
    <div class="io-ctx">
        <h4>Чемпионат</h4>
        <div class="io-rule">Заменять может тренер из <strong>другого</strong> чемпионата (другая лига).</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_id" value="<?php echo $target_id; ?>">
            <input type="hidden" name="context" value="championship">
            <div class="io-row">
                <div style="min-width:340px;"><label>Кто замещает (ИО)</label><select name="substitute_id" required><?php echo io_render_candidates($pdo, $users, 'championship', $target_id, $season_id); ?></select></div>
                <div><label>Срок</label><?php echo $duration_select('duration_type'); ?></div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($t_has_ec): ?>
    <div class="io-ctx">
        <h4>Еврокубки (ЕК) <span class="io-badge"><?php echo mod_h($tier_label[$t_ec_tier]); ?></span></h4>
        <div class="io-rule">Тренер <strong>той же лиги</strong>, играющий в ЛЕ или вне ЕК (тренер из ЛЧ замещать не может).</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_id" value="<?php echo $target_id; ?>">
            <input type="hidden" name="context" value="ec">
            <div class="io-row">
                <div style="min-width:340px;"><label>Кто замещает (ИО)</label><select name="substitute_id" required><?php echo io_render_candidates($pdo, $users, 'ec', $target_id, $season_id); ?></select></div>
                <div><label>Срок</label><?php echo $duration_select('duration_type'); ?></div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($t_has_nt): ?>
    <div class="io-ctx">
        <h4>Сборная</h4>
        <div class="io-rule">Заменять может тренер, у которого <strong>нет сборной</strong>.</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_id" value="<?php echo $target_id; ?>">
            <input type="hidden" name="context" value="national_team">
            <div class="io-row">
                <div style="min-width:340px;"><label>Кто замещает (ИО)</label><select name="substitute_id" required><?php echo io_render_candidates($pdo, $users, 'national_team', $target_id, $season_id); ?></select></div>
                <div><label>Срок</label><?php echo $duration_select('duration_type'); ?></div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php
    $t_matches = io_target_matches($pdo, $target_id, $season_id);
    if ($t_matches):
    ?>
    <div class="io-ctx">
        <h4>Разовая замена — один матч</h4>
        <div class="io-rule">Доступ только к выбранному матчу (а не на всю неделю). Контекст определится автоматически по соревнованию. Пометки пригодности здесь не показываются — проверьте правило вручную.</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_id" value="<?php echo $target_id; ?>">
            <input type="hidden" name="duration_type" value="match">
            <div class="io-row">
                <div style="min-width:360px;">
                    <label>Матч</label>
                    <select name="match_id" required>
                        <option value="">— выберите матч —</option>
                        <?php foreach ($t_matches as $m): ?>
                        <option value="<?php echo (int)$m['id']; ?>">
                            [<?php echo mod_h($m['category']); ?>] <?php echo mod_h($m['home_name']); ?> — <?php echo mod_h($m['away_name']); ?><?php echo $m['scheduled_date'] ? ' · ' . mod_h(substr($m['scheduled_date'], 0, 10)) : ''; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="min-width:300px;">
                    <label>Кто замещает (ИО)</label>
                    <select name="substitute_id" required>
                        <option value="">— выберите ИО —</option>
                        <?php foreach ($users as $u): if ((int)$u['id'] === $target_id) continue; ?>
                        <option value="<?php echo (int)$u['id']; ?>"><?php echo mod_h($u['username']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить на матч</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($target_club_id > 0 && $c_target && $season_id > 0): ?>
<section class="panel">
    <div class="io-meta">
        Клуб без тренера: <strong><?php echo mod_h($c_target['name']); ?></strong>
        · Лига: <strong><?php echo mod_h($c_league_name !== '' ? $c_league_name : '—'); ?></strong>
    </div>

    <?php if (!$c_has_champ && !$c_has_ec): ?>
    <div class="muted">У этого клуба нет соревнований (чемпионат / ЕК) в активном сезоне. Доступна только разовая замена на матч (если матчи есть).</div>
    <?php endif; ?>

    <?php
    $club_dur_select = function ($name) {
        $opts = array('week'=>'1 неделя','2weeks'=>'2 недели','3weeks'=>'3 недели','first_leg'=>'1-й круг','second_leg'=>'2-й круг','season'=>'Весь сезон');
        $h = '<select name="' . $name . '">';
        foreach ($opts as $v => $l) $h .= '<option value="' . $v . '">' . $l . '</option>';
        return $h . '</select>';
    };
    ?>

    <?php if ($c_has_champ): ?>
    <div class="io-ctx">
        <h4>Чемпионат</h4>
        <div class="io-rule">Заменять может тренер из <strong>другой</strong> лиги.</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_club_id" value="<?php echo $target_club_id; ?>">
            <input type="hidden" name="context" value="championship">
            <div class="io-row">
                <div style="min-width:340px;"><label>Кто играет (ИО)</label><select name="substitute_id" required><?php echo io_render_candidates($pdo, $users, 'championship', 0, $season_id, $target_club_id); ?></select></div>
                <div><label>Срок</label><?php echo $club_dur_select('duration_type'); ?></div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($c_has_ec): ?>
    <div class="io-ctx">
        <h4>Еврокубки (ЕК)</h4>
        <div class="io-rule">Тренер <strong>той же лиги</strong>, играющий в ЛЕ или вне ЕК (тренер из ЛЧ замещать не может).</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_club_id" value="<?php echo $target_club_id; ?>">
            <input type="hidden" name="context" value="ec">
            <div class="io-row">
                <div style="min-width:340px;"><label>Кто играет (ИО)</label><select name="substitute_id" required><?php echo io_render_candidates($pdo, $users, 'ec', 0, $season_id, $target_club_id); ?></select></div>
                <div><label>Срок</label><?php echo $club_dur_select('duration_type'); ?></div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php
    $c_matches = io_club_matches($pdo, $target_club_id, $season_id);
    if ($c_matches):
    ?>
    <div class="io-ctx">
        <h4>Разовая замена — один матч</h4>
        <div class="io-rule">Доступ только к выбранному матчу. Контекст определится автоматически по соревнованию.</div>
        <form method="post">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="target_club_id" value="<?php echo $target_club_id; ?>">
            <input type="hidden" name="duration_type" value="match">
            <div class="io-row">
                <div style="min-width:360px;">
                    <label>Матч</label>
                    <select name="match_id" required>
                        <option value="">— выберите матч —</option>
                        <?php foreach ($c_matches as $m): ?>
                        <option value="<?php echo (int)$m['id']; ?>">[<?php echo mod_h($m['category']); ?>] <?php echo mod_h($m['home_name']); ?> — <?php echo mod_h($m['away_name']); ?><?php echo $m['scheduled_date'] ? ' · ' . mod_h(substr($m['scheduled_date'], 0, 10)) : ''; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="min-width:300px;">
                    <label>Кто играет (ИО)</label>
                    <select name="substitute_id" required>
                        <option value="">— выберите ИО —</option>
                        <?php foreach ($users as $u): ?>
                        <option value="<?php echo (int)$u['id']; ?>"><?php echo mod_h($u['username']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>&nbsp;</label><button class="btn btn-primary" type="submit">Назначить на матч</button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- Открытые запросы тренеров -->
<section class="panel">
    <h3>Открытые запросы тренеров на ИО</h3>
    <?php if (!$open_requests): ?>
    <div class="muted">Открытых запросов нет. Тренеры создают их сами; подходящие тренеры закрывают без вашего участия.</div>
    <?php else: ?>
    <table>
        <thead><tr><th>Тренер</th><th>Контекст</th><th>Срок</th><th>Кому</th><th>Комментарий</th><th>Создан</th></tr></thead>
        <tbody>
            <?php foreach ($open_requests as $r): ?>
            <tr>
                <td><?php echo $r['requester_name'] ? mod_h($r['requester_name']) : (isset($r['target_club_name']) && $r['target_club_name'] ? mod_h($r['target_club_name']) . ' <span class="muted">(клуб без тренера)</span>' : '<span class="muted">—</span>'); ?></td>
                <td><span class="io-badge"><?php echo mod_h(pm5_io_context_label($r['context'])); ?></span></td>
                <td><?php echo mod_h(pm5_io_duration_label($r['duration_type'])); ?></td>
                <td><?php echo $r['target_name'] ? mod_h($r['target_name']) : '<span class="muted">открытый</span>'; ?></td>
                <td><?php echo $r['comment'] ? mod_h($r['comment']) : '—'; ?></td>
                <td><?php echo mod_h(substr($r['created_at'], 0, 16)); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<!-- Активные назначения -->
<section class="panel">
    <h3>Активные назначения ИО</h3>
    <?php if (!$active): ?>
    <div class="muted">Активных назначений нет.</div>
    <?php else: ?>
    <table>
        <thead>
            <tr><th>ИО</th><th>Замещает</th><th>Контекст</th><th>Срок</th><th>Действует до</th><th></th></tr>
        </thead>
        <tbody>
            <?php foreach ($active as $a): ?>
            <tr>
                <td><?php echo mod_h(isset($unames[(int)$a['substitute_user_id']]) ? $unames[(int)$a['substitute_user_id']] : ('#' . (int)$a['substitute_user_id'])); ?></td>
                <td><?php
                    if (!empty($a['target_user_id']) && isset($unames[(int)$a['target_user_id']])) {
                        echo mod_h($unames[(int)$a['target_user_id']]);
                    } elseif (!empty($a['target_club_name'])) {
                        echo mod_h($a['target_club_name']) . ' <span class="muted">(клуб без тренера)</span>';
                    } else {
                        echo '<span class="muted">—</span>';
                    }
                ?></td>
                <td><span class="io-badge"><?php echo mod_h(isset($CONTEXT_LABELS[$a['context']]) ? $CONTEXT_LABELS[$a['context']] : $a['context']); ?></span></td>
                <td><?php echo mod_h(pm5_io_duration_label($a['duration_type'])); ?><?php echo ($a['duration_type'] === 'match' && $a['match_id']) ? ' (#' . (int)$a['match_id'] . ')' : ''; ?></td>
                <td><?php echo $a['valid_until'] ? mod_h(substr($a['valid_until'], 0, 16)) : ($a['duration_type'] === 'match' ? '— матч —' : 'конец сезона'); ?></td>
                <td>
                    <form method="post" onsubmit="return confirm('Снять это назначение ИО?');" style="margin:0;">
                        <input type="hidden" name="action" value="revoke">
                        <input type="hidden" name="assignment_id" value="<?php echo (int)$a['id']; ?>">
                        <input type="hidden" name="target_id" value="<?php echo (int)$a['target_user_id']; ?>">
                        <button class="btn btn-danger" type="submit" style="padding:5px 13px;font-size:12px;">Снять</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<?php mod_page_end(); ?>
