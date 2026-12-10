# Testing

## Test Infrastructure

The separate [backend pointer suite](../../../../shared/tests/browser/README.md) exercises the
installed Appointments event-type and DMARC module editors with real Edge/Firefox pointer clicks
at seven widths in light/dark mode. `Backend Pointer Regression` runs it on an isolated Joomla 6
container; it uses a synthetic CLI-created session, not a browser password login. It complements
the PHP suites below and does not replace exhaustive visual/manual acceptance.

Tests run via Docker against a real Joomla (+ J2Commerce) installation. The shared runner is
`shared/tests/run-tests.sh`; each extension's `tests/run-tests.sh` delegates to it. The runner:

- reads `tests/test.env` (`CONTAINER_NAME`, `TEST_SCRIPTS`); a `CONTAINER_NAME` set on the command
  line overrides the value in `test.env`,
- waits up to 180 s for `/var/www/html/health.txt` in the container,
- copies `tests/scripts/*.php` and the shared suites `shared/tests/scripts/shared-*.php` into the
  container (`test.env` decides which of them run),
- passes `TEST_STRICT_SKIP`, `J2COMMERCE_STACK`, `PREVIOUS_PACKAGE` and `INSTALLED_PLUGIN_FOLDERS` into
  the container when they are set on the host or in `test.env` (`INSTALLED_PLUGIN_FOLDERS` lists every
  plugin group the extension may be registered in; Product Compare uses `j2commerce,j2store` because
  its installer registers `folder=j2store` on Joomla 5),
- prints `Tested versions: Joomla X.Y.Z, PHP A.B.C` (read from the container) and, in GitHub Actions,
  appends it to the job summary. `shared-update-from-previous.php` prints the same line.

## Joomla Versions Under Test

No Joomla patch version is pinned. The test images use moving official Docker tags:

| Stack | Base image | Resolves to |
|---|---|---|
| Joomla 5 (`Dockerfile`, `tests-j2c4/`, integration compose files, `shared/tests/Dockerfile.template`) | `joomla:5.4-php8.3-apache` | newest Joomla 5.4.x; PHP 8.3 is the newest PHP offered for 5.4 |
| Joomla 6 (`Dockerfile.joomla6`, `tests-j2c6/`, production-like lane) | `joomla:6-php8.4-apache` | newest Joomla 6.x; PHP 8.4 is the newest PHP offered for 6.x |

Incompatibilities with a new Joomla release therefore show up immediately. A red CI run can be caused
by a new Joomla release rather than by the change under test: check the `Tested versions` line in the
job log or summary and compare it with the last green run. Locally, Docker reuses a cached base image;
pull it (`docker pull joomla:6-php8.4-apache`) or build with `--pull` to test the same version as CI.

The OSMap Joomla 6 SEF lane also installs the real Joomla German `de-DE` pack. Because the moving
`joomla:6-php8.4-apache` tag may advance before `joomlagerman` publishes the exact same patch, the fixture first tries
the current Joomla patch and then walks older patches of the same major.minor, each with release suffixes
`v1`..`v3`. When the tag reaches the first patch of a new minor before any pack for it exists, the walk
continues into the two previous minors of the same major (patch 20 down to 0), so a minor release does not
break the lane. Downloads use curl retries/timeouts so transient network or 5xx failures do not make the SEF
fixture flaky.

## Shop Releases Under Test

The shop runtimes are not pinned either: shop-dependent workflows test against the latest releases.
Shop-free DMARC and Appointments workflows do not resolve or install a shop.
The job `Resolve Shop Releases` resolves them once per workflow
run with the composite action `.github/actions/resolve-shops` and hands them to the lane jobs through
`needs`, so all jobs of one run test the same versions. Its job summary lists them under "Shop
releases under test".

- **J2Commerce 6** publishes no tags or releases. The action takes the newest first-parent commit
  among the last 300 of `j2commerce/j2commerce` `main` that is *aligned*, which means upstream's own
  `build_package.php` accepts it (highest SQL update base not above the manifest `<version>`, checked
  by `.github/scripts/check-sql-alignment.php`), and whose manifest version is at least 6.6.1. The
  result must be a full 40-character SHA; if no commit qualifies, the run fails. The Joomla 6 jobs
  read it from `J2C6_REF`. The window is 300, not 50, because upstream can stay misaligned for
  weeks (a new SQL update lands long before the manifest bump; since 2026-11-19 `main` carries
  6.7.0 SQL under a 6.6.6 manifest). When the tip is not usable, the action tests the newest
  aligned state and says so: a `FALLBACK:` log line, a `::warning` annotation "J2Commerce 6
  fallback state" and a table in the job summary with tip and tested commit (SHA, commit date,
  manifest version, distance from the tip). This is a fallback, not a pin: once upstream `main` is
  aligned again, the tip is tested. Do not lower the 6.6.1 floor to get a green run.
  `.github/scripts/test-resolve-shops.py` (Infrastructure Tests) checks these contracts offline.
