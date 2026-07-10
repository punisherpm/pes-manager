-- Клубы шаблона соревнования
CREATE TABLE IF NOT EXISTS competition_template_clubs (
  id INT NOT NULL AUTO_INCREMENT,
  template_id INT NOT NULL,
  club_id INT NOT NULL,
  group_name VARCHAR(10) NULL,
  seed INT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_tpl_club (template_id, club_id),
  KEY idx_tpl_clubs_template (template_id),
  CONSTRAINT fk_tpl_clubs_template FOREIGN KEY (template_id)
    REFERENCES competition_templates (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_tpl_clubs_club FOREIGN KEY (club_id)
    REFERENCES clubs (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
