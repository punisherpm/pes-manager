<?php
/**
 * Админ: «Добавить игрока в БД» по ссылке Sofifa.
 * URL → прокси Sofifa (draft.php?proxy=1) → конвертация converter-core.js →
 * превью → создание свободного агента через add_player_save.php (без лота).
 */
require_once '../includes/auth.php';
require_once '_layout.php';

if (!is_logged_in() || !admin_is_allowed()) {
    die('Доступ запрещён');
}

admin_page_start('Добавить игрока', 'Конвертация профиля Sofifa и создание игрока в базе (свободный агент, без лота).');
?>
<style>
.ap-form { display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; }
.ap-form .grow { flex:1; min-width:260px; }
.ap-preview { display:grid; grid-template-columns: 320px 1fr; gap:16px; align-items:start; }
@media (max-width: 820px){ .ap-preview { grid-template-columns:1fr; } }
.ap-photo { width:100%; max-width:220px; border-radius:var(--radius-md); background:rgba(0,0,0,0.25);
    box-shadow:0 0 0 1px rgba(255,255,255,0.06); display:block; margin:0 auto 12px; }
.ap-edit { margin-bottom:12px; }
.ap-edit label { margin-top:8px; }
.ap-edit input { margin-bottom:2px; }
.ap-idpes-line { margin-top:10px; font-size:13px; color:var(--text-main); }
.ap-idpes-line b { font-family:var(--font-mono); color:var(--accent); }
.ap-meta td { padding:6px 8px; font-size:13px; border-bottom:1px solid var(--border-subtle); }
.ap-meta td:first-child { color:var(--text-muted); width:46%; }
.ap-skills { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:7px 12px; }
.ap-skill { background:rgba(5,6,10,0.5); border:1px solid var(--border-subtle); border-radius:var(--radius-sm); padding:7px 10px; }
.ap-skill .row { display:flex; justify-content:space-between; align-items:baseline; gap:8px; }
.ap-skill .nm { font-size:12px; color:var(--text-muted); }
.ap-skill .vl { font-family:var(--font-mono); font-weight:600; font-size:14px; }
.ap-skill .bar { height:4px; border-radius:3px; background:rgba(255,255,255,0.06); margin-top:5px; overflow:hidden; }
.ap-skill .bar > i { display:block; height:100%; background:var(--accent); border-radius:3px; }
.ap-tier-hi .vl { color:var(--accent); }
.ap-tier-lo .vl { color:#ff7a7a; }
.ap-abilities { list-style:none; padding:0; margin:6px 0 0; display:flex; flex-wrap:wrap; gap:6px; }
.ap-abilities li { font-size:11.5px; padding:3px 9px; border-radius:var(--radius-pill);
    background:var(--accent-soft); border:1px solid var(--border-glow); color:var(--accent); }
</style>

<section class="panel">
    <h3>Ссылка на Sofifa</h3>
    <div class="ap-form">
        <div class="grow">
            <label for="sofifa_url">URL профиля игрока</label>
            <input type="text" id="sofifa_url" placeholder="https://sofifa.com/player/239085/erling-haaland/250026/" autocomplete="off">
        </div>
        <button class="btn btn-primary" type="button" id="convBtn" onclick="convertPlayer()">
            <i class="fa-solid fa-wand-magic-sparkles"></i> Конвертировать
        </button>
    </div>
    <div id="conv_status" style="margin-top:12px;"></div>
</section>

<section class="panel" id="previewPanel" style="display:none;">
    <h3>Превью</h3>
    <div id="preview" class="ap-preview"></div>
    <div class="actions">
        <button class="btn btn-primary" type="button" id="addBtn" onclick="addPlayer()" style="display:none;">
            <i class="fa-solid fa-user-plus"></i> Добавить в БД
        </button>
    </div>
</section>

<script src="../converter-core.js?v=2"></script>
<script>
var lastData = null;

function apEsc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
function apAttr(s){ return apEsc(s).replace(/"/g,'&quot;'); }
function apFixSrc(s){
    if(!s) return '../img/players/default.png';
    if(/^(https?:|data:)/.test(s)) return s;
    s = String(s);
    if(s.charAt(0) === '?') return '../draft.php' + s;   // прокси фото: ?img=1&url=...
    return '../' + s.replace(/^\.?\//,'');
}

function convertPlayer(){
    var url = document.getElementById('sofifa_url').value.trim();
    var status = document.getElementById('conv_status');
    var addBtn = document.getElementById('addBtn');
    var panel = document.getElementById('previewPanel');
    addBtn.style.display = 'none';
    lastData = null;

    if (!/^https?:\/\/sofifa\.com\/player\/\d+/.test(url)) {
        status.innerHTML = '<div class="notice notice-error">Введите корректный URL профиля Sofifa (https://sofifa.com/player/...).</div>';
        return;
    }
    status.innerHTML = '<div class="notice notice-info">Загружаю страницу Sofifa и конвертирую…</div>';
    document.getElementById('preview').innerHTML = '';
    panel.style.display = 'none';

    fetch('../draft.php?proxy=1&url=' + encodeURIComponent(url), { cache:'no-store' })
      .then(function(r){ return r.json(); })
      .then(function(data){
        if (!data || !data.contents) throw new Error('Не удалось получить страницу Sofifa.');
        if (!window.PM5Converter || !window.PM5Converter.convertFromHtml) throw new Error('Конвертер не загрузился.');
        var res = window.PM5Converter.convertFromHtml(data.contents, url);
        lastData = res.basePayload || null;
        if (!lastData) throw new Error('Конвертация не дала данных игрока.');
        renderPreview(res);
        fetchIdPes();
        status.innerHTML = '';
        panel.style.display = '';
        addBtn.style.display = '';
        addBtn.disabled = false;
      })
      .catch(function(e){
        status.innerHTML = '<div class="notice notice-error">Ошибка: ' + apEsc(e && e.message ? e.message : e) + '</div>';
      });
}

function renderPreview(res){
    var jl = res.jsonLd || {};
    var meta = [
        ['Возраст', res.age],
        ['Рост / Вес', (jl.height || '—') + ' / ' + (jl.weight || '—')],
        ['Нога', res.foot],
        ['Позиции', res.positionsText],
        ['Сторона', res.roleSide],
        ['Травматичность', res.injuryTolerance],
        ['Слабая нога (точн./част.)', res.weakFootAcc + ' / ' + res.weakFootFreq],
        ['Стабильность / Форма', res.consistency + ' / ' + res.condition]
    ];
    var metaRows = meta.map(function(m){
        return '<tr><td>' + apEsc(m[0]) + '</td><td>' + apEsc(m[1]) + '</td></tr>';
    }).join('');

    var skills = (res.skillsMap || []).filter(function(p){
        return p[1] !== null && p[1] !== undefined && p[1] !== '—';
    });
    var skillsHtml = skills.map(function(p){
        var val = parseInt(p[1], 10) || 0;
        var tier = val >= 80 ? 'ap-tier-hi' : (val < 60 ? 'ap-tier-lo' : '');
        return '<div class="ap-skill ' + tier + '">'
             +   '<div class="row"><span class="nm">' + apEsc(p[0]) + '</span><span class="vl">' + apEsc(p[1]) + '</span></div>'
             +   '<div class="bar"><i style="width:' + Math.max(0, Math.min(100, val)) + '%"></i></div>'
             + '</div>';
    }).join('');

    var abilities = res.abilitiesHtml ? ('<ul class="ap-abilities">' + res.abilitiesHtml + '</ul>') : '';

    document.getElementById('preview').innerHTML =
        '<div>'
      +   '<img class="ap-photo" src="' + apEsc(apFixSrc(res.playerPhotoDisplaySrc)) + '" alt="" '
      +        'onerror="this.onerror=null;this.src=\'../img/players/default.png\';">'
      +   '<div class="ap-edit">'
      +     '<label for="ap_name">Имя (можно поправить)</label>'
      +     '<input type="text" id="ap_name" value="' + apAttr(res.fullName || '') + '" autocomplete="off">'
      +     '<label for="ap_nationality">Национальность (можно поправить)</label>'
      +     '<input type="text" id="ap_nationality" value="' + apAttr(res.nationality || '') + '" autocomplete="off">'
      +     '<div class="ap-idpes-line">Будущий id_pes: <b id="ap_idpes">…</b> <span id="ap_idpes_src" class="muted"></span></div>'
      +   '</div>'
      +   '<table class="ap-meta" style="width:100%;border-collapse:collapse;"><tbody>' + metaRows + '</tbody></table>'
      + '</div>'
      + '<div>'
      +   '<h4 style="margin-top:0;">Скиллы (PES)</h4>'
      +   '<div class="ap-skills">' + skillsHtml + '</div>'
      +   (abilities ? '<h4>Спецспособности</h4>' + abilities : '')
      + '</div>';
}

function fetchIdPes(){
    var el = document.getElementById('ap_idpes');
    var src = document.getElementById('ap_idpes_src');
    if (!el) return;
    el.textContent = '…';
    if (src) src.textContent = '';
    fetch('next_id_pes.php', { cache:'no-store' })
      .then(function(r){ return r.json(); })
      .then(function(d){
        if (d && d.success && d.id_pes > 0) {
            el.textContent = d.id_pes;
            if (lastData) lastData.desired_id_pes = d.id_pes;
            if (src) src.textContent = (d.source === 'roster_weak')
                ? '(слот слабого незаигранного из реестра)'
                : '(сгенерированный свободный слот)';
        } else {
            el.textContent = '—';
            if (lastData) lastData.desired_id_pes = 0;
            if (src) src.textContent = '(свободных слотов нет — игрок создастся без id_pes)';
        }
      })
      .catch(function(){
        el.textContent = '?';
        if (src) src.textContent = '(не удалось вычислить — присвоится при сохранении)';
      });
}

function addPlayer(){
    if (!lastData) return;
    var addBtn = document.getElementById('addBtn');
    var status = document.getElementById('conv_status');

    // Применяем ручные правки имени/национальности из превью.
    var nameEl = document.getElementById('ap_name');
    var natEl  = document.getElementById('ap_nationality');
    var nameVal = nameEl ? nameEl.value.trim() : '';
    if (!nameVal) {
        status.innerHTML = '<div class="notice notice-error">Имя не может быть пустым.</div>';
        if (nameEl) nameEl.focus();
        return;
    }
    lastData.name = nameVal;
    lastData.nationality = natEl ? natEl.value.trim() : (lastData.nationality || '');

    addBtn.disabled = true;
    status.innerHTML = '<div class="notice notice-info">Добавляю игрока в базу…</div>';

    fetch('add_player_save.php', {
        method:'POST',
        headers:{ 'Content-Type':'application/json' },
        body: JSON.stringify(lastData)
    })
    .then(function(r){ return r.json(); })
    .then(function(data){
        if (data && data.success) {
            status.innerHTML = '<div class="notice notice-success">Игрок «' + apEsc(data.name) + '» добавлен '
                + '(ID ' + apEsc(data.player_id) + ', id_pes ' + apEsc(data.id_pes) + '). '
                + '<a href="../player.php?id=' + apEsc(data.player_id) + '" target="_blank">Карточка</a> · '
                + '<a href="edit_player_stats.php?id=' + apEsc(data.player_id) + '">Прокачки</a></div>';
            addBtn.style.display = 'none';
        } else {
            status.innerHTML = '<div class="notice notice-error">' + apEsc((data && (data.message || data.error)) || 'Ошибка добавления') + '</div>';
            addBtn.disabled = false;
        }
    })
    .catch(function(e){
        status.innerHTML = '<div class="notice notice-error">Ошибка сети: ' + apEsc(e && e.message ? e.message : e) + '</div>';
        addBtn.disabled = false;
    });
}

document.getElementById('sofifa_url').addEventListener('keydown', function(e){
    if (e.key === 'Enter') { e.preventDefault(); convertPlayer(); }
});
</script>
<?php admin_page_end(); ?>
