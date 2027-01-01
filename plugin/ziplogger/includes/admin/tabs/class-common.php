<?php
/**
 * Pieces shared by several tabs.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Admin\Tabs;

use ZipLogger\WordPress\Admin\Settings_Page;
use ZipLogger\WordPress\Endpoint;
use ZipLogger\WordPress\Meta_Store;
use ZipLogger\WordPress\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Status card, per-signal delivery table, held-data panel and the link to the Vanraso application.
 */
final class Common {

	/**
	 * Overall status card. State is conveyed by text and icon, not by colour alone.
	 *
	 * @param array $h Health snapshot.
	 * @return void
	 */
	public static function status_card( array $h ) {
		$labels                        = array(
			'off'          => array( 'dashicons-controls-pause', __( 'Server collection is off', 'ziplogger-error-monitoring-session-replay' ), __( 'Nothing from your server is being collected or sent. Add a server API key, then switch server collection on (Server logs tab). Browser and other modules have their own switches.', 'ziplogger-error-monitoring-session-replay' ) ),
			'unconfigured' => array( 'dashicons-warning', __( 'Needs a server API key', 'ziplogger-error-monitoring-session-replay' ), __( 'Server collection is on, but events cannot be delivered until a server API key is set. They wait in the local queue.', 'ziplogger-error-monitoring-session-replay' ) ),
			'ready'        => array( 'dashicons-yes-alt', __( 'Ready', 'ziplogger-error-monitoring-session-replay' ), __( 'Server collection is on. Use "Send test event" to confirm Vanraso accepts events from this site.', 'ziplogger-error-monitoring-session-replay' ) ),
			'healthy'      => array( 'dashicons-yes-alt', __( 'Delivering normally', 'ziplogger-error-monitoring-session-replay' ), __( 'Events are reaching Vanraso.', 'ziplogger-error-monitoring-session-replay' ) ),
			'waiting'      => array( 'dashicons-clock', __( 'Events are waiting to be sent', 'ziplogger-error-monitoring-session-replay' ), __( 'Delivery runs in the background shortly after events are queued.', 'ziplogger-error-monitoring-session-replay' ) ),
			'failing'      => array( 'dashicons-warning', __( 'Delivery is failing - retrying', 'ziplogger-error-monitoring-session-replay' ), __( 'The last attempt failed. Events are kept and retried with increasing delays.', 'ziplogger-error-monitoring-session-replay' ) ),
			'blocked'      => array( 'dashicons-dismiss', __( 'Delivery is paused', 'ziplogger-error-monitoring-session-replay' ), __( 'Vanraso did not accept this site\'s credentials or endpoint. Events are kept while you fix it; saving the connection settings or sending a test event retries at once.', 'ziplogger-error-monitoring-session-replay' ) ),
			'held'         => array( 'dashicons-warning', __( 'Queued data is on hold', 'ziplogger-error-monitoring-session-replay' ), __( 'The API key or endpoint changed while events were waiting. They will not be sent to the new destination until you decide (Connection tab).', 'ziplogger-error-monitoring-session-replay' ) ),
			'overdue'      => array( 'dashicons-clock', __( 'The delivery worker is overdue', 'ziplogger-error-monitoring-session-replay' ), __( 'Events are due to be sent but the background job has not run. See the worker status below.', 'ziplogger-error-monitoring-session-replay' ) ),
			'broken'       => array( 'dashicons-dismiss', __( 'Database tables are missing', 'ziplogger-error-monitoring-session-replay' ), __( 'Deactivate and reactivate the plugin to recreate them.', 'ziplogger-error-monitoring-session-replay' ) ),
		);
		$state                         = isset( $labels[ $h['state'] ] ) ? $h['state'] : 'healthy';
		list( $icon, $title, $detail ) = $labels[ $state ];

		printf(
			'<div class="ziplogger-status ziplogger-status--%1$s" role="status"><span class="dashicons %2$s" aria-hidden="true"></span><div><strong>%3$s</strong><p>%4$s</p></div></div>',
			esc_attr( $state ),
			esc_attr( $icon ),
			esc_html( $title ),
			esc_html( $detail )
		);
	}

