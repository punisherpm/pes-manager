-- ============================================================
-- Запросы тренеров на ИО (исполняющего обязанности).
-- Тренер создаёт запрос (открытый — всем подходящим, или адресный —
-- конкретному кандидату). Подходящий тренер принимает → автоматически
-- создаётся io_assignments, запрос помечается fulfilled. Модератор не нужен.
-- ============================================================

CREATE TABLE IF NOT EXISTS io_requests (
  id INT NOT NULL AUTO_INCREMENT,
  requester_user_id INT NOT NULL,            -- тренер, которому нужен ИО
  context ENUM('championship','ec','national_team') NOT NULL,
  season_id INT NOT NULL,
  duration_type ENUM('match','week','2weeks','3weeks','first_leg','second_leg','season') NOT NULL,
  match_id INT NULL,                         -- если duration_type='match'
  target_substitute_user_id INT NULL,        -- адресный запрос (NULL = открытый)
  comment VARCHAR(500) NULL,
  status ENUM('open','fulfilled','cancelled','declined','expired') NOT NULL DEFAULT 'open',
  fulfilled_by_user_id INT NULL,             -- кто принял (стал ИО)
  fulfilled_assignment_id INT NULL,          -- созданное io_assignments.id
  created_at DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_ior_requester (requester_user_id),
  KEY idx_ior_target (target_substitute_user_id),
  KEY idx_ior_status (status),
  KEY idx_ior_season (season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
