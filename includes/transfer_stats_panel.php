<?php
// Виджет статистики трансферного рынка. Backend — transfer_stats.php.
// Листаемые вкладки + переключатель окон (конкретное ТО / за всё время).
if (!isset($_SESSION['user'])) return;
?>
<style>
.pm5s-card{
  background:var(--bg-glass-strong, rgba(16,19,32,0.78));
  border:1px solid var(--border-subtle, rgba(255,255,255,0.06));
  border-left:2px solid var(--accent, #b5ff3b);
  border-radius:var(--radius-lg, 18px);
  backdrop-filter:blur(20px); -webkit-backdrop-filter:blur(20px);
  box-shadow:var(--shadow-card, 0 8px 32px rgba(0,0,0,0.4));
  font-family:var(--font-display, 'Outfit', system-ui, sans-serif);
  margin-bottom:16px; position:relative; overflow:hidden;
}
.pm5s-head{
  display:flex;align-items:center;gap:10px;flex-wrap:wrap;
  padding:12px 16px 10px;border-bottom:1px solid rgba(255,255,255,0.05);
  cursor:pointer;user-select:none;
}
.pm5s-chevron{color:var(--text-muted,#8b90a0);font-size:10px;transition:transform .3s var(--ease-out,ease);}
.pm5s-card.is-collapsed .pm5s-chevron{transform:rotate(-90deg);}
.pm5s-card.is-collapsed .pm5s-head{border-bottom-color:transparent;padding-bottom:12px;}
.pm5s-card.is-collapsed .pm5s-tabs,
.pm5s-card.is-collapsed .pm5s-track{display:none !important;}
.pm5s-label{
  font-size:9px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;
  color:var(--accent, #b5ff3b);opacity:0.85;
}
.pm5s-winsel{display:flex;align-items:center;gap:4px;margin-left:auto;}
.pm5s-arrow{
  background:none;border:1px solid rgba(255,255,255,0.08);color:var(--text-muted,#8b90a0);
  cursor:pointer;width:26px;height:26px;border-radius:7px;font-size:13px;line-height:1;
  display:grid;place-items:center;transition:all .15s;
}
.pm5s-arrow:hover:not(:disabled){color:var(--accent,#b5ff3b);border-color:rgba(181,255,59,0.3);}
.pm5s-arrow:disabled{opacity:0.3;cursor:not-allowed;}
.pm5s-select{
  background:rgba(5,6,10,0.6);border:1px solid var(--border-subtle,rgba(255,255,255,0.08));
  color:var(--text-main,#f5f7ff);font-family:inherit;font-size:11px;font-weight:600;
  border-radius:8px;padding:5px 8px;outline:none;cursor:pointer;max-width:180px;
}
.pm5s-select:focus{border-color:rgba(181,255,59,0.4);}

.pm5s-tabs{display:flex;gap:6px;padding:10px 14px 0;flex-wrap:wrap;}
.pm5s-tab{
  background:none;border:1px solid rgba(255,255,255,0.08);color:var(--text-muted,#8b90a0);
  cursor:pointer;padding:5px 12px;border-radius:999px;font-size:11px;font-weight:600;
  font-family:inherit;letter-spacing:0.03em;transition:all .15s;
}
.pm5s-tab:hover{color:var(--text-main,#fff);}
.pm5s-tab.is-active{color:var(--accent,#b5ff3b);border-color:rgba(181,255,59,0.4);background:rgba(181,255,59,0.08);}

.pm5s-track{
  padding:10px 14px 12px;position:relative;
}
.pm5s-panel{
  display:none;flex-direction:column;gap:5px;
}
.pm5s-panel.is-active{display:flex;}
.pm5s-loading,.pm5s-empty{color:var(--text-muted,#8b90a0);font-size:12px;text-align:center;padding:18px 0;}

.pm5s-grid{display:flex;flex-wrap:wrap;gap:10px;}
.pm5s-stat{
  flex:1 1 200px;min-width:180px;max-width:340px;
  background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.05);
  border-radius:12px;padding:12px 14px;display:flex;flex-direction:column;gap:3px;
}
.pm5s-stat-k{font-size:9px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:var(--text-muted,#8b90a0);}
.pm5s-stat-v{font-size:18px;font-weight:700;color:var(--accent,#b5ff3b);font-family:var(--font-mono,'JetBrains Mono',monospace);}
.pm5s-stat-sub{font-size:11px;color:var(--text-main,#f5f7ff);opacity:0.75;}
.pm5s-stat-sub b{color:var(--text-main,#f5f7ff);opacity:1;font-weight:600;}

.pm5s-chips{display:flex;flex-wrap:wrap;gap:6px;}
.pm5s-chip{
  display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:999px;
  background:rgba(5,6,10,0.5);border:1px solid var(--border-subtle,rgba(255,255,255,0.06));
  font-size:11px;color:var(--text-muted,#8b90a0);
}
.pm5s-chip b{color:var(--text-main,#f5f7ff);font-weight:700;}

.pm5s-row{
  display:flex;align-items:center;gap:9px;padding:5px 10px;border-radius:8px;
  background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.05);
  max-width:440px;
}
.pm5s-rank{
  width:18px;height:18px;border-radius:50%;display:grid;place-items:center;flex-shrink:0;
  font-size:10px;font-weight:700;font-family:var(--font-mono,monospace);
  background:rgba(181,255,59,0.1);color:var(--accent,#b5ff3b);border:1px solid rgba(181,255,59,0.25);
}
.pm5s-row:first-child .pm5s-rank{background:rgba(181,255,59,0.2);}
.pm5s-row-name{flex:1;font-size:12.5px;font-weight:600;color:var(--text-main,#f5f7ff);
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.pm5s-row-name .c{color:var(--text-muted,#8b90a0);font-weight:500;}
.pm5s-sub-h{font-size:9px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;
  color:var(--text-muted,#8b90a0);margin:9px 0 1px;}
.pm5s-sub-h:first-child{margin-top:0;}
.pm5s-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:4px 18px;}
.pm5s-col{display:flex;flex-direction:column;gap:5px;min-width:0;}
.pm5s-col .pm5s-row{max-width:none;}
.pm5s-col .pm5s-sub-h{margin-top:0;}
a.pm5s-row{text-decoration:none;color:inherit;}
.pm5s-row-link{cursor:pointer;transition:border-color .15s,background .15s;}
.pm5s-row-link:hover{border-color:rgba(181,255,59,0.35);background:rgba(181,255,59,0.06);}
.pm5s-plink{color:inherit;text-decoration:none;border-bottom:1px solid transparent;}
.pm5s-plink:hover{border-bottom-color:rgba(181,255,59,0.5);}
.pm5s-row-val{font-size:12.5px;font-weight:700;color:var(--accent,#b5ff3b);font-family:var(--font-mono,monospace);
  white-space:nowrap;flex-shrink:0;}
.pm5s-row-val .pm5s-pos{color:var(--accent,#b5ff3b);}
.pm5s-row-val .pm5s-neg{color:var(--danger,#ff5c5c);}
.pm5s-row-val .pm5s-price{color:var(--text-muted,#8b90a0);font-weight:500;margin-right:8px;}
.pm5s-big{
  font-size:13px;font-weight:600;color:var(--text-main,#f5f7ff);
}
.pm5s-badge-up{
  font-size:10px;font-weight:700;color:#05060a;background:var(--accent,#b5ff3b);
  padding:2px 7px;border-radius:999px;font-family:var(--font-mono,monospace);
}
</style>

<section class="pm5s-card" id="pm5Stats">
  <div class="pm5s-head" id="pm5sHead">
    <span class="pm5s-label">статистика рынка</span>
    <div class="pm5s-winsel">
      <button type="button" class="pm5s-arrow" id="pm5sPrev" title="Раньше">‹</button>
      <select class="pm5s-select" id="pm5sSelect"></select>
      <button type="button" class="pm5s-arrow" id="pm5sNext" title="Позже">›</button>
    </div>
    <i class="pm5s-chevron">▾</i>
  </div>
  <div class="pm5s-tabs" id="pm5sTabs">
    <button type="button" class="pm5s-tab is-active" data-i="0">Обзор</button>
    <button type="button" class="pm5s-tab" data-i="1">Топ-лоты</button>
    <button type="button" class="pm5s-tab" data-i="2">Торги</button>
    <button type="button" class="pm5s-tab" data-i="3">Клубы</button>
  </div>
  <div class="pm5s-track" id="pm5sTrack">
    <div class="pm5s-panel is-active" data-i="0"><div class="pm5s-loading">Загрузка…</div></div>
    <div class="pm5s-panel" data-i="1"></div>
    <div class="pm5s-panel" data-i="2"></div>
    <div class="pm5s-panel" data-i="3"></div>
  </div>
</section>

<script>
(function(){
  var card = document.getElementById('pm5Stats');
  var head = document.getElementById('pm5sHead');
  var sel = document.getElementById('pm5sSelect');
  var prev = document.getElementById('pm5sPrev');
  var next = document.getElementById('pm5sNext');
  var tabsWrap = document.getElementById('pm5sTabs');
  var track = document.getElementById('pm5sTrack');
  var panels = track.querySelectorAll('.pm5s-panel');
  var tabs = tabsWrap.querySelectorAll('.pm5s-tab');
  var refreshTimer = null;
  var optionOrder = [];   // порядок value для стрелок: [winN..win1, 'all']

  // Сворачивание (состояние в localStorage)
  try { if (localStorage.getItem('pm5_stats_collapsed') === '1') card.classList.add('is-collapsed'); } catch(e) {}
  head.addEventListener('click', function(e){
    if (e.target.closest && e.target.closest('.pm5s-winsel')) return; // не сворачивать при работе с переключателем
    card.classList.toggle('is-collapsed');
    try { localStorage.setItem('pm5_stats_collapsed', card.classList.contains('is-collapsed') ? '1' : '0'); } catch(e) {}
  });

  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){
    return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }

  function emptyMsg(t){ return '<div class="pm5s-empty">'+esc(t)+'</div>'; }

  function statBox(k, v, sub){
    return '<div class="pm5s-stat"><span class="pm5s-stat-k">'+esc(k)+'</span>'+
      '<span class="pm5s-stat-v">'+esc(v)+'</span>'+
      (sub ? '<span class="pm5s-stat-sub">'+sub+'</span>' : '')+'</div>';
  }

  function renderOverview(st){
    var html = '<div class="pm5s-grid">';
    html += statBox('Оборот рынка', st.turnover_fmt || '—');
    html += statBox('Всего лотов', st.counts ? st.counts.total : 0);
    html += statBox('Средняя цена', st.avg_fmt || '—');
    html += '</div>';
    if (st.counts) {
      var c = st.counts;
      html += '<div class="pm5s-chips">'+
        '<span class="pm5s-chip">Аукционы <b>'+c.auction+'</b></span>'+
        '<span class="pm5s-chip">Выкупы <b>'+c.buyout+'</b></span>'+
        '<span class="pm5s-chip">Драфты <b>'+c.draft+'</b></span>'+
        '<span class="pm5s-chip">Аренды <b>'+c.loan+'</b></span>'+
        '<span class="pm5s-chip">Обмены <b>'+c.exchange+'</b></span>'+
      '</div>';
    }
    return html;
  }

  function rankRow(i, nameHtml, valHtml, link){
    var inner = '<span class="pm5s-rank">'+(i+1)+'</span>'+
      '<span class="pm5s-row-name">'+nameHtml+'</span>'+
      '<span class="pm5s-row-val">'+valHtml+'</span>';
    if (link) return '<a class="pm5s-row pm5s-row-link" href="'+esc(link)+'">'+inner+'</a>';
    return '<div class="pm5s-row">'+inner+'</div>';
  }

  function nameClub(player, club){
    return esc(player)+' <span class="c">· '+esc(club)+'</span>';
  }

  function renderTopLots(st){
    var cols = '';
    if (st.top_priciest && st.top_priciest.length){
      var c1 = '<div class="pm5s-sub-h">Самые дорогие лоты</div>';
      st.top_priciest.forEach(function(p, i){
        c1 += rankRow(i, nameClub(p.player, p.club), esc(p.amount_fmt), p.link);
      });
      cols += '<div class="pm5s-col">'+c1+'</div>';
    }
    if (st.top_overpay && st.top_overpay.length){
      var c2 = '<div class="pm5s-sub-h">Самые подорожавшие</div>';
      st.top_overpay.forEach(function(o, i){
        var val = '<span class="pm5s-price">'+esc(o.start_fmt)+' → '+esc(o.current_fmt)+'</span>+'+o.growth_pct+'%';
        c2 += rankRow(i, nameClub(o.player, o.club), val, o.link);
      });
      cols += '<div class="pm5s-col">'+c2+'</div>';
    }
    return cols ? '<div class="pm5s-cols">'+cols+'</div>' : emptyMsg('Ставок ещё не было.');
  }

  function renderFight(st){
    var cols = '';
    if (st.top_bids && st.top_bids.length){
      var c1 = '<div class="pm5s-sub-h">Топ торгов</div>';
      st.top_bids.forEach(function(t, i){
        c1 += rankRow(i, nameClub(t.player, t.club), t.bids + ' ' + plural(t.bids, 'ставка','ставки','ставок'), t.link);
      });
      cols += '<div class="pm5s-col">'+c1+'</div>';
    }
    if (st.top_buyers && st.top_buyers.length){
      var c2 = '<div class="pm5s-sub-h">Активные покупатели</div>';
      st.top_buyers.forEach(function(b, i){
        c2 += rankRow(i, esc(b.club), b.bids + ' ' + plural(b.bids, 'ставка','ставки','ставок'), null);
      });
      cols += '<div class="pm5s-col">'+c2+'</div>';
    }
    if (st.top_sellers && st.top_sellers.length){
      var c3 = '<div class="pm5s-sub-h">Активные продавцы</div>';
      st.top_sellers.forEach(function(s, i){
        c3 += rankRow(i, esc(s.club), s.lots + ' ' + plural(s.lots, 'лот','лота','лотов'), null);
      });
      cols += '<div class="pm5s-col">'+c3+'</div>';
    }
    return cols ? '<div class="pm5s-cols">'+cols+'</div>' : emptyMsg('Торгов ещё не было.');
  }

  function clubCol(title, list, valFn){
    if (!list || !list.length) return '';
    var c = '<div class="pm5s-sub-h">'+title+'</div>';
    list.forEach(function(it, i){ c += rankRow(i, esc(it.club), valFn(it), null); });
    return '<div class="pm5s-col">'+c+'</div>';
  }

  function renderClubs(st){
    var plain = function(it){ return esc(it.amount_fmt); };
    var cols = '';
    cols += clubCol('Доходы (+)', st.top_plus, plain);
    cols += clubCol('Расходы (−)', st.top_minus, plain);
    cols += clubCol('Баланс', st.top_balance, function(it){
      return '<span class="'+(it.positive ? 'pm5s-pos' : 'pm5s-neg')+'">'+esc(it.amount_fmt)+'</span>';
    });
    cols += clubCol('Бюджеты сейчас', st.top_budgets, plain);
    return cols ? '<div class="pm5s-cols">'+cols+'</div>' : emptyMsg('Пока нет данных.');
  }

  function plural(n, one, few, many){
    n = Math.abs(n) % 100; var n1 = n % 10;
    if (n > 10 && n < 20) return many;
    if (n1 > 1 && n1 < 5) return few;
    if (n1 === 1) return one;
    return many;
  }

  function render(data){
    var st = data.stats;
    if (!st){ panels[0].innerHTML = emptyMsg('Нет данных по этому периоду.');
      panels[1].innerHTML = panels[2].innerHTML = panels[3].innerHTML = ''; return; }
    panels[0].innerHTML = renderOverview(st);
    panels[1].innerHTML = renderTopLots(st);
    panels[2].innerHTML = renderFight(st);
    panels[3].innerHTML = renderClubs(st);
  }

  function buildSelect(windows, activeId, currentScope){
    sel.innerHTML = '';
    optionOrder = [];
    windows.forEach(function(w){
      var o = document.createElement('option');
      o.value = String(w.id);
      o.textContent = w.name + (parseInt(w.id,10) === parseInt(activeId,10) ? ' • активно' : '');
      sel.appendChild(o);
      optionOrder.push(String(w.id));
    });
    var oAll = document.createElement('option');
    oAll.value = 'all'; oAll.textContent = 'За всё время';
    sel.appendChild(oAll);
    optionOrder.push('all');
    sel.value = String(currentScope);
    updateArrows();
  }

  function updateArrows(){
    var idx = optionOrder.indexOf(sel.value);
    // optionOrder: [новейшее..старейшее, 'all']; ‹ = старее, › = новее
    prev.disabled = (idx >= optionOrder.length - 1);
    next.disabled = (idx <= 0);
  }

  var firstLoad = true;
  function load(scope){
    var url = 'transfer_stats.php?_=' + Date.now() + (scope ? '&scope=' + encodeURIComponent(scope) : '');
    fetch(url, { credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok){ panels[0].innerHTML = emptyMsg('Не удалось загрузить статистику.'); return; }
        if (firstLoad){
          buildSelect(j.windows || [], j.active_window_id || 0, j.scope.id);
          firstLoad = false;
        } else {
          sel.value = String(j.scope.id);
          updateArrows();
        }
        render(j);
        scheduleRefresh(j);
      })
      .catch(function(){ panels[0].innerHTML = emptyMsg('Ошибка сети.'); });
  }

  function scheduleRefresh(j){
    if (refreshTimer){ clearInterval(refreshTimer); refreshTimer = null; }
    // Авто-обновление только для активного окна (live-ставки)
    if (j.scope && j.active_window_id && String(j.scope.id) === String(j.active_window_id)){
      refreshTimer = setInterval(function(){
        if (!document.hidden) load(sel.value);
      }, 30000);
    }
  }

  sel.addEventListener('change', function(){ updateArrows(); load(sel.value); });
  prev.addEventListener('click', function(){
    var idx = optionOrder.indexOf(sel.value);
    if (idx < optionOrder.length - 1){ sel.value = optionOrder[idx + 1]; updateArrows(); load(sel.value); }
  });
  next.addEventListener('click', function(){
    var idx = optionOrder.indexOf(sel.value);
    if (idx > 0){ sel.value = optionOrder[idx - 1]; updateArrows(); load(sel.value); }
  });

  // Вкладки ↔ листание (показываем только активную панель)
  var current = 0;
  function goTab(i){
    if (i < 0 || i > panels.length - 1) return;
    current = i;
    panels.forEach(function(p, idx){ p.classList.toggle('is-active', idx === i); });
    tabs.forEach(function(t){ t.classList.toggle('is-active', parseInt(t.dataset.i,10) === i); });
  }
  tabs.forEach(function(t){ t.addEventListener('click', function(){ goTab(parseInt(t.dataset.i,10)); }); });

  // Свайп для тач-экранов
  var tsx = 0, tsy = 0;
  track.addEventListener('touchstart', function(e){ var t = e.touches[0]; tsx = t.clientX; tsy = t.clientY; }, { passive: true });
  track.addEventListener('touchend', function(e){
    var t = e.changedTouches[0];
    var dx = t.clientX - tsx, dy = t.clientY - tsy;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) goTab(current + (dx < 0 ? 1 : -1));
  }, { passive: true });

  load('');
  document.addEventListener('visibilitychange', function(){
    if (!document.hidden && !firstLoad) load(sel.value);
  });
})();
</script>
