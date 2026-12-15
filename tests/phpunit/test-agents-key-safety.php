<?php
/**
 * Bot Protection configuration safety (1.3.2): wrong keys are refused before they replace anything, the settings
 * screen never claims a protection that is not there, and no save or upgrade loses a working configuration.
 */

use ZipLogger\WordPress\Admin\Settings_Page;
use ZipLogger\WordPress\Admin\Tabs\Diagnostics;
use ZipLogger\WordPress\Agents\Agents;
use ZipLogger\WordPress\Agents\Guard;
use ZipLogger\WordPress\Agents\Policy_Client;
use ZipLogger\WordPress\Agents\Status;
use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Modules;
use ZipLogger\WordPress\Settings;

class ZL_Key_Safety_Redirect extends Exception {}

class Test_Agents_Key_Safety extends ZL_TestCase {

	const OLD_KEY     = 'zk_test_old_botprotect_0123456789abcd';
	const NEW_KEY     = 'zk_test_new_botprotect_0123456789abcd';
	const BROWSER_KEY = 'zk_browser_public_key_012345678901';
	const SITE_KEY    = 'zbs_0123456789abcdef01234567';

	/**
	 * @var array
	 */
	private $server = array();

	public function set_up() {
		parent::set_up();
		$this->server = $_SERVER;
		foreach ( array( 'ziplogger_botprotect_key', 'ziplogger_browser_key', 'ziplogger_read_key', Agents::OPTION_POLICY ) as $option ) {
			delete_option( $option );
		}
		Policy_Client::reset_cache();
		Guard::reset();
		set_transient( Agents::LOCK, 1, 60 );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$this->responses = array( self::response( 401, array( 'error' => 'no' ) ) ); // Nothing is accepted unless a test says so.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		delete_transient( Agents::LOCK );
		wp_clear_scheduled_hook( Agents::HOOK_TICK );
		Guard::reset();
		$_SERVER            = $this->server;
		$_GET               = array();
		$_POST              = array();
		$_REQUEST           = array();
		$GLOBALS['pagenow'] = 'index.php';
		parent::tear_down();
	}

	public function catch_redirect() {
		throw new ZL_Key_Safety_Redirect( 'redirect' );
	}

	// ---------------------------------------------------------------------------------------------
	// Helpers.

	public static function policy( $version = 9, $enabled = true ) {
		return array(
			'format'    => 1,
			'version'   => $version,
			'tenant'    => 'acme',
			'site'      => 'zbs_wp',
			'enabled'   => $enabled,
			'verifyUrl' => 'https://app.ziplogger.ai/verify?site=zbs_wp',
			'keys'      => array(),
			'rules'     => array(),
		);
	}

	/** Policy-client state: confirmed five seconds ago unless told otherwise. */
	public static function state( array $values = array() ) {
		( new \ZipLogger\WordPress\Meta_Store() )->set_json(
			Policy_Client::STATE,
			array_merge(
				array(
					'lastAttempt' => Clock::time() - 5,
					'lastSuccess' => Clock::time() - 5,
				),
				$values
			)
		);
	}

	/** A site whose protection works: the state an update or a save must never damage. */
	private function working() {
		$this->assertSame( '', Settings::save_key( 'botprotect', self::OLD_KEY ) );
		Settings::save(
			array(
				'agents' => array(
					'protect'         => true,
					'mode'            => 'enforce',
					'human_threshold' => 90,
				),
			)
		);
		update_option( Agents::OPTION_POLICY, self::policy( 3 ), false );
		Policy_Client::reset_cache();
		self::state();
		$this->assertSame( 'enforce', Agents::protection_state() );
	}

	private function assert_untouched( $why = '' ) {
		$this->assertSame( self::OLD_KEY, Settings::key( 'botprotect' ), $why );
		$this->assertTrue( Settings::get()['agents']['protect'], $why );
		$this->assertSame( 'enforce', Settings::get()['agents']['mode'], $why );
		$this->assertSame( 3, Policy_Client::policy()['version'], 'The stored rules are kept too. ' . $why );
		$this->assertSame( 'enforce', Agents::protection_state(), $why );
		$this->assertTrue( $this->login_is_stopped(), $why );
	}

