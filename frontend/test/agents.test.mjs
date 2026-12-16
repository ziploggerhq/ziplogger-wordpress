import { test } from 'node:test';
import assert from 'node:assert/strict';
import { setupDom, baseConfig } from './env.mjs';

let env = setupDom();
const { boot } = await import('../src/index.js');
const { createAgentDetection, patternToRegExp, IGNORE_SELECTOR, wantsAgentDetection, loadDetector } = await import('../src/agents.js');
const { createConsent } = await import('../src/consent.js');

const DETECTION = { enabled: true, platform: 'wordpress', sdk: 'wordpress/1.3.0', excludePaths: ['/members/**', '/private/*'], cookieName: '__zl_bv', scriptUrl: 'https://shop.example.test/wp-content/plugins/z/assets/js/ziplogger-agents.min.js?ver=1' };

// The detector bundle is loaded lazily; in jsdom a fake stands in for it (window.__ziploggerActor).
function fakeDetector(win) {
  const seen = [];
  win.__ziploggerActor = (client, options) => { seen.push({ client, options }); return { stop() { seen.stopped = (seen.stopped || 0) + 1; } }; };
  return seen;
}

function page(cfgOverrides = {}, url = 'https://shop.example.test/') {
  env = setupDom({ url });
  const cfg = baseConfig(cfgOverrides);
  const el = env.doc.createElement('script');
  el.type = 'application/json';
  el.id = 'ziplogger-config';
  el.textContent = JSON.stringify(cfg);
  env.doc.head.appendChild(el);
  return { cfg, env };
}

test('path patterns become the expressions the SDK matches, like the server does', () => {
  const deep = patternToRegExp('/members/**');
  assert.ok(deep.test('/members'));
  assert.ok(deep.test('/members/a/b'));
  assert.ok(!deep.test('/membership'));
  const one = patternToRegExp('/private/*');
  assert.ok(one.test('/private'));
  assert.ok(one.test('/private/x'));
  assert.ok(!one.test('/private/x/y'));
  const mid = patternToRegExp('/shop/*/reviews');
  assert.ok(mid.test('/shop/hat/reviews'));
  assert.ok(!mid.test('/shop/a/b/reviews'));
  assert.ok(patternToRegExp('/Exact.html').test('/exact.html'), 'case-insensitive, dots literal');
  assert.ok(!patternToRegExp('/Exact.html').test('/exactxhtml'));
  assert.equal(patternToRegExp('no-slash'), null);
  assert.equal(patternToRegExp(''), null);
});

test('the ignore selector covers passwords, WooCommerce payment areas and data-zl-no-track', () => {
  for (const s of ['input[type="password"]', '#payment', '.wc_payment_methods', '.payment_box', '.wc-block-checkout__payment-method', '.wc-block-components-payment-method', '[data-zl-no-track]']) {
    assert.ok(IGNORE_SELECTOR.split(',').includes(s), s);
  }
  // A valid selector list: closest() must accept it.
  const p = page();
  const input = p.env.doc.createElement('input');
  input.type = 'password';
  p.env.doc.body.appendChild(input);
  assert.equal(input.closest(IGNORE_SELECTOR), input);
});

test('the detector gets the WordPress platform, the plugin version, the exclusions and the selector', () => {
  const p = page();
  const seen = [];
  const consent = createConsent({ policy: { browser: 'none' }, cookie: 'c', honorDnt: false }, { win: p.env.win, doc: p.env.doc });
  const client = { identity: { sessionId: 's' } };
  const a = createAgentDetection({ cfg: { agentDetection: DETECTION }, client, consent, attach: (c, o) => { seen.push([c, o]); return { stop() {} }; } });
  a.sync();
  assert.equal(a.state(), 'on');
  assert.equal(seen.length, 1);
  const [c, o] = seen[0];
  assert.equal(c, client);
  assert.equal(o.platform, 'wordpress');
  assert.equal(o.sdk, 'wordpress/1.3.0');
  assert.equal(o.ignoreSelector, IGNORE_SELECTOR);
  assert.equal(o.cookie, true);
  assert.equal(o.cookieName, '__zl_bv');
  assert.equal(o.excludePaths.length, 2);
  assert.ok(o.excludePaths.every((r) => r instanceof RegExp));
  a.sync();
  assert.equal(seen.length, 1, 'started once');
});

