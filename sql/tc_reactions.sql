-- Реакции на лоты трансфер-центра (как у постов в Telegram).
-- Хранится СЛАГ реакции (ASCII: like/heart/fire/...), эмодзи подставляется на
-- отображении (соединение SET NAMES utf8 не держит 4-байтные эмодзи).
-- PK (listing_id, user_id) — одна реакция на пользователя на лот.
-- Создаётся также на лету в includes/tc_reactions.php (tc_reactions_ensure_schema).
CREATE TABLE IF NOT EXISTS tc_reactions (
  listing_id INT UNSIGNED NOT NULL,
  user_id INT NOT NULL,
  reaction VARCHAR(16) NOT NULL,   -- слаг: like/heart/fire/party/haha/wow/think/dislike/poop/clown/what
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (listing_id, user_id),
  KEY idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Миграция для уже созданной таблицы со старым PK (listing_id,user_id,reaction):
-- ALTER TABLE tc_reactions DROP PRIMARY KEY, ADD PRIMARY KEY (listing_id, user_id);
-- (применять только если в таблице нет нескольких реакций на одного пользователя)
