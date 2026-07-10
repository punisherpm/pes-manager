-- Колонки для увольнения игроков (свободный агент + метки).
-- released_at         — когда игрок был уволен
-- released_from_club_id — клуб, который уволил игрока
-- released_window_id  — ТО, в котором игрок уволен (для правила:
--                        его нельзя купить в том же ТО, где он уволен)
-- released_salary     — зарплата игрока на момент увольнения (стартовая цена
--                        аукциона уволенного = released_salary * 5, мин 5 млн)
ALTER TABLE players
    ADD COLUMN released_at DATETIME NULL DEFAULT NULL,
    ADD COLUMN released_from_club_id INT NULL DEFAULT NULL,
    ADD COLUMN released_window_id INT NULL DEFAULT NULL,
    ADD COLUMN released_salary INT NULL DEFAULT NULL;
