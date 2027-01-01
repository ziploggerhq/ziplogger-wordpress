// Builds the block markup of the plugin's website (wordpress.vanraso.com) into out/.
//   node build.mjs [media.json]
// media.json maps a picture name to {id, url} in the site's media library (the file beside this one: the live site).
// out/site.json holds everything in one file: the pages, the template parts, the CSS and the demo shop's snippets.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const media = JSON.parse(fs.readFileSync(process.argv[2] ?? path.join(here, 'media.json'), 'utf8'))
const pic = name => media[name] ?? { id: `%%ID:${name}%%`, url: `%%URL:${name}%%` }

// ---- block helpers: the exact markup the block editor saves, so every page stays editable there ----
const attrs = o => (Object.keys(o).length ? ' ' + JSON.stringify(o).replace(/--/g, '\\u002d\\u002d').replace(/</g, '\\u003c').replace(/>/g, '\\u003e') : '')
const cls = (...c) => c.filter(Boolean).join(' ')
const group = (className, inner, { full = false, layout = 'constrained' } = {}) =>
  `<!-- wp:group${attrs({ ...(full && { align: 'full' }), className, layout: { type: layout } })} -->\n<div class="${cls('wp-block-group', full && 'alignfull', className)}">${[].concat(inner).join('\n\n')}</div>\n<!-- /wp:group -->`
const p = (html, className) => `<!-- wp:paragraph${attrs(className ? { className } : {})} -->\n<p${className ? ` class="${className}"` : ''}>${html}</p>\n<!-- /wp:paragraph -->`
const h = (level, html, { className, anchor } = {}) =>
  `<!-- wp:heading${attrs({ ...(level !== 2 && { level }), ...(className && { className }) })} -->\n<h${level} class="${cls('wp-block-heading', className)}"${anchor ? ` id="${anchor}"` : ''}>${html}</h${level}>\n<!-- /wp:heading -->`
const list = (items, ordered) =>
  `<!-- wp:list${attrs(ordered ? { ordered: true } : {})} -->\n<${ordered ? 'ol' : 'ul'} class="wp-block-list">${items.map(i => `<!-- wp:list-item -->\n<li>${i}</li>\n<!-- /wp:list-item -->`).join('\n\n')}</${ordered ? 'ol' : 'ul'}>\n<!-- /wp:list -->`
const btn = (text, href, outline) =>
  `<!-- wp:button${attrs(outline ? { className: 'is-style-outline' } : {})} -->\n<div class="${cls('wp-block-button', outline && 'is-style-outline')}"><a class="wp-block-button__link wp-element-button" href="${href}">${text}</a></div>\n<!-- /wp:button -->`
