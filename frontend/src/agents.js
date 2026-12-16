// Agent Detection: the SDK's actor detector, started only when the site switched it on and the visitor's
// consent allows browser monitoring. It measures timing statistics of pointer, scroll and key events (never
// positions, typed text or form values) and asks ZipLogger whether a person or an automated agent is at the
// keyboard. A verified person gets a short-lived token in a first-party cookie, which the plugin's server
// side checks on protected forms and APIs.
//
// The detector itself is a separate bundle (ziplogger-agents.min.js), fetched only when it is needed.

import { randomId } from './util.js';

const SECURITY_SESSION = 'zl_agent_session';
const RECOVERY_SEEN = 'zl_agent_recovery';
// One reload per page for the block page: a page cache can answer it with the normal page again.
const BLOCK_PARAM = 'zl_blocked';
const BLOCK_TRIED = 'zl_agent_block';
const BLOCK_RETRY_MS = 60000;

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
  let checking = false;
  let activeRecovery = '';
  let popupShown = false;
  const win = opts.win;
  const doc = opts.doc;

  // Keep analytics page-local when consent is absent. Only detector reports use this
  // tab-scoped id. Never send an analytics visitor id on the security-only session.
  function actorClient() {
    if (!win || !opts.client.identity) return opts.client;
    let sessionId = randomId('sess');
    let recovered = !!activeRecovery;
    try {
      const seen = win.sessionStorage.getItem(RECOVERY_SEEN);
      recovered = recovered || !!seen;
      if (activeRecovery && activeRecovery !== seen) {
        win.sessionStorage.removeItem(SECURITY_SESSION);
        win.sessionStorage.removeItem(BLOCK_TRIED);
        win.sessionStorage.removeItem('zl_bv');
        win.sessionStorage.setItem(RECOVERY_SEEN, activeRecovery);
      }
      const previous = win.sessionStorage.getItem(SECURITY_SESSION);
      if (/^sess_[0-9a-f]{20}$/.test(previous)) sessionId = previous;
      else win.sessionStorage.setItem(SECURITY_SESSION, sessionId);
    } catch (e) { /* page-local if storage is unavailable */ }
    return Object.create(opts.client, {
      identity: { get() {
        if (!recovered && (consent.allows('analytics') || consent.allows('replay'))) return opts.client.identity;
        return { sessionId, anonymousId: null };
      } },
    });
  }

  function recoveryMarker() {
    try {
      const prefix = cookieName() + '_recovery=';
      const cookie = doc.cookie.split(/;\s*/).find(c => c.startsWith(prefix));
      const value = cookie ? cookie.slice(prefix.length) : '';
      return /^[A-Za-z0-9]{24}$/.test(value) ? value : '';
    } catch (e) { return ''; }
  }

  function restartAfterRecovery() {
    const marker = recoveryMarker();
    if (!marker || marker === activeRecovery) return false;
    stop();
    start();
    return true;
  }

  // Ask the origin to apply its actual rules, including Monitor, exemptions and category
  // switches. Never replay a POST, a checkout query string or a verification return URL.
  async function checkPage() {
    if (checking || popupShown || !detector || !win || !doc || !consent.allows('browser')) return;
    if (restartAfterRecovery()) return;
    checking = true;
    try {
      if (!doc.cookie.split(/;\s*/).some(c => c.startsWith(cookieName() + '_bot='))) return;
      const url = new URL(win.location.href);
      url.search = url.hash = '';
      const response = await win.fetch(url.href, {
        method: 'HEAD', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
      });
      if (!detector || !consent.allows('browser') || response.status !== 403 ||
          response.headers.get('X-ZipLogger-Blocked') !== 'bot') return;
      if (restartAfterRecovery()) return;
      showBlock(url);
    } catch (e) { /* The origin still checks protected requests. */ }
    finally { checking = false; }
  }

  // A top-level GET lets WordPress serve the configured HTML with its own CSP. It uses the checked URL, so it
  // cannot resubmit a form or replay a query action, plus a unique parameter, so a page cache that ignores the
  // bot cookie does not answer it. If the normal page comes back all the same, reloading again would never end:
  // ZipLogger's own popup opens on the page instead (its look and texts come from Bot Protection).
  function showBlock(url) {
    const page = url.href;
    let tried = new URL(win.location.href).searchParams.has(BLOCK_PARAM);
    try {
      const last = JSON.parse(win.sessionStorage.getItem(BLOCK_TRIED) || 'null');
      if (last && last.page === page && Date.now() - last.at < BLOCK_RETRY_MS) tried = true;
      win.sessionStorage.setItem(BLOCK_TRIED, JSON.stringify({ page, at: Date.now() }));
    } catch (e) { /* the parameter alone ends the loop */ }
    if (!tried) {
      url.searchParams.set(BLOCK_PARAM, Date.now().toString(36));
      stop();
      win.location.replace(url.href);
      return;
    }
    popupShown = true;
    detector.showBlocked();
  }

  // Leaving for the verification page: the plugin's own traces of the blocked session go too. WordPress clears them
  // on the way back as well, but a page cache can answer that request first.
  function onVerify() {
    try { win.sessionStorage.removeItem(SECURITY_SESSION); win.sessionStorage.removeItem(BLOCK_TRIED); } catch (e) { /* storage off */ }
    try { doc.cookie = cookieName() + '_bot=; Path=/; Max-Age=0; SameSite=Lax'; } catch (e) { /* ignore */ }
  }

  function onVerdict(verdict) {
    if (!detector || verdict.classification !== 'bot' || !consent.allows('browser')) return;
    if (restartAfterRecovery()) return;
    const token = detector.token();
    if (!token) return;
    // This is only for cookie lifetime. PHP verifies signature, site, expiry and browser.
    const claims = JSON.parse(win.atob(token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')));
    const ttl = Math.min(3600, Math.ceil(claims.exp - Date.now() / 1000));
    if (claims.cls !== 'bot' || !(ttl > 0)) return;
    const secure = win.location.protocol === 'https:' ? '; Secure' : '';
    doc.cookie = cookieName() + '_bot=' + encodeURIComponent(token) + '; Path=/; Max-Age=' + ttl + '; SameSite=Lax' + secure;
    void checkPage();
  }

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
      const excludePaths = (Array.isArray(cfg.excludePaths) ? cfg.excludePaths : []).map(patternToRegExp).filter(Boolean);
      if (win && excludePaths.some(re => re.test(win.location.pathname))) { state = 'off'; return; }
      activeRecovery = recoveryMarker();
      detector = attach(actorClient(), {
        enabled: true,
        platform: 'wordpress',
        sdk: typeof cfg.sdk === 'string' && cfg.sdk ? cfg.sdk : 'wordpress',
        excludePaths,
        onVerdict,
        onVerify,
        maxReportMs: 8000,
        ignoreSelector: IGNORE_SELECTOR,
        cookie: true,
        cookieName: cookieName(),
      });
      state = 'on';
      if (win) {
        win.addEventListener('pageshow', checkPage);
        win.addEventListener('focus', checkPage);
        void checkPage();
      }
    } catch (e) {
      detector = null;
      state = 'error';
    }
  }

  function stop() {
    if (win) {
      win.removeEventListener('pageshow', checkPage);
      win.removeEventListener('focus', checkPage);
    }
    if (detector) { try { detector.stop(); } catch (e) { /* ignore */ } }
    detector = null;
    popupShown = false;
    if (!loading) state = 'off';
  }

  // Withdrawn consent: the token the detector kept (session storage and the script-set cookie) goes too.
  function forget() {
    try { win.sessionStorage.removeItem(SECURITY_SESSION); win.sessionStorage.removeItem(BLOCK_TRIED); win.sessionStorage.removeItem(RECOVERY_SEEN); } catch (e) { /* storage off */ }
    try { if (win && win.sessionStorage) win.sessionStorage.removeItem('zl_bv'); } catch (e) { /* storage off */ }
    try {
      doc.cookie = cookieName() + '_bot=; Path=/; Max-Age=0; SameSite=Lax';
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
    stop();
    forget();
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
