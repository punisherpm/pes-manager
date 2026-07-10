<?php
header('Content-Type: text/html; charset=UTF-8');
require_once 'includes/auth.php';
require_once 'includes/db_old.php';
require_once 'includes/db.php';
require_once 'includes/money_helpers.php';
require_once 'includes/rating_helpers.php';
require_once 'includes/national_team_helpers.php';

if (!is_logged_in()) {
    header("Location: index.php");
    exit;
}

$self_id   = intval($_SESSION['user']['id']);
$self_club = intval($_SESSION['user']['club_id']);

$pw_error   = '';
$pw_success = '';
$tz_error   = '';
$tz_success = '';

// --- Смена часового пояса (только для своего профиля) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_timezone') {
    $new_tz = isset($_POST['timezone']) ? trim($_POST['timezone']) : '';
    if (!pm5_is_valid_timezone($new_tz)) {
        $tz_error = 'Выбран недопустимый часовой пояс.';
    } else {
        $upd = $pdo->prepare("UPDATE users SET timezone = ? WHERE id = ?");
        $upd->execute(array($new_tz, $self_id));
        $_SESSION['user']['timezone'] = $new_tz;
        $tz_success = 'Часовой пояс сохранён.';
    }
}

// --- Смена пароля (только для своего профиля) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
    $current = isset($_POST['current_password']) ? $_POST['current_password'] : '';
    $new     = isset($_POST['new_password'])     ? $_POST['new_password']     : '';
    $confirm = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';

    if (strlen($new) < 6) {
        $pw_error = 'Минимальная длина пароля — 6 символов.';
    } elseif ($new !== $confirm) {
        $pw_error = 'Новый пароль и подтверждение не совпадают.';
    } else {
        $stmt = $pdo->prepare("SELECT password, salt FROM users WHERE id = ?");
        $stmt->execute(array($self_id));
        $user_row = $stmt->fetch();

        if ($user_row && md5(md5($current) . $user_row['salt']) === $user_row['password']) {
            $new_hash = md5(md5($new) . $user_row['salt']);
            $upd = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $upd->execute(array($new_hash, $self_id));
            $pw_success = 'Пароль успешно изменён.';
        } else {
            $pw_error = 'Неверный текущий пароль.';
        }
    }
}

