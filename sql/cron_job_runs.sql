CREATE TABLE IF NOT EXISTS cron_job_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_name VARCHAR(120) NOT NULL,
  status ENUM('running','ok','warning','failed') NOT NULL DEFAULT 'running',
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  processed_count INT UNSIGNED NOT NULL DEFAULT 0,
  success_count INT UNSIGNED NOT NULL DEFAULT 0,
  error_count INT UNSIGNED NOT NULL DEFAULT 0,
  host VARCHAR(120) NULL,
  pid INT UNSIGNED NULL,
  meta_text TEXT NULL,
  message TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_cron_job_runs_job_started (job_name, started_at),
  KEY idx_cron_job_runs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
