# PM5Script — полная техническая документация

## 1. Что это за проект

PM5Script — онлайн-футбольный менеджер на базе PHP/MySQL. Пользователи системы — тренеры/менеджеры клубов. После входа они управляют клубом, бюджетом, составом, зарплатами, трансферами, арендами, обменами и драфтом новых игроков.

Также есть админская часть для управления пользователями, клубами, лигами, бюджетами и трансферными окнами.

---

## 2. Технологический стек

| Компонент | Технология |
|---|---|
| Backend | PHP (процедурный, без фреймворка) |
| База данных | MySQL |
| Frontend | HTML/CSS/JavaScript (без фреймворков) |
| Визуальный стиль | PM5 Dark (градиенты, glassmorphism, Outfit + JetBrains Mono) |
| Внешние источники | Sofifa (импорт/драфт игроков) |
| Хостинг | Shared-хостинг |

---

## 3. Архитектура

Проект — процедурный PHP-монолит:
- Большинство `.php` файлов в корне — одновременно route + controller + view.
- HTML, CSS, JS, SQL и бизнес-логика живут в одном файле.
- Переиспользуемые функции вынесены в `includes/`.
- Админка — в `admin/`.
- Cron-скрипты — в корне (`cron_*.php`).
- Служебные утилиты — в `scripts/`.

### Два способа работы с БД

| Файл | API | Где используется |
|---|---|---|
| `includes/db.php` | PDO (`$pdo`) | Новый код, админка |
| `includes/db_old.php` | Legacy `mysql_*` (`$db`) | Основная бизнес-логика |

Значительная часть основной логики до сих пор на `mysql_*`. Нельзя бездумно заменять — проект смешанный.

---

## 4. Структура проекта

