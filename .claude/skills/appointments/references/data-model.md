# Data model

All tables use the `#__` prefix. All timestamps are `DATETIME` in **UTC**, named with the `_utc`
suffix so a wrong value is visible in a code review. `utf8mb4_unicode_ci`, InnoDB.

The schema below is the target. It lives in `sql/install.mysql.utf8.sql`, and every later change
gets `sql/updates/mysql/<version>.sql`. Never alter a shipped install file to change an existing
installation. There is no `sql/uninstall.mysql.utf8.sql`: the tables are kept on uninstall unless the option
«Appointments data» (tab «Before uninstalling», `uninstall_data_action`) is «Delete all Appointments data», and then `script.php` (`uninstall()`) drops the
tables listed in `APPOINTMENT_TABLES`. A new table must be added to that list.

## `#__appointments_hosts`

One row per host, keyed by the Joomla user id, created on demand the first time a host is given an
event type or receives a booking. It exists because two things need a row that is unique per host,
and neither a schedule nor an event type is one: a host may own several schedules, and an event
type's `host_user_id` is not required to be the owner of its schedule.

| Column | Type | Notes |
|---|---|---|
| `user_id` | `INT UNSIGNED NOT NULL` | primary key, the Joomla user id |
| `feed_token` | `CHAR(67) NOT NULL` | `h1:` plus HMAC-SHA256 (hex) of `host:<user_id>:<token>` (token of 32 random bytes), never the token (`FeedToken`), **no default** |
| `created_utc`, `modified_utc` | `DATETIME NOT NULL` | |

Unique `feed_token`.

Its two jobs:

1. **The lock target of the booking transaction.** A booking selects its host's row `FOR UPDATE`
   before it validates and inserts, so two submissions for one host are serialised. See
   `references/architecture.md`, section "Concurrency".
2. **The token of the host's combined feed.** `references/calendar-and-ics.md` requires a feed per
   event type and one per host, each independently rotatable, so the host feed cannot borrow or
   derive the token of one of the host's event types.

## `#__appointments_eventtypes`

The bookable thing.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `asset_id` | `INT UNSIGNED NOT NULL DEFAULT 0` | Joomla ACL |
| `title` | `VARCHAR(255) NOT NULL` | |
| `alias` | `VARCHAR(255) NOT NULL` | unique, used in the URL |
| `description` | `MEDIUMTEXT` | rich text |
| `duration_minutes` | `SMALLINT UNSIGNED NOT NULL` | |
| `slot_step_minutes` | `SMALLINT UNSIGNED NOT NULL` | grid the start times sit on |
| `buffer_before_minutes` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `buffer_after_minutes` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `min_notice_minutes` | `INT UNSIGNED NOT NULL DEFAULT 0` | |
| `horizon_days` | `SMALLINT UNSIGNED NOT NULL DEFAULT 30` | 0 means use `horizon_start_utc`/`horizon_end_utc` |
| `horizon_start_utc`, `horizon_end_utc` | `DATETIME NULL` | fixed range alternative |
| `max_per_day`, `max_per_week` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | 0 = unlimited |
| `schedule_id` | `INT UNSIGNED NOT NULL` | → `#__appointments_schedules` |
| `host_user_id` | `INT UNSIGNED NOT NULL` | Joomla user who hosts and is notified |
| `location_type` | `VARCHAR(32) NOT NULL` | see `references/scope.md` |
| `location_text` | `TEXT` | address or instructions for the non-conference types |
| `conference_provider` | `VARCHAR(64) NULL` | adapter name, null = none |
| `conference_params` | `JSON NULL` | per-event-type adapter settings |
| `requires_approval` | `TINYINT(1) NOT NULL DEFAULT 0` | |
| `retention_days` | `SMALLINT UNSIGNED NULL` | null = use the component default |
| `colour` | `VARCHAR(7)` | |
| `info_layout` | `VARCHAR(16)` | Information column of the booking page: `logo` (default, also after the 1.3.0 migration), `person` or `event` (event details only, no logo and no photo); any other value renders as `logo` |
| `info_logo`, `info_photo` | `VARCHAR(2048)` | Media-field values of the logo and the person's photo; empty shows no image |
| `info_name`, `info_role` | `VARCHAR(255)` | Person layout: name and optional role, escaped on output |
| `info_title` | `VARCHAR(16)` | Place of the event type title: `card` (default, also after the 1.3.0 migration, in the information column) or `above` (one `h1` above the card); any other value is refused on save and renders as `card` |
| `access` | `INT UNSIGNED NOT NULL` | Joomla view level |
| `language` | `CHAR(7) NOT NULL DEFAULT '*'` | |
| `published` | `TINYINT(1) NOT NULL DEFAULT 1` | |
| `ordering` | `INT NOT NULL DEFAULT 0` | |
| `feed_token` | `CHAR(67) NOT NULL` | `h1:` plus HMAC-SHA256 (hex) of `event:<id>:<token>` (token of 32 random bytes), never the token (`FeedToken`), **no default**: a default of `''` would give the first row inserted by a forgetful code path an empty bearer credential, and the unique index would only catch the second one |
| `created_utc`, `modified_utc` | `DATETIME NOT NULL` | |
| `checked_out`, `checked_out_time` | Joomla standard | |

