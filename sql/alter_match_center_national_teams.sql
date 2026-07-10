-- ============================================================
-- Расширение матч-центра: участник может быть клубом ИЛИ сборной
-- См. docs/NATIONAL_TEAMS.md §1.4
-- Требует: match_center_tables.sql, national_teams.sql, ratings_tables.sql
--          (home_manager_id/away_manager_id уже добавлены ratings_tables.sql)
--
-- Принцип: участник = (participant_type, club_id | national_team_id).
-- Для строк сборных club_id = NULL, national_team_id = id сборной.
-- club_id делаем nullable; FK на clubs остаётся (NULL не проверяется FK).
-- ============================================================

-- 1. competitions: тип участников соревнования
ALTER TABLE competitions
  ADD COLUMN participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER type;

-- 2. competition_participants: участник-сборная
ALTER TABLE competition_participants
  ADD COLUMN participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER competition_id,
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD KEY idx_participants_nt (national_team_id),
  ADD UNIQUE KEY uk_comp_participant_nt (competition_id, national_team_id),
  ADD CONSTRAINT fk_participants_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- 3. matches: стороны-сборные + снапшот тренера сборной (в home/away_manager_id)
ALTER TABLE matches
  ADD COLUMN home_participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER round_id,
  ADD COLUMN away_participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER home_participant_type,
  ADD COLUMN home_national_team_id INT NULL AFTER home_club_id,
  ADD COLUMN away_national_team_id INT NULL AFTER away_club_id,
  MODIFY COLUMN home_club_id INT NULL,
  MODIFY COLUMN away_club_id INT NULL,
  ADD KEY idx_matches_home_nt (home_national_team_id),
  ADD KEY idx_matches_away_nt (away_national_team_id),
  ADD CONSTRAINT fk_matches_home_nt FOREIGN KEY (home_national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  ADD CONSTRAINT fk_matches_away_nt FOREIGN KEY (away_national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- 4. competition_standings: строка таблицы для сборной
ALTER TABLE competition_standings
  ADD COLUMN participant_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER competition_id,
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD KEY idx_standings_nt (national_team_id),
  ADD UNIQUE KEY uk_standings_nt (competition_id, national_team_id, group_name),
  ADD CONSTRAINT fk_standings_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- 5. match_lineups / match_events: сторона-сборная (для будущих прокачек и составов сборной)
--    club_id трактуем как «сторона»; для сборной club_id = NULL + national_team_id.
ALTER TABLE match_lineups
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD KEY idx_lineups_nt (national_team_id),
  ADD CONSTRAINT fk_lineups_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

ALTER TABLE match_events
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD KEY idx_events_nt (national_team_id),
  ADD CONSTRAINT fk_events_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;
