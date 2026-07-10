<?php
/**
 * Универсальные реакции (как в Telegram) для произвольных сущностей:
 *   lot/loan_lot/exchange — лоты трансферного окна;
 *   bid/loan_bid          — ставки внутри лота;
 *   article               — статьи «Прессы».
 *
 * Эмодзи берутся из tc_reaction_map() — единый набор с трансфер-центром.
 * Одна реакция на пользователя на сущность (PK target_type+target_id+user_id).
 * В БД хранится СЛАГ реакции (ASCII) — соединение SET NAMES utf8 не держит
 * 4-байтные эмодзи; эмодзи подставляется на отображении.
 */
require_once dirname(__FILE__) . '/tc_reactions.php'; // tc_reaction_map(), tc_reaction_valid()

/** Допустимые типы целей: тип => таблица (для проверки существования). */
function pm5_reaction_targets() {
    return array(
        'lot'      => 'transfer_listings',
        'loan_lot' => 'transfer_loan_listings',
        'exchange' => 'transfer_exchanges',
        'bid'      => 'transfer_bids',
        'loan_bid' => 'transfer_loan_bids',
        'article'  => 'press_articles',
    );
}

function pm5_reaction_target_valid($type) {
    $m = pm5_reaction_targets();
    return isset($m[(string)$type]);
}

function pm5_reactions_ensure_schema($db) {
    mysql_query("CREATE TABLE IF NOT EXISTS entity_reactions (
        target_type VARCHAR(20) NOT NULL,
        target_id INT UNSIGNED NOT NULL,
        user_id INT NOT NULL,
        reaction VARCHAR(16) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (target_type, target_id, user_id),
        KEY idx_target (target_type, target_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", $db);
}

/** Упорядочить сырые [slug=>{c,m}] в список [{k,c,m}] по каноническому порядку. */
function _pm5_reactions_order($by_slug) {
    $out = array();
    foreach (array_keys(tc_reaction_map()) as $slug) {
        if (isset($by_slug[$slug])) {
            $out[] = array('k' => $slug, 'c' => $by_slug[$slug]['c'], 'm' => $by_slug[$slug]['m']);
        }
    }
    return $out;
}

/** Сводка реакций одной сущности: [{k,c,m}] (только count > 0). */
function pm5_reactions_for_target($db, $type, $id, $viewer_id) {
    $type_esc  = mysql_real_escape_string((string)$type, $db);
    $id        = (int)$id;
    $viewer_id = (int)$viewer_id;
    $by = array();
    $res = mysql_query("SELECT reaction, COUNT(*) AS cnt, MAX(user_id = $viewer_id) AS mine
                        FROM entity_reactions
                        WHERE target_type = '$type_esc' AND target_id = $id
                        GROUP BY reaction", $db);
    if ($res) {
        while ($r = mysql_fetch_assoc($res)) {
            if (!tc_reaction_valid($r['reaction'])) { continue; }
            $by[$r['reaction']] = array('c' => (int)$r['cnt'], 'm' => (int)$r['mine'] ? 1 : 0);
        }
    }
    return _pm5_reactions_order($by);
}

/**
 * Предзагрузка реакций для множества сущностей одного типа.
 * @return array "type:id" => [{k,c,m}] (для всех переданных id, в т.ч. пустые).
 */
function pm5_reactions_preload($db, $type, $ids, $viewer_id) {
    $out = array();
    $clean = array();
    foreach ((array)$ids as $v) { $v = (int)$v; if ($v > 0) { $clean[$v] = true; } }
    $clean = array_keys($clean);
    foreach ($clean as $v) { $out[$type . ':' . $v] = array(); }
    if (empty($clean)) { return $out; }

    $type_esc  = mysql_real_escape_string((string)$type, $db);
    $viewer_id = (int)$viewer_id;
    $in = implode(',', $clean);
    $raw = array();
    $res = mysql_query("SELECT target_id, reaction, COUNT(*) AS cnt, MAX(user_id = $viewer_id) AS mine
                        FROM entity_reactions
                        WHERE target_type = '$type_esc' AND target_id IN ($in)
                        GROUP BY target_id, reaction", $db);
    if ($res) {
        while ($r = mysql_fetch_assoc($res)) {
            if (!tc_reaction_valid($r['reaction'])) { continue; }
            $tid = (int)$r['target_id'];
            if (!isset($raw[$tid])) { $raw[$tid] = array(); }
            $raw[$tid][$r['reaction']] = array('c' => (int)$r['cnt'], 'm' => (int)$r['mine'] ? 1 : 0);
        }
    }
    foreach ($raw as $tid => $by) { $out[$type . ':' . $tid] = _pm5_reactions_order($by); }
    return $out;
}
