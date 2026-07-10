-- ============================================================
-- Командная статистика матчей сборных: match_stats получает national_team_id.
-- См. docs/NATIONAL_TEAMS.md §10 (UI), parity с клубами.
-- Требует: match_center_tables.sql, national_teams.sql
-- ============================================================

ALTER TABLE match_stats
  ADD COLUMN national_team_id INT NULL AFTER club_id,
  MODIFY COLUMN club_id INT NULL,
  ADD KEY idx_match_stats_nt (national_team_id),
  ADD UNIQUE KEY uk_match_stats_nt (match_id, national_team_id),
  ADD CONSTRAINT fk_match_stats_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;
