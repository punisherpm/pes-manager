-- Добавить тип european_cup в соревнования и шаблоны
ALTER TABLE competitions
    MODIFY COLUMN type ENUM('league','cup','group_knockout','custom','european_cup') NOT NULL;

ALTER TABLE competition_templates
    MODIFY COLUMN type ENUM('league','cup','group_knockout','custom','european_cup') NOT NULL;

-- Добавить типы туров ЕК и колонку meta для хранения данных жеребьёвки
ALTER TABLE competition_rounds
    MODIFY COLUMN type ENUM('league_round','group_round','knockout','final','third_place','playoff','ec_group','ec_playoff','ec_qf','ec_sf','ec_final') NOT NULL DEFAULT 'league_round',
    ADD COLUMN meta JSON NULL AFTER status;
