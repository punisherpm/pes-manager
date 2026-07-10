# PM5Script — Online Football League Management Platform

**Live: [pm5online.ru](https://pm5online.ru/)** — a management platform for a competitive online football (PES) league, in production with active users.

## Features

- **Transfer market** — auctions with bid-based fund reservation, 10% transaction tax, per-window deal limits, buyouts, player drafts from Sofifa, loans, and swaps with cash adjustments
- **Match center** — tournaments in 5 formats (leagues, cups with two-leg finals, super cups, group stages with knockout and play-in rounds), automatic schedule generation, round deadlines, technical results, trophies
- **Game subsystems** — club/coach/league ratings, suspensions (cards, injuries), payroll bonuses, a player upgrade center, national teams with roster export to a PES option file
- **Press** — articles with a WYSIWYG editor, media uploads, comments, HTML sanitization (HTMLPurifier)
- **Admin panel** — management of users, clubs, budgets, transfer windows, seasons, and a disputed-match moderation queue

## Stack and Constraints

- PHP (procedural, no framework), MySQL, vanilla JS
- **The entire codebase is PHP 5.3.29 compatible** — a hard constraint of the production server (hence `mysql_*` alongside PDO and no short array syntax)
- "Page = route + controller + view" architecture — a legacy style, maintained deliberately

## Author

Nikita Tkachenko — [github.com/punisherpm](https://github.com/punisherpm) · Telegram [@punisherpm](https://t.me/punisherpm)
