---
name: appointments
description: Development plan and domain knowledge for com_appointments, the self-hosted Joomla scheduling component that replaces a hosted scheduling service. Use when implementing, reviewing or releasing com_appointments, its booking flow, availability engine, calendar feeds, e-mail delivery or video-conferencing links.
triggers:
  - appointments
  - com_appointments
  - booking
  - scheduling
  - availability
  - time slot
  - ICS
  - iCalendar
  - calendar feed
  - video conferencing
  - jitsi
  - meet
  - CalDAV
  - internet calendar
  - app password
references:
  - references/scope.md
  - references/architecture.md
  - references/data-model.md
  - references/calendar-and-ics.md
  - references/conferencing.md
  - references/privacy-and-deletion.md
  - references/implementation-plan.md
  - references/testing.md
  - references/team-calendars.md
---

# com_appointments — Self-hosted scheduling for Joomla

## What this is

`com_appointments` is a Joomla component that lets a site operator publish bookable time slots on
their own website. A visitor picks a date and a time, fills in a short form and receives a
confirmation e-mail with an attached calendar entry. The site owner receives the same entry and can
subscribe to a per-event-type calendar feed from their desktop mail client.

It replaces a hosted scheduling service. Everything runs on the operator's own Joomla server:
availability rules, slot calculation, booking storage, e-mail delivery, iCalendar generation and the
video-conference link. **No third-party scheduling service, no external API, no account at any
provider is required or contacted.** This is the defining constraint of the project, not a
preference — see `references/architecture.md`, section "Self-hosted by design".

## Non-negotiable constraints

Mail defaults for every booking and internet-calendar purpose ship in de-DE, en-GB and fr-FR.
Use each recipient's account language, otherwise the site default, including additional guests
without an account; never inherit a booking/request language. HTML uses the same translated text.
See the component README, "Email templates", and the repository-wide language conventions.

