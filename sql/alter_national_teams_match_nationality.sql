-- ============================================================
-- national_teams.match_nationality — нация для ПОДБОРА игроков,
-- если она отличается от страны (country = имя + флаг).
-- Пример: сборная «Kazakhstan» (флаг kz), а игроки в option-файле
-- числятся как «Free Nationality» → match_nationality = 'Free Nationality'.
-- NULL/пусто = подбор по country (поведение по умолчанию).
--
-- Колонку также самодобавляет admin/national_teams.php
-- (pm5_nt_ensure_match_nationality_column), миграцию можно не накатывать руками.
-- ============================================================

ALTER TABLE national_teams
    ADD COLUMN match_nationality VARCHAR(96) NULL AFTER country;

-- option_file_nation — реальная нация option-файла, в ростер которой класть
-- вызванных при экспорте, если своей нации в игре нет (Kazakhstan → Wales).
-- Используется колонками ROSTER NATION/NUMBER в admin/export_roster_csv.php
-- и редактором PESFan fix10+ (CSVImporter.applyRosterNation). NULL = не применять.
ALTER TABLE national_teams
    ADD COLUMN option_file_nation VARCHAR(96) NULL AFTER match_nationality;
