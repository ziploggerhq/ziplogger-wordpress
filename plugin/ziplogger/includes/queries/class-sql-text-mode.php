<?php
/**
 * What the receiving ZipLogger environment keeps of SQL text.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Queries;

defined( 'ABSPATH' ) || exit;

/**
 * The SQL text mode is an environment setting in ZipLogger (Settings, Data, SQL text in traces): off, normalized or
 * full. It is changed there, by an admin of the workspace, never here. ZipLogger reports it in the
 * X-ZipLogger-Sql-Text header of every trace delivery; this class remembers the last answer so the plugin knows
 * whether a raw statement would be kept at all.
 *
 * The answer is bound to the destination (endpoint and server key) it came from: after the key or the endpoint
 * changes, the mode is "unknown" again until the new destination answers.
 *
 * The plugin only ever sends LESS than the mode allows: raw text when the mode is "full", normalized text (no
 * literal values) otherwise, including before the first answer. ZipLogger applies the mode again on its side, so a
 * stale answer here can never make it keep more than the environment allows.
 */
final class Sql_Text_Mode {

	const OPTION  = 'ziplogger_sql_text_mode';
	const OFF     = 'off';
	const NORMAL  = 'normalized';
	const FULL    = 'full';
	const UNKNOWN = 'unknown';

	/**
	 * Per-request memo.
	 *
	 * @var array|null
	 */
	private static $memo = null;

	/**
	 * The last mode ZipLogger reported, or "unknown".
	 *
	 * @return string
	 */
	public static function current() {
		$state = self::state();
		return $state['mode'];
	}

	/**
	 * Mode and when it was last reported (Unix time, 0 when never).
	 *
	 * @return array{mode:string,at:int}
	 */
	public static function state() {
		if ( null === self::$memo ) {
			$stored     = get_option( self::OPTION, array() );
			$same       = is_array( $stored ) && isset( $stored['dest'] ) && is_string( $stored['dest'] ) && '' !== $stored['dest'] && \ZipLogger\WordPress\Destination::current() === $stored['dest'];
			$mode       = $same && isset( $stored['mode'] ) && self::valid( $stored['mode'] ) ? $stored['mode'] : self::UNKNOWN;
			$at         = $same && isset( $stored['at'] ) ? (int) $stored['at'] : 0;
			self::$memo = array(
				'mode' => $mode,
				'at'   => $at,
			);
		}
		return self::$memo;
	}

	/**
	 * Whether a raw statement may be sent (the environment keeps full text).
	 *
	 * @return bool
	 */
	public static function sends_raw() {
		return self::FULL === self::current();
	}

	/**
	 * Remember the header of a successful trace delivery. Written only when the mode changed or the last write is an
	 * hour old, so busy sites do not write an option on every delivery.
	 *
	 * @param string $header Header value ('' when absent: an older ZipLogger, nothing changes).
	 * @return void
	 */
	public static function remember( $header ) {
		$mode = strtolower( trim( (string) $header ) );
		if ( ! self::valid( $mode ) ) {
			return;
		}
		$state = self::state();
		$now   = time();
		if ( $state['mode'] === $mode && $now - $state['at'] < HOUR_IN_SECONDS ) {
			return;
		}
		update_option(
			self::OPTION,
			array(
				'mode' => $mode,
				'at'   => $now,
				'dest' => \ZipLogger\WordPress\Destination::current(),
			),
			false
		);
		self::$memo = array(
			'mode' => $mode,
			'at'   => $now,
		);
	}

	/**
	 * Forget the memo (tests, and after the destination changed).
	 *
	 * @param bool $erase Also delete the stored answer.
	 * @return void
	 */
	public static function reset( $erase = false ) {
		self::$memo = null;
		if ( $erase ) {
			delete_option( self::OPTION );
		}
	}

	/**
	 * A mode ZipLogger can report.
	 *
	 * @param mixed $mode Value.
	 * @return bool
	 */
	private static function valid( $mode ) {
		return in_array( $mode, array( self::OFF, self::NORMAL, self::FULL ), true );
	}
}
