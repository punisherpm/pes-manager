-- Аренда длится 2 ТО по имени (например, 0.5 → 1.5, 2.0 → 3.0).
-- Сохраняем имя ТО возврата как строку: при оформлении аренды это окно
-- может ещё не существовать в БД, но cron корректно вернёт игрока,
-- когда наступит ТО с подходящим именем.

ALTER TABLE transfer_loans
    ADD COLUMN return_window_name VARCHAR(10) NULL AFTER end_window_id;

ALTER TABLE transfer_loan_listings
    ADD COLUMN return_window_name VARCHAR(10) NULL AFTER loan_end_window_id;

-- Делаем end_window_id NULL-able: при оформлении аренды ТО возврата
-- может ещё не существовать в БД, тогда end_window_id записывается как NULL,
-- а return_window_name держит целевое имя.
ALTER TABLE transfer_loans
    MODIFY end_window_id INT UNSIGNED NULL;
