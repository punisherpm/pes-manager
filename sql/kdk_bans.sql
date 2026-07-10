-- ============================================================
-- Ручные дисквалификации решением КДК («виртуальная красная
-- карточка»): админ банит игрока на N игровых недель в конкретном
-- турнире (competition_id) или во всех (NULL). Вливаются в общий
-- расчёт pm5_compute_season_player_bans → блокировка в матч-центре
-- и списки под турами работают автоматически.
-- ============================================================

CREATE TABLE IF NOT EXISTS kdk_bans (
  id             INT NOT NULL AUTO_INCREMENT,
  season_id      INT NOT NULL,
  player_id      INT NOT NULL,
  competition_id INT NULL,                     -- NULL = все турниры сезона
  week_from      INT NOT NULL,                 -- season_weeks.week_number первой недели бана
  weeks          INT NOT NULL DEFAULT 1,       -- длительность (игровых недель)
  reason         VARCHAR(255) NOT NULL DEFAULT '',
  created_by     INT NOT NULL,                 -- users.id админа
  created_at     DATETIME NOT NULL,
  revoked        TINYINT(1) NOT NULL DEFAULT 0,
  revoked_by     INT NULL,
  revoked_at     DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_kdk_season (season_id, revoked),
  KEY idx_kdk_player (player_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
