# Architecture

## Self-hosted by design

The component must work on a Joomla server whose outbound internet access is blocked. That rules
out, for the booking core: hosted scheduling backends, cloud calendar APIs, remote fonts, CDN-hosted
scripts, map tiles, avatar services, error reporting services and analytics. Every asset ships in
the package.

Deliberate exceptions exist, all inert until an operator configures/enables them:

- A conferencing adapter that has to call a provider (see `references/conferencing.md`).
- The optional direct Close delivery worker, independent of the booking/CalDAV paths, with no
  external origin or credential default (component README, "Optional direct Close transfer").
- Joomla's own update server lookup, which is Joomla's behaviour and not the component's.

If a feature cannot be built without a third-party call, it does not go into version 1. Record it in
`references/scope.md` under "Explicitly out of scope" instead of building it.

## Platform

The component targets the same platform range as every other extension in this repository. It is
not a special case, and the shared infrastructure is not touched for it.

- **Joomla 5.4 and 6.** `script.php` declares `$minimumJoomla = '5.4'`, the manifest and
  `updates/update.xml` declare `targetplatform` `(5\.[4-9]|6\.[0-9])`.
- **PHP 8.1 minimum.** No language feature newer than PHP 8.1 is used.
- The database layer switches at runtime:
  `method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true)`, exactly as
  `.claude/skills/joomla-extensions/references/conventions.md` prescribes. `createQuery()` is not
  declared on `DatabaseInterface` in Joomla 5.4, and `getQuery(true)` is deprecated in Joomla 6, so
  both branches are needed and the static deprecation scan only accepts `getQuery(true)` behind
  this check.
- `php shared/tests/requirements-check.php com_appointments` therefore passes with the repository's
  standard constants, unchanged.

## Component layout

Mirror `com_dmarcreports`, with the addition of a site part.

```
com_appointments/
├── README.md                      # user-facing documentation, English
├── LICENSE.txt                    # unmodified GPL-3.0 text, identical to the repository root
├── VERSION                        # release workflow owns this
├── build.env                      # EXTENSION_NAME, VERSION, EXTENSION_TYPE
├── build.sh                       # thin wrapper delegating to shared/build/build.sh
├── script.php                     # install / update / uninstall
├── appointments.xml               # manifest
├── composer.json
├── phpunit.xml
├── administrator/
│   ├── components/com_appointments/
│   │   ├── access.xml
│   │   ├── LICENSE.txt
│   │   ├── forms/                 # eventtype.xml, schedule.xml, booking.xml, blockedperiod.xml, field.xml
│   │   ├── services/provider.php
│   │   ├── sql/                   # install / uninstall / updates per version
│   │   ├── src/
│   │   │   ├── Controller/
│   │   │   ├── Extension/AppointmentsComponent.php
│   │   │   ├── Field/             # custom form fields (weekly schedule editor, timezone, event type and schedule pickers)
│   │   │   ├── Helper/            # the domain logic, see below
│   │   │   ├── Model/
│   │   │   ├── Table/
│   │   │   └── View/
│   │   └── tmpl/
│   └── language/{de-DE,en-GB,fr-FR}/
├── components/com_appointments/   # site part
│   ├── LICENSE.txt
│   ├── services/provider.php
│   ├── src/
│   │   ├── Controller/            # BookingController, FeedController, IcsController
│   │   ├── Model/                 # EventtypeModel, EventtypesModel, BookingModel, SlotsModel
│   │   ├── Service/Router.php     # SEF router, see "Routing" below
│   │   └── View/
│   └── tmpl/
├── language/{de-DE,en-GB,fr-FR}/  # site language files
├── media/com_appointments/        # css, js, joomla.asset.json — all local
├── updates/update.xml             # release workflow owns this
└── tests/
```

Namespace: `Advans\Component\Appointments` with the `Administrator` and `Site` sub-namespaces, as
Joomla expects.

## Routing

The site router (`Site\Service\Router`, a `RouterView` with Joomla's `MenuRules` and
`StandardRules`, registered through `RouterFactory` in the service provider) registers only the
three menu views, `eventtypes`, `eventtype` (key `id`, segment = alias of a published event type)
and `mycalendars`. There are no `NomenuRules`: `/component/appointments/<view>/…` is a 404. Menu
items in a content language and in "All" are both found by `MenuRules`. The confirmation page, the signed manage
pages, the tasks and the feed keep their query string. The signed links in e-mails are built
non-SEF from the public site URL, without the router, because the reminder task runs on the CLI;
they must keep resolving unchanged. The "Book an appointment" menu item picks its event type with
the component's `Eventtypelist` field, never with a raw-query `sql` field.

