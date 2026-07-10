-- Добавляет недостающие поля из option-файла PES (ids.csv), которых не было в players:
--   стили (dribble/free kick/pk/drop kick) и номера (international/classic).
-- Значения мелкие (стили — enum 0..N, номера — 0..99), поэтому TINYINT UNSIGNED.
-- Заполняются скриптом admin/import_pes_styles.php по ключу id_pes (= колонка ID в CSV).
--
-- Страница admin/import_pes_styles.php создаёт эти колонки сама при первом открытии,
-- если их ещё нет; этот файл — на случай ручного применения через phpMyAdmin.

ALTER TABLE players
    ADD COLUMN dribble_style        TINYINT UNSIGNED NULL DEFAULT NULL AFTER club_number,
    ADD COLUMN free_kick_style      TINYINT UNSIGNED NULL DEFAULT NULL AFTER dribble_style,
    ADD COLUMN pk_style             TINYINT UNSIGNED NULL DEFAULT NULL AFTER free_kick_style,
    ADD COLUMN drop_kick_style      TINYINT UNSIGNED NULL DEFAULT NULL AFTER pk_style,
    ADD COLUMN international_number  TINYINT UNSIGNED NULL DEFAULT NULL AFTER drop_kick_style,
    ADD COLUMN classic_number       TINYINT UNSIGNED NULL DEFAULT NULL AFTER international_number;
