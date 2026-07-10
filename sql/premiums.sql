-- Раздел «Премии». Реверс формул старой Google-таблицы «Премии общие».
-- Применять: mysql ... < sql/premiums.sql

-- Снимок премии за сезон (создаётся при ПРИМЕНЕНИИ к бюджету).
-- Live-проекция (до применения) считается на лету в premium_calc.php и тут НЕ хранится.
CREATE TABLE IF NOT EXISTS premiums (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  season_id INT NOT NULL,
  club_id INT NOT NULL,
  avg_salary INT NOT NULL DEFAULT 0,          -- средняя ЗП за сезон (AVG club_salary_snapshots)
  tenure_seasons INT NOT NULL DEFAULT 1,      -- стаж тренера в клубе (AM) на момент расчёта
  league_place SMALLINT NOT NULL DEFAULT 0,   -- место в лиге
  -- очки турниров
  pts_ucl INT NOT NULL DEFAULT 0,             -- ЛЧ  (M)
  pts_uel INT NOT NULL DEFAULT 0,             -- ЛЕ  (S)
  pts_cup INT NOT NULL DEFAULT 0,             -- Кубок (W)
  pts_scup_league INT NOT NULL DEFAULT 0,     -- Суперкубок лиги (Y)
  pts_scup_cup INT NOT NULL DEFAULT 0,        -- Суперкубок кубка (AA)
  pts_wc INT NOT NULL DEFAULT 0,              -- ЧМ  (AJ)
  e_coef DECIMAL(8,5) NOT NULL DEFAULT 0,
  -- постатейная разбивка (для отчёта «за что сколько»)
  amt_base INT NOT NULL DEFAULT 0,
  amt_place INT NOT NULL DEFAULT 0,
  amt_ucl INT NOT NULL DEFAULT 0,
  amt_uel INT NOT NULL DEFAULT 0,
  amt_cup INT NOT NULL DEFAULT 0,
  amt_scup INT NOT NULL DEFAULT 0,
  amt_wc INT NOT NULL DEFAULT 0,
  amt_manual INT NOT NULL DEFAULT 0,          -- ручные надбавки (медиа/пресса) — позже
  amt_penalty INT NOT NULL DEFAULT 0,         -- штраф AL (положительное; вычитается)
  total_amount INT NOT NULL DEFAULT 0,
  status ENUM('draft','applied') NOT NULL DEFAULT 'draft',
  applied_at DATETIME NULL,
  applied_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_season_club (season_id, club_id),
  KEY idx_season (season_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Ручные надбавки/штрафы с комментарием (медиа, пресса, штрафы = ячейки AB/AC/AK/AL).
CREATE TABLE IF NOT EXISTS premium_adjustments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  season_id INT NOT NULL,
  club_id INT NOT NULL,
  kind VARCHAR(20) NOT NULL,                   -- media | io | bonus | penalty (penalty вычитается)
  amount INT NOT NULL,                         -- всегда положительное
  comment VARCHAR(255) NOT NULL DEFAULT '',
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_season_club (season_id, club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Стаж тренера в сборной (бонус +5%/сезон к премии за ЧМ). База вручную, дальше авто.
CREATE TABLE IF NOT EXISTS national_team_tenure (
  national_team_id INT NOT NULL, manager_id INT NOT NULL, seasons_count INT NOT NULL DEFAULT 1,
  last_counted_season_id INT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (national_team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Стаж тренера в клубе (AM). База задаётся вручную модератором (у нас уже было 4 сезона
-- до системы), дальше система сама инкрементит при смене сезона, если тренер тот же,
-- и сбрасывает в 1 при смене тренера.
CREATE TABLE IF NOT EXISTS club_manager_tenure (
  club_id INT NOT NULL,
  user_id INT NOT NULL,                        -- текущий тренер
  seasons_count INT NOT NULL DEFAULT 1,        -- сезонов в клубе, включая текущий
  last_counted_season_id INT NULL,             -- защита от двойного инкремента
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
