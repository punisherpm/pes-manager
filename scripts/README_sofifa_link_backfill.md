# Sofifa link backfill

Скрипт `scripts/sofifa_link_backfill.php` помогает найти соответствия между существующими игроками в `players` и игроками Sofifa, затем записать связи в таблицу `player_external_ids`.

## Что делает
- Берёт игроков без связи `source='sofifa'`.
- Ищет кандидатов на `sofifa.com` по имени.
- Для кандидатов запрашивает `https://api.sofifa.net/player/<id>`.
- Считает score по имени/возрасту/национальности/позиции/росту/весу.
- При `--apply-auto` сохраняет связи с score выше порога.

## Запуск
```bash
php scripts/sofifa_link_backfill.php --init-table --limit=200
php scripts/sofifa_link_backfill.php --limit=200 --threshold=92
php scripts/sofifa_link_backfill.php --limit=200 --threshold=92 --apply-auto
```

## Важно
- Без `--apply-auto` работает в dry-run режиме (ничего не пишет в БД).
- Для первой инициализации таблицы обязательно запустить с `--init-table`.
- Скрипт не гарантирует 100% точность: записи ниже порога оставляет на ручную проверку.
- Если открыть файл в браузере, он ничего не выполнит и вернёт 403 с подсказкой, как запускать через CLI.
