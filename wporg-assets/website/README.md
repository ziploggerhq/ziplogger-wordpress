# wordpress.vanraso.com

The pages, styles and snippets of the plugin's site. The site is WordPress with the twentytwentyfive theme and WooCommerce.

```bash
node build.mjs   # writes out/: one file per page, site.css, and site.json with everything
```

- `pages/*.mjs`: the pages and the header, footer and checkout header, as block markup.
- `site.css`: goes into the site's global styles.
- `media.json`: id and address of each picture in the site's media library. `media/` holds the logos and the site icon.
- `site-seo.php` and `../demo-shop/*.php`: the code snippets that run on the site.
- `RELEASED` in `build.mjs`: set it to `true` and publish again once version 1.4.0 is on WordPress.org.

After publishing, clear the SiteGround cache (admin bar, **Purge SG Cache**), or visitors keep the old pages.
