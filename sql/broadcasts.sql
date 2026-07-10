-- Онлайн-трансляции матчей (VK/Twitch/YouTube) + премии за них.
-- Создаётся также на лету в includes/broadcast_helpers.php.

CREATE TABLE IF NOT EXISTS broadcasts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  streamer_user_id INT NOT NULL,         -- кто ведёт трансляцию
  url VARCHAR(500) NOT NULL,
  platform VARCHAR(20) NOT NULL DEFAULT '',  -- vk | twitch | youtube | other
  season_id INT NOT NULL,
  tier ENUM('regular','playoff','final') NOT NULL DEFAULT 'regular',
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_match (match_id),         -- одна трансляция на матч
  KEY idx_streamer (streamer_user_id),
  KEY idx_season (season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS broadcast_commentators (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  broadcast_id INT NOT NULL,
  user_id INT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_bc (broadcast_id, user_id),
  KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS broadcast_premium_payments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  broadcast_id INT NOT NULL,
  user_id INT NOT NULL,        -- получатель
  club_id INT NOT NULL,
  role ENUM('streamer','commentator') NOT NULL,
  season_id INT NOT NULL,
  amount BIGINT NOT NULL,      -- начислено, руб (с учётом сезонного лимита)
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_broadcast_user (broadcast_id, user_id),
  KEY idx_user_season_role (user_id, season_id, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
