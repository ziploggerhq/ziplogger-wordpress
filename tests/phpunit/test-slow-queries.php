<?php
/**
 * Slow SQL queries: detection, thresholds and caps, request-level aggregation (repeated patterns), plugin
 * attribution, SQL privacy (what text may leave the site), request context (URL, AJAX, REST, WooCommerce), the
 * settings and their upgrade path, and delivery (the SQL text mode header, failures, recursion).
 */

use ZipLogger\WordPress\Admin\Module_Specs;
use ZipLogger\WordPress\Limits;
use ZipLogger\WordPress\Queries\Attribution;
use ZipLogger\WordPress\Queries\Request_Context;
use ZipLogger\WordPress\Queries\Slow_Queries;
use ZipLogger\WordPress\Queries\Sql_Normalizer;
use ZipLogger\WordPress\Queries\Sql_Text_Mode;
use ZipLogger\WordPress\Schema;
use ZipLogger\WordPress\Settings;
use ZipLogger\WordPress\Settings_Schema;
use ZipLogger\WordPress\Signal;
use ZipLogger\WordPress\Transport;
use ZipLogger\WordPress\Tracing\Tracer;
use ZipLogger\WordPress\Worker;

class Test_Slow_Queries extends ZL_TestCase {

	const PRODUCT_META = "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = 'secret-%d@example.com'";

	/**
	 * Request URI before a test changed it.
	 *
	 * @var string
	 */
	private $original_uri = '/';

	public function set_up() {
		parent::set_up();
		Tracer::reset();
		Slow_Queries::reset();
		Attribution::reset();
		Sql_Text_Mode::reset( true );
		Tracer::$status_source     = static function () {
			return 200;
		};
		$this->original_uri        = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/shop/48151623/?token=SECRETQUERY';
		unset( $_REQUEST['action'], $_GET['wc-ajax'], $_GET['rest_route'] );
	}

	public function tear_down() {
		Tracer::reset();
		Slow_Queries::reset();
		Attribution::reset();
		Sql_Text_Mode::reset( true );
		Tracer::$status_source = null;
		$_SERVER['REQUEST_URI'] = $this->original_uri;
		unset( $_REQUEST['action'], $_GET['wc-ajax'], $_GET['rest_route'] );
		parent::tear_down();
	}

	private function turn_on( array $tracing = array() ) {
		Settings::save(
			array(
				'enabled' => true,
				'tracing' => array_merge( array( 'enabled' => true, 'sample_rate' => 0, 'slow_queries' => true ), $tracing ),
			)
		);
		Settings::save_api_key( self::KEY );
		Settings::reset_cache();
		Limits::reset();
	}

	private function tracer() {
		Tracer::$server = array( 'REQUEST_TIME_FLOAT' => microtime( true ) - 0.5 );
		return Tracer::maybe_start();
	}

	private function observer() {
		return new Slow_Queries( Settings::get()['tracing'] );
	}

	private static function attrs( array $span ) {
		$out = array();
		foreach ( $span['attributes'] as $a ) {
			$v                = $a['value'];
			$out[ $a['key'] ] = isset( $v['intValue'] ) ? (int) $v['intValue'] : reset( $v ); // OTLP JSON sends int64 as a string.
		}
		return $out;
	}

	private function queued_spans() {
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT payload FROM ' . Schema::queue_table() . " WHERE sig = 'traces' ORDER BY id ASC" ); // phpcs:ignore WordPress.DB
		return array_map(
			static function ( $p ) {
				return json_decode( $p, true );
			},
			$rows
		);
	}

	private function db_spans() {
		return array_values(
			array_filter(
				$this->queued_spans(),
				static function ( $s ) {
					return 3 === $s['kind'];
				}
			)
		);
	}

	/** Run one request: queries through the observer, then shutdown in the real order. */
	private function request( callable $queries, array $tracing = array() ) {
		$this->turn_on( $tracing );
		$tracer = $this->tracer();
		$this->assertNotNull( $tracer );
		$observer = $this->observer();
		$queries( $observer );
		$observer->flush();
		$tracer->finish();
		return $this->db_spans();
	}

	// ---------------------------------------------------------------------------------------------
	// Detection, thresholds, caps.
	// ---------------------------------------------------------------------------------------------

