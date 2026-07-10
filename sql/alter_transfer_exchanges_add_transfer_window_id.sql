-- Optional migration: bind exchanges directly to transfer window id
ALTER TABLE transfer_exchanges
  ADD COLUMN transfer_window_id INT(11) NULL AFTER confirmed_at,
  ADD KEY idx_transfer_exchanges_window (transfer_window_id),
  ADD CONSTRAINT fk_transfer_exchanges_window
    FOREIGN KEY (transfer_window_id) REFERENCES transfer_windows(id)
    ON DELETE SET NULL;

-- Backfill existing exchanges using event time (confirmed_at fallback created_at)
UPDATE transfer_exchanges te
JOIN transfer_windows tw
  ON COALESCE(te.confirmed_at, te.created_at) BETWEEN tw.start_time AND tw.end_time
SET te.transfer_window_id = tw.id
WHERE te.transfer_window_id IS NULL;
