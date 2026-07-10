<?php
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Регламент ТО</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root {
  --bg-page: #05060a;
  --bg-glass-strong: rgba(16, 19, 32, 0.78);
  --border-subtle: rgba(255, 255, 255, 0.06);
  --border-glow: rgba(181, 255, 59, 0.25);
  --text-main: #f5f7ff;
  --text-muted: #8b90a0;
  --accent: #b5ff3b;
  --accent-soft: rgba(181, 255, 59, 0.18);
  --accent-glow: rgba(181, 255, 59, 0.08);
  --danger: #ff5c5c;
  --shadow-card: 0 8px 32px rgba(0, 0, 0, 0.4);
  --radius-lg: 18px;
  --radius-md: 12px;
  --radius-pill: 999px;
  --ease-out: cubic-bezier(0.22, 1, 0.36, 1);
  --font-display: 'Outfit', system-ui, sans-serif;
  --font-mono: 'JetBrains Mono', monospace;
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; }
body {
  font-family: var(--font-display);
  background: var(--bg-page);
  color: var(--text-main);
  overflow-x: hidden;
  -webkit-font-smoothing: antialiased;
}

.ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
.ambient::before {
  content: ''; position: absolute; top: -30vh; left: -20vw;
  width: 80vw; height: 80vh;
  background: radial-gradient(ellipse, rgba(181,255,59,0.04) 0%, transparent 70%);
  animation: drift 18s ease-in-out infinite alternate;
}
.ambient::after {
  content: ''; position: absolute; bottom: -20vh; right: -15vw;
  width: 60vw; height: 60vh;
  background: radial-gradient(ellipse, rgba(16,19,32,0.7) 0%, transparent 70%);
  animation: drift 22s ease-in-out infinite alternate-reverse;
}
@keyframes drift {
  0% { transform: translate(0,0) scale(1); }
  100% { transform: translate(60px,40px) scale(1.08); }
}
.grain {
  position: fixed; inset: 0; z-index: 1; pointer-events: none; opacity: 0.025;
  background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
  background-size: 128px;
}

.page { position: relative; z-index: 2; min-height: 100vh; }

