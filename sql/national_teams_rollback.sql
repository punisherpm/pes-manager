-- ============================================================
-- Сборные — откат миграций модуля «Сборные / ЧМ»
-- Выполнять в этом порядке (сначала снять расширения, потом DROP таблиц).
-- См. docs/NATIONAL_TEAMS.md §1
-- ============================================================

-- 1. Откат расширений рейтингов/контрактов (alter_ratings_national_team.sql)
ALTER TABLE manager_contracts
  DROP KEY idx_mc_nt_active,
  DROP KEY idx_mc_nt,
  DROP COLUMN end_reason,
  DROP COLUMN national_team_id,
  DROP COLUMN subject_type;
-- club_id остаётся nullable (без данных-сборных можно вернуть NOT NULL вручную при необходимости).
ALTER TABLE ratings
  MODIFY subject_type ENUM('club','manager','league') NOT NULL;

-- 2. Откат расширений матч-центра (alter_match_center_national_teams.sql)
ALTER TABLE match_events
  DROP FOREIGN KEY fk_events_nt,
  DROP KEY idx_events_nt,
  DROP COLUMN national_team_id;
ALTER TABLE match_lineups
  DROP FOREIGN KEY fk_lineups_nt,
  DROP KEY idx_lineups_nt,
  DROP COLUMN national_team_id;
ALTER TABLE competition_standings
  DROP FOREIGN KEY fk_standings_nt,
  DROP KEY uk_standings_nt,
  DROP KEY idx_standings_nt,
  DROP COLUMN national_team_id,
  DROP COLUMN participant_type;
ALTER TABLE matches
  DROP FOREIGN KEY fk_matches_home_nt,
  DROP FOREIGN KEY fk_matches_away_nt,
  DROP KEY idx_matches_home_nt,
  DROP KEY idx_matches_away_nt,
  DROP COLUMN home_national_team_id,
  DROP COLUMN away_national_team_id,
  DROP COLUMN home_participant_type,
  DROP COLUMN away_participant_type;
ALTER TABLE competition_participants
  DROP FOREIGN KEY fk_participants_nt,
  DROP KEY uk_comp_participant_nt,
  DROP KEY idx_participants_nt,
  DROP COLUMN national_team_id,
  DROP COLUMN participant_type;
ALTER TABLE competitions
  DROP COLUMN participant_type;

-- 3. DROP таблиц сборных
DROP TABLE IF EXISTS national_team_squads;
DROP TABLE IF EXISTS national_teams;
