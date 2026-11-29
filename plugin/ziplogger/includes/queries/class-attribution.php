<?php
/**
 * Which plugin or theme ran a query.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Queries;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the call stack from the database call outwards and names the first frame that lives in a plugin, a
 * must-use plugin, a theme or a drop-in: "plugin:woocommerce", "theme:astra", "mu-plugin:my-tweaks",
 * "dropin:object-cache.php". A stack with only WordPress files is "core"; anything else is "unknown". The slug
 * is the folder (or file) name, which is all a stack frame can tell: no plugin headers are read.
 *
 * Cost: one debug_backtrace() without arguments, limited to 40 frames. It is only called for a query that was
 * already slow, or once for a shape the moment it repeats, never for every query.
 */
final class Attribution {

	const UNKNOWN = 'unknown';
	const CORE    = 'core';

	/**
	 * Normalized directory roots (memoized per request).
	 *
	 * @var array|null
	 */
	private static $roots = null;

	/**
	 * Test seam: frames to inspect instead of the real stack.
	 *
	 * @var array|null
	 */
	public static $frames = null;

	/**
	 * Origin of the current call.
	 *
	 * @return string
	 */
	public static function current() {
		try {
			$frames = null !== self::$frames ? self::$frames : debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- file paths of a slow query's caller, to name the plugin; never logged or sent.
			return self::from_frames( $frames );
		} catch ( \Throwable $e ) {
			return self::UNKNOWN;
		}
	}

	/**
	 * Origin from stack frames (innermost first, as debug_backtrace() returns them).
	 *
	 * @param array $frames Frames with a "file" key.
	 * @return string
	 */
	public static function from_frames( array $frames ) {
		$roots = self::roots();
		$core  = false;
		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}
			$file = self::path( $frame['file'] );
			if ( '' !== $roots['self'] && 0 === strpos( $file, $roots['self'] ) ) {
				continue; // This plugin's own frames (the query observer).
			}
			foreach ( array(
				'mu'      => 'mu-plugin',
				'plugins' => 'plugin',
				'themes'  => 'theme',
			) as $root => $label ) {
				foreach ( $roots[ $root ] as $dir ) {
					if ( '' !== $dir && 0 === strpos( $file, $dir ) ) {
						$slug = self::slug( substr( $file, strlen( $dir ) ) );
						if ( '' !== $slug ) {
							return $label . ':' . $slug;
						}
					}
				}
			}
			if ( '' !== $roots['content'] && 0 === strpos( $file, $roots['content'] ) && false === strpos( substr( $file, strlen( $roots['content'] ) ), '/' ) ) {
				$name = self::slug( substr( $file, strlen( $roots['content'] ) ) );
				if ( '' !== $name ) {
					return 'dropin:' . $name;
				}
			}
			if ( '' !== $roots['abspath'] && 0 === strpos( $file, $roots['abspath'] ) ) {
				$core = true;
			}
		}
		return $core ? self::CORE : self::UNKNOWN;
	}

	/**
	 * Forget memoized roots (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$roots  = null;
		self::$frames = null;
	}

	/**
	 * First path segment, reduced to a safe slug.
	 *
	 * @param string $rest Path below a root.
	 * @return string
	 */
	private static function slug( $rest ) {
		$first = explode( '/', ltrim( $rest, '/' ), 2 )[0];
		$first = strtolower( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $first ) );
		return strlen( $first ) > 100 ? substr( $first, 0, 100 ) : $first;
	}

	/**
	 * Forward slashes, no trailing slash handling surprises.
	 *
	 * @param string $p Path.
	 * @return string
	 */
	private static function path( $p ) {
		return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $p ) : str_replace( '\\', '/', $p );
	}

	/**
	 * Directory roots, each ending with a slash.
	 *
	 * @return array
	 */
	private static function roots() {
		if ( null !== self::$roots ) {
			return self::$roots;
		}
		$dir    = static function ( $p ) {
			return is_string( $p ) && '' !== $p ? rtrim( self::path( $p ), '/' ) . '/' : '';
		};
		$themes = array();
		if ( function_exists( 'get_theme_root' ) ) {
			$themes[] = $dir( get_theme_root() );
		}
		// Extra theme directories (register_theme_directory()), from WordPress's own list. Not get_theme_roots(): with
		// more than one directory it reads, and may write, a transient, and this runs inside the filter of a query
		// WordPress has not finished handling yet.
		global $wp_theme_directories;
		if ( is_array( $wp_theme_directories ) ) {
			foreach ( $wp_theme_directories as $root ) {
				if ( is_string( $root ) && '' !== $root ) {
					$themes[] = $dir( $root );
				}
			}
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$themes[] = $dir( WP_CONTENT_DIR . '/themes' );
		}
		self::$roots = array(
			'self'    => defined( 'ZIPLOGGER_DIR' ) ? $dir( ZIPLOGGER_DIR ) : '',
			'mu'      => array( defined( 'WPMU_PLUGIN_DIR' ) ? $dir( WPMU_PLUGIN_DIR ) : '' ),
			'plugins' => array( defined( 'WP_PLUGIN_DIR' ) ? $dir( WP_PLUGIN_DIR ) : '' ),
			'themes'  => array_values( array_unique( array_filter( $themes ) ) ),
			'content' => defined( 'WP_CONTENT_DIR' ) ? $dir( WP_CONTENT_DIR ) : '',
			'abspath' => defined( 'ABSPATH' ) ? $dir( ABSPATH ) : '',
		);
		return self::$roots;
	}
}
