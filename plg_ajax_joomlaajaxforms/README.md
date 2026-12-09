# Joomla! AJAX Forms

**Installation and updates:** see the [shared installer conflict and recovery policy](../README.md#installation-safety-and-repeatable-system-checks).

[![Build & Test](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/joomla-ajax-forms.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/joomla-ajax-forms.yml)
[![Release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-joomla-ajax-forms.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-joomla-ajax-forms.yml)
[![Joomla 5.4+](https://img.shields.io/badge/Joomla-5.4%2B-blue.svg)](https://www.joomla.org/)
[![Joomla 6](https://img.shields.io/badge/Joomla-6.x-blue.svg)](https://www.joomla.org/)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-purple.svg)](https://www.php.net/)

## Description

A Joomla plugin that provides AJAX handling for user forms, authentication, profile management, and J2Commerce cart operations — without page reloads.

## Features

| Feature | AJAX Task | Description |
|---------|-----------|-------------|
| Login | `login` | Authentication with redirect to Joomla's MFA captive page when 2FA is enabled |
| Logout | `logout` | Session termination with redirect (requires a logged-in user) |
| Registration | `register` | User registration with email verification and admin approval, validated with the registration form of com_users |
| Password Reset | `reset` | Password reset email request, limited like com_users |
| Username Reminder | `remind` | Username reminder email request |
| Profile Editing | `saveProfile` | Save the profile through the profile form and model of com_users (all fields of that form, including fields of profile plugins and the account parameters) |
| Cart: Remove Item | `removeCartItem` | Remove item from J2Commerce cart (v4 and v6) |
| Cart: Get Count | `getCartCount` | Get current cart item count |

Login, registration, password reset, username reminder, the profile save and the J2Store cart tasks can be disabled individually via plugin parameters (`enable_login`, `enable_registration`, `enable_reset`, `enable_remind`, `enable_profile`, `enable_j2store_cart`); a disabled task answers with the message of `PLG_AJAX_JOOMLAAJAXFORMS_TASK_DISABLED`. The script learns which forms are switched off (`enabled` in the script options or in the `texts` answer) and leaves those forms to com_users, so they are submitted the normal way. A profile form handed to com_users always carries `task=profile.save`, also when `saveProfile()` was called through the API without the submit button. `logout` and the read-only `texts` task are always available.

A signed-in user who must reset the password first (forced password reset, `requireReset`) or has not passed the MFA captive page yet never reaches the tasks through the plugin's direct answer. For a forced reset Joomla redirects to the profile edit page right after the login (`SiteApplication::login()`) and redirects every later `com_ajax` request there as well, so these requests are not answered by the plugin. The script recognises a redirected answer: after the login it opens the redirect target, a profile save is submitted to com_users the normal way (task `profile.save`, added when the form does not carry it), which applies the same rules and clears the reset flag, and `logout()` goes to com_users (task `user.logout` with the form token). `tests/scripts/10-profile.php` covers the login, the redirected AJAX save and the com_users save with an account that has `requireReset = 1`.

### Rules of the core registration, reset, reminder and profile

The AJAX registration applies the same rules as the registration of com_users. It is refused while
**Allow User Registration** is off, and it is validated with the registration form of com_users
before the account is saved. The password rules of the Users options (minimum length, digits,
symbols, upper and lower case), the captcha chosen there (or the captcha of the Global Configuration
for "Use Default"), the allowed e-mail domains and every field a plugin adds to that form (for
example the privacy consent) therefore apply unchanged. The privacy consent and terms plugins refuse an unticked box only for `option=com_users` (in `onUserBeforeSave`), so the plugin makes the same refusal itself. The script sends these further fields of the
form along with the answer of the captcha. The first validation message of the form is the answer.

The AJAX password reset follows the limit of the Users options: at most **Maximum Reset Count**
requests within **Time in Hours** per account, counted from the first request of the window, as in
`ResetModel::checkResetLimit()`. Like com_users it never resets the password of a Super User from
the site. A refused request gets the same answer as an accepted one and sends nothing, so the form
reveals nothing about the account.

The password reset and the username reminder check the captcha of the Users options with the reset
and remind forms of com_users before the account is looked up, so the answer to the captcha says
nothing about the account. The script forwards the answer of the captcha widget. Like com_users,
the reminder has no limit of its own beyond that captcha.

A **login form with a captcha** is not sent through the plugin. Like the login task of com_users,
the plugin's login checks no captcha, so the browser submits such a form to the task it names
(for example the captcha-checked `myprofile.login` of J2Commerce 6 with its option
`myprofile_login_captcha`), which verifies the answer. The script recognises the captcha by its
answer field (`captcha`, `jform[captcha]`, reCAPTCHA, hCaptcha, Turnstile) or the `altcha-widget`
element of Joomla's proof-of-work captcha. A template can also hand a login form over explicitly
with `data-joomlaajaxforms-native="1"`, for example while its configured captcha cannot render.
On a page with such a login form the script leaves Joomla's system messages where they are instead
of moving them into the error box of the guest order form (`#guest-login-error`), because a message
may now belong to the login.
Checking a captcha in `handleLogin()` instead was rejected: the endpoint would then need its own
idea of which captcha a form carries, and a site whose login form shows no captcha would refuse
every AJAX login. After a failed registration, reset or reminder the script resets an ALTCHA
widget (`reset()`) for the next attempt, as it does for the other widgets.
`tests/login-captcha.test.cjs` (Node, step of the job `Validate Package`) covers the handover.

The profile save uses the profile form and model of com_users: the password rules of the Users
options, the name filter, unique e-mail address, the fields of profile plugins and the account
parameters apply unchanged, and a new password ends the other sessions of the account. Passwords
are read unchanged (`RAW`) in login, registration and profile, as com_users reads them.

A template override may show only part of the profile form (for example name and e-mail). The
script lists the fields the form rendered (`profile_rendered_fields[]` for custom fields,
`profile_rendered_plugin_fields[]` as `group.name` for fields of profile plugins such as
`profile.address1` of the User - Profile plugin). A field the request does not carry and the form
did not render is left out of the validation and keeps its stored value, so a required field the
override does not show cannot block the save. A rendered field is always validated, so an emptied
required field is refused. Consent fields (`privacyconsent`, `terms`) are always validated.

## Requirements

- Joomla 5.4 or later (5.4.x, 6.x)
- PHP 8.1+
- J2Commerce 4.x or 6.x (only for cart features)

## Installation

1. Download `plg_ajax_joomlaajaxforms_<version>.zip` from the [latest release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/releases?q=ajaxforms)
2. Install via Joomla Extension Manager
3. Enable under **System → Manage → Plugins → Joomla! AJAX Forms**

The installer checks the `.htaccess` on the web server. If rewrite rules block `/component/` or `index.php?option=com_*` URLs, `com_ajax` must be whitelisted — otherwise all AJAX calls will fail silently. The installer warns if exceptions are missing.

Required `.htaccess` exceptions (only if URL blocking is active):

```apache
# Allow com_ajax plugin calls through /component/ blocking
RewriteCond %{QUERY_STRING} !plugin= [NC]

# Allow com_ajax through index.php?option= blocking
RewriteCond %{QUERY_STRING} !^option=com_ajax [NC]
```

## Updating

The manifest declares the update server
`https://raw.githubusercontent.com/Advans-IT-Solutions-GmbH/Joomla/main/plg_ajax_joomlaajaxforms/updates/update.xml`.
New versions appear under **System → Update → Extensions**. Alternatively,
install the newer ZIP over the existing installation.

Before updating, take a current, complete site backup that can be restored
independently; the installer cannot verify this. The first update attempt displays this
recommendation and stops before changing files; start the update again afterwards. The
installer decides by itself and never asks an administrator a technical question. It
keeps no file copies. If it reports a modified or unknown file that the update would
replace, it stops before copying anything and lists the path and the SHA-256 hashes:
review the file, resolve it manually or defer the update, then retry. There is no
approval command or bypass. Settings and the enabled state are kept. At every installation
and update the plugin also removes update-site entries of earlier plugin versions
and checks the .htaccess (see [Installation](#installation)). The plugin needs
no Scheduler task and creates none.

## Uninstall

Uninstall the plugin via **System → Manage → Extensions**. The plugin has no
uninstall routine; `.htaccess` exceptions you added for `com_ajax` are not
removed.

## Configuration

| Parameter | Description | Default |
|-----------|-------------|---------|
| Enable Login | AJAX login with MFA support | Yes |
| Enable Registration | AJAX user registration | Yes |
| Enable Password Reset | AJAX password reset | Yes |
| Enable Username Reminder | AJAX username reminder | Yes |
| Enable Profile Editing | AJAX profile save through the profile form of com_users; `saveProfile` answers `TASK_DISABLED` while it is No | Yes |
| Enable Shop Cart | AJAX cart operations (requires J2Commerce 4.x or 6.x); `removeCartItem` and `getCartCount` answer `TASK_DISABLED` while it is No | Yes |
| Debug Output | Write the plugin's developer traces (which form was found, which form was converted) to the browser console. With this off no trace is printed during normal use; a failed request is still reported with `console.error` so a problem stays visible. The script learns the setting from the script options, or, on a page that carries none, from the `texts` answer of the endpoint; traces from before that answer arrives are not printed | No |

### Help tab

The plugin's edit screen (**System → Manage → Plugins → Joomla! AJAX Forms**) has a **Help** tab, the
first tab after Joomla's own **Plugin** tab. It explains, in de-DE, en-GB and fr-FR, what the plugin does and which forms it handles, prerequisites and setup (script in the template, form detection, `.htaccess` check), installation, update and uninstall, every setting with its default, security, permissions and privacy behaviour, the account mails, and typical problems with what to do.
A note at the top of the **Plugin** tab points to it.

The page is described in the manifest (fieldset `help`, field type `helppage`) and rendered by
`src/Field/HelppageField.php`; its texts are the language keys `PLG_AJAX_JOOMLAAJAXFORMS_HELP_*`. Keep them in step
with the code when a setting or a behaviour changes (`php shared/tests/help-lint.php` checks the
structure).

### J2Commerce Cart Compatibility

The cart features support both J2Store / J2Commerce 4.x (`#__j2store_*` tables) and J2Commerce 6.x (`#__j2commerce_*` tables). The active shop is decided once per request by the enabled component together with its cart table:

1. `com_j2commerce` is enabled **and** `#__j2commerce_carts` exists → J2Commerce 6.x (`#__j2commerce_*` tables)
2. otherwise `com_j2store` is enabled **and** `#__j2store_carts` exists → J2Store / J2Commerce 4.x (`#__j2store_*` tables)
3. otherwise → no shop

The tables alone never decide: after a migration from J2Store to J2Commerce 6 the `#__j2store_*` tables remain in the database and are ignored while `com_j2store` is disabled. An enabled component without its cart table does not block the next candidate: with `com_j2commerce` enabled but no `#__j2commerce_carts`, an enabled J2Store with its tables is still used.

Without an active shop the plugin does not use any shop, because the cart and the profile page of a disabled shop are not reachable for the user anyway: `removeCartItem` returns an error with the `PLG_AJAX_JOOMLAAJAXFORMS_J2COMMERCE_NOT_FOUND` message and `getCartCount` returns `cartCount: 0`. Other plugin functionality is not affected.

After a login without a `return` URL (only internal `return` URLs are accepted), the plugin redirects to the profile page, with and without MFA:

1. the published `myprofile` menu item of the active shop, if one exists
2. otherwise the `myprofile` view of the active shop (`com_j2commerce` or `com_j2store`)
3. without an active shop, the Joomla user profile (`com_users`, `view=profile`)

With MFA the same target is passed as an absolute URL in the `return` parameter of Joomla's captive page.

**Schema differences handled automatically:**

| Operation | J2Commerce 4.x | J2Commerce 6.x |
|---|---|---|
| Cart item count | `SUM(product_qty)` from `#__j2store_cartitems` joined via `cart_id` | `SUM(product_qty)` from `#__j2commerce_cartitems` joined via `cart_id` |
| Cart total | Returns `"0.00"` — see limitation below | Returns `"0.00"` — see limitation below |
| Remove item | DELETE from `#__j2store_cartitems` WHERE `cart_id IN (SELECT j2store_cart_id ...)` | DELETE from `#__j2commerce_cartitems` WHERE `cart_id IN (SELECT j2commerce_cart_id ...)` |

**Limitation — cart total (both versions):**
`cartTotal` always returns `"0.00"`. Computing a correct total requires joining to the pricing engine (tier prices, customer group rules, coupons, taxes), which is not feasible in a lightweight plugin query. The frontend should suppress display of the total when `cartTotal === "0.00"` and rely on the J2Commerce cart view for the authoritative total.

## Usage

### Permissions and Data Handling

The endpoints perform real Joomla account, authentication, session and active-shop cart operations. They are not a separate user database or an anonymisation service. Registration/reset rules come from Users options, while profile changes and logout require the applicable authenticated session. Every task except read-only `texts` requires the form token. The plugin ships no `access.xml` and no permissions of its own: visitors may call it without an account and Joomla's rules (form token, Users options, session) decide. Changing the plugin configuration needs access to **System → Manage → Plugins**; give another account access there.

Mail uses Joomla's configured transport and templates as described under **Account Mails**. The plugin creates no own business tables or Scheduler/retention routine; operators remain responsible for Joomla account/session retention, shop records, mail logs and delivered messages. Debug output is for browser diagnostics, not a complete audit trail; avoid collecting credentials or personal form contents in support reports. Extension-update requests are separate from account mail and form processing.

### Template Integration

Load the script in your template overrides:

```php
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

if (PluginHelper::isEnabled('ajax', 'joomlaajaxforms')) {
    $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
    $wa->registerAndUseScript('plg_ajax_joomlaajaxforms', 'plg_ajax_joomlaajaxforms/joomlaajaxforms.js', [], ['defer' => true]);
}
```

The plugin automatically initializes form handlers for login, reset, remind, and registration forms. For cart and profile operations, use the JavaScript API:

#### Finding the reset and remind forms

Joomla writes the task of these two views only into the form action
(`index.php?task=reset.request`) and renders no hidden task field. With SEF
turned on the routed address no longer carries the task, so a detection that
reads the action stops working and the form is never converted: a visitor who
enters a valid address then gets no answer at all.

The script therefore looks for the form itself first, independently of the
action and of any wrapper around it:

1. `form[data-joomlaajaxforms="reset"]` / `…="remind"`
2. `form.com-users-reset__form` / `form.com-users-remind__form` (the class Joomla core gives the form)
3. the wrapper of the core view (`.com-users-reset`, `.reset`, …)
4. `form[action*="reset.request"]`, which still covers a site without SEF
5. a hidden `input[name="task"][value="reset.request"]`, if an override renders one

**A template override that replaces the core markup should set
`data-joomlaajaxforms="reset"` (or `"remind"`) on its `<form>`.** That is the
one hook that survives both SEF routing and a rewritten wrapper.

```javascript
// Remove cart item
JoomlaAjaxForms.removeCartItem(cartItemId, clickedElement, callback);

// Save profile form
JoomlaAjaxForms.saveProfile(formElement);

// Logout
JoomlaAjaxForms.logout(returnUrl);
```

### Request handling

Requests with `option=com_ajax`, `plugin=joomlaajaxforms` and `format=json` are handled by `onAjaxJoomlaajaxforms`; every task except the read-only `texts` task requires a valid CSRF token. In addition, the plugin subscribes to `onAfterRoute`: when that event reaches the plugin for one of its own `com_ajax` JSON requests, the plugin runs the handler, sends the JSON response and closes the application directly. The token check never uses `Session::checkToken()`: for a request without a session that method redirects (303) to `Route::_('index.php')`, which carries the current `com_ajax` query HTML-escaped (`&amp;` instead of `&`) and caused a redirect loop on multilingual sites up to version 1.5.24. A request without a token or session always gets a JSON answer instead. `onAfterRoute` is only delivered to plugins that are already loaded at that point (see *Troubleshooting*).

### JSON Response Format

The plugin's own payload carries `success` plus whatever the handler adds. A
success answer usually carries a `message`, a data answer a `data` object:

```json
{
    "success": true,
    "message": "Success message"
}
```

An error answer carries `success: false` and the translated message:

```json
{
    "success": false,
    "message": "Error message"
}
```

There is no `error` key: the client also tolerates a J2Commerce-shaped
`error.warning` payload, but this plugin never produces one.

On the wire this payload is wrapped in the envelope `com_ajax` produces, and
the `onAfterRoute` shortcut mirrors it exactly, so both paths answer the same
way. The transport envelope always reports the dispatch itself as successful;
a task that was rejected (invalid token, unknown task) still arrives here, with
its `success: false` payload inside `data[0]`:

```json
{
    "success": true,
    "message": null,
    "messages": null,
    "data": ["{\"success\":false,\"message\":\"The most recent request was denied because it contained an invalid security token.\"}"]
}
```

Every task keeps the same shape: task-specific payload lives directly under
`data`. The `texts` task therefore answers `{"success": true, "data": {
"ERROR_GENERIC": "…", "PROFILE_SAVED": "…", "CLOSE": "…" }}`. Because `com_ajax`
wraps the plugin JSON string in its own `data[0]` envelope, the client unwraps
that envelope first and then reads the payload as `data.data` (see
`unwrapResponse()` in `media/js/joomlaajaxforms.js`); the integration test does
the same via `ajaxforms_decode_response()`.

## Development

### Structure

```
plg_ajax_joomlaajaxforms/
├── LICENSE.txt
├── joomlaajaxforms.xml
├── build.sh
├── script.php
├── services/provider.php
├── src/Extension/JoomlaAjaxForms.php
├── language/ (en-GB, de-DE, fr-FR)
├── media/js/
└── tests/
```

### Building

```bash
./build.sh
```

Creates: `plg_ajax_joomlaajaxforms_<version>.zip`

## Automated Testing

This plugin has automated tests that run via GitHub Actions (`joomla-ajax-forms.yml`) when this directory, shared files consumed by the workflow or the workflow itself change. The tests use the package built by `build.sh`, the same script the publish workflow uses. Besides the suites below, CI runs package validation (manifest, PHP and JavaScript syntax), the language file lint, an update from the previous release and a production-like lane (newest Joomla 6.x, PHP 8.4, MariaDB 10.6, latest J2Commerce 6). CI always tests the newest Joomla 5.4.x and 6.x releases (no pinned patch version) and prints them in each job log (`Tested versions: …`); a red run can therefore be caused by a new Joomla release. Details: [testing.md](../.claude/skills/joomla-extensions/references/testing.md).

### Test Suites

The standard matrix (`test-j5`, `test-j6`) runs the Joomla 5 and Joomla 6 core
suites **without J2Commerce installed**. Because no cart backend exists in that
environment, a real functional cart test cannot run there — so the standard
matrix intentionally contains **no cart test**. Cart functionality is proven by
the full-install jobs described below, which are part of the same required CI
gate. (Previously the standard matrix shipped a `11 - J2Store Cart` step that was
a *pseudo* test — reflection checks and empty-database counts with no HTTP, IDOR
or authenticated-delete assertions — so it could pass even with a broken cart.
That misleading step has been removed; see issue #98.)

1. **Installation** — plugin registration in DB, file deployment
2. **Configuration** — plugin params, language files, XML manifest
3. **AJAX Endpoint** — unauthenticated access rejection; a cookie-less `GET` on the multilingual setup (language filter on) takes at most the one language redirect with the query intact (no `&amp;`, no 303) and then answers with JSON; the plugin never calls `Session::checkToken()`, every `Route::_()` call passes `xhtml=false`, and the script's endpoint URL uses a raw `&`
4. **Login** — AJAX login, MFA redirect flow
5. **Registration** — AJAX user registration
6. **Password Reset** — reset email request
7. **Username Reminder** — reminder email request
8. **Security** — CSRF rejection only: a no-token `GET` and a fake-token `POST` to the AJAX endpoint (`getCartCount`) must both be rejected. On the standard matrix this is the **only** part of the Security suite that runs — the IDOR/cart portion of `08-security.php` auto-skips because no J2Commerce cart tables exist (`SKIP: J2Commerce not installed — cart tables absent`). Real IDOR/cart coverage (seeding a victim cart row and verifying it is not deleted) runs **only** in the J2Commerce 4 and 6 full-install suites described below.
9. **Profile** — AJAX profile save (name, email, password); a required User - Profile field with a stored value: a name/email-only save is accepted and keeps the value, a rendered and emptied or missing field is refused; an account with `requireReset = 1`: the AJAX login is redirected to the profile edit form and signs the account in, the AJAX save is redirected and stores nothing, the com_users `profile.save` the script falls back to stores the new password and clears the reset flag
10. **htaccess Check** — behaviour test: places `.htaccess` fixtures in the Joomla root, installs the real package through the Joomla CLI and checks the installer warnings (README rules and Joomla's `htaccess.txt` → no warning; missing exception → warning)
11. **Installer Messages** — shared suite: removes and reinstalls the package through the Joomla CLI in en-GB, de-DE and fr-FR, then updates once; fails on untranslated language keys, `[ERROR]`/`[WARNING]`/`[CAUTION]` output, PHP warnings or a non-zero exit code
12. **Uninstall** — clean removal from database and filesystem

The authoritative order is `TEST_SCRIPTS` in `tests/test.env` (the full-install directories additionally run `j2store-cart` and `shop-detection`).

### Full-Install Tests (J2Commerce) — authoritative cart coverage

Cart functionality is covered **only** by real, functional tests that run against
genuine J2Commerce installations with seeded cart data. These two CI jobs are the
authoritative cart gate: both are required (the final `Ajax Forms / all jobs` job
fails if any job fails, and the `official-j5-j2c4` / `official-j6-j2c6` checks verify
each matrix passed), so a broken cart genuinely fails CI for **both** stacks.

**`test-j2c4-full` (Joomla 5 + J2Commerce 4)** — runs on every push/PR. Downloads the latest J2Store 4 release (`com_j2store*.zip`, verified against its sha256 digest) from the public [j2commerce/j2cart](https://github.com/j2commerce/j2cart/releases) GitHub releases, installs it into a Joomla 5 container, seeds a cart for test user `999` (3 items), then verifies — via real HTTP requests with CSRF tokens plus direct DB-state assertions:
- `isJ2CommerceInstalled()` returns `true`, `isJ2Commerce4()` returns `true`
- `getCartCountForUser(999)` returns 3 (matching seeded rows)
- `getCartCount` HTTP endpoint returns `cartCount = 0` for a guest (guest guard)
- IDOR: unauthenticated `removeCartItem` rejected, victim row still present in `#__j2store_cartitems`
- Authenticated `removeCartItem` (login over HTTP) deletes the row, returns an updated `cartCount`, and the deletion is confirmed in the database

**`test-j2c6-full` (Joomla 6 + J2Commerce 6)** — runs on every push/PR. Builds J2Commerce 6 from source at the newest aligned commit of `main` (`J2C6_REF`, resolved once per run by the job `Resolve Shop Releases`) since no public release ZIP exists. The cart test mirrors the J2C4 suite (HTTP + DB + IDOR + authenticated delete) against the `#__j2commerce_*` tables.

**Shop detection (`13-shop-detection.php`, both full-install lanes)** — the script lives in `tests-j2c6/scripts/`; `tests-j2c4/run-tests.sh` copies it. A dedicated test user gets a cart in both table sets with different quantities (5 in `#__j2commerce_*`, 7 in `#__j2store_*`), so the `cartCount` returned by the HTTP endpoint shows which tables the plugin used. In the J2C6 lane the suite adds stale `#__j2store_*` tables and a disabled `com_j2store` row (migration): the AJAX login redirects to `com_j2commerce`, `getCartCount` returns 5 and `removeCartItem` deletes only from `#__j2commerce_cartitems`; with `com_j2commerce` disabled and `com_j2store` enabled it returns 7. In the J2C4 lane it adds `#__j2commerce_*` tables and a disabled `com_j2commerce` row: the login redirects to `com_j2store` and `getCartCount` returns 7; with `com_j2commerce` enabled it returns 5. In both lanes, with both components disabled, `getCartCount` returns 0, `removeCartItem` reports that no shop is installed, and a login in a fresh session redirects to the Joomla user profile, which opens for the logged-in user. The same login with an MFA record for the test user must answer with Joomla's captive page whose `return` parameter is the same profile target as an absolute URL (the MFA code itself is not entered; the captive page is Joomla core). Then the cart tables of the other shop are renamed so they are missing: with both components enabled, the installed shop is still used (5 in the J2C6 lane, 7 in the J2C4 lane, where the enabled `com_j2commerce` without tables must not block J2Store); with only the component without tables enabled, `getCartCount` returns 0 and the login redirects to the Joomla user profile. The CSRF token is read again after the login; if that fails, the suite fails instead of falling back to the guest token. All changes (component states and rows, tables and renamed tables, user, carts, sessions, MFA record, remember-me keys, action log entries) are reverted at the end of the suite and checked afterwards.

### Running Tests Locally

Prerequisites (full commands: [Local Prerequisites](../.claude/skills/joomla-extensions/references/testing.md#local-prerequisites)):

- Build the plugin (`./build.sh`) and copy `plg_ajax_joomlaajaxforms_<version>.zip` as `extension.zip` into each test directory you use (`tests/`, `tests-j2c4/`, `tests-j2c6/`).
- `tests-j2c4/`: J2Commerce 4 is downloaded automatically during the image build (CI passes the latest release as `--build-arg J2C4_URL=…` and `--build-arg J2C4_SHA256=…`; without them the Dockerfile uses its fallback release, unverified). Build the image from the repository root:
  ```bash
  docker build \
    -f plg_ajax_joomlaajaxforms/tests-j2c4/Dockerfile \
    -t plg_ajax_j2c4_test \
    .
  ```
- `tests-j2c6/`: build J2Commerce 6 from the latest aligned commit (see testing.md) and copy the package to `plg_ajax_joomlaajaxforms/tests-j2c6/j2commerce6.zip`, then build the image from the repository root:
  ```bash
  docker build \
    -f plg_ajax_joomlaajaxforms/tests-j2c6/Dockerfile \
    -t plg_ajax_j2c6_test \
    .
  ```

```bash
# Standard tests, Joomla 5 (no J2Commerce)
cd plg_ajax_joomlaajaxforms/tests
docker compose up -d
timeout 300 bash -c 'until docker exec plg_ajax_joomlaajaxforms_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
./run-tests.sh all
docker compose down -v

# Standard tests, Joomla 6 (no J2Commerce)
docker compose -f docker-compose.joomla6.yml up -d
timeout 300 bash -c 'until docker exec plg_ajax_joomlaajaxforms_j6_test test -f /var/www/html/health.txt 2>/dev/null; do sleep 5; done'
CONTAINER_NAME=plg_ajax_joomlaajaxforms_j6_test ./run-tests.sh all
docker compose -f docker-compose.joomla6.yml down -v

# J2Commerce 4 full-install tests (Joomla 5 + J2Commerce 4; image built above)
cd ../tests-j2c4
docker compose up -d
timeout 360 bash -c 'until docker exec plg_ajax_j2c4_test cat /var/www/html/health.txt 2>/dev/null | grep -q OK; do sleep 5; done'
./run-tests.sh all
docker compose down -v

# J2Commerce 6 full-install tests (Joomla 6 + J2Commerce 6; image built above)
cd ../tests-j2c6
docker compose up -d
timeout 360 bash -c 'until docker exec plg_ajax_j2c6_test cat /var/www/html/health.txt 2>/dev/null | grep -q OK; do sleep 5; done'
./run-tests.sh all
docker compose down -v
```

CI sets `TEST_STRICT_SKIP=1` (a test that would SKIP fails); prefix the command with it to reproduce CI.

## Troubleshooting

### AJAX context differs from normal Joomla requests

The plugin runs inside `com_ajax` with `format=json`. This affects several Joomla APIs:

| Issue | Detail | Solution |
|---|---|---|
| `Route::_()` generates wrong URLs | The SEF router uses the active menu item (`com_ajax`), producing URLs like `/component/j2store/?Itemid=123` | Look up the target menu item via `$menu->getItems()` and call `Route::_('index.php?Itemid=' . $id)` with the explicit Itemid |
| `$menuItem->route` lacks language prefix | The `route` field contains only the alias path (e.g. `account`), not the language segment (`de/account`) | Always use `Route::_()` with Itemid — never use `$item->route` directly as a URL |
| An `ajax` plugin usually does not receive `onAfterRoute` | Joomla delivers `onAfterRoute` only to plugins that are already loaded. `ajax` plugins are imported by `com_ajax`, after routing, so on a normal request this plugin is not loaded for `com_users` or other components | Logic that needs to intercept other components must go into a `system` plugin or a template override |

### MFA redirect flow

After AJAX login with MFA enabled, the plugin redirects the browser to Joomla's captive page. The post-MFA redirect destination is controlled by `com_users.return_url` in the session.

**Chain of responsibility:**

1. **Plugin** (`onAjaxJoomlaajaxforms`) — sets `com_users.return_url` and returns the captive URL with a `?return=` query parameter
2. **`MultiFactorAuthenticationHandler`** — runs on every request; overwrites the URL only if it is empty or fails `Uri::isInternal()`
3. **Captive template** — reads the `?return=` query parameter and restores the session value
4. **`CaptiveController::validate()`** — reads `com_users.return_url` from the session (no POST fallback) and redirects

**Key constraints:**

- `Uri::isInternal()` requires absolute URLs (`https://...`) or URLs starting with `index.php`. Relative SEF URLs like `/de/account` are rejected.
- The handler does nothing when `isMultiFactorAuthenticationPage()` is true (captive view or `captive.validate` task).
- `CaptiveController::validate()` reads **only** from the session — it does not check POST parameters.

### Login of an account that is not activated yet

A failed login answers with one generic sentence (`PLG_AJAX_JOOMLAAJAXFORMS_LOGIN_FAILED`), so
the answer does not tell whether an account exists. There are two exceptions, both only when the
password was correct, and both name the site's sender address (`mailfrom`) as contact:

- The confirmation link of the registration e-mail is still pending (blocked, activation token of
  32 letters and digits): `PLG_AJAX_JOOMLAAJAXFORMS_LOGIN_NOT_ACTIVATED`.
- The e-mail is confirmed and an administrator still has to approve the account (administrator
  activation, user parameter `activate`): `PLG_AJAX_JOOMLAAJAXFORMS_LOGIN_AWAITING_APPROVAL`.
 The plugin learns that the password was correct from `onUserLoginFailure`: its
authentication response has `STATUS_SUCCESS` only when a user plugin refused the login after the
password check, as `plg_user_joomla` does for a blocked account. The listener exists for this one
login only. An account blocked by an administrator (no activation code) and an account with a
password-reset hash in the activation column (it starts with a dollar sign) keep the generic
sentence.

### Session persistence

Joomla registers `JoomlaStorage::close()` as a PHP shutdown function. Session data written via `$session->set()` is automatically serialized into `$_SESSION['joomla']` when `exit()` is called. An explicit `$session->close()` before `$app->close()` is not necessary.

### Joomla 6 API Compatibility

The plugin avoids all APIs deprecated in Joomla 6:

- Uses `$this->getApplication()` instead of `Factory::getApplication()`
- Uses `MailerFactoryInterface` instead of `Factory::getMailer()`
- Uses `UserFactoryInterface` instead of `User::getInstance()`
- Uses `->getInput()` instead of `->input`

## Account Mails

The password reset, the username reminder, the activation mail and the notice
to the site address are sent through Joomla's `MailTemplate`, with the same
template ids and the same data keys `com_users` uses:

| Mail | Template id |
|---|---|
| Password reset | `com_users.password_reset` |
| Username reminder | `com_users.reminder` |
| Activation, self activation | `com_users.registration.user.self_activation` |
| Activation, admin activation | `com_users.registration.user.admin_activation` |
| Notice about a new registration | `com_users.registration.admin.new_notification` |

What a site configures under System, Mail Templates therefore applies to these
mails as well: the stored subject and body, the HTML layout with frame and
logo, and a template of its own per language. Nothing has to be configured in
the plugin for that.

### What changes for an existing site

The messages continue to use Joomla's stored `com_users` subject, plain-text
body, HTML body, layout and logo. A site's custom mail-template edits therefore
remain in effect. Joomla's `com_users` language pack supplies the standard
wording when available; the plugin ships translated defaults for de-DE, en-GB
and fr-FR and uses them only for missing core language keys. This lets a
recipient receive a translated core template even when the site has only its
default language pack installed, or a recipient's pack contains only administrator
strings or incomplete site strings. Exact-locale translations and language
overrides take precedence; implicit English fallbacks do not count as translations
of missing French or German keys. The plugin's older plain-text messages remain
the last fallback when a core mail-template row is missing or sending the
template fails. That fallback is still translated in all three shipped languages
and follows the site's Mail Templates settings: with "Mail style" set to HTML or
both, it is sent in the enabled HTML layout (including template overrides) with
the original text as the alternative part, and user data is escaped; with plain
text it stays a text mail. Recipient, subject and send-failure logging are
unchanged. No separate plugin HTML template is maintained: the
core HTML body and layout render the translated core text.

Mail language follows the recipient's account language when it is one of the
three shipped languages, whether or not that site's language pack is installed.
Guests and accounts without a supported language use the configured site
language when it is supported, otherwise en-GB; the request language is never
used. The notice to the
configured `mailfrom` address uses that address's account language only when
exactly one Joomla account matches it; otherwise it uses the default site
language (or en-GB when the site language is unsupported). Address candidates
returned by the database are compared again using trimmed Unicode lowercase equality,
not full case-folding (the sharp s remains distinct from `ss`), so a
case- or accent-insensitive database collation cannot select another account's
language. Each fallback is rendered in its own `Language` instance, so it does
not change the request language or leak one recipient's language into another
mail.

A refused send leaves a trace as well. Joomla's mailer does not only throw, it
also returns `false`, for instance while the site has mail switched off or when
the recipient is rejected. Every plain-text fallback therefore evaluates that
return value and writes an error to the log when the send was not confirmed. The
request still answers success, because the account was created or the token was
stored, so the log is the only place where a lost account mail or a lost
registration notice to the merchant becomes visible.

Three details follow from the plugin answering inside `com_ajax`:

- The language files of the extension the template belongs to are loaded before
  the mail is rendered. `MailTemplate` does that only for a mail in another
  language than the request, so without it the mail would carry the raw
  language keys.
- The mail is rendered in a supported account language even when the
  corresponding Joomla language pack is not installed. Otherwise a supported
  configured site language is used, or en-GB when the site language is
  unsupported; the request language does not affect the mail.
- On cores with language-factory injection, `MailTemplate` receives a separate
  language object for each recipient. The plugin loads exact-locale defaults and
  translations before Joomla's extension-level translation cache runs.
  Factory injection is recognized with both four constructor arguments (including
  the Joomla 5.4 backport) and five arguments (Joomla 6.2).
  Earlier three-argument cores instead translate through the request's global
  `Text` service: a compatibility adapter localizes the stored fields at the
  protected tag-rendering hook and keeps HTML replacements escaped, without
  switching the request language or replacing Joomla's layout renderer.

### The notice about a new registration

It goes to the address of the site (`mailfrom`) in the account language when
exactly one Joomla account matches that address; otherwise it uses the default
site language. It uses `com_users.registration.admin.new_notification`, the
template whose text says that someone has registered. It deliberately does not use
`com_users.registration.admin.verification_request`: that is the template
Joomla sends **after** the new account has confirmed its e-mail address, with a
token generated at that moment for the administration to activate the account.
Joomla's own registration flow still sends it at that point, because the
activation link of this plugin leads into `com_users`. At the time the plugin
sends its notice, nothing is required of the administration yet, so a text
asking for approval, and a link carrying the customer's own confirmation token,
would both be wrong.

When the site has no valid `mailfrom` address, the notice is skipped and a
warning is written to the log instead.

## Multi-Language Support

All extensions and bundled plugins in this repository support exactly **de-DE, en-GB and fr-FR**,
with complete key and placeholder parity. **de-DE uses Swiss High German** (`ss`, never `ß`,
Swiss terminology and `z.B.`). No `de-CH` folders or build-generated copies are shipped.
The shared language lint and package checks enforce this rule, including for future extensions.

- English (`en-GB`)
- German (`de-DE`)
- French (`fr-FR`)

Language keys cover all UI labels, error messages, email templates, and JavaScript strings.

The script carries no text of its own. It reads its texts (`ERROR_GENERIC`, `PROFILE_SAVED`, `CLOSE`) from the script options `plg_ajax_joomlaajaxforms`, which the plugin adds while it renders a page. Plugins of the `ajax` group are imported by `com_ajax`, so on a page where nothing imported the plugin those options are missing; the script then fetches the texts once with a POST of `task=texts` to `index.php?option=com_ajax&plugin=joomlaajaxforms&format=json` (read-only, no form token) in the language of the request. Messages from the server are translated by the plugin itself. A site template that loads the script may also add the options itself.

That same `texts` answer carries the state of the `Debug Output` option, because the script options are missing on exactly the pages where the option would otherwise never take effect.

Keys that only site template overrides use (profile and security section of the account view) are listed in `tests/language-keys-for-template-overrides.txt`; the language lint accepts them there.

### Removed keys

`PLG_AJAX_JOOMLAAJAXFORMS_J2STORE_NOT_FOUND` was removed. It was an alias of `PLG_AJAX_JOOMLAAJAXFORMS_J2COMMERCE_NOT_FOUND` from the time of the J2Store to J2Commerce rename. The plugin only ever emits the J2Commerce key, so the alias was never resolved by anything: a language file entry has no effect unless code asks for that key. Sites that still translate the old key in a template override can delete that line. Anyone who really calls the old key from own code should switch the call to `PLG_AJAX_JOOMLAAJAXFORMS_J2COMMERCE_NOT_FOUND`.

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
