<?php
/**
 * Agent Detection tab.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Admin\Tabs;

use ZipLogger\WordPress\Admin\Fields;
use ZipLogger\WordPress\Admin\Settings_Page;
use ZipLogger\WordPress\Agents\Agents;
use ZipLogger\WordPress\Agents\Status;
use ZipLogger\WordPress\Agents\Token;
use ZipLogger\WordPress\Modules;
use ZipLogger\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Detection (browser), protection (server), the secret Bot Protection key and what the module is doing.
 * The key is write-only: only its source and a masked hint are ever shown.
 */
final class Agent_Detection {

	/**
	 * Render.
	 *
	 * @param array $s Settings.
	 * @param array $h Health snapshot.
	 * @return void
	 */
	public static function render( array $s, array $h ) {
		unset( $h );
		echo '<h2>' . esc_html__( 'Agent Detection', 'ziplogger-error-monitoring-session-replay' ) . '</h2>';
		echo '<p>' . esc_html__( 'Tells people apart from AI agents, headless browsers and scripts, and can keep automated traffic away from your login, comment, checkout and account forms and your APIs. ZipLogger classifies each visitor from how the pointer and keys are used; a visitor classified as a person gets a short-lived signed token that this site checks locally, without asking ZipLogger on every request.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';

		$items = array(
			array( '' !== Settings::browser_key(), __( 'A browser API key, for detection (Connection tab)', 'ziplogger-error-monitoring-session-replay' ) ),
			array( '' !== Agents::key(), __( 'A Bot Protection key, for protection and the status below (this tab)', 'ziplogger-error-monitoring-session-replay' ) ),
			array( Token::crypto_available(), __( 'PHP\'s OpenSSL extension, to check verification tokens', 'ziplogger-error-monitoring-session-replay' ) ),
		);
		echo '<h3>' . esc_html__( 'Requirements', 'ziplogger-error-monitoring-session-replay' ) . '</h3><ul class="ziplogger-requirements">';
		foreach ( $items as $item ) {
			echo '<li><span class="dashicons ' . ( $item[0] ? 'dashicons-yes-alt' : 'dashicons-dismiss' ) . '" aria-hidden="true"></span> ' . esc_html( $item[1] ) . ' <span class="screen-reader-text">' . esc_html( $item[0] ? __( '(met)', 'ziplogger-error-monitoring-session-replay' ) : __( '(missing)', 'ziplogger-error-monitoring-session-replay' ) ) . '</span></li>';
		}
		echo '</ul>';
		$blockers = Modules::blockers( 'agents' );
		if ( $blockers && Modules::enabled( 'agents' ) ) {
			echo '<p class="ziplogger-error"><strong>' . esc_html__( 'Switched on, but not running:', 'ziplogger-error-monitoring-session-replay' ) . '</strong> ' . esc_html( implode( ' ', $blockers ) ) . '</p>';
		}

		echo '<dl class="ziplogger-effects">';
		echo '<dt>' . esc_html__( 'Data collected', 'ziplogger-error-monitoring-session-replay' ) . '</dt><dd>' . esc_html__( 'Timing statistics of pointer movement, scrolling and key presses (intervals and their spread), plus the browser\'s user agent. Never pointer positions, typed text, passwords, payment details or form values. Password fields, payment areas and anything marked data-zl-no-track are ignored.', 'ziplogger-error-monitoring-session-replay' ) . '</dd>';
		echo '<dt>' . esc_html__( 'Effect on traffic', 'ziplogger-error-monitoring-session-replay' ) . '</dt><dd>' . esc_html__( 'Detection uses a tab-scoped security ID and reports activity even after human verification. A bot verdict triggers a page check with this site. Protection: one policy request a minute and one decision report a minute from this server, in the background; nothing on the request path.', 'ziplogger-error-monitoring-session-replay' ) . '</dd>';
		echo '<dt>' . esc_html__( 'Caching', 'ziplogger-error-monitoring-session-replay' ) . '</dt><dd>' . esc_html__( 'The local rule also checks ordinary pages for a signed bot verdict. Bypass page caching for requests with the bot cookie. Pages served by a page cache or CDN do not run PHP, so path rules from ZipLogger cannot apply to them either. Every challenge, block and error response is marked no-store.', 'ziplogger-error-monitoring-session-replay' ) . '</dd>';
		echo '</dl>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ziplogger-form" autocomplete="off">';
		Fields::form_header( 'agents', 'agents' );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::key_row();
		echo '<tr><th scope="row">' . esc_html__( 'Observation window', 'ziplogger-error-monitoring-session-replay' ) . '</th><td>';
		$status = Status::snapshot();
		if ( $status['observation_seconds'] > 0 ) {
			/* translators: %d: seconds. */
			echo '<p><strong>' . esc_html( sprintf( _n( '%d second', '%d seconds', $status['observation_seconds'], 'ziplogger-error-monitoring-session-replay' ), $status['observation_seconds'] ) ) . '</strong></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Not known yet (it is read from ZipLogger once a Bot Protection key works).', 'ziplogger-error-monitoring-session-replay' ) . '</strong></p>';
		}
		echo '<p class="description">' . esc_html__( 'How long a visitor is observed before being classified. Scoring happens in ZipLogger, so this is set there, under Bot Protection, Settings, and applies to every site of the workspace.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
		echo '</td></tr></tbody></table>';
		Fields::render_module_rows( 'agents', self::fields( Agents::protection_problem() ), $s['agents'] );
		submit_button( __( 'Save Agent Detection settings', 'ziplogger-error-monitoring-session-replay' ) );
		echo '</form>';

		self::status_section( $status, 'agents' );
	}

	/**
	 * The lasting answer to "is this site protected?", from what protection does now and not from what was last
	 * saved. Shown on every tab while protection is switched on but not working (it cannot be dismissed); on the Agent
	 * Detection tab it is always shown, so "switched off" never looks like "broken".
	 *
	 * @param string $tab Current tab.
	 * @return void
	 */
	public static function protection_notice( $tab ) {
		$state   = Agents::protection_state();
		$problem = Agents::protection_problem();
		if ( '' === $problem && 'agents' !== $tab ) {
			return;
		}
		$lines = array();
		if ( '' === $problem ) {
			$type = 'off' === $state ? 'info' : 'success';
			if ( 'enforce' === $state ) {
				$title = __( 'Bot Protection is working: unverified visitors are checked on forms and APIs.', 'ziplogger-error-monitoring-session-replay' );
			} elseif ( 'monitor' === $state ) {
				$title = __( 'Bot Protection is working in Monitor mode: decisions are recorded and nothing is blocked.', 'ziplogger-error-monitoring-session-replay' );
			} else {
				$title = __( 'Bot Protection is switched off in these settings: forms and APIs are not checked.', 'ziplogger-error-monitoring-session-replay' );
			}
		} else {
			$by_key = in_array( $state, array( 'missing_key', 'invalid_key', 'refused_key' ), true );
			$type   = $by_key ? 'error' : 'warning';
			$title  = __( 'Bot Protection is switched on but NOT working.', 'ziplogger-error-monitoring-session-replay' );

			$lines[] = $problem;
			$closed  = 'closed' === Agents::settings()['fail_mode'] && Agents::protection_active() && ! in_array( $state, array( 'emergency_off', 'off_in_ziplogger' ), true );
			$lines[] = $closed
				? __( 'Visitors who are not verified are refused on forms and APIs, because you chose to fail closed.', 'ziplogger-error-monitoring-session-replay' )
				: __( 'Bots can use your forms and APIs until this is fixed.', 'ziplogger-error-monitoring-session-replay' );
			if ( $by_key && in_array( Settings::key_location( 'botprotect' ), array( 'constant', 'environment' ), true ) ) {
				$lines[] = __( 'To fix it, correct ZIPLOGGER_BOTPROTECT_KEY in wp-config.php or the environment. It must be a ZipLogger API key created with "Bot Protection middleware" ticked; it starts with "zk_".', 'ziplogger-error-monitoring-session-replay' );
			} elseif ( $by_key ) {
				$lines[] = __( 'To fix it, open Settings, API keys in ZipLogger, tick "Bot Protection middleware", create a key (it starts with "zk_"), then paste it into "Bot Protection key" on the Agent Detection tab and save.', 'ziplogger-error-monitoring-session-replay' );
			} elseif ( 'unconfirmed' === $state ) {
				$lines[] = __( 'Press "Test connection" on the Agent Detection tab to see the reason. Protection starts working again by itself when ZipLogger answers.', 'ziplogger-error-monitoring-session-replay' );
			}
		}
		echo '<div class="notice notice-' . esc_attr( $type ) . ' ziplogger-protection" data-ziplogger-protection="' . esc_attr( $state ) . '"><p><strong>' . esc_html( $title ) . '</strong></p>';
		if ( $lines ) {
			echo '<p>' . esc_html( implode( ' ', $lines ) ) . '</p>';
			if ( 'agents' !== $tab ) {
				echo '<p><a href="' . esc_url( Settings_Page::url( 'agents' ) ) . '">' . esc_html__( 'Agent Detection', 'ziplogger-error-monitoring-session-replay' ) . '</a></p>';
			}
		}
		echo '</div>';
	}

	/**
	 * The status table and the "Test connection" button (also shown on the Diagnostics tab).
	 *
	 * @param array  $st  Status snapshot.
	 * @param string $tab Tab to return to after the test.
	 * @return void
	 */
	public static function status_section( array $st, $tab ) {
		$yes = __( 'Yes', 'ziplogger-error-monitoring-session-replay' );
		$no  = __( 'No', 'ziplogger-error-monitoring-session-replay' );
		echo '<h3>' . esc_html__( 'Agent Detection status', 'ziplogger-error-monitoring-session-replay' ) . '</h3>';
		echo '<table class="widefat striped ziplogger-health" role="presentation"><tbody>';
		Settings_Page::row( __( 'OpenSSL available', 'ziplogger-error-monitoring-session-replay' ), $st['openssl'] ? $yes : __( 'No - tokens cannot be checked, so verification counts as unavailable and the fail mode applies', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Bot Protection key', 'ziplogger-error-monitoring-session-replay' ), '' !== $st['key_hint'] ? $st['key_hint'] . ' (' . $st['key_source'] . ')' : __( 'Not set', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Endpoint', 'ziplogger-error-monitoring-session-replay' ), $st['endpoint'] );
		Settings_Page::row( __( 'Policy', 'ziplogger-error-monitoring-session-replay' ), $st['policy_loaded'] ? sprintf( /* translators: %d: policy version. */ __( 'Version %d', 'ziplogger-error-monitoring-session-replay' ), $st['policy_version'] ) . ( $st['policy_enabled'] ? '' : ' - ' . __( 'protection is switched off in ZipLogger, so nothing is checked', 'ziplogger-error-monitoring-session-replay' ) ) : __( 'None fetched yet', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Last policy change fetched', 'ziplogger-error-monitoring-session-replay' ), $st['last_fetch'] ? Settings_Page::ago( $st['last_fetch'], $st['now'] ) : __( 'Never', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Last confirmed by ZipLogger', 'ziplogger-error-monitoring-session-replay' ), $st['last_success'] ? Settings_Page::ago( $st['last_success'], $st['now'] ) : __( 'Never', 'ziplogger-error-monitoring-session-replay' ) );
		if ( '' !== $st['last_error'] ) {
			Settings_Page::row( __( 'Last error', 'ziplogger-error-monitoring-session-replay' ), $st['last_error'] . ( $st['last_error_at'] ? ' - ' . Settings_Page::ago( $st['last_error_at'], $st['now'] ) : '' ) );
		}
		Settings_Page::row( __( 'Verification available', 'ziplogger-error-monitoring-session-replay' ), $st['verification_available'] ? $yes : __( 'No - the fail mode of each rule applies', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Observation window (from ZipLogger)', 'ziplogger-error-monitoring-session-replay' ), $st['observation_seconds'] > 0 ? sprintf( /* translators: %d: seconds. */ _n( '%d second', '%d seconds', $st['observation_seconds'], 'ziplogger-error-monitoring-session-replay' ), $st['observation_seconds'] ) : __( 'Not known yet', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Rules in force', 'ziplogger-error-monitoring-session-replay' ), sprintf( /* translators: 1: number of local rules, 2: number of rules from ZipLogger. */ __( '%1$d local, %2$d from ZipLogger', 'ziplogger-error-monitoring-session-replay' ), $st['local_rules'], $st['ziplogger_rules'] ) );
		Settings_Page::row( __( 'Mode', 'ziplogger-error-monitoring-session-replay' ), ( 'enforce' === $st['mode'] ? __( 'Enforce', 'ziplogger-error-monitoring-session-replay' ) : __( 'Monitor (nothing is blocked)', 'ziplogger-error-monitoring-session-replay' ) ) . ( $st['protection_running'] ? '' : ' - ' . __( 'not in effect', 'ziplogger-error-monitoring-session-replay' ) ) );
		if ( $st['disabled_by_constant'] ) {
			Settings_Page::row( __( 'Emergency switch', 'ziplogger-error-monitoring-session-replay' ), __( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION is set in wp-config.php: no request is checked.', 'ziplogger-error-monitoring-session-replay' ) );
		}
		$parts = array();
		foreach ( $st['decisions_24h'] as $outcome => $n ) {
			$parts[] = $outcome . ': ' . number_format_i18n( (int) $n );
		}
		Settings_Page::row( __( 'Decisions, last 24 hours', 'ziplogger-error-monitoring-session-replay' ), $parts ? implode( ', ', $parts ) : __( 'None', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Last report sent', 'ziplogger-error-monitoring-session-replay' ), $st['last_report'] ? Settings_Page::ago( $st['last_report'], $st['now'] ) . ( $st['last_report_status'] ? ' (HTTP ' . $st['last_report_status'] . ')' : '' ) : __( 'Never', 'ziplogger-error-monitoring-session-replay' ) );
		Settings_Page::row( __( 'Background task (WP-Cron)', 'ziplogger-error-monitoring-session-replay' ), $st['next_tick'] ? sprintf( /* translators: %s: date and time. */ __( 'Scheduled, next run %s', 'ziplogger-error-monitoring-session-replay' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $st['next_tick'] ) ) : __( 'Not scheduled', 'ziplogger-error-monitoring-session-replay' ) );
		echo '</tbody></table>';
		if ( $st['errors'] ) {
			echo '<details><summary>' . esc_html__( 'Recent errors', 'ziplogger-error-monitoring-session-replay' ) . '</summary><ul>';
			foreach ( array_reverse( $st['errors'] ) as $e ) {
				echo '<li><code>' . esc_html( isset( $e['at'] ) ? (string) $e['at'] : '' ) . '</code> ' . esc_html( isset( $e['message'] ) ? (string) $e['message'] : '' ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '<div class="ziplogger-actions">';
		Settings_Page::action_form( 'ziplogger_agents_test', __( 'Test connection', 'ziplogger-error-monitoring-session-replay' ), 'secondary', $tab );
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Fetches the protection policy from ZipLogger now with the Bot Protection key and shows the result.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
	}

	/**
	 * The write-only key field.
	 *
	 * @return void
	 */
	private static function key_row() {
		$source  = Settings::key_source( 'botprotect' );
		$where   = Settings::key_location( 'botprotect' );
		$problem = Settings::key_problem( 'botprotect' );
		echo '<tr><th scope="row"><label for="ziplogger-key-botprotect">' . esc_html__( 'Bot Protection key', 'ziplogger-error-monitoring-session-replay' ) . '</label></th><td>';
		if ( 'constant' === $where || 'environment' === $where ) {
			printf(
				'<p><strong>%1$s</strong> <code>%2$s</code></p>',
				esc_html( 'constant' === $where ? __( 'Set by the ZIPLOGGER_BOTPROTECT_KEY constant:', 'ziplogger-error-monitoring-session-replay' ) : __( 'Set by the ZIPLOGGER_BOTPROTECT_KEY environment variable:', 'ziplogger-error-monitoring-session-replay' ) ),
				esc_html( Settings::key_hint( 'botprotect' ) )
			);
		} else {
			if ( 'saved' === $source ) {
				printf( '<p><strong>%1$s</strong> <code>%2$s</code></p>', esc_html__( 'A key is saved:', 'ziplogger-error-monitoring-session-replay' ), esc_html( Settings::key_hint( 'botprotect' ) ) );
			} elseif ( 'invalid' === $source ) {
				echo '<p><strong>' . esc_html__( 'The stored key is not valid.', 'ziplogger-error-monitoring-session-replay' ) . '</strong></p>';
			} else {
				echo '<p><strong>' . esc_html__( 'No key saved.', 'ziplogger-error-monitoring-session-replay' ) . '</strong></p>';
			}
			printf(
				'<input type="password" id="ziplogger-key-botprotect" name="key[botprotect]" value="" class="regular-text" autocomplete="new-password" spellcheck="false" autocapitalize="off" aria-describedby="ziplogger-key-botprotect-help" placeholder="%s" />',
				esc_attr( 'saved' === $source ? __( 'Paste a new key to replace the saved one', 'ziplogger-error-monitoring-session-replay' ) : __( 'Paste a key (zk_...)', 'ziplogger-error-monitoring-session-replay' ) )
			);
			if ( 'none' !== $source ) {
				printf(
					'<p><label for="ziplogger-key-botprotect-remove"><input type="checkbox" id="ziplogger-key-botprotect-remove" name="remove_key[botprotect]" value="1" /> %s</label></p>',
					esc_html__( 'Remove the saved key', 'ziplogger-error-monitoring-session-replay' )
				);
			}
			/* translators: %s: constant name */
			echo '<p class="description">' . esc_html( sprintf( __( 'Or define %s in wp-config.php.', 'ziplogger-error-monitoring-session-replay' ), 'ZIPLOGGER_BOTPROTECT_KEY' ) ) . '</p>';
		}
		echo '<p class="description" id="ziplogger-key-botprotect-help">' . esc_html__( 'A key with the botprotect scope (ZipLogger, Settings, API keys). It is a secret: this server uses it to fetch the protection policy and to report decisions, and it never appears in a page, a script or a log. Not the browser key.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
		if ( '' !== $problem ) {
			echo '<p class="ziplogger-error"><strong>' . esc_html( $problem ) . '</strong></p>';
		}
		echo '</td></tr>';
	}

	/**
	 * The settings fields.
	 *
	 * @param string $problem Why protection is switched on but not working ('' when it works or is off).
	 * @return array[]
	 */
	public static function fields( $problem = '' ) {
		return array(
			array(
				'type'  => 'section',
				'label' => __( 'Detection', 'ziplogger-error-monitoring-session-replay' ),
				'help'  => __( 'Runs in visitors\' browsers with the browser key, under the "browser" consent category. On its own it only labels sessions, logs and replays as person, bot or unknown in ZipLogger; it never blocks anything.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'            => 'enabled',
				'type'           => 'checkbox',
				'label'          => __( 'Detection', 'ziplogger-error-monitoring-session-replay' ),
				'checkbox_label' => __( 'Detect people, AI agents and bots in the browser', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'type'  => 'section',
				'label' => __( 'Protection', 'ziplogger-error-monitoring-session-replay' ),
				'help'  => __( 'Checks the verification token on this server. Covers login, registration and password reset, comments, WooCommerce checkout (including the block checkout), add-to-cart and account forms, admin-ajax for visitors who are not signed in, and REST API writes, plus any path rules set in ZipLogger. A signed bot verdict also applies to page views and takes priority over earlier human verification. Start in Monitor mode and watch the decisions before you enforce.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'            => 'protect',
				'type'           => 'checkbox',
				'label'          => __( 'Protection', 'ziplogger-error-monitoring-session-replay' ),
				'checkbox_label' => __( 'Check visitors on forms and APIs (needs the Bot Protection key)', 'ziplogger-error-monitoring-session-replay' ),
				/* translators: %s: why protection is not working. */
				'problem'        => '' !== $problem ? sprintf( __( 'Protection is not working: %s', 'ziplogger-error-monitoring-session-replay' ), $problem ) : '',
			),
			array(
				'key'     => 'mode',
				'type'    => 'select',
				'label'   => __( 'Mode', 'ziplogger-error-monitoring-session-replay' ),
				'options' => array(
					'monitor' => __( 'Monitor: record what would happen, block nothing', 'ziplogger-error-monitoring-session-replay' ),
					'enforce' => __( 'Enforce: challenge and block', 'ziplogger-error-monitoring-session-replay' ),
				),
				'help'    => __( 'In Monitor mode rules from ZipLogger are monitored too, even ones set to enforce there.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'   => 'human_threshold',
				'type'  => 'number',
				'label' => __( 'Human score needed', 'ziplogger-error-monitoring-session-replay' ),
				'unit'  => '%',
				'min'   => 50,
				'max'   => 100,
				'help'  => __( 'A visitor whose verified human score is at least this passes the local rule; below it they are asked to verify.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'            => 'block_ai',
				'type'           => 'checkbox',
				'label'          => __( 'Block AI agents', 'ziplogger-error-monitoring-session-replay' ),
				'checkbox_label' => __( 'Block AI crawlers and agents, and automated browsers', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'            => 'block_automation',
				'type'           => 'checkbox',
				'label'          => __( 'Block scripted automation', 'ziplogger-error-monitoring-session-replay' ),
				'checkbox_label' => __( 'Block scrapers and other unidentified automation', 'ziplogger-error-monitoring-session-replay' ),
				'help'           => __( 'Search engines, link previews and uptime monitors are never blocked by these two switches.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'            => 'exempt_signed_in',
				'type'           => 'checkbox',
				'label'          => __( 'Signed-in users', 'ziplogger-error-monitoring-session-replay' ),
				'checkbox_label' => __( 'Never check signed-in users', 'ziplogger-error-monitoring-session-replay' ),
				'help'           => __( 'Administrators are never checked, whatever this says.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'     => 'fail_mode',
				'type'    => 'select',
				'label'   => __( 'If ZipLogger cannot be reached', 'ziplogger-error-monitoring-session-replay' ),
				'options' => array(
					'open'   => __( 'Let visitors through (fail open, recommended)', 'ziplogger-error-monitoring-session-replay' ),
					'closed' => __( 'Refuse unverified visitors (fail closed)', 'ziplogger-error-monitoring-session-replay' ),
				),
				'help'    => __( 'Applies to the local rule. Rules from ZipLogger carry their own fail mode.', 'ziplogger-error-monitoring-session-replay' ),
			),
			array(
				'key'         => 'exclude_paths',
				'type'        => 'textarea',
				'label'       => __( 'Never check these paths', 'ziplogger-error-monitoring-session-replay' ),
				'placeholder' => "/wp-json/my-plugin/*\n/webhooks/**",
				'help'        => __( 'URL paths starting with "/" (one per line; * matches within one segment, ** matches anything). Also not observed by the browser detector.', 'ziplogger-error-monitoring-session-replay' ),
			),
		);
	}
}
