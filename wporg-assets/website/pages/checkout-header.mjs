// WooCommerce shows its own, shorter header at checkout: no menu, so nothing leads away from the order.
import { theme, brand } from './header.mjs'
export default ({ html, pic }) => `<!-- wp:group {"className":"zl-header","layout":{"type":"constrained"}} -->
<div class="wp-block-group zl-header"><!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} -->
<div class="wp-block-group">${html(brand(pic))}

<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group"><!-- wp:woocommerce/mini-cart {"cartAndCheckoutRenderStyle":"removed"} /-->

${html(theme)}</div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->`