	/**
	 * Per-signal delivery table.
	 *
	 * @param array $h Health snapshot.
	 * @return void
	 */
	public static function delivery_table( array $h ) {
		$reason_labels = self::drop_labels();
		echo '<div class="ziplogger-scroll" role="region" tabindex="0" aria-label="' . esc_attr__( 'Delivery by signal', 'ziplogger-error-monitoring-session-replay' ) . '">';
		echo '<table class="widefat striped ziplogger-health"><caption class="screen-reader-text">' . esc_html__( 'Delivery by signal', 'ziplogger-error-monitoring-session-replay' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Signal', 'ziplogger-error-monitoring-session-replay' ), __( 'Waiting', 'ziplogger-error-monitoring-session-replay' ), __( 'Delivered', 'ziplogger-error-monitoring-session-replay' ), __( 'Last success', 'ziplogger-error-monitoring-session-replay' ), __( 'Dropped', 'ziplogger-error-monitoring-session-replay' ), __( 'Last error', 'ziplogger-error-monitoring-session-replay' ) ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( Signal::ALL as $signal ) {
			$s       = $h['signals'][ $signal ];
			$dropped = array();
			foreach ( $s['drops'] as $reason => $n ) {
				if ( $n > 0 && isset( $reason_labels[ $reason ] ) ) {
					$dropped[] = $reason_labels[ $reason ] . ': ' . number_format_i18n( $n );
				}
			}
			$error = '';
			if ( ! empty( $s['last_error']['message'] ) ) {
				$e     = $s['last_error'];
				$error = ( isset( $e['at'] ) ? Settings_Page::ago( (int) $e['at'], $h['now'] ) . ': ' : '' ) . ( ! empty( $e['status'] ) ? 'HTTP ' . (int) $e['status'] . '. ' : '' ) . (string) $e['message'];
			}
			echo '<tr>';
			echo '<th scope="row">' . esc_html( Signal::label( $signal ) ) . '</th>';
			echo '<td>' . esc_html( number_format_i18n( $s['pending'] ) ) . '</td>';
			$server_dropped = isset( $s['server_dropped'] ) ? (int) $s['server_dropped'] : 0;
			echo '<td>' . esc_html( number_format_i18n( $s['sent_events'] ) ) . ( $s['server_rejected'] > 0 ? ' <span class="description">' . esc_html( sprintf( /* translators: %s: number */ __( '(%s refused by Vanraso validation)', 'ziplogger-error-monitoring-session-replay' ), number_format_i18n( $s['server_rejected'] ) ) ) . '</span>' : '' )
				. ( $server_dropped > 0 ? ' <span class="description">' . esc_html( sprintf( /* translators: %s: number */ __( '(%s not stored: dropped by a rule in your Vanraso workspace)', 'ziplogger-error-monitoring-session-replay' ), number_format_i18n( $server_dropped ) ) ) . '</span>' : '' ) . '</td>';
			echo '<td>' . ( $s['last_success'] ? esc_html( Settings_Page::ago( $s['last_success'], $h['now'] ) ) : esc_html__( 'None yet', 'ziplogger-error-monitoring-session-replay' ) ) . '</td>';
			echo '<td>' . esc_html( $dropped ? implode( '; ', $dropped ) : '0' ) . '</td>';
			echo '<td>' . ( '' !== $error ? esc_html( $error ) : esc_html__( 'None', 'ziplogger-error-monitoring-session-replay' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The worker / WP-Cron sentence for the current state.
	 *
	 * @param array $h Health snapshot.
	 * @return string
	 */
	public static function worker_sentence( array $h ) {
		if ( $h['cron_disabled'] ) {
			return __( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Delivery only happens if a system cron runs "wp cron event run --due-now" or "wp ziplogger flush".', 'ziplogger-error-monitoring-session-replay' );
		}
		if ( $h['overdue'] ) {
			return sprintf(
				/* translators: %s: how late */
				__( 'Overdue by %s. WP-Cron only runs when someone visits the site, so a quiet site can fall behind. A system cron fixes this - see the plugin documentation.', 'ziplogger-error-monitoring-session-replay' ),
				human_time_diff( $h['now'] - $h['overdue_by'], $h['now'] )
			);
		}
		$gate = 0;
		foreach ( $h['signals'] as $s ) {
			$gate = max( $gate, $s['gate_until'] );
		}
		if ( $gate > $h['now'] ) {
			/* translators: %s: how long from now */
			return sprintf( __( 'Waiting before the next attempt (about %s).', 'ziplogger-error-monitoring-session-replay' ), human_time_diff( $h['now'], $gate ) );
		}
		if ( $h['next_run'] ) {
			/* translators: %s: how long from now */
			return $h['next_run'] > $h['now'] ? sprintf( __( 'Next run scheduled in about %s.', 'ziplogger-error-monitoring-session-replay' ), human_time_diff( $h['now'], $h['next_run'] ) ) : __( 'A run is due and will start on the next site visit.', 'ziplogger-error-monitoring-session-replay' );
		}
		return __( 'Idle. A run is scheduled automatically when items are queued.', 'ziplogger-error-monitoring-session-replay' );
	}

	/**
	 * Labels for drop reasons.
	 *
	 * @return array<string,string>
	 */
	public static function drop_labels() {
		return array(
			'overflow'    => __( 'Queue was full', 'ziplogger-error-monitoring-session-replay' ),
			'request_cap' => __( 'Per-request limit reached', 'ziplogger-error-monitoring-session-replay' ),
			'oversize'    => __( 'Too large', 'ziplogger-error-monitoring-session-replay' ),
			'unencodable' => __( 'Could not be encoded', 'ziplogger-error-monitoring-session-replay' ),
			'expired'     => __( 'Older than the retention window', 'ziplogger-error-monitoring-session-replay' ),
			'poison'      => __( 'Repeatedly failed delivery', 'ziplogger-error-monitoring-session-replay' ),
			'rejected'    => __( 'Rejected by Vanraso', 'ziplogger-error-monitoring-session-replay' ),
			'cleared'     => __( 'Cleared by an administrator', 'ziplogger-error-monitoring-session-replay' ),
			'storage'     => __( 'Local database write failed', 'ziplogger-error-monitoring-session-replay' ),
		);
	}

	/**
	 * The panel offering to send or discard data held for another destination.
	 *
	 * @param array $h Health snapshot.
	 * @return void
	 */
	public static function held_panel( array $h ) {
		if ( $h['held'] < 1 ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( sprintf( /* translators: %s: number of queued items. */ _n( '%s queued item is on hold.', '%s queued items are on hold.', $h['held'], 'ziplogger-error-monitoring-session-replay' ), number_format_i18n( $h['held'] ) ) ) . '</strong> ';
		echo esc_html__( 'They were collected for the previous API key or endpoint. A different key can belong to a different workspace, so they are not sent automatically. If the new key belongs to the same workspace (for example you rotated the key), send them; otherwise discard them. They expire on their own after the retention window.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
		echo '<div class="ziplogger-actions">';
		Settings_Page::action_form( 'ziplogger_held', __( 'Send to the current destination', 'ziplogger-error-monitoring-session-replay' ), 'secondary', 'connection', null, array( 'choice' => 'retarget' ) );
		Settings_Page::action_form( 'ziplogger_held', __( 'Discard held items', 'ziplogger-error-monitoring-session-replay' ), 'delete', 'connection', __( 'Discard the held items? They cannot be recovered.', 'ziplogger-error-monitoring-session-replay' ), array( 'choice' => 'discard' ) );
		echo '</div></div>';
	}

	/**
	 * "Open Vanraso" link to the application.
	 *
	 * @param array  $h      Health snapshot.
	 * @param string $source Site label.
	 * @return void
	 */
	public static function open_link( array $h, $source ) {
		$app = Endpoint::app_url( '' !== $h['endpoint'] ? $h['endpoint'] : Endpoint::DEFAULT_BASE );
		echo '<p class="ziplogger-open"><a class="button button-primary" href="' . esc_url( $app ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open Vanraso', 'ziplogger-error-monitoring-session-replay' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ziplogger-error-monitoring-session-replay' ) . '</span></a> ';
		printf(
			/* translators: %s: the site label, shown in code style. */
			esc_html__( 'Then search for events with source %s.', 'ziplogger-error-monitoring-session-replay' ),
			'<code>' . esc_html( $source ) . '</code>'
		);
		echo '</p>';
	}

	/**
	 * The three standard action buttons.
	 *
	 * @param string $tab Tab to return to.
	 * @return void
	 */
	public static function actions( $tab ) {
		echo '<div class="ziplogger-actions">';
		Settings_Page::action_form( 'ziplogger_test', __( 'Send test event', 'ziplogger-error-monitoring-session-replay' ), 'secondary', $tab );
		Settings_Page::action_form( 'ziplogger_flush', __( 'Deliver queued items now', 'ziplogger-error-monitoring-session-replay' ), 'secondary', $tab );
		Settings_Page::action_form( 'ziplogger_clear', __( 'Clear queue', 'ziplogger-error-monitoring-session-replay' ), 'delete', $tab, __( 'Delete every queued item that has not been delivered yet? This cannot be undone.', 'ziplogger-error-monitoring-session-replay' ) );
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'These actions use the saved settings, so save any changes first. "Send test event" works even while collection is off.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
	}

	/**
	 * Where the plugin's documentation lives.
	 */
	const DOCS_URL = 'https://wordpress.vanraso.com/docs/';
	const SITE_URL = 'https://wordpress.vanraso.com/';
	const DEMO_URL = 'https://wordpress.vanraso.com/demo/';

	/**
	 * One line pointing at the documentation site, shown under the tabs.
	 *
	 * @return void
	 */
	public static function docs_line() {
		echo '<p class="description ziplogger-docs">';
		printf(
			/* translators: 1: link to the documentation, 2: link to the demo shop. */
			esc_html__( 'Setup guide, troubleshooting and answers to common questions: %1$s. To see what each module records in a shop: %2$s.', 'ziplogger-error-monitoring-session-replay' ),
			'<a href="' . esc_url( self::DOCS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'wordpress.vanraso.com documentation', 'ziplogger-error-monitoring-session-replay' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ziplogger-error-monitoring-session-replay' ) . '</span></a>', // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- a web address.
			'<a href="' . esc_url( self::DEMO_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'the demo shop', 'ziplogger-error-monitoring-session-replay' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ziplogger-error-monitoring-session-replay' ) . '</span></a>'
		);
		echo '</p>';
	}

	/**
	 * Explanatory footnote about delivery guarantees.
	 *
	 * @return void
	 */
	public static function guarantee_note() {
		echo '<p class="description">' . esc_html__( 'Delivery is at-least-once, not exactly-once: a batch retried after a timeout carries the same idempotency key so Vanraso can recognise it, but a rare duplicate or loss is possible when the site or server dies at the wrong moment. "Accepted" means Vanraso received the event; it can take a short while to be searchable. A log that matches a drop rule you created in Vanraso (Log processing) is received and then discarded there: it is counted above as not stored.', 'ziplogger-error-monitoring-session-replay' ) . '</p>';
	}

	/**
	 * Read the last-error state helper for a signal (used by diagnostics).
	 *
	 * @param string $signal Signal.
	 * @return array
	 */
	public static function last_error( $signal ) {
		$meta = new Meta_Store();
		return $meta->get_json( $meta->sk( Meta_Store::LAST_ERROR, $signal ) );
	}
}
