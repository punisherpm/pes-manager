-- Общие пользовательские уведомления для всплывающего окна.
--
-- Покрывает два сценария одним механизмом:
--  1) пользователь онлайн — JS-поллер (nav.php) раз в ~30с забирает непоказанные
--     записи и показывает окно поверх всего;
--  2) пользователь заходит позже — при первой загрузке тот же поллер отдаёт все
--     накопленные непоказанные записи.
--
-- seen_at = NULL — ещё не показано/не подтверждено пользователем. Помечается
-- при закрытии окна (см. notifications_poll.php, POST). Время — МСК (NOW()).

CREATE TABLE IF NOT EXISTS user_notifications (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    type       VARCHAR(32) NOT NULL,
    message    VARCHAR(255) NOT NULL,
    link       VARCHAR(255) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    seen_at    DATETIME NULL DEFAULT NULL,
    KEY idx_user_unseen (user_id, seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
