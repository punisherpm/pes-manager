-- Отдельный признак изменения СТАРТОВОЙ ЦЕНЫ лота.
--
-- Раньше факт правки цены определялся по last_price_update, но эту же колонку
-- ставит реактивация снятого лота (reactivate_listing.php) и она же держит
-- 6-часовой кулдаун. Из-за этого реактивация ошибочно попадала в ленту событий
-- как «изменена стартовая цена» и поднимала лот наверх на рынке.
--
-- last_price_change_at ставится ТОЛЬКО при реальной правке цены
-- (edit_listing.php и remove_listing.php action=edit) и НЕ трогается при
-- реактивации. Используется лентой «Последние события» (home.php) и сортировкой
-- лотов на рынке (transfer_market.php). NULL = цена ни разу не менялась.

ALTER TABLE transfer_listings
    ADD COLUMN last_price_change_at DATETIME NULL DEFAULT NULL;
