import fs from 'node:fs'
const live = fs.readFileSync(new URL('./live-panels.html', import.meta.url), 'utf8')
export const SHOTS = [
  ['traffic', 'Traffic: page views per page, visitors and sessions'],
  ['browser-rum', 'Browser RUM: Core Web Vitals over every page view'],
  ['product-viewed', 'Product events: product_viewed, with the product and the page'],
  ['added-to-cart', 'Product events: product_added_to_cart, with quantity and currency'],
  ['checkout-started', 'Product events: checkout_started, without names or addresses'],
  ['session-replay', 'Session replays: a masked recording of a shop visit'],
  ['issue', 'Issues: the demo JavaScript error, grouped, with its stack'],
  ['trace', 'Traces: how WordPress built one product page'],
]
export default ({ p, h, btn, buttons, html, gallery, card, grid, head, section, hero, LINKS }) => [
  hero([
    p('Demo shop', 'zl-eyebrow'),
    h(1, 'What Vanraso records in a WooCommerce shop'),
    p('Northwind Coffee is a pretend shop on this site. Walk through it, from browsing to a placed order, and read below what the plugin records at each step and where you see it.', 'zl-lead'),
    buttons(btn('Open the demo shop', '/shop/'), btn('Get the plugin', LINKS.wporg, true)),
    p('Nothing is for sale: no payment is taken, nothing ships and no emails are sent. Checkout asks only for a name and an email: please make them up. Demo orders are anonymised after a day.', 'zl-small'),
  ]),
  section([head('Step by step', 'One visit, six things to know', 'Each module has its own switch in Settings → Vanraso, and nothing is sent until you add a key and switch a module on.'), grid([
    card('browser', '1. Browse the shop', 'Browser monitoring records page-load timing, Core Web Vitals and any JavaScript error, with the page path but never its query string. Analytics adds a page view, once the visitor has consented.'),
    card('chart', '2. Open a product', 'The WooCommerce module records a product view with the product ID or SKU (your choice). Like all shopping-journey events, it is sent by the analytics script, so only with Analytics on and the visitor’s consent.'),
    card('cart', '3. Add to the cart', 'A cart change event (with consent, like the product view): which product, how many and the price in the currency’s minor units. A failing cart request shows up in browser monitoring as a failed request.'),
    card('play', '4. Start checkout', 'A checkout-started event (with consent). Session replay never records the cart, checkout or account pages, and input values are masked everywhere else.'),
    card('check', '5. Place the order', 'From the server, so it works even when scripts are blocked or consent is refused: order created and each status change, with the exact amount, item count, payment method ID and a reference that is not the order number. Card payments also send payment completed or failed.'),
    card('shield', 'Never sent', 'Names, email addresses, postal addresses, phone numbers, order keys and payment details. A thank-you page is never treated as proof of payment.'),
  ])], { alt: true }),
  section([
    head('In Vanraso', 'What the shop owner sees', 'Real screens from this demo shop’s own Vanraso workspace, after visits like yours. Visitors appear as random anonymous IDs. Click a screen to see it full size.'),
    gallery(SHOTS.map(([name, caption]) => [name, `Vanraso app screen. ${caption}`, caption])),
  ]),
  section([
    head('Live', 'What this site has sent to Vanraso', 'Read back from the Vanraso workspace by the plugin’s own dashboard panels: the last 24 hours, refreshed every five minutes. Shop events and session replays are in the workspace too; only its owner can open those.'),
    html(live),
  ], { alt: true }),
  section([h(2, 'Try it on your own shop'), p('Install the plugin, add a server key and switch on the WooCommerce module. It works with the classic and block checkouts and with High-Performance Order Storage.', 'zl-lead'), buttons(btn('Install from WordPress.org', LINKS.wporg), btn('Setup guide', '/docs/', true))], { center: true }),
].join('\n\n')
