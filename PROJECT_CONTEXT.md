# PM5Script — полный контекст проекта

> Этот файл описывает архитектуру, технические детали и игровые правила проекта PM5Script.
> Предназначен для использования как контекст при работе с AI-ассистентами.

---

## 1. Общее описание

**PM5Script** — онлайн-футбольный менеджер (браузерная игра) на PHP/MySQL. Игроки выступают в роли тренеров/менеджеров клубов: управляют составом, бюджетом, зарплатами, проводят трансферы, аренды, обмены и драфты новых игроков через систему аукционов.

- **GitHub:** https://github.com/punisherpm/PM5Script (приватный)
- **Ветка:** `main`
- **Хостинг:** shared-хостинг
- **Часовой пояс:** Europe/Moscow

---

## 2. Технологический стек

| Компонент | Технология |
|---|---|
| Backend | PHP (процедурный, без фреймворка) |
| База данных | MySQL |
| Frontend | HTML/CSS/JS (без фреймворков) |
| Визуальный стиль | PM5 Dark (glassmorphism, Outfit + JetBrains Mono) |
| Внешние источники | Sofifa API + CDN (импорт/драфт игроков) |
| Иконки | Font Awesome 6.5.0 (CDN) |
| Шрифты | Google Fonts (Outfit, JetBrains Mono) |

---

## 3. Архитектура

### Общая структура

Проект — **процедурный PHP-монолит**:
- Каждый `.php` файл в корне — одновременно **route + controller + view** (HTML, CSS, JS, SQL и бизнес-логика в одном файле)
- Нет роутера — прямой доступ к файлам (`player.php?id=123`, `club.php?club_id=5`)
- GET-параметры для навигации, POST-формы для действий
- Переиспользуемые функции — в `includes/`
- Админка — в `admin/`
- Cron-скрипты — в корне (`cron_*.php`)

### Два способа работы с БД

| Файл | API | Где используется |
|---|---|---|
| `includes/db.php` | PDO (`$pdo`, prepared statements) | Новый код, часть админки |
| `includes/db_old.php` | Legacy `mysql_*` (`$db`) | Основная бизнес-логика, трансферы, cron |

**Важно:** значительная часть основной логики на `mysql_*`. Нельзя бездумно заменять — проект смешанный. Обе переменные (`$pdo` и `$db`) могут подключаться одновременно в одном файле.

### Совместимость с PHP 5.x

Хостинг использует PHP 5.x. **Запрещено** использовать синтаксис PHP 7+:
- `??` (null coalescing) — вместо `$x ?? $default` писать `isset($x) ? $x : $default`
- `??=` (null coalescing assignment)
- Типизация аргументов и возвращаемых значений (`function foo(): string`, `function foo(int $x)`)
- `...` (spread operator) в объявлениях функций
- `list()` с ключами, `[]=` деструктуризация
- Анонимные классы (`new class {}`)

Нарушение вызывает **500 Internal Server Error** без сообщения в браузере.

### Конфликт переменных

`db.php` и `db_old.php` используют разные переменные подключения. При одновременном подключении обоих файлов важно не перезаписать переменные.

---

## 4. Структура файлов

