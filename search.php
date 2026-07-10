<?php
require_once 'includes/auth.php';     // сессия + $pdo
require_once 'includes/db_old.php';   // $db (mysql_*)
require_once 'includes/helpers.php';
require_once 'includes/flag_helpers.php';
require_once 'includes/money_helpers.php';

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

// ── Справочники ──────────────────────────────────────────────
$SKILLS = array(
    'attack'=>'Attack','defence'=>'Defence','balance'=>'Balance','stamina'=>'Stamina',
    'speed'=>'Speed','acceleration'=>'Acceleration','response'=>'Response','agility'=>'Agility',
    'dribble_accuracy'=>'Dribble Accuracy','dribble_speed'=>'Dribble Speed',
    'short_pass_accuracy'=>'Short Pass Accuracy','short_pass_speed'=>'Short Pass Speed',
    'long_pass_accuracy'=>'Long Pass Accuracy','long_pass_speed'=>'Long Pass Speed',
    'shot_accuracy'=>'Shot Accuracy','shot_power'=>'Shot Power','shot_technique'=>'Shot Technique',
    'free_kick'=>'Free Kick Accuracy','curling'=>'Curling','header'=>'Header','jump'=>'Jump',
    'technique'=>'Technique','aggression'=>'Aggression','mentality'=>'Mentality',
    'gk_ability'=>'GK Ability','teamwork'=>'Teamwork'
);

$ABILITIES = array(
    'dribbling'=>'Dribbling','tactical_dribble'=>'Tactical Dribble','positioning'=>'Positioning',
    'reaction'=>'Reaction','playmaking'=>'Playmaking','passing'=>'Passing','scoring'=>'Scoring',
    'one_on_one'=>'1-on-1 Scoring','post_player'=>'Post Player','lines'=>'Lines',
    'middle_shooting'=>'Middle Shooting','side'=>'Side','centre'=>'Centre',
    'penalties'=>'Penalties','one_touch_pass'=>'One-touch Pass','outside'=>'Outside',
    'marking'=>'Marking','sliding'=>'Sliding','covering'=>'Covering',
    'd_line_control'=>'D-Line Control','penalty_stopper'=>'Penalty Stopper',
    'one_on_one_stopper'=>'1-on-1 Stopper','long_throw'=>'Long Throw'
);

// Канонический порядок позиций (для сортировки чекбоксов GK→DEF→MID→ATT)
$POS_ORDER = array('GK','CWP','CBT','CB','SB','DMF','WB','DM','CMF','CM','SMF','SM','AMF','AM','WF','WG','SS','CF');

// ── Значения фильтров из GET ─────────────────────────────────
$f_name    = isset($_GET['name']) ? trim($_GET['name']) : '';
$f_pos     = isset($_GET['pos']) && is_array($_GET['pos']) ? $_GET['pos'] : array();
$f_age_min = isset($_GET['age_min']) ? intval($_GET['age_min']) : 0;
$f_age_max = isset($_GET['age_max']) ? intval($_GET['age_max']) : 0;
$f_nat     = isset($_GET['nationality']) ? trim($_GET['nationality']) : '';
$f_foot    = isset($_GET['foot']) ? trim($_GET['foot']) : '';
$f_side    = isset($_GET['side']) ? trim($_GET['side']) : '';
$f_injury  = isset($_GET['injury']) ? trim($_GET['injury']) : '';
$f_h_min   = isset($_GET['height_min']) ? intval($_GET['height_min']) : 0;
$f_h_max   = isset($_GET['height_max']) ? intval($_GET['height_max']) : 0;
$f_w_min   = isset($_GET['weight_min']) ? intval($_GET['weight_min']) : 0;
$f_w_max   = isset($_GET['weight_max']) ? intval($_GET['weight_max']) : 0;
$f_sal_min = isset($_GET['salary_min']) && $_GET['salary_min'] !== '' ? floatval($_GET['salary_min']) : null;
$f_sal_max = isset($_GET['salary_max']) && $_GET['salary_max'] !== '' ? floatval($_GET['salary_max']) : null;
$f_club    = isset($_GET['club']) ? trim($_GET['club']) : '';

