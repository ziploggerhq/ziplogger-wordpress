<?php
/**
 * Verification tokens: ES256 JWS of type "zlbv", issued by ZipLogger, checked locally.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * A token proves that ZipLogger classified one browser (bound by a hash of its User-Agent) as a person or a
 * bot. It is checked against the public P-256 keys in the site's protection policy with PHP's OpenSSL
 * extension; nothing on the request path asks ZipLogger. Without OpenSSL no token can be checked, and the
 * guard treats verification as unavailable (the fail mode applies).
 *
 * Status names (shared with the Node and .NET implementations): missing, valid, malformed, bad_signature,
 * unknown_key, expired, not_yet_valid, wrong_tenant, wrong_site, wrong_session, wrong_browser, revoked.
 */
final class Token {

	const ISSUER       = 'ziplogger';
	const TYPE         = 'zlbv';
	const SKEW_SECONDS = 60;
	const MAX_LENGTH   = 2048;

	/**
	 * DER prefix of a SubjectPublicKeyInfo for an uncompressed P-256 point (id-ecPublicKey, prime256v1).
	 */
	const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/**
	 * Public keys already parsed in this request, by kid and coordinates.
	 *
	 * @var array<string,mixed>
	 */
	private static $keys = array();

	/**
	 * Whether tokens can be verified on this server at all.
	 *
	 * @return bool
	 */
	public static function crypto_available() {
		return function_exists( 'openssl_verify' ) && function_exists( 'openssl_pkey_get_public' ) && defined( 'OPENSSL_ALGO_SHA256' );
	}

	/**
	 * The token's browser binding: the first 16 bytes of SHA-256 of the User-Agent, base64url.
	 *
	 * @param mixed $user_agent User-Agent (null counts as empty).
	 * @return string
	 */
	public static function hash_user_agent( $user_agent ) {
		return self::b64url( substr( hash( 'sha256', is_scalar( $user_agent ) ? (string) $user_agent : '', true ), 0, 16 ) );
	}