```
C:/pes-manager/
├── index.php                        # Login (vBulletin MD5 auth)
├── home.php                         # Главная клуба (хаб)
├── dashboard.php                    # Зарплаты, бюджет, слоты зарплат
├── player.php                       # Карточка игрока (инфо + действия)
├── club.php                         # Страница клуба (состав, бюджет)
├── leagues.php / league.php         # Список лиг / страница лиги
├── profile.php                      # Профиль менеджера
├── rules.php                        # Правила (публичная страница)
│
├── ── Трансферный рынок (аукционы) ──
├── transfer_market.php              # Хаб: все активные лоты, поиск, фильтры
├── transfer_list_player.php         # Выставить игрока на аукцион
├── transfer_bid.php                 # Сделать ставку на лот
├── lot.php                          # Страница лота (история ставок, таймер)
├── my_listings.php                  # Мои выставленные лоты
├── my_bids.php                      # Мои ставки
├── transfer_history.php             # История завершённых трансферов
├── edit_listing.php                 # Изменить шаг ставки (до первой ставки)
├── remove_listing.php               # Снять с продажи (до первой ставки)
├── reactivate_listing.php           # Реактивировать истёкший лот
├── withdraw_transfer.php            # Отозвать лот (до ставок)
├── relist_transfer.php              # Перевыставить непроданного игрока
│
├── ── Выкупы ──
├── initiate_buyout.php              # Инициировать выкуп игрока
├── process_buyout.php               # Защитная ставка (seller protection)
│
├── ── Аренды ──
├── loan_list_player.php             # Выставить игрока в аренду
├── loan_lot.php                     # Лот аренды
├── loan_bid.php                     # Ставка на аренду
├── loan_select_bid.php              # Арендодатель выбирает победителя
│
├── ── Обмены ──
├── exchange_create.php              # Предложить обмен
├── exchange_lot.php                 # Страница обмена
├── exchange_confirm.php             # Подтвердить обмен
├── exchange_reject.php              # Отклонить обмен
│
├── ── Драфт (Sofifa) ──
├── draft.php                        # UI драфта (поиск, конвертация, создание)
├── draft_create.php                 # JSON API: создание игрока + лота
├── converter.php                    # Sofifa->PES конвертер (UI + данные)
├── converter-core.js                # JS-логика конвертации статов (~70KB)
├── sofifa_import.php                # Импорт игрока из Sofifa API
├── sofifa_import_proxy.php          # Same-origin прокси для Sofifa (cURL)
├── sofifa_import_save.php           # Сохранение импортированного игрока
│
├── ── Зарплаты и бюджет ──
├── salary_changes.php               # Смена зарплат (3-5 слотов после ТО)
├── club_budget_history.php          # История бюджета клуба
├── update_budget.php                # Обновление бюджета (admin)
├── update_salary.php                # Обновление зарплаты (admin)
├── update_salaries.php              # Массовое обновление зарплат
├── upload_logo.php                  # Загрузка логотипа
│
├── ── Администрирование ──
├── admin_cancel_transfer.php        # Админ-отмена любой сделки + рефанд
│
├── ── Матч-центр ──
├── match_center.php                 # Хаб матч-центра (соревнования, расписание, результаты)
├── competition.php                  # Страница соревнования (таблица, расписание, статистика)
├── match.php                        # Страница матча (результат, события, составы, скриншоты)
├── match_submit.php                 # Оформление матча (4 шага: счёт → события → статистика → медиа)
├── match_notify.php                 # Уведомление о неявке (тех. результат)
│
├── ── Cron-задачи ──
├── cron_close_expired_lots.php      # Закрытие истёкших аукционов/выкупов
├── cron_close_expired_loan_lots.php # Закрытие истёкших арендных лотов
├── cron_finish_loans.php            # Возврат игроков из аренды
├── cron_match_deadlines.php         # Обработка дедлайнов туров (ТП, продвижение в плей-офф)
│
├── ── Утилиты ──
├── header.php / footer.php          # Шапка/подвал (legacy)
├── simple_html_dom.php              # Библиотека парсинга HTML (Sofifa)
├── logout.php                       # Выход
│
├── includes/                        # Библиотеки и хелперы
│   ├── auth.php                     # Авторизация, сессии, remember token
│   ├── db.php                       # PDO-подключение ($pdo)
│   ├── db_old.php                   # Legacy mysql_*-подключение ($db)
│   ├── helpers.php                  # Ошибки, позиции (GK, CB, SB, etc.)
│   ├── money_helpers.php            # Парсинг/форматирование/округление денег
│   ├── finance_helpers.php          # Налог 10% (pm5_net_after_tax)
│   ├── budget_helpers.php           # Логирование бюджета (pm5_log_budget)
│   ├── loan_helpers.php             # Финализация аренд, подсчёт окон
│   ├── check_transfer_window.php    # Guard: проверка активного ТО
│   ├── cron_observability.php       # Мониторинг cron-задач
│   ├── nav.php                      # Боковое меню (PM5 Dark, collapsible)
│   ├── club.php                     # Стаб (минимальный)
│   ├── match_helpers.php            # Ядро матч-центра (standings, schedule, brackets, TP)
│   └── upload_helpers.php           # Загрузка скриншотов матчей
│
├── admin/                           # Панель администратора
│   ├── _layout.php                  # Шаблон админки (dark theme)
│   ├── index.php                    # Главная админки
│   ├── users.php                    # Управление пользователями и ролями
│   ├── add_club.php                 # Создание клуба
│   ├── assign_manager.php           # Назначение тренера клубу
│   ├── assign_club_to_league.php    # Привязка клуба к лиге
│   ├── start_window.php             # Создание/закрытие трансферных окон
│   ├── edit_club_budgets.php        # Редактирование бюджетов клубов
│   ├── budget_history.php           # Просмотр истории бюджетов всех клубов
│   ├── import_csv.php               # Массовый импорт игроков из CSV
│   ├── upload_photo.php             # Загрузка фото игроков и логотипов
│   ├── seasons.php                  # Управление сезонами
│   ├── competitions.php             # Список соревнований
│   ├── competition_create.php       # Создание соревнования (4-шаговый визард)
│   ├── competition_edit.php         # Редактирование соревнования (участники, расписание)
│   ├── competition_templates.php    # Шаблоны турниров
│   └── match_edit.php               # Редактирование матча (модератор/админ)
│
├── css/
│   ├── dashboard.css                # Стили дашборда
│   ├── player-style.css             # Стили карточки игрока
│   └── match-center.css             # Стили матч-центра (все страницы модуля)
│
├── img/players/                     # Фото игроков ({id}.png, default.png)
├── uploads/logos/                   # Логотипы клубов ({id}.png)
│   └── normalized/                  # Нормализованные логотипы
├── uploads/screenshots/             # Скриншоты матчей ({match_id}/{файл}.jpg|png)
│
├── sql/                             # SQL-миграции
│   ├── loan_tables.sql
│   ├── cron_job_runs.sql
│   ├── salary_change_slots.sql
│   ├── match_center_tables.sql      # Все таблицы модуля матч-центра (12 таблиц)
│   ├── alter_match_edit_log.sql     # Лог изменений матчей
│   └── alter_*.sql                  # Альтеры таблиц
│
├── scripts/                         # Служебные скрипты
│   ├── release_gate_to.php          # Предрелизные проверки
│   ├── smoke_to_checks.php          # Smoke-тесты
│   ├── test_match_center.php        # Тесты модуля матч-центра
│   └── sofifa_link_backfill.php     # Миграция Sofifa ID
│
├── docs/
│   ├── TO_RELEASE_CHECKLIST.md      # Чеклист релиза
│   └── MATCH_CENTER.md              # Документация модуля матч-центра
│
└── pm5.md                           # Внутренняя техдокументация
```

