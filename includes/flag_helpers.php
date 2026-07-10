<?php
// Маппинг национальностей (Sofifa-стиль, английские названия) → ISO 3166-1 alpha-2.
// Несколько ключей могут вести на один и тот же код (синонимы).
// UK home nations имеют псевдо-коды flagcdn (gb-eng, gb-sct, gb-wls, gb-nir).

function pm5_nationality_iso_map() {
    static $map = null;
    if ($map !== null) return $map;

    $raw = array(
        // Европа
        'albania' => 'al', 'andorra' => 'ad', 'armenia' => 'am', 'austria' => 'at',
        'azerbaijan' => 'az', 'belarus' => 'by', 'belgium' => 'be',
        'bosnia and herzegovina' => 'ba', 'bosnia-herzegovina' => 'ba', 'bosnia' => 'ba',
        'bulgaria' => 'bg', 'croatia' => 'hr', 'cyprus' => 'cy',
        'czech republic' => 'cz', 'czechia' => 'cz',
        'denmark' => 'dk', 'england' => 'gb-eng', 'estonia' => 'ee',
        'faroe islands' => 'fo', 'finland' => 'fi', 'france' => 'fr',
        'georgia' => 'ge', 'germany' => 'de', 'gibraltar' => 'gi', 'greece' => 'gr',
        'hungary' => 'hu', 'iceland' => 'is',
        'ireland' => 'ie', 'republic of ireland' => 'ie',
        'israel' => 'il', 'italy' => 'it', 'kazakhstan' => 'kz', 'kosovo' => 'xk',
        'latvia' => 'lv', 'liechtenstein' => 'li', 'lithuania' => 'lt',
        'luxembourg' => 'lu', 'malta' => 'mt', 'moldova' => 'md', 'montenegro' => 'me',
        'netherlands' => 'nl', 'holland' => 'nl',
        'north macedonia' => 'mk', 'macedonia' => 'mk', 'fyr macedonia' => 'mk',
        'northern ireland' => 'gb-nir', 'norway' => 'no', 'poland' => 'pl',
        'portugal' => 'pt', 'romania' => 'ro', 'russia' => 'ru', 'san marino' => 'sm',
        'scotland' => 'gb-sct', 'serbia' => 'rs', 'serbia and montenegro' => 'rs',
        'slovakia' => 'sk', 'slovenia' => 'si',
        'spain' => 'es', 'sweden' => 'se', 'switzerland' => 'ch', 'turkey' => 'tr',
        'türkiye' => 'tr', 'ukraine' => 'ua', 'wales' => 'gb-wls',
        'united kingdom' => 'gb', 'great britain' => 'gb',

        // Южная Америка
        'argentina' => 'ar', 'bolivia' => 'bo', 'brazil' => 'br', 'chile' => 'cl',
        'colombia' => 'co', 'ecuador' => 'ec', 'paraguay' => 'py', 'peru' => 'pe',
        'uruguay' => 'uy', 'venezuela' => 've',

        // Северная/Центральная Америка и Кариб
        'canada' => 'ca', 'mexico' => 'mx',
        'united states' => 'us', 'united states of america' => 'us', 'usa' => 'us', 'us' => 'us',
        'costa rica' => 'cr', 'honduras' => 'hn', 'jamaica' => 'jm', 'panama' => 'pa',
        'cuba' => 'cu', 'el salvador' => 'sv', 'guatemala' => 'gt', 'haiti' => 'ht',
        'nicaragua' => 'ni', 'trinidad and tobago' => 'tt', 'curaçao' => 'cw', 'curacao' => 'cw',
        'dominican republic' => 'do', 'puerto rico' => 'pr', 'bermuda' => 'bm',

        // Африка
        'algeria' => 'dz', 'angola' => 'ao', 'benin' => 'bj', 'burkina faso' => 'bf',
        'burundi' => 'bi', 'cameroon' => 'cm', 'cape verde' => 'cv', 'cabo verde' => 'cv',
        'central african republic' => 'cf', 'chad' => 'td', 'comoros' => 'km',
        'dr congo' => 'cd', 'democratic republic of the congo' => 'cd', 'congo dr' => 'cd',
        'congo' => 'cg', 'republic of the congo' => 'cg',
        'djibouti' => 'dj', 'egypt' => 'eg', 'equatorial guinea' => 'gq', 'eritrea' => 'er',
        'eswatini' => 'sz', 'swaziland' => 'sz', 'ethiopia' => 'et', 'gabon' => 'ga',
        'gambia' => 'gm', 'ghana' => 'gh', 'guinea' => 'gn', 'guinea-bissau' => 'gw',
        'ivory coast' => 'ci', 'côte d\'ivoire' => 'ci', 'cote d\'ivoire' => 'ci',
        'kenya' => 'ke', 'lesotho' => 'ls', 'liberia' => 'lr', 'libya' => 'ly',
        'madagascar' => 'mg', 'malawi' => 'mw', 'mali' => 'ml', 'mauritania' => 'mr',
        'mauritius' => 'mu', 'morocco' => 'ma', 'mozambique' => 'mz', 'namibia' => 'na',
        'niger' => 'ne', 'nigeria' => 'ng', 'rwanda' => 'rw',
        'são tomé and príncipe' => 'st', 'sao tome and principe' => 'st',
        'senegal' => 'sn', 'sierra leone' => 'sl', 'somalia' => 'so',
        'south africa' => 'za', 'south sudan' => 'ss', 'sudan' => 'sd',
        'tanzania' => 'tz', 'togo' => 'tg', 'tunisia' => 'tn', 'uganda' => 'ug',
        'zambia' => 'zm', 'zimbabwe' => 'zw',

        // Азия
        'afghanistan' => 'af', 'bahrain' => 'bh', 'bangladesh' => 'bd', 'bhutan' => 'bt',
        'brunei' => 'bn', 'cambodia' => 'kh',
        'china' => 'cn', 'china pr' => 'cn', "china p.r." => 'cn', 'people\'s republic of china' => 'cn',
        'hong kong' => 'hk', 'india' => 'in', 'indonesia' => 'id',
        'iran' => 'ir', 'iraq' => 'iq', 'japan' => 'jp', 'jordan' => 'jo',
        'kuwait' => 'kw', 'kyrgyzstan' => 'kg', 'laos' => 'la', 'lebanon' => 'lb',
        'macau' => 'mo', 'macao' => 'mo', 'malaysia' => 'my', 'maldives' => 'mv',
        'mongolia' => 'mn', 'myanmar' => 'mm', 'nepal' => 'np',
        'north korea' => 'kp', 'korea dpr' => 'kp', 'dpr korea' => 'kp',
        'oman' => 'om', 'pakistan' => 'pk', 'palestine' => 'ps',
        'philippines' => 'ph', 'qatar' => 'qa', 'saudi arabia' => 'sa', 'singapore' => 'sg',
        'south korea' => 'kr', 'korea republic' => 'kr', 'republic of korea' => 'kr', 'korea' => 'kr',
        'sri lanka' => 'lk', 'syria' => 'sy',
        'taiwan' => 'tw', 'chinese taipei' => 'tw',
        'tajikistan' => 'tj', 'thailand' => 'th', 'timor-leste' => 'tl', 'east timor' => 'tl',
        'turkmenistan' => 'tm',
        'united arab emirates' => 'ae', 'uae' => 'ae', 'emirates' => 'ae',
        'uzbekistan' => 'uz', 'vietnam' => 'vn', 'viet nam' => 'vn', 'yemen' => 'ye',

        // Океания
        'australia' => 'au', 'fiji' => 'fj', 'new zealand' => 'nz',
        'papua new guinea' => 'pg', 'samoa' => 'ws', 'solomon islands' => 'sb',
        'tonga' => 'to', 'vanuatu' => 'vu',

        // === Формы-прилагательные (для конвертера Sofifa) ===
        // Европа
        'albanian' => 'al', 'andorran' => 'ad', 'armenian' => 'am', 'austrian' => 'at',
        'azerbaijani' => 'az', 'belarusian' => 'by', 'belgian' => 'be', 'bosnian' => 'ba',
        'bulgarian' => 'bg', 'croatian' => 'hr', 'cypriot' => 'cy', 'czech' => 'cz',
        'danish' => 'dk', 'english' => 'gb-eng', 'estonian' => 'ee', 'finnish' => 'fi',
        'french' => 'fr', 'georgian' => 'ge', 'german' => 'de', 'gibraltarian' => 'gi',
        'greek' => 'gr', 'hungarian' => 'hu', 'icelandic' => 'is', 'irish' => 'ie',
        'israeli' => 'il', 'italian' => 'it', 'kazakh' => 'kz', 'kosovar' => 'xk',
        'latvian' => 'lv', 'lithuanian' => 'lt', 'luxembourgish' => 'lu', 'maltese' => 'mt',
        'moldovan' => 'md', 'montenegrin' => 'me', 'dutch' => 'nl', 'macedonian' => 'mk',
        'northern irish' => 'gb-nir', 'norwegian' => 'no', 'polish' => 'pl',
        'portuguese' => 'pt', 'romanian' => 'ro', 'russian' => 'ru', 'sammarinese' => 'sm',
        'scottish' => 'gb-sct', 'serbian' => 'rs', 'slovak' => 'sk', 'slovakian' => 'sk',
        'slovenian' => 'si', 'slovene' => 'si', 'spanish' => 'es', 'swedish' => 'se',
        'swiss' => 'ch', 'turkish' => 'tr', 'ukrainian' => 'ua', 'welsh' => 'gb-wls',
        'british' => 'gb', 'faroese' => 'fo',

        // Южная Америка
        'argentinian' => 'ar', 'argentine' => 'ar', 'bolivian' => 'bo', 'brazilian' => 'br',
        'chilean' => 'cl', 'colombian' => 'co', 'ecuadorian' => 'ec', 'paraguayan' => 'py',
        'peruvian' => 'pe', 'uruguayan' => 'uy', 'venezuelan' => 've',

        // Северная/Центральная Америка
        'canadian' => 'ca', 'mexican' => 'mx', 'american' => 'us',
        'costa rican' => 'cr', 'honduran' => 'hn', 'jamaican' => 'jm', 'panamanian' => 'pa',
        'cuban' => 'cu', 'salvadoran' => 'sv', 'guatemalan' => 'gt', 'haitian' => 'ht',
        'nicaraguan' => 'ni', 'trinidadian' => 'tt', 'dominican' => 'do', 'curaçaoan' => 'cw',

        // Африка
        'algerian' => 'dz', 'angolan' => 'ao', 'beninese' => 'bj', 'burkinabe' => 'bf',
        'burkinabé' => 'bf', 'burundian' => 'bi', 'cameroonian' => 'cm', 'cape verdean' => 'cv',
        'chadian' => 'td', 'comorian' => 'km',
        'congolese' => 'cd',
        'egyptian' => 'eg', 'equatoguinean' => 'gq', 'eritrean' => 'er', 'ethiopian' => 'et',
        'gabonese' => 'ga', 'gambian' => 'gm', 'ghanaian' => 'gh', 'guinean' => 'gn',
        'bissau-guinean' => 'gw', 'ivorian' => 'ci', 'kenyan' => 'ke', 'liberian' => 'lr',
        'libyan' => 'ly', 'malagasy' => 'mg', 'malawian' => 'mw', 'malian' => 'ml',
        'mauritanian' => 'mr', 'mauritian' => 'mu', 'moroccan' => 'ma', 'mozambican' => 'mz',
        'namibian' => 'na', 'nigerien' => 'ne', 'nigerian' => 'ng', 'rwandan' => 'rw',
        'senegalese' => 'sn', 'sierra leonean' => 'sl', 'somali' => 'so', 'south african' => 'za',
        'south sudanese' => 'ss', 'sudanese' => 'sd', 'tanzanian' => 'tz', 'togolese' => 'tg',
        'tunisian' => 'tn', 'ugandan' => 'ug', 'zambian' => 'zm', 'zimbabwean' => 'zw',

        // Азия
        'afghan' => 'af', 'bahraini' => 'bh', 'bangladeshi' => 'bd', 'cambodian' => 'kh',
        'chinese' => 'cn', 'indian' => 'in', 'indonesian' => 'id',
        'iranian' => 'ir', 'iraqi' => 'iq', 'japanese' => 'jp', 'jordanian' => 'jo',
        'kuwaiti' => 'kw', 'kyrgyz' => 'kg', 'kyrgyzstani' => 'kg',
        'laotian' => 'la', 'lebanese' => 'lb', 'malaysian' => 'my', 'maldivian' => 'mv',
        'mongolian' => 'mn', 'burmese' => 'mm', 'myanmarese' => 'mm', 'nepali' => 'np',
        'nepalese' => 'np', 'north korean' => 'kp', 'omani' => 'om', 'pakistani' => 'pk',
        'palestinian' => 'ps', 'filipino' => 'ph', 'philippine' => 'ph', 'qatari' => 'qa',
        'saudi' => 'sa', 'saudi arabian' => 'sa', 'singaporean' => 'sg',
        'south korean' => 'kr', 'korean' => 'kr', 'sri lankan' => 'lk', 'syrian' => 'sy',
        'taiwanese' => 'tw', 'tajik' => 'tj', 'thai' => 'th', 'turkmen' => 'tm',
        'emirati' => 'ae', 'uzbek' => 'uz', 'vietnamese' => 'vn', 'yemeni' => 'ye',
        'timorese' => 'tl',

        // Океания
        'australian' => 'au', 'fijian' => 'fj', 'new zealander' => 'nz', 'kiwi' => 'nz',
        'samoan' => 'ws', 'tongan' => 'to', 'vanuatuan' => 'vu', 'papua new guinean' => 'pg',
    );

    $map = $raw;
    return $map;
}