// --- Отставка: увольнение из клуба (только свой профиль) ---
$resign_error   = '';
$resign_success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'resign_club') {
    require_once 'includes/notification_helpers.php';
    if ($self_club <= 0) {
        $resign_error = 'Вы не привязаны к клубу.';
    } else {
        // Нельзя уйти, оставив клубу «хвосты» на рынке: деньги зарезервированы
        // по ставкам, лоты без продавца зависнут.
        $blocks = array();

        $r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_listings WHERE seller_id = $self_id AND active = 1", $db);
        if ($r && ($row = mysql_fetch_assoc($r)) && (int)$row['cnt'] > 0) $blocks[] = 'активные лоты на трансферном рынке';

        $r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_listings WHERE current_bidder_id = $self_id AND active = 1", $db);
        if ($r && ($row = mysql_fetch_assoc($r)) && (int)$row['cnt'] > 0) $blocks[] = 'активные ставки на чужие лоты';

        $r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loan_listings WHERE status = 'active' AND (lender_user_id = $self_id OR current_bidder_user_id = $self_id)", $db);
        if ($r && ($row = mysql_fetch_assoc($r)) && (int)$row['cnt'] > 0) $blocks[] = 'активные арендные лоты или ставки';

        $r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_exchanges WHERE status = 'pending' AND (club_from_id = $self_club OR club_to_id = $self_club)", $db);
        if ($r && ($row = mysql_fetch_assoc($r)) && (int)$row['cnt'] > 0) $blocks[] = 'незавершённые предложения обмена';

        if ($blocks) {
            $resign_error = 'Сначала завершите или отмените: ' . implode(', ', $blocks) . '.';
        } else {
            $left_club_name = '';
            $cn_res = mysql_query("SELECT name FROM clubs WHERE id = $self_club LIMIT 1", $db);
            if ($cn_res && ($cn_row = mysql_fetch_assoc($cn_res))) $left_club_name = $cn_row['name'];

            // Та же последовательность, что при снятии тренера админом (admin/assign_manager.php)
            $res1 = mysql_query("UPDATE clubs SET manager_id = 0 WHERE id = $self_club AND manager_id = $self_id", $db);
            $res2 = mysql_query("UPDATE users SET club_id = NULL WHERE id = $self_id", $db);

            if ($res1 && $res2) {
                $close = $pdo->prepare("
                    UPDATE manager_contracts
                    SET ended_at = NOW()
                    WHERE club_id = ? AND user_id = ? AND ended_at IS NULL
                ");
                $close->execute(array($self_club, $self_id));

                // Уведомляем админов — клуб остался без тренера
                $adm_res = mysql_query("SELECT id FROM users WHERE role = 'admin'", $db);
                while ($adm_res && ($adm = mysql_fetch_assoc($adm_res))) {
                    pm5_add_notification($db, $adm['id'], 'resign',
                        'Тренер ' . $_SESSION['user']['username'] . ' покинул клуб «' . $left_club_name . '»',
                        'club.php?club_id=' . $self_club);
                }

                $_SESSION['user']['club_id'] = null;
                $self_club = 0;
                $resign_success = 'Вы покинули клуб «' . $left_club_name . '». Администрация уведомлена.';
            } else {
                $resign_error = 'Ошибка БД: ' . mysql_error($db);
            }
        }
    }
}

// --- Отставка: увольнение из сборной (только свой профиль) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'resign_nt') {
    require_once 'includes/notification_helpers.php';
    $my_nt_st = $pdo->prepare("SELECT id, name FROM national_teams WHERE manager_id = ? LIMIT 1");
    $my_nt_st->execute(array($self_id));
    $my_nt = $my_nt_st->fetch();

    if (!$my_nt) {
        $resign_error = 'Вы не управляете сборной.';
    } else {
        $nt_res = pm5_nt_release_manager($pdo, (int)$my_nt['id'], 'manual');
        if ($nt_res['ok']) {
            $adm_res = mysql_query("SELECT id FROM users WHERE role = 'admin'", $db);
            while ($adm_res && ($adm = mysql_fetch_assoc($adm_res))) {
                pm5_add_notification($db, $adm['id'], 'resign',
                    'Тренер ' . $_SESSION['user']['username'] . ' покинул сборную «' . $my_nt['name'] . '»',
                    'national_team.php?id=' . (int)$my_nt['id']);
            }
            $resign_success = 'Вы покинули сборную «' . $my_nt['name'] . '». Администрация уведомлена.';
        } else {
            $resign_error = $nt_res['error'];
        }
    }
}

// --- Определяем чей профиль показываем ---
$viewing_self = true;
$user_id  = $self_id;
$club_id  = $self_club;
$username = $_SESSION['user']['username'];
$role     = $_SESSION['user']['role'];

if (isset($_GET['user_id']) && is_numeric($_GET['user_id'])) {
    $req_uid = intval($_GET['user_id']);
    if ($req_uid !== $self_id) {
        $vu_res = mysql_query("SELECT id, username, club_id, role FROM users WHERE id = $req_uid LIMIT 1", $db);
        if ($vu_res && mysql_num_rows($vu_res) > 0) {
            $vu           = mysql_fetch_assoc($vu_res);
            $viewing_self = false;
            $user_id      = intval($vu['id']);
            $username     = $vu['username'];
            $role         = $vu['role'];
            $club_id      = intval($vu['club_id']);
        }
    }
}

// --- Ссылка ВКонтакте профиля ---
$vk_url = '';
try {
    $vk_st = $pdo->prepare("SELECT vk_url FROM users WHERE id = ?");
    $vk_st->execute(array($user_id));
    $vk_col = $vk_st->fetchColumn();
    if ($vk_col !== false && $vk_col !== null) $vk_url = (string)$vk_col;
} catch (Exception $e) {
    $vk_url = ''; // колонка vk_url ещё не добавлена — кнопка просто не показывается
}

