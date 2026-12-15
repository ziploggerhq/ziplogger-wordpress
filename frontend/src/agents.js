// Agent Detection: the SDK's actor detector, started only when the site switched it on and the visitor's
// consent allows browser monitoring. It measures timing statistics of pointer, scroll and key events (never
// positions, typed text or form values) and asks ZipLogger whether a person or an automated agent is at the
// keyboard. A verified person gets a short-lived token in a first-party cookie, which the plugin's server
// side checks on protected forms and APIs.
//
// The detector itself is a separate bundle (ziplogger-agents.min.js), fetched only when it is needed.

// Nothing inside these is measured at all: password fields, WooCommerce payment areas (classic checkout and
// the block checkout) and anything the site marks with data-zl-no-track.
export const IGNORE_SELECTOR = [
  'input[type="password"]',
  '#payment',
  '.wc_payment_methods',
  '.payment_box',
  '.wc-block-checkout__payment-method',
  '.wc-block-components-payment-method',
  '.wc-block-components-payment-methods',
  '.wc-block-components-radio-control-accordion-content',
  '[data-zl-no-track]',
  '[data-lab-ignore]',
].join(',');

/**
 * The plugin's path patterns ("/members/*", "/webhooks/**") as the regular expressions the SDK expects:
 * "*" matches within one segment, "**" anything, and "/x/*" also covers "/x" itself (as on the server).
 */
export function patternToRegExp(pattern) {
  let p = String(pattern || '').trim().toLowerCase();
  if (!p || p.charAt(0) !== '/') return null;
  if (p.length > 1 && /\/$/.test(p) && !/\*\/$/.test(p)) p = p.replace(/\/+$/, '');
  let tail = '';
  const deep = /\/\*\*$/.test(p);
  const one = !deep && /\/\*$/.test(p);
  if (deep || one) {
    p = p.slice(0, p.lastIndexOf('/'));
    tail = deep ? '(?:/.*)?' : '(?:/[^/]*)?';
  }
  let src = '';
  for (let i = 0; i < p.length; i++) {
    const c = p.charAt(i);
    if (c === '*') {
      if (p.charAt(i + 1) === '*') { src += '.*'; i++; } else src += '[^/]*';
    } else src += c.replace(/[.+?^${}()|[\]\\]/g, '\\$&');
  }
  try { return new RegExp('^' + src + tail + '$', 'i'); } catch (e) { return null; }
}

/**
 * Starts (and on consent changes, stops or restarts) the detector.
 * @returns {{ state: function(): string, sync: function(): void, detector: function(): object|null }}
 */
export function createAgentDetection(opts) {
  const cfg = opts.cfg.agentDetection;
  const consent = opts.consent;
  let detector = null;
  let state = 'off';
  let attach = opts.attach || null;
  let loading = false;

  function start() {
    if (detector) return;
    if (!attach) {
      if (loading || typeof opts.load !== 'function') return;
      loading = true;
      state = 'loading';
      Promise.resolve()
        .then(opts.load)
        .then(function (fn) {
          loading = false;
          if (typeof fn !== 'function') throw new Error('no detector');
          attach = fn;
          if (consent.allows('browser')) start(); else state = 'off';
        })
        .catch(function () { loading = false; state = 'error'; });
      return;
    }
    try {
      detector = attach(opts.client, {
        enabled: true,
        platform: 'wordpress',
        sdk: typeof cfg.sdk === 'string' && cfg.sdk ? cfg.sdk : 'wordpress',
        excludePaths: (Array.isArray(cfg.excludePaths) ? cfg.excludePaths : []).map(patternToRegExp).filter(Boolean),
        ignoreSelector: IGNORE_SELECTOR,
        cookie: true,
        cookieName: cookieName(),
      });
      state = 'on';
    } catch (e) {
      detector = null;
      state = 'error';
    }
  }

  function stop() {
    if (detector) { try { detector.stop(); } catch (e) { /* ignore */ } }
    detector = null;
    if (!loading) state = 'off';
  }

  // Withdrawn consent: the token the detector kept (session storage and the script-set cookie) goes too.
  function forget() {
    const win = opts.win;
    const doc = opts.doc;
    try { if (win && win.sessionStorage) win.sessionStorage.removeItem('zl_bv'); } catch (e) { /* storage off */ }
    try {
      if (doc && cookieName() && new RegExp('(?:^|; )' + cookieName() + '=').test(doc.cookie)) {
        doc.cookie = cookieName() + '=; Path=/; Max-Age=0; SameSite=Lax';
      }
    } catch (e) { /* ignore */ }
  }

  function cookieName() {
    return typeof cfg.cookieName === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(cfg.cookieName) ? cfg.cookieName : '__zl_bv';
  }

  function sync() {
    if (consent.allows('browser')) { start(); return; }
    const had = detector !== null;
    stop();
    if (had) forget();
  }

  return { sync: sync, state: function () { return state; }, detector: function () { return detector; } };
}

/** Load the detector bundle once (the same way the replay recorder is loaded). */
export function loadDetector(win, doc, url) {
  return new Promise(function (resolve, reject) {
    if (typeof win.__ziploggerActor === 'function') { resolve(win.__ziploggerActor); return; }
    if (!url || !/^https?:\/\//i.test(url)) { reject(new Error('no detector url')); return; }
    const s = doc.createElement('script');
    s.async = true;
    s.src = url;
    s.onload = function () { typeof win.__ziploggerActor === 'function' ? resolve(win.__ziploggerActor) : reject(new Error('detector missing')); };
    s.onerror = function () { reject(new Error('detector blocked')); };
    (doc.head || doc.documentElement).appendChild(s);
  });
}

/** Whether the page configuration asks for detection. */
export function wantsAgentDetection(cfg) {
  return !!(cfg && cfg.agentDetection && cfg.agentDetection.enabled === true);
}
