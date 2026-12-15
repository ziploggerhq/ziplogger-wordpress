<?php
/**
 * Agent Detection: what is switched on, the local WordPress rule, and the hooks.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Two halves, switched separately:
 *
 *  - Detection: the browser script measures how the visitor moves and types (timing statistics only) and
 *    asks ZipLogger whether a person or an automated agent is at the keyboard. Needs the public browser key.
 *  - Protection: this server checks the signed verification token ZipLogger gives a verified person against
 *    two sets of rules: the path rules managed in ZipLogger's Bot Protection screen, and one local rule built
 *    from this plugin's settings that covers the WordPress forms and APIs bots abuse. Needs the secret
 *    Bot Protection ("botprotect") key, which never leaves the server.
 *
 * The classification itself (the observation window, the thresholds of the score) is centralised in
 * ZipLogger; the plugin never scores a visitor and never trusts a classification a client sends.
 */
final class Agents {

	const OPTION_POLICY  = 'ziplogger_agents_policy';
	const OPTION_SAMPLES = 'ziplogger_agents_samples';
	const LOCK           = 'ziplogger_agents_lock';
	const HOOK_TICK      = 'ziplogger_agents_tick';
	const SCHEDULE       = 'ziplogger_agents_minute';
	const LOCAL_RULE_ID  = 'wp_local';
	const LOCAL_PRIORITY = 10000;
	const DEFAULT_COOKIE = '__zl_bv';

	/**
	 * Token categories each toggle blocks. Search engines, link previews and monitoring are never in here.
	 */
	const CATEGORY_TOGGLES = array(
		'block_ai'         => array( 'ai_crawler', 'automated_browser' ),
		'block_automation' => array( 'scraper', 'unknown_automation' ),
	);

	/**
	 * Hook in. Cheap when the module is off: one array lookup in the already loaded settings.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- a one-minute tick; each run checks whether anything is due.
		add_action( self::HOOK_TICK, array( __CLASS__, 'run_tick' ) );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ), 20 );
		if ( self::protection_active() ) {
			Guard::register();
		}
	}

	/**
	 * The module's settings.
	 *
	 * @return array
	 */
	public static function settings() {
		$s = Settings::get();
		return $s['agents'];
	}

	/**
	 * Whether the browser detector runs: switched on, and a browser key and endpoint to report with.
	 *
	 * @return bool
	 */
	public static function detection_effective() {
		$a = self::settings();
		return ! empty( $a['enabled'] ) && '' !== Settings::browser_key() && '' !== Settings::browser_endpoint();
	}

	/**
	 * Whether this server applies rules to requests: switched on and a usable Bot Protection key is set. Whether
	 * that protects anything right now is protection_state()'s question.
	 *
	 * A site that chose to fail closed and has the public site key saved (accepted before 1.3.2) was refusing
	 * unverified visitors; updating the plugin must not quietly open it, so it keeps doing that until the key is fixed.
	 *
	 * @return bool
	 */
	public static function protection_active() {
		$a = self::settings();
		if ( empty( $a['protect'] ) ) {
			return false;
		}
		return '' !== self::key() || ( 'closed' === $a['fail_mode'] && Settings::is_site_key( Settings::key( 'botprotect' ) ) );
	}

