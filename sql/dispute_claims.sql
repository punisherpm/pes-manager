-- ─────────────────────────────────────────────────────────────────────────
-- Вариант C: типизированные заявки о проблеме с матчем + доказательства.
--
-- Запускать один раз на боевой БД. Код устойчив к отсутствию этих столбцов
-- (откатывается к поведению варианта B), но без миграции новые возможности
-- (типы заявок, авто-перенос, скрины-доказательства) работать не будут.
-- ─────────────────────────────────────────────────────────────────────────

-- 1. Тип заявки на стороне уведомления:
--      'opponent_silent' — соперник не выходит на связь (претензия на победу)
--      'cannot_play'     — не могу сыграть сам (сдаю матч)
--      'no_agreement'    — не смогли согласовать время (никто не виноват)
--    NULL = legacy-уведомление (трактуется как 'opponent_silent').
ALTER TABLE technical_result_notifications
  ADD COLUMN claim_type VARCHAR(20) NULL DEFAULT NULL AFTER reason;

-- 2. Скрины-доказательства, прикреплённые к заявке (переписка и т.п.).
CREATE TABLE IF NOT EXISTS technical_notification_files (
  id INT NOT NULL AUTO_INCREMENT,
  notification_id INT NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  uploaded_by INT NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_tnf_notif (notification_id),
  CONSTRAINT fk_tnf_notif FOREIGN KEY (notification_id)
    REFERENCES technical_result_notifications (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 3. Персональный (по матчу) перенос дедлайна при спорной ситуации.
--    Если задан и в будущем — матч в «окне доигровки», авто-ТП не применяется.
--    Если задан и в прошлом — окно уже использовалось → спорный исход = обоюдное ТП.
ALTER TABLE matches
  ADD COLUMN dispute_deadline DATETIME NULL DEFAULT NULL;
