-- ============================================================
-- Срок подачи заявок сборных — дедлайн на сезон.
-- См. docs/NATIONAL_TEAMS.md §6.
-- Пока NOW() < nt_squad_deadline (или дедлайн не задан) — заявку можно редактировать.
-- Время каноническое — Europe/Moscow (как все DATETIME в проекте).
-- ============================================================

ALTER TABLE seasons
  ADD COLUMN nt_squad_deadline DATETIME NULL AFTER end_date;