```
/pes-manager/
├── index.php                        Login
├── home.php                         Главная клуба
├── dashboard.php                    Зарплаты/бюджет
├── player.php                       Карточка игрока
├── club.php                         Страница клуба
├── leagues.php / league.php         Лиги
├── profile.php                      Профиль менеджера
├── rules.php                        Правила (публичная страница)
│
├── transfer_market.php              Трансферный рынок (хаб)
├── transfer_list_player.php         Выставить на аукцион
├── transfer_bid.php                 Сделать ставку
├── lot.php                          Страница лота
├── my_listings.php                  Мои лоты
├── my_bids.php                      Мои ставки
├── transfer_history.php             История трансферов
├── edit_listing.php                 Редактирование лота
├── remove_listing.php               Снять с продажи
├── reactivate_listing.php           Реактивировать лот
├── withdraw_transfer.php            Отозвать лот (до ставок)
├── relist_transfer.php              Перевыставить лот
│
├── initiate_buyout.php              Инициировать выкуп
├── process_buyout.php               Ставка на выкуп
│
├── loan_list_player.php             Выставить в аренду
├── loan_lot.php                     Лот аренды
├── loan_bid.php                     Ставка аренды
├── loan_select_bid.php              Выбор победителя аренды
│
├── exchange_create.php              Предложить обмен
├── exchange_lot.php                 Страница обмена
├── exchange_confirm.php             Подтвердить обмен
├── exchange_reject.php              Отклонить обмен
│
├── draft.php                        UI драфта (Sofifa)
├── draft_create.php                 Создание игрока + лота (JSON API)
├── converter.php                    Sofifa→PES конвертер (UI + данные)
├── converter-core.js                JS-логика конвертации (70KB)
├── sofifa_import.php                Импорт из Sofifa
├── sofifa_import_proxy.php          Прокси для Sofifa HTML
├── sofifa_import_save.php           Сохранение импортированного игрока
│
├── salary_changes.php               Смена зарплат (после закрытия ТО)
├── club_budget_history.php          История бюджета
├── update_budget.php                Обновление бюджета
├── update_salary.php                Обновление зарплаты (одиночное)
├── update_salaries.php              Массовое обновление зарплат
├── upload_logo.php                  Загрузка логотипа клуба
│
├── admin_cancel_transfer.php        Админ-отмена любой сделки
│
├── ── Матч-центр ──
├── match_center.php                 Хаб матч-центра (соревнования, расписание)
├── competition.php                  Страница соревнования (таблица, расписание)
├── match.php                        Страница матча (результат, события, составы)
├── match_submit.php                 Оформление матча (4 шага)
├── match_notify.php                 Уведомление о неявке (тех. результат)
│
├── ── Cron-задачи ──
├── cron_close_expired_lots.php      Закрытие истёкших лотов
├── cron_close_expired_loan_lots.php Закрытие истёкших арендных лотов
├── cron_finish_loans.php            Завершение аренд по окнам
├── cron_match_deadlines.php         Обработка дедлайнов туров
│
├── header.php / footer.php          Шапка/подвал
├── simple_html_dom.php              Библиотека парсинга HTML
├── logout.php                       Выход
│
├── includes/
│   ├── auth.php                     Авторизация, сессии, remember token
│   ├── db.php                       PDO-подключение
│   ├── db_old.php                   Legacy mysql_*-подключение
│   ├── helpers.php                  Ошибки, позиции
│   ├── money_helpers.php            Парсинг/форматирование денег
│   ├── finance_helpers.php          Налог 10%
│   ├── budget_helpers.php           Логирование бюджета
│   ├── loan_helpers.php             Финализация аренд
│   ├── check_transfer_window.php    Проверка активного ТО
│   ├── cron_observability.php       Мониторинг cron-задач
│   ├── nav.php                      Боковое меню (PM5 Dark)
│   ├── club.php                     Стаб (минимальный)
│   ├── match_helpers.php            Ядро матч-центра (standings, schedule, brackets, TP)
│   └── upload_helpers.php           Загрузка скриншотов матчей
│
├── admin/
│   ├── _layout.php                  Шаблон админки
│   ├── index.php                    Главная админки
│   ├── users.php                    Пользователи и роли
│   ├── add_club.php                 Создание клуба
│   ├── assign_manager.php           Назначение тренера
│   ├── assign_club_to_league.php    Привязка клуба к лиге
│   ├── start_window.php             Управление трансферными окнами
│   ├── edit_club_budgets.php        Редактирование бюджетов
│   ├── budget_history.php           Просмотр истории бюджетов
│   ├── import_csv.php               Массовый импорт игроков
│   ├── upload_photo.php             Загрузка фото
│   ├── seasons.php                  Управление сезонами
│   ├── competitions.php             Список соревнований
│   ├── competition_create.php       Создание соревнования (4-шаговый визард)
│   ├── competition_edit.php         Редактирование соревнования
│   ├── competition_templates.php    Шаблоны турниров
│   └── match_edit.php               Редактирование матча (модератор/админ)
│
├── css/
│   ├── dashboard.css
│   ├── player-style.css
│   └── match-center.css             Стили матч-центра
│
├── img/players/                     Фото игроков ({id}.png)
├── uploads/logos/                   Логотипы клубов ({id}.png)
├── uploads/screenshots/             Скриншоты матчей ({match_id}/{файл}.jpg|png)
│
├── sql/                             SQL-миграции
│   ├── loan_tables.sql
│   ├── cron_job_runs.sql
│   ├── salary_change_slots.sql
│   ├── match_center_tables.sql      Таблицы матч-центра (12 таблиц)
│   ├── alter_match_edit_log.sql     Лог изменений матчей
│   └── alter_*.sql
│
├── scripts/
│   ├── release_gate_to.php          Предрелизные проверки
│   ├── smoke_to_checks.php          Smoke-тесты
│   ├── test_match_center.php        Тесты модуля матч-центра
│   └── sofifa_link_backfill.php     Миграция Sofifa ID
│
└── docs/
    ├── TO_RELEASE_CHECKLIST.md      Чеклист релиза
    └── MATCH_CENTER.md              Документация матч-центра
```

---

## 5. База данных

### Основные таблицы

#### users
| Поле | Описание |
|---|---|
| id, username, password, salt | Авторизация (md5-хеш vBulletin-формата) |
| role | `user` / `moderator` / `admin` |
| club_id | Привязка к клубу |
| remember_token | Токен автовхода (30 дней) |

#### clubs
| Поле | Описание |
|---|---|
| id, name | Идентификация |
| league_id | Лига |
| budget | Бюджет (абсолютные значения) |
| logo | Логотип |
| manager_id | Тренер |

#### players
| Поле | Описание |
|---|---|
| id, name, age, nationality | Основное |
| position | Позиции (CSV): GK, CB, SB, WB, DMF, CMF, AMF, WG/WF, SS, CF |
| club_id | Клуб-владелец |
| salary | Зарплата (абсолютные значения) |
| id_sofifa | Связь с Sofifa (если есть) |
| is_on_transfer | Флаг: игрок в сделке |
| on_transfer | Тип сделки: auction / draft / loan / exchange |
| needs_salary_update | Флаг: требуется назначить зарплату |

