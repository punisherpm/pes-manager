<?php
/**
 * Авто-всплывашки: уведомления (ставка/перебитие/выкуп/спор) и запрос на ИО.
 * Поллят notifications_poll.php и io_requests_poll.php каждые 30с, показывают
 * модалки и подтверждают показ. Самодостаточный — подключать один раз перед
 * </body> на странице с активной сессией (классы pm5-notif / pm5-io уникальны).
 */
if (!isset($_SESSION)) { session_start(); }
if (defined('PM5_NOTIF_POPUPS_DONE')) { return; }
if (empty($_SESSION['user'])) { return; }
define('PM5_NOTIF_POPUPS_DONE', 1);
$_np_dir  = basename(dirname($_SERVER['SCRIPT_FILENAME']));
$_np_base = ($_np_dir === 'admin' || $_np_dir === 'moderator') ? '../' : '';
?>
<!-- ===== Авто-всплывашки: уведомления (ставка/перебитие/выкуп/спор) ===== -->
<div id="pm5-notif-overlay" class="pm5-notif-overlay" aria-hidden="true">
  <div class="pm5-notif-modal" role="dialog" aria-modal="true">
    <div class="pm5-notif-head"><i class="fas fa-bell"></i><span>Уведомления</span></div>
    <ul id="pm5-notif-list" class="pm5-notif-list"></ul>
    <button type="button" id="pm5-notif-close" class="pm5-notif-close">Ок</button>
  </div>
