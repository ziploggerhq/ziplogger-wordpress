// End-to-end: Bot Protection, from the settings form to real requests.
//
//   docker compose -f docker-compose.e2e.yml up -d
//   node --test tests/e2e/m7-protection.test.mjs
//   OLD_ZIP=/path/to/ziplogger-1.3.1.zip node --test tests/e2e/m7-protection.test.mjs     # also upgrades from that build
//
// An administrator fills in the form in a real Chromium; after every save, plain HTTP requests show what the site
// really does. The receiver signs verification tokens with the key it publishes in the policy, like the service.
import test from 'node:test';
import assert from 'node:assert/strict';
import { SITE, MOCK, wp, wpEval, mock, waitFor, setSettings, installZip, upgradeZip, setKeys, jsonOption, runBrowser } from './lib.mjs';

const GOOD = 'zk_e2e_botprotect_key_00000000';
const OTHER = 'zk_e2e_botprotect_key_11111111';
const WRONG_SCOPE = 'zk_e2e_wrong_scope_key_000000';
const UNKNOWN = 'zk_e2e_nobody_knows_this_key_0';
const SITE_KEY = 'zbs_0123456789abcdef01234567';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

const option = (name) => wp(['option', 'get', name], { allowFail: true }).stdout;
const base = (agents = {}) => setSettings({ enabled: true, endpoint: 'http://mock:5081', source: 'e2e-site', collectors: { php_errors: false }, agents });
const form = (steps) => {
  const r = runBrowser('protectionSettings', { steps });
  assert.deepEqual(r.pageErrors, []);
  for (const s of r.steps) {
    for (const view of [s.saved, s.again, s.overview]) {
      for (const key of [GOOD, OTHER, WRONG_SCOPE, UNKNOWN, SITE_KEY]) assert.ok(!view.html.includes(key), 'no key in the page');
    }
  }
  return r.steps;
};

async function attempt(path, { token, json } = {}) {
  const r = await fetch(SITE + path, {
    method: 'POST', redirect: 'manual',
    headers: { 'user-agent': UA, accept: json ? 'application/json' : 'text/html', 'content-type': json ? 'application/json' : 'application/x-www-form-urlencoded', ...(token ? { cookie: `__zl_bv=${token}` } : {}) },
    body: json ? '{"post":1,"content":"hi"}' : 'log=x&pwd=y',
  });
  return { status: r.status, location: r.headers.get('location') || '', text: await r.text() };
}
const human = async () => (await (await fetch(`${MOCK}/__bot-token?ua=${encodeURIComponent(UA)}`)).json()).token;

/** The site stops an unverified client on every protected surface (XML-RPC is documented as not covered) and lets a verified person and plain page views through. */
async function assertProtected(why) {
  for (const path of ['/wp-login.php', '/%77p-login.php', '/wp-login.php?rest_route=/']) {
    const r = await attempt(path);
    assert.ok(r.status === 403 || r.status === 401 || (r.status === 303 && /\/verify\?/.test(r.location)), `${why}: ${path} answered ${r.status} ${r.location}`);
  }
  assert.equal((await attempt('/wp-login.php')).status, 303, `${why}: a browser is sent to verify`);
  for (const path of ['/wp-json/wp/v2/comments', '/?rest_route=/wp/v2/comments', '/wp-json/wp/v2/%63omments']) {
    const r = await attempt(path, { json: true });
    assert.ok(r.status === 403 || r.status === 401, `${why}: ${path} answered ${r.status}`);
    assert.match(r.text, /verif/i, `${why}: ${path} was answered by the plugin`);
  }
  const person = await attempt('/wp-login.php', { token: await human() });
  assert.equal(person.status, 200, `${why}: a verified person reaches the sign-in form`);
  assert.match(person.text, /loginform/);
  assert.equal((await attempt('/wp-login.php', { token: `${(await human()).slice(0, -4)}AAAA` })).status, 303, 'a forged token does not help');
  assert.equal((await fetch(`${SITE}/`)).status, 200);
}
async function assertOpen(why) {
  const r = await attempt('/wp-login.php');
  assert.equal(r.status, 200, why);
  assert.match(r.text, /loginform/, why);
}

