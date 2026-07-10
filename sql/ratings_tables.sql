-- ============================================================
-- Rating system — клубы, тренеры, лиги
-- ============================================================

-- 1. История контрактов тренеров
CREATE TABLE IF NOT EXISTS manager_contracts (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  club_id INT NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_mc_user (user_id),
  KEY idx_mc_club (club_id),
  KEY idx_mc_active (club_id, ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 2. Снапшот тренера в матче (на момент оформления)
ALTER TABLE matches
    ADD COLUMN home_manager_id INT NULL AFTER away_club_id,
    ADD COLUMN away_manager_id INT NULL AFTER home_manager_id,
    ADD KEY idx_matches_home_manager (home_manager_id),
    ADD KEY idx_matches_away_manager (away_manager_id);

-- 3. Кеш рейтингов
--    subject_type: club | manager | league
--    scope: alltime | season (season_id IS NULL для alltime, иначе ссылка на seasons.id)
CREATE TABLE IF NOT EXISTS ratings (
  id INT NOT NULL AUTO_INCREMENT,
  subject_type ENUM('club','manager','league') NOT NULL,
  subject_id INT NOT NULL,
  scope ENUM('alltime','season') NOT NULL,
  season_id INT NULL,
  points INT NOT NULL DEFAULT 0,
  matches_played INT NOT NULL DEFAULT 0,
  wins INT NOT NULL DEFAULT 0,
  draws INT NOT NULL DEFAULT 0,
  losses INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_ratings_subject (subject_type, subject_id, scope, season_id),
  KEY idx_ratings_lookup (subject_type, scope, season_id, points)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 4. Стартовая инициализация активных контрактов тренеров.
--    Чтобы дальнейшая история смены тренеров была полной.
INSERT INTO manager_contracts (user_id, club_id, started_at, ended_at)
SELECT manager_id, id, NOW(), NULL
FROM clubs
WHERE manager_id IS NOT NULL AND manager_id > 0;

