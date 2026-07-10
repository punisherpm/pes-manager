-- ============================================================
-- Заявки сборных (call-up) — состав сборной на сезон
-- См. docs/NATIONAL_TEAMS.md §1.2
-- Требует: national_teams.sql, match_center_tables.sql (seasons)
-- ============================================================

CREATE TABLE IF NOT EXISTS national_team_squads (
  id                INT NOT NULL AUTO_INCREMENT,
  national_team_id  INT NOT NULL,
  player_id         INT NOT NULL,
  season_id         INT NOT NULL,                -- состав привязан к сезону (заморозка)
  called_at         DATETIME NOT NULL,
  called_by         INT NULL,                    -- кто вызвал (users.id)
  PRIMARY KEY (id),
  UNIQUE KEY uq_squad_team_player_season (national_team_id, player_id, season_id),
  KEY idx_squad_team_season (national_team_id, season_id),
  KEY idx_squad_player_season (player_id, season_id),
  CONSTRAINT fk_squad_team FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_squad_player FOREIGN KEY (player_id)
    REFERENCES players (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_squad_season FOREIGN KEY (season_id)
    REFERENCES seasons (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
