-- Расширение ENUM match_events.event_type: добавлены типы травм
-- injury_light  — лёгкая травма (жёлтый крест)
-- injury_heavy  — тяжёлая травма (красный крест)
-- Используются для расчёта дисквалификаций (см. includes/disqualification_helpers.php).

ALTER TABLE match_events
  MODIFY event_type ENUM(
    'goal',
    'own_goal',
    'assist',
    'yellow_card',
    'red_card',
    'second_yellow',
    'substitution_in',
    'substitution_out',
    'mvp',
    'injury_light',
    'injury_heavy'
  ) NOT NULL;
