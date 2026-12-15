<?php
/**
 * The Agent Detection tab: saving, the write-only key, "Test connection", and what the screens never show.
 */

use ZipLogger\WordPress\Admin\Settings_Page;
use ZipLogger\WordPress\Agents\Agents;
use ZipLogger\WordPress\Agents\Policy_Client;
use ZipLogger\WordPress\Settings;

class ZL_Agents_Admin_Redirect extends Exception {
	public $location;

	public function __construct( $location ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
	}
}

class Test_Agents_Admin extends ZL_TestCase {

	const BP_KEY      = 'zk_botprotect_secret_key_0123456789';
	const BROWSER_KEY = 'zk_browser_public_key_012345678901';

	/**
	 * @var Settings_Page
	 */
	private $page;

	public function set_up() {
		parent::set_up();
		delete_option( 'ziplogger_botprotect_key' );
		delete_option( 'ziplogger_browser_key' );
		delete_option( Agents::OPTION_POLICY );
		Policy_Client::reset_cache();
		$this->meta->set_json( Policy_Client::STATE, array() );
		$this->page = new Settings_Page();
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		wp_clear_scheduled_hook( Agents::HOOK_TICK );
		parent::tear_down();
	}

	public function catch_redirect( $location ) {
		throw new ZL_Agents_Admin_Redirect( $location );
	}

	private function login( $role = 'administrator' ) {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	private function submit( $method, array $data, $nonce_action = null ) {
		$_POST    = $data;
		$_REQUEST = $data;
		if ( null !== $nonce_action ) {
			$_POST['_wpnonce']    = wp_create_nonce( $nonce_action );
			$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		}
		try {
			return $this->catch_die(
				function () use ( $method ) {
					$this->page->$method();
				}
			);
		} catch ( ZL_Agents_Admin_Redirect $r ) {
			return $r;
		}
	}

	private function notice_text() {
		return implode( ' | ', array_column( (array) get_transient( 'ziplogger_notices_' . get_current_user_id() ), 1 ) );
	}

	private function render_tab( $tab ) {
		$_GET['tab'] = $tab;
		ob_start();
		$this->page->render();
		return ob_get_clean();
	}

	private function policy() {
		return array(
			'format'     => 1,
			'version'    => 9,
			'tenant'     => 'acme',
			'site'       => 'zbs_wp',
			'enabled'    => true,
			'verifyUrl'  => 'https://app.ziplogger.ai/verify?site=zbs_wp',
			'keys'       => array(),
			'rules'      => array(),
			'exclusions' => array(),
		);
	}

	public function test_the_tab_is_listed() {
		$this->assertArrayHasKey( 'agents', Settings_Page::tabs() );
	}

	public function test_others_cannot_save_the_section_or_the_key() {
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->login( $role );
			$r = $this->submit(
				'handle_save',
				array(
					'section'   => 'agents',
					'tab'       => 'agents',
					'ziplogger' => array( 'agents' => array( 'protect' => '1' ) ),
					'key'       => array( 'botprotect' => self::BP_KEY ),
				),
				'ziplogger_save'
			);
			$this->assertInstanceOf( WPDieException::class, $r );
		}
		$this->assertSame( '', Settings::key( 'botprotect' ) );
		$this->assertFalse( Settings::get()['agents']['protect'] );
	}

	public function test_without_keys_detection_is_refused_and_protection_is_never_reported_as_working() {
		$this->login();
		$r = $this->submit(
			'handle_save',
			array(
				'section'   => 'agents',
				'tab'       => 'agents',
				'ziplogger' => array(
					'agents' => array(
						'protect' => '1',
						'enabled' => '1',
					),
				),
			),
			'ziplogger_save'
		);
		$this->assertInstanceOf( ZL_Agents_Admin_Redirect::class, $r );
		$this->assertStringContainsString( 'tab=agents', $r->location );
		$s = Settings::get()['agents'];
		$this->assertTrue( $s['protect'], 'The request is remembered, so the warning lasts until it is resolved.' );
		$this->assertFalse( Agents::protection_active() );
		$this->assertSame( 'missing_key', Agents::protection_state() );
		$this->assertFalse( $s['enabled'], 'Detection needs the browser key.' );
		$this->assertStringContainsString( 'browser API key', $this->notice_text() );
	}

