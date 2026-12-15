<?php
/**
 * Confirms a search-engine crawler's identity by reverse and forward DNS.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * A user agent is a label anyone can type. "Googlebot" is believed only when the address resolves to a host
 * under Google's published domains and that host resolves back to the same address. The answer is cached
 * (12 hours when verified, 30 minutes when not, 1 minute when DNS gave no answer), and the lookup runs only when the rule in force would let
 * that crawler's category through, so ordinary visitors never cause a DNS query.
 */
final class Crawler_Verifier {

	/**
	 * Lookups for tests: [ 'reverse' => callable( ip ): string|false, 'forward' => callable( host ): string[] ].
	 *
	 * @var array|null
	 */
	public static $resolver = null;

	/**
	 * The category of a crawler whose claimed identity checks out, or null.
	 *
	 * @param string $user_agent User-Agent.
	 * @param string $ip         Client address.
	 * @return string|null
	 */
	public static function verify( $user_agent, $ip ) {
		$bot = Evaluator::identify_bot( $user_agent );
		if ( null === $bot || ! $bot['verifyDomains'] || ! is_string( $ip ) || '' === $ip ) {
			return null;
		}
		/**
		 * Whether to verify declared crawlers by DNS. Return false where outbound DNS is slow or unavailable;
		 * declared crawlers are then treated as unverified visitors.
		 *
		 * @param bool $verify Default true.
		 */
		if ( ! apply_filters( 'ziplogger_agents_verify_crawlers', true ) ) {
			return null;
		}
		$addr = Evaluator::to_v4_if_mapped( Evaluator::parse_ip( $ip ) );
		if ( null === $addr ) {
			return null;
		}
		$cache_key = 'ziplogger_bpc_' . md5( $bot['name'] . '|' . bin2hex( $addr ) );
		$hit       = get_transient( $cache_key );
		if ( is_array( $hit ) && array_key_exists( 'c', $hit ) ) {
			return is_string( $hit['c'] ) ? $hit['c'] : null;
		}
		$category = null;
		$answered = false;
		try {
			$plain = inet_ntop( $addr );
			$host  = self::reverse( (string) $plain );
			$host  = is_string( $host ) ? strtolower( rtrim( $host, '.' ) ) : '';
			if ( '' !== $host && $host !== $plain ) {
				$answered = true;
				foreach ( $bot['verifyDomains'] as $domain ) {
					if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
						$addresses = self::forward( $host );
						$answered  = (bool) $addresses;
						foreach ( $addresses as $a ) {
							$back = Evaluator::to_v4_if_mapped( Evaluator::parse_ip( $a ) );
							if ( null !== $back && $back === $addr ) {
								$category = $bot['category'];
								break 2;
							}
						}
						break;
					}
				}
			}
		} catch ( \Throwable $e ) {
			$category = null;
			$answered = false;
		}
		$unverified = $answered ? 30 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS;
		set_transient( $cache_key, array( 'c' => $category ), null !== $category ? 12 * HOUR_IN_SECONDS : $unverified );
		return $category;
	}

	/**
	 * Reverse lookup.
	 *
	 * @param string $ip Address.
	 * @return string|false
	 */
	private static function reverse( $ip ) {
		if ( is_array( self::$resolver ) && isset( self::$resolver['reverse'] ) ) {
			return call_user_func( self::$resolver['reverse'], $ip );
		}
		return gethostbyaddr( $ip );
	}

	/**
	 * Forward lookup: every A and AAAA address of a host.
	 *
	 * @param string $host Host.
	 * @return string[]
	 */
	private static function forward( $host ) {
		if ( is_array( self::$resolver ) && isset( self::$resolver['forward'] ) ) {
			return (array) call_user_func( self::$resolver['forward'], $host );
		}
		$out = array();
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is an unverified crawler, not a warning.
			foreach ( is_array( $records ) ? $records : array() as $r ) {
				if ( isset( $r['ip'] ) ) {
					$out[] = $r['ip'];
				} elseif ( isset( $r['ipv6'] ) ) {
					$out[] = $r['ipv6'];
				}
			}
		}
		if ( ! $out ) {
			$v4  = gethostbynamel( $host );
			$out = is_array( $v4 ) ? $v4 : array();
		}
		return $out;
	}
}