Indexes: unique `alias`, unique `feed_token`, index `(published, access, language)`.

The mandatory `schedule_id` has no default and a foreign key with `ON DELETE RESTRICT`.
Schedule deletion locks the parent rows before checking assignments; the foreign key also protects
against an insert or reassignment that waits until deletion commits. The registered `1.0.0.sql`
baseline migration upgrades installations created before schema tracking existed. Updates with
missing schedule references are refused explicitly, without deleting or remapping event types.

## `#__appointments_schedules`

A named weekly pattern, reusable across event types.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `title` | `VARCHAR(255) NOT NULL` | |
| `timezone` | `VARCHAR(64) NOT NULL` | IANA name, e.g. `Europe/Zurich` |
| `owner_user_id` | `INT UNSIGNED NOT NULL` | |
| `published` | `TINYINT(1) NOT NULL DEFAULT 1` | |
| `created_utc`, `modified_utc` | `DATETIME NOT NULL` | |

## `#__appointments_schedule_rules`

One row per interval. A weekday with no row is unavailable.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `schedule_id` | `INT UNSIGNED NOT NULL` | |
| `weekday` | `TINYINT UNSIGNED NULL` | 1 = Monday … 7 = Sunday, per ISO-8601. Null when `specific_date` is set. |
| `specific_date` | `DATE NULL` | a date-specific override |
| `start_time`, `end_time` | `TIME NOT NULL` | **local to the schedule's time zone**, never UTC |
| `is_unavailable` | `TINYINT(1) NOT NULL DEFAULT 0` | a date-specific "closed all day" row |

Index `(schedule_id, weekday)`, index `(schedule_id, specific_date)`.

A `specific_date` row replaces the weekly rows for that date entirely. If a date has only an
`is_unavailable` row, the day is closed.

## `#__appointments_blocked`

Absences, independent of event types.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `user_id` | `INT UNSIGNED NOT NULL` | whose time is blocked |
| `title` | `VARCHAR(255)` | internal only, never shown publicly |
| `start_utc`, `end_utc` | `DATETIME NOT NULL` | |
| `created_utc` | `DATETIME NOT NULL` | |

Index `(user_id, start_utc, end_utc)`.

