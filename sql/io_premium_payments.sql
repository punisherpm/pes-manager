-- Премии за ИО: лог автоматических начислений (1.5 млн за оформленный матч-ИО).
-- Создаётся также на лету в includes/io_premium_helpers.php (pm5_io_premium_ensure_schema).
CREATE TABLE IF NOT EXISTS io_premium_payments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  side ENUM('home','away') NOT NULL,
  user_id INT NOT NULL,        -- ИО (кому начислено)
  club_id INT NOT NULL,        -- клуб ИО (куда зачислено)
  season_id INT NOT NULL,
  krug TINYINT NOT NULL,       -- 1 (недели 1-5) или 2 (6-10)
  amount BIGINT NOT NULL,      -- начислено, руб (0 если лимит круга исчерпан)
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_match_side (match_id, side),
  KEY idx_user_season_krug (user_id, season_id, krug),
  KEY idx_club_season (club_id, season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
