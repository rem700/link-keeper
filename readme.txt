=== Link Keeper ===
Contributors: dmitryzar
Tags: broken links, link checker, 404, content audit, seo
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local broken link checker and content audit. Runs on your own server: no accounts, no cloud scanner, no tracking.

== Description ==

Link Keeper finds broken links, redirects and problem URLs in your posts, pages and custom post types, and audits basic content issues. It is a lightweight, fully local alternative to cloud-based link checkers: there is no account to create, no external scanning service and no tracking.

= Why Link Keeper =

* **Runs on your own server.** Links are checked by your site, in small background batches. No data goes to the plugin authors.
* **No false alarms.** A link is marked broken only after a repeated check, and a final check with a browser User-Agent. Rate limits, Cloudflare challenges and 403/5xx answers go to "Needs manual check", not "Broken".
* **Gentle on hosting.** Internal links, uploaded files and home pages are checked locally without HTTP requests. Work runs in time-limited batches, pauses itself if your own site starts answering with errors, and a "Gentle mode" setting keeps every run small on weak shared hosting.
* **Polite to other sites.** Per-domain pauses, back-off on HTTP 429 and an honest User-Agent.
* **Your content is safe.** Nothing is changed without a preview and your confirmation, and every change is saved with a post revision.
* **Clean.** Own database tables with versioned migrations; everything is removed when you delete the plugin (unless you choose to keep the data).

= Link report =

* Status tabs: Broken, Needs manual check, Timeout, Redirects, Rechecking, OK, Ignored.
* Filters by type (link, image, iframe, embed), internal or external, post type, post and language (Polylang, WPML), plus URL search and sorting.
* Clear reasons: "Not found (404)", "Domain does not exist", "Redirects to the home page: the page was probably removed", "File is missing from the uploads folder" and more.
* Actions: recheck, ignore, remove the link but keep its text, replace the URL, use the final URL of a redirect, find a saved copy in the Web Archive.

= Content audit =

Images without alt text, posts without a featured image, orphan posts that no other post links to, and posts without a meta description (read from Yoast SEO, Rank Math, SEOPress or All in One SEO). Issues can be hidden; the audit never changes content.

= More =

* Optional weekly email summary, sent by your own site with wp_mail().
* CSV export of the link report and the audit.
* WP-CLI commands: `wp link-keeper status|run|rescan|recheck|links|audit|pause|resume|digest`.
* Read-only abilities for the WordPress Abilities API (scan status, links, audit issues, recheck).
* Site Health test and info section.
* Translations: Russian and Ukrainian.

= Privacy =

Link Keeper sends no data to its authors or any third-party service of its own. To check an external link, your server requests that URL directly, so the linked site sees your server's IP address and the plugin's user agent. The "Find in Web Archive" button sends that one URL to archive.org, only when you click it. See "External services" below.

== Installation ==

1. Install Link Keeper from Plugins → Add New, or upload the `link-keeper` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open Link Keeper → Link report. Scanning starts in the background right away; on a large site the first full check takes a while.
4. Optional: review Link Keeper → Settings (post types, comments, exclusions, check timing, weekly email).

If your site sets `DISABLE_WP_CRON`, make sure a server cron job calls `wp-cron.php` regularly (every 5 minutes is ideal), or run `wp link-keeper run` from cron.

== Frequently Asked Questions ==

= Does Link Keeper use an external service? =

No. Links are checked by your own server. The only third-party requests are YouTube's oEmbed endpoint for YouTube links and archive.org when you click "Find in Web Archive". Both are described under "External services".

= Will it slow down my site? =

Checks never run inside a visitor's page request. They run in background batches through WP-Cron, by default 10 external links per run, every 5 minutes. On weak shared hosting turn on "Gentle mode" in the settings. If your own site starts answering with 503, 508, 429 or timeouts, Link Keeper pauses all work for 30 minutes.

= Why is a link under "Needs manual check" and not "Broken"? =

