# Link Keeper — как проверить этап 1

Этап 1: таблицы, миграции, удаление плагина, извлечение ссылок. Ссылки ещё **не проверяются**, админ-экранов пока нет, поэтому результат смотрим через WP-CLI и SQL.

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

Ожидаемо: все тесты зелёные (unit + integration, 46 тестов).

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

## Известные ограничения этапа 1

- Сканируется только `post_content` опубликованных записей выбранных типов (по умолчанию post и page). Конструкторы страниц (Elementor и т. п.) и поля ACF пока не читаются.
- Ссылки в меню, виджетах и шаблонах блок-темы не сканируются.
- Переводы (RU/UK) появятся на этапе 3 вместе с интерфейсом: сейчас в плагине всего 2 строки.
