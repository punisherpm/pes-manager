-- Выбор игроков на обновление характеристик (аналог salary_change_slots).
-- Тренер выбирает до N игроков в 3-дневном окне после ТО. БД игрока НЕ меняется
-- в момент выбора: сохраняется снимок (payload) свежих характеристик с Sofifa.
-- На дедлайне cron_apply_player_updates.php переносит снимок в players (applied=1).
CREATE TABLE IF NOT EXISTS player_update_selections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    player_id INT NOT NULL,
    transfer_window_id INT NOT NULL,
    id_sofifa INT NULL,
    payload MEDIUMTEXT NOT NULL,        -- JSON-снимок whitelist-полей (с Sofifa, на момент выбора)
    selected_at DATETIME NOT NULL,
    applied TINYINT NOT NULL DEFAULT 0, -- 0 = ждёт дедлайна, 1 = перенесено в БД
    applied_at DATETIME NULL,
    UNIQUE KEY uniq_player_window (player_id, transfer_window_id),
    KEY idx_user_window (user_id, transfer_window_id),
    KEY idx_window_applied (transfer_window_id, applied)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
