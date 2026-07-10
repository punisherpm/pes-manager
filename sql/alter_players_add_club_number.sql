-- Игровой номер игрока в клубе (CSV-колонка CLUB NUMBER).
ALTER TABLE players
    ADD COLUMN club_number INT UNSIGNED DEFAULT NULL AFTER pitch_side;
