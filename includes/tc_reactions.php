<?php
/**
 * Реакции на лоты трансфер-центра (как у постов в Telegram).
 *
 * В БД хранится СЛАГ реакции (ASCII: like/fire/...), а не сам эмодзи: соединение
 * идёт через `SET NAMES utf8` (3-байтное), а популярные эмодзи 4-байтные — слаг
 * от кодировки не зависит. Эмодзи подставляется на отображении из одной карты
 * (tc_reaction_map) — единый источник правды для PHP и JS.
 */

/** Канонический набор реакций: слаг => эмодзи. Порядок = порядок в баре/пикере. */
function tc_reaction_map() {
    return array(
        'like'    => '👍',
        'heart'   => '❤️',
        'fire'    => '🔥',
        'haha'    => '😁',
        'wow'     => '🤩',
        'think'   => '🤔',
        'dislike' => '👎',
        'poop'    => '💩',
        'clown'   => '🤡',
        'what'    => '❓',
    );
}

function tc_reaction_valid($slug) {
    $m = tc_reaction_map();
    return isset($m[(string)$slug]);
}

/**
 * Ленивое создание таблицы реакций. PK (listing_id, user_id) — одна реакция на
 * пользователя на лот (как в Telegram: новая реакция заменяет прежнюю).
 */
function tc_reactions_ensure_schema($db) {
    mysql_query("CREATE TABLE IF NOT EXISTS tc_reactions (
        listing_id INT UNSIGNED NOT NULL,
        user_id INT NOT NULL,
        reaction VARCHAR(16) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (listing_id, user_id),
        KEY idx_listing (listing_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", $db);
}

/**
 * Сводка реакций по лоту: список [{k:slug, c:count, m:0|1}] в каноническом
 * порядке, только реакции с count > 0. $viewer_id — чтобы пометить «мои».
 */
function tc_reactions_for_listing($db, $listing_id, $viewer_id) {
    $listing_id = (int)$listing_id;
    $viewer_id  = (int)$viewer_id;
    $rows = array();
    $res = mysql_query("SELECT reaction, COUNT(*) AS cnt, MAX(user_id = $viewer_id) AS mine
                        FROM tc_reactions WHERE listing_id = $listing_id
                        GROUP BY reaction", $db);
    $by_slug = array();
    if ($res) {
        while ($r = mysql_fetch_assoc($res)) {
            if (!tc_reaction_valid($r['reaction'])) { continue; }
            $by_slug[$r['reaction']] = array('c' => (int)$r['cnt'], 'm' => (int)$r['mine']);
        }
    }
    foreach (array_keys(tc_reaction_map()) as $slug) {
        if (isset($by_slug[$slug])) {
            $rows[] = array('k' => $slug, 'c' => $by_slug[$slug]['c'], 'm' => $by_slug[$slug]['m'] ? 1 : 0);
        }
    }
    return $rows;
}
