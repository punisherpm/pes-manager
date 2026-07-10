-- Категория соревнования (Чемпионат, ЕК, ЧМ, Кубок лиги и т.д.)
ALTER TABLE competitions
    ADD COLUMN category VARCHAR(50) NULL AFTER type;
