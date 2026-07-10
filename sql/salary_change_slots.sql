CREATE TABLE IF NOT EXISTS salary_change_slots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    player_id INT NOT NULL,
    transfer_window_id INT NOT NULL,
    old_salary INT NOT NULL,
    new_salary INT NOT NULL,
    changed_at DATETIME NOT NULL,
    UNIQUE KEY unique_player_window (player_id, transfer_window_id),
    KEY idx_user_window (user_id, transfer_window_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
