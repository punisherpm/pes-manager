<?php
/**
 * Единый верхний хедер PM5 (как на home.php): центрированное меню, поиск игрока
 * (live), колокольчик с историей уведомлений, бургер-дровер с полным меню.
 *
 * Самодостаточный: подключает свои стили (классы с префиксом pmh- — не
 * конфликтуют с темами страниц), Font Awesome, шрифт Outfit и JS. Цвета
 * захардкожены (не зависят от CSS-переменных конкретной страницы).
 *
 * Подключать сразу после <body> ВМЕСТО includes/nav.php и собственного топбара
 * страницы. Требуется активная сессия и (для бейджа «Сборная») $db (mysql_*).
 */
if (!isset($_SESSION)) { session_start(); }

$tnh_cur  = basename($_SERVER['SCRIPT_FILENAME']);
$tnh_dir  = basename(dirname($_SERVER['SCRIPT_FILENAME']));
$tnh_base = ($tnh_dir === 'admin' || $tnh_dir === 'moderator') ? '../' : '';
$tnh_user = isset($_SESSION['user']) ? $_SESSION['user'] : null;
$tnh_uid  = $tnh_user ? intval($tnh_user['id']) : 0;
$tnh_role = $tnh_user ? (string)$tnh_user['role'] : '';
$tnh_admin = ($tnh_role === 'admin');
$tnh_modadmin = in_array($tnh_role, array('admin', 'moderator'), true);

if (!function_exists('tnh_h')) { function tnh_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }

// Управляет ли пользователь сборной (для пункта «Сборная» в дровере).
$tnh_is_nt = false;
if ($tnh_uid > 0 && isset($GLOBALS['db']) && $GLOBALS['db']) {
    $tnh_q = @mysql_query("SELECT 1 FROM national_teams WHERE manager_id = $tnh_uid LIMIT 1", $GLOBALS['db']);
    if ($tnh_q && mysql_num_rows($tnh_q) > 0) { $tnh_is_nt = true; }
}

// Подсветка активного пункта верхнего меню по текущему файлу.
$tnh_active = function ($file) use ($tnh_cur) { return ($tnh_cur === $file) ? ' class="active"' : ''; };
$B = $tnh_base;
?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
/* Единый фон сайта (как на home.php): фото стадиона + затемнение + виньетка */
html{min-height:100%;}
body{
  background:
    radial-gradient(130% 90% at 50% 0%, transparent 52%, rgba(0,0,0,.5) 100%) center / cover no-repeat fixed,
    linear-gradient(180deg, rgba(4,6,10,.30) 0%, rgba(4,6,10,.52) 100%) center / cover no-repeat fixed,
    url('<?php echo $B; ?>img/stadium_bg.jpg') center top / cover no-repeat fixed,
    #04060a !important;
}
.pmh-nav{display:flex;align-items:center;justify-content:space-between;height:78px;border-bottom:1px solid rgba(255,255,255,.07);
  position:sticky;top:0;z-index:1000;background:rgba(5,7,11,.82);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);
  font-family:'Outfit',system-ui,sans-serif;}