	/**
	 * What protection is really doing. The administrator's switch is only half of it, so every screen asks this.
	 *
	 *  - off              switched off by the administrator
	 *  - missing_key      switched on, but no key is set
	 *  - invalid_key      switched on, but the key cannot be used (a site key, malformed, shared with another slot)
	 *  - refused_key      switched on, but ZipLogger refuses the key (revoked, or without the botprotect scope)
	 *  - emergency_off    ZIPLOGGER_DISABLE_AGENT_PROTECTION
	 *  - no_openssl       tokens cannot be checked, so the fail mode applies
	 *  - unconfirmed      ZipLogger has not confirmed the policy recently (or ever), so the fail mode applies
	 *  - off_in_ziplogger the workspace switched protection off
	 *  - monitor, enforce working
	 *
	 * @return string
	 */
	public static function protection_state() {
		$a = self::settings();
		if ( empty( $a['protect'] ) ) {
			return 'off';
		}
		if ( '' === self::key() ) {
			return 'none' === Settings::key_source( 'botprotect' ) ? 'missing_key' : 'invalid_key';
		}
		if ( Guard::disabled_by_constant() ) {
			return 'emergency_off';
		}
		$client = new Policy_Client();
		if ( $client->key_refused() ) {
			return 'refused_key';
		}
		if ( ! Token::crypto_available() ) {
			return 'no_openssl';
		}
		if ( ! $client->verification_available() ) {
			return 'unconfirmed';
		}
		$policy = Policy_Client::policy();
		if ( empty( $policy['enabled'] ) ) {
			return 'off_in_ziplogger';
		}
		return 'enforce' === $a['mode'] ? 'enforce' : 'monitor';
	}

