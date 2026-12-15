<?php
/**
 * The protection policy from ZipLogger, cached locally, and the decision report back to it.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Endpoint;
use ZipLogger\WordPress\Meta_Store;
use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Transport;

defined( 'ABSPATH' ) || exit;

/**
 * GET {endpoint}/bot/v1/policy with the secret Bot Protection key (and the policy version as an ETag, so an
 * unchanged policy costs a 304), POST {endpoint}/bot/v1/report with the decision counters. Both run from
 * WP-Cron (and, when the cached policy is stale, once after a response has been sent), never while a page
 * is being built: no visitor ever waits for ZipLogger.
 *
 * The policy is kept in a non-autoloaded option, so a site whose ZipLogger is unreachable keeps enforcing
 * the last good policy. Whether verification is "available" is decided the way the Node.js middleware
 * decides it: the policy was fetched or confirmed unchanged within max(60, unavailableAfterSeconds) seconds.
 */
final class Policy_Client {

	const STATE         = 'bp_state';
	const FETCH_TIMEOUT = 10;
	const LAZY_TIMEOUT  = 3;

	/**
	 * Policy for this request (false: not loaded yet).
	 *
	 * @var array|null|false
	 */
	private static $policy = false;

	/**
	 * Store.
	 *
	 * @var Meta_Store
	 */
	private $meta;

	/**
	 * Recorder.
	 *
	 * @var Recorder
	 */
	private $recorder;

	/**
	 * Constructor.
	 *
	 * @param Recorder|null $recorder Recorder.
	 */
	public function __construct( $recorder = null ) {
		$this->meta     = new Meta_Store();
		$this->recorder = $recorder instanceof Recorder ? $recorder : new Recorder();
	}

	/**
	 * The cached policy, or null when none was ever fetched.
	 *
	 * @return array|null
	 */
	public static function policy() {
		if ( false === self::$policy ) {
			$stored       = get_option( Agents::OPTION_POLICY, null );
			self::$policy = is_array( $stored ) && self::acceptable( $stored ) ? $stored : null;
		}
		return self::$policy;
	}

	/**
	 * Forget the per-request copy (tests, and after a write).
	 *
	 * @return void
	 */
	public static function reset_cache() {
		self::$policy = false;
	}

	/**
	 * The state: lastSuccess, lastAttempt, lastFetch (200), lastStatus, lastError, lastErrorAt, lastReport, lastReportStatus,
	 * observationSeconds, observationAt.
	 *
	 * @return array
	 */
	public function state() {
		return $this->meta->get_json( self::STATE );
	}

	/**
	 * Merge values into the state.
	 *
	 * @param array $values Values.
	 * @return void
	 */
	private function update_state( array $values ) {
		$this->meta->set_json( self::STATE, array_merge( $this->state(), $values ) );
	}

	/**
	 * Whether a decoded document is a policy this version understands (the Node.js port's test).
	 *
	 * @param mixed $policy Decoded JSON.
	 * @return bool
	 */
	public static function acceptable( $policy ) {
		return is_array( $policy ) && isset( $policy['format'] ) && Evaluator::POLICY_FORMAT === $policy['format']
			&& isset( $policy['site'] ) && is_string( $policy['site'] ) && '' !== $policy['site'];
	}

	/**
	 * Whether tokens can be verified now: a policy that ZipLogger confirmed recently, and OpenSSL.
	 *
	 * @return bool
	 */
	public function verification_available() {
		$policy = self::policy();
		if ( null === $policy || ! Token::crypto_available() ) {
			return false;
		}
		$state = $this->state();
		$last  = isset( $state['lastSuccess'] ) ? (int) $state['lastSuccess'] : 0;
		return $last > 0 && Clock::time() - $last <= self::unavailable_after( $policy );
	}

	/**
	 * Whether the last answer about the key was a refusal. A later success, or a new key, clears it.
	 *
	 * @return bool
	 */
	public function key_refused() {
		$state = $this->state();
		if ( isset( $state['lastStatus'] ) ) {
			return in_array( (int) $state['lastStatus'], array( 401, 403 ), true );
		}
		// State written before 1.3.2 has no status, only the message.
		return isset( $state['lastError'] ) && 1 === preg_match( '/^policy fetch answered (401|403)$/', (string) $state['lastError'] );
	}

