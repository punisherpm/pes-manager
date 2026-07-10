-- Добавляет колонку id_pes для привязки игрока к ID из option-файла PES.
ALTER TABLE players ADD COLUMN id_pes INT NULL AFTER id_sofifa;
ALTER TABLE players ADD INDEX idx_players_id_pes (id_pes);