---

## 5. База данных

### Основные таблицы

#### users
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| username | VARCHAR | Логин |
| password | VARCHAR | MD5-хеш (vBulletin: `md5(md5(pass) . salt)`) |
| salt | VARCHAR | Соль для хеша |
| role | ENUM | `user` / `moderator` / `admin` |
| club_id | INT FK | Привязка к клубу (NULL = нет клуба = "нет тренера") |
| remember_token | VARCHAR | Токен автовхода (30 дней) |

#### clubs
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR | Название клуба |
| league_id | INT FK | Лига |
| budget | BIGINT | Бюджет (абсолютные значения, напр. 7500000) |
| logo | VARCHAR | Путь к логотипу |
| manager_id | INT FK | Тренер (users.id) |

#### players
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR | Имя |
| age | INT | Возраст |
| nationality | VARCHAR | Национальность |
| position | VARCHAR | Позиции (CSV): GK, CB, SB, WB, DMF, CMF, AMF, WG/WF, SS, CF |
| club_id | INT FK | Клуб-владелец |
| salary | BIGINT | Зарплата (абсолютные значения) |
| id_sofifa | INT | Связь с Sofifa (NULL если создан вручную) |
| is_on_transfer | TINYINT | Флаг: игрок участвует в сделке |
| on_transfer | VARCHAR | Тип сделки: auction / draft / loan / exchange |
| needs_salary_update | TINYINT | Флаг: требуется назначить зарплату (после выкупа/защиты) |
| _stat columns_ | INT | Множество столбцов с игровыми характеристиками PES-формата |

#### leagues
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR | Название лиги |

#### transfer_windows
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR | Формат: `1.0`, `1.5`, `2.0`... (целые = большие, дробные = малые) |
| start_time | DATETIME | Начало |
| end_time | DATETIME | Конец |

### Трансферные таблицы

#### transfer_listings (аукционы, выкупы, драфты)
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| player_id | INT FK | |
| seller_id | INT FK | users.id продавца |
| start_price | BIGINT | Стартовая цена |
| current_bid | BIGINT | Текущая лучшая ставка |
| current_bidder_id | INT FK | users.id текущего лидера |
| bid_step | BIGINT | Минимальный шаг (1-5 млн, кратен 1 млн) |
| transfer_window_id | INT FK | Привязка к ТО |
| active | TINYINT | 1 = активен, 0 = закрыт |
| transfer_type | VARCHAR | NULL (аукцион) / `draft` / `draft_*` / `cancelled_admin` |
| is_buyout | TINYINT | 1 = выкуп |
| buyout_initiator_id | INT FK | Кто инициировал выкуп |
| expires_at | DATETIME | Когда закрывается |
| created_at | DATETIME | |

#### transfer_bids
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| listing_id | INT FK | |
| bidder_id | INT FK | users.id |
| bid_amount | BIGINT | Сумма ставки |
| bid_time | DATETIME | |
| is_protection | TINYINT | 1 = защитная ставка продавца |

