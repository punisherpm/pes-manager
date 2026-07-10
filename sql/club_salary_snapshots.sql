CREATE TABLE IF NOT EXISTS club_salary_snapshots (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    club_id INT NOT NULL,
    transfer_window_id INT NOT NULL,
    total_salary BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_club_window (club_id, transfer_window_id),
    KEY idx_window (transfer_window_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