	/**
	 * Ask ZipLogger whether a key may read the protection policy, without storing anything: the key, the policy
	 * and the state in use stay as they are.
	 *
	 * @param string $key     Candidate key (already checked for its format).
	 * @param int    $timeout Seconds.
	 * @return array{result:string,message:string,policy:array|null,at:int} result is accepted, refused or unknown.
	 */
	public static function probe( $key, $timeout = 8 ) {
		$answer = static function ( $result, $message, $policy = null ) {
			return array(
				'result'  => $result,
				'message' => $message,
				'policy'  => $policy,
				'at'      => Clock::time(),
			);
		};
		$base   = Settings::endpoint_base();
		if ( '' !== Endpoint::preflight( $base ) ) {
			return $answer( 'unknown', 'the endpoint cannot be used' );
		}
		$response = self::request_policy( $base, $key, $timeout );
		if ( is_wp_error( $response ) ) {
			return $answer( 'unknown', 'no answer: ' . $response->get_error_code() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status || 403 === $status ) {
			return $answer( 'refused', 'HTTP ' . $status );
		}
		$policy = 200 === $status ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		return self::acceptable( $policy ) ? $answer( 'accepted', '', $policy ) : $answer( 'unknown', 'HTTP ' . $status );
	}

	/**
	 * Start over with the policy a new key just fetched.
	 *
	 * @param array $policy  Policy.
	 * @param int   $now     When it was asked for.
	 * @param int   $timeout Seconds for the observation window.
	 * @return void
	 */
	public function adopt( array $policy, $now, $timeout = 5 ) {
		$this->forget();
		$this->update_state( array( 'lastAttempt' => $now ) );
		$this->store( $policy );
		$this->success( true, $now, 200 );
		$this->refresh_observation( $policy, $timeout );
	}

	/**
	 * The settings screen shows whether protection works, so an old answer is renewed before it is shown (on a quiet
	 * site WP-Cron may not have run for a while). At most every 15 seconds, and only for an administrator.
	 *
	 * @return void
	 */
	public function refresh_for_screen() {
		$state = $this->state();
		$last  = isset( $state['lastAttempt'] ) ? (int) $state['lastAttempt'] : 0;
		if ( ! Agents::client_active() || Clock::time() - $last < 15 || ( $this->verification_available() && ! $this->stale() ) ) {
			return;
		}
		$this->refresh( self::LAZY_TIMEOUT );
	}

	/**
	 * GET the policy.
	 *
	 * @param string $base    Endpoint base.
	 * @param string $key     Key.
	 * @param int    $timeout Seconds.
	 * @param array  $headers Extra headers.
	 * @return array|\WP_Error
	 */
	private static function request_policy( $base, $key, $timeout, array $headers = array() ) {
		return Transport::remote(
			rtrim( $base, '/' ) . '/bot/v1/policy',
			array(
				'method'  => 'GET',
				'timeout' => max( 1, (int) $timeout ),
				'headers' => array_merge(
					array(
						'X-Api-Key'            => $key,
						'X-ZipLogger-Instance' => Agents::instance_id(),
						'Accept'               => 'application/json',
					),
					$headers
				),
			)
		);
	}

	/**
	 * Store a fetched policy.
	 *
	 * @param array $policy Policy.
	 * @return void
	 */
	private function store( array $policy ) {
		if ( false === get_option( Agents::OPTION_POLICY, false ) ) {
			add_option( Agents::OPTION_POLICY, $policy, '', 'no' );
		} else {
			update_option( Agents::OPTION_POLICY, $policy, false );
		}
		self::$policy = $policy;
	}

	/**
	 * Seconds after the last successful fetch at which verification counts as unavailable.
	 *
	 * @param array $policy Policy.
	 * @return int
	 */
	public static function unavailable_after( array $policy ) {
		$v = isset( $policy['unavailableAfterSeconds'] ) && is_numeric( $policy['unavailableAfterSeconds'] ) && $policy['unavailableAfterSeconds'] > 0 ? (int) $policy['unavailableAfterSeconds'] : 180;
		return max( 60, $v );
	}

	/**
	 * Seconds between policy fetches (5 to 600; WP-Cron runs at most every minute).
	 *
	 * @param array|null $policy Policy.
	 * @return int
	 */
	public static function refresh_seconds( $policy ) {
		$v = is_array( $policy ) && isset( $policy['refreshSeconds'] ) && is_numeric( $policy['refreshSeconds'] ) ? (int) $policy['refreshSeconds'] : 30;
		return min( 600, max( 5, $v ) );
	}

	/**
	 * Seconds between reports (at least 15).
	 *
	 * @param array|null $policy Policy.
	 * @return int
	 */
	public static function report_seconds( $policy ) {
		$v = is_array( $policy ) && isset( $policy['reportSeconds'] ) && is_numeric( $policy['reportSeconds'] ) ? (int) $policy['reportSeconds'] : 60;
		return max( 15, $v );
	}

	/**
	 * Whether the cached policy should be refreshed now.
	 *
	 * @return bool
	 */
	public function refresh_due() {
		$state = $this->state();
		$last  = isset( $state['lastAttempt'] ) ? (int) $state['lastAttempt'] : 0;
		return Clock::time() - $last >= self::refresh_seconds( self::policy() );
	}

	/**
	 * Whether the cached policy is so old that the next visitor's request should refresh it (WP-Cron did not).
	 *
	 * @return bool
	 */
	public function stale() {
		$state = $this->state();
		$last  = isset( $state['lastAttempt'] ) ? (int) $state['lastAttempt'] : 0;
		return Clock::time() - $last >= max( 120, 2 * self::refresh_seconds( self::policy() ) );
	}

	/**
	 * One cron run: refresh when due, report when due.
	 *
	 * @return void
	 */
	public function tick() {
		if ( $this->refresh_due() ) {
			$this->refresh();
		}
		$state = $this->state();
		$last  = isset( $state['lastReport'] ) ? (int) $state['lastReport'] : 0;
		if ( Clock::time() - $last >= self::report_seconds( self::policy() ) ) {
			$this->report();
		}
	}

	/**
	 * Fetch the policy. Returns what happened, for Diagnostics and "Test connection".
	 *
	 * @param int $timeout Seconds.
	 * @return array{ok:bool,status:int,changed:bool,message:string}
	 */
	public function refresh( $timeout = self::FETCH_TIMEOUT ) {
		$key = Agents::key();
		$now = Clock::time();
		$this->update_state( array( 'lastAttempt' => $now ) );
		if ( '' === $key ) {
			return $this->fail( 0, 'no Bot Protection key is set' );
		}
		$base = Settings::endpoint_base();
		$pre  = Endpoint::preflight( $base );
		if ( '' !== $pre ) {
			return $this->fail( 0, 'the endpoint cannot be used' );
		}
		$headers = array();
		$current = self::policy();
		if ( null !== $current && isset( $current['version'] ) && is_numeric( $current['version'] ) ) {
			$headers['If-None-Match'] = '"v' . (int) $current['version'] . '"';
		}
		$response = self::request_policy( $base, $key, $timeout, $headers );
		if ( is_wp_error( $response ) ) {
			return $this->fail( 0, 'policy fetch failed: ' . $response->get_error_code() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 304 === $status && null !== $current ) {
			$this->success( false, $now, 304 );
			return self::result( true, 304, false, 'unchanged' );
		}
		if ( $status < 200 || $status >= 300 ) {
			return $this->fail( $status, 'policy fetch answered ' . $status );
		}
		$policy = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! self::acceptable( $policy ) ) {
			return $this->fail( $status, 'policy response was not a policy this version understands' );
		}
		$this->store( $policy );
		$this->success( true, $now, $status );
		$this->refresh_observation( $policy, max( 1, (int) $timeout ) );
		return self::result( true, $status, true, 'updated' );
	}

	/**
	 * The observation window the verification page and the detector use, from the public site description
	 * (GET /bot/v1/sites/{site}). Fetched after a policy change and at most hourly otherwise.
	 *
	 * @param array $policy  Policy.
	 * @param int   $timeout Seconds.
	 * @return void
	 */
	private function refresh_observation( array $policy, $timeout ) {
		$site = (string) $policy['site'];
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]{1,128}$/', $site ) ) {
			return;
		}
		$response = Transport::remote(
			rtrim( Settings::endpoint_base(), '/' ) . '/bot/v1/sites/' . rawurlencode( $site ),
			array(
				'method'  => 'GET',
				'timeout' => $timeout,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) && isset( $body['observationSeconds'] ) && is_numeric( $body['observationSeconds'] ) ) {
			$this->update_state(
				array(
					'observationSeconds' => (int) $body['observationSeconds'],
					'observationAt'      => Clock::time(),
				)
			);
		}
	}

	/**
	 * Send the decision report. Restored when ZipLogger cannot be reached or answers 5xx.
	 *
	 * @param int $timeout Seconds.
	 * @return array{ok:bool,status:int}
	 */
	public function report( $timeout = self::FETCH_TIMEOUT ) {
		$key = Agents::key();
		$this->update_state( array( 'lastReport' => Clock::time() ) );
		if ( '' === $key || '' !== Endpoint::preflight( Settings::endpoint_base() ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
			);
		}
		$report   = $this->recorder->drain();
		$policy   = self::policy();
		$body     = array_merge(
			$report,
			array(
				'instanceId'    => Agents::instance_id(),
				'kind'          => 'wordpress',
				'version'       => ZIPLOGGER_VERSION,
				'host'          => Agents::site_host(),
				'policyVersion' => null !== $policy && isset( $policy['version'] ) ? (int) $policy['version'] : 0,
			)
		);
		$response = Transport::remote(
			rtrim( Settings::endpoint_base(), '/' ) . '/bot/v1/report',
			array(
				'method'  => 'POST',
				'timeout' => max( 1, (int) $timeout ),
				'headers' => array(
					'X-Api-Key'    => $key,
					'Content-Type' => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
		$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 0 === $status || $status >= 500 ) {
			$this->recorder->restore( $report );
		}
		$this->update_state( array( 'lastReportStatus' => $status ) );
		return array(
			'ok'     => $status >= 200 && $status < 300,
			'status' => $status,
		);
	}

	/**
	 * Record a successful contact.
	 *
	 * @param bool $fetched A new policy was stored.
	 * @param int  $now     When the policy was asked for: freshness counts from the question, not from the answer.
	 * @param int  $status  HTTP status.
	 * @return void
	 */
	private function success( $fetched, $now, $status ) {
		$values = array(
			'lastSuccess' => $now,
			'lastStatus'  => $status,
			'lastError'   => '',
		);
		if ( $fetched ) {
			$values['lastFetch'] = $now;
		}
		$this->update_state( $values );
	}

	/**
	 * Record a failure. The last good policy stays in force.
	 *
	 * @param int    $status  HTTP status (0: no response).
	 * @param string $message Message (fixed text and codes only, never a key or a response body).
	 * @return array
	 */
	private function fail( $status, $message ) {
		$this->update_state(
			array(
				'lastError'   => $message,
				'lastStatus'  => (int) $status,
				'lastErrorAt' => Clock::time(),
			)
		);
		$this->recorder->error( $message, Clock::time() );
		return self::result( false, $status, false, $message );
	}

	/**
	 * A refresh result.
	 *
	 * @param bool   $ok      Worked.
	 * @param int    $status  HTTP status.
	 * @param bool   $changed A new policy was stored.
	 * @param string $message Message.
	 * @return array
	 */
	private static function result( $ok, $status, $changed, $message ) {
		return array(
			'ok'      => $ok,
			'status'  => $status,
			'changed' => $changed,
			'message' => $message,
		);
	}

	/**
	 * When the cached policy is stale (WP-Cron is not running), refresh it once after this response has been
	 * sent, guarded by a lock so a burst of visitors triggers one fetch. Never during the page.
	 *
	 * @return void
	 */
	public function maybe_lazy_refresh() {
		if ( ! $this->stale() || false !== get_transient( Agents::LOCK ) ) {
			return;
		}
		set_transient( Agents::LOCK, 1, 60 );
		add_action(
			'shutdown',
			static function () {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				try {
					( new Policy_Client() )->refresh( self::LAZY_TIMEOUT );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			},
			PHP_INT_MAX
		);
	}

	/**
	 * Forget the policy and state (key removed, uninstall, tests).
	 *
	 * @return void
	 */
	public function forget() {
		delete_option( Agents::OPTION_POLICY );
		$this->meta->set_json( self::STATE, array() );
		self::reset_cache();
	}
}
