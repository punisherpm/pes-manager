<?php
// Виджет общего чата. Рендерится как обычная карточка в потоке страницы.
// Backend — chat.php. Polling каждые 3 сек, refresh каждые 30 сек.

if (!isset($_SESSION['user'])) return;

$pm5_chat_is_priv = isset($_SESSION['user']['role'])
    && in_array($_SESSION['user']['role'], array('admin', 'moderator'), true);

// Автообнаружение стикеров в img/stickers/
$pm5_stickers = array();
$pm5_stickers_dir = __DIR__ . '/../img/stickers';
if (is_dir($pm5_stickers_dir)) {
    $files = scandir($pm5_stickers_dir);
    if ($files) {
        foreach ($files as $f) {
            if (preg_match('~^[A-Za-z0-9._\-]+\.(png|jpg|jpeg|gif|webp)$~i', $f)) {
                $pm5_stickers[] = $f;
            }
        }
        natcasesort($pm5_stickers);
        $pm5_stickers = array_values($pm5_stickers);
    }
}
?>
<style>
.pm5c-card{
  background:var(--bg-glass-strong, rgba(16,19,32,0.78));
  border:1px solid var(--border-subtle, rgba(255,255,255,0.06));
  border-left:2px solid var(--accent, #b5ff3b);
  border-radius:var(--radius-lg, 18px);
  backdrop-filter:blur(20px); -webkit-backdrop-filter:blur(20px);
  box-shadow:var(--shadow-card, 0 8px 32px rgba(0,0,0,0.4));
  display:flex;flex-direction:column;
  font-family:var(--font-display, 'Outfit', system-ui, sans-serif);
  margin-bottom:16px;
  position:relative; /* anchor для picker */
}
.pm5c-head{
  display:flex;align-items:center;gap:8px;flex-wrap:wrap;
  padding:12px 16px 10px;
  border-bottom:1px solid rgba(255,255,255,0.05);
  cursor:pointer;user-select:none;
}
.pm5c-label{
  font-size:9px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;
  color:var(--accent, #b5ff3b);opacity:0.85;
}
.pm5c-online{
  margin-left:auto;font-size:11px;color:var(--text-muted, #8b90a0);
  font-family:var(--font-mono, monospace);letter-spacing:0.02em;
}
.pm5c-action{
  background:none;border:1px solid rgba(255,255,255,0.08);
  color:var(--text-muted, #8b90a0);cursor:pointer;
  padding:3px 8px;border-radius:6px;font-size:10px;letter-spacing:0.04em;
  transition:all .2s;
}
.pm5c-action:hover{color:var(--accent, #b5ff3b);border-color:rgba(181,255,59,0.3);}
.pm5c-chevron{
  margin-left:6px;color:var(--text-muted, #8b90a0);font-size:10px;
  transition:transform .3s var(--ease-out, ease);
}
.pm5c-card.is-collapsed .pm5c-chevron{transform:rotate(-90deg);}
.pm5c-card.is-collapsed .pm5c-head{padding-bottom:12px;border-bottom-color:transparent;}
.pm5c-card.is-collapsed .pm5c-body,
.pm5c-card.is-collapsed .pm5c-input,
.pm5c-card.is-collapsed .pm5c-replying,
.pm5c-card.is-collapsed .pm5c-counter{display:none !important;}

.pm5c-body{
  max-height:300px;overflow-y:auto;
  padding:10px 14px;
  display:flex;flex-direction:column;gap:10px;
}
.pm5c-body::-webkit-scrollbar{width:6px;}
.pm5c-body::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.08);border-radius:3px;}
.pm5c-empty{color:var(--text-muted, #8b90a0);font-size:12px;text-align:center;padding:14px 0;}

.pm5c-msg{
  font-size:12.5px;line-height:1.45;color:var(--text-main, #f5f7ff);
  position:relative;
}
.pm5c-msg-head{
  display:flex;align-items:baseline;gap:6px;
  font-size:11px;margin-bottom:2px;
}
.pm5c-msg-author{font-weight:600;color:var(--accent, #b5ff3b);}
.pm5c-msg.is-mine .pm5c-msg-author{color:#7cb6ff;}
.pm5c-msg-time{color:var(--text-muted, #8b90a0);font-family:var(--font-mono, monospace);font-size:10px;}
.pm5c-msg-edited{color:var(--text-muted, #8b90a0);font-size:10px;font-style:italic;}
.pm5c-msg-body{word-wrap:break-word;white-space:pre-wrap;}
.pm5c-msg-body a{color:var(--accent, #b5ff3b);text-decoration:underline;text-underline-offset:2px;word-break:break-all;}
.pm5c-msg-body a:hover{opacity:.8;}
.pm5c-msg-actions{position:absolute;right:0;top:0;display:none;gap:4px;}
.pm5c-msg:hover .pm5c-msg-actions{display:flex;}
.pm5c-msg-actions button{
  background:rgba(10,13,22,0.8);border:1px solid rgba(255,255,255,0.08);
  color:var(--text-muted, #8b90a0);cursor:pointer;
  width:22px;height:22px;border-radius:6px;font-size:11px;
  display:grid;place-items:center;transition:all .15s;
}
.pm5c-msg-actions button:hover{color:var(--text-main, #fff);border-color:rgba(255,255,255,0.2);}
.pm5c-msg-actions .pm5c-del:hover{color:#ff5c5c;border-color:rgba(255,92,92,0.3);}

.pm5c-msg-sticker{
  display:block;max-width:160px;max-height:160px;
  border-radius:10px;
}
.pm5c-msg.is-bigemoji .pm5c-msg-body{font-size:32px;line-height:1.1;}

.pm5c-msg-quote{
  display:block;font-size:11px;line-height:1.4;
  padding:4px 8px;margin-bottom:4px;
  border-left:2px solid var(--accent, #b5ff3b);
  background:rgba(255,255,255,0.03);
  border-radius:0 6px 6px 0;color:var(--text-muted, #8b90a0);
  cursor:pointer;
}
.pm5c-msg-quote:hover{background:rgba(181,255,59,0.06);}
.pm5c-msg-quote b{color:var(--accent, #b5ff3b);font-weight:600;}
.pm5c-msg-quote .qtxt{display:block;color:var(--text-main, #f5f7ff);opacity:0.8;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px;}

.pm5c-replying{
  display:none;align-items:center;gap:8px;
  padding:8px 14px;font-size:12px;color:var(--text-muted, #8b90a0);
  border-top:1px solid rgba(181,255,59,0.2);
  border-left:3px solid var(--accent, #b5ff3b);
  background:rgba(181,255,59,0.06);
  animation:pm5cReplyIn .18s ease-out;
}
@keyframes pm5cReplyIn{from{opacity:0;transform:translateY(-4px);}to{opacity:1;transform:translateY(0);}}
.pm5c-replying.is-on{display:flex;}
.pm5c-replying b{color:var(--accent, #b5ff3b);font-weight:600;}
.pm5c-replying-text{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
  color:var(--text-main, #f5f7ff);opacity:0.7;}
.pm5c-replying-cancel{
  background:none;border:none;color:var(--text-muted, #8b90a0);cursor:pointer;
  font-size:14px;line-height:1;padding:2px 6px;border-radius:4px;
}
.pm5c-replying-cancel:hover{color:#ff5c5c;background:rgba(255,92,92,0.08);}

.pm5c-input{
  border-top:1px solid rgba(255,255,255,0.05);
  padding:10px 14px;display:flex;gap:6px;background:rgba(0,0,0,0.18);
  position:relative;
}
.pm5c-emoji-btn{
  background:none;border:1px solid rgba(255,255,255,0.08);
  color:var(--text-muted, #8b90a0);cursor:pointer;
  border-radius:8px;width:36px;height:36px;
  font-size:18px;line-height:1;padding:0;
  align-self:flex-end;
  display:inline-flex;align-items:center;justify-content:center;
  transition:all .2s;
}
.pm5c-emoji-btn:hover{color:var(--accent, #b5ff3b);border-color:rgba(181,255,59,0.3);}
.pm5c-emoji-btn.is-active{background:rgba(181,255,59,0.1);color:var(--accent, #b5ff3b);border-color:rgba(181,255,59,0.3);}

.pm5c-picker{
  position:absolute;bottom:calc(100% + 6px);left:14px;right:14px;
  background:rgba(10,13,22,0.97);
  border:1px solid rgba(255,255,255,0.1);
  border-radius:10px;
  box-shadow:0 12px 40px rgba(0,0,0,0.6);
  display:none;flex-direction:column;
  height:320px;
  z-index:1000;overflow:hidden;
  backdrop-filter:blur(20px); -webkit-backdrop-filter:blur(20px);
}
.pm5c-picker.is-open{display:flex;}
.pm5c-picker-tabs{
  display:flex;border-bottom:1px solid rgba(255,255,255,0.06);
  flex-shrink:0;
}
.pm5c-picker-tab{
  flex:1;background:none;border:none;cursor:pointer;
  padding:7px 4px;font-size:11px;color:var(--text-muted, #8b90a0);
  border-bottom:2px solid transparent;font-family:inherit;
  text-transform:uppercase;letter-spacing:0.04em;
  transition:all .15s;
}
.pm5c-picker-tab:hover{color:var(--text-main, #fff);}
.pm5c-picker-tab.is-active{
  color:var(--accent, #b5ff3b);border-bottom-color:var(--accent, #b5ff3b);
}
.pm5c-picker-grid{
  flex:1;overflow-y:auto;padding:8px;
  display:grid;grid-template-columns:repeat(8, 1fr);gap:2px;
}
.pm5c-picker-grid.is-stickers{grid-template-columns:repeat(4, 1fr);gap:4px;}
.pm5c-picker-grid::-webkit-scrollbar{width:6px;}
.pm5c-picker-grid::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.08);border-radius:3px;}
.pm5c-emoji-item{
  background:none;border:none;cursor:pointer;
  font-size:20px;padding:4px;border-radius:6px;
  display:grid;place-items:center;
  transition:background .12s;
}
.pm5c-emoji-item:hover{background:rgba(181,255,59,0.12);}
.pm5c-sticker-item{
  background:none;border:1px solid rgba(255,255,255,0.04);cursor:pointer;
  padding:4px;border-radius:8px;
  display:grid;place-items:center;
  aspect-ratio:1/1;
  transition:all .15s;
}
.pm5c-sticker-item:hover{background:rgba(181,255,59,0.08);border-color:rgba(181,255,59,0.2);}
.pm5c-sticker-item img{width:100%;height:100%;object-fit:contain;}
.pm5c-picker-empty{
  padding:20px;text-align:center;color:var(--text-muted, #8b90a0);font-size:12px;
}

.pm5c-input textarea{
  flex:1;min-height:34px;max-height:100px;
  background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.08);
  border-radius:8px;padding:7px 10px;
  color:var(--text-main, #f5f7ff);font-family:inherit;font-size:12.5px;
  resize:none;outline:none;transition:border-color .2s;
}
.pm5c-input textarea:focus{border-color:rgba(181,255,59,0.4);}
#pm5cSend{
  background:var(--accent, #b5ff3b);color:#05060a;border:none;
  border-radius:8px;padding:0 14px;cursor:pointer;
  font-weight:700;font-size:14px;letter-spacing:0.04em;
}
#pm5cSend:disabled{opacity:0.4;cursor:not-allowed;}
.pm5c-counter{font-size:9px;color:var(--text-muted, #8b90a0);padding:0 14px 8px;text-align:right;background:rgba(0,0,0,0.18);}
</style>

<section class="pm5c-card" id="pm5Chat">
  <div class="pm5c-head" id="pm5cHead">
    <span class="pm5c-label">чат</span>
    <span class="pm5c-online" id="pm5cCount">0 сообщ.</span>
    <?php if ($pm5_chat_is_priv): ?>
      <button class="pm5c-action" id="pm5cClear" title="Очистить весь чат">очистить</button>
    <?php endif; ?>
    <i class="pm5c-chevron">▾</i>
  </div>
  <div class="pm5c-body" id="pm5cBody">
    <div class="pm5c-empty">Загрузка…</div>
  </div>
  <div class="pm5c-replying" id="pm5cReplying">
    <span>↩ ответ <b id="pm5cReplyAuthor"></b>:</span>
    <span class="pm5c-replying-text" id="pm5cReplyText"></span>
    <button type="button" class="pm5c-replying-cancel" id="pm5cReplyCancel" title="Отменить ответ">×</button>
  </div>
  <div class="pm5c-input">
    <div class="pm5c-picker" id="pm5cPicker">
      <div class="pm5c-picker-tabs">
        <button type="button" class="pm5c-picker-tab is-active" data-tab="smileys" title="Смайлы">😊</button>
        <button type="button" class="pm5c-picker-tab" data-tab="gestures" title="Жесты">👍</button>
        <button type="button" class="pm5c-picker-tab" data-tab="hearts" title="Сердечки">❤️</button>
        <button type="button" class="pm5c-picker-tab" data-tab="sports" title="Спорт">⚽</button>
        <button type="button" class="pm5c-picker-tab" data-tab="objects" title="Прочее">🔥</button>
        <button type="button" class="pm5c-picker-tab" data-tab="stickers" title="Стикеры">🎴</button>
      </div>
      <div class="pm5c-picker-grid" id="pm5cPickerGrid"></div>
    </div>
    <button type="button" class="pm5c-emoji-btn" id="pm5cEmojiBtn" title="Эмодзи и стикеры">😊</button>
    <textarea id="pm5cInput" maxlength="500" rows="1" placeholder="Сообщение… (Enter — отправить, Shift+Enter — перенос)"></textarea>
    <button id="pm5cSend" title="Отправить">↵</button>
  </div>
  <div class="pm5c-counter"><span id="pm5cLen">0</span>/500</div>
</section>

<script>
(function(){
  var me = { user_id: <?php echo intval($_SESSION['user']['id']); ?>, is_priv: <?php echo $pm5_chat_is_priv ? 'true' : 'false'; ?> };
  var STICKERS = <?php echo json_encode($pm5_stickers); ?>;
  var EMOJI = {
    smileys: ['😀','😃','😄','😁','😆','😅','😂','🤣','😊','😇','🙂','😉','😌','😍','🥰','😘','😋','😛','😜','🤪','😎','🤩','🥳','🤔','🤨','😐','😶','🙄','😏','😒','😞','😔','😟','🙁','😣','😖','😫','😩','🥺','😢','😭','😤','😠','😡','🤬','🤯','😳','😱','😨','😰','😥','😓','🤗','🤭','🤫','🤥','😴','🤤','🤒','🤕','🤧','🥶','🥵'],
    gestures: ['👍','👎','👌','✌️','🤞','🤟','🤘','🤙','👈','👉','👆','👇','☝️','✋','🤚','🖐️','🖖','👋','🤝','🙌','👏','🤲','🙏','✊','👊','🤛','🤜','💪','🦵','🦶','👂','👀','👁️','👃','🧠'],
    hearts: ['❤️','🧡','💛','💚','💙','💜','🖤','🤍','🤎','💔','❤️‍🔥','💕','💞','💓','💗','💖','💘','💝','💟','💌'],
    sports: ['⚽','🏆','🥇','🥈','🥉','🏅','🎯','🎮','🎲','🏟️','⚾','🏀','🏈','🎾','🏐','🏉','🎱','🥅','🏒','🏓','⛳','🎽','🏃','🤾','🤸','🤺'],
    objects: ['🔥','💯','✨','🎉','🎊','🎁','🚀','⭐','⚡','💥','💀','🤡','👻','🎵','🎶','☕','🍕','🍺','🍻','🍾','💰','💸','💎','📈','📉','⚠️','✅','❌','❗','❓','🚨','🎬','📸','🔔','🔕','🤖','👽','💩','🍀','🌈']
  };
  var chat = document.getElementById('pm5Chat');
  var head = document.getElementById('pm5cHead');
  var body = document.getElementById('pm5cBody');
  var input = document.getElementById('pm5cInput');
  var send = document.getElementById('pm5cSend');
  var len = document.getElementById('pm5cLen');
  var count = document.getElementById('pm5cCount');
  var btnClear = document.getElementById('pm5cClear');
  var btnEmoji = document.getElementById('pm5cEmojiBtn');
  var picker = document.getElementById('pm5cPicker');
  var pickerGrid = document.getElementById('pm5cPickerGrid');
  var replyBar = document.getElementById('pm5cReplying');
  var replyAuthor = document.getElementById('pm5cReplyAuthor');
  var replyText = document.getElementById('pm5cReplyText');
  var replyCancel = document.getElementById('pm5cReplyCancel');
  var replyToId = 0;
  var lastId = 0;
  var msgsById = {};
  var pollTimer = null;

  // collapsed state
  try {
    if (localStorage.getItem('pm5_chat_collapsed') === '1') chat.classList.add('is-collapsed');
  } catch(e) {}

  head.addEventListener('click', function(e){
    if (e.target.tagName === 'BUTTON') return; // не сворачивать при клике по кнопке "очистить"
    chat.classList.toggle('is-collapsed');
    try { localStorage.setItem('pm5_chat_collapsed', chat.classList.contains('is-collapsed') ? '1' : '0'); } catch(e) {}
  });

  function esc(s){ return String(s).replace(/[&<>"']/g, function(c){
    return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
  }); }
  // Безопасная подсветка ссылок: строим текстовые узлы + <a> вручную,
  // никакого innerHTML с пользовательским вводом. Схема ограничена http/https.
  function linkify(el, text){
    el.textContent = '';
    var re = /((?:https?:\/\/|www\.)[^\s<]+)/gi;
    var lastIndex = 0, m;
    while ((m = re.exec(text)) !== null){
      var matched = m[0];
      var trail = '';
      var tm = matched.match(/[.,;:!?)\]}'"»]+$/);
      var raw = matched;
      if (tm){ trail = tm[0]; raw = matched.slice(0, matched.length - trail.length); }
      if (m.index > lastIndex) el.appendChild(document.createTextNode(text.slice(lastIndex, m.index)));
      if (raw){
        var a = document.createElement('a');
        a.href = /^www\./i.test(raw) ? 'https://' + raw : raw;
        a.target = '_blank';
        a.rel = 'noopener noreferrer nofollow';
        a.textContent = raw;
        el.appendChild(a);
      }
      if (trail) el.appendChild(document.createTextNode(trail));
      lastIndex = m.index + matched.length;
    }
    if (lastIndex < text.length) el.appendChild(document.createTextNode(text.slice(lastIndex)));
  }
  function fmtTime(s){
    if (!s) return '';
    var d = new Date(s.replace(' ','T'));
    if (isNaN(d)) return s;
    var hh = String(d.getHours()).padStart(2,'0');
    var mm = String(d.getMinutes()).padStart(2,'0');
    var now = new Date();
    var sameDay = d.toDateString() === now.toDateString();
    if (sameDay) return hh+':'+mm;
    var dd = String(d.getDate()).padStart(2,'0');
    var mo = String(d.getMonth()+1).padStart(2,'0');
    return dd+'.'+mo+' '+hh+':'+mm;
  }

  // Эмодзи-only сообщение, короткое — рендерим крупно
  function isBigEmoji(s){
    if (!s || s.length > 12) return false;
    // Удаляем emoji, variation selectors, ZWJ, space — если ничего не осталось, это «только эмодзи»
    var cleaned = s.replace(/[‍️⃣\s]/g, '')
                   .replace(/[\u{1F000}-\u{1FFFF}\u{2600}-\u{27BF}\u{2300}-\u{23FF}\u{2B00}-\u{2BFF}\u{1F100}-\u{1F1FF}]/gu, '');
    return cleaned.length === 0;
  }

  function renderMsg(m){
    var isMine = parseInt(m.user_id,10) === me.user_id;
    var canEdit = isMine || me.is_priv;
    var author = m.username || ('user#'+m.user_id);
    var div = document.createElement('div');
    div.className = 'pm5c-msg' + (isMine ? ' is-mine' : '');

    // Определяем тип контента
    var body = String(m.body || '');
    var stickerMatch = body.match(/^:sticker:([A-Za-z0-9._\-]+\.(?:png|jpg|jpeg|gif|webp))$/i);
    var bigEmoji = !stickerMatch && isBigEmoji(body);
    if (bigEmoji) div.classList.add('is-bigemoji');

    div.dataset.id = m.id;
    var quoteHtml = '';
    if (m.reply_to_id && m.reply_body != null) {
      var qAuthor = esc(m.reply_username || 'user');
      var qBody = String(m.reply_body);
      var qSticker = qBody.match(/^:sticker:([A-Za-z0-9._\-]+\.(?:png|jpg|jpeg|gif|webp))$/i);
      var qShort = qSticker ? '🎴 стикер' : qBody.replace(/\s+/g,' ').slice(0,80);
      quoteHtml = '<div class="pm5c-msg-quote" data-target="'+esc(m.reply_to_id)+'">'+
        '↩ <b>'+qAuthor+'</b><span class="qtxt">'+esc(qShort)+'</span>'+
      '</div>';
    }

    div.innerHTML =
      '<div class="pm5c-msg-head">'+
        '<span class="pm5c-msg-author">'+esc(author)+'</span>'+
        '<span class="pm5c-msg-time">'+fmtTime(m.created_at)+'</span>'+
        (m.edited_at ? '<span class="pm5c-msg-edited">(ред.)</span>' : '')+
      '</div>'+
      quoteHtml +
      '<div class="pm5c-msg-body"></div>'+
      '<div class="pm5c-msg-actions">'+
        '<button class="pm5c-reply" title="Ответить">↩</button>'+
        (canEdit && !stickerMatch ? '<button class="pm5c-edit" title="Редактировать">✎</button>' : '')+
        (canEdit ? '<button class="pm5c-del" title="Удалить">×</button>' : '')+
      '</div>';

    var bodyEl = div.querySelector('.pm5c-msg-body');
    if (stickerMatch) {
      var img = document.createElement('img');
      img.className = 'pm5c-msg-sticker';
      img.src = 'img/stickers/' + stickerMatch[1];
      img.alt = 'sticker';
      bodyEl.appendChild(img);
    } else {
      linkify(bodyEl, body);
    }

    div.querySelector('.pm5c-reply').addEventListener('click', function(){ startReply(m); });
    if (canEdit) {
      var editBtn = div.querySelector('.pm5c-edit');
      if (editBtn) editBtn.addEventListener('click', function(){ startEdit(m.id); });
      var delBtn = div.querySelector('.pm5c-del');
      if (delBtn) delBtn.addEventListener('click', function(){ doDelete(m.id); });
    }
    // клик по цитате — скролл к оригиналу
    var qEl = div.querySelector('.pm5c-msg-quote');
    if (qEl) qEl.addEventListener('click', function(){
      var t = body && body.parentNode || null;
      var target = document.querySelector('.pm5c-msg[data-id="'+m.reply_to_id+'"]');
      if (target) {
        target.scrollIntoView({block:'center', behavior:'smooth'});
        target.style.background = 'rgba(181,255,59,0.08)';
        setTimeout(function(){ target.style.background = ''; }, 1200);
      }
    });
    return div;
  }

  function startReply(m){
    replyToId = parseInt(m.id, 10);
    replyAuthor.textContent = (m.username || ('user#'+m.user_id));
    var preview = m.body;
    if (/^:sticker:/.test(preview)) preview = '🎴 стикер';
    replyText.textContent = preview.replace(/\s+/g,' ').slice(0, 120);
    replyBar.classList.add('is-on');
    input.focus();
  }
  function cancelReply(){
    replyToId = 0;
    replyBar.classList.remove('is-on');
  }
  replyCancel.addEventListener('click', cancelReply);

  // Picker
  var pickerOpen = false;
  function setPickerTab(tab){
    pickerGrid.innerHTML = '';
    pickerGrid.classList.toggle('is-stickers', tab === 'stickers');
    if (tab === 'stickers') {
      if (!STICKERS || !STICKERS.length) {
        pickerGrid.innerHTML = '<div class="pm5c-picker-empty">Стикеры ещё не загружены.<br>Положи PNG в <code>img/stickers/</code></div>';
        return;
      }
      STICKERS.forEach(function(fname){
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'pm5c-sticker-item';
        b.title = fname;
        var im = document.createElement('img');
        im.src = 'img/stickers/' + fname; im.alt = fname;
        b.appendChild(im);
        b.addEventListener('click', function(){ sendSticker(fname); });
        pickerGrid.appendChild(b);
      });
    } else {
      var list = EMOJI[tab] || [];
      list.forEach(function(em){
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'pm5c-emoji-item';
        b.textContent = em;
        b.addEventListener('click', function(){ insertAtCursor(em); });
        pickerGrid.appendChild(b);
      });
    }
  }
  function insertAtCursor(text){
    var s = input.selectionStart, e = input.selectionEnd;
    var v = input.value;
    input.value = v.substring(0, s) + text + v.substring(e);
    var pos = s + text.length;
    input.setSelectionRange(pos, pos);
    input.focus();
    input.dispatchEvent(new Event('input'));
  }
  function togglePicker(){
    pickerOpen = !pickerOpen;
    picker.classList.toggle('is-open', pickerOpen);
    btnEmoji.classList.toggle('is-active', pickerOpen);
    if (pickerOpen) {
      var active = picker.querySelector('.pm5c-picker-tab.is-active');
      setPickerTab(active ? active.dataset.tab : 'smileys');
    }
  }
  btnEmoji.addEventListener('click', togglePicker);
  picker.querySelectorAll('.pm5c-picker-tab').forEach(function(t){
    t.addEventListener('click', function(){
      picker.querySelectorAll('.pm5c-picker-tab').forEach(function(x){ x.classList.remove('is-active'); });
      t.classList.add('is-active');
      setPickerTab(t.dataset.tab);
    });
  });
  // Клик вне пикера — закрыть
  document.addEventListener('click', function(e){
    if (!pickerOpen) return;
    if (e.target === btnEmoji || picker.contains(e.target)) return;
    pickerOpen = false;
    picker.classList.remove('is-open');
    btnEmoji.classList.remove('is-active');
  });

  function sendSticker(fname){
    var fd = new FormData();
    fd.append('body', ':sticker:' + fname);
    if (replyToId > 0) fd.append('reply_to_id', replyToId);
    fetch('chat.php?action=post', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (j && j.ok) {
          cancelReply();
          fetchMessages();
          pickerOpen = false;
          picker.classList.remove('is-open');
          btnEmoji.classList.remove('is-active');
        } else {
          alert('Не удалось отправить стикер: ' + (j && j.error ? j.error : 'unknown'));
        }
      });
  }

  function applyMessages(list){
    if (!list || !list.length) return;
    var nearBottom = body.scrollHeight - body.scrollTop - body.clientHeight < 60;
    list.forEach(function(m){
      msgsById[m.id] = m;
      if (m.id > lastId) lastId = m.id;
      var existing = body.querySelector('.pm5c-msg[data-id="'+m.id+'"]');
      var node = renderMsg(m);
      if (existing) existing.replaceWith(node);
      else body.appendChild(node);
    });
    var empty = body.querySelector('.pm5c-empty');
    if (empty) empty.remove();
    if (nearBottom) body.scrollTop = body.scrollHeight;
    count.textContent = body.querySelectorAll('.pm5c-msg').length + ' сообщ.';
  }

  function fetchMessages(){
    fetch('chat.php?action=fetch&since='+lastId, { credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ if (j && j.ok) applyMessages(j.messages || []); })
      .catch(function(){});
  }

  function fullRefresh(){
    fetch('chat.php?action=fetch&since=0', { credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok) return;
        body.innerHTML = '';
        lastId = 0;
        msgsById = {};
        if (!j.messages || !j.messages.length) {
          body.innerHTML = '<div class="pm5c-empty">Сообщений ещё нет.</div>';
          count.textContent = '0 сообщ.';
        } else {
          applyMessages(j.messages);
          body.scrollTop = body.scrollHeight;
        }
      })
      .catch(function(){});
  }

  var refreshCounter = 0;
  function poll(){
    refreshCounter++;
    if (refreshCounter >= 10) { refreshCounter = 0; fullRefresh(); }
    else fetchMessages();
  }

  input.addEventListener('input', function(){
    len.textContent = input.value.length;
    send.disabled = input.value.trim().length < 1;
    input.style.height = 'auto';
    input.style.height = Math.min(100, input.scrollHeight) + 'px';
  });
  input.addEventListener('keydown', function(e){
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); doSend(); }
    else if (e.key === 'Escape' && replyToId > 0) { e.preventDefault(); cancelReply(); }
  });
  send.disabled = true;

  function doSend(){
    var text = input.value.trim();
    if (text.length < 1) return;
    send.disabled = true;
    var fd = new FormData();
    fd.append('body', text);
    if (replyToId > 0) fd.append('reply_to_id', replyToId);
    fetch('chat.php?action=post', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (j && j.ok) {
          input.value = '';
          input.style.height = 'auto';
          len.textContent = '0';
          cancelReply();
          fetchMessages();
        } else {
          alert('Не удалось отправить: ' + (j && j.error ? j.error : 'unknown'));
          send.disabled = false;
        }
      })
      .catch(function(){ send.disabled = false; });
  }
  send.addEventListener('click', doSend);

  function startEdit(id){
    var m = msgsById[id]; if (!m) return;
    var newText = prompt('Редактировать сообщение:', m.body);
    if (newText === null) return;
    newText = newText.trim();
    if (newText.length < 1) { alert('Минимум 1 символ.'); return; }
    if (newText.length > 500) { alert('Максимум 500 символов.'); return; }
    var fd = new FormData();
    fd.append('id', id); fd.append('body', newText);
    fetch('chat.php?action=edit', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ if (j && j.ok) fullRefresh(); else alert('Ошибка: ' + (j && j.error ? j.error : 'unknown')); });
  }
  function doDelete(id){
    if (!confirm('Удалить сообщение?')) return;
    var fd = new FormData();
    fd.append('id', id);
    fetch('chat.php?action=delete', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ if (j && j.ok) fullRefresh(); else alert('Ошибка: ' + (j && j.error ? j.error : 'unknown')); });
  }

  if (btnClear) {
    btnClear.addEventListener('click', function(e){
      e.stopPropagation();
      if (!confirm('Очистить ВЕСЬ чат? Действие необратимо.')) return;
      fetch('chat.php?action=clear', { method: 'POST', credentials: 'same-origin' })
        .then(function(r){ return r.json(); })
        .then(function(j){ if (j && j.ok) fullRefresh(); });
    });
  }

  fullRefresh();
  pollTimer = setInterval(poll, 3000);
  document.addEventListener('visibilitychange', function(){
    if (document.hidden) { if (pollTimer) clearInterval(pollTimer); pollTimer = null; }
    else if (!pollTimer) { fullRefresh(); pollTimer = setInterval(poll, 3000); }
  });
})();
</script>