test('the detector waits for browser consent and stops when it is withdrawn', () => {
  const p = page();
  const consent = createConsent({ policy: { browser: 'required' }, cookie: 'c', honorDnt: false }, { win: p.env.win, doc: p.env.doc });
  let started = 0;
  let stopped = 0;
  const a = createAgentDetection({ cfg: { agentDetection: DETECTION }, client: {}, consent, attach: () => { started++; return { stop() { stopped++; } }; } });
  a.sync();
  assert.equal(started, 0);
  assert.equal(a.state(), 'off');
  consent.grant('browser');
  a.sync();
  assert.equal(started, 1);
  consent.revoke('browser');
  a.sync();
  assert.equal(stopped, 1);
  assert.equal(a.state(), 'off');
});

test('a detector that cannot start never breaks the page', () => {
  const p = page();
  const consent = createConsent({ policy: { browser: 'none' }, cookie: 'c' }, { win: p.env.win, doc: p.env.doc });
  const a = createAgentDetection({ cfg: { agentDetection: DETECTION }, client: {}, consent, attach: () => { throw new Error('x'); } });
  a.sync();
  assert.equal(a.state(), 'error');
});

test('boot attaches the detector only when the site switched detection on', async () => {
  assert.equal(wantsAgentDetection(baseConfig()), false);
  assert.equal(wantsAgentDetection(baseConfig({ agentDetection: { enabled: false } })), false);

  const off = page();
  const none = fakeDetector(off.env.win);
  const apiOff = boot(off.env.win, off.env.doc);
  await off.env.settle();
  assert.equal(apiOff.status().agentDetection, 'off');
  assert.equal(apiOff._internal.agents, null);
  assert.equal(none.length, 0);
  assert.equal(off.env.doc.querySelectorAll('script[src*="ziplogger-agents"]').length, 0, 'the detector bundle is not even fetched');

  const on = page({ agentDetection: DETECTION });
  const seen = fakeDetector(on.env.win);
  const api = boot(on.env.win, on.env.doc);
  await on.env.settle();
  assert.equal(api.status().agentDetection, 'on');
  assert.equal(seen.length, 1);
  assert.equal(seen[0].client._apiKey, api._internal.client._apiKey);
  assert.equal(seen[0].options.platform, 'wordpress');
  assert.equal(seen[0].options.sdk, 'wordpress/1.3.0');
  assert.equal(seen[0].options.ignoreSelector, IGNORE_SELECTOR);
});

test('boot keeps the detector off until browser consent is given, and stops it on withdrawal', async () => {
  const p = page({ agentDetection: DETECTION, consent: { policy: { browser: 'required', analytics: 'required', replay: 'required', commerce: 'none' }, honorDnt: false } });
  const seen = fakeDetector(p.env.win);
  const api = boot(p.env.win, p.env.doc);
  await p.env.settle();
  assert.equal(api.status().agentDetection, 'off');
  assert.equal(seen.length, 0);
  api.consent.grant('browser');
  await p.env.settle();
  assert.equal(api.status().agentDetection, 'on');
  assert.equal(seen.length, 1);
  p.env.win.sessionStorage.setItem('zl_bv', '{"t":"x","e":9999999999}');
  p.env.cookie('__zl_bv', 'token');
  api.consent.revoke('browser');
  assert.equal(api.status().agentDetection, 'off');
  assert.equal(seen.stopped, 1);
  assert.equal(p.env.win.sessionStorage.getItem('zl_bv'), null, 'the kept token is removed with the consent');
  assert.equal(p.env.win.sessionStorage.getItem('zl_agent_session'), null);
  assert.ok(!/__zl_bv=/.test(p.env.doc.cookie), 'and so is the cookie');
});

test('without the bundle already on the page, boot fetches it once from the configured address', async () => {
  const p = page({ agentDetection: DETECTION });
  boot(p.env.win, p.env.doc);
  await p.env.settle();
  const scripts = p.env.doc.querySelectorAll('script[src*="ziplogger-agents"]');
  assert.equal(scripts.length, 1);
  assert.equal(scripts[0].src, DETECTION.scriptUrl);
  assert.equal(p.env.win.ZipLoggerWP.status().agentDetection, 'loading');
  scripts[0].dispatchEvent(new p.env.win.Event('error'));
  await p.env.settle();
  assert.equal(p.env.win.ZipLoggerWP.status().agentDetection, 'error', 'a blocked bundle is reported, never thrown');
});

test('browser-only detection spans page loads without persisting analytics identity', () => {
  const { win, doc } = page().env;
  const sessions = [];
  const consent = { allows: k => k === 'browser' };
  for (const sessionId of ['page1', 'page2']) {
    const client = { identity: { sessionId, anonymousId: null } };
    const a = createAgentDetection({ win, doc, client, consent, cfg: { agentDetection: DETECTION },
      attach(c) { sessions.push(c.identity.sessionId); return { stop() {} }; } });
    a.sync();
    assert.equal(client.identity.sessionId, sessionId);
  }
  assert.match(sessions[0], /^sess_[0-9a-f]{20}$/);
  assert.equal(sessions[0], sessions[1]);
  assert.equal(win.sessionStorage.getItem('zl_sess'), null);
});