## `#__appointments_bookings`

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `uid` | `CHAR(64) NOT NULL` | the iCalendar `UID`, stable for the booking's whole life |
| `sequence` | `INT UNSIGNED NOT NULL DEFAULT 0` | iCalendar `SEQUENCE`, incremented on every change |
| `eventtype_id` | `INT UNSIGNED NOT NULL` | |
| `host_user_id` | `INT UNSIGNED NOT NULL` | copied at booking time |
| `start_utc`, `end_utc` | `DATETIME NOT NULL` | the meeting itself, buffers excluded |
| `state` | `TINYINT NOT NULL` | 0 pending, 1 confirmed, 2 cancelled. 0 and 1 both hold the slot, see `references/scope.md`, "Booking lifecycle" |
| `invitee_name` | `VARCHAR(255)` | full name "first last", nullable after anonymisation; what the calendar `CN`, the host notice and `{invitee_name}` use |
| `invitee_first_name`, `invitee_last_name` | `VARCHAR(255) NULL` | the two required form fields (127 characters each, so the full name fits `invitee_name`); added in 1.3.0, which derives them from `invitee_name` for existing rows (last word = last name, a single word = first name with an empty last name, anonymised rows stay NULL); erased together with `invitee_name` |
| `invitee_email` | `VARCHAR(255)` | |
| `invitee_phone` | `VARCHAR(64)` | |
| `invitee_timezone` | `VARCHAR(64)` | what they saw, for the e-mail |
| `invitee_language` | `CHAR(7)` | language captured with the booking; mail delivery independently resolves each recipient's account language, else the site default |
| `guest_emails` | `TEXT` | newline separated, at most the component option `max_guests` (0–50, default 10) addresses; a guest is matched exactly per line, never by substring |
| `custom_fields` | `JSON` | answers, keyed by field id |
| `attribution` | `MEDIUMTEXT NULL` | the origin of the booking (`Helper\Attribution`): JSON with first visit, landing URL, IP address of the first page view and of the booking, first and last touch (time, page, referrer, whitelisted `utm_*` and click-ID parameters), page views, booking page, Accept-Language, User-Agent with device, browser and OS. Sealed like the other personal fields (`BookingData::COLUMNS`) and erased with them (`Anonymiser::ERASED_FIELDS`). Shown in full to the host only, in the administrator and the CSV export; the booking list and the first origin line show the channel derived from it (`Attribution::channelName()`, never stored); host mails and the host's calendar entry get only the channel and the campaign name (`Attribution::text()`). Added by `script.php` on update (`ensureAttribution()`) |
| `consent_utc` | `DATETIME NULL` | set only in the consent mode of the booking form (`consent_mode = consent`): when the person consented; kept on anonymisation (proof, no data of the person) |
| `consent_version` | `CHAR(64) NULL` | sha256 hex of mode, language tag and the exact plain label text (`ConsentMode::version()`); kept on anonymisation |
| `conference_provider` | `VARCHAR(64) NULL` | |
| `conference_url` | `TEXT NULL` | |
| `conference_room` | `VARCHAR(255) NULL` | identifier for teardown |
| `conference_state` | `VARCHAR(16) NULL` | null = no conference, `ok`, `failed` |
| `conference_error` | `VARCHAR(255) NULL` | the short diagnostic shown next to the retry action; never a credential, a token or a URL |
| `cancel_reason` | `TEXT NULL` | |
| `cancelled_version_utc` | `DATETIME NULL` | the `modified_utc` a cancellation replaced; reschedule and cancel links of that version report the cancellation instead of a 404. Added by `script.php` on update |
| `reminder_sent_utc` | `JSON NULL` | which offsets already went out |
| `anonymised_utc` | `DATETIME NULL` | set when the personal fields are erased |
| `created_utc`, `modified_utc` | `DATETIME NOT NULL` | |

Indexes:
- Unique `uid`.
- **Unique `(eventtype_id, start_utc, state_active)`** where `state_active` is a generated column
  that is `1` for `state IN (0,1)` and `NULL` otherwise. MySQL and MariaDB ignore `NULL` in a unique
  index, so cancelled bookings do not block the slot while active ones do. The column is `STORED`,
  not `VIRTUAL`, because support for indexing a virtual generated column differs between MySQL and
  MariaDB versions. This index covers the identical slot of one event type and nothing else: do not
  replace it with a PHP-side check, and do not present it as the whole concurrency guarantee.
  Overlapping intervals and the per-host caps are held by the lock described in
  `references/architecture.md`, section "Concurrency".
- Index `(host_user_id, start_utc)`, index `(invitee_email)`, index `(state, start_utc)`. The first
  one is what the overlap check inside the locked transaction reads.

There is deliberately **no `asset_id`** on this table. A booking inherits the permissions of its
event type; see `references/scope.md`, "Administration". Adding one later would mean an `#__assets`
row per booking, an extra insert in the hot path and an orphan asset after every erasure.

