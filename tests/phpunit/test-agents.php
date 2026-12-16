<?php
/**
 * Agent Detection: settings, the policy client, the recorder, and enforcement on every protected surface.
 */

use ZipLogger\WordPress\Agents\Agents;
use ZipLogger\WordPress\Agents\Crawler_Verifier;
use ZipLogger\WordPress\Agents\Guard;
use ZipLogger\WordPress\Agents\Policy_Client;
use ZipLogger\WordPress\Agents\Recorder;
use ZipLogger\WordPress\Agents\Token;
use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Frontend;
use ZipLogger\WordPress\Meta_Store;
use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Settings_Schema;

class ZL_Agents_Redirect extends Exception {
	public $location;

	public function __construct( $location ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
	}
}

class Test_Agents extends ZL_TestCase {

	const BP_KEY      = 'zk_botprotect_secret_key_0123456789';
	const BROWSER_KEY = 'zk_browser_public_key_012345678901';
	const UA          = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/**
	 * @var mixed
	 */
	private static $private;

	/**
	 * @var array
	 */
	private static $jwk;

	/**
	 * @var array
	 */
	private $sent = array();

	/**
	 * @var array
	 */
	private $server = array();

	public function set_up() {
		parent::set_up();
		if ( ! Token::crypto_available() ) {
			$this->markTestSkipped( 'OpenSSL is not available.' );
		}
		self::keypair();
		$this->server = $_SERVER;
		Guard::reset();
		Policy_Client::reset_cache();
		delete_option( Agents::OPTION_POLICY );
		delete_option( 'ziplogger_botprotect_key' );
		delete_option( 'ziplogger_browser_key' );
		( new Recorder() )->reset();
		$this->meta->set_json( Policy_Client::STATE, array() );
		set_transient( Agents::LOCK, 1, 60 ); // No lazy refresh on shutdown unless a test asks for one.
		$this->sent      = array();
		Guard::$sender   = function ( $response ) {
			$this->sent[] = $response;
		};
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/';
		$_SERVER['HTTP_USER_AGENT'] = self::UA;
		$_SERVER['REMOTE_ADDR']    = '198.51.100.7';
		unset( $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_ZIPLOGGER_VERIFICATION'], $_SERVER['HTTP_X_ZIPLOGGER_SESSION'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_FETCH_MODE'] );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$_COOKIE  = array();
		$GLOBALS['pagenow'] = 'index.php';
		Crawler_Verifier::$resolver = null;
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		Guard::$sender              = null;
		Guard::reset();
		Crawler_Verifier::$resolver = null;
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'ziplogger_agents_protect_request' );
		remove_all_filters( 'wp_redirect' );
		delete_transient( Agents::LOCK );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$_COOKIE  = array();
		$GLOBALS['pagenow'] = 'index.php';
		if ( $this->server ) {
			$_SERVER = $this->server;
		}
		parent::tear_down();
	}

	// ---------------------------------------------------------------------------------------------
	// Helpers.

	private static function keypair() {
		if ( null !== self::$private ) {
			return;
		}
		self::$private = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		$d         = openssl_pkey_get_details( self::$private );
		self::$jwk = array(
			'kid' => 'wp-test-1',
			'x'   => Token::b64url( str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) ),
			'y'   => Token::b64url( str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT ) ),
		);
	}

	/** A token signed with the test key. */
	private static function mint( array $claims = array(), $ua = self::UA ) {
		$now    = Clock::time();
		$claims = array_merge(
			array(
				'v'    => 1,
				'iss'  => 'ziplogger',
				'tid'  => 'acme',
				'site' => 'zbs_wp',
				'sid'  => 'sess_1',
				'cls'  => 'human',
				'hs'   => 0.97,
				'uah'  => Token::hash_user_agent( $ua ),
				'iat'  => $now - 10,
				'exp'  => $now + 600,
				'jti'  => 'jti-' . wp_generate_password( 8, false ),
			),
			$claims
		);
		$input  = Token::b64url( wp_json_encode( array( 'alg' => 'ES256', 'typ' => 'zlbv', 'kid' => 'wp-test-1' ) ) ) . '.' . Token::b64url( wp_json_encode( $claims ) );
		openssl_sign( $input, $der, self::$private, OPENSSL_ALGO_SHA256 );
		// DER SEQUENCE { INTEGER r, INTEGER s } to raw r||s.
		$pos = 2;
		$raw = '';
		for ( $i = 0; $i < 2; $i++ ) {
			$len  = ord( $der[ $pos + 1 ] );
			$int  = ltrim( substr( $der, $pos + 2, $len ), "\0" );
			$raw .= str_pad( $int, 32, "\0", STR_PAD_LEFT );
			$pos += 2 + $len;
		}
		return $input . '.' . Token::b64url( $raw );
	}

	private static function policy( array $overrides = array() ) {
		return array_merge(
			array(
				'format'                  => 1,
				'version'                 => 3,
				'generatedAt'             => '2026-09-21T13:00:00+00:00',
				'tenant'                  => 'acme',
				'site'                    => 'zbs_wp',
				'enabled'                 => true,
				'verifyUrl'               => 'https://app.ziplogger.ai/verify?site=zbs_wp',
				'cookieName'              => '__zl_bv',
				'headerName'              => 'X-ZipLogger-Verification',
				'tokenParam'              => '__zlbv',
				'keys'                    => array( self::$jwk ),
				'revokedBefore'           => null,
				'revokedTokenIds'         => array(),
				'exclusions'              => array( '/assets/**' ),
				'trustedAutomation'       => array(),
				'rules'                   => array(),
				'blockPageHtml'           => '<p>Blocked. <a href="{{verifyUrl}}">Verify</a></p>',
				'refreshSeconds'          => 30,
				'reportSeconds'           => 60,
				'unavailableAfterSeconds' => 180,
			),
			$overrides
		);
	}

	/** Store a policy that ZipLogger confirmed $age seconds ago. */
	private function install_policy( array $overrides = array(), $age = 5 ) {
		update_option( Agents::OPTION_POLICY, self::policy( $overrides ), false );
		Policy_Client::reset_cache();
		$this->meta->set_json(
			Policy_Client::STATE,
			array(
				'lastSuccess' => Clock::time() - $age,
				'lastAttempt' => Clock::time() - $age,
			)
		);
	}

	private function protect( array $agents = array() ) {
		Settings::save_key( 'botprotect', self::BP_KEY );
		Settings::save(
			array(
				'agents' => array_merge(
					array(
						'protect' => true,
						'mode'    => 'enforce',
					),
					$agents
				),
			)
		);
		Settings::reset_cache();
	}

	/** A POST to a WordPress script. */
	private function post_to( $script, $uri, array $fields = array() ) {
		$GLOBALS['pagenow']        = $script;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = $uri;
		$_SERVER['HTTP_ACCEPT']    = 'text/html,application/xhtml+xml';
		$_POST                     = $fields;
		$_REQUEST                  = $fields;
	}

	private function decide() {
		Guard::reset();
		$ctx = Guard::context();
		$this->assertNotNull( $ctx );
		return Guard::handle( $ctx );
	}

	private function last() {
		return Guard::$last;
	}

	// ---------------------------------------------------------------------------------------------
	// Settings.

	public function test_a_120_settings_array_upgrades_with_everything_off() {
		$stored = array(
			'enabled'     => true,
			'source'      => 'shop',
			'browser'     => array( 'enabled' => true ),
			'replay'      => array( 'enabled' => true, 'sample_rate' => 7 ),
			'tracing'     => array( 'enabled' => true, 'slow_queries' => true ),
			'woocommerce' => array( 'enabled' => false ),
			'consent'     => array( 'browser' => 'none' ),
		);
		$s      = Settings::normalize( $stored );
		$this->assertSame( Settings_Schema::defaults()['agents'], $s['agents'] );
		$this->assertFalse( $s['agents']['enabled'] );
		$this->assertFalse( $s['agents']['protect'] );
		$this->assertSame( 'monitor', $s['agents']['mode'] );
		$this->assertSame( 85, $s['agents']['human_threshold'] );
		$this->assertTrue( $s['agents']['block_ai'] );
		$this->assertTrue( $s['agents']['block_automation'] );
		$this->assertTrue( $s['agents']['exempt_signed_in'] );
		$this->assertSame( 'open', $s['agents']['fail_mode'] );
		$this->assertSame( '', $s['agents']['exclude_paths'] );
		$this->assertSame( 7, $s['replay']['sample_rate'], 'Existing settings are kept.' );
		$this->assertArrayNotHasKey( 'observation_seconds', $s['agents'], 'The observation window is set in ZipLogger, not here.' );
	}

	public function test_stored_agent_values_are_coerced() {
		$s = Settings::normalize(
			array(
				'agents' => array(
					'mode'            => 'block-everything',
					'fail_mode'       => array( 'x' ),
					'human_threshold' => 7,
					'exclude_paths'   => "/ok/*\nnot a path\n/x?y",
					'protect'         => '1',
				),
			)
		);
		$this->assertSame( 'monitor', $s['agents']['mode'] );
		$this->assertSame( 'open', $s['agents']['fail_mode'] );
		$this->assertSame( 50, $s['agents']['human_threshold'] );
		$this->assertSame( '/ok/*', $s['agents']['exclude_paths'] );
		$this->assertTrue( $s['agents']['protect'] );
	}

	public function test_the_local_rule_follows_the_settings_and_loses_to_ziplogger_rules() {
		$rule = Agents::local_rule(
			array_merge(
				Settings_Schema::defaults()['agents'],
				array(
					'mode'            => 'enforce',
					'human_threshold' => 90,
					'fail_mode'       => 'closed',
				)
			),
			4
		);
		$this->assertSame( 'wp_local', $rule['id'] );
		$this->assertSame( 10000, $rule['priority'] );
		$this->assertSame( 4, $rule['order'] );
		$this->assertSame( 'enforce', $rule['mode'] );
		$this->assertSame( 0.9, $rule['humanThreshold'] );
		$this->assertSame( 'closed', $rule['failMode'] );
		$this->assertSame( 'challenge', $rule['unknownPolicy'] );
		$this->assertSame( array( 'search_engine', 'link_preview', 'monitoring' ), $rule['allowCategories'] );
	}

	// ---------------------------------------------------------------------------------------------
	// Enforcement: protected surfaces.

	public function test_login_submission_in_monitor_mode_is_recorded_not_challenged() {
		$this->protect( array( 'mode' => 'monitor' ) );
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php', array( 'log' => 'a', 'pwd' => 'b' ) );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'would_challenge', $this->last()['outcome'] );
		$this->assertSame( 'unverified', $this->last()['reason'] );
		$this->assertSame( 'wp_local', $this->last()['rule']['id'] );
	}

	public function test_login_submission_in_enforce_mode_goes_to_the_verification_page_and_back_to_the_form() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php', array( 'log' => 'a' ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/wp-login.php?redirect_to=x' );
		$r                       = $this->decide();
		$this->assertSame( 303, $r['status'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
		$this->assertStringStartsWith( 'https://app.ziplogger.ai/verify?site=zbs_wp&return=', $r['headers']['Location'] );
		$this->assertStringContainsString( rawurlencode( home_url( '/wp-login.php?redirect_to=x' ) ), $r['headers']['Location'] );
		$this->assertSame( 'challenged', $this->last()['outcome'] );
	}

	public function test_a_foreign_referer_is_never_the_return_address() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_SERVER['HTTP_REFERER'] = 'https://evil.example/phish';
		$r                       = $this->decide();
		$this->assertStringNotContainsString( 'evil.example', $r['headers']['Location'] );
		$this->assertStringContainsString( rawurlencode( home_url( '/' ) ), $r['headers']['Location'] );
	}

	public function test_a_verified_person_passes_with_the_cookie() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_COOKIE['__zl_bv'] = self::mint();
		$this->assertNull( $this->decide() );
		$this->assertSame( 'verified_human', $this->last()['reason'] );
	}

	public function test_a_signed_bot_overrides_a_human_cookie_and_header_on_pages_and_checkout() {
		$this->protect();
		$this->install_policy();
		$_COOKIE['__zl_bv']                      = self::mint();
		$_SERVER['HTTP_X_ZIPLOGGER_VERIFICATION'] = 'Bearer ' . self::mint();
		$_SERVER['HTTP_X_ZIPLOGGER_SESSION']      = 'sess_1';
		$bot = self::mint( array( 'cls' => 'bot', 'cat' => 'automated_browser', 'hs' => 0.05, 'sid' => 'sess_2' ) );
		$_COOKIE['__zl_bv_bot'] = $bot;
		$this->post_to( 'index.php', '/wp-json/wc/store/v1/checkout' );
		$this->assertSame( 403, $this->decide()['status'] );
		foreach ( array( 'HEAD', 'GET' ) as $method ) {
			$_SERVER['REQUEST_URI']    = '/shop/';
			$_SERVER['REQUEST_METHOD'] = $method;
			$response = $this->decide();
			$this->assertSame( 403, $response['status'] );
			$this->assertSame( 'bot', $response['headers']['X-ZipLogger-Blocked'] );
			if ( 'GET' === $method ) {
				$this->assertStringContainsString( '<p>Blocked. <a href="https://app.ziplogger.ai/verify?', $response['body'] );
				$this->assertStringNotContainsString( '{{verifyUrl}}', $response['body'] );
				$this->assertSame( 'no-store', $response['headers']['Cache-Control'] );
			}
			$this->assertStringContainsString( '__zl_bv=' . $bot . '; Path=/; Max-Age=600; HttpOnly', $response['headers']['Set-Cookie'] );
		}
		$this->protect( array( 'mode' => 'monitor' ) );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'would_block', $this->last()['outcome'] );
	}

	public function test_only_valid_browser_bound_bot_evidence_can_displace_a_person() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_COOKIE['__zl_bv'] = self::mint();
		$bot = array( 'cls' => 'bot', 'cat' => 'automated_browser', 'hs' => 0.05 );
		foreach ( array( 'invalid', self::mint(), self::mint( $bot, 'other' ), self::mint( $bot + array( 'exp' => Clock::time() - 90 ) ) ) as $candidate ) {
			$_COOKIE['__zl_bv_bot'] = $candidate;
			$this->assertNull( $this->decide() );
			$this->assertSame( 'verified_human', $this->last()['reason'] );
		}
	}

	public function test_a_person_below_the_threshold_is_challenged() {
		$this->protect( array( 'human_threshold' => 99 ) );
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_COOKIE['__zl_bv'] = self::mint( array( 'hs' => 0.9 ) );
		$this->assertSame( 303, $this->decide()['status'] );
		$this->assertSame( 'below_threshold', $this->last()['reason'] );
	}

	public function test_comment_submission_is_protected() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-comments-post.php', '/wp-comments-post.php', array( 'comment' => 'hi' ) );
		$this->assertSame( 303, $this->decide()['status'] );
	}

	public function test_plain_page_views_are_never_covered_by_the_local_rule() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_URI'] = '/shop/';
		$_SERVER['HTTP_ACCEPT'] = 'text/html';
		$this->assertNull( $this->decide() );
		$this->assertNull( $this->last(), 'No rule applied, nothing recorded.' );
	}

	public function test_admin_ajax_for_visitors_answers_401_json_with_the_verification_link() {
		$this->protect();
		$this->install_policy();
		add_filter( 'wp_doing_ajax', '__return_true' );
		$GLOBALS['pagenow']        = 'admin-ajax.php';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-admin/admin-ajax.php';
		$_REQUEST                  = array( 'action' => 'some_public_action' );
		$r                         = $this->decide();
		$this->assertSame( 401, $r['status'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
		$this->assertSame( 'ZipLogger-Verification', $r['headers']['WWW-Authenticate'] );
		$this->assertSame( 'bot_verification_required', $r['json']['error'] );
		$this->assertStringStartsWith( 'https://app.ziplogger.ai/verify', $r['json']['verifyUrl'] );
	}

	public function test_the_plugins_own_visitor_context_action_is_not_challenged() {
		$this->protect();
		$this->install_policy();
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php?action=ziplogger_context';
		$_REQUEST               = array( 'action' => 'ziplogger_context' );
		$this->assertNull( $this->decide() );
	}

	public function test_woocommerce_ajax_checkout_gets_an_answer_its_script_shows() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/?wc-ajax=checkout';
		$_GET                      = array( 'wc-ajax' => 'checkout' );
		$r                         = $this->decide();
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( 'failure', $r['json']['result'] );
		$this->assertStringContainsString( 'woocommerce-error', $r['json']['messages'] );
		$this->assertStringContainsString( 'https://app.ziplogger.ai/verify', $r['json']['messages'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
	}

	public function test_a_blocked_woocommerce_checkout_offers_the_verification_link() {
		$r = Guard::respond(
			array( 'action' => 'block', 'reason' => 'bot', 'rule' => null ),
			array( 'kind' => 'wc_ajax', 'wantsHtml' => false, 'method' => 'POST', 'uri' => '/?wc-ajax=checkout' ),
			array( 'verifyUrl' => 'https://app.ziplogger.ai/verify?site=zbs_0123456789abcdef01234567' )
		);
		$this->assertSame( 'failure', $r['json']['result'] );
		$this->assertStringContainsString( 'looks automated', $r['json']['messages'] );
		$this->assertStringContainsString( 'https://app.ziplogger.ai/verify', $r['json']['messages'] );
	}

	public function test_add_to_cart_links_are_protected_and_return_to_the_same_url() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_URI'] = '/shop/?add-to-cart=12';
		$_SERVER['HTTP_ACCEPT'] = 'text/html';
		$_GET                   = array( 'add-to-cart' => '12' );
		$_REQUEST               = $_GET;
		$r                      = $this->decide();
		$this->assertSame( 302, $r['status'] );
		$this->assertStringContainsString( 'return=' . rawurlencode( 'http://example.org/shop/?add-to-cart=12' ), $r['headers']['Location'] );
	}

	public function test_woocommerce_account_forms_are_protected() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'index.php', '/my-account/', array( 'woocommerce-login-nonce' => 'x', 'username' => 'u' ) );
		$this->assertSame( 303, $this->decide()['status'] );
	}

	public function test_rest_writes_are_challenged_after_rest_authentication_and_reads_are_not() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/wc/store/v1/checkout';
		Guard::reset();
		$result = Guard::on_rest( null, rest_get_server(), new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 401, $result->get_status() );
		$this->assertSame( 'no-store', $result->get_headers()['Cache-Control'] );
		$this->assertSame( 'bot_verification_required', $result->get_data()['code'] );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		Guard::reset();
		$this->assertNull( Guard::on_rest( null, rest_get_server(), new WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
	}

	public function test_a_rest_route_parameter_does_not_hide_a_form() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php?rest_route=/', array( 'log' => 'u' ) );
		$_GET = array( 'rest_route' => '/' );
		Guard::on_init();
		$this->assertSame( 303, $this->sent[0]['status'], 'sign-in' );

		$this->sent = array();
		Guard::reset();
		$GLOBALS['pagenow']        = 'index.php';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/wp-json?add-to-cart=12';
		$_GET                      = array( 'add-to-cart' => '12' );
		$_POST                     = array();
		$_REQUEST                  = $_GET;
		Guard::on_init();
		$this->assertSame( 302, $this->sent[0]['status'], 'add to cart' );
	}

	public function test_a_rest_request_that_did_not_look_like_one_at_init_is_decided_as_rest() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/%77p-json/wp/v2/comments';
		Guard::on_init();
		$this->assertSame( array(), $this->sent, 'nothing to protect on the page itself' );
		$wp             = new WP();
		$wp->query_vars = array( 'rest_route' => '/wp/v2/comments' );
		Guard::on_parse_request( $wp );
		$result = Guard::on_rest( null, rest_get_server(), new WP_REST_Request( 'POST', '/wp/v2/comments' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 401, $result->get_status() );
		$this->assertNull( Guard::on_rest( null, rest_get_server(), new WP_REST_Request( 'POST', '/wp/v2/comments' ) ), 'a nested dispatch is not decided again' );
	}

	public function test_another_spelling_of_a_path_does_not_get_around_a_rule() {
		$this->protect( array( 'exclude_paths' => "/hooks/**\n/**.js" ) );
		$this->install_policy( array( 'rules' => array( $this->path_rule( '/checkout/**' ) ) ) );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		foreach ( array( '/checkout/pay', '/checkout%2Fpay', '/hooks/..%2Fcheckout/pay', '/hooks/../checkout/pay', '/checkout;x=1/pay', '/index.php/checkout/pay', 'http://example.org/checkout/pay', '/hooks/' . str_repeat( 'a', 2100 ) ) as $uri ) {
			$_SERVER['REQUEST_URI'] = $uri;
			$r                      = $this->decide();
			$this->assertNotNull( $r, $uri );
			$this->assertSame( 401, $r['status'], $uri );
		}
		$_SERVER['REQUEST_URI'] = '/hooks/stripe';
		$this->assertNull( $this->decide(), 'an excluded path stays excluded' );
		$_SERVER['REQUEST_URI'] = '/checkout/app.js';
		$this->assertNull( $this->decide(), 'a script file is excluded' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertSame( 401, $this->decide()['status'], 'a POST is not a file download' );
	}

	public function test_a_method_override_is_judged_as_the_method_it_asks_for() {
		$this->protect();
		$this->install_policy( array( 'rules' => array( $this->path_rule( '/orders/**', array( 'DELETE' ) ) ) ) );
		$_SERVER['HTTP_ACCEPT']    = 'application/json';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/orders/1';
		$this->assertNull( $this->decide() );
		$_POST = array( '_method' => 'delete' );
		$this->assertSame( 401, $this->decide()['status'] );
		$_POST                                     = array();
		$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';
		$this->assertSame( 401, $this->decide()['status'] );
		unset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
	}

	private function path_rule( $pattern, array $methods = array() ) {
		return array(
			'id'              => 'zbr_path',
			'scope'           => 'page',
			'patterns'        => array( $pattern ),
			'exclusions'      => array(),
			'methods'         => $methods,
			'mode'            => 'enforce',
			'humanThreshold'  => 0.85,
			'botThreshold'    => 0.85,
			'unknownPolicy'   => 'challenge',
			'failMode'        => 'open',
			'allowCategories' => array(),
			'priority'        => 1,
			'order'           => 0,
		);
	}

	public function test_rest_requests_are_left_to_rest_pre_dispatch_at_init() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/comments';
		Guard::on_init();
		$this->assertSame( array(), $this->sent );
	}

	// ---------------------------------------------------------------------------------------------
	// Exemptions and categories.

	public function test_signed_in_users_are_exempt_by_default_and_administrators_always() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-comments-post.php', '/wp-comments-post.php' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $this->decide() );

		$this->protect( array( 'exempt_signed_in' => false ) );
		$this->assertSame( 303, $this->decide()['status'], 'Without the exemption a subscriber is checked.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNull( $this->decide(), 'An administrator is never locked out.' );
	}

	public function test_category_toggles_decide_what_a_verified_bot_may_do() {
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$bot = array(
			'cls' => 'bot',
			'hs'  => 0.02,
		);

		$this->protect();
		$_COOKIE['__zl_bv'] = self::mint( array_merge( $bot, array( 'cat' => 'ai_crawler' ) ) );
		$r                  = $this->decide();
		$this->assertSame( 403, $r['status'], 'Block AI agents is on by default.' );
		$this->assertSame( "default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; form-action 'none'; frame-ancestors 'none'; base-uri 'none'", $r['headers']['Content-Security-Policy'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
		$this->assertSame( 'nosniff', $r['headers']['X-Content-Type-Options'] );
		$this->assertStringContainsString( 'href="https://app.ziplogger.ai/verify?site=zbs_wp&amp;return=', $r['body'], 'The verify URL is HTML-escaped into the block page.' );

		$this->protect( array( 'block_ai' => false ) );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'category_allowed', $this->last()['reason'] );

		$this->protect( array( 'block_automation' => false ) );
		$_COOKIE['__zl_bv'] = self::mint( array_merge( $bot, array( 'cat' => 'scraper' ) ) );
		$this->assertNull( $this->decide() );

		$this->protect();
		$_COOKIE['__zl_bv'] = self::mint( $bot ); // No category: unknown automation.
		$this->assertSame( 403, $this->decide()['status'] );

		$_COOKIE['__zl_bv'] = self::mint( array_merge( $bot, array( 'cat' => 'search_engine' ) ) );
		$this->assertNull( $this->decide(), 'Search engines are never blocked by the toggles.' );
	}

	public function test_a_client_sent_classification_is_never_trusted() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php', array( 'actorType' => 'human' ) );
		$_SERVER['HTTP_X_ZIPLOGGER_ACTOR'] = 'human';
		$_COOKIE['zl_actor']               = 'human';
		$this->assertSame( 303, $this->decide()['status'] );
		unset( $_SERVER['HTTP_X_ZIPLOGGER_ACTOR'] );
	}

	public function test_a_header_token_without_a_session_does_not_count() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_SERVER['HTTP_X_ZIPLOGGER_VERIFICATION'] = 'Bearer ' . self::mint();
		$this->assertSame( 303, $this->decide()['status'] );
		$this->assertSame( 'wrong_session', $this->last()['tokenStatus'] );

		$_SERVER['HTTP_X_ZIPLOGGER_SESSION'] = 'sess_1';
		$this->assertNull( $this->decide() );
		$this->assertSame( 'verified_human', $this->last()['reason'] );
	}

	public function test_a_token_for_another_browser_does_not_count() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$_COOKIE['__zl_bv'] = self::mint( array(), 'curl/8.0' );
		$this->assertSame( 303, $this->decide()['status'] );
		$this->assertSame( 'wrong_browser', $this->last()['tokenStatus'] );
	}

	public function test_exclusions_from_the_plugin_and_the_policy_always_apply() {
		$this->protect( array( 'exclude_paths' => '/wp-login.php' ) );
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
		$this->assertNull( $this->last() );

		$this->protect();
		$this->install_policy( array( 'exclusions' => array( '/wp-comments-post.php' ) ) );
		$this->post_to( 'wp-comments-post.php', '/wp-comments-post.php' );
		$lookups                    = 0;
		Crawler_Verifier::$resolver = array(
			'reverse' => function () use ( &$lookups ) {
				++$lookups;
				return 'crawl-66-249-66-1.googlebot.com';
			},
			'forward' => function () {
				return array( '66.249.66.1' );
			},
		);
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
		$this->assertNull( $this->decide() );
		$this->assertSame( 0, $lookups, 'An excluded path never causes a DNS lookup.' );
	}

	public function test_a_googlebot_claim_is_checked_by_dns_before_it_is_believed() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-comments-post.php', '/wp-comments-post.php' );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
		$_SERVER['REMOTE_ADDR']     = '66.249.66.1';
		Crawler_Verifier::$resolver = array(
			'reverse' => function () {
				return 'crawl-66-249-66-1.googlebot.com';
			},
			'forward' => function () {
				return array( '66.249.66.1' );
			},
		);
		$this->assertNull( $this->decide() );
		$this->assertSame( 'verified_crawler', $this->last()['reason'] );

		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		Crawler_Verifier::$resolver = array(
			'reverse' => function () {
				return 'vm-1.bc.googleusercontent.com';
			},
			'forward' => function () {
				return array( '203.0.113.9' );
			},
		);
		$this->assertSame( 303, $this->decide()['status'], 'A cloud VM calling itself Googlebot is not Googlebot.' );
	}

	public function test_a_sampled_path_never_ends_inside_a_character() {
		$this->protect();
		$this->install_policy( array( 'rules' => array( $this->path_rule( '/**' ) ) ) );
		foreach ( array( 0, 1, 2 ) as $pad ) {
			$_SERVER['REQUEST_URI'] = '/' . str_repeat( 'a', $pad ) . str_repeat( '%E2%82%AC', 120 );
			$this->decide();
		}
		$samples = get_option( Agents::OPTION_SAMPLES, array() );
		$this->assertCount( 3, $samples );
		foreach ( $samples as $s ) {
			$this->assertLessThanOrEqual( 256, strlen( $s['path'] ) );
			$this->assertSame( "\xE2\x82\xAC", substr( $s['path'], -3 ) );
		}
	}

	public function test_a_dns_failure_is_remembered_for_a_minute_only() {
		$host                       = '66.249.66.1'; // gethostbyaddr() answers the address itself on failure.
		Crawler_Verifier::$resolver = array(
			'reverse' => function () use ( &$host ) {
				return $host;
			},
			'forward' => function () {
				return array( '9.9.9.9' );
			},
		);
		$this->assertNull( Crawler_Verifier::verify( 'Googlebot/2.1', '66.249.66.1' ) );
		$host = 'vm-1.example.com';
		$this->assertNull( Crawler_Verifier::verify( 'Googlebot/2.1', '66.249.66.2' ) );
		$ttl = function ( $ip ) {
			return (int) get_option( '_transient_timeout_ziplogger_bpc_' . md5( 'Googlebot|' . bin2hex( inet_pton( $ip ) ) ) ) - time();
		};
		$this->assertEqualsWithDelta( MINUTE_IN_SECONDS, $ttl( '66.249.66.1' ), 5 );
		$this->assertEqualsWithDelta( 30 * MINUTE_IN_SECONDS, $ttl( '66.249.66.2' ), 5 );
	}

	// ---------------------------------------------------------------------------------------------
	// ZipLogger rules, fail modes and safety.

	public function test_ziplogger_rules_win_over_the_local_rule_and_monitor_mode_caps_them() {
		$this->protect();
		$rule = array(
			'id'            => 'r_login',
			'scope'         => 'page',
			'patterns'      => array( '/wp-login.php' ),
			'mode'          => 'enforce',
			'unknownPolicy' => 'allow',
			'priority'      => 100,
			'order'         => 0,
		);
		$this->install_policy( array( 'rules' => array( $rule ) ) );
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'r_login', $this->last()['rule']['id'] );

		$rule['unknownPolicy'] = 'block';
		$rule['patterns']      = array( '/private/**' );
		$this->install_policy( array( 'rules' => array( $rule ) ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/private/report';
		$this->assertSame( 403, $this->decide()['status'], 'A path rule from ZipLogger covers plain page views.' );

		$this->protect( array( 'mode' => 'monitor' ) );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'would_block', $this->last()['outcome'] );
	}

	public function test_protection_switched_off_in_ziplogger_checks_nothing() {
		$this->protect();
		$this->install_policy( array( 'enabled' => false ) );
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
	}

	public function test_fail_open_and_fail_closed_when_ziplogger_was_not_reached_recently() {
		$this->protect();
		$this->install_policy( array(), 600 ); // Older than unavailableAfterSeconds.
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'fail_open', $this->last()['reason'] );

		$this->protect( array( 'fail_mode' => 'closed' ) );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$r                      = $this->decide();
		$this->assertSame( 503, $r['status'] );
		$this->assertSame( '30', $r['headers']['Retry-After'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
		$this->assertSame( 'verification_unavailable', $r['json']['error'] );

		$_SERVER['HTTP_ACCEPT'] = 'text/html';
		$r                      = $this->decide();
		$this->assertSame( 503, $r['status'] );
		$this->assertStringContainsString( 'text/html', $r['headers']['Content-Type'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
	}

	public function test_without_any_policy_the_fail_mode_decides() {
		$this->protect();
		$this->meta->set_json( Policy_Client::STATE, array( 'lastAttempt' => Clock::time() ) );
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
		$this->assertSame( 'fail_open', $this->last()['reason'] );

		$this->protect( array( 'fail_mode' => 'closed' ) );
		$this->assertSame( 503, $this->decide()['status'] );
	}

	public function test_missing_openssl_counts_as_verification_unavailable() {
		$this->protect( array( 'fail_mode' => 'closed' ) );
		$this->install_policy();
		$this->assertTrue( ( new Policy_Client() )->verification_available() );
		// The availability rule itself: without the extension there is no verification (Status says so too).
		$this->assertSame( Token::crypto_available(), \ZipLogger\WordPress\Agents\Status::snapshot()['openssl'] );
	}

	public function test_the_emergency_constant_switches_every_check_off() {
		$this->protect();
		$this->install_policy();
		Settings::$constants['ZIPLOGGER_DISABLE_AGENT_PROTECTION'] = true;
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		$this->assertNull( $this->decide() );
	}

	public function test_a_bug_lets_the_request_through_and_is_recorded() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php' );
		add_filter(
			'ziplogger_agents_protect_request',
			function () {
				throw new RuntimeException( 'boom' );
			}
		);
		Guard::reset();
		Guard::on_init();
		$this->assertSame( array(), $this->sent );
		$errors = ( new Recorder() )->recent_errors();
		$this->assertStringContainsString( 'evaluation failed: RuntimeException', end( $errors )['message'] );
	}

	// ---------------------------------------------------------------------------------------------
	// Returning from the verification page.

	public function test_a_returned_human_token_becomes_an_httponly_cookie_and_the_url_is_cleaned() {
		$this->protect();
		$this->install_policy();
		$token                  = self::mint();
		$_SERVER['REQUEST_URI'] = '/checkout/?a=1&__ZLBV=' . rawurlencode( $token ) . '&zl_blocked=previous&b=2';
		$r                      = $this->decide();
		$this->assertSame( 302, $r['status'] );
		$this->assertSame( 'http://example.org/checkout/?a=1&b=2', $r['headers']['Location'] );
		$this->assertSame( 'no-store', $r['headers']['Cache-Control'] );
		$cookies = $r['headers']['Set-Cookie'];
		$this->assertSame( '__zl_bv=' . $token . '; Path=/; Max-Age=600; HttpOnly; SameSite=Lax', $cookies[0] );
		$this->assertSame( '__zl_bv_bot=; Path=/; Max-Age=0; SameSite=Lax', $cookies[1] );
		$this->assertMatchesRegularExpression( '/^__zl_bv_recovery=[A-Za-z0-9]{24}; Path=\//', $cookies[2] );

		$this->post_to( 'index.php', '/wp-json/wc/store/v1/checkout' );
		$_COOKIE['__zl_bv'] = $token;
		$this->assertNull( $this->decide() );
		$this->assertSame( 'verified_human', $this->last()['reason'] );
		$_COOKIE['__zl_bv_bot'] = self::mint( array( 'cls' => 'bot', 'cat' => 'automated_browser', 'hs' => 0.05, 'sid' => 'fresh' ) );
		$this->assertSame( 403, $this->decide()['status'] );
	}

	public function test_a_returned_bot_or_invalid_token_sets_no_cookie() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_URI'] = '/?__zlbv=' . rawurlencode( self::mint( array( 'cls' => 'bot', 'hs' => 0.01 ) ) );
		$r                      = $this->decide();
		$this->assertSame( 302, $r['status'] );
		$this->assertArrayNotHasKey( 'Set-Cookie', $r['headers'] );

		$_SERVER['REQUEST_URI'] = '/?__zlbv=garbage';
		$r                      = $this->decide();
		$this->assertArrayNotHasKey( 'Set-Cookie', $r['headers'] );
		$this->assertSame( 'http://example.org/', $r['headers']['Location'] );
	}

	public function test_the_clean_redirect_never_leaves_the_site() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_URI'] = '//evil.example/x?__zlbv=t';
		$r                      = $this->decide();
		$this->assertSame( 'http://example.org/evil.example/x', $r['headers']['Location'] );
		$_SERVER['REQUEST_URI'] = '/\\evil.example?__zlbv=t';
		$r                      = $this->decide();
		$this->assertStringStartsWith( 'http://example.org/', $r['headers']['Location'] );
	}

	public function test_two_token_parameters_are_left_alone() {
		$this->protect();
		$this->install_policy();
		$_SERVER['REQUEST_URI'] = '/?__zlbv=a&__zlbv=b';
		$this->assertNull( $this->decide() );
	}

	// ---------------------------------------------------------------------------------------------
	// Policy client and reports.

	public function test_the_policy_is_fetched_with_the_key_and_cached_without_autoload() {
		$this->protect();
		$this->responses = array( self::response( 200, self::policy() ), self::response( 304, '' ) );
		$client          = new Policy_Client();
		$r               = $client->refresh();
		$this->assertTrue( $r['ok'] );
		$req = $this->requests[0];
		$this->assertSame( 'https://app.ziplogger.ai/bot/v1/policy', $req['url'] );
		$this->assertSame( self::BP_KEY, $req['args']['headers']['X-Api-Key'] );
		$this->assertSame( Agents::instance_id(), $req['args']['headers']['X-ZipLogger-Instance'] );
		$this->assertArrayNotHasKey( 'If-None-Match', $req['args']['headers'] );
		$this->assertSame( 0, $req['args']['redirection'] );
		$this->assertSame( 3, Policy_Client::policy()['version'] );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Agents::OPTION_POLICY ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );

		// The site description (observation window) is read after a change.
		$this->assertStringEndsWith( '/bot/v1/sites/zbs_wp', $this->requests[1]['url'] );

		$this->requests  = array();
		$this->responses = array( self::response( 304, '' ) );
		$r               = $client->refresh();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 304, $r['status'] );
		$this->assertSame( '"v3"', $this->requests[0]['args']['headers']['If-None-Match'] );
		$this->assertTrue( $client->verification_available() );
	}

	public function test_a_document_that_is_not_a_policy_is_refused_and_the_last_good_one_kept() {
		$this->protect();
		$this->install_policy();
		$this->responses = array( self::response( 200, array( 'format' => 2, 'site' => 'x' ) ) );
		$r               = ( new Policy_Client() )->refresh();
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 3, Policy_Client::policy()['version'] );
		$state = ( new Policy_Client() )->state();
		$this->assertStringContainsString( 'not a policy', $state['lastError'] );

		$this->responses = array( self::response( 200, array( 'format' => 1 ) ) );
		$this->assertFalse( ( new Policy_Client() )->refresh()['ok'], 'A policy without a site is refused.' );
	}

	public function test_verification_is_available_only_within_the_window() {
		$this->protect();
		$this->install_policy( array( 'unavailableAfterSeconds' => 30 ), 59 );
		$this->assertTrue( ( new Policy_Client() )->verification_available(), 'At least 60 seconds.' );
		$this->install_policy( array( 'unavailableAfterSeconds' => 30 ), 61 );
		$this->assertFalse( ( new Policy_Client() )->verification_available() );
	}

	public function test_the_report_matches_the_node_payload_and_is_kept_when_ziplogger_fails() {
		$this->protect();
		$this->install_policy();
		$this->post_to( 'wp-login.php', '/wp-login.php?x=secret-query' );
		$this->decide();

		$this->responses = array( self::response( 503, '' ) );
		$client          = new Policy_Client();
		$client->report();
		$this->assertCount( 1, $this->requests );
		$sent = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( 'https://app.ziplogger.ai/bot/v1/report', $this->requests[0]['url'] );
		$this->assertSame( self::BP_KEY, $this->requests[0]['args']['headers']['X-Api-Key'] );
		$this->assertSame( 'wordpress', $sent['kind'] );
		$this->assertSame( ZIPLOGGER_VERSION, $sent['version'] );
		$this->assertSame( Agents::instance_id(), $sent['instanceId'] );
		$this->assertSame( 'example.org', $sent['host'] );
		$this->assertSame( 3, $sent['policyVersion'] );
		$this->assertSame( 'wp_local', $sent['counters'][0]['ruleId'] );
		$this->assertSame( 'challenged', $sent['counters'][0]['outcome'] );
		$this->assertSame( 'unverified', $sent['counters'][0]['reason'] );
		$this->assertSame( 1, $sent['counters'][0]['count'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:00\.000Z$/', $sent['counters'][0]['minute'] );
		$this->assertSame( 1, $sent['tokens']['missing'] );
		$this->assertSame( '/wp-login.php', $sent['samples'][0]['path'], 'Samples carry the path only, never the query string.' );
		$this->assertStringNotContainsString( 'secret-query', $this->requests[0]['args']['body'] );

		// 503: everything is put back and goes with the next report.
		$this->requests  = array();
		$this->responses = array( self::response( 202, '' ) );
		$client->report();
		$again = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( 1, $again['counters'][0]['count'] );
		$this->assertCount( 1, $again['samples'] );

		$this->requests = array();
		$client->report();
		$empty = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( array(), $empty['counters'], 'Delivered once, not twice.' );
		$this->assertSame( array( 'challenged' => 1 ), ( new Recorder() )->last_24h( Clock::time() ) );
	}

	public function test_samples_and_errors_are_bounded() {
		$recorder = new Recorder();
		for ( $i = 0; $i < 25; $i++ ) {
			$recorder->error( 'e' . $i, Clock::time() );
		}
		$this->assertCount( 20, $recorder->recent_errors() );
		$decision = array(
			'rule'           => array( 'id' => 'r' ),
			'outcome'        => 'would_block',
			'reason'         => 'bot',
			'tokenStatus'    => 'valid',
			'claims'         => null,
			'normalizedPath' => '/' . str_repeat( 'a', 400 ),
		);
		for ( $i = 0; $i < 205; $i++ ) {
			$recorder->record( $decision, 'POSTPOSTPOST', Clock::time() );
		}
		$report = $recorder->drain();
		$this->assertCount( 200, $report['samples'] );
		$this->assertSame( 256, strlen( $report['samples'][0]['path'] ) );
		$this->assertSame( 'POSTPOST', $report['samples'][0]['method'] );
		$this->assertSame( 205, $report['counters'][0]['count'] );
		$this->assertCount( 20, $report['errors'] );
	}

	public function test_the_cron_tick_is_scheduled_only_while_the_client_is_active() {
		Agents::sync_schedule();
		$this->assertSame( 0, Agents::next_tick() );
		$this->protect();
		Agents::sync_schedule();
		$this->assertGreaterThan( 0, Agents::next_tick() );
		Settings::remove_key( 'botprotect' );
		Settings::reset_cache();
		Agents::sync_schedule();
		$this->assertSame( 0, Agents::next_tick() );
	}

	public function test_the_tick_refreshes_and_reports_when_due() {
		$this->protect();
		$this->responses = array( self::response( 200, self::policy() ), self::response( 404, '' ), self::response( 202, '' ) );
		Agents::run_tick();
		$urls = array_column( $this->requests, 'url' );
		$this->assertContains( 'https://app.ziplogger.ai/bot/v1/policy', $urls );
		$this->assertContains( 'https://app.ziplogger.ai/bot/v1/report', $urls );
		$this->requests = array();
		Agents::run_tick();
		$this->assertSame( array(), $this->requests, 'Nothing is due a second later.' );
	}

	public function test_a_stale_policy_is_refreshed_after_the_response_not_during_it() {
		$this->protect();
		$this->install_policy( array(), 10000 );
		delete_transient( Agents::LOCK );
		( new Policy_Client() )->maybe_lazy_refresh();
		$this->assertSame( array(), $this->requests, 'Nothing is fetched while the page is built.' );
		$this->assertNotFalse( get_transient( Agents::LOCK ), 'One visitor takes the lock; the others do nothing.' );
		$this->assertTrue( has_action( 'shutdown' ) > 0 );
		remove_all_actions( 'shutdown' );
	}

	// ---------------------------------------------------------------------------------------------
	// The browser configuration.

	public function test_the_browser_configuration_carries_detection_and_never_the_secret_key() {
		Settings::save_key( 'browser', self::BROWSER_KEY );
		Settings::save_key( 'botprotect', self::BP_KEY );
		Settings::save(
			array(
				'agents' => array(
					'enabled'       => true,
					'protect'       => true,
					'exclude_paths' => '/members/**',
				),
			)
		);
		$this->install_policy( array( 'cookieName' => '__zl_custom' ) );
		$config = Frontend::config();
		$this->assertSame(
			array(
				'enabled'      => true,
				'platform'     => 'wordpress',
				'sdk'          => 'wordpress/' . ZIPLOGGER_VERSION,
				'excludePaths' => array( '/members/**' ),
				'cookieName'   => '__zl_custom',
				'scriptUrl'    => ZIPLOGGER_URL . 'assets/js/ziplogger-agents.min.js?ver=' . Frontend::asset_version( 'assets/js/ziplogger-agents.min.js' ),
			),
			$config['agentDetection']
		);
		$json = wp_json_encode( $config );
		$this->assertStringNotContainsString( self::BP_KEY, $json );
		$this->assertStringNotContainsString( substr( self::BP_KEY, 3, 20 ), $json );
		$this->assertStringNotContainsString( 'zbs_wp', $json, 'Nothing from the policy except the cookie name.' );

		Settings::save( array( 'agents' => array( 'enabled' => false ) ) );
		$this->assertArrayNotHasKey( 'agentDetection', (array) Frontend::config() );
	}

	public function test_a_botprotect_key_equal_to_the_browser_key_is_refused() {
		Settings::save_key( 'browser', self::BROWSER_KEY );
		$this->assertNotSame( '', Settings::save_key( 'botprotect', self::BROWSER_KEY ) );
		$this->assertSame( '', Agents::key() );
	}
}