// --- Данные клуба ---
$club_res  = mysql_query("SELECT name, budget FROM clubs WHERE id = " . $club_id, $db);
$club_row  = $club_res ? mysql_fetch_assoc($club_res) : null;
$club_name = $club_row ? $club_row['name'] : '—';
$budget    = $club_row ? $club_row['budget'] : 0;

// --- Статистика ---
$r = mysql_query("SELECT COUNT(*) AS cnt FROM players WHERE club_id = " . $club_id, $db);
$players_count = ($r && ($row = mysql_fetch_assoc($r))) ? (int)$row['cnt'] : 0;

$r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_listings WHERE seller_id = " . $user_id . " AND active = 1", $db);
$active_listings = ($r && ($row = mysql_fetch_assoc($r))) ? (int)$row['cnt'] : 0;

$r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_listings WHERE current_bidder_id = " . $user_id . " AND active = 1", $db);
$active_bids = ($r && ($row = mysql_fetch_assoc($r))) ? (int)$row['cnt'] : 0;

$r = mysql_query("SELECT COUNT(*) AS cnt FROM transfer_loans WHERE (lender_club_id = " . $club_id . " OR borrower_club_id = " . $club_id . ") AND status = 'active'", $db);
$active_loans = ($r && ($row = mysql_fetch_assoc($r))) ? (int)$row['cnt'] : 0;

$role_label = ($role === 'admin') ? 'Администратор' : 'Менеджер';
$role_class = ($role === 'admin') ? 'badge-admin' : 'badge-user';

?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $viewing_self ? 'Личный кабинет' : 'Профиль'; ?> — <?php echo htmlspecialchars($username); ?></title>
<link rel="stylesheet" href="css/pm5-theme.css">
<style>
* { box-sizing: border-box; }

body {
  margin: 0;
  min-height: 100vh;
  font-family: var(--font-display);
  color: var(--text-main);
  background:
    radial-gradient(900px 560px at 14% 14%, rgba(182,255,59,.08), transparent 60%),
    radial-gradient(760px 460px at 88% 18%, rgba(0,180,255,.08), transparent 60%),
    radial-gradient(820px 520px at 50% 92%, rgba(182,255,59,.06), transparent 62%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  padding: 24px;
}

a { color: var(--text); text-decoration: none; }

.container {
  max-width: 900px;
  margin: 0 auto;
  padding: 22px;
  border-radius: 18px;
  background: linear-gradient(180deg, rgba(14,22,37,.86), rgba(10,16,28,.86));
  border: 1px solid var(--stroke);
  backdrop-filter: blur(16px);
  box-shadow: var(--shadow);
}

/* Back link */
.back-link {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--muted);
  margin-bottom: 18px;
  transition: color .15s;
}
.back-link:hover { color: var(--lime); }
.back-link i { font-size: 12px; }

/* Profile card */
.profile-card {
  display: flex;
  align-items: center;
  gap: 18px;
  padding: 18px;
  border-radius: 18px;
  background: rgba(5,10,18,.45);
  border: 1px solid var(--stroke2);
  margin-bottom: 18px;
}

.club-logo {
  width: 64px;
  height: 64px;
  border-radius: 16px;
  overflow: hidden;
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(182,255,59,.06);
  border: 1px solid rgba(182,255,59,.18);
}
.club-logo img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.club-logo .fallback {
  font-size: 28px;
}

