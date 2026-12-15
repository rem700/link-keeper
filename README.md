# Link Keeper

A free, fully local broken link checker and content audit for WordPress.

Link Keeper finds broken links, redirects and problem URLs in your posts, pages and custom post types, and flags basic content issues. Everything runs on your own server: no accounts, no cloud scanner, no telemetry. It is meant as a lightweight alternative to Broken Link Checker.

> **Status: 0.6.0, being prepared for the WordPress.org plugin directory.** All five planned stages are done (link extraction, link checking, link report with fixes, content audit with weekly email, Wayback/WP-CLI/CSV/Abilities). Directory assets (icon, banner, screenshots) live in `.wordpress-org/`; `bin/build-zip.sh` builds the release zip.

## Principles

- **Fully local.** No accounts, no external services, no tracking. The plugin sends no data to its authors or anyone else.
- **Background work.** Saving a post only marks it for re-indexing. Real work runs in small, time-limited batches on WP-Cron, and resumes where it stopped if PHP dies mid-batch.
- **No false alarms.** A link is marked broken only after a repeated check. Rate limits, Cloudflare challenges and 403/5xx responses go to "needs manual check", not "broken".
- **Polite to other servers.** Per-host pauses and backoff, `Retry-After` respected, an honest User-Agent.
- **Own tables.** Data lives in its own `{prefix}lkeeper_*` tables with versioned migrations, not in `wp_postmeta`. Uninstalling removes everything (unless you choose to keep data).
- **Your content is yours.** Content is never changed without an explicit confirmation step, and every edit creates a revision.

## Planned features

**Link report**
- Statuses: OK, redirect, broken, timeout, needs manual check, ignored.
- Filters by status, element type (link, image, iframe), internal or external, post type, post and domain.
- Actions: recheck, unlink, replace URL, replace with the redirect target, ignore.
- Internal links resolved locally first, without HTTP requests to your own site.

**Content audit**
- Images without alt text.
- Posts without a featured image.
- Orphan posts (no internal links pointing to them).
- Missing meta descriptions (Yoast SEO, Rank Math, SEOPress, AIOSEO).

**Later**
- Weekly email summary.
- Wayback Machine lookup (on demand only), WP-CLI commands, CSV export.

## Roadmap

| Stage | Scope | Status |
|---|---|---|
| 1 | Tables, migrations, uninstall, link extraction and indexer | Done |
| 2 | HTTP checking, link state machine, queue | Done |
| 3 | Admin link report and content editing | Done |
| 4 | Content audit and email summary | Done |
| 5 | Wayback, Abilities API, WP-CLI, CSV export | Done |

## Requirements

- WordPress 6.9 or later
- PHP 8.0 or later

Translations: English, Russian and Ukrainian (from stage 3, together with the admin UI).

## Privacy

Link Keeper collects no visitor data and makes no calls to its authors or third-party services. To check an external link, your server requests that URL directly, so the linked site sees your server's IP address and the plugin's User-Agent. This is unavoidable for any link checker.

## Known limitations

- Only `post_content` is scanned (plus comments, optionally). Page builders such as Elementor and custom fields such as ACF are not scanned yet.
- Links in menus, widgets and block theme templates are not scanned, so the orphan check is approximate.

## Development

### Project layout

```
link-keeper.php        Plugin bootstrap
uninstall.php          Cleanup on delete
src/
  Database/            Schema, migrations, uninstaller
  Extraction/          HTML extractor, URL normalizer, indexer, content sources
  Queue/               WP-Cron scheduler and tick lock
  Repository/          Data access for links, instances and sources
  Settings/            Plugin options
tests/
  Unit/                Pure PHP tests (extractor, normalizer)
  Integration/         Tests against the WordPress test suite
```

### Running tests

You need Docker and Node.js. Tests run inside [`@wordpress/env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) with WordPress 6.9 and PHP 8.0 (see `.wp-env.json`).

From the plugin folder:

```bash
npx @wordpress/env start
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/link-keeper composer install
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/link-keeper vendor/bin/phpunit
```

Coding standards (WordPress Coding Standards + PHPCompatibilityWP):

```bash
npx @wordpress/env run cli --env-cwd=wp-content/plugins/link-keeper vendor/bin/phpcs
```

Static analysis (PHPStan, level 6, with WordPress stubs):

```bash
npx @wordpress/env run cli --env-cwd=wp-content/plugins/link-keeper composer analyse
```

GitHub Actions runs all three on every pull request: phpcs and PHPStan, then PHPUnit on PHP 8.0 + WordPress 6.9 and on PHP 8.3 + the latest WordPress.

### Checking it by hand

With no admin screens yet, results are inspected with WP-CLI and SQL:

```bash
wp plugin activate link-keeper
wp db query "SHOW TABLES LIKE '%lkeeper%'"      # 5 tables
wp option get lkeeper_db_version                 # current schema version
wp cron event list | grep lkeeper                # lkeeper_tick, every 5 minutes
wp cron event run lkeeper_tick                   # run one batch now
wp db query "SELECT host, COUNT(*) n FROM wp_lkeeper_links GROUP BY host ORDER BY n DESC LIMIT 15"
```

Test on a copy of a site, not on production.

## License

GPLv2 or later. See [GNU GPL v2](https://www.gnu.org/licenses/gpl-2.0.html).
