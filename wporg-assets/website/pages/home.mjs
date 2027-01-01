const caseCard = `<div class="zl-case" role="group" aria-label="Illustrative example of one failed checkout">
<div class="zl-case-top"><span><i></i>One failed checkout</span><small>Illustrative example</small></div>
<div class="zl-case-title"><small>SHOP / PRODUCTION</small><b>Why did this order fail?</b></div>
<ol>
<li><i>01</i><div><small>THE PHP ERROR</small><strong>Uncaught TypeError in a payment plugin</strong><span>Stack trace, file and release</span></div><em>Fatal</em></li>
<li><i>02</i><div><small>THE REQUEST</small><strong>POST /checkout</strong><span>1.8 s, 64 database queries, one slow</span></div><em>500</em></li>
<li><i>03</i><div><small>THE VISIT</small><strong>Product, cart, checkout, error</strong><span>Masked replay, up to the checkout page</span></div></li>
</ol>
<div class="zl-case-end"><small>WHAT YOU KNOW NOW</small>The plugin, the line and the release that broke it, and which step the customer was on.</div>
</div>`
export default ({ group, p, h, btn, buttons, html, card, step, grid, head, section, LINKS, FIND }) => [
  group('zl-hero', [group('zl-hero-grid', [
    group('zl-hero-text', [
      p('Vanraso for WordPress', 'zl-eyebrow'),
      h(1, 'Know what broke on your <span class="zl-hl">WordPress site.</span>'),
      p('The Vanraso plugin sends PHP errors, browser errors, analytics, masked session replays, traces and WooCommerce events to one workspace, in the background. Every module is off until you switch it on.', 'zl-lead'),
      buttons(btn('Get it on WordPress.org', LINKS.wporg), btn('Walk through the demo shop', '/demo/', true)),
      p('Free plugin, GPL-2.0-or-later. WordPress 6.0+ and PHP 7.4+. There is a free Vanraso plan.', 'zl-small'),
    ], { layout: 'default' }),
    html(caseCard),
  ], { layout: 'default' })], { full: true }),
  section([head('What it collects', 'Seven modules. You choose which ones run.', 'Each module has its own switch and consent policy. Switching one on never switches another on.'), grid([
    card('logs', 'Server logs', 'PHP warnings, uncaught exceptions and fatal errors, plus optional plugin and theme changes, update outcomes, failed logins and failing or slow outbound HTTP calls.'),
    card('browser', 'Browser monitoring', 'JavaScript errors, failing and slow requests, page-load timing and Core Web Vitals, sent from the visitor’s browser. No query strings, request bodies or cookies.'),
    card('chart', 'Analytics', 'Page views, the campaign that brought a visitor, interactions you allowlist and custom events from JavaScript or PHP. Off until the visitor consents, by default.'),
    card('play', 'Session replay', 'Masked recordings of a sample of sessions. Password and payment fields, and the login, account, cart and checkout pages, are never recorded.'),
    card('trace', 'Tracing and slow SQL', 'Request and outbound HTTP spans, and the slow or repeated database queries behind them, with the plugin or theme that ran each one.'),
    card('cart', 'WooCommerce', 'Orders created, payments completed or failed, status changes and refunds, from the server, with exact amounts. No names, addresses or emails.'),
    card('shield', 'Agent Detection', 'Tells people apart from AI agents, headless browsers and scripts. Optional protection can challenge or block automated sign-ins, comments and checkouts. It starts in Monitor mode, which blocks nothing.', true),
  ])]),
  section([head('Built for a real site', 'Your visitors never wait for it.'), grid([
    card('clock', 'Background delivery', 'Events go into a bounded local queue and are sent later, in batches, with retries. If Vanraso is unreachable, your site is unaffected.'),
    card('key', 'Separate keys', 'A server key, a public ingestion-only browser key, and an optional read key that never leaves the server. The plugin refuses one key in two roles.'),
    card('check', 'Consent first', 'The WordPress Consent API, a filter for your consent manager, or a JavaScript API. Do Not Track and Global Privacy Control are honoured for analytics and replay.'),
    card('layers', 'Cache-safe', 'Page caches and CDNs can store your pages. Identifiers are created in the browser, never in the HTML.'),
  ], 'cols-4')], { alt: true }),
  section([head('Made for WordPress', 'It works the way WordPress works.', 'Install it from the plugin directory, manage it from wp-admin, script it with WP-CLI.'), grid([
    card('chart', 'A dashboard in wp-admin', 'Settings → Vanraso shows whether delivery is healthy, plus recent PHP and JavaScript errors, Core Web Vitals and traces, read back from your workspace on the server.'),
    card('terminal', 'WP-CLI commands', '<code>wp ziplogger status</code>, <code>flush</code>, <code>test</code> and <code>clear</code>, for system cron, deploy scripts and SSH sessions.'),
    card('code', 'Hooks and constants', '<code>ziplogger_log()</code> and <code>ziplogger_track()</code> from your code, filters to drop or redact events, and keys in <code>wp-config.php</code>.'),
    card('cart', 'WooCommerce, classic and HPOS', 'Works with classic and High-Performance Order Storage, and with the block and classic checkouts.'),
    card('layers', 'Multisite', 'Activate it on one site or network-wide. Each site keeps its own settings, keys, queue and schedule.'),
    card('check', 'Your language', 'The settings screens are translated into 12 languages, and follow the language of your WordPress.'),
  ])]),
  section([head('Get started', 'Connected in three steps.'), grid([
    step(1, 'Install', `In Plugins → Add New, ${FIND}. Install and activate it.`),
    step(2, 'Connect', 'Open Settings → Vanraso → Connection (Settings → ZipLogger before version 1.4.0), paste your keys and press Send test event.'),
    step(3, 'Switch on modules', 'Turn on only what you need, each on its own tab.'),
  ])], { alt: true }),
  section([h(2, 'Ready to see your next error?'), p('You need a Vanraso workspace and an API key. There is a free plan, and paid plans start at $15 per month.', 'zl-lead'), buttons(btn('Start free', LINKS.signup), btn('See pricing', '/pricing/', true))], { center: true }),
].join('\n\n')
