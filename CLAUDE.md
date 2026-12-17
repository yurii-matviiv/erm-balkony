# CLAUDE.md

> ⚠️ **СИНХРОНІЗАЦІЯ ЗІ СТАРОЮ CRM: СПЕРШУ ЧИТАЙ `docs/SYNC.md`.** Вона має йти постійно, раз на годину, швидким режимом (останні ~10 днів); повний синк лише один раз або вручну.

> **Спершу:** загальний стандарт документації `../_docs-standard/CORE.md` (підтягується автоматично з `../CLAUDE.md`; якщо ні, прочитай сам). Повний стандарт `../_docs-standard/STANDARD.md` відкривай лише коли створюєш чи реорганізуєш документацію.


This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

> **Це ІНДЕКС документації, а не вся документація.** Не читай усе: знайди в дереві нижче розділ, потрібний для задачі, і відкрий лише його. Нова інформація (рішення, причини, статус, плани) дописується в **відповідний файл дерева**, а не сюди; сюди — лише новий рядок в індексі, якщо з'явився новий файл. Не переписуй код — лише те, що не видно з самого коду.

> **Коміти (рішення власника 07.12.2026):** у повідомленні лише опис змін українською. Без підписів `Co-Authored-By`, `Claude-Session`, «Generated with Claude» і згадок про Claude/Sonnet/Opus, навіть якщо інструмент пропонує їх додати. Команди для користувача теж без них. Деталі: `docs/arch/hosting.md`.

## Що це за проєкт

ERM — нова система для компанії balkony-vikna.kyiv.ua (вікна/балкони), яка замінює стару самописну PHP CRM ("balkonio_erm"). Стара система працює і досі використовується в продакшені — заміна відбувається поетапно:

1. Новий застосунок будується і тестується локально, працюючи зі своєю **власною** базою даних.
2. Стара база даних — **тільки джерело для одноразового перенесення даних** (users, clients, suppliers, candidates, ...), доступна через окреме read-only з'єднання `legacy`. Новий код НІКОЛИ не пише в це з'єднання.
3. Дані потрапляють у нову базу **єдиним способом**: `sync:legacy` читає ЖИВУ стару базу через `legacy` (`LEGACY_DB_*` у `.env`, користувач `balkonio_ro`, лише SELECT) — і на хостингу, і локально, без проміжних дампів чи копій. Деталі, налаштування й перевірка: **`docs/arch/sync-legacy.md`**, розділ «Єдиний спосіб синхронізації». **Перед будь-якою роботою з базами спершу прочитай розділ «Карта баз даних» у тому ж файлі**: локально є кілька баз, `legacy` у `.env` навмисно вказує на ЗАСТАРІЛУ копію, робоча база одна — `balkonio_ermbalkony_local`.
4. Планується ~тиждень паралельної роботи обох систем, після чого стара БД повністю виводиться з експлуатації.

## Доступи до зовнішніх сервісів
Google, Binotel, бази й інші підключення: спершу `../Інструменти підключення - Балкони та вікна/services/INDEX.md`, а не питай користувача. Стара CRM `../dev.ERM-btv` і БД `balkonio_erm` лише для читання.

## Команди

```bash
php artisan serve                                   # локальний сервер (або Laragon vhost erm.balkony-vikna.kyiv.ua.test)
php artisan migrate                                 # застосувати міграції
php artisan shield:generate --all --panel=admin      # перегенерувати права/політики Filament Shield — ОБОВ'ЯЗКОВО після додавання нового Resource/Page
php artisan shield:super-admin                       # призначити роль super_admin користувачу
vendor/bin/pint                                      # форматування коду (Laravel Pint)
composer test                                        # php artisan config:clear + php artisan test
php artisan sync:legacy                             # ручний запуск повної синхронізації зі старої БД (всі мапери)
git push hosting main                               # ДЕПЛОЙ на хостинг (GitHub Actions). Чекліст і що зробити вручну (.env): docs/arch/hosting.md «Чекліст деплою»
php artisan schedule:work                           # ⚠️ локально НЕ запускати: окрім sync:legacy піде конверсії в Google і push менеджерам з продакшн-даними. Для синку на ПК є завдання Windows (scripts/local-sync)
```

Команди виконує користувач у своєму терміналі (Windows PowerShell в Cowork-сесії дозволений лише на клік, без вводу тексту) — Claude дає точну команду, користувач її запускає і присилає вивід.

> Усі фонові завдання (cron → `schedule:run` → artisan-команди), правила та чекліст додавання нового завдання: **`docs/SCHEDULER.md`**. Не вигадувати окремих cron-скриптів — додавати команду в `routes/console.php`.

## Дерево документації (читай лише потрібне)

**Перш ніж робити будь-яку сторінку чи блок адмінки — прочитай [docs/ui/standards.md](docs/ui/standards.md)**: адмінка будується зі стандартних елементів Filament; власна розмітка лише коли потрібного елемента немає. Там же реєстр єдиного вигляду (вкладки, бар дат, вибір знімка, кнопки).

