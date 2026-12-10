# Privacy - J2Commerce Plugin

**Installation and updates:** see the [shared installer conflict and recovery policy](../../README.md#installation-safety-and-repeatable-system-checks).


[![Build & Test](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/j2commerce-privacy.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/j2commerce-privacy.yml)
[![Release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-privacy.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-privacy.yml)
[![Joomla 5.4+](https://img.shields.io/badge/Joomla-5.4%2B-blue.svg)](https://www.joomla.org/)
[![Joomla 6](https://img.shields.io/badge/Joomla-6.x-blue.svg)](https://www.joomla.org/)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-purple.svg)](https://www.php.net/)

## Description

GDPR/DSGVO compliance solution for J2Commerce shops on Joomla 5.4 or later (5.4.x, 6.x). Integrates with Joomla's native Privacy Suite (`com_privacy`) to handle data export, deletion requests, and consent — specifically for J2Commerce order and customer data. Supports J2Commerce 4.x (`#__j2store_*` tables) and J2Commerce 6.x (`#__j2commerce_*` tables) via runtime detection. The the active shop (display, recording consent) is decided by the enabled component, the same rule as in all Advans J2Commerce extensions: `com_j2commerce` enabled with its tables → `#__j2commerce_*`; otherwise `com_j2store` enabled with its tables → `#__j2store_*`; an enabled component without tables is skipped, an installed but disabled one does not count; otherwise the J2Commerce 6 tables if they exist. Removal requests, anonymization, the retention cleanup and the export work on every data set that exists, because the official migration to J2Commerce 6 keeps the `#__j2store_*` tables and personal data must not survive there.

### Compatibility Test Scope

The CI uses the official Joomla Docker images (newest Joomla 5.4.x and 6.x) plus real J2Commerce/J2Store runtimes for the core privacy export, anonymization, cart cleanup, retention, and uninstall paths. The bundled checkout and MyProfile template overrides are now also **rendered** for both stacks (`com_j2store` on J5/J2Store 4 and `com_j2commerce` on J6/J2Commerce 6) and asserted to actually emit the consent checkbox and Privacy tab markup, reading the real installed-and-enabled plugin params (on J2Commerce 6 the checkbox comes from the consent system plugin through the J2Commerce event `AfterDisplayShippingPayment`; test 12 also requests the real checkout steps over HTTP). Optional AcyMailing paths are exercised against a minimal database fixture only; they are not a full AcyMailing installation/runtime compatibility proof. Lifetime-license detection is covered through the J2Commerce metafield database path, but it does not replace an end-to-end license plugin runtime test. For the J2Store 4 path, the render test additionally asserts the checkout step's hidden `task`/`option`/`view` inputs, the `button-payment-method` button (`type="button"`) and a 32-character Joomla form token, and a dependency-free Node DOM test (`tests/js/consent-validator.test.js`, CI job **Consent Validator (JS)**) runs `consent-validator.js` against a simulated DOM to prove the click guard actually blocks and that the Continue button stays disabled until consent is ticked (fail closed). Both cover the rendered markup and the client-side guard only; they do **not** run a live J2Store 4.1.8 checkout, so J2Store 4.1.8's server-side acceptance of the token is **not verified end-to-end** (no 4.1.8 package/Docker in CI). There is also **no CI lane with both shop components installed at the same time** (J5 installs J2Store 4, J6 installs J2Commerce 6). What makes such a mixed install the plain union of the two single cases is asserted instead: each of the two installer checks for deployed checkout overrides is reached only through its own component directory and reads only its own override path, so both lanes of the Consent Logging suite deploy both copies and require the one of the absent component to stay unreported.

## Features

- **Checkout Consent Checkbox** — Privacy consent during checkout (J2Commerce 6: J2Commerce event, validated and recorded on the server; J2Commerce 4: template override)
- **Privacy Policy Link** — Configurable link to privacy policy article
- **Address Management** — Frontend delete buttons for saved addresses
- **Automated Data Cleanup** — Scheduled anonymization after configurable retention period
- **MyProfile Privacy Tab** — User-facing privacy management in J2Commerce profile
- **Admin Notifications** — Email alerts on privacy-related user actions
- **Mail frame** — The customer and administrator notices follow the mail style of Joomla's mail templates (System, Mail Templates): with «HTML» or «Both» they are sent as HTML in the site's mail layout (including a template override of that layout) with the original text as alternative part; with «Plain text» they stay plain text. Customer data is escaped in the HTML part. Recipient, language, subject and the sent/failed result do not change. If the layout fails, the text mail is sent.
- **Activity Logging** — Audit trail for all privacy operations
- **Legal Compliance** — Swiss OR Art. 958f / MWSTG Art. 70 compliant retention

## Requirements

- Joomla 5.4 or later (5.4.x, 6.x)
- PHP 8.1 or higher
- J2Commerce 4.0 or higher (J2Commerce 6 supported)
- J2Commerce 6: **6.3.4 or later** for the checkout consent checkbox. The core checkout templates fire the event `AfterDisplayShippingPayment` since J2Commerce commit `d7992c66` (PR #1109, merged 2026-05-28, after the 6.3.3 version bump of 2026-05-27); 6.3.4 (version bump of 2026-06-01) is the first version that contains it. The installer warns when an older J2Commerce 6 is installed
- Joomla Privacy Component enabled (`com_privacy`)

---

## Installation

### Scope and Limitations

**Supported Product Types:**
- One-time purchases with standard retention periods
- Perpetual software licenses with extended data retention

**Current Limitations:**

This version does not include automated handling of recurring subscription products. Subscription-based products require:
- Real-time payment gateway integration for subscription status verification
- Complex state management for active, paused, and cancelled subscriptions
- Renewal cycle tracking and grace period handling

Organizations with subscription-based business models should contact Advans IT Solutions for custom implementation requirements.

**Recommended Approach for Subscriptions:**
- Apply standard accounting retention periods to all subscription orders
- Implement manual review processes for active subscription accounts
- Maintain separate documentation of subscription-specific data retention policies

### Install Steps

The plugin ships only inside the Joomla package **`pkg_privacy_j2commerce`** ([package README](../pkg_privacy_j2commerce/README.md)), which installs, updates and removes it together with its two bundled plugins. The plugin refuses to be installed on its own (the package would be missing its two other plugins).

1. Download `pkg_privacy_j2commerce_<version>.zip` from the latest release (tag `privacy-v<version>`)
2. **System → Install → Extensions**
3. Upload and install
4. **Enable via System → Manage → Plugins → Privacy - J2Commerce**

The package installs this plugin first, then **System - J2Commerce Privacy Consent** (`plugins/system/j2commerceprivacy`) and **Task - J2Commerce Privacy Cleanup** (`plugins/task/j2commerceprivacy`), and enables those two only when they were not installed before. This plugin keeps the state Joomla gives it (disabled on the first installation) until you enable it. On install and on every update this plugin migrates scheduled tasks created with the old routine ID `plg_privacy_j2commerce.autocleanup` to `plg_task_j2commerceprivacy.autocleanup`; the package then checks the required cleanup task (see [Scheduled tasks](#scheduled-tasks)).

### Migration from the standalone plugin

Releases up to 1.9.0 shipped this plugin as a standalone ZIP (`plg_privacy_j2commerce_<version>.zip`) whose installer installed the two bundled plugins itself. Such a site needs no manual step:

- **Through Joomla Update:** the update channel of the standalone plugin (`updates/update.xml` in this directory) announces the package as the next version of the plugin. **System → Update → Extensions** installs the package over the plugin.
- **By hand:** installing `pkg_privacy_j2commerce_<version>.zip` over the standalone plugin has the same result.

The package takes over the installed plugins as they are: Joomla updates each one in place, so their rows, settings, data and enabled states stay and no duplicate arises. A bundled plugin that is missing is installed and enabled. The package then assigns the three plugins to itself, removes every update site of the three plugins (also those that still point to the repository's former path `advansit/Joomla`) and registers its own. The migration follows the same rules as an update: the backup recommendation is shown once for the package, the file guard covers the files of all three plugins, and a bundled plugin that is installed in a newer version than the package brings stops the installation before anything is changed. An interrupted attempt can be repeated, it continues where the previous one stopped.

### Updating

The package bundles [System - J2Commerce Privacy](plugins/system/j2commerceprivacy/README.md) for checkout consent and guest-confirmation mail links, and [Task - J2Commerce Privacy Cleanup](plugins/task/j2commerceprivacy/README.md) for scheduled retention. Updates of the package update all three plugins and preserve their enabled/disabled states. The plugins have no update channel of their own. The task plugin being enabled is not the same as a published task with a working trigger.

The package manifest registers the update server (`../pkg_privacy_j2commerce/updates/update.xml` in this repository). New versions appear under **System → Update → Extensions** as **J2Commerce Privacy package**.

Before updating, take a current, complete site backup that can be restored independently; the installer cannot verify this. The first update attempt displays this recommendation and stops before changing files; start the update again afterwards. The installer decides by itself and keeps no file copies. If it reports a modified or unknown file that the update would replace or adjust, it stops before copying anything and lists the path and the SHA-256 hashes: review the file, resolve it manually or defer the update, then retry. There is no approval command or bypass. Settings and the enabled state of the bundled plugins are kept. After an update, check the scheduled task (see [Scheduled tasks](#scheduled-tasks)) and the template overrides. On update, template overrides that were already deployed are not touched (see [Updating overrides after plugin updates](#updating-overrides-after-plugin-updates)).

### Uninstall

Uninstall the package **J2Commerce Privacy package** via **System → Manage → Extensions**; it removes all three plugins. A single bundled plugin cannot be uninstalled on its own. Joomla's standard removal of the privacy plugin also drops the table `#__privacy_j2commerce_attempts` (failed attempts of the confirmation page, through the manifest's uninstall SQL). In addition, `script.php` (`uninstall()`) deletes all scheduled tasks of type `plg_task_j2commerceprivacy.autocleanup` from `#__scheduler_tasks`.

Not removed:

- template overrides copied into `templates/{template}/html/com_j2store/` and `templates/{template}/html/com_j2commerce/`
- J2Commerce orders, addresses and all other shop data (already anonymized data stays anonymized)
- lifetime-license flags in `#__j2commerce_metafields` / `#__j2store_product_customfields` (including a manually created `#__j2store_product_customfields` table)
- entries already written to `#__action_logs`

### Scheduled tasks

| Task (routine ID) | Need | What the installer does |
|---|---|---|
| **J2Commerce - Automatic data cleanup** (`plg_task_j2commerceprivacy.autocleanup`) | **Required**: without it, orders and saved addresses are not anonymised after the retention period, which data protection law requires | Created and switched on when missing |

After every installation and update, the shared installer (`shared/installer/ScheduledTasks.php`) checks the task:

- **Missing:** it creates the task through Joomla's Scheduler, switched on, every day at 02:15 UTC, with the task form's defaults (`anonymize_orders` and `delete_addresses` Yes) and the retention period and fiscal year end stored in this plugin (default 10 years, `12-31`). These task options are separate from the plugin's same-named settings, which apply to removal requests. The message after the installation names the task, its schedule and these settings.
- **Present and switched on:** nothing is changed and nothing is duplicated.
- **Switched off or trashed:** left as it is, because someone switched it off on purpose. The message after the installation and the system check say that anonymisation does not run and give the menu path to switch it on.
- **Scheduler not started:** if the task plugin is switched off, or Joomla's Scheduler has no web trigger (System - Schedule Runner off, or neither Lazy Scheduler nor Web Cron on) and no task of this plugin ran in the last two days, the message says so; a server cron job (`php cli/joomla.php scheduler:run`) is then the only way the task runs.

Check it under **System → Manage → Scheduled Tasks** (task, last run and log) or in the **System check** tab of this plugin, which shows the same and whether the Scheduler is started.

### Post-Installation Configuration

The plugin requires mandatory configuration before operation. Detailed setup steps are shown in the post-installation message. The following steps must be completed:

1. Enable the plugin in Joomla's plugin manager
2. Configure retention periods and legal compliance parameters
3. **Verify template overrides** — deployed automatically on first install; check the postflight message for which files were copied or skipped (see [Template Integration](#template-integration))
4. **Create a hidden menu item for Privacy Requests** (see below)
5. Configure lifetime-license flags if your shop sells perpetual licenses (optional)
6. Check that the automatic cleanup task the installer created is switched on and runs (see [Scheduled tasks](#scheduled-tasks))

Note: Failure to configure the lifetime-license flag for perpetual-license products can result in full anonymization after the retention period expires.

### Required: Privacy Request Menu Item

Joomla's `com_privacy` component requires a frontend menu item to generate valid SEF URLs. Without it, privacy request links in the user profile redirect to the home page.

**Create the menu item:**

1. Navigate to **Menus → Main Menu → New**
2. Set **Menu Item Type** to **Privacy → Create Request**
3. Set **Title** to e.g. "Datenschutzanfrage" / "Privacy Request"
4. Set **Access** to **Registered**
5. Set **Status** to **Published**
6. Under **Link Type**, set **Display in Menu** to **No** (hidden menu item)
7. Save

This menu item is required for the privacy request link in the J2Commerce profile privacy tab to work for logged-in users (the request form lets the user choose export or deletion). Guest users see a mailto link instead (see below).

---

## Joomla Privacy Framework

This plugin is a **privacy group plugin** that extends Joomla's built-in Privacy Suite (`com_privacy`). It does not replace or duplicate the core privacy system — it adds J2Commerce-specific data handling on top of it.

**What Joomla's Privacy Suite provides (core):**
- Privacy request management UI (`Users → Privacy → Requests`)
- Export and deletion request workflow
- Consent tracking (`#__privacy_consents`)
- Action logging (`#__action_logs`)
- Scheduled task infrastructure

**What this plugin adds:**
- J2Commerce order, address, and cart data in exports (`onPrivacyExportRequest`)
- Removal requests are always carried out (`onPrivacyCanRemoveData` refuses only an account of a different address). Orders within the retention period are kept and reported.
- Order anonymization with configurable retention (`onPrivacyRemoveData`)
- Lifetime license detection to preserve email after retention expires
- Checkout consent checkbox
- Self-service privacy tab in the J2Commerce MyProfile page
- Scheduled automatic cleanup task
- Privacy requests of guest customers (no user account) and of accounts with earlier guest orders, see [Guest Customers](#guest-customers-and-earlier-guest-orders)

For a full overview of how Joomla's Privacy Suite works, see the [Joomla Privacy Suite Guide](https://docs.joomla.org/Privacy_Suite_Guide).

---

## Guest Customers and Earlier Guest Orders

J2Commerce stores a guest order with `user_id = 0` and the e-mail address the customer entered (`user_email`). It never links such an order to a user account created later with the same address. Joomla's `com_privacy` passes no user to the privacy plugins when no account exists for the request address (`user = null`), and its frontend request and confirmation pages are only open to logged-in users.

### Which data a request covers

For export and removal requests this plugin matches, in every J2Commerce data set:

| Data | Matched by |
|------|-----------|
| Orders (incl. order items and the complete order info row: billing and shipping name, address, phone, company, tax number) | `user_id` of the account, **and** guest orders (`user_id = 0`) whose `user_email` equals the request address or the account address |
| Saved addresses | `user_id` of the account, and guest addresses (`user_id = 0`) whose `email` equals one of these addresses |
| Checkout consent records of guest orders | the J2Commerce 6 order (marker with the order number; consents are recorded for J2Commerce 6 orders only, so J2Store order numbers are not used for the lookup); every record of the order is exported with its state (valid, obsolete, invalidated), IP address and user agent are removed when the order is anonymized |
| Carts | `user_id` of the account only. Guest carts carry no e-mail address and expire with the session; a request without account never touches carts |
| AcyMailing, records of an earlier template override | the request and account address; guest records are exported unchanged (domain `legacy_consents`, Joomla's consent plugin exports only account records) and anonymized by a removal request. A guest record of an earlier template override counts only when one of the complete addresses in its text equals a request address (same address syntax as a request address, case-insensitive), so `anna@example.com` never matches `joanna@`, `o'anna@`, `éanna@` or `💡anna@` |
| Newsletter consents of the website form (current kind with the marker `<!-- advans-newsletter-form -->`, and old header-form records with Joomla's registration subject `PLG_SYSTEM_PRIVACYCONSENT_SUBJECT`, `user_id = 0`, e-mail in the body) | the account (`user_id`), and guest records (`user_id = 0`) whose **subscriber address field** (`E-Mail-Adresse: …` line, `<p>Email: …</p>` paragraph) names the request or account address as a complete address, same rules as above; the field counts only directly before the IP address field (as the writers lay it out), and only if the body has exactly one such field holding exactly one address; an address elsewhere in the body (for example a line of the displayed consent text that looks like the field) never counts, and a body without such a field, or with two, never matches. Guest records are exported (domain `newsletter_consents`, source `form`); a removal request anonymizes them at once |
| Checkout newsletter consents (markers `<!-- advans-newsletter-consent -->` and `<!-- advans-newsletter-order:ORDER_ID -->`, `user_id` of the order) | the account (`user_id`), and guest records of the request's J2Commerce 6 guest orders (order number, as for checkout consents); guest records are exported (domain `newsletter_consents`, source `checkout`); a removal request marks them invalid at once and removes IP address and user agent together with the order |
| Joomla registration consents (`PLG_SYSTEM_PRIVACYCONSENT_SUBJECT`) | `user_id` of the account only; exported by Joomla's consent plugin, anonymized by a removal request |

The comparison ignores case and surrounding spaces and is otherwise byte-exact: accented letters and the sharp s are different letters. The database collation (`utf8mb4_unicode_ci`, `utf8mb4_general_ci`) would treat `muller@` and `müller@` or `strasse@` and `straße@` as equal although they are addresses of different people, so the database only preselects candidates without deciding: values of ASCII characters by their ASCII lower case, every value with a non-ASCII or control character (tab, line break) as a candidate (no database case table, locale or trim rule can lose a match), read in batches. The decision is made in PHP (trimmed, Unicode lower case, independent of the server locale), and the rows are then addressed by their exact stored value (`utf8mb4_bin` on MySQL and MariaDB, deterministic by default on PostgreSQL). Joomla itself finds the user account of a request with the collation: if that account has such a different address, this plugin refuses a removal request with a reason (so neither it nor Joomla's user plugin changes that account) and leaves the account out of an export with a warning (Joomla's own plugins still add the account data: do not send that export). Order items, billing data and checkout consents are linked to an order only by its order number; if that number also belongs to an order outside the request, they are neither exported nor anonymized for it (logged). Orders of **another account** are never matched, even if they carry the same e-mail address, and guest orders of other addresses are never matched, even with the same name. The placeholder `anonymized@deleted.invalid` of anonymized orders is never used as a request address. A request without account and without a valid address changes nothing.

This applies to both cases:

- **Guest customer without account:** the export contains the guest orders, guest addresses and checkout consents of the address. A removal request anonymizes the guest orders outside the retention period, keeps and reports the others (e-mail to the request address, administrator message) and deletes the guest addresses while **Delete Addresses** is on. The customer e-mail names only what was removed: it says saved addresses were deleted only with that option on.
- **Account with earlier guest orders:** the export and the removal request cover the account's orders and the guest orders placed with the request or account address before the account existed.

Retention works as for registered users: every order is kept until the end of its retention period (**Retention Period**, counted from the end of the fiscal year of the order) and anonymized afterwards. Orders with a lifetime license keep their order e-mail address. Guest orders kept by a removal request are anonymized later by the cleanup task (guest orders outside the retention period, per order). A removal request is not refused for retention reasons (only an account of a different address is refused, see above, and an account that cannot be marked for a retry, see [Consent Recording](#consent-recording)).

### Process for a guest customer

1. **The customer asks by e-mail.** The Privacy tab of a guest session shows a `mailto:` link to **Support Email** (see [Profile Privacy Tab](#profile-privacy-tab)); any other written request works as well.
2. **The administrator creates the request** under **Users → Privacy → Requests → New**: e-mail address of the customer (exactly as used for the orders, case does not matter), request type export or removal. Joomla sets the status *Pending* and sends the customer the mail *Privacy: Request Export of Data (Admin)* or *Privacy: Request Removal of Data (Admin)* with a confirmation code valid for 24 hours. Joomla refuses a second open request of the same type for the same address.
3. **The customer confirms** through the link in that mail. With **Guest Request Confirmation** on (default), the bundled system plugin points both links of the mail (`{TOKENURL}` and `{FORMURL}`) to the confirmation page of this plugin, `index.php?option=com_ajax&plugin=j2commercePrivacy&group=privacy&format=html&task=confirmRequest`. The page asks for the e-mail address and the confirmation code (prefilled from the link) and works without login. It checks the code exactly as `com_privacy` does (stored hash, 24 hours from creation), sets the request to *Confirmed* (status 1), removes the code so the link cannot be used twice, notifies the super users and writes the action log entry *confirmed request*. An expired code that matches cancels the request (status *Invalid*), as in `com_privacy`; the administrator then creates a new one. A wrong code changes nothing. The submission needs Joomla's form token. Failed attempts are limited within 15 minutes: 5 per session, 5 per e-mail address and 20 per client IP address. The address and IP limits are stored server-side in the table `#__privacy_j2commerce_attempts`, so a new session does not reset them; every attempt is counted and its count read back in one database transaction, so parallel requests are admitted exactly up to the limit, never more and never fewer; the client IP address is checked first, and once it is over its limit nothing else is written, so one client cannot fill the table with new addresses; a successful attempt is given back, so customers who confirm correctly from one shared network do not use up its limit, and a count that reaches zero removes its row, so a window always starts with a failed attempt; without this counter (table missing, database error) the page confirms nothing; the table holds only HMAC-SHA256 hashes made with the site secret, never an address or IP address, and the rows of ended windows are removed whenever an attempt is counted and by the cleanup task. The client IP address comes from Joomla (`X-Forwarded-For` only with **Behind Load Balancer** on in the Global Configuration). While a limit is used up, even the right code is refused. A wrong code, an address without a pending request, a request that is no longer pending and a used-up limit all get the same message after the same work, so the page does not tell whether a request exists.
4. **The administrator carries out the request** in the request view: **Export Data** / **Email Data Export** for an export, **Delete Data** for a removal (see [Managing Requests](#managing-requests)), then **Complete**.

The same page also works for customers with an account, so the request mail can be used by both. Requests a logged-in user creates in the frontend keep Joomla's own confirmation links.

**Mail template:** no change is needed. The plugin replaces the link values while Joomla renders the mail (`onMailBeforeRendering`), the template text under **System → Templates → Mail Templates** stays as it is. If you rewrote these templates, keep `{TOKENURL}` or `{FORMURL}` and `{TOKEN}` in them. With **Guest Request Confirmation** off, the mail keeps Joomla's links and the confirmation page answers that it is not available; customers without account can then not confirm requests (Joomla's page requires a login).

**Requirement:** the bundled system plugin **System - J2Commerce Privacy Consent** must be enabled (the package enables it on its first installation), otherwise the mail keeps Joomla's links.

### Coexistence with the standalone Core privacy adapter

The optional [Core privacy requests system plugin](../../plg_system_privacyrequests/)
adds public account-free removal-request creation without replacing this shop
plugin or its guest confirmation. Its
[three-package upgrade and rollback procedure](../../plg_system_privacyrequests/#existing-site-three-package-upgrade-and-rollback-boundary)
applies when upgrading an existing coupled test installation: generic plugin ZIP,
Appointments component ZIP, then the shop package ZIP (`pkg_privacy_j2commerce`, which takes over an existing standalone shop plugin); keep the generic
adapter disabled until its operator contact route and captured test delivery are
verified. Do not install a shop solely to use the standalone adapter.

Keep this plugin, the existing **Guest Request Confirmation** setting and its
bundled consent system plugin in their verified states. Administrator-created
export/removal mail keeps this plugin's existing guest route; the generic adapter
uses the distinct native `com_privacy.notification.remove` template and its own
route. Already-sent shop links are not rewritten or migrated. Registered Core
requests, legal blockers, anonymization and retention responsibilities remain in
place. No request statuses or accounts are manufactured during the handover.

The coupled upgrade checks preserved disabled task/mail states; that is not a
claim about a fresh shop installation, whose package installer enables its
bundled task plugin. Do not activate real mail or Scheduler work as part of this
handover. While the generic adapter is disabled, hold processing of its managed
requests rather than bypassing its additional completion guard.

---

## Checkout and Profile Behavior

### Checkout Consent Checkbox

The plugin adds a privacy consent checkbox to the J2Commerce checkout (step 4: Shipping & Payment).

- **J2Commerce 6:** the bundled system plugin **System - J2Commerce Privacy Consent** (`plg_system_j2commerceprivacy`, installed by the package together with this plugin and enabled on its first installation) renders the checkbox through the J2Commerce event `AfterDisplayShippingPayment`, which the J2Commerce 6 core templates (bootstrap5 and uikit, J2Commerce 6.3.4 or later) fire directly before the Continue button. The checkbox therefore appears with the J2Commerce core templates and with any template override that keeps this event call. No J2Commerce 6 checkout override is shipped or deployed; for your own override, copy the J2Commerce core template (`components/com_j2commerce/tmpl/checkout/bootstrap5/default_shipping_payment.php`) and keep the event call.
- **Checkout overrides of earlier plugin versions (J2Commerce 6):** versions up to 1.5.5 copied `html/com_j2commerce/checkout/default_shipping_payment.php` into the site templates. That copy replaces both core templates and lacks newer J2Commerce features (payment-step custom fields, payment method descriptions, image URL handling, uikit markup). When J2Commerce 6.3.4 or later is installed, an unchanged copy from an earlier plugin version causes the installer to pause and list its path. Compare it with the current shop template and resolve the conflict manually before retrying; the installer never renames or deletes the file. A **changed** copy may contain your own changes: it is left in place and the installer warns about it. With an older or unknown J2Commerce version the installer does not retire or alter the copy, because it may still be needed to render the checkbox.
- **J2Commerce 4 / J2Store:** the checkbox is rendered by the template override `default_shipping_payment.php`. See [Template Integration](#template-integration). The override carries the hidden `task`/`option`/`view` inputs, the button id `button-payment-method` that J2Store's own checkout script binds to, and the Joomla form token: J2Store 4.1.8 (security release of 2026-09-15) checks the token on `shipping_payment_method_validate` and answers "Invalid Token" without it. A copy deployed by an earlier plugin version has neither the token nor those inputs, and its Continue button is still a plain `type="submit"`. After updating J2Store to 4.1.8, replace such a copy with `overrides/com_j2store/checkout/default_shipping_payment.php` (the simplest and recommended path). If you merge by hand instead, take over **all** of these changes, not only the end block: (1) add `use Joomla\CMS\HTML\HTMLHelper;` next to the other `use` statements, otherwise the `HTMLHelper::_('form.token')` call fails with an undefined class; (2) change the Continue button from `<button type="submit" …>` to `<button type="button" id="button-payment-method" …>`, so J2Store's own checkout script posts the step (a plain submit button no longer does), and — while the consent checkbox is shown and required — render it `disabled` so the consent validator can re-enable it only after the box is ticked; and (3) add the hidden-field and token block (the three hidden inputs `task`, `option`, `view` plus `HTMLHelper::_('form.token')`) **inside the same wrapper as the Continue button**, directly after it, not behind that wrapper's closing tag. While the consent checkbox is shown and required the override renders that button `disabled`; the guard in `media/plg_privacy_j2commerce/js/consent-validator.js` re-enables it only once the checkbox is ticked and disables it again when it is cleared. If that deferred script is blocked or fails to load the button stays disabled, so the step fails closed — necessary because J2Store 4 has no server-side consent check and `type="button"` no longer triggers the browser's native required-field validation. (With the checkbox hidden the validator never loads, so the button is not disabled and checkout is not blocked.)

**Validation (J2Commerce 6):** J2Commerce 6 loads the checkout steps via AJAX and removes `<script>` tags from the step HTML, so the consent is validated on the server by the system plugin.

- **When consent is enforced** depends only on the plugin options: **Show Consent Checkbox** and **Consent Required** are Yes. Neither the template nor any request parameter (`template`, `templateStyle`, `Itemid`) nor a skipped step nor extra segments in the task (`checkout.confirm.x`, which Joomla runs as `checkout.confirm`) switches the check off.
- Every render of the shipping & payment step discards an earlier consent, so the checkbox has to be ticked again. The consent is removed before J2Commerce handles the render request (`checkout.shippingPaymentMethod`, with a valid form token like J2Commerce requires) and the session is saved at once, because J2Commerce 6.7 and later do not save the session of a render request that changes no shipping selection. If the site sent output before routing (for example a displayed PHP notice), the session cannot be saved at once: the step is then not rendered and shows the consent message instead when the consent is required, or a hint to reload the page when it is optional, and loading it again renders it with the checkbox unticked.
- Shipping & payment step (`checkout.shippingPaymentMethodValidate`, also when called as `controller=checkout&task=shippingPaymentMethodValidate`): ticked, the consent is stored in the session for the current J2Commerce cart; not ticked while required, J2Commerce receives a field error for `j2commerce_privacy_consent` and the checkout does not advance.
- Confirmation (`checkout.confirm`) and payment submission (`checkout.confirmPayment`, browser POST) are refused while required and no consent is stored for the current cart. This covers requests that skip the shipping & payment step, zero-total orders and cart changes (for example a login in another tab): the shopper has to tick the checkbox again. Off-site payment returns (GET) are not refused.
- A custom J2Commerce 6 checkout override that neither fires `AfterDisplayShippingPayment` nor renders the checkbox (`j2commerce_privacy_consent`) cannot complete a checkout while consent is required. The installer warns about such overrides (also in the `bootstrap5/`, `uikit/` and, for J2Commerce before 6.3.7, `uikit3/` subfolders) on installation and update.

**Validation (J2Commerce 4 / J2Store):** the `com_j2store` checkout override keeps the client-side script, installed as `media/plg_privacy_j2commerce/js/consent-validator.js` (source in this repository: `media/js/consent-validator.js`). J2Store 4 has no server-side consent check, and its own checkout script posts the shipping & payment step on a **click** on `#button-payment-method` (not on a form submit). The script therefore installs a capture-phase click guard on `document`: while the required checkbox is unticked it cancels the click (`preventDefault` + `stopImmediatePropagation`) before J2Store's handler runs, shows the error and focuses the checkbox. Because the guard sits on `document` in the capture phase, it also covers a step that is loaded into the page later by AJAX. A second, narrower path guards a real form submit, but only for forms matching `form[action*="j2store"], form.j2store-checkout-form` that are already in the page at `DOMContentLoaded` together with the checkbox, so it is not a fallback for an AJAX-loaded step. Because `type="button"` also removes the browser's native validation of the checkbox's `required` attribute, the override additionally renders `#button-payment-method` **disabled** whenever the consent checkbox is shown and required; `consent-validator.js` enables it only while the box is ticked (synced on load and on every `change`, delegated on `document` so it also covers an AJAX-loaded step) and disables it again when the box is cleared. If the deferred validator asset is blocked or never loads, the button stays disabled and the step cannot advance — the path fails closed. (With the checkbox hidden the validator never loads, so the button is left enabled and checkout is not blocked.) This client-side guard is the only consent enforcement on the J2Store 4 path and runs in the browser, so it is not a substitute for a server-side check; its runtime blocking and the fail-closed disabled-button state are exercised by the executable DOM test `tests/js/consent-validator.test.js` (CI job “Consent Validator (JS)”).

### Consent Recording

Consent is stored in Joomla's core table `#__privacy_consents`. No table of its own is created.

| Column | Value |
|--------|-------|
| `user_id` | `user_id` of the order (`0` for guest orders) |
| `state` | `1` (valid). Core semantics apply: `0` obsolete, `-1` invalidated in **Users → Privacy → Consents** |
| `created` | Time the order was saved |
| `subject` | `PLG_SYSTEM_J2COMMERCEPRIVACY_CONSENT_SUBJECT` (translated in the backend) |
| `body` | Order number, IP address and user agent (the same evidence Joomla's registration consent stores), plus the marker `<!-- j2commerce-order:ORDER_ID -->` |
| `remind`, `token` | Core defaults (`0`, empty) |

**When:** on J2Commerce 6, when J2Commerce has accepted the order. On `checkout.confirmPayment` the system plugin captures the order number from the user state `j2commerce.order_id` (set by the confirmation step), the consent cart and the request data (IP address via Joomla's `IpHelper`, respecting "Behind Load Balancer"; user agent): for a POST only with a valid form token, for a GET return from an off-site payment provider without one. After J2Commerce's controller has run, the consent is written if the order exists, was created from the cart the consent was given for and is no longer incomplete (`order_state_id` 5). J2Commerce saves an incomplete order whenever the confirmation step is rendered; such orders, orders rejected by `AfterOrderValidate` or by the payment plugin, and orders of another cart get no record. Off-site payments are recorded on the return request if the payment plugin has updated the order status by then; a status set only later by a server-to-server notification is not covered. Without a cart (ID 0) the consent cannot be bound: a required consent is refused, an optional one is not stored. Exactly one record is written per order; rows from parallel requests are removed again.

**Guests:** the record gets `user_id = 0`. The e-mail address is **not** copied into the consent; the guest is traced through the order (order token, `user_email` of the order and the order number in `body`).

**What is stored and why:** the time of the consent (`created`), the order number, the IP address and the browser user agent (`body`), and the `user_id` of the order. IP address and user agent are stored as proof of the consent and for the security of the shop (legitimate interest).

**How long:** IP address and user agent are kept as long as the order they belong to has to be kept (accounting retention period, counted from the end of the fiscal year of the order). They are removed from the consent record when this plugin anonymizes the order (removal request or cleanup task; only orders outside the retention period; a removal request does this for J2Commerce 6 orders, as consents are recorded only for them and name only the order number), and the cleanup task also removes them when the record is outside the retention period, when its order no longer exists in any J2Commerce data set (deleted) or when the order was already anonymized. The record itself stays as evidence without these personal data: `user_id`, `state`, `created`, `subject` and the order number are kept, and `body` then says that IP address and user agent were removed (marker `<!-- j2commerce-evidence-removed -->`), in the website's default site language (this note is written while an administrator or the cleanup task processes the order, so it does not depend on the language of the acting person). Consent records of other orders are not changed. With **Anonymize Orders** (plugin) or `anonymize_orders` (task) off, orders are not anonymized; the cleanup task still removes the evidence of records outside the retention period.

**Export and deletion:** Joomla's privacy export (`plg_privacy_consents`) only includes consent records with the requesting user's `user_id`, and Joomla deletes consent records only when a user account is deleted. For checkout consents of guest orders (`user_id = 0`), this plugin adds the domain `checkout_consents` to the export of a request whose address matches the guest order (see [Guest Customers](#guest-customers-and-earlier-guest-orders)). It does not delete consent records: it removes IP address and user agent when it anonymizes the order (see above).

**Operator responsibilities:** describe the stored data (IP address, user agent, order number, time), its purpose (proof of consent, shop security) and its storage period (the retention period of the order) in your privacy policy. Schedule the cleanup task (or process removal requests) so that expired orders are anonymized; guest orders are anonymized by the cleanup task. The consent records themselves, without IP address and user agent, are not deleted automatically; decide how long you keep them.

**Not recorded:** consents are never created retroactively from the mere existence of an order, because an order is no evidence that the checkbox was ticked. Orders placed before this version, and checkouts on J2Commerce 4 / J2Store, have no checkout consent record.

**Records of an earlier template override:** consent records with the subject `PLG_PRIVACY_J2COMMERCE` were written by earlier site template overrides, partly afterwards when the MyProfile tab was opened (dated with the newest order). They are no evidence of a checkout consent and are never assigned to an order. On installation and update (all such records), in removal requests (the user's records and guest records containing the request or account e-mail address) and in the cleanup task, the e-mail address, IP address and user agent are removed; the record gets the subject `PLG_SYSTEM_J2COMMERCEPRIVACY_CONSENT_SUBJECT_LEGACY`, the neutral legacy body text in the website's default site language and `state = -1` (invalid). Such records are not shown in the Privacy tab and do not count as consent. The installer reports how many records were anonymized.

**Other consent records in the same table (removal requests):** a privacy request also handles the rows of other writers in `#__privacy_consents` that belong to the person (matching rules: [Which data a request covers](#which-data-a-request-covers)). Rows of another account and rows of other writers are never touched.

| Kind | Export | Removal request |
|------|--------|-----------------|
| Joomla registration consent of the account (`PLG_SYSTEM_PRIVACYCONSENT_SUBJECT`, `user_id` of the account) | Joomla's consent plugin | Anonymized at once: neutral body (`PLG_SYSTEM_J2COMMERCEPRIVACY_CONSENT_BODY_ERASED`, default site language, markers `<!-- j2commerce-consent-erased -->` and `<!-- j2commerce-evidence-removed -->`), `state = -1`; subject, `user_id` and time stay |
| Newsletter form record (current kind, old header-form kind) | Account records: Joomla's consent plugin. Guest records naming the address: domain `newsletter_consents` | Anonymized at once, as above (the e-mail address, IP address and user agent are gone) |
| Checkout newsletter consent | Account records: Joomla's consent plugin. Guest records of the request's guest orders: domain `newsletter_consents` | `state = -1` at once (the subscriber is deleted in the same request). IP address and user agent stay until the order is anonymized, exactly like the checkout consent, as evidence for newsletters already sent: the lines `IP-Adresse:`/`IP address:` and `Browserkennung:`/`User agent:` get the value `PLG_SYSTEM_J2COMMERCEPRIVACY_NEWSLETTER_EVIDENCE_REMOVED` (default site language) and the markers `<!-- advans-newsletter-evidence-removed -->` and `<!-- j2commerce-evidence-removed -->`; if one of the two lines is not found the whole body is replaced by a neutral note with the order number (fail-closed). The cleanup task does the same for records outside the retention period and for records whose order no longer exists with personal data in any J2Commerce data set. When the order can no longer be attributed (anonymized or deleted, no address and no account left in any data set), the record also becomes invalid (`state = -1`) and loses any pending-removal marker: nobody can be named for it any more, and no request or retry could reach it. An order that keeps its address (lifetime license) or belongs to an account keeps its record valid; age alone only removes the evidence |

While a newsletter subscriber of the request is kept (AcyMailing lookup failed, or a listener of `onJ2CommercePrivacyBeforeNewsletterRemoval` failed, see [AcyMailing Integration](#acymailing-integration)), the newsletter is still running: the guest records of the request, which a retry finds again by the address, then stay unchanged, and carrying out the removal again processes them together with the subscriber. Records a retry could no longer attribute are processed all the same: those of the account (Joomla's privacy plugin for user accounts pseudonymises the account in the same request, so a retry arrives without account) and the checkout newsletter consents of guest orders that the same request anonymizes (the anonymized order no longer carries the address). Order of a removal request: newsletter subscriber, consent records, then addresses, carts and orders. If a consent step fails (guest-order lookup, consent records, placeholder contact), the administrator gets a warning (`PLG_PRIVACY_J2COMMERCE_CONSENTS_INCOMPLETE`), the orders are not anonymized in this run (they keep the address a retry needs), no completion e-mail goes to the customer and the administrator gets the orders that will be kept as a warning (`PLG_PRIVACY_J2COMMERCE_REMOVAL_INCOMPLETE_RETAINED`); carrying out the removal again does both and sends the e-mail. For an account the retry arrives without account, because Joomla pseudonymised it in the first run: already in `onPrivacyCanRemoveData`, before any plugin removes anything, the plugin therefore stores on the account (if that fails, the request is refused and nothing is removed) (params key `plg_privacy_j2commerce_pending`, written directly without user events and set in the shared User object of the request as well, so that a later save of that object by Joomla's user plugin keeps it) the HMAC-SHA256 hashes, keyed with the site secret, of the request and account addresses, never the addresses themselves. A removal request without account whose address matches exactly one such marker of a pseudonymised account continues with that account (orders, carts, consent records). The marker is removed once the consent records are processed and no newsletter subscriber was kept; several matching markers are ambiguous: like a lookup that fails, they continue nothing, and the request is reported as incomplete (warning, orders not anonymized in that run). In the same way the guest checkout newsletter consents of the request carry a marker `<!-- j2commerce-removal-pending:HASH -->` (the same HMAC, never the address) from the first run until they are invalidated, so that a retry finds them even if the cleanup task anonymized their order in between.

**Uninstall:** consent records are Joomla core data and remain in `#__privacy_consents`.

### Profile Privacy Tab

The privacy tab in J2Commerce's "My Profile" shows consent status and a privacy request link. Its content is the override `myprofile/default_privacy.php`, which renders the layout `privacy_tab`: a copy in `templates/{template}/html/layouts/plg_privacy_j2commerce/privacy_tab.php` takes precedence over the plugin's `layouts/privacy_tab.php`. The override passes the request URL raw (`Route::_()` with `xhtml=false`) and the layout escapes it once; the layout also decodes `&amp;` first, so an override copy of an earlier version, which passed the URL already escaped and is never overwritten, still gives a link escaped once.

> **Template override required.** The privacy tab is only rendered when the MyProfile template overrides (`default.php`, `default_privacy.php`) are in place. See [Template Integration](#template-integration) for details.

**Consent status lookup** (valid records only, `state = 1`):

| User Type | Lookup |
|-----------|--------|
| Logged-in | Records with the user's `user_id` and the subject of this plugin or of Joomla's registration/profile consent (`PLG_SYSTEM_PRIVACYCONSENT_SUBJECT`). Consents of other extensions are not shown |
| Guest (order token and `guest_order_email` in the J2Commerce session) | The checkout consent of exactly the one order identified by that token and e-mail address, the same order J2Commerce shows the guest. Other orders of the same e-mail address are not shown |

**Privacy request buttons** (logged-in users and verified guest sessions): one button for a data export request while **Show Export Data** is Yes, and one for a data deletion request while **Show Delete All Data** is Yes. With both options off, the tab shows only the consent status.

| User Type | Link |
|-----------|------|
| Logged-in | Both buttons open the `com_privacy` request form (`index.php?option=com_privacy&view=request`; requires the menu item, see above). The form offers both request types and cannot be preselected through the URL, so the shopper selects the type there |
| Guest | `mailto:` link to **Support Email**, or the site e-mail address if empty, with the request type as subject (guests cannot use `com_privacy`: Joomla's Dispatcher redirects them to login). The administrator then creates the request, see [Process for a guest customer](#process-for-a-guest-customer) |

**Show Privacy Section** off hides the tab. **Show Delete Address Buttons** off hides the delete button per address in the Addresses tab (`myprofile/default_addresses.php`). Every option applies only while the plugin is enabled; with the plugin disabled, the overrides show neither the tab nor the delete buttons.

---

## Template Integration

This plugin is a **native Joomla privacy plugin**, not a J2Commerce plugin. It is registered under Joomla's `privacy` plugin group, which is what allows it to participate in Joomla's built-in Privacy Suite (`com_privacy`): handling data export requests, deletion requests, consent tracking, and the scheduled cleanup task.

The trade-off is that J2Commerce does not know about it. J2Commerce's `eventWithHtml()` — the mechanism J2Commerce uses to let plugins inject content into its views — only loads plugins from its own `j2store` group. Plugins in the `privacy` group are invisible to it. This means there is no event hook available inside J2Commerce's checkout or MyProfile views that this plugin can use.

Template overrides are the solution: by placing PHP files in `templates/{active-template}/html/com_j2store/` (J2Commerce 4.x) or `templates/{active-template}/html/com_j2commerce/` (J2Commerce 6.x), the overrides run as part of J2Commerce's own rendering and can check for this plugin via `PluginHelper` to conditionally add the consent checkbox and Privacy tab.

### Automatic deployment on first install

On first install, `script.php` copies the bundled overrides into every active frontend template.

**J2Commerce 4.x** (`com_j2store`):
```
templates/{template}/html/com_j2store/checkout/default_shipping_payment.php
templates/{template}/html/com_j2store/myprofile/default.php
templates/{template}/html/com_j2store/myprofile/default_addresses.php
templates/{template}/html/com_j2store/myprofile/default_privacy.php
```

**J2Commerce 6.x** (`com_j2commerce`; no checkout override, the core templates show the consent checkbox):
```
templates/{template}/html/com_j2commerce/myprofile/default.php
templates/{template}/html/com_j2commerce/myprofile/default_addresses.php
templates/{template}/html/com_j2commerce/myprofile/default_privacy.php
```

Rules:
- Files are **only copied if they do not already exist** — existing customisations are never overwritten.
- On **updates**, only `myprofile/default_privacy.php` is copied, and only into templates that already have `myprofile/default.php` for an installed J2Commerce component and where it is still missing (the deployed `default.php` loads it for the Privacy tab). All other overrides are not changed. An unchanged J2Commerce 6 checkout override of an earlier plugin version (J2Commerce 6.3.4 or later) stops the update and lists its path until you have reviewed and resolved it manually; the installer never renames, copies or deletes it (see [Checkout Consent Checkbox](#checkout-consent-checkbox)). Installation and update warn about J2Commerce 6 checkout overrides (including `bootstrap5/`, `uikit/` and, for J2Commerce before 6.3.7, `uikit3/` subfolders) that neither fire the J2Commerce event `AfterDisplayShippingPayment` nor render the consent checkbox; with a required consent the checkout cannot be completed with them.
- A deployed **J2Store 4** checkout override of an earlier plugin version is neither replaced nor renamed, because it may carry your own changes. Installation and update warn about such a copy, recognised by this plugin's header marker, as soon as **one** part of the submission contract is missing: the Joomla form token, one of the hidden fields `task`, `option`, `view`, the Continue button as `type="button"` with `id="button-payment-method"`, or that button's fail-closed `disabled` attribute, which has to be rendered in the button's **opening tag** whenever `$_showConsent` and `$_consentRequired` both hold. Only the opening tag is read, because that is the only place the attribute disables anything, so an expression parked in the button's label does not count. The parts also have to sit inside the same wrapper as that button, because that wrapper is the narrowest scope J2Store's checkout script can serialise, and markup inside a PHP or HTML comment does not count, nor does markup that is only emitted inside a condition, a loop or a function body. Two further rules apply to the token: it has to be **rendered on every pass**, so a call behind a condition, in a loop or inside a function body is reported even when that condition is in fact always true, and if you inline the token field yourself instead of calling the helper, the field's `name` has to come from Joomla's `Session::getFormToken()`, either fully qualified or with `use Joomla\CMS\Session\Session;`. Any other class name there would be undefined at render time. J2Store 4.1.8 rejects the checkout step without a valid token. Replace such a copy by hand with `overrides/com_j2store/checkout/default_shipping_payment.php`, see [Checkout Consent Checkbox](#checkout-consent-checkbox).
- The postflight message lists which files were copied and which were skipped.

### Manual deployment

If the automatic copy was skipped (file already existed, or you are installing on a non-standard template path), copy the source files manually:

```
# Source (inside the installed plugin)
JPATH_PLUGINS/privacy/j2commerce/overrides/com_j2store/      # J2Commerce 4.x
JPATH_PLUGINS/privacy/j2commerce/overrides/com_j2commerce/   # J2Commerce 6.x

# Destination (repeat for each active template)
templates/{your-template}/html/com_j2store/      # J2Commerce 4.x
templates/{your-template}/html/com_j2commerce/   # J2Commerce 6.x
```

### Requirements

- Joomla template based on **Bootstrap 5** (`default.php` uses BS5 tab markup)
- J2Commerce MyProfile view enabled

---

## AcyMailing Integration

This plugin includes optional AcyMailing support for both the **Privacy Suite** (data export and deletion) and the **MyProfile Newsletter tab** (subscription management).

### How it works

The integration uses **direct DB queries** against AcyMailing's tables — no AcyMailing PHP classes, helper files, or `acym_get()` are loaded. This means:

- Works with all AcyMailing versions: 6.x, 7.x, 8.x, 9.x, 10.x
- Works with all license tiers: Starter, Essential, Enterprise
- Works whether AcyMailing is enabled or disabled in Joomla
- Gracefully skipped when AcyMailing is not installed — no errors, no impact on existing behaviour

**An unsubscribe outlives a removal request.** Before a subscriber is removed, the plugin fires `onJ2CommercePrivacyBeforeNewsletterRemoval` (plugin group `j2commerce`, arguments `email` and `acymId`) while the subscriber still exists. A shop plugin can keep a minimal suppression record there, so the address is never subscribed again automatically after its list rows (including an unsubscribed status) are gone. If a listener throws, the subscriber is kept, the error is logged (`plg_privacy_j2commerce`, User Actions Log entry "AcyMailing subscriber kept") and the administrator gets a warning to repeat the removal. The rest of the removal request is carried out. The removal message and the customer e-mail then name the newsletter data as kept, not as deleted.

The plugin detects AcyMailing by scanning the database for a table ending in `acym_configuration`. If not found, all AcyMailing code paths are bypassed.

If the initial subscriber-address lookup fails while AcyMailing is detected, the
existing privacy removal callback logs a sanitized error and displays an administrator
warning. The removal summary and customer notice identify newsletter removal as
unverified/kept, not deleted. Repair the lookup/storage problem and retry native Core
**Remove** before assessing completion. This is the existing AcyMailing integration,
not a second newsletter-erasure engine; Core's successful callback dispatch alone
does not prove newsletter deletion. When the standalone Core guest-request adapter
is enabled, that warning also prevents its successful removal outcome and separate
**Complete**. Without such a completion guard, the administrator must not interpret
Core's separate completion action as verified erasure.

### Privacy Suite: what is exported and deleted

**Export (`onPrivacyExportRequest`):**

A `newsletter_subscriptions` domain is added to the export containing:

| Field | Source table | Description |
|---|---|---|
| email | `acym_user` | Subscriber e-mail address |
| name | `acym_user` | Subscriber name |
| confirmed | `acym_user` | Whether the subscriber confirmed their opt-in |
| created | `acym_user` | Subscription creation date |
| list / status / dates | `acym_user_has_list` | List name, subscribed/unsubscribed, subscription and unsubscribe dates |
| field / value | `acym_user_has_field` | Custom field values (name, address, phone, etc.) |
| campaign / send_date / opened / bounce / device | `acym_user_stat` | Per-campaign delivery and engagement stats |
| campaign / url / clicks / last_click | `acym_url_click` + `acym_url` | URL click tracking per campaign |
| date / ip / action / unsubscribe_reason | `acym_history` | Action log incl. IP address and unsubscribe reasons |

**Deletion (`onPrivacyRemoveData`):**

All rows referencing the subscriber are deleted before the subscriber record itself (foreign key order):

| Table | Data removed |
|---|---|
| `acym_user_has_list` | List subscriptions |
| `acym_user_has_field` | Custom field values (name, address, phone, etc.) |
| `acym_user_stat` | Per-campaign open/click/bounce/device stats |
| `acym_url_click` | URL click tracking |
| `acym_history` | Action log incl. IP address |
| `acym_queue` | Pending outbound emails |
| `acym_user` | Subscriber record (email, name, confirmation status) |

**Subscribers linked to the account:** the export of an account shows, and a removal request of an account also removes, the AcyMailing contacts whose `cms_id` is that account (verified against the request address, or found again through the retry marker), through the same path as above. With user synchronisation, the save of Joomla's plugin for user accounts has already changed their address to the placeholder, so the lookup by address would miss them. The removal listener gets the original address.

**Placeholder contacts of pseudonymised accounts:** with AcyMailing's user synchronisation on, Joomla's privacy plugin for user accounts saves the pseudonymised account (name `User ID n`, e-mail `UserIDnremoved@email.invalid`) and AcyMailing creates a contact with that placeholder address (`cms_id` = account ID). The removal request of the account deletes it right away (the removal handler of this plugin is registered with the lowest priority, so it runs after the save of Joomla's plugin for user accounts whatever the plugin ordering) and the cleanup task deletes any that are left (`Newsletter\AcymailingPlaceholders`). A contact is deleted only if all of these hold: its `cms_id` names an existing Joomla account whose e-mail is exactly the placeholder address of that ID, its own e-mail is exactly that address (compared after trimming and Unicode lower case, never by the database collation), it has no row in `acym_user_has_list` (checked again in the delete statement), and the account has no unfinished removal request (retry marker `plg_privacy_j2commerce_pending`; that request removes the contact itself on its retry, listener first). A removal request does not run this step while it keeps a subscriber. Its rows in `acym_user_has_field`, `acym_user_stat`, `acym_url_click`, `acym_history` and `acym_queue` go first. A placeholder with list rows is kept and counted in the task log. Without AcyMailing, without its `cms_id` column or without its list table nothing is deleted.

### MyProfile Newsletter tab

The bundled overrides do not include a Newsletter tab; this section only applies if your own template provides `default_newsletter.php`.

Such a Newsletter tab in J2Commerce MyProfile (`default_newsletter.php`) lets logged-in users manage their subscriptions directly — no redirect to a separate AcyMailing frontend page.

**To enable the Newsletter tab:**

1. Install AcyMailing (any version, any license tier) on the Joomla site.
2. Ensure the template override `templates/{template}/html/com_j2store/myprofile/default_newsletter.php` exists (provided by your site template).
3. Ensure `default.php` includes the Newsletter tab block (present in your site template override).
4. In AcyMailing, set the lists you want to expose to users: **AcyMailing → Lists → Edit → Visible: Yes**.

The tab is hidden automatically when AcyMailing is not installed — no configuration needed.

**What users can do in the Newsletter tab:**

- See all visible AcyMailing lists with their current subscription status
- Subscribe or unsubscribe per list via checkboxes
- Unsubscribe from all lists at once (with confirmation dialog)

**Tables accessed by `default_newsletter.php`:**

| Table | Purpose |
|---|---|
| `{prefix}acym_configuration` | Presence check only (to detect AcyMailing) |
| `{prefix}acym_user` | Read/create subscriber record |
| `{prefix}acym_user_has_list` | Read/write subscription status per list |
| `{prefix}acym_list` | Read visible list names and descriptions |

No AcyMailing PHP classes are loaded. All queries use Joomla's `DatabaseDriver` API.

### How `default.php` activates the privacy tab

`default.php` checks the plugin and the option **Show Privacy Section** at runtime through `PrivacyOptions` (`src/Frontend/PrivacyOptions.php`):

```php
$_privacyOptions = 'Advans\\Plugin\\Privacy\\J2Commerce\\Frontend\\PrivacyOptions';
$_privacyEnabled = class_exists($_privacyOptions) && $_privacyOptions::showPrivacyTab();

if ($_privacyEnabled) {
    $_privacyOptions::loadLanguage();
}
```

If the plugin is not installed or disabled, or the option is off, `$_privacyEnabled` is `false` and the tab is not rendered — no errors. `default_addresses.php` uses `PrivacyOptions::showDeleteAddress()` the same way. Its delete button calls `index.php?option=com_ajax&plugin=j2commercePrivacy&group=privacy&format=json&task=deleteAddress` with the form token of the session in the query. The plugin checks the token itself (query parameter, POST field or `X-CSRF-Token` header), not with `Session::checkToken()`: a request without the token, also one without a session cookie, gets a JSON error and never a redirect.

### Language file

Because this is a native Joomla privacy plugin and not a J2Commerce plugin, Joomla does not auto-import it in the frontend. Its language file is therefore not loaded automatically either. Without the `PrivacyOptions::loadLanguage()` call in `default.php`, all `PLG_PRIVACY_J2COMMERCE_*` keys (including the tab title `PLG_PRIVACY_J2COMMERCE_MYPROFILE_TAB_TITLE`) render as raw strings. This call is already included in the provided `default.php` — do not remove it. The consent system plugin also loads this language file for MyProfile pages.

Labels the shipped MyProfile overrides print come from the language file, so a wording change (for example the delete button `PLG_PRIVACY_J2COMMERCE_DELETE_ADDRESS_BTN`) reaches overrides that were deployed earlier without redeploying them.

The language file also carries keys that only a site template's own `myprofile/default_privacy.php` override prints (the list of the visitor's privacy requests with type and status, the stored-data, retention, payment-data and process notes). They are listed in `tests/language-keys-for-template-overrides.txt`; the language lint accepts them there and requires them in every language.

### Updating overrides after plugin updates

When the plugin is updated, the override files in `JPATH_PLUGINS/privacy/j2commerce/overrides/` are updated but the deployed copies in `templates/` are **not** touched. After a plugin update:

1. Compare your deployed override with the new source file.
2. Merge any changes relevant to your customisation.
3. The postflight message on update will remind you of this.

---

## Implementation Guide

### Estimated Implementation Time: 20-30 minutes

### Step 1: Configure Lifetime-License Flags (Optional)

This step is only required if your shop sells products with perpetual (lifetime) licenses. The plugin functions fully without it — lifetime license detection is simply skipped.

**One table is used, depending on the J2Commerce version:**

| Table | Purpose | How to populate |
|-------|---------|-----------------|
| `#__j2commerce_metafields` (J2Commerce 6.x) | Marks which products are lifetime licenses | Insert product metafields with `owner_resource = product`, `metakey = is_lifetime_license`, `metavalue = yes` |
| `#__j2store_product_customfields` (J2Commerce 4.x) | Marks which products are lifetime licenses | Optional custom field table used by this plugin |

For J2Commerce 6, insert the metafield row shown in the post-installation message for every perpetual-license product. For J2Commerce 4 / J2Store, create and populate `#__j2store_product_customfields` as shown in the post-installation message.

---

### Step 2: Product Classification

For each product requiring perpetual license handling:

1. Find the product ID in J2Commerce / J2Store.
2. Insert the appropriate lifetime-license flag for your J2Commerce version.
3. Verify the stored value is `yes` or `Yes`; the cleanup query compares case-insensitively.

Repeat this process for all products requiring perpetual license data retention.

---

### Step 3: Plugin Activation

1. Navigate to: `System → Manage → Plugins`
2. Locate: `Privacy - J2Commerce`
3. Change status from Disabled to Enabled

---

### Step 4: Configure Retention Parameters

Navigate to: `System → Manage → Plugins → Privacy - J2Commerce`

#### Data Handling Configuration

- **Include Joomla Core Data:** Enable to include Joomla user account data in privacy exports
- **Anonymize Orders:** Anonymize orders outside the retention period on a removal request. With No these orders stay unchanged. Orders are never deleted.
- **Delete Addresses:** Enable to remove stored address data upon data removal requests

#### Retention Settings

**Retention Period (Years):**
- Switzerland: `10`
- Germany: `10`
- Austria: `7`
- France: `10`
- Spain: `6`
- UK: `6`
- USA: `7`

**Fiscal Year End (MM-DD):** default `12-31`. The retention period starts at the **end of the fiscal year** in which the order was placed (OR Art. 958f; AO § 147 (4) likewise from the end of the calendar year), not on the order date. Example with 10 years and fiscal year end 31 December: an order of 15 March 2016 is kept until 31 December 2026 and anonymized from 1 January 2027. The fiscal year is determined in the website time zone (**Global Configuration → Server → Website Time Zone**); J2Commerce stores order times in UTC, so an order placed on 1 January 2017 at 00:30 in Zurich belongs to fiscal year 2017. `02-29` means the last day of February. Days that do not exist (for example `04-31`) are rejected when saving; the cleanup task logs an invalid stored value and uses `12-31`.

**Legal Basis:** (Example for Switzerland)
```
• Switzerland: OR Art. 958f (10 years)
```

See [Legal Basis Examples](#legal-basis-examples) for more countries.

**Support Email:**
```
privacy@example.com
```

⚠️ **Important:** The field is empty by default. If left empty, the sender address of the Global Configuration (Mail → From Email) is shown. Set a dedicated privacy contact before going live. This address is shown to users in all retention messages.

**Where to change:**
- `System → Manage → Plugins → Privacy - J2Commerce`
- Field: "Support Email"
- Example: `privacy@your-company.com`

Persist configuration changes.

---

### Step 5: Automated Cleanup Scheduling

Nothing to create: the installer creates the task **J2Commerce - Automatic data cleanup** when it is missing (see [Scheduled tasks](#scheduled-tasks)). Check under `System → Manage → Scheduled Tasks` that it is switched on, and adjust its parameters there if your retention rules change.

**Task parameters** (`plugins/task/j2commerceprivacy/forms/autocleanup.xml`). The task reads its own parameters, not the privacy plugin settings; a task the installer creates starts with the plugin's retention period and fiscal year end:

| Parameter | Default | Description |
|-----------|---------|-------------|
| `retention_years` | 10 | Retention period in years (required, integer 1–30), counted from the end of the fiscal year of the order. Registered users whose most recent order is outside the retention period are processed, and guest orders (`user_id = 0`) outside it are processed per order. |
| `fiscal_year_end` | 12-31 | Fiscal year end (MM-DD) from which the retention period is counted. |
| `anonymize_orders` | Yes | Anonymize the users' orders and order billing/shipping data; also removes IP address and user agent from the checkout consent records of these orders. |
| `delete_addresses` | Yes | Delete the users' saved addresses. |

---

### Implementation Verification

Validate the implementation using the following test procedure:

1. Create a test product with lifetime-license flag `is_lifetime_license = yes`
2. Generate a test order for the configured product, dated before the end of the retention period (for example 11 years ago)
3. Initiate a data removal request via `Users → Privacy → Requests → New Request`
4. Run data deletion via `Complete Request → Delete Data`
5. **Expected Result:** the request is carried out; the order is anonymized except its e-mail address, and the administrator message lists it as a lifetime-license order whose e-mail address is kept

A removal request is not refused by this plugin for retention reasons (see [Data Deletion](#data-deletion)); it is refused only when Joomla found the account of a different address (see [Which data a request covers](#which-data-a-request-covers)).

---

## Features Overview

### Core Capabilities

- **Regulatory Compliance Export:** XML-formatted data exports compliant with GDPR Article 15 (Right of Access)
- **Automated Data Lifecycle Management:** Scheduled anonymization upon retention period expiration
- **Perpetual License Handling:** Selective data retention for software license reactivation requirements
- **Flexible Retention Frameworks:** Configurable retention periods (1-30 years) supporting multiple jurisdictions
- **Multi-Jurisdictional Support:** Configurable legal basis documentation for international operations
- **Automated Compliance Processing:** Scheduled task execution for expired data handling
- **Internationalization:** Multi-language interface support (Swiss High German de-DE, English en-GB, French fr-FR)
- **Platform Integration:** Optional Joomla core user data inclusion in privacy exports

### Limitations

- **Recurring Subscriptions:** Automated subscription lifecycle management not included in current version
- **Payment Gateway Integration:** Real-time subscription status verification requires custom implementation
- **Subscription State Management:** Active subscription handling requires manual administrative processes

### Data Handling

**What gets exported:**
- J2Store orders and order items
- Billing and shipping addresses
- Joomla user account (optional)
- User profile data (optional)
- Activity logs (optional)

**Payment Data Notice:**
Payment data (credit card details, bank information) is stored by payment service providers (Stripe, PayPal, etc.), not by this system. For payment data inquiries, users must contact the respective payment provider directly.

**What gets anonymized (only for orders OUTSIDE retention period):**
- Email address → `anonymized@deleted.invalid`
- Billing first/last name → `Anonymized` / `User`
- Shipping first/last name → (cleared)
- Phone → (cleared)
- Addresses → (cleared)
- Customer note → (cleared)
- IP address → (cleared)

**What stays intact (for orders WITHIN retention period):**
- Complete order data including addresses
- Required by Swiss law: OR Art. 958f, MWSTG Art. 70 (10 years from the end of the fiscal year of the order)

**What stays (anonymized orders):**
- Order numbers
- Order dates
- Order amounts
- Product information

**Exception for Lifetime Licenses** (provisional rule, pending confirmation by the maintainer):
- Applies per order: only orders that contain a lifetime-license product keep their order e-mail address (for license reactivation)
- All other data of these orders is anonymized, all other orders of the customer are handled normally
- Same rule for removal requests and the cleanup task, for registered users and guests; a removal request is not refused because of a lifetime license

---

## How It Works

### User Workflow

```
1. User requests data deletion
   ↓
2. Request carried out (not refused by this plugin, except for an account of a different address):
          • account pseudonymised (Joomla core privacy user plugin)
          • saved addresses, carts of the account, AcyMailing data deleted
          • orders outside the retention period anonymized
            (lifetime-license orders keep their order e-mail)
          • orders within the retention period kept intact;
            administrator message + e-mail to the customer list
            them with their retention end
   ↓
4. After the retention period of the kept orders ends
   ↓
5. Scheduled task automatically anonymizes them
   ↓
6. Exception: lifetime-license orders keep their order e-mail for reactivation
   (provisional rule, pending confirmation)
```

### Retention Logic

**For ALL orders:**
- Retention period: Configurable (default 10 years), counted from the end of the fiscal year of the order (**Fiscal Year End**, default 31 December)
- Applies to: ALL orders, not just licenses, of registered users and guests
- Legal basis: Accounting requirements (e.g., Swiss OR Art. 958f)

**For Lifetime Licenses:**
- After accounting retention expires (10 years)
- Partial anonymization: Keep email, delete everything else
- Reason: License activation requires email
- Legal basis: GDPR Art. 6 Abs. 1 lit. b (Contract fulfillment)

### Automatic Cleanup

**Scheduled Task runs daily:**
1. Finds registered users whose orders are all outside the retention period
2. Anonymizes their orders; orders with a lifetime-license product keep their order e-mail address (per order)
3. Deletes their saved addresses
4. Logs the effective fiscal year end and time zone (an invalid stored value is logged and replaced by `12-31`)
5. Finds guest orders (`user_id = 0`) outside the retention period that still contain personal data and anonymizes them per order (orders with a lifetime license keep the e-mail address)
6. Removes IP address and user agent from the checkout consent records of all anonymized J2Commerce 6 orders (consents are recorded only for them and name only the order number); an order number that also belongs to another order keeps its order info and consent evidence (logged)
7. Removes IP address and user agent from checkout newsletter consents outside the retention period or whose order no longer exists with personal data in any J2Commerce data set
8. Deletes AcyMailing placeholder contacts of pseudonymised accounts (see [AcyMailing Integration](#privacy-suite-what-is-exported-and-deleted)); real contacts and placeholders with list rows are kept
9. Logs all actions; the task ends with an error status when guest orders, consent records, placeholder contacts or all users failed

---

## Lifetime License Detection

### How It Works

**Detection Method:** Version-specific product metadata

The plugin and bundled task check `is_lifetime_license` for each product:

```sql
-- J2Commerce 4.x
SELECT field_value 
FROM #__j2store_product_customfields 
WHERE product_id = ? 
AND field_name = 'is_lifetime_license'

-- J2Commerce 6.x
SELECT metavalue
FROM #__j2commerce_metafields
WHERE owner_resource = 'product'
AND owner_id = ?
AND metakey = 'is_lifetime_license'
```

**Result:**
- `metavalue` / `field_value` = `yes` → Lifetime License
- missing or any other value → Regular Product

### Technical Implementation Rationale

**Previous Implementation (Deprecated):** Heuristic keyword detection in product metadata
- Unreliable due to typographical variations
- Lacked explicit configuration control
- Language-dependent pattern matching
- Prone to false positive classifications

**Current Implementation:** Structured product metadata
- Explicit boolean classification per product
- Eliminates ambiguity in product type determination
- Language-agnostic implementation
- Provides clear administrative visibility

### Product Type Support Matrix

**Supported:**
- One-time purchase transactions with standard retention
- Perpetual software licenses with extended retention

**Not Supported:**
- Recurring subscription products with active lifecycle management
- Real-time subscription status verification

**Note:** Organizations requiring subscription handling should implement manual review processes or contact Advans IT Solutions for custom development.

### Configuration

Insert the flag via SQL as shown in [Implementation Guide](#implementation-guide) → Step 1 / the post-installation message (J2Commerce 6: `#__j2commerce_metafields`; J2Commerce 4: `#__j2store_product_customfields`). There is no product-edit UI for this flag.

---

## Usage Guide

### Data Export

The export request flow is handled by Joomla's core Privacy component. See the [Joomla Privacy Suite Guide](https://docs.joomla.org/Privacy_Suite_Guide) for how users submit export requests and how administrators process them.

This plugin extends the export with J2Commerce-specific data: orders, order items, addresses, checkout consents of guest orders, optional Joomla user/profile/action logs, and AcyMailing data. Guest orders placed with the request or account address are included, also when no account exists (see [Guest Customers](#guest-customers-and-earlier-guest-orders)).

---

### Data Deletion

#### Scenario 1: User without orders

**Result:** • Immediate deletion

```
User requests deletion
  ↓
No orders found
  ↓
Data immediately anonymized
```

---

#### Scenario 2: User with recent orders

**Result:** • Request carried out, orders within the retention period kept

```
User requests deletion
  ↓
Orders found (e.g., order of 15.03.2020)
  ↓
Retention: 10 years from the end of 2020 → kept until 31.12.2030
  ↓
Account pseudonymised, addresses/carts/newsletter data deleted,
expired orders anonymized; the recent order stays intact
  ↓
Administrator message and e-mail to the customer (request address)
```

**Customer e-mail (excerpt):**
```
Your data deletion request has been carried out. [...]

Orders kept for accounting until the end of the retention period
(10 years from the end of the fiscal year of the order), then anonymized:

1. Order 123
   Date: 15.03.2020
   Retained until: 31.12.2030
```

The cleanup task anonymizes the order after 31.12.2030 (the user_id of the pseudonymised account stays on the order).

---

#### Scenario 3: User with old orders (retention expired)

**Result:** • Automatic anonymization of orders outside the retention period

```
Scheduled task runs daily (02:15 UTC)
  ↓
Finds users and guest orders outside the retention period
  ↓
Checks for lifetime licenses
  ↓
No lifetime licenses → Full anonymization
Has lifetime licenses → Partial anonymization (keep order e-mail only)
```

---

#### Scenario 4: User with Lifetime License

**Result:** Request carried out, the lifetime-license order keeps its order e-mail address (provisional rule, pending confirmation by the maintainer)

```
Removal request or cleanup task
  ↓
Lifetime-license order within the retention period → kept intact, listed
Lifetime-license order outside the retention period → anonymized:
  • Order e-mail address preserved (license reactivation)
  • Name anonymized
  • Address and phone cleared
  ↓
Other orders of the customer: handled normally
```

The administrator message and the customer e-mail list the lifetime-license orders and state that their order e-mail address is kept.

---

## Administrator Guide

### Where to See Retention Messages

**Location 1: Flash Message (Immediate)**
- Appears at top of screen after clicking "Delete Data", after the customer e-mail was attempted
- Lists the orders kept until the end of their retention period and the lifetime-license orders that keep their e-mail address
- Green: the list was sent to the request address. Warning: the request address is not a valid e-mail address, or sending failed (see the log); inform the customer yourself
- Customer and administrator e-mails use the recipient's supported account language, otherwise
  the default **site** language (including guests without an account), never an order or request
  language. The customer's preference is captured before other privacy plugins pseudonymise the
  account. Unsupported preferences use the site default; an unsupported site language uses en-GB.
  Notification language-loading failures are logged without interrupting cleanup or reporting a
  completed address deletion as failed. Disabled administrator notifications do not load mail
  translations; failed customer notifications keep the existing warning/manual-follow-up path.
  All subjects, eight customer-body variants, three administrator actions and order-detail labels
  ship in **de-DE, en-GB and fr-FR**, even on a German-only site. These are plain-text mails, not
  separate HTML templates. The bundled system plugin only changes confirmation URLs in Joomla's
  `com_privacy` templates; their content and language selection remain owned by Joomla.

**Location 2: Action Log (Permanent)**
- Visible in request detail view
- `Users → Privacy → Requests → [Click Request]`
- Under "Action Log" section

**Location 3: Request Status**
- This plugin does not block a removal request, except when Joomla found the account of a different address (the reason names both addresses)
- Changes to "Complete" when deletion succeeds

---

### Managing Requests

Request management (viewing, confirming, completing export and deletion requests) is handled by Joomla's core Privacy component. See the [Joomla Privacy Suite Guide](https://docs.joomla.org/Privacy_Suite_Guide) for the full workflow.

This plugin applies the retention logic in the deletion step: data that is not subject to a retention obligation is removed, orders within the retention period are kept and reported. It does not refuse the request, except when Joomla found the account of a different address. AcyMailing data is looked up with the e-mail address of the request and the account address (every matching subscriber is exported and deleted) (captured before Joomla's privacy user plugin pseudonymises the account). Requests of customers without account are created by the administrator and confirmed by the customer on the confirmation page of this plugin, see [Process for a guest customer](#process-for-a-guest-customer).

---

### Monitoring Automatic Cleanup

**View scheduled task:**
```
System → Manage → Scheduled Tasks → J2Commerce - Automatic data cleanup
```

**View logs:**
```
System → Manage → Scheduled Tasks → [Task] → View Logs
```

**Example log:**
```
[2025-01-15 02:00:15] Starting automatic data cleanup...
[2025-01-15 02:00:15] Retention period: 10 years from the end of the fiscal year (12-31)
[2025-01-15 02:00:15] Orders created on or before 2014-12-31 23:59:59 are outside the retention period
[2025-01-15 02:00:15] Anonymized 3 guest order(s), 0 of them with lifetime license (e-mail kept)
[2025-01-15 02:00:16] Found 10 users with expired retention
[2025-01-15 02:00:16] Fully anonymized: 8 users
[2025-01-15 02:00:16] Partially anonymized: 2 users (lifetime licenses)
[2025-01-15 02:00:17] Cleanup complete: 0 errors
```

---

## Workflow Examples

### Example 1: Regular Product, Recent Order

**Situation:**
- User purchased regular product 3 years ago
- Retention: 10 years
- Remaining: 7 years

**User Action:** Requests deletion

**System Response:**
```
• Request carried out
Message: "Order ... Retained until: 31.12.2033" (administrator and customer e-mail)
Status: Complete
```

**What happens:**
- Account, addresses, carts and newsletter data are removed or pseudonymised now
- The order stays intact until the end of its retention period (end of the order's fiscal year + 10 years)
- Automatic cleanup anonymizes it afterwards
- User doesn't need to do anything

---

### Example 2: Lifetime License, Old Order

**Situation:**
- User purchased lifetime license 11 years ago
- Retention: 10 years (expired)
- License: Lifetime

**User Action:** Requests deletion

**System Response** (provisional rule, pending confirmation):
```
• Request carried out
Message: lifetime-license order listed, "order e-mail address is kept"
Status: Complete
```

**What happens:**
- Name, address, phone of the order → anonymized now
- Order e-mail address → preserved
- User can still reactivate the license

---

### Example 3: No Orders

**Situation:**
- User registered but never ordered
- No orders in database

**User Action:** Requests deletion

**System Response:**
```
• Deletion successful
Status: Complete
```

**What happens:**
- Immediate deletion
- All data anonymized
- No retention applies

---

## Legal Compliance

### Swiss Data Retention Requirements

This plugin complies with Swiss legal requirements:

| Law | Requirement |
|-----|-------------|
| **OR Art. 958f** | Business documents must be retained for 10 years |
| **MWSTG Art. 70** | VAT-relevant documents must be retained for 10 years |
| **DSG Art. 32 para. 2 lit. c** | Right to have personal data deleted or destroyed; statutory retention obligations (OR, MWSTG) still apply |

**Implementation:**
- Retention period: 10 years from the **end of the fiscal year** of the order (OR Art. 958f)
- Orders within the retention period: **Kept intact** (not anonymized); a removal request is still carried out for all other data
- Orders outside retention period: **Anonymized** on deletion request and by the cleanup task (registered users and guest orders)
- Address book entries: **Deleted** immediately on request
- Cart data: **Deleted** immediately on request (carts of the account; guest carts carry no e-mail address and are not touched) — cart items are deleted via a subquery on `#__j2store_carts` / `#__j2commerce_carts` (neither `#__j2store_cartitems` nor `#__j2commerce_cartitems` has a `user_id` column)

### Payment Provider Data

Payment data is processed by third-party payment providers:
- **Stripe** - https://stripe.com/privacy
- **PayPal** - https://www.paypal.com/privacy
- **Other providers** - Contact directly

This plugin does not store or have access to complete payment details. Users must contact payment providers directly for payment data inquiries.

---

## Configuration

### Help

The plugin's edit screen (**System → Manage → Plugins → Privacy - J2Commerce**) has a **Help** tab, the first tab after Joomla's own **Plugin** tab, which points to it with a note. In de-DE, en-GB and fr-FR it explains what the plugin does, the requirements and the setup step by step, installation and update, the template overrides, every setting with its default, the e-mails, permissions and the data the plugin stores itself, how the retention period is calculated, what a removal request deletes, anonymises and keeps, lifetime licenses, guest requests, disabling and uninstalling, and typical problems. The bundled system and task plugins have a **Help** tab of their own.

### Permissions, e-mails and stored data

**Permissions.** The plugin (and its two bundled plugins) ships no `access.xml` and no permissions of its own. Only accounts that may edit plugins can change its settings (**System → Manage → Plugins**). Who may see and carry out requests under **Users → Privacy → Requests** is decided by Joomla's Privacy component: grant the permission to another account's group in the options of that component (tab **Permissions**). Logged-in customers see their own **Privacy** tab and delete only their own saved addresses; people without a user account confirm a request on the public confirmation page with their e-mail address and the code, and the failed attempts are limited. Scheduled tasks follow Joomla's Scheduler permissions.

**E-mails.** The plugin itself sends two kinds of e-mails: the notice to the person of a removal request about kept orders and orders that keep their e-mail address because of a lifetime licence (to the e-mail address of the request), and, with **Admin Notifications** on, the notification to **Admin Email** (otherwise the sender address of the Global Configuration). The confirmation code of a request is sent by Joomla; with **Guest Request Confirmation** on, the system plugin replaces the links in it. If sending fails or the address is invalid, the message after the removal shows a warning and the person has to be informed manually. Working mail delivery in the Global Configuration is required.

**Data the plugin stores itself.** The table `#__privacy_j2commerce_attempts` holds the failed attempts on the confirmation page per e-mail address and per IP address as HMAC checksums (never the address), the number of attempts and the start of the 15-minute window; rows of ended windows are removed with every counted attempt and by the cleanup task, and the table is dropped on uninstall. Checkout consents live in Joomla's privacy consents and log entries (with **Activity Logging** on) in Joomla's action log; the plugin never deletes either and sets no retention period for them, so include them in your retention policy. Shop data is not copied, only anonymised or deleted as described under [Data Handling](#data-handling). No data is sent to external services; only Joomla's update check contacts GitHub, which learns the server's public IP address.
### Plugin Settings

**Access:** `System → Manage → Plugins → Privacy - J2Commerce`

#### Privacy Settings

| Setting | Default | Description |
|---------|---------|-------------|
| Include Joomla Core Data | Yes | Include user account, profile, and activity logs in privacy exports |
| Anonymize Orders | Yes | Anonymize orders outside the retention period on a removal request. With No these orders stay unchanged. Orders are never deleted. |
| Delete Addresses | Yes | Delete saved addresses on removal requests |

#### Data Retention

| Setting | Default | Description |
|---------|---------|-------------|
| Retention Period (Years) | 10 | Legal retention period. Switzerland: 10 (OR Art. 958f), Germany: 10 (AO §147), Austria: 7, UK/Spain: 6 |
| Fiscal year end (`fiscal_year_end`) | `12-31` | Month-day used for the accounting-year cutoff in the site time zone; configure the cleanup task's own value separately |
| Legal Basis | (pre-filled with CH/DE/EU examples) | Internal documentation only. Not shown to users or used in any message. |
| Support Email | (empty) | Contact address shown to users for privacy inquiries. If left empty, the sender address of the Global Configuration (Mail → From Email) is shown. Set a dedicated privacy contact before going live. |

#### Checkout Consent

| Setting | Default | Description |
|---------|---------|-------------|
| Show Consent Checkbox | Yes | Display privacy consent checkbox in checkout step 4 |
| Consent Required | Yes | Make consent mandatory: the checkout cannot continue until the checkbox is ticked (J2Commerce 4: check in the browser, J2Commerce 6: server-side check by the system plugin, see [Checkout Consent Checkbox](#checkout-consent-checkbox)) |
| Privacy Policy Article | (none) | Joomla article containing your privacy policy — linked in the consent text |
| Consent Text | (default) | Checkbox label text. Use `{privacy_policy}` as placeholder for the policy link |

#### Frontend Self-Service

| Setting | Default | Description |
|---------|---------|-------------|
| Show Privacy Section | Yes | Render the Privacy tab in the J2Commerce MyProfile page (`myprofile/default.php` override) |
| Show Delete Address Buttons | Yes | Show per-address delete buttons in the Addresses tab (`myprofile/default_addresses.php` override) |
| Show Delete All Data | Yes | Show the data deletion request button in the Privacy tab |
| Show Export Data | Yes | Show the data export request button in the Privacy tab |
| Guest Request Confirmation | Yes | Customers without account confirm a request created by an administrator on the confirmation page of this plugin; the links of the request mail lead there (see [Process for a guest customer](#process-for-a-guest-customer)). Guest orders are matched by the request address also with this option off |

These options are evaluated by the deployed MyProfile overrides; see [Profile Privacy Tab](#profile-privacy-tab).

#### Notifications & Logging

| Setting | Default | Description |
|---------|---------|-------------|
| Admin Notifications | No | Send an e-mail to the administration when someone deletes a saved address or a data removal is carried out. No notification is sent for data exports. |
| Admin Email | (empty) | Recipient for admin notifications. Leave empty to use Global Configuration → Mail → From Email |
| Activity Logging | No | Write all privacy actions to Joomla's action log (`#__action_logs`) for audit purposes |

---

### Scheduled Task Settings

The routine is `plg_task_j2commerceprivacy.autocleanup`. Its parameters are **task-local**: retention years `10` (form range 1–30), fiscal year end `12-31`, anonymize orders `Yes`, delete addresses `Yes`. A task the installer creates takes over the retention years and fiscal year end stored in the privacy plugin; changing the privacy plugin's options later does not change an existing task's settings, so change both.

The installer-created task runs every day at 02:15 UTC. Joomla also needs a working Scheduler trigger: the lazy scheduler depends on site traffic; system cron calling `php cli/joomla.php scheduler:run` or Joomla's configured web cron is suitable for regular unattended execution. The system check reports when no trigger can start the task. There is no dry-run mode; use synthetic data on an isolated test installation to try the retention rules.

**Access:** `System → Manage → Scheduled Tasks → J2Commerce - Automatic data cleanup`

**What it does:**
- Finds users with expired retention
- Anonymizes data automatically
- Logs all actions
- Handles lifetime licenses correctly

---

## Legal Basis Examples

### Switzerland

```
• Switzerland: OR Art. 958f (10 years)
```

**Retention Years:** 10

---

### Germany

```
• Germany: AO §147 (10 years)
• Germany: HGB §257 (10 years)
```

**Retention Years:** 10

---

### Austria

```
• Austria: BAO §132 (7 years)
• Austria: UGB §212 (7 years)
```

**Retention Years:** 7

---

### France

```
• France: Code de commerce L123-22 (10 ans)
```

**Retention Years:** 10

---

### Spain

```
• España: Código de Comercio Art. 30 (6 años)
```

**Retention Years:** 6

---

### United Kingdom

```
• UK: Companies Act 2006 (6 years)
• UK: HMRC requirements (6 years)
```

**Retention Years:** 6

---

### USA

```
• USA: IRS regulations (7 years)
```

**Retention Years:** 7

---

### Multi-Country (EU)

```
• EU: GDPR Art. 6 Abs. 1 lit. c
• Germany: AO §147 (10 years)
• France: Code de commerce L123-22 (10 ans)
• Austria: BAO §132 (7 years)
```

**Retention Years:** 10 (use longest period)

---

### DACH Region

```
• Switzerland: OR Art. 958f (10 years)
• Germany: AO §147 (10 years)
• Austria: BAO §132 (7 years)
```

**Retention Years:** 10

---

## Multi-Language Support

All extensions and bundled plugins in this repository support exactly **de-DE, en-GB and fr-FR**,
with complete key and placeholder parity. **de-DE uses Swiss High German** (`ss`, never `ß`,
Swiss terminology and `z.B.`). No `de-CH` folders or build-generated copies are shipped.
The shared language lint and package checks enforce this rule, including for future extensions.

### Supported Languages

- • **German** - `de-DE`
- • **English (UK)** - `en-GB`
- • **French** - `fr-FR`

### Adding New Languages

The supported language set is repository-wide. A new locale requires a maintainer decision
and updates to every extension and bundled plugin, the shared lint, manifests and package checks.
See [the language conventions](../../.claude/skills/joomla-extensions/references/conventions.md#language-files).

---

## Lifetime License Metadata

### Why Explicit Metadata?

**The plugin uses explicit product metadata to detect Lifetime Licenses.**

**Advantages:**
- • No J2Store code modifications needed
- • Explicit configuration per product
- • No typos or false positives
- • Clear Yes/No choice
- • Visible in product overview

### Setup

**See [Implementation Guide](#implementation-guide) → Step 1**

### Technical Details

**Database Table:** `#__j2commerce_metafields` (J2Commerce 6.x) / `#__j2store_product_customfields` (J2Commerce 4.x)

**Example Data (J2Commerce 6.x):**
```sql
INSERT INTO `#__j2commerce_metafields`
  (`owner_id`, `owner_resource`, `metakey`, `metavalue`)
VALUES
  (123, 'product', 'is_lifetime_license', 'yes');
```

**Structure (J2Commerce 4.x):**
```sql
CREATE TABLE `#__j2store_product_customfields` (
  `j2store_customfield_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `field_name` varchar(255) NOT NULL,
  `field_value` text,
  PRIMARY KEY (`j2store_customfield_id`)
);
```

**Example Data (J2Commerce 4.x):**
```sql
INSERT INTO `#__j2store_product_customfields` VALUES
(1, 123, 'is_lifetime_license', 'Yes'),
(2, 456, 'is_lifetime_license', 'No');
```

**Query (J2Commerce 4.x):**
```sql
SELECT field_value
FROM #__j2store_product_customfields
WHERE product_id = 123
AND field_name = 'is_lifetime_license';
-- Result: 'Yes'
```

**Query (J2Commerce 6.x):**
```sql
SELECT metavalue
FROM #__j2commerce_metafields
WHERE owner_resource = 'product'
AND owner_id = 123
AND metakey = 'is_lifetime_license';
-- Result: 'yes'
```

---

## Development

### Building

```bash
# the release asset: the package with all three plugins
cd ../pkg_privacy_j2commerce
./build.sh
```

Creates: `pkg_privacy_j2commerce_<version>.zip` (the release asset, tag prefix `privacy-v` unchanged). The package build runs this directory's `./build.sh` (which creates `plg_privacy_j2commerce_<version>.zip` with the bundled plugins below `plugins/`) and splits it into the three child archives. The plugin ZIP on its own is no longer installable: the plugin refuses an installation that does not come from the package. Package, plugin and both bundled plugins always carry the same version.

## Automated Testing

This plugin has automated tests that run via GitHub Actions (`j2commerce-privacy.yml`) when this directory, shared files consumed by the workflow or the workflow itself change. Besides the Joomla 5 and Joomla 6 suites, CI runs a PHP syntax check, the language file lint (plugin and package), the migration from the previous standalone release to the package and further updates through the backend, and a production-like lane (newest Joomla 6.x, PHP 8.4, MariaDB 10.6, latest J2Commerce 6). CI always tests the newest Joomla 5.4.x and 6.x releases (no pinned patch version) and prints them in each job log (`Tested versions: …`); a red run can therefore be caused by a new Joomla release. Details: [testing.md](../../.claude/skills/joomla-extensions/references/testing.md).

### Test Suites

Order as in `tests/test.env`:

1. **Installation** — the test environment installs the package through the Joomla web installer; package and plugin registration in DB (each plugin assigned to the package), file deployment, template overrides, the package as the only update channel (no update site on a plugin); installer effects are checked against the plugin states recorded before the test setup enables all plugins (consent and task plugin enabled, privacy plugin left disabled)
2. **Configuration** — plugin params, language files, XML manifest
3. **Privacy Plugin Base** — method existence and class structure
4. **Data Integration** — test data setup and CRUD operations
5. **Data Isolation** — addresses equal only under the database collation (`muller`/`müller`, `strasse`/sharp s, `resume`/`résumé`) never reach each other in export, retention, removal, consents or the confirmation page, while other letter case still matches; an account of such a different address is refused for removal and left out of the export; the removal action log names the request ID and the counts through its language key; cart and address deletion affect only the target user; `checkRetentionPeriod()` result structure (a recent order does not block the request and is listed with a retention end on 31.12.); guest requests through the com_privacy events with `user = null`: export of the guest orders, guest address and checkout consents by the request address (case-insensitive), retention list, removal (expired guest order anonymized incl. consent evidence, recent one kept, guest address and legacy consent record of the address removed (not a record of a longer or HTML-escaped address containing it), guest carts untouched), an account with an earlier guest order (export and removal), an order number shared with another account's order (only the guest's order row anonymized, the other order and the shared order info untouched), on J2Store no consent lookup by order number, and orders of another guest with the same name or of another account with the same address untouched; the confirmation of a request without login (valid code confirms once and notifies, wrong, used, foreign, placeholder and not pending refused, expired code invalidates the request, attempt limit); the confirmation page over HTTP through the real `com_ajax` endpoint in a guest session (GET form with prefilled code, POST without form token refused, wrong code refused, valid code confirmed, attempt limit, option off, JSON task answer inside `data`); legacy guest consent records of the address exported, those of other addresses not; every consent kind for export and removal, guest and account, inside and after the retention period of the order: registration consents of the account, old header-form and form newsletter records (guest records only by the complete address in the subscriber field, never by a longer address, an address in the displayed text or a record of another account), checkout newsletter consents (invalid at once, IP address kept while the order is within the retention period, removed with the order, J2Store: unchanged), records of other extensions untouched, a kept newsletter subscriber leaves the consents unchanged until the removal is carried out again, the cleanup step for checkout newsletter consents; the administrator request mail links `{TOKENURL}` (with the code) and `{FORMURL}` to the confirmation page, rendered through Joomla's `MailTemplate`, not for other mails, not with the option off or the privacy plugin disabled. The com_ajax endpoint answers every task without a session cookie (GET and POST, also on a multilingual site) without a 303 redirect and without `&amp;` in a `Location`, the plugins never call `Session::checkToken()` and their classes route with `xhtml=false` (static checks), and a logged-in customer still deletes an own address with the form token in the query, the POST body or the `X-CSRF-Token` header.
6. **Data Export** — `onPrivacyExportRequest` output validation
7. **Data Anonymization** — migrated site (`#__j2store_*` tables present): active shop per enabled component (enabled component without tables skipped, disabled component not counted), both data sets are processed and the J2Store copy is anonymized too; `onPrivacyRemoveData` retention logic; IP address and user agent removed from the consent record of the anonymized J2Commerce 6 order (a J2Store order number leaves consent records alone), consent records of a recent order and of another user unchanged; an order of 1 January ten years ago is kept (retention from the end of the fiscal year); an expired lifetime-license order keeps only its e-mail and does not block the request; administrator message after the customer e-mail (sent, invalid address, failed), customer text in German; `RetentionPeriod` dates incl. site time zone (New Year CET, summer time), 02-29 and invalid values, form rule, cutoff consistency in four time zones
8. **GDPR Compliance** — all DSGVO-relevant methods and hooks
9. **Template Overrides** — override source files and deployment verification (no J2Commerce 6 checkout override)
10. **Consent UI Render** — renders the checkout (J2Store override, or on J2Commerce 6 the `AfterDisplayShippingPayment` output) and the MyProfile override for the active stack (`com_j2store` / `com_j2commerce`) and asserts the real consent checkbox (`id`/`name="j2commerce_privacy_consent"`) and Privacy tab markup (`j2commerce-privacy-tab`, shield icon, translated tab title) actually appear in the produced HTML; the frontend options (Show Privacy Section hides the tab, all options off while the plugin is disabled, address delete button depends on its option). Limitation: to render in CLI the test injects the application and the plugin cache via reflection; it does not prove that Joomla loads the plugin or that a real checkout request reaches these layouts. On the J2Store 4 lane it also asserts that the checkout step posts itself (hidden `task`/`option`/`view` inputs, the `button-payment-method` button of `type="button"`, a 32-character form token) and that the consent click guard and the fail-closed disabled Continue button are present; the guard's runtime blocking is executed separately by the Node DOM test `tests/js/consent-validator.test.js` (CI job “Consent Validator (JS)”). Not covered here: a live J2Store 4.1.8 checkout (server-side token acceptance)
11. **Consent Logging** — writes checkout consents to `#__privacy_consents` (logged-in and guest order), no duplicates, no e-mail copied; status lookup by `user_id` (checkout and registration subjects only) and for guests strictly by one order (token + e-mail); the consent system plugin's server-side checks for the shipping & payment step (incl. `controller=checkout` variant), confirmation and payment submission, enforced only from the plugin options, with the consent bound to the cart; checkbox rendering through `AfterDisplayShippingPayment`; real HTTP requests against the test site (real session and J2Commerce cart) for rendering, ticking, a skipped shipping & payment step, `template`/`templateStyle`/`Itemid` request parameters, a cart change and a checkout without any template override (accepted steps must return J2Commerce JSON without error), and the privacy policy link with SEF URLs off and on (escaped once); consent captured on `checkout.confirmPayment` (form token for POST, gateway return GET, not without cart) and recorded only for accepted orders of the consent's cart, once per order (parallel rows removed); records of an earlier template override anonymized to legacy text in the default site language and invalidated (`state = -1`), never shown; consent evidence removed for records outside the retention period and for deleted or anonymized orders (the evidence-removed body written in the default site language, not the acting person's language); Privacy tab links (`com_privacy` form vs. `mailto:`, one button per enabled request option); update path through the Joomla CLI (a disabled system plugin stays disabled, `default_privacy.php` is only added next to an existing MyProfile override of an installed component, an unchanged checkout override of 1.5.5 pauses the update without being renamed, a changed one is kept with a warning, custom checkout overrides without the event are reported); the J2Store 4 submission contract part by part, every shape derived from the shipped override by one targeted change (missing token, missing `task`, `option` or `view` field, a submit button, another button id, a different wrapper, an element between button and fields, fields before the button), each of which has to be refused while the shipped file is accepted
12. **AutoCleanup Task** — scheduled task registration; executes the cleanup routine through `php cli/joomla.php scheduler:run --id=<id>`, including the removal of IP address and user agent from the consent record of the anonymized order, an expired guest order (anonymized, consent evidence removed) and a guest order of 1 January ten years ago (kept); a lifetime-license order keeps its e-mail while the same user's other expired order loses it (J2Commerce 6); the copy of the expired order in the `#__j2store_*` tables of a migrated site is anonymized too; the consent of a deleted order loses IP address and user agent; an invalid fiscal year end is logged and a failing guest order ends the run with an error status
13. **AcyMailing Integration** — detects AcyMailing via a minimal AcyMailing table structure created by the test environment (no AcyMailing installation), checks the export queries against a test subscriber, and triggers the plugin's own AcyMailing removal path against that structure to confirm that the subscriber and all related rows are deleted, also when Joomla's privacy user plugin pseudonymised the account first (lookup through the request e-mail); placeholder contacts of pseudonymised accounts deleted by the removal request and the cleanup step, while placeholders with list rows, placeholder-like addresses of accounts that are not pseudonymised, the placeholder address of another account ID, longer addresses and real contacts are kept; also checks that detection does not fail when AcyMailing is absent
14. **Installer Messages** — shared suite: removes and reinstalls the package through the Joomla CLI in en-GB, de-DE and fr-FR, then updates once; fails on untranslated language keys, `[ERROR]`/`[WARNING]`/`[CAUTION]` output, PHP warnings or a non-zero exit code
15. **Uninstall** — the privacy plugin alone cannot be removed (the package blocks it); uninstalling the package removes the package and all three plugins from database and filesystem and deletes the cleanup tasks

Besides the two Joomla lanes (both on MySQL), the job **Attempt Limiter** runs `tests/scripts/limiter-db.php` outside Joomla against PostgreSQL and MySQL with `joomla/database` 3 (Joomla 5) and 4 (Joomla 6): the install, update and uninstall SQL of `#__privacy_j2commerce_attempts` and the attempt limiter of the confirmation page (limits per address and per IP address, windows, given-back successes, a release after a window rollover, purge) including genuinely parallel requests from separate processes.

### Running Tests Locally

Prerequisites: the package `pkg_privacy_j2commerce` as `tests/extension.zip`; for Joomla 6 also `tests/j2commerce6.zip`, built from the newest aligned J2Commerce 6 commit the CI resolves (listed in the summary of the job `Resolve Shop Releases`). Full commands: [Local Prerequisites](../../.claude/skills/joomla-extensions/references/testing.md#local-prerequisites).

```bash
# in j2commerce/pkg_privacy_j2commerce
./build.sh
mkdir -p ../plg_privacy_j2commerce/tests
cp pkg_privacy_j2commerce_*.zip ../plg_privacy_j2commerce/tests/extension.zip

# in j2commerce/plg_privacy_j2commerce

cd tests
docker compose up -d
timeout 600 bash -c 'until docker exec plg_privacy_j2commerce_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
./run-tests.sh all
docker compose down -v

# Joomla 6 (requires tests/j2commerce6.zip)
docker compose -f docker-compose.joomla6.yml up -d
timeout 600 bash -c 'until docker exec plg_privacy_j2commerce_j6_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
J2COMMERCE_STACK=j6 CONTAINER_NAME=plg_privacy_j2commerce_j6_test ./run-tests.sh all
docker compose -f docker-compose.joomla6.yml down -v
```

CI sets `TEST_STRICT_SKIP=1` (a test that would SKIP fails); prefix the command with it to reproduce CI.

## Troubleshooting

### Common Issues

**Issue: Lifetime products not detected**
- Check: Field name is exactly `is_lifetime_license`
- Check: Field value is `yes` (case-insensitive; `1` is not accepted)
- Check: The row references the correct product ID

**Issue: Scheduled task not running**
- Check: the **System check** tab of this plugin (task switched on, last run, Scheduler trigger)
- Check: Joomla Cron configured
- Test: Run task manually
- Check: Task logs for errors

**Issue: Subscription-based products**
- **Status:** Recurring subscription lifecycle management not included in current version
- **Recommended Approach:** Apply standard accounting retention periods to subscription orders
- **Enterprise Requirements:** Contact Advans IT Solutions for custom subscription handling implementation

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

The bundled J2Commerce 6 template overrides and the J2Store 4 `myprofile/default.php` override are modified copies of third-party templates (GPL-2.0-or-later and GPL-3.0-or-later respectively); their sources and original copyright notices are listed in [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).
