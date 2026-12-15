<?php
/**
 * What Agent Detection is doing, for the admin screen and the diagnostics report.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Local facts only, never a credential: the key appears as its source and a masked hint.
 */
final class Status {

	/**
	 * A snapshot.
	 *
	 * @return array
	 */
	public static function snapshot() {
		$now      = Clock::time();
		$settings = Agents::settings();
		$client   = new Policy_Client();
		$state    = $client->state();
		$policy   = Policy_Client::policy();
		$rules    = 0;
		if ( null !== $policy && isset( $policy['rules'] ) && is_array( $policy['rules'] ) ) {
			foreach ( $policy['rules'] as $rule ) {
				if ( is_array( $rule ) && Evaluator::is_active( $rule ) ) {
					++$rules;
				}
			}
		}
		$int = static function ( $key ) use ( $state ) {
			return isset( $state[ $key ] ) ? (int) $state[ $key ] : 0;
		};
		return array(
			'detection'              => ! empty( $settings['enabled'] ),
			'detection_running'      => Agents::detection_effective(),
			'protection'             => ! empty( $settings['protect'] ),
			'protection_running'     => in_array( Agents::protection_state(), array( 'monitor', 'enforce' ), true ),
			'protection_state'       => Agents::protection_state(),
			'disabled_by_constant'   => Guard::disabled_by_constant(),
			'mode'                   => $settings['mode'],
			'openssl'                => Token::crypto_available(),
			'key_source'             => Settings::key_source( 'botprotect' ),
			'key_hint'               => Settings::key_hint( 'botprotect' ),
			'key_problem'            => Settings::key_problem( 'botprotect' ),
			'endpoint'               => Settings::endpoint_host(),
			'policy_loaded'          => null !== $policy,
			'policy_version'         => null !== $policy && isset( $policy['version'] ) ? (int) $policy['version'] : 0,
			'policy_enabled'         => null !== $policy && ! empty( $policy['enabled'] ),
			'policy_site'            => null !== $policy ? (string) $policy['site'] : '',
			'last_fetch'             => $int( 'lastFetch' ),
			'last_success'           => $int( 'lastSuccess' ),
			'last_attempt'           => $int( 'lastAttempt' ),
			'last_error'             => isset( $state['lastError'] ) ? (string) $state['lastError'] : '',
			'last_error_at'          => $int( 'lastErrorAt' ),
			'verification_available' => $client->verification_available(),
			'observation_seconds'    => $int( 'observationSeconds' ),
			'local_rules'            => Agents::protection_active() ? 1 : 0,
			'ziplogger_rules'        => $rules,
			'decisions_24h'          => ( new Recorder() )->last_24h( $now ),
			'last_report'            => $int( 'lastReport' ),
			'last_report_status'     => $int( 'lastReportStatus' ),
			'next_tick'              => Agents::next_tick(),
			'errors'                 => ( new Recorder() )->recent_errors(),
			'now'                    => $now,
		);
	}

	/**
	 * The snapshot without anything a support person does not need (no key hint, no error history).
	 *
	 * @return array
	 */
	public static function report() {
		$s = self::snapshot();
		unset( $s['key_hint'], $s['now'] );
		$s['errors'] = array_slice( $s['errors'], -5 );
		return $s;
	}
}
