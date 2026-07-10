-- Полный ростер option-файла PES (зеркало ids.csv). Источник правды и о занятых
-- слотах id_pes, и о ПОЛНЫХ данных игроков (скиллы, позиции, стили) — нужен для
-- обратного экспорта БД -> CSV -> option-файл, чтобы в файл попали и игроки,
-- которых нет в players (сборники и пр.), с их исходными атрибутами.
--
-- Поштучные аптитюды позиций (GK 0..CF 12) в ids.csv бинарные (0/1), поэтому
-- хранятся как positions_all (список позиций) — на экспорте флаги восстанавливаются.
--
-- disposable = 1  → слот можно отдать драфту; linked_player_id → players.id, если в БД.
-- source: 'roster' (пришёл из ids.csv) / 'db' (добавлен синхронизацией из players).
--
-- Страница admin/import_pes_roster.php создаёт/доращивает таблицу сама.

CREATE TABLE IF NOT EXISTS pes_roster (
    id_pes               INT NOT NULL PRIMARY KEY,
    name                 VARCHAR(160) NOT NULL DEFAULT '',
    nationality          VARCHAR(96)  NULL,
    club_team            VARCHAR(160) NULL,
    club_number          INT NULL,
    position             VARCHAR(8)   NULL,      -- REGISTERED POSITION (код позиции, текст GK/CMF/...)
    positions_all        VARCHAR(64)  NULL,      -- список позиций с аптитюдом (GK,CMF,...)

    height               INT NULL,
    weight               INT NULL,
    age                  INT NULL,
    foot_side            VARCHAR(8)   NULL,       -- FAVOURED FOOT (R/L)
    pitch_side           VARCHAR(8)   NULL,       -- FAVOURED SIDE
    weak_foot_acc        INT NULL,
    weak_foot_freq       INT NULL,
    injury               VARCHAR(4)   NULL,       -- INJURY TOLERANCE (A/B/C)

    attack INT NULL, defence INT NULL, balance INT NULL, stamina INT NULL,
    speed INT NULL, acceleration INT NULL, response INT NULL, agility INT NULL,
    dribble_accuracy INT NULL, dribble_speed INT NULL,
    short_pass_accuracy INT NULL, short_pass_speed INT NULL,
    long_pass_accuracy INT NULL, long_pass_speed INT NULL,
    shot_accuracy INT NULL, shot_power INT NULL, shot_technique INT NULL,
    free_kick INT NULL, curling INT NULL, header INT NULL, jump INT NULL,
    technique INT NULL, aggression INT NULL, mentality INT NULL,
    gk_ability INT NULL, teamwork INT NULL, consistency INT NULL, `condition` INT NULL,
    dribbling INT NULL, tactical_dribble INT NULL, positioning INT NULL, reaction INT NULL,
    playmaking INT NULL, passing INT NULL, scoring INT NULL, one_on_one INT NULL,
    post_player INT NULL, lines INT NULL, middle_shooting INT NULL, side INT NULL,
    centre INT NULL, penalties INT NULL, one_touch_pass INT NULL, outside INT NULL,
    marking INT NULL, sliding INT NULL, covering INT NULL, d_line_control INT NULL,
    penalty_stopper INT NULL, one_on_one_stopper INT NULL, long_throw INT NULL,

    dribble_style INT NULL, free_kick_style INT NULL, pk_style INT NULL, drop_kick_style INT NULL,
    international_number INT NULL, classic_number INT NULL,

    disposable       TINYINT(1) NOT NULL DEFAULT 0,
    linked_player_id INT NULL,
    source           VARCHAR(8) NOT NULL DEFAULT 'roster',
    updated_at       DATETIME NULL,

    KEY idx_club (club_team),
    KEY idx_nat (nationality),
    KEY idx_disposable (disposable),
    KEY idx_source (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
