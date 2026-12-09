# Link Keeper — как проверить

Этап 1: таблицы, миграции, удаление плагина, извлечение ссылок. Этап 2: проверка ссылок и очередь (раздел 3). Админ-экранов пока нет, поэтому результат смотрим через WP-CLI и SQL.

Работаем только на **копии** wardog.blog. Ниже префикс таблиц `wp_`. Если у копии другой префикс, замени его (узнать: `wp config get table_prefix`).

## 1. Автотесты (PHPUnit + WP test suite)

Нужны Docker и Node.js. Из папки плагина:

> **Windows с кириллическим именем пользователя.** wp-env создаёт в контейнере пользователя с именем пользователя Windows, и `adduser` не принимает кириллицу: `npx @wordpress/env start` падает на `/.composer does not exist`. Обход: файл `C:\wpenv-tools\ascii-user.js` (путь без пробелов) с содержимым
> ```js
> const os = require('os'); const o = os.userInfo;
> os.userInfo = (...a) => ({ ...o(...a), username: 'wpenv' });
> ```
> и перед командами wp-env в PowerShell: `$env:NODE_OPTIONS = '--require=C:/wpenv-tools/ascii-user.js'`.

```bash
npx @wordpress/env start
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/link-keeper composer install
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/link-keeper vendor/bin/phpunit
```

Ожидаемо: все тесты зелёные (unit + integration, около 100 тестов). Тесты никогда не ходят в сеть: HTTP подменяется через `pre_http_request`.

Стандарты кода:

```bash
npx @wordpress/env run cli --env-cwd=wp-content/plugins/link-keeper vendor/bin/phpcs
```

## 2. Ручная проверка на копии wardog.blog

1. **Установка.** Скопируй папку `link-keeper` в `wp-content/plugins/`, активируй: `wp plugin activate link-keeper`.
2. **Таблицы и версия схемы.**
   ```bash
   wp db query "SHOW TABLES LIKE '%lkeeper%'"   # 5 таблиц
   wp option get lkeeper_db_version             # 1
   ```
3. **Фоновая задача.** `wp cron event list | grep lkeeper` показывает `lkeeper_tick` с интервалом 5 минут.
4. **Индексация.** После активации все записи и страницы стоят в очереди. Не жди крон, прогони вручную и засеки время:
   ```bash
   time (while [ "$(wp db query 'SELECT COUNT(*) FROM wp_lkeeper_sources WHERE dirty > 0' --skip-column-names)" -gt 0 ]; do wp cron event run lkeeper_tick; done)
   ```
5. **Что нашлось.**
   ```bash
   wp db query "SELECT COUNT(*) links, SUM(is_internal) internal FROM wp_lkeeper_links"
   wp db query "SELECT COUNT(*) FROM wp_lkeeper_instances"
   wp db query "SELECT host, COUNT(*) n FROM wp_lkeeper_links GROUP BY host ORDER BY n DESC LIMIT 15"
   ```
   Возьми одну длинную статью с архивными ссылками (ID = 123) и сверь со статьёй в браузере:
   ```bash
   wp db query "SELECT i.element, l.url, i.anchor_text FROM wp_lkeeper_instances i JOIN wp_lkeeper_links l ON l.id = i.link_id WHERE i.source_type='post' AND i.source_id=123 ORDER BY i.occurrence"
   ```
   Должны быть все ссылки, картинки (включая варианты из srcset) и iframe. Не должно быть `mailto:`, `tel:`, `#якорей` и ссылок из закомментированного HTML.
6. **Правка записи.** Добавь в статью ссылку `https://example.com/lk-test`, сохрани. До тика: `dirty = 1` у этой записи, ссылки в таблице ещё нет (при сохранении плагин ничего тяжёлого не делает). После `wp cron event run lkeeper_tick` ссылка появляется. Убери её, сохрани, снова тик: ссылка пропадает и из `wp_lkeeper_links`.
7. **Корзина и черновик.** Отправь статью в корзину и сделай тик: её строки исчезают. Восстанови и опубликуй: возвращаются.
8. **Обрыв.** Во время шага 4 прерви цикл Ctrl+C и запусти снова: индексация продолжается с места остановки, дублей нет. Проверка дублей:
   `wp db query "SELECT url_hash, COUNT(*) c FROM wp_lkeeper_links GROUP BY url_hash HAVING c > 1"` — пусто.
9. **Деактивация.** `wp plugin deactivate link-keeper`: задача `lkeeper_tick` пропала, таблицы на месте.
10. **Удаление.** `wp plugin delete link-keeper` (на копии!): таблиц `lkeeper` нет, `wp option list --search='lkeeper*'` пусто. Контент записей не изменился.

Пришли мне: время из шага 4, числа из шага 5 и всё, что выглядит странно (пропущенные или лишние ссылки).

## 3. Этап 2: проверка ссылок на копии wardog.blog

Этот этап делает **настоящие запросы** к внешним сайтам из ссылок (с твоего компьютера). Внутренние ссылки и картинки проверяются локально, без HTTP.

