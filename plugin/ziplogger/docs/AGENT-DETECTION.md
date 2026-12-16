# Agent Detection

Settings, ZipLogger, **Agent Detection** (new in 1.3.0). Off by default; nothing on this page changes anything until you switch it on.

Agent Detection has two parts that you switch on separately:

| Part | Runs where | Needs | Does |
| --- | --- | --- | --- |
| **Detection** | In the visitor's browser | The browser key (Connection tab) and the `browser` consent category | Measures how the pointer, scrolling and keys are used and asks ZipLogger whether a person, a bot or an AI agent is at the keyboard. Sessions, logs and replays in ZipLogger get the label. A visitor classified as a person gets a short-lived signed token. It never blocks anything on its own. |
| **Protection** | On your web server, in PHP | A **Bot Protection key** (this tab) and PHP's OpenSSL extension | Checks the verification token on the forms and APIs that bots abuse, and records, challenges or blocks automated traffic, depending on the mode. |

Use them together: detection gives people their token, and protection checks it. Protection without detection challenges every visitor on a protected surface, because nobody has a token.

## What is protected

The plugin adds one local rule, **WordPress forms and APIs**, for these requests only:

* sign-in, registration and password reset (`wp-login.php` form submissions);
* comments (`wp-comments-post.php`);
* WooCommerce: checkout (classic `wc-ajax=checkout` and the block checkout's Store API), add-to-cart (the form, the `add-to-cart` link and `wc-ajax=add_to_cart`), and the account forms (login, registration, lost password, account details and addresses);
* `admin-ajax.php` for visitors who are not signed in (except the plugin's own `ziplogger_context` request);
* REST API writes (`POST`, `PUT`, `PATCH`, `DELETE`).

The local rule also covers page views (`GET` and `HEAD`) when WordPress verifies a signed bot token in the separate bot cookie. Rules you create in ZipLogger (Bot Protection, Rules) are applied as well, by path, and can cover pages too. When both apply, the rule from ZipLogger wins.

Not covered: WP-CLI, WP-Cron, XML-RPC, the WordPress admin (except AJAX), `favicon.ico` and `robots.txt`.

## Who is never checked

* **Signed-in users**, by default ("Never check signed-in users"). **Administrators are never checked**, whatever that switch says, so you cannot lock yourself out.
* **Paths you exclude** ("Never check these paths", one per line, `*` matches within one path segment and `**` anything, for example `/webhooks/**`). Excluded paths are also never observed by the browser detector. Exclusions set in ZipLogger apply too. An excluded path is never checked, and no DNS lookup is made for it. An address that can be read in more than one way (`/webhooks/..%2Fcheckout`) is excluded only when every reading is. An exclusion for a file type (`/**.js`) covers `GET` and `HEAD` only.
* **Search engines, link previews and uptime monitors.** Neither category switch ever blocks them. Their identity is confirmed by reverse and forward DNS (Googlebot must resolve to `googlebot.com` or `google.com`, for example) before they are let through. The lookup is cached for 12 hours. Turn it off with `add_filter( 'ziplogger_agents_verify_crawlers', '__return_false' );`, and a claimed crawler is then treated like any other client.
* **Trusted automation** declared in ZipLogger (an allowlisted user agent from an allowlisted network), exactly as the ZipLogger middlewares for Node.js and .NET do it.

## Monitor before you enforce

1. Switch on **Detection**, and leave it running for a few days so that returning visitors have tokens.
2. Switch on **Protection** in **Monitor** mode (the default). Nothing is blocked. Each decision is counted as *would challenge* or *would block*, shown under **Agent Detection status** ("Decisions, last 24 hours"), and reported to ZipLogger once a minute.
3. Look at what would have happened. If people would have been challenged, check that detection runs on those pages (see Troubleshooting), add exclusions, or lower "Human score needed".
4. Switch to **Enforce**.

In **Monitor** mode, rules from ZipLogger are monitored too, even ones set to enforce there. The plugin's mode is the upper limit.

### The two category switches

| Switch | Blocks (in Enforce mode) |
| --- | --- |
| Block AI agents | `ai_crawler` (GPTBot, ClaudeBot, PerplexityBot and others) and `automated_browser` (headless and remote-controlled browsers) |
| Block scripted automation | `scraper` and `unknown_automation` (scripts, HTTP libraries, unidentified tools) |

A visitor who holds a valid token whose category you did not select is let through. Without a token, the rule decides: unknown visitors are asked to verify.

## What a blocked or challenged visitor sees

| Request | Challenge | Block |
| --- | --- | --- |
| Page (`GET`) | `302` to ZipLogger's verification page, which returns to the same address | `403` page (the block page from ZipLogger, or a plain one) |
| Form submission (`POST` of a normal form) | `303` to the verification page, which returns to the page the form was on | `403` page |
| AJAX or REST | `401` JSON `{"error":"bot_verification_required","verifyUrl":"..."}` with a `WWW-Authenticate` header | `403` JSON |
| WooCommerce checkout (`wc-ajax=checkout`) | WooCommerce's own failure response, with a link to verify, so the checkout shows the message in place | the same |

An AJAX or REST refusal also opens ZipLogger's popup, with a button to verify and come back to the same page. Set its texts, colours and logo in ZipLogger: Bots, Protection, Block page & popup. The same screen switches it off.

Every challenge, block and `503` response is sent with `Cache-Control: no-store`, so a page cache or CDN never stores it. The block page also carries `X-Content-Type-Options: nosniff` and a strict Content-Security-Policy.

When the verification page sends the visitor back with a token, the plugin checks the token, stores it in a first-party cookie (`HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS), and redirects to the same address without the token. Only a valid token for a person is stored. The redirect always stays on your own site.

**Allowed origins:** ZipLogger's verification page only returns visitors to origins listed for the site in ZipLogger (Bot Protection, Sites, allowed origins). Add your WordPress address, for example `https://shop.example.com`, there, or verified visitors are not sent back.

## Is it working?

The top of the Agent Detection tab always shows what protection is doing now, not what was last saved:

| Message | Meaning |
| --- | --- |
| Working | A usable key, rules that ZipLogger confirmed recently, Enforce mode. |
| Working in Monitor mode | The same, but nothing is blocked. |
| Switched off in these settings | You switched it off. |
| Switched on but **not working** | The key is missing, is the wrong kind or is refused by ZipLogger; or ZipLogger has not confirmed the rules recently, Bot Protection is off in ZipLogger, OpenSSL is missing, or the emergency switch is set. The message gives the reason and the fix, appears on every ZipLogger tab, and goes away only when the cause does. |

Removing the key, or saving without one, does not change the Protection switch. The site is shown as not protected until there is a working key, and then protection resumes with the same settings. If ZipLogger cannot be reached while you replace a working key, the working key is kept.

Versions before 1.3.2 accepted the site key as the Bot Protection key. After the update such a site shows the message above; paste the right key and save. A site set to fail closed keeps refusing unverified visitors until then.

## If ZipLogger cannot be reached

The plugin never asks ZipLogger anything while it serves a request. It keeps a copy of the protection policy, refreshed in the background (WP-Cron, once a minute, with an `If-None-Match` request so that an unchanged policy costs one empty response), and checks tokens locally against the signing keys in that policy.

If the policy has not been confirmed by ZipLogger for a few minutes (by default three, at least one), or OpenSSL is missing, **verification counts as unavailable**. Then the fail mode decides:

* **Fail open** (default, recommended): unverified visitors are let through and the decision is counted as `fail_open`.
* **Fail closed**: unverified visitors get a `503` with `Retry-After`. A visitor with a valid token still passes.

The local rule uses the fail mode on this tab. Rules from ZipLogger carry their own.

If the plugin itself fails while deciding (a bug, a broken policy), the request is **always** let through and the error is shown under Agent Detection status.

**Emergency switch:** `define( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION', true );` in `wp-config.php` turns protection off at once, without the admin screen, for example if you locked out visitors. Detection keeps running.

## Privacy

Detection sends, from the visitor's browser to ZipLogger, with your browser key:

* **timing statistics** of pointer movement, scrolling, clicks and key presses: intervals, speeds and their spread, counted and summarized in the browser;
* the browser's user agent, the page path (without the query string), and a random session ID. With analytics and replay off, or after a visitor passes human verification, the detector uses its own tab-scoped `zl_agent_session` under browser consent.

It **never** sends pointer positions, what was typed, which keys were pressed, passwords, payment details or form values. It ignores password fields, the WooCommerce payment areas (classic checkout and block checkout) and any element you mark with `data-zl-no-track`.

Detection is in the `browser` consent category, like browser monitoring. With a consent policy of *required* for that category, nothing runs until the visitor consents, and withdrawing consent stops it.

When a visitor is verified as a person, the browser keeps the token in the cookie `__zl_bv` (first-party, `Path=/`, set by the browser script; set again as `HttpOnly` by the server after a challenge). The token is a signed statement from ZipLogger about this browser's classification. It expires within minutes and contains the classification, the category, a score, a random session id and a hash of the user agent: no name, no IP address, no personal data. A token is bound to the user agent (and, when sent in a header, to the session id), **not** to the device or the IP address. It is a short-lived proof of a recent classification, not an identity.

Protection sends, from your web server to ZipLogger, with the Bot Protection key, once a minute: counts of decisions by rule, method, outcome and reason; up to 200 sample decisions (time, path without the query string, method, outcome, reason, rule, category and token status); and up to 20 recent errors. No IP addresses, cookies, user agents or form contents.

The plugin adds a paragraph about Agent Detection to the suggested privacy-policy text (Settings, Privacy) when it is on. See also [PRIVACY.md](PRIVACY.md).

## Page caches and CDNs

* The browser configuration is the same for every visitor, contains no key that is secret and no per-visitor value, and is safe to cache.
* The detector itself (`assets/js/ziplogger-agents.min.js`) is loaded only on pages where detection runs, after the main script.
* Bypass caching for requests carrying the bot cookie (default `__zl_bv_bot`) and for checkout. Forward HEAD requests and the X-ZipLogger-Blocked response header. When an open page is blocked, the browser reloads it once with a unique `zl_blocked` parameter to get the block page; if a cache still answers with the normal page, ZipLogger's popup opens on the page instead.
* A page served from a page cache or CDN never reaches PHP, so **path rules from ZipLogger cannot apply to cached pages**. Exclude the pages you want ZipLogger rules to protect from the cache, or protect them at the CDN.
* Every challenge, block and error response is `no-store`.

## Setup

1. In ZipLogger, open **Bot Protection** and create a site for your WordPress address. Add the address to the site's **allowed origins**. Set the **observation window** (Bot Protection, Settings): how long a visitor is observed before being classified. The plugin shows it read-only.
2. In ZipLogger, Settings, API keys, create a key with the **botprotect** scope. It is a secret: use it only on the server.
3. In WordPress, Settings, ZipLogger, **Agent Detection**: paste the key into **Bot Protection key** (or define `ZIPLOGGER_BOTPROTECT_KEY` in `wp-config.php`), and save. The field is write-only: after saving it shows only a masked hint, and the key never appears in a page, a script, the Diagnostics report or a log. The plugin checks the key with ZipLogger before saving it. It refuses the public **site key** (`zbs_...`, which only identifies your site), the browser, server and read keys, and any key without the **botprotect** scope. A refused key never replaces the one already saved.
4. Press **Test connection**. It fetches the policy now and shows the policy version, or why it failed.
5. Switch on **Detection** and **Protection** (Monitor mode), save, and follow "Monitor before you enforce" above.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| "Switched on, but not running" | The reason is printed under it: no browser key (detection), no Bot Protection key (protection), or the key was refused. |
| Test connection: "refused the Bot Protection key" | The key was revoked, belongs to another workspace, or lacks the `botprotect` scope. |
| Test connection: `404` or no policy | No Bot Protection site exists for this key yet. Create it in ZipLogger. |
| "Verification available: No" | The policy has not been confirmed recently. Check WP-Cron ("Background task" in the status; see [CRON.md](CRON.md)), outbound HTTPS from your host, and OpenSSL. |
| People are challenged on checkout or login | Detection is not running on the pages before the form: consent for `browser` not given, the page is excluded, an optimizer delays `ziplogger.min.js` until interaction, or the visitor did not interact long enough (the observation window). In the browser console, `ZipLoggerWP.status().agentDetection` should be `on`. |
| Verified visitors are not returned to the site | Add your WordPress origin to the site's allowed origins in ZipLogger. |
| A headless test or integration is blocked | Exclude its path, sign it in (signed-in users are exempt by default), or declare it as trusted automation in ZipLogger. |
| A security plugin blocks `admin-ajax.php` | Allow `action=ziplogger_context` for anonymous visitors (see [TROUBLESHOOTING.md](TROUBLESHOOTING.md)). |
| You locked visitors out | `define( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION', true );` in `wp-config.php`, then fix the settings. |

To see each decision while testing, add `add_filter( 'ziplogger_agents_diagnostic_header', '__return_true' );`. Responses on covered requests then carry `X-ZipLogger-Protection: <outcome>; <reason>`. Remove it afterwards.

## For developers

| Hook | Use |
| --- | --- |
| `ziplogger_agents_protect_request` (filter) | `bool $protect, string $surface, array $context`: add or remove a request from the local rule. `$surface` is `rest`, `ajax`, `wc_ajax`, `login`, `comment`, `add_to_cart`, `woocommerce_form` or `''`. |
| `ziplogger_agents_wc_ajax_actions` (filter) | The `wc-ajax` actions the local rule covers (default `checkout`, `add_to_cart`). |
| `ziplogger_agents_client_ip` (filter) | The client address used for trusted automation and crawler checks. Default `REMOTE_ADDR`. Behind a proxy you trust, return the **right-most** address of `X-Forwarded-For` that your proxy added, never the left-most one a client can set. |
| `ziplogger_agents_verify_crawlers` (filter) | `false` turns off DNS verification of crawlers. |
| `ziplogger_agents_diagnostic_header` (filter) | `true` adds `X-ZipLogger-Protection` to covered responses. |
| `ziplogger_agents_decision` (action) | Fires with each decision on a covered request: `action`, `outcome`, `reason`, `rule`, `tokenStatus`, `normalizedPath`. |

Your own JavaScript can send the token with its API calls: `X-ZipLogger-Verification: <token>` and `X-ZipLogger-Session: <session id>`. A token sent in a header must come with the same session id it was issued for. The plugin never trusts a client-sent actor type or classification: only the signed token counts.