#### transfer_loan_listings (лоты аренды)
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| player_id | INT FK | |
| lender_user_id, lender_club_id | INT FK | Арендодатель |
| start_price | BIGINT | Начальная компенсация |
| current_bid | BIGINT | Текущая лучшая ставка |
| current_bidder_user_id, current_bidder_club_id | INT FK | Лидер |
| selected_bid_id | INT FK | Выбранная ставка |
| status | ENUM | `active` / `completed` / `cancelled` / `expired` |
| expires_at | DATETIME | |
| loan_end_window_id | INT FK | Когда закончится аренда |

#### transfer_loan_bids
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| listing_id | INT FK | |
| bidder_user_id, bidder_club_id | INT FK | |
| bid_amount | BIGINT | Компенсация |
| bid_time | DATETIME | |

#### transfer_loans (активные аренды)
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| listing_id | INT FK | |
| player_id | INT FK | |
| lender_club_id | INT FK | Арендодатель |
| borrower_club_id | INT FK | Арендатор |
| compensation | BIGINT | |
| start_window_id | INT FK | |
| end_window_id | INT FK | Возврат в этом ТО |
| status | ENUM | `active` / `finished` |

#### transfer_exchanges (обмены)
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| club_from_id, club_to_id | INT FK | Стороны |
| players_from, players_to | VARCHAR | CSV id игроков |
| extra_payment | BIGINT | Доплата |
| payment_from_club_id | INT FK | Кто платит |
| status | ENUM | `pending` / `approved` / `expired` / `cancelled_admin` / `cancelled_buyout` |
| transfer_window_id | INT FK | |
| confirmed_at | DATETIME | |
| expires_at | DATETIME | |

### Исторические и служебные таблицы

| Таблица | Описание |
|---|---|
| salary_history | player_id, old_salary, new_salary, changed_by, changed_at |
| budget_history | club_id, old_budget, new_budget, changed_by, reason, reference_type, reference_id |
| salary_change_slots | Лимит смен зарплат за пост-ТО (UNIQUE player_id + window_id) |
| cron_job_runs | Мониторинг cron: job_name, status, processed/success/error_count |

### Таблицы матч-центра (sql/match_center_tables.sql)

#### seasons
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR(100) | Название сезона |
| is_active | TINYINT(1) | Активный сезон (0/1) |
| created_at | TIMESTAMP | |

#### competition_templates
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| name | VARCHAR(150) | Название шаблона |
| type | ENUM | `league` / `cup` / `group_cup` |
| settings | JSON | Настройки по умолчанию (CAST AS CHAR при SELECT) |
| created_at | TIMESTAMP | |

#### competitions
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| season_id | INT FK | Сезон |
| template_id | INT FK NULL | Шаблон (опционально) |
| name | VARCHAR(150) | Название |
| type | ENUM | `league` / `cup` / `group_cup` |
| status | ENUM | `draft` / `active` / `finished` |
| settings | JSON | Параметры турнира (CAST AS CHAR при SELECT!) |
| created_at | TIMESTAMP | |

**Важно:** колонка `settings` типа JSON. PHP 5.x PDO не поддерживает MySQL JSON type (type 245). Во всех SELECT необходимо использовать `CAST(settings AS CHAR) AS settings`.

#### competition_participants
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| competition_id | INT FK | |
| club_id | INT FK | |
| group_name | VARCHAR(10) NULL | Группа (для group_cup) |

#### competition_rounds
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| competition_id | INT FK | |
| round_number | INT | Номер тура |
| name | VARCHAR(100) NULL | Название (финал, полуфинал и т.д.) |
| stage | VARCHAR(50) | Этап: `league` / `group` / `playoff` |
| deadline | DATETIME NULL | Дедлайн тура |
| status | ENUM | `pending` / `active` / `completed` |

#### competition_standings
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| competition_id | INT FK | |
| club_id | INT FK | |
| group_name | VARCHAR(10) NULL | Группа |
| played, won, drawn, lost | INT | Статистика матчей |
| goals_for, goals_against, goal_diff | INT | Голы |
| points | INT | Очки |

#### matches
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| competition_id | INT FK | |
| round_id | INT FK | |
| home_club_id, away_club_id | INT FK | Команды |
| home_score, away_score | INT NULL | Счёт |
| status | ENUM | `scheduled` / `played` / `technical` / `cancelled` |
| is_technical | TINYINT(1) | Техническая победа |
| technical_winner_id | INT FK NULL | Победитель ТП |
| played_at | DATETIME NULL | Дата игры |
| submitted_by | INT FK NULL | Кто оформил |
| submitted_at | DATETIME NULL | |

#### match_screenshots
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| file_path | VARCHAR(255) | Путь к файлу |
| uploaded_by | INT FK | |
| uploaded_at | TIMESTAMP | |

#### match_stats
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| club_id | INT FK | |
| possession, shots, shots_on_target, corners, fouls | INT | Статистика |