- **J2Store 4:** the latest release of `j2commerce/j2cart`, major 4 only, asset `com_j2store*.zip`
  under `https://github.com/j2commerce/j2cart/releases/download/`, with the sha256 digest the release
  API reports (a release without a digest fails the run). The Joomla 5 images receive both as the
  build args `J2C4_URL` and `J2C4_SHA256` (Compose passes them from the job environment, AJAX Forms
  `tests-j2c4/` uses `--build-arg`) and verify the download with `sha256sum -c`. Without these args
  (local builds) the Dockerfiles fall back to release 4.1.5, unverified.

A red run can therefore also come from a new shop release: compare the summary with the last green
run. A manual OSMap run can override the J2Commerce 6 commit with the `j2commerce6_ref` input, a
full 40-character SHA (J6, J6 SEF and update lanes; a branch or tag name is refused because it could
move between the jobs of one run); its production-like lane always uses the resolved latest commit.

CI sets `TEST_STRICT_SKIP=1`, so a test that would SKIP fails instead. Set it locally to reproduce CI.

## Local Prerequisites

Run the commands in Bash (WSL or Git Bash on Windows) with Docker running. The test images copy the
packages in at build time, so `docker compose up -d` fails until the files below exist. Docker Compose
reuses an existing image: rebuild the image after replacing a ZIP.

### 1. Extension package as `extension.zip`

Same commands as the workflow job `Build Package`, run from the extension directory
(`j2commerce/<extension>`):

```bash
chmod +x build.sh
./build.sh
mkdir -p tests
cp *.zip tests/extension.zip
```

`cp *.zip` expects exactly one ZIP in the extension directory; delete ZIPs from earlier builds first.

**Packages that replaced a standalone extension** are built in the package directory, and the package
is the `extension.zip` of the former extension's test harness (each line from the repository root):

```bash
cd pkg_appointments && ./build.sh && cp pkg_appointments_*.zip ../com_appointments/tests/extension.zip
cd j2commerce/pkg_privacy_j2commerce && ./build.sh && cp pkg_privacy_j2commerce_*.zip ../plg_privacy_j2commerce/tests/extension.zip
```

The extensions outside `j2commerce/` that ship no shop dependency (`com_dmarcreports`,
`mod_dmarcreports`, `plg_task_dmarcreports`, `plg_system_dmarcmtasts`, `pkg_dmarcreports`,
`pkg_appointments`) use no shop, so the same commands run from their own directory and no
`j2commerce6.zip` is needed for either lane.

**AJAX Forms** uses three test directories. Run from the repository root (the `tests-j2c4/` and
`tests-j2c6/` images are built with the repository root as build context, as in
`joomla-ajax-forms.yml`):

```bash
(cd plg_ajax_joomlaajaxforms && chmod +x build.sh && ./build.sh)

# tests/ (Joomla 5 and Joomla 6, no J2Commerce)
cp plg_ajax_joomlaajaxforms/plg_ajax_joomlaajaxforms_*.zip plg_ajax_joomlaajaxforms/tests/extension.zip

# tests-j2c4/ (Joomla 5 + J2Commerce 4; the J2Commerce 4 ZIP is downloaded during the image build).
# Without --build-arg J2C4_URL=<url> --build-arg J2C4_SHA256=<sha256> (values from the CI summary
# "Shop releases under test") the Dockerfile uses its fallback release, unverified.
cp plg_ajax_joomlaajaxforms/plg_ajax_joomlaajaxforms_*.zip plg_ajax_joomlaajaxforms/tests-j2c4/extension.zip
docker build \
  -f plg_ajax_joomlaajaxforms/tests-j2c4/Dockerfile \
  -t plg_ajax_j2c4_test \
  .

# tests-j2c6/ (Joomla 6 + J2Commerce 6; place tests-j2c6/j2commerce6.zip first, see step 2)
cp plg_ajax_joomlaajaxforms/plg_ajax_joomlaajaxforms_*.zip plg_ajax_joomlaajaxforms/tests-j2c6/extension.zip
docker build \
  -f plg_ajax_joomlaajaxforms/tests-j2c6/Dockerfile \
  -t plg_ajax_j2c6_test \
  .
```

### 2. J2Commerce 6 package as `j2commerce6.zip` (Joomla 6 stacks only)