There is deliberately **no IP address column**. Since 1.6.0 the IP address of the first page view
and of the booking is part of the encrypted `attribution` record (owner decision: complete campaign
evaluation per booking), so it is sealed and erased with the other personal fields and never
readable in the table. The anti-bot timing check persists nothing, and the rate limiter keeps only a
keyed hash in `#__appointments_ratelimit` with a one-day retention.

## `#__appointments_campaign_stats`

The campaign statistics without personal data (`Service\CampaignStats`): primary key `id`,
`booking_id` (unique), then the day of booking (UTC), `eventtype_id`, `eventtype_title` (at booking time),
`utm_source`, `utm_medium`, `utm_campaign`, `referrer_host` (each at most 100 characters, from the
last touch, else the first, binary collation so case variants stay separate campaigns, a value that
looks like an e-mail address or a telephone number, also encoded, stored as `(redacted)`: `Attribution::campaignValue()`) and `state`. No name, address, URL, click ID, IP address or device.
Written in the booking's own transaction (create, state change), only for bookings with a
record of their origin. The erasure (also the delete mode) moves the row in its own transaction into
`#__appointments_campaign_totals` (`CampaignStats::erased()`) and deletes it. The export adds both
per day, event type and campaign. Created by `script.php` on update.

## `#__appointments_campaign_totals`

The counts of erased bookings: `day`, `eventtype_id`, `eventtype_title`, `utm_source`, `utm_medium`,
`utm_campaign`, `referrer_host` (binary collation), `state` (after the erasure) and `bookings` (the
number). Primary key over all columns but the title and the number, `ON DUPLICATE KEY UPDATE`
adds one. No booking ID, no row ID: nothing per booking. `script.php` moves rows of a test build
without booking link from the statistics into this table.

### Rescheduling updates the row

**A reschedule changes this row; it never inserts a successor.** The times change, `sequence` is
raised, `modified_utc` is touched, `uid` and `id` stay. There is no "rescheduled away" state and no
chain to a previous booking, because both would contradict the calendar contract:

- `references/calendar-and-ics.md` requires one `UID` for the whole life of a booking, so that a
  mail client replaces the entry instead of creating a second one. A successor row would need the
  same `uid`, which the unique index on `uid` refuses, and a new `uid` would produce exactly the
  duplicate entry the contract exists to prevent.
- The subscription feed serves one `VEVENT` per active booking. Two rows with one `UID` in one
  `VCALENDAR` are not valid iCalendar.

The unique slot index does the rest without extra code: moving a booking onto a slot that another
active booking already holds makes the `UPDATE` fail with a duplicate key, which the reschedule page
presents as "this time was just taken", exactly like a new booking. Touching `modified_utc` also
invalidates every signed link that was issued before the change, which is the behaviour
`references/architecture.md` asks for.

The previous time of a booking is not kept. Keeping it would mean keeping a second copy of a
personal appointment for no shipped feature, and the retention and erasure paths would have to erase
it too.

## `#__appointments_fields`

Custom booking form fields per event type.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `eventtype_id` | `INT UNSIGNED NOT NULL` | |
| `type` | `VARCHAR(32) NOT NULL` | `text`, `textarea`, `number`, `tel`, `email`, `url`, `radio`, `checkboxes`, `checkbox`, `date` |
| `label`, `description` | `VARCHAR(255)` / `TEXT` | |
| `options` | `JSON NULL` | for the choice types |
| `max_length` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | most characters of a `text`/`textarea` answer, 0 = the type limit (255/8000, `BookingInput::maxLength()`); added by `script.php` on update |
| `prefill_key` | `VARCHAR(16) NOT NULL DEFAULT ''` | value of the prefill link (address fragment of the booking page) a `text`/`textarea` field takes: `company`, `title` or `''`; one field per value and event type (`FieldTable::check()` for the form, `store()` and `publish()` under a lock on the event type row for saves at the same moment and for fields taken out of the trash), other types are reset to `''`; added by `script.php` on update |
| `required` | `TINYINT(1) NOT NULL DEFAULT 0` | |
| `ordering` | `INT NOT NULL DEFAULT 0` | |
| `published` | `TINYINT(1) NOT NULL DEFAULT 1` | |

Labels and descriptions are site content, so they are translated through Joomla's normal content
language handling, not through the component's `.ini` files.

## `#__appointments_templates`

