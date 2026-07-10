-- Недельное расписание сезона
CREATE TABLE IF NOT EXISTS season_weeks (
  id           INT NOT NULL AUTO_INCREMENT,
  season_id    INT NOT NULL,
  week_number  INT NOT NULL,
  date_from    DATE NOT NULL,
  date_to      DATE NOT NULL,
  description  TEXT NULL,
  created_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_season_weeks (season_id, week_number),
  KEY idx_season_weeks_season (season_id),
  CONSTRAINT fk_season_weeks_season FOREIGN KEY (season_id)
    REFERENCES seasons (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
