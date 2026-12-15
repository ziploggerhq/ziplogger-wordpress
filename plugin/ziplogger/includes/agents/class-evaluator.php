<?php
/**
 * The Bot Protection decision: path normalisation, patterns, declared bots, networks, rule choice.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * A port of ZipLogger's Node.js middleware (bot-protection.js) and its ASP.NET Core twin. The three
 * implementations pass the same conformance vectors (tests/fixtures/bot-protection-conformance.json), so a
 * rule written in ZipLogger's Bot Protection screen decides a request the same way on every stack.
 *
 * Everything here is pure: the same policy, request, clock and availability always give the same answer.
 * Nothing in this class touches WordPress, the network or the database.
 *
 * Arrays mirror the policy JSON (camelCase keys, as ZipLogger serves it). A decision is an array:
 * action (allow, challenge, block, unavailable), intended, rule (array or null), outcome (allowed, blocked,
 * challenged, unavailable, would_block, would_challenge), reason, tokenStatus, claims, normalizedPath.
 */
final class Evaluator {

	const POLICY_FORMAT = 1;

	/**
	 * Declared bots: name, user-agent token, category, domains its reverse DNS must end in to be verified.
	 * The same list, in the same order, as the Node and .NET implementations.
	 */
	const BOTS = array(
		array( 'Googlebot', 'Googlebot', 'search_engine', array( 'googlebot.com', 'google.com' ) ),
		array( 'Google-InspectionTool', 'Google-InspectionTool', 'search_engine', array( 'google.com' ) ),
		array( 'AdsBot-Google', 'AdsBot-Google', 'search_engine', array( 'google.com' ) ),
		array( 'Bingbot', 'bingbot', 'search_engine', array( 'search.msn.com' ) ),
		array( 'Applebot', 'Applebot', 'search_engine', array( 'applebot.apple.com' ) ),
		array( 'YandexBot', 'YandexBot', 'search_engine', array( 'yandex.ru', 'yandex.net', 'yandex.com' ) ),
		array( 'Baiduspider', 'Baiduspider', 'search_engine', array( 'baidu.com', 'baidu.jp' ) ),
		array( 'Yahoo Slurp', 'Slurp', 'search_engine', array( 'crawl.yahoo.net' ) ),
		array( 'DuckDuckBot', 'DuckDuckBot', 'search_engine', array() ),
		array( 'PetalBot', 'PetalBot', 'search_engine', array( 'petalsearch.com' ) ),
		array( 'SeznamBot', 'SeznamBot', 'search_engine', array( 'seznam.cz' ) ),
		array( 'GPTBot', 'GPTBot', 'ai_crawler', array() ),
		array( 'OAI-SearchBot', 'OAI-SearchBot', 'ai_crawler', array() ),
		array( 'ChatGPT-User', 'ChatGPT-User', 'ai_crawler', array() ),
		array( 'ClaudeBot', 'ClaudeBot', 'ai_crawler', array() ),
		array( 'Claude-User', 'Claude-User', 'ai_crawler', array() ),
		array( 'Claude-SearchBot', 'Claude-SearchBot', 'ai_crawler', array() ),
		array( 'anthropic-ai', 'anthropic-ai', 'ai_crawler', array() ),
		array( 'PerplexityBot', 'PerplexityBot', 'ai_crawler', array() ),
		array( 'Perplexity-User', 'Perplexity-User', 'ai_crawler', array() ),
		array( 'Amazonbot', 'Amazonbot', 'ai_crawler', array( 'crawl.amazonbot.amazon' ) ),
		array( 'CCBot', 'CCBot', 'ai_crawler', array() ),
		array( 'Bytespider', 'Bytespider', 'ai_crawler', array() ),
		array( 'Meta-ExternalAgent', 'meta-externalagent', 'ai_crawler', array() ),
		array( 'cohere-ai', 'cohere-ai', 'ai_crawler', array() ),
		array( 'Diffbot', 'Diffbot', 'ai_crawler', array() ),
		array( 'YouBot', 'YouBot', 'ai_crawler', array() ),
		array( 'UptimeRobot', 'UptimeRobot', 'monitoring', array() ),
		array( 'Pingdom', 'Pingdom', 'monitoring', array() ),
		array( 'StatusCake', 'StatusCake', 'monitoring', array() ),
		array( 'Site24x7', 'Site24x7', 'monitoring', array() ),
		array( 'Better Stack', 'Better Uptime', 'monitoring', array() ),
		array( 'Datadog Synthetics', 'DatadogSynthetics', 'monitoring', array() ),
		array( 'New Relic Synthetics', 'NewRelicSynthetics', 'monitoring', array() ),
		array( 'Checkly', 'Checkly', 'monitoring', array() ),
		array( 'ZipLogger Synthetics', 'ZipLogger-Synthetics', 'monitoring', array() ),
		array( 'Lighthouse', 'Lighthouse', 'monitoring', array() ),
		array( 'GTmetrix', 'GTmetrix', 'monitoring', array() ),
		array( 'Facebook preview', 'facebookexternalhit', 'link_preview', array() ),
		array( 'Twitterbot', 'Twitterbot', 'link_preview', array() ),
		array( 'LinkedInBot', 'LinkedInBot', 'link_preview', array() ),
		array( 'Slackbot', 'Slackbot', 'link_preview', array() ),
		array( 'Discordbot', 'Discordbot', 'link_preview', array() ),
		array( 'WhatsApp', 'WhatsApp/', 'link_preview', array() ),
		array( 'TelegramBot', 'TelegramBot', 'link_preview', array() ),
		array( 'Headless Chrome', 'HeadlessChrome', 'automated_browser', array() ),
		array( 'PhantomJS', 'PhantomJS', 'automated_browser', array() ),
		array( 'Scrapy', 'Scrapy', 'scraper', array() ),
		array( 'curl', 'curl/', 'scraper', array() ),
		array( 'Wget', 'Wget/', 'scraper', array() ),
		array( 'python-requests', 'python-requests', 'scraper', array() ),
		array( 'python-httpx', 'python-httpx', 'scraper', array() ),
		array( 'aiohttp', 'aiohttp', 'scraper', array() ),
		array( 'urllib', 'Python-urllib', 'scraper', array() ),
		array( 'Go http client', 'Go-http-client', 'scraper', array() ),
		array( 'Java http client', 'Java/', 'scraper', array() ),
		array( 'Apache HttpClient', 'Apache-HttpClient', 'scraper', array() ),
		array( 'OkHttp', 'okhttp', 'scraper', array() ),
		array( 'axios', 'axios/', 'scraper', array() ),
		array( 'node-fetch', 'node-fetch', 'scraper', array() ),
		array( 'undici', 'undici', 'scraper', array() ),
		array( 'libwww-perl', 'libwww-perl', 'scraper', array() ),
	);

