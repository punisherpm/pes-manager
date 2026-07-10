# PM5Script — Online Football League Management Platform

**Live: [pm5online.ru](https://pm5online.ru/)** — a management platform for a competitive online football (PES) league, in production with active users.

## Features

- **Transfer market** — auctions with bid-based fund reservation, 10% transaction tax, per-window deal limits, buyouts, player drafts from Sofifa, loans, and swaps with cash adjustments
- **Match center** — tournaments in 5 formats (leagues, cups with two-leg finals, super cups, group stages with knockout and play-in rounds), automatic schedule generation, round deadlines, technical results, trophies
- **Game subsystems** — club/coach/league ratings, suspensions (cards, injuries), payroll bonuses, a player upgrade center, national teams with roster export to a PES option file
- **Press** — articles with a WYSIWYG editor, media uploads, comments, HTML sanitization (HTMLPurifier)
- **Admin panel** — management of users, clubs, budgets, transfer windows, seasons, and a disputed-match moderation queue

## Stack

- **PHP 5.3** — procedural, no framework; the entire codebase is kept PHP 5.3.29 compatible (a hard constraint of the production server), "page = route + controller + view" architecture
- **MySQL** — mixed database access: PDO (prepared statements) in newer code alongside legacy `mysql_*` in the core business logic; schema changes shipped as SQL migrations
- **JavaScript (vanilla)** — no frontend frameworks; includes a custom Sofifa→PES stats conversion engine (`converter-core.js`)
- **HTML/CSS** — custom "PM5 Dark" design system: glassmorphism, gradients, Outfit + JetBrains Mono typography
- **TinyMCE 6** — WYSIWYG editor for the press module
- **HTMLPurifier** (vendored) — sanitization of user-generated HTML
- **simple_html_dom** — server-side HTML parsing for Sofifa player imports (via cURL proxy)
- **Cron jobs** (PHP CLI) — auction closing, loan finalization, round deadlines, bonus payouts, with run monitoring in the database
- **GitHub Actions** — push-to-deploy onto shared hosting over SSH

## Author

Nikita Tkachenko — [github.com/punisherpm](https://github.com/punisherpm) · Telegram [@punisherpm](https://t.me/punisherpm)
