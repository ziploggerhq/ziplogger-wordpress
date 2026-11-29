# Slow SQL queries

Since 1.1.0 the plugin reports database queries slower than a threshold, and query shapes a single request
repeats many times (often an N+1 problem), as database spans of the request trace. ZipLogger shows them under
**APM → Queries**, grouped by shape, with the plugin or theme that ran them, the endpoint, timings and
potential N+1 flags. The server side is documented in the ZipLogger repository, `docs/SQL-QUERIES.md`.

## What you get

* **Slow queries**, one span each with the real start and duration: at or over the *slow* threshold (default
  500 ms), marked *very slow* from the second threshold (default 1,000 ms), at most 50 per request.
* **Repeated patterns**: every query shape a request runs at least 10 times, where those runs take at least 20 ms
  together, becomes one span with the number of
  executions (`ziplogger.db.calls`), the slowest one (`ziplogger.db.max_ms`) and their summed time. Cheaper
  repeats are not reported at all, so an ordinary page that repeats fast lookups sends nothing. ZipLogger
  flags a *potential N+1* only when the repeats also cost real time (by default at least 100 ms, or a quarter of
  the request's database time), so a cheap cache lookup per item is never flagged.
* **Attribution**: the first plugin, must-use plugin, theme or drop-in in the call stack of the query
  (`plugin:woocommerce`, `theme:astra`, `mu-plugin:my-tweaks`, `dropin:object-cache.php`), `core` when only
  WordPress files are involved, `unknown` otherwise. The slug is the folder or file name.
* **Context** on every span: request method, normalized route (`/shop/{id}/`, `admin-ajax:load_more`,
  `/wp-json/wc/store/v1/checkout`), request kind (frontend, admin, ajax, rest, cron, cli), MySQL or MariaDB with its
  version, the active theme, and with WooCommerce active a shop operation from a fixed list (`product`,
  `product_listing`, `product_search`, `cart`, `checkout`, `order_received`, `order_creation`, `account`,
  `store_api:*`, `rest:orders` and other REST resources, `wc_ajax:*`, `admin:orders`, `admin:products`, `admin:wc-*`).
  The URL path is sent only with the existing *Record the URL path* option, normalized and never with its query
  string.
* The request span gets `wordpress.db.total_ms`, `wordpress.db.timed_queries` and `wordpress.db.slow_queries` for
  every observed request that is sent.

A request with something to report is always sent, whatever the trace sampling rate, and wp-admin requests too,
so a slow order screen shows up. A request with nothing slow or repeated sends nothing extra.

## Settings

Settings → ZipLogger → Tracing → **Slow SQL queries** (tracing must be on).

| Setting | Default | Range |
|---|---|---|
| Slow query monitoring | on for new installs; off when tracing settings were saved by 1.0.x | |
| Slow query threshold | 500 ms | 10 - 60,000 ms |
| Very slow query threshold | 1,000 ms | 10 - 120,000 ms, never under the slow threshold |
| Maximum captured queries | 50 per request | 1 - 200 |
| Repeated pattern | 10 executions | 3 - 1,000 |
| Requests observed | 100% | 1 - 100% |

Sites upgrading from 1.0.x keep the feature off until an administrator ticks it: an update never starts sending
something new on its own.

The section also shows, read only:

* **SQL text in ZipLogger**: the mode the ZipLogger environment of your key reported (Off, Normalized, Full, or
  not reported yet) and when.
* **Query timing**: whether this site lets the plugin time queries (see *How it measures*).
* **Change what is kept**: in ZipLogger, Settings → Data → *SQL text in traces*, workspace administrators only.

## Privacy: what SQL text leaves the site

The ZipLogger environment decides what is kept of SQL text (Off, Normalized or Full), and enforces it when data
arrives, for every sender. The plugin adds a second, local guard so that values do not leave the site unless that
setting allows it:

| Mode reported by ZipLogger | What the plugin sends | What ZipLogger keeps |
|---|---|---|
| not reported yet (first delivery, new key or endpoint) | the shape, every value replaced with `?` on the site | depends on the mode |
| Off | the shape only, so ZipLogger can group identical queries | a one-way fingerprint, the operation and the table name; no text |
| Normalized | the shape | the shape (normalized again on the server) |
| Full | the statement as run, up to 8,000 bytes; longer ones as the shape, never cut | the statement, up to 8 KB |

* The plugin learns the mode from the `X-ZipLogger-Sql-Text` header of a successful trace delivery and remembers
  it for that endpoint and key only. A refused or failed delivery changes nothing.
* A statement the plugin cannot normalize with certainty (an unterminated string, a comment, a token-like word)
  is sent without text: its timing and attribution still are.
* MySQL treats `"..."` as a string: it is replaced like `'...'`. Backtick names are kept.
* Query parameters, bound values and the connection details are never sent. Nothing in this feature reads request
  bodies, cookies or headers.
* Your ZipLogger scrub rules apply to everything that is kept.

## How it measures

WordPress times each query only when `SAVEQUERIES` is on, and then gives each query's duration and start to the
`log_query_custom_data` filter (WordPress 5.3 and later). The plugin uses that filter; it never replaces `wpdb`,
never wraps the database connection and never runs a query of its own.

* `SAVEQUERIES` not defined (most sites): the plugin defines it for the requests it observes, and empties
  WordPress's query log every 200 queries so memory does not grow with the page. Note that other code that reads
  `$wpdb->queries` (Query Monitor, debugging plugins) sees at most the last 200 queries on those requests;
  define `SAVEQUERIES` yourself when you need the whole log.
* `SAVEQUERIES` defined as `true`: the plugin reads the timings and leaves the log alone.
* `SAVEQUERIES` defined as `false`: respected; nothing is measured and the settings screen says so.

Per query the plugin computes a cheap grouping key (a regular expression fold and an md5 over at most 2,000
characters). Attribution (one `debug_backtrace()` without arguments, 40 frames) runs only for a query that is
already slow, or once for a shape when it reaches the repeated-pattern count. The full normalizer runs only for the
spans that are sent. Per request the plugin tracks at most 500 distinct shapes.

The plugin's own queries (its queue and settings) and everything while it is delivering are not observed.

## Delivery and failure

Spans go through the plugin's bounded queue and asynchronous worker, like every other signal, with idempotency
keys, so a retry is never counted twice. If ZipLogger is slow or unreachable the spans wait in the queue
(5,000 items, 32 MiB, 48 hours by default; when it is full, new items are dropped and counted, and spans are capped
at a share of it so they cannot crowd out errors). Delivery never happens in the page request: the observer catches
every error, returns the filter's input unchanged, and only builds the spans at shutdown, where they are written
to the queue table.

## Measured overhead

Measured on 2026-11-29 with the real-stack end-to-end run (WordPress 7.1.5, PHP 8.3, MariaDB 11.8, WooCommerce
11.1.2, in Docker on a developer laptop): a page that runs 300 fast queries, with the observer on and off in
alternating requests, 60 rounds each. That includes the cost of `SAVEQUERIES` itself, which the plugin turns on.

| | Observer off | Observer on |
| --- | --- | --- |
| Time spent in the 300 queries, median | 54 ms | 61 ms |
| Same, 90th percentile | 69 ms | 91 ms |
| Whole request (as the client sees it), median | 98 ms | 106 ms |

About 25 microseconds per query, or roughly 8 ms on a 300-query page. Pages with fewer queries cost
proportionally less; requests outside the observed sample (Slow query sampling below 100%) cost nothing. In the
same run, with ZipLogger unreachable, a page with 1.7 s of slow queries took 1.76 s in total: delivery adds nothing
to the page, and the spans waited in the queue.

## Limits

* Queries that do not go through `$wpdb` (a plugin opening its own `mysqli` connection, an external object cache)
  are not seen.
* The start of a query is WordPress's own timestamp; spans are placed at their real start inside the request span.
* Percentiles in ZipLogger are over executions sent one by one; a repeated pattern contributes its count and total
  time, not per-execution durations.
* The N+1 flag is per request (trace); ZipLogger counts a request's spans in the batch it receives, and the plugin
  sends a request in one batch.