J2Commerce 6 publishes no release ZIP. CI builds it from the latest aligned commit of
`j2commerce/j2commerce` `main` (see "Shop Releases Under Test"; PHP 8.3 with the `zip` extension),
with `--no-minify` (without it, `build_package.php` requires esbuild). Every Joomla 6 job reads the
commit from `J2C6_REF`, set from the outputs of the job `Resolve Shop Releases` (AJAX Forms and Cleanup build the
package once in the job `Build J2Commerce 6`).

Commands from the workflow step `Build J2Commerce 6 from source (latest aligned)`; only
`$GITHUB_WORKSPACE` is replaced by the repository root. Run from the repository root;
`/tmp/j2commerce6-src` must not exist from an earlier run. To test what CI tests, take the
J2Commerce 6 SHA from the summary "Shop releases under test" of a recent CI run.

```bash
J2C6_REF=<40-character SHA from the CI summary>
REPO_ROOT="$(pwd)"
git init /tmp/j2commerce6-src
git -C /tmp/j2commerce6-src remote add origin https://github.com/j2commerce/j2commerce.git
git -C /tmp/j2commerce6-src fetch --depth 1 origin "$J2C6_REF"
git -C /tmp/j2commerce6-src checkout --detach FETCH_HEAD
cd /tmp/j2commerce6-src && php build/build_package.php --no-minify   # without it, esbuild is required
ZIP=$(ls docs/packages/pkg_j2commerce_*.zip docs/packages/com_j2commerce_*.zip 2>/dev/null | head -1)
cp "$ZIP" "$REPO_ROOT/j2commerce/plg_privacy_j2commerce/tests/j2commerce6.zip"
```

Target path: `j2commerce/<extension>/tests/j2commerce6.zip`; for AJAX Forms
`plg_ajax_joomlaajaxforms/tests-j2c6/j2commerce6.zip`. The AJAX Forms stack in `tests/`
(`docker-compose.joomla6.yml`) installs no J2Commerce and needs no `j2commerce6.zip`.

## Running Tests Locally

Joomla 5 (from `tests/`):

```bash
docker compose up -d
./run-tests.sh all        # waits for health.txt itself
docker compose down -v
```

Joomla 6: start `docker compose -f docker-compose.joomla6.yml up -d` and pass the Joomla 6 container,
because `test.env` names the Joomla 5 container. Variables exactly as in the workflows:

| Extension | Command in `tests/` |
|---|---|
| Privacy | `J2COMMERCE_STACK=j6 CONTAINER_NAME=plg_privacy_j2commerce_j6_test ./run-tests.sh all` |
| OSMap | `CONTAINER_NAME=plg_osmap_j2commerce_j6_test J2COMMERCE_STACK=j6 ./run-tests.sh all` |
| OSMap SEF (J5, `docker-compose.sef.yml`) | `CONTAINER_NAME=plg_osmap_j2commerce_j5_sef_test ./run-tests.sh sitemap-http-sef` |
| OSMap SEF (J6, `docker-compose.joomla6-sef.yml`) | `CONTAINER_NAME=plg_osmap_j2commerce_j6_sef_test J2COMMERCE_STACK=j6 ./run-tests.sh sitemap-http-sef` |
| Import/Export | `CONTAINER_NAME=com_j2commerce_importexport_j6_test J2COMMERCE_STACK=j6 ./run-tests.sh all` |
| Product Compare | `J2COMMERCE_STACK=j6 CONTAINER_NAME=plg_j2commerce_productcompare_j6_test ./run-tests.sh all` |
| Cleanup | `CONTAINER_NAME=com_j2store_cleanup_j6_test ./run-tests.sh all` |
| DMARC Reports | `CONTAINER_NAME=com_dmarcreports_j6_test ./run-tests.sh all` |
| DMARC Reports Dashboard Module | `CONTAINER_NAME=mod_dmarcreports_j6_test ./run-tests.sh all` |
| DMARC Reports Task | `CONTAINER_NAME=plg_task_dmarcreports_j6_test ./run-tests.sh all` |
| DMARC Reports MTA-STS | `CONTAINER_NAME=plg_system_dmarcmtasts_j6_test ./run-tests.sh all` |
| DMARC Reports Package | `CONTAINER_NAME=pkg_dmarcreports_j6_test ./run-tests.sh all` |
| IndexNow (one compose file, image from `JOOMLA_TEST_IMAGE`) | `CONTAINER_NAME=plg_system_indexnow_test ./run-tests.sh all` |
| AcyMailing Archive Translations (one compose file, image from `JOOMLA_TEST_IMAGE`) | `CONTAINER_NAME=plg_system_acymarchive_test ./run-tests.sh all` |
| Appointments | `CONTAINER_NAME=com_appointments_j6_test ./run-tests.sh all` |
| Appointments MariaDB (`docker-compose.mariadb.yml`, schema-sensitive suites only) | `CONTAINER_NAME=com_appointments_mariadb_test ./run-tests.sh structure` |
| AJAX Forms | `CONTAINER_NAME=plg_ajax_joomlaajaxforms_j6_test ./run-tests.sh all` |
| AJAX Forms `tests-j2c4/`, `tests-j2c6/` | `./run-tests.sh all` (own `test.env` with the right container) |

