<?php
/**
 * Decision counters, samples and errors, reported to ZipLogger by WP-Cron.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Meta_Store;
use ZipLogger\WordPress\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The PHP twin of the Node.js DecisionRecorder. PHP has no long-lived process, so the state lives in the
 * plugin's own meta table instead of memory: every counter is one row updated with an atomic upsert (two
 * PHP workers counting at the same moment never lose an increment), and the cron run drains them by
 * subtracting what it read. Samples (at most 200, in a non-autoloaded option) and errors (at most 20) are
 * bounded lists; losing one to a concurrent write is acceptable, losing a count is not.
 *
 * Only decisions a rule applied to are counted (Node also counts "no rule"), so ordinary page views on a site
 * whose rules do not cover them write nothing at all. A sample carries the normalised path, never a query
 * string.
 */
final class Recorder {

	const COUNTER_PREFIX = 'bpc:';
	const TOKEN_PREFIX   = 'bpt:';
	const ERRORS         = 'bp_errors';
	const UNSENT_ERRORS  = 'bp_errors_unsent';
	const STATS          = 'bp_stats';
	const MAX_COUNTERS   = 5000;
	const MAX_SAMPLES    = 200;
	const MAX_ERRORS     = 20;
	const TOKEN_BUCKETS  = array( 'valid', 'missing', 'expired', 'invalid' );

