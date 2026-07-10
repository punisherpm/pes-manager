-- Новый тип соревнования: суперкубок (super_cup).
-- Поведение как у «кубка»: 2 участника → один матч (финал);
-- 4 участника → 2 полуфинала + финал. Те же настройки (доп. время, пенальти и т.д.).

ALTER TABLE competitions
    MODIFY COLUMN type ENUM('league','cup','group_knockout','custom','european_cup','super_cup') NOT NULL;

ALTER TABLE competition_templates
    MODIFY COLUMN type ENUM('league','cup','group_knockout','custom','european_cup','super_cup') NOT NULL;