	public function test_saving_the_key_and_settings_fetches_the_policy_and_schedules_the_task() {
		$this->login();
		$this->responses = array( self::response( 200, $this->policy() ), self::response( 404, '' ) );
		$r               = $this->submit(
			'handle_save',
			array(
				'section'   => 'agents',
				'tab'       => 'agents',
				'key'       => array( 'botprotect' => self::BP_KEY ),
				'ziplogger' => array(
					'agents' => array(
						'protect'          => '1',
						'mode'             => 'enforce',
						'human_threshold'  => '90',
						'block_ai'         => '1',
						'fail_mode'        => 'closed',
						'exclude_paths'    => "/webhooks/**\nnot-a-path",
						'exempt_signed_in' => '1',
					),
				),
			),
			'ziplogger_save'
		);
		$this->assertInstanceOf( ZL_Agents_Admin_Redirect::class, $r );
		$s = Settings::get()['agents'];
		$this->assertTrue( $s['protect'] );
		$this->assertSame( 'enforce', $s['mode'] );
		$this->assertSame( 90, $s['human_threshold'] );
		$this->assertFalse( $s['block_automation'], 'An unchecked box means off.' );
		$this->assertSame( 'closed', $s['fail_mode'] );
		$this->assertSame( '/webhooks/**', $s['exclude_paths'] );
		$this->assertSame( self::BP_KEY, Settings::key( 'botprotect' ) );
		$this->assertSame( 9, Policy_Client::policy()['version'] );
		$this->assertGreaterThan( 0, Agents::next_tick() );
		$this->assertStringContainsString( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION', $this->notice_text() );
		$this->assertStringNotContainsString( self::BP_KEY, $this->notice_text() );

		// Removing the key forgets the policy and the schedule.
		$this->submit(
			'handle_save',
			array(
				'section'    => 'agents',
				'tab'        => 'agents',
				'remove_key' => array( 'botprotect' => '1' ),
				'ziplogger'  => array( 'agents' => array( 'protect' => '1' ) ),
			),
			'ziplogger_save'
		);
		$this->assertSame( '', Settings::key( 'botprotect' ) );
		$this->assertNull( Policy_Client::policy() );
		$this->assertTrue( Settings::get()['agents']['protect'], 'Removing the key is not switching protection off.' );
		$this->assertFalse( Agents::protection_active() );
		$this->assertSame( 'missing_key', Agents::protection_state() );
		$this->assertSame( 0, Agents::next_tick() );
	}

	public function test_test_connection_reports_success_and_refusal_without_showing_the_key() {
		Settings::save_key( 'botprotect', self::BP_KEY );
		$this->login();
		$this->responses = array( self::response( 200, $this->policy() ), self::response( 404, '' ) );
		$r               = $this->submit( 'handle_agents_test', array( 'tab' => 'diagnostics' ), 'ziplogger_agents_test' );
		$this->assertInstanceOf( ZL_Agents_Admin_Redirect::class, $r );
		$this->assertStringContainsString( 'tab=diagnostics', $r->location );
		$this->assertStringContainsString( 'Policy version 9', $this->notice_text() );
		$this->assertSame( self::BP_KEY, $this->requests[0]['args']['headers']['X-Api-Key'] );

		$this->requests  = array();
		$this->responses = array( self::response( 401, array( 'error' => 'Missing or invalid X-Api-Key' ) ) );
		Policy_Client::reset_cache();
		$this->submit( 'handle_agents_test', array( 'tab' => 'agents' ), 'ziplogger_agents_test' );
		$this->assertStringContainsString( 'refused the Bot Protection key', $this->notice_text() );
		$this->assertStringNotContainsString( self::BP_KEY, $this->notice_text() );
	}

	public function test_test_connection_without_a_key_says_so_and_sends_nothing() {
		$this->login();
		$this->submit( 'handle_agents_test', array( 'tab' => 'agents' ), 'ziplogger_agents_test' );
		$this->assertStringContainsString( 'Add a Bot Protection key', $this->notice_text() );
		$this->assertCount( 0, $this->requests );
	}

	public function test_the_key_is_never_printed_on_any_tab_or_in_the_diagnostics_report() {
		Settings::save_key( 'browser', self::BROWSER_KEY );
		Settings::save_key( 'botprotect', self::BP_KEY );
		Settings::save(
			array(
				'agents' => array(
					'enabled' => true,
					'protect' => true,
				),
			)
		);
		update_option( Agents::OPTION_POLICY, $this->policy(), false );
		Policy_Client::reset_cache();
		$this->login();
		foreach ( array_keys( Settings_Page::tabs() ) as $tab ) {
			$html = $this->render_tab( $tab );
			$this->assertStringNotContainsString( self::BP_KEY, $html, $tab );
			$this->assertStringNotContainsString( substr( self::BP_KEY, 3, 20 ), $html, $tab );
		}
		$html = $this->render_tab( 'agents' );
		$this->assertStringContainsString( 'zk_••••••••6789', $html, 'A masked hint is shown.' );
		$this->assertStringContainsString( 'name="key[botprotect]" value=""', $html, 'The field is write-only.' );
		$this->assertStringContainsString( 'ziplogger_agents_test', $html );
		$diag = $this->render_tab( 'diagnostics' );
		$this->assertStringContainsString( 'Agent Detection status', $diag );
		$this->assertStringContainsString( 'ziplogger_agents_test', $diag );
		$report = wp_json_encode( \ZipLogger\WordPress\Admin\Tabs\Diagnostics::report() );
		$this->assertStringNotContainsString( self::BP_KEY, $report );
		$this->assertStringNotContainsString( 'key_hint', $report, 'Not even the masked hint.' );

		ob_start();
		Settings::$constants = array();
		\ZipLogger\WordPress\Frontend::print_config();
		$page = ob_get_clean();
		$this->assertStringNotContainsString( self::BP_KEY, $page );
	}
}
