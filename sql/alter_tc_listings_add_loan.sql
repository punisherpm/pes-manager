-- Добавляет тип «Аренда» (loan) в Трансфер-центр для уже созданных таблиц.
-- Для свежих установок значение уже включено в sql/transfer_center.sql.
-- transfer_center.php также делает этот ALTER самовосстановлением (SHOW COLUMNS),
-- так что на боевой можно ничего не запускать руками.

ALTER TABLE tc_listings
    MODIFY type ENUM('sell','want','exchange','loan') NOT NULL;
