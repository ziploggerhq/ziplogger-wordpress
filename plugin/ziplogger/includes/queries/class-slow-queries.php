<?php
/**
 * Slow SQL queries and repeated query patterns of a request, as database spans.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Queries;

use ZipLogger\WordPress\Otlp;
use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Tracing\Context;
use ZipLogger\WordPress\Tracing\Route;
use ZipLogger\WordPress\Tracing\Tracer;

defined( 'ABSPATH' ) || exit;

/**
 * How it measures: WordPress times a query only when SAVEQUERIES is on, and then hands each one, with its duration
 * and start time, to the "log_query_custom_data" filter (WordPress 5.3+). This class listens to that filter. When
 * the site has not defined SAVEQUERIES, the plugin defines it for the requests it observes (and is then the owner of
 * the query log, which it empties every 200 queries so memory stays flat even in a long cron run). A site that
 * defined SAVEQUERIES as false keeps it: nothing is measured there, and the settings screen says so.
 * $wpdb is never replaced and no query, result or error is changed: the filter returns what it was given.
 *
 * Per query, the cost is a timer comparison and a cheap grouping key (one regular expression and an md5 over at most
 * 2,000 characters). Only a query over the threshold, or a shape the moment it starts repeating, pays for a stack
 * walk (plugin attribution) - never every query.
 *
 * At the end of the request:
 *  - every slow query (up to the per-request cap) becomes one database span with its real start and duration;
 *  - every shape run at least "repeat_min_calls" times becomes ONE aggregate span carrying the executions that were
 *    not already sent as slow ones (ziplogger.db.calls, ziplogger.db.max_ms; its duration is their summed time).
 * ZipLogger groups both by the same fingerprint and flags potential N+1 patterns from them. The request span is kept
 * whenever there is something to report, whatever the trace sampling rate said.
 *
 * SQL text: raw only when the ZipLogger environment keeps full text (see Sql_Text_Mode), otherwise normalized here
 * (no literal values leave the site). ZipLogger applies the environment's mode again on its side.
 */
final class Slow_Queries {

	const MAX_GROUPS     = 500;
	const MAX_AGGREGATES = 25;
	const MAX_RAW_BYTES  = 8000;
	const TRIM_EVERY     = 200;

	/**
	 * A repeated shape is reported only when its executions cost at least this much together (ms). ZipLogger never
	 * flags a cheaper pattern (its N+1 rule has the same floor), and reporting one would keep the whole request
	 * whatever the trace sampling: ordinary pages repeat cheap lookups all the time.
	 */
	const REPEAT_FLOOR_MS = 20.0;

	/**
	 * The instance for this request.
	 *
	 * @var Slow_Queries|null
	 */
	private static $instance = null;

	/**
	 * Test seam: a random number in [0, 100) for sampling.
	 *
	 * @var callable|null
	 */
	public static $dice = null;

	/**
	 * Settings (tracing group).
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Whether this plugin defined SAVEQUERIES (and may empty the query log).
	 *
	 * @var bool
	 */
	private $owns_log = false;

	/**
	 * Per-shape statistics: n, total, max, fast_max, first, slow_n, slow_total, origin, sql.
	 *
	 * @var array<string,array>
	 */
	private $groups = array();

	/**
	 * Slow executions: sql, start, ms, origin.
	 *
	 * @var array[]
	 */
	private $slow = array();

	/**
	 * Slow queries not kept because of the per-request cap.
	 *
	 * @var int
	 */
	private $slow_dropped = 0;

	/**
	 * Queries seen, their time (ms), queries over the threshold.
	 *
	 * @var array{count:int,ms:float,slow:int}
	 */
	private $totals = array(
		'count' => 0,
		'ms'    => 0.0,
		'slow'  => 0,
	);

	/**
	 * Queries since the log was last emptied.
	 *
	 * @var int
	 */
	private $since_trim = 0;

	/**
	 * Whether the request has been flushed (nothing is observed after that).
	 *
	 * @var bool
	 */
	private $done = false;

	/**
	 * Set while a query is being recorded: a query run from inside that (there should be none) is not observed.
	 *
	 * @var bool
	 */
	private $busy = false;