// ── Сортировка результатов (whitelist колонок против инъекции) ─
$SORT_FIELDS = array(
    'name'   => array('col' => 'p.name',   'label' => 'Имя'),
    'age'    => array('col' => 'p.age',    'label' => 'Возраст'),
    'salary' => array('col' => 'p.salary', 'label' => 'Зарплата'),
);
$f_sort = (isset($_GET['sort']) && isset($SORT_FIELDS[$_GET['sort']])) ? (string)$_GET['sort'] : 'name';
$f_dir  = (isset($_GET['dir']) && strtolower($_GET['dir']) === 'desc') ? 'desc' : 'asc';

$f_skill     = isset($_GET['skill']) && is_array($_GET['skill']) ? $_GET['skill'] : array();
$f_skill_min = isset($_GET['skill_min']) && is_array($_GET['skill_min']) ? $_GET['skill_min'] : array();
$f_abilities = isset($_GET['ability']) && is_array($_GET['ability']) ? $_GET['ability'] : array();

$searched = isset($_GET['go']);

// ── Позиции: группируем коски из БД по отображаемой подписи ──
// (pm5_display_position схлопывает CWP/CBT → CB и т.п., поэтому один
//  чекбокс-подпись может покрывать несколько «сырых» кодов позиции)
$pos_groups = array(); // подпись => [сырые коды]
$pr = mysql_query("SELECT DISTINCT position FROM players WHERE position IS NOT NULL AND position <> ''", $db);
if ($pr) {
    while ($r = mysql_fetch_assoc($pr)) {
        $code = $r['position'];
        $disp = pm5_display_position($code);
        if (!isset($pos_groups[$disp])) { $pos_groups[$disp] = array(); }
        $pos_groups[$disp][] = $code;
    }
}
// Упорядочиваем подписи по канону GK→ATT
uksort($pos_groups, function ($a, $b) use ($pos_groups, $POS_ORDER) {
    $rank = function ($disp) use ($pos_groups, $POS_ORDER) {
        $min = 999;
        foreach ($pos_groups[$disp] as $c) {
            $i = array_search($c, $POS_ORDER);
            if ($i !== false && $i < $min) { $min = $i; }
        }
        return $min;
    };
    $ra = $rank($a); $rb = $rank($b);
    if ($ra === $rb) return strcmp($a, $b);
    return $ra - $rb;
});

// ── Построение условий ───────────────────────────────────────
$where = array();

if ($f_name !== '') {
    $where[] = "p.name LIKE '" . mysql_real_escape_string('%' . $f_name . '%', $db) . "'";
}
if (!empty($f_pos)) {
    $codes = array();
    foreach ($f_pos as $disp) {
        $disp = (string)$disp;
        if (isset($pos_groups[$disp])) {
            foreach ($pos_groups[$disp] as $c) {
                $codes[] = "'" . mysql_real_escape_string($c, $db) . "'";
            }
        }
    }
    if (!empty($codes)) {
        $where[] = "p.position IN (" . implode(',', $codes) . ")";
    }
}
if ($f_age_min > 0) { $where[] = "p.age >= " . intval($f_age_min); }
if ($f_age_max > 0) { $where[] = "p.age <= " . intval($f_age_max); }
if ($f_nat !== '')  { $where[] = "p.nationality = '" . mysql_real_escape_string($f_nat, $db) . "'"; }
if ($f_foot !== '') { $where[] = "p.foot_side = '" . mysql_real_escape_string($f_foot, $db) . "'"; }
if ($f_side !== '') { $where[] = "p.pitch_side = '" . mysql_real_escape_string($f_side, $db) . "'"; }
if ($f_injury !== '') { $where[] = "p.injury = '" . mysql_real_escape_string($f_injury, $db) . "'"; }
if ($f_h_min > 0) { $where[] = "p.height >= " . intval($f_h_min); }
if ($f_h_max > 0) { $where[] = "p.height <= " . intval($f_h_max); }
if ($f_w_min > 0) { $where[] = "p.weight >= " . intval($f_w_min); }
if ($f_w_max > 0) { $where[] = "p.weight <= " . intval($f_w_max); }
if ($f_sal_min !== null) { $where[] = "p.salary >= " . intval(round($f_sal_min * 1000000)); }
if ($f_sal_max !== null) { $where[] = "p.salary <= " . intval(round($f_sal_max * 1000000)); }
if ($f_club === 'free') {
    $where[] = "(p.club_id IS NULL OR p.club_id = 0)";
} elseif ($f_club !== '' && ctype_digit($f_club)) {
    $where[] = "p.club_id = " . intval($f_club);
}

