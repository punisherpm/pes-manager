-- ============================================================
-- Модуль «Пресса» — творческие работы тренеров: статьи (HTML из
-- TinyMCE, санитизация HTMLPurifier), картинки/аудио загружаются
-- на сервер, видео — эмбеды (YouTube/VK/Rutube). Публикация сразу,
-- модератор может скрыть. Комментарии, лайки, рубрики, теги.
-- ============================================================

CREATE TABLE IF NOT EXISTS press_categories (
  id    INT NOT NULL AUTO_INCREMENT,
  name  VARCHAR(80) NOT NULL,
  sort  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

INSERT INTO press_categories (name, sort) VALUES
  ('Обзоры туров', 10),
  ('Интервью', 20),
  ('Аналитика', 30),
  ('Разное', 50);

CREATE TABLE IF NOT EXISTS press_articles (
  id          INT NOT NULL AUTO_INCREMENT,
  author_id   INT NOT NULL,                    -- users.id
  category_id INT NULL,                        -- press_categories.id
  title       VARCHAR(200) NOT NULL,
  cover_path  VARCHAR(255) NULL,               -- uploads/press/...
  body_html   MEDIUMTEXT NOT NULL,             -- очищенный HTML (HTMLPurifier)
  status      ENUM('published','hidden') NOT NULL DEFAULT 'published',
  hidden_by   INT NULL,                        -- users.id модератора
  views       INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_pa_status_created (status, created_at),
  KEY idx_pa_author (author_id),
  KEY idx_pa_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS press_tags (
  id   INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(60) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pt_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS press_article_tags (
  article_id INT NOT NULL,
  tag_id     INT NOT NULL,
  PRIMARY KEY (article_id, tag_id),
  KEY idx_pat_tag (tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS press_comments (
  id         INT NOT NULL AUTO_INCREMENT,
  article_id INT NOT NULL,
  user_id    INT NOT NULL,
  body       TEXT NOT NULL,
  deleted    TINYINT(1) NOT NULL DEFAULT 0,
  deleted_by INT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_pc_article (article_id, deleted, created_at),
  KEY idx_pc_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- Оценки статей — смайлы-реакции через ОБЩУЮ таблицу entity_reactions
-- (sql/entity_reactions.sql, target_type='article'), как в трансферном центре.
-- Отдельной таблицы лайков нет (press_likes мигрирована и удалена 2026-07-09).

-- Загруженные файлы (картинки статей/обложки, mp3). article_id NULL —
-- файл загружен из редактора до первого сохранения статьи (drafts),
-- привязывается при сохранении.
CREATE TABLE IF NOT EXISTS press_media (
  id         INT NOT NULL AUTO_INCREMENT,
  article_id INT NULL,
  user_id    INT NOT NULL,
  kind       ENUM('image','audio','cover') NOT NULL,
  file_path  VARCHAR(255) NOT NULL,
  bytes      INT NOT NULL DEFAULT 0,
  orig_name  VARCHAR(200) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_pm_article (article_id),
  KEY idx_pm_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
