# IndexNow

<a href="https://www.swissmadesoftware.org/en/about/swiss-made-software.html">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../.github/assets/labels/sms-logo-1v-300dpi-rgb-on-white.png">
    <img src="../.github/assets/labels/sms-logo-1v-300dpi-rgb.png" width="110" alt="swiss made software">
  </picture>
</a>

This extension carries the swiss made software label.

**Pre-release.** A standalone Joomla system plugin that tells search engines taking part in
[IndexNow](https://www.indexnow.org/) right away when a public page of the site is new or has
changed. It submits the URLs of articles and menu items when they are saved or published and,
optionally, the product pages of J2Store or J2Commerce products. Requires Joomla 5.4 or 6 and
PHP 8.1+. It does not require a shop, a component of its own or changes to Joomla Core files.

## Requirements

Joomla 5.4.x or 6.x, PHP 8.1+, a site served over https in the root of its host (not in a
subfolder, not on another port) and a writable site root for the key file. J2Store or J2Commerce
is optional.

## Installation and activation

Build `plg_system_indexnow` with its `build.sh` wrapper and install the ZIP through Joomla's normal
extension installer. The shared
[installer conflict and recovery policy](../README.md#installation-safety-and-repeatable-system-checks)
applies: the installer decides by itself, keeps no file copies, recommends a current complete site
backup before the first update attempt and stops on modified or unknown files.

Installation leaves the plugin **disabled** and ships no host and no key. The endpoint is preset to the shared IndexNow endpoint (see [Default endpoint](#default-endpoint)). To use it:

1. Check that the site's privacy policy covers the submission of page URLs to the IndexNow search
   engines (see [Data and privacy](#data-and-privacy)).
2. Open **System - IndexNow**. Keep the preset **IndexNow endpoint** `https://api.indexnow.org/indexnow`
   or enter the endpoint of one participating search engine.
3. Leave **Host** empty to submit for the host of the site URL, or enter the host of the live site
   when copies of the site run under other hosts.
4. Enable the plugin and save, then save a second time. The plugin is loaded only once it is enabled,
   so the second save creates the key and writes `<key>.txt` into the site root.
5. Check that `https://<host>/<key>.txt` shows the key, then save an article and look for the
   message «IndexNow: 1 URL(s) submitted.».

### Default endpoint

The endpoint setting is preset to `https://api.indexnow.org/indexnow`. This is a deliberate exception,
decided by the maintainer, to the repository rule that no external service is hard-coded or preset
(`AGENTS.md`, «Label swiss made software»). Reasons:

- It is the official, protocol-neutral shared endpoint of IndexNow, which forwards a submission to
  every participating search engine, not the service of one vendor.
- The plugin is disabled by default; nothing is submitted before an administrator enables it.
- Only public URLs of the site itself are submitted, no personal data (see [Data and privacy](#data-and-privacy)).

The value is only the manifest default of the setting; the run-time code contains no endpoint, and the
administrator can replace it with any other https endpoint or empty it to stop all submissions.

### Help

The plugin's edit screen has a **Help** tab (de-DE, en-GB, fr-FR), the first tab after Joomla's own
**Plugin** tab, which points to it with a note. It explains what the plugin does, the setup step by
step, every setting including the preset endpoint and why it is an exception, why a site copy never submits, which data leaves the site and how to read the
log when something goes wrong.

### Distribution and updates

The approved update channel uses this repository's GitHub raw update feed and version-specific
GitHub Release ZIPs. The manifest registers
`https://raw.githubusercontent.com/Advans-IT-Solutions-GmbH/Joomla/main/plg_system_indexnow/updates/update.xml`.
Joomla's updater therefore discloses the fetching server's public IP address and normal HTTP
metadata to GitHub. No site content is uploaded through this channel.

`release-system-indexnow.yml` prepares a human-reviewed release PR and generates the version files
and update feed. The first feed is created by that workflow, not hand-written for an unpublished
development version; until the first release is prepared and published, the registered feed is not
yet available. `publish-system-indexnow.yml` publishes only the verified merged release commit,
using `system-indexnow-v*` tags and a `plg_system_indexnow_<version>.zip` asset with the shared
publication safeguards.

## Updating

Install the newer ZIP over the existing plugin or use Joomla Update. An update keeps the enabled
state and every setting, including the key, so the key file stays valid.

## Uninstall

Uninstalling removes the plugin and its update server. The key file `<key>.txt` in the site root
and the log `administrator/logs/plg_system_indexnow.php` stay; delete them yourself if they are no
longer needed.

## Configuration

| Setting | Default | Meaning |
|---|---|---|
| IndexNow endpoint | `https://api.indexnow.org/indexnow` | https URL the submissions are posted to. While it is empty, nothing is submitted. See [Default endpoint](#default-endpoint). |
| Host | empty | Empty: the host of the site URL. With a host entered, the plugin submits only while the site runs under exactly this host. |
| Key | empty | Created on save when empty or invalid (32 hexadecimal characters). Empty the field and save for a new key. The key file is created exclusively and never over another file of that name (for example `security.txt` for the key `security`); the old key file is removed only after the save, once the new one holds the new key. |
| Submit articles | Yes | Articles saved in the backend or the frontend editor and articles published in the list. |
| Submit menu items | Yes | Site menu items of type component, saved or published in the list. |
| Submit shop products | No | Also the product page of an enabled J2Store (`com_j2store`) or J2Commerce 6 (`com_j2commerce`) product that is visible in the catalogue and whose article is public, as long as every shop menu item the product can be reached through is public and without `noindex`. Without an enabled shop component it does nothing. |

## How it works

- Events: `onContentAfterSave` and `onContentChangeState` (value «Published») for
  `com_content.article`, `com_content.form` and `com_menus.item`; `onExtensionBeforeSave` and
  `onExtensionAfterSave` for the plugin's own row (key and key file). The listener for saved content
  runs at the lowest priority (`Priority::MIN`): system plugins are loaded before content plugins, and
  a shop stores the product of an article in its own `onContentAfterSave` listener, so only afterwards
  does the products table hold a product that was just created or changed.
- Only public pages are submitted: published, access «Public», start of publishing not in the
  future, not expired, robots without `noindex`. An empty robots value inherits as in core: the
  article (or other target), then the menu item, then the global configuration. An article also needs
  a published, public category chain. A menu item must be a component item, and its target must be
  public as well (`Support/IndexNow::menuTarget()`): articles, contacts, categories of both and J2Store
  or J2Commerce products with their article are checked; a view without a record of its own follows the
  menu item when it is known to be open to guests (featured and archived articles, featured contacts, the
  list of all categories, the shop catalogue); any other menu item is not submitted, because its public
  visibility cannot be established (another record, or a view such as a form, a profile or a cart). A menu item
  whose component is disabled or no longer installed is not submitted either, because Joomla serves no page
  for it (a catalogue menu item that outlived its shop component, for example). A menu item for a category takes the robots value of the
  category itself as the most specific level, as core applies the metadata of the category after the
  robots value of the menu item. The `noindex` of a category does not hide its articles.
- Within one event the guest menu items of a language, the category chains and the menu items of a shop
  are read once and reused for every record of the batch (publishing many articles in the list). Each
  event starts with an empty batch, so a later save in the same request never sees older data.
- URLs are built with the site router (`Route::link('site', …)`) and made absolute on the reported
  host. An article is routed with an explicit `Itemid` of a menu item a guest can open (for exactly the
  article, else for its category or the nearest parent, else the home item of its language), so the
  view levels of the user who saves never decide the URL; without such an item it is not submitted. Core's menu rules keep that `Itemid`, unless it is the
  active menu item of the request (an article saved on the site while its own menu item is open): then they
  look the route up again among the menu items of the user who saves. In that case the article is submitted
  only when every published menu item for exactly the article or one of its categories is public and without
  `noindex` (`Support/IndexNow::articleRouteIsPublic()`). Only https URLs of exactly that host are sent, without fragment and without duplicates, at
  most 10,000 per submission, and each URL at most once per request.
- The submission leaves the site only when the key is valid, an https endpoint is set, the site runs
  over https in the root of the reported host, the request itself arrived over https on that host
  (`Uri::root()` follows `live_site`, so a copy that kept it is caught by the request origin) and the
  key file in the site root holds the key (`Support/IndexNow::decide()` plus the key file check).
  Otherwise the plugin writes the reason to its log and stops: `no_key`, `no_endpoint`, `no_host`,
  `not_https`, `not_site_root`, `other_host`, `request_other_origin`, `no_key_file`, `no_urls`.
- The POST has a 5-second timeout. HTTP 200 and 202 count as success. A failure (another status or an
  exception of the HTTP client) is logged and shown as a warning in the administrator; it never stops
  the save, and the URLs are not posted a second time in the same request. The HTTP client can be
  replaced (`setTransport()`), which the tests use so that no request leaves the test container.
- Shop products: the plugin reads the products with `enabled = 1` and `visibility = 1` whose
  `product_source` is `com_content` and whose `product_source_id` is the saved or published article, from
  `#__j2store_products` when `com_j2store` is enabled and from `#__j2commerce_products` when
  `com_j2commerce` is enabled, and submits
  `index.php?option=com_j2store&view=products&task=view&id=<id>` or
  `index.php?option=com_j2commerce&view=product&id=<id>` through the site router. There is no hard
  dependency: a missing or disabled shop is skipped. A product with visibility 0 is refused by the
  shop's own product page and is never submitted, neither with its article nor through a menu item.
- Shop product routes: the shop routers choose the menu item of a product themselves, among the items
  the user who saves may see, and replace an `Itemid` that does not fit. The plugin therefore submits a
  product only when every menu item of the deciding group is public and may be indexed
  (`Support/IndexNow::productMenuItem()`): the published menu items of exactly this product when there
  are any, otherwise all published catalogue lists of the shop (`products`, for J2Commerce 6 also
  `categories`), of every language. With a Registered or `noindex` item in that group, or without any
  such item, the product is not submitted. This can leave out a product that a guest would reach; it
  never submits one a guest cannot open.
- Shop product robots: J2Commerce 6 renders a product page with the robots value of its menu item, so
  for `com_j2commerce` the value inherits from the menu item and the global configuration, and the
  article's own value does not decide (`Support/IndexNow::productRobots()`). For `com_j2store` the
  article's value stays the most specific level. The article must be public in both cases (published,
  access «Public», within its publishing dates, public category chain). Its own route and robots value
  decide only whether the URL of the article is submitted: a product page has its own route, so an
  article that is left out because of `noindex` or because a guest has no menu item for it still has
  its product submitted when the rules above allow the product page.

## Data and privacy

Submitted to the configured endpoint are only the host, the key, the location of the key file and
the public URLs of the site's own pages. No personal data, no visitor data and no page content
leave the site. Like any outgoing request, the endpoint sees the public IP address of the web
server. The key is public by design (it is in the key file); it is never written to the log.

## Tests

- `tests/Unit/IndexNowTest.php` (PHPUnit, `composer test:unit`): the Joomla-free rules in
  `src/Support/IndexNow.php` (host and endpoint checks, URL filter, key and key file, public state,
  payload, product links, the menu items a product may be routed through, product robots, accepted
  HTTP status) and the places in the plugin source that must call them.
- `tests/scripts/` (native Joomla 5.4 and 6.x installation, `run-tests.sh all`): installation
  leaves the plugin disabled, presets the shared endpoint and ships no host or key; key creation, key change and key
  file on saving the settings; the public filter on articles, menu items and categories (including a
  category with `noindex`); the listener priority against a later listener of normal priority; one read
  of menu and categories per event; shop products against a synthetic shop (visibility, enabled state,
  Registered and `noindex` shop menu items, an article left out by `noindex` whose product is still
  submitted, a catalogue menu item of a disabled or removed shop component); no submission from a site that is not the reported host;
  the submission itself through a replaced transport (payload, HTTP 200 and 202, a rejected response,
  an exception, no second POST of the same URLs in one request, no POST under another host or without
  the key file); the shared help-page suite; uninstall and reinstall.

## Multi-Language Support

Exactly de-DE, en-GB and fr-FR are shipped; de-DE uses Swiss High German. Another locale requires a
repository-wide maintainer decision.

## License

GPL-3.0-or-later; see [LICENSE.txt](LICENSE.txt).
