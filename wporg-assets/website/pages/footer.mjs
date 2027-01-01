export default ({ group, html, pic, LINKS }) => group('zl-footer', [html(`<div class="zl-foot">
<div><a class="zl-brand" href="https://vanraso.com/"><img class="zl-logo-light" src="${pic('logo-light').url}" alt="Vanraso" height="24"><img class="zl-logo-dark" src="${pic('logo-dark').url}" alt="Vanraso" height="24"></a>
<p>The WordPress plugin for Vanraso: errors, analytics, session replay and traces from your site, in one workspace.</p></div>
<div><b>Plugin</b><a href="/plugin/">What it does</a><a href="/docs/">Documentation</a><a href="/demo/">Demo shop</a><a href="/pricing/">Pricing</a></div>
<div><b>Get it</b><a href="${LINKS.wporg}">WordPress.org</a><a href="${LINKS.github}">Source on GitHub</a><a href="${LINKS.support}">Support forum</a><a href="${LINKS.signup}">Start free</a></div>
<div><b>Vanraso</b><a href="https://vanraso.com/">vanraso.com</a><a href="https://vanraso.com/privacy.html">Privacy</a><a href="https://vanraso.com/terms.html">Terms</a><a href="https://status.vanraso.com/">System status</a><a href="#privacy-choices" class="zl-consent-open">Privacy choices</a></div>
</div>
<div class="zl-foot-end"><span>Vanraso for WordPress, formerly ZipLogger for WordPress. GPL-2.0-or-later.</span><span>WordPress is a trademark of the WordPress Foundation. Vanraso is not affiliated with it.</span></div>
<div class="zl-consent" id="zl-consent" role="dialog" aria-label="Analytics consent" hidden>
<p class="zl-consent-title"><strong>Analytics and session replay on this demo site</strong></p>
<p>With your OK, Vanraso records page views, the demo shop journey (product views, cart, checkout start) and a masked replay of your visit (all text and inputs hidden; cart and checkout are never recorded), tied together by a random ID kept in your browser. Errors and page performance are measured either way, without any ID. <a href="https://vanraso.com/privacy.html">Privacy policy</a></p>
<div class="zl-consent-actions"><button type="button" data-zl-consent="yes">Accept</button><button type="button" data-zl-consent="no" class="zl-consent-no">No thanks</button></div>
</div>
<script>
(function () {
  var box = document.getElementById('zl-consent');
  if (!box) return;
  function decided() { return /(?:^|;\\s*)ziplogger_consent=/.test(document.cookie); }
  function optedOut() { return navigator.globalPrivacyControl === true || navigator.doNotTrack === '1'; }
  function choose(yes) {
    var api = window.ZipLoggerWP && window.ZipLoggerWP.consent;
    if (api) { if (yes) api.grant(['analytics', 'replay']); else api.revoke(['analytics', 'replay']); }
    else { document.cookie = 'ziplogger_consent=' + (yes ? 'analytics,replay' : '') + '; Max-Age=15552000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); }
    box.hidden = true;
  }
  box.addEventListener('click', function (e) { var t = e.target.closest('[data-zl-consent]'); if (t) choose(t.getAttribute('data-zl-consent') === 'yes'); });
  document.addEventListener('click', function (e) { var t = e.target.closest('.zl-consent-open'); if (t) { e.preventDefault(); box.hidden = false; } });
  if (!decided() && !optedOut()) box.hidden = false;
})();
</script>`)], { full: true })
