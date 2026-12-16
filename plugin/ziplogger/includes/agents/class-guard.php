<?php
/**
 * Server-side protection: checks the verification token on the requests that matter, early.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

use ZipLogger\WordPress\Clock;
use ZipLogger\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the ported evaluator over two rule sources:
 *
 *  - the path rules from ZipLogger's Bot Protection screen (the policy), and
 *  - one local rule built from this plugin's settings, which is context-based rather than path-based: it
 *    covers the WordPress surfaces automated agents abuse (logins, registrations, password resets, comments,
 *    WooCommerce checkout, add-to-cart and account forms, admin-ajax for visitors who are not signed in, and
 *    REST API writes). On ordinary pages it also covers an already verified bot.
 *
 * The local rule is appended with priority 10000, so a ZipLogger rule that covers the same request wins.
 * Anything unexpected lets the request through and records an error: this class must never take a site down.
 */
final class Guard {

	const DEFAULT_CHALLENGEABLE_WC_AJAX = array( 'checkout', 'add_to_cart' );
	const REST_WRITE_METHODS            = array( 'POST', 'PUT', 'PATCH', 'DELETE' );
	const ALWAYS_ALLOW                  = array( '/favicon.ico', '/robots.txt' );
	const BLOCK_PAGE_CSP                = "default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; form-action 'none'; frame-ancestors 'none'; base-uri 'none'";

	/**
	 * Sends a response and ends the request. Tests replace it to capture the response instead.
	 *
	 * @var callable|null
	 */
	public static $sender = null;

	/**
	 * The last decision made in this request (Diagnostics, tests and the "ziplogger_agents_decision" action).
	 *
	 * @var array|null
	 */
	public static $last = null;

	/**
	 * Whether this request was already decided.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Hook in. Called only when the Bot Protection client is active.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'on_init' ), 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'on_rest' ), 5, 3 );
		add_action( 'parse_request', array( __CLASS__, 'on_parse_request' ), 9 );
		add_action( 'admin_init', array( __CLASS__, 'on_admin_init' ) );
	}

	/**
	 * Forget per-request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$done = false;
		self::$last = null;
	}

	/**
	 * Whether enforcement was switched off in wp-config.php (an emergency switch that needs no database).
	 *
	 * @return bool
	 */
	public static function disabled_by_constant() {
		$v = Settings::constant( 'ZIPLOGGER_DISABLE_AGENT_PROTECTION' );
		return null !== $v && false !== $v && '' !== $v && 0 !== $v && '0' !== $v;
	}

