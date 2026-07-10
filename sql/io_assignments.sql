-- ============================================================
-- Система ИО (исполняющих обязанности)
-- Назначение тренера-заместителя на матчи другого тренера.
-- Контексты: championship (чемпионат), ec (еврокубки ЛЧ/ЛЕ),
-- national_team (сборная). Домашние кубки (Кубок лиги и т.п.)
-- не покрываются — замен там нет.
-- ============================================================

CREATE TABLE IF NOT EXISTS io_assignments (
  id INT NOT NULL AUTO_INCREMENT,
  substitute_user_id INT NOT NULL,           -- ИО: кто получает доступ к оформлению
  target_user_id INT NOT NULL,               -- замещаемый тренер
  context ENUM('championship','ec','national_team') NOT NULL,
  season_id INT NOT NULL,
  duration_type ENUM('match','week','2weeks','3weeks','first_leg','second_leg','season') NOT NULL,
  match_id INT NULL,                         -- заполняется при duration_type='match' (разовая замена)
  valid_from DATETIME NULL,                  -- начало окна доступа (вычисляется при создании)
  valid_until DATETIME NULL,                 -- конец окна; NULL = до конца сезона
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL,
  revoked_by INT NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_io_sub (substitute_user_id),
  KEY idx_io_target (target_user_id),
  KEY idx_io_context (context),
  KEY idx_io_season (season_id),
  KEY idx_io_match (match_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
