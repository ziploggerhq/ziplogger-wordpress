export default ({ p, h, list, btn, buttons, code, table, card, step, grid, head, section, hero, LINKS, RELEASED, FIND }) => [
  hero([
    p('WordPress plugin', 'zl-eyebrow'),
    h(1, 'Vanraso: Monitoring &amp; Session Replay'),
    p('Connects your WordPress site to Vanraso. It sends what you choose to your workspace, in the background, without making a visitor’s page wait for it.', 'zl-lead'),
    buttons(btn('Install from WordPress.org', LINKS.wporg), btn('Setup guide', '/docs/', true)),
    p(`${RELEASED ? 'Version 1.4.0' : 'Version 1.3.8, still listed as ZipLogger'}. WordPress 6.0+ (tested up to 7.2), PHP 7.4+, GPL-2.0-or-later`, 'zl-small'),
  ]),
  section([
    p('<strong>Nothing is collected or sent until you enter an API key and switch a module on.</strong> Activating the plugin, or switching on one module, never switches on another.', 'zl-note zl-narrow'),
  ], { tight: true }),
  section([head('Modules', 'What each module does'), table(['Module', 'What it sends'], [
    ['Server logs', 'PHP warnings, uncaught exceptions and fatal errors (without changing how PHP or WordPress report them). Optional: plugin and theme changes, update outcomes, failed logins (no user names, no IP addresses), failing or slow outbound HTTP calls.'],
    ['Browser monitoring', 'JavaScript errors, unhandled promise rejections, failing and slow requests, page-load timing and Core Web Vitals. Sanitized in the browser: no query strings, request bodies, cookies or authorization headers.'],
    ['Analytics', 'Page views, the <code>utm_*</code> campaign tags of the landing page, client-side navigation, allowlisted interactions, custom events and optional pseudonymous identification of signed-in users. Off until the visitor consents, by default.'],
    ['Session replay', 'Masked recordings of a sample of sessions. Password and payment fields, address blocks, and the login, account, cart and checkout pages are never recorded. Administrators and editors are excluded.'],
    ['Tracing', 'Request spans, outbound HTTP spans and optional browser-to-server correlation (W3C Trace Context). Trace headers go only to your own site and to hosts you list. Includes slow and repeated SQL queries, with the plugin or theme that ran them; by default every value in a statement is replaced with <code>?</code> on your site before it is sent.'],
    ['WooCommerce', 'Product views, cart changes and checkout start from the browser. Order created, payment completed or failed, status changed and refund events from the server, with exact amounts in minor units and opaque order references. Works with classic and HPOS order storage.'],
    ['Agent Detection', 'Tells people apart from AI agents, headless browsers and scripts, from timing statistics of pointer and key use (never positions, typed text or form values). Optional protection can challenge or block automated traffic on sign-in, registration, comments, checkout, add-to-cart and account forms. It starts in Monitor mode, which blocks nothing.'],
    ['Dashboard', 'Settings → Vanraso shows what is on, why something is blocked and whether delivery is healthy. With an optional read-only key it shows recent errors, trends, Core Web Vitals, request statistics and traces read back from Vanraso, on the server only.'],
  ])], { alt: true }),
  section([head('Install', 'From download to first event'), grid([
    step(1, 'Install and activate', `In Plugins → Add New, ${FIND}. Install and activate it. You can also download it from <a href="${LINKS.wporg}">WordPress.org</a> and upload it under Plugins → Add New → Upload Plugin.`),
    step(2, 'Add your keys', 'In Vanraso, create keys under Settings → API keys. In WordPress, open Settings → Vanraso → Connection (Settings → ZipLogger before version 1.4.0) and paste the server key. Add the browser key for any browser module, and the read key for live dashboard panels.'),
    step(3, 'Send a test event', 'Press Send test event. It works even while collection is off and shows what the endpoint answered.'),
    step(4, 'Switch on what you need', 'Each module has its own tab. Review Privacy and consent before enabling analytics or replay for visitors in a region that requires consent.'),
  ], 'cols-4')]),
  section([
    head('Credentials', 'Keys that cannot be confused', 'Use a separate key for each purpose. The plugin refuses to save one key in two roles, and never asks for your Vanraso login, a personal token or a password.'),
    table(['Key', 'Used for', 'Where it lives'], [
      ['Server key', 'Server logs, order and payment events, and traces, sent from your server', 'Database (not autoloaded), a constant or an environment variable'],
      ['Browser key', 'Browser errors, analytics, replay and browser traces, sent from visitors’ browsers', 'In the page, visible to every visitor, so create it just for this, with ingestion scope only'],
      ['Read key (optional)', 'The dashboard, which reads recent errors and trends back', 'The server only, never sent to a browser'],
      ['Bot Protection key (optional)', 'Checking visitors on your server, with Agent Detection protection on', 'The server only'],
    ]),
    p('You can also define the keys in <code>wp-config.php</code> or as environment variables. A value set this way wins over the database:', 'zl-narrow'),
    code(`define( 'ZIPLOGGER_API_KEY',        'zk_...' );     // server key
define( 'ZIPLOGGER_BROWSER_KEY',    'zk_...' );     // browser key (public)
define( 'ZIPLOGGER_READ_KEY',       'zk_...' );     // read key
define( 'ZIPLOGGER_RELEASE',        '2027.01.01' ); // shown on every event
define( 'ZIPLOGGER_COMMIT_SHA',     'a1b2c3d' );    // enables regression attribution`),
    p('The names in code still start with <code>ziplogger</code>, the plugin’s former name, so sites that already use them keep working.', 'zl-small zl-narrow'),
  ], { alt: true }),
  section([
    head('For developers', 'Log and track from your own code', 'The API below is the stable part of the plugin.'),
    h(3, 'PHP'),
    code(`ziplogger_log( 'error', 'Payment webhook rejected', array(
    'provider'  => 'acme',
    'attempt'   => 3,
    'exception' => $e,   // a Throwable: its class and stack trace are attached
) );
ziplogger_track( 'newsletter_confirmed', array( 'list' => 'weekly' ) );`),
    p('Severities are debug, info, warn, error and fatal (PSR-3 names are accepted). Events are redacted, bounded, queued locally and sent in the background.'),
    h(3, 'WP-CLI'),
    code(`wp ziplogger status    # health of every signal
wp ziplogger flush     # deliver what is queued now
wp ziplogger test      # send a test event
wp ziplogger clear     # delete undelivered items (asks first)`),
    p('Filters such as <code>ziplogger_should_log</code>, <code>ziplogger_redact_keys</code> and <code>ziplogger_has_consent</code> let you drop events, redact extra fields and connect a consent manager.'),
  ]),
  section([
    head('Privacy and consent', 'The plugin owns consent', 'Vanraso and its browser SDK have no consent handling of their own, so the plugin does it.'),
    grid([
      card('check', 'Per-category consent', 'Browser, analytics, replay and commerce each have a policy: a PHP filter, then the WordPress Consent API, then the plugin’s own cookie. Before consent, nothing is collected, buffered or queued.'),
      card('shield', 'DNT and GPC', 'Do Not Track and Global Privacy Control are honoured for analytics and replay.'),
      card('clock', 'Withdrawal', 'Withdrawing consent stops collection and discards what was not yet sent. Consent given later never sends earlier activity.'),
    ]),
    p('A browser that sends data to Vanraso directly necessarily shows Vanraso its IP address. It is used only to work out an approximate location and is not stored with the event. The plugin itself puts no IP address in the data it builds.', 'zl-note zl-narrow'),
  ], { alt: true }),
  section([
    head('Performance', 'Small on the server, small in the browser'),
    grid([
      card('', 'About 1.6 ms', 'of PHP time, with logs, browser monitoring, analytics, replay, tracing at 10% and WooCommerce on, on the test page measured (a 102 ms WordPress and WooCommerce front page). No extra database queries, 0.16 MiB.'),
      card('', 'About 23 KB gzipped', 'for the monitoring, analytics and tracing browser script, at about 6 to 9 ms of script time. The replay recorder loads only for sessions that are recorded.'),
    ]),
    p(`These figures come from one test machine and page, measured on 30 September 2026, before Agent Detection existed. Treat them as an indication, not a guarantee. <a href="${LINKS.github}/blob/main/docs/PERFORMANCE.md">How it was measured</a>`, 'zl-small zl-center'),
  ]),
  section([
    head('Recent versions', 'What changed lately'),
    list([
      `<strong>1.4.0</strong>${RELEASED ? '' : ' (next)'}: ZipLogger is now Vanraso. New name, colours and links, and a new default address, <code>https://app.vanraso.com</code>. Your keys, settings, hooks and saved data stay as they are. If your firewall allows only listed addresses, allow the new one too.`,
      '<strong>1.3.8</strong>: the first page view of a visit carries the link’s five <code>utm_*</code> campaign tags, so the Traffic page shows which newsletter, post or ad brought it.',
      '<strong>1.3.6</strong>: a visitor who is blocked inside a page sees a popup with a button to verify and come back to the same page.',
      '<strong>1.3.0</strong>: Agent Detection, with optional protection for sign-in, comments and checkout.',
    ]),
    p(`<a href="${LINKS.wporg}#developers">All versions on WordPress.org</a>`),
  ], { alt: true }),
  section([
    head('Good to know', 'Limitations'),
    list([
      'Requests that never reach PHP, such as full-page cache hits, are invisible to the server modules.',
      'Delivery depends on WP-Cron unless you configure a system cron. The dashboard tells you when delivery is overdue.',
      'Product analytics and replays cannot be read back into wp-admin, so those tabs show local counters and link into Vanraso.',
      'Replay begins at consent and never reconstructs earlier activity. Cross-origin payment frames cannot be recorded.',
      'A Vanraso account is required. The plugin only talks to the workspace your keys belong to.',
    ]),
  ]),
  section([h(2, 'Try it on your site'), p('Create a workspace, add a key and send your first test event in a few minutes.', 'zl-lead'), buttons(btn('Start free', LINKS.signup), btn('View source on GitHub', LINKS.github, true))], { alt: true, center: true }),
].join('\n\n')
