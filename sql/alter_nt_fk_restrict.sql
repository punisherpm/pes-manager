-- ============================================================
-- code-review #7: привести ON DELETE для NT-FK к RESTRICT (как у клубных FK).
-- match_lineups / match_events / match_stats у сборных стояли на CASCADE, тогда
-- как клубные FK на тех же таблицах — RESTRICT. Несимметрично: в краевом случае
-- (удаление соревнования → каскад матчей → разблокировка) удаление сборной могло
-- стереть её события/составы/статистику, тогда как клуб был бы защищён.
--
-- Применять ОДИН раз на БД, где уже накатаны:
--   alter_match_center_national_teams.sql, alter_match_stats_national_team.sql
-- (в исходных файлах политика уже исправлена на RESTRICT для свежих установок).
--
-- ВАЖНО: DROP и ADD одного и того же FK разнесены на отдельные ALTER. В одном
-- запросе MySQL выдаёт #1022 (дублирующийся ключ), т.к. на шаге ADD старое имя
-- ещё существует. Выполнять запросы ПО ПОРЯДКУ.
-- ============================================================

-- match_lineups
ALTER TABLE match_lineups DROP FOREIGN KEY fk_lineups_nt;
ALTER TABLE match_lineups
  ADD CONSTRAINT fk_lineups_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- match_events
ALTER TABLE match_events DROP FOREIGN KEY fk_events_nt;
ALTER TABLE match_events
  ADD CONSTRAINT fk_events_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- match_stats
ALTER TABLE match_stats DROP FOREIGN KEY fk_match_stats_nt;
ALTER TABLE match_stats
  ADD CONSTRAINT fk_match_stats_nt FOREIGN KEY (national_team_id)
    REFERENCES national_teams (id) ON DELETE RESTRICT ON UPDATE CASCADE;