const buttons = (...b) => `<!-- wp:buttons -->\n<div class="wp-block-buttons">${b.join('\n\n')}</div>\n<!-- /wp:buttons -->`
const html = s => `<!-- wp:html -->\n${s.trim()}\n<!-- /wp:html -->`
const code = s => `<!-- wp:code -->\n<pre class="wp-block-code"><code>${s.trim().replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\[/g, '&#91;')}</code></pre>\n<!-- /wp:code -->`
const table = (head, rows) =>
  `<!-- wp:table -->\n<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr>${head.map(c => `<th>${c}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table></figure>\n<!-- /wp:table -->`
const details = (q, a) => `<!-- wp:details -->\n<details class="wp-block-details"><summary>${q}</summary>${p(a)}</details>\n<!-- /wp:details -->`
const gallery = shots =>
  `<!-- wp:gallery {"columns":2,"imageCrop":false,"linkTo":"media","sizeSlug":"full"} -->\n<figure class="wp-block-gallery has-nested-images columns-2">${shots
    .map(([name, alt, caption]) => {
      const m = pic(name)
      return `<!-- wp:image {"id":${m.id},"sizeSlug":"full","linkDestination":"media"} -->\n<figure class="wp-block-image size-full"><a href="${m.url}"><img src="${m.url}" alt="${alt}" class="wp-image-${m.id}"/></a><figcaption class="wp-element-caption">${caption}</figcaption></figure>\n<!-- /wp:image -->`
    })
    .join('\n\n')}</figure>\n<!-- /wp:gallery -->`

const ICONS = {
  logs: '<path d="M4 6h16M4 12h16M4 18h10"/>',
  browser: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18"/>',
  chart: '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
  play: '<circle cx="12" cy="12" r="9"/><path d="M10 8.5l5.5 3.5-5.5 3.5z"/>',
  trace: '<path d="M4 6h9M8 12h11M12 18h8"/>',
  cart: '<circle cx="9" cy="20" r="1"/><circle cx="18" cy="20" r="1"/><path d="M3 4h2.5l2.3 11h10.7l2-8H6.3"/>',
  shield: '<path d="M12 3l8 3v6c0 4.5-3.2 7.7-8 9-4.8-1.3-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  key: '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="M8 12l3 3 5-6"/>',
  layers: '<path d="M12 3l9 5-9 5-9-5zM3 13l9 5 9-5"/>',
  terminal: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9l3 3-3 3M13 15h4"/>',
  code: '<path d="M8 7l-5 5 5 5M16 7l5 5-5 5"/>',
}
const chip = i => html(`<span class="zl-chip" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${ICONS[i]}</svg></span>`)
const card = (icon, title, text, wide) => group(cls('zl-card', wide && 'zl-wide'), [...(icon ? [chip(icon)] : []), h(3, title), p(text)])
const step = (n, title, text) => group('zl-card static', [p(String(n), 'zl-num'), h(3, title), p(text)])
const grid = (cards, cols) => group(cls('zl-grid', cols), cards, { layout: 'default' })
const head = (eyebrow, title, text) => group('zl-section-head', [p(eyebrow, 'zl-eyebrow'), h(2, title), ...(text ? [p(text)] : [])])
const section = (inner, { alt, center, tight } = {}) => group(cls('zl-section', alt && 'alt', center && 'zl-center', tight && 'zl-tight'), inner, { full: true })
const hero = inner => group('zl-hero zl-center', inner, { full: true })

// Is 1.4.0, the first version called Vanraso, on WordPress.org? Until then the directory finds the plugin by its old name.
const RELEASED = false
const FIND = RELEASED ? 'search for “Vanraso”' : 'search for “ZipLogger”, the plugin’s name until version 1.4.0'

const LINKS = {
  wporg: 'https://wordpress.org/plugins/ziplogger-error-monitoring-session-replay/',
  support: 'https://wordpress.org/support/plugin/ziplogger-error-monitoring-session-replay/',
  github: 'https://github.com/ziploggerhq/ziplogger-wordpress',
  signup: 'https://vanraso.com/signup.html',
}

const ctx = { group, p, h, list, btn, buttons, html, code, table, details, gallery, card, step, grid, head, section, hero, pic, LINKS, RELEASED, FIND }
fs.mkdirSync(path.join(here, 'out'), { recursive: true })
for (const name of ['home', 'plugin', 'docs', 'pricing', 'demo', 'header', 'checkout-header', 'footer', 'navigation']) {
  const { default: page } = await import(`./pages/${name}.mjs`)
  const text = page(ctx)
  if (/ZipLogger(?!WP|Browser)/.test(text.replace(/formerly ZipLogger|was called ZipLogger|ZipLogger for WordPress|Settings → ZipLogger|“ZipLogger”|ZipLogger is now Vanraso|(appears|listed) as ZipLogger|Updating from ZipLogger/g, ''))) console.warn(`${name}: the old name is still in the text`)
  fs.writeFileSync(path.join(here, 'out', `${name}.html`), text.trim() + '\n')
}
fs.copyFileSync(path.join(here, 'site.css'), path.join(here, 'out', 'site.css'))
const shop = path.join(here, '..', 'demo-shop')
const snippet = f => fs.readFileSync(path.join(shop, `ziplogger-demo-${f}.php`), 'utf8').replace(/^<\?php\s*/, '').replace(/%%URL:([a-z-]+)%%/g, (_, n) => pic(n).url).trim()
const site = { snippets: {} }
for (const f of fs.readdirSync(path.join(here, 'out'))) if (/\.(html|css)$/.test(f)) site[f.split('.')[0]] = fs.readFileSync(path.join(here, 'out', f), 'utf8').trim()
for (const f of ['shop', 'live', 'gtm', 'strip', 'engage']) site.snippets[f] = snippet(f)
site.snippets.seo = fs.readFileSync(path.join(here, 'site-seo.php'), 'utf8').replace(/^<\?php\s*/, '').trim()
fs.writeFileSync(path.join(here, 'out', 'site.json'), JSON.stringify(site))
console.log('built', fs.readdirSync(path.join(here, 'out')).join(' '))
