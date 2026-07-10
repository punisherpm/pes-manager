<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

date_default_timezone_set('Europe/Moscow');
$message = '';
$error = '';

// Разложение ТО по фазам (правила см. includes/check_transfer_window.php)
// Принимает timestamp начала и конца, возвращает массив фаз с label/from/to.
function pm5_window_phases($start_ts, $end_ts) {
    $loan_open_ts = $start_ts + 48 * 3600;                                  // открытие аренд/обменов
    $last_day_2359 = strtotime(date('Y-m-d', $end_ts) . ' 23:59:59');       // конец аренд/обменов
    $auction_listing_deadline = strtotime(date('Y-m-d', $end_ts) . ' 15:00:00'); // дедлайн создания лотов
    return array(
        array('label' => 'Драфты и выкупы',           'from' => $start_ts,    'to' => $loan_open_ts,             'note' => ''),
        array('label' => 'Аренды и обмены',           'from' => $loan_open_ts,'to' => $last_day_2359,            'note' => ''),
        array('label' => 'Аукционы — создание лотов', 'from' => $start_ts,    'to' => $auction_listing_deadline, 'note' => ''),
        array('label' => 'Аукционы — активные торги', 'from' => $start_ts,    'to' => $end_ts,                   'note' => '+ 10 мин на каждую ставку после ' . date('H:i', $end_ts)),
    );
}

function pm5_window_phases_html($start_ts, $end_ts) {
    $phases = pm5_window_phases($start_ts, $end_ts);
    $out = '<ul style="margin:4px 0 0 18px;padding:0;font-size:13px;line-height:1.5;">';
    foreach ($phases as $p) {
        $note = ($p['note'] !== '') ? ' <span style="color:#8b90a0;">(' . admin_h($p['note']) . ')</span>' : '';
        $out .= '<li><strong>' . admin_h($p['label']) . ':</strong> '
              . date('d.m H:i', $p['from']) . ' → ' . date('d.m H:i', $p['to']) . $note . '</li>';
    }
    $out .= '</ul>';
    return $out;
}

// Помощник: проверка что ТО не используется ни в одной сделке
function pm5_window_in_use($db, $window_id) {
    $wid = intval($window_id);
    $tables = array(
        array('transfer_listings', 'transfer_window_id'),
        array('transfer_loans', 'start_window_id'),
        array('transfer_loans', 'end_window_id'),
        array('transfer_loan_listings', 'loan_end_window_id'),
        array('transfer_exchanges', 'transfer_window_id'),
    );
    foreach ($tables as $t) {
        $res = mysql_query("SELECT COUNT(*) AS c FROM {$t[0]} WHERE {$t[1]} = $wid", $db);
        if ($res) {
            $row = mysql_fetch_assoc($res);
            if ((int)$row['c'] > 0) return true;
        }
    }
    return false;
}