test('successful verification starts a new detector session even with analytics enabled', () => {
  const { win, doc } = page().env;
  win.sessionStorage.setItem('zl_agent_session', 'sess_00000000000000000000');
  win.sessionStorage.setItem('zl_bv', 'old');
  win.sessionStorage.setItem('zl_agent_block', 'old');
  const sessions = [];
  const consent = { allows: () => true };
  const client = { identity: { sessionId: 'old-analytics-session', anonymousId: 'visitor' } };
  const attach = (c) => { sessions.push(c.identity); return { stop() {} }; };
  const first = createAgentDetection({ win, doc, client, consent, cfg: { agentDetection: DETECTION }, attach });
  first.sync();
  assert.equal(sessions[0].sessionId, 'old-analytics-session');
  doc.cookie = '__zl_bv_recovery=ABCDEFGHIJKLMNOPQRSTUVWX; Path=/';
  win.dispatchEvent(new win.Event('focus'));
  assert.match(sessions[1].sessionId, /^sess_[0-9a-f]{20}$/);
  assert.notEqual(sessions[1].sessionId, 'sess_00000000000000000000');
  assert.equal(sessions[1].anonymousId, null);
  assert.equal(win.sessionStorage.getItem('zl_bv'), null);
  assert.equal(win.sessionStorage.getItem('zl_agent_block'), null);
  createAgentDetection({ win, doc, client, consent, cfg: { agentDetection: DETECTION }, attach }).sync();
  assert.equal(sessions[2].sessionId, sessions[1].sessionId);
});

test('a confirmed bot block navigates to the clean URL for the configured page', async () => {
  const p = page({}, 'https://shop.example.test/shop/?add-to-cart=10');
  const { win, doc } = p.env;
  doc.cookie = '__zl_bv=human; Path=/';
  const token = 'header.' + Buffer.from(JSON.stringify({ cls: 'bot', exp: Date.now() / 1000 + 900 })).toString('base64url') + '.sig';
  let callback, enforce = false;
  const checks = [];
  const navigations = [];
  win.fetch = async (url, init) => {
    checks.push([url, init.method]);
    return new Response(null, { status: 403, headers: enforce ? { 'X-ZipLogger-Blocked': 'bot' } : {} });
  };
  const detectorWindow = {
    location: { href: win.location.href, pathname: win.location.pathname, protocol: win.location.protocol,
      replace: url => navigations.push(url) },
    sessionStorage: win.sessionStorage,
    atob: win.atob.bind(win),
    addEventListener: win.addEventListener.bind(win),
    removeEventListener: win.removeEventListener.bind(win),
    fetch: win.fetch,
  };
  const a = createAgentDetection({ win: detectorWindow, doc, cfg: { agentDetection: DETECTION }, consent: { allows: () => true },
    client: { identity: { sessionId: 's' } },
    attach(c, options) { callback = options.onVerdict; return { token: () => token, stop() {} }; } });
  a.sync();
  callback({ classification: 'bot' });
  await p.env.settle();
  assert.match(doc.cookie, /__zl_bv_bot=header/);
  assert.match(doc.cookie, /__zl_bv=human/);
  assert.deepEqual(checks[0], ['https://shop.example.test/shop/', 'HEAD']);
  assert.deepEqual(navigations, []);
  assert.equal(a.state(), 'on');
  enforce = true;
  win.dispatchEvent(new win.Event('focus'));
  await p.env.settle();
  assert.equal(a.state(), 'off');
  assert.equal(navigations.length, 1);
  assert.match(navigations[0], /^https:\/\/shop\.example\.test\/shop\/\?zl_blocked=[0-9a-z]+$/, 'no query action, and a URL no page cache holds');
});