function pm5_nationality_to_iso($name) {
    $name = trim((string)$name);
    if ($name === '') return '';
    $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $key = preg_replace('/\s+/u', ' ', $key);
    $map = pm5_nationality_iso_map();
    return isset($map[$key]) ? $map[$key] : '';
}

// Возвращает <img>-флаг flagcdn.com с фиксированными размерами (через CSS
// класс .pm5-flag из pm5_flag_css). Если страна неизвестна — приглушённый текст.
// $size — пресет размера: 'sm' (18×12), 'md' (24×16), 'lg' (32×22).
function pm5_flag_html($name, $size = 'md') {
    $name = trim((string)$name);
    if ($name === '') return '';
    $css = pm5_flag_css(); // auto-inject CSS на первой генерации флага
    $iso = pm5_nationality_to_iso($name);
    $title = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    if ($iso === '') {
        return $css . '<span class="pm5-flag-unknown" title="' . $title . '">' . $title . '</span>';
    }
    $sizeClass = 'pm5-flag-' . ($size === 'sm' || $size === 'lg' ? $size : 'md');
    return $css . '<img src="https://cdn.jsdelivr.net/npm/flag-icons@7/flags/4x3/' . $iso
         . '.svg" alt="' . $title . '" title="' . $title . '" class="pm5-flag ' . $sizeClass . '">';
}

// Возвращает <style>-блок с CSS для флагов. Достаточно один раз на страницу.
function pm5_flag_css() {
    static $emitted = false;
    if ($emitted) return '';
    $emitted = true;
    return '<style>'
        . '.pm5-flag{display:inline-block;object-fit:cover;border-radius:2px;'
        . 'vertical-align:middle;background:rgba(255,255,255,0.04);'
        . 'box-shadow:0 0 0 1px rgba(255,255,255,0.06);}'
        . '.pm5-flag-sm{width:18px;height:12px;}'
        . '.pm5-flag-md{width:24px;height:16px;}'
        . '.pm5-flag-lg{width:32px;height:22px;}'
        . '.pm5-flag-unknown{font-size:11px;color:#8b90a0;}'
        . '</style>';
}
