-- alter_matches_add_video_per_side.sql
-- Видеообзор матча — отдельная ссылка на каждую сторону (хозяева/гости),
-- чтобы тренеры не затирали ссылки друг друга. Каждый тренер управляет
-- только своей стороной; админ — обеими.
--
-- Легаси-колонка video_url остаётся: используется как фолбэк отображения
-- для старых матчей и переносится в стороны бэкфиллом ниже.

ALTER TABLE matches
  ADD COLUMN video_url_home VARCHAR(500) NULL AFTER video_url,
  ADD COLUMN video_url_away VARCHAR(500) NULL AFTER video_url_home;

-- Бэкфилл: переносим легаси-ссылку на сторону тренера, который оформил матч.
-- Клубы:
UPDATE matches m
JOIN clubs hc ON hc.id = m.home_club_id
SET m.video_url_home = m.video_url
WHERE m.video_url IS NOT NULL AND m.video_url <> ''
  AND m.submitted_by IS NOT NULL AND m.submitted_by = hc.manager_id;

UPDATE matches m
JOIN clubs ac ON ac.id = m.away_club_id
SET m.video_url_away = m.video_url
WHERE m.video_url IS NOT NULL AND m.video_url <> ''
  AND m.submitted_by IS NOT NULL AND m.submitted_by = ac.manager_id
  AND m.video_url_home IS NULL;

-- Сборные:
UPDATE matches m
JOIN national_teams ht ON ht.id = m.home_national_team_id
SET m.video_url_home = m.video_url
WHERE m.video_url IS NOT NULL AND m.video_url <> ''
  AND m.submitted_by IS NOT NULL AND m.submitted_by = ht.manager_id
  AND m.video_url_home IS NULL AND m.video_url_away IS NULL;

UPDATE matches m
JOIN national_teams at_ ON at_.id = m.away_national_team_id
SET m.video_url_away = m.video_url
WHERE m.video_url IS NOT NULL AND m.video_url <> ''
  AND m.submitted_by IS NOT NULL AND m.submitted_by = at_.manager_id
  AND m.video_url_home IS NULL AND m.video_url_away IS NULL;

-- Остаток (автор неизвестен / сменился менеджер) → на сторону хозяев.
UPDATE matches
SET video_url_home = video_url
WHERE video_url IS NOT NULL AND video_url <> ''
  AND video_url_home IS NULL AND video_url_away IS NULL;