#### leagues
`id, name` — лиги.

#### transfer_windows
| Поле | Описание |
|---|---|
| id, name | Название формата `1.0`, `1.5`, `2.0`... |
| start_time, end_time | Период действия |

### Трансферные таблицы

#### transfer_listings (аукционы, выкупы, драфты)
| Поле | Описание |
|---|---|
| id, player_id, seller_id | Лот |
| start_price | Стартовая цена |
| current_bid, current_bidder_id | Текущая лучшая ставка |
| bid_step | Минимальный шаг (1–5 млн, кратен 1 млн) |
| transfer_window_id | Привязка к ТО |
| active | 1 = активен |
| transfer_type | null (аукцион) / `draft` / `draft_*` / `cancelled_admin` |
| is_buyout | 1 = выкуп |
| expires_at, created_at | Тайминг |

#### transfer_bids
`id, listing_id, bidder_id, bid_amount, bid_time` — история ставок.

#### transfer_loan_listings (лоты аренды)
| Поле | Описание |
|---|---|
| id, player_id | Лот |
| lender_user_id, lender_club_id | Арендодатель |
| start_price, current_bid | Компенсация |
| current_bidder_user_id, current_bidder_club_id | Текущий лидер |
| selected_bid_id | Выбранная ставка |
| status | `active` / `completed` / `cancelled` / `expired` |
| loan_end_window_id | Когда закончится аренда |

#### transfer_loan_bids
`id, listing_id, bidder_user_id, bidder_club_id, bid_amount, bid_time`.

#### transfer_loans (активные аренды)
| Поле | Описание |
|---|---|
| id, listing_id, player_id | Привязка |
| lender_club_id, borrower_club_id | Стороны |
| compensation | Сумма компенсации |
| start_window_id, end_window_id | Период (2 ТО) |
| status | `active` / `finished` |

#### transfer_exchanges (обмены)
| Поле | Описание |
|---|---|
| id | |
| club_from_id, club_to_id | Стороны |
| players_from, players_to | CSV id игроков |
| extra_payment | Доплата |
| payment_from_club_id | Кто платит |
| status | `pending` / `approved` / `expired` / `cancelled_admin` |
| transfer_window_id | Привязка к ТО |

### Исторические таблицы

- **salary_history** — `player_id, old_salary, new_salary, changed_by, changed_at`
- **budget_history** — `club_id, old_budget, new_budget, changed_by, reason, reference_type, reference_id`
- **salary_change_slots** — лимит смен зарплат за пост-ТО период (3–5 слотов)
- **cron_job_runs** — мониторинг cron: `job_name, status, processed_count, success_count, error_count`

### Таблицы матч-центра (`sql/match_center_tables.sql`, 12 таблиц)

- **seasons** — `id, name, is_active, created_at` — сезоны
- **competition_templates** — `id, name, type(league/cup/group_cup), settings(JSON), created_at` — шаблоны турниров
- **competitions** — `id, season_id, template_id, name, type, status(draft/active/finished), settings(JSON)` — соревнования
- **competition_participants** — `id, competition_id, club_id, group_name` — участники
- **competition_rounds** — `id, competition_id, round_number, name, stage(league/group/playoff), deadline, status(pending/active/completed)` — туры
- **competition_standings** — `id, competition_id, club_id, group_name, played, won, drawn, lost, goals_for, goals_against, goal_diff, points` — турнирная таблица
- **matches** — `id, competition_id, round_id, home/away_club_id, home/away_score, status(scheduled/played/technical/cancelled), is_technical, technical_winner_id, played_at, submitted_by/at` — матчи
- **match_screenshots** — `id, match_id, file_path, uploaded_by, uploaded_at` — скриншоты
- **match_stats** — `id, match_id, club_id, possession, shots, shots_on_target, corners, fouls` — статистика
- **match_events** — `id, match_id, player_id, club_id, event_type(goal/assist/yellow/red/own_goal), minute` — события
- **match_lineups** — `id, match_id, club_id, player_id, is_starter` — составы
- **technical_result_notifications** — `id, match_id, reported_by, reported_club_id, status(pending/approved/rejected)` — жалобы на неявку
- **match_edit_log** (`alter_match_edit_log.sql`) — `id, match_id, edited_by, field_name, old_value, new_value, created_at` — лог изменений

