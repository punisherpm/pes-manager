-- club_id должен допускать NULL для свободных агентов (уволенные, драфт до выигрыша).
-- Иначе на NOT NULL колонке SET club_id = NULL приводится к 0 и нарушает
-- внешний ключ players_ibfk_1 (clubs.id), т.к. клуба с id 0 нет.
ALTER TABLE players MODIFY club_id INT NULL DEFAULT NULL;
