<?php
if (!isset($_SESSION)) {
    session_start();
}

$_nav_current  = basename($_SERVER['SCRIPT_FILENAME']);
$_nav_dir      = basename(dirname($_SERVER['SCRIPT_FILENAME']));
$_nav_in_admin = ($_nav_dir === 'admin');
$_nav_in_mod   = ($_nav_dir === 'moderator');
$_nav_base     = ($_nav_in_admin || $_nav_in_mod) ? '../' : '';
$_nav_user     = isset($_SESSION['user']) ? $_SESSION['user'] : null;
$_nav_role     = $_nav_user ? (string)$_nav_user['role'] : '';
$_nav_uname    = $_nav_user ? htmlspecialchars($_nav_user['username']) : '';

if (!function_exists('_nav_li')) {
    function _nav_li($href, $icon, $label, $current, $match, $extra_class = '', $badge = 0) {
        $active = ($current === $match) ? 'active' : '';
        $badge_html = '';
        if ($badge > 0) {
            $badge_txt = ($badge > 99) ? '99+' : (string)intval($badge);
            $badge_html = "<span class='nav-badge'>" . $badge_txt . "</span>";
        }
        return "<li class='nav-item {$active} {$extra_class}'>
          <a href='" . htmlspecialchars($href) . "'>
            <i class='fas {$icon} nav-ico'></i>
            <span class='nav-label'>" . htmlspecialchars($label) . "</span>
            {$badge_html}
          </a>
        </li>";
    }
}
?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
/* ===== PM5 SIDEBAR NAV ===== */
.nav-toggle {
  position: fixed;
  top: 58px;
  left: 16px;
  z-index: 10001;
  width: 42px;
  height: 42px;
  border-radius: 13px;
  border: 1px solid rgba(182,255,59,.28);
  background: rgba(7,10,15,.88);
  color: rgba(182,255,59,.9);
  font-size: 15px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  transition: border-color .2s, box-shadow .2s, background .2s, transform .15s, opacity .25s ease;
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
  padding: 0;
}
.nav-toggle:hover {
  border-color: rgba(182,255,59,.55);
  box-shadow: 0 0 0 4px rgba(182,255,59,.09), 0 0 18px rgba(182,255,59,.14);
  background: rgba(12,18,30,.95);
}
.nav-toggle:active { transform: scale(.94); }
.nav-toggle.open {
  opacity: 0;
  pointer-events: none;
}

.nav-toggle .nt-bars  { transition: opacity .2s, transform .25s cubic-bezier(0.34,1.56,0.64,1); }
.nav-toggle .nt-xmark { transition: opacity .2s, transform .25s cubic-bezier(0.34,1.56,0.64,1);
                        position: absolute; opacity: 0; transform: rotate(-45deg) scale(.6); }
.nav-toggle.open .nt-bars  { opacity: 0; transform: rotate(45deg) scale(.6); }
.nav-toggle.open .nt-xmark { opacity: 1; transform: rotate(0) scale(1); }

@keyframes pm5TogglePulse {
  0%   { box-shadow: 0 0 0 0 rgba(182,255,59,.45); }
  70%  { box-shadow: 0 0 0 10px rgba(182,255,59,.0); }
  100% { box-shadow: 0 0 0 0 rgba(182,255,59,.0); }
}
.nav-toggle.pulse { animation: pm5TogglePulse .5s ease; }

/* Sidebar */
.pm5-nav {
  position: fixed;
  top: 0; left: 0; bottom: 0;
  width: 248px;
  z-index: 9999;
  background: linear-gradient(180deg, rgba(7,11,21,.97) 0%, rgba(5,9,17,.97) 100%);
  border-right: 1px solid rgba(31,42,64,.75);
  backdrop-filter: blur(22px);
  -webkit-backdrop-filter: blur(22px);
  display: flex;
  flex-direction: column;
  transform: translateX(-264px);
  transition: transform .38s cubic-bezier(0.16,1,0.3,1), box-shadow .38s ease;
  box-shadow: none;
  overflow: hidden;
}
.pm5-nav.open {
  transform: translateX(0);
  box-shadow: 12px 0 70px rgba(0,0,0,.75), 0 0 0 1px rgba(182,255,59,.05);
}

