// Figures: site_ziplogger/assets/plans.json of the main repository (catalog 7ce9cf6d4332, 2026-12-29).
export default ({ group, p, h, list, btn, buttons, grid, section, hero, LINKS }) => {
  const plan = (name, price, who, items, pick) => group(`zl-card static${pick ? ' zl-pick' : ''}`, [h(3, name), p(`$${price} <small>/month</small>`, 'zl-price'), p(who), list(items)])
  return [
    hero([p('Pricing', 'zl-eyebrow'), h(1, 'The plugin is free. Vanraso plans start at $0.'), p('The WordPress plugin is open source (GPL-2.0-or-later). You pay only for the Vanraso workspace it sends data to, and there is a free plan.', 'zl-lead')]),
    section([
      grid([
        plan('Free', 0, 'For side projects and evaluation', ['3 GB of logs and traces a month', '100 session replays a month', 'Logs kept for 3 days']),
        plan('Pro', 15, 'For individual developers and small projects', ['20 GB of logs and traces a month', '5,000 session replays a month', 'Logs kept for 14 days', 'AI analysis'], true),
        plan('Team', 49, 'For development teams', ['100 GB of logs and traces a month', '25,000 session replays a month', 'Logs kept for 30 days', 'AI analysis and audit log']),
        plan('Business', 149, 'For production systems and larger teams', ['300 GB of logs and traces a month', '100,000 session replays a month', 'Logs kept for 90 days', 'AI analysis, audit log and white label']),
      ], 'cols-4'),
      p('These are the main limits. The <a href="https://vanraso.com/pricing.html">Vanraso pricing page</a> has all of them, with the rates for usage beyond a plan, and is the one that counts if the two differ.', 'zl-muted zl-center'),
      buttons(btn('Start free', LINKS.signup), btn('See full pricing', 'https://vanraso.com/pricing.html', true)),
    ], { center: true }),
  ].join('\n\n')
}
