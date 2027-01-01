const SUN = '<svg class="zl-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.4 1.4M17.6 17.6L19 19M5 19l1.4-1.4M17.6 6.4L19 5"/></svg>'
const MOON = '<svg class="zl-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>'
// The same choice and the same storage key as vanraso.com; the script runs before the page is painted.
export const theme = `<button type="button" class="zl-theme" aria-label="Switch between light and dark">${SUN}${MOON}</button>
<script>
(function () {
  var root = document.documentElement, saved = null;
  try { saved = localStorage.getItem('zl-theme'); } catch (e) {}
  var dark = saved ? saved === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
  function apply() { if (dark) root.setAttribute('data-theme', 'dark'); else root.removeAttribute('data-theme'); }
  apply();
  document.addEventListener('click', function (e) {
    if (!e.target.closest || !e.target.closest('.zl-theme')) return;
    dark = !dark; apply();
    try { localStorage.setItem('zl-theme', dark ? 'dark' : 'light'); } catch (err) {}
  });
})();
</script>`
export const brand = pic => `<a class="zl-brand" href="/" aria-label="Vanraso for WordPress, home"><img class="zl-logo-light" src="${pic('logo-light').url}" alt="Vanraso" height="24"><img class="zl-logo-dark" src="${pic('logo-dark').url}" alt="Vanraso" height="24"><span>for WordPress</span></a>`
export default ({ html, btn, buttons, pic, LINKS }) => `<!-- wp:group {"className":"zl-header","layout":{"type":"constrained"}} -->
<div class="wp-block-group zl-header"><!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} -->
<div class="wp-block-group">${html(brand(pic))}

<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group"><!-- wp:navigation {"ref":5,"overlayMenu":"mobile","layout":{"type":"flex","justifyContent":"right"},"metadata":{"ignoredHookedBlocks":["woocommerce/customer-account"]}} /-->

<!-- wp:woocommerce/mini-cart /-->

${html(theme)}

${buttons(btn('Start free', LINKS.signup))}</div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->`