	// ---------------------------------------------------------------------------------------------
	// Paths and patterns.

	/**
	 * Normalises a request path: decodes percent-encoded unreserved characters, keeps every other escape (an
	 * encoded slash is never a separator), lower-cases, turns "\" into "/", collapses repeated slashes,
	 * resolves "." and "..", drops the query string and a trailing slash. Never empty.
	 *
	 * @param mixed $path Raw path (may carry a query string).
	 * @return string
	 */
	public static function normalize_path( $path ) {
		$path = is_string( $path ) ? $path : '';
		if ( '' === $path ) {
			return '/';
		}
		$cut = strcspn( $path, '?#' );
		if ( $cut < strlen( $path ) ) {
			$path = substr( $path, 0, $cut );
		}
		$decoded = '';
		$len     = strlen( $path );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $path[ $i ];
			if ( '%' === $c && $i + 2 < $len && ctype_xdigit( $path[ $i + 1 ] ) && ctype_xdigit( $path[ $i + 2 ] ) ) {
				$ch = chr( hexdec( $path[ $i + 1 ] . $path[ $i + 2 ] ) );
				if ( 1 === preg_match( '/^[A-Za-z0-9\-._~]$/', $ch ) ) {
					$decoded .= strtolower( $ch );
				} else {
					$decoded .= '%' . strtolower( $path[ $i + 1 ] ) . strtolower( $path[ $i + 2 ] );
				}
				$i += 2;
				continue;
			}
			$decoded .= '\\' === $c ? '/' : $c;
		}
		$decoded  = self::lower( $decoded );
		$segments = array();
		foreach ( explode( '/', $decoded ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $seg;
		}
		return '/' . implode( '/', $segments );
	}

