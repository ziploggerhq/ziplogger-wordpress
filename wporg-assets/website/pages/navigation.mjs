const link = (label, url) => `<!-- wp:navigation-link {"label":"${label}","url":"${url}","kind":"custom"} /-->`
export default () => [link('Plugin', '/plugin/'), link('Docs', '/docs/'), link('Demo shop', '/demo/'), link('Pricing', '/pricing/')].join('\n\n')