1. **No external service calls for the core booking flow.** No cloud calendar API, no hosted
   scheduling backend, no analytics, no remote font or script. The component must work on a server
   with all outbound traffic blocked, except for the optional conferencing adapters that are
   explicitly opt-in, and the optional direct CRM delivery worker described in the component
   README, "Optional direct Close transfer". CRM delivery is off by default, has no external
   origin/credential default, and never requires a cloud calendar or changes the booking core.
   It routes per event type through profiles (one Close organisation each), only creates and
   updates, and never deletes in Close. It never merges leads or renames them: it fills every empty
   field of a found lead and contact the form has a value for (e-mail address and telephone number only
   while the contact's list is empty, a differing one is only named in the note), writes new form answers
   and a new title into their fields,
   fills origin and campaign fields only while empty, adds a contact to the lead of a known company domain and,
   when configured, creates a review task only when a present value was replaced or kept (never for new leads or mere fills). The API key is entered per event type by `core.admin`
   only, stored sealed with the server key and never rendered or logged. The profile's
   environment variable remains the fallback. Website erasure and privacy requests drop only the local
   link and never wait for Close; Close data subject requests are handled in Close.
2. **The component owns the calendar.** It does not read a user's existing mailbox or calendar to
   detect conflicts. Conflicts are prevented by the component's own availability rules, its own
   bookings and its own blocked periods. Anything else is a later, opt-in extension.
3. **Every e-mail to the invitee and the guests carries the iCalendar entry**, as an attachment, for
   every state change: confirmation, reschedule and cancellation. So does the host's mail while the
   event type has no target calendar in use. With one, the host and every user of the target
   calendar get a mail without attachment (the entry arrives through the synchronisation). See
   `references/calendar-and-ics.md` and `references/team-calendars.md`, section 12.
4. **An invitee can get their data deleted without an account**, from a link in the e-mail they
   already hold, and through Joomla's own data subject request workflow. See
   `references/privacy-and-deletion.md`. This is a shipped feature, not a manual database task for
   the operator.
   Formal Core retries retain minimal encrypted, still-linkable cleanup references
   until actual teardown/rebuild succeeds; the bundled content guard independently
   blocks premature Core Complete. Never equate an empty retry with completed erasure.
5. **Joomla 5.4 and 6, like every other extension in this repository.** No platform special case,
   no change to the shared infrastructure. See `references/architecture.md`, section "Platform".
6. **GPL-3.0-or-later**, published in this public repository, usable by any Joomla operator. No
   hardcoded reference to any particular installation's domain, branding, texts or server names.
   Anything site-specific is a component parameter or a per-event-type field. The same rule applies
   to these files: they describe the component, never a deployment of it.

## Where to start

| Question | File |
|---|---|
| What exactly is in scope, and what is deliberately not? | `references/scope.md` |
| How is the component structured, which Joomla APIs are used? | `references/architecture.md` |
| Which tables, which columns, which indexes? | `references/data-model.md` |
| How are slots computed, how is the ICS built, how is the feed secured? | `references/calendar-and-ics.md` |
| How does a booking get a conference link? | `references/conferencing.md` |
| How does a person get their data deleted? | `references/privacy-and-deletion.md` |
| In which order is this built, and what is the acceptance criterion per stage? | `references/implementation-plan.md` |
| How is it tested, which CI workflows are added? | `references/testing.md` |
| Internet calendars: CalDAV, encryption, grants, devices, clean-up, the end of the token feeds? | `references/team-calendars.md` |

## Repository conventions that apply

Read `.claude/skills/joomla-extensions/SKILL.md` and its references first. They are binding and are
not repeated here. The points most easily missed on a new component:

- `LICENSE.txt` must be declared in the manifest `<files>` list of **both** the administrator and
  the site part, and the file must exist at both source paths. `php shared/tests/requirements-check.php com_appointments`
  checks this.
- Never edit `VERSION`, the manifest `<version>` or `updates/update.xml` by hand. The release
  workflow owns them.
- Conventional Commits with the scope `appointments`.
- Language files for `de-DE`, `en-GB` and `fr-FR`. German is Swiss High German, so `ss` and never `ß`,
  and `z.B.` without a space (the language lint reports `z. B.` in `de-DE`).
- If a mail ever goes through `MailTemplate`, construct it with mailer, language factory and database
  (Joomla 6.2 deprecation, `joomla-extensions/references/conventions.md`, section PHP).
- README in English.

`com_dmarcreports` is the most recent component in this repository and the structural reference for
everything that is not booking-specific: directory layout, `build.sh`, `build.env`, `script.php`,
`services/provider.php`, the three CI workflows, the test harness and the skill layout. Copy its
shape, do not reinvent it.

Delivery: the component, its dashboard module and its six plugins ship only inside the package
`pkg_appointments` (asset `pkg_appointments_<version>.zip`, tag prefix `appointments-v` unchanged,
one version for all parts). The package script (`pkg_appointments/script.php`) owns what spans the
parts: the file review with Appointments Recovery, first enablement of plugins and publication of the
module, the Close task, the update channel, the takeover of a standalone installation up to 1.6.0.
`com_appointments/script.php` keeps only what the component needs and refuses to install outside the
package. Details: `pkg_appointments/README.md` and skill `joomla-extensions`, conventions «Packaging».

## Navigation

Every view must retain a usable route within its branch and back to its parent or overview, including
empty lists, disabled features and recoverable errors. Use the existing toolbar links and
Save & Close / Cancel actions; leaving administrator edit forms must release their checkout.
Authorisation takes precedence: never expose administrator links or another person's signed
booking capabilities to a public visitor. Deliberate 403/404 privacy boundaries stay intact.
Joomla component options use the native Close action, not a global navigation plugin.
Test branch navigation in Edge and Firefox, light and dark, at 375, 768, 1024, 1280, 1440, 1600
and 1920 pixels; record actual PASS/FAIL cases and screenshots rather than assuming coverage.

## swiss made software label

This extension carries the swiss made software label. Logo, link and origin claims follow the
section "swiss made software label" in the skill `joomla-extensions` and `/AGENTS.md`, section
"Label swiss made software". The rules on external services (house rule) are in the same sections.

Reschedule page: `tmpl/manage/default_reschedule.php` reuses the booking page partials (`tmpl/eventtype/default_picker`/`default_zone`) through `Manage\HtmlView` and `Manage\RawView`; keep the two in step. Admin `bookings.delete` hard-deletes with an audit row and sends the `cancellation` mail (invitee + host, no links) for upcoming, not yet cancelled bookings.

Prefill link: `booking.js` (`makePrefill`) reads the visitor's details only from the address fragment, removes it at once with `history.replaceState`, keeps the values per tab and event type (`data-appointments-eventtype`) in session storage and fills only empty visible text fields of step 2; `company`/`title` go to the field whose `prefill_key` names them. Never move it to the query: the fragment is what keeps the details out of the server, its logs and the attribution. Details: component README, «Prefill link». The one exception is the mark of a caller's link in Close, `utm_source=close&utm_medium=caller`, which belongs in the query (channel `caller`, `Attribution::origin()`) and carries no personal data. A new channel needs an entry in `Attribution::CHANNELS` and `CHANNEL_TEXTS`; a Close choices field without that choice skips the value and never blocks a transfer.
