<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '../includes/helpers.php';

// ─────────────────────────────────────────────────────────────────────────────
// Обновление игроков по Sofifa.
// Список собирается из поиска по фамилиям; конвертация выполняется в браузере
// через converter-core.js (как в draft.php), HTML тянется через draft.php?proxy=1.
// Сервер пишет в БД ТОЛЬКО игровые характеристики (whitelist). Экономика, имя,
// id_sofifa, id_pes, стили/номера, цвет кожи — НЕ трогаются.
// ─────────────────────────────────────────────────────────────────────────────

// auth-гейт раньше layout, чтобы JSON-режимы не подмешивали HTML
$is_admin = isset($_SESSION['user']) && isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin';

// ── Whitelist редактируемых полей ────────────────────────────────────────────
$SKILL_COLS = array(
    'attack','defence','balance','stamina','speed','acceleration','response','agility',
    'dribble_accuracy','dribble_speed','short_pass_accuracy','short_pass_speed',
    'long_pass_accuracy','long_pass_speed','shot_accuracy','shot_power','shot_technique',
    'free_kick','curling','header','jump','technique','aggression','mentality',
    'gk_ability','teamwork'
);
// DB-колонки способностей (23). В basePayload конвертера reaction/side/penalties
// называются reaction_sa/side_sa/penalties_sa — ремап на клиенте.
$ABILITY_COLS = array(
    'dribbling','tactical_dribble','positioning','reaction','playmaking','passing','scoring',
    'one_on_one','post_player','lines','middle_shooting','side','centre','penalties',
    'one_touch_pass','outside','marking','sliding','covering','d_line_control',
    'penalty_stopper','one_on_one_stopper','long_throw'
);
$PHYS_INT_COLS = array('age','height','weight','weak_foot_acc','weak_foot_freq','consistency','condition');
$STR_COLS      = array('foot_side','pitch_side','injury','position','positions_all');
// nationality обрабатывается отдельно (только если отличается).

// Все колонки, которые SELECT-им для текущих значений / диффа.
$ALL_WL_COLS = array_merge($SKILL_COLS, $ABILITY_COLS, $PHYS_INT_COLS, $STR_COLS, array('nationality'));

// Метки для превью (скиллы/способности — англ., как в player.php; остальное — рус.)
$LABELS = array(
    // skills
    'attack'=>'Attack','defence'=>'Defence','balance'=>'Balance','stamina'=>'Stamina',
    'speed'=>'Speed','acceleration'=>'Acceleration','response'=>'Response','agility'=>'Agility',
    'dribble_accuracy'=>'Dribble Accuracy','dribble_speed'=>'Dribble Speed',
    'short_pass_accuracy'=>'Short Pass Accuracy','short_pass_speed'=>'Short Pass Speed',
    'long_pass_accuracy'=>'Long Pass Accuracy','long_pass_speed'=>'Long Pass Speed',
    'shot_accuracy'=>'Shot Accuracy','shot_power'=>'Shot Power','shot_technique'=>'Shot Technique',
    'free_kick'=>'Free Kick','curling'=>'Curling','header'=>'Header','jump'=>'Jump',
    'technique'=>'Technique','aggression'=>'Aggression','mentality'=>'Mentality',
    'gk_ability'=>'GK Ability','teamwork'=>'Teamwork',
    // abilities
    'dribbling'=>'SA: Dribbling','tactical_dribble'=>'SA: Tactical Dribble','positioning'=>'SA: Positioning',
    'reaction'=>'SA: Reaction','playmaking'=>'SA: Playmaking','passing'=>'SA: Passing','scoring'=>'SA: Scoring',
    'one_on_one'=>'SA: 1-on-1 Scoring','post_player'=>'SA: Post Player','lines'=>'SA: Lines',
    'middle_shooting'=>'SA: Middle Shooting','side'=>'SA: Side','centre'=>'SA: Centre',
    'penalties'=>'SA: Penalties','one_touch_pass'=>'SA: One-touch Pass','outside'=>'SA: Outside',
    'marking'=>'SA: Marking','sliding'=>'SA: Sliding','covering'=>'SA: Covering',
    'd_line_control'=>'SA: D-Line Control','penalty_stopper'=>'SA: Penalty Stopper',
    'one_on_one_stopper'=>'SA: 1-on-1 Stopper','long_throw'=>'SA: Long Throw',
    // phys / str
    'age'=>'Возраст','height'=>'Рост','weight'=>'Вес','weak_foot_acc'=>'Weak Foot Acc',
    'weak_foot_freq'=>'Weak Foot Freq','consistency'=>'Стабильность','condition'=>'Кондиция',
    'foot_side'=>'Нога','pitch_side'=>'Сторона','injury'=>'Травматичность',
    'position'=>'Лучшая позиция','positions_all'=>'Все позиции','nationality'=>'Национальность',
);