// Скиллы (конструктор условий) — параллельные массивы skill[] / skill_min[]
$skill_conditions = array(); // для повторного рендера формы
foreach ($f_skill as $i => $sk) {
    $sk = (string)$sk;
    $mn = isset($f_skill_min[$i]) ? $f_skill_min[$i] : '';
    if ($sk === '' || !isset($SKILLS[$sk]) || $mn === '' || !is_numeric($mn)) {
        continue;
    }
    $mn_i = intval($mn);
    $skill_conditions[] = array('skill' => $sk, 'min' => $mn_i);
    $where[] = "p.`$sk` >= " . $mn_i; // имя колонки из whitelist ($SKILLS)
}

// Спец-умения
$selected_abilities = array();
foreach ($f_abilities as $col) {
    $col = (string)$col;
    if (isset($ABILITIES[$col])) {
        $selected_abilities[$col] = true;
        $where[] = "p.`$col` > 0"; // имя колонки из whitelist ($ABILITIES)
    }
}

// ── Запрос ───────────────────────────────────────────────────
$results = array();
$too_many = false;
$RESULT_LIMIT = 100;
if ($searched) {
    $sql = "SELECT p.id, p.name, p.position, p.age, p.nationality, p.foot_side, p.pitch_side,
                   p.salary, p.id_sofifa, c.name AS club_name
            FROM players p
            LEFT JOIN clubs c ON c.id = p.club_id";
    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $order_col = $SORT_FIELDS[$f_sort]['col'];
    $order_dir = ($f_dir === 'desc') ? 'DESC' : 'ASC';
    $order_sql = $order_col . ' ' . $order_dir;
    if ($f_sort !== 'name') { $order_sql .= ', p.name ASC'; } // стабильный вторичный ключ
    $sql .= " ORDER BY " . $order_sql . " LIMIT " . ($RESULT_LIMIT + 1);
    $res = mysql_query($sql, $db);
    if ($res) {
        while ($row = mysql_fetch_assoc($res)) {
            $results[] = $row;
        }
    }
    if (count($results) > $RESULT_LIMIT) {
        $too_many = true;
        array_pop($results);
    }
}

// ── Справочники для селектов ─────────────────────────────────
$nat_options = array();
$nr = mysql_query("SELECT DISTINCT nationality FROM players WHERE nationality IS NOT NULL AND nationality <> '' ORDER BY nationality ASC", $db);
if ($nr) { while ($r = mysql_fetch_assoc($nr)) { $nat_options[] = $r['nationality']; } }

$foot_options = array();
$fr = mysql_query("SELECT DISTINCT foot_side FROM players WHERE foot_side IS NOT NULL AND foot_side <> '' ORDER BY foot_side ASC", $db);
if ($fr) { while ($r = mysql_fetch_assoc($fr)) { $foot_options[] = $r['foot_side']; } }

$side_options = array();
$sr = mysql_query("SELECT DISTINCT pitch_side FROM players WHERE pitch_side IS NOT NULL AND pitch_side <> '' ORDER BY pitch_side ASC", $db);
if ($sr) { while ($r = mysql_fetch_assoc($sr)) { $side_options[] = $r['pitch_side']; } }

$injury_options = array();
$ir = mysql_query("SELECT DISTINCT injury FROM players WHERE injury IS NOT NULL AND injury <> '' ORDER BY injury ASC", $db);
if ($ir) { while ($r = mysql_fetch_assoc($ir)) { $injury_options[] = $r['injury']; } }

$club_options = array();
$cr = mysql_query("SELECT id, name FROM clubs ORDER BY name ASC", $db);
if ($cr) { while ($r = mysql_fetch_assoc($cr)) { $club_options[] = $r; } }