/* Shimmer line at top */
.pm5-nav::before {
  content: '';
  position: absolute;
  top: 0; left: 0; right: 0;
  height: 2px;
  background: linear-gradient(90deg, transparent, rgba(182,255,59,.5), transparent);
  opacity: 0;
  transition: opacity .4s ease .1s;
}
.pm5-nav.open::before { opacity: 1; }

/* Header */
.nav-header {
  padding: 20px 18px 16px;
  border-bottom: 1px solid rgba(31,42,64,.65);
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}
.nav-logo-wrap { padding-left: 50px; }
.nav-logo-text {
  font-size: 21px;
  font-weight: 900;
  letter-spacing: .6px;
  background: linear-gradient(130deg, #B6FF3B 30%, #7CFF2A 100%);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
  line-height: 1.1;
}
.nav-logo-sub {
  font-size: 10.5px;
  color: rgba(143,163,199,.55);
  font-weight: 600;
  letter-spacing: .4px;
  margin-top: 1px;
}

/* List */
.nav-list {
  list-style: none;
  padding: 10px 10px;
  margin: 0;
  flex: 1;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 1px;
}
.nav-list::-webkit-scrollbar { width: 3px; }
.nav-list::-webkit-scrollbar-track { background: transparent; }
.nav-list::-webkit-scrollbar-thumb { background: rgba(31,42,64,.6); border-radius: 3px; }

/* Items */
.nav-item a {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 9px 11px;
  border-radius: 11px;
  color: rgba(143,163,199,.85);
  font-size: 13.5px;
  font-weight: 600;
  text-decoration: none;
  border: 1px solid transparent;
  transition: background .14s, color .14s, border-color .14s, transform .14s, box-shadow .14s;
  position: relative;
  overflow: hidden;
  white-space: nowrap;
}
.nav-item a::after {
  content: '';
  position: absolute;
  inset: 0;
  background: radial-gradient(140px 70px at 30% 50%, rgba(182,255,59,.14), transparent 70%);
  opacity: 0;
  transition: opacity .2s;
  pointer-events: none;
}
.nav-item a:hover::after { opacity: 1; }
.nav-item a:hover {
  background: rgba(182,255,59,.06);
  color: rgba(234,241,255,.95);
  border-color: rgba(182,255,59,.16);
  transform: translateX(3px);
}
.nav-item.active a {
  background: rgba(182,255,59,.10);
  color: rgba(182,255,59,.95);
  border-color: rgba(182,255,59,.28);
  box-shadow: inset 3px 0 0 rgba(182,255,59,.65);
}
.nav-item.active a .nav-ico { color: rgba(182,255,59,.9); }

.nav-ico {
  width: 16px;
  text-align: center;
  font-size: 13px;
  flex: 0 0 auto;
  color: rgba(143,163,199,.65);
  transition: color .14s;
}
.nav-item a:hover .nav-ico { color: rgba(182,255,59,.8); }

/* Badge (счётчик свежих) */
.nav-badge {
  margin-left: auto;
  flex: 0 0 auto;
  min-width: 18px;
  height: 18px;
  padding: 0 6px;
  border-radius: 999px;
  background: linear-gradient(135deg, #d4ff80 0%, #b5ff3b 45%, #78c81f 100%);
  color: #05060a;
  font-size: 10.5px;
  font-weight: 800;
  line-height: 18px;
  text-align: center;
  box-shadow: 0 0 10px rgba(181,255,59,.35);
}
.nav-item.active a .nav-badge { box-shadow: 0 0 12px rgba(181,255,59,.5); }

/* Divider */
.nav-divider {
  height: 1px;
  background: rgba(31,42,64,.65);
  margin: 5px 10px;
}

/* Admin item */
.nav-item.admin-item a { color: rgba(255,77,109,.8); }
.nav-item.admin-item a .nav-ico { color: rgba(255,77,109,.65); }
.nav-item.admin-item a:hover {
  background: rgba(255,77,109,.07);
  color: rgba(255,77,109,.95);
  border-color: rgba(255,77,109,.22);
}
.nav-item.admin-item.active a {
  background: rgba(255,77,109,.10);
  border-color: rgba(255,77,109,.28);
  box-shadow: inset 3px 0 0 rgba(255,77,109,.65);
}

/* Footer */
.nav-footer {
  padding: 12px 14px;
  border-top: 1px solid rgba(31,42,64,.65);
  display: flex;
  flex-direction: column;
  gap: 8px;
  flex-shrink: 0;
}
.nav-username {
  font-size: 11.5px;
  color: rgba(143,163,199,.65);
  font-weight: 600;
  padding: 0 4px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  display: flex;
  align-items: center;
  gap: 7px;
}
.nav-username::before {
  content: '';
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: rgba(182,255,59,.7);
  box-shadow: 0 0 6px rgba(182,255,59,.5);
  flex-shrink: 0;
}
.nav-logout {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 12px;
  border-radius: 11px;
  border: 1px solid rgba(255,77,109,.25);
  background: rgba(255,77,109,.07);
  color: rgba(255,77,109,.85);
  font-size: 13px;
  font-weight: 700;
  text-decoration: none;
  transition: background .15s, border-color .15s, box-shadow .15s, color .15s;
}
.nav-logout:hover {
  background: rgba(255,77,109,.13);
  border-color: rgba(255,77,109,.42);
  box-shadow: 0 0 18px rgba(255,77,109,.14);
  color: rgba(255,77,109,.98);
}

/* Stagger animation */
.pm5-nav.open .nav-item {
  animation: navItemSlideIn .32s ease both;
}
.pm5-nav.open .nav-item:nth-child(1)  { animation-delay: 0.04s; }
.pm5-nav.open .nav-item:nth-child(2)  { animation-delay: 0.07s; }
.pm5-nav.open .nav-item:nth-child(3)  { animation-delay: 0.10s; }
.pm5-nav.open .nav-item:nth-child(4)  { animation-delay: 0.13s; }
.pm5-nav.open .nav-item:nth-child(5)  { animation-delay: 0.16s; }
.pm5-nav.open .nav-item:nth-child(6)  { animation-delay: 0.19s; }
.pm5-nav.open .nav-item:nth-child(7)  { animation-delay: 0.22s; }
.pm5-nav.open .nav-item:nth-child(8)  { animation-delay: 0.25s; }
.pm5-nav.open .nav-item:nth-child(9)  { animation-delay: 0.28s; }
.pm5-nav.open .nav-item:nth-child(10) { animation-delay: 0.31s; }

@keyframes navItemSlideIn {
  from { opacity: 0; transform: translateX(-12px); }
  to   { opacity: 1; transform: translateX(0); }
}
.pm5-nav.open .nav-header {
  animation: navItemSlideIn .28s ease both 0.02s;
}
.pm5-nav.open .nav-footer {
  animation: navItemSlideIn .28s ease both 0.32s;
}
</style>

<button class="nav-toggle" id="pm5NavToggle" title="Меню">
  <i class="fas fa-bars nt-bars"></i>
  <i class="fas fa-xmark nt-xmark"></i>
</button>

<nav class="pm5-nav" id="pm5Nav">
  <div class="nav-header">
    <div class="nav-logo-wrap">
      <div class="nav-logo-text">PM5</div>
      <div class="nav-logo-sub">Football Manager</div>
    </div>
  </div>

  <ul class="nav-list">
    <?php echo _nav_li($_nav_base . 'home.php',             'fa-house',              'Главная',            $_nav_current, 'home.php'); ?>
    <?php echo _nav_li($_nav_base . 'dashboard.php',        'fa-coins',              'Бюджет и зарплаты',  $_nav_current, 'dashboard.php'); ?>
    <?php echo _nav_li($_nav_base . 'transfer_market.php',  'fa-right-left',         'Трансферный рынок',  $_nav_current, 'transfer_market.php'); ?>
    <?php
    // «Трансфер-центр» — бейдж = открытые объявления других клубов, появившиеся
    // или поднятые после последнего захода пользователя в центр (tc_seen).
    $_nav_tc_fresh = 0;
    if ($_nav_user && isset($pdo)) {
        try {
            $_nav_tc_stmt = $pdo->prepare("
                SELECT COUNT(*) FROM tc_listings l
                WHERE l.status = 'open'
                  AND l.user_id <> ?
                  AND l.bumped_at > COALESCE((SELECT seen_at FROM tc_seen WHERE user_id = ?), '1970-01-01 00:00:00')
            ");
            $_nav_tc_stmt->execute(array(intval($_nav_user['id']), intval($_nav_user['id'])));
            $_nav_tc_fresh = intval($_nav_tc_stmt->fetchColumn());
        } catch (Exception $e) { $_nav_tc_fresh = 0; }
    }
    echo _nav_li($_nav_base . 'transfer_center.php', 'fa-store', 'Трансфер-центр', $_nav_current, 'transfer_center.php', '', $_nav_tc_fresh);
    ?>
    <?php echo _nav_li($_nav_base . 'my_listings.php',      'fa-tags',               'Мои лоты',           $_nav_current, 'my_listings.php'); ?>
    <?php echo _nav_li($_nav_base . 'my_bids.php',          'fa-gavel',              'Мои ставки',         $_nav_current, 'my_bids.php'); ?>
    <?php echo _nav_li($_nav_base . 'transfer_history.php', 'fa-clock-rotate-left',  'История сделок',     $_nav_current, 'transfer_history.php'); ?>
    <?php echo _nav_li($_nav_base . 'converter.php',        'fa-arrows-rotate',      'Конвертер',          $_nav_current, 'converter.php'); ?>
    <?php echo _nav_li($_nav_base . 'released.php',         'fa-user-slash',         'Уволенные',          $_nav_current, 'released.php'); ?>
    <?php echo _nav_li($_nav_base . 'search.php',           'fa-magnifying-glass',   'Поиск игроков',      $_nav_current, 'search.php'); ?>
    <li class="nav-divider"></li>
    <?php echo _nav_li($_nav_base . 'match_center.php',    'fa-futbol',             'Матч-центр',         $_nav_current, 'match_center.php'); ?>
    <?php echo _nav_li($_nav_base . 'broadcast_create.php','fa-video',              'Трансляции',         $_nav_current, 'broadcast_create.php'); ?>
    <?php echo _nav_li($_nav_base . 'premium_calculator.php','fa-calculator',        'Калькулятор премий', $_nav_current, 'premium_calculator.php'); ?>
    <?php
    // «Мои матчи» — считаем кол-во матчей, ожидающих оформления (клубы + сборные ЧМ)
    $_nav_my_matches_count = 0;
    $_nav_my_nt_ids = array();
    global $pdo;
    if ($_nav_user && isset($pdo)) {
        // Клубные матчи
        if (!empty($_nav_user['club_id'])) {
            try {
                $_nav_mc_stmt = $pdo->prepare("
                    SELECT COUNT(*) FROM matches
                    WHERE status IN ('scheduled','technical_home','technical_away','technical_both')
                      AND (home_club_id = ? OR away_club_id = ?)
                ");
                $_nav_mc_stmt->execute(array(intval($_nav_user['club_id']), intval($_nav_user['club_id'])));
                $_nav_my_matches_count += intval($_nav_mc_stmt->fetchColumn());
            } catch (Exception $e) {}
        }
        // Матчи сборных, которыми управляет пользователь
        try {
            $_nav_nt_ids_stmt = $pdo->prepare("SELECT id FROM national_teams WHERE manager_id = ?");
            $_nav_nt_ids_stmt->execute(array(intval($_nav_user['id'])));
            while ($r = $_nav_nt_ids_stmt->fetch()) $_nav_my_nt_ids[] = intval($r['id']);
            if ($_nav_my_nt_ids) {
                $_nav_in = implode(',', array_fill(0, count($_nav_my_nt_ids), '?'));
                $_nav_nt_mc_stmt = $pdo->prepare("
                    SELECT COUNT(*) FROM matches
                    WHERE status IN ('scheduled','technical_home','technical_away','technical_both')
                      AND (home_national_team_id IN ($_nav_in) OR away_national_team_id IN ($_nav_in))
                ");
                $_nav_nt_mc_stmt->execute(array_merge($_nav_my_nt_ids, $_nav_my_nt_ids));
                $_nav_my_matches_count += intval($_nav_nt_mc_stmt->fetchColumn());
            }
        } catch (Exception $e) {}
        // Матчи под ИО (исполняющим обязанности): клубы/сборные замещаемых тренеров.
        try {
            require_once dirname(__FILE__) . '/io_helpers.php';
            $_nav_io = pm5_io_covered_entities($pdo, intval($_nav_user['id']));
            $_nav_io_clubs = array_keys($_nav_io['club_ids']);
            $_nav_io_nts   = array_keys($_nav_io['nt_ids']);
            $_nav_io_ids   = array();
            if ($_nav_io_clubs) {
                $in = implode(',', array_fill(0, count($_nav_io_clubs), '?'));
                $q = $pdo->prepare("SELECT id FROM matches WHERE status IN ('scheduled','technical_home','technical_away','technical_both') AND (home_club_id IN ($in) OR away_club_id IN ($in))");
                $q->execute(array_merge($_nav_io_clubs, $_nav_io_clubs));
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $mid) $_nav_io_ids[(int)$mid] = true;
            }
            if ($_nav_io_nts) {
                $in = implode(',', array_fill(0, count($_nav_io_nts), '?'));
                $q = $pdo->prepare("SELECT id FROM matches WHERE status IN ('scheduled','technical_home','technical_away','technical_both') AND (home_national_team_id IN ($in) OR away_national_team_id IN ($in))");
                $q->execute(array_merge($_nav_io_nts, $_nav_io_nts));
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $mid) $_nav_io_ids[(int)$mid] = true;
            }
            foreach (array_keys($_nav_io_ids) as $mid) {
                if (pm5_io_covered_side($pdo, intval($_nav_user['id']), $mid) !== null) $_nav_my_matches_count++;
            }
        } catch (Exception $e) {}
    }
    $_nav_mm_label = 'Мои матчи' . ($_nav_my_matches_count > 0 ? ' (' . $_nav_my_matches_count . ')' : '');
    echo _nav_li($_nav_base . 'my_matches.php', 'fa-calendar-check', $_nav_mm_label, $_nav_current, 'my_matches.php');

    // «Замены (ИО)» — бейдж = кол-во запросов на ИО, которые пользователь может закрыть.
    $_nav_io_req = 0;
    if ($_nav_user && isset($pdo)) {
        try {
            require_once dirname(__FILE__) . '/io_helpers.php';
            $_nav_io_req = pm5_io_pending_requests_count($pdo, intval($_nav_user['id']));
        } catch (Exception $e) {}
    }
    $_nav_io_label = 'Замены (ИО)' . ($_nav_io_req > 0 ? ' (' . $_nav_io_req . ')' : '');
    echo _nav_li($_nav_base . 'request_io.php', 'fa-user-clock', $_nav_io_label, $_nav_current, 'request_io.php');
    ?>
    <?php echo _nav_li($_nav_base . 'upgrade_center.php',  'fa-dumbbell',           'Центр прокачек',     $_nav_current, 'upgrade_center.php'); ?>
    <?php echo _nav_li($_nav_base . 'press.php',           'fa-newspaper',          'Пресса',             $_nav_current, 'press.php'); ?>
    <?php echo _nav_li($_nav_base . 'ratings.php',         'fa-ranking-star',       'Рейтинги',           $_nav_current, 'ratings.php'); ?>
    <?php
    // «Сборная» — если пользователь тренер какой-либо сборной
    // (id сборных уже получены выше при подсчёте «Моих матчей»).
    $_nav_has_nt = !empty($_nav_my_nt_ids);
    if ($_nav_has_nt) {
        echo _nav_li($_nav_base . 'national_squad.php', 'fa-flag-checkered', 'Сборная', $_nav_current, 'national_squad.php');
    }
    ?>
    <li class="nav-divider"></li>
    <?php echo _nav_li($_nav_base . 'rules.php',            'fa-book',               'Правила ТО',         $_nav_current, 'rules.php'); ?>
    <?php echo _nav_li($_nav_base . 'profile.php',          'fa-user',               'Личный кабинет',     $_nav_current, 'profile.php'); ?>
    <?php if ($_nav_role === 'admin'): ?>
    <li class="nav-divider"></li>
    <?php
    $admin_active = ($_nav_in_admin) ? 'active' : '';
    echo "<li class='nav-item admin-item {$admin_active}'>
      <a href='" . htmlspecialchars($_nav_base . 'admin/index.php') . "'>
        <i class='fas fa-user-shield nav-ico'></i>
        <span class='nav-label'>Админка</span>
      </a>
    </li>";
    ?>
    <?php endif; ?>
    <?php if ($_nav_role === 'moderator' || $_nav_role === 'admin'): ?>
    <?php if ($_nav_role === 'moderator'): ?><li class="nav-divider"></li><?php endif; ?>
    <?php
    $mod_active = ($_nav_in_mod) ? 'active' : '';
    echo "<li class='nav-item admin-item {$mod_active}'>
      <a href='" . htmlspecialchars($_nav_base . 'moderator/index.php') . "'>
        <i class='fas fa-user-pen nav-ico'></i>
        <span class='nav-label'>Модерка</span>
      </a>
    </li>";
    ?>
    <?php endif; ?>
  </ul>

  <div class="nav-footer">
    <?php if ($_nav_uname): ?>
    <div class="nav-username"><?php echo $_nav_uname; ?></div>
    <?php endif; ?>
    <a class="nav-logout" href="<?php echo htmlspecialchars($_nav_base . 'logout.php'); ?>">
      <i class="fas fa-right-from-bracket nav-ico"></i>
      <span>Выйти из аккаунта</span>
    </a>
  </div>
</nav>

<script>
(function() {
  var _closeTimer = null;
  var nav = document.getElementById('pm5Nav');
  var btn = document.getElementById('pm5NavToggle');
  if (!nav || !btn) return;

  // Реальный hover есть только у устройств с точным указателем (мышь).
  // На тач-экранах hover отсутствует — тап даёт синтетические
  // mouseenter→mouseleave, из-за чего меню открывалось и тут же закрывалось.
  var supportsHover = !(window.matchMedia && window.matchMedia('(hover: none), (pointer: coarse)').matches);

  function pm5NavOpen() {
    clearTimeout(_closeTimer);
    nav.classList.add('open');
    btn.classList.add('open');
  }
  function pm5NavCloseNow() {
    clearTimeout(_closeTimer);
    nav.classList.remove('open');
    btn.classList.remove('open');
  }
  function pm5NavCloseDeferred() {
    _closeTimer = setTimeout(pm5NavCloseNow, 180);
  }

  if (supportsHover) {
    // Десктоп: открытие/закрытие по наведению (как было)
    btn.addEventListener('mouseenter', pm5NavOpen);
    btn.addEventListener('mouseleave', pm5NavCloseDeferred);
    nav.addEventListener('mouseenter', pm5NavOpen);
    nav.addEventListener('mouseleave', pm5NavCloseDeferred);
  } else {
    // Тач: тап по кнопке — переключатель, тап вне меню — закрыть
    btn.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      if (nav.classList.contains('open')) {
        pm5NavCloseNow();
      } else {
        pm5NavOpen();
      }
    });
    document.addEventListener('click', function(e) {
      if (nav.classList.contains('open') && !nav.contains(e.target) && !btn.contains(e.target)) {
        pm5NavCloseNow();
      }
    });
  }

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
      pm5NavCloseNow();
    }
  });
})();
</script>

