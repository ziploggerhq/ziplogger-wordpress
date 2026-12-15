<?php
/**
 * Settings -> ZipLogger: the tabbed screen shell, request handlers and shared pieces.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Admin;

use ZipLogger\WordPress\Agents\Agents;
use ZipLogger\WordPress\Agents\Policy_Client;
use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Destination;
use ZipLogger\WordPress\Health;
use ZipLogger\WordPress\Meta_Store;
use ZipLogger\WordPress\Modules;
use ZipLogger\WordPress\Queue_Store;
use ZipLogger\WordPress\Scheduler;
use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Settings_Schema;
use ZipLogger\WordPress\Worker;

defined( 'ABSPATH' ) || exit;

/**
 * Every state-changing request is an admin-post.php action that checks BOTH the capability
 * (manage_options) and a nonce - a nonce proves intent, it is not authorization. Results are shown
 * as one-shot notices kept in a short-lived per-user transient, so nothing user-supplied travels in
 * a redirect URL. No credential is ever rendered: only a masked hint is shown.
 *
 * The screen is ordinary server-rendered WordPress admin markup (tabs, form tables, cards): no
 * front-end framework is loaded, and the only script is a confirmation for destructive actions.
 */
final class Settings_Page {

	const SLUG       = 'ziplogger';
	const CAPABILITY = 'manage_options';

	/**
	 * Tab slug => label.
	 *
	 * @return array<string,string>
	 */
	public static function tabs() {
		return array(
			'overview'    => __( 'Overview', 'ziplogger-error-monitoring-session-replay' ),
			'connection'  => __( 'Connection', 'ziplogger-error-monitoring-session-replay' ),
			'logs'        => __( 'Server logs', 'ziplogger-error-monitoring-session-replay' ),
			'browser'     => __( 'Browser monitoring', 'ziplogger-error-monitoring-session-replay' ),
			'analytics'   => __( 'Analytics', 'ziplogger-error-monitoring-session-replay' ),
			'replay'      => __( 'Session replay', 'ziplogger-error-monitoring-session-replay' ),
			'tracing'     => __( 'Tracing', 'ziplogger-error-monitoring-session-replay' ),
			'woocommerce' => __( 'WooCommerce', 'ziplogger-error-monitoring-session-replay' ),
			'agents'      => __( 'Agent Detection', 'ziplogger-error-monitoring-session-replay' ),
			'privacy'     => __( 'Privacy and consent', 'ziplogger-error-monitoring-session-replay' ),
			'diagnostics' => __( 'Diagnostics', 'ziplogger-error-monitoring-session-replay' ),
		);
	}

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_ziplogger_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_ziplogger_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_ziplogger_flush', array( $this, 'handle_flush' ) );
		add_action( 'admin_post_ziplogger_clear', array( $this, 'handle_clear' ) );
		add_action( 'admin_post_ziplogger_held', array( $this, 'handle_held' ) );
		add_action( 'admin_post_ziplogger_diagnostics', array( $this, 'handle_diagnostics' ) );
		add_action( 'admin_post_ziplogger_test_read', array( $this, 'handle_test_read' ) );
		add_action( 'admin_post_ziplogger_agents_test', array( $this, 'handle_agents_test' ) );
		\ZipLogger\WordPress\Dashboard\Ajax::register();
		add_filter( 'plugin_action_links_' . plugin_basename( ZIPLOGGER_FILE ), array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
	}

