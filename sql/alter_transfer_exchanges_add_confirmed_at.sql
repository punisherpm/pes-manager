ALTER TABLE transfer_exchanges
  ADD COLUMN confirmed_at DATETIME NULL AFTER expires_at;
