-- Трофеи: победитель каждого завершённого соревнования.
-- Привязка к клубу (или сборной) и тренеру, со снапшотом сезона/названия/типа/лого.
-- Один трофей на соревнование (UNIQUE competition_id). Выдаётся в
-- includes/trophy_helpers.php :: pm5_award_trophy (создаётся также на лету).
CREATE TABLE IF NOT EXISTS trophies (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  competition_id INT NOT NULL,
  season_id INT NOT NULL,
  participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club',
  club_id INT DEFAULT NULL,
  national_team_id INT DEFAULT NULL,
  user_id INT DEFAULT NULL,          -- тренер-победитель (снапшот на момент завершения)
  comp_name VARCHAR(255) NOT NULL,   -- снапшот названия соревнования
  comp_type VARCHAR(20) NOT NULL,
  comp_logo VARCHAR(120) DEFAULT NULL,
  trophy_image VARCHAR(160) DEFAULT NULL, -- выбранная картинка трофея (uploads/trophy/<file>)
  awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_comp (competition_id),
  KEY idx_club (club_id),
  KEY idx_user (user_id),
  KEY idx_nt (national_team_id),
  KEY idx_season (season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