function sr_photo($player) {
    if (!empty($player['id_sofifa']) && strlen((string)$player['id_sofifa']) >= 4) {
        $sf = str_pad((string)$player['id_sofifa'], 6, '0', STR_PAD_LEFT);
        return "draft.php?img=1&url=" . urlencode("https://cdn.sofifa.net/players/" . substr($sf, 0, 3) . "/" . substr($sf, 3) . "/26_120.png");
    }
    if (file_exists('img/players/' . intval($player['id']) . '.png')) {
        return "img/players/" . intval($player['id']) . ".png";
    }
    return "img/players/default.png";
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Поиск игроков — PM5</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
  --bg0:#070A0F; --bg1:#0B1220; --text-main:#EAF1FF; --text-muted:#8FA3C7;
  --accent:#b5ff3b; --stroke:rgba(31,42,64,.75); --stroke2:rgba(255,255,255,.06);
  --font-mono:'JetBrains Mono',ui-monospace,monospace;
}
*{box-sizing:border-box;}
body{
  margin:0;min-height:100vh;font-family:'Segoe UI',system-ui,Arial,sans-serif;color:var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.07), transparent 60%),
    radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.07), transparent 60%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  padding:24px;
}
a{color:inherit;text-decoration:none;}
.wrap{max-width:1100px;margin:0 auto;}
.page-title{font-size:24px;font-weight:900;letter-spacing:.3px;margin:6px 0 18px;display:flex;align-items:center;gap:10px;}
.page-title i{color:var(--accent);}
.card{
  background:linear-gradient(180deg, rgba(14,22,37,.88), rgba(10,16,28,.88));
  border:1px solid var(--stroke);border-radius:16px;padding:20px;margin-bottom:18px;
  box-shadow:0 20px 60px rgba(0,0,0,.4);
}
.section-title{font-size:12px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--accent);margin:0 0 12px;}
.section + .section{margin-top:18px;padding-top:18px;border-top:1px solid var(--stroke2);}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;}
.field label{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin-bottom:5px;}
.input, select.input{
  width:100%;padding:9px 11px;border-radius:10px;border:1px solid var(--stroke);
  background:rgba(5,10,18,.55);color:var(--text-main);font-size:14px;outline:none;transition:.15s;
}
.input:focus{border-color:rgba(182,255,59,.6);box-shadow:0 0 0 3px rgba(182,255,59,.13);}
.range{display:flex;gap:8px;align-items:center;}
.range .input{width:100%;}
.range span{color:var(--text-muted);font-size:13px;}
/* skill builder */
.skill-rows{display:flex;flex-direction:column;gap:8px;}
.skill-row{display:flex;gap:8px;align-items:center;}
.skill-row select{flex:1;min-width:0;}
.skill-row .skill-min{width:90px;flex:0 0 auto;}
.skill-ge{color:var(--text-muted);font-weight:700;}
.icon-btn{
  flex:0 0 auto;width:34px;height:34px;border-radius:9px;border:1px solid var(--stroke);
  background:rgba(255,255,255,.03);color:var(--text-muted);cursor:pointer;font-size:13px;
  display:inline-flex;align-items:center;justify-content:center;transition:.15s;
}
.icon-btn:hover{border-color:rgba(255,77,109,.4);color:#ff8080;}
.add-btn{
  margin-top:10px;display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border-radius:10px;
  border:1px dashed rgba(182,255,59,.4);background:rgba(182,255,59,.05);color:var(--accent);
  font-weight:700;font-size:13px;cursor:pointer;transition:.15s;
}
.add-btn:hover{background:rgba(182,255,59,.1);border-style:solid;}
/* abilities checkboxes */
.abil-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:6px 14px;}
.abil-item{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text-main);cursor:pointer;padding:3px 0;}
.abil-item input{accent-color:var(--accent);width:15px;height:15px;}
/* actions */
.form-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:6px;}
.btn{
  display:inline-flex;align-items:center;gap:8px;padding:11px 20px;border-radius:12px;border:1px solid rgba(182,255,59,.4);
  background:linear-gradient(180deg, rgba(182,255,59,.22), rgba(182,255,59,.12));color:#EAF1FF;font-weight:800;font-size:14px;cursor:pointer;transition:.15s;
}
.btn:hover{transform:translateY(-1px);box-shadow:0 0 24px rgba(182,255,59,.14);}
.btn-ghost{border-color:var(--stroke);background:rgba(255,255,255,.03);color:var(--text-muted);}
.btn-ghost:hover{box-shadow:none;color:var(--text-main);}
/* results */
.results-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:14px;flex-wrap:wrap;}
.results-count{font-size:13px;color:var(--text-muted);}
.results-sort{display:flex;align-items:center;gap:8px;}
.results-sort label{font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);}
.results-sort select.input{width:auto;padding:6px 28px 6px 10px;font-size:13px;}
.squad-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(165px,1fr));gap:12px;}
.pcard{background:rgba(16,19,32,.5);border:1px solid var(--stroke2);border-radius:14px;padding:14px 12px 12px;display:flex;flex-direction:column;align-items:center;transition:border-color .2s, transform .2s;}
.pcard:hover{border-color:rgba(181,255,59,.25);transform:translateY(-2px);}
.pcard-photo{width:104px;height:104px;object-fit:contain;background:transparent;display:block;}
.pcard-name{margin-top:8px;font-size:14px;font-weight:700;text-align:center;line-height:1.2;}
.pcard-name:hover{color:var(--accent);}
.pcard-info{margin-top:10px;width:100%;display:flex;flex-direction:column;gap:2px;}
.pcard-row{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:3px 0;border-bottom:1px solid rgba(255,255,255,.03);}
.pcard-row:last-child{border-bottom:none;}
.pcard-k{color:var(--text-muted);text-transform:uppercase;font-size:9.5px;letter-spacing:.05em;}
.pcard-v{font-weight:700;font-size:12px;text-align:right;}
.empty{padding:30px;text-align:center;color:var(--text-muted);font-size:14px;}
.back-link{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--text-muted);margin-bottom:14px;}
.back-link:hover{color:var(--accent);}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>