// Есть ли колонка window_kind (для модуля прокачек: small/big).
function pm5_sw_has_window_kind($db) {
    static $h = null;
    if ($h === null) {
        $r = @mysql_query("SHOW COLUMNS FROM transfer_windows LIKE 'window_kind'", $db);
        $h = ($r && mysql_num_rows($r) > 0);
    }
    return $h;
}
// Нормализация типа окна из POST: '', 'small' или 'big'.
function pm5_sw_kind_in($v) {
    $v = is_string($v) ? strtolower(trim($v)) : '';
    return ($v === 'small' || $v === 'big') ? $v : '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'create') {
        $name = isset($_POST['name']) ? trim($_POST['name']) : '';
        $start_time = isset($_POST['start_time']) ? $_POST['start_time'] : '';
        $end_time = isset($_POST['end_time']) ? $_POST['end_time'] : '';

        if ($name === '' || $start_time === '' || $end_time === '') {
            $error = 'Все поля обязательны для заполнения.';
        } elseif (strtotime($start_time) >= strtotime($end_time)) {
            $error = 'Дата окончания должна быть позже даты начала.';
        } else {
            $escaped_name = mysql_real_escape_string($name);
            $escaped_start = mysql_real_escape_string(str_replace('T', ' ', $start_time));
            $escaped_end = mysql_real_escape_string(str_replace('T', ' ', $end_time));
            $kind = pm5_sw_kind_in(isset($_POST['window_kind']) ? $_POST['window_kind'] : '');
            if (pm5_sw_has_window_kind($db) && $kind !== '') {
                $ek = mysql_real_escape_string($kind);
                $query = "INSERT INTO transfer_windows (name, start_time, end_time, window_kind) VALUES ('$escaped_name', '$escaped_start', '$escaped_end', '$ek')";
            } else {
                $query = "INSERT INTO transfer_windows (name, start_time, end_time) VALUES ('$escaped_name', '$escaped_start', '$escaped_end')";
            }
            if (mysql_query($query, $db)) {
                $st_ts = strtotime(str_replace('T', ' ', $start_time));
                $en_ts = strtotime(str_replace('T', ' ', $end_time));
                $message = 'Трансферное окно «' . admin_h($name) . '» создано: '
                         . date('d.m.Y H:i', $st_ts) . ' → ' . date('d.m.Y H:i', $en_ts)
                         . pm5_window_phases_html($st_ts, $en_ts);
            } else {
                $error = 'Ошибка: ' . mysql_error($db);
            }
        }

    } elseif ($action === 'close' && isset($_POST['window_id'])) {
        $window_id = intval($_POST['window_id']);
        $now = date('Y-m-d H:i:s');
        if (mysql_query("UPDATE transfer_windows SET end_time = '$now' WHERE id = $window_id", $db)) {
            $message = 'ТО закрыто вручную.';
        } else {
            $error = 'Не удалось закрыть ТО: ' . mysql_error($db);
        }

    } elseif ($action === 'edit' && isset($_POST['window_id'])) {
        $window_id = intval($_POST['window_id']);
        $name = trim(isset($_POST['name']) ? $_POST['name'] : '');
        $start_time = isset($_POST['start_time']) ? $_POST['start_time'] : '';
        $end_time = isset($_POST['end_time']) ? $_POST['end_time'] : '';
        if ($name === '' || $start_time === '' || $end_time === '') {
            $error = 'Все поля обязательны.';
        } elseif (strtotime($start_time) >= strtotime($end_time)) {
            $error = 'Дата окончания должна быть позже даты начала.';
        } else {
            $en = mysql_real_escape_string($name);
            $es = mysql_real_escape_string(str_replace('T', ' ', $start_time));
            $ee = mysql_real_escape_string(str_replace('T', ' ', $end_time));
            $kind_set = '';
            if (pm5_sw_has_window_kind($db)) {
                $kind = pm5_sw_kind_in(isset($_POST['window_kind']) ? $_POST['window_kind'] : '');
                // '' (авто) → NULL, иначе явное значение.
                $kind_set = ', window_kind=' . ($kind === '' ? 'NULL' : "'" . mysql_real_escape_string($kind) . "'");
            }
            if (mysql_query("UPDATE transfer_windows SET name='$en', start_time='$es', end_time='$ee'$kind_set WHERE id=$window_id", $db)) {
                $message = 'ТО #' . $window_id . ' обновлено.';
            } else {
                $error = 'Не удалось обновить: ' . mysql_error($db);
            }
        }

    } elseif ($action === 'delete' && isset($_POST['window_id'])) {
        $window_id = intval($_POST['window_id']);
        if (pm5_window_in_use($db, $window_id)) {
            $error = 'Нельзя удалить ТО — оно используется в сделках (лоты, аренды, обмены).';
        } else {
            if (mysql_query("DELETE FROM transfer_windows WHERE id=$window_id", $db)) {
                $message = 'ТО #' . $window_id . ' удалено.';
            } else {
                $error = 'Не удалось удалить: ' . mysql_error($db);
            }
        }

    } elseif ($action === 'generate') {
        $first_start = isset($_POST['first_start']) ? $_POST['first_start'] : '';
        $cycles = max(1, intval(isset($_POST['cycles']) ? $_POST['cycles'] : 0));
        $dur_big = max(1, intval(isset($_POST['dur_big']) ? $_POST['dur_big'] : 7));
        $gap_after_big = max(0, intval(isset($_POST['gap_after_big']) ? $_POST['gap_after_big'] : 14));
        $dur_small = max(1, intval(isset($_POST['dur_small']) ? $_POST['dur_small'] : 3));
        $gap_after_small = max(0, intval(isset($_POST['gap_after_small']) ? $_POST['gap_after_small'] : 14));
        $start_number = floatval(isset($_POST['start_number']) ? $_POST['start_number'] : 1);
        $mode = isset($_POST['mode']) ? $_POST['mode'] : 'both';
        $dry_run = !empty($_POST['dry_run']);

        if ($first_start === '' || $cycles < 1) {
            $error = 'Укажите дату старта и количество циклов.';
        } else {
            $cursor = strtotime(str_replace('T', ' ', $first_start));
            if ($cursor === false) {
                $error = 'Некорректная дата старта.';
            } else {
                $plan = array();
                // Имя стартует со $start_number, увеличивается на 0.5 за каждое окно.
                // Целое число → большое; дробное .5 → малое.
                $n = $start_number;
                for ($i = 0; $i < $cycles; $i++) {
                    // Один цикл = одна или две позиции в зависимости от режима
                    $steps = array();
                    if ($mode === 'big_only') {
                        $steps[] = 'big';
                    } elseif ($mode === 'small_only') {
                        $steps[] = 'small';
                    } else {
                        // both: первый шаг — то, что соответствует текущему $n (целое=big, дробное=small),
                        // второй шаг — противоположный
                        $is_small = (fmod($n, 1) >= 0.5);
                        $steps[] = $is_small ? 'small' : 'big';
                        $steps[] = $is_small ? 'big' : 'small';
                    }
                    foreach ($steps as $kind) {
                        $dur = $kind === 'big' ? $dur_big : $dur_small;
                        $gap = $kind === 'big' ? $gap_after_big : $gap_after_small;
                        $end = $cursor + $dur * 86400;
                        $plan[] = array(
                            'name' => number_format($n, 1, '.', ''),
                            'start' => $cursor,
                            'end' => $end,
                            'kind' => $kind,
                        );
                        $cursor = $end + $gap * 86400;
                        $n += 0.5;
                    }
                }

                if (!$plan) {
                    $error = 'Не получилось спланировать окна — проверьте режим.';
                } else {
                    if ($dry_run) {
                        $message = 'Предпросмотр (' . count($plan) . ' окон):<br>';
                        foreach ($plan as $p) {
                            $message .= '• <strong>' . admin_h($p['name']) . '</strong> ('
                                . ($p['kind'] === 'big' ? 'большое' : 'малое') . ') — '
                                . date('Y-m-d H:i', $p['start']) . ' → ' . date('Y-m-d H:i', $p['end'])
                                . pm5_window_phases_html($p['start'], $p['end']);
                        }
                    } else {
                        $created = 0;
                        $err_inner = '';
                        $has_kind = pm5_sw_has_window_kind($db);
                        foreach ($plan as $p) {
                            $en = mysql_real_escape_string($p['name']);
                            $es = mysql_real_escape_string(date('Y-m-d H:i:s', $p['start']));
                            $ee = mysql_real_escape_string(date('Y-m-d H:i:s', $p['end']));
                            // Генератор знает тип окна ($p['kind']) — сохраняем явно для прокачек.
                            if ($has_kind) {
                                $ek = mysql_real_escape_string($p['kind']); // 'big' | 'small'
                                $ins_q = "INSERT INTO transfer_windows (name, start_time, end_time, window_kind) VALUES ('$en', '$es', '$ee', '$ek')";
                            } else {
                                $ins_q = "INSERT INTO transfer_windows (name, start_time, end_time) VALUES ('$en', '$es', '$ee')";
                            }
                            if (mysql_query($ins_q, $db)) {
                                $created++;
                            } else {
                                $err_inner = mysql_error($db);
                                break;
                            }
                        }
                        if ($err_inner !== '') {
                            $error = 'Создано ' . $created . ' из ' . count($plan) . '. Ошибка: ' . $err_inner;
                        } else {
                            $message = 'Создано ' . $created . ' трансферных окон.';
                        }
                    }
                }
            }
        }
    }
}

