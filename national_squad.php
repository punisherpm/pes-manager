<?php
/**
 * Вызов в сборную (call-up) — страница тренера сборной.
 * См. docs/NATIONAL_TEAMS.md §4.
 *
 * Доступ: тренер своей сборной (national_teams.manager_id == user.id) либо админ.
 * Редактирование заявки доступно, только пока открыто окно (ЧМ сезона не стартовал).
 */
require_once 'includes/auth.php';
require_once 'includes/helpers.php';
require_once 'includes/money_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

$user_id   = (int)$_SESSION['user']['id'];
$is_admin  = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');

// --- Определяем сборную ---
$team = null;
$req_team_id = isset($_GET['team_id']) ? (int)$_GET['team_id'] : 0;
if ($req_team_id > 0 && $is_admin) {
    $team = pm5_nt_get_team($pdo, $req_team_id);
} else {
    // Сборная, которой управляет текущий пользователь
    $st = $pdo->prepare("SELECT * FROM national_teams WHERE manager_id = ? LIMIT 1");
    $st->execute(array($user_id));
    $team = $st->fetch() ?: null;
    // Админ без своей сборной — берём первую (для просмотра)
    if (!$team && $is_admin) {
        $team = $pdo->query("SELECT * FROM national_teams ORDER BY name ASC LIMIT 1")->fetch() ?: null;
    }
}

// Список всех сборных для переключателя (только админ)
$all_teams = array();
if ($is_admin) {
    $all_teams = $pdo->query("SELECT id, name, country, logo FROM national_teams ORDER BY name ASC")->fetchAll();
}

$season_id   = pm5_nt_active_season_id($pdo);
$is_manager  = $team && ((int)$team['manager_id'] === $user_id);
$can_edit    = $team && $season_id && ($is_manager || $is_admin);
$window_open = $team && $season_id ? pm5_nt_squad_window_open($pdo, $season_id) : false;
$deadline    = $season_id ? pm5_nt_squad_deadline($pdo, $season_id) : null;

$message = '';
$errors  = array();

// --- Сохранение заявки ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $team) {
    if (!$can_edit) {
        $errors[] = 'Недостаточно прав для изменения заявки.';
    } elseif (!$window_open) {
        $errors[] = 'Окно вызова закрыто: ЧМ сезона уже стартовал. Заявка заморожена.';
    } else {
        // Выбор приходит как массив строк: число = players.id (заигран),
        // 'roster:<id_pes>' = незаигранный из реестра (перенесётся в players).
        $raw = isset($_POST['players']) && is_array($_POST['players']) ? $_POST['players'] : array();
        $reg_ids = array();
        $roster_pes = array();
        foreach ($raw as $v) {
            if (preg_match('/^roster:(\d+)$/', (string)$v, $m)) {
                $roster_pes[] = (int)$m[1];
            } elseif ((int)$v > 0) {
                $reg_ids[] = (int)$v;
            }
        }
        $res = pm5_nt_set_squad_mixed($pdo, (int)$team['id'], (int)$season_id, $reg_ids, $roster_pes, $user_id);
        if ($res['ok']) {
            $message = 'Заявка сохранена.';
        } else {
            $errors = $res['errors'];
        }
    }
}

// --- Данные для отображения ---
$eligible = $team ? pm5_nt_eligible_players($pdo, (int)$team['id']) : array();
$squad    = ($team && $season_id) ? pm5_nt_get_squad($pdo, (int)$team['id'], (int)$season_id) : array();
$in_squad = array();
foreach ($squad as $s) $in_squad[(int)$s['player_id']] = true;

$gk_total = 0;
foreach ($eligible as $e) if ($e['is_gk']) $gk_total++;

