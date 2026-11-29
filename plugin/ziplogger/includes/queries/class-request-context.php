<?php
/**
 * What kind of request ran the queries, WooCommerce included.
 *
 * @package ZipLogger
 */

namespace ZipLogger\WordPress\Queries;

use ZipLogger\WordPress\Tracing\Route;

defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce operation label from a fixed list (product, product_listing, product_search, cart, checkout,
 * order_received, order_creation, account, store_api:*, rest:orders, admin:orders, ...), never a URL, an id or
 * anything a visitor typed. Works for page views, admin-ajax, wc-ajax, the Store API and the REST API, and needs no
 * separate WooCommerce module: it only reads WooCommerce's own conditional functions when WooCommerce is active.
 */
final class Request_Context {

	/**
	 * Store API resources worth naming (wc/store/v1/<resource>).
	 */
	const STORE_API = array( 'cart', 'checkout', 'products', 'order', 'batch' );

	/**
	 * The WooCommerce operation of this request, or '' when WooCommerce is not active or the request is not a shop one.
	 *
	 * @return string
	 */
	public static function woocommerce_operation() {
		try {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return '';
			}
			if ( did_action( 'woocommerce_checkout_order_processed' ) || did_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
				return 'order_creation';
			}
			$context = Route::request_context();
			if ( Route::REST === $context ) {
				return self::rest_operation( Route::name( Route::REST ) );
			}
			$wc_ajax = isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to label the request; nothing is changed or output.
			if ( '' !== $wc_ajax ) {
				return self::wc_ajax_operation( $wc_ajax );
			}
			if ( Route::AJAX === $context ) {
				$action = Route::ajax_action();
				return 0 === strpos( $action, 'woocommerce_' ) ? 'ajax:' . substr( $action, 0, 60 ) : '';
			}
			if ( Route::ADMIN === $context ) {
				return self::admin_operation();
			}
			if ( Route::FRONTEND === $context && did_action( 'template_redirect' ) ) {
				return self::page_operation();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '';
	}

	/**
	 * REST routes of WooCommerce.
	 *
	 * @param string $route Normalized REST path.
	 * @return string
	 */
	private static function rest_operation( $route ) {
		if ( 1 === preg_match( '#/wc/store(?:/v\d+)?/([a-z_-]+)#', $route, $m ) ) {
			return 'store_api:' . ( in_array( $m[1], self::STORE_API, true ) ? $m[1] : 'other' );
		}
		if ( 1 === preg_match( '#/wc/v\d+/([a-z_-]+)#', $route, $m ) ) {
			$known = array( 'orders', 'products', 'customers', 'coupons', 'refunds', 'reports', 'settings', 'system_status' );
			return 'rest:' . ( in_array( $m[1], $known, true ) ? $m[1] : 'other' );
		}
		if ( false !== strpos( $route, '/wc-admin/' ) || false !== strpos( $route, '/wc-analytics/' ) ) {
			return 'rest:wc-admin';
		}
		return '';
	}

	/**
	 * WooCommerce's own AJAX endpoint (?wc-ajax=...).
	 *
	 * @param string $action Action.
	 * @return string
	 */
	private static function wc_ajax_operation( $action ) {
		$map = array(
			'checkout'                => 'checkout',
			'update_order_review'     => 'checkout',
			'apply_coupon'            => 'cart',
			'remove_coupon'           => 'cart',
			'add_to_cart'             => 'cart',
			'remove_from_cart'        => 'cart',
			'get_refreshed_fragments' => 'cart_fragments',
			'update_shipping_method'  => 'cart',
			'get_variation'           => 'product',
			'get_customer_location'   => 'checkout',
			'complete_order'          => 'checkout',
		);
		return 'wc_ajax:' . ( isset( $map[ $action ] ) ? $map[ $action ] : 'other' );
	}

	/**
	 * Admin screens of WooCommerce.
	 *
	 * @return string
	 */
	private static function admin_operation() {
		$page      = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to label the request.
		$post_type = isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to label the request.
		$screen    = Route::script();
		if ( 'wc-orders' === $page || 'shop_order' === $post_type ) {
			return 'admin:orders';
		}
		if ( 'post.php' === $screen && isset( $_GET['post'] ) && function_exists( 'get_post_type' ) && 'shop_order' === get_post_type( (int) $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to label the request.
			return 'admin:orders';
		}
		if ( 'product' === $post_type ) {
			return 'admin:products';
		}
		if ( 0 === strpos( $page, 'wc-' ) ) {
			return 'admin:' . substr( $page, 0, 40 );
		}
		return '';
	}

	/**
	 * Shop pages, from WooCommerce's conditional functions (the main query has run by template_redirect).
	 *
	 * @return string
	 */
	private static function page_operation() {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ? 'order_received' : 'checkout';
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'cart';
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return 'product';
		}
		if ( function_exists( 'is_search' ) && is_search() && 'product' === get_query_var( 'post_type' ) ) {
			return 'product_search';
		}
		if ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) {
			return 'product_listing';
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return 'account';
		}
		return '';
	}
}