	/**
	 * "Documentation" and "Demo shop" links under the plugin's description on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @param string   $file  Plugin file the row is for.
	 * @return string[]
	 */
	public function row_meta( $links, $file ) {
		if ( plugin_basename( ZIPLOGGER_FILE ) !== $file ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( Tabs\Common::DOCS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'ziplogger-error-monitoring-session-replay' ) . '</a>';
		$links[] = '<a href="' . esc_url( Tabs\Common::DEMO_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Demo shop', 'ziplogger-error-monitoring-session-replay' ) . '</a>';
		return $links;
	}

	/**
	 * Settings -> ZipLogger.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_options_page(
			__( 'ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
			__( 'ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Assets load on this screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( 'settings_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'ziplogger-admin', ZIPLOGGER_URL . 'assets/admin.css', array(), ZIPLOGGER_VERSION );
		wp_enqueue_script( 'ziplogger-admin', ZIPLOGGER_URL . 'assets/admin.js', array(), ZIPLOGGER_VERSION, true );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'ziplogger-error-monitoring-session-replay' ) . '</a>' );
		return $links;
	}

	/**
	 * Screen URL, optionally for one tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		return '' !== $tab && isset( self::tabs()[ $tab ] ) && 'overview' !== $tab ? $url . '&tab=' . $tab : $url;
	}

	// ---------------------------------------------------------------------------------------------
	// Request handlers.
	// ---------------------------------------------------------------------------------------------

	/**
	 * Refuse the request unless the user may manage options AND the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private function authorize( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage ZipLogger.', 'ziplogger-error-monitoring-session-replay' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * The tab a request came from (validated against the known tabs).
	 *
	 * @param array $post Unslashed request values.
	 * @return string
	 */
	private function tab_of( array $post ) {
		$tab = isset( $post['tab'] ) && is_string( $post['tab'] ) ? sanitize_key( $post['tab'] ) : 'overview';
		return isset( self::tabs()[ $tab ] ) ? $tab : 'overview';
	}

	/**
	 * Save one section of settings.
	 *
	 * @return void
	 */
	public function handle_save() {
		$this->authorize( 'ziplogger_save' );

		$post    = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in authorize(); every value is validated below.
		$post    = is_array( $post ) ? $post : array();
		$section = isset( $post['section'] ) && is_string( $post['section'] ) ? sanitize_key( $post['section'] ) : '';
		$tab     = $this->tab_of( $post );
		$current = Settings::get();
		$notices = array();
		$errors  = array();

		switch ( $section ) {
			case 'connection':
				$notices = $this->save_connection( $post, $current );
				$errors  = null; // The connection handler builds its own notices.
				break;

			case 'logs':
				$result = Settings::validate_submission( $post, $current, array( 'logs' ) );
				$new    = $result['settings'];
				$errors = $result['errors'];
				Settings::save( $new );
				if ( $new['enabled'] && ! Settings::is_configured() ) {
					$notices[] = array( 'warning', __( 'Collection is on, but there is no server API key yet, so nothing can be delivered. Events wait in the local queue.', 'ziplogger-error-monitoring-session-replay' ) );
				}
				if ( $new['enabled'] && Settings::is_configured() && ( new Queue_Store() )->stats()['count'] > 0 ) {
					Scheduler::ensure_scheduled( Clock::time() );
				}
				break;

			case 'privacy':
				$basics         = Settings::validate_submission( $post, $current, array( 'basics' ) );
				$new            = $basics['settings'];
				$module         = isset( $post['ziplogger']['consent'] ) && is_array( $post['ziplogger']['consent'] ) ? $post['ziplogger']['consent'] : array();
				$checked        = Settings_Schema::validate_module( 'consent', $module, $current['consent'] );
				$new['consent'] = $checked['values'];
				$errors         = array_merge( $basics['errors'], $checked['errors'] );
				Settings::save( $new );
				break;

			case 'browser':
			case 'analytics':
			case 'replay':
			case 'tracing':
			case 'woocommerce':
				$module          = isset( $post['ziplogger'][ $section ] ) && is_array( $post['ziplogger'][ $section ] ) ? $post['ziplogger'][ $section ] : array();
				$checked         = Settings_Schema::validate_module( $section, $module, $current[ $section ] );
				$new             = $current;
				$new[ $section ] = $checked['values'];
				$errors          = $checked['errors'];

				// A module cannot be switched on while something it needs is missing: say so instead of
				// pretending it runs. One that was already on stays on (and is shown as not running), so saving
				// another field never switches it off behind the administrator's back.
				if ( ! empty( $new[ $section ]['enabled'] ) && empty( $current[ $section ]['enabled'] ) ) {
					$blockers = $this->blockers_if_enabled( $section, $new );
					if ( $blockers ) {
						$new[ $section ]['enabled'] = false;
						foreach ( $blockers as $b ) {
							/* translators: 1: module name, 2: what is missing. */
							$errors[] = sprintf( __( '%1$s was not switched on: %2$s', 'ziplogger-error-monitoring-session-replay' ), self::tabs()[ $section ], $b );
						}
					}
				}
				Settings::save( $new );
				break;

			case 'agents':
				$result  = $this->save_agents( $post, $current );
				$errors  = $result['errors'];
				$notices = $result['notices'];
				break;

			default:
				$errors = array( __( 'Unknown settings section.', 'ziplogger-error-monitoring-session-replay' ) );
		}

		if ( null !== $errors ) {
			foreach ( $errors as $error ) {
				$notices[] = array( 'error', $error );
			}
			if ( ! $errors ) {
				array_unshift( $notices, array( 'success', __( 'Settings saved.', 'ziplogger-error-monitoring-session-replay' ) ) );
			}
		}
		$this->finish( $notices, $tab );
	}

	/**
	 * Save the Agent Detection section: the module settings and the write-only Bot Protection key.
	 *
	 * @param array $post    Unslashed request.
	 * @param array $current Current settings.
	 * @return array{errors:string[],notices:array[]}
	 */
	private function save_agents( array $post, array $current ) {
		$key     = $this->save_botprotect_key( $post );
		$notices = $key['notices'];
		$errors  = $key['errors'];

		$module  = isset( $post['ziplogger']['agents'] ) && is_array( $post['ziplogger']['agents'] ) ? $post['ziplogger']['agents'] : array();
		$checked = Settings_Schema::validate_module( 'agents', $module, $current['agents'] );
		$new     = $current;
		$values  = $checked['values'];
		$errors  = array_merge( $errors, $checked['errors'] );
		$label   = self::tabs()['agents'];
		if ( ! empty( $values['enabled'] ) && empty( $current['agents']['enabled'] ) && '' === Settings::browser_key() ) {
			$values['enabled'] = false;
			/* translators: 1: module name, 2: what is missing. */
			$errors[] = sprintf( __( '%1$s was not switched on: %2$s', 'ziplogger-error-monitoring-session-replay' ), $label, __( 'detection needs a browser API key on the Connection tab first.', 'ziplogger-error-monitoring-session-replay' ) );
		}
		// Protection without a working key is kept as asked, and every tab says that it is not working and why (see
		// Agent_Detection::protection_notice()): switching it off here would hide that the site is unprotected.
		$new['agents'] = $values;
		Settings::save( $new );
		Agents::sync_schedule();
		$was_enforcing = ! empty( $current['agents']['protect'] ) && 'enforce' === $current['agents']['mode'];
		if ( ! $was_enforcing && 'enforce' === Agents::protection_state() ) {
			$notices[] = array( 'warning', __( 'Enforce mode is on: unverified visitors are now asked to verify on protected forms and APIs. If you are ever locked out, define ZIPLOGGER_DISABLE_AGENT_PROTECTION in wp-config.php.', 'ziplogger-error-monitoring-session-replay' ) );
		}
		return array(
			'errors'  => $errors,
			'notices' => $notices,
		);
	}

	/**
	 * Apply the Bot Protection key fields of a submission. A new key replaces the saved one only when it has the
	 * right format and ZipLogger accepts it, so a wrong key never costs a site its working protection.
	 *
	 * @param array $post Unslashed request.
	 * @return array{errors:string[],notices:array[]}
	 */
	private function save_botprotect_key( array $post ) {
		$out    = array(
			'errors'  => array(),
			'notices' => array(),
		);
		$key    = isset( $post['key']['botprotect'] ) && is_string( $post['key']['botprotect'] ) ? trim( $post['key']['botprotect'] ) : '';
		$remove = ! empty( $post['remove_key']['botprotect'] );
		if ( '' === $key && ! $remove ) {
			return $out;
		}
		if ( '' === $key ) {
			Settings::remove_key( 'botprotect' );
			( new Policy_Client() )->forget();
			$out['notices'][] = array( 'success', __( 'The saved Bot Protection key was removed.', 'ziplogger-error-monitoring-session-replay' ) );
			return $out;
		}

		// With a new key, "remove" means "replace": nothing is removed until the new key is known to work.
		$error = Settings::check_key( 'botprotect', $key );
		if ( '' !== $error ) {
			$out['errors'][] = $error;
			return $out;
		}
		if ( in_array( Settings::key_location( 'botprotect' ), array( 'constant', 'environment' ), true ) ) {
			$out['errors'][] = __( 'The Bot Protection key is set in wp-config.php or the environment, so the key you entered was not saved. Change it there.', 'ziplogger-error-monitoring-session-replay' );
			return $out;
		}
		$client = new Policy_Client();
		$probe  = Policy_Client::probe( $key );
		if ( 'refused' === $probe['result'] ) {
			$out['errors'][] = __( 'ZipLogger refused that key, so it was not saved. Use a key created with "Bot Protection middleware" ticked (ZipLogger, Settings, API keys) that was not revoked. The server, browser and read keys do not work here. The saved key was not changed.', 'ziplogger-error-monitoring-session-replay' );
			return $out;
		}
		if ( 'unknown' === $probe['result'] && '' !== Agents::key() && ! $client->key_refused() && null !== Policy_Client::policy() ) {
			/* translators: %s: what went wrong. */
			$out['errors'][] = sprintf( __( 'The new key could not be checked with ZipLogger (%s), so the saved key was kept. Try again in a few minutes.', 'ziplogger-error-monitoring-session-replay' ), $probe['message'] );
			return $out;
		}
		$error = Settings::save_key( 'botprotect', $key );
		if ( '' !== $error ) {
			$out['errors'][] = $error;
			return $out;
		}
		if ( 'accepted' === $probe['result'] ) {
			$client->adopt( $probe['policy'], $probe['at'] );
			$out['notices'][] = array( 'success', __( 'The Bot Protection key was saved, and ZipLogger accepted it.', 'ziplogger-error-monitoring-session-replay' ) );
		} else {
			$client->forget(); // A new key may belong to another workspace.
			/* translators: %s: what went wrong. */
			$out['notices'][] = array( 'warning', sprintf( __( 'The Bot Protection key was saved, but ZipLogger could not confirm it yet (%s). Protection works once it does.', 'ziplogger-error-monitoring-session-replay' ), $probe['message'] ) );
		}
		return $out;
	}

	/**
	 * "Test connection": fetch the protection policy now and say what happened. The key is never shown.
	 *
	 * @return void
	 */
	public function handle_agents_test() {
		$this->authorize( 'ziplogger_agents_test' );
		$tab = $this->tab_of( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the tab is validated.
		if ( '' === Agents::key() ) {
			$problem = Settings::key_problem( 'botprotect' );
			$this->finish( array( array( 'error', '' !== $problem ? $problem : __( 'Add a Bot Protection key on the Agent Detection tab first.', 'ziplogger-error-monitoring-session-replay' ) ) ), $tab );
			return;
		}
		$client = new Policy_Client();
		$result = $client->refresh( 10 );
		if ( $result['ok'] ) {
			$policy  = Policy_Client::policy();
			$version = null !== $policy && isset( $policy['version'] ) ? (int) $policy['version'] : 0;
			if ( 304 === $result['status'] ) {
				/* translators: %d: policy version. */
				$text = __( 'Connected. The policy is unchanged (version %d).', 'ziplogger-error-monitoring-session-replay' );
			} else {
				/* translators: %d: policy version. */
				$text = __( 'Connected. Policy version %d was fetched.', 'ziplogger-error-monitoring-session-replay' );
			}
			$notice = array( 'success', sprintf( $text, $version ) );
		} elseif ( 401 === $result['status'] || 403 === $result['status'] ) {
			$notice = array( 'error', __( 'ZipLogger refused the Bot Protection key. Check that it is a key with the botprotect scope and that it was not revoked.', 'ziplogger-error-monitoring-session-replay' ) );
		} else {
			/* translators: %s: what went wrong. */
			$notice = array( 'error', sprintf( __( 'The policy could not be fetched: %s', 'ziplogger-error-monitoring-session-replay' ), $result['message'] ) );
		}
		Agents::sync_schedule();
		$this->finish( array( $notice ), $tab );
	}

	/**
	 * What would block a module if it were switched on with these settings.
	 *
	 * @param string $module   Module.
	 * @param array  $settings Settings that would be saved.
	 * @return string[]
	 */
	private function blockers_if_enabled( $module, array $settings ) {
		$reasons = array();
		$browser = '' !== Settings::browser_key();
		if ( in_array( $module, array( 'browser', 'analytics', 'replay' ), true ) && ! $browser ) {
			$problem   = Settings::key_problem( 'browser' );
			$reasons[] = '' !== $problem ? $problem : __( 'add a browser API key on the Connection tab first.', 'ziplogger-error-monitoring-session-replay' );
		}
		if ( 'tracing' === $module && '' === Settings::api_key() ) {
			$reasons[] = __( 'add a server API key on the Connection tab first.', 'ziplogger-error-monitoring-session-replay' );
		}
		if ( 'tracing' === $module && ! empty( $settings['tracing']['browser'] ) && ! $browser ) {
			$reasons[] = __( 'browser-to-server tracing needs a browser API key.', 'ziplogger-error-monitoring-session-replay' );
		}
		if ( 'woocommerce' === $module ) {
			if ( ! Modules::woocommerce_active() ) {
				$reasons[] = __( 'WooCommerce is not active on this site.', 'ziplogger-error-monitoring-session-replay' );
			}
			if ( '' === Settings::api_key() ) {
				$reasons[] = __( 'add a server API key on the Connection tab first.', 'ziplogger-error-monitoring-session-replay' );
			}
		}
		return $reasons;
	}

	/**
	 * Save the connection section: label, environment, endpoint, credentials and the destination policy.
	 *
	 * @param array $post    Unslashed request.
	 * @param array $current Current settings.
	 * @return array[] Notices.
	 */
	private function save_connection( array $post, array $current ) {
		$notices = array();
		$before  = Destination::current();

		$result = Settings::validate_submission( $post, $current, array( 'connection' ) );
		Settings::save( $result['settings'] );
		foreach ( $result['errors'] as $error ) {
			$notices[] = array( 'error', $error );
		}

		$keys_changed = false;
		$new_keys     = isset( $post['key'] ) && is_array( $post['key'] ) ? $post['key'] : array();
		$remove       = isset( $post['remove_key'] ) && is_array( $post['remove_key'] ) ? $post['remove_key'] : array();
		foreach ( array_keys( Settings::KEY_KINDS ) as $kind ) {
			if ( 'botprotect' === $kind ) {
				continue; // Not a field of this tab; handled below exactly as on its own tab.
			}
			if ( ! empty( $remove[ $kind ] ) ) {
				Settings::remove_key( $kind );
				$keys_changed = true;
				/* translators: %s: server, browser or read. */
				$notices[] = array( 'success', sprintf( __( 'The saved %s key was removed.', 'ziplogger-error-monitoring-session-replay' ), Settings::key_label( $kind ) ) );
			} elseif ( isset( $new_keys[ $kind ] ) && is_string( $new_keys[ $kind ] ) && '' !== trim( $new_keys[ $kind ] ) ) {
				$error = Settings::save_key( $kind, $new_keys[ $kind ] );
				if ( '' !== $error ) {
					$notices[] = array( 'error', $error );
				} else {
					$keys_changed = true;
					/* translators: %s: server, browser or read. */
					$notices[] = array( 'success', sprintf( __( 'The %s key was saved.', 'ziplogger-error-monitoring-session-replay' ), Settings::key_label( $kind ) ) );
					if ( 0 !== strpos( trim( $new_keys[ $kind ] ), 'zk_' ) ) {
						$notices[] = array( 'warning', __( 'ZipLogger keys normally start with "zk_". If sending fails, check that you copied the right key.', 'ziplogger-error-monitoring-session-replay' ) );
					}
				}
			}
		}

		$botprotect = $this->save_botprotect_key( $post );
		$notices    = array_merge( $notices, $botprotect['notices'] );
		foreach ( $botprotect['errors'] as $error ) {
			$notices[] = array( 'error', $error );
		}
		Agents::sync_schedule();

		// Whatever was blocking delivery (a wrong key, a wrong URL) may just have been fixed, so saving
		// always lifts the pauses and lets the worker try again.
		( new Meta_Store() )->clear_gate();
		Scheduler::ensure_watchdog();

		// A different key or endpoint may mean a different workspace: queued data is never sent there
		// automatically. The administrator's policy decides what happens to it.
		$after = Destination::current();
		$queue = new Queue_Store();
		if ( '' !== $after && $before !== $after ) {
			$policy = Settings::get()['on_destination_change'];
			$held   = $queue->held_count( $after );
			if ( $held > 0 ) {
				if ( 'retarget' === $policy ) {
					$queue->retarget_held( $after );
					/* translators: %d: number of events. */
					$notices[] = array( 'warning', sprintf( _n( '%d queued item collected for the previous destination will now be sent to the new one, as you chose.', '%d queued items collected for the previous destination will now be sent to the new one, as you chose.', $held, 'ziplogger-error-monitoring-session-replay' ), $held ) );
				} elseif ( 'discard' === $policy ) {
					$deleted = $queue->discard_held( $after );
					( new Meta_Store() )->dropped( 'cleared', $deleted );
					/* translators: %d: number of events. */
					$notices[] = array( 'warning', sprintf( _n( '%d queued item collected for the previous destination was discarded, as you chose.', '%d queued items collected for the previous destination were discarded, as you chose.', $deleted, 'ziplogger-error-monitoring-session-replay' ), $deleted ) );
				} else {
					/* translators: %d: number of events. */
					$notices[] = array( 'warning', sprintf( _n( '%d queued item was collected for the previous key or endpoint. It is HELD, not sent, because the new key may belong to a different workspace. Choose what to do with it on the Connection tab.', '%d queued items were collected for the previous key or endpoint. They are HELD, not sent, because the new key may belong to a different workspace. Choose what to do with them on the Connection tab.', $held, 'ziplogger-error-monitoring-session-replay' ), $held ) );
				}
			}
		}
		if ( $keys_changed && Settings::is_configured() && $queue->stats()['count'] > 0 ) {
			Scheduler::ensure_scheduled( Clock::time() );
		}
		if ( ! $notices ) {
			$notices[] = array( 'success', __( 'Settings saved.', 'ziplogger-error-monitoring-session-replay' ) );
		} elseif ( ! in_array( 'error', array_column( $notices, 0 ), true ) ) {
			array_unshift( $notices, array( 'success', __( 'Settings saved.', 'ziplogger-error-monitoring-session-replay' ) ) );
		}
		return $notices;
	}

	/**
	 * Decide what happens to queued items held for another destination.
	 *
	 * @return void
	 */
	public function handle_held() {
		$this->authorize( 'ziplogger_held' );
		$choice      = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize().
		$destination = Destination::current();
		$queue       = new Queue_Store();
		$notices     = array();

		if ( '' === $destination ) {
			$notices[] = array( 'error', __( 'Add a server API key first.', 'ziplogger-error-monitoring-session-replay' ) );
		} elseif ( 'retarget' === $choice ) {
			$n = $queue->retarget_held( $destination );
			/* translators: %d: number of events. */
			$notices[] = array( 'success', sprintf( _n( '%d held item will now be sent to the current destination.', '%d held items will now be sent to the current destination.', $n, 'ziplogger-error-monitoring-session-replay' ), $n ) );
			Scheduler::ensure_scheduled( Clock::time() );
		} elseif ( 'discard' === $choice ) {
			$n = $queue->discard_held( $destination );
			( new Meta_Store() )->dropped( 'cleared', $n );
			/* translators: %d: number of events. */
			$notices[] = array( 'success', sprintf( _n( '%d held item was discarded.', '%d held items were discarded.', $n, 'ziplogger-error-monitoring-session-replay' ), $n ) );
		}
		$this->finish( $notices, 'connection' );
	}

	/**
	 * Send a test event and report exactly what ZipLogger answered.
	 *
	 * @return void
	 */
	public function handle_test() {
		$this->authorize( 'ziplogger_test' );
		$result = ( new Worker() )->send_test_event();

		$notices = array();
		if ( $result['ok'] && ! empty( $result['dropped'] ) ) {
			// Delivered, then discarded by the workspace's own drop rule: true, but not what "accepted" suggests.
			$notices[] = array( 'warning', $result['message'] );
		} elseif ( $result['ok'] ) {
			$notices[] = array(
				'success',
				sprintf(
					/* translators: 1: HTTP status code, 2: number of events accepted. */
					_n(
						'ZipLogger accepted the test event (HTTP %1$d, %2$d event). "Accepted" means it was received and queued for indexing; it can take a short while to appear in Search.',
						'ZipLogger accepted the test event (HTTP %1$d, %2$d events). "Accepted" means it was received and queued for indexing; it can take a short while to appear in Search.',
						(int) $result['accepted'],
						'ziplogger-error-monitoring-session-replay'
					),
					$result['status'],
					(int) $result['accepted']
				),
			);
		} else {
			$notices[] = array( 'error', $result['message'] );
		}
		$this->finish( $notices, $this->tab_of( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the tab is validated.
	}

	/**
	 * Check that the read key works (asks ZipLogger who it belongs to). Server side; the key is never shown.
	 *
	 * @return void
	 */
	public function handle_test_read() {
		$this->authorize( 'ziplogger_test_read' );
		$result = \ZipLogger\WordPress\Dashboard\Remote::health();
		$meta   = new Meta_Store();
		$notice = array();
		if ( $result['ok'] ) {
			$workspace = isset( $result['data']['workspace'] ) && is_string( $result['data']['workspace'] ) ? sanitize_text_field( $result['data']['workspace'] ) : '';
			$meta->set_json(
				'read_test',
				array(
					'at'        => Clock::time(),
					'ok'        => true,
					'workspace' => $workspace,
				)
			);
			$notice[] = array(
				'success',
				'' !== $workspace
					/* translators: %s: workspace name. */
					? sprintf( __( 'The read key works. It belongs to the workspace "%s".', 'ziplogger-error-monitoring-session-replay' ), $workspace )
					: __( 'The read key works.', 'ziplogger-error-monitoring-session-replay' ),
			);
		} else {
			$meta->set_json(
				'read_test',
				array(
					'at'    => Clock::time(),
					'ok'    => false,
					'error' => $result['error'],
				)
			);
			$notice[] = array( 'error', $result['error'] );
		}
		$this->finish( $notice, $this->tab_of( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the tab is validated.
	}

	/**
	 * Deliver queued items now.
	 *
	 * @return void
	 */
	public function handle_flush() {
		$this->authorize( 'ziplogger_flush' );
		$report = ( new Worker() )->run(
			array(
				'force'       => true,
				'max_seconds' => 25,
				'max_batches' => 20,
			)
		);

		$notices = array();
		if ( 'disabled' === $report['status'] ) {
			$notices[] = array( 'warning', __( 'Server collection is switched off, so queued items are not being delivered. Turn it on to send them.', 'ziplogger-error-monitoring-session-replay' ) );
		} elseif ( 'not_configured' === $report['status'] ) {
			$notices[] = array( 'error', $report['error'] );
		} else {
			$notices[] = array(
				'' === $report['error'] ? 'success' : 'warning',
				sprintf(
					/* translators: 1: items delivered, 2: items still waiting. */
					__( 'Delivered %1$d items. %2$d still waiting.', 'ziplogger-error-monitoring-session-replay' ),
					$report['events_sent'],
					$report['pending']
				) . ( '' !== $report['error'] ? ' ' . sprintf( /* translators: %s: error detail */ __( 'Last error: %s', 'ziplogger-error-monitoring-session-replay' ), $report['error'] ) : '' ),
			);
		}
		$this->finish( $notices, $this->tab_of( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the tab is validated.
	}

	/**
	 * Delete every queued item.
	 *
	 * @return void
	 */
	public function handle_clear() {
		$this->authorize( 'ziplogger_clear' );
		$deleted = ( new Queue_Store() )->clear();
		if ( $deleted > 0 ) {
			( new Meta_Store() )->dropped( 'cleared', $deleted );
		}
		$this->finish(
			array(
				array(
					'success',
					sprintf(
						/* translators: %d: number of items. */
						_n( 'Cleared %d queued item.', 'Cleared %d queued items.', $deleted, 'ziplogger-error-monitoring-session-replay' ),
						$deleted
					),
				),
			),
			$this->tab_of( wp_unslash( $_POST ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the tab is validated.
		);
	}

	/**
	 * Download a redacted diagnostics report.
	 *
	 * @return void
	 */
	public function handle_diagnostics() {
		$this->authorize( 'ziplogger_diagnostics' );
		$report = Tabs\Diagnostics::report();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ziplogger-diagnostics.json"' );
		echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download; contains no credentials.
		exit;
	}

	/**
	 * Store notices for the next page view and redirect back to a tab.
	 *
	 * @param array[] $notices List of [ type, message ].
	 * @param string  $tab     Tab to return to.
	 * @return void
	 */
	private function finish( array $notices, $tab = 'overview' ) {
		set_transient( self::notice_key(), $notices, 120 );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * Per-user transient key for one-shot notices.
	 *
	 * @return string
	 */
	private static function notice_key() {
		return 'ziplogger_notices_' . get_current_user_id();
	}

	// ---------------------------------------------------------------------------------------------
	// Rendering.
	// ---------------------------------------------------------------------------------------------

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'ziplogger-error-monitoring-session-replay' ), '', array( 'response' => 403 ) );
		}
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tabs     = self::tabs();
		$tab      = isset( $tabs[ $tab ] ) ? $tab : 'overview';
		$settings = Settings::get();
		( new Policy_Client() )->refresh_for_screen();
		$health = Health::snapshot();

		echo '<div class="wrap ziplogger-wrap">';
		printf(
			'<h1 class="ziplogger-title"><img class="ziplogger-logo" src="%1$s" width="22" height="32" alt="" />%2$s <span class="ziplogger-version">%3$s</span></h1>',
			esc_url( ZIPLOGGER_URL . 'assets/images/logo.png' ),
			esc_html__( 'ZipLogger', 'ziplogger-error-monitoring-session-replay' ),
			esc_html( ZIPLOGGER_VERSION )
		);
		// WordPress moves notices to this marker, so they land under the header band and not inside it.
		echo '<hr class="wp-header-end" />';
		$this->render_notices();
		Tabs\Agent_Detection::protection_notice( $tab );

		echo '<nav class="nav-tab-wrapper ziplogger-tabs" aria-label="' . esc_attr__( 'ZipLogger sections', 'ziplogger-error-monitoring-session-replay' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		Tabs\Common::docs_line();

		echo '<div class="ziplogger-panel">';
		switch ( $tab ) {
			case 'connection':
				Tabs\Connection::render( $settings, $health );
				break;
			case 'logs':
				Tabs\Logs::render( $settings, $health );
				break;
			case 'privacy':
				Tabs\Privacy::render( $settings, $health );
				break;
			case 'diagnostics':
				Tabs\Diagnostics::render( $settings, $health );
				break;
			case 'agents':
				Tabs\Agent_Detection::render( $settings, $health );
				break;
			case 'browser':
			case 'analytics':
			case 'replay':
			case 'tracing':
			case 'woocommerce':
				Tabs\Module::render( $tab, $settings, $health );
				break;
			default:
				Tabs\Overview::render( $settings, $health );
		}
		echo '</div></div>';
	}

	/**
	 * One-shot notices.
	 *
	 * @return void
	 */
	private function render_notices() {
		$notices = get_transient( self::notice_key() );
		if ( ! is_array( $notices ) ) {
			return;
		}
		delete_transient( self::notice_key() );
		foreach ( $notices as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice[0], $notice[1] ) ) {
				continue;
			}
			$type = in_array( $notice[0], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice[0] : 'info';
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( (string) $notice[1] ) );
		}
	}

	/**
	 * A small POST form for one action button (test, flush, clear ...).
	 *
	 * @param string      $action  admin-post action (also the nonce action).
	 * @param string      $label   Button label.
	 * @param string      $type    Button type: secondary, delete, primary.
	 * @param string      $tab     Tab to return to.
	 * @param string|null $confirm Confirmation text (enforced by admin.js).
	 * @param array       $extra   Extra hidden fields.
	 * @return void
	 */
	public static function action_form( $action, $label, $type, $tab, $confirm = null, array $extra = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( null !== $confirm ? ' data-ziplogger-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		foreach ( $extra as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		wp_nonce_field( $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * Format a timestamp as "date (n ago)".
	 *
	 * @param int $ts  Unix time.
	 * @param int $now Current time.
	 * @return string
	 */
	public static function ago( $ts, $now ) {
		if ( ! $ts ) {
			return '';
		}
		/* translators: 1: date and time, 2: how long ago. */
		return sprintf( __( '%1$s (%2$s ago)', 'ziplogger-error-monitoring-session-replay' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ), human_time_diff( $ts, $now ) );
	}

	/**
	 * A two-column table row (label, value), escaped.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return void
	 */
	public static function row( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}
}
