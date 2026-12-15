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

	/**
	 * How much of a path is read (query string not counted). A longer one is not matched against patterns: it is never
	 * excluded and every rule applies to it.
	 */
	const MAX_PATH_LENGTH = 2048;

	/** One well-formed UTF-8 sequence of two to four bytes. */
	const UTF8_SEQUENCE = '/\G(?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})/';

	// ---------------------------------------------------------------------------------------------
	// Paths and patterns.

	/**
	 * The canonical reading of a path: what is recorded and reported. Never empty.
	 *
	 * @param mixed $path Raw path (may carry a query string).
	 * @return string
	 */
	public static function normalize_path( $path ) {
		return self::path_views( array( $path ) )['all'][0];
	}

	/**
	 * Every distinct reading of a request's path, the canonical one first.
	 *
	 * The plugin cannot know how every layer of the site reads an unusual path: whether "%2F" separates segments,
	 * whether ".." is resolved, whether ";x=1" is dropped, whether "\" is a slash, whether "#" ends the path. Each
	 * choice is a reading. A rule applies when it matches any reading; an exclusion only when it covers every one,
	 * so writing a path differently can only bring a request under more protection. An ordinary path has one reading.
	 *
	 * @param array $targets The raw request target, and the same path as other layers see it.
	 * @return array{all:string[],truncated:bool} truncated: a path was longer than MAX_PATH_LENGTH.
	 */
	public static function path_views( array $targets ) {
		$all       = array();
		$truncated = false;
		foreach ( $targets as $target ) {
			if ( ! is_string( $target ) ) {
				continue;
			}
			$path = self::path_of( $target );
			if ( strlen( $path ) > self::MAX_PATH_LENGTH ) {
				$truncated = true;
				$path      = substr( $path, 0, self::MAX_PATH_LENGTH );
			}
			// A choice is only tried when the path has the character it is about: otherwise both give the same reading.
			$choices = array( array() );
			foreach ( array( '/#/', '/;|%3b/i', '/\\\\|%5c/i', '/\.|%2e/i', '/%(?:2f|5c|25)/i', '/[\x00-\x1F\x7F]|%(?:[01][0-9a-f]|7f)/i' ) as $about ) {
				$next = array();
				foreach ( $choices as $choice ) {
					$next[] = array_merge( $choice, array( true ) );
					if ( 1 === preg_match( $about, $path ) ) {
						$next[] = array_merge( $choice, array( false ) );
					}
				}
				$choices = $next;
			}
			foreach ( $choices as $choice ) {
				$view = self::path_view( $path, $choice );
				if ( ! in_array( $view, $all, true ) ) {
					$all[] = $view;
				}
			}
		}
		return array(
			'all'       => $all ? $all : array( '/' ),
			'truncated' => $truncated,
		);
	}

	/**
	 * The path of a request target, without scheme, host and query string. Starts with a slash or backslash.
	 *
	 * @param string $target Request target ("/path?query", or "http://host/path" as a proxy is sent it).
	 * @return string
	 */
	private static function path_of( $target ) {
		$path = (string) preg_replace( '~^[A-Za-z][A-Za-z0-9+.\-]*://[^/?#\\\\]*~', '', $target );
		if ( '' === $path || ( '/' !== $path[0] && '\\' !== $path[0] ) ) {
			$path = '/' . $path;
		}
		return substr( $path, 0, strcspn( $path, '?' ) );
	}

	/**
	 * The path below an index.php named in the URL: WordPress answers "/index.php/checkout/" as "/checkout/". Null when
	 * the URL does not name it.
	 *
	 * @param string $target      Request target.
	 * @param mixed  $script_name SCRIPT_NAME.
	 * @return string|null
	 */
	public static function below_index( $target, $script_name ) {
		if ( ! is_string( $script_name ) || 1 !== preg_match( '~^/(?:.*/)?index\.php$~iD', $script_name ) ) {
			return null;
		}
		$path = self::path_of( $target );
		$n    = strlen( $path );
		$at   = 0;
		foreach ( str_split( $script_name ) as $c ) {
			$escaped = $at + 2 < $n && '%' === $path[ $at ] && ctype_xdigit( substr( $path, $at + 1, 2 ) );
			$got     = $escaped ? chr( (int) hexdec( substr( $path, $at + 1, 2 ) ) ) : (string) substr( $path, $at, 1 );
			if ( 0 !== strcasecmp( $got, $c ) ) {
				return null;
			}
			$at += $escaped ? 3 : 1;
		}
		$rest = (string) substr( $path, $at );
		if ( '' !== $rest && '/' !== $rest[0] ) {
			return null;
		}
		return substr( $script_name, 0, (int) strrpos( $script_name, '/' ) ) . ( '' === $rest ? '/' : $rest );
	}

	/**
	 * One reading of a path.
	 *
	 * @param string $path   Path without its query string.
	 * @param bool[] $choice Six choices: "#" ends the path, parameters are kept, "\" separates, dot segments are
	 *                       resolved, encoded separators stay escapes, control characters stay escapes.
	 * @return string
	 */
	private static function path_view( $path, array $choice ) {
		list( $cut_fragment, $keep_parameters, $backslash_separates, $resolve_dots, $keep_separators, $keep_controls ) = $choice;
		$text = self::decode_path( $cut_fragment ? substr( $path, 0, strcspn( $path, '#' ) ) : $path, $keep_separators, $keep_controls, false );
		if ( $backslash_separates ) {
			$text = str_replace( '\\', '/', $text );
		}
		$segments = array();
		foreach ( explode( '/', $text ) as $seg ) {
			if ( ! $keep_parameters ) {
				$seg = (string) substr( $seg, 0, strcspn( $seg, ';' ) );
			}
			if ( '' === $seg || ( $resolve_dots && '.' === $seg ) ) {
				continue;
			}
			if ( $resolve_dots && '..' === $seg ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $seg;
		}
		return '/' . implode( '/', $segments );
	}

	/**
	 * Percent-decodes and lower-cases ASCII letters. Stays an escape (lower-case hex): a byte sequence that is not
	 * valid UTF-8, "%2F %5C %25" when $keep_separators, and "%2A" (a star is the wildcard only when written bare in a
	 * pattern; in a path it is "%2a"). A control character becomes an escape, or is dropped.
	 *
	 * @param string $text            Text.
	 * @param bool   $keep_separators Encoded separators stay escapes.
	 * @param bool   $keep_controls   Control characters stay escapes.
	 * @param bool   $is_pattern      The text is a rule pattern.
	 * @return string
	 */
	private static function decode_path( $text, $keep_separators, $keep_controls, $is_pattern ) {
		$out = preg_replace_callback(
			'/(?:%[0-9A-Fa-f]{2})++|[\x00-\x1F\x7F]|\*/',
			static function ( $m ) use ( $keep_separators, $keep_controls, $is_pattern ) {
				if ( '*' === $m[0] ) {
					return $is_pattern ? '*' : '%2a';
				}
				$bytes = '%' === $m[0][0] ? (string) hex2bin( str_replace( '%', '', $m[0] ) ) : $m[0];
				$n     = strlen( $bytes );
				$s     = '';
				for ( $i = 0; $i < $n; $i++ ) {
					$c = $bytes[ $i ];
					$o = ord( $c );
					if ( $o < 0x20 || 0x7F === $o ) {
						$s .= $keep_controls ? '%' . bin2hex( $c ) : '';
					} elseif ( $o < 0x80 ) {
						$s .= '*' === $c || ( $keep_separators && ( '/' === $c || '\\' === $c || '%' === $c ) ) ? '%' . bin2hex( $c ) : $c;
					} elseif ( 1 === preg_match( self::UTF8_SEQUENCE, $bytes, $u, 0, $i ) ) {
						$s .= $u[0];
						$i += strlen( $u[0] ) - 1;
					} else {
						$s .= '%' . bin2hex( $c );
					}
				}
				return $s;
			},
			$text
		);
		return strtr( (string) $out, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}

	/**
	 * Whether a pattern names a file type ("/**.js", "/static/*.css"): its last segment is only wildcards and
	 * extensions. As an exclusion it covers fetching such a file (GET, HEAD) and nothing else.
	 *
	 * @param mixed $pattern Pattern.
	 * @return bool
	 */
	public static function is_file_type( $pattern ) {
		$pattern = (string) $pattern;
		$slash   = strrpos( $pattern, '/' );
		return 1 === preg_match( '/\A\*+(?:\.[A-Za-z0-9]+)+\z/', false === $slash ? $pattern : (string) substr( $pattern, $slash + 1 ) );
	}

	/**
	 * Whether one of the exclusions covers one reading.
	 *
	 * @param string[] $exclusions Patterns.
	 * @param string[] $methods    Every method the request may be handled as.
	 * @param string   $view       Reading.
	 * @return bool
	 */
	public static function excluded( array $exclusions, array $methods, $view ) {
		$reads = ! array_diff( $methods, array( 'GET', 'HEAD' ) );
		foreach ( $exclusions as $x ) {
			if ( ( $reads || ! self::is_file_type( $x ) ) && self::matches_pattern( $x, $view ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the exclusions cover every reading of the path: only then is the request left alone.
	 *
	 * @param string[] $exclusions Patterns.
	 * @param string[] $methods    Every method the request may be handled as.
	 * @param array    $views      path_views().
	 * @return bool
	 */
	public static function wholly_excluded( array $exclusions, array $methods, array $views ) {
		if ( $views['truncated'] ) {
			return false;
		}
		foreach ( $views['all'] as $view ) {
			if ( ! self::excluded( $exclusions, $methods, $view ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether one reading of a path (path_views()) matches a rule pattern. "*" matches anything but "/", "**" matches
	 * anything, and "/x/*" and "/x/**" cover "/x" itself too.
	 *
	 * @param mixed  $pattern         Pattern.
	 * @param string $normalized_path Reading.
	 * @return bool
	 */
	public static function matches_pattern( $pattern, $normalized_path ) {
		// Compared the way a path is read: escapes decoded, ASCII letters lower-cased.
		$p = self::decode_path( is_scalar( $pattern ) ? (string) $pattern : '', true, true, true );
		if ( strlen( $p ) > 1 && '/' === substr( $p, -1 ) && '*/' !== substr( $p, -2 ) ) {
			$p = rtrim( $p, '/' );
		}
		$n = strlen( $normalized_path );
		if ( '/**' === substr( $p, -3 ) || '/*' === substr( $p, -2 ) ) {
			$prefix = (string) substr( $p, 0, (int) strrpos( $p, '/' ) );
			if ( '' === $prefix ) {
				return true;
			}
			if ( false === strpos( $prefix, '*' ) ) {
				return $normalized_path === $prefix || 0 === strpos( $normalized_path, $prefix . '/' );
			}
			// The prefix matches the path, or a leading run of its whole segments: one pass, read at each "/".
			$row = self::glob_row( $prefix, $normalized_path );
			$i   = strpos( $row, "\x01" );
			while ( false !== $i ) {
				if ( $i === $n || ( $i > 0 && '/' === $normalized_path[ $i ] ) ) {
					return true;
				}
				$i = strpos( $row, "\x01", $i + 1 );
			}
			return false;
		}
		// No wildcard: the pattern is the path. Otherwise the text before the first wildcard and after the last one must
		// be there: most patterns are told apart here, without the full comparison.
		$star = strpos( $p, '*' );
		if ( false === $star ) {
			return $p === $normalized_path;
		}
		$tail = (string) substr( $p, (int) strrpos( $p, '*' ) + 1 );
		if ( $n < $star + strlen( $tail ) || 0 !== strncmp( $normalized_path, $p, $star )
			|| ( '' !== $tail && substr( $normalized_path, -strlen( $tail ) ) !== $tail ) ) {
			return false;
		}
		return "\x01" === self::glob_row( $p, $normalized_path )[ $n ];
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
	 * "*" matches anything but "/", "**" matches anything. No regex, so no backtracking.
	 *
	 * Byte j of the answer is "\x01" when the whole pattern matches the first j bytes. A row is one string, so a
	 * character of the pattern costs one string operation instead of a loop over the path.
	 *
	 * @param string $pattern Pattern.
	 * @param string $text    Text.
	 * @return string
	 */
	private static function glob_row( $pattern, $text ) {
		$n     = strlen( $text );
		$none  = str_repeat( "\x00", $n + 1 );
		$row   = "\x01" . substr( $none, 1 );
		$masks = array();
		$plen  = strlen( $pattern );
		for ( $i = 0; $i < $plen; $i++ ) {
			$c = $pattern[ $i ];
			if ( '*' !== $c ) {
				if ( ! isset( $masks[ $c ] ) ) {
					$masks[ $c ] = self::mask( $c, $text );
				}
				$row = "\x00" . ( substr( $row, 0, $n ) & $masks[ $c ] );
			} elseif ( $i + 1 < $plen && '*' === $pattern[ $i + 1 ] ) {
				++$i;
				$first = (int) strpos( $row, "\x01" );
				$row   = substr( $none, 0, $first ) . str_repeat( "\x01", $n + 1 - $first );
			} else {
				// From each match up to the next slash.
				$next = '';
				$at   = 0;
				while ( $at <= $n ) {
					$from = strpos( $row, "\x01", $at );
					if ( false === $from ) {
						break;
					}
					$to    = strpos( $text, '/', $from );
					$to    = false === $to ? $n : $to;
					$next .= str_repeat( "\x00", $from - $at ) . str_repeat( "\x01", $to - $from + 1 );
					$at    = $to + 1;
				}
				$row = $next . str_repeat( "\x00", $n + 1 - $at );
			}
			if ( false === strpos( $row, "\x01" ) ) {
				return $none;
			}
		}
		return $row;
	}

	/**
	 * "\x01" where the text has the character, "\x00" elsewhere.
	 *
	 * @param string $c    One byte.
	 * @param string $text Text.
	 * @return string
	 */
	private static function mask( $c, $text ) {
		static $bytes = null;
		if ( null === $bytes ) {
			$bytes = implode( '', array_map( 'chr', range( 0, 255 ) ) );
		}
		$to              = str_repeat( "\x00", 256 );
		$to[ ord( $c ) ] = "\x01";
		return strtr( $text, $bytes, $to );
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
	 * The request's methods, upper-case, the real one first.
	 *
	 * @param mixed $method HTTP method.
	 * @param array $others Methods an override asks for.
	 * @return string[]
	 */
	public static function methods( $method, array $others = array() ) {
		$list = array( strtoupper( is_string( $method ) && '' !== $method ? $method : 'GET' ) );
		foreach ( self::strings( $others ) as $o ) {
			$o = strtoupper( $o );
			if ( '' !== $o && ! in_array( $o, $list, true ) ) {
				$list[] = $o;
			}
		}
		return $list;
	}

	/**
	 * Whether the rule's method list is empty or names one of the request's methods.
	 *
	 * @param array    $rule    Rule.
	 * @param string[] $methods Methods.
	 * @return bool
	 */
	private static function covers( array $rule, array $methods ) {
		$listed = self::strings( isset( $rule['methods'] ) ? $rule['methods'] : array() );
		foreach ( $listed as $x ) {
			$x = strtoupper( $x );
			// A rule for GET also covers HEAD (the same page without its body).
			if ( in_array( $x, $methods, true ) || ( 'GET' === $x && in_array( 'HEAD', $methods, true ) ) ) {
				return true;
			}
		}
		return ! $listed;
	}

	/**
	 * The rule that covers one reading of a path (path_views()), or null: lowest priority, then most specific pattern,
	 * then the older rule.
	 *
	 * @param array  $policy          Policy.
	 * @param mixed  $method          HTTP method, or the list of methods the request may be handled as (methods()).
	 * @param string $normalized_path Reading.
	 * @return array|null
	 */
	public static function select_rule( array $policy, $method, $normalized_path ) {
		$methods   = is_array( $method ) ? $method : self::methods( $method );
		$best      = null;
		$best_spec = -1;
		$rules     = isset( $policy['rules'] ) && is_array( $policy['rules'] ) ? $policy['rules'] : array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ! self::is_active( $rule ) || ! self::covers( $rule, $methods ) ) {
				continue;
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
			if ( self::excluded( self::strings( isset( $rule['exclusions'] ) ? $rule['exclusions'] : array() ), $methods, $normalized_path ) ) {
				continue;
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
	 * What each reading of the path comes under, in order: a rule (each rule once), or null with the reason. A path too
	 * long to read comes under every rule that covers its methods.
	 *
	 * @param array    $policy  Policy.
	 * @param string[] $methods Methods.
	 * @param array    $views   path_views().
	 * @return array[] Pairs of rule (or null) and reason.
	 */
	private static function readings( array $policy, array $methods, array $views ) {
		$out = array();
		if ( $views['truncated'] ) {
			foreach ( isset( $policy['rules'] ) && is_array( $policy['rules'] ) ? $policy['rules'] : array() as $rule ) {
				if ( is_array( $rule ) && self::is_active( $rule ) && self::covers( $rule, $methods ) ) {
					$out[] = array( $rule, '' );
				}
			}
			return $out ? $out : array( array( null, 'no_rule' ) );
		}
		$exclusions = self::strings( isset( $policy['exclusions'] ) ? $policy['exclusions'] : array() );
		foreach ( $views['all'] as $view ) {
			$rule = null;
			if ( self::excluded( $exclusions, $methods, $view ) ) {
				$reason = 'excluded';
			} else {
				$rule   = self::select_rule( $policy, $methods, $view );
				$reason = null === $rule ? 'no_rule' : '';
			}
			if ( ! in_array( array( $rule, $reason ), $out, true ) ) {
				$out[] = array( $rule, $reason );
			}
		}
		return $out;
	}

	/**
	 * The rules evaluate() would judge the request by (none while protection is off).
	 *
	 * @param array    $policy  Policy.
	 * @param string[] $methods Methods.
	 * @param array    $views   path_views().
	 * @return array[]
	 */
	public static function applicable_rules( array $policy, array $methods, array $views ) {
		return empty( $policy['enabled'] ) ? array() : array_values( array_filter( array_column( self::readings( $policy, $methods, $views ), 0 ) ) );
	}

	/**
	 * How strict a verdict is: the higher one wins between two readings of the same path.
	 *
	 * @param array $d Decision.
	 * @return int
	 */
	private static function severity( array $d ) {
		if ( 'allow' !== $d['action'] ) {
			return 'challenge' === $d['action'] ? 4 : 5;
		}
		if ( 'would_block' === $d['outcome'] ) {
			return 3;
		}
		if ( 'would_challenge' === $d['outcome'] ) {
			return 2;
		}
		return null !== $d['rule'] ? 1 : 0;
	}

	/**
	 * Decides one request. Every reading of the path (path_views()) is judged on its own and the strictest verdict is
	 * the answer.
	 *
	 * @param array       $policy                    Policy.
	 * @param array       $request                   method, path, userAgent, clientIp, token, sessionId, automationSecret, otherPaths, otherMethods.
	 * @param int         $now                       Unix time (seconds).
	 * @param bool        $verification_available    Whether ZipLogger was reached recently.
	 * @param string|null $verified_crawler_category Category of a crawler verified by DNS, or null.
	 * @return array Decision.
	 */
	public static function evaluate( array $policy, array $request, $now, $verification_available = true, $verified_crawler_category = null ) {
		$views = self::path_views( array_merge( array( isset( $request['path'] ) ? $request['path'] : '/' ), self::strings( isset( $request['otherPaths'] ) ? $request['otherPaths'] : array() ) ) );
		$path  = $views['all'][0];
		if ( empty( $policy['enabled'] ) ) {
			return self::allow( $path, null, 'protection_off' );
		}
		$methods   = self::methods( isset( $request['method'] ) ? $request['method'] : 'GET', isset( $request['otherMethods'] ) && is_array( $request['otherMethods'] ) ? $request['otherMethods'] : array() );
		$strictest = null;
		foreach ( self::readings( $policy, $methods, $views ) as $reading ) {
			$d = null === $reading[0]
				? self::allow( $path, null, $reading[1] )
				: self::judge( $policy, $request, $reading[0], $path, $now, $verification_available, $verified_crawler_category );
			if ( null === $strictest || self::severity( $d ) > self::severity( $strictest ) ) {
				$strictest = $d;
			}
		}
		return $strictest;
	}

	/**
	 * The verdict of one rule on the request.
	 *
	 * @param array       $policy                    Policy.
	 * @param array       $request                   Request.
	 * @param array       $rule                      Rule.
	 * @param string      $path                      Canonical reading of the path.
	 * @param int         $now                       Unix time (seconds).
	 * @param bool        $verification_available    Whether ZipLogger was reached recently.
	 * @param string|null $verified_crawler_category Category of a crawler verified by DNS, or null.
	 * @return array Decision.
	 */
	private static function judge( array $policy, array $request, array $rule, $path, $now, $verification_available, $verified_crawler_category ) {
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