**Важно:** колонки `settings` в `competitions` и `competition_templates` имеют тип JSON. PHP 5.x PDO не поддерживает MySQL JSON type (type 245). Во всех SELECT необходимо использовать `CAST(settings AS CHAR) AS settings`.

### Сборные / Чемпионат Мира (модуль «Сборные»)

Подробный план и решения — `docs/NATIONAL_TEAMS.md`. Кратко:

- **national_teams** — `id, name, country (UNIQUE, имя+флаг), match_nationality (nullable), option_file_nation (nullable), manager_id, logo, goal_stage(enum), goal_failed, goal_checked_at, created_at`. Тренер сборной — отдельная связка, `users.club_id` не трогается. Три «нации» у сборной развязаны (колонки самодобавляет `pm5_nt_ensure_match_nationality_column`, миграция `sql/alter_national_teams_match_nationality.sql`):
  - **`country`** — имя + флаг (отображение);
  - **`match_nationality`** — нация ПОДБОРА игроков (`pm5_nt_eligibility_nationality()`: если задан — он, иначе `country`); напр. Kazakhstan-флаг, а кандидаты по `Free Nationality`;
  - **`option_file_nation`** — реальная нация option-файла, в РОСТЕР которой класть вызванных при экспорте, если своей нации в игре нет (Kazakhstan → слот **Wales**). Стандартный `INTERNATIONAL NUMBER` так не умеет (он привязан к собственной нации игрока, а `Free Nationality` индекс ≥57 PESFan пропускает). Поэтому `admin/export_roster_csv.php` пишет доп. колонки **`ROSTER NATION`/`ROSTER NUMBER`** (из заявок активного сезона по `id_pes`), а доработанный **PESFan fix10+** (`CSVImporter.applyRosterNation`) сажает игрока в ростер указанной нации НЕЗАВИСИМО от его гражданства (при первой записи чистит ростер этой нации; слот = номер−1). Гражданство игрока остаётся прежним (Free Nationality). `option_file_nation` должен быть английским именем нации option-файла (0..56).
- **national_team_squads** — заявка на сезон: `national_team_id, player_id, season_id` (UNIQUE), `called_at, called_by`. Ровно 23 игрока, ≥2 GK.
- **Кандидаты в заявку** (`pm5_nt_eligible_players`) — объединение по гражданству: заигранные из `players` (с клубом) + незаигранные из `pes_roster`, которых ещё нет в `players` (по `id_pes`), **без показа клуба**. Чекбокс заигранного = `players.id`, незаигранного = `roster:<id_pes>`.
- **Вызов незаигранного** (`pm5_nt_materialize_roster_player` внутри `pm5_nt_set_squad_mixed`): при сохранении заявки игрок переносится из `pes_roster` в `players` (тот же `id_pes`, все атрибуты реестра, `club_id = NULL`) и получает `players.id`. Полная валидация (23/≥2GK/гражданство) идёт **до** переноса; перенос + запись заявки — в одной транзакции (без осиротевших игроков). Идемпотентно.
- **Админ-переключатель сборных**: `national_squad.php?team_id=<id>` + выпадающий список всех сборных в шапке (только админу) + кнопка «Вызов» в `admin/national_teams.php`. Админ может формировать заявку любой сборной.
- **Составы сборных → option-файл**. Единый источник правды — `players.international_number`. Порядок (кнопки на `admin/national_teams.php`, секция «Подготовка к экспорту»): **1)** «Обнулить у всех» (`UPDATE players SET international_number=0`) → **2)** «Проставить вызванным (1..23)» (по заявкам активного сезона `national_team_squads`: внутри каждой сборной 1..23 уникально, вратарь №1, потолок 23) → **3)** синхр. реестра (`players → pes_roster`) → **4)** экспорт CSV. `admin/export_roster_csv.php` выгружает `INTERNATIONAL NUMBER` **как есть** из `pes_roster` (pass-through, авто-пересчёта НЕТ); дефолт `INTERNATIONAL NUMBER`/`CLASSIC NUMBER` изменён с `1` на `0` (раньше дефолт 1 при импорте забивал ростеры сборных всеми подряд). В option-файле сборная = явный ростер из 23 слотов на нацию (ID по `664054+46*nat+slot*2`, номер−1 по `657712+23*nat+slot`); PESFan кладёт игрока в сборную ПО ЕГО НАЦИОНАЛЬНОСТИ (`stats.nation`), `INTERNATIONAL NUMBER` — производное от членства в ростере. Поэтому `national_teams.country` и `players.nationality` должны быть английскими именами наций option-файла.
- **Абстракция участника** (`alter_match_center_national_teams.sql`): `competitions/competition_participants/matches/competition_standings/match_lineups/match_events` получили `participant_type ENUM('club','national_team')` и `national_team_id`; `club_id` стал nullable. Участник = (participant_type, club_id|national_team_id). Хелперы `pm5_comp_participant_type()` / `pm5_participant_cols()` в `match_helpers.php` выбирают нужные колонки — **клубный путь не меняется**.
- **seasons.nt_squad_deadline** — дедлайн заявок (окно вызова открыто, пока `NOW() < deadline`).
- **ratings.subject_type** расширен значением `national_team`; очки матча сборной идут и в `national_team`, и в `manager` (снапшот `home/away_manager_id` = `national_teams.manager_id`). `manager_contracts` ведёт и контракты сборных (`subject_type`, `national_team_id`, `end_reason`).
- **Травмы**: бан считается по `player_id`+сезон без фильтра по типу → травма сборной переносится на клуб и наоборот. Апгрейд «2 лёгких → тяжёлая» считается **по контексту** (клуб/сборная) — пара клуб+сборная не апгрейдится (§10.1).
- **Ключевые файлы**: `includes/national_team_helpers.php`, `national_team.php`, `national_squad.php`, `admin/national_teams.php`; интеграция в `competition.php`, `match.php`, `match_submit.php`, `ratings.php`, `cron_match_deadlines.php`. Тесты — `scripts/test_national_teams.php`. Миграции — `sql/national_teams*.sql`, `sql/alter_match_center_national_teams.sql`, `sql/alter_ratings_national_team.sql`, `sql/alter_seasons_add_nt_squad_deadline.sql`.

