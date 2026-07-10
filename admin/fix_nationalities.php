<?php
require_once '../includes/auth.php';
require_once '../includes/db_old.php';
require_once '_layout.php';

if (!admin_is_allowed()) {
    die('Доступ запрещён');
}

/*
 * Словарь: национальность (прилагательное) => название страны.
 * Ключи — в нижнем регистре, сопоставление регистронезависимое.
 * Если значение в players.nationality уже совпадает со страной (Switzerland,
 * Spain ...), оно не попадёт в словарь как ключ и останется без изменений.
 */
$nationality_map = array(
    // Европа
    'swiss' => 'Switzerland',
    'spanish' => 'Spain',
    'french' => 'France',
    'german' => 'Germany',
    'italian' => 'Italy',
    'english' => 'England',
    'british' => 'England',
    'dutch' => 'Netherlands',
    'portuguese' => 'Portugal',
    'belgian' => 'Belgium',
    'croatian' => 'Croatia',
    'serbian' => 'Serbia',
    'polish' => 'Poland',
    'danish' => 'Denmark',
    'swedish' => 'Sweden',
    'norwegian' => 'Norway',
    'finnish' => 'Finland',
    'austrian' => 'Austria',
    'czech' => 'Czech Republic',
    'slovak' => 'Slovakia',
    'slovakian' => 'Slovakia',
    'slovenian' => 'Slovenia',
    'slovene' => 'Slovenia',
    'hungarian' => 'Hungary',
    'romanian' => 'Romania',
    'bulgarian' => 'Bulgaria',
    'greek' => 'Greece',
    'turkish' => 'Turkey',
    'russian' => 'Russia',
    'ukrainian' => 'Ukraine',
    'scottish' => 'Scotland',
    'welsh' => 'Wales',
    'irish' => 'Ireland',
    'northern irish' => 'Northern Ireland',
    'icelandic' => 'Iceland',
    'albanian' => 'Albania',
    'bosnian' => 'Bosnia and Herzegovina',
    'montenegrin' => 'Montenegro',
    'macedonian' => 'North Macedonia',
    'kosovar' => 'Kosovo',
    'georgian' => 'Georgia',
    'armenian' => 'Armenia',
    'azerbaijani' => 'Azerbaijan',
    'belarusian' => 'Belarus',
    'lithuanian' => 'Lithuania',
    'latvian' => 'Latvia',
    'estonian' => 'Estonia',
    'moldovan' => 'Moldova',
    'cypriot' => 'Cyprus',
    'maltese' => 'Malta',
    'luxembourgish' => 'Luxembourg',
    'faroese' => 'Faroe Islands',
    'andorran' => 'Andorra',
    'gibraltarian' => 'Gibraltar',
    // Америка
    'brazilian' => 'Brazil',
    'argentine' => 'Argentina',
    'argentinian' => 'Argentina',
    'argentinean' => 'Argentina',
    'uruguayan' => 'Uruguay',
    'colombian' => 'Colombia',
    'chilean' => 'Chile',
    'peruvian' => 'Peru',
    'paraguayan' => 'Paraguay',
    'ecuadorian' => 'Ecuador',
    'venezuelan' => 'Venezuela',
    'bolivian' => 'Bolivia',
    'mexican' => 'Mexico',
    'american' => 'United States',
    'canadian' => 'Canada',
    'costa rican' => 'Costa Rica',
    'panamanian' => 'Panama',
    'honduran' => 'Honduras',
    'salvadoran' => 'El Salvador',
    'guatemalan' => 'Guatemala',
    'nicaraguan' => 'Nicaragua',
    'jamaican' => 'Jamaica',
    'trinidadian' => 'Trinidad and Tobago',
    'haitian' => 'Haiti',
    'cuban' => 'Cuba',
    'curacaoan' => 'Curacao',
    // Африка
    'nigerian' => 'Nigeria',
    'ghanaian' => 'Ghana',
    'senegalese' => 'Senegal',
    'ivorian' => 'Ivory Coast',
    'cameroonian' => 'Cameroon',
    'egyptian' => 'Egypt',
    'moroccan' => 'Morocco',
    'algerian' => 'Algeria',
    'tunisian' => 'Tunisia',
    'malian' => 'Mali',
    'guinean' => 'Guinea',
    'south african' => 'South Africa',
    'congolese' => 'DR Congo',
    'gabonese' => 'Gabon',
    'burkinabe' => 'Burkina Faso',
    'togolese' => 'Togo',
    'kenyan' => 'Kenya',
    'zambian' => 'Zambia',
    'angolan' => 'Angola',
    'cape verdean' => 'Cape Verde',
    'equatorial guinean' => 'Equatorial Guinea',
    'comoran' => 'Comoros',
    'comorian' => 'Comoros',
    'mozambican' => 'Mozambique',
    'namibian' => 'Namibia',
    'zimbabwean' => 'Zimbabwe',
    'ugandan' => 'Uganda',
    'tanzanian' => 'Tanzania',
    'sudanese' => 'Sudan',
    'libyan' => 'Libya',
    'beninese' => 'Benin',
    'nigerien' => 'Niger',
    'mauritanian' => 'Mauritania',
    'liberian' => 'Liberia',
    'sierra leonean' => 'Sierra Leone',
    'gambian' => 'Gambia',
    'bissau-guinean' => 'Guinea-Bissau',
    'central african' => 'Central African Republic',
    'chadian' => 'Chad',
    'ethiopian' => 'Ethiopia',
    'malagasy' => 'Madagascar',
    'rwandan' => 'Rwanda',
    'burundian' => 'Burundi',
    // Азия / Ближний Восток
    'japanese' => 'Japan',
    'south korean' => 'South Korea',
    'korean' => 'South Korea',
    'north korean' => 'North Korea',
    'chinese' => 'China',
    'australian' => 'Australia',
    'new zealander' => 'New Zealand',
    'indian' => 'India',
    'indonesian' => 'Indonesia',
    'thai' => 'Thailand',
    'vietnamese' => 'Vietnam',
    'filipino' => 'Philippines',
    'malaysian' => 'Malaysia',
    'singaporean' => 'Singapore',
    'uzbek' => 'Uzbekistan',
    'kazakh' => 'Kazakhstan',
    'kyrgyz' => 'Kyrgyzstan',
    'tajik' => 'Tajikistan',
    'turkmen' => 'Turkmenistan',
    'iranian' => 'Iran',
    'iraqi' => 'Iraq',
    'saudi' => 'Saudi Arabia',
    'qatari' => 'Qatar',
    'emirati' => 'United Arab Emirates',
    'israeli' => 'Israel',
    'jordanian' => 'Jordan',
    'lebanese' => 'Lebanon',
    'syrian' => 'Syria',
    'kuwaiti' => 'Kuwait',
    'bahraini' => 'Bahrain',
    'omani' => 'Oman',
    'yemeni' => 'Yemen',
    'palestinian' => 'Palestine',
);

