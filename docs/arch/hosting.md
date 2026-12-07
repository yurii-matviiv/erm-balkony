# Хостинг, деплой, cron

> Частина документації ERM. Індекс і навігація: [CLAUDE.md](../../CLAUDE.md). Читай цей файл, лише якщо задача стосується теми вище.

## Чекліст деплою (почни з цього; решта файлу — довідка)

Деплой коду нової ERM = `git push hosting main` → GitHub Actions на сервері виконує `git pull` + `composer install` + `migrate --force` + `shield:generate` + `optimize:clear` + `filament:cache-components`. Дані з локальної бази НЕ їдуть (режим Б, `_docs-standard/DEPLOY-MODEL.md`).

1. `git status --short`: у коміті лише потрібне. Чужі незакомічені файли (наприклад `CLAUDE.md` з правками іншої сесії) не чіпай без дозволу: `git add -A . ':(exclude)шлях'`.
2. Перевірка до пушу: синтаксис змінених `.php` (`php -l`) і `composer test`. Claude без PHP у своєму середовищі робить це через `local-runner` → `tinker` (`shell_exec(PHP_BINARY.' -l …')`, `artisan test`).
3. Ресурси фронтенду змінено (CSS/JS)? Спершу `npm run build` локально й закоміть `public/build`: на хостингу немає node.
4. Коміт і `git push hosting main`: виконує користувач у своєму терміналі (у Claude немає доступу до GitHub). Claude дає готовий блок команд — одразу, без пошуків по документації. Коміт-повідомлення БЕЗ рядків співавтора (`Co-Authored-By`, `Claude-Session`): користувач їх не хоче. Шаблон:

   ```
   git add -A . ':(exclude)<чужий файл, якщо є>'
   git commit -m "<що зроблено, українською>"
   git push hosting main
   ```
5. Нові ключі `.env`: на хостингу `.env` правиться ЛИШЕ вручну (WebSSH, папка `~/balkony-vikna.kyiv.ua/erm`, PHP `/usr/local/php84/bin/php`), далі `php artisan config:clear`. Одразу назви користувачу точні ключі й де взяти значення; не виводь секрети в чат.
6. Захист «локально нічого в Google/стару CRM»: працює лише при `APP_ENV=production`. Перевірка на хостингу: `grep '^APP_ENV' .env`.
7. Після пушу: вкладка Actions зелена, `/admin` відкривається, для конверсій `php artisan conversions:status`.

## ⚠️ При переїзді на хостинг: налаштування crontab

Після деплою на сервер **обов'язково** додати до crontab (один запис, одна хвилина):

```
* * * * * cd /path/to/erm.balkony-vikna.kyiv.ua && php artisan schedule:run >> /dev/null 2>&1
```

Це активує Laravel-планувальник. Зокрема він запускатиме `sync:legacy --scheduled` кожні 5 хв (за `routes/console.php`) — але тільки якщо авто-синхронізацію увімкнено через тумблер на сторінці "Синхронізація зі старої БД". Після остаточного переходу на нову систему тумблер вимикається, і синхронізація автоматично зупиняється (без змін у crontab).

**Інтервал авто-синку — теж налаштування** (`sync_interval_minutes` в app_settings, кнопка "Інтервал: N хв" на сторінці синхронізації): cron тікає щохвилини, а `sync:legacy --scheduled` з'являється в розкладі раз на 5 хв і тихо виходить, поки з часу останнього ЗАВЕРШЕНОГО проходу минуло менше N хвилин. Кожен прохід — повне перечитування всіх старих таблиць (інкрементального режиму свідомо немає — у старій БД немає надійного updated_at, а по id пропускались би зміни статусів). Реальний мінімум 5 хв (режим живої роботи менеджерів), 60 — тихий режим розробки. Чи планувальник справді працює, видно на сторінці синхронізації (див. `sync-legacy.md`, «Єдиний спосіб синхронізації»). Ручний запуск (кнопка/`sync:legacy` без прапорця) інтервал ігнорує.

**Реальний хостинг** (adm.tools, акаунт balkonio, SSH balkonio@balkonio.ftp.tools / WebSSH у панелі): код у `~/balkony-vikna.kyiv.ua/erm`, PHP-бінарник `/usr/local/php84/bin/php`. Реальний crontab-рядок:

```
* * * * * cd ~/balkony-vikna.kyiv.ua/erm && /usr/local/php84/bin/php artisan schedule:run >> /dev/null 2>&1
```

**Деплой = git push** (GitHub Actions по пушу в main: git pull + composer install + migrate --force + shield:generate + optimize:clear + filament:cache-components). На хостингу НЕМАЄ node — `npm run build` виконується ЛОКАЛЬНО, і `public/build` комітиться в репозиторій.

## Дані й деплой: чим ERM відрізняється від сайту (режим Б)
Спільна модель для всіх проєктів: `../_docs-standard/DEPLOY-MODEL.md`. Для ERM:
- **Головна база нової ERM — на хостингу.** Заявки, замовлення, конверсії створюють менеджери там. Локальна `balkonio_ermbalkony_local` — копія для розробки й тестів.
- **З локальної бази на хостинг дані НЕ їдуть ніколи** (команди типу `db:push`, як на сайті, тут не існують і не створюються: вони затерли б роботу менеджерів). Обидві бази ERM окремо наповнює `sync:legacy` зі ЖИВОЇ старої CRM (лише читання).
- **Код і структура бази** (міграції) їдуть через `git push hosting main` → GitHub Actions (`.github/workflows/deploy.yml`), який сам виконує `migrate --force`. Окремих команд на хостингу для нової колонки чи таблиці виконувати не треба.
- Нові ключі `.env` на хостингу додає лише користувач, вручну (`.env` у `.gitignore`).
- Не плутати з сайтом `balkony-vikna-laravel`: там контент правиться локально й відправляється `db:push`, а `migrate` у деплої вимкнено.
