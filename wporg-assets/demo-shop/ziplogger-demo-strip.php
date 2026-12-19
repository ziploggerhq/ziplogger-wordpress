<?php
/**
 * Plugin Name: ZipLogger demo shop: "sent from this page" strip
 * Description: For the ziplogger.dev demo only. A small card in the corner of the demo shop pages that lists what this page has just sent to ZipLogger and where it shows up in the ZipLogger app.
 * Version: 1.0.0
 *
 * Install as a Code Snippets snippet ("Only run on site front-end") or as a must-use plugin.
 *
 * How it knows what was sent: it reads the plugin's own page config (#ziplogger-config: page type, product,
 * endpoint) and ZipLoggerWP.status() (modules and consent), and it watches the browser's resource timing for
 * requests to the ZipLogger endpoint (/ingest/v1/logs, /ingest/v1/events, /ingest/v1/replay, /v1/traces).
 * A line turns to "sent" only after a matching request has left the browser. Nothing is read from ZipLogger,
 * no key is used and nothing is sent anywhere by this snippet.
 *
 * Screenshots: fill $shots below with media-library URLs to add a "See it in ZipLogger" link per line.
 * Empty URLs are simply left out.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_footer', 'ziplogger_demo_strip', 50 );

function ziplogger_demo_strip() {
	if ( is_admin() || ! function_exists( 'is_woocommerce' ) ) {
		return;
	}
	$on_demo_page = is_page( 'demo' );
	if ( ! ( is_woocommerce() || is_cart() || is_checkout() || $on_demo_page ) ) {
		return;
	}

	// Screens in the ZipLogger app, one per line of the strip. Media-library URLs; '' = no link.
	$shots = array(
		'vitals'   => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-browser-rum.jpg',
		'pageview' => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-traffic.jpg',
		'product'  => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-product-viewed.jpg',
		'cart'     => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-added-to-cart.jpg',
		'checkout' => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-checkout-started.jpg',
		'replay'   => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-session-replay.jpg',
		'error'    => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-issue.jpg',
		'trace'    => 'https://ziplogger.dev/wp-content/uploads/2026/12/ziplogger-app-trace.jpg',
	);
	$data = array(
		'shots' => array_map( 'esc_url_raw', $shots ),
		'tour'  => home_url( '/demo/' ),
	);
	?>
<div id="zl-strip" class="zl-strip" hidden>
	<button type="button" class="zl-strip__head" aria-expanded="true" aria-controls="zl-strip-body">
		<span class="zl-strip__dot" aria-hidden="true"></span>
		<span class="zl-strip__title">ZipLogger: sent from this page</span>
		<span class="zl-strip__count" aria-hidden="true"></span>
		<span class="zl-strip__chev" aria-hidden="true">&#9662;</span>
	</button>
	<div id="zl-strip-body" class="zl-strip__body">
		<ul class="zl-strip__list"></ul>
		<p class="zl-strip__foot">Shown only on this demo. The shop owner sees these in their ZipLogger workspace. <a href="<?php echo esc_url( $data['tour'] ); ?>">How it works</a></p>
	</div>
</div>
<dialog id="zl-strip-shot" class="zl-strip-shot" aria-label="Screenshot of the ZipLogger app">
	<form method="dialog"><button class="zl-strip-shot__close" aria-label="Close">&times;</button></form>
	<p class="zl-strip-shot__cap"></p>
	<img alt="" loading="lazy">
</dialog>
<style>
.zl-strip{position:fixed;left:16px;bottom:16px;z-index:9990;width:300px;max-width:calc(100vw - 32px);background:#16181d;color:#e8e8ea;border:1px solid #2c2f36;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.25);font:13px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}
.zl-strip__head{all:unset;box-sizing:border-box;display:flex;align-items:center;gap:8px;width:100%;padding:10px 12px;cursor:pointer;font-weight:600}
.zl-strip__head:focus-visible{outline:2px solid #ff6a2b;border-radius:12px}
.zl-strip__dot{width:8px;height:8px;border-radius:50%;background:#ff6a2b;box-shadow:0 0 0 0 rgba(255,106,43,.6);animation:zlPulse 2s infinite}
@keyframes zlPulse{70%{box-shadow:0 0 0 8px rgba(255,106,43,0)}100%{box-shadow:0 0 0 0 rgba(255,106,43,0)}}
.zl-strip__title{flex:1}
.zl-strip__count{font-weight:500;color:#a7a9b0;font-size:12px}
.zl-strip__chev{transition:transform .2s;color:#a7a9b0}
.zl-strip.is-closed .zl-strip__chev{transform:rotate(180deg)}
.zl-strip.is-closed .zl-strip__body{display:none}
.zl-strip__body{padding:0 12px 10px;border-top:1px solid #2c2f36}
.zl-strip__list{list-style:none;margin:8px 0 0;padding:0}
.zl-strip__list li{display:grid;grid-template-columns:16px 1fr auto;gap:6px;align-items:start;padding:4px 0;border-bottom:1px solid #22252b}
.zl-strip__list li:last-child{border-bottom:0}
.zl-strip__st{font-size:12px;line-height:19px;text-align:center}
.zl-strip__st.is-sent{color:#3ecf8e}.zl-strip__st.is-wait{color:#a7a9b0}.zl-strip__st.is-off{color:#6b6e76}
.zl-strip__what b{font-weight:600;color:#fff}
.zl-strip__what small{display:block;color:#a7a9b0;font-size:12px}
.zl-strip__what code{font:12px ui-monospace,Consolas,monospace;color:#ffb38f}
.zl-strip__see{all:unset;cursor:pointer;color:#ff8a57;font-size:12px;white-space:nowrap;line-height:19px}
.zl-strip__see:hover,.zl-strip__see:focus-visible{text-decoration:underline}
.zl-strip__foot{margin:8px 0 0;color:#a7a9b0;font-size:12px}
.zl-strip__foot a{color:#ff8a57}
.zl-strip-shot{max-width:min(1200px,94vw);max-height:92vh;overflow:hidden;padding:12px;border:0;border-radius:12px;background:#16181d;color:#e8e8ea}
.zl-strip-shot::backdrop{background:rgba(0,0,0,.6)}
.zl-strip-shot img{display:block;max-width:100%;max-height:calc(92vh - 72px);width:auto;height:auto;margin:0 auto;border-radius:6px}
.zl-strip-shot__cap{margin:0 32px 8px 0;font:14px/1.4 system-ui,sans-serif}
.zl-strip-shot__close{position:absolute;right:10px;top:6px;background:none;border:0;color:#e8e8ea;font-size:24px;cursor:pointer}
@media (max-width:600px){.zl-strip{left:8px;right:8px;width:auto}}
@media (prefers-reduced-motion:reduce){.zl-strip__dot{animation:none}}
</style>
<script>
(function () {
	var DATA = <?php echo wp_json_encode( $data ); ?>;
	var root = document.getElementById('zl-strip');
	if (!root || !window.PerformanceObserver) return;

	var cfg = {};
	try { cfg = JSON.parse((document.getElementById('ziplogger-config') || {}).textContent || '{}'); } catch (e) { cfg = {}; }
	if (!cfg.endpoint) return; // the ZipLogger plugin is not on this page
	var origin = String(cfg.endpoint).replace(/\/+$/, '');
	var page = cfg.page || {};
	var product = page.commerce && page.commerce.product;

	// What a request path means.
	function kindOf(url) {
		if (url.indexOf(origin) !== 0) return '';
		var p = url.slice(origin.length).split('?')[0];
		if (p === '/ingest/v1/logs') return 'logs';
		if (p === '/ingest/v1/events') return 'events';
		if (p === '/ingest/v1/replay') return 'replay';
		if (p === '/v1/traces') return 'traces';
		return '';
	}
	var seen = { logs: 0, events: 0, replay: 0, traces: 0 };

	// Lines: id, title, detail, which request proves it, which consent it needs.
	var lines = [];
	function add(id, title, detail, kind, needs) { lines.push({ id: id, title: title, detail: detail, kind: kind, needs: needs, from: -1 }); }
	add('vitals', 'Page speed and Web Vitals', '<code>Browser RUM</code>', 'logs', 'browser');
	add('pageview', 'Page view', '<code>Traffic</code>', 'events', 'analytics');
	if (product && product.id) {
		var name = (document.querySelector('h1') || {}).textContent || ('product #' + product.id);
		add('product', 'Product viewed', esc(name.trim()) + ' &rarr; <code>Product events</code>', 'events', 'analytics');
	}
	if (page.type === 'checkout') add('checkout', 'Checkout started', 'No names or addresses &rarr; <code>Product events</code>', 'events', 'analytics');
	add('replay', 'Session replay', 'Masked recording &rarr; <code>Session replays</code>', 'replay', 'replay');
	add('trace', 'Server request trace', 'Half of visits &rarr; <code>Traces</code>', 'traces', 'browser');

	function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }

	function allows(cat) {
		var z = window.ZipLoggerWP;
		if (!z || !z.status) return false;
		var st = z.status();
		if (cat === 'browser') return !!(st.allowed && st.allowed.browser);
		if (cat === 'analytics') return !!(st.modules && st.modules.analytics && st.allowed && st.allowed.analytics);
		if (cat === 'replay') return !!(st.replay && st.replay.recording);
		return false;
	}

	var list = root.querySelector('.zl-strip__list');
	var count = root.querySelector('.zl-strip__count');

	function render() {
		var sent = 0;
		list.innerHTML = lines.map(function (l) {
			var ok = l.kind && seen[l.kind] > l.from;
			var off = !ok && l.needs && !allows(l.needs);
			var st = ok ? '<span class="zl-strip__st is-sent" title="Sent">&#10003;</span>'
				: off ? '<span class="zl-strip__st is-off" title="Not sent">&ndash;</span>'
				: '<span class="zl-strip__st is-wait" title="Waiting">&#8230;</span>';
			if (ok) sent++;
			var note = ok ? '' : off ? (l.needs === 'analytics' || l.needs === 'replay' ? ' <small>Not sent: needs your OK (Privacy choices).</small>' : ' <small>Not sent on this visit.</small>') : '';
			var shot = DATA.shots[l.id] ? '<button type="button" class="zl-strip__see" data-shot="' + l.id + '">See it &#8599;</button>' : '<span></span>';
			return '<li>' + st + '<div class="zl-strip__what"><b>' + l.title + '</b><small>' + l.detail + '</small>' + note + '</div>' + shot + '</li>';
		}).join('');
		count.textContent = sent + '/' + lines.length;
	}

	// Things that happen after the page loaded.
	function later(id, title, detail, kind, needs) {
		var l = { id: id, title: title, detail: detail, kind: kind, needs: needs, from: seen[kind] };
		lines = lines.filter(function (x) { return x.id !== id; });
		lines.splice(1, 0, l);
		render();
	}
	window.addEventListener('error', function () {
		later('error', 'JavaScript error', 'With its stack &rarr; <code>Issues</code>', 'logs', 'browser');
	});
	document.addEventListener('click', function (e) {
		var b = e.target && e.target.closest && e.target.closest('.add_to_cart_button, .single_add_to_cart_button, .wc-block-components-product-button__button');
		if (b) later('cart', 'Added to cart', '<code>Product events</code>', 'events', 'analytics');
	}, true);
	document.addEventListener('ziplogger:consent', function () { render(); });

	function take(entries) {
		var changed = false;
		entries.forEach(function (en) { var k = kindOf(en.name); if (k) { seen[k]++; changed = true; } });
		if (changed) render();
	}
	try {
		new PerformanceObserver(function (l) { take(l.getEntries()); }).observe({ type: 'resource', buffered: true });
	} catch (e) {
		take(performance.getEntriesByType('resource'));
	}
	// Status (consent, replay) settles a moment after load.
	setTimeout(render, 1500);
	setTimeout(render, 5000);

	// Open / closed, remembered for this tab.
	var head = root.querySelector('.zl-strip__head');
	function setOpen(open, remember) {
		root.classList.toggle('is-closed', !open);
		head.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (remember) { try { sessionStorage.setItem('zl_strip_closed', open ? '0' : '1'); } catch (e) {} }
	}
	head.addEventListener('click', function () { setOpen(root.classList.contains('is-closed'), true); });
	var closed = false;
	try { closed = sessionStorage.getItem('zl_strip_closed') === '1'; } catch (e) {}
	// Cart and checkout start closed so the card never sits on the form.
	setOpen(!closed && window.innerWidth > 600 && page.type !== 'checkout' && page.type !== 'cart');

	// Screenshots.
	var dlg = document.getElementById('zl-strip-shot');
	list.addEventListener('click', function (e) {
		var b = e.target.closest('[data-shot]');
		if (!b || !dlg || !dlg.showModal) return;
		var l = lines.filter(function (x) { return x.id === b.getAttribute('data-shot'); })[0];
		dlg.querySelector('img').src = DATA.shots[l.id];
		dlg.querySelector('img').alt = 'ZipLogger app: ' + l.title;
		dlg.querySelector('.zl-strip-shot__cap').textContent = 'In the shop owner\u2019s ZipLogger: ' + l.title;
		dlg.showModal();
	});

	function lift() {
		var n = document.querySelector('.woocommerce-store-notice');
		var r = n && getComputedStyle(n).display !== 'none' ? n.getBoundingClientRect() : null;
		var h = r && r.height > 0 && r.bottom >= window.innerHeight - 2 ? r.height : 0;
		root.style.bottom = (16 + h) + 'px';
	}
	lift();
	// WooCommerce shows the store notice from its own script, after this one runs.
	window.addEventListener('load', lift);
	setTimeout(lift, 800);
	setTimeout(lift, 2500);
	window.addEventListener('resize', lift);
	document.addEventListener('click', function () { setTimeout(lift, 50); });

	render();
	root.hidden = false;
})();
</script>
	<?php
}
