/**
 * Vanraso demo shop: Google Tag Manager.
 *
 * Code Snippets entry "Vanraso demo shop: Google Tag Manager" on wordpress.vanraso.com (scope: front-end).
 * Loads the Tag Manager container that carries the "Install Vanraso with Google Tag Manager"
 * tags (https://vanraso.com/docs.html#gtm), and pushes a `purchase` event to the dataLayer on the
 * order-received page so the event tag has something to fire on.
 */

add_action( 'wp_head', function () {
	$id = 'GTM-5WDV2JQR';
	echo '<script>window.dataLayer=window.dataLayer||[];';
	if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
		echo 'dataLayer.push({event:' . wp_json_encode( 'purchase' ) . '});';
	}
	echo '(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({' . wp_json_encode( 'gtm.start' ) . ':new Date().getTime(),event:' . wp_json_encode( 'gtm.js' ) . '});';
	echo 'var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;';
	echo 'j.src=' . wp_json_encode( 'https://www.googletagmanager.com/gtm.js?id=' ) . '+i;f.parentNode.insertBefore(j,f);';
	echo '})(window,document,' . wp_json_encode( 'script' ) . ',' . wp_json_encode( 'dataLayer' ) . ',' . wp_json_encode( $id ) . ');</script>' . PHP_EOL;
}, 1 );
