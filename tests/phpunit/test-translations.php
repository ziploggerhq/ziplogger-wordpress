<?php
/**
 * Bundled translations: every shipped language is complete and compiled, and the plugin loads it.
 */

use ZipLogger\WordPress\Plugin;

class Test_Translations extends ZL_TestCase {

	const DOMAIN = 'ziplogger-error-monitoring-session-replay';

	private function languages_dir() {
		return ZIPLOGGER_DIR . 'languages/';
	}

	/**
	 * Shipped locales, from the .po files next to the template.
	 *
	 * @return string[]
	 */
	private function locales() {
		$locales = array();
		foreach ( (array) glob( $this->languages_dir() . self::DOMAIN . '-*.po' ) as $po ) {
			$locales[] = substr( basename( $po, '.po' ), strlen( self::DOMAIN ) + 1 );
		}
		sort( $locales );
		return $locales;
	}

	/**
	 * Message ids of a .po/.pot file (context-qualified, the header left out).
	 *
	 * @param string $file Path.
	 * @return array<string, string> id => translation (empty when untranslated or plural).
	 */
	private function messages( $file ) {
		require_once ABSPATH . WPINC . '/pomo/po.php';
		$po = new PO();
		$this->assertTrue( $po->import_from_file( $file ), $file );
		$out = array();
		foreach ( $po->entries as $entry ) {
			$out[ $entry->key() ] = isset( $entry->translations[0] ) ? $entry->translations[0] : '';
		}
		return $out;
	}

	public function test_the_plugin_registers_the_loader_on_init() {
		$this->assertNotFalse( has_action( 'init', array( Plugin::instance(), 'load_translations' ) ) );
	}

	public function test_at_least_the_announced_languages_ship() {
		$this->assertEmpty( array_diff( array( 'de_DE', 'es_ES', 'fr_FR', 'he_IL', 'it_IT', 'ja', 'nl_NL', 'pl_PL', 'pt_BR', 'ru_RU', 'tr_TR', 'zh_CN' ), $this->locales() ) );
	}

	public function test_every_language_translates_every_string_of_the_template_and_is_compiled() {
		$template = $this->messages( $this->languages_dir() . self::DOMAIN . '.pot' );
		foreach ( $this->locales() as $locale ) {
			$base = $this->languages_dir() . self::DOMAIN . '-' . $locale;
			$po   = $this->messages( $base . '.po' );
			$this->assertSame( array(), array_diff_key( $template, $po ), "{$locale}: strings missing from the .po (regenerate it from the .pot)" );
			$this->assertSame( array(), array_diff_key( $po, $template ), "{$locale}: stale strings no longer in the .pot" );
			$untranslated = array_filter(
				$po,
				static function ( $translation ) {
					return '' === $translation;
				}
			);
			$this->assertSame( array(), array_keys( $untranslated ), "{$locale}: untranslated strings" );
			$this->assertFileExists( $base . '.mo', "{$locale}: compile the .po (wp i18n make-mo)" );
			$mo = new MO();
			$this->assertTrue( $mo->import_from_file( $base . '.mo' ) );
			$this->assertCount( count( $po ), $mo->entries, "{$locale}: the .mo is older than the .po" );
		}
	}

	public function test_a_clashing_key_names_the_other_credential_in_the_site_language() {
		$translate = static function ( $translation, $text, $domain ) {
			return ( self::DOMAIN === $domain && 'server' === $text ) ? 'SERVER-LABEL' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );
		$this->assertSame( '', \ZipLogger\WordPress\Settings::save_key( 'server', 'zk_translation_test_key_1' ) );
		$error = \ZipLogger\WordPress\Settings::save_key( 'browser', 'zk_translation_test_key_1' );
		remove_filter( 'gettext', $translate, 10 );

		$this->assertStringContainsString( 'the SERVER-LABEL key', $error );
	}

	public function test_a_bundled_language_is_used_when_the_site_speaks_it() {
		$force = static function () {
			return 'de_DE';
		};
		// The test bootstrap loads the plugin from outside wp-content/plugins; lay it out as a real install
		// does (a folder in WP_PLUGIN_DIR, here a symlink that WordPress is told about).
		global $wp_plugin_paths;
		$link = WP_PLUGIN_DIR . '/ziplogger-i18n-test';
		if ( ! is_link( $link ) ) {
			$this->assertTrue( symlink( rtrim( ZIPLOGGER_DIR, '/' ), $link ), 'symlink into WP_PLUGIN_DIR' );
		}
		$saved_paths = $wp_plugin_paths;
		wp_register_plugin_realpath( $link . '/ziplogger.php' );
		$this->assertSame( 'ziplogger-i18n-test/ziplogger.php', plugin_basename( ZIPLOGGER_FILE ) );

		add_filter( 'determine_locale', $force );
		add_filter( 'plugin_locale', $force );
		unload_textdomain( self::DOMAIN, true );
		Plugin::instance()->load_translations();
		$label = __( 'Browser monitoring', self::DOMAIN );
		remove_filter( 'determine_locale', $force );
		remove_filter( 'plugin_locale', $force );
		unload_textdomain( self::DOMAIN, true );
		$wp_plugin_paths = $saved_paths; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the test's own change.
		unlink( $link );

		$this->assertNotSame( 'Browser monitoring', $label );
		$this->assertNotSame( '', $label );
	}
}
