<?php
/**
 * Descriptions and field lists of the module screens.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Every module screen states three things plainly: what data it collects, what it does to traffic,
 * and what it does to storage (queue size and ZipLogger volume).
 */
final class Module_Specs {

	/**
	 * Tabs that are module forms.
	 */
	const MODULE_TABS = array( 'browser', 'analytics', 'replay', 'tracing', 'woocommerce' );

	/**
	 * The description and fields of one module.
	 *
	 * @param string $module Module.
	 * @return array{title:string,intro:string,data:string,traffic:string,storage:string,fields:array[]}
	 */
	public static function get( $module ) {
		switch ( $module ) {
			case 'browser':
				return self::browser();
			case 'analytics':
				return self::analytics();
			case 'replay':
				return self::replay();
			case 'tracing':
				return self::tracing();
			case 'woocommerce':
				return self::woocommerce();
		}
		return array(
			'title'   => '',
			'intro'   => '',
			'data'    => '',
			'traffic' => '',
			'storage' => '',
			'fields'  => array(),
		);
	}

	/**
	 * Browser monitoring.
	 *
	 * @return array
	 */
	private static function browser() {
		return array(
			'title'   => __( 'Browser monitoring', 'ziplogger-error-monitoring-session-replay' ),
			'intro'   => __( 'Reports JavaScript errors, unhandled promise rejections, failing network requests and (optionally) page performance from your visitors\' browsers straight to ZipLogger, using the browser key. Nothing passes through your server.', 'ziplogger-error-monitoring-session-replay' ),
			'data'    => __( 'Error message and a sanitized stack trace, the page path (never the query string or fragment), the plugin version and a random per-page-view id. For requests: host, method, status and duration only. For performance: timings and Core Web Vitals numbers. No cookies are set and nothing is stored in the browser; identifiers live in memory for one page view. URLs, emails, tokens and IP-like values in messages are masked in the browser before sending.', 'ziplogger-error-monitoring-session-replay' ),
			'traffic' => __( 'One script (about 23 KB compressed, measured at build time; see assets/js/manifest.json), loaded once and cached. Data is sent in batches only when something is reported. Sampling below limits how many page views report performance.', 'ziplogger-error-monitoring-session-replay' ),
			'storage' => __( 'Each report is one log entry in ZipLogger and counts toward your ingest volume. Errors are capped per page view.', 'ziplogger-error-monitoring-session-replay' ),
			'fields'  => array(
				array(
					'key'            => 'enabled',
					'type'           => 'checkbox',
					'label'          => __( 'Browser monitoring', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Load the monitoring script and report to ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'errors',
					'type'           => 'checkbox',
					'label'          => __( 'JavaScript errors', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report uncaught errors and unhandled promise rejections', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'error_sample_rate',
					'type'  => 'number',
					'label' => __( 'Error sampling', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 0,
					'max'   => 100,
					'help'  => __( 'Share of page views that report errors. 100 reports every error.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'max_errors_page',
					'type'  => 'number',
					'label' => __( 'Errors per page view', 'ziplogger-error-monitoring-session-replay' ),
					'min'   => 1,
					'max'   => 200,
					'help'  => __( 'A page stuck in an error loop reports at most this many distinct errors.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'failed_requests',
					'type'           => 'checkbox',
					'label'          => __( 'Failed requests', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report fetch and XMLHttpRequest calls that fail or return a server error', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'slow_requests',
					'type'           => 'checkbox',
					'label'          => __( 'Slow requests', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report a sample of slow fetch and XMLHttpRequest calls', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'slow_threshold_ms',
					'type'  => 'number',
					'label' => __( 'Slow request threshold', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => 'ms',
					'min'   => 200,
					'max'   => 60000,
					'step'  => 100,
				),
				array(
					'key'            => 'navigation_timing',
					'type'           => 'checkbox',
					'label'          => __( 'Navigation timing', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report page-load timings (DNS, connection, server response, load)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'web_vitals',
					'type'           => 'checkbox',
					'label'          => __( 'Core Web Vitals', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report LCP, INP, CLS, FCP and TTFB (Google\'s web-vitals library)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'perf_sample_rate',
					'type'  => 'number',
					'label' => __( 'Performance sampling', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 0,
					'max'   => 100,
					'help'  => __( 'Share of page views that report timings, vitals and slow requests. The choice is made once per page view.', 'ziplogger-error-monitoring-session-replay' ),
				),
			),
		);
	}

	/**
	 * Product analytics.
	 *
	 * @return array
	 */
	private static function analytics() {
		return array(
			'title'   => __( 'Product analytics', 'ziplogger-error-monitoring-session-replay' ),
			'intro'   => __( 'Sends page views and the interactions you choose to ZipLogger as product-analytics events, and exposes a small JavaScript API for your own events.', 'ziplogger-error-monitoring-session-replay' ),
			'data'    => __( 'Event name, page path (no query string), timestamp, a random anonymous visitor id and a random session id. Nothing else is read from the page: not text, not form values, not every click. With "identify" on, logged-in users also get an opaque keyed hash of their WordPress user id - never an email address or username.', 'ziplogger-error-monitoring-session-replay' ),
			'traffic' => __( 'Small batches sent from the browser while the visitor browses, and when the page is hidden.', 'ziplogger-error-monitoring-session-replay' ),
			'storage' => __( 'Each event counts toward your ZipLogger event allowance. The visitor id is kept in your visitors\' browser storage (localStorage) once the analytics consent policy allows it.', 'ziplogger-error-monitoring-session-replay' ),
			'fields'  => array(
				array(
					'key'            => 'enabled',
					'type'           => 'checkbox',
					'label'          => __( 'Product analytics', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Send analytics events to ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'page_views',
					'type'           => 'checkbox',
					'label'          => __( 'Page views', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Send an event when a page is viewed', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'spa_navigation',
					'type'           => 'checkbox',
					'label'          => __( 'Client-side navigation', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Also count page changes made without a reload (History API)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'interactions',
					'type'           => 'checkbox',
					'label'          => __( 'Interaction events', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Track clicks on the elements listed below and on elements with a data-ziplogger-event attribute', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'interaction_selectors',
					'type'        => 'textarea',
					'label'       => __( 'Tracked elements', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => ".newsletter-signup\n#buy-now",
					'help'        => __( 'One CSS selector per line (up to 20). Only clicks on a matching element are tracked; the event carries the selector, never the element\'s text or values. Give an element data-ziplogger-event="name" to name the event yourself.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'identify',
					'type'           => 'checkbox',
					'label'          => __( 'Identify logged-in users', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Link a signed-in user\'s events with a pseudonymous id (a keyed hash, not their email or username)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'sample_rate',
					'type'  => 'number',
					'label' => __( 'Sampling', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 0,
					'max'   => 100,
					'help'  => __( 'Share of visitor sessions that send analytics. 100 tracks everyone.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'rum',
					'type'           => 'checkbox',
					'label'          => __( 'Browser RUM', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Also fill ZipLogger\'s Browser RUM page: page loads, Core Web Vitals, request timings, the slowest page assets and main-thread blocking', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Sent as analytics events, so only with the analytics consent and within the sampling above, and each counts toward your event allowance (about 15 per page view). Asset and request addresses are reduced to host and path, with ids in the path replaced. The Web Vitals on the Browser monitoring tab are separate and stay as they are.', 'ziplogger-error-monitoring-session-replay' ),
				),
			),
		);
	}

	/**
	 * Session replay.
	 *
	 * @return array
	 */
	private static function replay() {
		return array(
			'title'   => __( 'Session replay', 'ziplogger-error-monitoring-session-replay' ),
			'intro'   => __( 'Records a sample of visitor sessions with ZipLogger\'s official replay recorder so you can watch what happened before an error. It is separate from every other module and off until you switch it on here.', 'ziplogger-error-monitoring-session-replay' ),
			'data'    => __( 'A recording of the page as the visitor sees it: structure, clicks, scrolling and typing activity. All input values are masked and this cannot be turned off; password and payment fields are never recorded. By default all text is masked too. WordPress admin, login, account, cart, checkout and payment pages are never recorded, and you can add more exclusions. Cross-origin iframes (for example payment card fields hosted by your payment provider) cannot be recorded by any browser-side tool.', 'ziplogger-error-monitoring-session-replay' ),
			'traffic' => __( 'The recorder script (about 23 KB compressed, measured at build time) is downloaded only for sessions that are sampled in, consented and on an eligible page. Recordings upload in compressed chunks every few seconds.', 'ziplogger-error-monitoring-session-replay' ),
			'storage' => __( 'Replay is metered separately in ZipLogger (sessions and stored bytes). The limits below cap one session\'s length and size.', 'ziplogger-error-monitoring-session-replay' ),
			'fields'  => array(
				array(
					'key'            => 'enabled',
					'type'           => 'checkbox',
					'label'          => __( 'Session replay', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Record sampled sessions', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'sample_rate',
					'type'  => 'number',
					'label' => __( 'Sampling', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 0,
					'max'   => 100,
					'help'  => __( 'Share of sessions recorded, decided once per session.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'mask_all_text',
					'type'           => 'checkbox',
					'label'          => __( 'Mask all text', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Replace all text on the page with placeholder characters in the recording (recommended)', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Turn this off only if every page you record shows public content. Input values stay masked either way.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'mask_selector',
					'type'        => 'textarea',
					'label'       => __( 'Additionally mask', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => ".member-name\n[data-private]",
					'help'        => __( 'CSS selectors (one per line) whose text is masked. Elements with data-ziplogger-mask are always masked.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'block_selector',
					'type'        => 'textarea',
					'label'       => __( 'Block completely', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => ".video-embed\n#map",
					'help'        => __( 'CSS selectors (one per line) that are replaced by an empty box. Elements with data-ziplogger-ignore are always blocked.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'exclude_paths',
					'type'        => 'textarea',
					'label'       => __( 'Never record these pages', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => "/members/*\n/private",
					'help'        => __( 'URL paths starting with "/" (one per line, * matches anything). Added to the built-in exclusions, which cannot be removed: wp-admin, login, registration, password reset, my account, cart, checkout, order pay and order received.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'exclude_roles',
					'type'  => 'roles',
					'label' => __( 'Never record users with these roles', 'ziplogger-error-monitoring-session-replay' ),
					'help'  => __( 'Logged-in users holding any of these roles are not recorded.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'max_minutes',
					'type'  => 'number',
					'label' => __( 'Longest recording', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => __( 'minutes', 'ziplogger-error-monitoring-session-replay' ),
					'min'   => 1,
					'max'   => 60,
				),
				array(
					'key'   => 'max_megabytes',
					'type'  => 'number',
					'label' => __( 'Largest recording', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => 'MB',
					'min'   => 1,
					'max'   => 50,
					'help'  => __( 'Uncompressed size after which a session stops recording.', 'ziplogger-error-monitoring-session-replay' ),
				),
			),
		);
	}

	/**
	 * Tracing.
	 *
	 * @return array
	 */
	private static function tracing() {
		return array(
			'title'   => __( 'Distributed tracing', 'ziplogger-error-monitoring-session-replay' ),
			'intro'   => __( 'Records how long WordPress takes to answer requests, and the outbound HTTP calls it makes while doing so, as OpenTelemetry traces in ZipLogger. Requests that already carry a trace context from the browser are joined to it.', 'ziplogger-error-monitoring-session-replay' ),
			'data'    => __( 'For a sampled request: method, a route template (for example "single" or "/wc/v3/orders/(?P<id>)"), response status, duration, the WordPress request type (front end, admin, REST, AJAX, cron) and a count of database queries. For outbound calls: host, method, status and duration - never the path or query string. The URL path of your own pages is added only if you switch that on below.', 'ziplogger-error-monitoring-session-replay' ),
			'traffic' => __( 'Spans are queued locally and sent by the same background job as logs. The trace header is added to outbound requests only for the hosts you list below, never to other third parties.', 'ziplogger-error-monitoring-session-replay' ),
			'storage' => __( 'Spans share your ZipLogger ingest volume with logs. Sampling controls how many requests produce a trace; the local queue keeps at most half of its capacity for spans.', 'ziplogger-error-monitoring-session-replay' ),
			'fields'  => array(
				array(
					'key'            => 'enabled',
					'type'           => 'checkbox',
					'label'          => __( 'Tracing', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Send traces to ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'server_spans',
					'type'           => 'checkbox',
					'label'          => __( 'Request spans', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'One span per sampled WordPress request', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'outbound_spans',
					'type'           => 'checkbox',
					'label'          => __( 'Outbound calls', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'A child span for each outbound wp_remote_*() call in a sampled request', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'sample_rate',
					'type'  => 'number',
					'label' => __( 'Sampling', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 0,
					'max'   => 100,
					'help'  => __( 'Share of requests that start a new trace. A request that arrives with a trace context follows the caller\'s sampling decision instead.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'propagate_hosts',
					'type'        => 'textarea',
					'label'       => __( 'Send trace headers to', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => "api.example.com\n*.internal-services.example.com",
					'help'        => __( 'Host names (one per line) that receive a W3C traceparent header on outbound requests. Empty means none. Only traceparent is sent, never baggage or cookies.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'         => 'service_name',
					'type'        => 'text',
					'label'       => __( 'Service name', 'ziplogger-error-monitoring-session-replay' ),
					'placeholder' => 'wordpress',
					'help'        => __( 'How this site appears in ZipLogger traces. Defaults to the site label.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'record_path',
					'type'           => 'checkbox',
					'label'          => __( 'URL path', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Also record the request path (no query string)', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Paths can contain personal data such as member slugs. Off by default; the route template is always recorded.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'db_query_count',
					'type'           => 'checkbox',
					'label'          => __( 'Database query count', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Record how many queries WordPress ran (free: read from the database class, nothing is measured)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'db_timing',
					'type'           => 'checkbox',
					'label'          => __( 'Database timing (experimental)', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'On sampled requests only, also measure total query time', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Uses WordPress\'s query log on sampled requests, which has a real cost: it keeps every query in memory. Covers queries made through $wpdb after this plugin loads; earlier queries and direct database connections are not covered. Query text is never recorded.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'browser',
					'type'           => 'checkbox',
					'label'          => __( 'Browser to server', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Trace this site\'s own fetch/XHR calls in the browser and link them to the server request', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Adds a traceparent header to same-site requests (WordPress AJAX, REST, WooCommerce Store API). Spans are sent from the browser with the browser key. Page-load requests are not linked, because pages may be cached and must not contain a trace id.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'skip_admin',
					'type'           => 'checkbox',
					'label'          => __( 'Skip wp-admin', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Do not trace wp-admin screens, the admin heartbeat, or AJAX and REST calls made from wp-admin', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'On by default: admin traffic is mostly background polling that fills the trace list and uses ingest volume. Errors in wp-admin are still logged by the Server logs module. This plugin\'s own dashboard requests are never traced.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'    => '_slow_queries',
					'type'   => 'section',
					'label'  => __( 'Slow SQL queries', 'ziplogger-error-monitoring-session-replay' ),
					'help'   => __( 'Reports database queries slower than the threshold, and query patterns a single request repeats many times (often an N+1 problem), as database spans of the request. They appear in ZipLogger under APM, Queries, with the plugin or theme that ran them. Requests with something to report are always sent, whatever the sampling above; wp-admin requests too, so slow order screens show up.', 'ziplogger-error-monitoring-session-replay' ),
					'status' => array( self::class, 'slow_query_status' ),
				),
				array(
					'key'            => 'slow_queries',
					'type'           => 'checkbox',
					'label'          => __( 'Slow query monitoring', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Report slow queries and repeated query patterns', 'ziplogger-error-monitoring-session-replay' ),
					'help'           => __( 'Measuring needs WordPress\'s query log (SAVEQUERIES). If your site does not define it, the plugin turns it on for the requests it observes and keeps its memory flat. Cost: a few milliseconds on pages with hundreds of queries; see the plugin documentation for measurements.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'slow_query_ms',
					'type'  => 'number',
					'label' => __( 'Slow query threshold', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => 'ms',
					'min'   => 10,
					'max'   => 60000,
					'step'  => 10,
					'help'  => __( 'Queries at least this slow are reported one by one, with their real duration. Default 500 ms.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'very_slow_query_ms',
					'type'  => 'number',
					'label' => __( 'Very slow query threshold', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => 'ms',
					'min'   => 10,
					'max'   => 120000,
					'step'  => 10,
					'help'  => __( 'Slow queries at least this slow are marked as very slow. Default 1,000 ms; never lower than the slow threshold.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'slow_query_max',
					'type'  => 'number',
					'label' => __( 'Maximum captured queries', 'ziplogger-error-monitoring-session-replay' ),
					'min'   => 1,
					'max'   => 200,
					'help'  => __( 'Slow queries reported per request. Beyond it they are still counted in the request\'s totals and patterns, not sent one by one. Default 50.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'repeat_min_calls',
					'type'  => 'number',
					'label' => __( 'Repeated pattern', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => __( 'executions', 'ziplogger-error-monitoring-session-replay' ),
					'min'   => 3,
					'max'   => 1000,
					'help'  => __( 'A query shape run at least this many times in one request, taking at least 20 ms together, is reported once, with its count and total time. ZipLogger flags a potential N+1 only when the repeats also cost real time. Default 10.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'   => 'slow_query_sample',
					'type'  => 'number',
					'label' => __( 'Requests observed', 'ziplogger-error-monitoring-session-replay' ),
					'unit'  => '%',
					'min'   => 1,
					'max'   => 100,
					'help'  => __( 'Share of requests whose queries are timed. 100 observes every request; lower it on very busy sites to reduce the overhead.', 'ziplogger-error-monitoring-session-replay' ),
				),
			),
		);
	}

	/**
	 * Status lines under the Slow SQL queries heading: what the ZipLogger environment keeps of SQL text (set there,
	 * not here), and whether this site lets the plugin time queries.
	 *
	 * @return array[]
	 */
	public static function slow_query_status() {
		$state = \ZipLogger\WordPress\Queries\Sql_Text_Mode::state();
		switch ( $state['mode'] ) {
			case 'full':
				$mode = __( 'Full: statements are sent as your site ran them (up to 8 KB), including the values in them. Set by an administrator of your ZipLogger workspace, who acknowledged that statements can contain personal data. Query parameters are never sent.', 'ziplogger-error-monitoring-session-replay' );
				break;
			case 'normalized':
				$mode = __( 'Normalized: every value in a statement (numbers, strings, lists) is replaced with ? on this site before anything is sent, and ZipLogger normalizes again on its side. Statements that cannot be normalized with certainty are not sent at all.', 'ziplogger-error-monitoring-session-replay' );
				break;
			case 'off':
				$mode = __( 'Off: ZipLogger keeps no SQL text. The plugin sends the normalized shape (no values) only so ZipLogger can group identical queries; ZipLogger keeps a one-way fingerprint, the operation and the table name, and discards the text.', 'ziplogger-error-monitoring-session-replay' );
				break;
			default:
				$mode = __( 'Not reported yet (ZipLogger reports it on the first trace delivery). Until then the plugin behaves as Off: no values leave the site.', 'ziplogger-error-monitoring-session-replay' );
		}
		if ( $state['at'] > 0 ) {
			/* translators: %s: date and time. */
			$mode .= ' ' . sprintf( __( '(reported %s)', 'ziplogger-error-monitoring-session-replay' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['at'] ) );
		}
		switch ( \ZipLogger\WordPress\Queries\Slow_Queries::log_state() ) {
			case 'site_disabled':
				$log = __( 'Not possible: this site defines SAVEQUERIES as false (usually in wp-config.php), so WordPress does not time queries. Remove that line to use slow query monitoring.', 'ziplogger-error-monitoring-session-replay' );
				break;
			case 'site_enabled':
				$log = __( 'This site already defines SAVEQUERIES as true (usually for debugging), so WordPress keeps every query in memory; the plugin reads the timings and leaves the log alone.', 'ziplogger-error-monitoring-session-replay' );
				break;
			default:
				$log = __( 'Available: the plugin turns WordPress\'s query log on for the requests it observes and empties it as it goes.', 'ziplogger-error-monitoring-session-replay' );
		}
		return array(
			array( __( 'SQL text in ZipLogger', 'ziplogger-error-monitoring-session-replay' ), $mode ),
			array( __( 'Query timing', 'ziplogger-error-monitoring-session-replay' ), $log ),
			array( __( 'Change what is kept', 'ziplogger-error-monitoring-session-replay' ), __( 'In ZipLogger: Settings, Data, SQL text in traces (workspace administrators only). This plugin cannot keep more than that setting allows.', 'ziplogger-error-monitoring-session-replay' ) ),
		);
	}

	/**
	 * WooCommerce.
	 *
	 * @return array
	 */
	private static function woocommerce() {
		return array(
			'title'   => __( 'WooCommerce', 'ziplogger-error-monitoring-session-replay' ),
			'intro'   => __( 'Tracks the shopping journey and the business outcomes that matter. Interactions (product views, cart changes, checkout) come from the browser; order, payment and refund outcomes come from your server, so they keep working when analytics scripts are blocked.', 'ziplogger-error-monitoring-session-replay' ),
			'data'    => __( 'Currency, amounts (in the currency\'s smallest unit), quantities and product ids or SKUs (your choice), plus an opaque order reference - a keyed hash, never the order number, order key or order id. Never sent: names, addresses, email addresses, phone numbers, order notes, payment details or custom order fields.', 'ziplogger-error-monitoring-session-replay' ),
			'traffic' => __( 'Server events are queued locally and sent by the background job. Browser events are sent by the analytics script, subject to your consent settings.', 'ziplogger-error-monitoring-session-replay' ),
			'storage' => __( 'Each event counts toward your ZipLogger event allowance. Every event has a deterministic id, so repeated hooks, retries and page reloads never create duplicates.', 'ziplogger-error-monitoring-session-replay' ),
			'fields'  => array(
				array(
					'key'            => 'enabled',
					'type'           => 'checkbox',
					'label'          => __( 'WooCommerce events', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Send WooCommerce events to ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'product_views',
					'type'           => 'checkbox',
					'label'          => __( 'Product views', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'A product page was viewed (browser)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'cart_events',
					'type'           => 'checkbox',
					'label'          => __( 'Cart', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Product added to or removed from the cart (browser)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'checkout',
					'type'           => 'checkbox',
					'label'          => __( 'Checkout', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Checkout started (browser)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'orders',
					'type'           => 'checkbox',
					'label'          => __( 'Orders', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'An order was created (server)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'payments',
					'type'           => 'checkbox',
					'label'          => __( 'Payments', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'A payment was confirmed, or failed (server; the thank-you page is never treated as proof of payment)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'status_changes',
					'type'           => 'checkbox',
					'label'          => __( 'Order status', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'An order changed status (server)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'refunds',
					'type'           => 'checkbox',
					'label'          => __( 'Refunds', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'An order was refunded, in full or in part (server)', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'     => 'product_identifier',
					'type'    => 'select',
					'label'   => __( 'Product identifier', 'ziplogger-error-monitoring-session-replay' ),
					'options' => array(
						'id'   => __( 'Product id', 'ziplogger-error-monitoring-session-replay' ),
						'sku'  => __( 'SKU', 'ziplogger-error-monitoring-session-replay' ),
						'none' => __( 'None (quantities and amounts only)', 'ziplogger-error-monitoring-session-replay' ),
					),
					'help'    => __( 'What identifies a product in events. SKUs are sent as-is, so use ids if your SKUs contain anything private.', 'ziplogger-error-monitoring-session-replay' ),
				),
				array(
					'key'            => 'include_items',
					'type'           => 'checkbox',
					'label'          => __( 'Line items', 'ziplogger-error-monitoring-session-replay' ),
					'checkbox_label' => __( 'Include a short list of items (identifier, quantity, price) in order and refund events', 'ziplogger-error-monitoring-session-replay' ),
				),
			),
		);
	}
}