#### match_events
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| player_id | INT FK | |
| club_id | INT FK | |
| event_type | ENUM | `goal` / `assist` / `yellow` / `red` / `own_goal` |
| minute | INT NULL | Минута |

#### match_lineups
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| club_id | INT FK | |
| player_id | INT FK | |
| is_starter | TINYINT(1) | В основе / на замене |

#### technical_result_notifications
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| reported_by | INT FK | Кто сообщил о неявке |
| reported_club_id | INT FK | За какой клуб |
| status | ENUM | `pending` / `approved` / `rejected` |
| created_at | TIMESTAMP | |

#### match_edit_log (sql/alter_match_edit_log.sql)
| Поле | Тип | Описание |
|---|---|---|
| id | INT PK | |
| match_id | INT FK | |
| edited_by | INT FK | |
| field_name | VARCHAR(100) | Что изменено |
| old_value, new_value | TEXT NULL | Старое/новое значение |
| created_at | TIMESTAMP | |

---

## 6. Авторизация и безопасность

### Авторизация (includes/auth.php)

1. Логин/пароль на `index.php`
2. Хеш: `md5(md5(password) . salt)` (vBulletin-формат, **не bcrypt**)
3. Сессия: `$_SESSION['user'] = { id, username, role, club_id }`
4. "Запомнить меня": random token -> `users.remember_token` + cookie 30 дней
5. `is_logged_in()` проверяет сессию, затем cookie
6. Роли: `user`, `moderator`, `admin`

### Контроль доступа

- Все страницы: `if (!is_logged_in()) redirect('index.php')`
- Админка: `if (role !== 'admin') die()`
- Клубные операции: проверка `$_SESSION['user']['club_id']` vs. владелец игрока

### Защита данных

| Мера | Реализация |
|---|---|
| SQL-инъекции | `mysql_real_escape_string()` (legacy) + PDO prepared (новый код) |
| XSS | `htmlspecialchars(ENT_QUOTES, UTF-8)` |
| ID | `intval()` для всех ID из GET/POST |
| CSRF | **Не реализован** |
| Пароли | MD5 (legacy) |

---

## 7. Денежная система

### Формат хранения

- Все суммы — **абсолютные значения** в базе (7 500 000, не 7.5)
- В UI отображаются как миллионы (7.5 млн)

### Ключевые функции (includes/money_helpers.php)

| Функция | Что делает |
|---|---|
| `pm5_round_to_half_million($amount)` | Округление до 0.5 млн (`round($amount / 500000) * 500000`) |
| `pm5_round_salary($amount)` | Округление до 0.1 млн, min 0.5 млн |
| `pm5_parse_million_input($value)` | Парсинг ввода (7.5 -> 7 500 000), округление до 0.5 млн |
| `pm5_parse_million_input_precise($value)` | Без округления |
| `pm5_format_millions($amount)` | Форматирование в "X млн" |

### Налог (includes/finance_helpers.php)

- **10% со всех входящих платежей клуба**
- `pm5_net_after_tax($gross)` = `floor(gross * 0.9)`
- `pm5_tax_amount($gross)` = `floor(gross * 0.1)`
- Примеры: продажа 100 млн -> в бюджет 90 млн; аренда 5 млн -> 4.5 млн

### Система резервирования бюджета

При любой ставке деньги **немедленно списываются** из бюджета (резервируются):
1. Ставка -> `clubs.budget -= bid_amount`
2. Перебили -> резерв возвращается предыдущему лидеру
3. Победа -> деньги уже списаны, продавцу начисляется `net_after_tax`
4. Лот закрыт без ставок -> ничего не происходит

### Логирование бюджета (includes/budget_helpers.php)

Все изменения бюджета логируются в `budget_history`:
- `pm5_log_budget($pdo, $club_id, $old_budget, $new_budget, $user_id, $reason, $ref_type, $ref_id)`
- `reference_type`: `'transfer'`, `'buyout'`, `'loan'`, `'exchange'`, `'draft'`, `'salary'`, `'admin'`

### Зарплаты

| Параметр | Значение |
|---|---|
| Минимум | 0.5 млн |
| Шаг | 0.1 млн (100K) |
| Слоты за пост-ТО | 5 (большое окно: `1.0`, `2.0`...) / 3 (малое: `1.5`, `2.5`...) |
| Окно смены зарплат | 3 дня после закрытия ТО |
| Уникальность | 1 смена на игрока за ТО (UNIQUE constraint) |

---

## 8. Игровые правила и лимиты

### Лимиты за одно трансферное окно (ТО)

