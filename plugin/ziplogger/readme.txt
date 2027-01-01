=== Vanraso: Monitoring & Session Replay ===
Contributors: vanraso
Tags: error monitoring, logging, analytics, session replay, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Error monitoring, analytics, masked session replay, tracing and WooCommerce events for Vanraso. Every module is off until you turn it on.

== Description ==

Vanraso connects your WordPress site to [Vanraso](https://vanraso.com/). It sends what you choose to your Vanraso workspace, in the background, without ever making a visitor's page wait for it.

Vanraso was called ZipLogger until December 2026. It is the same service and the same plugin: your keys, settings and code stay as they are. The service address is now `https://app.vanraso.com`: if your site has a Content Security Policy or a firewall that lists `app.ziplogger.ai`, add the new address to it.

**Nothing is collected or sent until you enter an API key and switch a module on. Activating the plugin, or switching on one module, never switches on another.**

= Modules (each has its own switch, sampling and consent policy) =

* **Server logs**: PHP warnings, uncaught exceptions and fatal errors (without changing how PHP or WordPress report them), plus optional plugin/theme changes, update outcomes, failed logins (no user names, no IP addresses) and failing or slow outbound HTTP calls. A developer API: `ziplogger_log()`.
* **Browser monitoring**: JavaScript errors, unhandled promise rejections, failing and slow requests, page-load timing and Core Web Vitals, sent straight from the visitor's browser. Sanitized in the browser: no query strings, no request bodies, no cookies or authorization headers.
* **Analytics**: page views, client-side navigation, interactions you allowlist, custom events (`ZipLoggerWP.track()` in JavaScript, `ziplogger_track()` in PHP) and optional pseudonymous identification of signed-in users. Off until the visitor consents, by default.
* **Session replay**: masked recordings of a sample of sessions. All text and all inputs are masked by default; password and payment fields, address blocks, and the login, account, cart and checkout pages are never recorded; administrators and editors are excluded. Consent-aware, with duration and size limits.
* **Tracing**: request spans, outbound HTTP spans and optional browser-to-server correlation using W3C Trace Context, with parent-aware sampling. Trace headers go only to your own site and to hosts you list.
* **WooCommerce**: product views, cart changes and checkout start from the browser; **authoritative** order created, payment completed or failed, status changed and refund events from the server, with exact amounts in the currency's minor units and opaque order references. Works with the classic and block checkouts and with High-Performance Order Storage. A thank-you page is never treated as proof of payment.
* **Agent Detection**: tells people apart from AI agents, headless browsers and scripts, from timing statistics of pointer and key use measured in the browser (never positions, typed text or form values). Optional **protection** checks a signed verification token on the server and can challenge or block automated traffic on sign-in, registration, comments, WooCommerce checkout, add-to-cart and account forms, anonymous AJAX and REST API writes. Monitor mode first; search engines are never blocked.
* **Dashboard** (Settings, Vanraso): what is on and why something is blocked, delivery health, and, with an optional read-only key, recent errors, trends, Core Web Vitals, request statistics and traces read back from Vanraso, on the server only.

= Built to be safe on a real site =

* A bounded database queue, batched background delivery, retries with backoff and jitter, `Retry-After` support and idempotent retries. If Vanraso is unreachable your site is unaffected.
* Separate credentials: a server key, a public **ingestion-only** browser key, and an optional read key that never leaves the server. The plugin refuses to use one key for two purposes.
* Consent: the WordPress Consent API, a filter for consent managers, or a JavaScript API. Do Not Track and Global Privacy Control are honoured for analytics and replay. Withdrawing consent stops collection and discards what was not yet sent.
* Cache-safe: page caches and CDNs can store your pages; identifiers are created in the browser, never in the HTML.
* Multisite: activate on single sites or for the whole network. Each site keeps its own settings, queue and schedule.

= External services =

**This plugin is a connector for an external software-as-a-service (SaaS) platform, Vanraso (https://vanraso.com/). A Vanraso account is required.** The plugin sends data only to the Vanraso workspace that your API keys belong to, and it does nothing at all until you add a key and switch a module on. Vanraso has a free plan and optional paid plans (https://vanraso.com/pricing). The service is operated by Vanraso: [Terms of Service](https://vanraso.com/terms), [Privacy Policy](https://vanraso.com/privacy).

The service address is `https://app.vanraso.com` unless you enter your own (self-hosted Vanraso). What is sent, by whom and when, for each module (a module sends nothing unless you switch it on; the consent-gated ones send nothing until the visitor has consented, unless you chose otherwise):

* **Connection test** (the "Send test event" button, `wp ziplogger test`): one test message from your server, with the site's host name and the WordPress, PHP and plugin versions.
* **Server logs** (from your web server, in the background, with your server key): PHP warnings, uncaught exceptions and fatal errors: the message, severity, time, a file path relative to WordPress, a stack trace without function arguments, the site's host name, an identifier of the request, and the WordPress, PHP and plugin versions. Optional collectors add plugin and theme changes, update results, failed-login reason codes (never user names, passwords or IP addresses) and failing outbound HTTP calls (host, method, status and duration only). Passwords, keys, tokens, cookies and request contents are removed before sending (best effort).
* **Server events** (from your web server, with your server key): if the WooCommerce module is on, order created, payment completed or failed, status changed and refunded: the amount and currency, number of items, product identifiers or SKUs (your choice), payment method identifier, how the order was created, whether the customer was a guest, and a reference that is not the order number. Never names, addresses, email addresses, phone numbers, order keys or payment details. Custom events that your own code sends with ziplogger_track().
* **Tracing** (from your web server, with your server key; and from the browser if you enable that): request spans with the method, a route name (never the URL), status, duration, number of database queries and memory use, and outbound request spans with host, method, status and duration.
* **Slow SQL queries** (part of tracing, with your server key): database queries slower than your threshold and query shapes a request repeats many times, with their duration, the plugin or theme that ran them, the route, the database type and version, and the active theme. SQL text follows the setting of your Vanraso environment: until Vanraso reports that it keeps full statements, every value in a statement is replaced with `?` on your site before anything is sent. Query parameters are never sent.
* **Browser monitoring** (sent by the visitor's browser with your browser key, on the visitor's pages): JavaScript errors and failing or slow requests (sanitized message and stack; the page path without its query string; the host, method, status and duration of requests), page-load timing and Core Web Vitals. Nothing is stored on the visitor's device.
* **Analytics** (sent by the visitor's browser, by default only after the visitor consents): page views (the path and, on the page a visitor lands on, the link's `utm_*` campaign tags; never the rest of the query string), client-side navigation, the interactions you allowlist and custom events, tied together by a random identifier stored in the visitor's browser. Optionally a one-way pseudonym of a signed-in user.
* **Session replay** (sent by the visitor's browser, only for a sample of sessions and only after the visitor consents): a recording of the page in which all text and form fields are masked; payment and password fields, and the sign-in, account, cart and checkout pages, are never recorded.
* **Agent Detection** (sent by the visitor's browser with your browser key, under the "browser" consent category): timing statistics of pointer movement, scrolling and key presses, with the user agent and the page path; never positions, typed text, passwords, payment details or form values. A visitor recognised as a person gets a short-lived signed token in a first-party cookie. **Protection** (from your web server, with your Bot Protection key): the protection policy is fetched once a minute, and counts and samples of decisions (path, method, outcome, reason, category; no IP addresses, cookies or form contents) are reported once a minute.
* **Dashboard** (your web server asks Vanraso, with your read key, only for administrators): recent errors, trends, Core Web Vitals, request statistics and traces of your own site, for display in the WordPress admin.

Browser-side data is sent directly from the visitor's browser to Vanraso, so Vanraso's servers receive the visitor's IP address and browser details (such as the user agent) with each request, as any website does. For usage events, Vanraso uses the IP address only to work out an approximate location (country, region, city) and the browser details to record browser, operating system and device type; the IP address is not stored with the event.

Each module's settings screen lists exactly what it collects. The complete data-flow description, the list of cookies and browser storage used, and a template for your privacy notice are in `docs/PRIVACY.md`. The plugin also adds suggested text to your site's privacy policy (Settings, Privacy in the WordPress admin), describing only the modules you have switched on.

= Bundled software =

The browser scripts bundle: the Vanraso browser client (`@ziplogger/browser`, MIT), rrweb's recorder (`@rrweb/record` and its bundled dependencies, MIT) and Google's web-vitals library (Apache-2.0). Exact versions and licence texts are in `assets/js/manifest.json` and `assets/js/THIRD-PARTY-LICENSES.txt`. The readable sources and the build instructions are in the `frontend` directory of the public source repository, https://github.com/ziploggerhq/ziplogger-wordpress (see also `docs/SOURCE.md`).

== Installation ==

1. In WordPress, go to Plugins, Add New, search for "Vanraso", then install and activate "Vanraso: Monitoring & Session Replay". (Or upload the plugin ZIP under Plugins, Add New, Upload Plugin.)
2. Go to Settings, Vanraso, Connection and paste a server API key (created in Vanraso under Settings, API keys). Add a browser key (ingestion only) for browser modules, and optionally a read key for live dashboard panels.
3. Press "Send test event".
4. Switch on the modules you want, each on its own tab, and review "Privacy and consent".

Keys can also be set in `wp-config.php` (`ZIPLOGGER_API_KEY`, `ZIPLOGGER_BROWSER_KEY`, `ZIPLOGGER_READ_KEY`, `ZIPLOGGER_BOTPROTECT_KEY`). See `docs/SETUP.md`.

== Frequently Asked Questions ==

= Do I need a Vanraso account? =

Yes. The plugin sends what you choose to your own Vanraso workspace, and the API keys it needs are created there (Settings, API keys, in Vanraso). Without a key it does nothing at all. Sign up and see the plans at https://vanraso.com/.

= Does it slow my site down? =

Server side, nothing is sent during a request: events are written to your database in one insert at shutdown, and a background job (WP-Cron) delivers them. In the browser there is one deferred script (about 23 KB compressed); the session-replay recorder (about 23 KB compressed) loads only for sessions that are recorded. Measured overhead for each module is in `docs/PERFORMANCE.md` of the public source repository (https://github.com/ziploggerhq/ziplogger-wordpress).

= Delivery depends on WP-Cron. What if my site has little traffic, or WP-Cron is disabled? =

The dashboard says when delivery is overdue and whether `DISABLE_WP_CRON` is set. Use a system cron (`wp ziplogger flush` or `wp cron event run --due-now`). See `docs/CRON.md`.

= What if Vanraso is unreachable? =

Your site is unaffected. Events wait in the local queue, are retried with increasing delays, and are dropped (and counted) after 48 hours or when the queue is full. Browser telemetry is dropped after a few retries.

= Is analytics or replay compliant with GDPR/ePrivacy? =

The plugin gives you the controls (consent gating, masking, exclusions, retention) and documents exactly what is collected. Whether your use is lawful is for you and your advisers to decide.

= Does slow query monitoring send my SQL statements? =

Only what your Vanraso environment's "SQL text in traces" setting allows, which a workspace administrator chooses in Vanraso (Off by default). Until Vanraso has reported that setting, and whenever it is Off or Normalized, the plugin replaces every value in a statement (numbers, strings, lists) with `?` on your site, so no values leave it; statements it cannot normalize with certainty are sent without text. Only with Full are statements sent as run (up to 8,000 bytes). The setting is shown read-only under Tracing, Slow SQL queries. Details: `docs/SLOW-QUERIES.md` in the public source repository.

= Does it record passwords or payment details? =

No. Password, one-time-code and payment fields are never recorded in replays, and no form contents, request bodies, cookies or authorization headers are collected anywhere. Payment iframes are cross-origin, which browsers do not allow any script to record.

= Does it work with page caches, CDNs and optimization plugins? =

Yes: the page carries no visitor-specific data. Optimization plugins are asked (through attributes on the script tag) not to delay or combine it; see `docs/TROUBLESHOOTING.md`.

= Can it block AI agents and bots? =

Yes, with Agent Detection (new in 1.3.0, off by default). Detection runs in the browser and labels each visit as person, bot or unknown in Vanraso. Protection, with a Bot Protection key, checks a short-lived signed token on your server on sign-in, registration, comments, WooCommerce checkout, add-to-cart and account forms, anonymous AJAX and REST API writes. Plain page views are never challenged by the plugin's own rule, so page caches keep working. Start in Monitor mode, which blocks nothing and counts what would have happened, then switch to Enforce. Search engines, link previews and uptime monitors are never blocked, signed-in users are not checked by default and administrators never are. If Vanraso cannot be reached, visitors are let through by default. See `docs/AGENT-DETECTION.md`.

= What does Agent Detection collect? =

Only timing statistics of pointer movement, scrolling and key presses (intervals and their spread), with the browser's user agent and the page path. Never pointer positions, what was typed, passwords, payment details or form values; password fields and WooCommerce payment areas are not measured at all. It follows the "browser" consent category.

= Does it work on multisite? =

Yes. Activate it on single sites, or for the whole network: the sites that exist are set up when you activate (the first 200 of a very large network; any other site is set up on its first request), and sites created later are set up when they are created. Each site keeps its own settings, queue, schedule and keys. Keys defined in wp-config.php (ZIPLOGGER_API_KEY and the others) apply to every site of the network.

= What does it not do? =

It does not capture PHP errors when the request never reaches PHP (a page served by a full-page cache), does not read product analytics or replays back into WordPress (the dashboard links into Vanraso for those), and cannot recall data already sent. See `docs/LIMITATIONS.md` in the public source repository (https://github.com/ziploggerhq/ziplogger-wordpress).

= Which languages does it speak? =

The settings screen, notices and WP-CLI messages are translated into Chinese (China), Dutch, French, German, Hebrew, Italian, Japanese, Polish, Portuguese (Brazil), Russian, Spanish (Spain) and Turkish, and follow your profile language in WordPress. The translations ship inside the plugin; a language pack from translate.wordpress.org replaces the bundled one when your site has it. Corrections are welcome on translate.wordpress.org or in the public source repository.

= Where is the documentation? =

At https://wordpress.vanraso.com/docs/ : the setup guide, what to do when the key or endpoint changes, reliable delivery on low-traffic sites and answers to common questions. https://wordpress.vanraso.com/demo/ is a demo shop that shows what each module records at every step of a visit.

= A log was delivered but I cannot find it in Vanraso. Why? =

If you created a drop rule in Vanraso (Log processing), logs that match it are received and then discarded there, on purpose: they are not stored and not billed. The Diagnostics tab counts them next to Delivered as "not stored", and "Send test event" tells you when a rule dropped the test event. Error and fatal logs are never dropped by such a rule.

== Screenshots ==

1. Overview: delivery health at a glance, and the latest server errors read back from your Vanraso workspace (with an optional read key).
2. Browser monitoring: recent JavaScript errors, failed browser requests per hour and Core Web Vitals at the 75th percentile.
3. Tracing: sampled server requests, how many failed, p95 latency and links to recent traces.
4. Server logs: exactly what is collected, the minimum severity and each optional collector with its own switch.
5. Session replay: sampling and masking. Input values are always masked, and admin, login, cart and checkout pages are never recorded.
6. Privacy and consent: the identifiers each feature uses, and a consent policy for each category.
7. Connection: three separate keys (server, browser and an optional read key), each of which can also be set in wp-config.php.

== Changelog ==

= 1.4.1 =
* The plugin's site is now https://wordpress.vanraso.com/. Links to ziplogger.dev lead to the same pages there.

= 1.4.0 =
* ZipLogger is now Vanraso. The plugin has the new name, colours, pictures and links, in all 12 bundled languages. Your settings, keys, hooks and saved data stay as they are, and nothing has to be set up again.
* The default endpoint is now `https://app.vanraso.com`. It is the same service as `https://app.ziplogger.ai`, which keeps working. Data that was waiting to be sent when you update is still delivered. If your firewall allows only listed addresses, allow the new one too, or enter the former address under Connection.

= 1.3.8 =
* Analytics: the page view of the page a visitor lands on now carries the link's five campaign tags (`utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`), so Vanraso's Traffic page shows which newsletter, post or ad brought the visit. Nothing else from the query string is sent, and the tags are scrubbed like every other value.

= 1.3.7 =
* Analytics: a visitor who opens another page of your site through a link (a whole page load, not client-side navigation) is now reported as moving inside the site, not as a new direct visit. Vanraso's Traffic page counts only real arrivals. The referring page's path is still never sent.

= 1.3.6 =
* When a request from inside a page is blocked (AJAX, REST, the block checkout), the visitor sees Vanraso's popup with a button to verify and come back to the same page. Its texts, colours and logo are set in Vanraso, next to the block page.
* The plugin's own short block message is gone: the same popup opens when a page cache answers instead of the block page.
* WooCommerce classic checkout: the notice for a blocked order now has the "Verify now" link too.

= 1.3.5 =
* Translations: the Agent Detection help texts changed in 1.3.3 are now translated in all 12 bundled languages.
* No setting, collected data or behaviour changes.

= 1.3.4 =
* Successful human verification clears the prior bot block and starts a fresh detection session. A new bot verdict can block the visit again.
* After WordPress confirms a bot block on an open page, the browser opens the configured block page. If a page cache answers with the normal page instead, a short block message is shown.

= 1.3.3 =
* Agent Detection now keeps a tab-scoped security session when analytics and replay are off. A signed bot verdict takes precedence over an earlier human verification. In Enforce mode, the detector checks the open page with WordPress and displays a block when the server denies access.

= 1.3.2 =
* Fixed (Agent Detection): the public site key (zbs_...) was accepted as the Bot Protection key, and the site then stayed unprotected without saying so. It is now refused, with an explanation of which key to use. The same goes for anything that does not look like a Vanraso API key.
* A new Bot Protection key is checked with Vanraso before it is saved. A key that Vanraso refuses, or that cannot be checked right now, never replaces a key that works.
* The Agent Detection tab now always says whether Bot Protection is working, in Monitor mode, switched off, or switched on but not working, and why. While it is switched on but not working, every Vanraso tab shows the reason and how to fix it. The message stays until it is fixed.
* Saving the settings without a key no longer switches Protection off silently. Protection, and every other module that is on, stays as you set it while its key is missing, and is shown as not running.
* Ticking "Remove the saved key" while pasting a new key now replaces the key; before, the new key was ignored.
* Agent Detection checks visitors sooner: the first report is sent half a second after the page opens, so the check happens at the observation window set in Vanraso.
* Fixed (Agent Detection): with two tabs open, a tab that was not classified yet could replace the result of the other one, so a detected bot was let in again. The bundled Vanraso browser SDK is now 0.10.2.
* Existing settings and working keys are kept on upgrade. If the site key was saved by mistake, the settings screen now tells you.

= 1.3.1 =
* Security (Agent Detection): writing a protected address differently (an encoded slash, "..", ";x=1", "/index.php/" in front, a very long path) no longer gets around a path rule set in Vanraso. Every way the site could read the address is checked and the strictest answer applies; an excluded path is left alone only when every reading of it is excluded.
* Security (Agent Detection): adding "rest_route" to a sign-in, comment or cart address no longer skips the check, and a REST API write is checked however its address is written.
* A POST that asks to be handled as PUT, PATCH or DELETE (the X-HTTP-Method-Override header or a _method field) also comes under the rules for that method.
* An exclusion for a file type, such as "/**.js", now covers viewing such files only, not form submissions.
* When DNS gives no answer while a search engine is being confirmed, it is asked again after a minute instead of 30 minutes.

= 1.3.0 =
* New: Agent Detection (Settings, Vanraso, Agent Detection), off by default. Detection runs in the visitor's browser and tells people apart from AI agents, headless browsers and scripts, from timing statistics of pointer and key use only (never positions, typed text, passwords, payment details or form values). It follows the "browser" consent category, and the detector is a separate script loaded only where detection runs.
* New: optional protection with a Bot Protection key. The server checks Vanraso's signed verification token locally (no request to Vanraso on the visitor's request path) on sign-in, registration and password reset, comments, WooCommerce checkout (classic and block), add-to-cart and account forms, AJAX for visitors who are not signed in, and REST API writes, plus any path rules set in Vanraso. Plain page views are never covered by the local rule.
* Monitor mode (the default) blocks nothing and counts what would have happened. Enforce mode challenges unverified visitors (redirect to Vanraso's verification page, a JSON 401 for AJAX and REST, WooCommerce's own error at checkout) and blocks the categories you select: "Block AI agents" and "Block scripted automation". Search engines, link previews and uptime monitors are never blocked; crawler claims are confirmed by DNS.
* Signed-in users are not checked by default, administrators never are, and paths can be excluded. If Vanraso cannot be reached, visitors are let through by default (fail open). Every challenge and block is sent with Cache-Control: no-store. Emergency switch: ZIPLOGGER_DISABLE_AGENT_PROTECTION in wp-config.php.
* The Bot Protection key is write-only in the settings screen and is never printed in a page, a script, the Diagnostics report or a log. Status, the observation window set in Vanraso, 24-hour decision counts and a "Test connection" button are on the Agent Detection and Diagnostics tabs.
* Updated the bundled Vanraso browser SDK to 0.10.0.
* Existing settings are kept on upgrade; nothing changes until Agent Detection is switched on.

= 1.2.0 =
* Translations: the settings screen, admin notices and WP-CLI messages now ship in 12 languages: Chinese (China), Dutch, French, German, Hebrew, Italian, Japanese, Polish, Portuguese (Brazil), Russian, Spanish (Spain) and Turkish. WordPress shows them in each user's profile language; a language pack from translate.wordpress.org takes precedence when one is installed.
* The translation template is up to date with the strings added in 1.1.0.
* No setting, collected data or behaviour changes.

= 1.1.2 =
* The plugin is now called "Vanraso: Monitoring & Session Replay". Only the name changes: no setting, collected data or behaviour changes.

= 1.1.1 =
* The settings screen now uses the look of the Vanraso application: a header with the logo and the plugin version, underlined tabs, card-style panels and tables, state pills for the modules on the Overview tab, and the Vanraso colours on buttons, checkboxes and focus outlines. Only this screen changes; the rest of the WordPress admin is untouched.
* No setting, collected data or behaviour changes.

= 1.1.0 =
* Slow SQL queries: queries slower than a threshold (500 ms by default, "very slow" from 1,000 ms, at most 50 per request) are reported as database spans of the request, with their real duration, the plugin or theme that ran them, the route and, with WooCommerce, the shop operation (product, cart, checkout, order creation, order screens, Store API and REST). They appear in Vanraso under APM, Queries.
* Repeated query patterns: a query shape that one request runs 10 times or more, taking at least 20 ms together, is reported once, with its count and total time, so Vanraso can flag potential N+1 problems.
* SQL privacy: the plugin follows your Vanraso environment's "SQL text in traces" setting, shown read-only in the new Tracing section. Until Vanraso reports Full, values are replaced with `?` on your site before anything is sent.
* On for new installs; sites upgrading from 1.0.x keep it off until it is switched on under Tracing, Slow SQL queries. Requests with slow queries are sent whatever the trace sampling, and wp-admin requests with slow queries are sent even with "Skip wp-admin" on, so a slow order screen shows up. The plugin's own dashboard requests are still never traced.
* Timing uses WordPress's own query log (SAVEQUERIES). If your site does not define it, the plugin turns it on for the requests it observes and empties it as it goes; a site that sets it to false is respected.

= 1.0.2 =
* Session replay no longer skips pages. When a visitor clicked through to another page, the recording of the page they left was often cut off, because the browser cancels unfinished uploads on navigation. Unsent parts are now kept in the tab's session storage and sent by the next page. Withdrawing replay consent deletes them.
* WooCommerce: adding a product from its own product page no longer counts a second `product_viewed` when the page reloads.
* Tracing: new "Skip wp-admin" option, on by default. wp-admin screens, the admin heartbeat, and AJAX and REST calls made from wp-admin are no longer traced, so traces show what visitors do. The plugin's own dashboard requests are never traced.
* Analytics: new "Browser RUM" option, off by default. It fills Vanraso's Browser RUM page with page loads, Core Web Vitals, request timings, the slowest page assets and main-thread blocking. It is sent as analytics events and needs analytics consent.
* Updated the bundled Vanraso browser SDK to 0.8.0 and web-vitals to 6.2.3.
* The settings screen shows the Vanraso logo next to its title.
* The browser script reports its real version: 1.0.1 still said 1.0.0 in `ZipLoggerWP.status()` and the `ziplogger:ready` event.

= 1.0.1 =
* Logs that a drop rule in your Vanraso workspace discards are now counted: Diagnostics and the Overview show them as "not stored" next to Delivered, and "Send test event" says so when a rule dropped the test event. WP-CLI: `wp ziplogger status` has the count and `wp ziplogger test` warns the same way.
* Documentation moved to https://ziplogger.dev/docs/ : linked from the settings screen and from the Plugins screen, together with the demo shop.
* Plugin URI now points to https://ziplogger.dev/plugin/.

= 1.0.0 =
* First release: server logs, browser monitoring, analytics, session replay, tracing, WooCommerce events and a dashboard, all opt-in.

== Upgrade Notice ==

= 1.3.3 =
Update if you use Agent Detection. Purge cached HTML and scripts after updating so visitors receive the new detector integration.

= 1.3.2 =
If you use Bot Protection, update and open Settings, Vanraso: the plugin now tells you when a wrong or missing key leaves your site unprotected. Settings are kept.

= 1.3.1 =
Security fix for Agent Detection in Enforce mode: specially written addresses could get around protection. Update if you use it.

= 1.3.0 =
Adds Agent Detection: tell people apart from AI agents and bots, and optionally protect forms and APIs. Off by default; no existing setting changes.

= 1.2.0 =
The plugin's screens are now available in 12 more languages. No settings or behaviour change.

= 1.1.2 =
The plugin has a shorter name, "Vanraso: Monitoring & Session Replay". Nothing else changes.

= 1.1.1 =
The settings screen has a new look that matches the Vanraso application. No settings or behaviour change.

= 1.1.0 =
New: slow SQL query and N+1 monitoring under Tracing (off for existing sites until you switch it on). SQL values stay on your site unless your Vanraso environment keeps full statements.

= 1.0.2 =
Session replay no longer loses pages on navigation, no duplicate product views after add-to-cart, wp-admin is no longer traced (new "Skip wp-admin" option, on), and an optional Browser RUM switch.

= 1.0.1 =
Shows logs discarded by a Vanraso drop rule, and links the documentation at ziplogger.dev. No settings change.

= 1.0.0 =
First release.
