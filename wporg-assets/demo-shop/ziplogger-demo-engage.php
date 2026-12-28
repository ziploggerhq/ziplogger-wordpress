<?php
/**
 * ZipLogger demo shop: Engage.
 *
 * Code Snippets entry "ZipLogger demo shop: Engage" on ziplogger.dev (scope: front-end). Shows the messages, tours and
 * surveys of ZipLogger > Engage (workspace ZipLogger WP). Uses the ZipLogger plugin's own page configuration, so there
 * is no key in here. Deactivate the snippet to take it off the site.
 *
 * Push notifications: serves the SDK's service worker at /ziplogger-sw.js and adds a button to the footer. The browser is
 * only asked for permission when somebody presses it; the same button turns notifications off again.
 */

add_action( 'init', function () {
	if ( '/ziplogger-sw.js' !== wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) {
		return;
	}
	header( 'Content-Type: text/javascript; charset=utf-8' );
	header( 'Cache-Control: no-cache, max-age=0' );
	header( 'X-Content-Type-Options: nosniff' );
	// ziplogger-sw.js of @ziplogger/browser 0.17.0, unchanged.
	echo <<<'ZLSW'
/*
 * ZipLogger push notifications. Serve this file from your own site, at the top level (https://example.com/ziplogger-sw.js),
 * or add importScripts('/ziplogger-sw.js') to the service worker you already have and pass its address to attachEngage:
 * attachEngage(zl, { serviceWorker: '/sw.js' }). Without that option this file is registered and replaces yours.
 */
'use strict'
;(() => {
  const web = (url) => { try { const u = new URL(url, self.location.origin); return u.protocol === 'https:' || u.origin === self.location.origin || (u.protocol === 'http:' && u.hostname === 'localhost') ? u.href : null } catch { return null } }
  // Counting never keeps a notification from showing or opening.
  const tell = (track, what) => { const u = track && web(track); return u ? fetch(`${u}/${what}`, { method: 'POST', mode: 'cors', credentials: 'omit' }).catch(() => {}) : Promise.resolve() }

  self.addEventListener('push', (event) => {
    let d = null
    try { d = event.data && event.data.json() } catch { /* not ours */ }
    if (!d || d.zl !== 1) return
    event.waitUntil(Promise.all([
      self.registration.showNotification(d.title || '', { body: d.body || undefined, icon: (d.icon && web(d.icon)) || undefined, image: (d.image && web(d.image)) || undefined, tag: `zl-${d.id}`, data: { zl: 1, url: d.url, track: d.track } }),
      tell(d.track, 'shown'),
    ]))
  })

  self.addEventListener('notificationclick', (event) => {
    const d = event.notification.data
    if (!d || d.zl !== 1) return
    event.notification.close()
    const url = web(d.url || '/')
    event.waitUntil(Promise.all([
      tell(d.track, 'clicked'),
      (async () => {
        if (!url) return
        const open = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
        const same = open.find((c) => c.url === url)
        if (same) await same.focus(); else await self.clients.openWindow(url)
      })(),
    ]))
  })
})()
ZLSW;
	exit;
}, 0 );

add_action( 'wp_footer', function () {
	?>
<style>
.zl-push{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin-top:20px;font-size:14px}
.zl-push[hidden]{display:none}
.zl-push button{font:inherit;font-weight:600;color:var(--zl-text);background:transparent;border:1px solid var(--zl-border);border-radius:8px;padding:8px 14px;cursor:pointer}
.zl-push button:hover{border-color:var(--zl-text2)}
.zl-push button:disabled{opacity:.6;cursor:default}
</style>
<script>
/* ZipLogger Engage on ziplogger.dev: starts with the visitor's analytics consent, stops when it is withdrawn. */
(function () {
  var sdk = 'https://cdn.jsdelivr.net/npm/@ziplogger/browser@0.17.0/', running = null, loading = false, bar = null, on = false;
  function allowed() { var z = window.ZipLoggerWP; return !!(z && z.booted && z.consent.allows('analytics')); }
  function sync() {
    if (!allowed()) { if (running) stop(); return; }
    if (running || loading) return;
    var cfg; try { cfg = JSON.parse(document.getElementById('ziplogger-config').textContent); } catch (e) { return; }
    loading = true;
    Promise.all([import(sdk + 'index.js'), import(sdk + 'engage.js')]).then(function (m) {
      loading = false;
      if (!allowed()) return;
      // Its own client: the plugin's carries SDK 0.11, from before Engage. It sends no logs, events or sessions, and shares the visitor's id.
      var zl = new m[0].ZipLoggerBrowser({ endpoint: cfg.endpoint, apiKey: cfg.key, source: cfg.source, environment: cfg.environment, trackSessions: false });
      running = m[1].attachEngage(zl);
      window.ziploggerEngage = running;
      paint();
    }).catch(function () { loading = false; /* the shop works without it */ });
  }
  // Without consent nothing may be sent to this visitor either: the notifications go first, then Engage itself.
  function stop() {
    var was = running; running = null; if (bar) bar.hidden = true;
    Promise.race([was.push.unsubscribe(), new Promise(function (r) { setTimeout(r, 4000); })]).catch(function () {}).then(function () { was.close(); });
  }
  function build() {
    var footer = document.querySelector('.zl-footer'); if (!footer) return null;
    var box = document.createElement('div'), button = document.createElement('button'), note = document.createElement('span');
    box.className = 'zl-push'; box.hidden = true; button.type = 'button'; note.setAttribute('role', 'status');
    box.append(button, note); footer.append(box);
    button.addEventListener('click', function () {
      if (!running) return;
      button.disabled = true;
      (on ? running.push.unsubscribe() : running.push.requestPermission()).then(function (r) { paint(r.status); }, function () { paint('failed'); });
    });
    return { get hidden() { return box.hidden; }, set hidden(v) { box.hidden = v; }, button: button, note: note };
  }
  var said = {
    subscribed: 'Notifications are on in this browser.', unsubscribed: 'Notifications are off.',
    denied: 'Your browser blocks notifications from this site. You can change that in its site settings.',
    dismissed: 'Nothing was turned on.', failed: 'That did not work. Please try again later.', not_configured: 'That did not work. Please try again later.'
  };
  function paint(result) {
    var engage = running; if (!engage) return;
    engage.push.status().then(function (state) {
      if (engage !== running) return;
      if (!bar) bar = build();
      if (!bar || state === 'unsupported') return;
      on = state === 'subscribed';
      bar.button.disabled = false;
      bar.button.hidden = state === 'denied';
      bar.button.textContent = on ? 'Turn off notifications' : 'Get plugin news as notifications';
      bar.note.textContent = said[result || (state === 'not_subscribed' ? '' : state)] || 'New versions of the ZipLogger plugin, in this browser. Turn it off here whenever you like.';
      bar.hidden = state === 'denied' && !result;
    }).catch(function () { /* no button then */ });
  }
  document.addEventListener('ziplogger:ready', sync);
  document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-zl-consent]')) setTimeout(sync, 0); });
  sync();
})();
</script>
	<?php
}, 99 );