test('the stack is up and the ZIP is installed', async () => {
  await waitFor(async () => (await fetch(`${MOCK}/__stats`)).ok, { what: 'receiver' });
  await waitFor(async () => (await fetch(`${SITE}/`)).status < 500, { what: 'WordPress', timeout: 120000 });
  if (wp(['core', 'is-installed'], { allowFail: true }).status !== 0) {
    wp(['core', 'install', '--url=http://wordpress', '--title=ZipLogger E2E', '--admin_user=admin', '--admin_password=e2e-admin-pass-1', '--admin_email=admin@example.org', '--skip-email']);
  }
  wp(['user', 'update', 'admin', '--user_pass=e2e-admin-pass-1']);
  await mock.control({ mode: 'ok' });
  installZip();
  base();
});

test('protection asked for without a key: a lasting warning, and nothing is protected', async () => {
  const [s] = form([{ protect: true, mode: 'enforce', shot: 'missing-key' }]);
  for (const view of [s.saved, s.again, s.overview]) {
    assert.equal(view.state, 'missing_key');
    assert.ok(view.bannerVisible);
    assert.ok(!view.dismissible, 'it cannot be dismissed');
    assert.match(view.banner, /NOT working[\s\S]*No Bot Protection key is set[\s\S]*To fix it/);
  }
  assert.equal(s.again.protect, true);
  await assertOpen('no key, so no protection, and the screen says so');
});

test('wrong keys are refused one by one, each with its reason', async () => {
  const [site, junk, unknown, scope] = form([{ key: SITE_KEY, shot: 'site-key' }, { key: 'my-password-12345678' }, { key: UNKNOWN }, { key: WRONG_SCOPE }]);
  assert.match(site.saved.notices, /public site key \(zbs_\.\.\.\)/);
  assert.match(junk.saved.notices, /not a Bot Protection key/);
  assert.match(unknown.saved.notices, /refused that key/);
  assert.match(scope.saved.notices, /refused that key/);
  for (const s of [site, junk, unknown, scope]) assert.equal(s.again.state, 'missing_key');
  assert.equal(option('ziplogger_botprotect_key'), '');
});

test('the right key switches protection on for real', async () => {
  const [s] = form([{ key: GOOD, shot: 'working' }]);
  assert.match(s.saved.notices, /ZipLogger accepted it/);
  assert.equal(s.again.state, 'enforce');
  assert.equal(s.overview.state, null, 'no banner elsewhere when all is well');
  await assertProtected('after saving the key');
});

test('wrong keys, an unreachable service and other saves leave working protection alone', async () => {
  const before = [jsonOption('ziplogger_settings').agents, option('ziplogger_botprotect_key')];
  const steps = form([{ key: SITE_KEY }, { key: SITE_KEY, remove: true }, { key: 'nonsense nonsense nonsense' }, { key: UNKNOWN }, { key: WRONG_SCOPE, remove: true }, { tab: 'logs' }, { tab: 'privacy' }, { tab: 'browser' }, { tab: 'connection', fill: { source: 'e2e-site' } }]);
  for (const s of steps) assert.notEqual(s.overview.state, 'missing_key');
  assert.deepEqual([jsonOption('ziplogger_settings').agents, option('ziplogger_botprotect_key')], before);
  await assertProtected('after five wrong keys and four other saves');

  await mock.control({ mode: 'down' });
  const [down] = form([{ key: OTHER }]);
  await mock.control({ mode: 'ok' });
  assert.match(down.saved.notices, /could not be checked/);
  assert.equal(option('ziplogger_botprotect_key'), GOOD);
  await assertProtected('after a failed check');
});

test('a key can be replaced, also with "remove" ticked', async () => {
  const [s] = form([{ key: OTHER, remove: true }]);
  assert.equal(s.again.state, 'enforce');
  assert.equal(option('ziplogger_botprotect_key'), OTHER);
  await assertProtected('with the new key');
});