E-mail templates. One row per (event type or site-wide) × purpose × language.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `eventtype_id` | `INT UNSIGNED NOT NULL DEFAULT 0` | `0` = site-wide fallback |
| `purpose` | `VARCHAR(32) NOT NULL` | `confirmation`, `pending`, `approved`, `reschedule`, `cancellation`, `reminder`, `host_notice`, `erasure_notice`, and the guest templates `guest_confirmation`, `guest_pending`, `guest_approved`, `guest_reschedule`, `guest_cancellation`, `guest_reminder` that an additional guest receives instead of the invitee's template (`DefaultTemplates::GUEST`), and the host templates `host_approved`, `host_reschedule`, `host_cancellation`, `host_reminder` (`DefaultTemplates::HOST`, with `host_notice` for confirmation and pending), the mails without ICS to the users of a target calendar `calendar_booked`, `calendar_approved`, `calendar_rescheduled`, `calendar_cancelled`, `calendar_reminder`, `calendar_busy`, `calendar_busy_moved`, `calendar_free` (`DefaultTemplates::CALENDAR_KEYS`, `CalendarNotice`), and the internet calendar mails (`DefaultTemplates::TEAM_KEYS`) |
| `language` | `CHAR(7) NOT NULL` | |
| `subject` | `VARCHAR(255) NOT NULL` | |
| `body` | `MEDIUMTEXT NOT NULL` | |
| `published` | `TINYINT(1) NOT NULL DEFAULT 1` | |

Unique `(eventtype_id, purpose, language)`.

The site-wide scope uses the sentinel `0` and not `NULL`: MySQL and MariaDB ignore `NULL` in a
unique index, so a nullable column would allow two site-wide rows for the same purpose and
language, and the fallback lookup would silently pick one of them. The booking table uses the same
property deliberately, in the opposite direction, for `state_active`.

## `#__appointments_audit`