<?php if ($_nav_user): ?>
<!-- ===== PM5 всплывающие уведомления (ставка/перебитие/выкуп) ===== -->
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
.pm5-notif-modal{width:100%;max-width:440px;background:linear-gradient(180deg,#0e1625,#0a1019);border:1px solid rgba(182,255,59,.35);border-radius:16px;box-shadow:0 24px 70px rgba(0,0,0,.6);padding:18px 18px 16px;color:#EAF1FF;font-family:'Segoe UI',system-ui,Arial,sans-serif;}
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
</style>
<script>
(function(){
  var POLL_MS = 30000;
  var endpoint = '<?php echo $_nav_base; ?>notifications_poll.php';
  var overlay = document.getElementById('pm5-notif-overlay');
  var listEl = document.getElementById('pm5-notif-list');
  var closeBtn = document.getElementById('pm5-notif-close');
  if (!overlay || !listEl || !closeBtn) return;

  var shown = {};       // id -> true (уже в окне)
  var pendingIds = [];  // показанные, но не подтверждённые

  function iconFor(type){
    if (type === 'bid_on_player') return 'fa-hand-holding-dollar';
    if (type === 'outbid') return 'fa-arrow-trend-down';
    if (type === 'buyout') return 'fa-sack-dollar';
    if (type === 'match_dispute') return 'fa-triangle-exclamation';
    return 'fa-bell';
  }
  function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }

  function appendItem(it){
    var li = document.createElement('li');
    li.className = 'pm5-notif-item';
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
        d.items.forEach(function(it){
          if (shown[it.id]) return;
          shown[it.id] = true;
          pendingIds.push(it.id);
          appendItem(it);
          added = true;
        });
        if (added) overlay.classList.add('open');
      })
      .catch(function(){});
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
  poll();                    // догон накопленных при входе/загрузке
  setInterval(poll, POLL_MS); // живой опрос пока пользователь на сайте
})();
</script>