	/**
	 * Whether an already normalised path matches a rule pattern. "*" matches anything but "/", "**" matches
	 * anything, and "/x/*" and "/x/**" cover "/x" itself too.
	 *
	 * @param mixed  $pattern         Pattern.
	 * @param string $normalized_path Normalised path.
	 * @return bool
	 */
	public static function matches_pattern( $pattern, $normalized_path ) {
		$p = self::lower( is_scalar( $pattern ) ? (string) $pattern : '' );
		if ( strlen( $p ) > 1 && '/' === substr( $p, -1 ) && '*/' !== substr( $p, -2 ) ) {
			$p = rtrim( $p, '/' );
		}
		if ( '/**' === substr( $p, -3 ) || '/*' === substr( $p, -2 ) ) {
			$prefix = substr( $p, 0, (int) strrpos( $p, '/' ) );
			if ( '' === $prefix ) {
				return true;
			}
			if ( false === strpos( $prefix, '*' ) ) {
				return $normalized_path === $prefix || 0 === strpos( $normalized_path, $prefix . '/' );
			}
			return self::glob( $prefix, $normalized_path ) || self::glob_prefix( $prefix, $normalized_path );
		}
		return self::glob( $p, $normalized_path );
	}

	/**
	 * How specific a pattern is: its characters other than "*".
	 *
	 * @param string $pattern Pattern.
	 * @return int
	 */
	public static function specificity( $pattern ) {
		$rest = str_replace( '*', '', (string) $pattern );
		return function_exists( 'mb_strlen' ) && self::valid_utf8( $rest ) ? (int) mb_strlen( $rest, 'UTF-8' ) : strlen( $rest );
	}

	/**
	 * "*" matches anything but "/", "**" matches anything. Dynamic programming, no regex backtracking.
	 *
	 * @param string $pattern Pattern.
	 * @param string $text    Text.
	 * @return bool
	 */
	private static function glob( $pattern, $text ) {
		$row = self::glob_row( $pattern, $text );
		return $row[ strlen( $text ) ];
	}

	/**
	 * The final row of the matcher: row[j] says whether the whole pattern matches the first j characters.
	 *
	 * @param string $pattern Pattern.
	 * @param string $text    Text.
	 * @return bool[]
	 */
	private static function glob_row( $pattern, $text ) {
		$tokens = array();
		$plen   = strlen( $pattern );
		for ( $i = 0; $i < $plen; $i++ ) {
			if ( '*' === $pattern[ $i ] ) {
				if ( $i + 1 < $plen && '*' === $pattern[ $i + 1 ] ) {
					$tokens[] = '**';
					++$i;
				} else {
					$tokens[] = '*';
				}
			} else {
				$tokens[] = $pattern[ $i ];
			}
		}
		$n       = strlen( $text );
		$prev    = array_fill( 0, $n + 1, false );
		$prev[0] = true;
		foreach ( $tokens as $t ) {
			$cur = array_fill( 0, $n + 1, false );
			if ( '**' === $t ) {
				for ( $j = 0; $j <= $n; $j++ ) {
					$cur[ $j ] = $prev[ $j ] || ( $j > 0 && $cur[ $j - 1 ] );
				}
			} elseif ( '*' === $t ) {
				for ( $j = 0; $j <= $n; $j++ ) {
					$cur[ $j ] = $prev[ $j ] || ( $j > 0 && '/' !== $text[ $j - 1 ] && $cur[ $j - 1 ] );
				}
			} else {
				for ( $j = 1; $j <= $n; $j++ ) {
					$cur[ $j ] = $prev[ $j - 1 ] && $text[ $j - 1 ] === $t;
				}
			}
			$prev = $cur;
		}
		return $prev;
	}