	public function test_only_queries_at_or_over_the_threshold_are_captured_with_their_real_timing() {
		$start = microtime( true ) - 0.3;
		$spans = $this->request(
			static function ( $o ) use ( $start ) {
				$o->note( 'SELECT * FROM wp_options WHERE option_name = \'siteurl\'', 3.0, $start );
				$o->note( 'SELECT * FROM wp_posts WHERE ID = 12', 499.9, $start );
				$o->note( 'SELECT * FROM wp_posts WHERE post_type = \'product\' ORDER BY post_date DESC LIMIT 10', 500.0, $start );
				$o->note( 'UPDATE wp_options SET option_value = \'x\' WHERE option_name = \'cron\'', 1250.0, $start + 0.01 );
			}
		);
		$this->assertCount( 2, $spans );
		$this->assertSame( 'SELECT', $spans[0]['name'] );
		$this->assertSame( 'UPDATE', $spans[1]['name'] );
		$this->assertSame( 500.0, ( $spans[0]['endTimeUnixNano'] - $spans[0]['startTimeUnixNano'] ) / 1e6 );
		$a0 = self::attrs( $spans[0] );
		$a1 = self::attrs( $spans[1] );
		$this->assertTrue( $a0['ziplogger.db.slow'] );
		$this->assertFalse( $a0['ziplogger.db.very_slow'] );
		$this->assertTrue( $a1['ziplogger.db.very_slow'] );
		$this->assertSame( 'wordpress', $a0['ziplogger.db.source'] );
		$this->assertContains( $a0['db.system'], array( 'mysql', 'mariadb' ) );
		$this->assertArrayNotHasKey( 'ziplogger.db.calls', $a0, 'A single execution is not an aggregate.' );
	}