test('a key revoked in ZipLogger is reported', async (t) => {
  t.after(() => mock.control({ mode: 'ok' }));
  await mock.control({ mode: 'auth' });
  wpEval('( new \\ZipLogger\\WordPress\\Agents\\Policy_Client() )->refresh( 5 );');
  const [s] = form([{ view: true, shot: 'revoked' }]);
  assert.equal(s.saved.state, 'refused_key');
  assert.match(s.overview.banner, /revoked/);
  await mock.control({ mode: 'ok' });
  wpEval('( new \\ZipLogger\\WordPress\\Agents\\Policy_Client() )->refresh( 5 );');
  assert.equal(form([{ view: true }])[0].saved.state, 'enforce', 'and clears by itself');
});

test('Monitor mode and switching off are shown as choices, not as faults', async () => {
  const [monitor] = form([{ mode: 'monitor' }]);
  assert.equal(monitor.again.state, 'monitor');
  assert.equal(monitor.overview.state, null);
  await assertOpen('Monitor blocks nothing');
  const [off] = form([{ mode: 'enforce', protect: false, shot: 'off' }]);
  assert.equal(off.again.state, 'off');
  assert.match(off.again.banner, /switched off in these settings/);
  assert.equal(off.overview.state, null);
  await assertOpen('switched off');
  assert.equal(form([{ protect: true }])[0].again.state, 'enforce');
  await assertProtected('switched on again with the kept key');
});

test('removing the key is said out loud', async () => {
  const [s] = form([{ remove: true }]);
  assert.equal(s.overview.state, 'missing_key');
  assert.equal(s.again.protect, true);
  await assertOpen('no key');
});

test('an undecided tab does not overwrite the verdict of another tab', async () => {
  base({ enabled: true });
  setKeys();
  for (const verdict of ['bot', 'human']) {
    const r = runBrowser('verdictTabs', { verdicts: [verdict, 'unknown'] });
    assert.deepEqual(r.pageErrors, []);
    assert.deepEqual(r.seen.map((s) => s.cookie), [verdict, verdict], JSON.stringify(r.seen));
    assert.equal(r.seen[0].sid, r.seen[1].sid, 'still the first tab\'s token');
  }
  const changed = runBrowser('verdictTabs', { verdicts: ['unknown', 'bot', 'human'] });
  assert.deepEqual(changed.seen.map((s) => s.cookie), ['unknown', 'bot', 'human'], 'a real verdict is always written');
  await mock.control({ mode: 'ok' });
});

const OLD = process.env.OLD_ZIP;
test('upgrade: a working site keeps its key, settings and protection', { skip: !OLD }, async () => {
  installZip(OLD);
  base();
  runBrowser('protectionSettings', { steps: [{ key: GOOD, protect: true, mode: 'enforce', fill: { 'ziplogger[agents][human_threshold]': '77', 'ziplogger[agents][exclude_paths]': '/hooks/**' } }] });
  await assertProtected('old version');
  const before = [jsonOption('ziplogger_settings'), option('ziplogger_botprotect_key')];
  assert.equal(before[0].agents.human_threshold, 77);
  const old = wp(['plugin', 'get', 'ziplogger-error-monitoring-session-replay', '--field=version'], { allowFail: true }).stdout;
  upgradeZip();
  const now = wp(['plugin', 'get', 'ziplogger-error-monitoring-session-replay', '--field=version']).stdout;
  assert.notEqual(now, old);
  await assertProtected('right after the upgrade, before anyone opens the settings');
  assert.equal(form([{ view: true }])[0].saved.state, 'enforce');
  assert.deepEqual([jsonOption('ziplogger_settings'), option('ziplogger_botprotect_key')], before);
});

test('upgrade: a site that saved the site key is told, and one save fixes it', { skip: !OLD }, async () => {
  installZip(OLD);
  base();
  runBrowser('protectionSettings', { steps: [{ key: SITE_KEY, protect: true, mode: 'enforce' }] });
  assert.equal(option('ziplogger_botprotect_key'), SITE_KEY, 'the old version took it');
  const before = jsonOption('ziplogger_settings').agents;
  upgradeZip();
  const [seen, fixed] = form([{ view: true, shot: 'upgraded-site-key' }, { key: GOOD }]);
  assert.equal(seen.overview.state, 'invalid_key');
  assert.match(seen.overview.banner, /public site key/);
  assert.equal(fixed.again.state, 'enforce');
  assert.deepEqual(jsonOption('ziplogger_settings').agents, before);
  await assertProtected('fixed');
});