	/**
	 * Why protection is switched on but not working ('' when it works, or when it is off on purpose).
	 *
	 * @return string
	 */
	public static function protection_problem() {
		switch ( self::protection_state() ) {
			case 'missing_key':
				return __( 'No Bot Protection key is set.', 'ziplogger-error-monitoring-session-replay' );
			case 'invalid_key':
				return Settings::key_problem( 'botprotect' );
			case 'refused_key':
				return __( 'ZipLogger refuses the Bot Protection key: it was revoked, or it was created without the "Bot Protection middleware" permission.', 'ziplogger-error-monitoring-session-replay' );
			case 'emergency_off':
				return __( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION is set in wp-config.php: no request is checked.', 'ziplogger-error-monitoring-session-replay' );
			case 'no_openssl':
				return __( 'PHP\'s OpenSSL extension is missing, so verification tokens cannot be checked.', 'ziplogger-error-monitoring-session-replay' );
			case 'unconfirmed':
				return __( 'ZipLogger has not confirmed the key and the protection rules recently.', 'ziplogger-error-monitoring-session-replay' );
			case 'off_in_ziplogger':
				return __( 'Bot Protection is switched off in ZipLogger, so nothing is checked.', 'ziplogger-error-monitoring-session-replay' );
		}
		return '';
	}

	/**
	 * Whether the policy client talks to ZipLogger at all: a key, and detection or protection switched on.
	 *
	 * @return bool
	 */
	public static function client_active() {
		$a = self::settings();
		return ( ! empty( $a['enabled'] ) || ! empty( $a['protect'] ) ) && '' !== self::key();
	}

	/**
	 * The Bot Protection key: '' when none is set, when it is invalid, or when it is identical to another
	 * credential (above all the public browser key).
	 *
	 * @return string
	 */
	public static function key() {
		return '' === Settings::key_problem( 'botprotect' ) ? Settings::key( 'botprotect' ) : '';
	}

	/**
	 * Token categories the local rule blocks, from the two toggles.
	 *
	 * @param array|null $a Module settings (current ones when null).
	 * @return string[]
	 */
	public static function blocked_categories( $a = null ) {
		$a   = null === $a ? self::settings() : $a;
		$out = array();
		foreach ( self::CATEGORY_TOGGLES as $toggle => $categories ) {
			if ( ! empty( $a[ $toggle ] ) ) {
				$out = array_merge( $out, $categories );
			}
		}
		return $out;
	}

	/**
	 * The local rule, built from the settings. It is context-based: the guard adds it to the policy only for
	 * requests on a protected WordPress surface, so its pattern is "everything" and its priority is the
	 * lowest, which lets every rule from ZipLogger win.
	 *
	 * @param array|null $a     Module settings (current ones when null).
	 * @param int        $order Position after the policy's own rules.
	 * @return array
	 */
	public static function local_rule( $a = null, $order = 0 ) {
		$a = null === $a ? self::settings() : $a;
		return array(
			'id'              => self::LOCAL_RULE_ID,
			'name'            => 'WordPress forms and APIs',
			'scope'           => 'page',
			'patterns'        => array( '/**' ),
			'exclusions'      => array(),
			'methods'         => array(),
			'mode'            => 'enforce' === $a['mode'] ? 'enforce' : 'monitor',
			'humanThreshold'  => max( 0.5, min( 1, ( (int) $a['human_threshold'] ) / 100 ) ),
			'botThreshold'    => 0.85,
			'unknownPolicy'   => 'challenge',
			'failMode'        => 'closed' === $a['fail_mode'] ? 'closed' : 'open',
			// Crawlers whose identity checks out by DNS are never challenged on these surfaces.
			'allowCategories' => array( 'search_engine', 'link_preview', 'monitoring' ),
			'priority'        => self::LOCAL_PRIORITY,
			'order'           => (int) $order,
		);
	}

	/**
	 * The plugin's own exclusions (one path pattern per line).
	 *
	 * @param array|null $a Module settings.
	 * @return string[]
	 */
	public static function exclusions( $a = null ) {
		$a    = null === $a ? self::settings() : $a;
		$text = isset( $a['exclude_paths'] ) && is_string( $a['exclude_paths'] ) ? $a['exclude_paths'] : '';
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $text ) ), 'strlen' ) );
	}

	/**
	 * A stable, opaque id for this site's middleware instance (X-ZipLogger-Instance, and the report's instanceId).
	 *
	 * @return string
	 */
	public static function instance_id() {
		return 'wp-' . Secrets::fingerprint( 'agents-instance|' . home_url() );
	}

	/**
	 * The site's host name, for the report.
	 *
	 * @return string
	 */
	public static function site_host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) ? substr( strtolower( $host ), 0, 128 ) : '';
	}

	/**
	 * The cookie name the token lives in (policy value when it is a safe cookie name).
	 *
	 * @param array|null $policy Policy.
	 * @return string
	 */
	public static function cookie_name( $policy ) {
		$name = is_array( $policy ) && isset( $policy['cookieName'] ) && is_string( $policy['cookieName'] ) ? $policy['cookieName'] : '';
		return 1 === preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $name ) ? $name : self::DEFAULT_COOKIE;
	}

	/**
	 * A one-minute WP-Cron schedule: each run refreshes the policy and sends the report only when due.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		if ( is_array( $schedules ) && ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 60,
				'display'  => 'ZipLogger Agent Detection (every minute)',
			);
		}
		return $schedules;
	}

	/**
	 * Keep the tick scheduled while the client is active, and remove it when it is not.
	 *
	 * @return void
	 */
	public static function sync_schedule() {
		if ( self::client_active() ) {
			if ( ! wp_next_scheduled( self::HOOK_TICK ) ) {
				wp_schedule_event( time() + 5, self::SCHEDULE, self::HOOK_TICK );
			}
			return;
		}
		if ( wp_next_scheduled( self::HOOK_TICK ) ) {
			wp_clear_scheduled_hook( self::HOOK_TICK );
		}
	}

	/**
	 * When the next tick is scheduled (Unix), or 0.
	 *
	 * @return int
	 */
	public static function next_tick() {
		$next = wp_next_scheduled( self::HOOK_TICK );
		return $next ? (int) $next : 0;
	}

	/**
	 * WP-Cron callback: refresh the policy when due, send the decision report when due. Never throws.
	 *
	 * @return void
	 */
	public static function run_tick() {
		\ZipLogger\WordPress\Tracing\Tracer::exclude();
		try {
			if ( ! self::client_active() ) {
				self::sync_schedule();
				return;
			}
			$client = new Policy_Client();
			$client->tick();
		} catch ( \Throwable $e ) {
			try {
				( new Recorder() )->error( 'scheduled run failed: ' . get_class( $e ), \ZipLogger\WordPress\Clock::time() );
			} catch ( \Throwable $inner ) {
				unset( $inner );
			}
		}
	}

	/**
	 * Remove the schedules (deactivation).
	 *
	 * @return void
	 */
	public static function clear_schedule() {
		wp_clear_scheduled_hook( self::HOOK_TICK );
	}
}
