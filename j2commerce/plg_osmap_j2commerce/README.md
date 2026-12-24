# OSMap J2Commerce Plugin

**Installation and updates:** see the [shared installer conflict and recovery policy](../../README.md#installation-safety-and-repeatable-system-checks).

[![Build & Test](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/osmap-j2commerce.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/osmap-j2commerce.yml)
[![Release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-osmap-j2commerce.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-osmap-j2commerce.yml)
[![Joomla 5.4+](https://img.shields.io/badge/Joomla-5.4%2B-blue.svg)](https://www.joomla.org/)
[![Joomla 6](https://img.shields.io/badge/Joomla-6.x-blue.svg)](https://www.joomla.org/)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-purple.svg)](https://www.php.net/)

Adds all publicly visible J2Store / J2Commerce products to the OSMap sitemap automatically.

### Compatibility Test Scope

The CI uses the official Joomla Docker images (newest Joomla 5.4.x and 6.x), the real OSMap 5.1.6 runtime, and real
J2Commerce/J2Store components, then exercises the plugin against them on both
stacks (Joomla 5 + J2Store/J2Commerce 4 and Joomla 6 + J2Commerce 6):

- **Real OSMap loader/dispatch** (`07-osmap-loader.php`): the plugin is matched
  and dispatched through OSMap's actual loader — `getPluginsForComponent()` →
  `getComponentElement()` (com_j2store vs com_j2commerce) → `getTree()` — against
  the real OSMap classes installed in the image, asserting the correct product
  URLs for both the `#__j2store_products` and `#__j2commerce_products` tables.
- **Real single-product emit** (`07-osmap-loader.php`, `03-plugin-class.php`):
  `emitSingleProduct()` is exercised against a real seeded product and asserts
  the emitted node/URL (no longer only the no-crash, non-existent-id case).
- **Real collection/emit path** (`03-plugin-class.php`, `03b-plugin-emit.php`):
  these run against the real OSMap `Collector`/`Item` classes (not stubs). Stubs
  are only used as a last-resort fallback if OSMap is not installed at all.
- **Full-stack HTTP sitemap** (`06-sitemap-http.php`): a real HTTP request to the
  live OSMap XML endpoint asserting product URLs.
- **SEF URLs on both stacks** (`08-sitemap-http-sef.php`): dedicated SEF-enabled
  J5 and J6 jobs (`docker-compose.sef.yml`, `docker-compose.joomla6-sef.yml`,
  `J2COMMERCE_SEF=1`) assert that the live sitemap emits language-prefixed SEF
  product URLs on both stacks. The J6 job additionally installs the Joomla German
  `de-DE` pack, enables `plg_system_languagefilter` and seeds dedicated published
  `de-DE` product routes, so it also asserts that every `/de/shop/<alias>` URL
  resolves directly with HTTP 200 and without a redirect. The J5 SEF stack
  installs no language pack, so it only proves URL *generation* and logs the live
  status for diagnostics: without an installed language a direct `/de/` request is
  legitimately 301-canonicalised, so a 301 there is expected and never fails the
  suite. On J6 the suite also builds a small real shop (a product list menu
  item with a category, subcategories with and without products, a competing
  product list menu item in a menu outside the sitemap) and requests every
  category page the option **Include category pages** adds: HTTP 200 without a
  redirect, the expected product on the page, a canonical link that points at
  the page itself, and the same address the shop redirects the plain category
  link to. Since J2Commerce 6.7.1 the plain link answers itself, because Joomla
  redirects only to addresses without a query: then its canonical link has to
  name the listed address, or, for an address on a menu item of the category
  or of a nearer parent category, at least the same category.

## Description

OSMap does not index J2Store or J2Commerce product pages out of the box.

This plugin bridges the gap: it registers with OSMap for `com_j2store` and
`com_j2commerce` menu items and emits one sitemap node per publicly visible
product.

For list views the plugin combines two mechanisms:

1. **Hidden child menu items (optional):** manually created hidden `com_content`
   article menu items (`published=-2`) below the shop menu item. Their `path`
   is used as the sitemap URL.
2. **Direct product query:** products are loaded from `#__content` joined with
   the products table. The URL is built from the parent menu item's SEF path
   plus the article alias. On J2Commerce 6 the category path the shop router
   inserts comes in between: a product in a subcategory of the menu item's
   category gets `shop/<subcategory>/<alias>`, a product directly in that
   category keeps `shop/<alias>`.

Results are de-duplicated by article id.

Only publicly visible products are included (article published, within its
publish window, guest-accessible, in a category that is published and guest-accessible together with all its parent categories; product `enabled = 1` and `visibility = 1`).
New or re-enabled products are picked up on the next sitemap request.

Optionally (off by default, J2Commerce 6 only) the plugin also lists the category
pages below a shop menu item, see [Category pages](#category-pages-optional).

## Features

- Adds all publicly visible J2Store / J2Commerce products to the OSMap sitemap automatically
- Builds SEF URLs from the shop menu item path and article alias (with language prefix)
- Configurable default priority and change frequency (plugin-wide)
- Optional: category pages below the shop menu item, with a priority and change frequency of their own (J2Commerce 6, off by default)
- Excludes products that are not publicly visible (see *Description*)
- Patches the OSMap `Factory::getTable()` bug automatically on install/update (known OSMap releases only)

## Requirements

- [Joomla](https://github.com/joomla/joomla-cms) 5.4 or later (5.4.x, 6.x)
- PHP 8.1 or higher
- J2Commerce (formerly J2Store) 4.x or later
- [OSMap Free or Pro](https://extensions.joomla.org/extension/osmap/) 5.x or later

> **OSMap compatibility:** Some OSMap releases (verified: 5.1.6) have a bug where
> `Factory::getTable()` returns `false` instead of `null`, causing a `TypeError` in PHP 8.1+. The
> installer fixes it by itself, with no step for you: it changes the one line of OSMap's
> `Factory.php` only when that file is exactly the unmodified file of a release the plugin knows
> (checked by SHA-256). A file that already carries the fix needs nothing. A file of another
> release, or one edited on your site, is never touched: the installation pauses before
> changing anything and names `Factory.php` (see *Troubleshooting*).

## Installation

1. Download `plg_osmap_j2commerce_<version>.zip` from the [latest release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/releases)
2. **System → Install → Extensions**
3. Upload and install
4. Enable via **System → Manage → Plugins → OSMap - J2Commerce**
5. In OSMap (**Components → OSMap → Sitemaps**), ensure the menu containing
   your shop item is selected
6. Save the sitemap — products appear automatically

### What the installer does

On every install and update, the installer script (`script.php`):

- disables the legacy `plg_osmap_j2store` plugin (folder `osmap`, element
  `j2store`) if it is present, because it generates wrong product URLs;
- registers the plugin's update site if it is not registered yet;
- removes update sites of this plugin that still point to the repository's
  former path (`advansit/Joomla`), so Joomla only queries the current update
  server;
- fixes the OSMap bug above when OSMap is a known release (see above).

### .htaccess Requirements

This plugin generates SEF URLs of the form `/de/shop/product-alias`. For these
to resolve correctly, your `.htaccess` must route all non-file requests through
Joomla's `index.php` (standard Joomla SEF setup):

```apache
RewriteEngine On
RewriteCond %{REQUEST_URI} !^/index\.php
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule .* index.php [L]
```

If your site blocks direct `com_content` or `component/` URLs (recommended for
SEO and security), ensure the shop component is explicitly allowed, as it is
used internally for cart and checkout: `/component/j2store` and
`option=com_j2store` for J2Store / J2Commerce 4, `/component/j2commerce` and
`option=com_j2commerce` for J2Commerce 6 (J2Commerce 6 uses `com_j2commerce`):

```apache
# Block /component/ URLs except j2store/j2commerce (cart/checkout) and ajax
RewriteCond %{REQUEST_URI} ^(/[a-z]{2})?/component/ [NC]
RewriteCond %{REQUEST_URI} !^(/[a-z]{2})?/component/j2store [NC]
RewriteCond %{REQUEST_URI} !^(/[a-z]{2})?/component/j2commerce [NC]
RewriteCond %{REQUEST_URI} !^(/[a-z]{2})?/component/ajax [NC]
RewriteRule ^([a-z]{2})?/?component/.*$ /$1/ [R=301,L]

# Block index.php?option=com_... except j2store/j2commerce and required components
RewriteCond %{QUERY_STRING} ^option=com_ [NC]
RewriteCond %{QUERY_STRING} !^option=com_j2store [NC]
RewriteCond %{QUERY_STRING} !^option=com_j2commerce [NC]
RewriteCond %{QUERY_STRING} !^option=com_ajax [NC]
RewriteRule ^([a-z]{2})?/?index\.php$ /$1/? [R=301,L]
```

Product pages (`/de/shop/product-alias`) are served entirely through Joomla's
SEF routing and do not require any additional rewrite rules.

## Updating

The manifest declares the update server
`https://raw.githubusercontent.com/Advans-IT-Solutions-GmbH/Joomla/main/j2commerce/plg_osmap_j2commerce/updates/update.xml`.
New versions appear under **System → Update → Extensions**. Alternatively,
install the newer ZIP over the existing installation.

Before updating, take a current, complete site backup that can be restored
independently; the installer cannot verify this. The first update attempt displays this
recommendation and stops before changing files; start the update again afterwards. The
installer decides by itself and keeps no file copies. If it reports a modified or unknown file
that the update would replace or adjust (including an unrecognised OSMap compatibility
target), it stops before copying anything and lists the path and the SHA-256 hashes: review
the file, resolve it manually or defer the update, then retry. There is no approval
command or bypass. Settings and the enabled state are kept. The plugin needs no Scheduler task.

## Uninstall

Uninstall the plugin via **System → Manage → Extensions**. The plugin has no
uninstall routine: the fix applied to OSMap's `Factory.php` and the disabled state of the legacy
`plg_osmap_j2store` plugin are not reverted.

## Configuration

**System → Manage → Plugins → OSMap - J2Commerce**

| Parameter | Default | Description |
|---|---|---|
| Priority | `0.8` | Sitemap priority for product pages |
| Change Frequency | `weekly` | How often search engines should re-crawl product pages |
| Include category pages (`category_nodes`) | No | Also lists the category pages below the shop menu item, ahead of the products. J2Commerce 6 only. Stays off after an update until it is switched on, so an update changes no sitemap |
| Priority of category pages (`category_priority`) | `0.7` | Sitemap priority for category pages. Shown while *Include category pages* is on |
| Change frequency of category pages (`category_changefreq`) | `weekly` | How often search engines should re-crawl category pages. Shown while *Include category pages* is on |

OSMap's per-menu priority and change frequency settings take precedence over
the plugin defaults.

### Help tab

The plugin's edit screen (**System → Manage → Plugins → OSMap - J2Commerce**) has a **Help** tab, the
first tab after Joomla's own **Plugin** tab. It explains, in de-DE, en-GB and fr-FR, what the plugin does and which products it lists, prerequisites and setup (OSMap, shop, menu item, sitemap, SEF URLs), installation, update and uninstall, which menu item views add which products, which category pages the optional setting adds, every setting with its default, permissions and data handling, and typical problems with what to do.
A note at the top of the **Plugin** tab points to it.

The page is described in the manifest (fieldset `help`, field type `helppage`) and rendered by
`src/Field/HelppageField.php`; its texts are the language keys `PLG_OSMAP_J2COMMERCE_HELP_*`. Keep them in step
with the code when a setting or a behaviour changes (`php shared/tests/help-lint.php` checks the
structure).

## Usage

### Permissions and Data Handling

The plugin emits catalogue URLs for guest-visible products, not customer/order records. Article access and publication windows and shop visibility are checked even when an administrator requests the sitemap. Restrict plugin/OSMap configuration to trusted administrators; public sitemap access remains governed by OSMap.

The plugin ships no `access.xml` and no permissions of its own: only accounts that may edit plugins can change its settings (give another account access under **System → Manage → Plugins**), and OSMap decides who may view or edit sitemaps. The plugin creates no own data tables, sends no notification mail and installs no Scheduler routine. Catalogue URLs are read locally during sitemap generation; this is not an external indexing submission service. Joomla's update checks are separate. Uninstall does not remove shop data or reverse installer changes described above.

### How It Works

OSMap calls `getTree()` for every menu item whose `option` matches the installed
component (`com_j2store` takes precedence if both are enabled; see
[Migrating from J2Store to J2Commerce](#migrating-from-j2store-to-j2commerce)).
For list views the plugin runs two URL mechanisms and de-duplicates their output
by article id.

#### Standard menu items (primary)

The plugin inspects the menu item's `view` parameter:

- `view=products` — all enabled products in the given category (`catid`) **and its sub-categories**, or all products if no `catid`
- `view=product` — the single product whose **article id** (`#__content.id`, not the product id) is given in `id`
- `view=categories` — all enabled products in the menu item's selected root category (`id`) **and its sub-categories**, or all products if the menu item has no category
- `view=categoryalias` — J2Commerce single-category alias; at runtime this redirects to `view=products` with the category's `id`. The plugin treats it identically: products of that category (and its sub-categories) are emitted.

Only publicly visible products are listed: the underlying `com_content` article
must be published (`state = 1`), currently within its publication window
(`publish_up` has started and `publish_down` has not passed, treating both
`NULL` and the J4/J5 null-date sentinel `0000-00-00 00:00:00` as no limit) and
readable by the guest view levels (`access`); its category and every parent category must be published and readable by the guest view levels as well (hidden menu children also need a guest-readable menu item), and the product row
must be enabled and visible (`enabled = 1`, `visibility = 1`). On a multilingual
site every URL carries a language SEF prefix (e.g. `/de/shop/product-alias`) so
it resolves directly without a 301 redirect. For hidden children the child menu
item's language is used. For the direct product query the list menu item's
language is used; if the list menu item is set to *All* (`*`), the article's
language is used. If that is *All* as well, the URL gets the prefix of the site
default language while the language filter plugin is enabled, and no prefix
without the language filter. A hidden child set to *All* is handled the same
way. While the *Remove URL Language Code* option of the language filter is on,
a URL in the site default language carries no prefix, whether that language
comes from the menu item, from the article or from the *All* fallback; every
other language keeps its prefix.

For list views (`products`, `categories`, `categoryalias`) **both** mechanisms
run: the published=-2 hidden children and the direct product
query. Their results are merged and de-duplicated by article id, so a leftover
hidden menu item never suppresses the rest of the catalogue. This works on any
standard J2Store or J2Commerce installation.

#### Category pages (optional)

With J2Commerce 6 every category below a shop menu item has a page of its own, the
product list of that category, reached through the router of the menu item
(`<menu path>/<category path below the menu item's category>`, for example
`shop/subcategory`). These pages have no menu item, so OSMap does not know them.
With **Include category pages** switched on, `getTree()` emits one node per
category page before it emits the products. The product nodes themselves and
their order do not change. The option is read with the default *off*, also when
it is missing from the stored settings of an installation that was updated.

A category gets a node when all of this holds:

- The menu item is a product list with a category (`view=products&catid=…`) or a
  categories view (`view=categories`). Below a product list without a category, a
  category alias and a single product the router serves no category pages. The
  J2Store router adds no category path, so the option has no effect there.
- The category lies below the menu item's category. That category itself is the
  menu item, which OSMap lists already, and never gets a second node. Below a
  categories view without a category every category counts.
- The category and every parent category are published and readable by the guest
  view levels.
- Its page lists at least one product the plugin emits: one of its own, or one of a
  subcategory as deep as the shop includes subcategories in a product list (menu
  item option `show_subcategory_content`, default 3 levels, 0 = own products
  only). A parent category without products of its own is therefore listed when
  its page shows products of its subcategories, and left out when it does not.
  The shop's own list filters count: with the menu item option
  `show_feature_only` only featured products, and with the language filter
  enabled only products in the language of the page or in *All*.
  Empty categories are never listed.
- The address of a category is the one the shop router gives it: a published,
  guest-readable product list menu item of exactly this category
  (`view=products&catid=<id>`), otherwise the first category list menu item
  (`view=categories`), in menu order and the page language before *All*, that is
  rooted at the category or at one of its parents or has no category, followed
  by the category path below that menu item's category, otherwise the product
  list menu item of the nearest parent category that has one, again followed by
  the category path below it (Joomla's own menu rules: the nearer category wins
  whatever the language, and without the language filter only menu items for
  all languages count). That menu item also takes precedence over a category
  list menu item when it is closer to the language of the page; a product list
  menu item of exactly the category always stands. Usually that is the shop
  menu item itself. If another menu item takes precedence, the category is
  listed once under that menu item, and the list options and the language of
  that menu item decide whether its page is empty (a category list menu item of
  exactly the category shows its category list, so it counts as empty only when
  nothing below it holds a product). That menu may not be part of
  the sitemap; when it is, OSMap keeps one entry per address. A category that a
  menu item in the same menu as the shop menu item points at exactly gets no
  node when that menu item is for all languages or in the language of the shop
  menu item, because OSMap lists that menu item already.
- Below a category list menu item the shop shows the category list of a
  category instead of its product list when the menu item is rooted at exactly
  that category or the category's own options ask for it. Such a page counts
  as empty when no subcategory holds a product and, with the display mode
  *categories only*, whatever products the category itself holds. With the
  language filter on, a subcategory in another language than the page does not
  count, nor does anything below it, because the shop does not show its card.
- Since J2Commerce 6.7.1 the shop router no longer appends the category path
  below a product list menu item for a category without a menu item of its
  own: it keeps the category in the query
  (`<menu path>?view=products&catid=<id>`) and names that address as the
  canonical link of the page. The plugin asks the installed shop router which
  of the two addresses it builds and lists that one. The query form counts
  only when the router keeps exactly the category in the query and builds the
  path of the same menu item; when it picks another menu item, the path form
  stays.
  With the language filter on, the router sees only the menu items and
  categories for all languages and in the language of the sitemap request.
  Its answer for a category therefore counts for a category page in that
  language whose category and parent categories are shown in it. For a
  category that no menu item in the language of its page addresses, the
  router builds the same kind of address whatever the category, so the
  answer is about the shop version: it comes from the first such category the
  router can also be asked about in the request language, and holds,
  positive or negative, for the other such categories of the sitemap request,
  including those in other languages and those with a menu item only in
  another language. A category with a menu item in the language of its page
  is asked itself.
  Known limit: a category page in another language than the sitemap request
  that the router cannot be asked about there (a menu item addresses it in
  the request language, or the category is not shown in it) keeps the path
  form until an earlier category of the same request gave the answer above.
  Asking the router in the page language would mean switching the language
  of the running request, which the router, Joomla's menu and the category
  tree read and cache, so the plugin does not do it. The path address still
  leads to the category page.
  Without such an answer, outside the site application (for example from the
  command line), with SEF URLs off and when the router fails the plugin keeps
  the path form; a failure counts as a negative answer. On the
  home menu item the query follows the slash after the language prefix
  (`/de/?view=products&catid=<id>`), as Joomla builds it.
- Below a product list menu item a product in the category above with the
  alias of a category takes the path address in the shop. Such a category gets
  no node, unless the shop addresses it in the query form above.
- With the language filter enabled, the category's language is *All* or the
  language of the menu item.

The URL gets the language prefix by the same rule as a product URL (menu item
language, else the category's own language, else the *All* fallback). The node
uid is `j2commerce.category.<category id>`, next to `j2commerce.product.<article
id>` for products.

#### Hidden menu items (additional, site-specific)

Some installations manually create hidden `com_content` menu items
(`published=-2`) as children of the shop menu item, one per product. These
items carry the SEF path directly (e.g. `shop/product-alias`).

When present, the plugin queries `#__menu` for `published=-2` children, joins
`#__content` and the products table to verify each product is publicly visible,
and emits the menu item's `path` (with the language SEF prefix) directly as the
sitemap URL. This also runs for a shop menu item that has no `view` parameter.

## Development

### Structure

```
plg_osmap_j2commerce/
├── README.md
├── VERSION
├── LICENSE.txt
├── build.env
├── build.sh                    # Delegates to shared/build/build.sh
├── composer.json
├── j2commerce.xml              # Joomla manifest (group="osmap", element="j2commerce")
├── j2commerce.php              # OSMap entry point: class PlgOsmapJ2commerce extends J2CommerceNew
├── script.php                  # Installer script (postflight)
├── services/provider.php       # DI registration; loads the classes via require_once
├── src/Extension/
│   ├── J2Commerce.php          # Base class (com_j2store, #__j2store_products)
│   └── J2CommerceNew.php       # com_j2commerce, #__j2commerce_products
├── language/ (en-GB, de-DE, fr-FR)
├── updates/update.xml
└── tests/
```

Installed path: `plugins/osmap/j2commerce/`

### Building

```bash
./build.sh
```

## Automated Testing

This plugin has automated tests that run via GitHub Actions (`osmap-j2commerce.yml`) when this directory, shared files consumed by the workflow or the workflow itself change. Besides the Joomla 5, Joomla 6, Joomla 5 SEF and Joomla 6 SEF jobs, CI runs a PHP syntax check, the language file lint, an update from the previous release and a production-like lane (newest Joomla 6.x, PHP 8.4, MariaDB 10.6, latest J2Commerce 6). CI always tests the newest Joomla 5.4.x and 6.x releases (no pinned patch version) and prints them in each job log (`Tested versions: …`); a red run can therefore be caused by a new Joomla release. Because the Joomla 6 SEF lane uses the moving `joomla:6-php8.4-apache` image but needs a real `de-DE` language pack, its fixture tries the current Joomla patch first, then older patches of the same major.minor and then the two previous minors of the same major with `joomlagerman` release suffixes `v1`..`v3`, using curl retries/timeouts for transient network failures. Details: [testing.md](../../.claude/skills/joomla-extensions/references/testing.md).

### Test Suites

Order as in `tests/test.env`:

1. **Installation** — plugin registration in DB, file deployment
2. **Configuration** — plugin params, language files, XML manifest
3. **Plugin Class** — OSMap interface, `getTree()`/emit methods against the real
   OSMap `Collector`/`Item` classes, plus real single-product emit
4. **Plugin Emit** (`03b-plugin-emit.php`) — collection/emit path against the real
   OSMap `Collector`/`Item` classes, including the optional category pages
   (unchanged output while the option is missing or off, visibility, depth, own
   menu items, language, priority and change frequency)
5. **Sitemap Output** — direct DB query test for `getTree()` result
6. **OSMap Loader** — dispatch through OSMap's real `getPluginsForComponent()` →
   `getComponentElement()` → `getTree()` loader on both stacks
7. **Sitemap HTTP** — full-stack HTTP request against the live sitemap endpoint
8. **Sitemap HTTP (SEF)** — dedicated J5/J6 SEF-enabled jobs asserting SEF-formed product
   URLs in the live sitemap; on Joomla 6 (with the `de-DE` pack, language filter and
   published `de-DE` routes) the same suite also requests every product URL and requires
   a direct HTTP 200 without a redirect. On Joomla 5 (no language pack) the live status is
   only logged; a 301 canonicalisation of the `/de/` URL there is expected, not a failure
9. **Mixed Migration State** (`09-mixed-migration.php`) — J2Store and J2Commerce 6
   registered at the same time: while both components are enabled the plugin serves
   `com_j2store` and OSMap skips `com_j2commerce` menu items (documented precedence),
   after `com_j2store` is disabled it serves `com_j2commerce`, and a
   menu item of a component without tables does not break the sitemap
10. **Installer Messages** — shared suite: removes and reinstalls the package through
    the Joomla CLI in en-GB, de-DE and fr-FR, then updates once; fails on untranslated
    language keys, `[ERROR]`/`[WARNING]`/`[CAUTION]` output, PHP warnings or a
    non-zero exit code
11. **Uninstall** — clean removal from database and filesystem

### Running Tests Locally

Prerequisites: the package as `tests/extension.zip`; for the Joomla 6 stacks also
`tests/j2commerce6.zip`, built from the newest aligned J2Commerce 6 commit the CI resolves
(listed in the summary of the job `Resolve Shop Releases`). Full commands:
[Local Prerequisites](../../.claude/skills/joomla-extensions/references/testing.md#local-prerequisites).

```bash
# in j2commerce/plg_osmap_j2commerce
./build.sh
mkdir -p tests
cp *.zip tests/extension.zip

cd tests
docker compose up -d
timeout 300 bash -c 'until docker exec plg_osmap_j2commerce_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
./run-tests.sh all
docker compose down -v

# Joomla 6 (requires tests/j2commerce6.zip)
docker compose -f docker-compose.joomla6.yml up -d
timeout 300 bash -c 'until docker exec plg_osmap_j2commerce_j6_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
CONTAINER_NAME=plg_osmap_j2commerce_j6_test J2COMMERCE_STACK=j6 ./run-tests.sh all
docker compose -f docker-compose.joomla6.yml down -v

# Joomla 5 with SEF URLs (multilingual /de/ prefix; standard J5 stack)
docker compose -f docker-compose.sef.yml up -d
timeout 300 bash -c 'until docker exec plg_osmap_j2commerce_j5_sef_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
CONTAINER_NAME=plg_osmap_j2commerce_j5_sef_test ./run-tests.sh sitemap-http-sef
docker compose -f docker-compose.sef.yml down -v

# Joomla 6 with SEF URLs (requires tests/j2commerce6.zip)
docker compose -f docker-compose.joomla6-sef.yml up -d
timeout 300 bash -c 'until docker exec plg_osmap_j2commerce_j6_sef_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
CONTAINER_NAME=plg_osmap_j2commerce_j6_sef_test J2COMMERCE_STACK=j6 ./run-tests.sh sitemap-http-sef
docker compose -f docker-compose.joomla6-sef.yml down -v
```

`all` also runs `sitemap-http-sef`, which CI runs only in the two SEF jobs; to mirror the
Joomla 5/Joomla 6 CI matrices, run the other suites by name. CI sets
`TEST_STRICT_SKIP=1` (a test that would SKIP fails).

## Troubleshooting

**Products do not appear in the sitemap**

1. Verify the plugin is enabled (**System → Manage → Plugins → OSMap - J2Commerce**)
2. Confirm the menu containing your shop item is selected in the OSMap sitemap
   configuration (**Components → OSMap → Sitemaps → edit → Menus tab**)
3. Verify that your shop menu item uses `view=products`, `view=product`,
   `view=categories` or `view=categoryalias` — open the menu item in
   **Menus → your menu** and check the link field
4. Run these queries in phpMyAdmin to diagnose the root cause (replace
   `jos_` with your actual table prefix):

```sql
-- Are there hidden menu children for the shop item?
SELECT m.id, m.title, m.path, m.published
FROM jos_menu m
WHERE m.published = -2
  AND m.client_id = 0
  AND m.parent_id = (
    SELECT id FROM jos_menu
    WHERE link LIKE '%option=com_j2%view=products%'
      AND published = 1 AND client_id = 0
    LIMIT 1
  );

-- Are there publicly visible products linked to Joomla articles? (J2Store / J2Commerce 4.x)
-- a.access = 1 is the Public level; the plugin accepts every view level a guest may see.
-- Dates are stored in UTC.
SELECT p.j2store_product_id, p.product_source, p.enabled, p.visibility, a.title, a.state, a.access
FROM jos_j2store_products p
JOIN jos_content a ON a.id = p.product_source_id
  AND p.product_source = 'com_content'
WHERE p.enabled = 1 AND p.visibility = 1
  AND a.state = 1 AND a.access = 1
  AND (a.publish_up IS NULL OR a.publish_up <= UTC_TIMESTAMP())
  AND (a.publish_down IS NULL OR a.publish_down >= UTC_TIMESTAMP())
LIMIT 20;

-- J2Commerce 6.x variant (use jos_j2commerce_products instead):
SELECT p.j2commerce_product_id, p.product_source, p.enabled, p.visibility, a.title, a.state, a.access
FROM jos_j2commerce_products p
JOIN jos_content a ON a.id = p.product_source_id
  AND p.product_source = 'com_content'
WHERE p.enabled = 1 AND p.visibility = 1
  AND a.state = 1 AND a.access = 1
  AND (a.publish_up IS NULL OR a.publish_up <= UTC_TIMESTAMP())
  AND (a.publish_down IS NULL OR a.publish_down >= UTC_TIMESTAMP())
LIMIT 20;
```

If the product query returns nothing, check product visibility, article access
level and publish dates (on older databases an open date may be stored as
`0000-00-00 00:00:00` instead of `NULL`; the plugin treats both as no limit).

If the product query still returns nothing without the `WHERE` conditions: the
products are not linked to Joomla articles via `com_content`. This is required —
J2Store / J2Commerce store products as Joomla articles with a corresponding row
in the products table.

**Sitemap stays empty without an error message**

OSMap silently ignores exceptions thrown by its plugins. The plugin therefore
logs failing queries via Joomla's `Log` API with the category
`plg_osmap_j2commerce` (level `ERROR`). These entries are only written if a
logger is configured for that category (for example via the logging options of
the *System - Debug* plugin).

**Only some products appear**

Only publicly visible products are included (article published, within its
publish window, guest-accessible, in a category that is published and guest-accessible together with all its parent categories; product `enabled = 1` and `visibility = 1`).
Check the product in **Components → J2Commerce → Products** and its article.

Hidden menu items are optional; products without one are still listed via the
direct query. A stale hidden item only affects that product's URL.

**SEF URLs are not resolved correctly**

Ensure Joomla's SEF is enabled (**System → Global Configuration → SEO Settings**)
and that the `.htaccess` / `web.config` rewrite rules are in place.

**TypeError: Factory::getTable() must be of type ?Table, false returned**

This is the OSMap bug described above. The plugin fixes it itself for known OSMap releases. If the
installation paused on `Factory.php` (an OSMap release the plugin does not know, or a file edited on
the site), nothing was changed: apply the fix by hand, then repeat the installation, or ask the
maintainers to add your OSMap release:

```bash
sed -i 's/return Table::getInstance($tableName, $prefix);/return Table::getInstance($tableName, $prefix) ?: null;/' \
    /path/to/joomla/administrator/components/com_osmap/library/Alledia/OSMap/Factory.php
```

**Product URLs in the sitemap return 404**

Verify that:
1. Joomla's SEF is enabled and `.htaccess` routes non-file requests to `index.php`
2. `/component/j2store` (J2Commerce 6: `/component/j2commerce`) is not blocked in
   `.htaccess` (the component needs it for cart/checkout)
3. The shop menu item uses `view=products`, `view=product`, `view=categories` or
   `view=categoryalias` and the product is publicly visible (see above).
4. If using manually created `published=-2` hidden menu items: verify the
   `path` field is correct. If paths are stale, rebuild the menu tree
   (**Menus → All Menu Items**, toolbar button **Rebuild**; only shown to
   users with the *Super User* permission `core.admin`).

See the [.htaccess Requirements](#htaccess-requirements) section above.

**J2Store: products appear with wrong or outdated URLs**

The J2Store mechanism uses the `path` field of the `published=-2` menu item
directly as the sitemap URL. If product aliases were renamed or the menu tree
was modified without rebuilding, the stored paths may be stale. Open
**Menus → All Menu Items** and click **Rebuild** in the toolbar to regenerate
all menu item paths.

## Migrating from J2Store to J2Commerce

During a migration there is a short window in which **both** `com_j2store` and
`com_j2commerce` are installed and enabled at the same time. OSMap matches a
single plugin element to exactly one component per request, so while both
components are active the plugin resolves to only one of them: `com_j2store` takes
precedence. J2Store menu items are still served, but the shop URLs of the **other**
component (`com_j2commerce`) are omitted from the sitemap until J2Store is disabled.
**If your live shop menu items already point to `com_j2commerce`, their URLs are
missing during this window — that is expected, not a defect.**

To avoid it, follow this order when migrating:

1. Import/verify products in J2Commerce.
2. **Disable J2Store** (**System → Manage → Extensions**) *before* publishing the
   new J2Commerce shop menu items.
3. Publish the J2Commerce menu items and rebuild the sitemap.
4. Verify the sitemap now lists the J2Commerce product URLs.

Keeping both components permanently enabled side by side is not supported by a
single plugin element; contact us if you need that.

## Multi-Language Support

All extensions and bundled plugins in this repository support exactly **de-DE, en-GB and fr-FR**,
with complete key and placeholder parity. **de-DE uses Swiss High German** (`ss`, never `ß`,
Swiss terminology and `z.B.`). No `de-CH` folders or build-generated copies are shipped.
The shared language lint and package checks enforce this rule, including for future extensions.

- English (`en-GB`)
- German (`de-DE`)
- French (`fr-FR`)

## Support & Contact

**Advans IT Solutions GmbH**  
Karl-Barth-Platz 9  
4052 Basel  
Switzerland  
CHE-316.407.165

https://advans.ch

## License

Copyright (C) 2026 Advans IT Solutions GmbH

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version. It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See [LICENSE.txt](LICENSE.txt) for the full license text.

SPDX-License-Identifier: `GPL-3.0-or-later`