| Тип сделки | Лимит на клуб |
|---|---|
| Покупки (аукцион + выкупы, суммарно) | 7 |
| Драфты | Без ограничений (не считаются в покупки) |
| Аренда — взять | 2 |
| Аренда — отдать | 2 |
| Обмены (в любую сторону) | 2 |
| Выкуп из одного клуба (защита) | Макс. 3 игрока от всех покупателей |

### 8.1. Аукцион (обычный трансфер)

**Файлы:** `transfer_list_player.php`, `transfer_bid.php`, `lot.php`, `cron_close_expired_lots.php`

**Процесс:**
1. Продавец выставляет игрока: стартовая цена + шаг ставки (1-5 млн, кратен 1 млн)
2. Покупатели делают ставки >= текущая + шаг (верхний предел не ограничен)
3. Ставки кратны 0.5 млн
4. При ставке бюджет резервируется немедленно
5. Таймер: 24 часа (обновляется при каждой ставке)
6. По истечении cron закрывает лот, победитель получает игрока, зарплата обнуляется

**Валидация ставки:**
- `bid_amount >= current_bid + bid_step` (или `>= start_price` если первая)
- `bid_amount` кратна 0.5 млн
- Достаточно бюджета
- Лимит покупок за ТО не превышен (7)
- Игрок не свой

### 8.2. Выкуп (Buyout)

**Файлы:** `initiate_buyout.php`, `process_buyout.php`, `transfer_bid.php`

**Механизм:**
1. Доступен только **в первые 48 часов** с начала ТО
2. Базовая цена = `зарплата * 15` (округлено до 0.5 млн)
3. Инициатор (покупатель) создаёт лот с первой ставкой = buyout_price
4. Деньги списываются у покупателя, продавцу сразу начисляется `net_after_tax`
5. Продавец может поставить защитную ставку (protection)
6. Другие клубы тоже могут перебить

**Защита (Protection):**
- Продавец ставит `is_protection = 1`
- Стоимость защиты для продавца = `bid_amount - (salary * 13)` (а не полная сумма)
- Если продавец побеждает -> игрок остаётся, зарплата = 0, `needs_salary_update = 1`
- Если покупатель побеждает -> стандартный трансфер

**Ограничения выкупа:**
- Нельзя выкупить своего игрока
- Нельзя выкупить игрока, уже на аукционе/выкупе
- Макс. 3 выкупа из одного клуба за ТО (защита от массовых выкупов)
- **Нельзя выкупить игрока из клуба без тренера** (нет записи в `users` с `club_id` этого клуба)

**Автоматические отмены при выкупе:**
- Pending-обмены с участием игрока -> `cancelled_buyout`
- Активные арендные лоты -> отмена + рефанд всех ставок
- Активные аренды -> `finished`

### 8.3. Драфт (Sofifa)

**Файлы:** `draft.php`, `draft_create.php`, `converter.php`, `converter-core.js`, `sofifa_import_proxy.php`, `sofifa_import_save.php`

**Пайплайн:**
1. Пользователь ищет игрока на `draft.php`
2. JS через `sofifa_import_proxy.php` загружает HTML с Sofifa (cURL, обход CORS)
3. `converter-core.js` конвертирует статы Sofifa -> PES-формат
4. POST JSON -> `draft_create.php`:
   - Проверка дубликатов (по `id_sofifa` + fuzzy-матчинг имя/возраст)
   - Создание `players` (в клубе инициатора)
   - Создание `transfer_listings` (type = `draft`)
   - Стартовая ставка = 50% цены Sofifa (округление до 0.5 млн)
   - Резервирование стартовой ставки из бюджета
5. Далее — обычный аукцион

**Sofifa API:**
- REST: `https://api.sofifa.net/player/{id}` (API key: `YOUR_SOFIFA_API_KEY`)
- Image CDN: `https://cdn.sofifa.net/players/{a}/{b}/26_120.png`
- Прокси через `draft.php?img=1&url=...` для обхода CSP

### 8.4. Аренда

**Файлы:** `loan_list_player.php`, `loan_lot.php`, `loan_bid.php`, `loan_select_bid.php`, `includes/loan_helpers.php`

| Параметр | Значение |
|---|---|
| Срок | Ровно 2 ТО |
| Лимит | 2 взять + 2 отдать за ТО |
| Компенсация | 0-5 млн (опциональная) |
| Ставка | Кратна 0.5 млн |
| Выбор победителя | Арендодатель выбирает вручную |

**Ограничения для исходящей аренды:**
- Возраст 22+ -> зарплата <= 5 млн
- Возраст <= 21 -> зарплата <= 3 млн
- Нельзя отдать в аренду арендованного игрока