	/**
	 * An administrator visiting wp-admin keeps the policy fresh when WP-Cron does not run.
	 *
	 * @return void
	 */
	public static function on_admin_init() {
		try {
			if ( current_user_can( 'manage_options' ) && ! wp_doing_ajax() ) {
				( new Policy_Client() )->maybe_lazy_refresh();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Every non-REST request, once the user is known and translations are loaded.
	 *
	 * @return void
	 */
	public static function on_init() {
		try {
			$ctx = self::context();
			if ( null === $ctx ) {
				return;
			}
			if ( $ctx['rest'] && '' !== self::surface( array_merge( $ctx, array( 'rest' => false ) ) ) ) {
				// A REST address that also carries a form ("/wp-json?add-to-cart=1"): the form is handled on its own.
				$ctx['rest'] = false;
				$ctx['kind'] = self::kind( $ctx );
			}
			if ( $ctx['rest'] ) {
				// Decided in rest_pre_dispatch, after REST authentication (application passwords, nonces).
				self::token_return( $ctx );
				return;
			}
			$response = self::handle( $ctx );
			if ( null !== $response ) {
				self::send( $response );
			}
		} catch ( \Throwable $e ) {
			self::failed( $e );
		}
	}

	/**
	 * WordPress is about to answer with the REST API (its own handler runs at priority 10). Such a request is always
	 * decided as a REST request, also when its address did not look like one at init (rest_route in a POST body, an
	 * unusual spelling of /wp-json/).
	 *
	 * @param \WP $wp WordPress environment.
	 * @return void
	 */
	public static function on_parse_request( $wp ) {
		if ( is_object( $wp ) && ! empty( $wp->query_vars['rest_route'] ) ) {
			self::$done = false;
		}
	}

	/**
	 * REST API requests: after authentication, before the endpoint runs.
	 *
	 * @param mixed            $result  Earlier short-circuit.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function on_rest( $result, $server, $request ) {
		if ( null !== $result || self::$done ) {
			return $result;
		}
		try {
			$ctx = self::context();
			if ( null === $ctx ) {
				return $result;
			}
			$ctx['rest'] = true;
			// WordPress lets _method and X-HTTP-Method-Override change the method: rules for either one apply.
			$ctx['otherMethods'][] = $ctx['method'];
			$ctx['method']         = is_object( $request ) && method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : $ctx['method'];
			$ctx['kind']           = 'api';
			$response              = self::handle( $ctx );
			if ( null === $response ) {
				return $result;
			}
			$rest = new \WP_REST_Response( $response['json'], $response['status'] );
			foreach ( $response['headers'] as $name => $value ) {
				$rest->header( $name, $value );
			}
			return $rest;
		} catch ( \Throwable $e ) {
			self::failed( $e );
			return $result;
		}
	}

	/**
	 * Decide one request. Returns the response to send instead of WordPress's own, or null to continue.
	 *
	 * @param array $ctx Request context (see context()).
	 * @return array|null
	 */
	public static function handle( array $ctx ) {
		if ( self::$done ) {
			return null;
		}
		self::$done = true;
		if ( self::disabled_by_constant() ) {
			return null;
		}
		$settings = Agents::settings();
		$policy   = Policy_Client::policy();

		// Returning from the verification page: move the token from the URL into an HttpOnly cookie.
		if ( ! $ctx['rest'] && null !== $policy ) {
			$back = self::token_return_response( $ctx, $policy );
			if ( null !== $back ) {
				return $back;
			}
		}

		$others  = isset( $ctx['otherPaths'] ) ? $ctx['otherPaths'] : array();
		$views   = Evaluator::path_views( array_merge( array( $ctx['path'] ), $others ) );
		$methods = Evaluator::methods( $ctx['method'], isset( $ctx['otherMethods'] ) ? $ctx['otherMethods'] : array() );
		if ( Evaluator::wholly_excluded( array_merge( self::ALWAYS_ALLOW, Agents::exclusions( $settings ) ), $methods, $views ) ) {
			return null;
		}
		// Administrators are never challenged (no lock-out), and signed-in users are exempt unless the setting says otherwise.
		if ( $ctx['user'] && ( $ctx['admin'] || ! empty( $settings['exempt_signed_in'] ) ) ) {
			return null;
		}

		$surface = Agents::protection_active() && self::is_surface( $ctx );
		if ( null === $policy ) {
			if ( ! $surface ) {
				return null;
			}
			// Never fetched (a new key, or ZipLogger unreachable since): the fail mode decides.
			( new Policy_Client() )->maybe_lazy_refresh();
			$policy = array(
				'format'  => Evaluator::POLICY_FORMAT,
				'enabled' => true,
				'site'    => '',
				'tenant'  => '',
				'keys'    => array(),
				'rules'   => array(),
			);
		}
		// The verification callback can leave a human HttpOnly cookie which the detector
		// cannot overwrite. Only a separately signed, browser-bound bot may supersede it.
		$now        = Clock::time();
		$bot_cookie = Agents::cookie_name( $policy ) . '_bot';
		$bot_token  = '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- signed JWS, validated below.
		if ( isset( $_COOKIE[ $bot_cookie ] ) && is_string( $_COOKIE[ $bot_cookie ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- signed JWS.
			$candidate = wp_unslash( $_COOKIE[ $bot_cookie ] );
			$checked   = Token::validate( $candidate, $policy, $ctx['userAgent'], null, $now );
			if ( 'valid' === $checked['status'] && 'bot' === $checked['claims']['classification'] ) {
				$bot_token = $candidate;
				if ( ! $ctx['rest'] && in_array( $ctx['method'], array( 'GET', 'HEAD' ), true ) && Agents::protection_active() ) {
					$surface = true;
				}
			}
		}
		$effective = self::effective_policy( $policy, $settings, $surface );
		if ( empty( $effective['enabled'] ) ) {
			return null;
		}
		// No rule (or an excluded path) ends here, so it never causes a DNS lookup.
		$rules = Evaluator::applicable_rules( $effective, $methods, $views );
		if ( ! $rules ) {
			return null;
		}

		$client = new Policy_Client();
		$client->maybe_lazy_refresh();
		$token      = $bot_token;
		$session_id = null;
		$header     = isset( $policy['headerName'] ) && is_string( $policy['headerName'] ) ? self::header( $policy['headerName'] ) : '';
		if ( '' === $token && '' !== $header ) {
			$token = 0 === stripos( $header, 'bearer ' ) ? trim( substr( $header, 7 ) ) : $header;
			// A header token is bound to the session the SDK names; none named gives '' (which never matches).
			$session_id = '' !== $token ? (string) self::session_from_headers() : null;
		}
		if ( '' === $token ) {
			$cookie = Agents::cookie_name( $policy );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an opaque token, only compared after signature verification.
			$token = isset( $_COOKIE[ $cookie ] ) && is_string( $_COOKIE[ $cookie ] ) ? wp_unslash( $_COOKIE[ $cookie ] ) : '';
		}
		$request = array(
			'method'           => $ctx['method'],
			'path'             => $ctx['path'],
			'userAgent'        => $ctx['userAgent'],
			'clientIp'         => $ctx['clientIp'],
			'token'            => '' !== $token ? $token : null,
			'sessionId'        => $session_id,
			'automationSecret' => self::header( 'X-ZipLogger-Automation' ),
			'otherPaths'       => $others,
			'otherMethods'     => $methods,
		);

		$crawler = null;
		$claimed = Evaluator::identify_bot( $ctx['userAgent'] );
		// Reverse and forward DNS only for a crawler claim a rule in force would let through.
		if ( null !== $claimed && $claimed['verifyDomains'] ) {
			foreach ( $rules as $rule ) {
				if ( in_array( $claimed['category'], Evaluator::strings( isset( $rule['allowCategories'] ) ? $rule['allowCategories'] : array() ), true ) ) {
					$crawler = Crawler_Verifier::verify( $ctx['userAgent'], $ctx['clientIp'] );
					break;
				}
			}
		}

		$available  = null !== Policy_Client::policy() && $client->verification_available();
		$decision   = Evaluator::evaluate( $effective, $request, $now, $available, $crawler );
		$decision   = self::apply_categories( $decision, $settings );
		self::$last = $decision;

		try {
			( new Recorder() )->record( $decision, $ctx['method'], $now );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		/**
		 * Fires after Agent Detection decided a request a rule covers.
		 *
		 * @param array $decision action, outcome, reason, rule, tokenStatus, normalizedPath (and claims).
		 */
		do_action( 'ziplogger_agents_decision', $decision );

		if ( apply_filters( 'ziplogger_agents_diagnostic_header', false ) && ! headers_sent() ) {
			header( 'X-ZipLogger-Protection: ' . $decision['outcome'] . '; ' . $decision['reason'] );
		}
		if ( 'allow' === $decision['action'] ) {
			return null;
		}
		$response = self::respond( $decision, $ctx, $policy );
		if ( '' !== $bot_token && 'block' === $decision['action'] && 'bot' === $decision['reason'] ) {
			$response['headers']['X-ZipLogger-Blocked'] = 'bot';
			// Replace the former human cookie at the origin, even if it was HttpOnly.
			$ttl                               = max( 1, $checked['claims']['expiresAt'] - $now );
			$response['headers']['Set-Cookie'] = Agents::cookie_name( $policy ) . '=' . $bot_token . '; Path=/; Max-Age=' . $ttl . '; HttpOnly; SameSite=Lax' . ( is_ssl() ? '; Secure' : '' );
		}
		return $response;
	}

	/**
	 * The policy with the local rule added for a protected surface, and every rule capped to Monitor while
	 * the plugin is in Monitor mode.
	 *
	 * @param array $policy   Policy.
	 * @param array $settings Module settings.
	 * @param bool  $surface  The request is on a protected WordPress surface.
	 * @return array
	 */
	public static function effective_policy( array $policy, array $settings, $surface ) {
		$rules = isset( $policy['rules'] ) && is_array( $policy['rules'] ) ? array_values( array_filter( $policy['rules'], 'is_array' ) ) : array();
		$order = 0;
		foreach ( $rules as $r ) {
			if ( isset( $r['order'] ) && is_numeric( $r['order'] ) ) {
				$order = max( $order, (int) $r['order'] + 1 );
			}
		}
		if ( $surface ) {
			$rules[] = Agents::local_rule( $settings, $order );
		}
		if ( 'enforce' !== $settings['mode'] ) {
			foreach ( $rules as $i => $r ) {
				if ( isset( $r['mode'] ) && 'enforce' === $r['mode'] ) {
					$rules[ $i ]['mode'] = 'monitor';
				}
			}
		}
		$policy['rules'] = $rules;
		return $policy;
	}

	/**
	 * The category toggles of the local rule: a verified bot whose category is not selected is allowed.
	 *
	 * @param array $d        Decision.
	 * @param array $settings Module settings.
	 * @return array
	 */
	public static function apply_categories( array $d, array $settings ) {
		if ( ! is_array( $d['rule'] ) || Agents::LOCAL_RULE_ID !== $d['rule']['id'] || 'bot' !== $d['reason'] || ! is_array( $d['claims'] ) ) {
			return $d;
		}
		$category = isset( $d['claims']['category'] ) && is_string( $d['claims']['category'] ) && '' !== $d['claims']['category'] ? $d['claims']['category'] : 'unknown_automation';
		if ( in_array( $category, Agents::blocked_categories( $settings ), true ) ) {
			return $d;
		}
		$d['action']   = 'allow';
		$d['intended'] = 'allow';
		$d['outcome']  = 'allowed';
		$d['reason']   = 'category_allowed';
		return $d;
	}

	/**
	 * Whether the request is one the local rule protects.
	 *
	 * @param array $ctx Context.
	 * @return bool
	 */
	public static function is_surface( array $ctx ) {
		$surface = self::surface( $ctx );
		/**
		 * Whether the local Agent Detection rule covers this request. Return true to protect a custom login or
		 * form endpoint, false to leave one alone.
		 *
		 * @param bool   $protected Whether it is protected.
		 * @param string $surface   rest, ajax, wc_ajax, login, comment, add_to_cart, woocommerce_form or ''.
		 * @param array  $ctx       method, path, script, ajax, rest, wcAjax.
		 */
		return (bool) apply_filters( 'ziplogger_agents_protect_request', '' !== $surface, $surface, $ctx );
	}

	/**
	 * Which protected WordPress surface the request is on.
	 *
	 * @param array $ctx Context.
	 * @return string rest, ajax, wc_ajax, login, comment, add_to_cart, woocommerce_form or ''.
	 */
	private static function surface( array $ctx ) {
		$method  = $ctx['method'];
		$surface = '';
		// phpcs:disable WordPress.Security.NonceVerification -- only the presence of a field is read, to recognise the form; nothing is processed.
		if ( $ctx['rest'] ) {
			$surface = in_array( $method, self::REST_WRITE_METHODS, true ) ? 'rest' : '';
		} elseif ( $ctx['ajax'] ) {
			$action  = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			$surface = 'ziplogger_context' === $action ? '' : 'ajax';
		} elseif ( '' !== $ctx['wcAjax'] ) {
			/**
			 * WooCommerce AJAX endpoints (wc-ajax=...) the local rule protects.
			 *
			 * @param string[] $actions Default: checkout, add_to_cart.
			 */
			$actions = (array) apply_filters( 'ziplogger_agents_wc_ajax_actions', self::DEFAULT_CHALLENGEABLE_WC_AJAX );
			$surface = in_array( $ctx['wcAjax'], $actions, true ) ? 'wc_ajax' : '';
		} elseif ( 'wp-login.php' === $ctx['script'] && 'POST' === $method ) {
			$surface = 'login';
		} elseif ( 'wp-comments-post.php' === $ctx['script'] && 'POST' === $method ) {
			$surface = 'comment';
		} elseif ( isset( $_REQUEST['add-to-cart'] ) ) {
			$surface = 'add_to_cart';
		} elseif ( 'POST' === $method ) {
			foreach ( array( 'woocommerce-login-nonce', 'woocommerce-register-nonce', 'woocommerce-lost-password-nonce', 'woocommerce-reset-password-nonce', 'woocommerce-process-checkout-nonce', 'woocommerce-pay-nonce' ) as $field ) {
				if ( isset( $_POST[ $field ] ) ) {
					$surface = 'woocommerce_form';
					break;
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification
		return $surface;
	}

	/**
	 * The response for a challenge, a block or unavailable verification.
	 *
	 * @param array $d      Decision.
	 * @param array $ctx    Context.
	 * @param array $policy The real policy (verify URL, block page).
	 * @return array
	 */
	public static function respond( array $d, array $ctx, array $policy ) {
		$scope  = is_array( $d['rule'] ) && isset( $d['rule']['scope'] ) ? $d['rule']['scope'] : '';
		$html   = 'api' !== $scope && 'page' === $ctx['kind'] && $ctx['wantsHtml'];
		$verify = self::verify_url( $policy, self::return_url( $ctx ) );

		if ( 'challenge' === $d['action'] && '' !== $verify ) {
			if ( 'wc_ajax' === $ctx['kind'] ) {
				return self::wc_failure( __( 'Please confirm that you are a person, then place your order again.', 'ziplogger-error-monitoring-session-replay' ), $verify );
			}
			if ( $html ) {
				return self::redirect( $verify, 'GET' === $ctx['method'] || 'HEAD' === $ctx['method'] ? 302 : 303 );
			}
			return self::json(
				401,
				array(
					'error'     => 'bot_verification_required',
					'verifyUrl' => $verify,
					'code'      => 'bot_verification_required',
					/* translators: %s: address of the verification page. */
					'message'   => sprintf( __( 'Please confirm that you are a person, then try again: %s', 'ziplogger-error-monitoring-session-replay' ), $verify ),
					'data'      => array( 'status' => 401 ),
				),
				array( 'WWW-Authenticate' => 'ZipLogger-Verification' )
			);
		}
		if ( 'block' === $d['action'] || 'challenge' === $d['action'] ) {
			if ( 'wc_ajax' === $ctx['kind'] ) {
				return self::wc_failure( __( 'This request was blocked because it looks automated.', 'ziplogger-error-monitoring-session-replay' ), $verify );
			}
			$page = isset( $policy['blockPageHtml'] ) && is_string( $policy['blockPageHtml'] ) ? $policy['blockPageHtml'] : '';
			if ( $html && '' !== $page ) {
				return self::html( 403, str_replace( '{{verifyUrl}}', self::html_encode( $verify ), $page ) );
			}
			return self::json(
				403,
				array(
					'error'   => 'automated_traffic_blocked',
					'code'    => 'automated_traffic_blocked',
					'message' => __( 'This request was blocked because it looks automated.', 'ziplogger-error-monitoring-session-replay' ),
					'data'    => array( 'status' => 403 ),
				)
			);
		}
		// Verification is unavailable and the rule fails closed.
		$message = __( 'This page cannot check visitors right now. Please try again in a minute.', 'ziplogger-error-monitoring-session-replay' );
		if ( 'wc_ajax' === $ctx['kind'] ) {
			return self::wc_failure( $message, '' );
		}
		if ( $html ) {
			$body                        = '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html__( 'Please try again shortly', 'ziplogger-error-monitoring-session-replay' ) . '</title></head><body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem"><p>' . esc_html( $message ) . '</p></body></html>';
			$r                           = self::html( 503, $body );
			$r['headers']['Retry-After'] = '30';
			return $r;
		}
		return self::json(
			503,
			array(
				'error'   => 'verification_unavailable',
				'code'    => 'verification_unavailable',
				'message' => $message,
				'data'    => array( 'status' => 503 ),
			),
			array( 'Retry-After' => '30' )
		);
	}

	/**
	 * The answer WooCommerce's checkout script shows as an error notice.
	 *
	 * @param string $message Message.
	 * @param string $verify  Verification address ('' for none).
	 * @return array
	 */
	private static function wc_failure( $message, $verify ) {
		$item = esc_html( $message );
		if ( '' !== $verify ) {
			$item .= ' <a href="' . esc_url( $verify ) . '">' . esc_html__( 'Verify now', 'ziplogger-error-monitoring-session-replay' ) . '</a>';
		}
		return self::json(
			200,
			array(
				'result'   => 'failure',
				'messages' => '<ul class="woocommerce-error" role="alert"><li>' . $item . '</li></ul>',
				'refresh'  => false,
				'reload'   => false,
			)
		);
	}

	/**
	 * Where the verification page sends the visitor back to: this URL for a page view, the page the form was
	 * on for a form submission (same site only), else the home page.
	 *
	 * @param array $ctx Context.
	 * @return string
	 */
	public static function return_url( array $ctx ) {
		if ( 'GET' === $ctx['method'] || 'HEAD' === $ctx['method'] ) {
			return self::origin() . $ctx['uri'];
		}
		$referer = wp_get_raw_referer();
		if ( is_string( $referer ) && '' !== $referer ) {
			$safe = wp_validate_redirect( $referer, '' );
			if ( '' !== $safe && 0 === strpos( $safe, 'http' ) ) {
				return $safe;
			}
		}
		return home_url( '/' );
	}

	/**
	 * The site's origin (scheme, host and port from the home URL; https when this request is).
	 *
	 * @return string
	 */
	private static function origin() {
		$home   = wp_parse_url( home_url() );
		$scheme = is_ssl() ? 'https' : ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' );
		$host   = isset( $home['host'] ) ? $home['host'] : 'localhost';
		return $scheme . '://' . $host . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
	}

	/**
	 * The verification page address with the return URL.
	 *
	 * @param array  $policy Policy.
	 * @param string $back   Return URL.
	 * @return string '' when the policy has no usable verification page.
	 */
	public static function verify_url( array $policy, $back ) {
		$base = isset( $policy['verifyUrl'] ) && is_string( $policy['verifyUrl'] ) ? $policy['verifyUrl'] : '';
		if ( 1 !== preg_match( '#^https?://#i', $base ) ) {
			return '';
		}
		return $base . ( false !== strpos( $base, '?' ) ? '&' : '?' ) . 'return=' . rawurlencode( $back );
	}

	/**
	 * The verification page's way back: GET ?{tokenParam}=... with a valid token sets the cookie and reloads
	 * the same address without the parameter. Exactly one value, like the Node.js middleware.
	 *
	 * @param array $ctx    Context.
	 * @param array $policy Policy.
	 * @return array|null
	 */
	public static function token_return_response( array $ctx, array $policy ) {
		if ( 'GET' !== $ctx['method'] ) {
			return null;
		}
		$param = isset( $policy['tokenParam'] ) && is_string( $policy['tokenParam'] ) && '' !== $policy['tokenParam'] ? $policy['tokenParam'] : '__zlbv';
		$q     = strpos( $ctx['uri'], '?' );
		if ( false === $q ) {
			return null;
		}
		$values = array();
		$rest   = array();
		foreach ( explode( '&', substr( $ctx['uri'], $q + 1 ) ) as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$eq   = strpos( $part, '=' );
			$name = urldecode( false === $eq ? $part : substr( $part, 0, $eq ) );
			if ( strtolower( $name ) === strtolower( $param ) ) {
				$values[] = false === $eq ? '' : urldecode( substr( $part, $eq + 1 ) );
			} else {
				$rest[] = $part;
			}
		}
		if ( 1 !== count( $values ) ) {
			return null;
		}
		$headers = array();
		$checked = Token::validate( $values[0], $policy, $ctx['userAgent'], null, Clock::time() );
		// Only a token for a verified person becomes a cookie.
		if ( 'valid' === $checked['status'] && is_array( $checked['claims'] ) && 'human' === $checked['claims']['classification'] ) {
			$max_age = max( 1, $checked['claims']['expiresAt'] - Clock::time() );
			$cookie  = Agents::cookie_name( $policy );
			$secure  = is_ssl() ? '; Secure' : '';
			// The recovery marker lets the detector discard the previous session without exposing the human token.
			$headers['Set-Cookie'] = array(
				$cookie . '=' . $values[0] . '; Path=/; Max-Age=' . $max_age . '; HttpOnly; SameSite=Lax' . $secure,
				$cookie . '_bot=; Path=/; Max-Age=0; SameSite=Lax' . $secure,
				$cookie . '_recovery=' . wp_generate_password( 24, false ) . '; Path=/; Max-Age=' . $max_age . '; SameSite=Lax' . $secure,
			);
			$rest                  = array_filter(
				$rest,
				static function ( $part ) {
					return 'zl_blocked' !== strtolower( urldecode( explode( '=', $part, 2 )[0] ) );
				}
			);
		}
		// The site's own origin plus a path that cannot become "//other.example": no open redirect.
		$clean        = '/' . ltrim( (string) preg_replace( '#[\x00-\x20]#', '', substr( $ctx['uri'], 0, $q ) ), '/\\' );
		$location     = self::origin() . $clean . ( $rest ? '?' . implode( '&', $rest ) : '' );
		$r            = self::redirect( $location, 302 );
		$r['headers'] = array_merge( $r['headers'], $headers, array( 'Referrer-Policy' => 'no-referrer' ) );
		return $r;
	}

	/**
	 * Handle the token return on a REST URL too (the return address can be any page of the site).
	 *
	 * @param array $ctx Context.
	 * @return bool Whether a response was sent.
	 */
	private static function token_return( array $ctx ) {
		$policy = Policy_Client::policy();
		if ( null === $policy || self::disabled_by_constant() ) {
			return false;
		}
		$r = self::token_return_response( $ctx, $policy );
		if ( null === $r ) {
			return false;
		}
		self::$done = true;
		self::send( $r );
		return true;
	}

	/**
	 * The request, as the guard needs it. Null for requests it never looks at.
	 *
	 * @return array|null
	 */
	public static function context() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return null;
		}
		$ajax = wp_doing_ajax();
		if ( is_admin() && ! $ajax ) {
			return null; // wp-admin screens need a signed-in user anyway.
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised and matched, never printed.
		$uri  = '' === $uri || '/' !== $uri[0] ? '/' . ltrim( (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://[^/]*#i', '', $uri ), '/' ) : $uri;
		$q    = strpos( $uri, '?' );
		$path = false === $q ? $uri : substr( $uri, 0, $q );

		global $pagenow;
		$script = is_string( $pagenow ) ? $pagenow : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- recognising WooCommerce's AJAX endpoint; nothing is processed.
		$wc_ajax = isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$rest    = self::is_rest_path( $path, $script );
		$user    = is_user_logged_in();

		$accept = strtolower( self::header( 'Accept' ) );
		$method = '' !== $method ? $method : 'GET';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never printed.
		$below       = Evaluator::below_index( $uri, isset( $_SERVER['SCRIPT_NAME'] ) ? wp_unslash( $_SERVER['SCRIPT_NAME'] ) : null );
		$ctx         = array(
			'method'       => $method,
			'otherMethods' => self::overridden_methods( $method ),
			'uri'          => $uri,
			'path'         => $path,
			'otherPaths'   => null === $below ? array() : array( $below ),
			'script'       => $script,
			'ajax'         => $ajax,
			'rest'         => $rest,
			'wcAjax'       => $wc_ajax,
			'wantsHtml'    => false !== strpos( $accept, 'text/html' ) || 'navigate' === strtolower( self::header( 'Sec-Fetch-Mode' ) ),
			'userAgent'    => self::header( 'User-Agent' ),
			'clientIp'     => self::client_ip(),
			'user'         => $user,
			'admin'        => $user && current_user_can( 'manage_options' ),
		);
		$ctx['kind'] = self::kind( $ctx );
		return $ctx;
	}

	/**
	 * How a refusal has to be answered: 'api' (JSON), 'wc_ajax' (WooCommerce checkout) or 'page'.
	 *
	 * @param array $ctx Context.
	 * @return string
	 */
	private static function kind( array $ctx ) {
		if ( $ctx['rest'] || $ctx['ajax'] ) {
			return 'api';
		}
		if ( '' !== $ctx['wcAjax'] ) {
			return 'checkout' === $ctx['wcAjax'] ? 'wc_ajax' : 'api';
		}
		return 'page';
	}

	/**
	 * The methods a POST asks to be handled as (the X-HTTP-Method-Override header, a _method field), so a rule for PUT
	 * or DELETE covers it as well.
	 *
	 * @param string $method The request's own method.
	 * @return string[]
	 */
	private static function overridden_methods( $method ) {
		if ( 'POST' !== $method ) {
			return array();
		}
		$values = array();
		foreach ( array( 'X-HTTP-Method-Override', 'X-HTTP-Method', 'X-Method-Override' ) as $name ) {
			$values = array_merge( $values, explode( ',', self::header( $name ) ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with method names, never printed or stored.
		foreach ( array( $_GET, $_POST ) as $fields ) {
			if ( isset( $fields['_method'] ) && is_string( $fields['_method'] ) ) {
				$values[] = wp_unslash( $fields['_method'] );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$out = array();
		foreach ( $values as $value ) {
			if ( 1 === preg_match( '/\A[A-Za-z]{1,16}\z/', trim( $value ) ) ) {
				$out[] = strtoupper( trim( $value ) );
			}
		}
		return $out;
	}

	/**
	 * Whether a path is under the REST API prefix (or uses ?rest_route=, which only the front page script answers:
	 * "/wp-login.php?rest_route=/" is still a sign-in).
	 *
	 * @param string $path   Request path.
	 * @param string $script WordPress script ($pagenow).
	 * @return bool
	 */
	private static function is_rest_path( $path, $script ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- recognising a REST request; nothing is processed.
		if ( 'index.php' === $script && ! empty( $_GET['rest_route'] ) ) {
			return true;
		}
		if ( ! function_exists( 'rest_get_url_prefix' ) ) {
			return false;
		}
		$prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
		$home   = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home   = is_string( $home ) ? rtrim( $home, '/' ) : '';
		return 0 === strpos( $path . '/', $home . $prefix ) || 0 === strpos( $path . '/', $prefix );
	}

	/**
	 * The client address: REMOTE_ADDR, unless a filter that knows the site's proxy says otherwise.
	 *
	 * @return string
	 */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * The visitor's IP address for trusted-automation networks and crawler verification. Defaults to
		 * REMOTE_ADDR; behind a proxy or CDN you control, return the address it forwards.
		 *
		 * @param string $ip Address.
		 */
		$ip = apply_filters( 'ziplogger_agents_client_ip', $ip );
		return is_string( $ip ) ? $ip : '';
	}

	/**
	 * A request header ('' when absent).
	 *
	 * @param string $name Header name.
	 * @return string
	 */
	private static function header( $name ) {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', (string) $name ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared and parsed, never printed.
		return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? trim( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/**
	 * The browser session the SDK names, from its header or its W3C baggage entry.
	 *
	 * @return string|null
	 */
	private static function session_from_headers() {
		$direct = self::header( 'X-ZipLogger-Session' );
		if ( '' !== $direct && strlen( $direct ) <= 128 ) {
			return $direct;
		}
		foreach ( explode( ',', self::header( 'baggage' ) ) as $entry ) {
			$kv = explode( '=', explode( ';', $entry )[0] );
			if ( count( $kv ) >= 2 && 'session.id' === trim( $kv[0] ) ) {
				$v = rawurldecode( trim( implode( '=', array_slice( $kv, 1 ) ) ) );
				return '' !== $v && strlen( $v ) <= 128 ? $v : null;
			}
		}
		return null;
	}

	/**
	 * A JSON response.
	 *
	 * @param int   $status  Status.
	 * @param array $body    Body.
	 * @param array $headers Extra headers.
	 * @return array
	 */
	private static function json( $status, array $body, array $headers = array() ) {
		return array(
			'status'  => $status,
			'headers' => array_merge(
				array(
					'Content-Type'           => 'application/json; charset=utf-8',
					'Cache-Control'          => 'no-store',
					'X-Content-Type-Options' => 'nosniff',
				),
				$headers
			),
			'json'    => $body,
			'body'    => (string) wp_json_encode( $body ),
		);
	}

	/**
	 * An HTML response (the block page, or the "try again" page), locked down like the Node.js block page.
	 *
	 * @param int    $status Status.
	 * @param string $body   HTML.
	 * @return array
	 */
	private static function html( $status, $body ) {
		return array(
			'status'  => $status,
			'headers' => array(
				'Content-Type'            => 'text/html; charset=utf-8',
				'Cache-Control'           => 'no-store',
				'Content-Security-Policy' => self::BLOCK_PAGE_CSP,
				'X-Content-Type-Options'  => 'nosniff',
			),
			'json'    => null,
			'body'    => $body,
		);
	}

	/**
	 * A redirect.
	 *
	 * @param string $location Absolute URL.
	 * @param int    $status   302 or 303.
	 * @return array
	 */
	private static function redirect( $location, $status ) {
		return array(
			'status'  => $status,
			'headers' => array(
				'Location'      => $location,
				'Cache-Control' => 'no-store',
			),
			'json'    => null,
			'body'    => '',
		);
	}

	/**
	 * HTML-escape like the Node.js middleware (& < > " ').
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function html_encode( $s ) {
		return strtr(
			(string) $s,
			array(
				'&' => '&amp;',
				'<' => '&lt;',
				'>' => '&gt;',
				'"' => '&quot;',
				"'" => '&#39;',
			)
		);
	}

	/**
	 * Send a response and end the request.
	 *
	 * @param array $response Response.
	 * @return void
	 */
	public static function send( array $response ) {
		if ( is_callable( self::$sender ) ) {
			call_user_func( self::$sender, $response );
			return;
		}
		if ( ! headers_sent() ) {
			status_header( $response['status'] );
			nocache_headers();
			foreach ( $response['headers'] as $name => $value ) {
				foreach ( (array) $value as $line ) {
					$line = str_replace( array( "\r", "\n" ), '', (string) $line );
					header( $name . ': ' . $line, 'Set-Cookie' !== $name );
				}
			}
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, the policy's block page with its one placeholder escaped, or HTML built from escaped parts.
		exit;
	}

	/**
	 * A bug must never take the site down: allow the request and keep the error for Diagnostics.
	 *
	 * @param \Throwable $e Error.
	 * @return void
	 */
	private static function failed( $e ) {
		try {
			( new Recorder() )->error( 'evaluation failed: ' . get_class( $e ), Clock::time() );
		} catch ( \Throwable $inner ) {
			unset( $inner );
		}
	}
}
