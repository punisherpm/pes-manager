-- Добавляет колонку pitch_side для значения FAVOURED SIDE из CSV
-- (предпочитаемая сторона поля: L/R/B/C и т.п.).
ALTER TABLE players
    ADD COLUMN pitch_side VARCHAR(8) DEFAULT NULL AFTER foot_side;