**Процесс:**
1. Арендодатель выставляет лот
2. Претенденты делают ставки (компенсация), бюджет резервируется
3. Арендодатель выбирает победителя
4. `pm5_finalize_loan_listing()`: рефанд проигравшим, оплата арендодателю, перевод игрока, создание `transfer_loans`
5. По окончании `end_window_id`: `cron_finish_loans.php` возвращает игрока

**Особенности аренды:**
- При выкупе арендованного игрока: `effective_owner = lender_club` (деньги идут арендодателю)
- Окончание: `pm5_get_window_id_after_steps($current_window_id, 2)`

### 8.5. Обмены

**Файлы:** `exchange_create.php`, `exchange_lot.php`, `exchange_confirm.php`, `exchange_reject.php`

| Параметр | Значение |
|---|---|
| Форматы | 1x1, 2x1, 1x2, 2x2 |
| Лимит | 2 обмена за ТО на клуб |
| Макс. разница зарплат | 2 млн (1x1), 4 млн (2x1/1x2), 5 млн (2x2) |
| Доплата | 0-15 млн, кратно 0.5 млн |
| Налог | 10% на доплату (получатель) |
| Срок предложения | 24 часа |

**Ограничения на игроков:**
- Принадлежит клубу
- Не на активном аукционе/арендном лоте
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

### Именование

Формат: `1.0`, `1.5`, `2.0`, `2.5`...
- Целые (`1.0`, `2.0`) = большие окна (5 слотов зарплат)
- Дробные (`1.5`, `2.5`) = малые окна (3 слота зарплат)

### Влияние на систему

- Без активного ТО -> все трансферные операции заблокированы
- Выкупы доступны только первые 48 часов ТО
- Лимиты привязаны к `transfer_window_id`
- Аренды привязаны к номеру окна (`end_window_id`)

### Управление

`admin/start_window.php`: создание (имя, start/end) и ручное закрытие (`end_time = NOW()`)

---

## 10. Cron-задачи

Все мониторятся через `includes/cron_observability.php` -> таблица `cron_job_runs`.
Рекомендуемый интервал: каждые 5 минут.

### cron_close_expired_lots.php
- **Триггер:** `listing.expires_at <= NOW() AND active = 1`
- **Действия:**
  - Нет ставок -> `active = 0`
  - Победитель = продавец (защита) -> зарплата = 0, `needs_salary_update = 1`, игрок остаётся
  - Обычный победитель -> `player.club_id = winner_club_id`, зарплата = 0

### cron_close_expired_loan_lots.php
- **Триггер:** `loan_listing.expires_at <= NOW() AND status = 'active'`
- **Действия:**
  - Есть ставки -> `pm5_finalize_loan_listing()`
  - Нет ставок -> `status = 'expired'`

### cron_finish_loans.php
- **Триггер:** `loan.end_window_id <= current_window_id AND status = 'active'`
- **Действия:** `player.club_id = lender_club_id`, `loan.status = 'finished'`

### cron_match_deadlines.php
- **Триггер:** `competition_rounds.deadline <= NOW() AND status = 'active'`
- **Рекомендуемый интервал:** каждые 30 минут
- **Действия:**
  - Несыгранные матчи тура → технический результат (0:3, обоим если оба не сыграли)
  - Тур помечается как `completed`
  - Кубок: автоматическое продвижение победителей (`pm5_advance_cup_round`)
  - Групповой этап: при завершении всех групповых туров → `pm5_advance_from_groups` (создаёт плей-офф)

---

## 11. Визуальный стиль (PM5 Dark Theme)

### Цветовая палитра
```css
--bg0: #070A0F          /* Самый тёмный фон */
--bg1: #0B1220          /* Фон секций */
--card: rgba(14,22,37,0.78)  /* Карточки (полупрозрачные) */
--stroke: #1F2A40       /* Границы */
--text: #EAF1FF         /* Основной текст */
--muted: #8FA3C7        /* Вторичный текст */
--accent: #B6FF3B       /* Акцент (lime) */
--danger: #FF4D6D       /* Ошибки, danger */
```

### Типографика
- Display: **Outfit** (Google Fonts)
- Monospace: **JetBrains Mono** (числа, статы)
- Fallback: Segoe UI, system-ui

### Эффекты
- Glassmorphism: `backdrop-filter: blur()`
- Градиенты: radial + linear
- Тени: `0 8px 32px rgba(0,0,0,0.4)`
- Border-radius: 24px (xl), 18px (lg), 12px (md), 8px (sm)

### Навигация (includes/nav.php)
- Коллапсируемый сайдбар (248px, z-index 9999)
- Font Awesome иконки
- Динамическое меню по роли (admin получает дополнительные пункты)

### Статус стилизации
PM5 Dark применён к основным страницам: index, home, dashboard, transfer_market, lot, league, draft, rules, player, admin. Некоторые утилитарные страницы остаются в старом стиле.

