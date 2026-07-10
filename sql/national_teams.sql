-- ============================================================
-- Сборные (national teams) — таблица сборных
-- См. docs/NATIONAL_TEAMS.md §1.1
-- Типы INT (signed) — совместимость с clubs/players/users
-- ============================================================

CREATE TABLE IF NOT EXISTS national_teams (
  id           INT NOT NULL AUTO_INCREMENT,
  name         VARCHAR(100) NOT NULL,            -- отображаемое имя ("Бразилия")
  country      VARCHAR(100) NOT NULL,            -- значение, сверяемое с players.nationality
  manager_id   INT NULL,                         -- тренер сборной (users.id), NULL = вакантна
  logo         VARCHAR(255) NULL,                -- логотип (по аналогии с клубами)
  goal_stage   ENUM('group','round16','quarter','semi','final','champion') NULL,
                                                 -- цель на текущий сезон (см. §5.1)
  goal_failed     TINYINT NOT NULL DEFAULT 0,    -- авто-флаг невыполнения цели (§5.2)
  goal_checked_at DATETIME NULL,                 -- когда проверялась цель
  created_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_national_teams_country (country),
  KEY idx_national_teams_manager (manager_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
