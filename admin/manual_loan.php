<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/db_old.php';
require_once '../includes/loan_helpers.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён.');
}

$success = '';
$error = '';

$action = isset($_POST['action']) ? $_POST['action'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'move_player') {
    $mv_player_id = isset($_POST['mv_player_id']) ? intval($_POST['mv_player_id']) : 0;
    $mv_target_club_id = isset($_POST['mv_target_club_id']) ? intval($_POST['mv_target_club_id']) : 0;

    if ($mv_player_id <= 0 || $mv_target_club_id <= 0) {
        $error = 'Выберите игрока и клуб назначения.';
    } else {
        $res_p = mysql_query("SELECT id, name, club_id FROM players WHERE id = $mv_player_id LIMIT 1", $db);
        if (!$res_p || mysql_num_rows($res_p) == 0) {
            $error = 'Игрок не найден.';
        } else {
            $pl = mysql_fetch_assoc($res_p);
            $check_club = mysql_query("SELECT name FROM clubs WHERE id = $mv_target_club_id LIMIT 1", $db);
            if (!$check_club || mysql_num_rows($check_club) == 0) {
                $error = 'Клуб назначения не найден.';
            } elseif (intval($pl['club_id']) === $mv_target_club_id) {
                $error = 'Игрок уже в этом клубе.';
            } else {
                $club_name = mysql_result($check_club, 0);
                $ok = mysql_query("UPDATE players SET club_id = $mv_target_club_id WHERE id = $mv_player_id", $db);
                if ($ok) {
                    $success = 'Игрок ' . admin_h($pl['name']) . ' перемещён в клуб ' . admin_h($club_name) . '.';
                } else {
                    $error = 'Не удалось переместить игрока: ' . mysql_error($db);
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== 'move_player') {
    $player_id        = isset($_POST['player_id'])        ? intval($_POST['player_id'])        : 0;
    $lender_club_id   = isset($_POST['lender_club_id'])   ? intval($_POST['lender_club_id'])   : 0;
    $borrower_club_id = isset($_POST['borrower_club_id']) ? intval($_POST['borrower_club_id']) : 0;
    $return_window    = isset($_POST['return_window_name']) ? trim((string)$_POST['return_window_name']) : '';
    $compensation     = isset($_POST['compensation'])     ? intval($_POST['compensation'])     : 0;

    if ($player_id <= 0 || $lender_club_id <= 0 || $borrower_club_id <= 0 || $return_window === '') {
        $error = 'Заполните все обязательные поля.';
    } elseif ($lender_club_id === $borrower_club_id) {
        $error = 'Клуб-арендодатель и клуб-арендатор должны различаться.';
    } elseif (!preg_match('/^\d+\.\d$/', $return_window)) {
        $error = 'ТО возврата должно быть в формате X.Y (например, 1.5 или 2.0).';
    } else {
        $res_p = mysql_query("SELECT id, club_id FROM players WHERE id = $player_id LIMIT 1", $db);
        if (!$res_p || mysql_num_rows($res_p) == 0) {
            $error = 'Игрок не найден.';
        } else {
            $player = mysql_fetch_assoc($res_p);
            $check_lender = mysql_query("SELECT id FROM clubs WHERE id = $lender_club_id LIMIT 1", $db);
            $check_borrower = mysql_query("SELECT id FROM clubs WHERE id = $borrower_club_id LIMIT 1", $db);
            if (!$check_lender || mysql_num_rows($check_lender) == 0 || !$check_borrower || mysql_num_rows($check_borrower) == 0) {
                $error = 'Один из клубов не найден.';
            } else {
                $exist = mysql_query("SELECT id FROM transfer_loans WHERE player_id = $player_id AND status='active' LIMIT 1", $db);
                if ($exist && mysql_num_rows($exist) > 0) {
                    $error = 'У этого игрока уже есть активная аренда.';
                }
            }
        }

        if (!$error) {
            $window = pm5_get_active_window($db);
            $start_window_id = $window ? intval($window['id']) : 0;
            if ($start_window_id <= 0) {
                $last_res = mysql_query("SELECT id FROM transfer_windows WHERE start_time <= NOW() ORDER BY start_time DESC LIMIT 1", $db);
                if ($last_res && mysql_num_rows($last_res) > 0) {
                    $start_window_id = intval(mysql_result($last_res, 0));
                }
            }
            // Если ни одного ТО ещё не было — пишем 0. start_window_id используется только
            // для лимитов в обычной аукционной аренде; cron возвращает игрока по return_window_name.
        }

        if (!$error) {
            $end_window_id = pm5_get_window_id_by_name($return_window, $db);
            $end_window_id_sql = $end_window_id > 0 ? $end_window_id : 'NULL';
            $return_window_esc = mysql_real_escape_string($return_window);
            $now = date('Y-m-d H:i:s');

            $ins_ok = mysql_query("INSERT INTO transfer_loans
                (listing_id, player_id, lender_club_id, borrower_club_id, compensation,
                 start_window_id, end_window_id, return_window_name, started_at, status)
                VALUES
                (0, $player_id, $lender_club_id, $borrower_club_id, $compensation,
                 $start_window_id, $end_window_id_sql, '$return_window_esc', '$now', 'active')", $db);

            if (!$ins_ok) {
                $error = 'Не удалось создать запись аренды: ' . mysql_error($db);
            } else {
                if (intval($player['club_id']) !== $borrower_club_id) {
                    mysql_query("UPDATE players SET club_id = $borrower_club_id WHERE id = $player_id", $db);
                }
                $success = 'Аренда оформлена. Игрок вернётся в клуб-арендодатель на ТО ' . admin_h($return_window) . '.';
            }
        }
    }
}

$clubs = array();
$clubs_res = mysql_query("SELECT id, name FROM clubs ORDER BY name", $db);
while ($c = mysql_fetch_assoc($clubs_res)) {
    $clubs[intval($c['id'])] = $c['name'];
}

$all_players = array();
$players_res = mysql_query("SELECT id, name, club_id FROM players ORDER BY name", $db);
while ($p = mysql_fetch_assoc($players_res)) {
    $all_players[] = array(
        'id'      => intval($p['id']),
        'name'    => $p['name'],
        'club_id' => intval($p['club_id']),
    );
}

$windows_res = mysql_query("SELECT name FROM transfer_windows ORDER BY name", $db);
$existing_windows = array();
while ($w = mysql_fetch_assoc($windows_res)) {
    $existing_windows[] = $w['name'];
}

$active_loans_res = mysql_query("
    SELECT tl.id, tl.player_id, tl.lender_club_id, tl.borrower_club_id,
           tl.return_window_name, tl.started_at, tl.compensation,
           p.name AS player_name,
           cl.name AS lender_name,
           cb.name AS borrower_name
    FROM transfer_loans tl
    LEFT JOIN players p ON p.id = tl.player_id
    LEFT JOIN clubs cl ON cl.id = tl.lender_club_id
    LEFT JOIN clubs cb ON cb.id = tl.borrower_club_id
    WHERE tl.status = 'active'
    ORDER BY tl.started_at DESC
", $db);

admin_page_start('Ручное оформление аренды', 'Зафиксировать аренду игрока без аукциона — для начальной настройки сезона.');
?>
<section class="panel">
    <?php if ($success): ?><div class="notice notice-success"><?php echo $success; ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <form method="post">
        <input type="hidden" name="action" value="create_loan">
        <div class="row">
            <div style="position: relative;">
                <label for="player_search">Игрок (поиск по фамилии)</label>
                <input type="text" id="player_search" autocomplete="off" placeholder="Начните вводить фамилию...">
                <input type="hidden" name="player_id" id="player_id" value="0" required>
                <div id="player_results" style="display:none; position:absolute; left:0; right:0; top:100%; margin-top:4px; max-height:280px; overflow-y:auto; background:#0d0f1a; border:1px solid var(--border-subtle); border-radius:var(--radius-sm); z-index:50; box-shadow:var(--shadow-card);"></div>
                <div class="muted" id="player_chosen" style="margin-top:6px; font-size:11px;">Игрок не выбран.</div>
            </div>
            <div>
                <label for="lender_club_id">Клуб-арендодатель (откуда ушёл)</label>
                <select name="lender_club_id" id="lender_club_id" required>
                    <option value="0">— Выберите клуб —</option>
                    <?php foreach ($clubs as $cid => $cname): ?>
                        <option value="<?php echo $cid; ?>"><?php echo admin_h($cname); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="muted" style="margin-top:6px; font-size:11px;">Игрок вернётся в этот клуб.</div>
            </div>
        </div>

        <div class="row">
            <div>
                <label for="borrower_club_id">Клуб-арендатор (где сейчас играет)</label>
                <select name="borrower_club_id" id="borrower_club_id" required>
                    <option value="0">— Выберите клуб —</option>
                    <?php foreach ($clubs as $cid => $cname): ?>
                        <option value="<?php echo $cid; ?>"><?php echo admin_h($cname); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="muted" style="margin-top:6px; font-size:11px;">Если текущий клуб игрока отличается — он будет переведён сюда.</div>
            </div>
            <div>
                <label for="return_window_name">ТО возврата</label>
                <input type="text" name="return_window_name" id="return_window_name" placeholder="например, 2.0" list="windows_list" required>
                <datalist id="windows_list">
                    <?php foreach ($existing_windows as $wn): ?>
                        <option value="<?php echo admin_h($wn); ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <div class="muted" style="margin-top:6px; font-size:11px;">Формат X.Y. Когда наступит ТО с этим именем — cron вернёт игрока.</div>
            </div>
        </div>

        <div class="row">
            <div>
                <label for="compensation">Компенсация (опционально, в абсолютных значениях)</label>
                <input type="number" name="compensation" id="compensation" value="0" min="0" step="500000">
                <div class="muted" style="margin-top:6px; font-size:11px;">По умолчанию 0. Деньги между клубами не перемещаются — только фиксируется значение в записи.</div>
            </div>
        </div>

        <div class="actions">
            <button class="btn btn-primary" type="submit"><i class="fa fa-arrows-rotate"></i> Оформить аренду</button>
        </div>
    </form>
</section>

<section class="panel">
    <h3>Ручное перемещение игрока</h3>
    <div class="muted" style="margin-bottom:12px; font-size:12px;">Просто меняет <code>players.club_id</code>. Без записей в истории трансферов, без денег. Используй для исправления составов.</div>
    <form method="post">
        <input type="hidden" name="action" value="move_player">
        <div class="row">
            <div style="position: relative;">
                <label for="mv_player_search">Игрок (поиск по фамилии)</label>
                <input type="text" id="mv_player_search" autocomplete="off" placeholder="Начните вводить фамилию...">
                <input type="hidden" name="mv_player_id" id="mv_player_id" value="0" required>
                <div id="mv_player_results" style="display:none; position:absolute; left:0; right:0; top:100%; margin-top:4px; max-height:280px; overflow-y:auto; background:#0d0f1a; border:1px solid var(--border-subtle); border-radius:var(--radius-sm); z-index:50; box-shadow:var(--shadow-card);"></div>
                <div class="muted" id="mv_player_chosen" style="margin-top:6px; font-size:11px;">Игрок не выбран.</div>
            </div>
            <div>
                <label for="mv_target_club_id">Переместить в клуб</label>
                <select name="mv_target_club_id" id="mv_target_club_id" required>
                    <option value="0">— Выберите клуб —</option>
                    <?php foreach ($clubs as $cid => $cname): ?>
                        <option value="<?php echo $cid; ?>"><?php echo admin_h($cname); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><i class="fa fa-right-left"></i> Переместить</button>
        </div>
    </form>
</section>

<section class="panel">
    <h3>Активные аренды</h3>
    <?php if ($active_loans_res && mysql_num_rows($active_loans_res) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Игрок</th>
                    <th>Из клуба</th>
                    <th>В клуб</th>
                    <th>Возврат на ТО</th>
                    <th>Компенсация</th>
                    <th>Создана</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($l = mysql_fetch_assoc($active_loans_res)): ?>
                <tr>
                    <td><?php echo admin_h($l['player_name']); ?></td>
                    <td><?php echo admin_h($l['lender_name']); ?></td>
                    <td><?php echo admin_h($l['borrower_name']); ?></td>
                    <td><?php echo admin_h($l['return_window_name']); ?></td>
                    <td><?php echo intval($l['compensation']) > 0 ? number_format(intval($l['compensation'])/1000000, 1, '.', ' ') . ' млн' : '—'; ?></td>
                    <td class="muted"><?php echo admin_h($l['started_at']); ?></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="muted">Активных аренд нет.</div>
    <?php endif; ?>
</section>

<script>
(function(){
    var allPlayers = <?php echo json_encode($all_players); ?>;
    var clubs = <?php
        $js = array();
        foreach ($clubs as $cid => $cname) { $js[$cid] = $cname; }
        echo json_encode($js);
    ?>;
    if (!allPlayers || !allPlayers.length) {
        console.warn('manual_loan: список игроков пуст или не загрузился.', allPlayers);
    } else {
        console.log('manual_loan: загружено игроков:', allPlayers.length);
    }

    function norm(s) { return (s || '').toString().toLowerCase().trim(); }
    function escapeHtml(s) {
        return (s || '').toString()
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function attachSearch(opts) {
        var search  = document.getElementById(opts.searchId);
        var hidden  = document.getElementById(opts.hiddenId);
        var results = document.getElementById(opts.resultsId);
        var chosen  = document.getElementById(opts.chosenId);
        if (!search || !hidden || !results || !chosen) return;

        function pick(p) {
            hidden.value = p.id;
            search.value = p.name;
            results.style.display = 'none';
            var clubName = clubs[p.club_id] || '— без клуба —';
            chosen.textContent = 'Выбран: ' + p.name + ' (сейчас в: ' + clubName + ')';
            if (typeof opts.onPick === 'function') opts.onPick(p);
        }

        function render(list) {
            results.innerHTML = '';
            if (!list.length) { results.style.display = 'none'; return; }
            for (var i = 0; i < list.length && i < 30; i++) {
                (function(p){
                    var row = document.createElement('div');
                    row.style.cssText = 'padding:8px 12px; cursor:pointer; border-bottom:1px solid var(--border-subtle); font-size:13px;';
                    var clubName = clubs[p.club_id] || '— без клуба —';
                    row.innerHTML = '<div style="color:var(--text-main)">' + escapeHtml(p.name) + '</div>' +
                                    '<div style="color:var(--text-muted); font-size:11px; margin-top:2px;">Сейчас: ' + escapeHtml(clubName) + '</div>';
                    row.addEventListener('mouseenter', function(){ row.style.background = 'rgba(181,255,59,0.08)'; });
                    row.addEventListener('mouseleave', function(){ row.style.background = ''; });
                    row.addEventListener('mousedown', function(e){ e.preventDefault(); pick(p); });
                    results.appendChild(row);
                })(list[i]);
            }
            results.style.display = 'block';
        }

        function doSearch() {
            var q = norm(search.value);
            hidden.value = '0';
            if (q.length < 2) {
                results.style.display = 'none';
                chosen.textContent = 'Игрок не выбран.';
                return;
            }
            var matches = [];
            for (var i = 0; i < allPlayers.length; i++) {
                if (norm(allPlayers[i].name).indexOf(q) !== -1) {
                    matches.push(allPlayers[i]);
                    if (matches.length >= 30) break;
                }
            }
            render(matches);
            chosen.textContent = matches.length ? ('Найдено: ' + matches.length + ' (выберите из списка)') : 'Ничего не найдено.';
        }

        search.addEventListener('input', doSearch);
        search.addEventListener('focus', function(){ if (search.value.length >= 2) doSearch(); });
        document.addEventListener('click', function(e){
            if (e.target !== search && !results.contains(e.target)) {
                results.style.display = 'none';
            }
        });
    }

    var info1 = document.getElementById('player_chosen');
    var info2 = document.getElementById('mv_player_chosen');
    var cnt = (allPlayers && allPlayers.length) ? allPlayers.length : 0;
    var initText = 'Игрок не выбран. В базе: ' + cnt + '. Введите ≥2 символа.';
    if (info1) info1.textContent = initText;
    if (info2) info2.textContent = initText;

    var borrowerEl = document.getElementById('borrower_club_id');
    attachSearch({
        searchId: 'player_search', hiddenId: 'player_id',
        resultsId: 'player_results', chosenId: 'player_chosen',
        onPick: function(p) {
            if (p.club_id && borrowerEl && borrowerEl.value === '0') {
                borrowerEl.value = p.club_id;
            }
        }
    });

    attachSearch({
        searchId: 'mv_player_search', hiddenId: 'mv_player_id',
        resultsId: 'mv_player_results', chosenId: 'mv_player_chosen'
    });
})();
</script>
<?php admin_page_end(); ?>