---

## 12. Вспомогательные функции

### includes/helpers.php
- `pm5_error_page($title, $message)` — страница ошибки в PM5 Dark стиле
- Маппинг позиций: `GK`, `CB` (от CWP), `SB` (от RSB/LSB), `WB`, `DMF`, `CMF`, `AMF`, `WG/WF`, `SS`, `CF`

### includes/check_transfer_window.php
- `pm5_require_active_transfer_window()` — guard-функция, блокирует страницу если нет активного ТО

### includes/loan_helpers.php
- `pm5_get_active_window($db)` — текущее активное ТО
- `pm5_get_window_id_after_steps($current_id, $steps)` — рассчёт `end_window_id`
- `pm5_finalize_loan_listing($db, $listing_id, $selected_bid_id)` — финализация аренды

### includes/cron_observability.php
- `pm5_cron_observe_start($db, $job_name)` — запись начала cron
- `pm5_cron_observe_finish($db, $run_id, $status, $counts, $message)` — запись результата

---

## 13. Внешние интеграции

| Сервис | URL | Использование |
|---|---|---|
| Sofifa API | `https://api.sofifa.net/player/{id}` | Импорт данных игроков |
| Sofifa CDN | `https://cdn.sofifa.net/players/...` | Фото игроков |
| Google Fonts | `fonts.googleapis.com` | Outfit, JetBrains Mono |
| Font Awesome | `cdnjs.cloudflare.com` | Иконки |

Нет платёжных систем, email-рассылок, аналитики или других внешних API.

---

## 14. Константы и ключевые числа

| Константа | Значение | Где используется |
|---|---|---|
| Налог | 10% (множитель 0.9) | `finance_helpers.php` |
| Мин. зарплата | 500 000 (0.5 млн) | `money_helpers.php` |
| Шаг зарплаты | 100 000 (0.1 млн) | `money_helpers.php` |
| Округление ставок | 500 000 (0.5 млн) | `money_helpers.php` |
| Шаг ставки (продавец) | 1-5 млн, кратен 1 млн | `transfer_list_player.php` |
| Цена выкупа | зарплата * 15 | `initiate_buyout.php` |
| Окно выкупа | 48 часов от начала ТО | `initiate_buyout.php` |
| Таймер аукциона | 24 часа (обновляется) | `transfer_list_player.php` |
| Срок аренды | 2 ТО | `loan_helpers.php` |
| Лимит покупок | 7 за ТО | `transfer_bid.php` |
| Лимит аренд | 2+2 за ТО | `loan_helpers.php` |
| Лимит обменов | 2 за ТО | `exchange_create.php` |
| Лимит выкупов из клуба | 3 за ТО | `initiate_buyout.php` |
| Слоты зарплат | 5 (большое ТО) / 3 (малое) | `salary_changes.php` |
| Remember token | 30 дней | `auth.php` |
| Драфт: стартовая цена | 50% от Sofifa value | `draft_create.php` |
| Защита выкупа: стоимость | `bid - salary*13` | `transfer_bid.php` |

---

## 15. Важные особенности и "подводные камни"

1. **Legacy PHP** — процедурный код без фреймворка. Не модернизировать куски в изоляции.
2. **Два DB API** — `mysql_*` и PDO сосуществуют. Каждый файл использует один из них (или оба).
3. **Денежная логика критична** — любые изменения в трансферах, ставках, бюджете требуют тщательной проверки резервирования и рефандов.
4. **Нет CSRF** — legacy-система, формы не защищены токенами.
5. **Зарплата обнуляется** — после трансфера/выкупа зарплата = 0, флаг `needs_salary_update`.
6. **Аренда = лендер — владелец для выкупа** — если игрок в аренде, при выкупе `effective_owner = lender_club`.
7. **SQL прямо в страницах** — при изменении схемы нужно проверять все файлы, где таблица упоминается.
8. **Доступ shared-хостинг** — ограничения PHP-версии и настроек сервера.
9. **Клуб без тренера** — если в `users` нет записи с `club_id` клуба, клуб считается "без тренера". Из такого клуба нельзя выкупить игроков.

---

## 16. API-эндпоинты

| Эндпоинт | Метод | Формат | Описание |
|---|---|---|---|
| `draft_create.php` | POST | JSON -> JSON | Создание игрока + драфт-лота |
| `sofifa_import_proxy.php` | GET | `?url=` -> HTML/IMG | Same-origin прокси для Sofifa |
| `update_salary.php` | POST | Form | Обновление зарплаты (admin) |
| `update_budget.php` | POST | Form | Обновление бюджета (admin) |

Всё остальное — стандартные HTML form POST с редиректами (`header('Location: ...')`).