### Вигляд і елементи — `docs/ui/`
| Файл | Коли читати |
|---|---|
| [ui/standards.md](docs/ui/standards.md) | **Завжди перед новою/зміненою сторінкою:** що брати з Filament, порядок блоків, реєстр стандартів вигляду, чекліст |
| [ui/date-filter.md](docs/ui/date-filter.md) | Таблиця або аналітика з періодом (бар «Період / З / По») |
| [ui/general-look.md](docs/ui/general-look.md) | Колір, радіуси, хлібні крихти, меню менеджера, згортання сайдбара, домашня сторінка |
| [ui/forms-cards.md](docs/ui/forms-cards.md) | Форми, картки ліда/замовлення, статус-бар, `ig-card`, верх сторінки |
| [ui/page-docs.md](docs/ui/page-docs.md) | Довідка прямо на сторінці (PageDoc) |
| [INSTRUCTIONS.md](docs/INSTRUCTIONS.md) | Кнопка «Інструкція» (повноекранна довідка блока) |

### Архітектура — `docs/arch/`
| Файл | Коли читати |
|---|---|
| [arch/sync-legacy.md](docs/arch/sync-legacy.md) | ЄДИНИЙ спосіб синхронізації (жива стара БД → нова, лише читання), планувальник, мапери, `legacy_id`, міст «Постачальники» → стара CRM, розділення Client/Supplier/Candidate |
| [arch/hosting.md](docs/arch/hosting.md) | **Деплой: чекліст і команди**, хостинг, crontab (⚠️ `schedule:run` обов'язковий після переїзду) |
| [arch/ai-integration.md](docs/arch/ai-integration.md) | Підключення Claude, спільний AI-сервіс і додавання сценарію до модуля ERM |
| [arch/access-roles-panels.md](docs/arch/access-roles-panels.md) | Ролі, права (Shield), бокова панель, дві панелі (admin/manager), вхід під користувачем |
| [arch/positions.md](docs/arch/positions.md) | Посади співробітників (незалежні від ролі), меню/панелі за посадою, сторінка «Панелі» |
| [arch/conventions.md](docs/arch/conventions.md) | Патерни ресурсів, правила переносу зі старої CRM, UX-принципи, шрифти, зображення |
| [SCHEDULER.md](docs/SCHEDULER.md) | Фонові завдання і розклад (`routes/console.php`) |
| [LEGACY-CLEANUP.md](docs/LEGACY-CLEANUP.md) | Що прибрати після відключення старої CRM |

### Модулі — `docs/modules/`
| Файл | Коли читати |
|---|---|
| [modules/leads.md](docs/modules/leads.md) | Заявки (Lead), картка ліда, клієнт vs лід, `auto_address` |
| [modules/orders.md](docs/modules/orders.md) | Замовлення (Order) |
| [modules/finance.md](docs/modules/finance.md) | Платежі, взаєморозрахунки, аналітика рахунків, аналітика замовлень, З/П (див. також [INVOICE-ANALYTICS.md](docs/INVOICE-ANALYTICS.md)) |
| [modules/integrations.md](docs/modules/integrations.md) | Мобільні оператори, Binotel, офлайн-конверсії Google Ads |
| [modules/telegram.md](docs/modules/telegram.md) | Telegram-бот ERM: `TelegramSender`, налаштування, сайт/стара CRM, що далі |
| [modules/suppliers.md](docs/modules/suppliers.md) | Постачальники: картка з редагуванням на місці, контакти, платіжні профілі, міст у стару CRM |
| [modules/recruitment.md](docs/modules/recruitment.md) | Форма набору персоналу, кандидати, аналітика форми |
| [modules/marketing.md](docs/modules/marketing.md) | Експорт лідів для агентства, **SEO: позиції Google (Search Console)** |
| [modules/dashboard.md](docs/modules/dashboard.md) | Дашборд |
| [modules/telegram-reports.md](docs/modules/telegram-reports.md) | Звіти в Telegram: сторінка «Звіти в Telegram», кому/коли за посадами, `reports:dispatch`, типи звітів |
| [modules/missed-calls.md](docs/modules/missed-calls.md) | Сповіщення в Telegram про незакриті пропущені дзвінки (`calls:missed-notify`, `MissedCallsService`) |
| [STAGES.md](docs/STAGES.md) | Автоматизація етапів і статусів заявок/замовлень |
| [STATUS.md](docs/STATUS.md) | Загальний стан проєкту, що зроблено / що в плані |


### Покажчик: де тепер розділи, на які посилаються коментарі в коді
«Платежі — принципи», «Модуль Взаєморозрахунки», «Аналітика рахунків», «Модуль З/П», «Аналітика замовлень» → `docs/modules/finance.md` · «Замовлення (Order)» → `docs/modules/orders.md` · «Заявки», «Клієнт vs. Лід», «Список лідів» → `docs/modules/leads.md` · «Форма набору персоналу» → `docs/modules/recruitment.md` · «Binotel», «Мобільні оператори», «Офлайн-конверсії» → `docs/modules/integrations.md` · «Ролі та права», «Бокова панель ↔ права», «Дві панелі» → `docs/arch/access-roles-panels.md` · «Архітектура синхронізації», «Тимчасовий міст» → `docs/arch/sync-legacy.md` · «Стандартний фільтр дат» → `docs/ui/date-filter.md`.
