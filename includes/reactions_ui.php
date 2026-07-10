<?php
/**
 * UI реакций (CSS + JS) для страниц лотов ТО. Подключать ОДИН раз перед </body>.
 * Перед include можно задать $reactions_preload — массив "type:id" => [{k,c,m}]
 * (предзагрузка из pm5_reactions_preload/_for_target), чтобы бары отрисовались
 * сразу без лишних запросов. Контейнеры в разметке:
 *   <div class="ent-reactions" data-target-type="lot|bid|..." data-target-id="<id>"></div>
 */
if (defined('PM5_REACTIONS_UI_DONE')) { return; }
define('PM5_REACTIONS_UI_DONE', 1);
require_once dirname(__FILE__) . '/tc_reactions.php';
$pm5_react_preload = (isset($reactions_preload) && is_array($reactions_preload)) ? $reactions_preload : array();
?>
<style>
.ent-reactions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.ent-reactions:empty { display: none; }
.ent-reactions .react-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: var(--radius-pill, 999px); border: 1px solid rgba(255,255,255,0.1); background: rgba(255,255,255,0.04); cursor: pointer; line-height: 1; user-select: none; transition: transform .15s cubic-bezier(0.34,1.56,0.64,1), border-color .15s, background .15s; }
.ent-reactions .react-pill:hover { border-color: var(--border-glow, rgba(181,255,59,0.4)); background: rgba(181,255,59,0.06); transform: translateY(-1px); }
.ent-reactions .react-pill .re { font-size: 14px; }
.ent-reactions .react-pill .rc { font-family: var(--font-mono, monospace); font-size: 11px; font-weight: 600; color: var(--text-muted, #8b90a0); }
.ent-reactions .react-pill.mine { border-color: var(--accent, #b5ff3b); background: var(--accent-soft, rgba(181,255,59,0.18)); }
.ent-reactions .react-pill.mine .rc { color: var(--accent, #b5ff3b); }
.ent-reactions .react-add { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: var(--radius-pill, 999px); border: 1px dashed rgba(255,255,255,0.16); background: rgba(255,255,255,0.03); color: var(--text-muted, #8b90a0); cursor: pointer; font-size: 12px; transition: border-color .15s, color .15s; }
.ent-reactions .react-add:hover { border-color: var(--border-glow, rgba(181,255,59,0.4)); color: var(--accent, #b5ff3b); }
.ent-reactions .react-picker { position: absolute; top: calc(100% + 8px); left: 0; z-index: 60; display: none; grid-template-columns: repeat(5, 1fr); gap: 3px; padding: 7px; border-radius: var(--radius-md, 12px); background: #0c0f18; border: 1px solid rgba(255,255,255,0.08); box-shadow: 0 8px 32px rgba(0,0,0,0.45); }
.ent-reactions .react-picker.open { display: grid; }
.ent-reactions .react-picker .pick { width: 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 9px; cursor: pointer; font-size: 19px; line-height: 1; transition: transform .12s cubic-bezier(0.34,1.56,0.64,1), background .15s; }
.ent-reactions .react-picker .pick:hover { background: rgba(181,255,59,0.1); transform: scale(1.25); }
.ent-reactions .react-picker .pick.mine { background: var(--accent-soft, rgba(181,255,59,0.18)); }
</style>
<script>
(function(){
  var REACT_EMOJI = <?php echo json_encode(tc_reaction_map()); ?>;
  var REACT_ORDER = <?php echo json_encode(array_keys(tc_reaction_map())); ?>;
  var ENT_REACT   = <?php echo json_encode((object)$pm5_react_preload); ?>;

  function ckey(c){ return c.getAttribute('data-target-type') + ':' + c.getAttribute('data-target-id'); }

  function build(c){
    var data = ENT_REACT[ckey(c)] || [], html = '', i;
    for (i=0;i<data.length;i++){
      var r = data[i], emo = REACT_EMOJI[r.k] || '';
      html += '<button type="button" class="react-pill'+(r.m?' mine':'')+'" data-react="'+r.k+'">'
            + '<span class="re">'+emo+'</span><span class="rc">'+r.c+'</span></button>';
    }
    var picks = '';
    for (i=0;i<REACT_ORDER.length;i++){
      var k = REACT_ORDER[i], mine = false;
      for (var m=0;m<data.length;m++){ if (data[m].k===k && data[m].m){ mine=true; break; } }
      picks += '<span class="pick'+(mine?' mine':'')+'" data-react="'+k+'">'+(REACT_EMOJI[k]||'')+'</span>';
    }
    html += '<button type="button" class="react-add" title="Добавить реакцию">'
          + '<i class="fa-regular fa-face-smile"></i><span class="react-picker">'+picks+'</span></button>';
    c.innerHTML = html;
  }

  function closePickers(){
    var ps = document.querySelectorAll('.ent-reactions .react-picker.open');
    for (var i=0;i<ps.length;i++){ ps[i].classList.remove('open'); }
  }

  function toggle(type, id, slug){
    var xhr = new XMLHttpRequest();
    xhr.open('POST', 'react.php', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function(){
      if (xhr.readyState !== 4) return;
      var res; try { res = JSON.parse(xhr.responseText); } catch(e){ return; }
      if (res && res.ok){
        ENT_REACT[type+':'+id] = res.reactions || [];
        var sel = '.ent-reactions[data-target-type="'+type+'"][data-target-id="'+id+'"]';
        var cont = document.querySelector(sel);
        if (cont) build(cont);
      }
    };
    xhr.send('action=toggle&target_type='+encodeURIComponent(type)
           + '&target_id='+encodeURIComponent(id)+'&reaction='+encodeURIComponent(slug));
  }

  document.addEventListener('click', function(e){
    var pick = e.target.closest('.ent-reactions .pick');
    if (pick){
      var c1 = pick.closest('.ent-reactions');
      if (c1){ toggle(c1.getAttribute('data-target-type'), c1.getAttribute('data-target-id'), pick.getAttribute('data-react')); }
      closePickers();
      return;
    }
    var pill = e.target.closest('.ent-reactions .react-pill');
    if (pill){
      var c2 = pill.closest('.ent-reactions');
      if (c2){ toggle(c2.getAttribute('data-target-type'), c2.getAttribute('data-target-id'), pill.getAttribute('data-react')); }
      return;
    }
    var add = e.target.closest('.ent-reactions .react-add');
    if (add){
      var pk = add.querySelector('.react-picker');
      var wasOpen = pk && pk.classList.contains('open');
      closePickers();
      if (pk && !wasOpen){ pk.classList.add('open'); }
      return;
    }
    closePickers();
  });

  var cs = document.querySelectorAll('.ent-reactions');
  for (var i=0;i<cs.length;i++){ build(cs[i]); }
})();
</script>