`all` runs every entry of `TEST_SCRIPTS`. For OSMap this includes `sitemap-http-sef`, which CI runs
only against the SEF stacks; run suites by name to mirror the CI matrix. Without `J2COMMERCE_SEF=1`
that suite skips, and with `TEST_STRICT_SKIP=1` it fails instead of skipping, so do not combine
`TEST_STRICT_SKIP=1` with `all` on a non-SEF OSMap stack. The reverse holds as well: with
`J2COMMERCE_SEF=1` the standard-stack suites `plugin-class` and `osmap-loader` skip, because the
SEF fixture gives every product URL a `/de/` prefix their exact URL assertions do not expect. On a
SEF stack, `all` with `TEST_STRICT_SKIP=1` therefore fails too, run `sitemap-http-sef` by name.

Production-like lane for Privacy and OSMap (`tests/docker-compose.production.yml`, needs
`tests/j2commerce6.zip`, see step 2 of "Local Prerequisites"), commands from the workflow:

```bash
docker compose -f docker-compose.production.yml up -d
CONTAINER_NAME=plg_osmap_j2commerce_prod_test J2COMMERCE_STACK=j6 ./run-tests.sh installation   # CI runs every suite of test.env by name except sitemap-http-sef
docker exec -e TEST_STRICT_SKIP=1 plg_osmap_j2commerce_prod_test \
  php /var/www/html/tests/scripts/shared-deprecations.php
docker compose -f docker-compose.production.yml down -v
```

(Privacy: container `plg_privacy_j2commerce_prod_test`, `./run-tests.sh all`.)

Production-like lane for AJAX Forms: no separate compose file. The workflow builds the `tests-j2c6/`
image with PHP 8.4 and logged deprecations and starts the normal `tests-j2c6/` stack (needs
`tests-j2c6/extension.zip` and `tests-j2c6/j2commerce6.zip`). From the repository root:

```bash
docker build \
  -f plg_ajax_joomlaajaxforms/tests-j2c6/Dockerfile \
  --build-arg JOOMLA_BASE_IMAGE=joomla:6-php8.4-apache \
  --build-arg PHP_STRICT_DEPRECATIONS=1 \
  -t plg_ajax_j2c6_test \
  .
cd plg_ajax_joomlaajaxforms/tests-j2c6
docker compose up -d
TEST_STRICT_SKIP=1 ./run-tests.sh all
docker exec -e TEST_STRICT_SKIP=1 plg_ajax_j2c6_test \
  php /var/www/html/tests/scripts/shared-deprecations.php
docker compose down -v
```

The image uses the same tag `plg_ajax_j2c6_test` as the regular `tests-j2c6/` lane; rebuild it
without the build arguments before running that lane again.

## Test Suites

The authoritative suite list and order is `TEST_SCRIPTS` in each extension's `tests/test.env`
(`name:script.php`); the workflow matrices mirror it. Do not copy the lists into this file.

Shared suites (`shared/tests/scripts/`):

