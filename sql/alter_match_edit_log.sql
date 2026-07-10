-- Таблица лога изменений матчей (4.6.6)
CREATE TABLE IF NOT EXISTS match_edit_log (
  id INT NOT NULL AUTO_INCREMENT,
  match_id INT NOT NULL,
  user_id INT NOT NULL,
  action_text VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  INDEX idx_mel_match (match_id),
  INDEX idx_mel_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