function ns_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Вызов в сборную — PM5</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="css/match-center.css?v=<?php echo @filemtime(__DIR__ . '/css/match-center.css'); ?>">
<style>
  /* Переключатель сборных (только админ) */
  .ns-switch { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:16px;
    padding:12px 14px; border:1px solid rgba(181,255,59,0.18); border-radius:14px;
    background:rgba(181,255,59,0.04); }
  .ns-switch .ns-switch-label { font-size:12px; font-weight:700; color:var(--accent);
    text-transform:uppercase; letter-spacing:.06em; }
  .ns-switch select { padding:8px 12px; border-radius:10px; border:1px solid rgba(255,255,255,0.12);
    background:rgba(5,6,10,0.7); color:var(--text-main); font-family:inherit; font-size:14px;
    outline:none; min-width:220px; cursor:pointer; }
  .ns-switch select:focus { border-color:rgba(181,255,59,0.4); box-shadow:0 0 0 3px rgba(181,255,59,0.07); }
  .ns-switch .ns-switch-hint { font-size:12px; color:var(--text-muted); }

  .ns-head { display:flex; align-items:center; gap:14px; margin-bottom:6px; }
  .ns-title { font-size:24px; font-weight:800; }
  .ns-counter { display:flex; gap:18px; flex-wrap:wrap; margin:14px 0; font-size:14px; }
  .ns-counter .pill { background:var(--bg-glass-strong); border:1px solid rgba(255,255,255,0.08);
    border-radius:999px; padding:7px 14px; }
  .ns-counter .pill b { font-family:var(--font-mono); }
  .ns-counter .ok { color:var(--accent); }
  .ns-counter .bad { color:#ff7a7a; }

  /* Двухколоночный layout: слева кандидаты, справа состав */
  .ns-grid2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; align-items:start; }
  @media (max-width:860px){ .ns-grid2 { grid-template-columns:1fr; } }
  .ns-col-title { font-size:13px; font-weight:700; color:var(--text-muted); text-transform:uppercase;
    letter-spacing:.06em; margin:0 0 8px; }

  .ns-search { position:relative; margin-bottom:8px; }
  .ns-search i { position:absolute; left:12px; top:50%; transform:translateY(-50%);
    color:var(--text-muted); font-size:12px; pointer-events:none; }
  .ns-search input { width:100%; padding:9px 30px 9px 32px; border-radius:10px;
    border:1px solid rgba(255,255,255,0.09); background:rgba(5,6,10,0.7); color:var(--text-main);
    font-family:inherit; font-size:13px; outline:none; }
  .ns-search input:focus { border-color:rgba(181,255,59,0.35); box-shadow:0 0 0 3px rgba(181,255,59,0.06); }
  .ns-search-clear { position:absolute; right:8px; top:50%; transform:translateY(-50%);
    border:none; background:none; color:var(--text-muted); font-size:17px; line-height:1;
    cursor:pointer; padding:0 4px; display:none; }
  .ns-search-clear:hover { color:var(--text-main); }
  .ns-search.has-val .ns-search-clear { display:block; }
  .ns-row.hidden, .ns-grouphdr.hidden { display:none; }
  .ns-no-results { color:var(--text-muted); font-size:13px; padding:10px 8px; display:none; }
  .ns-list { display:flex; flex-direction:column; gap:2px;
    max-height:600px; overflow-y:auto; padding:8px; border:1px solid rgba(255,255,255,0.07);
    border-radius:14px; background:rgba(5,6,10,0.45); }
  .ns-grouphdr { font-size:11px; font-weight:700; color:var(--accent); text-transform:uppercase;
    letter-spacing:.06em; padding:8px 8px 4px; position:sticky; top:-8px;
    background:rgba(8,10,16,0.92); backdrop-filter:blur(4px); z-index:1; }
  .ns-row { display:flex; align-items:center; gap:10px; padding:7px 9px; border-radius:10px;
    transition:background .12s; }
  .ns-row:hover { background:rgba(255,255,255,0.03); }
  .ns-row input { width:auto; flex:0 0 auto; accent-color:var(--accent); transform:scale(1.15); cursor:pointer; }
  .ns-photo { width:34px; height:34px; flex:0 0 auto; border-radius:8px; object-fit:cover;
    background:rgba(255,255,255,0.04); box-shadow:0 0 0 1px rgba(255,255,255,0.08); }
  .ns-photo-sm { width:24px; height:24px; flex:0 0 auto; border-radius:6px; object-fit:cover;
    background:rgba(255,255,255,0.04); box-shadow:0 0 0 1px rgba(255,255,255,0.08); }
  .ns-row.is-gk { background:rgba(181,255,59,0.05); }
  .ns-row.is-on { background:rgba(181,255,59,0.10); }
  .ns-pl-main { flex:1; min-width:0; }
  .ns-pl-name { font-weight:600; font-size:14px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .ns-link { color:var(--text-main); border-bottom:1px solid transparent; }
  .ns-link:hover { color:var(--accent); border-bottom-color:rgba(181,255,59,0.4); }
  .ns-pl-sub { font-size:11.5px; color:var(--text-muted); }
  .ns-pos { font-family:var(--font-mono); font-size:11px; color:var(--text-muted); }
  .ns-gk-badge { font-size:10px; font-weight:700; color:var(--accent); border:1px solid rgba(181,255,59,0.3);
    border-radius:6px; padding:1px 5px; }
  /* Незаигранный игрок из реестра — будет добавлен в базу при сохранении заявки */
  .ns-new-badge { font-size:10px; font-weight:700; color:#ffd591; border:1px solid rgba(255,184,77,0.35);
    border-radius:6px; padding:1px 5px; background:rgba(255,184,77,0.08); white-space:nowrap; }
  .ns-row.is-roster { background:rgba(255,184,77,0.04); }
  .ns-row.is-roster.is-on { background:rgba(181,255,59,0.10); }
  .ns-readonly-note { color:var(--text-muted); font-size:13px; margin:10px 0; }

  /* Панель выбранного состава */
  .ns-squad { border:1px solid rgba(255,255,255,0.07); border-radius:14px;
    background:rgba(5,6,10,0.45); padding:10px; max-height:600px; overflow-y:auto; }
  .ns-sqline { margin-bottom:10px; }
  .ns-sqline h5 { margin:0 0 5px; font-size:11px; font-weight:700; color:var(--accent);
    text-transform:uppercase; letter-spacing:.06em; }
  .ns-sqitem { display:flex; align-items:center; gap:8px; padding:5px 8px; border-radius:8px;
    background:rgba(255,255,255,0.03); margin-bottom:3px; font-size:13px; }
  .ns-sqitem .nm { flex:1; min-width:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .ns-sqitem .pos { font-family:var(--font-mono); font-size:10.5px; color:var(--text-muted); }
  .ns-sqitem .rm { cursor:pointer; color:#ff7a7a; font-size:14px; line-height:1; border:none;
    background:none; padding:0 2px; }
  .ns-sqitem .rm:hover { color:#ff4d4d; }
  .ns-sq-empty { color:var(--text-muted); font-size:12.5px; padding:6px 8px; }
</style>
</head>
<body>
<div class="ambient"></div>
<?php require_once 'includes/topheader.php'; ?>
<div class="page">
<div class="mc-container mc-container--mid">

<?php if ($is_admin && $all_teams): ?>
    <div class="ns-switch">
        <span class="ns-switch-label"><i class="fas fa-shield-halved"></i> Сборная</span>
        <select id="ntSwitch" onchange="if(this.value) location.href='national_squad.php?team_id='+this.value;">
            <?php foreach ($all_teams as $t): ?>
                <option value="<?php echo (int)$t['id']; ?>"
                    <?php echo ($team && (int)$team['id'] === (int)$t['id']) ? 'selected' : ''; ?>>
                    <?php echo ns_h($t['name']); ?><?php echo $t['country'] ? ' — ' . ns_h($t['country']) : ''; ?>
                </option>
            <?php endforeach; ?>
        </select>
        <span class="ns-switch-hint">режим админа — выберите сборную, чтобы вызвать игроков</span>
    </div>
<?php endif; ?>

<?php if (!$team): ?>
    <h1><i class="fas fa-flag-checkered" style="color:var(--accent);"></i> Вызов в сборную</h1>
    <div class="card" style="margin-top:16px;">
        <p class="ns-readonly-note">Вы не являетесь тренером сборной.</p>
    </div>
<?php else: ?>

    <div class="ns-head">
        <?php echo pm5_nt_logo_html($team, 40); ?>
        <div>
            <div class="ns-title"><?php echo ns_h($team['name']); ?></div>
            <div class="subtitle" style="margin:0;">
                Вызов в сборную
                <?php if (!$is_manager && $is_admin): ?>
                    <span style="color:var(--accent);">· режим админа</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($message): ?><div class="card" style="border-color:rgba(86,220,155,0.3);color:#a0f0c8;margin-bottom:12px;"><?php echo ns_h($message); ?></div><?php endif; ?>
    <?php if ($errors): ?>
        <div class="card" style="border-color:rgba(255,92,92,0.3);color:#ffb0b0;margin-bottom:12px;">
            <?php foreach ($errors as $e): ?><div><?php echo ns_h($e); ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if (!$season_id): ?>
        <div class="card"><p class="ns-readonly-note">Нет активного сезона — вызов недоступен.</p></div>
    <?php else: ?>

        <?php if (!$window_open): ?>
            <div class="card" style="border-color:rgba(255,184,77,0.3);margin-bottom:12px;">
                <div class="ns-readonly-note" style="color:#ffd591;">
                    <i class="fas fa-lock"></i> Срок подачи заявок истёк<?php
                        echo $deadline ? ' (' . ns_h(pm5_format_dt($deadline, 'd.m.Y H:i', true)) . ')' : ''; ?>.
                    Заявка заморожена (показана только для просмотра).
                </div>
            </div>
        <?php elseif ($deadline): ?>
            <div class="ns-readonly-note">
                <i class="fas fa-clock" style="color:var(--accent);"></i>
                Редактировать заявку можно до <strong><?php echo ns_h(pm5_format_dt($deadline, 'd.m.Y H:i', true)); ?></strong>.
            </div>
        <?php else: ?>
            <div class="ns-readonly-note">
                <i class="fas fa-clock" style="color:var(--accent);"></i>
                Срок подачи заявок не ограничен.
            </div>
        <?php endif; ?>

        <div class="ns-counter">
            <span class="pill">Выбрано: <b id="cntSel">0</b> / <?php echo PM5_NT_SQUAD_SIZE; ?></span>
            <span class="pill">ВРТ: <b id="cntGk" class="bad">0</b> <span class="ns-pos">(мин. <?php echo PM5_NT_MIN_GK; ?>)</span></span>
            <span class="pill">ЗАЩ: <b id="cntDef">0</b></span>
            <span class="pill">ПЗ: <b id="cntMid">0</b></span>
            <span class="pill">НАП: <b id="cntAtt">0</b></span>
            <span class="pill">Кандидатов: <b><?php echo count($eligible); ?></b></span>
        </div>

        <?php if (!$eligible): ?>
            <div class="card">
                <p class="ns-readonly-note">
                    Нет игроков с гражданством «<?php echo ns_h(pm5_nt_eligibility_nationality($team)); ?>».
                    Проверьте, что нация подбора сборной совпадает с <code>players.nationality</code>.
                </p>
            </div>
        <?php else: ?>
        <form method="post" id="squadForm">
            <div class="ns-grid2">
                <!-- Левая колонка: кандидаты -->
                <div>
                    <div class="ns-col-title">Кандидаты</div>
                    <div class="ns-search">
                        <i class="fas fa-magnifying-glass"></i>
                        <input type="text" id="nsSearch" placeholder="Поиск по фамилии…" autocomplete="off">
                        <button type="button" id="nsSearchClear" class="ns-search-clear" title="Очистить">&times;</button>
                    </div>
                    <div class="ns-list" id="nsList">
                        <?php
                        $cur_line = null;
                        foreach ($eligible as $p):
                            $key     = $p['key'];
                            $is_reg  = !empty($p['registered']);
                            $checked = $is_reg && isset($in_squad[$p['pid']]);
                            if ($p['line'] !== $cur_line):
                                $cur_line = $p['line'];
                        ?>
                            <div class="ns-grouphdr"><?php echo ns_h(pm5_nt_line_label($cur_line)); ?></div>
                        <?php endif; ?>
                            <div class="ns-row <?php echo $p['is_gk'] ? 'is-gk' : ''; ?> <?php echo $checked ? 'is-on' : ''; ?> <?php echo $is_reg ? '' : 'is-roster'; ?>"
                                 data-id="<?php echo ns_h($key); ?>"
                                 data-reg="<?php echo $is_reg ? 1 : 0; ?>"
                                 data-line="<?php echo ns_h($p['line']); ?>"
                                 data-name="<?php echo ns_h($p['name']); ?>"
                                 data-pos="<?php echo ns_h(pm5_display_positions($p['position'])); ?>"
                                 data-photo="<?php echo ns_h($p['photo']); ?>">
                                <input type="checkbox" name="players[]" value="<?php echo ns_h($key); ?>"
                                       class="ns-cb" data-gk="<?php echo $p['is_gk'] ? 1 : 0; ?>"
                                       <?php echo $checked ? 'checked' : ''; ?>
                                       <?php echo (!$can_edit || !$window_open) ? 'disabled' : ''; ?>>
                                <img class="ns-photo" src="<?php echo ns_h($p['photo']); ?>" alt="" loading="lazy"
                                     onerror="this.onerror=null;this.src='img/players/default.png';">
                                <div class="ns-pl-main">
                                    <div class="ns-pl-name">
                                        <?php if ($is_reg): ?>
                                            <a class="ns-link" href="player.php?id=<?php echo (int)$p['pid']; ?>" target="_blank" rel="noopener"><?php echo ns_h($p['name']); ?></a>
                                        <?php else: ?>
                                            <span><?php echo ns_h($p['name']); ?></span>
                                            <span class="ns-new-badge" title="Игрок ещё не заигран на проекте. При сохранении заявки он будет добавлен в базу без клуба.">не заигран</span>
                                        <?php endif; ?>
                                        <?php if ($p['is_gk']): ?><span class="ns-gk-badge">GK</span><?php endif; ?>
                                    </div>
                                    <div class="ns-pl-sub">
                                        <span class="ns-pos"><?php echo ns_h(pm5_display_positions($p['position'])); ?></span>
                                        <?php if ($is_reg): ?>
                                            · <?php echo $p['club_name'] ? ns_h($p['club_name']) : '<span class="ns-pos">свободен</span>'; ?>
                                        <?php endif; ?>
                                        · <?php echo (int)$p['age']; ?> лет
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <div class="ns-no-results" id="nsNoResults">Никого не найдено.</div>
                    </div>
                </div>

                <!-- Правая колонка: выбранный состав -->
                <div>
                    <div class="ns-col-title">Состав сборной (<span id="cntSel2">0</span>/<?php echo PM5_NT_SQUAD_SIZE; ?>)</div>
                    <div class="ns-squad" id="squadPanel"></div>
                </div>
            </div>

            <?php if ($can_edit && $window_open): ?>
            <div style="margin-top:16px; display:flex; gap:10px; align-items:center;">
                <button type="submit" class="btn btn-primary" id="saveBtn">
                    <i class="fas fa-floppy-disk"></i> Сохранить заявку
                </button>
                <span id="validHint" class="ns-pos"></span>
            </div>
            <?php endif; ?>
        </form>
        <?php endif; ?>

    <?php endif; ?>
<?php endif; ?>

</div><!-- /.mc-container -->
</div><!-- /.page -->

<script>
(function(){
    var SIZE = <?php echo PM5_NT_SQUAD_SIZE; ?>, MINGK = <?php echo PM5_NT_MIN_GK; ?>;
    var EDITABLE = <?php echo ($can_edit && $window_open) ? 'true' : 'false'; ?>;
    var LINES = ['GK','DEF','MID','ATT'];
    var LABELS = {GK:'Вратари', DEF:'Защитники', MID:'Полузащитники', ATT:'Нападающие'};

    var rows = Array.prototype.slice.call(document.querySelectorAll('.ns-row'));
    var cbs  = Array.prototype.slice.call(document.querySelectorAll('.ns-cb'));
    if (!rows.length) return;

    var rowById = {};
    rows.forEach(function(r){ rowById[r.getAttribute('data-id')] = r; });

    var els = {
        sel: document.getElementById('cntSel'),  sel2: document.getElementById('cntSel2'),
        gk: document.getElementById('cntGk'),    def: document.getElementById('cntDef'),
        mid: document.getElementById('cntMid'),  att: document.getElementById('cntAtt')
    };
    var saveBtn = document.getElementById('saveBtn'), hint = document.getElementById('validHint');
    var panel = document.getElementById('squadPanel');
    var form = document.getElementById('squadForm');

    function checkedRows(){
        return rows.filter(function(r){
            var cb = r.querySelector('.ns-cb');
            return cb && cb.checked;
        });
    }

    function recount(){
        var counts = {GK:0, DEF:0, MID:0, ATT:0}, sel = 0;
        checkedRows().forEach(function(r){
            var ln = r.getAttribute('data-line');
            if (counts[ln] === undefined) ln = 'MID';
            counts[ln]++; sel++;
        });
        if (els.sel)  els.sel.textContent = sel;
        if (els.sel2) els.sel2.textContent = sel;
        if (els.gk)   els.gk.textContent = counts.GK;
        if (els.def)  els.def.textContent = counts.DEF;
        if (els.mid)  els.mid.textContent = counts.MID;
        if (els.att)  els.att.textContent = counts.ATT;
        if (els.sel)  els.sel.className = (sel === SIZE) ? 'ok' : 'bad';
        if (els.gk)   els.gk.className = (counts.GK >= MINGK) ? 'ok' : 'bad';

        var ok = (sel === SIZE && counts.GK >= MINGK);
        if (saveBtn) saveBtn.disabled = !ok;
        if (hint){
            if (ok) hint.textContent = '';
            else if (sel !== SIZE) hint.textContent = (sel < SIZE ? 'не хватает ' + (SIZE - sel) : 'лишних ' + (sel - SIZE)) + ' игроков';
            else hint.textContent = 'нужно минимум ' + MINGK + ' вратаря';
        }
    }

    function esc(s){ var d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; }

    function buildPanel(){
        if (!panel) return;
        var sel = checkedRows();
        if (!sel.length){ panel.innerHTML = '<div class="ns-sq-empty">Пока никто не выбран. Отметьте игроков слева.</div>'; return; }
        var groups = {GK:[], DEF:[], MID:[], ATT:[]};
        sel.forEach(function(r){
            var ln = r.getAttribute('data-line'); if (groups[ln] === undefined) ln = 'MID';
            groups[ln].push({ id: r.getAttribute('data-id'), name: r.getAttribute('data-name'), pos: r.getAttribute('data-pos'), photo: r.getAttribute('data-photo'), reg: r.getAttribute('data-reg') === '1' });
        });
        var html = '';
        LINES.forEach(function(ln){
            var arr = groups[ln];
            if (!arr.length) return;
            arr.sort(function(a,b){ return a.name.localeCompare(b.name, 'ru'); });
            html += '<div class="ns-sqline"><h5>' + esc(LABELS[ln]) + ' (' + arr.length + ')</h5>';
            arr.forEach(function(it){
                // Заигранный → ссылка на карточку; незаигранный (roster:*) → имя без ссылки + бейдж.
                var nameHtml = it.reg
                    ? '<a class="ns-link nm" href="player.php?id=' + encodeURIComponent(it.id) + '" target="_blank" rel="noopener">' + esc(it.name) + '</a>'
                    : '<span class="nm">' + esc(it.name) + ' <span class="ns-new-badge">не заигран</span></span>';
                html += '<div class="ns-sqitem">'
                     +    '<img class="ns-photo-sm" src="' + esc(it.photo || 'img/players/default.png') + '" alt="" loading="lazy" onerror="this.onerror=null;this.src=\'img/players/default.png\';">'
                     +    nameHtml
                     +    '<span class="pos">' + esc(it.pos) + '</span>'
                     +    (EDITABLE ? '<button type="button" class="rm" data-rm="' + esc(it.id) + '" title="Убрать">&times;</button>' : '')
                     +  '</div>';
            });
            html += '</div>';
        });
        panel.innerHTML = html;
    }

    function setChecked(id, on){
        var r = rowById[id]; if (!r) return;
        var cb = r.querySelector('.ns-cb'); if (!cb || cb.disabled) return;
        cb.checked = on;
        r.classList.toggle('is-on', on);
        refresh();
    }

    function refresh(){ recount(); buildPanel(); }

    // Клик по строке кандидата — переключает выбор (кроме клика по ссылке и самому чекбоксу)
    rows.forEach(function(r){
        r.addEventListener('click', function(e){
            if (e.target.closest('a')) return;          // ссылка на карточку
            if (e.target.classList.contains('ns-cb')) return; // сам чекбокс — нативно
            var cb = r.querySelector('.ns-cb');
            if (!cb || cb.disabled) return;
            cb.checked = !cb.checked;
            r.classList.toggle('is-on', cb.checked);
            refresh();
        });
    });
    cbs.forEach(function(cb){
        cb.addEventListener('change', function(){
            var r = cb.closest('.ns-row'); if (r) r.classList.toggle('is-on', cb.checked);
            refresh();
        });
    });

    // Удаление из панели состава
    if (panel){
        panel.addEventListener('click', function(e){
            var btn = e.target.closest('[data-rm]');
            if (btn){ e.preventDefault(); setChecked(btn.getAttribute('data-rm'), false); }
        });
    }

    if (form) form.addEventListener('submit', function(e){
        var sel = checkedRows();
        var gk = sel.filter(function(r){ return r.getAttribute('data-line') === 'GK'; }).length;
        if (sel.length !== SIZE || gk < MINGK){ e.preventDefault(); recount(); }
    });

    // Поиск по имени/фамилии (фильтрация списка кандидатов)
    var search = document.getElementById('nsSearch');
    var searchClear = document.getElementById('nsSearchClear');
    var noResults = document.getElementById('nsNoResults');
    var searchWrap = search ? search.closest('.ns-search') : null;
    var listEl = document.getElementById('nsList');

    function norm(s){ return (s || '').toLowerCase().replace(/ё/g, 'е').trim(); }

    function applyFilter(){
        if (!search || !listEl) return;
        var q = norm(search.value);
        if (searchWrap) searchWrap.classList.toggle('has-val', q !== '');
        var anyVisible = false;
        // Проходим по детям списка, скрываем строки и пустые заголовки групп
        var kids = Array.prototype.slice.call(listEl.children);
        var headerEl = null, headerHasVisible = false;
        kids.forEach(function(el){
            if (el.classList.contains('ns-grouphdr')){
                if (headerEl) headerEl.classList.toggle('hidden', !headerHasVisible);
                headerEl = el; headerHasVisible = false;
                return;
            }
            if (!el.classList.contains('ns-row')) return;
            var match = (q === '') || norm(el.getAttribute('data-name')).indexOf(q) !== -1;
            el.classList.toggle('hidden', !match);
            if (match){ anyVisible = true; headerHasVisible = true; }
        });
        if (headerEl) headerEl.classList.toggle('hidden', !headerHasVisible);
        if (noResults) noResults.style.display = anyVisible ? 'none' : 'block';
    }

    if (search){
        search.addEventListener('input', applyFilter);
        search.addEventListener('keydown', function(e){ if (e.key === 'Escape'){ search.value = ''; applyFilter(); } });
    }
    if (searchClear){
        searchClear.addEventListener('click', function(){ search.value = ''; applyFilter(); search.focus(); });
    }

    refresh();
})();
</script>
</body>
</html>