| Suite | Where | What it checks |
|---|---|---|
| `backend-views` (`shared-backend-views.php`) | every **component's** `test.env`, before `install-messages` | Logs into `/administrator` and really renders every backend view of the component: the entry point without a view, every `View\<Name>\HtmlView` class, every `tmpl/<name>` folder and every name in `BACKEND_VIEWS_EXTRA` (set in `test.env`). Each response must be HTTP 200, without a PHP error or Joomla error page, without an untranslated language key, and must contain at least one string of the extension's own language file. Reflection and `file_exists()` never open a page — this suite exists because a view calling `getDatabase()` without being database-aware answered HTTP 500 while every other suite stayed green. |
| `help-pages` (`shared-help-pages.php`) | `test.env` of every plugin package and of Appointments (bundled plugins), before `install-messages` | Opens the edit screen (`com_plugins`) of the root plugin and of every bundled plugin in en-GB, de-DE and fr-FR. A plugin with its own Help tab must show the tab as the first of its own tabs, labelled and with every section heading in the page language; a plugin linked to its component must have a toolbar Help button to `option=<component>&view=help` and a note linking there, and that help page must render with the targeted anchor. Every screen must show the note at the top of the options, no PHP error and no untranslated key. `shared-backend-views.php` additionally checks that every page of a component with a help view carries the toolbar Help button and that the help view renders in the popup (`tmpl=component`). |
| `install-messages` (`shared-install-messages.php`) | every extension's `test.env`, before `uninstall` | Removes and reinstalls the package through the Joomla CLI in en-GB, de-DE and fr-FR, then installs once more over it (update). Fails on untranslated language keys, `[ERROR]`/`[WARNING]`/`[CAUTION]` output, PHP warnings/notices/fatal errors or a non-zero exit code. |
| `shared-update-from-previous.php` | CI job `Update from previous release (J6)` (Privacy, OSMap, AJAX Forms) | Installed previous release with an update site that still uses the former organisation name; the package under test is installed over it. Checks new manifest/installer script and version, exactly one update site with the current organisation name, bundled plugins installed and enabled, no untranslated key or error in the installer output, every file of the previous release recognised (no change report) and the record of written files. |
| `shared-backend-update.php` | CI jobs `Backend update from the published release (J6)` (Appointments, DMARC Reports Package, DMARC Reports Task Plugin), `Backend update with foreign files (J5)` (Product Compare), foreign steps in `Update from previous release (J6)` (OSMap, Privacy) | Updates through Check for Updates and Update in the administrator, from a local update server with `<sha256>`. Scenarios (env `SCENARIOS`): `clean` (bootstrap from the published release with no file copies), `modified` (unknown file pauses unchanged; Appointments downloads the existing bytes to the client, explicitly applies the package operation and re-uploads for hash-gated recovery), `foreign-pause` (manual resolution after a hash-only pause), `osmap-patch` (manual compatibility change after a pause), `privacy-override` (no automatic rename or deletion), `mirror-changed` (manual resolution), `mirror-occupied` (other extension remains untouched). The DMARC package lifecycle also verifies that its first update stops on the reminder and that retries acknowledge the package and each child version without storing backup status. |
| `shared-deprecations.php` | CI production-like lane | `--arm` (before the suites) installs `shared-deprecation-tracer.php` as `auto_prepend_file`, enables Joomla's deprecation log and proves with a CLI and HTTP canary that logging works. After the suites it repeats the canary, lints the package with the container's PHP and reads the PHP error log, the tracer log (call stacks, also for @-suppressed deprecations) and Joomla's `deprecated.php`. A deprecation fails when extension code calls the deprecated function directly; calls made inside Joomla's libraries are listed as Joomla's own. |

Notable test details:

- **Privacy:** the test environment installs the plugin through the Joomla web installer (backend
  path) and records all plugin states in `/tmp/test-state/plugins-before-activation.tsv` before the
  setup enables every plugin via SQL; `01-installation.php` checks the installer effects from that
  file. `09-autocleanup-task.php` executes the cleanup routine with
  `php cli/joomla.php scheduler:run --id=<id>`.
- **AJAX Forms:** `12-htaccess-check.php` is a behaviour test: it places `.htaccess` fixtures in the
  Joomla root, installs the real package through the CLI and evaluates the queued installer messages.
- **OSMap:** `09-mixed-migration.php` covers J2Store and J2Commerce 6 registered at the same time
  (plugin serves `com_j2store` while both are enabled, `com_j2commerce` after `com_j2store` is
  disabled, a component without tables does not break the sitemap).

### Language delivery acceptance

Every extension and bundled plugin ships exactly `de-DE`, `en-GB` and `fr-FR`; `de-DE` carries
Swiss High German. `de-CH` folders and manifest entries are not supported or generated.
Run `php shared/tests/lang-lint.php <extension>` for every extension. It checks the complete
file/key/printf/named-placeholder set, non-empty subjects/bodies and manifest installation coverage
(explicit entries or whole-folder installs). Every owning extension manifest needs its own language
files, even when a parent retains translations. `verify-package.sh` additionally runs the same
delivery checks on the extracted archive using `lang-lint.php --package`; only source key-usage
checks are omitted because their template allowlists are not shipped. Installer-support translations
cannot satisfy a bundled plugin's own language requirement.
`.github/scripts/test-language-delivery.py` exercises valid delivery and negative cases (missing
locale, extra key, German `ß`, empty/unsupported locale directories including non-two-letter tags,
missing named mail placeholders, empty bodies, omitted entire manifest file families,
bundled-plugin files, an unlabelled Options or parameter fieldset, a fieldset key defined only in
the `.sys.ini` or not at all, a missing Options title key, an undefined foreign fieldset key, a
parameter fieldset key that only a sibling plugin's file defines and the build-staged system-check
fieldset). It also checks the shared installer in the archive: a `script.php` that loads it needs
the complete copy next to it, and the copy a component installs into its administrator folder does
not stand in for a missing one. Shared Path Coverage runs these regressions on PHP 8.1.

