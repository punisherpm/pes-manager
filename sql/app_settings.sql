-- Простые настройки key-value. Сейчас используется ключ
-- numbers_deadline_override — разовый перенос дедлайна смены номеров
-- (не трогает ТО, зарплаты и увольнения). Создаётся автоматически
-- (pm5_settings_ensure в change_numbers.php).

CREATE TABLE IF NOT EXISTS app_settings (
    name       VARCHAR(64) NOT NULL PRIMARY KEY,
    value      TEXT NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