Some sites refuse automated requests (403), limit them (429), show a Cloudflare challenge or have a temporary server error. These links may well work in a browser, so Link Keeper asks you to look instead of calling them broken.

= Does it change my posts automatically? =

Never. Every fix (remove link, replace URL, use the final redirect URL) shows a before/after preview first and is applied only after you confirm. Each post is saved with a revision, so you can undo a change from the editor.

= Are short links like bit.ly reported as redirects? =

No. Redirects from well-known link shorteners count as working links, so the report does not suggest replacing them with long final URLs.

= Which SEO plugins are supported for the meta description check? =

Yoast SEO, Rank Math, SEOPress and All in One SEO. Without one of them the meta description check is skipped.

= Does it work with multilingual sites? =

Yes. With Polylang or WPML the home pages of all languages are resolved locally, the link report gets a language filter, and translations of the front, blog and privacy pages are not reported as orphans.

= Does it work on multisite? =

Yes. Each site of the network has its own tables, settings and report.

= What happens to my data when I delete the plugin? =

All Link Keeper tables and options are removed, unless you tick "Keep the link data and settings when the plugin is deleted" in the settings. Deactivating the plugin keeps the data.

== Screenshots ==

1. Link report: problem links with clear reasons, where each link is used, and row actions.
2. Every fix shows a before/after preview first. Here: replacing redirected URLs with their final URLs.
3. Content audit: images without alt text, posts without a featured image, orphan posts and missing meta descriptions.
4. Scan status with queue numbers and manual controls.
5. Settings: what to scan, check timing, gentle mode for shared hosting, weekly email.

== External services ==

Link Keeper has no service of its own and sends nothing to its authors. To check links it requests the linked URLs from your server, as any link checker must. Besides that, two third-party services can be contacted:

**YouTube oEmbed (youtube.com).** Links to YouTube videos are checked through YouTube's public oEmbed endpoint instead of loading the video page. When such a link is checked in the background, the video URL is sent to `https://www.youtube.com/oembed`, along with your server's IP address and the plugin's user agent. Nothing is sent if your content has no YouTube links. [YouTube Terms of Service](https://www.youtube.com/t/terms), [Google Privacy Policy](https://policies.google.com/privacy).

**Internet Archive Wayback Machine (archive.org).** Only when you click "Find in Web Archive" on a broken link, that one URL is sent to `https://archive.org/wayback/available` to find the latest saved copy. Nothing is sent to archive.org in the background. [Internet Archive Terms of Use and Privacy Policy](https://archive.org/about/terms.php).

== Changelog ==

= 0.6.0 =
* Shared hosting: home pages of all languages (Polylang, WPML) are resolved locally, at most 2 requests to your own site per run (setting), and all work pauses for 30 minutes when your own site answers with 503, 508, 429 or a timeout.
* New "Gentle mode" setting for weak shared hosting: 5 posts, 3 external links, 8 seconds and 1 request to your own site per run.
* Link report: language filter on Polylang and WPML sites. Redirects from link shorteners (bit.ly and others) count as working links.
* Content audit: translations of the front, blog and privacy pages are not reported as orphans.
* Site Health: a test that warns when background checks are paused, stopped after a site overload, or have not run for 30 minutes while work is waiting (with advice for sites with DISABLE_WP_CRON), and a Link Keeper section in Site Health → Info.
* Suggested text for the privacy policy (Settings → Privacy → Policy Guide).
* Abilities are marked public for clients such as the MCP Adapter (WordPress 7.1+) and describe their output fields. Permissions are unchanged: every ability still needs the Link Keeper capability.
* Security: when an internal link redirects to another host, private network addresses are refused from that point on.
* Readme: "External services" section (YouTube oEmbed, Internet Archive). Tested with WordPress 7.2.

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

== Upgrade Notice ==

= 0.6.0 =
Gentler on shared hosting, a language filter for multilingual sites and a Site Health test.
