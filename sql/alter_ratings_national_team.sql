-- ============================================================
-- Рейтинг сборных + контракты тренеров сборных
-- См. docs/NATIONAL_TEAMS.md §1.3, §1.5
-- Требует: ratings_tables.sql, national_teams.sql
-- ============================================================

-- 1. ratings.subject_type: добавлено значение national_team.
--    Очки матча сборной идут И в subject_type=national_team (id сборной),
--    И в subject_type=manager (снапшот home/away_manager_id).
ALTER TABLE ratings
  MODIFY subject_type ENUM('club','manager','league','national_team') NOT NULL;

-- 2. manager_contracts: единая история контрактов для клубов и сборных.
--    subject_type различает субъект; для сборной club_id = NULL, national_team_id = id.
--    Существующие строки = клубные (DEFAULT 'club'), club_id у них сохраняется.
ALTER TABLE manager_contracts
  ADD COLUMN subject_type ENUM('club','national_team') NOT NULL DEFAULT 'club' AFTER user_id,
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD COLUMN end_reason ENUM('manual','goal_failed','season_end') NULL AFTER ended_at,
  ADD KEY idx_mc_nt (national_team_id),
  ADD KEY idx_mc_nt_active (national_team_id, ended_at);
