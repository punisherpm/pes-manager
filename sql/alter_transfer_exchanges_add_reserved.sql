-- Добавляет флаг резервирования доплаты для обменов.
-- Новые обмены (после деплоя) создаются с extra_payment_reserved=1
-- и сразу списывают доплату с клуба-плательщика. При отклонении/истечении/
-- автоотмене (выкуп) деньги возвращаются.
-- Старые pending-обмены (без резерва) обрабатываются по старой логике.

ALTER TABLE transfer_exchanges
  ADD COLUMN extra_payment_reserved TINYINT(1) NOT NULL DEFAULT 0 AFTER payment_from_club_id;
