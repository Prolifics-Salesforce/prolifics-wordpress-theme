# Prolifics WordPress theme

The Prolifics website as a WordPress theme. Same design and page addresses as the static build; content is edited in
WordPress, articles and events can be published from WordPress or from HubSpot, and enquiry forms are sent to HubSpot.

## Install (about ten minutes)

1. WordPress 6.4 or newer, PHP 7.4 or newer, installed at the root of the domain (not in a sub-folder).
2. Appearance > Themes > Add New > Upload Theme, choose the zip, then Activate.
3. Click **Finish setup** in the notice (or Appearance > Site Setup) and press **Create the site pages**.
   This creates the 104 pages, sets the home page, adds the article categories and sets the page addresses.
4. Delete the WordPress samples: the "Hello world!" article and the "Sample Page".
5. Settings > HubSpot: paste the private app token, Hub ID, form ID, blog ID and table names, then
   **Save and test the connection** and **Save and sync now**.

## Who edits what

| I want to... | Where |
|---|---|
| Change words, links or pictures on a page | Pages > open the page > change the boxes > Update |
| Add a page with an existing layout | Pages > hover a page > Duplicate |
| Add a simple text page | Pages > Add New (normal WordPress editor) |
| Publish a blog, news item, case study or planning guide | Articles > Add New, pick one category |
| Publish a one pager (PDF) or a video | One Pagers & Videos > Add New |
| Publish an event | Events > Add New |
| Change menu labels, menu links or footer text | Appearance > Header & Footer |
| Publish from HubSpot instead | Publish in HubSpot; it appears on the site at the next sync |

## WordPress and HubSpot together

- **HubSpot to WordPress.** Published posts of the HubSpot blog (tagged Blog, News, Case Study or Planning Guide)
  and rows of the two HubDB tables are copied into WordPress on a schedule (default every 15 minutes) or with
  **Save and sync now**. They appear in the same Resources library and Events page as WordPress content.
- **WordPress to HubSpot (two-way sync, a tick box under Settings > HubSpot).** With it on, both systems hold the
  same content:
  - an article, one pager, video or event created in WordPress is created in HubSpot;
  - an edit made in WordPress is saved to HubSpot, usually within a minute;
  - an item moved to the Trash (or back to draft) in WordPress is unpublished in HubSpot, and restoring it publishes
    it again. Nothing is ever permanently deleted in HubSpot;
  - if the same item is changed in both places before a sync, the newest change is kept.
- With two-way sync off, HubSpot content is read only: a copy changed in WordPress is put back to match HubSpot.
- Content unpublished in HubSpot leaves the site. If HubSpot cannot be reached, everything on the site stays.
- **Forms.** Every "Talk to Our Experts" form and event registration is posted from the server to the HubSpot Forms
  API. No HubSpot script runs in the visitor's browser, and nothing a visitor types is stored in WordPress.
- The scheduled sync uses WordPress cron, which runs when the site gets visits. On a quiet site, ask the host to call
  `wp-cron.php` every few minutes.

Things to know about two-way sync:

- The key needs write permission: `content` and `hubdb` (service keys: also `hubdb.rows.write`, `hubdb.tables.write`).
- Saving a HubDB change publishes that table, which also publishes any other unpublished edits waiting in it.
- Pictures are sent to HubSpot only when they have a public https address (not from a site on your own computer).
- Text arriving from HubSpot is reduced to simple formatting (headings, lists, links, images, tables). An article
  with special WordPress blocks keeps them until someone edits that article in HubSpot.
- A new HubSpot post uses the blog author and address folder of the most recent post of the same type.

### HubSpot token

Create a service key (or private app) with the scopes `content`, `hubdb` and `forms`. For extra safety the token can
live in `wp-config.php` instead of the database:

    define( 'PROLIFICS_HUBSPOT_TOKEN', 'pat-...' );

Turn reCAPTCHA off on the HubSpot forms that receive submissions: HubSpot rejects server submissions otherwise.

## Things to know