Mail coverage belongs in the sender's existing CI suites. Appointments checks all 25 purposes in
all three languages (subject, text and generated HTML), actual booking MIME for separate invitee
and guest account/site preferences, and device notice MIME with published and shipped-default
templates. Booking-mail regressions also unpublish both localized database candidates while
English stays published, then check actual de-DE/fr-FR subjects and bodies against shipped defaults.
Privacy tests every customer-body variant and administrator action in all three
languages, account/address preference lookup, guest/unsupported-account fallback for each
configured site locale, and preservation before account pseudonymisation.
Recipient lookup regressions include Unicode case-table differences, surrounding whitespace/control
characters and sharp-s versus `ss` isolation. SQL only preselects candidates; trimmed Unicode
lowercase equality in PHP decides the account, without full case folding.
Appointments resolves invitee and guest preferences in one directory query per notification,
without caching across sends. Unit regressions enforce one query for 1, 11 and 51 recipients,
zero for an empty batch, distinct bound addresses and ambiguous-account fallback. The real-database
device suite also resolves mixed account languages and an unknown guest in one batch. Recipient
delivery stays inside the existing guest-removal lock; host-only notices need no address lookup.
Injected mail-language failures must not stop cleanup, change a successful address deletion into
a failure, or escape the customer-notice failure result. Disabled administrator notices must not
load their translations.
AJAX Forms covers its account-template and fallback language paths. Compare account preference
against a different request/site language; guests must use the site default, never another
recipient's language. A translation being shipped is not evidence that a real mail was delivered.

The existing installer-messages CI lanes install and update in all three languages. The de-DE
upgrade also seeds legacy de-CH directories and INI fixtures in the site/administrator language
trees and an existing plugin-local language tree. It checks the real upgrade and German output
with those directories present, then removes only its own fixtures. It does not claim that an
update removes historical de-CH translations from an installed site. Backend Views
reinstalls with each language directory present, logs in with that language and checks the
HTML language, raw keys and a translated string different from the English fallback. The fixture
uses minimal language metadata, not a full translated Joomla core pack. It tests the component's
own translations; it does not claim that every Joomla core page is translated.
Appointments' event-types suite also checks the rendered empty-selection labels of its event,
custom-field and mail-template forms against the core translation (`JSELECT`, not the undefined
`JOPTION_SELECT`).

These are not visual or exhaustive interactive tests. Complete acceptance additionally requires
Edge (Chromium) and Firefox at 375, 768, 1024, 1280, 1440, 1600 and 1920 px, in light and dark mode:
every clickable control, form and element, with valid and invalid input, on frontend and backend.
Record PASS/FAIL per case and combination only after execution; unavailable environments are
BLOCKED, never PASS. A source lint, a package check or an HTTP render is not a substitute.

## CI

- **Triggers:** each `Build & Test` workflow runs on push and pull request to `main` for
  `<extension path>/**`, the files under `shared/` the extension really uses, its own workflow
  file, and manually (`workflow_dispatch`). Only shop-dependent workflows additionally watch
  `.github/actions/resolve-shops/**` and `.github/scripts/check-sql-alignment.php`.
- **Narrowed shared paths:** no `Build & Test` workflow lists `shared/**` as a whole. The build scripts,
  `run-tests.sh`, the three static checks and the shared suites `shared-test-helpers.php` and
  `shared-install-messages.php` are used by every extension workflow.
  `shared-backend-views.php` is used by Appointments, the DMARC component, Import/Export and Cleanup.
  `shared-help-pages.php` is used by Appointments, AJAX Forms, OSMap, Product Compare, Privacy and
  Privacy Requests. `help-lint.php` runs next to `lang-lint.php` in every extension workflow and over
  the whole repository in `Shared Path Coverage`.
  `shared-update-from-previous.php`, `shared-deprecations.php` and `shared-deprecation-tracer.php`
  are used only by AJAX Forms, OSMap and Privacy (update lane and production-like lane) and start
  only those three. `shared/tests/Dockerfile.template`, `shared/tests/scripts/docker-entrypoint.sh`
  and `shared/tests/scripts/install-extension.php` are templates that every extension has copied into
  its own `tests/` tree; no lane reads them from `shared/`, so they start nothing. The workflow
  `Shared Path Coverage` (`shared-path-coverage.yml`, running
  `.github/scripts/check-shared-path-coverage.sh`) is the one workflow that still watches
  `shared/**`, because it has to see every change there. It fails if a file under `shared/` is
  matched by the `pull_request.paths` of no other workflow and is not on that script's
  `UNCOVERED_ON_PURPOSE` list. It requires one match, not every workflow that uses the file: it
  skips itself (`SELF_WORKFLOW`) so its own `shared/**` does not make everything look covered,
  ignores workflows without a `paths` filter, and cannot tell whether a lane really reads the file.
  The assignment above stays the record of which workflow consumes what. **A new file under
  `shared/` has to be added to the workflows that use it, otherwise that check fails.**