.profile-info {
  flex: 1;
  min-width: 0;
}
.profile-name {
  font-size: 20px;
  font-weight: 900;
  letter-spacing: .3px;
  margin: 0 0 6px;
}
.profile-meta {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.badge {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: .2px;
}
.badge-admin {
  background: rgba(255,77,109,.12);
  border: 1px solid rgba(255,77,109,.35);
  color: rgba(255,77,109,.95);
}
.badge-user {
  background: rgba(182,255,59,.08);
  border: 1px solid rgba(182,255,59,.25);
  color: rgba(182,255,59,.9);
}
.profile-club {
  font-size: 14px;
  color: var(--muted);
}
.profile-club a {
  color: var(--muted);
  border-bottom: 1px solid transparent;
  transition: color .15s, border-color .15s;
}
.profile-club a:hover {
  color: var(--lime);
  border-color: rgba(182,255,59,.45);
}
.vk-btn {
  display: inline-flex;
  align-items: center;
  line-height: 0;
  transition: transform .15s, opacity .15s;
}
.vk-btn:hover {
  transform: translateY(-1px);
  opacity: .85;
}
.vk-btn img {
  display: block;
  border-radius: 6px;
}

/* Stats row */
.stats {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 12px;
  margin-bottom: 18px;
}
@media (max-width: 640px) {
  .stats { grid-template-columns: repeat(2, 1fr); }
}

.stat-card {
  padding: 14px;
  border-radius: 14px;
  background: rgba(5,10,18,.35);
  border: 1px solid var(--stroke2);
  text-align: center;
}
.stat-value {
  font-size: 22px;
  font-weight: 900;
  color: var(--lime);
  text-shadow: 0 0 18px rgba(182,255,59,.18);
  line-height: 1.2;
}
.stat-label {
  font-size: 11.5px;
  color: var(--muted);
  margin-top: 4px;
}

/* Two columns */
.cols {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
  margin-bottom: 18px;
}
.cols.single {
  grid-template-columns: 1fr;
}
@media (max-width: 640px) {
  .cols { grid-template-columns: 1fr; }
}

.panel {
  padding: 16px;
  border-radius: 16px;
  background: rgba(5,10,18,.35);
  border: 1px solid var(--stroke2);
}
.panel-title {
  margin: 0 0 14px;
  font-size: 13px;
  font-weight: 700;
  color: var(--muted);
  letter-spacing: .25px;
  text-transform: uppercase;
}

/* Club info rows */
.info-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 9px 0;
  border-bottom: 1px solid rgba(22,32,51,.7);
  font-size: 14px;
}
.info-row:last-child { border-bottom: none; }
.info-label { color: var(--muted); }
.info-value { font-weight: 700; }
.info-value b { color: var(--lime); }

/* Form */
.field { margin-bottom: 12px; }
.field label {
  display: block;
  font-size: 12px;
  color: var(--muted);
  margin-bottom: 5px;
}
.input {
  width: 100%;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid var(--stroke);
  background: rgba(5,10,18,.55);
  color: var(--text);
  font-size: 14px;
  outline: none;
  transition: .15s ease;
}
.input:focus {
  border-color: rgba(182,255,59,.6);
  box-shadow: 0 0 0 3px rgba(182,255,59,.15);
}

.alert {
  padding: 10px 14px;
  border-radius: 12px;
  font-size: 13px;
  margin-bottom: 12px;
}
.alert-error {
  background: rgba(255,77,109,.10);
  border: 1px solid rgba(255,77,109,.30);
  color: rgba(255,77,109,.95);
}
.alert-success {
  background: rgba(182,255,59,.08);
  border: 1px solid rgba(182,255,59,.25);
  color: rgba(182,255,59,.9);
}

/* Buttons */
.btn {
  display: inline-block;
  padding: 10px 16px;
  border-radius: 12px;
  border: 1px solid rgba(182,255,59,.40);
  background: linear-gradient(180deg, rgba(182,255,59,.22), rgba(182,255,59,.12));
  color: rgba(234,241,255,.95);
  font-weight: 800;
  font-size: 13px;
  letter-spacing: .25px;
  cursor: pointer;
  transition: .15s ease;
  text-align: center;
}
.btn:hover {
  transform: translateY(-1px);
  box-shadow: 0 0 24px rgba(182,255,59,.14);
}
.btn:active { transform: translateY(0); }

.btn-danger {
  border-color: rgba(255,77,109,.40);
  background: linear-gradient(180deg, rgba(255,77,109,.18), rgba(255,77,109,.10));
}
.btn-danger:hover {
  box-shadow: 0 0 24px rgba(255,77,109,.18);
}