- Layouts are fixed on purpose: editors change content, not design. A new section type or layout change is a
  developer task (edit the page's template in the `_pl_template` field, or rebuild with `dev/convert.py`).
- The desktop menu and the mobile menu are separate lists under Header & Footer; change a menu item in both.
- Lead form text and its dropdown options are part of each page's layout and are not editable in the boxes.
- With an SEO plugin (Yoast, Rank Math and others) active, the theme stops printing its own title, description and
  social tags and leaves them to the plugin.
- Old addresses keep working: /happenings, /solutions, /dark, /light and the three old guide addresses redirect.
- Behind a CDN or proxy, add a `prolifics_lead_ip` filter that returns the visitor's address so the form's
  rate limit (5 per 10 minutes per address) counts visitors, not the proxy.

## Rebuilding from the static site generator (developers)

`dev/convert.py <dist folder> <theme folder>` regenerates `data/` and `assets/` from a fresh static build.
Afterwards run Site Setup with "Replace pages" ticked for pages whose layout changed (this discards edits made to
those pages in WordPress).

## 1.0.3: speed, accessibility and search checks (Lighthouse / PageSpeed)

- Page styles are printed inside the page, so nothing blocks the first paint (`prolifics_inline_css` filter switches this off).
- `inc/polish.php` tidies every public page as it is sent: heading levels never skip (via `aria-level`, the look is unchanged), list roles are valid, theme images get `width`/`height` and a smaller copy for ordinary screens (`srcset`). Sizes come from `assets/images.json`.
- `assets/theme/a11y.css` darkens the faintest grey and blue text to WCAG AA contrast and lightens the footer small print.
- `assets/.htaccess` tells browsers to keep theme images, fonts, styles and scripts for a year (Apache hosting). If you replace a theme image, give the new file a new name.
- Oversized logos and photos were resized and recompressed (`dev/optimize_images.py`), page scripts minified.
- The home page slideshow starts on the first sign of a visitor (mouse, scroll, tap, key) or after 60 seconds (1.0.4) (`dev/patch_js.py`).
- After re-running `dev/convert.py`, run `dev/patch_js.py` and `dev/optimize_images.py` again.
- 1.0.5: stand-in fonts sized like Inter (in `assets/theme/a11y.css`) so text does not jump when the web fonts arrive (layout shift).
- 1.0.6: Settings > HubSpot has a HubSpot tracking option: the cookie banner names HubSpot and its cookies are cleared on withdrawal; the theme can also load the script itself (leave that off when Tag Manager already loads it).

## 1.0.7: fixes from the end-to-end test of 4 December 2026

- **Login surface** (`inc/harden.php`): XML-RPC answers 403; the REST user list and `?author=` pages are closed to visitors; 5 wrong passwords pause sign-in from that address for 15 minutes; the sign-in page no longer says whether a user name exists.
- **Headers**: the theme writes a marked block ("Prolifics") into the site's `.htaccess`: HSTS, Content-Security-Policy for public pages, no `X-Powered-By`, and `readme.html`, `license.txt` and `xmlrpc.php` denied. After writing, the theme requests the home page once and removes the block again if the server errors. On other servers the theme sends the headers itself. Policy and mode: Settings > HubSpot > Security.
- **Enquiry form guard** (`assets/theme/guard.js`, `inc/lead.php`): a submission needs a one-time token from `/pl-api/token` plus a short browser calculation. No CAPTCHA box, no third party. Fields carry `maxlength`.
- **Page cache**: works with WP Super Cache, W3 Total Cache, WP Rocket and LiteSpeed Cache; the cache is cleared whenever content is saved or a HubSpot sync finishes.
- **Search**: the resource library search reads article text as well as titles and summaries.
- **Search-result tags**: titles are kept to 60 characters and descriptions to 70 to 160; structured data names this site's own address.
- **Images**: HubSpot images are requested at 800 and 1600 pixels wide (not the original upload) and carry width and height.
- `/favicon.ico` serves the theme icon; `/llms.txt` lists the site's pages for AI assistants.

## 1.0.8: built for a page cache (6 December 2026)

- Works with WP Super Cache in Expert mode: cached pages are plain files that the web server sends without running PHP.
- The resource library, events page and article pages carry their first data inside the page (`window.PL_BOOT`), so a cached page makes no call to `/pl-api/...` when it opens. Search, filters and "load more" still call the endpoint.
- The cache is cleared only when content really changes: a save, a trash, a settings change, or a HubSpot sync that added, updated or removed something. A sync that finds nothing new leaves the cache alone.
- Top-bar links are 24px tall to tap; no sideways scrolling on 360px phones; the hover picture has a fixed size.

## 1.0.9: image loading

- **Order:** the first two pictures in the page body load first (`fetchpriority="high"`); every picture further down, and those in the footer, load only when the visitor scrolls near them. On article pages the lead picture from HubSpot is preloaded and its connection opened early (`inc/polish.php`).
- **AVIF:** 66 theme photos have an AVIF copy (`photo.webp.avif`, about a quarter smaller). On Apache the theme adds rules to `assets/.htaccess` that send the AVIF copy to browsers that accept it; other browsers get the WebP or PNG as before. The theme tests the rules after writing them and removes them if a theme image then fails to load. Re-create the copies with `dev/make_avif.py`.

## 1.0.10: last PageSpeed notes

- Page scripts under 24 KB are printed inside the page, so no script request waits behind the HTML ("network dependency tree").
- 41 larger photos have a half-width copy; lazy pictures offer both sizes (`srcset` with `sizes="auto"`), so a small slot downloads the small file ("improve image delivery"). Copies are made by `dev/make_half.py`.

## 1.0.11

- An item that was put in the WordPress Trash and is later published again in HubSpot comes back onto the site at the next sync (before, it stayed in the Trash).

## 1.0.12

- The HubSpot sync can run as often as every minute (was 5). With a page cache, add a server cron job that calls `wp-cron.php` every minute so the schedule does not depend on visitors.

## 1.0.13

- The four browser-protection headers (content type, framing, referrer, permissions) are sent from `.htaccess`, so pages served from the page cache carry them too.

## 1.0.14

- Releases come from GitHub: a merge to `main` copies the theme to the server, and the page cache is cleared once when the new code arrives. See `RELEASING.md`.

## 1.0.15

- Deploy test: one extra full stop after the home page intro text, added in the stylesheet. To be removed after the test.

## 1.0.16

- Removes the 1.0.15 deploy test: the extra full stop after the intro text on the home and UK pages is gone.
