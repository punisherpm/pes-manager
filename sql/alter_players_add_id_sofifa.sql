-- Add Sofifa ID column for draft imports
ALTER TABLE players
  ADD COLUMN id_sofifa INT NULL DEFAULT NULL AFTER id,
  ADD INDEX idx_players_id_sofifa (id_sofifa);