	/**
	 * Validate a token against a policy and the request it came with. Never throws.
	 *
	 * @param mixed       $token      Token.
	 * @param array       $policy     Policy (keys, tenant, site, revocations).
	 * @param mixed       $user_agent The request's User-Agent.
	 * @param string|null $session_id Session the token must belong to (header tokens: '' when none was sent), or null for unbound cookie tokens.
	 * @param int         $now        Unix time.
	 * @return array{status:string,claims:array|null}
	 */
	public static function validate( $token, array $policy, $user_agent, $session_id, $now ) {
		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			return self::result( 'missing' );
		}
		if ( strlen( $token ) > self::MAX_LENGTH ) {
			return self::result( 'malformed' );
		}
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) ) {
			return self::result( 'malformed' );
		}

		$header_json = self::from_b64url( $parts[0] );
		$header      = null === $header_json ? null : json_decode( $header_json );
		if ( ! $header instanceof \stdClass ) {
			return self::result( 'malformed' );
		}
		// Only ES256: "none", HS256 with the public key as a secret and every other confusion stop here.
		if ( ! isset( $header->alg ) || 'ES256' !== $header->alg || ! isset( $header->typ ) || self::TYPE !== $header->typ ) {
			return self::result( 'malformed' );
		}
		if ( property_exists( $header, 'kid' ) && null !== $header->kid && ! is_string( $header->kid ) ) {
			return self::result( 'malformed' );
		}
		$kid = property_exists( $header, 'kid' ) ? $header->kid : null;

		$key = null;
		if ( null !== $kid && isset( $policy['keys'] ) && is_array( $policy['keys'] ) ) {
			foreach ( $policy['keys'] as $k ) {
				if ( is_array( $k ) && isset( $k['kid'] ) && $k['kid'] === $kid ) {
					$key = $k;
					break;
				}
			}
		}
		if ( null === $key ) {
			return self::result( 'unknown_key' );
		}

		$signature = self::from_b64url( $parts[2] );
		if ( null === $signature ) {
			return self::result( 'malformed' );
		}
		if ( 64 !== strlen( $signature ) ) {
			return self::result( 'bad_signature' );
		}
		if ( ! self::verify( $parts[0] . '.' . $parts[1], $signature, $key ) ) {
			return self::result( 'bad_signature' );
		}

		$claims_json = self::from_b64url( $parts[1] );
		$c           = null === $claims_json ? null : self::read_claims( $claims_json );
		if ( null === $c ) {
			return self::result( 'malformed' );
		}
		if ( self::ISSUER !== $c['issuer'] || 1 !== $c['version'] ) {
			return self::result( 'malformed' );
		}

		$now = (int) $now;
		if ( $c['expiresAt'] + self::SKEW_SECONDS < $now ) {
			return self::result( 'expired', $c );
		}
		if ( $c['issuedAt'] - self::SKEW_SECONDS > $now ) {
			return self::result( 'not_yet_valid', $c );
		}
		if ( ! hash_equals( self::text( isset( $policy['tenant'] ) ? $policy['tenant'] : '' ), self::text( $c['tenant'] ) ) ) {
			return self::result( 'wrong_tenant', $c );
		}
		if ( ! hash_equals( self::text( isset( $policy['site'] ) ? $policy['site'] : '' ), self::text( $c['site'] ) ) ) {
			return self::result( 'wrong_site', $c );
		}
		if ( ! empty( $policy['revokedBefore'] ) && is_string( $policy['revokedBefore'] ) ) {
			$before = self::parse_time( $policy['revokedBefore'] );
			if ( null !== $before && $c['issuedAt'] < $before ) {
				return self::result( 'revoked', $c );
			}
		}
		if ( isset( $policy['revokedTokenIds'] ) && is_array( $policy['revokedTokenIds'] ) && in_array( $c['id'], $policy['revokedTokenIds'], true ) ) {
			return self::result( 'revoked', $c );
		}
		if ( ! hash_equals( self::hash_user_agent( $user_agent ), self::text( $c['userAgentHash'] ) ) ) {
			return self::result( 'wrong_browser', $c );
		}
		// Header tokens are bound to the session the SDK names ('' when it names none, which cannot match);
		// null means unbound (a cookie token from the hosted verification page).
		if ( null !== $session_id && ( '' === (string) $session_id || ! hash_equals( (string) $session_id, self::text( $c['session'] ) ) ) ) {
			return self::result( 'wrong_session', $c );
		}
		return self::result( 'valid', $c );
	}

	/**
	 * Check an ES256 signature (raw r||s) with a P-256 key given as JWK coordinates.
	 *
	 * @param string $data      Signed bytes (header.payload).
	 * @param string $signature 64 raw bytes.
	 * @param array  $key       kid, x, y.
	 * @return bool
	 */
	private static function verify( $data, $signature, array $key ) {
		if ( ! self::crypto_available() ) {
			return false;
		}
		$public = self::public_key( $key );
		if ( false === $public ) {
			return false;
		}
		$der = self::der_signature( $signature );
		try {
			return 1 === openssl_verify( $data, $der, $public, OPENSSL_ALGO_SHA256 );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The OpenSSL public key for a policy key, or false when the coordinates are not a P-256 point.
	 *
	 * @param array $key kid, x, y.
	 * @return mixed
	 */
	private static function public_key( array $key ) {
		$x  = isset( $key['x'] ) && is_string( $key['x'] ) ? $key['x'] : '';
		$y  = isset( $key['y'] ) && is_string( $key['y'] ) ? $key['y'] : '';
		$id = ( isset( $key['kid'] ) && is_string( $key['kid'] ) ? $key['kid'] : '' ) . ':' . $x . ':' . $y;
		if ( array_key_exists( $id, self::$keys ) ) {
			return self::$keys[ $id ];
		}
		$xb = self::from_b64url( $x );
		$yb = self::from_b64url( $y );
		$pk = false;
		if ( null !== $xb && null !== $yb && 32 === strlen( $xb ) && 32 === strlen( $yb ) ) {
			$der = hex2bin( self::P256_SPKI_PREFIX ) . "\x04" . $xb . $yb;
			$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM encoding of a public key.
			try {
				$pk = @openssl_pkey_get_public( $pem ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid point is a normal "bad signature" outcome, not a warning.
			} catch ( \Throwable $e ) {
				$pk = false;
			}
		}
		if ( count( self::$keys ) > 64 ) {
			self::$keys = array();
		}
		self::$keys[ $id ] = $pk;
		return $pk;
	}

	/**
	 * Raw r||s (32 + 32 bytes) to the DER SEQUENCE OpenSSL expects.
	 *
	 * @param string $raw 64 bytes.
	 * @return string
	 */
	public static function der_signature( $raw ) {
		$int  = static function ( $bytes ) {
			$bytes = ltrim( $bytes, "\0" );
			if ( '' === $bytes ) {
				$bytes = "\0";
			}
			if ( ord( $bytes[0] ) > 0x7f ) {
				$bytes = "\0" . $bytes;
			}
			return "\x02" . chr( strlen( $bytes ) ) . $bytes;
		};
		$body = $int( substr( $raw, 0, 32 ) ) . $int( substr( $raw, 32, 32 ) );
		return "\x30" . chr( strlen( $body ) ) . $body;
	}

	/**
	 * Parse and type-check the claims. Null when any claim has the wrong type.
	 *
	 * @param string $json Claims JSON.
	 * @return array|null
	 */
	private static function read_claims( $json ) {
		$c = json_decode( $json );
		if ( ! $c instanceof \stdClass ) {
			return null;
		}
		foreach ( array( 'iss', 'tid', 'site', 'sid', 'cls', 'cat', 'uah', 'jti' ) as $f ) {
			if ( property_exists( $c, $f ) && null !== $c->$f && ! is_string( $c->$f ) ) {
				return null;
			}
		}
		foreach ( array( 'v', 'iat', 'exp' ) as $f ) {
			if ( property_exists( $c, $f ) && ! self::is_integer_number( $c->$f ) ) {
				return null;
			}
		}
		if ( property_exists( $c, 'hs' ) && ! is_int( $c->hs ) && ! is_float( $c->hs ) ) {
			return null;
		}
		$get = static function ( $f ) use ( $c ) {
			return property_exists( $c, $f ) ? $c->$f : null;
		};
		return array(
			'version'        => property_exists( $c, 'v' ) ? (int) $c->v : 1,
			'issuer'         => property_exists( $c, 'iss' ) ? $c->iss : self::ISSUER,
			'tenant'         => null === $get( 'tid' ) ? '' : $c->tid,
			'site'           => null === $get( 'site' ) ? '' : $c->site,
			'session'        => null === $get( 'sid' ) ? '' : $c->sid,
			'classification' => property_exists( $c, 'cls' ) ? $c->cls : 'unknown',
			'humanScore'     => property_exists( $c, 'hs' ) ? (float) $c->hs : 0.0,
			'category'       => $get( 'cat' ),
			'userAgentHash'  => null === $get( 'uah' ) ? '' : $c->uah,
			'issuedAt'       => property_exists( $c, 'iat' ) ? (int) $c->iat : 0,
			'expiresAt'      => property_exists( $c, 'exp' ) ? (int) $c->exp : 0,
			'id'             => null === $get( 'jti' ) ? '' : $c->jti,
		);
	}

	/**
	 * A JSON number with no fractional part (JavaScript's Number.isInteger()).
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private static function is_integer_number( $v ) {
		return is_int( $v ) || ( is_float( $v ) && is_finite( $v ) && floor( $v ) === $v );
	}

	/**
	 * Strict base64url: only the URL alphabet, no padding, no impossible length. Null when invalid.
	 *
	 * @param mixed $s Text.
	 * @return string|null
	 */
	public static function from_b64url( $s ) {
		if ( ! is_string( $s ) || 1 !== preg_match( '/^[A-Za-z0-9_-]*$/', $s ) || 1 === strlen( $s ) % 4 ) {
			return null;
		}
		$pad = strlen( $s ) % 4;
		$b64 = strtr( $s, '-_', '+/' ) . ( $pad ? str_repeat( '=', 4 - $pad ) : '' );
		$out = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWS segments are base64url by definition.
		return false === $out ? null : $out;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function b64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of a hash.
	}

	/**
	 * Unix seconds of an ISO-8601 time (fractional seconds of any length allowed), or null.
	 *
	 * @param string $iso Time.
	 * @return int|null
	 */
	public static function parse_time( $iso ) {
		$clean = preg_replace( '/(\d{2}:\d{2}:\d{2})\.\d+/', '$1', trim( (string) $iso ) );
		$t     = strtotime( (string) $clean );
		return false === $t ? null : (int) $t;
	}

	/**
	 * A claim or policy value as a string for constant-time comparison.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function text( $v ) {
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * A validation result.
	 *
	 * @param string     $status Status.
	 * @param array|null $claims Claims.
	 * @return array{status:string,claims:array|null}
	 */
	private static function result( $status, $claims = null ) {
		return array(
			'status' => $status,
			'claims' => $claims,
		);
	}
}