- **Concurrency:** every `Build & Test` workflow cancels a superseded run of the same branch or pull
  request (`concurrency` group of workflow plus ref, `cancel-in-progress: true`). On `main` and for a
  manual run (`workflow_dispatch`) the group key is the unique run id instead, so no run on the
  default branch is ever cancelled and no manual run cancels another one: a dispatch is started
  deliberately, nothing supersedes it, and it may carry its own inputs (OSMap's `j2commerce6_ref`).
  Release preparation has no concurrency group. Publication is serialized per extension without
  cancelling an active publication; GitHub may replace an older pending run. Every
  suite keeps its own job on every lane, and a pull request to `main` or either temporarily
  allowlisted dependent-PR base runs the same full matrix as `main`. The temporary bases are
  `advansit-superuser-calendar-administration` and `advansit-guest-privacy-requests`; remove both
  after that PR stack is complete to restore the normal main-only policy. Push triggers remain
  main-only; path filters, permissions, concurrency and matrix jobs are unchanged.
- **Jobs per extension:** `Build Package`; `PHP Syntax Check` (`php -l` on every PHP file of the
  extension on the declared minimum PHP 8.1; AJAX Forms does this in `Validate Package`); `Language Files`
  (`php shared/tests/lang-lint.php <extension dir>`: Joomla INI parsing, unescaped double quotes,
  exactly de-DE/en-GB/fr-FR in every file group (including bundled plugins), no de-CH folders or
  unsupported manifest language tags, keys and printf placeholders equal to en-GB,
  de-DE without `ß`, without ae/oe/ue spellings and with `z.B.`,
  fr-FR without missing accents; every own-prefix key the code uses is defined in every language,
  every defined key is used by the code, derived from a `langConstPrefix` or listed in
  `tests/language-keys-for-template-overrides.txt`, no key is assembled at runtime, no `ß` in
  text the shipped PHP/JS/XML hard-codes, and every Options and parameter fieldset has a label
  translated in every language, see conventions "Language Files") followed by
  `php shared/tests/requirements-check.php <extension dir>`
  (`minimumJoomla '5.4'`/`minimumPhp '8.1'` in `script.php`, `preflight()` calls the parent, every
  manifest and `update.xml` `targetplatform`/`php_minimum`, the release workflow `targetplatform`, and
  that the expression accepts 5.4.x/6.x and rejects 4.x and 5.0 to 5.3) and
  `php shared/tests/deprecated-api-scan.php <extension dir>` (static scan for deprecated Joomla APIs);
  the Joomla 5 and Joomla 6 suite matrices; the
  `official-j5-j2c4` / `official-j6-j2c6` gates; and a final job `<Extension> / all jobs` that fails
  unless every job succeeded (`failure`, `cancelled` and `skipped` count as failed).
- **Privacy, OSMap, AJAX Forms** additionally run:
  - `Update from previous release (J6)`: builds the previous release with `build.sh` from the last
    `release: <prefix> v` commit on `main` (older release tags are deleted by the publish workflow,
    see `release-workflow.md`), installs it, and updates to the package under test
    (`shared-update-from-previous.php`).
  - `Production-like (newest J6, PHP 8.4, MariaDB 10.6, latest J2C6)`: Privacy/OSMap via
    `tests/docker-compose.production.yml`; AJAX Forms via `tests-j2c6/Dockerfile` built with
    `--build-arg JOOMLA_BASE_IMAGE=joomla:6-php8.4-apache --build-arg PHP_STRICT_DEPRECATIONS=1`.
    Runs all suites (`./run-tests.sh all`; OSMap runs each suite by name without the SEF-only `sitemap-http-sef`), then `shared-deprecations.php`.
- **Standalone PHPUnit coverage:** Privacy's real `RetentionPeriodTest.php` and Product Compare's
  `ProductCompareTest.php` run in their existing syntax jobs on PHP 8.1 with a minimal bootstrap.
  The selected tests need no Joomla runtime; Privacy's always-skipped placeholder class is not
  part of this standalone command. Tests fail on warnings, risky tests and skips.
- **Latest shop releases:** every `Build & Test` workflow of a shop extension starts with the job
  `Resolve Shop Releases` (composite action `.github/actions/resolve-shops`); the lane jobs `need` it
  and build J2Commerce 6 from its `j2c6_ref` with `build_package.php --no-minify` and the Joomla 5
  images with its `j2store_url`/`j2store_sha256` (see "Shop Releases Under Test" above). The action
  and `.github/scripts/check-sql-alignment.php` are in the `push`/`pull_request` paths of those
  workflows, so a change to them runs all of them. The shop-free DMARC extensions and components
  (`com_dmarcreports`, `mod_dmarcreports`, `plg_task_dmarcreports`, `plg_system_dmarcmtasts`,
  `pkg_dmarcreports`, `com_appointments`) install no shop, so they neither resolve shop releases nor
  watch those paths.
- **Shared shop builds and retention:** AJAX Forms and Cleanup build the resolved J2Commerce 6
  source once per run and download the same package in dependent lanes; containers remain fresh
  per job and suite/platform matrices are unchanged. Intermediate package artifacts expire after
  one day, test-log artifacts after at most three days.
- **Required check:** only `collect-results.yml` produces the required status check
  `Collect Results`. It runs on every pull request to `main` or either temporarily allowlisted
  dependent-PR base, reads the `pull_request.paths` of every workflow, matches them against the
  files changed by the pull request, and includes unconditional PR workflows such as Security Scan
  even on documentation-only PRs. Every PR workflow must explicitly use the exact three-branch
  allowlist; an absent, malformed, wildcard or otherwise changed branch filter fails closed rather
  than silently omitting an expected check. The collector uses the event's actual base ref and
  requires the exact PR/base ref/SHA/head SHA/merge SHA in each run's event-derived `display_title`.
  If GitHub supplies non-empty PR associations, they must also identify that exact PR/base/head;
  a foreign association cannot be overridden by a matching title. This title fallback is limited to
  an explicitly empty `pull_requests` array, as can occur for fork-origin PR runs; missing or
  malformed association data fails closed. Check-run discovery uses the source `HEAD_SHA`, where
  GitHub associates PR check suites, not the synthetic merge SHA. The default `actions/checkout`
  uses the pull request's synthetic merge ref; the job summary reports the event's base, head and
  merge SHAs without claiming that the check-suite SHA independently proves the tested tree.
  It requires `success`; missing, failed, cancelled and skipped runs fail closed.
  Security Scan must also have successfully executed its expected scanner jobs.
  **After re-running a failed workflow,
  re-run `Collect Results` as well.** `.github/scripts/collect-results.sh` hands run lists to `jq`
  through stdin, never as one argument: a pull request that runs every workflow lists more than
  128 KiB of runs, and Linux rejects an argument of that size (`Argument list too long`), which failed
  the gate closed. `test-collect-results.sh` covers a list above that limit. Keep new list handling on
  stdin as well.
- **A conflicting pull request runs no `pull_request` workflow at all.** GitHub cannot build
  `refs/pull/<n>/merge` while the pull request conflicts with its base, so neither the extension's
  `Build & Test` nor `Collect Results` starts. This happens typically to a stacked branch after its
  base was squash-merged. `gh pr checks` then lists only the CodeQL checks and reports them green:
  that looks like a passing CI and is none. Before stating anything about the CI of such a pull
  request, check `gh pr view <n> --json mergeable` first and rebase the branch onto `main` if it is
  `CONFLICTING`; cross-check the number of checks, not only their colour.
- **Security Scan** (`security.yml`) runs on push to `main`, pull requests to `main` and the two
  temporary dependent-PR bases, and manually: Gitleaks is blocking; Semgrep and zizmor are
  report-only.
- **Infrastructure Tests:** `.github/scripts/test-publish-release.py` and
  `.github/scripts/test-collect-results.sh` run offline publication and required-gate fixtures
  without release API writes. The shell fixture runner requires Bash, jq and Mike Farah's yq.

## Known Limitations

- **No PHP 8.5 lane:** there is no official Joomla Docker image with PHP 8.5; the production-like
  lane uses the newest available one (`joomla:6-php8.4-apache`). PHP 8.5 is not tested.
- Privacy: the checkout consent checkbox and the Privacy tab markup are render-tested
  (`11-consent-ui-render.php`); real browser interaction is not. To render in CLI the test injects
  the application and the plugin cache via reflection, so it does not prove that Joomla loads the
  plugin or that a real checkout request reaches the layouts (details in the script header).
- The update test covers only the previous release on Joomla 6, not older versions or Joomla 5.
- Subscription/recurring product lifecycle is not covered.