// Получаем максимальное число из существующих имён ТО для умного дефолта
$max_n_res = mysql_query("SELECT name FROM transfer_windows", $db);
$max_n = 0.0;
if ($max_n_res) {
    while ($r = mysql_fetch_assoc($max_n_res)) {
        if (preg_match('/^\d+(\.\d+)?$/', $r['name'])) {
            $v = floatval($r['name']);
            if ($v > $max_n) $max_n = $v;
        }
    }
}
$suggest_start_number = $max_n > 0 ? ($max_n + (fmod($max_n, 1) >= 0.5 ? 0.5 : 1.0)) : 1.0;

$windows = mysql_query('SELECT * FROM transfer_windows ORDER BY start_time DESC', $db);
$now = date('Y-m-d H:i:s');

admin_page_start('Трансферные окна', 'Создание, редактирование и генерация серии ТО.');
?>
<section class="panel">
    <?php if ($message): ?><div class="notice notice-success"><?php echo $message; /* allow inline <br> в превью */ ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error"><?php echo admin_h($error); ?></div><?php endif; ?>

    <h3>Создать одиночное ТО</h3>
    <form method="post">
        <input type="hidden" name="action" value="create">
        <div class="row">
            <div>
                <label for="name">Название</label>
                <input type="text" name="name" id="name" placeholder="1.0" required>
            </div>
            <div>
                <label for="start_time">Начало (МСК)</label>
                <input type="datetime-local" name="start_time" id="start_time" required>
            </div>
            <div>
                <label for="end_time">Окончание (МСК)</label>
                <input type="datetime-local" name="end_time" id="end_time" required>
            </div>
            <div>
                <label for="window_kind">Тип (для прокачек)</label>
                <select name="window_kind" id="window_kind">
                    <option value="">Авто (по имени)</option>
                    <option value="big">Большое (все прокачки)</option>
                    <option value="small">Малое (только аренда)</option>
                </select>
            </div>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Создать ТО</button></div>
    </form>
