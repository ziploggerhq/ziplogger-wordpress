<?php
/**
 * SQL normalization: literals become "?", the shape and its fingerprint stay.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Queries;

defined( 'ABSPATH' ) || exit;

/**
 * A byte-for-byte port of ZipLogger's server normalizer (PostgreSqlQueryNormalizer, with MySQL's double-quoted
 * strings), so a statement normalized here has the same text and the same fingerprint as one normalized there.
 * The server normalizes again whatever it receives (and decides what is kept); this copy only exists so that a
 * site whose ZipLogger environment does not keep full text never sends literal values.
 *
 * Conservative on purpose: anything it does not understand (an unterminated string, a "#" comment, a non-ASCII
 * character outside a string, an identifier that looks like a token) makes it give up and return null. The caller
 * then sends no text at all.
 */
final class Sql_Normalizer {

	const MAX_INPUT = 128000;
	const MAX_TEXT  = 8192;

	const OPERATORS = '(),.;:+-*/%=<>!~^|&?[]@';

	/**
	 * Normalize a statement.
	 *
	 * @param string $sql Statement as WordPress ran it.
	 * @return array{text:string,kind:string,fingerprint:string,literals:int}|null
	 */
	public static function normalize( $sql ) {
		if ( ! is_string( $sql ) || '' === trim( $sql ) || strlen( $sql ) > self::MAX_INPUT ) {
			return null;
		}
		$tokens   = array();
		$redacted = 0;
		$n        = strlen( $sql );
		$i        = 0;
		while ( $i < $n ) {
			$c = $sql[ $i ];
			if ( self::space( $c ) ) {
				++$i;
				continue;
			}
			if ( '-' === $c && $i + 1 < $n && '-' === $sql[ $i + 1 ] ) {
				$i += 2;
				while ( $i < $n && "\n" !== $sql[ $i ] && "\r" !== $sql[ $i ] ) {
					++$i;
				}
				continue;
			}
			if ( '/' === $c && $i + 1 < $n && '*' === $sql[ $i + 1 ] ) {
				$i    += 2;
				$depth = 1;
				while ( $i < $n && $depth > 0 ) {
					if ( $i + 1 < $n && '/' === $sql[ $i ] && '*' === $sql[ $i + 1 ] ) {
						++$depth;
						$i += 2;
					} elseif ( $i + 1 < $n && '*' === $sql[ $i ] && '/' === $sql[ $i + 1 ] ) {
						--$depth;
						$i += 2;
					} else {
						++$i;
					}
				}
				if ( 0 !== $depth ) {
					return null;
				}
				continue;
			}
			$prefix = 0;
			if ( false !== strpos( 'eEbBxX', $c ) && $i + 1 < $n && "'" === $sql[ $i + 1 ] ) {
				$prefix = 1;
			} elseif ( ( 'u' === $c || 'U' === $c ) && $i + 2 < $n && '&' === $sql[ $i + 1 ] && "'" === $sql[ $i + 2 ] ) {
				$prefix = 2;
			}
			if ( "'" === $c || '"' === $c || $prefix > 0 ) {
				// MySQL: "..." is a string literal like '...'.
				$quote  = '"' === $c ? '"' : "'";
				$i     += $prefix + 1;
				$closed = false;
				while ( $i < $n ) {
					if ( '\\' === $sql[ $i ] ) {
						$i += 2;
						continue;
					}
					if ( $quote !== $sql[ $i++ ] ) {
						continue;
					}
					if ( $i < $n && $quote === $sql[ $i ] ) {
						++$i;
						continue;
					}
					$closed = true;
					break;
				}
				if ( ! $closed ) {
					return null;
				}
				$tokens[] = '?';
				++$redacted;
				continue;
			}
			if ( '$' === $c ) {
				$start = $i++;
				if ( $i < $n && ctype_digit( $sql[ $i ] ) ) {
					while ( $i < $n && ctype_digit( $sql[ $i ] ) ) {
						++$i;
					}
					$tokens[] = '?';
					continue;
				}
				while ( $i < $n && ( ctype_alnum( $sql[ $i ] ) || '_' === $sql[ $i ] ) ) {
					++$i;
				}
				if ( $i >= $n || '$' !== $sql[ $i ] ) {
					return null;
				}
				++$i;
				$delimiter = substr( $sql, $start, $i - $start );
				$end       = strpos( $sql, $delimiter, $i );
				if ( false === $end ) {
					return null;
				}
				$i        = $end + strlen( $delimiter );
				$tokens[] = '?';
				++$redacted;
				continue;
			}
			if ( '`' === $c ) {
				$start = ++$i;
				while ( $i < $n && '`' !== $sql[ $i ] ) {
					++$i;
				}
				if ( $i >= $n ) {
					return null;
				}
				$identifier = substr( $sql, $start, $i - $start );
				++$i;
				if ( $i < $n && '`' === $sql[ $i ] ) {
					return null;
				}
				if ( 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $identifier ) || self::sensitive( $identifier ) ) {
					return null;
				}
				$tokens[] = '`' . $identifier . '`'; // Kept as a backtick name: "..." is a string in MySQL, so normalizing twice stays stable.
				continue;
			}
			if ( ctype_digit( $c ) || ( '.' === $c && $i + 1 < $n && ctype_digit( $sql[ $i + 1 ] ) ) ) {
				++$i;
				while ( $i < $n && ( ctype_digit( $sql[ $i ] ) || '.' === $sql[ $i ] || '_' === $sql[ $i ] ) ) {
					++$i;
				}
				if ( $i < $n && ( 'e' === $sql[ $i ] || 'E' === $sql[ $i ] ) ) {
					++$i;
					if ( $i < $n && ( '+' === $sql[ $i ] || '-' === $sql[ $i ] ) ) {
						++$i;
					}
					while ( $i < $n && ctype_digit( $sql[ $i ] ) ) {
						++$i;
					}
				}
				if ( $i < $n && ( ctype_alpha( $sql[ $i ] ) || '$' === $sql[ $i ] || ord( $sql[ $i ] ) >= 0x80 ) ) {
					return null;
				}
				$tokens[] = '?';
				++$redacted;
				continue;
			}
			if ( ctype_alpha( $c ) || '_' === $c ) {
				$start = $i++;
				while ( $i < $n && ( ctype_alnum( $sql[ $i ] ) || '_' === $sql[ $i ] || '$' === $sql[ $i ] ) ) {
					++$i;
				}
				$word = strtolower( substr( $sql, $start, $i - $start ) );
				if ( strlen( $word ) > 128 || self::sensitive( $word ) ) {
					return null;
				}
				if ( 'true' === $word || 'false' === $word || 'null' === $word ) {
					$tokens[] = '?';
					++$redacted;
				} else {
					$tokens[] = $word;
				}
				continue;
			}
			if ( false !== strpos( self::OPERATORS, $c ) ) {
				$tokens[] = $c;
				++$i;
				continue;
			}
			return null;
		}
		if ( ! $tokens ) {
			return null;
		}
		$text = rtrim( implode( ' ', $tokens ), ' ;' );
		$text = preg_replace( '/\bin \( \?(?: , \?)+ \)/', 'in ( ? )', $text );
		if ( ! is_string( $text ) || '' === $text || strlen( $text ) > self::MAX_TEXT ) {
			return null;
		}
		$kind = in_array( $tokens[0], array( 'select', 'insert', 'update', 'delete', 'show', 'call', 'explain' ), true ) ? strtoupper( $tokens[0] ) : 'OTHER';
		return array(
			'text'        => $text,
			'kind'        => $kind,
			'fingerprint' => substr( hash( 'sha256', 'postgresql:v1|' . $text ), 0, 32 ),
			'literals'    => $redacted,
		);
	}

	/**
	 * A cheap grouping key for every query of a request: strings, numbers and IN lists folded, then hashed. Not the
	 * fingerprint (it is far cheaper, and only used to count repeats inside one request).
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	public static function group_key( $sql ) {
		$raw = substr( (string) $sql, 0, 2000 );
		$s   = preg_replace( '/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|\b\d+(?:\.\d+)?\b/s', '?', $raw );
		$s   = is_string( $s ) ? preg_replace( '/\(\s*\?(?:\s*,\s*\?)*\s*\)/', '(?)', $s ) : null;
		$s   = is_string( $s ) ? preg_replace( '/\s+/', ' ', $s ) : null;
		// A failed regular expression (a PCRE limit) groups the statement by itself, never with unrelated ones.
		return md5( is_string( $s ) ? strtolower( trim( $s ) ) : 'raw:' . $raw );
	}

	/**
	 * The statement kind from the first word, without normalizing (SELECT, INSERT, ...; "db" when unknown).
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	public static function kind( $sql ) {
		if ( 1 === preg_match( '/^\s*(?:\/\*.*?\*\/\s*)*([A-Za-z]{2,16})\b/s', substr( (string) $sql, 0, 300 ), $m ) ) {
			return strtoupper( $m[1] );
		}
		return 'db';
	}

	/**
	 * ASCII white space (the server's char.IsWhiteSpace on the characters SQL uses).
	 *
	 * @param string $c One byte.
	 * @return bool
	 */
	private static function space( $c ) {
		return ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c || "\x0B" === $c || "\x0C" === $c;
	}

	/**
	 * Identifiers that look like a secret or a number (never kept as a name).
	 *
	 * @param string $word Identifier.
	 * @return bool
	 */
	private static function sensitive( $word ) {
		return 1 === preg_match( '/[0-9]{6}|sk_live_|sk_test_|eyJ[A-Za-z0-9_-]{12}/i', $word );
	}
}