<!-- ===== PM5 всплывающее окно запроса на ИО (принять / отказаться) ===== -->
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
<style>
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
  var endpoint = '<?php echo $_nav_base; ?>io_requests_poll.php';
  var overlay = document.getElementById('pm5-io-overlay');
  var bodyEl = document.getElementById('pm5-io-body');
  var acceptBtn = document.getElementById('pm5-io-accept');
  var declineBtn = document.getElementById('pm5-io-decline');
  var xBtn = document.getElementById('pm5-io-x');
  if (!overlay || !bodyEl || !acceptBtn || !declineBtn) return;

  var queue = [];      // ожидающие показа
  var current = null;  // показываемый сейчас
  var busy = false;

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
      var ms = it.matches.map(function(m){
        return '<li>' + esc(m.home) + ' — ' + esc(m.away) + (m.date ? '<span class="pm5-io-date">' + esc(m.date) + '</span>' : '') + '</li>';
      }).join('');
      html += '<div class="pm5-io-line pm5-io-matches"><span class="pm5-io-k">Матчи</span><span class="pm5-io-v"><ul>' + ms + '</ul></span></div>';
    }
    bodyEl.innerHTML = html;
  }

  function showNext(){
    if (current) return;
    if (!queue.length){ overlay.classList.remove('open'); return; }
    current = queue.shift();
    setBusy(false);
    render(current);
    overlay.classList.add('open');
  }

  function act(action){
    if (!current || busy) return;
    setBusy(true);
    var id = current.id;
    var body = new URLSearchParams();
    body.append('action', action);
    body.append('request_id', id);
    fetch(endpoint, {method:'POST', credentials:'same-origin', body:body})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (action === 'accept' && (!d || !d.ok)){
          bodyEl.innerHTML = '<div class="pm5-io-err">' + esc((d && d.error) || 'Не удалось принять запрос.') + '</div>';
          current = null;
          setTimeout(showNext, 1400);
          return;
        }
        current = null;
        showNext();
      })
      .catch(function(){ current = null; showNext(); });
  }

  acceptBtn.addEventListener('click', function(){ act('accept'); });
  declineBtn.addEventListener('click', function(){ act('decline'); });
  if (xBtn) xBtn.addEventListener('click', function(){ act('dismiss'); });

  function poll(){
    fetch(endpoint, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (!d || !d.ok || !d.items || !d.items.length) return;
        var known = {};
        if (current) known[current.id] = true;
        queue.forEach(function(q){ known[q.id] = true; });
        d.items.forEach(function(it){ if (!known[it.id]) queue.push(it); });
        showNext();
      })
      .catch(function(){});
  }
  poll();
  setInterval(poll, POLL_MS);
})();
</script>
<?php endif; ?>