<div class="wrap">
  <a class="back-link" href="home.php"><i class="fas fa-arrow-left"></i> Главная</a>
  <div class="page-title"><i class="fas fa-magnifying-glass"></i> Поиск игроков</div>

  <form method="get" action="search.php" id="searchForm">
    <input type="hidden" name="go" value="1">
    <div class="card">
      <!-- Основные фильтры -->
      <div class="section">
        <div class="section-title">Основное</div>
        <div class="grid">
          <div class="field">
            <label>Имя</label>
            <input class="input" type="text" name="name" value="<?php echo htmlspecialchars($f_name, ENT_QUOTES, 'UTF-8'); ?>" placeholder="фамилия...">
          </div>
          <div class="field">
            <label>Возраст</label>
            <div class="range">
              <input class="input" type="number" name="age_min" min="14" max="50" value="<?php echo $f_age_min > 0 ? intval($f_age_min) : ''; ?>" placeholder="от">
              <span>—</span>
              <input class="input" type="number" name="age_max" min="14" max="50" value="<?php echo $f_age_max > 0 ? intval($f_age_max) : ''; ?>" placeholder="до">
            </div>
          </div>
          <div class="field">
            <label>Национальность</label>
            <select class="input" name="nationality">
              <option value="">Любая</option>
              <?php foreach ($nat_options as $nat): ?>
                <option value="<?php echo htmlspecialchars($nat, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $f_nat === $nat ? 'selected' : ''; ?>><?php echo htmlspecialchars($nat); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Нога</label>
            <select class="input" name="foot">
              <option value="">Любая</option>
              <?php foreach ($foot_options as $opt): ?>
                <option value="<?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $f_foot === $opt ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Сторона</label>
            <select class="input" name="side">
              <option value="">Любая</option>
              <?php foreach ($side_options as $opt): ?>
                <option value="<?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $f_side === $opt ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Травма</label>
            <select class="input" name="injury">
              <option value="">Любая</option>
              <?php foreach ($injury_options as $opt): ?>
                <option value="<?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $f_injury === $opt ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Рост (см)</label>
            <div class="range">
              <input class="input" type="number" name="height_min" min="140" max="220" value="<?php echo $f_h_min > 0 ? intval($f_h_min) : ''; ?>" placeholder="от">
              <span>—</span>
              <input class="input" type="number" name="height_max" min="140" max="220" value="<?php echo $f_h_max > 0 ? intval($f_h_max) : ''; ?>" placeholder="до">
            </div>
          </div>
          <div class="field">
            <label>Вес (кг)</label>
            <div class="range">
              <input class="input" type="number" name="weight_min" min="40" max="120" value="<?php echo $f_w_min > 0 ? intval($f_w_min) : ''; ?>" placeholder="от">
              <span>—</span>
              <input class="input" type="number" name="weight_max" min="40" max="120" value="<?php echo $f_w_max > 0 ? intval($f_w_max) : ''; ?>" placeholder="до">
            </div>
          </div>
          <div class="field">
            <label>Зарплата (млн)</label>
            <div class="range">
              <input class="input" type="number" step="0.1" min="0" name="salary_min" value="<?php echo $f_sal_min !== null ? htmlspecialchars((string)$f_sal_min) : ''; ?>" placeholder="от">
              <span>—</span>
              <input class="input" type="number" step="0.1" min="0" name="salary_max" value="<?php echo $f_sal_max !== null ? htmlspecialchars((string)$f_sal_max) : ''; ?>" placeholder="до">
            </div>
          </div>
          <div class="field">
            <label>Клуб</label>
            <select class="input" name="club">
              <option value="">Любой</option>
              <option value="free" <?php echo $f_club === 'free' ? 'selected' : ''; ?>>Свободные агенты</option>
              <?php foreach ($club_options as $cl): ?>
                <option value="<?php echo intval($cl['id']); ?>" <?php echo ($f_club !== '' && intval($f_club) === intval($cl['id'])) ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <?php if (!empty($pos_groups)): ?>
        <div class="field" style="margin-top:14px;">
          <label>Позиция</label>
          <div class="abil-grid">
            <?php foreach ($pos_groups as $disp => $codes): ?>
              <label class="abil-item">
                <input type="checkbox" name="pos[]" value="<?php echo htmlspecialchars($disp, ENT_QUOTES, 'UTF-8'); ?>" <?php echo in_array($disp, $f_pos, true) ? 'checked' : ''; ?>>
                <?php echo htmlspecialchars($disp); ?>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <!-- Скиллы -->
      <div class="section">
        <div class="section-title">Скиллы (не ниже значения)</div>
        <div class="skill-rows" id="skillRows">
          <?php
            $render_rows = !empty($skill_conditions) ? $skill_conditions : array(array('skill' => '', 'min' => ''));
            foreach ($render_rows as $cond):
          ?>
          <div class="skill-row">
            <select class="input" name="skill[]">
              <option value="">— скилл —</option>
              <?php foreach ($SKILLS as $sk => $lbl): ?>
                <option value="<?php echo $sk; ?>" <?php echo $cond['skill'] === $sk ? 'selected' : ''; ?>><?php echo htmlspecialchars($lbl); ?></option>
              <?php endforeach; ?>
            </select>
            <span class="skill-ge">&ge;</span>
            <input class="input skill-min" type="number" name="skill_min[]" min="1" max="99" value="<?php echo $cond['min'] !== '' ? intval($cond['min']) : ''; ?>" placeholder="80">
            <button type="button" class="icon-btn" onclick="this.parentNode.remove()" title="Удалить"><i class="fas fa-xmark"></i></button>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="add-btn" id="addSkillBtn"><i class="fas fa-plus"></i> Добавить условие</button>

        <!-- шаблон строки для JS -->
        <template id="skillRowTpl">
          <div class="skill-row">
            <select class="input" name="skill[]">
              <option value="">— скилл —</option>
              <?php foreach ($SKILLS as $sk => $lbl): ?>
                <option value="<?php echo $sk; ?>"><?php echo htmlspecialchars($lbl); ?></option>
              <?php endforeach; ?>
            </select>
            <span class="skill-ge">&ge;</span>
            <input class="input skill-min" type="number" name="skill_min[]" min="1" max="99" placeholder="80">
            <button type="button" class="icon-btn" onclick="this.parentNode.remove()" title="Удалить"><i class="fas fa-xmark"></i></button>
          </div>
        </template>
      </div>

      <!-- Спец-умения -->
      <div class="section">
        <div class="section-title">Спец-умения (★)</div>
        <div class="abil-grid">
          <?php foreach ($ABILITIES as $col => $lbl): ?>
            <label class="abil-item">
              <input type="checkbox" name="ability[]" value="<?php echo $col; ?>" <?php echo isset($selected_abilities[$col]) ? 'checked' : ''; ?>>
              <?php echo htmlspecialchars($lbl); ?>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="form-actions">
        <button class="btn" type="submit" name="go" value="1"><i class="fas fa-magnifying-glass"></i> Найти</button>
        <a class="btn btn-ghost" href="search.php">Сбросить</a>
      </div>
    </div>
  </form>

  <?php if ($searched): ?>
  <div class="card">
    <div class="results-head">
      <div class="section-title" style="margin:0;">Результаты</div>
      <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <div class="results-count">
          <?php
            if ($too_many) {
                echo 'Показаны первые ' . $RESULT_LIMIT . ' — уточните фильтры';
            } else {
                echo 'Найдено: ' . count($results);
            }
          ?>
        </div>
        <div class="results-sort">
          <label for="sortBy">Сортировка</label>
          <select class="input" id="sortBy" name="sort" form="searchForm" onchange="this.form.submit()">
            <?php foreach ($SORT_FIELDS as $key => $meta): ?>
              <option value="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $f_sort === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($meta['label']); ?></option>
            <?php endforeach; ?>
          </select>
          <select class="input" id="sortDir" name="dir" form="searchForm" onchange="this.form.submit()">
            <option value="asc" <?php echo $f_dir === 'asc' ? 'selected' : ''; ?>>&uarr; по возрастанию</option>
            <option value="desc" <?php echo $f_dir === 'desc' ? 'selected' : ''; ?>>&darr; по убыванию</option>
          </select>
        </div>
      </div>
    </div>

    <?php if (empty($results)): ?>
      <div class="empty">Игроки по заданным фильтрам не найдены.</div>
    <?php else: ?>
      <div class="squad-grid">
        <?php foreach ($results as $player): ?>
          <div class="pcard">
            <a href="player.php?id=<?php echo intval($player['id']); ?>" style="line-height:0;">
              <img class="pcard-photo" src="<?php echo htmlspecialchars(sr_photo($player)); ?>" alt="<?php echo htmlspecialchars($player['name'], ENT_QUOTES, 'UTF-8'); ?>">
            </a>
            <a class="pcard-name" href="player.php?id=<?php echo intval($player['id']); ?>"><?php echo htmlspecialchars($player['name']); ?></a>
            <div class="pcard-info">
              <div class="pcard-row"><span class="pcard-k">Позиция</span><span class="pcard-v"><?php echo htmlspecialchars(pm5_display_position($player['position'])); ?></span></div>
              <div class="pcard-row"><span class="pcard-k">Возраст</span><span class="pcard-v"><?php echo intval($player['age']); ?></span></div>
              <div class="pcard-row"><span class="pcard-k">Нация</span><span class="pcard-v"><?php echo pm5_flag_html($player['nationality'], 'sm'); ?></span></div>
              <div class="pcard-row"><span class="pcard-k">Клуб</span><span class="pcard-v" style="font-weight:600;font-size:11px;max-width:95px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo htmlspecialchars($player['club_name'] !== null ? $player['club_name'] : '—'); ?></span></div>
              <div class="pcard-row"><span class="pcard-k">Зарплата</span><span class="pcard-v"><?php echo pm5_format_salary($player['salary']); ?></span></div>
              <div class="pcard-row"><span class="pcard-k">Выкуп</span><span class="pcard-v"><?php echo pm5_format_millions_precise(intval($player['salary']) * 15); ?> млн</span></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<script>
document.getElementById('addSkillBtn').addEventListener('click', function() {
  var tpl = document.getElementById('skillRowTpl');
  var clone = tpl.content.cloneNode(true);
  document.getElementById('skillRows').appendChild(clone);
});
</script>
</body>
</html>
