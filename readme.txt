=== Link Keeper ===
Contributors: rem700
Tags: broken links, link checker, 404, content audit, seo
Requires at least: 6.9
Tested up to: 6.9
Requires PHP: 8.0
Stable tag: 0.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local broken link checker and content audit. Runs on your own server: no accounts, no cloud scanner, no tracking.

== Description ==

Link Keeper finds broken links, redirects and problem URLs in your posts, pages and custom post types, and audits basic content issues.

* Everything runs on your server, in small background batches.
* A link is marked broken only after a repeated check.
* Own database tables with versioned migrations; nothing is left behind when you delete the plugin.
* Content is never changed without your confirmation.

**Content audit.** Images without alt text, posts without a featured image, orphan posts that no other post links to, and posts without a meta description (read from Yoast SEO, Rank Math, SEOPress or All in One SEO). Issues can be hidden; content is never changed from the audit.

**Weekly email.** Optional plain-text summary, sent by your own site with wp_mail().

**Tools.** CSV export of the link report and the audit, WP-CLI commands (`wp link-keeper`), and read-only abilities for the WordPress Abilities API (scan status, links, audit issues, recheck).

**Privacy.** Link Keeper sends no data to its authors or any third-party service. To check an external link, your server requests that URL directly, so the linked site sees your server's IP address and the plugin's user agent. The "Find in Web Archive" button sends that one URL to archive.org, only when you click it; nothing is sent to archive.org in the background.

Development version: stage 5 (Wayback, Abilities API, WP-CLI, CSV).

== Changelog ==

= 0.5.0 =
* "Find in Web Archive" row action for broken external links: looks up the latest saved copy on archive.org (only on click) and opens the replace preview with it.
* "Download CSV" on the link report and the content audit, with the current filters. Cells are protected against spreadsheet formula injection.
* WP-CLI: `wp link-keeper status|run|rescan|recheck|links|audit|pause|resume|digest`.
* Abilities API (WordPress 6.9): get scan status, list links, list audit issues, recheck links. All require the Link Keeper capability; none changes content.

= 0.4.0 =
* Content audit: images without alt text (decorative empty-alt images listed separately), posts without a featured image, orphan posts, missing meta descriptions from Yoast SEO, Rank Math, SEOPress or All in One SEO.
* Audit issues can be hidden and shown again; hidden issues stay hidden after a rescan.
* Optional weekly email summary with broken links and audit numbers, on the weekday you choose.
* Status page: links waiting for a rate-limited domain are shown separately; "send the summary now" button.

= 0.3.0 =
* Link report under the new Link Keeper menu: status tabs with counts, filters by type, internal or external, post type and post, URL search, sorting.
* Actions: recheck now, ignore, stop ignoring; remove link (keep text), replace URL, use the final URL of a redirect.
* Every content change shows a preview first and is saved with a post revision. Buttons, images, galleries and embeds are never unlinked automatically.
* Block attributes (for example the URL of an embed block) are updated together with the HTML.
* Status page with queue numbers and manual controls: run a batch, recheck, rescan, pause and resume.
* Settings page: post types, comments, images and embeds, exclusions, check timing, browser User-Agent, keep data on uninstall. Changing exclusions applies at once.
* Russian and Ukrainian translations.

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