	/**
	 * Whether a prefix pattern matches the path up to one of its slashes (or the whole path).
	 *
	 * @param string $prefix Pattern prefix.
	 * @param string $path   Normalised path.
	 * @return bool
	 */
	private static function glob_prefix( $prefix, $path ) {
		// One pass, read at every '/': linear in the path, never one matcher run per segment.
		$row = self::glob_row( $prefix, $path );
		$len = strlen( $path );
		for ( $i = 1; $i < $len; $i++ ) {
			if ( '/' === $path[ $i ] && $row[ $i ] ) {
				return true;
			}
		}
		return $row[ $len ];
	}

	/**
	 * Lower-case like JavaScript's toLowerCase() for valid UTF-8; ASCII-only otherwise.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function lower( $s ) {
		if ( function_exists( 'mb_strtolower' ) && 1 === preg_match( '/[\x80-\xFF]/', $s ) && self::valid_utf8( $s ) ) {
			return mb_strtolower( $s, 'UTF-8' );
		}
		return strtolower( $s );
	}

	/**
	 * Whether a string is valid UTF-8.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	private static function valid_utf8( $s ) {
		return 1 === preg_match( '//u', $s );
	}

	// ---------------------------------------------------------------------------------------------
	// Declared bots.

	/**
	 * The bot a user agent names, if any. A user agent is a label, never proof.
	 *
	 * @param mixed $user_agent User-Agent header.
	 * @return array{name:string,token:string,category:string,verifyDomains:string[]}|null
	 */
	public static function identify_bot( $user_agent ) {
		if ( ! is_string( $user_agent ) || '' === trim( $user_agent ) ) {
			return null;
		}
		$ua = strtolower( $user_agent );
		foreach ( self::BOTS as $bot ) {
			if ( false !== strpos( $ua, strtolower( $bot[1] ) ) ) {
				return array(
					'name'          => $bot[0],
					'token'         => $bot[1],
					'category'      => $bot[2],
					'verifyDomains' => $bot[3],
				);
			}
		}
		return null;
	}

	// ---------------------------------------------------------------------------------------------
	// IP networks.