---

## 6. Авторизация и безопасность

### Авторизация

1. Пользователь вводит логин/пароль на `index.php`
2. `includes/auth.php` → `login()`:
   - Хеш: `md5(md5(password) . salt)` (vBulletin-формат)
   - Сессия: `$_SESSION['user'] = { id, username, role, club_id }`
   - "Запомнить меня": random token → `users.remember_token` + cookie на 30 дней
3. `is_logged_in()` проверяет сессию, затем cookie
4. `logout()` — очистка токена, `session_destroy()`, редирект

### Контроль доступа

- Все защищённые страницы: `if (!is_logged_in()) redirect`
- Админка: `if (role !== 'admin') die`
- Клубные операции: проверка `$_SESSION['user']['club_id']`

### Защита данных

| Мера | Реализация |
|---|---|
| SQL-инъекции | `mysql_real_escape_string()` (legacy) + PDO prepared (новый код) |
| XSS | `htmlspecialchars(ENT_QUOTES, UTF-8)` |
| ID-хардкодинг | `intval()` для всех ID |
| CSRF | **Не реализован** (legacy) |
| Пароли | MD5 (legacy, не bcrypt) |

---

## 7. Денежная система

### Формат и хранение

- Все суммы хранятся в **абсолютных значениях** (7 500 000, не 7.5)
- В UI отображаются как миллионы (7.5 млн)
- Часовой пояс: `Europe/Moscow`

### Ключевые функции (`includes/money_helpers.php`)

| Функция | Что делает |
|---|---|
| `pm5_round_to_half_million($amount)` | Округление до 0.5 млн |
| `pm5_round_salary($amount)` | Округление до 0.1 млн, min 0.5 млн |
| `pm5_parse_million_input($value)` | Парсинг ввода (7.5 → 7 500 000), округление до 0.5 млн |
| `pm5_parse_million_input_precise($value)` | Без округления |
| `pm5_format_millions($amount)` | Форматирование в млн |

### Налог (`includes/finance_helpers.php`)

- **10% со всех входящих платежей клуба**
- `pm5_net_after_tax($gross)` = `floor(gross * 0.9)`
- Примеры: продажа 100 млн → в бюджет 90 млн; аренда 5 млн → 4.5 млн

### Зарплаты

| Параметр | Значение |
|---|---|
| Минимум | 0.5 млн |
| Шаг | 0.1 млн |
| Лимит смен за пост-ТО | 5 (большое окно) / 3 (малое) |
| Окно смены зарплат | 3 дня после закрытия ТО |
| История | `salary_history` |

### Бюджет

