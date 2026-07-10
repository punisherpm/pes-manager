-- ============================================================
-- Match Center — все таблицы модуля «Матч-центр»
-- Порядок создания учитывает зависимости FK
-- Типы INT (signed) — совместимость с clubs/players/users
-- ============================================================

-- 1. Сезоны
CREATE TABLE IF NOT EXISTS seasons (
  id INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  status ENUM('active','finished','archived') NOT NULL DEFAULT 'active',
  start_date DATE NOT NULL,
  end_date DATE NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 2. Шаблоны турниров
CREATE TABLE IF NOT EXISTS competition_templates (
  id INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(255) NOT NULL,
  type ENUM('league','cup','group_knockout','custom') NOT NULL,
  settings JSON NULL,
  rounds_count INT NOT NULL DEFAULT 2,
  win_points INT NOT NULL DEFAULT 3,
  draw_points INT NOT NULL DEFAULT 1,
  loss_points INT NOT NULL DEFAULT 0,
  technical_win_score VARCHAR(10) NOT NULL DEFAULT '3:0',
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_templates_created_by (created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 3. Соревнования
CREATE TABLE IF NOT EXISTS competitions (
  id INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(255) NOT NULL,
  slug VARCHAR(100) NOT NULL,
  type ENUM('league','cup','group_knockout','custom') NOT NULL,
  season_id INT NOT NULL,
  status ENUM('draft','active','finished','archived') NOT NULL DEFAULT 'draft',
  settings JSON NULL,
  template_id INT NULL,
  rounds_count INT NOT NULL DEFAULT 2,
  win_points INT NOT NULL DEFAULT 3,
  draw_points INT NOT NULL DEFAULT 1,
  loss_points INT NOT NULL DEFAULT 0,
  technical_win_score VARCHAR(10) NOT NULL DEFAULT '3:0',
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_competitions_slug (slug),
  KEY idx_competitions_season (season_id),
  KEY idx_competitions_status (status),
  KEY idx_competitions_template (template_id),
  CONSTRAINT fk_competitions_season FOREIGN KEY (season_id)
    REFERENCES seasons (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_competitions_template FOREIGN KEY (template_id)
    REFERENCES competition_templates (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 4. Участники соревнования
CREATE TABLE IF NOT EXISTS competition_participants (
  id INT NOT NULL AUTO_INCREMENT,
  competition_id INT NOT NULL,
  club_id INT NOT NULL,
  group_name VARCHAR(10) NULL,
  seed INT NULL,
  status ENUM('active','eliminated','withdrawn','disqualified') NOT NULL DEFAULT 'active',
  joined_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_comp_participant (competition_id, club_id),
  KEY idx_participants_club (club_id),
  CONSTRAINT fk_participants_competition FOREIGN KEY (competition_id)
    REFERENCES competitions (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_participants_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 5. Туры / раунды
CREATE TABLE IF NOT EXISTS competition_rounds (
  id INT NOT NULL AUTO_INCREMENT,
  competition_id INT NOT NULL,
  round_number INT NOT NULL,
  name VARCHAR(100) NULL,
  type ENUM('league_round','group_round','knockout','final','third_place','playoff') NOT NULL DEFAULT 'league_round',
  deadline DATETIME NULL,
  status ENUM('scheduled','active','completed') NOT NULL DEFAULT 'scheduled',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rounds_competition_number (competition_id, round_number),
  KEY idx_rounds_status (status),
  CONSTRAINT fk_rounds_competition FOREIGN KEY (competition_id)
    REFERENCES competitions (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 6. Матчи
CREATE TABLE IF NOT EXISTS matches (
  id INT NOT NULL AUTO_INCREMENT,
  competition_id INT NOT NULL,
  round_id INT NOT NULL,
  home_club_id INT NOT NULL,
  away_club_id INT NOT NULL,
  home_score INT NULL,
  away_score INT NULL,
  home_pen INT NULL,
  away_pen INT NULL,
  status ENUM('scheduled','played','technical_home','technical_away','technical_both','cancelled') NOT NULL DEFAULT 'scheduled',
  is_extra_time TINYINT NOT NULL DEFAULT 0,
  submitted_by INT NULL,
  submitted_at DATETIME NULL,
  edited_by INT NULL,
  edited_at DATETIME NULL,
  scheduled_date DATETIME NULL,
  played_date DATETIME NULL,
  notes TEXT NULL,
  video_url VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_matches_competition_round (competition_id, round_id),
  KEY idx_matches_home (home_club_id),
  KEY idx_matches_away (away_club_id),
  KEY idx_matches_status (status),
  CONSTRAINT fk_matches_competition FOREIGN KEY (competition_id)
    REFERENCES competitions (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_matches_round FOREIGN KEY (round_id)
    REFERENCES competition_rounds (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_matches_home_club FOREIGN KEY (home_club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_matches_away_club FOREIGN KEY (away_club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 7. Скриншоты матча
CREATE TABLE IF NOT EXISTS match_screenshots (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  file_path VARCHAR(500) NOT NULL,
  uploaded_by INT NOT NULL,
  uploaded_at DATETIME NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_screenshots_match (match_id),
  CONSTRAINT fk_screenshots_match FOREIGN KEY (match_id)
    REFERENCES matches (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 8. Командная статистика матча
CREATE TABLE IF NOT EXISTS match_stats (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  club_id INT NOT NULL,
  possession DECIMAL(4,1) NULL,
  shots INT NULL,
  shots_on_target INT NULL,
  corners INT NULL,
  fouls INT NULL,
  offsides INT NULL,
  saves INT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_match_stats (match_id, club_id),
  CONSTRAINT fk_match_stats_match FOREIGN KEY (match_id)
    REFERENCES matches (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_match_stats_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 9. События матча (голы, карточки, замены, MVP)
CREATE TABLE IF NOT EXISTS match_events (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  club_id INT NOT NULL,
  player_id INT NULL,
  event_type ENUM('goal','own_goal','assist','yellow_card','red_card','second_yellow','substitution_in','substitution_out','mvp') NOT NULL,
  minute INT NULL,
  extra_minute INT NULL,
  related_player_id INT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_events_match (match_id),
  KEY idx_events_player (player_id),
  KEY idx_events_type (event_type),
  CONSTRAINT fk_events_match FOREIGN KEY (match_id)
    REFERENCES matches (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_events_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_events_player FOREIGN KEY (player_id)
    REFERENCES players (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_events_related_player FOREIGN KEY (related_player_id)
    REFERENCES players (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 10. Составы на матч
CREATE TABLE IF NOT EXISTS match_lineups (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  club_id INT NOT NULL,
  player_id INT NOT NULL,
  is_starter TINYINT NOT NULL DEFAULT 1,
  position_played VARCHAR(10) NULL,
  shirt_number INT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_match_lineup (match_id, club_id, player_id),
  KEY idx_lineups_match_club (match_id, club_id),
  CONSTRAINT fk_lineups_match FOREIGN KEY (match_id)
    REFERENCES matches (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_lineups_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_lineups_player FOREIGN KEY (player_id)
    REFERENCES players (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 11. Кеш турнирной таблицы (денормализация)
CREATE TABLE IF NOT EXISTS competition_standings (
  id INT NOT NULL AUTO_INCREMENT,
  competition_id INT NOT NULL,
  club_id INT NOT NULL,
  group_name VARCHAR(10) NULL,
  played INT NOT NULL DEFAULT 0,
  won INT NOT NULL DEFAULT 0,
  drawn INT NOT NULL DEFAULT 0,
  lost INT NOT NULL DEFAULT 0,
  goals_for INT NOT NULL DEFAULT 0,
  goals_against INT NOT NULL DEFAULT 0,
  goal_difference INT NOT NULL DEFAULT 0,
  points INT NOT NULL DEFAULT 0,
  position INT NOT NULL DEFAULT 0,
  form VARCHAR(20) NULL,
  technical_wins INT NOT NULL DEFAULT 0,
  technical_losses INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_standings (competition_id, club_id, group_name),
  KEY idx_standings_sort (competition_id, group_name, points DESC),
  CONSTRAINT fk_standings_competition FOREIGN KEY (competition_id)
    REFERENCES competitions (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_standings_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 12. Уведомления о неявке
CREATE TABLE IF NOT EXISTS technical_result_notifications (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  notifier_user_id INT NOT NULL,
  notifier_club_id INT NOT NULL,
  reason TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_tech_notifications_match (match_id),
  CONSTRAINT fk_tech_notifications_match FOREIGN KEY (match_id)
    REFERENCES matches (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_tech_notifications_club FOREIGN KEY (notifier_club_id)
    REFERENCES clubs (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
