# AcyMailing Archive Translations

<a href="https://www.swissmadesoftware.org/en/about/swiss-made-software.html">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../.github/assets/labels/sms-logo-1v-300dpi-rgb-on-white.png">
    <img src="../.github/assets/labels/sms-logo-1v-300dpi-rgb.png" width="110" alt="swiss made software">
  </picture>
</a>

This extension carries the swiss made software label.

**Pre-release.** A standalone Joomla system plugin for sites that run AcyMailing in multilingual
mode. It lets a visitor who is not logged in open the online view of a **translated** newsletter
from the newsletter archive when every campaign of the original newsletter is visible, active
and sent, the rule by which AcyMailing shows that visitor the original. It reads only: it writes no AcyMailing data and sends nothing.

## The gap it closes

AcyMailing stores every translation of a newsletter as its own row in `#__acym_mail`, with
`parent_id` pointing to the original mail and `language` set to the translation's language. Only the
original mail has a row in `#__acym_campaign`.

- The archive listing (`ArchiveController::listing()`) swaps in the translation for the visitor's
  language and links to the translation's mail id
  (`index.php?option=com_acym&ctrl=archive&task=view&id=<translation id>`).
- The online view (`ArchiveController::view()`) first calls the private
  `canViewMailOnline($mailId)`. For a guest without a subscriber key that passes only if
  `CampaignClass::getOneByMailId($mailId)` returns a campaign that is visible, active and sent. A
  translation has no campaign, so the guest gets `404 Email not found`.

Required behaviour, and what the plugin does: a guest may view a translation row if and only if its
parent mail passes the same online-view rule (every campaign of the parent is visible, active and
sent). The translation itself is shown, not the original. Nothing else changes.

## Why the plugin takes over the request

The preferred design was to leave AcyMailing's own check and rendering completely in charge and only
widen the check. AcyMailing 11.1 offers no seam for that:

- `canViewMailOnline()` is private and is called inside `view()`; a subclass cannot replace it, and
  the controller class is chosen by AcyMailing's front entry from the request, not by a factory.
- `acym_trigger()` dispatches only to AcyMailing add-ons (`$acymPlugins`), never to Joomla plugins,
  and the one event in `view()` (`replaceUserInformation`) runs after the check.
- The check and the loader use the same mail id. Rewriting the id to the parent passes the check, but
  then AcyMailing loads the parent: `MailArchiveClass::getOneByMailId()` returns the archived copy of
  the original, and `MailerHelper::load()` picks the language of a subscriber, which a guest does not have,
  so it falls back to the default language. No request variable selects the translation.
- When the check fails, AcyMailing answers through `acym_raiseError()`, which ends the request with
  `exit`, so `onAfterDispatch` never runs.
- Making the check pass would need data changes (a campaign row per translation), which are out of
  scope: the plugin must not write AcyMailing data.

So the plugin takes over exactly the one request AcyMailing would refuse, and renders it with
AcyMailing's own classes:

1. **`onAfterRoute`** (lowest priority, so every other system plugin has seen the request first) checks
   the request the way AcyMailing's front entry resolves it: `option=com_acym`, controller `ctrl`
   (else `view`) that AcyMailing resolves to its archive controller (`archive` or `Archive`; AcyMailing
   finds no controller for other spellings), task `task` (else `layout`, empty means `defaulttask`, empty again
   means `view`) exactly `view`, a positive `id` (read like Joomla's `int` filter), HTML document format, no `userid` subscriber key, and
   a guest. It then reads, with projections only, the mail row (`id`, `parent_id`, `language`, the parent's
   language, both types, whether the parent row exists), the campaigns of the mail itself and the campaigns
   of the parent (`visible`, `active`, `sent`, `sending_params`). The mail is handed over only if it is a
   translation (parent set, a language other than the parent's and the parent's type; AcyMailing's A/B
   test versions keep the parent's language and are left alone), has **no campaign of its own** and
   **every** campaign of the parent is visible, active and sent and holds no A/B test
   (`src/Support/ArchiveTranslation.php`). Then the request is handed to `com_ajax`
   (`plugin=acymarchive&group=system&format=html`). Joomla checks the access level of the menu item
   after `onAfterRoute`, exactly as before. The address in the browser stays the same.
2. **`onAjaxAcymarchive`** renders the translation the way `ArchiveController::view()` 11.1 does after
   its check: the archived copy (`MailArchiveClass`), else `MailerHelper::load()` as a test load
   (`isTest`, so AcyMailing stores no archived copy of the mail during a guest's view), AcyMailing's
   `replaceUserInformation` add-on event for a visitor, the e-mail styles
   (`acym_getEmailCssFixes()`, the mail stylesheet, `EditorHelper::getSettingsStyle()`), the page
   title and Open Graph data, and finally `ArchiveController::display()`, so AcyMailing's own
   `FrontViews/Archive/tmpl/view.php` layout and assets produce the page. `is_popup=1` answers with
   the bare view, as AcyMailing does. Subject and body are shown as AcyMailing stores them; the plugin
   converts nothing. The handler acts only on a mail handed over by `onAfterRoute` in the same request,
   so a direct `com_ajax` call shows nothing.

Because the plugin acts only where AcyMailing itself would answer 404 to a guest (or redirect, for
a controller name AcyMailing cannot resolve), and only for a
translation whose original AcyMailing shows to that guest, it never changes a page AcyMailing serves
and never shows a mail AcyMailing would not show for the original. It is stricter than AcyMailing
in one corner: AcyMailing checks one campaign row of a mail, the plugin requires every campaign row
of the original to pass. A mail with its own campaign,
every logged-in user and every link with a subscriber key stay entirely with AcyMailing.

`com_ajax` sends `X-Robots-Tag: noindex, nofollow`. When AcyMailing's archive allows indexing
(`archive_index`), the plugin replaces it with `X-Robots-Tag: all`, so the translation is as indexable
as the original; otherwise AcyMailing's own `robots` meta tag `noindex,nofollow` is added.

## Requirements

Joomla 5.4.x or 6.x, PHP 8.1+, AcyMailing 11.1 (written against 11.1.2) in multilingual mode. Without
an installed and enabled AcyMailing the plugin does nothing.

## Installation and activation

Build `plg_system_acymarchive` with its `build.sh` wrapper and install the ZIP through Joomla's normal
extension installer. The shared
[installer conflict and recovery policy](../README.md#installation-safety-and-repeatable-system-checks)
applies: the installer decides by itself, keeps no file copies, recommends a current complete site
backup before the first update attempt and stops on modified or unknown files.

Installation leaves the plugin **disabled**. Enable **System - AcyMailing Archive Translations**;
there is nothing to configure. Then log out and open a translated newsletter from the archive in each
site language.

### Help

The plugin's edit screen has a **Help** tab (de-DE, en-GB, fr-FR), the first tab after Joomla's own
**Plugin** tab, which points to it with a note. It explains the gap, the exact rule, how the takeover
works, the setup, which data the plugin reads and what to do if a translation still answers 404.

### Distribution and updates

The approved update channel uses this repository's GitHub raw update feed and version-specific
GitHub Release ZIPs. The manifest registers
`https://raw.githubusercontent.com/Advans-IT-Solutions-GmbH/Joomla/main/plg_system_acymarchive/updates/update.xml`.
Joomla's updater therefore discloses the fetching server's public IP address and normal HTTP
metadata to GitHub. No site content is uploaded through this channel.

`release-system-acymarchive.yml` prepares a human-reviewed release PR and generates the version files
and update feed. The first feed is created by that workflow; until the first release is prepared and
published, the registered feed is not yet available. `publish-system-acymarchive.yml` publishes only
the verified merged release commit, using `system-acymarchive-v*` tags and a
`plg_system_acymarchive_<version>.zip` asset with the shared publication safeguards.

## Updating

Install the newer ZIP over the existing plugin or use Joomla Update. An update keeps the enabled
state. After an **AcyMailing** update, open a translated newsletter once as a visitor: the plugin
mirrors the rendering steps of `ArchiveController::view()` 11.1, so a changed AcyMailing view needs a
check (see [Limits](#limits)).

## Uninstall

Uninstalling removes the plugin and its update server. The log
`administrator/logs/plg_system_acymarchive.php`, if one was written, stays.

## Data and privacy

The plugin reads `#__acym_mail` (`id`, `parent_id`, `language`, `type`) and `#__acym_campaign`
(`visible`, `active`, `sent`, `sending_params`); to render it uses AcyMailing's own classes, which read the
archived copy in `#__acym_mail_archive` and run AcyMailing's content add-ons as for the original. It loads the mail as a test load, so unlike a normal `MailerHelper::load()` no
archived copy is written to `#__acym_mail_archive`. It writes no AcyMailing data, changes no campaign, list or subscriber, sends
nothing and stores nothing. After a read error the request is left to AcyMailing; after a render error
the guest gets a plain 404 from `com_ajax`. Both are logged to `plg_system_acymarchive.php` (exception
class, and code for render errors) only while Joomla's debug mode is on, so a guest repeating a failing
request cannot grow the log.

## Limits

- The rendering mirrors `ArchiveController::view()` of AcyMailing 11.1 after its check. If a later
  AcyMailing version changes that view, the translation page may differ from the original page until
  the plugin is adjusted. If the AcyMailing classes it uses are missing, the request answers 404.
- Only the guest case without a subscriber key is covered. A subscriber who opens a translation from
  a link with `userid` gets AcyMailing's own decision, unchanged, even when the key is stale.
- The page is served through `com_ajax`, so the template sees `option=com_ajax` (for example the body
  class `option-com_ajax` in Cassiopeia). CSS that targets AcyMailing's archive page by component class
  does not apply to translation pages.
- If rendering fails, the guest gets a plain 404 answer from `com_ajax` (not the site's error page).
- SEF addresses work as AcyMailing routes them (`/component/acym/archive/<id>-<alias>`), because the
  plugin reads the variables after Joomla's router.

## Tests

- `tests/Unit/ArchiveTranslationTest.php` (PHPUnit, `composer test:unit`): request resolution like
  AcyMailing's front entry (SEF and non-SEF variables, `view`/`layout` fallbacks, default task,
  case of the controller and task, other controllers and tasks, missing, zero, negative,
  non-numeric, overlong and array ids, subscriber keys, other document formats, logged-in users) and
  the visibility rule (published, hidden, inactive, unsent, missing flags, two campaigns of which one
  is not public, no campaign, a mail with its own campaign, a missing parent row, a mail that is its
  own parent, an empty language, an A/B test version in the parent's language, a parent campaign
  with an A/B test or unreadable sending parameters, a type other than the parent's).
- `tests/scripts/` (native Joomla 5.4 and 6.x installation, `run-tests.sh all`): installation leaves the
  plugin disabled and creates no AcyMailing table; against a synthetic stand-in for AcyMailing (its
  mail, campaign and archive tables, an enabled `com_acym` row, a front entry that answers like the archive view and the
  AcyMailing functions the takeover uses) the decisions of `onAfterRoute` for the main cases above (the unit tests cover the rest),
  logged-in users, a direct `com_ajax` call, and real guest pages over HTTP with the plugin disabled
  (404) and enabled (200 with the translated subject, visitor replacements, the `view` layout, the
  indexing header, the full template, the popup answer, the original still served by AcyMailing,
  404 for every refused case and manipulated request); the shared help-page suite; uninstall and
  reinstall.

## Multi-Language Support

Exactly de-DE, en-GB and fr-FR are shipped; de-DE uses Swiss High German. Another locale requires a
repository-wide maintainer decision.

## License

GPL-3.0-or-later; see [LICENSE.txt](LICENSE.txt). AcyMailing is a product of its own vendor and is
not shipped with the plugin; the rendering steps the plugin follows are listed in
[THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).
