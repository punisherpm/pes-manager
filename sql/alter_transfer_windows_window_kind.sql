-- Явный тип трансферного окна для модуля прокачек:
--   'small' — малое ТО (имя x.5, после 1-го круга) → доступны только вернувшиеся из аренды;
--   'big'   — большое ТО (имя x.0, после 2-го круга) → все прокачки.
-- NULL → тип определяется по имени окна (x.0 → big, x.5 → small) как фолбэк.
-- Задаётся при создании окна в admin/start_window.php.
ALTER TABLE transfer_windows
  ADD COLUMN window_kind VARCHAR(8) NULL DEFAULT NULL;