	/**
	 * Store.
	 *
	 * @var Meta_Store
	 */
	private $meta;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->meta = new Meta_Store();
	}

	/**
	 * Count one decision.
	 *
	 * @param array  $d      Decision.
	 * @param string $method HTTP method.
	 * @param int    $now    Unix time.
	 * @return void
	 */
	public function record( array $d, $method, $now ) {
		if ( empty( $d['rule'] ) && 'allowed' === $d['outcome'] ) {
			return;
		}
		$rule_id = is_array( $d['rule'] ) && isset( $d['rule']['id'] ) && is_string( $d['rule']['id'] ) ? $d['rule']['id'] : '';
		$minute  = intdiv( (int) $now, 60 );
		$this->count( array( $rule_id, $minute, (string) $d['outcome'], (string) $d['reason'] ) );
		if ( ! empty( $d['rule'] ) ) {
			$status = (string) $d['tokenStatus'];
			$bucket = in_array( $status, array( 'valid', 'missing', 'expired' ), true ) ? $status : 'invalid';
			$this->meta->incr( self::TOKEN_PREFIX . $bucket );
		}
		if ( 'allowed' !== $d['outcome'] ) {
			$claims  = is_array( $d['claims'] ) ? $d['claims'] : null;
			$samples = self::samples();
			if ( count( $samples ) < self::MAX_SAMPLES ) {
				$samples[] = array(
					'ruleId'         => $rule_id,
					'at'             => self::iso( $now ),
					'method'         => substr( strtoupper( (string) $method ), 0, 8 ),
					'path'           => self::sample_path( (string) $d['normalizedPath'] ),
					'outcome'        => (string) $d['outcome'],
					'reason'         => (string) $d['reason'],
					'sessionId'      => null !== $claims && '' !== $claims['session'] ? $claims['session'] : null,
					'classification' => null !== $claims ? $claims['classification'] : null,
					'humanScore'     => null !== $claims ? $claims['humanScore'] : null,
				);
				self::save_samples( $samples );
			}
		}
	}

	/**
	 * At most 256 bytes, never ending inside a UTF-8 character.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function sample_path( $path ) {
		if ( strlen( $path ) <= 256 ) {
			return $path;
		}
		return (string) preg_replace( '/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', substr( $path, 0, 256 ) );
	}

	/**
	 * Keep an error (the 20 most recent are shown in Diagnostics; up to 20 unsent ones go in the next report).
	 *
	 * @param string $message Message (never a key: callers pass fixed text and status codes).
	 * @param int    $now     Unix time.
	 * @return void
	 */
	public function error( $message, $now ) {
		$e = array(
			'at'      => self::iso( $now ),
			'message' => substr( (string) $message, 0, 300 ),
		);
		foreach ( array( self::ERRORS, self::UNSENT_ERRORS ) as $key ) {
			$list   = $this->meta->get_json( $key );
			$list[] = $e;
			$this->meta->set_json( $key, array_slice( $list, -self::MAX_ERRORS ) );
		}
	}

	/**
	 * The most recent errors, newest last.
	 *
	 * @return array[]
	 */
	public function recent_errors() {
		return $this->meta->get_json( self::ERRORS );
	}

	/**
	 * Take everything recorded since the last report. Counters are subtracted, not reset, so a decision
	 * counted while this runs is kept for the next report.
	 *
	 * @return array{counters:array[],samples:array[],tokens:array,errors:array[]}
	 */
	public function drain() {
		global $wpdb;
		$table = Schema::meta_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT k, num, str FROM {$table} WHERE k LIKE %s AND num > 0", $wpdb->esc_like( self::COUNTER_PREFIX ) . '%' ), ARRAY_A );
		$counters = array();
		$stats    = array();
		foreach ( $rows as $row ) {
			$n     = (int) $row['num'];
			$tuple = json_decode( (string) $row['str'], true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET num = num - %d WHERE k = %s AND num >= %d", $n, $row['k'], $n ) );
			if ( ! is_array( $tuple ) || 4 !== count( $tuple ) ) {
				continue;
			}
			$counters[] = array(
				'ruleId'  => (string) $tuple[0],
				'minute'  => self::iso( (int) $tuple[1] * 60 ),
				'outcome' => (string) $tuple[2],
				'reason'  => (string) $tuple[3],
				'count'   => $n,
			);
			$hour       = (int) ( intdiv( (int) $tuple[1], 60 ) * 3600 );
			if ( ! isset( $stats[ $hour ][ $tuple[2] ] ) ) {
				$stats[ $hour ][ $tuple[2] ] = 0;
			}
			$stats[ $hour ][ $tuple[2] ] += $n;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE k LIKE %s AND num = 0", $wpdb->esc_like( self::COUNTER_PREFIX ) . '%' ) );
		$this->add_stats( $stats );

		$tokens = array();
		foreach ( $this->meta->take_many( self::token_keys() ) as $k => $v ) {
			$tokens[ substr( $k, strlen( self::TOKEN_PREFIX ) ) ] = $v;
		}
		$samples = self::samples();
		$errors  = $this->meta->get_json( self::UNSENT_ERRORS );
		self::save_samples( array() );
		$this->meta->set_json( self::UNSENT_ERRORS, array() );
		return array(
			'counters' => $counters,
			'samples'  => array_values( $samples ),
			'tokens'   => (object) $tokens,
			'errors'   => array_values( $errors ),
		);
	}

	/**
	 * Put a report that could not be delivered back, to go with the next one.
	 *
	 * @param array $report What drain() returned.
	 * @return void
	 */
	public function restore( array $report ) {
		foreach ( (array) $report['counters'] as $c ) {
			$t = strtotime( (string) $c['minute'] );
			if ( false === $t ) {
				continue;
			}
			$this->count( array( (string) $c['ruleId'], intdiv( $t, 60 ), (string) $c['outcome'], (string) $c['reason'] ), (int) $c['count'] );
		}
		foreach ( (array) $report['tokens'] as $bucket => $n ) {
			if ( in_array( $bucket, self::TOKEN_BUCKETS, true ) ) {
				$this->meta->incr( self::TOKEN_PREFIX . $bucket, (int) $n );
			}
		}
		$samples = self::samples();
		self::save_samples( array_slice( array_merge( (array) $report['samples'], $samples ), 0, self::MAX_SAMPLES ) );
		$errors = $this->meta->get_json( self::UNSENT_ERRORS );
		$this->meta->set_json( self::UNSENT_ERRORS, array_slice( array_merge( (array) $report['errors'], $errors ), -self::MAX_ERRORS ) );
		$this->subtract_stats( $report['counters'] );
	}

	/**
	 * Decisions of the last 24 hours by outcome (reported ones plus those still waiting to be reported).
	 *
	 * @param int $now Unix time.
	 * @return array<string,int>
	 */
	public function last_24h( $now ) {
		global $wpdb;
		$since = (int) $now - DAY_IN_SECONDS;
		$out   = array();
		foreach ( $this->meta->get_json( self::STATS ) as $hour => $outcomes ) {
			if ( (int) $hour + HOUR_IN_SECONDS <= $since || ! is_array( $outcomes ) ) {
				continue;
			}
			foreach ( $outcomes as $outcome => $n ) {
				$out[ $outcome ] = ( isset( $out[ $outcome ] ) ? $out[ $outcome ] : 0 ) + (int) $n;
			}
		}
		$table = Schema::meta_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT num, str FROM {$table} WHERE k LIKE %s AND num > 0", $wpdb->esc_like( self::COUNTER_PREFIX ) . '%' ), ARRAY_A );
		foreach ( $rows as $row ) {
			$tuple = json_decode( (string) $row['str'], true );
			if ( is_array( $tuple ) && 4 === count( $tuple ) && (int) $tuple[1] * 60 >= $since ) {
				$out[ $tuple[2] ] = ( isset( $out[ $tuple[2] ] ) ? $out[ $tuple[2] ] : 0 ) + (int) $row['num'];
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Forget everything (tests, uninstall).
	 *
	 * @return void
	 */
	public function reset() {
		global $wpdb;
		$table = Schema::meta_table();
		foreach ( array( self::COUNTER_PREFIX, self::TOKEN_PREFIX ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE k LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}
		delete_option( Agents::OPTION_SAMPLES );
		foreach ( array( self::ERRORS, self::UNSENT_ERRORS, self::STATS ) as $key ) {
			$this->meta->set_json( $key, array() );
		}
	}

	/**
	 * Add to one counter row; a new row only while fewer than MAX_COUNTERS exist.
	 *
	 * @param array $tuple [ ruleId, minute, outcome, reason ].
	 * @param int   $by    Amount.
	 * @return void
	 */
	private function count( array $tuple, $by = 1 ) {
		global $wpdb;
		if ( $by <= 0 ) {
			return;
		}
		$json  = (string) wp_json_encode( $tuple );
		$key   = self::COUNTER_PREFIX . md5( $json );
		$table = Schema::meta_table();
		$now   = Clock::mysql();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
		$affected = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (k, num, str, updated_at) VALUES (%s, %d, %s, %s) ON DUPLICATE KEY UPDATE num = num + %d, updated_at = %s", $key, $by, $json, $now, $by, $now ) );
		if ( 1 === $affected ) {
			// A new row (MySQL reports 1 for an insert, 2 for an update): keep the table bounded.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
			$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE k LIKE %s", $wpdb->esc_like( self::COUNTER_PREFIX ) . '%' ) );
			if ( $rows > self::MAX_COUNTERS ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values are bound with prepare().
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE k = %s", $key ) );
			}
		}
	}

	/**
	 * Hourly outcome totals for the 24-hour view.
	 *
	 * @param array $stats hour => outcome => count.
	 * @return void
	 */
	private function add_stats( array $stats ) {
		if ( ! $stats ) {
			return;
		}
		$all   = $this->meta->get_json( self::STATS );
		$since = Clock::time() - DAY_IN_SECONDS - HOUR_IN_SECONDS;
		foreach ( $stats as $hour => $outcomes ) {
			foreach ( $outcomes as $outcome => $n ) {
				$all[ $hour ][ $outcome ] = ( isset( $all[ $hour ][ $outcome ] ) ? (int) $all[ $hour ][ $outcome ] : 0 ) + $n;
			}
		}
		foreach ( array_keys( $all ) as $hour ) {
			if ( (int) $hour < $since ) {
				unset( $all[ $hour ] );
			}
		}
		$this->meta->set_json( self::STATS, $all );
	}

	/**
	 * Take restored counters back out of the 24-hour totals (they are counted again when drained).
	 *
	 * @param array $counters Report counters.
	 * @return void
	 */
	private function subtract_stats( $counters ) {
		$stats = array();
		foreach ( (array) $counters as $c ) {
			$t = strtotime( (string) $c['minute'] );
			if ( false === $t ) {
				continue;
			}
			$hour = intdiv( $t, 3600 ) * 3600;
			if ( ! isset( $stats[ $hour ][ $c['outcome'] ] ) ) {
				$stats[ $hour ][ $c['outcome'] ] = 0;
			}
			$stats[ $hour ][ $c['outcome'] ] -= (int) $c['count'];
		}
		$all = $this->meta->get_json( self::STATS );
		foreach ( $stats as $hour => $outcomes ) {
			foreach ( $outcomes as $outcome => $n ) {
				if ( isset( $all[ $hour ][ $outcome ] ) ) {
					$all[ $hour ][ $outcome ] = max( 0, (int) $all[ $hour ][ $outcome ] + $n );
				}
			}
		}
		$this->meta->set_json( self::STATS, $all );
	}

	/**
	 * Samples waiting for the next report. An option (not autoloaded) rather than a meta row: 200 samples
	 * with long paths outgrow the meta table's TEXT column.
	 *
	 * @return array[]
	 */
	private static function samples() {
		$v = get_option( Agents::OPTION_SAMPLES, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Store the samples.
	 *
	 * @param array $samples Samples.
	 * @return void
	 */
	private static function save_samples( array $samples ) {
		if ( false === get_option( Agents::OPTION_SAMPLES, false ) ) {
			add_option( Agents::OPTION_SAMPLES, $samples, '', 'no' );
		} else {
			update_option( Agents::OPTION_SAMPLES, $samples, false );
		}
	}

	/**
	 * The token bucket keys.
	 *
	 * @return string[]
	 */
	private static function token_keys() {
		$out = array();
		foreach ( self::TOKEN_BUCKETS as $b ) {
			$out[] = self::TOKEN_PREFIX . $b;
		}
		return $out;
	}

	/**
	 * ISO-8601 UTC with milliseconds, as JavaScript's toISOString() writes it.
	 *
	 * @param int $t Unix time.
	 * @return string
	 */
	public static function iso( $t ) {
		return gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $t );
	}
}