/* Построение списка предлагаемых изменений по фактическим данным в БД. */
function build_nationality_changes($db, $nationality_map) {
    $changes = array();   // [ ['old' => ..., 'new' => ..., 'count' => N], ... ]
    $unknown = array();   // значения, которых нет в словаре (останутся как есть)

    $res = mysql_query(
        "SELECT nationality AS val, COUNT(*) AS cnt
         FROM players
         WHERE nationality IS NOT NULL AND nationality <> ''
         GROUP BY nationality
         ORDER BY nationality ASC",
        $db
    );
    if (!$res) {
        return array('changes' => $changes, 'unknown' => $unknown, 'error' => mysql_error($db));
    }

    while ($row = mysql_fetch_assoc($res)) {
        $val = $row['val'];
        $cnt = intval($row['cnt']);
        $key = strtolower(trim($val));
        if (isset($nationality_map[$key])) {
            $new = $nationality_map[$key];
            if ($new !== $val) {
                $changes[] = array('old' => $val, 'new' => $new, 'count' => $cnt);
            }
            // иначе уже корректно (совпадает) — пропускаем
        } else {
            $unknown[] = array('val' => $val, 'count' => $cnt);
        }
    }
    return array('changes' => $changes, 'unknown' => $unknown, 'error' => null);
}