1. **Обновление.** Замени папку плагина версией 0.2.0 (не удаляй плагин, иначе удалятся данные). Открой любую страницу админки и проверь: `wp option get lkeeper_db_version` = 2. Миграция 2 помечает все записи для повторного разбора, чтобы подхватить голые YouTube-ссылки.
2. **Прогон.** Крутим тики, пока есть работа. Первый проход по ~120 внешним ссылкам при паузе 1 с займёт несколько минут:
   ```bash
   time (for i in $(seq 1 60); do wp cron event run lkeeper_tick; done)
   wp db query "SELECT status, COUNT(*) FROM wp_lkeeper_links GROUP BY status"
   ```
   Ожидаемо: почти все внутренние `ok`, внешние `ok`/`redirect`, проблемные пока только `suspect`, **ни одной `broken` от внешних ссылок** после первого прохода (кроме внутренних на удалённые записи и отсутствующие файлы: они окончательны сразу).
3. **Подозрительные.** Посмотри, что попало в `suspect` и `manual`, и открой пару адресов в браузере:
   ```bash
   wp db query "SELECT status, http_code, error_code, url FROM wp_lkeeper_links WHERE status IN ('suspect','manual','timeout','broken') ORDER BY status, host"
   ```
4. **Повторная проверка.** Вместо ожидания 24 ч сдвинь срок и прогони тики снова:
   ```bash
   wp db query "UPDATE wp_lkeeper_links SET next_check_at = UTC_TIMESTAMP() WHERE status = 'suspect'"
   for i in $(seq 1 20); do wp cron event run lkeeper_tick; done
   ```
   Теперь `suspect`, которые снова не ответили, становятся `broken`/`timeout`/`manual`. Сверь `broken` с браузером: каждая должна реально не открываться.
5. **Редиректы.** Три старых адреса статей (например, `jorkshirskij-terer-smoki-angel-iz-lisej-nory`) должны быть `redirect` с конечным адресом:
   `wp db query "SELECT url, final_url FROM wp_lkeeper_links WHERE status='redirect'"`
6. **YouTube.** Записи 632 и 1882: ролики теперь в таблице с `element = embed`:
   `wp db query "SELECT i.source_id, l.url, l.status FROM wp_lkeeper_instances i JOIN wp_lkeeper_links l ON l.id=i.link_id WHERE i.element='embed'"`
7. **Исключения.** `wp option patch update lkeeper_settings exclusions '["metmuseum.org"]' --format=json` → тик → ссылки metmuseum.org получают `excluded` без запросов. Убери правило (`wp option patch update lkeeper_settings exclusions '[]' --format=json`), сдвинь срок как в шаге 4 и сделай тик: они снова проверяются.
8. **Ложные срабатывания из прошлого прогона.** После шага 4: zoopicture.ru должен стать `ok` с `error_code = bot_blocked` (отвечает 404 только нашему User-Agent), sudouest.fr — `manual` с `redirect_loop`, а mywebs.su, bratishka.ru и nationalgeographic.com (редирект на главную) — `broken` с `redirect_to_home`:
   `wp db query "SELECT status, error_code, url, final_url FROM wp_lkeeper_links WHERE error_code IN ('bot_blocked','redirect_loop','redirect_to_home')"`
9. **Внутренние ссылки быстро.** Внутренние ссылки проверяются локально до 200 за тик и не тратят лимит в 10 внешних запросов: после 4–5 тиков среди внутренних не должно остаться `pending`.
10. **Длительность тика.** Ни один тик не должен длиться заметно дольше 20 с (бюджет): `time wp cron event run lkeeper_tick` несколько раз во время первого прохода. Ссылки, которым не хватило времени, остаются `pending` без отметки о проверке и берутся в следующем тике.
11. **Нагрузка.** Пауза между запросами к одному домену 1 с, партия 10 ссылок, тик укладывается в 20 с. Если домен ответил 429, он ставится на паузу: `wp db query "SELECT * FROM wp_lkeeper_hosts WHERE backoff_level > 0"`.

Пришли мне: итог шага 2 (статусы и время), список `broken` после шага 4 и всё, что по-твоему помечено неверно.

## Известные ограничения

- Сканируется только `post_content` опубликованных записей выбранных типов (по умолчанию post и page). Конструкторы страниц (Elementor и т. п.) и поля ACF пока не читаются.
- Ссылки в меню, виджетах и шаблонах блок-темы не сканируются.
- Переводы (RU/UK) появятся на этапе 3 вместе с интерфейсом: сейчас в плагине всего 2 строки.
- YouTube-ролики проверяются через публичный oEmbed YouTube (запрос идёт прямо на youtube.com): иначе удалённый ролик отвечает 200. Другие видеохостинги (Vimeo и т. п.) проверяются обычным запросом и удалённое видео может выглядеть рабочим.
- Голый URL на отдельной строке считается встраиванием (так делает сам WordPress), даже если тема его не встраивает.