Deletion evidence. **Contains no data of an invitee.** A test asserts the exact column set.
`actor_user_id` is the one operator identifier it keeps, for the `admin` path only; see
`references/privacy-and-deletion.md`, section "What the audit table is, and what it is not".

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `booking_id` | `INT UNSIGNED NOT NULL` | may point at a deleted row |
| `action` | `VARCHAR(32) NOT NULL` | `anonymise`, `delete`, `remove_guest` (one guest address taken out of a booking's guest list) |
| `path` | `VARCHAR(32) NOT NULL` | `self_service`, `privacy_request`, `retention`, `admin`; `remove_guest` uses `self_service` (guest link) or `privacy_request` |
| `actor_user_id` | `INT UNSIGNED NULL` | set only for `admin` |
| `occurred_utc` | `DATETIME NOT NULL` | |

## `#__appointments_ratelimit`

Short-lived counters for the public endpoints.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | |
| `bucket` | `VARCHAR(64) NOT NULL` | endpoint plus hashed IP |
| `window_utc` | `DATETIME NOT NULL` | |
| `hits` | `INT UNSIGNED NOT NULL DEFAULT 0` | |

Unique `(bucket, window_utc)`. The retention task deletes rows older than one day. The IP is
hashed with a key from `KeyProvider`, so the table is not a log of visitors.

## Internet calendars

The tables of the internet calendars (calendars, grants, keys, devices, invitations, objects, log) and
`#__appointments_eventtypes.calendar_id` are specified in `references/team-calendars.md`, section 4,
and in the header comments of the install file.

## Server key

`KeyProvider` derives one key per purpose from a root:
`hash_hmac('sha256', 'com_appointments:' . $purpose, $root, true)`. `SignedLink` (invitee links,
`signed-link`), the guest removal links (`guest-link`) and the rate-limit hash each get their own
key, so a key that signs a link can never verify a rate-limit bucket, and an invitee link can never
verify as a guest link or the other way round. `KeyProvider::fromApplication()` is the only way to the
provider; nothing else reads the site secret. The one exception is `PrivacyOperationLock`, whose lock
name is shared with `plg_system_privacyrequests` and protects nothing stored.

The root is a random key of the component's own (from 1.12.0):

- **Key file** `administrator/components/com_appointments-data/server-key.php` (`ServerKeyFile`), or the
  absolute path in the `configuration.php` property `appointments_key_file`: a PHP guard line that also ends the PHP code (`__halt_compiler()`), then JSON with the
  roots under random identifiers and `adopted` (data has been sealed with a key of this file) and a checksum per root, so an altered root is refused as
  damaged instead of opening nothing. Mode 0600,
  owner of the website also when written by root on the command line.
- **`#__appointments_server_key`**, at most one row (`id` 1): `active` names the root in use, `former` the root of an
  unfinished change (the site secret is copied into the file for it), `team` the root the purposes `team-*` still use.
  Identifiers only. The row commits together with the data sealed under it, which a file cannot.
- The drivers of Joomla ignore a failed commit, so `ServerKeyChange::confirm()` reads the row again before the file changes.
- `adopted` is set right after the commit, not before: before it, an interruption would lock out an installation
  whose data still opens with the previous key. A request that finds a row and a file without the mark sets it.
  The same step drops keys the row does not name (a removal that failed); until it can, the system checks name them.
- Row and file are two reads. A mismatch only counts when the row, read again with the shared lock, is still the
  same (`ServerKey::settled()`): a change may have ended in between.
- Joomla caches the component options, so the Jitsi secret in them can be sealed with a former key: a change empties
  that cache, and `ConferenceService` reads the stored option when the cached one does not open.
- **No row and no adopted file**: the installation derives from the Joomla site secret, as up to 1.11.
- **Every other combination** (file missing, damaged or of another database, adopted file without a row)
  throws `ServerKeyException` with a language key. Never fall back, never create a key there: with one
  deleted row or file an attacker, or a half restored backup, would otherwise choose the key.

Not in the component parameters: Joomla's Options screen drops a parameter its form does not declare and would
print a declared one into its HTML, and the database must not hold the key to its own data.

Change (`ServerKeyChange`): `start()` saves the file first, then in one transaction locks all host rows
(the first lock of every booking writer), writes the state row, and only then reads and moves bookings,
Close credentials and deliveries, privacy records and options, and compares. `catchUp()` moves stragglers,
`finish()` drops the former root. The state row is the lock between writers and a change:
`ServerKey::refresh()` reads it `LOCK IN SHARE MODE`, so a change waits for every writer that has sealed
something and not committed yet, and a writer that comes during the change waits and then gets the new key.
Lock order: hosts, state row, everything else. The options are stored by Joomla after the field has
sealed its value, so `JwtsecretField::filter()` holds the named lock of a change (`ServerKey::hold()`)
until the request ends. The reminders move only the booking they are about to send (`catchUpBooking()`); one whose
addresses do not open counts as failed and is never marked as sent. Only Super Users start and finish a change.
Rules for new code:

- A new column or table sealed or signed with a server key must be added to `ServerKeyChange` (move,
  `catchUp()` and `verifyAll()`), or a change loses it.
- Code that seals or signs a stored value does so inside a transaction, calls `ServerKey::refresh()` there first
  (after the host lock, before any other lock) and does not keep a provider from before it. A service that was
  given its provider uses `ServerKey::latest()`.
- Work that reads sealed rows, calls other systems and then changes the same rows cannot be one transaction: it runs in
  `ServerKey::holding()`, which keeps a change out with the named lock (removal of personal data, `PrivacyCleanup`).
- Code that reads sealed rows without such a transaction (a page, a feed, an export) loads them and takes
  `BookingData::fromApplication()` in one `ServerKey::reading()`, batch by batch. A provider from before the
  read can be the former one, and lenient opening would show the new rows with empty fields. Inside a transaction
  with an older view it hands out the key of that view, so open the rows with what the callback was given.
- Whatever authorises a change of stored data is verified after that `refresh()`, with the provider in use then
  (`BookingStore::links()`): the verifier a controller passes in may hold the former key.
- A row in one of these tables that holds nothing sealed (`rememberCopy()`, request 0) must be passed over by the
  change, not refused.
- The team tables are bound to user passwords as well, so they are never moved: they keep their root (`team`).
  Their first rows (recovery key, user key) are refused when a change finished since the request began.

`KeyProvider` takes the root as a constructor argument, not the application, so it is a pure class
and is unit tested without a Joomla bootstrap.
