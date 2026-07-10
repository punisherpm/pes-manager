-- Трансфер-центр: доска объявлений (биржа намерений ДО / между ТО).
-- Никакой денежной логики, лимитов ТО и резервов здесь нет — это лёгкая
-- витрина «продам / ищу / на обмен». Реальная сделка по-прежнему проходит
-- через боевой рынок (transfer_listings / transfer_exchanges) во время ТО.
-- Таблицы также lazy-создаются в transfer_center.php на случай, если эта
-- миграция не применялась на боевой БД.

CREATE TABLE IF NOT EXISTS tc_listings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    club_id INT NOT NULL,
    user_id INT NOT NULL,
    type ENUM('sell','want','exchange','loan') NOT NULL,
    player_id INT DEFAULT NULL,                 -- основной игрок для type=sell
    target_positions VARCHAR(64) DEFAULT NULL,  -- CSV кодов позиций для want/exchange ('CB,DM')
    price_hint BIGINT DEFAULT NULL,             -- ориентир по цене/бюджету/доплате (абсолютная сумма)
    age_min TINYINT UNSIGNED DEFAULT NULL,
    age_max TINYINT UNSIGNED DEFAULT NULL,
    note VARCHAR(500) DEFAULT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bumped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_status_type (status, type),
    KEY idx_club (club_id),
    KEY idx_bumped (bumped_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Несколько игроков на стороне «отдаю» (для обменов/пакетов). Для type=sell
-- основной игрок хранится прямо в tc_listings.player_id; эта таблица — для
-- обменов, где клуб предлагает одного или нескольких своих игроков.
CREATE TABLE IF NOT EXISTS tc_listing_players (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    player_id INT NOT NULL,
    side ENUM('offer','want') NOT NULL DEFAULT 'offer',
    PRIMARY KEY (id),
    KEY idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Последний заход тренера в центр — для бейджа «свежих объявлений» в навигации.
-- «Свежие» = открытые объявления других клубов с bumped_at > seen_at.
CREATE TABLE IF NOT EXISTS tc_seen (
    user_id INT NOT NULL,
    seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