// Реальные колонки players (страховка от расхождений схемы).
$player_columns = array();
$pcres = mysql_query("SHOW COLUMNS FROM players", $db);
if ($pcres) { while ($c = mysql_fetch_assoc($pcres)) { $player_columns[$c['Field']] = true; } }
function up_has_col($name) { global $player_columns; return isset($player_columns[$name]); }

// ─────────────────────────────────────────────────────────────────────────────
// JSON-режимы
// ─────────────────────────────────────────────────────────────────────────────
$api = isset($_GET['api']) ? $_GET['api'] : '';

if ($api !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$is_admin) { echo json_encode(array('error' => 'forbidden')); exit; }

    // ── Поиск игроков ────────────────────────────────────────────────────────
    if ($api === 'search') {
        $q = isset($_GET['q']) ? trim($_GET['q']) : '';
        $out = array();
        if ($q !== '') {
            $q_esc = mysql_real_escape_string($q, $db);
            $by_id = ctype_digit($q) ? (" OR p.id = " . intval($q)) : '';
            $sql = "
                SELECT p.id, p.name, p.id_sofifa, p.position, p.age, c.name AS club_name
                FROM players p
                LEFT JOIN clubs c ON c.id = p.club_id
                WHERE p.name LIKE '%$q_esc%' $by_id
                ORDER BY p.name ASC
                LIMIT 50
            ";
            $r = mysql_query($sql, $db);
            if ($r) {
                while ($row = mysql_fetch_assoc($r)) {
                    $out[] = array(
                        'id'        => intval($row['id']),
                        'name'      => $row['name'],
                        'id_sofifa' => ($row['id_sofifa'] !== null && $row['id_sofifa'] !== '') ? intval($row['id_sofifa']) : 0,
                        'position'  => $row['position'],
                        'age'       => intval($row['age']),
                        'club_name' => ($row['club_name'] !== null ? $row['club_name'] : ''),
                    );
                }
            }
        }
        echo json_encode(array('players' => $out));
        exit;
    }

    // ── Текущие значения whitelist-полей (для диффа) ──────────────────────────
    if ($api === 'current') {
        $ids_raw = isset($_GET['ids']) ? $_GET['ids'] : '';
        $ids = array();
        foreach (explode(',', $ids_raw) as $piece) {
            $n = intval(trim($piece));
            if ($n > 0) $ids[$n] = true;
        }
        $result = array();
        if (!empty($ids)) {
            $cols = array('id', 'name');
            foreach ($ALL_WL_COLS as $c) { if (up_has_col($c)) $cols[] = "`$c`"; }
            $in = implode(',', array_map('intval', array_keys($ids)));
            $sql = "SELECT " . implode(',', $cols) . " FROM players WHERE id IN ($in)";
            $r = mysql_query($sql, $db);
            if ($r) {
                while ($row = mysql_fetch_assoc($r)) {
                    $result[intval($row['id'])] = $row;
                }
            }
        }
        echo json_encode(array('current' => $result));
        exit;
    }

    // ── Применение обновления к одному игроку ─────────────────────────────────
    if ($api === 'apply') {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['player_id']) || !isset($data['fields']) || !is_array($data['fields'])) {
            echo json_encode(array('success' => false, 'error' => 'bad_request'));
            exit;
        }
        $pid = intval($data['player_id']);
        $fields = $data['fields'];
        if ($pid <= 0) { echo json_encode(array('success' => false, 'error' => 'bad_player')); exit; }

        // текущая строка (нужна для nationality + лога)
        $cur = null;
        $cr = mysql_query("SELECT * FROM players WHERE id = $pid LIMIT 1", $db);
        if ($cr && mysql_num_rows($cr) > 0) $cur = mysql_fetch_assoc($cr);
        if ($cur === null) { echo json_encode(array('success' => false, 'error' => 'not_found')); exit; }

        $sets = array();
        $changed = array();

        // Способности: всегда 0/1 (в т.ч. сброс в 0 у отсутствующих).
        foreach ($ABILITY_COLS as $col) {
            if (!up_has_col($col)) continue;
            if (!array_key_exists($col, $fields)) continue; // ключ должен прийти явно
            $v = (intval($fields[$col]) > 0) ? 1 : 0;
            $sets[] = "`$col` = $v";
            if (intval($cur[$col]) !== $v) $changed[] = $col;
        }

        // Скиллы: intval без клампа (парность с конвертером/драфтом). Пустое — пропуск.
        foreach ($SKILL_COLS as $col) {
            if (!up_has_col($col)) continue;
            if (!array_key_exists($col, $fields)) continue;
            $raw_v = $fields[$col];
            if ($raw_v === '' || $raw_v === null || !is_numeric($raw_v)) continue;
            $v = intval($raw_v);
            $sets[] = "`$col` = $v";
            if (intval($cur[$col]) !== $v) $changed[] = $col;
        }

        // Физические целые: вытаскиваем число (на случай "187 cm"/"80 kg"), пустое — пропуск.
        foreach ($PHYS_INT_COLS as $col) {
            if (!up_has_col($col)) continue;
            if (!array_key_exists($col, $fields)) continue;
            $raw_v = $fields[$col];
            if ($raw_v === '' || $raw_v === null) continue;
            if (!preg_match('/-?\d+/', (string)$raw_v, $mm)) continue;
            $v = intval($mm[0]);
            $sets[] = "`$col` = $v";
            if (intval($cur[$col]) !== $v) $changed[] = $col;
        }

        // Строковые: trim, пустое — пропуск. У позиции убираем звёздочку лучшей.
        foreach ($STR_COLS as $col) {
            if (!up_has_col($col)) continue;
            if (!array_key_exists($col, $fields)) continue;
            $val = trim((string)$fields[$col]);
            if ($col === 'position') $val = trim(str_replace('*', '', $val));
            if ($val === '') continue;
            $sets[] = "`$col` = '" . mysql_real_escape_string($val, $db) . "'";
            if ((string)$cur[$col] !== $val) $changed[] = $col;
        }

        // Национальность: только если отличается (без учёта регистра/пробелов).
        if (up_has_col('nationality') && array_key_exists('nationality', $fields)) {
            $nat = trim((string)$fields['nationality']);
            if ($nat !== '') {
                $curNat = trim((string)$cur['nationality']);
                if (strcasecmp($curNat, $nat) !== 0) {
                    $sets[] = "`nationality` = '" . mysql_real_escape_string($nat, $db) . "'";
                    $changed[] = 'nationality';
                }
            }
        }

        if (empty($sets)) {
            echo json_encode(array('success' => true, 'player_id' => $pid, 'changed' => array(), 'note' => 'no_changes'));
            exit;
        }

        $sql = "UPDATE players SET " . implode(', ', $sets) . " WHERE id = $pid LIMIT 1";
        if (mysql_query($sql, $db)) {
            echo json_encode(array('success' => true, 'player_id' => $pid, 'changed' => array_values(array_unique($changed))));
        } else {
            echo json_encode(array('success' => false, 'error' => 'db_error', 'message' => mysql_error($db)));
        }
        exit;
    }

    echo json_encode(array('error' => 'unknown_api'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// HTML-страница
// ─────────────────────────────────────────────────────────────────────────────
require_once '_layout.php';
if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

// Блок идентификации/физики — показывается всегда (даже без изменений), в этом порядке.
$IDENTITY_ORDER = array(
    'age','height','weight','weak_foot_acc','weak_foot_freq','consistency','condition',
    'pitch_side','foot_side','injury','position','positions_all','nationality'
);

// Конфиг для клиента — единый источник правды по колонкам/меткам.
$JS_CONFIG = array(
    'skills'      => $SKILL_COLS,
    'abilities'   => $ABILITY_COLS,
    'saRemap'     => array('reaction' => 'reaction_sa', 'side' => 'side_sa', 'penalties' => 'penalties_sa'),
    'physInt'     => $PHYS_INT_COLS,
    'strCols'     => $STR_COLS,
    'order'       => array_merge($IDENTITY_ORDER, $SKILL_COLS, $ABILITY_COLS),
    'abilitySet'  => array_fill_keys($ABILITY_COLS, true),
    'alwaysShow'  => array_fill_keys($IDENTITY_ORDER, true),
    'labels'      => $LABELS,
);

admin_page_start('Обновление игроков', 'Список из поиска → конвертация по Sofifa → превью → запись только игровых характеристик.');
?>
<style>
.up-search { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:10px; }
.up-search input[type=text] { flex:1; min-width:240px; padding:10px 14px; border-radius:12px; border:1px solid rgba(255,255,255,0.08); background:rgba(0,0,0,0.25); color:var(--text-main); font-size:14px; outline:0; }
.up-search input[type=text]:focus { border-color:var(--accent); }
.up-sresults { list-style:none; margin:6px 0 0; padding:0; display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:6px; }
.up-sresults li { display:flex; justify-content:space-between; gap:10px; align-items:center; padding:9px 12px; border-radius:10px; border:1px solid var(--border-subtle); background:var(--bg-glass); }
.up-sresults .meta { color:var(--text-muted); font-size:11px; font-family:var(--font-mono); }
.up-sresults button { padding:5px 11px; }
.up-nosf { color:#fbbf24; font-size:10px; font-weight:700; }

.up-list { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; gap:5px; }
.up-list li { display:flex; align-items:center; gap:10px; padding:8px 12px; border-radius:10px; border:1px solid var(--border-subtle); background:var(--bg-glass); }
.up-list .nm { font-weight:600; flex:1; }
.up-list .meta { color:var(--text-muted); font-size:11px; font-family:var(--font-mono); }
.up-list .rm { cursor:pointer; color:var(--danger); background:none; border:none; font-size:15px; padding:2px 6px; }
.up-badge { font-size:10px; padding:2px 7px; border-radius:999px; }
.up-badge.skip { background:rgba(251,191,36,0.14); color:#fbbf24; }
.up-badge.ok   { background:rgba(74,222,128,0.14); color:#4ade80; }
.up-badge.err  { background:rgba(255,92,92,0.14); color:#ff6b6b; }
.up-badge.dim  { background:rgba(255,255,255,0.06); color:var(--text-muted); }

.up-prev-player { margin-bottom:14px; border:1px solid var(--border-subtle); border-radius:14px; overflow:hidden; }
.up-prev-head { display:flex; align-items:center; gap:10px; padding:10px 14px; background:rgba(255,255,255,0.02); }
.up-prev-head .nm { font-weight:700; }
.up-prev-head .meta { color:var(--text-muted); font-size:11px; font-family:var(--font-mono); }
.up-diff { width:100%; border-collapse:collapse; font-size:12px; }
.up-diff th, .up-diff td { padding:5px 12px; text-align:left; border-top:1px solid var(--border-subtle); }
.up-diff th { font-size:10px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); }
.up-diff .old { color:var(--text-muted); font-family:var(--font-mono); }
.up-diff .new { color:var(--accent); font-family:var(--font-mono); font-weight:600; }
.up-diff .kept { color:var(--text-muted); font-family:var(--font-mono); }
.up-diff .lbl { color:var(--text-main); }
.up-nodiff { padding:8px 14px; color:var(--text-muted); font-size:12px; }

.up-bar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:6px; }
.up-progress { font-size:12px; color:var(--text-muted); font-family:var(--font-mono); }
.up-empty { color:var(--text-muted); padding:8px 0; font-size:13px; }
</style>

<section class="panel">
    <h3>1. Поиск и добавление в список</h3>
    <div class="up-search">
        <input type="text" id="up-q" placeholder="Фамилия или ID игрока..." autofocus
               onkeydown="if(event.key==='Enter'){event.preventDefault();upSearch();}">
        <button class="btn btn-primary" type="button" onclick="upSearch()"><i class="fa-solid fa-magnifying-glass"></i> Найти</button>
    </div>
    <ul class="up-sresults" id="up-sresults"></ul>
</section>

<section class="panel">
    <h3>2. Список на обновление <span id="up-count" class="up-badge dim"></span></h3>
    <ul class="up-list" id="up-list"></ul>
    <div class="up-empty" id="up-list-empty">Список пуст — добавьте игроков из поиска.</div>
    <div class="up-bar">
        <button class="btn btn-primary" type="button" id="up-preview-btn" onclick="upPreview()">
            <i class="fa-solid fa-cloud-arrow-down"></i> Сконвертировать и показать превью
        </button>
        <button class="btn" type="button" onclick="upClear()"><i class="fa-solid fa-trash"></i> Очистить список</button>
        <span class="up-progress" id="up-progress"></span>
    </div>
</section>

<section class="panel" id="up-preview-panel" style="display:none;">
    <h3>3. Превью изменений</h3>
    <div id="up-preview"></div>
    <div class="up-bar">
        <button class="btn btn-primary" type="button" id="up-apply-btn" onclick="upApply()" disabled>
            <i class="fa-solid fa-floppy-disk"></i> Применить к БД
        </button>
        <span class="up-progress" id="up-apply-progress"></span>
    </div>
</section>

<script src="../converter-core.js?v=2"></script>
<script>
var UP = <?php echo json_encode($JS_CONFIG); ?>;
var STORE_KEY = 'pm5_update_list';

// Список игроков {id,name,id_sofifa,position,age,club_name}
function loadList(){ try { return JSON.parse(localStorage.getItem(STORE_KEY)) || []; } catch(e){ return []; } }
function saveList(l){ localStorage.setItem(STORE_KEY, JSON.stringify(l)); }
var upList = loadList();
var previewPayloads = {}; // id -> fields (готово к apply)
var previewStatus = {};   // id -> 'ok'|'skip'|'err'

function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }

function renderList(){
    var ul = document.getElementById('up-list');
    var empty = document.getElementById('up-list-empty');
    var cnt = document.getElementById('up-count');
    ul.innerHTML = '';
    if (!upList.length){ empty.style.display='block'; cnt.textContent=''; return; }
    empty.style.display='none';
    cnt.textContent = upList.length + ' игр.';
    upList.forEach(function(p){
        var li = document.createElement('li');
        var noSf = !p.id_sofifa;
        li.innerHTML =
            '<span class="nm">'+esc(p.name)+ (noSf ? ' <span class="up-nosf">нет Sofifa ID</span>':'') +'</span>'+
            '<span class="meta">#'+p.id+' · '+esc(p.position||'')+' · '+(p.age||'')+' · '+esc(p.club_name||'св.агент')+'</span>'+
            '<button class="rm" title="Убрать" onclick="upRemove('+p.id+')">✕</button>';
        ul.appendChild(li);
    });
}

function upRemove(id){ upList = upList.filter(function(p){return p.id!==id;}); saveList(upList); renderList(); }
function upClear(){ if(!upList.length||confirm('Очистить весь список?')){ upList=[]; saveList(upList); renderList(); document.getElementById('up-preview-panel').style.display='none'; } }

function upSearch(){
    var q = document.getElementById('up-q').value.trim();
    var box = document.getElementById('up-sresults');
    if (!q){ box.innerHTML=''; return; }
    box.innerHTML = '<li style="border:none;background:none;color:var(--text-muted);">Поиск…</li>';
    fetch('update_players.php?api=search&q='+encodeURIComponent(q))
      .then(function(r){return r.json();})
      .then(function(d){
        var players = (d && d.players) || [];
        if (!players.length){ box.innerHTML='<li style="border:none;background:none;color:var(--text-muted);">Ничего не найдено.</li>'; return; }
        box.innerHTML='';
        players.forEach(function(p){
            var inList = upList.some(function(x){return x.id===p.id;});
            var noSf = !p.id_sofifa;
            var li=document.createElement('li');
            li.innerHTML =
                '<div style="flex:1;min-width:0;">'+
                  '<div class="nm" style="font-weight:600;">'+esc(p.name)+(noSf?' <span class="up-nosf">нет Sofifa ID</span>':'')+'</div>'+
                  '<div class="meta">#'+p.id+' · '+esc(p.position||'')+' · '+(p.age||'')+' · '+esc(p.club_name||'св.агент')+'</div>'+
                '</div>'+
                '<button class="btn '+(inList?'':'btn-primary')+'" '+(inList?'disabled':'')+' onclick=\'upAdd('+JSON.stringify(p).replace(/'/g,"&#39;")+')\'>'+
                  (inList?'в списке':'+ добавить')+'</button>';
            box.appendChild(li);
        });
      })
      .catch(function(e){ box.innerHTML='<li style="border:none;background:none;color:var(--danger);">Ошибка: '+esc(e)+'</li>'; });
}

function upAdd(p){
    if (upList.some(function(x){return x.id===p.id;})) return;
    upList.push(p); saveList(upList); renderList(); upSearch();
}

// Извлечь целое из значения вида "187 cm" / "80 kg" / 23.
function cleanInt(v){
    if (v === null || v === undefined || v === '') return v;
    var m = String(v).match(/-?\d+/);
    return m ? parseInt(m[0], 10) : v;
}

// Построить payload для БД из результата конвертера.
function buildPayload(res){
    var bp = (res && res.basePayload) || {};
    var f = {};
    UP.skills.forEach(function(c){ f[c] = bp[c]; });
    UP.abilities.forEach(function(c){ var src = UP.saRemap[c] || c; f[c] = bp[src] ? 1 : 0; });
    UP.physInt.forEach(function(c){ f[c] = cleanInt(bp[c]); }); // рост/вес без "cm"/"kg"
    UP.strCols.forEach(function(c){ f[c] = bp[c]; });
    if (f.position) f.position = String(f.position).replace(/\*/g, '').trim(); // убрать звёздочку лучшей позиции
    // Национальность — страна (Spain), а не прилагательное (Spanish). bp.nationality
    // уже прогнан через nationalityToAdjective, поэтому берём сырое jsonLd.nationality.
    var jl = (res && res.jsonLd) || {};
    var nat = jl.nationality;
    if (Object.prototype.toString.call(nat) === '[object Array]') nat = nat[0];
    f.nationality = (nat && String(nat).trim() !== '') ? String(nat).trim() : bp.nationality;
    return f;
}

function fmtVal(col, v){
    if (UP.abilitySet[col]) return (v && Number(v)>0) ? '1' : '0';
    if (v === null || v === undefined || v === '') return '—';
    return String(v);
}

// Эффективное новое значение с учётом правил (пустое не затирает; способности всегда; nat — если отличается)
function effectiveNew(col, newVal, curVal){
    if (UP.abilitySet[col]) return (newVal && Number(newVal)>0) ? 1 : 0;
    if (newVal === null || newVal === undefined || String(newVal).trim() === '') return curVal; // skip
    if (col === 'nationality'){
        if (String(curVal||'').trim().toLowerCase() === String(newVal).trim().toLowerCase()) return curVal;
        return newVal;
    }
    return newVal;
}

function sleep(ms){ return new Promise(function(r){ setTimeout(r, ms); }); }

async function upPreview(){
    if (!upList.length){ alert('Список пуст.'); return; }
    previewPayloads = {}; previewStatus = {};
    var prog = document.getElementById('up-progress');
    var panel = document.getElementById('up-preview-panel');
    var prev = document.getElementById('up-preview');
    var applyBtn = document.getElementById('up-apply-btn');
    document.getElementById('up-preview-btn').disabled = true;
    applyBtn.disabled = true;
    panel.style.display='block';
    prev.innerHTML='';

    // текущие значения для диффа
    var ids = upList.map(function(p){return p.id;}).join(',');
    var current = {};
    try {
        var cr = await fetch('update_players.php?api=current&ids='+encodeURIComponent(ids));
        current = (await cr.json()).current || {};
    } catch(e){ current = {}; }

    var total = upList.length, done = 0, okCount = 0;
    for (var i=0;i<upList.length;i++){
        var p = upList[i];
        done++;
        prog.textContent = 'Обработка '+done+'/'+total+': '+p.name;

        if (!p.id_sofifa){
            previewStatus[p.id]='skip';
            prev.appendChild(renderPlayerPreview(p, null, current[p.id]||{}, 'Пропущен — нет Sofifa ID.'));
            continue;
        }
        try {
            var url = 'https://sofifa.com/player/'+p.id_sofifa+'/?hl=en-US';
            // Прокси draft.php (простой HTTP/1.1 + принудительный hl=en-US) —
            // он же используется в драфте и не ловит Cloudflare-заглушку, в отличие
            // от converter.php (HTTP/2 + Sec-* заголовки могут вернуть 200-challenge).
            var resp = await fetch('../draft.php?proxy=1&url='+encodeURIComponent(url), { cache:'no-store' });
            var data = await resp.json();
            var html = data && data.contents;
            if (!html) throw new Error('пустой ответ от sofifa');
            var res = window.PM5Converter.convertFromHtml(html, url);
            var payload = buildPayload(res);
            previewPayloads[p.id] = payload;
            previewStatus[p.id]='ok';
            okCount++;
            prev.appendChild(renderPlayerPreview(p, payload, current[p.id]||{}, null));
        } catch(err){
            previewStatus[p.id]='err';
            prev.appendChild(renderPlayerPreview(p, null, current[p.id]||{}, 'Ошибка конвертации: '+(err && err.message ? err.message : err)));
        }
        await sleep(350); // мягко к sofifa-прокси
    }

    prog.textContent = 'Готово. К записи: '+okCount+' из '+total+'.';
    document.getElementById('up-preview-btn').disabled = false;
    applyBtn.disabled = (okCount===0);
}

function renderPlayerPreview(p, payload, cur, errMsg){
    var wrap = document.createElement('div');
    wrap.className = 'up-prev-player';
    wrap.setAttribute('data-pid', p.id);
    var status = previewStatus[p.id];
    var badge = status==='ok' ? '<span class="up-badge ok">готов</span>'
              : status==='skip' ? '<span class="up-badge skip">пропуск</span>'
              : '<span class="up-badge err">ошибка</span>';
    var head = '<div class="up-prev-head">'+badge+
        '<span class="nm">'+esc(p.name)+'</span>'+
        '<span class="meta">#'+p.id+(p.id_sofifa?(' · sofifa '+p.id_sofifa):'')+'</span></div>';

    if (!payload){
        wrap.innerHTML = head + '<div class="up-nodiff">'+esc(errMsg||'')+'</div>';
        return wrap;
    }

    // строки диффа
    var rows = '';
    UP.order.forEach(function(col){
        if (!(col in payload)) return;
        var curVal = (col in cur) ? cur[col] : undefined;
        var eff = effectiveNew(col, payload[col], curVal);

        if (UP.abilitySet[col]){
            // Способности: показываем все, что будут активны (Станет=1), плюс снимаемые (1→0).
            var curOn = Number(curVal)>0 ? 1 : 0;
            var newOn = eff ? 1 : 0;
            if (curOn===0 && newOn===0) return;          // не относится к игроку — скрываем
            var changed = (curOn !== newOn);
            var newCls = changed ? 'new' : 'kept';        // 1→1 показываем приглушённо
            rows += '<tr><td class="lbl">'+esc(UP.labels[col]||col)+'</td>'+
                    '<td class="old">'+curOn+'</td>'+
                    '<td class="'+newCls+'">'+newOn+(changed && newOn ? ' ＋' : (changed ? ' －' : ''))+'</td></tr>';
            return;
        }

        // Идентификация/физика — показываем всегда; скиллы — только при изменении.
        var diff = (String(curVal==null?'':curVal) !== String(eff==null?'':eff));
        if (!UP.alwaysShow[col] && !diff) return;
        var ncls = diff ? 'new' : 'kept';
        rows += '<tr><td class="lbl">'+esc(UP.labels[col]||col)+'</td>'+
                '<td class="old">'+esc(fmtVal(col,curVal))+'</td>'+
                '<td class="'+ncls+'">'+esc(fmtVal(col,eff))+'</td></tr>';
    });

    if (!rows){
        wrap.innerHTML = head + '<div class="up-nodiff">Изменений нет — данные совпадают.</div>';
        return wrap;
    }
    wrap.innerHTML = head +
        '<table class="up-diff"><thead><tr><th>Поле</th><th>Было</th><th>Станет</th></tr></thead><tbody>'+rows+'</tbody></table>';
    return wrap;
}

async function upApply(){
    var ids = Object.keys(previewPayloads);
    if (!ids.length){ alert('Нет игроков, готовых к записи. Сначала сделайте превью.'); return; }
    var btn = document.getElementById('up-apply-btn');
    var prog = document.getElementById('up-apply-progress');
    btn.disabled = true;
    var done=0, ok=0, fail=0;
    for (var i=0;i<upList.length;i++){
        var p = upList[i];
        if (!previewPayloads[p.id]) continue;
        done++;
        prog.textContent = 'Запись '+done+'/'+ids.length+': '+p.name;
        try {
            var r = await fetch('update_players.php?api=apply', {
                method:'POST', headers:{'Content-Type':'application/json'},
                body: JSON.stringify({ player_id: p.id, fields: previewPayloads[p.id] })
            });
            var d = await r.json();
            if (d && d.success){ ok++; markApplied(p.id, d.changed ? d.changed.length : 0); }
            else { fail++; markApplied(p.id, -1, (d && (d.message||d.error))||'ошибка'); }
        } catch(e){ fail++; markApplied(p.id, -1, String(e)); }
    }
    prog.textContent = 'Готово. Обновлено: '+ok+', ошибок: '+fail+'.';
    btn.disabled = false;
}

function markApplied(id, changedCount, errMsg){
    // помечаем заголовок соответствующего блока превью
    var b = document.querySelector('#up-preview .up-prev-player[data-pid="'+id+'"]');
    if (!b) return;
    var head = b.querySelector('.up-prev-head');
    var old = head.querySelector('.up-applied'); if(old) old.remove();
    var span = document.createElement('span');
    span.className = 'up-applied up-badge ' + (changedCount>=0?'ok':'err');
    span.style.marginLeft='auto';
    span.textContent = changedCount>=0 ? ('записано · полей: '+changedCount) : ('ошибка: '+(errMsg||''));
    head.appendChild(span);
}

renderList();
</script>

<?php admin_page_end(); ?>