	/**
	 * Start observing this request, if the setting is on and the tracer runs. Called at plugin load, right after
	 * the tracer.
	 *
	 * @return Slow_Queries|null
	 */
	public static function maybe_start() {
		if ( null !== self::$instance ) {
			return self::$instance;
		}
		try {
			$tracer = Tracer::current();
			if ( null === $tracer ) {
				return null;
			}
			$s = Settings::get();
			$t = $s['tracing'];
			if ( empty( $t['slow_queries'] ) ) {
				return null;
			}
			$rate = (int) $t['slow_query_sample'];
			if ( $rate < 100 && self::roll() >= $rate ) {
				return null;
			}
			if ( defined( 'SAVEQUERIES' ) && ! SAVEQUERIES ) {
				return null; // The site turned the query log off on purpose.
			}
			$owns = false;
			if ( ! defined( 'SAVEQUERIES' ) ) {
				define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.WP.DiscouragedConstants, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress times queries only with it; see the class comment.
				$owns = true;
			}
			self::$instance           = new self( $t );
			self::$instance->owns_log = $owns;
			add_filter( 'log_query_custom_data', array( self::$instance, 'observe' ), 10, 5 );
			add_action( 'shutdown', array( self::$instance, 'flush' ), PHP_INT_MAX - 1 );
			return self::$instance;
		} catch ( \Throwable $e ) {
			self::$instance = null;
			return null;
		}
	}

	/**
	 * A number in [0, 100) for request sampling. This runs while the plugin file loads, before WordPress has
	 * loaded pluggable.php, so wp_rand() may not exist yet.
	 *
	 * @return float
	 */
	private static function roll() {
		if ( null !== self::$dice ) {
			return (float) call_user_func( self::$dice );
		}
		return ( function_exists( 'wp_rand' ) ? wp_rand( 0, 9999 ) : random_int( 0, 9999 ) ) / 100;
	}

	/**
	 * The instance of this request, if any.
	 *
	 * @return Slow_Queries|null
	 */
	public static function current() {
		return self::$instance;
	}