.logout-row {
  border-top: 1px solid var(--stroke2);
  padding-top: 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}
.logout-hint {
  font-size: 12.5px;
  color: var(--muted);
}
</style>
</head>
<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="container">

  <?php if ($viewing_self): ?>
    <a class="back-link" href="home.php"><i class="fas fa-arrow-left"></i> Главная</a>
  <?php else: ?>
    <a class="back-link" href="club.php?club_id=<?php echo $club_id; ?>"><i class="fas fa-arrow-left"></i> Назад к клубу</a>
  <?php endif; ?>

  <!-- Profile card -->
  <div class="profile-card">
    <div class="club-logo">
      <img
        src="uploads/logos/<?php echo $club_id; ?>.png"
        alt="Club logo"
        onerror="this.remove(); this.parentNode.innerHTML = '<span class=&quot;fallback&quot;>⚽</span>';"
      >
    </div>
    <div class="profile-info">
      <div class="profile-name"><?php echo htmlspecialchars($username); ?></div>
      <div class="profile-meta">
        <span class="badge <?php echo $role_class; ?>"><?php echo $role_label; ?></span>
        <span class="profile-club">
          Клуб: <a href="club.php?club_id=<?php echo $club_id; ?>"><?php echo htmlspecialchars($club_name); ?></a>
        </span>
        <?php if ($vk_url !== ''): ?>
        <a class="vk-btn" href="<?php echo htmlspecialchars($vk_url); ?>" target="_blank" rel="noopener noreferrer" title="Профиль ВКонтакте">
          <img src="uploads/logos/vk.png" width="24" height="24" alt="VK">
        </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Stats -->
  <div class="stats">
    <div class="stat-card">
      <div class="stat-value"><?php echo $players_count; ?></div>
      <div class="stat-label">Игроков в составе</div>
    </div>
    <div class="stat-card">
      <div class="stat-value"><?php echo $active_listings; ?></div>
      <div class="stat-label">Активных лотов</div>
    </div>
    <div class="stat-card">
      <div class="stat-value"><?php echo $active_bids; ?></div>
      <div class="stat-label">Активных ставок</div>
    </div>
    <div class="stat-card">
      <div class="stat-value"><?php echo $active_loans; ?></div>
      <div class="stat-label">Активных аренд</div>
    </div>
    <?php
    $mgr_rating = pm5_get_rating_for($pdo, 'manager', $user_id, array('scope' => 'alltime'));
    if ($mgr_rating):
    ?>
    <a class="stat-card" href="ratings.php?tab=manager" style="text-decoration:none;color:inherit;cursor:pointer;">
      <div class="stat-value">#<?php echo intval($mgr_rating['rank']); ?>
        <span style="font-size:14px;color:var(--muted);">/<?php echo intval($mgr_rating['total']); ?></span>
      </div>
      <div class="stat-label">Рейтинг тренера · <?php echo intval($mgr_rating['points']); ?> очк.</div>
    </a>
    <?php endif; ?>
    <?php
    // Сборная, которой управляет этот тренер (если есть)
    $nt_st = $pdo->prepare("SELECT id, name, country, logo, goal_failed FROM national_teams WHERE manager_id = ? LIMIT 1");
    $nt_st->execute(array($user_id));
    $nt_team = $nt_st->fetch();
    if ($nt_team):
    ?>
    <a class="stat-card" href="national_team.php?id=<?php echo (int)$nt_team['id']; ?>" style="text-decoration:none;color:inherit;cursor:pointer;">
      <div class="stat-value" style="font-size:22px;"><?php echo pm5_nt_logo_html($nt_team, 30); ?></div>
      <div class="stat-label">Сборная · <?php echo htmlspecialchars($nt_team['name']); ?></div>
    </a>
    <?php endif; ?>
  </div>

  <!-- Трофеи тренера -->
  <?php
  require_once 'includes/trophy_helpers.php';
  $coach_trophies = pm5_trophies_for_user($pdo, $user_id);
  ?>
  <div class="panel" style="margin-bottom:18px;">
    <div class="panel-title"><i class="fa-solid fa-trophy" style="color:#f6c94a;margin-right:7px;"></i>Трофеи <span style="color:var(--muted);font-weight:400;">· <?php echo count($coach_trophies); ?></span></div>
    <?php if (empty($coach_trophies)): ?>
      <div style="color:var(--muted);font-size:13px;padding:6px 0;">Трофеев пока нет.</div>
    <?php else: ?>
      <div class="trophy-grid">
        <?php foreach ($coach_trophies as $t):
            $tlogo = pm5_trophy_img($t);
            $team = $t['club_name'] ? $t['club_name'] : ($t['nt_name'] ? $t['nt_name'] : '—');
        ?>
        <div class="trophy-item">
          <div class="trophy-ic"><?php if ($tlogo !== ''): ?><img src="<?php echo htmlspecialchars($tlogo, ENT_QUOTES, 'UTF-8'); ?>" alt=""><?php else: ?><i class="fa-solid fa-trophy"></i><?php endif; ?></div>
          <div>
            <div class="trophy-name"><?php echo htmlspecialchars($t['comp_name'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="trophy-sub"><?php echo htmlspecialchars($t['season_name'] ? $t['season_name'] : ('Сезон ' . $t['season_id']), ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($team, ENT_QUOTES, 'UTF-8'); ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <style>
  .trophy-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px;}
  .trophy-item{display:flex;align-items:center;gap:12px;padding:11px 13px;border:1px solid rgba(255,255,255,.07);border-radius:12px;background:rgba(255,255,255,.03);}
  .trophy-ic{width:42px;height:42px;flex:0 0 auto;display:grid;place-items:center;border-radius:10px;background:rgba(246,201,74,.12);color:#f6c94a;font-size:18px;}
  .trophy-ic img{width:34px;height:34px;object-fit:contain;}
  .trophy-name{font-weight:700;font-size:14px;line-height:1.2;}
  .trophy-sub{font-size:11.5px;color:var(--muted);margin-top:3px;}
  </style>

  <!-- Club info + Change password -->
  <div class="cols <?php echo $viewing_self ? '' : 'single'; ?>">

    <div class="panel">
      <div class="panel-title">Информация о клубе</div>
      <div class="info-row">
        <span class="info-label">Клуб</span>
        <span class="info-value"><a href="club.php?club_id=<?php echo $club_id; ?>" style="color:var(--lime);border-bottom:1px solid rgba(182,255,59,.3)"><?php echo htmlspecialchars($club_name); ?></a></span>
      </div>
      <div class="info-row">
        <span class="info-label">Бюджет</span>
        <span class="info-value"><b><?php echo pm5_format_millions($budget); ?></b> млн</span>
      </div>
      <div class="info-row">
        <span class="info-label">Игроков</span>
        <span class="info-value"><?php echo $players_count; ?></span>
      </div>
      <div class="info-row">
        <span class="info-label">Лоты на рынке</span>
        <?php if ($viewing_self): ?>
          <span class="info-value"><a href="my_listings.php" style="color:var(--text)"><?php echo $active_listings; ?></a></span>
        <?php else: ?>
          <span class="info-value"><?php echo $active_listings; ?></span>
        <?php endif; ?>
      </div>
      <div class="info-row">
        <span class="info-label">Активных ставок</span>
        <?php if ($viewing_self): ?>
          <span class="info-value"><a href="my_bids.php" style="color:var(--text)"><?php echo $active_bids; ?></a></span>
        <?php else: ?>
          <span class="info-value"><?php echo $active_bids; ?></span>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($viewing_self): ?>
    <div class="panel">
      <div class="panel-title">Смена пароля</div>

      <?php if ($pw_error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($pw_error); ?></div>
      <?php endif; ?>
      <?php if ($pw_success): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($pw_success); ?></div>
      <?php endif; ?>

      <form method="post" action="profile.php">
        <input type="hidden" name="action" value="change_password">
        <div class="field">
          <label for="current_password">Текущий пароль</label>
          <input class="input" type="password" id="current_password" name="current_password" required autocomplete="current-password">
        </div>
        <div class="field">
          <label for="new_password">Новый пароль</label>
          <input class="input" type="password" id="new_password" name="new_password" required autocomplete="new-password" minlength="6">
        </div>
        <div class="field">
          <label for="confirm_password">Повторите новый пароль</label>
          <input class="input" type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password">
        </div>
        <button type="submit" class="btn">Сменить пароль</button>
      </form>
    </div>
    <?php endif; ?>

  </div>

  <?php if ($viewing_self): ?>
  <!-- Timezone -->
  <div class="panel" style="margin-bottom:18px;">
    <div class="panel-title">Часовой пояс</div>

    <?php if ($tz_error): ?>
      <div class="alert alert-error"><?php echo htmlspecialchars($tz_error); ?></div>
    <?php endif; ?>
    <?php if ($tz_success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($tz_success); ?></div>
    <?php endif; ?>

    <p style="font-size:12.5px;color:var(--muted);margin:0 0 12px;">
      Влияет только на то, в каком поясе вам показывается время на сайте.
      Сроки трансферных окон, лотов и матчей считаются в московском времени для всех одинаково.
    </p>

    <?php $current_tz = pm5_user_timezone(); ?>
    <form method="post" action="profile.php" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
      <input type="hidden" name="action" value="change_timezone">
      <div class="field" style="margin-bottom:0;flex:1;min-width:220px;">
        <label for="timezone">Ваш часовой пояс</label>
        <select class="input" id="timezone" name="timezone">
          <?php foreach (pm5_timezone_options() as $tz_id => $tz_label): ?>
            <option value="<?php echo htmlspecialchars($tz_id, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($tz_id === $current_tz) ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($tz_label, ENT_QUOTES, 'UTF-8'); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit" class="btn">Сохранить</button>
    </form>
  </div>

  <!-- Отставка -->
  <?php if ($self_club > 0 || $nt_team || $resign_error || $resign_success): ?>
  <div class="panel" style="margin-bottom:18px;">
    <div class="panel-title">Отставка</div>

    <?php if ($resign_error): ?>
      <div class="alert alert-error"><?php echo htmlspecialchars($resign_error); ?></div>
    <?php endif; ?>
    <?php if ($resign_success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($resign_success); ?></div>
    <?php endif; ?>

    <p style="font-size:12.5px;color:var(--muted);margin:0 0 12px;">
      Уволиться можно по собственному желанию. Клуб или сборная останутся без тренера,
      администрация получит уведомление. Вернуться можно только через повторное назначение админом.
    </p>

    <div style="display:flex;gap:10px;flex-wrap:wrap;">
      <?php if ($self_club > 0): ?>
      <form method="post" action="profile.php"
            onsubmit="return confirm('Уволиться из клуба «<?php echo htmlspecialchars($club_name, ENT_QUOTES, 'UTF-8'); ?>»? Действие необратимо.');">
        <input type="hidden" name="action" value="resign_club">
        <button type="submit" class="btn btn-danger"><i class="fas fa-person-walking-arrow-right"></i>&nbsp; Уволиться из клуба</button>
      </form>
      <?php endif; ?>

      <?php if ($nt_team): ?>
      <form method="post" action="profile.php"
            onsubmit="return confirm('Уволиться из сборной «<?php echo htmlspecialchars($nt_team['name'], ENT_QUOTES, 'UTF-8'); ?>»? Действие необратимо.');">
        <input type="hidden" name="action" value="resign_nt">
        <button type="submit" class="btn btn-danger"><i class="fas fa-flag"></i>&nbsp; Уволиться из сборной</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Logout -->
  <div class="logout-row">
    <span class="logout-hint">Вы вошли как <b><?php echo htmlspecialchars($username); ?></b></span>
    <a class="btn btn-danger" href="logout.php"><i class="fas fa-right-from-bracket"></i>&nbsp; Выйти из аккаунта</a>
  </div>
  <?php endif; ?>


</div>
</body>
</html>