- `clubs.budget` — текущий бюджет (абсолютное значение)
- Все изменения логируются в `budget_history` с причиной и ссылкой на сделку
- `includes/budget_helpers.php` → `pm5_log_budget()`

### Система резервирования

При ставке деньги **немедленно списываются** из бюджета клуба (резервируются):
1. Ставка → `clubs.budget -= bid_amount`
2. Перебили → резерв возвращается автоматически
3. Победа → деньги уже списаны, продавцу начисляется `net_after_tax`
4. Лот закрыт без ставок → ничего не происходит

---

## 8. Трансферная система

### Общие правила

- Все операции доступны только при **активном трансферном окне**
- Ставки кратны **0.5 млн**
- Минимальный шаг ставки назначает продавец — от **1 до 5 млн** (кратен 1 млн)
- Максимальный шаг ставки **не ограничен**

### Лимиты за ТО

| Тип сделки | Лимит |
|---|---|
| Покупки (аукцион + выкупы) | 7 |
| Драфты | без ограничений |
| Аренда — взять | 2 |
| Аренда — отдать | 2 |
| Обмены | 2 (в любую сторону) |
| Выкуп из одного клуба | 3 (защита от массовых выкупов) |

### 8.1. Аукцион (обычный трансфер)

**Файлы:** `transfer_list_player.php`, `transfer_bid.php`, `lot.php`

1. Продавец выставляет игрока: стартовая цена + шаг ставки
2. Покупатели делают ставки ≥ текущая + шаг (верхний предел не ограничен)
3. При ставке бюджет резервируется
4. По истечении срока cron закрывает лот, победитель получает игрока

**Валидация ставки (`transfer_bid.php`):**
- `bid_amount >= current_bid + bid_step` (если есть ставки) или `>= start_price`
- `bid_amount` кратна 0.5 млн
- Достаточно бюджета
- Лимит покупок за ТО не превышен (7)

### 8.2. Выкуп (Buyout)

**Файлы:** `initiate_buyout.php`, `process_buyout.php`

Механизм защиты игрока своего клуба:

1. Доступен **в первые 48 часов** с начала ТО
2. Базовая цена = `зарплата × 15`
3. Продавец (владелец) ставит защитную ставку первым
4. Другие клубы могут перебить
5. Если побеждает продавец — игрок остаётся, зарплата обнуляется → `needs_salary_update = 1`
6. Если побеждает покупатель — стандартный трансфер

### 8.3. Драфт (Sofifa)

**Файлы:** `draft.php`, `draft_create.php`, `converter.php`, `converter-core.js`, `sofifa_import_proxy.php`

**Пайплайн:**
1. Пользователь ищет игрока в `draft.php`
2. JS через `sofifa_import_proxy.php` загружает HTML с Sofifa
3. `converter-core.js` конвертирует статы Sofifa → PES
4. `draft_create.php` (JSON API):
   - Проверка дубликатов (по `id_sofifa` + fuzzy-матчинг по имени/возрасту)
   - Создание записи в `players` (в клубе инициатора)
   - Создание `transfer_listings` (type = `draft`)
   - Стартовая ставка = 50% цены Sofifa (округление до 0.5 млн)
   - Резервирование бюджета под стартовую ставку
5. Далее — обычный аукцион

### 8.4. Аренда

**Файлы:** `loan_list_player.php`, `loan_lot.php`, `loan_bid.php`, `loan_select_bid.php`, `includes/loan_helpers.php`

| Параметр | Значение |
|---|---|
| Срок аренды | 2 ТО |
| Лимит на клуб | 2 взять + 2 отдать за ТО |
| Компенсация | от 0 (опционально) |
| Ставка аренды | 1–5 млн, кратно 0.5 млн |
| Выбор победителя | Арендодатель выбирает вручную |

**Процесс:**
1. Арендодатель выставляет лот
2. Претенденты делают ставки (компенсация)
3. Арендодатель выбирает победителя (`loan_select_bid.php`)
4. `pm5_finalize_loan_listing()`:
   - Возврат резервов проигравшим
   - Начисление `net_after_tax(compensation)` арендодателю
   - Перевод игрока в клуб арендатора
   - Создание записи `transfer_loans` с `end_window_id`
5. По окончании — `cron_finish_loans.php` возвращает игрока

### 8.5. Обмены

**Файлы:** `exchange_create.php`, `exchange_lot.php`, `exchange_confirm.php`, `exchange_reject.php`