	/**
	 * Forget the instance (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		if ( null !== self::$instance ) {
			remove_filter( 'log_query_custom_data', array( self::$instance, 'observe' ), 10 );
			remove_action( 'shutdown', array( self::$instance, 'flush' ), PHP_INT_MAX - 1 );
		}
		self::$instance = null;
		self::$dice     = null;
	}

	/**
	 * Why slow queries are or are not measured on this site (for the settings screen).
	 *
	 * @return string 'ok' | 'site_disabled' (SAVEQUERIES false) | 'site_enabled' (the site already logs queries)
	 */
	public static function log_state() {
		if ( defined( 'SAVEQUERIES' ) && ! SAVEQUERIES ) {
			return 'site_disabled';
		}
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && ( null === self::$instance || ! self::$instance->owns_log ) ) {
			return 'site_enabled';
		}
		return 'ok';
	}

	/**
	 * Constructor.
	 *
	 * @param array $tracing Tracing settings.
	 */
	public function __construct( array $tracing ) {
		$this->settings = $tracing;
	}

	/**
	 * The "log_query_custom_data" filter: look at one finished query. Returns what it was given, always.
	 *
	 * @param array  $data      Custom data other code attached (returned untouched).
	 * @param string $query     The statement.
	 * @param float  $seconds   Its duration.
	 * @param string $callstack WordPress's caller summary (unused: attribution walks the real stack, and only when needed).
	 * @param float  $start     When it started (Unix time).
	 * @return array
	 */
	public function observe( $data, $query = '', $seconds = 0.0, $callstack = '', $start = 0.0 ) {
		unset( $callstack );
		if ( $this->done || $this->busy ) {
			return $data;
		}
		$this->busy = true;
		try {
			$this->note( (string) $query, (float) $seconds * 1000, (float) $start );
			if ( $this->owns_log && ++$this->since_trim >= self::TRIM_EVERY ) {
				// Only the log this plugin turned on: WordPress appends this query right after the filter returns.
				global $wpdb;
				$wpdb->queries    = array();
				$this->since_trim = 0;
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Observing must never break the query it observes.
		}
		$this->busy = false;
		return $data;
	}

	/**
	 * Record one query (also the entry point of the tests).
	 *
	 * @param string $sql   Statement.
	 * @param float  $ms    Duration in milliseconds.
	 * @param float  $start Start (Unix time; 0 when unknown).
	 * @return void
	 */
	public function note( $sql, $ms, $start ) {
		if ( '' === $sql || ( class_exists( '\ZipLogger\WordPress\Transport' ) && \ZipLogger\WordPress\Transport::in_flight() ) ) {
			return;
		}
		// This plugin's own queue and meta tables are its plumbing, not the site's queries.
		if ( false !== strpos( $sql, 'ziplogger_' ) ) {
			return;
		}
		$ms    = max( 0.0, $ms );
		$start = $start > 0 ? $start : microtime( true ) - $ms / 1000;
		++$this->totals['count'];
		$this->totals['ms'] += $ms;

		$key = Sql_Normalizer::group_key( $sql );
		if ( ! isset( $this->groups[ $key ] ) ) {
			if ( count( $this->groups ) >= self::MAX_GROUPS ) {
				$key = null;
			} else {
				$this->groups[ $key ] = array(
					'n'          => 0,
					'total'      => 0.0,
					'fast_max'   => 0.0,
					'first'      => $start,
					'slow_n'     => 0,
					'slow_total' => 0.0,
					'origin'     => null,
					'sql'        => null,
				);
			}
		}

		$slow     = $ms >= (float) $this->settings['slow_query_ms'];
		$captured = false;
		if ( $slow ) {
			++$this->totals['slow'];
			if ( count( $this->slow ) < (int) $this->settings['slow_query_max'] ) {
				$this->slow[] = array(
					'sql'    => substr( $sql, 0, 2 * self::MAX_RAW_BYTES ),
					'start'  => $start,
					'ms'     => $ms,
					'origin' => Attribution::current(),
				);
				$captured     = true;
			} else {
				++$this->slow_dropped;
			}
		}
		if ( null === $key ) {
			return;
		}
		$g = &$this->groups[ $key ];
		++$g['n'];
		$g['total'] += $ms;
		if ( $captured ) {
			// Sent as its own span: the aggregate only carries the executions that were not.
			++$g['slow_n'];
			$g['slow_total'] += $ms;
		} else {
			$g['fast_max'] = max( $g['fast_max'], $ms );
		}
		if ( null === $g['sql'] && $g['n'] >= (int) $this->settings['repeat_min_calls'] ) {
			// The shape repeats: keep one statement of it and find out who runs it (once per shape).
			$g['sql']    = substr( $sql, 0, 2 * self::MAX_RAW_BYTES );
			$g['origin'] = Attribution::current();
		}
		unset( $g );
	}

	/**
	 * What was measured so far (for the request span).
	 *
	 * @return array{count:int,ms:float,slow:int}
	 */
	public function totals() {
		return $this->totals;
	}

	/**
	 * Shutdown: hand the spans to the tracer (which writes them to the queue right after). Never throws.
	 *
	 * @return void
	 */
	public function flush() {
		if ( $this->done ) {
			return;
		}
		$this->done = true;
		try {
			$tracer = Tracer::current();
			if ( null === $tracer || $tracer->excluded() ) {
				return;
			}
			$spans = $this->spans( $tracer );
			if ( ! $spans ) {
				return;
			}
			$tracer->keep();
			foreach ( $spans as $span ) {
				$tracer->add_query_child( $span );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The database spans of this request.
	 *
	 * @param Tracer $tracer Tracer (ids and parent).
	 * @return array[] OTLP span arrays.
	 */
	public function spans( Tracer $tracer ) {
		$repeat_min = (int) $this->settings['repeat_min_calls'];
		$repeated   = array();
		foreach ( $this->groups as $g ) {
			if ( $g['n'] >= $repeat_min && $g['n'] - $g['slow_n'] > 0 && null !== $g['sql'] && $g['total'] >= self::REPEAT_FLOOR_MS ) {
				$repeated[] = $g;
			}
		}
		if ( ! $this->slow && ! $repeated ) {
			return array();
		}
		usort(
			$repeated,
			static function ( $a, $b ) {
				return ( $b['total'] - $b['slow_total'] ) <=> ( $a['total'] - $a['slow_total'] );
			}
		);
		$repeated = array_slice( $repeated, 0, self::MAX_AGGREGATES );

		$common = $this->common_attributes();
		$parent = $tracer->child_parent();
		$out    = array();
		foreach ( $this->slow as $q ) {
			$attrs                           = $common + $this->statement_attributes( $q['sql'] );
			$attrs['ziplogger.db.slow']      = true;
			$attrs['ziplogger.db.very_slow'] = $q['ms'] >= (float) $this->settings['very_slow_query_ms'];
			$attrs['wordpress.code.origin']  = $q['origin'];
			$out[]                           = $this->span( $tracer, $parent, $q['sql'], $q['start'], $q['ms'], $attrs );
		}
		foreach ( $repeated as $g ) {
			$calls                               = $g['n'] - $g['slow_n'];
			$ms                                  = max( 0.0, $g['total'] - $g['slow_total'] );
			$attrs                               = $common + $this->statement_attributes( $g['sql'] );
			$attrs['ziplogger.db.calls']         = $calls;
			$attrs['ziplogger.db.max_ms']        = round( min( $g['fast_max'], $ms ), 3 );
			$attrs['ziplogger.db.aggregate']     = true;
			$attrs['ziplogger.db.request_calls'] = $g['n'];
			$attrs['wordpress.code.origin']      = null !== $g['origin'] ? $g['origin'] : Attribution::UNKNOWN;
			$out[]                               = $this->span( $tracer, $parent, $g['sql'], $g['first'], $ms, $attrs );
		}
		return $out;
	}

	/**
	 * Attributes every database span of the request carries.
	 *
	 * @return array
	 */
	private function common_attributes() {
		global $wpdb;
		$context = Route::request_context();
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a fixed list; never output or stored as given.
		$info    = is_object( $wpdb ) && method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		$attrs   = array(
			'db.system'                 => false !== stripos( $info, 'mariadb' ) ? 'mariadb' : 'mysql',
			'ziplogger.db.source'       => 'wordpress',
			'http.request.method'       => in_array( $method, array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS' ), true ) ? $method : '_OTHER',
			'http.route'                => Route::name( $context ),
			'ziplogger.request.context' => $context,
		);
		if ( 1 === preg_match( '/(\d+\.\d+(?:\.\d+)?)/', $info, $m ) ) {
			$attrs['db.version'] = $m[1];
		}
		if ( ! empty( $this->settings['record_path'] ) ) {
			$attrs['url.path'] = Route::normalize( Route::request_path() );
		}
		if ( function_exists( 'get_stylesheet' ) ) {
			$attrs['wordpress.theme'] = substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', (string) get_stylesheet() ), 0, 100 );
		}
		$operation = Request_Context::woocommerce_operation();
		if ( '' !== $operation ) {
			$attrs['woocommerce.operation'] = $operation;
		}
		return $attrs;
	}

	/**
	 * The statement as this environment may receive it: raw only when it keeps full text, else normalized here.
	 *
	 * @param string $sql Statement.
	 * @return array
	 */
	private function statement_attributes( $sql ) {
		$normalized = Sql_Normalizer::normalize( $sql );
		if ( Sql_Text_Mode::sends_raw() && strlen( $sql ) <= self::MAX_RAW_BYTES ) {
			return array( 'db.query.text' => $sql );
		}
		// Normalized (or raw text too long to send whole): the shape only. No text at all when it cannot be normalized
		// with certainty; the span still carries its timing, kind and origin.
		return null !== $normalized ? array( 'db.query.text' => $normalized['text'] ) : array();
	}

	/**
	 * One OTLP client span.
	 *
	 * @param Tracer $tracer Tracer.
	 * @param string $parent_id Parent span id.
	 * @param string $sql    Statement (for the kind only).
	 * @param float  $start  Start (Unix time).
	 * @param float  $ms     Duration (ms).
	 * @param array  $attrs  Attributes.
	 * @return array
	 */
	private function span( Tracer $tracer, $parent_id, $sql, $start, $ms, array $attrs ) {
		$normalized = Sql_Normalizer::normalize( $sql );
		$span       = array(
			'trace_id'   => $tracer->trace_id(),
			'span_id'    => Context::random_id( 8 ),
			'name'       => null !== $normalized && 'OTHER' !== $normalized['kind'] ? $normalized['kind'] : Sql_Normalizer::kind( $sql ),
			'kind'       => Otlp::KIND_CLIENT,
			'start'      => $start,
			'end'        => $start + $ms / 1000,
			'attributes' => array_filter(
				$attrs,
				static function ( $v ) {
					return null !== $v && '' !== $v;
				}
			),
			'status'     => Otlp::STATUS_UNSET,
		);
		if ( '' !== $parent_id ) {
			$span['parent_id'] = $parent_id;
		}
		return Otlp::span( $span );
	}
}