These pages are no menu views, so they carry an explicit `Itemid` as their frame, otherwise Joomla
frames them with the default (home) menu item. `Administrator\Helper\ManageMenuItem` picks it from
the database (also on the CLI): the event type's "Book an appointment" item, else an "Event types"
item, in the reader's language before "All", published and open to guests. The signature does not
cover the `Itemid`. The controller looks it up only after the signature is verified. The way back
(`Site\Helper\BackLink`) is hidden on a one-event-type menu item unless its "Navigation" options
show it.

**Only what a menu item opens.** `Site\Dispatcher\Dispatcher` checks every request with
`Administrator\Helper\MenuViews::allows()` before a controller runs. The list, a booking page and
«My calendars» open only through the active menu item of their own type, with its event type,
layout and format (`format=raw` only for the booking page's date-and-time part); an "Event types"
item also opens the booking pages of the event types it lists. `booking`, `manage` and
`activation` need no menu item (session, signature, token) and open as HTML only, except
`format=raw` for `manage`: the date-and-time part of the reschedule page (`Manage\RawView`),
which answers only a valid reschedule link and refuses every other action with 404. Tasks are an explicit list
(`MenuViews::TASKS`); every other task, including the inherited `display` task of each controller
and the default task an unknown task falls back to, is refused. Refusals are
`RouteNotFoundException` (404, `JERROR_PAGE_NOT_FOUND`), like an unknown address. A new view,
layout or task is unreachable until it is added there; mails link «My calendars» with
`MenuViews::itemFor()`. Suites open the pages through menu items (`tests/scripts/appointments-menu.php`).

## Domain logic lives in helpers, not in models

Models talk to the database and to Joomla. The rules live in plain, injectable classes under
`administrator/.../src/Helper/`, with no Joomla dependency beyond value objects, so they can be unit
tested without a Joomla bootstrap. This is the single most important structural decision: the slot
engine is where the bugs will be, and it has to be testable in isolation.

| Class | Responsibility |
|---|---|
| `SlotEngine` | Given a schedule, overrides, blocked periods, existing bookings, event-type rules and a date range, return the bookable start times. Pure function of its inputs. No database access. |
| `AvailabilityWindow` | A half-open interval `[start, end)` in UTC, with the operations the engine needs: overlap, subtract, merge. |
| `ScheduleResolver` | Turn a weekly schedule plus date-specific overrides into concrete windows for a date range, in the schedule's time zone, applying DST correctly. |
| `BookingGuard` | Re-validate a slot at submission time inside the locked transaction: still in the future, still within the horizon and the minimum notice, no overlap with another booking of any event type of the same host once buffers are applied, still within the daily and weekly caps. See "Concurrency". |
| `IcsWriter` | Build RFC 5545 output for a booking and for a feed. See `references/calendar-and-ics.md`. |
| `KeyProvider` | Derive one key per purpose from the server key. See `references/data-model.md`, section "Server key". |
| `ServerKeyFile` | Read and write the key file: random keys under random identifiers, mode 0600, atomic, read back. A damaged or unreadable file never looks absent. |
| `Service\ServerKey` | Decide which key is in use (file plus `#__appointments_server_key`) and refuse every state that does not fit. `refresh()` after a lock that may have waited for a change. |
| `Service\ServerKeyChange` | Move all data to a new key in one transaction, and finish the transition. Only an administrator starts it. |
| `FeedToken` | Create, verify and rotate the per-feed token; stores only its keyed digest, constant-time comparison. |
| `SignedLink` | Create and verify the reschedule, cancel and erasure links. The action is part of the signature, so a cancel link is rejected for an erasure. |
| `MailComposer` | Render a template with booking placeholders, in the recipient's language, and attach the ICS. |
| `ConferenceManager` | Resolve the configured provider and ask it for a link. See `references/conferencing.md`. |

## Time handling

This is the second place bugs will come from. The rules are absolute:

- **Everything is stored in UTC**, in `DATETIME` columns, with no exception.
- Every conversion goes through `DateTimeImmutable` with an explicit `DateTimeZone`. Never
  `date()`, never `strtotime()`, never the server's default zone.
- The schedule's time zone is the authority for what "Tuesday 14:00" means. The visitor's displayed
  zone is presentation only and never changes what is stored.
- DST: a weekly window is resolved per concrete date in the schedule's zone, so the day a country
  changes clocks produces the right windows automatically. A window that falls into a skipped hour
  produces no slot; a window in a repeated hour produces the slots once, using the first occurrence.
  Both cases need a unit test with a fixed, named zone (`Europe/Zurich`).
- The booking horizon counts calendar days in the schedule's zone, not 24-hour periods.

## Concurrency

Two visitors can submit at the same moment. There are two different collisions, and they need two
different mechanisms. Stating only the first one would be a false guarantee.

**The identical slot of one event type** is held by the database:

- A unique index on `(eventtype_id, start_utc, state_active)`, where `state_active` is a generated
  column that is `1` for `state IN (0,1)` and `NULL` otherwise. Both servers ignore `NULL` in a
  unique index, so a cancelled booking frees the slot again while a pending or confirmed one blocks
  it. The second insert fails in the database, with no help from PHP. The same index also catches a
  reschedule onto a slot that was taken in the meantime, because a reschedule updates the booking
  in place (see `references/data-model.md`, section "Rescheduling updates the row").
- A failed unique insert is caught and presented as "this time was just taken", with the slot list
  reloaded. It is never presented as a server error.

**Overlapping intervals**, which the unique index cannot see, are held by a lock. They arise as
soon as the duration exceeds the slot step, as soon as a buffer is configured, and whenever one
host serves more than one event type: two different `start_utc` values, or two different event
types, can still describe meetings that overlap or that break the daily or weekly cap.

- Every booking insert runs inside a transaction that first takes a row-level lock on the host, by
  selecting the host's row in `#__appointments_hosts` `FOR UPDATE`. Two submissions for the same
  host are therefore serialised, and the second one sees the first one's booking. The lock target is
  that row and nothing else: a schedule row will not do, because a host may own several schedules
  and an event type's host is not required to be the owner of its schedule, so two submissions could
  lock two different rows and both pass. The row is created on demand before the lock is taken.
- Inside that transaction `BookingGuard` re-validates the slot against the engine: still in the
  future, still within the horizon and the minimum notice, no overlap with another booking of any
  event type of this host once buffers are applied, and still within the daily and weekly caps.
- A booking that fails the guard gets the same friendly response as a lost unique insert.

The lock is per host, not global, so two hosts never wait for each other. Stage 5 implements it and
its concurrency test fires two simultaneous submissions for one slot and, separately, two
simultaneous submissions for two overlapping slots of one host, across two event types that use
**different schedules** — the case that proves the lock is on the host and not on a schedule.

## Security

- Every state-changing request validates `Session::checkToken()`. The public booking form included.
- The reschedule, cancel **and erasure** links carry an HMAC over booking id, action and the
  booking's current `modified` timestamp, keyed by `KeyProvider` (see `references/data-model.md`,
  section "Server key"). All three actions use the same contract, so the deletion link is never
  built with a separate or weaker mechanism. Changing the booking invalidates older links
  automatically, and a link for one action is rejected for another.
- Feed URLs carry a 32-byte random token, compared in constant time, rotatable per feed from the
  administrator interface. A rotated token invalidates the old URL immediately.
- All output escaped. All queries through `quoteName()` and `quote()` or bound parameters.
- No secret is ever written to a log, a URL in an e-mail body, or an error message.
- Rate limiting on the public booking endpoint and on the feed endpoint, counted per IPv4 address
  or per IPv6 /64 (`RateLimiter::subject()`, the grouping of the sign-in lock-out) in a small
  table with a short retention, so a blocked feed URL cannot be brute forced.
- Every public page that renders session data (entries of a refused submission, form tokens, signed
  links) calls `NoPageCache::apply()`: «System - Page Cache» ignores the browser cache headers.

## What an installation adds on top

Nothing in the component. Site-specific text, branding, the conference server address and the
schedule are all settings. If something cannot be expressed as a setting, that is a defect in the
component, not a reason to hardcode it.
