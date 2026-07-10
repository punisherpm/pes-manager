-- Логотипы для шаблонов и соревнований.
-- Хранится имя файла относительно uploads/competitions/.
-- Полный путь: uploads/competitions/{logo}

ALTER TABLE competition_templates
    ADD COLUMN logo VARCHAR(120) NULL AFTER name;

ALTER TABLE competitions
    ADD COLUMN logo VARCHAR(120) NULL AFTER name;
