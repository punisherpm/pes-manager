-- Универсальные реакции (как в Telegram) для сущностей ТО:
--   target_type: lot/loan_lot/exchange (лоты) и bid/loan_bid (ставки внутри лота).
-- Хранится СЛАГ реакции (ASCII), эмодзи подставляется на отображении
-- (соединение SET NAMES utf8 не держит 4-байтные эмодзи). Набор эмодзи общий с
-- трансфер-центром (includes/tc_reactions.php :: tc_reaction_map).
-- PK (target_type, target_id, user_id) — одна реакция на пользователя на сущность.
-- Создаётся также на лету в includes/reactions.php (pm5_reactions_ensure_schema).
CREATE TABLE IF NOT EXISTS entity_reactions (
  target_type VARCHAR(20) NOT NULL,
  target_id INT UNSIGNED NOT NULL,
  user_id INT NOT NULL,
  reaction VARCHAR(16) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (target_type, target_id, user_id),
  KEY idx_target (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