| Параметр | Значение |
|---|---|
| Форматы | 1×1, 2×1, 1×2, 2×2 |
| Лимит | 2 обмена за ТО на клуб |
| Макс. разница зарплат | 2 млн (1×1), 4 млн (2×1/1×2), 5 млн (2×2) |
| Доплата | 0–15 млн, кратно 0.5 млн |
| Налог | 10% на доплату (получатель) |
| Срок предложения | 24 часа |

**Процесс:**
1. Инициатор предлагает обмен (`exchange_create.php`)
2. Получатель подтверждает (`exchange_confirm.php`) или отклоняет
3. При подтверждении:
   - Игроки переходят в обе стороны
   - Доплата списывается → получатель получает `net_after_tax`
4. Истечение срока → `status = expired`

**Ограничения на игроков в обмене:**
- Принадлежит клубу
- Не на активном трансферном/арендном лоте
- Не в pending-обмене
- Не в активной аренде
- Не куплен в текущем ТО

---

## 9. Трансферные окна

### Состояния

| Условие | Статус |
|---|---|
| `start_time <= NOW() < end_time` | Активно |
| `NOW() < start_time` | Предстоит |
| `NOW() >= end_time` | Закрыто |

### Влияние на систему

- Без активного ТО → большинство трансферных операций заблокировано
- Проверка: `includes/check_transfer_window.php` → `pm5_require_active_transfer_window()`
- Cron-скрипты привязаны к текущему окну
- Аренды опираются на номер окна (`end_window_id`)

### Именование

Формат: `1.0`, `1.5`, `2.0`, `2.5`... Целые = большие окна (5 слотов зарплат), дробные = малые (3 слота).

### Управление

Через `admin/start_window.php`:
- Создание нового ТО (имя, время начала/конца)
- Ручное закрытие (`end_time = NOW()`)

---

## 10. Cron-задачи

Все cron-скрипты в корне, мониторятся через `includes/cron_observability.php` → таблица `cron_job_runs`.

### cron_close_expired_lots.php
**Когда:** `listing.expires_at <= NOW()`
**Что делает:**
1. Находит все `active=1` лоты с истёкшим сроком
2. Нет ставок → закрывает (`active=0`)
3. Победитель = продавец (защита выкупа) → зарплата = 0, `needs_salary_update = 1`
4. Обычный победитель → игрок переходит к нему, зарплата = 0

### cron_close_expired_loan_lots.php
**Когда:** `loan_listing.expires_at <= NOW()`
**Что делает:**
1. Находит арендные лоты со статусом `active` и истёкшим сроком
2. Если есть ставки → `pm5_finalize_loan_listing()`
3. Если нет → `status = expired`

### cron_finish_loans.php
**Когда:** текущее ТО >= `loan.end_window_id`
**Что делает:**
1. Находит все `active` аренды с завершённым периодом
2. Возвращает `player.club_id = lender_club_id`
3. `loan.status = finished`

### cron_match_deadlines.php
**Когда:** `competition_rounds.deadline <= NOW() AND status = 'active'`
**Рекомендуемый интервал:** каждые 30 минут
**Что делает:**
1. Находит туры с истёкшим дедлайном
2. Несыгранные матчи → технический результат 0:3 (обоим если оба не сыграли)
3. Помечает тур как `completed`
4. Кубок: продвигает победителей в следующий раунд (`pm5_advance_cup_round`)
5. Групповой этап: при завершении всех групповых туров → `pm5_advance_from_groups` (создаёт плей-офф сетку)

---

## 11. Админка

**Папка:** `admin/`, доступ через `_layout.php` → проверка `role = 'admin'`.

| Файл | Возможность |
|---|---|
| `users.php` | Управление пользователями, назначение ролей |
| `add_club.php` | Создание клуба |
| `assign_manager.php` | Привязка тренера к клубу |
| `assign_club_to_league.php` | Привязка клуба к лиге |
| `start_window.php` | Создание/закрытие трансферных окон |
| `edit_club_budgets.php` | Редактирование бюджетов |
| `budget_history.php` | Просмотр истории бюджетов |
| `import_csv.php` | Массовый импорт игроков (CSV) |
| `upload_photo.php` | Загрузка фото игроков/клубов |
| `seasons.php` | Управление сезонами (создание, активация) |
| `competitions.php` | Список соревнований (по сезону) |
| `competition_create.php` | Создание соревнования (4-шаговый визард: тип → настройки → участники → подтверждение) |
| `competition_edit.php` | Редактирование соревнования (участники, расписание, статус) |
| `competition_templates.php` | CRUD шаблонов турниров |
| `match_edit.php` | Редактирование матча (модератор/админ, с логированием изменений) |

