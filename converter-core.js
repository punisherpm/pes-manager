(function(){
  'use strict';

function normalizeLatin(str) {
  return str.normalize("NFD").replace(/[\u0300-\u036f]/g, '');
}
 // filled after successful conversion

function clip99(val) {
  return Math.max(1, Math.min(99, Math.round(val)));
}
function extractShirtNameFromName(name) {
  if (!name || typeof name !== "string") return "—";
  let clean = name.replace(/[.']/g, '').trim();
  let parts = clean.split(/\s+/);
  let last = parts[parts.length - 1];
  last = normalizeLatin(last);
  let letters = [];
  last.split('').forEach(ch => {
    if (ch.match(/\p{L}/u)) {
      letters.push(ch.toUpperCase());
    } else if (ch === '-') {
      letters.push('-');
    }
  });
  return letters.join(' ');
}

function extractSpecialities(html) {
  var doc = document.createElement('div');
  doc.innerHTML = html;
  var spec = [];
  var h5s = doc.querySelectorAll('h5');
  h5s.forEach(function(h5){
    if((h5.textContent||"").trim().toLowerCase()==="player specialities") {
      let col = h5.parentElement;
      let links = col.querySelectorAll('a');
      links.forEach(function(a){
        let txt = a.textContent.replace(/^#/, '').trim();
        if(txt && spec.indexOf(txt)===-1) spec.push(txt);
      });
    }
  });
  return spec;
}
function nationalityToAdjective(country) {
  const dict = {"Italy":"Italian","Spain":"Spanish","Argentina":"Argentinian","France":"French","Germany":"German","England":"English","Brazil":"Brazilian","Portugal":"Portuguese","Belgium":"Belgian","Netherlands":"Dutch","Uruguay":"Uruguayan","Croatia":"Croatian","Russia":"Russian","Serbia":"Serbian","Turkey":"Turkish","Denmark":"Danish","Switzerland":"Swiss","Poland":"Polish"};
  return dict[country]||country;
}
function spacedName(str) {return str.split('').join(' ').toUpperCase();}
function extractName(html) {var doc=document.createElement('div');doc.innerHTML=html;var h1=doc.querySelector('h1.ellipsis');return h1?h1.textContent.trim():"—";}
function extractJsonLd(html){var doc=document.createElement('div');doc.innerHTML=html;var script=doc.querySelector('script[type="application/ld+json"]');if(!script)return{};try{var json=JSON.parse(script.textContent);return json;}catch(e){return {};}}
function extractShirtName(jsonLd){return jsonLd.familyName?spacedName(jsonLd.familyName):"—";}
function extractFoot(html){var doc=document.createElement('div');doc.innerHTML=html;var ps=doc.querySelectorAll('p');for(var i=0;i<ps.length;i++){var label=ps[i].querySelector('label');if(label&&label.textContent.trim().toLowerCase()==="preferred foot"){var txt=ps[i].textContent.replace(label.textContent,'').trim();if(txt.toLowerCase().startsWith("left"))return"L";if(txt.toLowerCase().startsWith("right"))return"R";return txt;}}return"—";}
function calculateAgeFromBirthDate(birthDateStr) {
  if (!birthDateStr) return "—";

  let birthDate = new Date(birthDateStr);
  if (isNaN(birthDate)) return "—";

  let today = new Date();

  let age = today.getFullYear() - birthDate.getFullYear();

  let monthDiff = today.getMonth() - birthDate.getMonth();
  let dayDiff = today.getDate() - birthDate.getDate();

  // если день рождения в этом году ещё не наступил — минус 1
  if (monthDiff < 0 || (monthDiff === 0 && dayDiff < 0)) {
age--;
  }

  return age;
}
function extractSkills(html) {
  var attributes = [
    "crossing","finishing","heading accuracy","short passing","volleys","dribbling","curve","fk accuracy",
    "long passing","ball control","acceleration","sprint speed","agility","reactions","balance",
    "shot power","jumping","stamina","strength","long shots","aggression","interceptions",
    "attack position","vision","penalties","composure","defensive awareness","standing tackle",
    "sliding tackle","gk diving","gk handling","gk kicking","gk positioning","gk reflexes"
  ];
  var res = {};
  var doc = document.createElement('div');
  doc.innerHTML = html;
  var ps = doc.querySelectorAll('p');
  ps.forEach(function(p) {
    let spans = p.querySelectorAll('span');
    let em = spans.length > 0 ? spans[0].querySelector('em') : null;
    let val = em && em.textContent.match(/^\d+$/) ? parseInt(em.textContent, 10) : null;
    let nameSpan = null;
    for (let s of spans) {
      if (s.hasAttribute('data-tippy-right-start')) {
        nameSpan = s;
        break;
      }
    }
    let name = nameSpan ? nameSpan.textContent.trim().toLowerCase() : '';
    if (val !== null && attributes.includes(name)) {
      res[name] = val;
    }
  });
  attributes.forEach(a => { if (!(a in res)) res[a] = null; });
  return res;
}
function extractStars(html, label){var doc=document.createElement('div');doc.innerHTML=html;var ps=doc.querySelectorAll('p');for(let p of ps){let lbl=p.querySelector('label');if(lbl&&lbl.textContent.trim().toLowerCase()===label.toLowerCase()){let m=p.textContent.match(/(\d+)/);if(m)return parseInt(m[1],10);}}return"—";}
function extractPlaystyles(html){
  var re = /<div[^>]*class=["']col["'][^>]*>\s*<h5>PlayStyles<\/h5>([\s\S]*?)<\/div>/i;
  var m = re.exec(html); var block = m?m[1]:"";
  var res = []; var reStyle = /<span[^>]*data-tippy-right-start[^>]*>([\s\S]*?)<\/span>/gi; var styleMatch;
  while((styleMatch=reStyle.exec(block))!==null){var styleText=styleMatch[1].replace(/<br\s*\/?>/gi,' ').replace(/<[^>]*>/g,'').trim();styleText=styleText.replace(/[^A-Za-z\+\-\s]/g,' ').replace(/\s+/g,' ').trim();if(styleText)res.push(styleText);}
  return res;
}
function extractPositions(html) {
  var doc = document.createElement("div");
  doc.innerHTML = html;

  var bestPos = null;
  var positions = [];

  // Primary: div.profile > span.pos (list after nationality flags)
  var profile = doc.querySelector("div.profile");
  if (profile) {
    profile.querySelectorAll("span.pos").forEach(function (span) {
      var pos = span.textContent.trim();
      if (pos && positions.indexOf(pos) === -1) positions.push(pos);
    });
  }

  // Fallback: <p><label>Best position</label> <span class="pos">...</span></p>
  if (!positions.length) {
    var ps = doc.querySelectorAll("p");
    ps.forEach(function (p) {
      var label = p.querySelector("label");
      if (!label) return;
      var labelText = label.textContent.trim().toLowerCase();
      if (labelText === "best position" || labelText === "position") {
        var span = p.querySelector("span.pos");
        if (span) {
          var pos = span.textContent.trim();
          if (pos && positions.indexOf(pos) === -1) {
            positions.push(pos);
            if (labelText === "best position") bestPos = pos;
          }
        }
      }
    });
  }

  if (!positions.length) return [];

  // Best position gets *, fallback to first
  var firstPos = bestPos || positions[0];
  var posList = positions.map(function (pos) {
    return (pos === firstPos) ? pos + "*" : pos;
  });

  return posList;
}
function convertPosition(pos){
  const map={"GK":"GK","CB":"CBT","LCB":"CBT","RCB":"CBT","RB":"SB","LB":"SB","RWB":"WB","LWB":"WB","CDM":"DMF","LDM":"DMF","RDM":"DMF","CM":"CMF","LCM":"CMF","RCM":"CMF","RM":"SMF","LM":"SMF","CAM":"AMF","LAM":"AMF","RAM":"AMF","RW":"WF","LW":"WF","ST":"CF","RS":"CF","LS":"CF","CF":"CF","LF":"CF","RF":"CF"};
  const skip={"SUB":1,"RES":1};
  let cleanPos=pos.replace(/\*$/,"");
  if(skip[cleanPos]) return null;
  let converted=map[cleanPos]||cleanPos;
  return pos.endsWith("*")?(converted+"*"):converted;
}
function dedupePositions(positions){
  let uniquePositions=[];let baseSet=new Set();positions.forEach(function(pos){let base=pos.replace(/\*$/,"");if(!baseSet.has(base)){uniquePositions.push(pos);baseSet.add(base);}else{let idx=uniquePositions.findIndex(p=>p.replace(/\*$/,"")===base);if(pos.endsWith("*")&&idx!==-1&&!uniquePositions[idx].endsWith("*")){uniquePositions[idx]=pos;}}});return uniquePositions;
}
function calcSide(originalPositions){
  const right=["RB","RWB","RM","RW","RAM","RS"];const left=["LB","LWB","LM","LW","LAM","LS"];const center=["GK","CB","CDM","CM","CAM","ST","CF","RES"];
  const posSet=new Set(originalPositions.map(pos=>pos.replace(/\*$/,"")));
  const hasRight=right.some(p=>posSet.has(p));const hasLeft=left.some(p=>posSet.has(p));const hasCenter=center.some(p=>posSet.has(p));
  if(!hasRight&&!hasLeft)return"B";if(hasRight&&hasLeft)return"B";if(hasRight&&!hasLeft)return"R";if(hasLeft&&!hasRight)return"L";return"B";
}
function calcInjuryTolerance(playstyles){
  const lowStyles=playstyles.map(s=>s.trim().toLowerCase());
  const hasInjuryProne=lowStyles.some(s=>s.includes("injury prone"));
  const hasSolidPlayer=lowStyles.some(s=>s.includes("solid player"));
  const hasRelentless=lowStyles.some(s=>s.includes("relentless"));
  if(hasInjuryProne)return"C";
  if((hasSolidPlayer||hasRelentless))return"A";
  return"B";
}
function getHeightNum(h){
  if(typeof h=="number")return h;
  if(!h)return 0;
  let m=h.match(/(\d+)/);
  return m?parseInt(m[1],10):0;
}
function getWeightNum(w){
  if(typeof w=="number")return w;
  if(!w)return 0;
  let m=w.match(/(\d+)/);
  return m?parseInt(m[1],10):0;
}
function hasPosShort(posArr, shortArr){
  return posArr.some(pos=>{
    pos=pos.replace(/\*$/,"");
    return shortArr.includes(pos);
  });
}
function extractRoles(html) {
  var doc = document.createElement('div');
  doc.innerHTML = html;
  var roles = [];
  var h5s = doc.querySelectorAll('h5');
  h5s.forEach(function(h5){
    if((h5.textContent||"").trim()==="Roles") {
      let grid = h5.nextElementSibling;
      if(grid && grid.classList.contains('grid') && grid.classList.contains('attribute')) {
        let spans = grid.querySelectorAll('span[data-tippy-right-start]');
        spans.forEach(function(span){
          let parent = span.closest('p');
          if(parent && parent.parentElement && parent.parentElement.classList.contains('col')) {
            let txt = span.innerText.replace(/\s*\+\s*$/,'').trim();
            if(txt && roles.indexOf(txt)===-1) roles.push(txt);
          }
        });
      }
    }
  });
  return roles;
}

function applyPlaystyleBonus(baseValue, playstylesLower, names, plusNames) {
  let value = baseValue;
  playstylesLower.forEach(style => {
    style = style.trim().toLowerCase();
    names.forEach(n => {
      if (style === n) value += 1.5;
    });
  });
  playstylesLower.forEach(style => {
    style = style.trim().toLowerCase();
    plusNames.forEach(n => {
      if (style === n || style.replace(/ \+/g, "+") === n) {
        value += (value >= 90 ? 1.5 : 3);
      }
    });
  });
  return Math.round(value);
}

function hasPosition(posList, checkArr) {
  return posList.some(pos => checkArr.includes(pos.replace(/\*$/,"")));
}
function playstyleMatch(arr, matchArr) {
  return arr.some(s => matchArr.includes(s.replace(/\s*\+$/,"").toLowerCase()));
}
function specialityMatch(arr, matchArr) {
  return arr.some(s => matchArr.includes(s.trim().toLowerCase()));
}

function skillClass(value){
  if (value >= 95) return 'skill-red';
  if (value >= 90) return 'skill-orange';
  if (value >= 80) return 'skill-yellow';
  return 'skill-green';
}

function getRole(convertedPositions) {
  const base    = convertedPositions.map(p => p.replace(/\*$/, ""));
  const starred = convertedPositions
.filter(p => p.endsWith("*"))
.map(p => p.replace(/\*$/, ""));

  // 1) РїСЂРёРѕСЂРёС‚РµС‚ — РїРѕ Р»СѓС‡С€РµР№ РїРѕР·РёС†РёРё (*)
  if (starred.includes("GK")) return "GK";
  if (starred.includes("CBT")) return "CBT";
  if (starred.includes("SB") || starred.includes("WB")) return "SB";
  if (starred.includes("AMF")) return "AMF";   // AM СЃРЅР°С‡Р°Р»Р°
  if (starred.includes("DMF")) return "DMF";
  if (starred.includes("CMF")) return "CMF";
  if (starred.includes("SMF")) return "SMF";
  if (starred.includes("WF")) return "WF";
  if (starred.includes("CF")) return "CF";
  if (starred.includes("SS")) return "SS";

  // 2) РµСЃР»Рё * РЅРµС‚ — СЃС‚Р°СЂРѕРµ РїРѕРІРµРґРµРЅРёРµ, РЅРѕ СЃ С‚РµРј Р¶Рµ РїСЂРёРѕСЂРёС‚РµС‚РѕРј
  if (base.includes("GK")) return "GK";
  if (base.includes("CBT")) return "CBT";
  if (base.includes("SB") || base.includes("WB")) return "SB";
  if (base.includes("AMF")) return "AMF";
  if (base.includes("DMF")) return "DMF";
  if (base.includes("CMF")) return "CMF";
  if (base.includes("SMF")) return "SMF";
  if (base.includes("WF")) return "WF";
  if (base.includes("CF")) return "CF";
  if (base.includes("SS")) return "SS";

  return "GEN";
}


/* ===== VALUE PARSING ===== */
function parseValue(valueStr) {
  if (!valueStr || typeof valueStr !== 'string') return null;
  var clean = valueStr.replace('€', '').trim().toLowerCase();
  var multiplier = 1;
  var numStr = clean;

  if (clean.indexOf('b') !== -1) { multiplier = 1000000000; numStr = clean.replace(/b/gi, ''); }
  else if (clean.indexOf('m') !== -1) { multiplier = 1000000; numStr = clean.replace(/m/gi, ''); }
  else if (clean.indexOf('k') !== -1) { multiplier = 1000; numStr = clean.replace(/k/gi, ''); }

  numStr = numStr.replace(/,/g, '');
  var num = parseFloat(numStr);
  return isNaN(num) ? null : Math.round(num * multiplier);
}

function extractPlayerValue(html) {
  var doc = document.createElement('div');
  doc.innerHTML = html;
  var cols = doc.querySelectorAll('.grid .col');
  for (var i=0; i<cols.length; i++) {
    var col = cols[i];
    var sub = col.querySelector('.sub');
    if (sub && (sub.textContent||'').trim().toLowerCase() === 'value') {
      var em = col.querySelector('em');
      if (em) return parseValue((em.textContent||'').trim());
    }
  }
  return null;
}
/* ===== END VALUE PARSING ===== */

function buildAbilityFlags(specialAbilities, name) {
  return specialAbilities.indexOf(name) !== -1 ? 1 : 0;
}

function buildBasePayload(args) {
  var convertedPositions = args.convertedPositions || [];
  var bestPositionWithStar = '';
  for (var i=0;i<convertedPositions.length;i++){
    if (/\*$/.test(convertedPositions[i])) { bestPositionWithStar = convertedPositions[i]; break; }
  }
  if (!bestPositionWithStar) bestPositionWithStar = convertedPositions[0] || '';
  var positionsAllPlain = convertedPositions.map(function(p){ return p.replace(/\*$/,''); }).join(', ');

  var specialAbilities = args.specialAbilities || [];

  return {
    sofifa_url: args.url,

    name: args.fullName || '',
    position: bestPositionWithStar || '',
    positions_all: positionsAllPlain,

    salary: 0,
    club_id: 0,

    is_on_transfer: 1,
    playerValue: (typeof args.playerValueRaw === 'number') ? args.playerValueRaw : (args.playerValueRaw || 0),
    on_transfer: args.on_transfer || '',

    age: args.age || null,
    nationality: args.nationality || '',
    height: (args.jsonLd && args.jsonLd.height) ? args.jsonLd.height : null,
    weight: (args.jsonLd && args.jsonLd.weight) ? args.jsonLd.weight : null,

    foot_side: args.foot || 'R',
    pitch_side: args.roleSide || 'B',
    weak_foot_acc: Number.isFinite(args.weakFootAcc) ? args.weakFootAcc : null,
    weak_foot_freq: Number.isFinite(args.weakFootFreq) ? args.weakFootFreq : null,
    consistency: Number.isFinite(args.consistency) ? args.consistency : null,
    condition: Number.isFinite(args.condition) ? args.condition : null,
    injury: args.injuryTolerance || 'B',
    needs_salary_update: 0,

    attack: args.pesAttack,
    defence: args.pesDefence,
    balance: args.pesBalance,
    stamina: args.pesStamina,
    speed: args.pesTopSpeed,
    acceleration: args.pesAcc,
    response: args.pesResp,
    agility: args.pesAgi,
    dribble_accuracy: args.pesDribAcc,
    dribble_speed: args.pesDribSpeed,
    short_pass_accuracy: args.pesSPA,
    short_pass_speed: args.pesSPS,
    long_pass_accuracy: args.pesLPA,
    long_pass_speed: args.pesLPS,
    shot_accuracy: args.pesShotAcc,
    shot_power: args.pesShotPw,
    shot_technique: args.pesShotTech,
    free_kick: args.pesFK,
    curling: args.pesCurling,
    header: args.pesHeading,
    jump: args.pesJump,
    technique: args.pesTech,
    aggression: args.pesAggr,
    mentality: args.pesMent,
    gk_ability: args.pesGK,
    teamwork: args.pesTeamwork,

    dribbling:          buildAbilityFlags(specialAbilities,'Dribbling'),
    tactical_dribble:   buildAbilityFlags(specialAbilities,'Tactical dribble'),
    positioning:        buildAbilityFlags(specialAbilities,'Positioning'),
    reaction_sa:        buildAbilityFlags(specialAbilities,'Reaction'),
    playmaking:         buildAbilityFlags(specialAbilities,'Playmaking'),
    passing:            buildAbilityFlags(specialAbilities,'Passing'),
    scoring:            buildAbilityFlags(specialAbilities,'Scoring'),
    one_on_one:         buildAbilityFlags(specialAbilities,'1-on-1 Scoring'),
    post_player:        buildAbilityFlags(specialAbilities,'Post player'),
    lines:              buildAbilityFlags(specialAbilities,'Lines'),
    middle_shooting:    buildAbilityFlags(specialAbilities,'Middle shooting'),
    side_sa:            buildAbilityFlags(specialAbilities,'Side'),
    centre:             buildAbilityFlags(specialAbilities,'Centre'),
    penalties_sa:       buildAbilityFlags(specialAbilities,'Penalties'),
    one_touch_pass:     buildAbilityFlags(specialAbilities,'1-Touch Pass'),
    outside:            buildAbilityFlags(specialAbilities,'Outside'),
    marking:            buildAbilityFlags(specialAbilities,'Marking'),
    sliding:            buildAbilityFlags(specialAbilities,'Sliding'),
    covering:           buildAbilityFlags(specialAbilities,'Covering'),
    d_line_control:     buildAbilityFlags(specialAbilities,'D-Line control'),
    penalty_stopper:    buildAbilityFlags(specialAbilities,'Penalty stopper'),
    one_on_one_stopper: buildAbilityFlags(specialAbilities,'1-on-1 stopper'),
    long_throw:         buildAbilityFlags(specialAbilities,'Long Throw')
  };
}

function convertFromHtml(html, url) {
  let specialities = extractSpecialities(html);
  let roles = extractRoles(html);
  let jsonLd = extractJsonLd(html);
  let playerValueRaw = extractPlayerValue(html);
  let name = extractName(html);
  // Национальность = страна (Spain), а не прилагательное (Spanish). Это значение
  // идёт в display, copyText и basePayload (сохранение драфта). Заодно корректно
  // резолвятся флаги — карта PM5_FLAG_MAP ключуется по странам, не прилагательным.
  let nationality = (jsonLd.nationality && String(jsonLd.nationality).trim() !== "") ? jsonLd.nationality : "—";
  let age = calculateAgeFromBirthDate(jsonLd.birthDate);
  let foot = extractFoot(html);
  let skills = extractSkills(html);
  let playstyles = extractPlaystyles(html);
  let positions = extractPositions(html);
  let convertedPositions = dedupePositions(positions.map(convertPosition).filter(Boolean));
  let side = calcSide(positions.map(pos => pos.replace(/\*$/, "")));
  let injuryTolerance = calcInjuryTolerance(playstyles);
       let playerPhotoSrc = (jsonLd && jsonLd.image) ? jsonLd.image : "img/players/default.png";
   if (playerPhotoSrc && Array.isArray(playerPhotoSrc)) playerPhotoSrc = playerPhotoSrc[0];
   if (!playerPhotoSrc || /player_0\.(png|jpg)$/i.test(playerPhotoSrc)) playerPhotoSrc = "img/players/default.png";
   // If Sofifa CDN blocks hotlinking in <img>, load via same-origin image proxy
  let playerPhotoDisplaySrc = playerPhotoSrc;
  if (playerPhotoDisplaySrc && /^https?:\/\//i.test(playerPhotoDisplaySrc)) {
    playerPhotoDisplaySrc = '?img=1&url=' + encodeURIComponent(playerPhotoDisplaySrc);
  }
  let clubLogoSrc =
    "data:image/svg+xml;utf8," +
    encodeURIComponent(`
      <svg xmlns="http://www.w3.org/2000/svg" width="220" height="280" viewBox="0 0 220 280">
        <defs>
          <linearGradient id="shieldGrad" x1="0" x2="0" y1="0" y2="1">
            <stop offset="0%" stop-color="#3b4b66" stop-opacity="0.95" />
            <stop offset="100%" stop-color="#111827" stop-opacity="0.95" />
          </linearGradient>
        </defs>
        <path d="M110 10 L200 50 L190 170 C185 210 155 245 110 265 C65 245 35 210 30 170 L20 50 Z"
              fill="url(#shieldGrad)" stroke="#ffffff" stroke-width="4"
              stroke-linejoin="round" fill-opacity="0.85" />
        <text x="110" y="145" text-anchor="middle" dominant-baseline="middle"
              font-family="Arial, sans-serif" font-size="120" fill="#ffffff">?</text>
      </svg>
    `);
       let skillMoves = extractStars(html, "Skill moves");
  let weakFoot = extractStars(html, "Weak foot");
  let isGK = convertedPositions.some(function(pos) {return pos.replace(/\*$/, "") === "GK";});
  let playstylesLower = playstyles.map(style=>style.toLowerCase());
       let addPositions = [];
  roles.forEach(function(role){
    let rl = role.trim().toLowerCase().replace(/\s*\++\s*$/, "");
    if(rl === "shadow striker" || rl === "false 9") addPositions.push("SS");
    if(rl.includes("wingback")) addPositions.push("WB");
  });
  addPositions.forEach(function(pos){
    if(!convertedPositions.some(p=>p.replace(/\*$/,"")===pos)) convertedPositions.push(pos);
  });
       let str = Number.isFinite(skills["strength"])?skills["strength"]:0;
  let bal = Number.isFinite(skills["balance"])?skills["balance"]:0;
  let wgt = getWeightNum(jsonLd.weight);
  let hgt = getHeightNum(jsonLd.height);
  let st = Number.isFinite(skills["stamina"])?skills["stamina"]:0;
  let ts = Number.isFinite(skills["sprint speed"])?skills["sprint speed"]:0;
  let acc = Number.isFinite(skills["acceleration"])?skills["acceleration"]:0;
  let reac = Number.isFinite(skills["reactions"])?skills["reactions"]:0;
  let inter = Number.isFinite(skills["interceptions"])?skills["interceptions"]:0;
  let gkref = Number.isFinite(skills["gk reflexes"])?skills["gk reflexes"]:0;
  let agi = Number.isFinite(skills["agility"])?skills["agility"]:0;
  let drib = Number.isFinite(skills["dribbling"])?skills["dribbling"]:0;
  let spass = Number.isFinite(skills["short passing"])?skills["short passing"]:0;
  let vis = Number.isFinite(skills["vision"])?skills["vision"]:0;
  let gkk = Number.isFinite(skills["gk kicking"])?skills["gk kicking"]:0;
  let shotpw = Number.isFinite(skills["shot power"])?skills["shot power"]:0;
  let cross = Number.isFinite(skills["crossing"])?skills["crossing"]:0;
  let lpass = Number.isFinite(skills["long passing"])?skills["long passing"]:0;
  let finish = Number.isFinite(skills["finishing"])?skills["finishing"]:0;
  let lshots = Number.isFinite(skills["long shots"])?skills["long shots"]:0;
  let volleys = Number.isFinite(skills["volleys"])?skills["volleys"]:0;
  let fk = Number.isFinite(skills["fk accuracy"])?skills["fk accuracy"]:0;
  let curve = Number.isFinite(skills["curve"])?skills["curve"]:0;
  let headacc = Number.isFinite(skills["heading accuracy"])?skills["heading accuracy"]:0;
  let jump = Number.isFinite(skills["jumping"])?skills["jumping"]:0;
  let gkd = Number.isFinite(skills["gk diving"])?skills["gk diving"]:0;
  let bctrl = Number.isFinite(skills["ball control"])?skills["ball control"]:0;
  let aggr = Number.isFinite(skills["aggression"])?skills["aggression"]:0;
  let attackPosition = Number.isFinite(skills["attack position"])?skills["attack position"]:0;
  let comp = Number.isFinite(skills["composure"])?skills["composure"]:0;
  let gkh = Number.isFinite(skills["gk handling"])?skills["gk handling"]:0;
  let defensiveAwareness = Number.isFinite(skills["defensive awareness"])?skills["defensive awareness"]:0;
  let standingTackle = Number.isFinite(skills["standing tackle"])?skills["standing tackle"]:0;
  let slidingTackle = Number.isFinite(skills["sliding tackle"])?skills["sliding tackle"]:0;
  let penalties = Number.isFinite(skills["penalties"])?skills["penalties"]:0;
  let role = getRole(convertedPositions);
         // -------- BALANCE
  let pesBalanceBase;
  if (isGK || role === "GK") {
    pesBalanceBase = Math.max(str, (hgt - 100 + wgt) / 2 - (100 - str) / 10);
  } else {
    switch (role) {
      case "CBT": {
        const arr = [wgt, bal, str].sort((a, b) => b - a);
        pesBalanceBase = Math.max(str, (arr[0] + arr[1]) / 2);
        break;
      }
      case "SB": {
    const vals = [
      { v: wgt, isWgt: true },
      { v: bal, isWgt: false },
      { v: str, isWgt: false }
    ].sort((a, b) => b.v - a.v); // по значению

    let v1 = vals[0];
    let v2 = vals[1];

    // если вес попал в топ‑2, режем его до 95%
    if (v1.isWgt) v1 = { ...v1, v: v1.v * 0.93 };
    if (v2.isWgt) v2 = { ...v2, v: v2.v * 0.93 };

    pesBalanceBase = Math.max(str, (v1.v + v2.v) / 1.9);
    break;
  }
      case "DMF": {
        const arr = [wgt, bal, str].sort((a, b) => b - a);
        pesBalanceBase = Math.max(str, (arr[0] + arr[1]) / 1.9);
        break;
      }
      case "AMF":
      case "CMF":
      case "SMF": {
        const strAdj = Math.min(Math.max(str, 60), 85);
        const balAdj = Math.min(Math.max(bal, 60), 85);
        const arr = [wgt, balAdj, strAdj].sort((a, b) => b - a);
        pesBalanceBase = Math.max(strAdj, (arr[0] + arr[1]) / 2);
        break;
      }
      case "WF":
        pesBalanceBase = 0.30 * bal + 0.20 * str + 40;
        break;
      case "CF": {
        const strAdj = Math.min(Math.max(str, 60), 85);
        const balAdj = Math.min(Math.max(bal, 60), 85);
        const arr = [wgt, balAdj, strAdj].sort((a, b) => b - a);
        pesBalanceBase = Math.max(strAdj, (arr[0] + arr[1]) / 1.95);
        break;
      }
      default:
        pesBalanceBase = Math.max(str, bal);
    }
  }

  let pesBalanceWithBonus = applyPlaystyleBonus(
    pesBalanceBase,
    playstylesLower,
    ["press proven","bruiser","aerial fortress","enforcer"],
    ["press proven+","bruiser+","aerial fortress+","enforcer+"]
  );

  // итог: максимум 96
  let pesBalance = Math.min(96, clip99(pesBalanceWithBonus));
        // STAMINA
  let pesStaminaBase;
  if (isGK || role === "GK") {
    pesStaminaBase = st + 40;
  } else {
    switch (role) {
      case "CBT":
        pesStaminaBase = 0.60 * st + 40;
        break;
      case "SB":
        pesStaminaBase = 0.70 * st + 28;
        break;
      case "DMF":
      case "CMF":
        pesStaminaBase = 0.725 * st + 25;
        break;
      case "AMF":
        pesStaminaBase = 0.725 * st + 25;
        break;
      case "SMF":
        pesStaminaBase = 0.725 * st + 25;
        break;
      case "WF":
        pesStaminaBase = 0.70 * st + 30;
        break;
      case "CF":
      case "SS":
        pesStaminaBase = 0.725 * st + 30;
        break;
      default:
        pesStaminaBase = Math.max(st, 50);
    }
  }
  let pesStamina = clip99(applyPlaystyleBonus(
    pesStaminaBase, playstylesLower,
    ["relentless"], ["relentless+"]
  ));
       // TOP SPEED
  let pesTopSpeedBase;
  if (isGK || role === "GK") {
    if (ts < 30) {
      pesTopSpeedBase = ts * 2.0;
    } else if (ts < 40) {
      pesTopSpeedBase = ts * 1.5;
    } else if (ts < 53) {
      pesTopSpeedBase = ts * 1.3;
    } else if (ts < 67) {
      pesTopSpeedBase = ts * 1.08;
    } else if (ts <= 70) {
      pesTopSpeedBase = ts * 1.05;
    } else {
      pesTopSpeedBase = ts;
    }
  } else if (ts >= 90) {
    pesTopSpeedBase = ts;
  } else {
    switch (role) {
      case "CBT":
        pesTopSpeedBase = -0.003 * acc + 0.504 * ts + 45.1;
        break;
      case "SB":
        pesTopSpeedBase = -0.055 * acc + 0.577 * ts + 40.41;
        break;
      case "DMF":
      case "CMF":
        pesTopSpeedBase = -0.055 * acc + 0.577 * ts + 40.41;
        break;
      case "AMF":
        pesTopSpeedBase = -0.055 * acc + 0.577 * ts + 40.41;
        break;
      case "SMF":
      case "WF":
        pesTopSpeedBase = Math.max(ts, 55);
        break;
      case "CF":
        pesTopSpeedBase = Math.max(ts, 55);
        break;
      case "SS":
        pesTopSpeedBase = Math.max(ts, 55);
        break;
      default:
        pesTopSpeedBase = Math.max(ts, 55);
    }
  }

  let pesTopSpeedWithBonus;
  if (pesTopSpeedBase >= 90) {
    pesTopSpeedWithBonus = pesTopSpeedBase;
  } else {
    pesTopSpeedWithBonus = applyPlaystyleBonus(
      pesTopSpeedBase, playstylesLower,
      ["rapid","technical","trickster","jockey","quick step"],
      ["rapid+","technical+","trickster+","jockey+","quick step+"]
    );
  }

  let pesTopSpeed = clip99(pesTopSpeedWithBonus);


  // ACCELERATION
  let pesAccBase;
  if (isGK || role === "GK") {
    if (acc < 30) {
      pesAccBase = acc * 2.0;
    } else if (acc < 40) {
      pesAccBase = acc * 1.5;
    } else if (acc < 53) {
      pesAccBase = acc * 1.3;
    } else if (acc < 67) {
      pesAccBase = acc * 1.08;
    } else if (acc <= 70) {
      pesAccBase = acc * 1.05;
    } else {
      pesAccBase = acc;
    }
  } else if (acc >= 90) {
    pesAccBase = acc;
  } else {
    switch (role) {
      case "CBT":
        pesAccBase = 0.536 * acc - 0.020 * ts + 45.3;
        break;
      case "SB":
        pesAccBase = 0.550 * acc + 0.082 * ts + 32.86;
        break;
      case "DMF":
        pesAccBase = 0.393 * acc - 0.020 * ts + 54.54;
        break;
      case "CMF":
        pesAccBase = 0.550 * acc + 0.082 * ts + 31.36;
        break;
      case "AMF":
        pesAccBase = 0.550 * acc + 0.082 * ts + 31.36;
        break;
      case "SMF":
      case "WF":
        pesAccBase = Math.max(acc, 55);
        break;
      case "CF":
        pesAccBase = Math.max(acc, 55);
        break;
      case "SS":
        pesAccBase = Math.max(acc, 55);
        break;
      default:
        pesAccBase = Math.max(acc, 50);
    }
  }

  let pesAccWithBonus;
  if (pesAccBase >= 90) {
    pesAccWithBonus = pesAccBase;
  } else {
    pesAccWithBonus = applyPlaystyleBonus(
      pesAccBase, playstylesLower,
      ["rapid","technical","trickster","jockey","quick step","footwork"],
      ["rapid+","technical+","trickster+","jockey+","quick step+","footwork+"]
    );
  }

  let pesAcc = clip99(pesAccWithBonus);
         // RESPONSE
  let pesRespBase;
  if (isGK || role === "GK") {
    pesRespBase = gkref + (reac / 15.5);
  } else {
    switch (role) {
      case "CBT":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "SB":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "CMF":
        // для CM база как среднее, без пола
        pesRespBase = (reac + inter) / 2;
        break;
      case "AMF":
        pesRespBase = Math.max((reac + inter) / 1.95, reac);
        break;
      case "DMF":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "SMF":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "WF":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "CF":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      case "SS":
        pesRespBase = Math.max((reac + inter) / 2, reac);
        break;
      default:
        pesRespBase = Math.max((reac + inter) / 2, reac);
    }
  }

  let pesRespWithBonus = applyPlaystyleBonus(
    pesRespBase, playstylesLower,
    ["block","intercept","jockey","anticipate","relentless","quick step","footwork","cross claimer","far reach"],
    ["block+","intercept+","jockey+","anticipate+","relentless+","quick step+","footwork+","cross claimer+","far reach+"]
  );

  // дополнительный мультипликатор для CF и CB, уже ПОСЛЕ бонусов
  if (role === "CF" || role === "CBT" || role === "WF") {
    if (pesRespWithBonus >= 80 && pesRespWithBonus <= 84) {
      pesRespWithBonus *= 1.03;
    } else if (pesRespWithBonus >= 75 && pesRespWithBonus <= 79) {
      pesRespWithBonus *= 1.05;
    } else if (pesRespWithBonus >= 70 && pesRespWithBonus <= 74) {
      pesRespWithBonus *= 1.07;
    } else if (pesRespWithBonus >= 1 && pesRespWithBonus <= 69) {
      pesRespWithBonus *= 1.10;
    }
  }

  // только для CM — уже после бонусов не ниже reaction
  let pesResp = (role === "CMF")
    ? clip99(Math.max(pesRespWithBonus, reac))
    : clip99(pesRespWithBonus);
        // AGILITY
let pesAgiBase;
if (isGK || role === "GK") {
  pesAgiBase = Math.max((gkref + agi) / 1.85, agi, 45);
} else {
  switch (role) {
    case "CBT":
      pesAgiBase = 0.82 * agi + 20;
      break;
    case "SB":
      pesAgiBase = 0.70 * agi + 30;
      break;
    case "DMF":
      pesAgiBase = 0.74 * agi + 20;
      break;
    case "AMF":
      pesAgiBase = 0.75 * agi + 20;
      break;
    case "CMF":
      pesAgiBase = 0.75 * agi + 20;
      break;
    case "SMF":
    case "WF":
      pesAgiBase = 0.585 * agi + 0.20 * bal + 20;
      break;
    case "CF":
      if (agi <= 50) {
        pesAgiBase = 0.85 * agi + 20;   // новый вариант для низкой agi
      } else {
        pesAgiBase = 0.8 * agi + 20;    // как было раньше
      }
      break;
    case "SS":
      pesAgiBase = 0.75 * agi + 20;
      break;
    default:
      pesAgiBase = Math.max(agi, 50);
  }
}

let pesAgi = clip99(applyPlaystyleBonus(
  pesAgiBase, playstylesLower,
  ["technical","trickster","footwork"],
  ["technical+","trickster+","footwork+"]
));

       // DRIBBLE ACCURACY
  let pesDribAccBase;
  if (isGK || role === "GK") {
    pesDribAccBase = (drib<10?40:drib+30);
  } else {
    switch (role) {
      case "CBT": pesDribAccBase = (drib+bctrl)/1.88;
        break;
      case "SB":
        pesDribAccBase = Math.max(drib,60);
        break;
      case "DMF":
        pesDribAccBase = 0.80 * drib + 18;
        break;
      case "CMF":
        pesDribAccBase = (drib+bctrl)/1.92;
        break;
      case "AMF":
        pesDribAccBase = (drib+bctrl)/2;
        break;
      case "SMF":
      case "WF":
        pesDribAccBase = (drib+bctrl)/1.97;
        break;
      case "CF":
      case "SS":
        pesDribAccBase = (drib+bctrl)/1.96;
        break;
      default:
        pesDribAccBase = Math.max(drib,60);
    }
  }
  let pesDribAcc;
  if (pesDribAccBase >= 90) {
    // без бонусов
    pesDribAcc = clip99(pesDribAccBase);
  } else {
    pesDribAcc = clip99(applyPlaystyleBonus(
      pesDribAccBase, playstylesLower,
      ["first touch","press proven","rapid","trickster","enforcer"],
      ["first touch+","press proven+","rapid+","trickster+","enforcer+"]
    ));
  }
       // DRIBBLE SPEED
  let pesDribSpeedBase;
  if (isGK || role === "GK") {
      let arr = [ts, acc, agi].sort((a,b)=>b-a);
    pesDribSpeedBase = (arr[0]+arr[1])/2;
  } else {
    switch (role) {
      case "CBT": {
        pesDribSpeedBase = (drib+bctrl+agi)/2.8;
        break;}
      case "SB": {
        let arr = [drib,ts,acc,agi].sort((a,b)=>b-a);
        pesDribSpeedBase = (arr[0]+arr[1]+arr[2])/3;
        break;}
      case "SMF": {
        pesDribSpeedBase = (drib+bctrl+agi)/2.90;
        break;}
      case "WF": {
        pesDribSpeedBase = (drib+bctrl+agi)/2.90;
        break;}
      case "AMF": {
        pesDribSpeedBase = (drib+bctrl+agi)/3;
        break;}
      case "CMF": {
        pesDribSpeedBase = (drib+bctrl+agi)/3.18;
        break;}
      case "DMF": {
        let arr = [drib,ts,acc,agi].sort((a,b)=>b-a);
        pesDribSpeedBase = (arr[0]+arr[1]+arr[2])/2.8;
        break;}
      case "CF": {
        pesDribSpeedBase = (drib+ts+agi)/3;
        break;}
      case "SS": {
        pesDribSpeedBase = (drib+ts+agi)/3;
        break;}
      default:
        {
          pesDribSpeedBase = (drib+ts+agi)/3;
        }
    }
  }
  let pesDribSpeed;
  if (pesDribSpeedBase >= 90) {
    // без бонусов
    pesDribSpeed = clip99(pesDribSpeedBase);
  } else {
    pesDribSpeed = clip99(applyPlaystyleBonus(
      pesDribSpeedBase, playstylesLower,
      ["first touch","rapid","quick step"],
      ["first touch+","rapid+","quick step+"]
    ));
  }
       // SHORT PASS ACCURACY
  let pesSPA_Base;
  if (isGK || role === "GK") {
    pesSPA_Base = spass+15;
  } else {
    switch (role) {
      case "CBT":
        pesSPA_Base = 0.55 * spass + 40.22;
        break;
      case "SB":
        pesSPA_Base = 0.71 * spass + 24.11;
        break;
      case "CMF":
        pesSPA_Base = Math.max(Math.max((spass+vis)/2,spass),70);
        break;
      case "DMF":
        pesSPA_Base = 1.024 * spass + 0.476;
        break;
      case "AMF":
        pesSPA_Base = Math.max(Math.max((spass+vis)/2,spass),70);
        break;
      case "SMF":
      case "WF":
      case "CF":
      case "SS":
        pesSPA_Base = Math.max(Math.max((spass+vis)/2,spass),70);
        break;
      default:
        pesSPA_Base = Math.max(Math.max((spass+vis)/2,spass),60);
    }
  }
  let pesSPA = clip99(applyPlaystyleBonus(
    pesSPA_Base, playstylesLower,
    ["dead ball","pinged pass","incisive pass","tiki taka","inventive"],
    ["dead ball+","pinged pass+","incisive pass+","tiki taka+","inventive+"]
  ));
       // SHORT PASS SPEED
  let pesSPS_Base;
  if (isGK || role === "GK") {
    pesSPS_Base = 10 + (spass + gkk) / 2;
  } else {
    switch (role) {
      case "CMF": {
        pesSPS_Base = Math.max((spass + shotpw) / 2, 70);
        break;}
      case "AMF": {
        pesSPS_Base = Math.max((spass + shotpw) / 2, 70);
        break;}
      case "SMF":
      case "WF":
      case "CF":
      case "SS": {
        pesSPS_Base = Math.max((spass + shotpw) / 2, 60);
        break;}
      case "CF":
      case "SS": {
        pesSPS_Base = Math.max((spass + shotpw) / 2.1, 60);
        break;}
      default: {
        pesSPS_Base = 0.30 * spass + 0.30 * shotpw + 40;
        break;
      }
    }
  }

  let pesSPS = clip99(applyPlaystyleBonus(
    pesSPS_Base, playstylesLower,
    ["dead ball","pinged pass","incisive pass","tiki taka"],
    ["dead ball+","pinged pass+","incisive pass+","tiki taka+"]
  ));
        // LONG PASS ACCURACY
  let pesLPA_Base;
  if (isGK || role === "GK") {
    const arr = [lpass, vis, gkk].sort((a,b)=>b-a);
    pesLPA_Base = (arr[0]+arr[1])/2;
  } else {
    switch (role) {
      case "CBT": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
      case "SB":
        pesLPA_Base = 0.144 * lpass + 75.84;
        break;
      case "DMF":
        pesLPA_Base = 1.19 * lpass - 16.09;
        break;
      case "CMF": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
      case "AMF": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
      case "SMF":
      case "WF": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2.15, cross, lpass, 60);
        break;
      }
      case "CF": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
      case "SS": {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
      default: {
        const arr = [cross, lpass, vis].sort((a,b)=>b-a);
        pesLPA_Base = Math.max((arr[0]+arr[1])/2, cross, lpass, 60);
        break;
      }
    }
  }
  let pesLPA = clip99(applyPlaystyleBonus(
    pesLPA_Base, playstylesLower,
    ["dead ball","long ball pass","whipped cross","inventive"],
    ["dead ball+","long ball pass+","whipped cross+","inventive+"]
  ));

  // LONG PASS SPEED
  let pesLPS_Base;
  if (isGK || role === "GK") {
    const arr = [lpass, shotpw, vis, gkk].sort((a,b)=>b-a);
    pesLPS_Base = Math.max((arr[0]+arr[1])/2, gkk);
  } else {
    const arr = [cross, lpass, shotpw, vis].sort((a,b)=>b-a);
    pesLPS_Base = Math.max((arr[0]+arr[1])/2, 60);
  }
  let pesLPS = clip99(applyPlaystyleBonus(
    pesLPS_Base, playstylesLower,
    ["dead ball","long ball pass","whipped cross"],
    ["dead ball+","long ball pass+","whipped cross+"]
  ));
   // SHOT ACCURACY
  let pesShotAcc_Base;

  if (isGK || role === "GK") {
    pesShotAcc_Base = finish + 25;
  } else {
    switch (role) {
      case "CBT":
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 65);
        break;
      case "DMF":
      case "SB":
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 65);
        break;
      case "CMF":
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 65);
        break;
      case "AMF":
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 65);
        break;
      case "SMF":
      case "WF":
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 65);
        break;
      case "CF":
      case "SS":
        // Shot Accuracy = finishing
        pesShotAcc_Base = finish;
        break;
      default:
        pesShotAcc_Base = Math.max(Math.max((finish + lshots) / 2, finish), 50);
    }
  }

  // Если финишинг 90+ — не даём бонусов PlayStyles
  let pesShotAcc;
  if ((role === "CF" || role === "SS" || role === "WF" || role === "SMF" || role === "AMF" || role === "CMF" || role === "SB" || role === "DMF") && finish >= 90) {
    pesShotAcc = clip99(Math.round(pesShotAcc_Base));
  } else {
    let pesShotAccWithBonus = applyPlaystyleBonus(
      pesShotAcc_Base,
      playstylesLower,
      ["finesse shot", "chip shot", "inventive", "acrobatic", "low driven shot"],
      ["finesse shot+", "chip shot+", "inventive+", "acrobatic+", "low driven shot+"]
    );

    // мультипликатор ПОСЛЕ всех бонусов
    if (pesShotAccWithBonus >= 80 && pesShotAccWithBonus <= 84) {
      pesShotAccWithBonus *= 1.03;
    } else if (pesShotAccWithBonus >= 75 && pesShotAccWithBonus <= 79) {
      pesShotAccWithBonus *= 1.05;
    } else if (pesShotAccWithBonus >= 70 && pesShotAccWithBonus <= 74) {
      pesShotAccWithBonus *= 1.07;
    } else if (pesShotAccWithBonus >= 1 && pesShotAccWithBonus <= 69) {
      pesShotAccWithBonus *= 1.10;
    }

    pesShotAcc = clip99(Math.round(pesShotAccWithBonus));
  }
     // SHOT POWER
  let pesShotPw_Base;
  if (isGK || role === "GK") {
    const arr = [shotpw, str, gkk].sort((a,b)=>b-a);
    pesShotPw_Base = Math.max((arr[0]+arr[1])/2, gkk);
  } else {
    switch (role) {
      case "CBT":
        pesShotPw_Base = 0.60 * shotpw + 40;
        break;
      case "DMF": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/1.91, shotpw, 60);
        break;
      }
      case "CMF": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
      case "SB": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
      case "AMF": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
      case "SMF":
      case "WF": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
      case "CF":
      case "SS": {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
      default: {
        const arr = [shotpw, str, lshots].sort((a,b)=>b-a);
        pesShotPw_Base = Math.max((arr[0]+arr[1])/2, shotpw, 60);
        break;
      }
    }
  }
  let pesShotPw = clip99(applyPlaystyleBonus(
    pesShotPw_Base, playstylesLower,
    ["power shot","dead ball","low driven shot"],
    ["power shot+","dead ball+","low driven shot+"]
  ));
       // SHOT TECHNIQUE
  let pesShotTech_Base;

  if (isGK || role === "GK") {
    pesShotTech_Base = volleys + 25;
  } else {
    switch (role) {
      case "CBT":
        pesShotTech_Base = Math.max(Math.max((volleys + lshots) / 2, volleys), 65);
        break;

      case "DMF":
      case "CMF":
        pesShotTech_Base = Math.max(
  Math.max(((volleys + lshots + bctrl) / 3) / 1.179 + 10, volleys),
  70
        );
        break;

      case "SB":
        pesShotTech_Base = Math.max(Math.max((volleys + lshots) / 2, volleys), 65);
        break;

      case "AMF":
      case "SMF":
      case "WF":
      case "CF":
      case "SS":
        pesShotTech_Base = (volleys + lshots + bctrl) / 3;
        break;

      default:
        pesShotTech_Base = Math.max(Math.max((volleys + lshots) / 2, volleys), 50);
    }
  }

  let pesShotTechWithBonus = applyPlaystyleBonus(
    pesShotTech_Base,
    playstylesLower,
    ["finesse shot","chip shot","inventive","acrobatic","low driven shot"],
    ["finesse shot+","chip shot+","inventive+","acrobatic+","low driven shot+"]
  );

  // мультипликатор ПОСЛЕ всех бонусов
  if (pesShotTechWithBonus >= 80 && pesShotTechWithBonus <= 84) {
    pesShotTechWithBonus *= 1.03;
  } else if (pesShotTechWithBonus >= 75 && pesShotTechWithBonus <= 79) {
    pesShotTechWithBonus *= 1.05;
  } else if (pesShotTechWithBonus >= 70 && pesShotTechWithBonus <= 74) {
    pesShotTechWithBonus *= 1.07;
  } else if (pesShotTechWithBonus >= 1 && pesShotTechWithBonus <= 69) {
    pesShotTechWithBonus *= 1.10;
  }

  let pesShotTech = clip99(Math.round(pesShotTechWithBonus));
       // FREE KICK ACCURACY
  let pesFK_Base;
  if (isGK || role === "GK") {
    pesFK_Base = fk + 15;
  } else {
    switch (role) {
      case "CBT":
      case "DMF":
      case "CMF":
      case "SB":
      case "AMF":
      case "SMF":
      case "WF":
        pesFK_Base = fk + 3;
        break;
      case "CF":
      case "SS":
        pesFK_Base = fk + 3;
        break;
      default:
        pesFK_Base = fk + 3;
    }
  }
  let pesFK = clip99(applyPlaystyleBonus(
    pesFK_Base, playstylesLower,
    ["dead ball"],
    ["dead ball+"]
  ));
       // CURLING
  let pesCurling_Base;
  if (isGK || role === "GK") {
    pesCurling_Base = curve + 15;
  } else {
    switch (role) {
      case "CBT":
      case "DMF":
      case "CMF":
      case "SB":
      case "AMF":
        pesCurling_Base = Math.max(curve * 1.05, 70);
        break;
      case "SMF":
      case "WF":
        pesCurling_Base = Math.max(curve * 1.02, 70);
        break;
      case "CF":
      case "SS":
        pesCurling_Base = Math.max(curve * 1.03, 70);
        break;
      default:
        pesCurling_Base = Math.max(curve, 50);
    }
  }

  let pesCurlingWithBonus = applyPlaystyleBonus(
    pesCurling_Base,
    playstylesLower,
    ["finesse shot","dead ball","incisive pass","whipped cross","gamechanger"],
    ["finesse shot+","dead ball+","incisive pass+","whipped cross+","gamechanger+"]
  );

  // доп. бусты только для SM, AM, WF, CF, уже после бонусов
  if (role === "SMF" || role === "AMF" || role === "WF" || role === "CF") {
    if (pesCurlingWithBonus >= 80 && pesCurlingWithBonus <= 84) {
      pesCurlingWithBonus *= 1.03;
    } else if (pesCurlingWithBonus >= 75 && pesCurlingWithBonus <= 79) {
      pesCurlingWithBonus *= 1.05;
    } else if (pesCurlingWithBonus >= 70 && pesCurlingWithBonus <= 74) {
      pesCurlingWithBonus *= 1.07;
    } else if (pesCurlingWithBonus >= 1 && pesCurlingWithBonus <= 69) {
      pesCurlingWithBonus *= 1.10;
    }
  }

  let pesCurling = clip99(pesCurlingWithBonus);
        // HEADING
  let pesHeading_Base;
  if (isGK || role === "GK") {
    pesHeading_Base = headacc + 30;
  } else {
    switch (role) {
      case "CBT":
      case "DMF":
      case "CMF":
    pesHeading_Base = Math.max(headacc, 70) * 1.02;
    break;
      case "SB":
        pesHeading_Base = 0.90 * headacc + 10;
        break;
      case "AMF":
        pesHeading_Base = Math.max(headacc, 70) * 1.02;
        break;
      case "SMF":
      case "WF":
        pesHeading_Base = Math.max(headacc, 70) * 1.03;
        break;
      case "CF":
        pesHeading_Base = Math.max(headacc, 70) * 1.03;
        break;
      case "SS":
        pesHeading_Base = Math.max(headacc, 70) * 1.03;
        break;
      default:
        pesHeading_Base = Math.max(headacc,50);
    }
  }
  let pesHeading = clip99(applyPlaystyleBonus(
    pesHeading_Base, playstylesLower,
    ["precision header"],
    ["precision header+"]
  ));
       // JUMPING
  let pesJump_Base;
  if (isGK || role === "GK") {
    pesJump_Base = Math.max(gkd+(jump/20),60);
  } else {
    switch (role) {
      case "CBT":
      case "SB":
      case "DMF":
      case "AMF":
      case "SMF":
      case "WF":
      case "CMF": {
    const jumpAdj = Math.max(jump, 70);
    pesJump_Base = 0.60 * jumpAdj + 0.15 * str + 23.5;
    break;
  }
      case "CF": {
    const jumpAdj = Math.max(jump, 70);
    pesJump_Base = 0.60 * jumpAdj + 0.15 * str + 23.5;
    break;
  }
      case "SS": {
    const jumpAdj = Math.max(jump, 70);
    pesJump_Base = 0.60 * jumpAdj + 0.15 * str + 23.5;
    break;
  }
      default:
        pesJump_Base = Math.max(jump,50);
    }
  }
  let pesJump = clip99(applyPlaystyleBonus(
    pesJump_Base, playstylesLower,
    ["aerial fortress","cross claimer","far reach"],
    ["aerial fortress+","cross claimer+","far reach+"]
  ));
       // TECHNIQUE
  let pesTech_Base;
  if (isGK || role === "GK") {
    pesTech_Base = bctrl + 25;
  } else {
    switch (role) {
      case "CBT":
        pesTech_Base = 1.09 * bctrl;
        break;
      case "DMF":
      case "CMF":
      case "SB":
        pesTech_Base = Math.max((bctrl + drib) / 2, bctrl);
        break;
      case "AMF":
        pesTech_Base = Math.max((bctrl + drib) / 2.1, bctrl);
        break;
      case "SMF":
      case "WF":
        pesTech_Base = Math.max((bctrl + drib) / 2.2, bctrl);
        break;
      case "CF":
      case "SS":
        pesTech_Base = Math.max((bctrl + drib) / 2.0, bctrl);
        break;
      default:
        pesTech_Base = Math.max(bctrl, 50);
    }
  }

  // Округляем базовое значение до целого
  let pesTech_Base_rounded = Math.round(pesTech_Base);

  // Если итоговая база >= 90 — playstyle-бонус не применяем
  let pesTech;
  if (pesTech_Base_rounded >= 90) {
    pesTech = clip99(pesTech_Base_rounded);
  } else {
    pesTech = clip99(applyPlaystyleBonus(
      pesTech_Base_rounded,
      playstylesLower,
      ["first touch","inventive","press proven","rapid","technical","acrobatic","gamechanger"],
      ["first touch+","inventive+","press proven+","rapid+","technical+","acrobatic+","gamechanger+"]
    ));
  }
       // AGGRESSION
  let pesAggr_Base;
  if (isGK || role === "GK") {
    pesAggr_Base = (reac + vis) / 2;
  } else {
    switch (role) {
      case "CBT":
        pesAggr_Base = 0.40 * aggr + 40;
        break;
      case "SB":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        ) * 1.03;
        break;
      case "DMF":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        ) * 1.05;
        break;
      case "CMF":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        );
        break;
      case "AMF":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        );
        break;
      case "SMF":
      case "WF":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        )* 1.05;
        break;
      case "CF":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        )* 1.05;
        break;
      case "SS":
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        )* 1.05;
        break;
      default:
        pesAggr_Base = (aggr > attackPosition
  ? (aggr + attackPosition) / 2
  : (reac + attackPosition) / 2
        );
    }
  }

  let pesAggr = clip99(applyPlaystyleBonus(
    pesAggr_Base, playstylesLower,
    ["rapid","relentless","cross claimer","deflector"],
    ["rapid+","relentless+","cross claimer+","deflector+"]
  ));
       // MENTALITY
  let pesMent_Base;
  if (isGK || role === "GK") {
    pesMent_Base = Math.max(comp + 15 + aggr / 10, 60);
  } else {
    switch (role) {
      case "CBT":
      case "SB":
      case "DMF":
      case "CMF":
      case "AMF":
        pesMent_Base = (aggr > comp ? (aggr + comp) / 2 : Math.max(comp, 50));
        break;
      case "SMF":
      case "WF":
        pesMent_Base = (aggr > comp ? (aggr + comp) / 2.15 : Math.max(comp, 50));
        break;
      case "CF":
      case "SS":
        pesMent_Base = (aggr > comp ? (aggr + comp) / 2 : Math.max(comp, 50));
        break;
      default:
        pesMent_Base = (aggr > comp ? (aggr + comp) / 2 : Math.max(comp, 50));
    }
  }

  let pesMent = clip99(applyPlaystyleBonus(
    pesMent_Base, playstylesLower,
    ["relentless","team player","leadership","one club player"],
    ["relentless+","team player+","leadership+","one club player+"]
  ));
       // GOALKEEPER SKILLS
  let pesGK_Base = isGK
    ? Math.max(gkh + (comp / 10), 65)  // для вратарей всё по-старому
    : 50;                              // для всех полевых всегда ровно 50

  let pesGK = clip99(applyPlaystyleBonus(
    pesGK_Base,
    playstylesLower,
    ["footwork","cross claimer","far reach","deflector"],
    ["footwork+","cross claimer+","far reach+","deflector+"]
  ));
        // TEAMWORK
  let pesTeamworkBase = 0;
  if (isGK || role === "GK") {
    let arr = [vis,comp,skills["gk positioning"]].sort((a,b)=>b-a);
    pesTeamworkBase = (arr[0]+arr[1])/2;
  } else if (hasPosShort(convertedPositions,["CBT"])) {
    pesTeamworkBase = (inter+vis+comp+defensiveAwareness)/4*1.12;
  } else if (hasPosShort(convertedPositions,["SB", "DMF"])) {
    pesTeamworkBase = (inter+vis+comp+defensiveAwareness)/4;
  } else if (hasPosShort(convertedPositions,["CMF","SMF","AMF","WF","CF"])) {
    pesTeamworkBase = Math.max(Math.max((vis+comp)/2.1,vis),50);
  }
  let pesTeamwork = clip99(applyPlaystyleBonus(
    pesTeamworkBase, playstylesLower,
    ["relentless","team player","leadership","one club player"],
    ["relentless+","team player+","leadership+","one club player+"]
  ));
       // ATTACK
  let pesAttackBase;
  if (isGK || role === "GK") {
    let arr = [aggr, attackPosition, vis].sort((a,b) => b-a);
    pesAttackBase = Math.round((arr[0] + arr[1]) / 2.3);
  } else {
    switch (role) {
      case "CBT":
      case "SB":
      case "DMF":
      case "CMF":
        pesAttackBase = Math.round((vis + attackPosition) / 2.19);
        break;
      case "AMF": {
        let val = Math.round((vis + attackPosition) / 1.95);
        pesAttackBase = (val < attackPosition) ? attackPosition : val;
        break;
      }
      case "SMF": {
        let val = Math.round((vis + attackPosition) / 2.15);
        pesAttackBase = (val < attackPosition) ? attackPosition : val;
        break;
      }
      case "WF": {
        let val = Math.round((vis + attackPosition) / 2.15);
        pesAttackBase = (val < attackPosition) ? attackPosition : val;
        break;
      }
      default: {
        let val = Math.round((vis + attackPosition) / 2);
        pesAttackBase = (val < attackPosition) ? attackPosition : val;
        break;
      }
    }
  }
  let pesAttack = clip99(pesAttackBase);
       // DEFENCE
  let pesDefenceBase;
  if (isGK || role === "GK") {
    let gkPositioning = Number.isFinite(skills["gk positioning"]) ? skills["gk positioning"] : 0;
    pesDefenceBase = gkPositioning + (reac / 15);
  } else {
    switch (role) {
      case "CBT": {
        let baseVal = (inter + defensiveAwareness + standingTackle + slidingTackle) / 3.91;
        pesDefenceBase = (baseVal < defensiveAwareness) ? defensiveAwareness : baseVal;
        break;
      }
      case "SB":
      case "DMF":
        pesDefenceBase = (inter + defensiveAwareness + standingTackle + slidingTackle) / 4.2;
        break;
      case "CMF":
        pesDefenceBase = (inter + defensiveAwareness + standingTackle + slidingTackle) / 4.26;
        break;
      case "AMF":
        pesDefenceBase = (inter + defensiveAwareness + standingTackle + slidingTackle) / 4.5;
        break;
      case "SMF":
  case "WF": {
    let baseVal = (inter + defensiveAwareness + standingTackle + slidingTackle) / 4;
    pesDefenceBase = (baseVal < defensiveAwareness) ? defensiveAwareness : baseVal;
    break;
  }
      case "CF":
      case "SS":
        pesDefenceBase = 0.40 * defensiveAwareness + 0.30 * inter + 20;
        break;
      default:
        pesDefenceBase =
  (inter + defensiveAwareness + standingTackle + slidingTackle) / 4;
    }
  }

  let pesDefence = pesDefenceBase;
  let plus15 = ["block","intercept","jockey","slide tackle","anticipate","footwork","cross claimer","far reach"];
  let plus3  = plus15.map(x => x + "+");
  let usePlus = (pesDefence >= 90) ? 1.5 : 3;

  playstylesLower.forEach(function(style) {
    style = style.trim().toLowerCase();
    plus15.forEach(n => {
      if (style === n) pesDefence += 1.5;
    });
    plus3.forEach(n => {
      if (style === n || style.replace(/ \+$/,"+") === n) pesDefence += usePlus;
    });
  });

  pesDefence = clip99(pesDefence);
        // CONSISTENCY
  let consistency;
  if (isGK) {
    consistency = Math.floor(1 + (st + comp) / 20);
  } else {
    if (comp >= 1 && comp <= 30) consistency = 1;
    else if (comp <= 45) consistency = 2;
    else if (comp <= 60) consistency = 3;
    else if (comp <= 70) consistency = 4;
    else if (comp <= 80) consistency = 5;
    else if (comp <= 90) consistency = 6;
    else if (comp <= 95) consistency = 7;
    else if (comp <= 99) consistency = 8;
    else consistency = "—";
    if (playstylesLower.includes("relentless") && Number.isInteger(consistency)) consistency += 1;
  }
  if (Number.isInteger(consistency)) {
    if (consistency < 1) consistency = 1;
    if (consistency > 8) consistency = 8;
  }
       // CONDITION/FITNESS
  let condition;
  if (isGK) {
    condition = Math.floor((st + comp) / 15);
  } else {
    let val = (st + comp) / 2;
    if (val >= 1 && val <= 30) condition = 1;
    else if (val <= 45) condition = 2;
    else if (val <= 60) condition = 3;
    else if (val <= 70) condition = 4;
    else if (val <= 80) condition = 5;
    else if (val <= 90) condition = 6;
    else if (val <= 95) condition = 7;
    else if (val <= 99) condition = 8;
    else condition = "—";
    if (Number.isInteger(condition)) {
      if (playstylesLower.includes("relentless") || playstylesLower.includes("solid player")) condition += 1;
      if (playstylesLower.includes("injury prone")) condition -= 1;
      if (condition < 1) condition = 1;
      if (condition > 8) condition = 8;
    }
  }
       // WEAK FOOT ACCURACY
  let weakFootAcc;
  let wf = Number.isFinite(weakFoot) ? weakFoot : 0;
  let bc = Number.isFinite(skills["ball control"]) ? skills["ball control"] : 0;
       if (wf === 1) {
    if (bc >= 1 && bc <= 84) weakFootAcc = 1;
    else if (bc >= 85 && bc <= 99) weakFootAcc = 2;
    else weakFootAcc = "—";
  } else if (wf === 2) {
    if (bc >= 1 && bc <= 84) weakFootAcc = 2;
    else if (bc >= 85 && bc <= 99) weakFootAcc = 4;
    else weakFootAcc = "—";
  } else if (wf === 3) {
    if (bc >= 1 && bc <= 84) weakFootAcc = 3;
    else if (bc >= 85 && bc <= 99) weakFootAcc = 5;
    else weakFootAcc = "—";
  } else if (wf === 4) {
    if (bc >= 1 && bc <= 84) weakFootAcc = 4;
    else if (bc >= 85 && bc <= 99) weakFootAcc = 7;
    else weakFootAcc = "—";
  } else if (wf === 5) {
    if (bc >= 1 && bc <= 84) weakFootAcc = 5;
    else if (bc >= 85 && bc <= 99) weakFootAcc = 8;
    else weakFootAcc = "—";
  } else {
    weakFootAcc = "—";
  }
  if (Number.isInteger(weakFootAcc)) {
    if (weakFootAcc < 1) weakFootAcc = 1;
    if (weakFootAcc > 8) weakFootAcc = 8;
  }
       let playstylesNoPlus = playstyles.map(s=>s.replace(/\s*\+$/,"").toLowerCase());
  let specialitiesLC = specialities.map(s=>s.trim().toLowerCase());
  let posArr = convertedPositions.map(p=>p.replace(/\*$/,""));
       let specialAbilities = [];
       if (
    playstyleMatch(playstylesNoPlus, ["rapid","trickster"])
    || specialityMatch(specialitiesLC, ["dribbler"])
  ) specialAbilities.push("Dribbling");
       if (
    playstyleMatch(playstylesNoPlus, ["technical","trickster"])
    || specialityMatch(specialitiesLC, ["dribbler"])
  ) specialAbilities.push("Tactical dribble");
       if (
    attackPosition>84
    || playstyleMatch(playstylesNoPlus, ["precision header"])
    || (playstyleMatch(playstylesNoPlus, ["aerial"]) && attackPosition>75)
  ) {
    if (hasPosition(posArr, ["CMF","AMF","CF"])) specialAbilities.push("Positioning");
  }
       if (
    reac>84
    || playstyleMatch(playstylesNoPlus, ["quick step"])
  ) {
    if (hasPosition(posArr, ["SB","CMF","SMF","AMF","WF","CF"])) specialAbilities.push("Reaction");
  }
       if (
    (playstyleMatch(playstylesNoPlus, ["leadership"]) && hasPosition(posArr, ["DMF","CMF","AMF"]))
    || specialityMatch(specialitiesLC, ["playmaker"])
  ) specialAbilities.push("Playmaking");
       if (
    playstyleMatch(playstylesNoPlus, ["pinged pass","incisive pass","long ball pass"])
    || specialityMatch(specialitiesLC, ["playmaker"])
  ) specialAbilities.push("Passing");
       if (
    ((finish+attackPosition)/2 > 84)
    || specialityMatch(specialitiesLC, ["clinical finisher"])
  ) {
    if (hasPosition(posArr, ["CMF","SMF","AMF","WF","CF"])) specialAbilities.push("Scoring");
  }
       if (
    ((finish+comp)/2>84)
    || (playstyleMatch(playstylesNoPlus, ["chip shot"]) && ((finish+comp)/2>78))
    || specialityMatch(specialitiesLC, ["clinical finisher"])
  ) {
    if (hasPosition(posArr, ["CMF","SMF","AMF","WF","CF"])) specialAbilities.push("1-1 Scoring");
  }
       if (
    specialityMatch(specialitiesLC, ["aerial threat","strength"])
  ) {
    if (hasPosition(posArr, ["CF"])) specialAbilities.push("Post player");
  }
       if (
    ((attackPosition + comp) / 2 > 84) &&
    convertedPositions.some(p =>
      p.endsWith("*") &&
      ["SMF","AMF","WF","CF"].includes(p.replace("*",""))
    )
  ) {
    specialAbilities.push("Lines");
  }
       if (
    lshots>84
    || playstyleMatch(playstylesNoPlus, ["power shot"])
    || specialityMatch(specialitiesLC, ["distance shooter"])
  ) specialAbilities.push("Middle shooting");
       let hasSide = (
    (playstyleMatch(playstylesNoPlus, ["whipped pass"]) && hasPosition(posArr, ["SB","SMF","WF"]))
    || (specialityMatch(specialitiesLC, ["speedster"]) && hasPosition(posArr, ["SB","SMF","AMF","WF","CF"]))
    || (specialityMatch(specialitiesLC, ["crosser"]) && hasPosition(posArr, ["SB","SMF","WF"]))
  );
  let hasCentre = (
    playstyleMatch(playstylesNoPlus, ["bruiser","relentless"])
    || specialityMatch(specialitiesLC, ["playmaker"])
  ) && hasPosition(posArr, ["DMF","CMF","AMF","CF"]);
  if (hasCentre) {
    specialAbilities.push("Centre");
  } else if (hasSide) {
    specialAbilities.push("Side");
  }
       if (penalties>84) specialAbilities.push("Penalties");
       if (playstyleMatch(playstylesNoPlus, ["tiki taka","inventive","first touch"])) specialAbilities.push("1-Touch Pass");
       if (playstyleMatch(playstylesNoPlus, ["gamechanger","inventive"])) specialAbilities.push("Outside");
       if (
    defensiveAwareness>84
    || playstyleMatch(playstylesNoPlus, ["jockey"])
  ) specialAbilities.push("Marking");
       if (
    slidingTackle>81
    || playstyleMatch(playstylesNoPlus, ["slide tackle"])
    || specialityMatch(specialitiesLC, ["tackling"])
  ) specialAbilities.push("Sliding");
       if (
    ((inter+defensiveAwareness)/2>81)
    || playstyleMatch(playstylesNoPlus, ["intercept"])
    || specialityMatch(specialitiesLC, ["tackling"])
  ) specialAbilities.push("Covering");
       if (
    ((inter+defensiveAwareness)/2>81)
    || playstyleMatch(playstylesNoPlus, ["leadership"])
    || specialityMatch(specialitiesLC, ["tactician"])
  ) {
    if (hasPosition(posArr, ["CBT"])) specialAbilities.push("D-Line control");
  }
       if (playstyleMatch(playstylesNoPlus, ["footwork"])) specialAbilities.push("1-on-1 stopper");
       if (playstyleMatch(playstylesNoPlus, ["far reach"])) specialAbilities.push("Penalty stopper");
       if (!isGK && playstyleMatch(playstylesNoPlus, ["long throw","far throw"])) specialAbilities.push("Long Throw");
       // WEAK FOOT FREQUENCY
  let weakFootFreq;
  let wfacc = Number.isFinite(weakFootAcc) ? weakFootAcc : null;
  let sm = Number.isFinite(skillMoves) ? skillMoves : null;
       weakFootFreq = (wfacc !== null) ? wfacc : "—";
       if ((wf === 3 || wf === 4 || wf === 5) && Number.isInteger(weakFootFreq)) {
    if (sm === 1 || sm === 2) weakFootFreq -= 1;
    else if (sm === 3 || sm === 4) weakFootFreq += 1;
    else if (sm === 5) weakFootFreq += 2;
  }
       let hasGamechanger = playstylesLower.some(
    s => s.replace(' +', '+') === "gamechanger" || s.replace(' +', '+') === "gamechanger+"
  );
  if (hasGamechanger && Number.isInteger(weakFootFreq)) {
    weakFootFreq -= 1;
  }
       let hasTrivela = playstylesLower.some(
    s => s.replace(' +', '+') === "inventive" || s.replace(' +', '+') === "inventive+"
  );
  if (hasTrivela && Number.isInteger(weakFootFreq)) {
    weakFootFreq -= 1;
  }
       if (Number.isInteger(weakFootFreq)) {
    if (weakFootFreq < 1) weakFootFreq = 1;
    if (weakFootFreq > 8) weakFootFreq = 8;
  }
       let abilitiesMap = {
    "Dribbling": "Dribbling",
    "Tactical dribble": "Tactical Dribble",
    "Positioning": "Positioning",
    "Reaction": "Reaction",
    "Playmaking": "Playmaking",
    "Passing": "Passing",
    "Scoring": "Scoring",
    "1-1 Scoring": "1-1 Scoring",
    "Post player": "Post Player",
    "Lines": "Lines",
    "Middle shooting": "Middle Shooting",
    "Side": "Side",
    "Centre": "Centre",
    "Penalties": "Penalties",
    "1-Touch Pass": "1-Touch Pass",
    "Outside": "Outside",
    "Marking": "Marking",
    "Sliding": "Sliding",
    "Covering": "Covering",
    "D-Line control": "D-Line Control",
    "Penalty stopper": "Penalty Stopper",
    "1-on-1 stopper": "1-on-1 Stopper",
    "Long Throw": "Long Throw"
  };
       let skillsMap = [
    ['Attack', pesAttack],
    ['Defence', pesDefence],
    ['Balance', pesBalance],
    ['Stamina', pesStamina],
    ['Speed', pesTopSpeed],
    ['Acceleration', pesAcc],
    ['Response', pesResp],
    ['Agility', pesAgi],
    ['Dribble Accuracy', pesDribAcc],
    ['Dribble Speed', pesDribSpeed],
    ['Short Pass Accuracy', pesSPA],
    ['Short Pass Speed', pesSPS],
    ['Long Pass Accuracy', pesLPA],
    ['Long Pass Speed', pesLPS],
    ['Shot Accuracy', pesShotAcc],
    ['Shot Power', pesShotPw],
    ['Shot Technique', pesShotTech],
    ['Free Kick Accuracy', pesFK],
    ['Curling', pesCurling],
    ['Header', pesHeading],
    ['Jump', pesJump],
    ['Technique', pesTech],
    ['Aggression', pesAggr],
    ['Mentality', pesMent],
    ['GK Ability', pesGK],
    ['Teamwork', pesTeamwork]
  ];
       let abilitiesHtml = specialAbilities.map(ab => {
    let label = abilitiesMap[ab] || ab;
    return `<li><span>★</span> ${label}</li>`;
  }).join('');
       let skillsHtml = skillsMap.map(([label, val]) => {
    if (val === null || val === undefined || val === '—') return '';
    let cls = skillClass(val);
    return `
      <li>
        <span class="skill-label">${label}</span>
        <span class="${cls}">${val}</span>
      </li>`;
  }).join('');
       let positionsText = convertedPositions.join(', ');
  let positionsCopyText = convertedPositions.join(',');
  let shirtName = extractShirtName(jsonLd);
  let shirtNameCopy = (shirtName || '').replace(/\s+/g, '');
  let fullName = name || jsonLd.name || "—";
  let roleSide = side;
   // Build exact clipboard format
  var heightNum = getHeightNum(jsonLd.height);
  var weightNum = getWeightNum(jsonLd.weight);

  var copyLines = [];
  copyLines.push('Name: ' + fullName);
  copyLines.push('Shirt Name: ' + (shirtNameCopy || '—'));
  copyLines.push('Nationality: ' + nationality);
  copyLines.push('Age: ' + age);
  copyLines.push('Foot: ' + foot);
  copyLines.push('Side: ' + roleSide);
  copyLines.push('Positions: ' + positionsCopyText);
  copyLines.push('Injury Tolerance: ' + injuryTolerance);
  copyLines.push('');
  copyLines.push('APPEARANCE:');
  copyLines.push('Height: ' + (heightNum ? (heightNum + ' cm') : (jsonLd.height || '—')));
  copyLines.push('Weight: ' + (weightNum ? (weightNum + ' kg') : (jsonLd.weight || '—')));
  copyLines.push('');
  copyLines.push('STATS:');
  copyLines.push('Attack: ' + pesAttack);
  copyLines.push('Defence: ' + pesDefence);
  copyLines.push('Balance: ' + pesBalance);
  copyLines.push('Stamina: ' + pesStamina);
  copyLines.push('Top Speed: ' + pesTopSpeed);
  copyLines.push('Acceleration: ' + pesAcc);
  copyLines.push('Response: ' + pesResp);
  copyLines.push('Agility: ' + pesAgi);
  copyLines.push('Dribble Accuracy: ' + pesDribAcc);
  copyLines.push('Dribble Speed: ' + pesDribSpeed);
  copyLines.push('Short Pass Accuracy: ' + pesSPA);
  copyLines.push('Short Pass Speed: ' + pesSPS);
  copyLines.push('Long Pass Accuracy: ' + pesLPA);
  copyLines.push('Long Pass Speed: ' + pesLPS);
  copyLines.push('Shot Accuracy: ' + pesShotAcc);
  copyLines.push('Shot Power: ' + pesShotPw);
  copyLines.push('Shot Technique: ' + pesShotTech);
  copyLines.push('Free Kick Accuracy: ' + pesFK);
  copyLines.push('Curling: ' + pesCurling);
  copyLines.push('Header: ' + pesHeading);
  copyLines.push('Jump: ' + pesJump);
  copyLines.push('Technique: ' + pesTech);
  copyLines.push('Aggression: ' + pesAggr);
  copyLines.push('Mentality: ' + pesMent);
  copyLines.push('Keeper Skills: ' + pesGK);
  copyLines.push('Teamwork: ' + pesTeamwork);
  copyLines.push('Consistency: ' + consistency);
  copyLines.push('Condition/Fitness: ' + condition);
  copyLines.push('Weak Foot Accuracy: ' + weakFootAcc);
  copyLines.push('Weak Foot Frequency: ' + weakFootFreq);
  copyLines.push('');
  copyLines.push('SPECIAL ABILITIES:');
  specialAbilities.forEach(function(ab){
    var label = abilitiesMap[ab] || ab;
    copyLines.push('* ' + label);
  });
  copyLines.push('');
  var copyText = copyLines.join('\n');


  var basePayload = buildBasePayload({
    url: url,
    fullName: fullName,
    nationality: nationality,
    age: age,
    jsonLd: jsonLd,
    foot: foot,
    roleSide: roleSide,
    weakFootAcc: weakFootAcc,
    weakFootFreq: weakFootFreq,
    consistency: consistency,
    condition: condition,
    injuryTolerance: injuryTolerance,
    convertedPositions: convertedPositions,
    specialAbilities: specialAbilities,
    playerValueRaw: playerValueRaw,
    pesAttack: pesAttack,
    pesDefence: pesDefence,
    pesBalance: pesBalance,
    pesStamina: pesStamina,
    pesTopSpeed: pesTopSpeed,
    pesAcc: pesAcc,
    pesResp: pesResp,
    pesAgi: pesAgi,
    pesDribAcc: pesDribAcc,
    pesDribSpeed: pesDribSpeed,
    pesSPA: pesSPA,
    pesSPS: pesSPS,
    pesLPA: pesLPA,
    pesLPS: pesLPS,
    pesShotAcc: pesShotAcc,
    pesShotPw: pesShotPw,
    pesShotTech: pesShotTech,
    pesFK: pesFK,
    pesCurling: pesCurling,
    pesHeading: pesHeading,
    pesJump: pesJump,
    pesTech: pesTech,
    pesAggr: pesAggr,
    pesMent: pesMent,
    pesGK: pesGK,
    pesTeamwork: pesTeamwork
  });

  return {
    // raw
    url: url,
    html: html,
    jsonLd: jsonLd,
    playerValueRaw: playerValueRaw,

    // display + render helpers
    fullName: fullName,
    name: name,
    shirtName: shirtName,
    nationality: nationality,
    age: age,
    foot: foot,
    injuryTolerance: injuryTolerance,
    roleSide: roleSide,
    positionsText: positionsText,
    convertedPositions: convertedPositions,
    positionsCopyText: positionsCopyText,
    skillsMap: skillsMap,
    specialAbilities: specialAbilities,
    abilitiesMap: abilitiesMap,
    abilitiesHtml: abilitiesHtml,

    playerPhotoSrc: playerPhotoSrc,
    playerPhotoDisplaySrc: playerPhotoDisplaySrc,
    clubLogoSrc: clubLogoSrc,

    weakFootAcc: weakFootAcc,
    weakFootFreq: weakFootFreq,
    consistency: consistency,
    condition: condition,

    // for clipboard
    copyText: copyText,

    // for DB (draft)
    basePayload: basePayload
  };
}

window.PM5Converter = {
  convertFromHtml: convertFromHtml,
  extractPlayerValue: extractPlayerValue,
  parseValue: parseValue
};

})();