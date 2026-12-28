=== Code Capsules Performance Monitor ===
Contributors: codecapsules
Tags: performance monitoring, php-fpm, server health, hosting, diagnostics
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See real-time PHP worker and web server performance for your WordPress site, right inside wp-admin.

== Description ==

Ever wondered why your WordPress site slows down under traffic, and whether it's your plugins, your theme, or your host running out of room? This plugin answers that from inside your own wp-admin: how many PHP workers are busy right now, how long pages actually take to build, and whether visitors are starting to queue — the same kind of PHP-FPM and web server diagnostics a hosting engineer would normally have to SSH in to check.

**Full live data requires a [Code Capsules](https://codecapsules.io/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor) WordPress Capsule.** On any other host, the plugin shows a clear notice instead of guessing or showing fake data — see the FAQ below for why, and what it looks like once you're live.

It works by reading directly from the internal performance endpoints already built into the [Code Capsules WordPress hosting](https://docs.codecapsules.io/products/wordpress-capsule/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor) image (PHP-FPM's status page and nginx's connection status). Those endpoints are bound to the capsule's own loopback interface and are not reachable from the public internet — this plugin can read them only because it runs as PHP inside that same container. It does not affect page load performance for your visitors and does not touch the public request path.

**What you get:**

* A live health summary — is your site keeping up, or under pressure?
* Worker pool status: how many PHP workers are busy right now, measured against the real ceiling your capsule was sized to
* How close you are to the point where new visitors get turned away, instead of silently queued
* How much of your traffic is answered from the page cache without waking PHP at all
* A capacity panel that names which limit is holding you back — CPU or memory — so you know which upgrade would actually help
* Page build time, with history across 5 minutes, 30 minutes, 1 hour, 1 week, and 2 weeks
* A plain-language "what this means" explanation of your current numbers — no Prometheus/Grafana experience required
* Per-worker detail for spotting a worker stuck on a slow plugin or theme

**A note on history:** the 1 week / 2 week charts are built from samples taken roughly every minute via WP-Cron. If WP-Cron isn't running reliably on your site (for example, if you've disabled it site-wide with no alternative trigger configured), history will have gaps — the chart tells you when this is happening rather than silently showing incomplete data as if it were complete.

= Why is this a WordPress hosting monitor plugin instead of a generic one? =

Most "site health" plugins can only measure what PHP itself can see — page generation time from the inside. They can't tell you how many workers are free, whether the web server has visitors queued, or how close you are to your hosting plan's ceiling, because that data lives outside PHP entirely, in the web server and process manager. This plugin can show it because [Code Capsules](https://codecapsules.io/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor) deliberately exposes it, safely, from inside your own container.

== Frequently Asked Questions ==

= Does this plugin send any data externally? =

No. Every request this plugin makes stays on the same machine — it talks only to `127.0.0.1`, the capsule's own loopback interface. Nothing is sent to Code Capsules, to this plugin's author, or to any third party.

= Does this slow my site down? =

No. The plugin only runs when you're viewing its admin page. It never runs on the public-facing pages your visitors see.

= Why don't I see any data? =

Live data requires hosting on a Code Capsules WordPress Capsule using an image version that includes the internal metrics endpoints. On any other host — or an older image version — the plugin shows a notice instead of live data. This is expected and not an error.

= Who can see this data? =

Only users with the `manage_options` capability (typically site administrators). The underlying data can include recently-requested page paths, so it's kept behind the same permission that guards the rest of wp-admin's sensitive settings.

= Does this replace the Code Capsules dashboard? =

No — the [Code Capsules dashboard](https://codecapsules.io/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor) is the primary place to manage your capsule (scaling, deploys, domains, and more). This plugin is a lightweight, in-wp-admin view of live performance data for day-to-day troubleshooting.

= What is a "PHP worker" and why does the count matter? =

Each PHP-FPM worker can build one page at a time. If your ceiling is 8 workers, your site can build 8 pages simultaneously. Watching how many are busy (and for how long) is one of the earliest warning signs of a site outgrowing its hosting plan, well before visitors start seeing timeouts.

= Why does the number of worker tiles keep changing? =

Your capsule starts PHP workers as traffic arrives and stops them again when things go quiet, so the number currently running moves up and down on its own. That is normal and healthy. What matters is the number busy compared with your *ceiling*, which is the figure the plugin shows you — it does not change unless your capsule is resized.

= What happens when my site runs out of capacity? =

Rather than letting hundreds of visitors queue up behind a full worker pool — which makes everyone wait minutes for a page — your capsule stops admitting new PHP requests past a set limit and answers with a short "try again shortly" page. That keeps the site responsive for everyone already being served, and lets it recover quickly once the spike passes. The "Requests in flight" tile shows how close you are to that limit.

= How is this different from Query Monitor or other debugging plugins? =

Debugging plugins like Query Monitor show you what's slow *inside* a single page load (queries, hooks, memory). This plugin shows the *pool*-level view across all visitors at once — worker saturation, queueing, and build-time trends over time. The two are complementary, not competing.

= Can I use this on WP Engine, Kinsta, Pantheon, or my own server? =

You can install it anywhere — it's free and open source — but live data only renders on a [Code Capsules WordPress Capsule](https://docs.codecapsules.io/products/wordpress-capsule/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor), because that's the only environment currently exposing this data safely to a plugin. Elsewhere, it shows an explanatory notice instead of live data.

== Installation ==

1. Search for **Code Capsules Performance Monitor** from **Plugins → Add New** in your WordPress admin, or install and activate the plugin through the WordPress plugins screen, or upload it to `/wp-content/plugins/`.
2. Go to **Code Capsules** in your wp-admin menu.
3. If you're hosted on a [Code Capsules WordPress Capsule](https://codecapsules.io/?utm_source=wordpress-org&utm_medium=plugin-readme&utm_campaign=code-capsules-performance-monitor), live data appears automatically. Otherwise you'll see a notice explaining why, with a link to learn more.

== Screenshots ==

1. The live health summary, stat tiles, and worker pool grid — a healthy site with headroom to spare.
2. The same view under load — the health banner, stat tiles, and "what this means" insights automatically reflect a busy pool.
3. The request-time breakdown and per-worker detail table, for tracking down exactly which worker (and which request) is slow.

== Changelog ==

= 0.2.0 =
* Fixed: the busy-worker figure was measured against the number of PHP workers running at that instant rather than against the pool's ceiling. Because the pool grows and shrinks with traffic, a quiet site could report 100% and "At capacity" while it still had most of its capacity unused.
* Added: a capacity panel showing the worker ceiling, the admission limit, the capsule's memory and CPU, and which of the two is actually capping the worker count.
* Added: a "Traffic right now" tile with requests per second and roughly how much of it is answered without PHP.
* Added: page cache status, and a warning when it is switched off.
* Added: a warning when the worker pool has hit its ceiling since it started, and when slow requests have been logged.
* Added: a check for autoloaded options, a common cause of slow page builds that site owners can act on.
* Changed: "Visitors waiting" is now "Requests in flight", measured against the admission limit. The old tile read from a queue the hosting runtime no longer uses, so it showed 0 even on a site that was turning visitors away.
* Changed: the request-flow diagram now shows the page cache and the admission limit, which is where requests actually stop short of a PHP worker.
* Changed: when the chart has gaps, the notice now says why, based on the capsule's own scheduled-task status.

= 0.1.1 =
* Tested against WordPress 7.2. No functional changes.

= 0.1.0 =
* Initial release: live worker/connection status, 5-range history chart, plain-language insights, per-worker detail table.

== Upgrade Notice ==

= 0.2.0 =
Fixes a misleading busy-worker figure that could report "At capacity" on a site with plenty of headroom, and adds capacity, page cache and traffic panels.

= 0.1.1 =
Compatibility release: tested against WordPress 7.2. No functional changes.