// A page cache that ignores the bot cookie answers the reload with the normal page: it must not reload for ever.
for (const [name, storage, search] of [
  ['the parameter is kept', false, true],
  ['a redirect removed the parameter', true, false],
]) {
  test('a cached page after the block reload opens the ZipLogger popup instead of reloading again: ' + name, async () => {
    const p = page({}, 'https://shop.example.test/shop/');
    const { win, doc } = p.env;
    doc.cookie = '__zl_bv_bot=token; Path=/';
    const navigations = [];
    let popups = 0, options, focus;
    const visit = href => {
      const a = createAgentDetection({ doc, cfg: { agentDetection: DETECTION }, consent: { allows: () => true },
        client: { identity: { sessionId: 's' } }, attach: (c, o) => { options = o; return { token: () => 'token', showBlocked() { popups++; }, stop() {} }; },
        win: {
          location: { href, pathname: '/shop/', protocol: 'https:', replace: url => navigations.push(url) },
          get sessionStorage() { if (!storage) throw new Error('off'); return win.sessionStorage; },
          addEventListener(type, fn) { if (type === 'focus') focus = fn; }, removeEventListener() {},
          fetch: async () => new Response(null, { status: 403, headers: { 'X-ZipLogger-Blocked': 'bot' } }),
        } });
      a.sync();
      return a;
    };
    visit('https://shop.example.test/shop/');
    await p.env.settle();
    assert.equal(navigations.length, 1);
    assert.equal(popups, 0);
    doc.body.innerHTML = '<p>The shop</p>';
    const a = visit(search ? navigations[0] : 'https://shop.example.test/shop/');
    await p.env.settle();
    assert.equal(navigations.length, 1, 'no second reload');
    assert.equal(popups, 1);
    assert.equal(doc.body.textContent, 'The shop', 'the page itself stays');
    assert.equal(a.state(), 'on', 'the popup needs the detector: it knows the site and leaves for the verification page');
    await focus();
    assert.equal(popups, 1, 'closed once, it does not come back on every focus');
    options.onVerify();
    assert.doesNotMatch(doc.cookie, /_bot=/);
    if (storage) assert.equal(win.sessionStorage.getItem('zl_agent_session'), null);
  });
}

test('real detector signals WordPress even when the original human cookie is HttpOnly', async () => {
  const { attachActorDetector } = await import('@ziplogger/browser/actor');
  const p = page({ agentDetection: DETECTION });
  const { win, dom, doc } = p.env;
  dom.cookieJar.setCookieSync('__zl_bv=human; Path=/; HttpOnly', win.location.href);
  const token = 'header.' + Buffer.from(JSON.stringify({ cls: 'bot', exp: Math.floor(Date.now() / 1000) + 900 })).toString('base64url') + '.sig';
  win.__ziploggerActor = attachActorDetector;
  p.env.respond(req => {
    if (req.url.endsWith('/ingest/v1/actor')) {
      return Response.json({ classification: 'bot', status: 'verified', token, tokenExpiresAt: Math.floor(Date.now() / 1000) + 900 });
    }
    if (req.method === 'HEAD') return new Response(null, { status: 200 });
    return Response.json({});
  });
  const api = boot(win, doc);
  try {
    await p.env.settle();
    doc.dispatchEvent(new win.Event('visibilitychange'));
    win.dispatchEvent(new win.Event('pagehide'));
    await p.env.settle();
    const cookies = dom.cookieJar.getCookieStringSync(win.location.href);
    assert.match(cookies, /__zl_bv=human/);
    assert.match(cookies, /__zl_bv_bot=header/);
    assert.ok(p.env.calls.some(req => req.method === 'HEAD'));
  } finally { api._internal.agents.detector()?.stop(); }
});

test('the loader refuses an address that is not http(s)', async () => {
  const p = page();
  await assert.rejects(loadDetector(p.env.win, p.env.doc, 'javascript:alert(1)'));
  await assert.rejects(loadDetector(p.env.win, p.env.doc, ''));
  assert.equal(p.env.doc.querySelectorAll('script[src]').length, 0);
});

test('an excluded page is never observed (real SDK detector)', async () => {
  const { attachActorDetector } = await import('@ziplogger/browser/actor');
  const p = page({ agentDetection: DETECTION, consent: { policy: { browser: 'required', analytics: 'required', replay: 'required', commerce: 'none' }, honorDnt: false } }, 'https://shop.example.test/members/area');
  p.env.win.__ziploggerActor = attachActorDetector;
  const api = boot(p.env.win, p.env.doc);
  api.consent.grant('browser');
  await p.env.settle();
  p.env.doc.dispatchEvent(new p.env.win.Event('pointermove'));
  await p.env.settle();
  assert.equal(p.env.callsTo('/ingest/v1/actor').length, 0);
  // SDK 0.10.0: stop() on a detector that never started (excluded page) throws a ReferenceError. The plugin
  // must absorb it: withdrawing consent here must not throw into the page.
  assert.doesNotThrow(() => api.consent.revoke('browser'));
  assert.equal(api.status().agentDetection, 'off');
});

test('the configuration the detector runs from carries no secret and nothing visitor-specific', () => {
  const p = page({ agentDetection: DETECTION });
  const text = p.env.doc.getElementById('ziplogger-config').textContent;
  const cfg = JSON.parse(text);
  assert.deepEqual(Object.keys(cfg.agentDetection).sort(), ['cookieName', 'enabled', 'excludePaths', 'platform', 'scriptUrl', 'sdk']);
  assert.ok(!/botprotect/i.test(text));
});