/* Topbar */
.topbar {
  position: sticky; top: 0; z-index: 100;
  display: flex; align-items: center; justify-content: space-between;
  padding: 0 40px; height: 60px;
  backdrop-filter: blur(30px) saturate(1.4);
  -webkit-backdrop-filter: blur(30px) saturate(1.4);
  background: rgba(5,6,10,0.7);
  border-bottom: 1px solid var(--border-subtle);
}
.logo {
  display: flex; align-items: center; gap: 10px;
  font-weight: 700; font-size: 15px;
  letter-spacing: 0.08em; text-transform: uppercase;
  color: var(--text-muted); text-decoration: none;
  transition: color 0.3s var(--ease-out);
}
.logo:hover { color: var(--text-main); }
.logo-mark {
  width: 28px; height: 28px; border-radius: 8px;
  background: linear-gradient(135deg, var(--accent), #78c81f);
  display: grid; place-items: center;
  font-size: 11px; font-weight: 800; color: #05060a; letter-spacing: -0.02em;
  box-shadow: 0 0 20px rgba(181,255,59,0.15);
}
.topbar-tag {
  font-family: var(--font-mono); font-size: 10px; font-weight: 500;
  color: var(--accent); padding: 3px 8px;
  border-radius: var(--radius-pill);
  border: 1px solid rgba(181,255,59,0.2);
  background: rgba(181,255,59,0.06);
  letter-spacing: 0.04em;
}

/* Main */
.wrap { max-width: 980px; margin: 0 auto; padding: 28px 24px 60px; }

.back-link {
  display: inline-flex; align-items: center; gap: 6px;
  font-size: 11px; color: var(--text-muted);
  letter-spacing: 0.06em; text-transform: uppercase;
  text-decoration: none; margin-bottom: 18px;
  transition: color 0.2s var(--ease-out);
}
.back-link:hover { color: var(--accent); }

/* Page header */
.page-head { margin-bottom: 22px; }
.page-head .eyebrow {
  font-size: 9px; font-weight: 700; letter-spacing: 0.14em; text-transform: uppercase;
  color: var(--accent); opacity: 0.85; margin-bottom: 6px;
}
.page-head h1 {
  font-size: 26px; font-weight: 700; letter-spacing: -0.02em; line-height: 1.15;
}
.page-head .sub {
  font-size: 12px; color: var(--text-muted); margin-top: 6px; line-height: 1.5;
}

/* Grid */
.grid {
  display: grid; grid-template-columns: 1fr 1fr; gap: 14px;
}
.grid .full { grid-column: 1 / -1; }
@media (max-width: 760px) { .grid { grid-template-columns: 1fr; } }

/* Card */
.card {
  --card-accent: var(--accent);
  background: var(--bg-glass-strong);
  border: 1px solid var(--border-subtle);
  border-left: 2px solid var(--card-accent);
  border-radius: var(--radius-lg);
  backdrop-filter: blur(20px);
  -webkit-backdrop-filter: blur(20px);
  box-shadow: var(--shadow-card);
  padding: 14px 18px;
  display: flex; flex-direction: column;
}
.card.accent-blue { --card-accent: #7cb6ff; }
.card.accent-orange { --card-accent: #ffb347; }
.card.accent-danger { --card-accent: var(--danger); }

.card-head {
  display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap;
  padding-bottom: 10px; margin-bottom: 12px;
  border-bottom: 1px solid rgba(255,255,255,0.05);
}
.card-label {
  font-size: 9px; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase;
  color: var(--card-accent); opacity: 0.85;
}
.card-title {
  font-size: 16px; font-weight: 700; color: var(--text-main);
  letter-spacing: 0.01em;
}
.card-meta {
  margin-left: auto; font-size: 11px; color: var(--text-muted);
  font-family: var(--font-mono); letter-spacing: 0.02em;
}

/* Rows */
.rows { display: flex; flex-direction: column; gap: 7px; }
.row {
  display: flex; align-items: baseline; justify-content: space-between;
  gap: 14px; font-size: 12.5px; line-height: 1.45;
}
.row-label { color: var(--text-muted); }
.row-val {
  color: var(--text-main); font-family: var(--font-mono);
  font-size: 11.5px; letter-spacing: 0.02em; text-align: right; white-space: nowrap;
}
.row-val.is-em { color: var(--card-accent); font-weight: 600; }
.row-val.is-muted { color: var(--text-muted); opacity: 0.8; }
.row.is-stack { flex-direction: column; align-items: flex-start; gap: 2px; }
.row.is-stack .row-val { text-align: left; white-space: normal; }

/* Simple list (для пунктов без значения справа) */
.list { display: flex; flex-direction: column; gap: 6px; margin: 0; padding: 0; list-style: none; }
.list li {
  font-size: 12.5px; line-height: 1.5; color: var(--text-main);
  padding-left: 12px; position: relative;
}
.list li::before {
  content: ''; position: absolute; left: 0; top: 0.6em;
  width: 4px; height: 4px; border-radius: 50%; background: var(--card-accent); opacity: 0.6;
}
.list li b, .list li strong { color: var(--card-accent); font-weight: 600; }

/* Inline note */
.note {
  margin-top: 12px;
  padding: 10px 12px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(181,255,59,0.18);
  background: rgba(181,255,59,0.04);
  font-size: 11.5px; line-height: 1.55; color: rgba(245,247,255,0.85);
}
.note.is-warn {
  border-color: rgba(255,92,92,0.22);
  background: rgba(255,92,92,0.04);
}
.note b, .note strong { color: var(--card-accent); font-weight: 600; }
.note.is-warn b, .note.is-warn strong { color: var(--danger); }
.note i { margin-right: 6px; opacity: 0.85; }

/* Footer note */
.footer-note {
  margin-top: 18px; padding: 10px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--border-subtle);
  background: rgba(0,0,0,0.2);
  font-size: 11.5px; line-height: 1.5; color: var(--text-muted);
  text-align: center;
}

@media (max-width: 820px) {
  .topbar { padding: 0 16px; height: 52px; }
  .wrap { padding: 20px 14px 40px; }
}
</style>
</head>

<body>
<?php require_once 'includes/topheader.php'; ?>
<div class="ambient"></div>
<div class="grain"></div>

<div class="page">

  <main class="wrap">
    <a class="back-link" href="home.php"><i class="fa-solid fa-arrow-left"></i> в центр управления</a>

    <div class="page-head">
      <div class="eyebrow">регламент</div>
      <h1>Трансферное окно</h1>
      <div class="sub">Сроки, лимиты и правила всех типов сделок.</div>
    </div>

    <div class="grid">

      <!-- Фазы -->
      <section class="card full accent-blue">
        <div class="card-head">
          <span class="card-label">фазы</span>
          <span class="card-meta">4 фазы</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Драфты и выкупы</span><span class="row-val is-em">первые 48 часов</span></div>
          <div class="row"><span class="row-label">Аренды и обмены</span><span class="row-val is-em">с 48 ч до 23:59 последнего дня</span></div>
          <div class="row"><span class="row-label">Аукционы — создание лотов</span><span class="row-val is-em">до 15:00 последнего дня</span></div>
          <div class="row"><span class="row-label">Аукционы — активные торги</span><span class="row-val is-em">до окончания ТО + 10 мин/ставка</span></div>
        </div>
        <div class="note">
          <i class="fa-solid fa-stopwatch"></i>
          <strong>10-минутный режим:</strong> после окончания ТО каждая новая ставка продлевает аукцион на 10 мин. Лот закрывается, когда 10 минут без ставок.
        </div>
      </section>

      <!-- Лимиты -->
      <section class="card full">
        <div class="card-head">
          <span class="card-label">лимиты</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Покупки (аукцион + выкупы)</span><span class="row-val is-em">7</span></div>
          <div class="row"><span class="row-label">Драфты</span><span class="row-val is-muted">без ограничений</span></div>
          <div class="row"><span class="row-label">Аренда — взять</span><span class="row-val is-em">2</span></div>
          <div class="row"><span class="row-label">Аренда — отдать</span><span class="row-val is-em">2</span></div>
          <div class="row"><span class="row-label">Обмены</span><span class="row-val is-em">2</span></div>
          <div class="row"><span class="row-label">Выкупов из одного клуба (защита)</span><span class="row-val is-em">3</span></div>
        </div>
        <div class="note">
          <i class="fa-solid fa-shield-halved"></i>
          <strong>Защита от выкупов:</strong> у одного клуба за ТО могут выкупить не более 3 игроков (суммарно от всех покупателей). Драфты и защитные ставки в лимит 7 покупок не входят.
        </div>
      </section>

      <!-- Общие условия -->
      <section class="card">
        <div class="card-head">
          <span class="card-label">общее</span>
        </div>
        <ul class="list">
          <li>Операции доступны только при <strong>активном ТО</strong>.</li>
          <li>Все ставки кратны <strong>0.5 млн</strong>.</li>
          <li>Шаг ставки: <strong>1–5 млн</strong>, кратен 1 млн (назначает продавец).</li>
          <li>Размер ставки сверху <strong>не ограничен</strong> (в пределах бюджета).</li>
          <li>Деньги при ставке <strong>резервируются</strong> и возвращаются при перебитии.</li>
          <li>Нельзя продать игрока в то же ТО, в которое он был приобретён.</li>
        </ul>
      </section>

      <!-- Налоги -->
      <section class="card accent-orange">
        <div class="card-head">
          <span class="card-label">финансы</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Налог с входящих платежей</span><span class="row-val is-em">10 %</span></div>
          <div class="row"><span class="row-label">Продажа за 100 млн</span><span class="row-val">→ 90 млн в бюджет</span></div>
          <div class="row"><span class="row-label">Аренда за 5 млн</span><span class="row-val">→ 4.5 млн в бюджет</span></div>
          <div class="row"><span class="row-label">Макс. доход от выкупа</span><span class="row-val">сумма выкупа − 10 %</span></div>
          <div class="row"><span class="row-label">Ставки в минус</span><span class="row-val is-em">запрещены</span></div>
        </div>
      </section>

      <!-- Аукцион -->
      <section class="card">
        <div class="card-head">
          <span class="card-label">аукцион</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Дедлайн создания лотов</span><span class="row-val is-em">15:00 последнего дня</span></div>
          <div class="row"><span class="row-label">Стартовая цена</span><span class="row-val">от 1 млн до суммы выкупа</span></div>
          <div class="row"><span class="row-label">Шаг ставки</span><span class="row-val">1–5 млн (кратно 1 млн)</span></div>
          <div class="row"><span class="row-label">Таймер ставки</span><span class="row-val">24 часа</span></div>
        </div>
        <div class="note">
          <i class="fa-solid fa-stopwatch"></i>
          <strong>После окончания ТО:</strong> все новые и уже действующие ставки играют 10 минут.
        </div>
      </section>

      <!-- Выкуп -->
      <section class="card accent-danger">
        <div class="card-head">
          <span class="card-label">выкуп</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Когда доступен</span><span class="row-val is-em">первые 48 часов ТО</span></div>
          <div class="row"><span class="row-label">Цена</span><span class="row-val">зарплата × 15 (кратно 0,5 млн)</span></div>
          <div class="row"><span class="row-label">Защита продавца</span><span class="row-val">ответная ставка 24 ч</span></div>
          <div class="row"><span class="row-label">Лимит выкупов из клуба</span><span class="row-val is-em">3 за ТО</span></div>
        </div>
        <ul class="list" style="margin-top:10px;">
          <li>Деньги начисляются продавцу <strong>сразу</strong> (с налогом).</li>
          <li>Защита <strong>не считается</strong> покупкой.</li>
          <li>Нельзя выкупать у клуба <strong>без менеджера</strong>.</li>
          <li>После <strong>успешной защиты</strong> игрока нельзя выкупить в следующее ТО.</li>
        </ul>
      </section>

      <!-- Драфт -->
      <section class="card accent-blue">
        <div class="card-head">
          <span class="card-label">драфт</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Когда доступен</span><span class="row-val is-em">первые 48 часов ТО</span></div>
          <div class="row"><span class="row-label">Количество за ТО</span><span class="row-val is-muted">без ограничений</span></div>
          <div class="row"><span class="row-label">Стартовая цена</span><span class="row-val">половина цены игрока на sofifa.com</span></div>
          <div class="row"><span class="row-label">Таймер после ставки</span><span class="row-val">12 часов</span></div>
          <div class="row"><span class="row-label">Шаг ставки</span><span class="row-val">1–5 млн (кратно 1 млн)</span></div>
        </div>
        <div class="note">
          <i class="fa-solid fa-fingerprint"></i>
          <strong>Уникальность Sofifa ID:</strong> если игрок с таким Sofifa ID уже есть в базе (в любом клубе) — задрафтить его нельзя.
        </div>
      </section>

      <!-- Аренда -->
      <section class="card accent-orange">
        <div class="card-head">
          <span class="card-label">аренда</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Период</span><span class="row-val is-em">с 48 ч до 23:59 посл. дня</span></div>
          <div class="row"><span class="row-label">Срок аренды</span><span class="row-val is-em">2 ТО</span></div>
          <div class="row"><span class="row-label">Ставка</span><span class="row-val">0 или 1–5 млн (кратно 1 млн)</span></div>
          <div class="row"><span class="row-label">Победитель</span><span class="row-val">выбирает арендодатель</span></div>
          <div class="row"><span class="row-label">Зарплата</span><span class="row-val">не меняется, платит арендатор</span></div>
        </div>
        <div class="note is-warn">
          <i class="fa-solid fa-ban"></i>
          <strong>Запрещено сдавать:</strong> игрока 22+ с зарплатой &gt; 5 млн, и игрока 21- с зарплатой &gt; 3 млн. Также нельзя пересдать арендованного.
        </div>
      </section>

      <!-- Обмен -->
      <section class="card accent-blue">
        <div class="card-head">
          <span class="card-label">обмен</span>
        </div>
        <div class="rows">
          <div class="row"><span class="row-label">Период</span><span class="row-val is-em">с 48 ч до 23:59 посл. дня</span></div>
          <div class="row"><span class="row-label">Форматы</span><span class="row-val">1×1, 2×1, 1×2, 2×2</span></div>
          <div class="row"><span class="row-label">Срок предложения</span><span class="row-val">24 часа</span></div>
          <div class="row"><span class="row-label">Макс. на клуб</span><span class="row-val is-em">2 за ТО</span></div>
          <div class="row"><span class="row-label">Доплата</span><span class="row-val">от 0 до 15 млн (кратно 1 млн)</span></div>
        </div>
        <div class="note">
          <i class="fa-solid fa-scale-balanced"></i>
          <strong>Макс. разница зарплат:</strong> 2 / 4 / 4 / 5 млн для 1×1 / 2×1 / 1×2 / 2×2.
        </div>
      </section>

    </div><!-- /grid -->

    <div class="footer-note">
      В спорных случаях приоритет имеют технические ограничения системы и решения администрации лиги.
    </div>

  </main>
</div>
</body>
</html>
