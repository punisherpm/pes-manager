-- Открытие туров по расписанию: дата с которой тур доступен тренерам
ALTER TABLE competition_rounds
    ADD COLUMN opens_at DATE NULL AFTER deadline;