</div>
<style>
.pm5-notif-overlay{position:fixed;inset:0;z-index:100000;display:none;align-items:center;justify-content:center;background:rgba(3,6,12,.72);padding:18px;}
.pm5-notif-overlay.open{display:flex;}
.pm5-notif-modal{width:100%;max-width:440px;background:linear-gradient(180deg,#0e1625,#0a1019);border:1px solid rgba(182,255,59,.35);border-radius:16px;box-shadow:0 24px 70px rgba(0,0,0,.6);padding:18px 18px 16px;color:#EAF1FF;font-family:'Outfit',system-ui,Arial,sans-serif;}
.pm5-notif-head{display:flex;align-items:center;gap:9px;font-size:15px;font-weight:800;margin-bottom:12px;}
.pm5-notif-head i{color:#b5ff3b;}
.pm5-notif-list{list-style:none;margin:0 0 14px;padding:0;display:flex;flex-direction:column;gap:8px;max-height:50vh;overflow:auto;}
.pm5-notif-item{display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid rgba(255,255,255,.07);border-radius:11px;background:rgba(255,255,255,.03);font-size:13.5px;line-height:1.35;}
.pm5-notif-ico{flex:0 0 auto;width:26px;height:26px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;background:rgba(182,255,59,.12);color:#b5ff3b;font-size:12px;}
.pm5-notif-text{flex:1;min-width:0;}
.pm5-notif-time{color:#8FA3C7;font-size:11.5px;}
.pm5-notif-text a{color:#b5ff3b;text-decoration:underline;}
.pm5-notif-close{display:block;width:100%;padding:11px;border-radius:11px;border:1px solid rgba(182,255,59,.4);background:linear-gradient(180deg,rgba(182,255,59,.22),rgba(182,255,59,.12));color:#EAF1FF;font-weight:800;font-size:14px;cursor:pointer;}
.pm5-notif-close:hover{box-shadow:0 0 22px rgba(182,255,59,.16);}
.pm5-io-overlay{z-index:100001;}
.pm5-io-modal{position:relative;max-width:460px;}
.pm5-io-x{position:absolute;top:9px;right:12px;background:none;border:none;color:#8FA3C7;font-size:23px;line-height:1;cursor:pointer;padding:0;}
.pm5-io-x:hover{color:#EAF1FF;}
.pm5-io-body{display:flex;flex-direction:column;gap:7px;margin-bottom:14px;}
.pm5-io-line{display:flex;gap:10px;font-size:13.5px;align-items:flex-start;}
.pm5-io-k{flex:0 0 92px;color:#8FA3C7;font-size:11.5px;text-transform:uppercase;letter-spacing:.03em;padding-top:2px;}
.pm5-io-v{flex:1;min-width:0;color:#EAF1FF;font-weight:600;}
.pm5-io-tag{font-size:10.5px;padding:1px 7px;border-radius:999px;background:rgba(255,184,77,.16);border:1px solid rgba(255,184,77,.35);color:#ffd089;font-weight:700;margin-left:5px;}
.pm5-io-matches ul{list-style:none;margin:5px 0 0;padding:0;display:flex;flex-direction:column;gap:4px;}
.pm5-io-matches li{font-size:13px;color:#EAF1FF;padding:6px 9px;border:1px solid rgba(255,255,255,.07);border-radius:8px;background:rgba(255,255,255,.03);}
.pm5-io-date{color:#8FA3C7;font-size:11.5px;margin-left:5px;}
.pm5-io-actions{display:flex;gap:10px;}
.pm5-io-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px;border-radius:11px;font-weight:800;font-size:14px;cursor:pointer;border:1px solid transparent;}
.pm5-io-accept i{color:#b5ff3b;}
.pm5-io-decline i{color:#ff7a7a;}
.pm5-io-btn[disabled]{opacity:.55;cursor:default;}
.pm5-io-accept{border-color:rgba(182,255,59,.4);background:linear-gradient(180deg,rgba(182,255,59,.22),rgba(182,255,59,.12));color:#EAF1FF;}
.pm5-io-accept:hover{box-shadow:0 0 22px rgba(182,255,59,.16);}
.pm5-io-decline{border-color:rgba(255,255,255,.14);background:rgba(255,255,255,.05);color:#EAF1FF;}
.pm5-io-decline:hover{background:rgba(255,92,92,.14);border-color:rgba(255,92,92,.35);}
.pm5-io-err{color:#ff8a8a;font-size:13px;padding:6px 0;}
</style>
<script>
(function(){
  var POLL_MS = 30000;
  var endpoint = <?php echo json_encode($_np_base . 'notifications_poll.php'); ?>;
  var overlay = document.getElementById('pm5-notif-overlay');
  var listEl = document.getElementById('pm5-notif-list');
  var closeBtn = document.getElementById('pm5-notif-close');
  if (!overlay || !listEl || !closeBtn) return;
  var shown = {}, pendingIds = [];
  function iconFor(type){
    if (type === 'bid_on_player') return 'fa-hand-holding-dollar';
    if (type === 'outbid') return 'fa-arrow-trend-down';
    if (type === 'buyout') return 'fa-sack-dollar';
    if (type === 'match_dispute') return 'fa-triangle-exclamation';
    if (type === 'trophy') return 'fa-trophy';
    return 'fa-bell';
  }
  function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
  function appendItem(it){
    var li = document.createElement('li'); li.className = 'pm5-notif-item';
    var linkHtml = it.link ? ' <a href="' + esc(it.link) + '">открыть</a>' : '';
    li.innerHTML = '<span class="pm5-notif-ico"><i class="fas ' + iconFor(it.type) + '"></i></span>' +
                   '<div class="pm5-notif-text"><span class="pm5-notif-time">[' + esc(it.time) + ']</span> ' +
                   esc(it.message) + linkHtml + '</div>';
    listEl.appendChild(li);
  }
  function poll(){
    fetch(endpoint, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (!d || !d.ok || !d.items || !d.items.length) return;
        var added = false;
        d.items.forEach(function(it){ if (shown[it.id]) return; shown[it.id]=true; pendingIds.push(it.id); appendItem(it); added=true; });
        if (added) overlay.classList.add('open');
      }).catch(function(){});
  }
  function dismiss(){
    overlay.classList.remove('open');
    if (pendingIds.length){
      var body = new URLSearchParams();
      pendingIds.forEach(function(id){ body.append('ids[]', id); });
      fetch(endpoint, {method:'POST', credentials:'same-origin', body:body}).catch(function(){});
      pendingIds = [];
    }
    listEl.innerHTML = '';
  }
  closeBtn.addEventListener('click', dismiss);
  poll();
  setInterval(poll, POLL_MS);
})();
</script>

<!-- ===== Авто-всплывашка: запрос на ИО (принять / отказаться) ===== -->
<div id="pm5-io-overlay" class="pm5-notif-overlay pm5-io-overlay" aria-hidden="true">
  <div class="pm5-notif-modal pm5-io-modal" role="dialog" aria-modal="true">
    <button type="button" id="pm5-io-x" class="pm5-io-x" aria-label="Закрыть">&times;</button>
    <div class="pm5-notif-head"><i class="fas fa-user-clock"></i><span>Запрос на замену (ИО)</span></div>
    <div id="pm5-io-body" class="pm5-io-body"></div>
    <div class="pm5-io-actions">
      <button type="button" id="pm5-io-accept" class="pm5-io-btn pm5-io-accept"><i class="fas fa-check"></i> Принять</button>
      <button type="button" id="pm5-io-decline" class="pm5-io-btn pm5-io-decline"><i class="fas fa-xmark"></i> Отказаться</button>
    </div>
  </div>
</div>
<script>
(function(){
  var POLL_MS = 30000;
  var endpoint = <?php echo json_encode($_np_base . 'io_requests_poll.php'); ?>;
  var overlay = document.getElementById('pm5-io-overlay');
  var bodyEl = document.getElementById('pm5-io-body');
  var acceptBtn = document.getElementById('pm5-io-accept');
  var declineBtn = document.getElementById('pm5-io-decline');
  var xBtn = document.getElementById('pm5-io-x');
  if (!overlay || !bodyEl || !acceptBtn || !declineBtn) return;
  var queue = [], current = null, busy = false;
  function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
  function setBusy(b){ busy=b; acceptBtn.disabled=b; declineBtn.disabled=b; }
  function line(k, v){ return '<div class="pm5-io-line"><span class="pm5-io-k">'+k+'</span><span class="pm5-io-v">'+v+'</span></div>'; }
  function render(it){
    var html = '';
    html += line('Тренер', esc(it.requester) + (it.addressed ? '<span class="pm5-io-tag">лично вам</span>' : ''));
    if (it.entity) html += line('Команда', esc(it.entity));
    html += line('Контекст', esc(it.context));
    html += line('Срок', esc(it.term));
    if (it.comment) html += line('Комментарий', '«' + esc(it.comment) + '»');
    if (it.matches && it.matches.length){
      var ms = it.matches.map(function(m){ return '<li>' + esc(m.home) + ' — ' + esc(m.away) + (m.date ? '<span class="pm5-io-date">' + esc(m.date) + '</span>' : '') + '</li>'; }).join('');
      html += '<div class="pm5-io-line pm5-io-matches"><span class="pm5-io-k">Матчи</span><span class="pm5-io-v"><ul>' + ms + '</ul></span></div>';
    }
    bodyEl.innerHTML = html;
  }
  function showNext(){
    if (current) return;
    if (!queue.length){ overlay.classList.remove('open'); return; }
    current = queue.shift(); setBusy(false); render(current); overlay.classList.add('open');
  }
  function act(action){
    if (!current || busy) return;
    setBusy(true);
    var body = new URLSearchParams();
    body.append('action', action); body.append('request_id', current.id);
    fetch(endpoint, {method:'POST', credentials:'same-origin', body:body})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (action === 'accept' && (!d || !d.ok)){
          bodyEl.innerHTML = '<div class="pm5-io-err">' + esc((d && d.error) || 'Не удалось принять запрос.') + '</div>';
          current = null; setTimeout(showNext, 1400); return;
        }
        current = null; showNext();
      }).catch(function(){ current = null; showNext(); });
  }
  acceptBtn.addEventListener('click', function(){ act('accept'); });
  declineBtn.addEventListener('click', function(){ act('decline'); });
  if (xBtn) xBtn.addEventListener('click', function(){ act('dismiss'); });
  function poll(){
    fetch(endpoint, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (!d || !d.ok || !d.items || !d.items.length) return;
        var known = {}; if (current) known[current.id]=true; queue.forEach(function(q){ known[q.id]=true; });
        d.items.forEach(function(it){ if (!known[it.id]) queue.push(it); });
        showNext();
      }).catch(function(){});
  }
  poll();
  setInterval(poll, POLL_MS);
})();
</script>