.pmh-inner{display:flex;align-items:center;justify-content:space-between;height:100%;width:100%;max-width:1280px;margin:0 auto;padding:0 24px;position:relative;}
.pmh-brand{display:flex;align-items:center;gap:12px;text-decoration:none;}
.pmh-mark{width:46px;height:46px;border-radius:12px;display:grid;place-items:center;background:linear-gradient(135deg,#b5ff3b,#78c81f);color:#05070b;font-size:15px;font-weight:800;letter-spacing:-.03em;box-shadow:0 0 24px rgba(181,255,59,.25);}
.pmh-links{display:flex;gap:30px;align-items:center;position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);}
.pmh-links a{font-size:13px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#8b93a7;padding:6px 0;position:relative;transition:color .2s;text-decoration:none;}
.pmh-links a:hover{color:#f3f6ff;}
.pmh-links a.active{color:#f3f6ff;}
.pmh-links a.active::after{content:'';position:absolute;left:0;right:0;bottom:-6px;height:2px;border-radius:2px;background:#b5ff3b;box-shadow:0 0 10px #b5ff3b;}
.pmh-right{display:flex;align-items:center;gap:12px;}
.pmh-icon{position:relative;width:44px;height:44px;border-radius:12px;display:grid;place-items:center;border:1px solid rgba(255,255,255,.07);background:rgba(255,255,255,.03);color:#8b93a7;font-size:16px;cursor:pointer;transition:all .2s;}
.pmh-icon:hover{color:#b5ff3b;border-color:rgba(181,255,59,.35);background:rgba(181,255,59,.06);}
.pmh-burger{display:grid;width:44px;height:44px;border-radius:12px;place-items:center;border:1px solid rgba(255,255,255,.07);background:rgba(255,255,255,.03);color:#b5ff3b;font-size:17px;cursor:pointer;position:relative;transition:all .2s;}
.pmh-burger:hover{border-color:rgba(181,255,59,.35);background:rgba(181,255,59,.06);}
.pmh-burger i{position:absolute;transition:opacity .2s,transform .25s cubic-bezier(.34,1.56,.64,1);}
.pmh-burger .x{opacity:0;transform:rotate(-45deg) scale(.6);}
.pmh-burger.open .b{opacity:0;transform:rotate(45deg) scale(.6);}
.pmh-burger.open .x{opacity:1;transform:rotate(0) scale(1);}
.pmh-pop{position:relative;}
.pmh-dot{position:absolute;top:7px;right:7px;width:8px;height:8px;border-radius:50%;background:#b5ff3b;box-shadow:0 0 8px #b5ff3b;display:none;}
.pmh-panel{position:absolute;top:calc(100% + 12px);right:0;z-index:1200;width:340px;max-width:88vw;background:linear-gradient(180deg,#0c111b,#070a11);border:1px solid rgba(255,255,255,.07);border-radius:14px;box-shadow:0 24px 70px rgba(0,0,0,.6);padding:14px;opacity:0;transform:translateY(-8px);pointer-events:none;transition:opacity .2s,transform .2s;}
.pmh-panel.open{opacity:1;transform:translateY(0);pointer-events:auto;}
.pmh-phead{font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:#8b93a7;margin-bottom:10px;padding:0 4px;}
.pmh-qsinput{width:100%;padding:11px 13px;border-radius:10px;border:1px solid rgba(255,255,255,.07);background:rgba(255,255,255,.04);color:#f3f6ff;font-size:14px;outline:none;font-family:inherit;}
.pmh-qsinput:focus{border-color:rgba(181,255,59,.4);}
.pmh-qsres{display:flex;flex-direction:column;margin:8px 0;max-height:300px;overflow-y:auto;}
.pmh-qsitem{display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:9px;color:#f3f6ff;text-decoration:none;}
.pmh-qsitem:hover{background:rgba(255,255,255,.05);}
.pmh-qsitem .nm{font-weight:700;font-size:13px;}
.pmh-qsitem .meta{font-size:11px;color:#8b93a7;}
.pmh-qsempty{color:#8b93a7;font-size:12px;padding:10px;text-align:center;}
.pmh-qsadv{display:flex;align-items:center;justify-content:center;gap:8px;padding:10px;border-radius:10px;border:1px solid rgba(181,255,59,.3);background:rgba(181,255,59,.08);color:#b5ff3b;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;text-decoration:none;}
.pmh-qsadv:hover{background:rgba(181,255,59,.15);}
.pmh-nlist{display:flex;flex-direction:column;max-height:380px;overflow-y:auto;margin:0 -4px;}
.pmh-nitem{display:flex;gap:11px;padding:11px 10px;border-radius:10px;color:#f3f6ff;text-decoration:none;}
.pmh-nitem:hover{background:rgba(255,255,255,.04);}
.pmh-nitem.unseen{background:rgba(181,255,59,.06);}
.pmh-nic{width:32px;height:32px;border-radius:9px;flex:0 0 auto;display:grid;place-items:center;background:rgba(181,255,59,.1);color:#b5ff3b;font-size:13px;}
.pmh-nmsg{font-size:13px;line-height:1.45;}
.pmh-ntime{font-size:11px;color:#8b93a7;margin-top:3px;display:block;}
.pmh-empty{color:#8b93a7;font-size:12px;padding:18px;text-align:center;}
.pmh-ov{position:fixed;inset:0;z-index:1400;background:rgba(3,6,12,.6);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);opacity:0;pointer-events:none;transition:opacity .3s;}
.pmh-ov.open{opacity:1;pointer-events:auto;}
.pmh-drawer{position:fixed;top:0;right:0;bottom:0;width:300px;max-width:84vw;z-index:1450;background:linear-gradient(180deg,#0c111b,#070a11);border-left:1px solid rgba(255,255,255,.07);box-shadow:-24px 0 70px rgba(0,0,0,.6);transform:translateX(105%);transition:transform .34s cubic-bezier(.4,0,.2,1);display:flex;flex-direction:column;padding:22px 16px;font-family:'Outfit',system-ui,sans-serif;}
.pmh-drawer.open{transform:translateX(0);}
.pmh-dhead{display:flex;align-items:center;justify-content:space-between;margin-bottom:22px;padding:0 6px;}
.pmh-bm{width:38px;height:38px;border-radius:10px;display:grid;place-items:center;background:linear-gradient(135deg,#b5ff3b,#78c81f);color:#05070b;font-size:13px;font-weight:900;letter-spacing:-.03em;}
.pmh-dclose{width:38px;height:38px;border-radius:10px;border:1px solid rgba(255,255,255,.07);background:none;color:#8b93a7;font-size:16px;cursor:pointer;display:grid;place-items:center;transition:all .2s;}
.pmh-dclose:hover{color:#b5ff3b;border-color:rgba(181,255,59,.35);}
.pmh-dlist{display:flex;flex-direction:column;gap:2px;flex:1;overflow-y:auto;margin:0 -4px;padding:0 4px;}
.pmh-ddiv{height:1px;background:rgba(255,255,255,.07);margin:8px 8px;}
.pmh-dlist a{display:flex;align-items:center;gap:13px;padding:11px 14px;border-radius:11px;font-size:13.5px;font-weight:600;color:#8b93a7;position:relative;text-decoration:none;transition:background .2s,color .2s;}
.pmh-dlist a i{width:22px;text-align:center;font-size:15px;color:#8b93a7;transition:color .2s;}
.pmh-dlist a:hover{background:rgba(255,255,255,.04);color:#f3f6ff;}
.pmh-dlist a:hover i{color:#b5ff3b;}
.pmh-dlist a.active{background:rgba(181,255,59,.1);color:#f3f6ff;}
.pmh-dlist a.active i{color:#b5ff3b;}
.pmh-dlist a.active::before{content:'';position:absolute;left:0;top:9px;bottom:9px;width:3px;border-radius:3px;background:#b5ff3b;box-shadow:0 0 10px #b5ff3b;}
.pmh-dfoot{margin-top:14px;padding-top:14px;border-top:1px solid rgba(255,255,255,.07);display:flex;flex-direction:column;gap:8px;}
.pmh-dprofile{display:flex;align-items:center;gap:12px;padding:10px 12px;border-radius:12px;background:rgba(255,255,255,.03);border:1px solid rgba(255,255,255,.07);font-size:14px;font-weight:600;color:#f3f6ff;}
.pmh-dprofile .ava{width:32px;height:32px;border-radius:50%;display:grid;place-items:center;background:rgba(181,255,59,.12);color:#b5ff3b;flex:0 0 auto;}
.pmh-dlogout{display:flex;align-items:center;gap:11px;padding:11px 14px;border-radius:11px;font-size:13.5px;font-weight:600;color:#ff5c5c;text-decoration:none;transition:background .2s;}
.pmh-dlogout i{width:22px;text-align:center;}
.pmh-dlogout:hover{background:rgba(255,92,92,.1);}
@media(max-width:1100px){ .pmh-links{display:none;} }
</style>

<nav class="pmh-nav">
  <div class="pmh-inner">
    <a class="pmh-brand" href="<?php echo $B; ?>home.php"><div class="pmh-mark">PM5</div></a>
    <div class="pmh-links">
      <a href="<?php echo $B; ?>home.php"<?php echo $tnh_active('home.php'); ?>>Главная</a>
      <a href="<?php echo $B; ?>match_center.php"<?php echo $tnh_active('match_center.php'); ?>>Турниры</a>
      <a href="<?php echo $B; ?>ratings.php"<?php echo $tnh_active('ratings.php'); ?>>Рейтинги</a>
      <a href="<?php echo $B; ?>transfer_market.php"<?php echo $tnh_active('transfer_market.php'); ?>>Трансферы</a>
      <a href="<?php echo $B; ?>statistics.php"<?php echo $tnh_active('statistics.php'); ?>>Статистика</a>
      <a href="<?php echo $B; ?>news.php"<?php echo $tnh_active('news.php'); ?>>Новости</a>
    </div>
    <div class="pmh-right">
      <button class="pmh-burger" id="pmhBurger" type="button" title="Меню" aria-label="Меню"><i class="fa-solid fa-bars b"></i><i class="fa-solid fa-xmark x"></i></button>
      <div class="pmh-pop">
        <button class="pmh-icon" type="button" id="pmhSearchBtn" title="Поиск игрока" aria-label="Поиск игрока"><i class="fa-solid fa-magnifying-glass"></i></button>
        <div class="pmh-panel" id="pmhSearchPanel">
          <input type="text" id="pmhQuickSearch" class="pmh-qsinput" placeholder="Фамилия игрока…" autocomplete="off">
          <div class="pmh-qsres" id="pmhQsResults"></div>
          <a class="pmh-qsadv" href="<?php echo $B; ?>search.php"><i class="fa-solid fa-sliders"></i> Расширенный поиск</a>
        </div>
      </div>
      <div class="pmh-pop">
        <button class="pmh-icon" type="button" id="pmhNotifBtn" title="Уведомления" aria-label="Уведомления"><i class="fa-solid fa-bell"></i><span class="pmh-dot" id="pmhNotifDot"></span></button>
        <div class="pmh-panel" id="pmhNotifPanel">
          <div class="pmh-phead">Уведомления</div>
          <div class="pmh-nlist" id="pmhNotifList"><div class="pmh-empty">Загрузка…</div></div>
        </div>
      </div>
    </div>
  </div>
</nav>

<div class="pmh-ov" id="pmhOv"></div>
<aside class="pmh-drawer" id="pmhDrawer">
  <div class="pmh-dhead">
    <div class="pmh-dbrand"><span class="pmh-bm">PM5</span></div>
    <button class="pmh-dclose" id="pmhDrawerClose" type="button" aria-label="Закрыть"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <nav class="pmh-dlist">
    <a href="<?php echo $B; ?>home.php"<?php echo $tnh_active('home.php'); ?>><i class="fa-solid fa-house"></i> Главная</a>
    <a href="<?php echo $B; ?>dashboard.php"<?php echo $tnh_active('dashboard.php'); ?>><i class="fa-solid fa-coins"></i> Бюджет и зарплаты</a>
    <a href="<?php echo $B; ?>transfer_market.php"<?php echo $tnh_active('transfer_market.php'); ?>><i class="fa-solid fa-right-left"></i> Трансферный рынок</a>
    <a href="<?php echo $B; ?>transfer_center.php"<?php echo $tnh_active('transfer_center.php'); ?>><i class="fa-solid fa-store"></i> Трансфер-центр</a>
    <a href="<?php echo $B; ?>my_listings.php"<?php echo $tnh_active('my_listings.php'); ?>><i class="fa-solid fa-tags"></i> Мои лоты</a>
    <a href="<?php echo $B; ?>my_bids.php"<?php echo $tnh_active('my_bids.php'); ?>><i class="fa-solid fa-gavel"></i> Мои ставки</a>
    <a href="<?php echo $B; ?>transfer_history.php"<?php echo $tnh_active('transfer_history.php'); ?>><i class="fa-solid fa-clock-rotate-left"></i> История сделок</a>
    <a href="<?php echo $B; ?>converter.php"<?php echo $tnh_active('converter.php'); ?>><i class="fa-solid fa-arrows-rotate"></i> Конвертер</a>
    <a href="<?php echo $B; ?>released.php"<?php echo $tnh_active('released.php'); ?>><i class="fa-solid fa-user-slash"></i> Уволенные</a>
    <a href="<?php echo $B; ?>search.php"<?php echo $tnh_active('search.php'); ?>><i class="fa-solid fa-magnifying-glass"></i> Поиск игроков</a>
    <span class="pmh-ddiv"></span>
    <a href="<?php echo $B; ?>match_center.php"<?php echo $tnh_active('match_center.php'); ?>><i class="fa-solid fa-futbol"></i> Матч-центр</a>
    <a href="<?php echo $B; ?>broadcast_create.php"<?php echo $tnh_active('broadcast_create.php'); ?>><i class="fa-solid fa-video"></i> Трансляции</a>
    <a href="<?php echo $B; ?>premium_calculator.php"<?php echo $tnh_active('premium_calculator.php'); ?>><i class="fa-solid fa-calculator"></i> Калькулятор премий</a>
    <a href="<?php echo $B; ?>my_matches.php"<?php echo $tnh_active('my_matches.php'); ?>><i class="fa-solid fa-calendar-check"></i> Мои матчи</a>
    <a href="<?php echo $B; ?>request_io.php"<?php echo $tnh_active('request_io.php'); ?>><i class="fa-solid fa-user-clock"></i> Замены (ИО)</a>
    <a href="<?php echo $B; ?>upgrade_center.php"<?php echo $tnh_active('upgrade_center.php'); ?>><i class="fa-solid fa-dumbbell"></i> Центр прокачек</a>
    <a href="<?php echo $B; ?>press.php"<?php echo $tnh_active('press.php'); ?>><i class="fa-solid fa-newspaper"></i> Пресса</a>
    <a href="<?php echo $B; ?>ratings.php"<?php echo $tnh_active('ratings.php'); ?>><i class="fa-solid fa-ranking-star"></i> Рейтинги</a>
    <a href="<?php echo $B; ?>statistics.php"<?php echo $tnh_active('statistics.php'); ?>><i class="fa-solid fa-chart-simple"></i> Статистика</a>
    <a href="<?php echo $B; ?>hall_of_fame.php"<?php echo $tnh_active('hall_of_fame.php'); ?>><i class="fa-solid fa-trophy"></i> Зал славы</a>
    <?php if ($tnh_is_nt): ?><a href="<?php echo $B; ?>national_squad.php"<?php echo $tnh_active('national_squad.php'); ?>><i class="fa-solid fa-flag-checkered"></i> Сборная</a><?php endif; ?>
    <span class="pmh-ddiv"></span>
    <a href="<?php echo $B; ?>rules.php"<?php echo $tnh_active('rules.php'); ?>><i class="fa-solid fa-book"></i> Правила ТО</a>
    <a href="<?php echo $B; ?>profile.php"<?php echo $tnh_active('profile.php'); ?>><i class="fa-solid fa-user"></i> Личный кабинет</a>
    <?php if ($tnh_admin): ?>
    <span class="pmh-ddiv"></span>
    <a href="<?php echo $B; ?>admin/index.php"><i class="fa-solid fa-user-shield"></i> Админка</a>
    <?php endif; ?>
  </nav>
  <div class="pmh-dfoot">
    <div class="pmh-dprofile"><span class="ava"><i class="fa-solid fa-user"></i></span>
      <span><?php echo $tnh_admin ? 'Администратор' : ($tnh_modadmin ? 'Модератор' : tnh_h($tnh_user ? $tnh_user['username'] : '')); ?></span>
    </div>
    <a class="pmh-dlogout" href="<?php echo $B; ?>logout.php"><i class="fa-solid fa-right-from-bracket"></i> Выйти из аккаунта</a>
  </div>
</aside>

<script>
(function(){
  var PMH_BASE = <?php echo json_encode($B); ?>;
  // ── Бургер-дровер ──
  var burger=document.getElementById('pmhBurger'), drawer=document.getElementById('pmhDrawer'), ov=document.getElementById('pmhOv');
  if(burger&&drawer&&ov){
    function dOpen(){burger.classList.add('open');drawer.classList.add('open');ov.classList.add('open');document.body.style.overflow='hidden';}
    function dClose(){burger.classList.remove('open');drawer.classList.remove('open');ov.classList.remove('open');document.body.style.overflow='';}
    burger.addEventListener('click',function(){drawer.classList.contains('open')?dClose():dOpen();});
    ov.addEventListener('click',dClose);
    var dc=document.getElementById('pmhDrawerClose'); if(dc)dc.addEventListener('click',dClose);
    var dlinks=drawer.querySelectorAll('a'); for(var i=0;i<dlinks.length;i++) dlinks[i].addEventListener('click',dClose);
    document.addEventListener('keydown',function(e){ if(e.key==='Escape'||e.keyCode===27) dClose(); });
  }

  // ── Поповеры (поиск, уведомления) ──
  var POPS=[];
  function closeAll(except){ for(var i=0;i<POPS.length;i++){ if(POPS[i]!==except) POPS[i].hide(); } }
  function panel(btnId, panelId, onOpen){
    var btn=document.getElementById(btnId), pan=document.getElementById(panelId);
    if(!btn||!pan) return null;
    var api={open:false};
    api.show=function(){ closeAll(api); pan.classList.add('open'); api.open=true; if(onOpen)onOpen(); };
    api.hide=function(){ pan.classList.remove('open'); api.open=false; };
    btn.addEventListener('click',function(e){ e.stopPropagation(); api.open?api.hide():api.show(); });
    pan.addEventListener('click',function(e){ e.stopPropagation(); });
    POPS.push(api); return api;
  }
  document.addEventListener('click',function(){ closeAll(null); });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'||e.keyCode===27) closeAll(null); });
  function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

  panel('pmhSearchBtn','pmhSearchPanel',function(){ var i=document.getElementById('pmhQuickSearch'); if(i) i.focus(); });
  var qs=document.getElementById('pmhQuickSearch'), qr=document.getElementById('pmhQsResults'), tmr=null;
  function doSearch(){
    var q=qs.value.replace(/^\s+|\s+$/g,'');
    if(q.length<2){ qr.innerHTML=''; return; }
    fetch(PMH_BASE+'player_search.php?q='+encodeURIComponent(q),{credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(!d || !d.items || !d.items.length){ qr.innerHTML='<div class="pmh-qsempty">Ничего не найдено</div>'; return; }
        var h=''; for(var i=0;i<d.items.length;i++){ var p=d.items[i];
          h+='<a class="pmh-qsitem" href="'+PMH_BASE+'player.php?id='+p.id+'"><span><span class="nm">'+esc(p.name)+'</span><br><span class="meta">'+esc(p.pos||'')+(p.club?(' · '+esc(p.club)):'')+'</span></span></a>';
        }
        qr.innerHTML=h;
      }).catch(function(){ qr.innerHTML=''; });
  }
  if(qs){
    qs.addEventListener('input',function(){ clearTimeout(tmr); tmr=setTimeout(doSearch,220); });
    qs.addEventListener('keydown',function(e){ if(e.key==='Enter'){ var q=qs.value.replace(/^\s+|\s+$/g,''); if(q) window.location=PMH_BASE+'search.php?name='+encodeURIComponent(q); } });
  }

  panel('pmhNotifBtn','pmhNotifPanel',loadNotifs);
  var nl=document.getElementById('pmhNotifList');
  function icFor(t){ var m={buyout:'fa-hand-holding-dollar',bid_on_player:'fa-gavel',outbid:'fa-arrow-trend-down',io_request:'fa-user-clock',match_dispute:'fa-triangle-exclamation',transfer:'fa-right-left',premium:'fa-coins',trophy:'fa-trophy'}; return m[t]||'fa-bell'; }
  function loadNotifs(){
    if(!nl) return;
    nl.innerHTML='<div class="pmh-empty">Загрузка…</div>';
    fetch(PMH_BASE+'notifications_poll.php?h=1',{credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(!d || !d.items || !d.items.length){ nl.innerHTML='<div class="pmh-empty">Уведомлений пока нет</div>'; return; }
        var h=''; for(var i=0;i<d.items.length;i++){ var n=d.items[i];
          var inner='<span class="pmh-nic"><i class="fa-solid '+icFor(n.type)+'"></i></span><span><span class="pmh-nmsg">'+esc(n.message)+'</span><span class="pmh-ntime">'+esc(n.time)+'</span></span>';
          var lk=n.link?(PMH_BASE+esc(n.link)):'';
          if(n.link){ h+='<a class="pmh-nitem'+(n.seen?'':' unseen')+'" href="'+lk+'">'+inner+'</a>'; }
          else { h+='<div class="pmh-nitem'+(n.seen?'':' unseen')+'">'+inner+'</div>'; }
        }
        nl.innerHTML=h;
        var dot=document.getElementById('pmhNotifDot'); if(dot) dot.style.display='none';
      }).catch(function(){ nl.innerHTML='<div class="pmh-empty">Ошибка загрузки</div>'; });
  }
  fetch(PMH_BASE+'notifications_poll.php',{credentials:'same-origin'})
    .then(function(r){ return r.json(); })
    .then(function(d){ if(d && d.items && d.items.length){ var dot=document.getElementById('pmhNotifDot'); if(dot) dot.style.display='block'; } })
    .catch(function(){});
})();
</script>
<?php require_once dirname(__FILE__) . '/notif_popups.php'; ?>
