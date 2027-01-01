<?php
/**
 * Vanraso for WordPress: search engines and old addresses.
 *
 * Code Snippets entry "Vanraso for WordPress: SEO and old addresses" on wordpress.vanraso.com (scope: run everywhere).
 *
 * 1. No public user accounts: no users sitemap, no author archives, no /wp/v2/users for visitors, oEmbed author
 *    is the brand.
 * 2. The demo shop stays usable but out of search engines: products, product categories and the
 *    shop/cart/checkout/account pages are left out of the sitemap, and catalogue pages get noindex.
 * 3. Old static-site URLs (/pricing.html, /features.html, ...) go to the same page on vanraso.com; /index.html and a
 *    literal /* go home.
 * 4. robots.txt blocks WooCommerce ?wc-ajax= endpoints.
 * 5. A description and a sharing card for every page of the site.
 *
 * ziplogger.dev, the site's address until January 2027, is redirected page by page (301) by a Cloudflare rule, not here.
 */

// 1. User accounts.
add_filter( 'wp_sitemaps_add_provider', function ( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}, 10, 2 );

add_action( 'template_redirect', function () {
	if ( is_author() ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}, 1 );

add_filter( 'rest_endpoints', function ( $endpoints ) {
	if ( current_user_can( 'list_users' ) ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		if ( 0 === strpos( $route, '/wp/v2/users' ) ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
} );

add_filter( 'oembed_response_data', function ( $data ) {
	$data['author_name'] = 'Vanraso';
	$data['author_url']  = home_url( '/' );
	return $data;
} );

// 2. Demo shop out of the index.
add_filter( 'wp_sitemaps_post_types', function ( $types ) {
	unset( $types['product'] );
	return $types;
} );

add_filter( 'wp_sitemaps_taxonomies', function ( $taxonomies ) {
	unset( $taxonomies['product_cat'], $taxonomies['product_tag'] );
	return $taxonomies;
} );

add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'page' === $post_type && function_exists( 'wc_get_page_id' ) ) {
		$ids = array();
		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $page ) {
			$id = (int) wc_get_page_id( $page );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		$existing             = isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array();
		$args['post__not_in'] = array_merge( $existing, $ids );
	}
	return $args;
}, 10, 2 );

add_filter( 'wp_robots', function ( $robots ) {
	if ( function_exists( 'is_shop' ) && ( is_shop() || is_product() || is_product_taxonomy() ) ) {
		$robots['noindex'] = true;
		$robots['follow']  = true;
	}
	return $robots;
} );

// 3. Old static-site URLs.
add_action( 'template_redirect', function () {
	if ( ! is_404() ) {
		return;
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$path = wp_parse_url( $uri, PHP_URL_PATH );
	if ( ! is_string( $path ) ) {
		return;
	}
	$path = rawurldecode( $path );
	if ( '/index.html' === $path || '/*' === $path ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
	if ( preg_match( '#^/((?:[a-z0-9-]+/)*[a-z0-9-]+\.html)$#', $path, $m ) ) {
		wp_redirect( 'https://vanraso.com/' . $m[1], 301 ); // phpcs:ignore WordPress.Security.SafeRedirect -- fixed external host.
		exit;
	}
}, 5 );

// 4. robots.txt.
add_filter( 'robots_txt', function ( $output ) {
	$rules = "Disallow: /*?wc-ajax=\nDisallow: /*?*wc-ajax=\n";
	$pos   = strpos( $output, "\nSitemap:" );
	if ( false === $pos ) {
		return rtrim( $output ) . "\n" . $rules;
	}
	return rtrim( substr( $output, 0, $pos ) ) . "\n" . $rules . substr( $output, $pos );
}, 99 );

// 5. Titles, descriptions and the sharing card.
function vanraso_site_seo() {
	$pages = array(
		'plugin'  => array( 'WordPress monitoring plugin: errors, replay, traces', 'What the free Vanraso plugin for WordPress sends: PHP and JavaScript errors, Core Web Vitals, analytics, masked session replay, traces and WooCommerce events. Every module is off until you switch it on.' ),
		'docs'    => array( 'Setup guide for the WordPress plugin', 'Install the Vanraso plugin for WordPress, connect it to a workspace, choose modules, set up consent, deliver reliably, find slow SQL queries and use Google Tag Manager.' ),
		'pricing' => array( 'Pricing for WordPress sites', 'The Vanraso plugin for WordPress is free and open source. Vanraso workspaces start at $0, and paid plans at $15 per month.' ),
		'demo'    => array( 'WooCommerce monitoring demo shop', 'Walk through a pretend WooCommerce shop and see what the Vanraso plugin records at each step: page views, products, cart, checkout, orders and errors.' ),
	);
	if ( is_front_page() ) {
		return array( '', 'See what broke on your WordPress site: PHP and JavaScript errors, analytics, masked session replay, traces and WooCommerce events in one workspace. Free, open-source plugin.' );
	}
	foreach ( $pages as $slug => $seo ) {
		if ( is_page( $slug ) ) {
			return $seo;
		}
	}
	return null;
}

add_filter( 'document_title_parts', function ( $parts ) {
	$seo = vanraso_site_seo();
	if ( $seo && $seo[0] ) {
		$parts['title'] = $seo[0];
	}
	return $parts;
} );

add_action( 'wp_head', function () {
	$seo = vanraso_site_seo();
	if ( ! $seo ) {
		return;
	}
	$tags = array(
		'og:site_name'   => 'Vanraso for WordPress',
		'og:type'        => 'website',
		'og:title'       => wp_get_document_title(),
		'og:description' => $seo[1],
		'og:url'         => is_front_page() ? home_url( '/' ) : get_permalink(),
		'og:image'       => 'https://vanraso.com/assets/og-image.png',
	);
	echo '<meta name="description" content="' . esc_attr( $seo[1] ) . '">' . "\n";
	foreach ( $tags as $name => $value ) {
		echo '<meta property="' . esc_attr( $name ) . '" content="' . esc_attr( html_entity_decode( $value, ENT_QUOTES ) ) . '">' . "\n";
	}
	echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
}, 2 );