**Админ-отмена** (`admin_cancel_transfer.php` в корне):
- Отменяет любой трансфер/аренду/обмен
- Возвращает все резервы
- Возвращает игрока владельцу
- Логирует изменения бюджетов

---

## 12. Медиа-файлы

| Тип | Путь | Формат | Дефолт |
|---|---|---|---|
| Фото игроков | `img/players/{id}.png` | PNG | `img/players/default.png` |
| Логотипы клубов | `uploads/logos/{id}.png` | PNG | `uploads/logos/default.png` |
| Нормализованные лого | `uploads/logos/normalized/{id}.png` | PNG | — |
| Скриншоты матчей | `uploads/screenshots/{match_id}/{файл}` | JPG/PNG | — |

Загрузка фото: `admin/upload_photo.php`. Скриншоты: `includes/upload_helpers.php` (через `match_submit.php`).

---

## 13. Визуальный стиль

**PM5 Dark Theme** — единый тёмный стиль:
- Акцент: lime (#B6FF3B)
- Фон: тёмный (#05060A)
- Эффекты: glassmorphism, градиенты
- Шрифты: Outfit (UI), JetBrains Mono (моноширинный)
- CSS: `css/dashboard.css`, `css/player-style.css`, `css/match-center.css`
- Навигация: `includes/nav.php` — коллапсируемый сайдбар

Стиль применён к основным страницам (index, home, dashboard, transfer_market, lot, league, draft, rules, player), но отдельные страницы (например `leagues.php`) всё ещё в старом стиле.

---

## 14. API-эндпоинты

| Эндпоинт | Метод | Формат | Описание |
|---|---|---|---|
| `draft_create.php` | POST | JSON → JSON | Создание игрока + драфт-лота |
| `sofifa_import_proxy.php` | GET | `?url=` → HTML | Прокси для Sofifa |
| `update_salary.php` | POST | Form | Обновление зарплаты |
| `update_budget.php` | POST | Form | Обновление бюджета |

Остальное — стандартные form-POST с редиректами.

---

## 15. Константы и магические числа

| Константа | Значение | Где |
|---|---|---|
| Налог | 10% (множитель 0.9) | `finance_helpers.php` |
| Мин. зарплата | 0.5 млн | `money_helpers.php` |
| Шаг зарплаты | 0.1 млн | `money_helpers.php` |
| Шаг ставки | 0.5 млн (кратность) | `money_helpers.php` |
| Шаг ставки (минимальный, задаёт продавец) | 1–5 млн, кратен 1 млн | `transfer_list_player.php` и др. |
| Выкуп: базовая цена | зарплата × 15 | `initiate_buyout.php` |
| Выкуп: окно | 48 часов от начала ТО | `initiate_buyout.php` |
| Аренда: срок | 2 ТО | `loan_helpers.php` |
| Аренда: лимит | 2 + 2 за ТО | `loan_helpers.php` |
| Покупки за ТО | 7 | `transfer_bid.php` |
| Выкупы из одного клуба | 3 | `initiate_buyout.php` |
| Слоты зарплат | 5 (большое ТО) / 3 (малое) | `salary_changes.php` |
| Remember token | 30 дней | `auth.php` |
| Драфт: стартовая цена | 50% от Sofifa | `draft_create.php` |

---

## 16. Практические рекомендации для Claude Code

1. **Legacy PHP** — процедурный код без фреймворка. Не модернизировать отдельные куски без понимания всей системы.
2. **Смешанный DB-доступ** — `mysql_*` и PDO сосуществуют. Не заменять одно на другое в изоляции.
3. **Денежная логика критична** — любые изменения в трансферах, ставках, выкупах, арендах, обменах и cron-закрытии лотов требуют тщательной проверки.
4. **Драфт = связка** — импорт игрока + создание лота + резервирование бюджета. Нельзя трогать одно без другого.
5. **Трансферное окно** — центральная точка контроля. Влияет на все трансферные сценарии.
6. **SQL в страницах** — при изменении схемы проверять все файлы, где используется таблица.
7. **UI в PHP** — даже визуальные правки часто в файле с бизнес-логикой.
8. **Нет CSRF** — учитывать при добавлении новых форм.