</section>

<section class="panel">
    <h3>Генератор серии ТО</h3>
    <p class="muted">Заранее раскидать ТО на весь сезон по шаблону: большое — пауза — малое — пауза, и так N циклов.<br>
       Имена: целое = большое (5 слотов зарплат), дробное .5 = малое (3 слота).</p>
    <form method="post">
        <input type="hidden" name="action" value="generate">
        <div class="row">
            <div>
                <label>Дата старта первого ТО (МСК)</label>
                <input type="datetime-local" name="first_start" required>
            </div>
            <div>
                <label>Количество циклов</label>
                <input type="number" name="cycles" min="1" max="50" value="5" required>
            </div>
            <div>
                <label>Стартовое число имени</label>
                <input type="number" name="start_number" step="0.5" min="1" value="<?php echo $suggest_start_number; ?>">
            </div>
            <div>
                <label>Режим</label>
                <select name="mode">
                    <option value="both">Чередование: большое + малое</option>
                    <option value="big_only">Только большие</option>
                    <option value="small_only">Только малые</option>
                </select>
            </div>
        </div>
        <div class="row">
            <div>
                <label>Длина большого (дней)</label>
                <input type="number" name="dur_big" min="1" value="7">
            </div>
            <div>
                <label>Пауза после большого (дней)</label>
                <input type="number" name="gap_after_big" min="0" value="14">
            </div>
            <div>
                <label>Длина малого (дней)</label>
                <input type="number" name="dur_small" min="1" value="3">
            </div>
            <div>
                <label>Пауза после малого (дней)</label>
                <input type="number" name="gap_after_small" min="0" value="14">
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit" name="dry_run" value="1">👁 Предпросмотр</button>
            <button class="btn btn-primary" type="submit" onclick="return confirm('Создать серию ТО? Все окна будут добавлены в БД.');">Сгенерировать</button>
        </div>
    </form>
</section>