$message = '';
$message_type = 'info';
$applied = array();

/* Применение изменений. Пересчитываем заново на сервере — клиенту не доверяем. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'apply') {
    $data = build_nationality_changes($db, $nationality_map);
    $total_rows = 0;
    foreach ($data['changes'] as $ch) {
        $old_esc = mysql_real_escape_string($ch['old']);
        $new_esc = mysql_real_escape_string($ch['new']);
        $ok = mysql_query("UPDATE players SET nationality = '$new_esc' WHERE nationality = '$old_esc'", $db);
        if ($ok) {
            $affected = mysql_affected_rows($db);
            $total_rows += $affected;
            $applied[] = array('old' => $ch['old'], 'new' => $ch['new'], 'count' => $affected);
        }
    }
    $message = 'Готово. Обновлено игроков: ' . $total_rows . ' (затронуто значений: ' . count($applied) . ').';
    $message_type = 'success';
}

/* Текущее состояние для предпросмотра. */
$data = build_nationality_changes($db, $nationality_map);
$changes = $data['changes'];
$unknown = $data['unknown'];

admin_page_start('Национальности → страны', 'Замена прилагательных (Swiss) на названия стран (Switzerland) в поле players.nationality.');
?>
<section class="panel">
    <?php if ($message): ?>
        <div class="notice notice-<?php echo $message_type === 'success' ? 'success' : 'info'; ?>">
            <?php echo admin_h($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($applied): ?>
        <h3>Применённые изменения</h3>
        <table>
            <thead><tr><th>Было</th><th>Стало</th><th>Игроков</th></tr></thead>
            <tbody>
            <?php foreach ($applied as $a): ?>
                <tr>
                    <td><?php echo admin_h($a['old']); ?></td>
                    <td style="color:var(--accent);"><?php echo admin_h($a['new']); ?></td>
                    <td><?php echo intval($a['count']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (!empty($data['error'])): ?>
        <div class="notice notice-error">Ошибка запроса: <?php echo admin_h($data['error']); ?></div>
    <?php endif; ?>

    <h3 style="margin-top:20px;">Предпросмотр изменений</h3>
    <?php if (empty($changes)): ?>
        <p class="muted">Нечего менять — все известные национальности уже записаны как названия стран.</p>
    <?php else: ?>
        <p class="muted" style="margin-bottom:10px;">
            Будет изменено значений: <strong><?php echo count($changes); ?></strong>.
            Всего игроков: <strong><?php
                $sum = 0; foreach ($changes as $c) { $sum += $c['count']; } echo $sum;
            ?></strong>.
        </p>
        <table>
            <thead><tr><th>Сейчас (национальность)</th><th>Станет (страна)</th><th>Игроков</th></tr></thead>
            <tbody>
            <?php foreach ($changes as $c): ?>
                <tr>
                    <td><?php echo admin_h($c['old']); ?></td>
                    <td style="color:var(--accent);"><?php echo admin_h($c['new']); ?></td>
                    <td><?php echo intval($c['count']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <form method="post" onsubmit="return confirm('Применить замену национальностей на названия стран? Действие изменит данные в таблице players.');">
            <input type="hidden" name="action" value="apply">
            <div class="actions">
                <button class="btn btn-primary" type="submit">
                    <i class="fa-solid fa-check"></i> Применить изменения
                </button>
            </div>
        </form>
    <?php endif; ?>

    <?php if (!empty($unknown)): ?>
        <h4>Не распознаны (останутся без изменений)</h4>
        <p class="muted" style="margin-bottom:8px;">
            Этих значений нет в словаре — они либо уже являются названием страны, либо требуют ручной проверки.
            Если среди них есть национальности, которые нужно заменить, скажи — добавлю их в словарь.
        </p>
        <table>
            <thead><tr><th>Значение</th><th>Игроков</th></tr></thead>
            <tbody>
            <?php foreach ($unknown as $u): ?>
                <tr>
                    <td><?php echo admin_h($u['val']); ?></td>
                    <td><?php echo intval($u['count']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>