	/**
	 * An address as packed bytes (4 or 16), or null. Accepts brackets and an IPv6 zone.
	 *
	 * @param mixed $text Address.
	 * @return string|null
	 */
	public static function parse_ip( $text ) {
		if ( ! is_string( $text ) ) {
			return null;
		}
		$s = trim( $text );
		if ( strlen( $s ) > 1 && '[' === $s[0] && ']' === substr( $s, -1 ) ) {
			$s = substr( $s, 1, -1 );
		}
		$zone = strpos( $s, '%' );
		if ( false !== $zone ) {
			$s = substr( $s, 0, $zone );
		}
		if ( '' === $s || false === filter_var( $s, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$packed = @inet_pton( $s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validated above; a warning here would only repeat that.
		return is_string( $packed ) && ( 4 === strlen( $packed ) || 16 === strlen( $packed ) ) ? $packed : null;
	}

	/**
	 * The IPv4 address inside an IPv4-mapped IPv6 address, else the address itself.
	 *
	 * @param string|null $bytes Packed address.
	 * @return string|null
	 */
	public static function to_v4_if_mapped( $bytes ) {
		if ( is_string( $bytes ) && 16 === strlen( $bytes ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bytes, 0, 12 ) ) {
			return substr( $bytes, 12 );
		}
		return $bytes;
	}

	/**
	 * Whether an address is inside a network (IPv4 or IPv6; IPv4-mapped IPv6 compares as IPv4).
	 *
	 * @param mixed $cidr Network, "203.0.113.0/24", "2001:db8::/32" or a single address.
	 * @param mixed $ip   Address.
	 * @return bool
	 */
	public static function cidr_contains( $cidr, $ip ) {
		if ( ! is_string( $cidr ) || '' === $cidr ) {
			return false;
		}
		$parts   = explode( '/', trim( $cidr ) );
		$network = self::parse_ip( $parts[0] );
		$addr    = self::parse_ip( $ip );
		if ( null === $network || null === $addr ) {
			return false;
		}
		$max    = strlen( $network ) * 8;
		$prefix = $max;
		if ( 2 === count( $parts ) ) {
			if ( 1 !== preg_match( '/^\d+$/', $parts[1] ) ) {
				return false;
			}
			$prefix = (int) $parts[1];
			if ( $prefix < 0 || $prefix > $max ) {
				return false;
			}
		} elseif ( 1 !== count( $parts ) ) {
			return false;
		}
		$addr = self::to_v4_if_mapped( $addr );
		if ( 16 === strlen( $network ) && 4 === strlen( (string) self::to_v4_if_mapped( $network ) ) ) {
			$network = self::to_v4_if_mapped( $network );
			$prefix  = max( 0, $prefix - 96 );
		}
		if ( strlen( $addr ) !== strlen( $network ) ) {
			return false;
		}
		$full = intdiv( $prefix, 8 );
		if ( 0 !== strncmp( $addr, $network, $full ) ) {
			return false;
		}
		$rest = $prefix % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $addr[ $full ] ) & $mask ) === ( ord( $network[ $full ] ) & $mask );
	}

	// ---------------------------------------------------------------------------------------------
	// The decision.

	/**
	 * Whether a rule is active (monitor or enforce).
	 *
	 * @param array $rule Rule.
	 * @return bool
	 */
	public static function is_active( array $rule ) {
		$mode = isset( $rule['mode'] ) ? $rule['mode'] : '';
		return 'monitor' === $mode || 'enforce' === $mode;
	}

	/**
	 * The rule that covers a request, or null: lowest priority, then most specific pattern, then the older rule.
	 *
	 * @param array  $policy          Policy.
	 * @param mixed  $method          HTTP method.
	 * @param string $normalized_path Normalised path.
	 * @return array|null
	 */
	public static function select_rule( array $policy, $method, $normalized_path ) {
		$best      = null;
		$best_spec = -1;
		$m         = strtoupper( is_string( $method ) && '' !== $method ? $method : 'GET' );
		$rules     = isset( $policy['rules'] ) && is_array( $policy['rules'] ) ? $policy['rules'] : array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ! self::is_active( $rule ) ) {
				continue;
			}
			$methods = self::strings( isset( $rule['methods'] ) ? $rule['methods'] : array() );
			if ( $methods ) {
				$hit = false;
				foreach ( $methods as $x ) {
					$x = strtoupper( $x );
					// A rule for GET also covers HEAD (the same page without its body).
					if ( $x === $m || ( 'HEAD' === $m && 'GET' === $x ) ) {
						$hit = true;
						break;
					}
				}
				if ( ! $hit ) {
					continue;
				}
			}
			$patterns = self::strings( isset( $rule['patterns'] ) ? $rule['patterns'] : array() );
			if ( isset( $rule['scope'] ) && 'website' === $rule['scope'] && ! $patterns ) {
				$patterns = array( '/**' );
			}
			$spec = -1;
			foreach ( $patterns as $p ) {
				if ( self::matches_pattern( $p, $normalized_path ) ) {
					$spec = max( $spec, self::specificity( $p ) );
				}
			}
			if ( $spec < 0 ) {
				continue;
			}
			foreach ( self::strings( isset( $rule['exclusions'] ) ? $rule['exclusions'] : array() ) as $x ) {
				if ( self::matches_pattern( $x, $normalized_path ) ) {
					continue 2;
				}
			}
			$priority      = (float) self::num( $rule, 'priority', 100 );
			$best_priority = null === $best ? 0.0 : (float) self::num( $best, 'priority', 100 );
			if ( null === $best || $priority < $best_priority
				|| ( $priority === $best_priority && $spec > $best_spec )
				|| ( $priority === $best_priority && $spec === $best_spec && (float) self::num( $rule, 'order', 0 ) < (float) self::num( $best, 'order', 0 ) ) ) {
				$best      = $rule;
				$best_spec = $spec;
			}
		}
		return $best;
	}

	/**
	 * Whether the request is the customer's own declared automation (a shared secret, or a network plus an
	 * optional user-agent condition).
	 *
	 * @param array $policy  Policy.
	 * @param array $request Request.
	 * @return bool
	 */
	public static function is_trusted_automation( array $policy, array $request ) {
		$list   = isset( $policy['trustedAutomation'] ) && is_array( $policy['trustedAutomation'] ) ? $policy['trustedAutomation'] : array();
		$secret = isset( $request['automationSecret'] ) && is_string( $request['automationSecret'] ) ? $request['automationSecret'] : '';
		$ip     = isset( $request['clientIp'] ) && is_string( $request['clientIp'] ) ? $request['clientIp'] : '';
		$ua     = isset( $request['userAgent'] ) && is_string( $request['userAgent'] ) ? $request['userAgent'] : '';
		foreach ( $list as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			if ( ! empty( $t['secretHash'] ) && is_string( $t['secretHash'] ) && '' !== $secret ) {
				if ( hash_equals( strtolower( $t['secretHash'] ), hash( 'sha256', $secret ) ) ) {
					return true;
				}
			}
			$cidrs = self::strings( isset( $t['cidrs'] ) ? $t['cidrs'] : array() );
			if ( $cidrs && '' !== $ip ) {
				foreach ( $cidrs as $c ) {
					if ( self::cidr_contains( $c, $ip ) ) {
						$needle = isset( $t['userAgentContains'] ) && is_string( $t['userAgentContains'] ) ? $t['userAgentContains'] : '';
						if ( '' === $needle || false !== strpos( strtolower( $ua ), strtolower( $needle ) ) ) {
							return true;
						}
						break;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Decides one request.
	 *
	 * @param array       $policy                    Policy.
	 * @param array       $request                   method, path, userAgent, clientIp, token, sessionId, automationSecret.
	 * @param int         $now                       Unix time (seconds).
	 * @param bool        $verification_available    Whether ZipLogger was reached recently.
	 * @param string|null $verified_crawler_category Category of a crawler verified by DNS, or null.
	 * @return array Decision.
	 */
	public static function evaluate( array $policy, array $request, $now, $verification_available = true, $verified_crawler_category = null ) {
		$path = self::normalize_path( isset( $request['path'] ) ? $request['path'] : '/' );
		if ( empty( $policy['enabled'] ) ) {
			return self::allow( $path, null, 'protection_off' );
		}
		foreach ( self::strings( isset( $policy['exclusions'] ) ? $policy['exclusions'] : array() ) as $x ) {
			if ( self::matches_pattern( $x, $path ) ) {
				return self::allow( $path, null, 'excluded' );
			}
		}
		$rule = self::select_rule( $policy, isset( $request['method'] ) ? $request['method'] : 'GET', $path );
		if ( null === $rule ) {
			return self::allow( $path, null, 'no_rule' );
		}
		if ( self::is_trusted_automation( $policy, $request ) ) {
			return self::allow( $path, $rule, 'trusted_automation' );
		}
		$allow_categories = self::strings( isset( $rule['allowCategories'] ) ? $rule['allowCategories'] : array() );
		if ( $allow_categories && is_string( $verified_crawler_category ) && '' !== $verified_crawler_category && in_array( $verified_crawler_category, $allow_categories, true ) ) {
			return self::allow( $path, $rule, 'verified_crawler' );
		}

		$checked = Token::validate(
			isset( $request['token'] ) ? $request['token'] : null,
			$policy,
			isset( $request['userAgent'] ) ? $request['userAgent'] : null,
			isset( $request['sessionId'] ) ? $request['sessionId'] : null,
			$now
		);
		$status  = $checked['status'];
		$claims  = $checked['claims'];
		if ( 'valid' === $status && is_array( $claims ) ) {
			$human_threshold = self::num( $rule, 'humanThreshold', 0.85 );
			$bot_threshold   = self::num( $rule, 'botThreshold', 0.85 );
			if ( 'human' === $claims['classification'] && $claims['humanScore'] >= $human_threshold ) {
				return self::finish( $path, $rule, 'allow', 'verified_human', $status, $claims );
			}
			if ( 'bot' === $claims['classification'] && 1 - $claims['humanScore'] >= $bot_threshold ) {
				return self::finish( $path, $rule, 'block', 'bot', $status, $claims );
			}
			$intended = self::unknown_action( $rule );
			$reason   = 'below_threshold';
		} else {
			if ( 'missing' === $status ) {
				$reason = 'unverified';
			} elseif ( 'expired' === $status ) {
				$reason = 'expired_token';
			} else {
				$reason = 'invalid_token';
			}
			$intended = self::unknown_action( $rule );
		}
		if ( 'allow' !== $intended && ! $verification_available ) {
			return isset( $rule['failMode'] ) && 'closed' === $rule['failMode']
				? self::finish( $path, $rule, 'unavailable', 'fail_closed', $status, $claims )
				: self::finish( $path, $rule, 'allow', 'fail_open', $status, $claims );
		}
		return self::finish( $path, $rule, $intended, $reason, $status, $claims );
	}

	/**
	 * What a rule does with a visitor it cannot vouch for.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	private static function unknown_action( array $rule ) {
		$policy = isset( $rule['unknownPolicy'] ) ? $rule['unknownPolicy'] : '';
		if ( 'allow' === $policy ) {
			return 'allow';
		}
		if ( 'block' === $policy ) {
			return 'block';
		}
		return 'challenge';
	}

	/**
	 * An allowed decision before any token was looked at.
	 *
	 * @param string     $path   Normalised path.
	 * @param array|null $rule   Rule.
	 * @param string     $reason Reason.
	 * @return array
	 */
	private static function allow( $path, $rule, $reason ) {
		return array(
			'action'         => 'allow',
			'intended'       => 'allow',
			'rule'           => $rule,
			'outcome'        => 'allowed',
			'reason'         => $reason,
			'tokenStatus'    => 'missing',
			'claims'         => null,
			'normalizedPath' => $path,
		);
	}

	/**
	 * A decision: Monitor mode never acts, it only says what it would have done.
	 *
	 * @param string     $path     Normalised path.
	 * @param array      $rule     Rule.
	 * @param string     $intended allow, block, challenge or unavailable.
	 * @param string     $reason   Reason.
	 * @param string     $status   Token status.
	 * @param array|null $claims   Claims.
	 * @return array
	 */
	public static function finish( $path, array $rule, $intended, $reason, $status, $claims ) {
		$enforce = isset( $rule['mode'] ) && 'enforce' === $rule['mode'];
		$action  = $enforce ? $intended : 'allow';
		$outcome = 'allowed';
		if ( 'block' === $intended ) {
			$outcome = $enforce ? 'blocked' : 'would_block';
		} elseif ( 'challenge' === $intended ) {
			$outcome = $enforce ? 'challenged' : 'would_challenge';
		} elseif ( 'unavailable' === $intended ) {
			$outcome = $enforce ? 'unavailable' : 'would_block';
		}
		return array(
			'action'         => $action,
			'intended'       => $intended,
			'rule'           => $rule,
			'outcome'        => $outcome,
			'reason'         => $reason,
			'tokenStatus'    => $status,
			'claims'         => $claims,
			'normalizedPath' => $path,
		);
	}

	/**
	 * A numeric field of a rule (JSON numbers decode as int or float).
	 *
	 * @param array     $a        Array.
	 * @param string    $key      Key.
	 * @param int|float $fallback Default.
	 * @return int|float
	 */
	private static function num( array $a, $key, $fallback ) {
		return isset( $a[ $key ] ) && ( is_int( $a[ $key ] ) || is_float( $a[ $key ] ) ) ? $a[ $key ] : $fallback;
	}

	/**
	 * The string items of a JSON list.
	 *
	 * @param mixed $values List.
	 * @return string[]
	 */
	public static function strings( $values ) {
		if ( ! is_array( $values ) ) {
			return array();
		}
		$out = array();
		foreach ( $values as $item ) {
			if ( is_string( $item ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}
}