	public function test_the_threshold_is_configurable_and_clamped() {
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT * FROM wp_posts WHERE ID = 1', 25.0, 0 );
				$o->note( 'SELECT * FROM wp_posts WHERE ID = 2', 15.0, 0 );
			},
			array( 'slow_query_ms' => 20, 'very_slow_query_ms' => 5000 )
		);
		$this->assertCount( 1, $spans );

		$clamped = Settings_Schema::normalize( array( 'tracing' => array( 'slow_queries' => true, 'slow_query_ms' => 1, 'very_slow_query_ms' => 999999, 'slow_query_max' => 100000, 'repeat_min_calls' => 1, 'slow_query_sample' => 0 ) ) );
		$this->assertSame( 10, $clamped['tracing']['slow_query_ms'] );
		$this->assertSame( 120000, $clamped['tracing']['very_slow_query_ms'] );
		$this->assertSame( 200, $clamped['tracing']['slow_query_max'] );
		$this->assertSame( 3, $clamped['tracing']['repeat_min_calls'] );
		$this->assertSame( 1, $clamped['tracing']['slow_query_sample'] );

		$inverted = Settings_Schema::normalize( array( 'tracing' => array( 'slow_queries' => true, 'slow_query_ms' => 800, 'very_slow_query_ms' => 300 ) ) );
		$this->assertSame( 800, $inverted['tracing']['very_slow_query_ms'], 'Very slow can never be under slow.' );

		$form = Settings_Schema::validate_module( 'tracing', array( 'slow_queries' => '1', 'slow_query_ms' => '900', 'very_slow_query_ms' => '100' ), Settings::get()['tracing'] );
		$this->assertSame( 900, $form['values']['very_slow_query_ms'] );
		$this->assertNotEmpty( $form['errors'] );
	}

	public function test_the_per_request_cap_bounds_individual_spans_and_the_rest_is_still_counted() {
		$this->turn_on( array( 'slow_query_max' => 3, 'repeat_min_calls' => 3 ) );
		$tracer   = $this->tracer();
		$observer = $this->observer();
		for ( $i = 0; $i < 8; $i++ ) {
			$observer->note( 'SELECT * FROM wp_comments WHERE comment_post_ID = ' . $i, 600.0, 0 );
		}
		$this->assertSame( 8, $observer->totals()['slow'] );
		$observer->flush();
		$tracer->finish();
		$spans = $this->db_spans();
		$single = array_filter( $spans, static function ( $s ) { return ! isset( self::attrs( $s )['ziplogger.db.calls'] ); } );
		$agg    = array_values( array_filter( $spans, static function ( $s ) { return isset( self::attrs( $s )['ziplogger.db.calls'] ); } ) );
		$this->assertCount( 3, $single );
		$this->assertCount( 1, $agg, 'The five slow executions over the cap are not lost: they are in the pattern.' );
		$this->assertSame( 5, self::attrs( $agg[0] )['ziplogger.db.calls'] );
		$this->assertSame( 8, self::attrs( $agg[0] )['ziplogger.db.request_calls'] );
	}

	public function test_the_request_span_carries_database_totals_and_is_kept_although_sampling_said_no() {
		$this->turn_on();
		$tracer = $this->tracer();
		$this->assertFalse( $tracer->sampled(), 'Sampling at 0%.' );
		$observer = $this->observer();
		$observer->note( 'SELECT SLEEP(1)', 1000.0, 0 );
		$observer->flush();
		$tracer->finish();
		$root = array_values( array_filter( $this->queued_spans(), static function ( $s ) { return 2 === $s['kind']; } ) );
		$this->assertCount( 1, $root, 'Slow queries are reported at 100%: the request span is kept.' );
		$this->assertSame( $root[0]['spanId'], $this->db_spans()[0]['parentSpanId'] );
	}

	public function test_a_request_without_slow_queries_or_patterns_sends_nothing_new() {
		$spans = $this->request(
			static function ( $o ) {
				for ( $i = 0; $i < 5; $i++ ) {
					$o->note( 'SELECT * FROM wp_posts WHERE ID = ' . $i, 1.0, 0 );
				}
			}
		);
		$this->assertSame( array(), $spans );
		$this->assertSame( array(), $this->queued_spans(), 'Unsampled and nothing to report: no request span either.' );
	}

	public function test_real_queries_through_wpdb_are_observed_via_the_query_log_filter() {
		$this->turn_on( array( 'slow_query_ms' => 40 ) );
		$tracer   = $this->tracer();
		$observer = Slow_Queries::maybe_start();
		if ( null === $observer ) {
			$this->markTestSkipped( 'This test process defines SAVEQUERIES as false.' );
		}
		$this->assertTrue( defined( 'SAVEQUERIES' ) && SAVEQUERIES );
		global $wpdb;
		$wpdb->query( 'SELECT SLEEP(0.06)' ); // phpcs:ignore WordPress.DB
		$wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB
		$observer->flush();
		$tracer->finish();
		$spans = $this->db_spans();
		$this->assertCount( 1, $spans );
		$this->assertGreaterThanOrEqual( 40 * 1e6, $spans[0]['endTimeUnixNano'] - $spans[0]['startTimeUnixNano'] );
	}

	public function test_the_filter_returns_its_input_untouched_and_never_throws() {
		$this->turn_on();
		$observer = $this->observer();
		$data     = array( 'from-another-plugin' => 42 );
		$this->assertSame( $data, $observer->observe( $data, 'SELECT 1', 0.9, 'caller', microtime( true ) ) );
		$this->assertSame( $data, $observer->observe( $data, null, 'garbage', null, 'x' ) );
		$observer->flush();
		$this->assertSame( $data, $observer->observe( $data, 'SELECT 2', 5.0, '', 0 ), 'Nothing is observed after shutdown, and input is still returned.' );
		$this->assertSame( 1, $observer->totals()['count'] );
	}

	// ---------------------------------------------------------------------------------------------
	// Request-level aggregation and repeated patterns.
	// ---------------------------------------------------------------------------------------------

	public function test_a_repeated_shape_is_one_aggregate_with_count_total_and_max() {
		$spans = $this->request(
			static function ( $o ) {
				for ( $i = 1; $i <= 85; $i++ ) {
					$o->note( sprintf( self::PRODUCT_META, 1000 + $i, $i ), 10.0 + ( 85 === $i ? 75.0 : 0.0 ), 0 );
				}
				for ( $i = 0; $i < 9; $i++ ) {
					$o->note( 'SELECT * FROM wp_terms WHERE term_id = ' . $i, 2.0, 0 ); // Under the pattern minimum.
				}
			}
		);
		$this->assertCount( 1, $spans );
		$a = self::attrs( $spans[0] );
		$this->assertSame( 85, $a['ziplogger.db.calls'] );
		$this->assertTrue( $a['ziplogger.db.aggregate'] );
		$this->assertEqualsWithDelta( 85.0, $a['ziplogger.db.max_ms'], 0.001 );
		$this->assertEqualsWithDelta( 925.0, ( $spans[0]['endTimeUnixNano'] - $spans[0]['startTimeUnixNano'] ) / 1e6, 0.01, 'Duration of an aggregate = summed time.' );
		$this->assertSame( 'select meta_key , meta_value from wp_postmeta where post_id = ? and meta_key = ?', $a['db.query.text'] );
	}

	public function test_slow_executions_of_a_repeated_shape_are_not_counted_twice() {
		$spans = $this->request(
			static function ( $o ) {
				for ( $i = 0; $i < 12; $i++ ) {
					$o->note( 'SELECT * FROM wp_postmeta WHERE post_id = ' . $i, 0 === $i % 4 ? 700.0 : 20.0, 0 );
				}
			}
		);
		$single = array_values( array_filter( $spans, static function ( $s ) { return ! isset( self::attrs( $s )['ziplogger.db.calls'] ); } ) );
		$agg    = array_values( array_filter( $spans, static function ( $s ) { return isset( self::attrs( $s )['ziplogger.db.calls'] ); } ) );
		$this->assertCount( 3, $single );
		$this->assertCount( 1, $agg );
		$this->assertSame( 9, self::attrs( $agg[0] )['ziplogger.db.calls'] );
		$this->assertEqualsWithDelta( 180.0, ( $agg[0]['endTimeUnixNano'] - $agg[0]['startTimeUnixNano'] ) / 1e6, 0.01 );
		$this->assertEqualsWithDelta( 20.0, self::attrs( $agg[0] )['ziplogger.db.max_ms'], 0.001 );
	}

	public function test_a_cheap_repeated_shape_is_not_reported_and_does_not_keep_the_request() {
		// Ordinary pages repeat cheap lookups; reporting them would record every request whatever the trace sampling.
		$spans = $this->request(
			static function ( $o ) {
				for ( $i = 0; $i < 60; $i++ ) {
					$o->note( 'SELECT option_value FROM wp_options WHERE option_name = ' . $i, 0.3, 0 ); // 18 ms together.
				}
			}
		);
		$this->assertSame( array(), $spans );
		$this->assertSame( array(), $this->queued_spans(), 'Sampling is 0%: nothing about this request is sent.' );
		$this->assertSame( 20.0, Slow_Queries::REPEAT_FLOOR_MS, 'The same floor as the N+1 rule in ZipLogger (RepeatRule.FloorMs).' );
	}

	public function test_a_query_run_while_one_is_being_recorded_is_not_observed() {
		$this->turn_on();
		$this->tracer();
		$observer = $this->observer();
		$inner    = 0;
		Attribution::$frames = null;
		add_filter(
			'theme_root',
			$probe = static function ( $root ) use ( $observer, &$inner ) {
				// Attribution resolves the theme root while a slow query is recorded: a query from in there is ignored.
				$observer->observe( array(), 'SELECT SLEEP(9)', 9.0, '', 0.0 );
				++$inner;
				return $root;
			}
		);
		$observer->observe( array(), 'SELECT SLEEP(1)', 1.0, '', 0.0 );
		remove_filter( 'theme_root', $probe );
		$this->assertGreaterThan( 0, $inner );
		$this->assertSame( 1, $observer->totals()['count'] );
	}

	public function test_attribution_reads_extra_theme_directories_without_touching_the_database() {
		global $wp_theme_directories, $wpdb;
		$saved                = $wp_theme_directories;
		$extra                = wp_normalize_path( WP_CONTENT_DIR ) . '/more-themes';
		$wp_theme_directories = array( wp_normalize_path( WP_CONTENT_DIR ) . '/themes', $extra );
		Attribution::reset();
		$before = $wpdb->num_queries;
		$origin = Attribution::from_frames( array( array( 'file' => $extra . '/storefront/functions.php' ) ) );
		$after  = $wpdb->num_queries;
		$wp_theme_directories = $saved;
		Attribution::reset();
		$this->assertSame( 'theme:storefront', $origin );
		$this->assertSame( $before, $after, 'It runs inside the filter of a query WordPress has not finished handling.' );
	}

	public function test_the_remembered_mode_is_forgotten_when_the_blog_changes() {
		$this->assertNotFalse( has_action( 'switch_blog', array( '\ZipLogger\WordPress\Queries\Sql_Text_Mode', 'reset' ) ) );
	}

	public function test_identical_and_differently_valued_queries_group_while_different_shapes_do_not() {
		$a = Sql_Normalizer::group_key( "SELECT * FROM wp_posts WHERE ID = 1 AND post_status = 'publish'" );
		$b = Sql_Normalizer::group_key( "select *   from wp_posts where ID = 99812 and post_status = 'draft'" );
		$c = Sql_Normalizer::group_key( 'SELECT * FROM wp_posts WHERE ID IN (1, 2, 3)' );
		$d = Sql_Normalizer::group_key( 'SELECT * FROM wp_posts WHERE ID IN (7)' );
		$e = Sql_Normalizer::group_key( 'SELECT * FROM wp_users WHERE ID = 1' );
		$this->assertSame( $a, $b );
		$this->assertSame( $c, $d );
		$this->assertNotSame( $a, $e );
	}

	public function test_distinct_shapes_and_aggregates_are_bounded() {
		$this->turn_on( array( 'repeat_min_calls' => 3 ) );
		$tracer   = $this->tracer();
		$observer = $this->observer();
		for ( $t = 0; $t < Slow_Queries::MAX_GROUPS + 50; $t++ ) {
			for ( $i = 0; $i < 3; $i++ ) {
				$observer->note( "SELECT * FROM wp_table_{$t} WHERE id = {$i}", 10.0, 0 );
			}
		}
		$this->assertSame( ( Slow_Queries::MAX_GROUPS + 50 ) * 3, $observer->totals()['count'], 'Every query counts in the totals.' );
		$spans = $observer->spans( $tracer );
		$this->assertCount( Slow_Queries::MAX_AGGREGATES, $spans );
	}

	// ---------------------------------------------------------------------------------------------
	// SQL privacy.
	// ---------------------------------------------------------------------------------------------

	public function test_before_any_answer_and_in_off_or_normalized_mode_no_literal_leaves_the_site() {
		foreach ( array( null, 'off', 'normalized' ) as $mode ) {
			Sql_Text_Mode::reset( true );
			if ( null !== $mode ) {
				Sql_Text_Mode::remember( $mode );
			}
			$this->queue->clear();
			Tracer::reset();
			$spans = $this->request(
				static function ( $o ) {
					$o->note( "SELECT * FROM wp_users WHERE user_email = 'jane.doe@example.com' AND user_pass = 'hunter2' AND ID = 4815", 900.0, 0 );
				}
			);
			$text = self::attrs( $spans[0] )['db.query.text'];
			$this->assertSame( 'select * from wp_users where user_email = ? and user_pass = ? and id = ?', $text, (string) $mode );
			$payload = wp_json_encode( $this->queued_spans() );
			foreach ( array( 'jane.doe', 'hunter2', '4815', 'SECRETQUERY' ) as $secret ) {
				$this->assertStringNotContainsString( $secret, $payload, "mode {$mode}" );
			}
		}
	}

	public function test_full_mode_sends_the_statement_as_run_but_never_more_than_8000_bytes_raw() {
		$this->enable();
		Settings::save_api_key( self::KEY );
		Sql_Text_Mode::remember( 'full' );
		$this->assertTrue( Sql_Text_Mode::sends_raw() );
		$spans = $this->request(
			static function ( $o ) {
				$o->note( "SELECT * FROM wp_posts WHERE post_title = 'Spring sale' LIMIT 5", 900.0, 0 );
				$o->note( "INSERT INTO wp_log (msg) VALUES ('" . str_repeat( 'x', 9000 ) . "')", 900.0, 0 );
			}
		);
		$this->assertSame( "SELECT * FROM wp_posts WHERE post_title = 'Spring sale' LIMIT 5", self::attrs( $spans[0] )['db.query.text'] );
		$this->assertSame( 'insert into wp_log ( msg ) values ( ? )', self::attrs( $spans[1] )['db.query.text'], 'Too long to send whole: the shape, never a cut-off statement.' );
	}

	public function test_text_that_cannot_be_normalized_is_not_sent_but_the_timing_is() {
		$spans = $this->request(
			static function ( $o ) {
				$o->note( "SELECT * FROM wp_posts WHERE post_title = 'unterminated", 900.0, 0 );
				$o->note( 'SELECT * FROM wp_posts # comment with a value 1234', 900.0, 0 );
			}
		);
		$this->assertCount( 2, $spans );
		foreach ( $spans as $s ) {
			$this->assertArrayNotHasKey( 'db.query.text', self::attrs( $s ) );
			$this->assertSame( 'SELECT', $s['name'] );
		}
	}

	public function test_the_normalizer_matches_the_server_on_shared_cases() {
		// Expected values are what ZipLogger's PostgreSqlQueryNormalizer (doubleQuotedStrings: true) returns; the same
		// pairs are asserted on the server side (SqlTextPolicyTests.WordPress_normalizer_cases_match).
		$cases = array(
			"SELECT * FROM wp_postmeta WHERE post_id = 42 AND meta_key = '_price'" => array( 'select * from wp_postmeta where post_id = ? and meta_key = ?', 'SELECT', 'c971fc47698c0fdc9862c69267fb4af7' ),
			'SELECT ID FROM wp_posts WHERE ID IN (1, 2, 3) LIMIT 10'               => array( 'select id from wp_posts where id in ( ? ) limit ?', 'SELECT', null ),
			'UPDATE `wp_options` SET `option_value` = "yes" WHERE `option_name` = "x"' => array( 'update `wp_options` set `option_value` = ? where `option_name` = ?', 'UPDATE', null ),
			"INSERT INTO wp_comments (comment_content) VALUES ('it''s 5 o\\'clock')" => array( 'insert into wp_comments ( comment_content ) values ( ? )', 'INSERT', null ),
			'DELETE FROM wp_options WHERE option_value = true; '                  => array( 'delete from wp_options where option_value = ?', 'DELETE', null ),
			'/* hint */ SELECT 1.5e3, -2, .5, 0x1F'                               => null,
			"SELECT * FROM wp_users WHERE user_login = 'a' -- trailing\n"          => array( 'select * from wp_users where user_login = ?', 'SELECT', null ),
			'SELECT * FROM t WHERE token = eyJhbGciOiJIUzI1NiJ9abc'               => null,
		);
		foreach ( $cases as $sql => $expected ) {
			$n = Sql_Normalizer::normalize( $sql );
			if ( null === $expected ) {
				$this->assertNull( $n, $sql );
				continue;
			}
			$this->assertSame( $expected[0], $n['text'], $sql );
			$this->assertSame( $expected[1], $n['kind'], $sql );
			$this->assertSame( substr( hash( 'sha256', 'postgresql:v1|' . $n['text'] ), 0, 32 ), $n['fingerprint'] );
			if ( null !== $expected[2] ) {
				$this->assertSame( $expected[2], $n['fingerprint'], 'Pinned: the server test pins the same value.' );
			}
			$this->assertSame( $n['text'], Sql_Normalizer::normalize( $n['text'] )['text'], 'Idempotent on its own output.' );
		}
	}

	public function test_the_remembered_mode_is_bound_to_the_destination_it_came_from() {
		$this->enable();
		Sql_Text_Mode::remember( 'full' );
		$this->assertSame( 'full', Sql_Text_Mode::current() );
		Settings::save_api_key( 'zl_live_' . str_repeat( 'b', 40 ) );
		Settings::reset_cache();
		Sql_Text_Mode::reset();
		$this->assertSame( 'unknown', Sql_Text_Mode::current(), 'Another key, another environment: not known until it answers.' );
		Sql_Text_Mode::remember( 'bogus' );
		$this->assertSame( 'unknown', Sql_Text_Mode::current() );
	}

	// ---------------------------------------------------------------------------------------------
	// Request context: URL, AJAX, REST, WooCommerce.
	// ---------------------------------------------------------------------------------------------

	public function test_the_url_path_is_only_sent_when_switched_on_and_never_with_its_query_string() {
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT SLEEP(1)', 1000.0, 0 );
			}
		);
		$a = self::attrs( $spans[0] );
		$this->assertArrayNotHasKey( 'url.path', $a );
		$this->assertSame( 'GET', $a['http.request.method'] );
		$this->assertArrayHasKey( 'http.route', $a );

		$this->queue->clear();
		Tracer::reset();
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT SLEEP(1)', 1000.0, 0 );
			},
			array( 'record_path' => true )
		);
		$a = self::attrs( $spans[0] );
		$this->assertSame( '/shop/{id}/', $a['url.path'] );
		$this->assertStringNotContainsString( 'SECRETQUERY', wp_json_encode( $spans ) );
	}

	public function test_ajax_and_rest_requests_are_labelled() {
		add_action( 'wp_ajax_nopriv_load_more', '__return_null' );
		$_REQUEST['action'] = 'load_more';
		$_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-ajax.php';
		add_filter( 'wp_doing_ajax', '__return_true' );
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT SLEEP(1)', 1000.0, 0 );
			}
		);
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$a = self::attrs( $spans[0] );
		$this->assertSame( 'ajax', $a['ziplogger.request.context'] );
		$this->assertSame( 'admin-ajax:load_more', $a['http.route'] );

		unset( $_REQUEST['action'] );
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts/123';
		$this->queue->clear();
		Tracer::reset();
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT SLEEP(1)', 1000.0, 0 );
			}
		);
		$a = self::attrs( $spans[0] );
		$this->assertSame( 'rest', $a['ziplogger.request.context'] );
		$this->assertSame( '/wp-json/wp/v2/posts/{id}', $a['http.route'] );
	}

	public function test_woocommerce_operations_are_labelled_from_a_fixed_list() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->assertSame( '', Request_Context::woocommerce_operation(), 'Without WooCommerce there is no shop label.' );
			$this->markTestSkipped( 'WooCommerce is not installed in this image.' );
		}
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout';
		$this->assertSame( 'store_api:checkout', Request_Context::woocommerce_operation() );
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders/77';
		$this->assertSame( 'rest:orders', Request_Context::woocommerce_operation() );
		$_SERVER['REQUEST_URI'] = '/?wc-ajax=update_order_review';
		$_GET['wc-ajax']        = 'update_order_review';
		$this->assertSame( 'wc_ajax:checkout', Request_Context::woocommerce_operation() );
		$_GET['wc-ajax'] = 'something<script>';
		$this->assertSame( 'wc_ajax:other', Request_Context::woocommerce_operation(), 'A visitor-typed action never becomes a label.' );
		unset( $_GET['wc-ajax'] );
		do_action( 'woocommerce_checkout_order_processed', 1, array(), null );
		$this->assertSame( 'order_creation', Request_Context::woocommerce_operation() );
	}

	// ---------------------------------------------------------------------------------------------
	// Plugin attribution.
	// ---------------------------------------------------------------------------------------------

	public function test_the_first_plugin_or_theme_frame_names_the_origin() {
		$plugins = wp_normalize_path( WP_PLUGIN_DIR );
		$abs     = wp_normalize_path( ABSPATH );
		$theme   = wp_normalize_path( get_theme_root() );
		$frames  = array(
			array( 'file' => $abs . 'wp-includes/class-wpdb.php' ),
			array( 'file' => $abs . 'wp-includes/class-wp-query.php' ),
			array( 'file' => $plugins . '/woocommerce/includes/data-stores/class-wc-product-data-store-cpt.php' ),
			array( 'file' => $theme . '/astra/functions.php' ),
		);
		$this->assertSame( 'plugin:woocommerce', Attribution::from_frames( $frames ) );
		$this->assertSame( 'theme:astra', Attribution::from_frames( array( $frames[0], $frames[3] ) ) );
		$this->assertSame( 'core', Attribution::from_frames( array( $frames[0], $frames[1] ) ) );
		$this->assertSame( 'unknown', Attribution::from_frames( array( array( 'file' => '/opt/elsewhere/x.php' ), array( 'function' => 'no-file' ) ) ) );
		$this->assertSame( 'plugin:hello.php', Attribution::from_frames( array( array( 'file' => $plugins . '/hello.php' ) ) ) );
		$this->assertSame( 'dropin:object-cache.php', Attribution::from_frames( array( array( 'file' => wp_normalize_path( WP_CONTENT_DIR ) . '/object-cache.php' ) ) ) );
		$this->assertSame( 'core', Attribution::from_frames( array( array( 'file' => wp_normalize_path( ZIPLOGGER_DIR ) . 'includes/queries/class-slow-queries.php' ), $frames[1] ) ), 'This plugin\'s own frames are skipped.' );
	}

	public function test_slow_queries_and_repeated_shapes_carry_their_origin() {
		$plugins            = wp_normalize_path( WP_PLUGIN_DIR );
		Attribution::$frames = array( array( 'file' => $plugins . '/elementor/core/files.php' ) );
		$spans = $this->request(
			static function ( $o ) {
				$o->note( 'SELECT SLEEP(1)', 1000.0, 0 );
				for ( $i = 0; $i < 10; $i++ ) {
					$o->note( 'SELECT * FROM wp_postmeta WHERE post_id = ' . $i, 5.0, 0 );
				}
			}
		);
		foreach ( $spans as $s ) {
			$this->assertSame( 'plugin:elementor', self::attrs( $s )['wordpress.code.origin'] );
		}
	}

	// ---------------------------------------------------------------------------------------------
	// Settings: defaults, upgrades, screen.
	// ---------------------------------------------------------------------------------------------

	public function test_defaults_are_on_for_new_installs_and_off_for_settings_saved_by_an_older_version() {
		$d = Settings_Schema::defaults()['tracing'];
		$this->assertTrue( $d['slow_queries'] );
		$this->assertSame( 500, $d['slow_query_ms'] );
		$this->assertSame( 1000, $d['very_slow_query_ms'] );
		$this->assertSame( 50, $d['slow_query_max'] );
		$this->assertSame( 100, $d['slow_query_sample'] );
		$this->assertTrue( Settings_Schema::normalize( array() )['tracing']['slow_queries'], 'Nothing saved yet: the default.' );
		$old = Settings_Schema::normalize( array( 'tracing' => array( 'enabled' => true, 'sample_rate' => 10 ) ) );
		$this->assertFalse( $old['tracing']['slow_queries'], 'Saved by 1.0.x: stays off until an administrator ticks it.' );
		$this->assertTrue( Settings_Schema::normalize( array( 'tracing' => array( 'enabled' => true, 'slow_queries' => true ) ) )['tracing']['slow_queries'] );
	}

	public function test_nothing_starts_without_the_tracer_or_with_the_setting_off() {
		$this->assertNull( Slow_Queries::maybe_start(), 'No tracer (tracing off).' );
		$this->turn_on( array( 'slow_queries' => false ) );
		$this->tracer();
		$this->assertNull( Slow_Queries::maybe_start() );
	}

	public function test_sampling_of_observed_requests() {
		$this->turn_on( array( 'slow_query_sample' => 25 ) );
		$this->tracer();
		Slow_Queries::$dice = static function () {
			return 60.0;
		};
		$this->assertNull( Slow_Queries::maybe_start() );
	}

	public function test_full_sampling_never_rolls_the_dice_because_boot_runs_before_pluggable_functions_exist() {
		// Plugin::boot() runs while the plugin file loads, before wp_rand() is defined; found by the real-stack e2e,
		// where a call to it threw, the catch swallowed it and no request was ever observed.
		$this->turn_on( array( 'slow_query_sample' => 100 ) );
		$this->tracer();
		Slow_Queries::$dice = static function () {
			throw new \LogicException( 'The dice must not be rolled at 100%.' );
		};
		$this->assertNotNull( Slow_Queries::maybe_start() );
		$src = file_get_contents( ( new \ReflectionClass( Slow_Queries::class ) )->getFileName() ); // phpcs:ignore
		$this->assertMatchesRegularExpression( "/function_exists\\(\\s*'wp_rand'\\s*\\)/", $src, 'Below 100% the roll must not assume pluggable.php is loaded.' );
	}

	public function test_the_settings_screen_explains_the_effective_mode_and_cannot_change_it() {
		$this->enable();
		$lines = Module_Specs::slow_query_status();
		$this->assertStringContainsString( 'Not reported yet', $lines[0][1] );
		Sql_Text_Mode::remember( 'off' );
		$this->assertStringContainsString( 'Off:', Module_Specs::slow_query_status()[0][1] );
		Sql_Text_Mode::remember( 'full' );
		$this->assertStringContainsString( 'Full:', Module_Specs::slow_query_status()[0][1] );
		$fields = wp_list_pluck( Module_Specs::get( 'tracing' )['fields'], 'key' );
		foreach ( array( 'slow_queries', 'slow_query_ms', 'very_slow_query_ms', 'slow_query_max', 'repeat_min_calls', 'slow_query_sample' ) as $k ) {
			$this->assertContains( $k, $fields );
		}
		$this->assertNotContains( 'sql_text_mode', $fields, 'The mode is set in ZipLogger, never here.' );
		ob_start();
		\ZipLogger\WordPress\Admin\Tabs\Module::render( 'tracing', Settings::get(), array() );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Slow SQL queries', $html );
		$this->assertStringContainsString( 'name="ziplogger[tracing][slow_query_ms]"', str_replace( 'ziplogger_settings', 'ziplogger', $html ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Delivery: the mode header, failures, recursion.
	// ---------------------------------------------------------------------------------------------

	public function test_a_trace_delivery_remembers_the_mode_and_a_failed_one_does_not() {
		$this->enable( array( 'tracing' => array( 'enabled' => true ) ) );
		$t = new Transport();
		$this->responses = array( self::response( 200, array(), array( 'X-ZipLogger-Sql-Text' => 'normalized' ) ) );
		$r = $t->send( '{"resourceSpans":[]}', 'k', 1, self::KEY, 'https://api.ziplogger.ai', Signal::TRACES );
		$this->assertTrue( $r->is_success() );
		$this->assertSame( 'normalized', Sql_Text_Mode::current() );

		$this->requests  = array();
		$this->responses = array( self::response( 503, array( 'error' => 'down' ), array( 'X-ZipLogger-Sql-Text' => 'full' ) ) );
		$r = $t->send( '{"resourceSpans":[]}', 'k', 1, self::KEY, 'https://api.ziplogger.ai', Signal::TRACES );
		$this->assertFalse( $r->is_success() );
		$this->assertSame( 'normalized', Sql_Text_Mode::current(), 'Only a successful delivery reports the mode.' );

		$this->responses = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$r = $t->send( '{"resourceSpans":[]}', 'k', 1, self::KEY, 'https://api.ziplogger.ai', Signal::TRACES );
		$this->assertFalse( $r->is_success(), 'An unreachable ZipLogger is a retryable failure, not an exception.' );
	}

	public function test_the_plugins_own_queries_and_delivery_traffic_are_not_observed() {
		$this->turn_on();
		$observer = $this->observer();
		$observer->note( 'INSERT INTO wp_ziplogger_queue (payload) VALUES (\'x\')', 900.0, 0 );
		$observer->note( 'SELECT option_value FROM wp_options WHERE option_name = \'ziplogger_settings\'', 900.0, 0 );
		$this->assertSame( 0, $observer->totals()['count'] );
		$tracer = $this->tracer();
		Tracer::exclude();
		$observer->note( 'SELECT SLEEP(1)', 1000.0, 0 );
		$observer->flush();
		$tracer->finish();
		$this->assertSame( array(), $this->queued_spans(), 'A request that only delivers telemetry is never traced.' );
	}

	public function test_spans_go_through_the_bounded_queue_and_delivery_failure_keeps_them_for_retry() {
		$spans = $this->request(
			static function ( $o ) {
				for ( $i = 0; $i < 3; $i++ ) {
					$o->note( 'SELECT SLEEP(1) FROM wp_posts WHERE ID = ' . $i, 1000.0, 0 );
				}
			}
		);
		$this->assertCount( 3, $spans );
		$this->responses = array( self::response( 503, array( 'error' => 'node busy' ) ) );
		( new Worker() )->run();
		$this->assertGreaterThan( 0, $this->queue_count(), 'Not delivered: still queued for the next attempt, nothing thrown.' );
		$this->assertNotEmpty( $this->requests );
		$this->assertStringContainsString( '/v1/traces', $this->requests[0]['url'] );
	}
}
