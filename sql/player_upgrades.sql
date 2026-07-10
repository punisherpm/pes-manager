-- ============================================================
-- Система прокачек игроков (Player Upgrades) — v1
-- Регламент: pm5online.ru/showthread.php?616
--
-- Очки прокачки начисляются автоматически из матч-центра (+ ручная
-- правка админом), хранятся в журнале upgrade_point_ledger (append-only,
-- баланс = SUM(delta)). Сами прокачки скиллов меняют players.* и пишутся
-- в upgrade_log (для аудита и отката).
--
-- Типы INT (signed) — совместимость с clubs/players/users/seasons.
-- ============================================================

-- 1. Журнал очков прокачки (append-only ledger)
--    subject_type: club  → пул командных очков клуба (тренер распределяет на игроков)
--                  player → доступные очки конкретного игрока (тратятся на скиллы)
--    source: auto      → авто-начисление из матч-центра (pm5_upg_calc_season)
--            admin     → ручное начисление/правка администратором
--            distribute→ распределение пула клуба на игрока (пара записей -X клуб / +X игрок)
--            spend     → списание при прокачке скилла
CREATE TABLE IF NOT EXISTS upgrade_point_ledger (
  id           INT NOT NULL AUTO_INCREMENT,
  season_id    INT NOT NULL,
  subject_type ENUM('club','player') NOT NULL,
  subject_id   INT NOT NULL,
  delta        INT NOT NULL,                 -- +начисление / -списание
  reason       VARCHAR(255) NOT NULL DEFAULT '',
  source       ENUM('auto','admin','distribute','spend') NOT NULL,
  ref_type     VARCHAR(40) NULL,             -- competition / scorer / base / upgrade_log / ...
  ref_id       INT NULL,
  created_by   INT NULL,                     -- users.id (NULL для авто-начисления)
  created_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_upl_subject (subject_type, subject_id, season_id),
  KEY idx_upl_season_source (season_id, source),
  KEY idx_upl_ref (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- 2. Журнал применённых прокачек (аудит + откат админом)
--    change_type: skill      → обычный скилл (attack, shot_power, ...)
--                 star       → включение спец-умения (звезда): 0 -> 1
--                 condition  → consistency / condition
--                 weak_foot  → weak_foot_acc / weak_foot_freq
--                 injury     → C->B / B->A
CREATE TABLE IF NOT EXISTS upgrade_log (
  id          INT NOT NULL AUTO_INCREMENT,
  player_id   INT NOT NULL,
  season_id   INT NOT NULL,
  manager_id  INT NULL,                      -- users.id, кто применил
  change_type ENUM('skill','star','condition','weak_foot','injury') NOT NULL,
  field_name  VARCHAR(40) NOT NULL,          -- колонка players.*
  old_value   VARCHAR(16) NOT NULL,
  new_value   VARCHAR(16) NOT NULL,
  points_spent INT NOT NULL DEFAULT 0,
  ledger_id   INT NULL,                      -- ссылка на списание в upgrade_point_ledger
  reverted    TINYINT(1) NOT NULL DEFAULT 0,
  reverted_by INT NULL,
  reverted_at DATETIME NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_ulog_player (player_id, season_id),
  KEY idx_ulog_season (season_id),
  KEY idx_ulog_reverted (reverted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
