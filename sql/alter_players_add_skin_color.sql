-- Цвет кожи игрока из option-файла PES (байт 90 записи игрока, биты 1-2).
-- В option-файле сырое значение 0..3; в БД/CSV/UI используем 1..4
-- (1 = самый светлый, 4 = самый тёмный) — ровно как «Skin Colour» в игре.
-- Заполняется импортом ids.csv, редактируется в модерке, уходит обратно
-- в option-файл через pes_roster -> export_roster_csv -> PESFan Editor.
ALTER TABLE players ADD COLUMN skin_color TINYINT NULL DEFAULT NULL;
