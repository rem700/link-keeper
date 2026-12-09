=== Link Keeper ===
Contributors: rem700
Tags: broken links, link checker, 404, content audit, seo
Requires at least: 6.9
Tested up to: 6.9
Requires PHP: 8.0
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local broken link checker and content audit. Runs on your own server: no accounts, no cloud scanner, no tracking.

== Description ==

Link Keeper finds broken links, redirects and problem URLs in your posts, pages and custom post types, and audits basic content issues.

* Everything runs on your server, in small background batches.
* A link is marked broken only after a repeated check.
* Own database tables with versioned migrations; nothing is left behind when you delete the plugin.
* Content is never changed without your confirmation.

**Privacy.** Link Keeper sends no data to its authors or any third-party service. To check an external link, your server requests that URL directly, so the linked site sees your server's IP address and the plugin's user agent.

Development version: stage 2 (link checking in the background). Reports are coming in the next stage.

== Changelog ==

= 0.2.0 =
* Background link checking: HEAD then GET, manual redirect following, repeat check before a link is marked broken.
* Internal links and uploaded files are checked locally, without HTTP requests.
* Per-domain pauses and back-off on HTTP 429; Cloudflare challenges are reported for manual review.
* Exclusions by domain and pattern.
* Before a link is marked broken, it is checked once more with a browser User-Agent; sites that refuse only bots are not reported as broken.
* A deep link redirected to the site's home page is reported as broken; redirect loops go to manual review.
* Internal links are checked locally first and do not use the per-batch request limit.
* Each request's timeout is capped by the time left in the batch, so a batch stays within its time budget on hosts with a 30-second limit.
* oEmbed URLs (a bare URL on its own line) are extracted; YouTube videos are checked via YouTube's oEmbed endpoint.

= 0.1.0 =
* Database tables, migrations, uninstall cleanup.
* Link extraction from posts, pages, custom post types and (optionally) comments.