	/** The Agent Detection form as the browser sends it. */
	private function form( array $extra = array(), array $agents = array( 'protect' => '1' ) ) {
		return array_merge(
			array(
				'section'   => 'agents',
				'tab'       => 'agents',
				'key'       => array( 'botprotect' => '' ),
				'ziplogger' => array(
					'agents' => array_merge(
						array(
							'mode'             => 'enforce',
							'human_threshold'  => '90',
							'fail_mode'        => 'open',
							'exclude_paths'    => '',
							'exempt_signed_in' => '1',
							'block_ai'         => '1',
						),
						$agents
					),
				),
			),
			$extra
		);
	}

	private function submit_key( $key, array $extra = array() ) {
		return $this->save( $this->form( array_merge( array( 'key' => array( 'botprotect' => $key ) ), $extra ) ) );
	}

	private function save( array $data, $nonce = 'ziplogger_save' ) {
		delete_transient( 'ziplogger_notices_' . get_current_user_id() );
		$data['_wpnonce'] = wp_create_nonce( $nonce );
		$_POST            = wp_slash( $data );
		$_REQUEST         = $_POST;
		try {
			return $this->catch_die(
				static function () {
					( new Settings_Page() )->handle_save();
				}
			);
		} catch ( ZL_Key_Safety_Redirect $r ) {
			return $r;
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	private function notices( $type = null ) {
		$out = array();
		foreach ( (array) get_transient( 'ziplogger_notices_' . get_current_user_id() ) as $n ) {
			if ( is_array( $n ) && ( null === $type || $type === $n[0] ) ) {
				$out[] = $n[1];
			}
		}
		return implode( ' | ', $out );
	}

	private function screen( $tab = 'agents' ) {
		$_GET['tab'] = $tab;
		ob_start();
		( new Settings_Page() )->render();
		return html_entity_decode( ob_get_clean(), ENT_QUOTES );
	}

	/** Whether a visitor's sign-in attempt is stopped by the plugin, through the real request check. */
	private function login_is_stopped() {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$GLOBALS['pagenow']         = 'wp-login.php';
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['REQUEST_URI']     = '/wp-login.php';
		$_SERVER['HTTP_ACCEPT']     = 'text/html';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
		$_SERVER['REMOTE_ADDR']     = '198.51.100.7';
		$_POST                      = array(
			'log' => 'x',
			'pwd' => 'y',
		);
		Guard::reset();
		$response = Agents::protection_active() ? Guard::handle( Guard::context() ) : null; // The condition of Agents::register().
		$_POST    = array();
		Guard::reset();
		wp_set_current_user( $user );
		return null !== $response;
	}

	// ---------------------------------------------------------------------------------------------
	// Entering a key.

	public function test_a_valid_key_is_checked_accepted_and_protects() {
		$this->responses = array( self::response( 200, self::policy() ), self::response( 200, array( 'observationSeconds' => 30 ) ) );
		$this->submit_key( '  ' . self::NEW_KEY . "\n" );
		$this->assertSame( self::NEW_KEY, $this->requests[0]['args']['headers']['X-Api-Key'] );
		$this->assertSame( self::NEW_KEY, Settings::key( 'botprotect' ) );
		$this->assertStringContainsString( 'ZipLogger accepted it', $this->notices( 'success' ) );
		$this->assertSame( '', $this->notices( 'error' ) );
		$this->assertSame( 'enforce', Agents::protection_state() );
		$this->assertTrue( $this->login_is_stopped() );
		$this->assertSame( 30, Status::snapshot()['observation_seconds'] );
		$html = $this->screen();
		$this->assertStringContainsString( 'data-ziplogger-protection="enforce"', $html );
		$this->assertStringContainsString( 'Bot Protection is working', $html );
	}

	/** @dataProvider site_keys */
	public function test_a_public_site_key_is_rejected( $key ) {
		$this->submit_key( $key );
		$this->assertSame( 'none', Settings::key_source( 'botprotect' ) );
		$this->assertCount( 0, $this->requests, 'Refused here; nothing is sent.' );
		$error = $this->notices( 'error' );
		$this->assertStringContainsString( 'public site key (zbs_...)', $error );
		$this->assertStringContainsString( 'starts with "zk_"', $error );
		$this->assertStringContainsString( 'Bot Protection middleware', $error );
		$this->assertStringNotContainsString( trim( $key ), $error );
		$this->assertStringNotContainsString( 'Settings saved', $this->notices() );
	}

	public function site_keys() {
		return array(
			array( self::SITE_KEY ),
			array( ' ' . self::SITE_KEY . ' ' ),
			array( strtoupper( self::SITE_KEY ) ),
			array( 'zbs_x' ),
		);
	}

	public function test_a_site_key_is_rejected_in_every_other_slot_too() {
		foreach ( array( 'server', 'browser', 'read' ) as $kind ) {
			$this->assertStringContainsString( 'not an API key', Settings::save_key( $kind, self::SITE_KEY ) );
			$this->assertSame( 'none', Settings::key_source( $kind ) );
		}
	}

	/** @dataProvider malformed_keys */
	public function test_a_malformed_key_is_rejected_with_a_clear_error( $key ) {
		$this->working();
		$this->submit_key( $key );
		$this->assertStringContainsString( 'not a Bot Protection key', $this->notices( 'error' ) );
		$this->assertStringContainsString( 'starts with "zk_"', $this->notices( 'error' ) );
		$this->assertStringNotContainsString( '<script>', $this->notices() );
		$this->assertCount( 0, $this->requests );
		$this->assert_untouched();
	}

	public function malformed_keys() {
		return array(
			'no prefix'  => array( 'hello-world-12345678' ),
			'too short'  => array( 'zk_short' ),
			'quoted'     => array( '"' . self::NEW_KEY . '"' ),
			'header'     => array( "zk_abc\r\nX-Evil: 1234567890123" ),
			'markup'     => array( 'zk_<script>alert(1)</script>00000' ),
			'too long'   => array( 'zk_' . str_repeat( 'a', 300 ) ),
		);
	}

	/**
	 * @testWith [401]
	 *           [403]
	 */
	public function test_a_key_ziplogger_refuses_never_replaces_a_working_one( $status ) {
		$this->working();
		$this->responses = array( self::response( $status, array( 'error' => 'server-detail' ) ) );
		$this->submit_key( self::NEW_KEY );
		$this->assertStringContainsString( 'refused that key', $this->notices( 'error' ) );
		$this->assertStringNotContainsString( 'server-detail', $this->notices() );
		$this->assertStringNotContainsString( self::NEW_KEY, $this->notices() );
		$this->assert_untouched();
	}

	public function test_a_site_key_never_replaces_a_working_key_even_with_remove_ticked() {
		$this->working();
		$this->submit_key( self::SITE_KEY, array( 'remove_key' => array( 'botprotect' => '1' ) ) );
		$this->assertStringContainsString( 'public site key', $this->notices( 'error' ) );
		$this->assert_untouched();
	}

	public function test_remove_ticked_with_a_good_new_key_replaces_it() {
		$this->working();
		$this->responses = array( self::response( 200, self::policy() ), self::response( 404, '' ) );
		$this->submit_key( self::NEW_KEY, array( 'remove_key' => array( 'botprotect' => '1' ) ) );
		$this->assertSame( self::NEW_KEY, Settings::key( 'botprotect' ) );
		$this->assertSame( 9, Policy_Client::policy()['version'] );
		$this->assertSame( 'enforce', Agents::protection_state() );
	}

	/** @dataProvider no_answers */
	public function test_when_ziplogger_cannot_check_the_key_a_working_one_is_kept( $status, $body ) {
		$this->working();
		$this->responses = array( 0 === $status ? new WP_Error( 'http_request_failed', 'cURL: ' . self::NEW_KEY ) : self::response( $status, $body ) );
		$this->submit_key( self::NEW_KEY );
		$this->assertStringContainsString( 'could not be checked', $this->notices( 'error' ) );
		$this->assertStringNotContainsString( self::NEW_KEY, $this->notices() );
		$this->assert_untouched();
	}

	public function no_answers() {
		return array(
			'no connection'  => array( 0, '' ),
			'server error'   => array( 503, '' ),
			'rate limited'   => array( 429, '' ),
			'captive portal' => array( 200, '<html>sign in to the network</html>' ),
		);
	}

	public function test_a_first_key_that_cannot_be_checked_is_saved_but_not_shown_as_working() {
		$this->responses = array( self::response( 503, '' ) );
		$this->submit_key( self::NEW_KEY );
		$this->assertSame( self::NEW_KEY, Settings::key( 'botprotect' ) );
		$this->assertStringContainsString( 'could not confirm it yet', $this->notices( 'warning' ) );
		$this->assertSame( 'unconfirmed', Agents::protection_state() );
		$this->assertStringContainsString( 'NOT working', $this->screen() );
	}

	public function test_a_key_used_in_another_slot_is_refused() {
		Settings::save_key( 'browser', self::BROWSER_KEY );
		$this->working();
		$this->submit_key( self::BROWSER_KEY );
		$this->assertStringContainsString( 'already used', $this->notices( 'error' ) );
		$this->assertCount( 0, $this->requests );
		$this->assert_untouched();
	}

	public function test_the_connection_handler_applies_the_same_checks() {
		$this->working();
		$data = array(
			'section' => 'connection',
			'tab'     => 'connection',
		);
		$this->save( array_merge( $data, array( 'key' => array( 'botprotect' => self::SITE_KEY ) ) ) );
		$this->assertStringContainsString( 'public site key', $this->notices( 'error' ) );
		$this->assert_untouched();
		$this->save( array_merge( $data, array( 'key' => array( 'botprotect' => self::NEW_KEY ) ) ) );
		$this->assertStringContainsString( 'refused that key', $this->notices( 'error' ) );
		$this->assert_untouched();
	}

	public function test_a_key_from_wp_config_wins_and_the_form_cannot_change_it() {
		Settings::$constants['ZIPLOGGER_BOTPROTECT_KEY'] = self::OLD_KEY;
		$this->submit_key( self::NEW_KEY );
		$this->assertStringContainsString( 'wp-config.php', $this->notices( 'error' ) );
		$this->assertFalse( get_option( 'ziplogger_botprotect_key' ) );
		$this->assertCount( 0, $this->requests );
	}

	// ---------------------------------------------------------------------------------------------
	// Who may change it.

	public function test_without_the_capability_or_a_nonce_nothing_changes() {
		$this->working();
		$remove = $this->form( array( 'remove_key' => array( 'botprotect' => '1' ) ), array() );
		$this->assertInstanceOf( WPDieException::class, $this->save( $remove, 'another_action' ) );
		$this->assert_untouched();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertInstanceOf( WPDieException::class, $this->save( $remove ) );
		$this->assertInstanceOf( WPDieException::class, $this->submit_key( self::NEW_KEY ) );
		$this->assertCount( 0, $this->requests, 'No key is tried out for someone who may not save it.' );
		$this->assert_untouched();
	}

	// ---------------------------------------------------------------------------------------------
	// The lasting warning.

	public function test_a_missing_key_keeps_warning_on_every_tab_and_every_view() {
		$this->save( $this->form() );
		foreach ( array_merge( array_keys( Settings_Page::tabs() ), array( 'agents' ) ) as $tab ) {
			$html = $this->screen( $tab );
			$this->assertStringContainsString( 'data-ziplogger-protection="missing_key"', $html, $tab );
			$this->assertStringContainsString( 'switched on but NOT working', $html, $tab );
			$this->assertStringContainsString( 'No Bot Protection key is set.', $html, $tab );
			$this->assertStringContainsString( 'To fix it', $html, $tab );
			$this->assertSame( 0, preg_match( '/<div class="[^"]*is-dismissible[^"]*ziplogger-protection/', $html ) );
		}
	}

	public function test_removing_the_key_warns_instead_of_switching_protection_off_silently() {
		$this->working();
		$this->save( $this->form( array( 'remove_key' => array( 'botprotect' => '1' ) ) ) );
		$this->assertTrue( Settings::get()['agents']['protect'] );
		$this->assertFalse( $this->login_is_stopped() );
		$this->assertStringContainsString( 'data-ziplogger-protection="missing_key"', $this->screen( 'overview' ) );

		// The right key is all it takes.
		$this->requests  = array();
		$this->responses = array( self::response( 200, self::policy() ), self::response( 404, '' ) );
		$this->submit_key( self::NEW_KEY );
		$this->assertTrue( $this->login_is_stopped() );
		$this->assertStringNotContainsString( 'data-ziplogger-protection', $this->screen( 'overview' ) );
	}

	/** @dataProvider broken_states */
	public function test_protection_never_looks_enabled_when_it_is_not_working( callable $break, $state ) {
		$this->working();
		$break();
		Settings::reset_cache();
		Policy_Client::reset_cache();
		$this->assertSame( $state, Agents::protection_state() );
		$this->assertFalse( Status::snapshot()['protection_running'] );
		$this->assertSame( 'blocked', Modules::summary()['agents']['state'] );
		$html = $this->screen();
		$this->assertStringContainsString( 'data-ziplogger-protection="' . $state . '"', $html );
		$this->assertStringNotContainsString( 'Bot Protection is working', $html );
		$this->assertStringContainsString( 'Protection is not working:', $html, 'Also next to the checkbox.' );
		$this->assertStringContainsString( 'not in effect', $html );
		$this->assertStringContainsString( 'On, but not running', $this->screen( 'overview' ) );
	}

	public function broken_states() {
		return array(
			'missing'                => array(
				static function () {
					delete_option( 'ziplogger_botprotect_key' );
				},
				'missing_key',
			),
			'site key'               => array(
				static function () {
					update_option( 'ziplogger_botprotect_key', self::SITE_KEY );
				},
				'invalid_key',
			),
			'malformed'              => array(
				static function () {
					update_option( 'ziplogger_botprotect_key', 'bad key' );
				},
				'invalid_key',
			),
			'same as browser key'    => array(
				static function () {
					update_option( 'ziplogger_browser_key', self::OLD_KEY );
				},
				'invalid_key',
			),
			'refused'                => array(
				static function () {
					self::state( array( 'lastStatus' => 401 ) );
				},
				'refused_key',
			),
			'refused, state of 1.3.1' => array(
				static function () {
					self::state( array( 'lastError' => 'policy fetch answered 401' ) );
				},
				'refused_key',
			),
			'never confirmed'        => array(
				static function () {
					delete_option( Agents::OPTION_POLICY );
					self::state( array( 'lastSuccess' => 0 ) );
				},
				'unconfirmed',
			),
			'confirmed long ago'     => array(
				static function () {
					self::state( array( 'lastSuccess' => Clock::time() - 4000 ) );
				},
				'unconfirmed',
			),
			'off in ZipLogger'       => array(
				static function () {
					update_option( Agents::OPTION_POLICY, self::policy( 3, false ) );
				},
				'off_in_ziplogger',
			),
			'emergency switch'       => array(
				static function () {
					Settings::$constants['ZIPLOGGER_DISABLE_AGENT_PROTECTION'] = true;
				},
				'emergency_off',
			),
		);
	}

	public function test_a_wrong_key_in_wp_config_says_where_to_fix_it() {
		Settings::save( array( 'agents' => array( 'protect' => true ) ) );
		Settings::$constants['ZIPLOGGER_BOTPROTECT_KEY'] = self::SITE_KEY;
		$html = $this->screen();
		$this->assertStringContainsString( 'data-ziplogger-protection="invalid_key"', $html );
		$this->assertStringContainsString( 'correct ZIPLOGGER_BOTPROTECT_KEY', $html );
		$this->assertStringNotContainsString( self::SITE_KEY, $html );
	}

	public function test_an_old_answer_is_renewed_before_the_screen_shows_it() {
		$this->working();
		self::state(
			array(
				'lastSuccess' => Clock::time() - 4000,
				'lastAttempt' => Clock::time() - 4000,
			)
		);
		$this->responses = array( self::response( 304, '' ) );
		$this->assertStringContainsString( 'data-ziplogger-protection="enforce"', $this->screen() );
		$this->assertCount( 1, $this->requests );
		$this->screen();
		$this->assertCount( 1, $this->requests, 'Not again while it is fresh.' );
	}

	// ---------------------------------------------------------------------------------------------
	// Other saves.

	public function test_saving_other_sections_keeps_protection() {
		$this->working();
		$module = static function ( $name, array $values ) {
			return array( 'ziplogger' => array( $name => $values ) );
		};
		$forms  = array(
			'connection'  => array(
				'source' => 'shop',
				'key'    => array(
					'server'  => '',
					'browser' => self::BROWSER_KEY,
					'read'    => '',
				),
			),
			'logs'        => array( 'min_severity' => 'error' ),
			'privacy'     => $module( 'consent', array( 'browser' => 'none' ) ),
			'browser'     => $module( 'browser', array( 'error_sample_rate' => '50' ) ),
			'analytics'   => $module( 'analytics', array( 'sample_rate' => '50' ) ),
			'replay'      => $module( 'replay', array( 'sample_rate' => '5' ) ),
			'tracing'     => $module( 'tracing', array( 'sample_rate' => '5' ) ),
			'woocommerce' => $module( 'woocommerce', array( 'product_identifier' => 'id' ) ),
			'nonsense'    => array(),
		);
		$before = Settings::get()['agents'];
		foreach ( $forms as $section => $data ) {
			$this->save(
				array_merge(
					array(
						'section' => $section,
						'tab'     => $section,
					),
					$data
				)
			);
			$this->assertSame( $before, Settings::get()['agents'], $section );
			$this->assert_untouched( $section );
		}
		// Another field of the same form, with the key field left empty.
		$this->save(
			$this->form(
				array(),
				array(
					'protect'       => '1',
					'exclude_paths' => '/webhooks/**',
				)
			)
		);
		$this->assertSame( '/webhooks/**', Settings::get()['agents']['exclude_paths'] );
		$this->assert_untouched();
	}

	public function test_a_request_without_the_form_fields_switches_nothing_off() {
		$this->working();
		$data = array(
			'section' => 'agents',
			'tab'     => 'agents',
		);
		$this->save( $data );
		$this->assert_untouched();
		$this->save( array_merge( $data, array( 'key' => array( 'botprotect' => self::SITE_KEY ) ) ) );
		$this->assert_untouched();
	}

	public function test_a_module_that_is_on_stays_on_while_its_key_is_missing() {
		Settings::save(
			array(
				'browser' => array( 'enabled' => true ),
				'agents'  => array( 'enabled' => true ),
			)
		);
		$this->save(
			array(
				'section'   => 'browser',
				'tab'       => 'browser',
				'ziplogger' => array(
					'browser' => array(
						'enabled'           => '1',
						'error_sample_rate' => '50',
					),
				),
			)
		);
		$this->assertTrue( Settings::get()['browser']['enabled'] );
		$this->assertSame( 50, Settings::get()['browser']['error_sample_rate'] );
		$this->assertFalse( Modules::effective( 'browser' ) );
		$this->save( $this->form( array(), array( 'enabled' => '1' ) ) );
		$this->assertTrue( Settings::get()['agents']['enabled'] );
	}

	public function test_protection_can_be_switched_off_on_purpose() {
		$this->working();
		$this->save( $this->form( array(), array() ) );
		$this->assertFalse( Settings::get()['agents']['protect'] );
		$this->assertSame( self::OLD_KEY, Settings::key( 'botprotect' ), 'The key stays for next time.' );
		$this->assertSame( 'off', Agents::protection_state() );
		$this->assertFalse( $this->login_is_stopped() );
		$html = $this->screen();
		$this->assertStringContainsString( 'data-ziplogger-protection="off"', $html );
		$this->assertStringContainsString( 'switched off in these settings', $html );
		$this->assertStringNotContainsString( 'NOT working', $html );
		$this->assertStringNotContainsString( 'data-ziplogger-protection', $this->screen( 'overview' ), 'No nagging about a choice.' );
	}

	public function test_monitor_mode_is_working_and_blocks_nothing() {
		$this->working();
		$this->save(
			$this->form(
				array(),
				array(
					'protect' => '1',
					'mode'    => 'monitor',
				)
			)
		);
		$this->assertSame( 'monitor', Agents::protection_state() );
		$this->assertFalse( $this->login_is_stopped() );
		$this->assertStringContainsString( 'nothing is blocked', $this->screen() );
	}

	// ---------------------------------------------------------------------------------------------
	// Upgrades from 1.3.0 and 1.3.1.

	/** Exactly what 1.3.1 stored. */
	private function stored_by_131( $key, array $agents = array() ) {
		$settings = Settings::normalize(
			array(
				'enabled' => true,
				'source'  => 'shop',
				'agents'  => array_merge(
					array(
						'enabled'          => true,
						'protect'          => true,
						'mode'             => 'enforce',
						'human_threshold'  => 70,
						'exclude_paths'    => '/webhooks/**',
						'block_automation' => false,
					),
					$agents
				),
			)
		);
		update_option( Settings::OPTION, $settings );
		update_option( 'ziplogger_botprotect_key', $key, false );
		update_option( 'ziplogger_browser_key', self::BROWSER_KEY, false );
		Settings::reset_cache();
		return $settings;
	}

	public function test_a_working_131_site_upgrades_untouched() {
		$stored = $this->stored_by_131( self::OLD_KEY );
		update_option( Agents::OPTION_POLICY, self::policy( 3 ), false );
		Policy_Client::reset_cache();
		self::state( array( 'lastError' => '' ) );
		\ZipLogger\WordPress\Schema::maybe_upgrade();
		$this->assertSame( 'enforce', Agents::protection_state() );
		$this->assertTrue( $this->login_is_stopped() );
		$this->screen();
		$this->assertSame( $stored, get_option( Settings::OPTION ) );
		$this->assertSame( self::OLD_KEY, get_option( 'ziplogger_botprotect_key' ) );
	}

	public function test_an_unusual_key_that_131_accepted_keeps_working() {
		$this->stored_by_131( 'selfhosted-key-12345' );
		update_option( Agents::OPTION_POLICY, self::policy( 3 ), false );
		Policy_Client::reset_cache();
		self::state();
		$this->assertSame( 'selfhosted-key-12345', Agents::key() );
		$this->assertSame( 'enforce', Agents::protection_state() );
	}

	public function test_a_131_site_with_a_site_key_is_told_and_loses_nothing() {
		$stored = $this->stored_by_131( self::SITE_KEY );
		$html   = $this->screen( 'overview' );
		$this->assertStringContainsString( 'data-ziplogger-protection="invalid_key"', $html );
		$this->assertStringContainsString( 'public site key (zbs_...)', $html );
		$this->assertCount( 0, $this->requests, 'The site key is no longer sent as a credential.' );
		$this->assertSame( $stored, get_option( Settings::OPTION ) );
		$this->assertFalse( $this->login_is_stopped(), 'Fail open, as before.' );

		// Fixing the key brings the very same settings into force.
		$this->responses = array( self::response( 200, self::policy() ), self::response( 404, '' ) );
		$this->save(
			array(
				'section' => 'agents',
				'tab'     => 'agents',
				'key'     => array( 'botprotect' => self::NEW_KEY ),
			)
		);
		$this->assertSame( $stored['agents'], Settings::get()['agents'] );
		$this->assertTrue( $this->login_is_stopped() );
	}

	public function test_a_131_site_that_fails_closed_is_not_opened_by_the_update() {
		$this->stored_by_131( self::SITE_KEY, array( 'fail_mode' => 'closed' ) );
		$this->assertTrue( $this->login_is_stopped() );
		$this->assertStringContainsString( 'because you chose to fail closed', $this->screen() );
	}

	// ---------------------------------------------------------------------------------------------
	// Nothing leaks.

	public function test_no_key_appears_on_a_screen_or_in_the_report() {
		foreach ( array( self::OLD_KEY, self::SITE_KEY ) as $key ) {
			$this->stored_by_131( $key );
			foreach ( array_keys( Settings_Page::tabs() ) as $tab ) {
				$this->assertStringNotContainsString( $key, $this->screen( $tab ), $tab );
			}
			$report = wp_json_encode( Diagnostics::report() );
			$this->assertStringNotContainsString( $key, $report );
			$this->assertStringContainsString( 'protection_state', $report );
		}
	}
}