<section class="panel">
    <h3>Список трансферных окон</h3>
    <table>
        <tr>
            <th>ID</th>
            <th>Название</th>
            <th>Начало</th>
            <th>Окончание</th>
            <th>Тип</th>
            <th>Статус</th>
            <th>Действия</th>
        </tr>
        <?php while ($window = mysql_fetch_assoc($windows)): ?>
            <?php
            $is_active = ($window['start_time'] <= $now && $window['end_time'] > $now);
            $is_future = ($window['start_time'] > $now);
            $is_past = ($window['end_time'] <= $now);
            $editing = (isset($_GET['edit']) && intval($_GET['edit']) === intval($window['id']));
            ?>
            <?php if ($editing): ?>
                <tr style="background:rgba(124,182,255,0.06);">
                    <td><?php echo intval($window['id']); ?></td>
                    <form method="post">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="window_id" value="<?php echo intval($window['id']); ?>">
                        <td><input type="text" name="name" value="<?php echo admin_h($window['name']); ?>" required style="width:80px;"></td>
                        <td><input type="datetime-local" name="start_time" value="<?php echo admin_h(str_replace(' ', 'T', substr($window['start_time'], 0, 16))); ?>" required></td>
                        <td><input type="datetime-local" name="end_time" value="<?php echo admin_h(str_replace(' ', 'T', substr($window['end_time'], 0, 16))); ?>" required></td>
                        <td>
                            <?php $ewk = isset($window['window_kind']) ? (string)$window['window_kind'] : ''; ?>
                            <select name="window_kind" style="width:96px;">
                                <option value="" <?php echo ($ewk === '' ? 'selected' : ''); ?>>Авто</option>
                                <option value="big" <?php echo ($ewk === 'big' ? 'selected' : ''); ?>>Большое</option>
                                <option value="small" <?php echo ($ewk === 'small' ? 'selected' : ''); ?>>Малое</option>
                            </select>
                        </td>
                        <td><?php echo $is_active ? 'Активно' : ($is_future ? 'Будущее' : 'Прошло'); ?></td>
                        <td>
                            <button class="btn btn-primary" type="submit">💾</button>
                            <a class="btn" href="start_window.php">Отмена</a>
                        </td>
                    </form>
                </tr>
            <?php else: ?>
                <?php
                $w_start_ts = strtotime($window['start_time']);
                $w_end_ts = strtotime($window['end_time']);
                ?>
                <tr>
                    <td><?php echo intval($window['id']); ?></td>
                    <td>
                        <?php echo admin_h($window['name']); ?>
                        <?php if (!$is_past): ?>
                            <details style="margin-top:4px;">
                                <summary style="cursor:pointer;color:#7cb6ff;font-size:12px;">📅 фазы</summary>
                                <?php echo pm5_window_phases_html($w_start_ts, $w_end_ts); ?>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td><?php echo admin_h($window['start_time']); ?></td>
                    <td><?php echo admin_h($window['end_time']); ?></td>
                    <td>
                        <?php
                        $wk = isset($window['window_kind']) ? (string)$window['window_kind'] : '';
                        if ($wk === 'big') echo 'Большое';
                        elseif ($wk === 'small') echo 'Малое';
                        else echo '<span class="muted">авто</span>';
                        ?>
                    </td>
                    <td>
                        <?php if ($is_active): ?>
                            <span style="color:#7fff7f;">Активно</span>
                        <?php elseif ($is_future): ?>
                            <span style="color:#7cb6ff;">Будущее</span>
                        <?php else: ?>
                            <span class="muted">Прошло</span>
                        <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                        <a class="btn" href="start_window.php?edit=<?php echo intval($window['id']); ?>">✏ Изменить</a>
                        <?php if ($is_active): ?>
                            <form method="post" class="inline-form" onsubmit="return confirm('Закрыть ТО сейчас?');">
                                <input type="hidden" name="action" value="close">
                                <input type="hidden" name="window_id" value="<?php echo intval($window['id']); ?>">
                                <button class="btn btn-danger" type="submit">Закрыть</button>
                            </form>
                        <?php endif; ?>
                        <?php if (!$is_active): ?>
                            <form method="post" class="inline-form" onsubmit="return confirm('Удалить ТО? Действие необратимо.');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="window_id" value="<?php echo intval($window['id']); ?>">
                                <button class="btn btn-danger" type="submit">🗑</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
        <?php endwhile; ?>
    </table>
</section>
<?php admin_page_end(); ?>
