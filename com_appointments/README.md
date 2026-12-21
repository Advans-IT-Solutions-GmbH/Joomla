# Appointments (com_appointments)

**Installation and updates:** see the [shared installer conflict and recovery policy](../README.md#installation-safety-and-repeatable-system-checks).

[![Build & Test](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/appointments.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/appointments.yml)
[![Release](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-appointments.yml/badge.svg)](https://github.com/Advans-IT-Solutions-GmbH/Joomla/actions/workflows/release-appointments.yml)
[![Joomla 5.4+](https://img.shields.io/badge/Joomla-5.4%2B-blue.svg)](https://www.joomla.org/)
[![Joomla 6](https://img.shields.io/badge/Joomla-6.x-blue.svg)](https://www.joomla.org/)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-purple.svg)](https://www.php.net/)

Self-hosted appointment scheduling for Joomla. The site operator publishes bookable time slots, a
visitor picks a date and a time, and the confirmation e-mail carries the calendar entry as an
attachment so it lands in a locally installed mail client.

## Description

Everything runs on the operator's own server: availability rules, slot calculation, booking storage,
e-mail delivery, iCalendar generation and the conference link. **No third-party scheduling service
is required or contacted**, and the component works on a server whose outbound internet access is
blocked.

> **Status: released.** Appointments is published as the package `pkg_appointments` in the
> repository's [releases](https://github.com/Advans-IT-Solutions-GmbH/Joomla/releases) (tag prefix
> `appointments-v`). The source on `main` can contain changes that are not yet in the newest
> release; they reach a release only through the repository's reviewed release workflow.

## Optional direct Close transfer

Close transfer is **disabled by default**, has no API origin or credential default, and is separate
from the booking and self-hosted CalDAV paths. Installing or updating this component does not
configure Close, change an existing scheduling integration, subscribe anyone to marketing, connect a
cloud calendar or send historical bookings. Only bookings **created after activation** are enrolled.

### What is created in Close

The transfer reproduces what Close's own Calendly integration does with its "Create Contacts"
option, using only API features that every Close plan offers:

- **Existing person:** the invitee is looked for in three steps, each only when the step before found
  nothing: (1) the exact e-mail address, not the domain; (2) the telephone number in E.164 form (Close
  search on the contacts' phone numbers, compared again in E.164 form); (3) the contact's first and
  last name **together with** the company, the answer of the field configured as Lead name, matched
  against the Lead's name; both exactly, ignoring case and spacing. The name step is bounded per
  booking: one page of search results (100 contacts) and the company of at most 10 Leads; when Close
  has more contacts with that name, or they belong to more Leads, the step does not ask further: a new
  Lead is created with its own rule `ambiguous_name_limit`, the Note says that the
  company could not be checked for every contact with that name, and the Leads read are named as
  possible duplicates (those of the company, when one was found among them). A name alone never matches: the
  same name exists in different companies. Exactly one match in a step reuses that Contact and its
  Lead: every **empty** field the form has a value for is filled, and mapped answers follow their own
  rule (below). The title ("Contact title" answer) is a form answer too: it fills an empty title, and
  a different new one (ignoring case and spacing) replaces it. The invitee's e-mail address and
  telephone number are written only while the Contact's list is **empty** (type `office`). Close
  replaces the whole list it receives (`PUT /api/v1/contact/{id}/` with `emails` or `phones`), so a
  list with present entries is never sent, nor one the Contact as read does not carry: a present
  address or number is never replaced or joined by another. When the form's address or number differs
  from all present ones (addresses compared in lower case, numbers in E.164 form), the Note names it as
  «field: differs from «…», not applied «…»», without a review task. The Contact's name never changes. Several matches in a step never block the transfer: a new Lead is created as
  below, and its Note lists the matching Lead IDs as possible duplicates (at most ten). Without a
  telephone number, a name or a company answer the step is skipped. The searches send only these
  values, which a new Lead would carry anyway; nothing beyond the configured answers leaves the site.
  The Note always says how the booking was assigned ("Assigned by") together with the e-mail address
  and telephone number the invitee used. The delivery table keeps the rule and the candidate Lead
  IDs (`match_rule`, `match_candidates`) and the ID of the review task (`task_id`). For an existing Lead it also keeps,
  sealed with a key derived from the server key for that booking (`changes`), the values of the existing Lead or
  Contact that the form filled (empty → new), replaced or did not change (kept, or a differing e-mail address or
  telephone number not applied), each with the form value, for
  the Note and the review task. This is booking data; it is erased with the transfer record.
- **Company domain (optional, "Assign new persons by company domain"):** when none of the three steps
  finds a contact, a fourth step looks for contacts with an e-mail address at the invitee's domain.
  Close has no domain search: the worker searches the domain as words and accepts only addresses
  that end in exactly `@<domain>`. If all of them belong to **one** Lead, the invitee becomes a **new
  Contact of that Lead** (`POST /api/v1/contact/`, rule `domain`); the Lead keeps its name. That Lead
  is not the invitee's own record: its mapped fields are only filled where **empty**, form answers
  included, and an answer that differs from the value in Close is not written but named in the review
  task and the Note as «field label: kept «…», not applied «…»». If they
  belong to several Leads, or Close returns more matching contacts than the worker reads (200), a new
  Lead is created and they are named as possible duplicates (rule `ambiguous_domain`). Domains of free mail providers never identify a company: a built-in list
  (among others gmail.com, googlemail.com, bluewin.ch, sunrise.ch, hin.ch, ik.me, icloud.com,
  mail.com, web.de, t-online.de, gmx.\*, outlook.\*, hotmail.\*, live.\*, yahoo.\*, aol.\*, proton.\*,
  protonmail.\*, tuta.\*, zohomail.\*, yandex.\*, posteo.\*, each with its subdomains) plus the profile's own list ("Further free mail domains"). Nothing is ever merged.
- **New person:** a new Lead with one Contact (name, e-mail, phone). The Lead is named like the
  answer of the Lead name field (typically the company), else like the person. Optionally the
  Contact title comes from a field such as the job title, and Lead custom fields from fixed values or
  from answers. Fixed values are set on **new** Leads only; "Lead fields from answers" are set on new
  Leads and fill an existing Lead's fields only while they are **empty** (a present value always
  stays). The newer mappings (below) are set on new Leads and Contacts. On a Contact found by e-mail,
  telephone or name with company, and on its Lead, an empty mapped field is filled and a new non-empty
  form answer replaces the mapped field, an empty one never clears it (a Lead found by company domain
  only: see above). Origin and campaign fields keep
  the first known value and are filled only while **empty**, the funnel value is added. An existing Lead
  keeps its name. Each update sends only those fields in
  dot notation (`custom.cf_…`), never a whole `custom` object. No Opportunity is created.
- **Review task (optional, "Review task for changed values"):** the first transfer of a booking
  creates one Close task on its Lead and Contact (`POST /api/v1/task/`), before the booking's Note
  or Custom Activity, **only when a present value needs a look**: a value of the existing Lead or
  Contact that a new answer (or a new title) replaced, or a value of a Lead found by company domain
  only that was kept although the form differs. A new Lead, and an existing one whose empty fields
  were only filled or whose Contact only has a differing e-mail address or telephone number, get no task;
  their Note names everything. No
  task is created either for a booking that is already cancelled when it is first
  transferred, for a transfer record that already has its Note or Custom Activity (for example a
  booking transferred before the option was switched on) or that already has a task. A record bound
  before the values were recorded counts as needing a look. Text "Check new booking:
  <event type>" in the site's default language, due at once, assigned to the profile's Close user
  (`user_…`, empty: the user of the API key). It lists every value of the existing Lead or Contact
  that a new answer replaced, as «field label: old «…» → new «…»» (long values shortened), every value
  that was kept, with the form value not applied, every empty field the form filled, as «field label:
  empty → new «…»», every differing e-mail address or telephone number, as «field label: differs from
  «…», not applied «…»», or,
  for a record bound before these values were kept, that they can no longer be
  determined. The values are committed, sealed, before the first update is sent, so a failed update
  cannot lose them; the values that need the task are stored first, so a long record never drops them.
  The Note carries the same lines. With the option on, the worker also looks for
  Leads whose name equals the company apart from legal form (AG, GmbH, SA, Sàrl, Ltd, Inc …), case,
  punctuation and spacing when no person and no company domain matched; the Note names them as
  possible duplicates, like the Leads of an ambiguous step. Rescheduling and cancellation update the
  Note, never the task. The last line of the task is the booking UID, as in the Note: it tells the
  task of this booking from every other task on the same Lead and Contact. A task whose creation is
  uncertain is reconciled like a contact (`task_…`), and only a task on the booking's Lead and
  Contact whose text contains that UID as a value of its own is linked; the Note follows only after the task.
- **The booking itself:** one **Note** on that Lead and Contact per booking, with status, start and end
  in the site time zone, event type, name, e-mail, phone, the configured answers with their field
  labels (with "All answers in the note" every answer of the form), campaign, source, the origin of
  the booking (when the profile transfers it: origin channel, referring website, landing page and the
  five campaign parameters, `–` where nothing is known), "new contact created", how the booking was
  assigned, possible duplicates, for an existing Lead the values the form filled, replaced, kept or did not apply
  (the lines of the review task), and the booking UID. Approval, rescheduling and
  cancellation **update the same Note** (cancellation changes its title and status). Notes are written
  in the site's default language.
- **Optional Custom Activity** instead of a Note, only for Close plans that offer custom activities.
  Its fields are single-valued text fields; the worker checks the type's field catalog first. The
  optional fields `matched_by` (`email`, `phone`, `name_company`, `domain`, `none`, `ambiguous_<step>`
  or `ambiguous_name_limit`) and
  `duplicates` carry the assignment.

The Close API has no endpoint to create a Meeting activity; Meetings come from Close's calendar
sync. A synced calendar keeps working independently of this transfer.

### Profiles: one Close organisation per event type

Configure **Options > Close booking transfer**, then add one **profile** per Close organisation or
campaign. Each profile has:

| Setting | Meaning |
|---|---|
| Profile key | Short unique name. Changing it, the origin, the key variable, the delivery mode or the activity type stops updates of records already transferred with the old destination. |
| Event types | New bookings of these event types use this profile. An event type belongs to at most one profile; an event type without a profile is **never transferred**. |
| API origin, key variable | The HTTPS origin and, optionally, the **name** of a server environment variable holding that organisation's API key. The variable applies to the profile's event types that have no key of their own (see below). The key itself is never stored in the options, screenshots or reports. Use one variable per organisation. |
| Expected organisation ID | Optional `orga_…`. Before any personal data is sent, the worker reads the organisation of the configured key (`GET /api/v1/me/`, exactly one organisation required) and binds every transfer record to it. A key of another organisation blocks the affected records, and a configured expected ID that differs blocks the profile. |
| Booking record | Note (all plans) or Custom Activity (plans with custom activities), with its type ID, field mapping and answer mapping. |
| Answers in the note | Comma-separated local form field IDs whose answers the Note lists, together with the answers mapped in "Form answers in lead and contact fields" and in "Lead fields from answers". With "All answers in the note" the Note lists every answer of the form instead. Answers mapped in "Form answers in lead and contact fields", "Lead fields from answers", "Lead name" and "Contact title" also go into those Close fields, and a Custom Activity carries the answers of its answer mapping. No other answer is transferred. Guests, conference links, cancellation reasons, consent records and capability links are never sent. |
| Campaign, source | Fixed texts written into every Note or Activity of the profile. |
| Lead name, contact title | Comma-separated form field IDs, for example the company field of each event type. The first non-empty answer is used. On an existing Contact a new title replaces the present one, like a mapped answer. |
| Lead fields from answers, fixed lead fields | JSON objects `{"<field ID>": "cf_…"}` and `{"cf_…": "<text>"}`. Every Lead field is fetched before any personal data, including the e-mail search, is sent; an unknown field blocks the transfer. Multi-value fields receive all selected options. Fixed values go to new Leads only; answers also fill the empty fields of an existing Lead. |
| Transfer origin of the booking, campaign visit, lead field per parameter, origin channel, referring website and landing page | Off by default. See [Campaign parameters of the booking's origin](#campaign-parameters-of-the-bookings-origin). |
| Form answers in lead and contact fields | Optional JSON object, see [Form answers in Close fields](#form-answers-in-close-fields). |
| All answers in the note | Off by default. On: the Note lists every answer of the booking form with its field label, not only the selected and mapped ones. |
| Assign new persons by company domain, further free mail domains | Off by default. See "Company domain" above. |
| Review task for changed values, Close user for the task | Off by default. See "Review task" above. |
| Funnel lead field, funnel value | Optional, empty by default. A fixed text of the profile (for example `Campaign \| Landing page`) for one Lead custom field, given by its `cf_…` ID or exact name like the campaign fields; typically a choices field with multiple selection that tells several funnels apart within one organisation. Before the booking's first Note the worker reads the Lead (new or existing) and **adds** the value: a multiple-selection field keeps every value the Lead has and gains this one when it is missing, through Close's add operation (`PUT` with only `"custom.cf_….add": "<value>"`, the list itself is never sent, so a value another writer adds at the same moment stays); a single-value field is set only while it is empty. Nothing is replaced or removed. The value must already be a choice of the field in Close. If Close refuses it, the refusal is logged (`com_appointments`, with the profile key, booking ID and HTTP code) and the booking is transferred without it; a temporary failure retries. Both or neither must be set, and the field cannot also be a campaign field, a fixed lead field or an answer field. |

**Field definitions are never written.** The transfer reads Lead field definitions and the field
catalog, and writes Lead **values** only. It never creates or changes a custom field or its choices:
narrowing a choices list in Close removes the dropped value from every Lead. Add a new funnel value as
a choice in Close first.

### Form answers in Close fields

The profile option **Form answers in lead and contact fields** maps each local form field ID to a
Close custom field, so every answer becomes filterable in Close:

```json
{
  "12": "cf_AbC123",
  "13": {"field": "Employees", "values": {"up to 10": "1-10", "11 to 50": "11-50"}},
  "14": {"field": "cf_DeF456", "values": {"Training": "Schulung"}},
  "15": {"field": "Job title in own words", "object": "contact"}
}
```

- A plain value is a **Lead** field, by `cf_…` ID or exact name (resolved like the campaign fields).
  `"object": "contact"` makes it a **Contact** field of the booking person (name resolved through
  `GET /api/v1/custom_field/contact/`).
- `values` maps each answer to the exact choice in Close; an answer without a mapping is sent as
  given. A multi-value field receives every selected answer. A value that is no choice of a choices
  field is **left out** of the field and logged (`com_appointments`, profile key, booking ID and
  field ID, never the value); the booking is transferred and its Note keeps the answer. The same
  holds for an answer of "Lead fields from answers".
- New Leads and Contacts receive the values. On a Contact found by e-mail, telephone or name with
  company, and on its Lead, an **empty field is filled** and a **new, non-empty answer replaces** the value in Close (the person's
  latest statement); an empty answer never clears a value, and an unchanged answer writes nothing. A
  Lead found by company domain only is filled where empty; a differing answer goes into the review
  task and the Note as not applied. Fields of different event types may share one
  Close field (the first answered question wins). A form field cannot also be in "Lead fields from
  answers", and an answer field cannot be an origin, campaign, funnel or fixed field.
- Every mapped field is read before any personal data is sent; an unknown field blocks the transfer
  (`lead_field` or `contact_field`).

### Campaign parameters of the booking's origin

With **Transfer origin of the booking** (option key `utm_transfer`, formerly "Transfer campaign
parameters") switched on in a profile, and the component option **Origin of bookings**
(`attribution_capture`, see [Origin of bookings](#origin-of-bookings-campaign-attribution)) on, each
booking carries its own origin to Close:

- **Which values:** `utm_source`, `utm_medium`, `utm_campaign`, `utm_content` and `utm_term` of the
  **last** campaign visit, or of the **first** one when **Campaign visit** is set so. When that visit
  carries none of the five, the other visit is used. All five always come from the same visit, never
  mixed. From the same visit come the **origin channel**, the **referring website** (its domain only,
  without `www.`) and the **landing page** (its path only, never the query). Nothing else of the
  origin leaves the website: no `utm_id`, click ID, full URL, query, IP address, browser language,
  device or User-Agent. Each value is cut to 255 characters, and a value that looks like an e-mail
  address or a telephone number is sent as `(redacted)`, the same rule as the campaign statistics.
  The rule also holds for an encoded address or number (`%40` for `@`, percent-encoded digits,
  encoded twice, character references): the value is decoded for the check, and one that is still
  encoded after five layers is redacted too. A campaign value, landing page or referrer too long to
  be stored whole (2048 characters) is checked whole before it is cut and stored as `(redacted)`
  when it carries one, so the cut never keeps the start of an address or number.
- **Origin channel:** `email` (a campaign whose source or medium names e-mail or newsletter, a
  Mailchimp ID, or a webmail referrer), `google` (a Google referrer, a Google click ID or source),
  `bing`, `linkedin` (also `lnkd.in` and the LinkedIn click ID), `other_website` (any other referring
  site), `direct` (a visit without referrer or campaign; its landing page is the first page of the
  visit) and `unknown` (no origin record, or a campaign link, that is any `utm_` parameter or click
  ID, that none of these rules recognises and that came without a referring site, such as
  `utm_source=messe` from a flyer, `utm_campaign` alone or `fbclid` alone) and `caller` (a caller
  opened the booking page in Close: the link carries `utm_source=close&utm_medium=caller`, or the
  referrer is `app.close.com`, see [Booking link for callers in Close](#booking-link-for-callers-in-close)). The lead field receives the value set
  for the channel in "Values of the origin channels" (JSON, for example
  `{"google": "Google search", "unknown": "Not determinable"}`), else the channel's name in the
  site's default language. An unknown origin is set on new Leads only. A choices field that has no
  such choice (for example after an update added the channel `caller`) never blocks the transfer: the
  value is left out and logged, and the Note names the channel all the same. Add the choice in Close
  or map the channel to an existing one.
- **Note:** the booking Note lists origin channel, referring website, landing page and the five
  campaign values ("UTM source", "UTM medium", …), also on an existing Lead, so the origin of every
  single booking stays visible in Close. A value that is not known is shown as `–`. The Custom
  Activity mode does not carry them.
- **Lead fields:** each parameter can be mapped to its own Lead custom field, entered as its ID
  `cf_…` or as its exact name as Close shows it (for example a text field "Marketing UTM Source";
  case and spacing are ignored). A name is resolved through the Lead field catalog
  (`GET /api/v1/custom_field/lead/`), which needs no right beyond reading one field. A name that
  matches no field or several fields blocks the transfer before any personal data is sent, like an
  unknown `cf_…` ID. A **new** Lead receives the mapped values. On an **existing** Lead (one exact
  match, see above), the worker reads the Lead and fills only the mapped fields that are still
  **empty** (`PUT /api/v1/lead/{id}/` with just those fields), so the first known origin of a Lead is
  never overwritten. The same update carries the form answers mapped to Lead fields (answers mapped
  to Contact fields go into an update of the Contact), and they follow their own rule
  (see [Form answers in Close fields](#form-answers-in-close-fields)): on a Contact found by e-mail,
  telephone or name with company, and on its Lead, an empty field is filled and a new non-empty
  answer replaces the value, an empty one never clears it; a Lead found by company domain only is
  filled where empty. The funnel value is added (see the profile table above), the empty "Lead fields
  from answers" are filled, the title follows the answers, and a Contact without e-mail address or
  telephone number gets the invitee's (see "Existing person" above). Nothing else of an existing Lead or Contact is
  changed. The Close API has no
  conditional ("only if empty") update, so the read and the write are two requests sent right after
  each other: a value that another Close user or integration writes into the same field in between
  can be replaced. Give these fields to the website alone, or leave existing Leads to the Note lines.
  A parameter without a mapped field is written into the Note only. A field cannot serve two parameters, or a parameter
  and a fixed value or an answer.
- **Origin fields:** "Lead field for the origin channel", "Lead field for the referring website"
  and "Lead field for the landing page" take a `cf_…` ID or exact name and follow the same rules
  as the campaign fields.
- **Privacy:** Close becomes a recipient of these values together with the contact data. Name Close,
  the origin channel, referring domain, landing page and the five parameters in the site's privacy
  notice before switching this on. Values in Close are
  never deleted by the website (see [Nothing is deleted in Close](#nothing-is-deleted-in-close)).

Each profile has its own **rate-limit pause**: a `429` with `Retry-After` pauses only that
organisation, and its bookings do not occupy the batch of the other profiles. Enable transfer and, separately, the scheduled task
**Appointments: deliver approved bookings to Close**, which is created **disabled**, including on fresh
installations. An invalid configuration never breaks a booking: the booking is recorded for later
routing and the dashboard shows the configuration warning; no call is made until it is fixed.

### API key per booking page

Each event type has a **Close CRM** tab where a component administrator enters the Close API key
for that booking page. Several keys exist side by side, for example two booking pages of one Close
organisation and a third page of another one. The transfer of a booking uses the key of its event
type; without one, it uses the key variable of the profile, so a configuration with variables keeps
working unchanged. Without either, the profile's records block with `credential`.

- **Masked and write-only.** The input is a password field that is always empty. After saving the
  form shows only "Saved" with the last four characters (none for keys shorter than 16 characters),
  never the key. An empty submit keeps the stored key, a new value replaces it, a checkbox deletes it.
  A refused save does not keep the key in the session or show it again; it is entered again.
- **Encrypted at rest.** `#__appointments_close_credentials` holds per event type only a sodium
  secretbox (XSalsa20-Poly1305) with a random nonce, keyed from the server key for this
  purpose and the event type. The options, the event type row, logs, messages, audit rows, the
  privacy export, CSV exports and the Close delivery records never contain the key. HTTP errors from
  Close are recorded as their status code only.
- **Replacing a key** keeps already transferred records deliverable as long as the new key
  authenticates the same Close organisation. A key of another organisation blocks them with
  `organization_changed` before any personal data is sent.
- **Losing the server key** (see "Server key" below; on an installation without a key of its own,
  changing the Joomla site secret) makes every stored key unreadable. The key lookup itself never
  throws: the tab shows that the key must be entered again, and new key lookups use the profile
  variable, if there is one, until then. This covers the API key only. The same secret also
  authenticates the existing Close delivery records and decrypts the stored bookings, so those
  records stop with an integrity or decryption error, and neither the profile variable nor a
  re-entered key restores them. Changing the server key in **System checks** moves all of this to the
  new key and loses nothing.
- **Permission.** Only users with `core.admin` on the component see the tab and can set or delete a
  key, also when they may edit the event type otherwise. Deleting an event type deletes its key.
- **Rights of the key.** A Close API key always carries all rights of the Close user it was created
  for. Close has no keys with limited rights. Create it for a dedicated Close user that serves only
  this transfer, and handle it with care.

### Nothing is deleted in Close

Close is treated as a separate system with its own data protection handling. The component **never
deletes or anonymises anything in Close**, and nothing on the website waits for Close:

- Retention, self-service erasure, administrator erasure and native privacy **Remove** only delete the
  local transfer record (the link to the remote IDs). A booking erased before it was sent is not sent.
  Records already in Close keep their last transferred status, and an uncertain creation of an erased
  booking is no longer followed up from the website; check it in Close if needed. This includes
  campaign parameters a profile transferred into the Note or Lead fields: they stay in Close after the
  booking and its origin record are erased on the website.
- The formal privacy export of the website lists the booking's origin record, not what Close holds;
  a person's data in Close, campaign parameters included, is exported from Close.
- A privacy request is never blocked or left incomplete because of Close.
- **Data subject requests for Close are handled separately in Close** by the operator (access,
  correction, deletion there), using Close's own tools.

### Failures and recovery

The administrator dashboard lists the transfer records of current bookings, 100 per page, with the
profile and a diagnostic code but no payloads or credentials. Failed rechecks rotate behind other due
records; authentication, organisation, mapping and unknown-field errors block visibly (several matching contacts do not block, see above). The
dashboard's safe retry action rechecks blocked records, never uncertain creations. The HTTPS transport
uses verified TLS, no redirect, a bounded response, five-second timeouts and **no transport-level
retry**, and it only issues GET, POST and PUT. A database advisory lock serializes workers on this
installation; booking row locks serialize each send against erasure and rescheduling.

Before a non-idempotent POST, the worker commits an uncertain intent. A timeout, server error, invalid
create response, process crash or local persistence failure after remote success leaves that intent
uncertain. **UID/sequence is correlation, not a remote idempotency guarantee.** Do not blindly resend.
After locating the existing remote object, a component administrator enters its Contact, Note or
Activity ID, or the ID of the review task, on the dashboard: reconciliation only GETs it and checks
the e-mail (Contact), or the Lead, Contact and booking UID (task, Note, Activity), before linking it. A
review task created by a version up to 1.10.1 carries no UID; add the UID shown in the row to its
text in Close before reconciling it. Duplicate prevention across independent installations is not
guaranteed. The retry and reconciliation actions require a POST with a valid Joomla form token and
component `core.admin` permission.

Synthetic coverage without a network or credential: `php tests/close-mock.php` (PDO SQLite, sodium and
mbstring required) runs two and three profiles against local fake Close organisations, including
routing, new and existing contacts, enrichment, updates, rate limits per profile, uncertain creations,
erasure without remote effect and the refusal of DELETE. The installed `close` integration suite
exercises canonical booking mutations, native privacy Remove and a two-process erasure race with
encrypted data and a mock transport on Joomla/MySQL/MariaDB. Neither replaces installed/browser
acceptance or the later setup against the real accounts.
The installed PHP harness defaults to `/var/www/html` and `http://localhost`. An exclusive native
test lane may set `APPOINTMENTS_TEST_ROOT` to its absolute Joomla root and
`APPOINTMENTS_TEST_BASE_URL` to its loopback HTTP(S) origin, including its port. Explicit invalid
values fail instead of falling back. The race child inherits these variables and uses the same
installation/database; no Joomla files or server ports need remapping.

## Requirements

- [Joomla](https://github.com/joomla/joomla-cms) 5.4 or later (5.4.x, 6.x)
- PHP 8.1 or later with the sodium extension (libsodium). The installer refuses without it, because
  bookings are stored encrypted.
- MySQL or MariaDB only. The component ships its schema only for these servers; the installer
  refuses other database servers. The booking table uses a generated column to guarantee that one
  time slot can be held by exactly one booking. PostgreSQL is not supported by this component,
  even though Joomla itself supports it.
- Administrator access for configuration

## Update conflicts and recovery

When an existing Appointments component, bundled-plugin or bundled-module file differs from the package and its
origin cannot be established from the installed-file record or the release hash catalog, the
installer stops before copying files and lists each affected path and its existing and incoming
SHA-256 hashes. Unknown origin does not imply a local edit. Review the operation and file before
proceeding; otherwise, defer the update. The installer does not create, reuse, export, restore or
automatically delete server-side file copies. Copies left by older versions are not changed.

Before any update, take a current, complete site backup and ensure it can be restored independently.
The installer cannot verify that such a backup exists or is restorable. The first update attempt for
each extension displays this recommendation and stops before changing files; repeat the same update
after reviewing it. A package can display the recommendation separately for the package and its
child extensions.

For the Appointments local-transfer option, install `appointments-recovery.zip` (included in the
Appointments release ZIP) before updating. This companion does not change the component, bundled
plugins or booking data. After an update stops, open **Components → Appointments Recovery** and
review the current and incoming hashes for each conflict. For an existing file, download its current
bytes to the administrator's own computer before choosing **Apply update**. The download is a
direct attachment; the plan persists only paths, hashes and review metadata. Removed paths have no
existing bytes to download. A changed destination invalidates its review, and every operation must
be explicitly confirmed.

After the update, an administrator can upload a locally retained file through the Recovery page.
The companion authenticates and authorizes the request, checks the plan, destination, expected hash
and upload, then restores only when the live file is still the exact incoming version or remains
absent. It writes atomically while holding the recovery lock. Uploaded bytes are used for that
request only; no file content is kept on the server between requests. Recovery changes one file and
does not roll back database data or Joomla extension metadata.

The recovery lock protects these operations and the shared V3 installer lock serializes V3
preflight and Joomla's file-copy phase. Neither lock covers unrelated filesystem writers or older
installer runtimes, so avoid overlapping updates and deployments. Review and resolve files manually
when the Recovery option cannot safely act; do not rely on a server-side backup or an approval
bypass.

## Joomla 6 Compatibility

The component resolves its database through `DatabaseInterface`. Queries use `createQuery()` when
the driver provides it and fall back to `getQuery(true)` on Joomla 5.4. No platform-specific
configuration is required.

The event-type editor separates **Details** and **Permissions** with Joomla's standard tabs
(accordions on narrow screens). The permissions widget uses the full card width instead of
the state-field sidebar, so its group navigation and permission table do not overlap the editor
or neighbouring fields. This uses core Joomla layouts without custom colours or typography.
A stylesheet scoped to this form wraps the permission navigation at Atum's small-screen breakpoint
and keeps its stacked permission selectors inside their cells. It also disables smooth scrolling
on this editor page so focus and accordion reflow cannot start competing scroll animations.
The rules widget binds the record's ACL asset through Joomla's standard hidden, `unset`-filtered
asset field; it does not display the component's rules instead of the saved event-type rules.
The [backend pointer regression matrix](../shared/tests/browser/README.md) covers the editor
and the DMARC module editor in Edge and Firefox at seven widths in light and dark mode.

Every administrator page of the component loads `media/com_appointments/css/admin-layout.css`
through the component dispatcher. Atum keeps the page title on one line and lets neither the
header nor the main column beside the sidebar shrink, so a long translated title or a wide table
widened the whole page. The stylesheet lets the title wrap (leaving room for the toolbar toggler
on phones) and lets the main column shrink, so every list table scrolls inside its
`.table-responsive` wrapper instead. Booking detail labels and values wrap unbroken text,
including the calendar UID, inside `.com-appointments-booking-details`.

## Installation

Appointments ships as the Joomla package **`pkg_appointments`** ([`pkg_appointments/`](../pkg_appointments/README.md)):
the component, the dashboard module and the six plugins below are archives inside it and are
installed, updated and uninstalled together. They are not independent downloads, and the
component refuses to be installed on its own.

### From a release

Download `pkg_appointments_<version>.zip` from the repository's
[releases](https://github.com/Advans-IT-Solutions-GmbH/Joomla/releases) under the matching
`appointments-v<version>` tag (the tag prefix is the same as for the standalone component releases
up to 1.6.0). Only the newest release in the Appointments tag family is retained; releases of other
extensions are not Appointments packages.

1. Install the ZIP in Joomla through **System → Install → Extensions**.
2. Open **Components → Appointments**.

Later versions are offered through the package's update channel under **System → Update →
Extensions**.

### Building from source

To evaluate changes on `main` that are not yet released, use a checkout of this repository and Bash
(for example, WSL on Windows) with `rsync`, `zip`, `unzip` and `perl` available. From the
repository root:

```bash
cd pkg_appointments
bash ./build.sh
```

The package build runs the component's own build (`com_appointments/build.sh`), splits it into the
child archives and creates `pkg_appointments_<version>.zip` in `pkg_appointments/`. Such a locally
built package is not a published release and carries the version of the last release; do not change
version files manually. Docker is needed for the integration tests, not for this package build.
Install it like a release package.
### From the standalone component (1.6.0 and earlier)

Releases up to 1.6.0 shipped the component as `com_appointments_<version>.zip`, whose installer
installed the plugins and the module itself. Such a site needs no manual step: the component's own
update channel (`com_appointments/updates/update.xml`) announces the package, so **System → Update
→ Extensions** installs it, and installing the package ZIP by hand does the same. The package takes
over the installed component, module and plugins in place (same extension rows, so all data,
options and enabled states stay), assigns them to the package, replaces their update sites by the
package's own and creates nothing twice. The full-site backup recommendation and the file review
(Appointments Recovery) apply to the whole package. A bundled extension that is installed in a newer
version than the package brings stops the installation before anything changes.

### Bundled plugins

The package installs the following plugins. Initial plugin enablement is separate from task
publication, a Scheduler trigger, calendar activation and effective content access.

| Plugin | Role | First installation |
|---|---|---|
| [`privacy/appointments`](plugins/privacy/appointments/README.md) | Native privacy export/removal and calendar privacy integration | Enabled |
| [`content/appointmentsprivacy`](plugins/content/appointmentsprivacy/README.md) | Independent veto of native removal completion while Appointments reports incomplete | Enabled |
| [`task/appointments`](plugins/task/appointments/README.md) | Booking reminders/retention and calendar-maintenance routines | Enabled; the package creates the required tasks (see [Scheduled tasks](#scheduled-tasks)) |
| [`system/appointmentsdav`](plugins/system/appointmentsdav/README.md) | Local CalDAV endpoint and pre-authentication sign-in guard | Disabled until deliberate setup |
| [`system/appointmentsattribution`](plugins/system/appointmentsattribution/README.md) | Records the origin of a visit in the session for the [origin of bookings](#origin-of-bookings-campaign-attribution) | Enabled, also when an update introduces it |
| [`user/appointments`](plugins/user/appointments/README.md) | Password/key sessions, lockout and account/device cleanup | Disabled until deliberate setup |

The package also installs one administrator module, [`modules/mod_appointments`](#dashboard-module).
Updates preserve existing enabled/disabled states. Start with [Internet calendars](#internet-calendars)
for server prerequisites and deliberate activation, then use [Roles](#roles),
[Devices and app passwords](#devices-and-app-passwords) and
[Privacy requests and retention](#privacy-requests-and-retention) for the applicable administration,
key/grant and data-handling boundaries. Administrative configuration access is not a substitute for
the key/grant requirements of the action being performed.

### Dashboard module

The administrator module **Appointments - Next appointments** (`modules/mod_appointments`) is
installed with the package. On its first installation the package publishes it once at the
position `cpanel` of the Home Dashboard with the title «Next appointments» in the installing
administrator's language; an update leaves position, title, state and settings as they are, and
uninstalling the package removes it with its instances. It shows:

- the next pending or confirmed appointments (setting **Number of appointments**, 1 to 20, default 5),
  with date and time in the site time zone (Global Configuration), the event type and the name of
  the booking person; pending ones are marked «Awaiting approval», each links to its booking;
- the number of bookings made since the user's last visit: the module stores the time of the last
  view of the dashboard per account in `#__user_profiles` (`mod_appointments.lastvisit`), and the
  first view of a session takes that time as its reference for the whole session; on the very first
  visit there is no number; erased bookings are not counted;
- a link into the bookings list.

It follows the bookings list exactly: «Access Administration Interface» on the component and «Edit»
on the event type (the same scope as the list), and only the bookings of those event types.
Everybody else gets no output at all, so the dashboard shows neither the module nor its title. Its
own help is the «Help» tab of the module edit screen. Uninstalling the package also removes the
stored visit times.

## Updating

The package registers its own update site (`pkg_appointments/updates/update.xml`) during installation and moves the component, the module and the plugins onto it. Once releases are published,
later versions will appear under **System → Update → Extensions**. You can also install a newer
ZIP over the existing installation. The update-site registration does not mean that a release is
currently available.

**Before updating to 1.5.0 or later**, set **Public site URL**
(or Joomla's `live_site`). An installation without one sends no more e-mails and takes no more
bookings after the update, until the setting is made (see section "Scheduler, reminders and retention").

**How an update proceeds.** The installer decides by itself and asks for no approval. Before
Joomla copies anything it compares every existing file with the installed-file record and the
released hashes: unchanged files and known release files are replaced, and a modified or
unknown-origin file that the update would replace or remove stops the update before any file is
copied (see [Update conflicts and recovery](#update-conflicts-and-recovery)). The installer keeps
no file backups. Before every update take a current, complete backup of the website (files and
database) that can be restored independently; the first update attempt of each extension stops
once with this recommendation, and the same update is then repeated. An update keeps the
enabled/disabled state of the bundled plugins and the settings of the dashboard module. After
every installation and update it also checks the scheduled tasks the component needs and creates
a missing required task switched on, without ever changing an existing one (see
[Scheduled tasks](#scheduled-tasks)).
## Features

### What is implemented so far

- The component skeleton with its administrator and site part, the full database schema, Joomla
  access control on the component, and the three shipped languages (`de-DE`, `en-GB`, `fr-FR`).
- An administrator dashboard with today's and upcoming active appointments, pending approvals,
  per-event counts and an empty state. Statistics include only the operator's authorised events.
- A public page that lists the bookable event types a visitor is allowed to see.
- **Schedules.** A named weekly pattern with any number of intervals per weekday, in one time zone,
  plus date-specific entries that replace the weekly times of a single date or close it entirely.
  A schedule that an event type still uses cannot be deleted, even during a concurrent assignment:
  a database foreign key enforces the reference. Creating a schedule without
  `core.edit.state` leaves it unpublished; editing its content without that permission preserves
  its existing publication state.
- **Blocked periods.** Time a host is not available, independent of any event type. Entered in the
  operator's own time zone and stored in universal time.
- **The slot engine.** The calculation behind the booking page: it turns a schedule, its overrides,
  the blocked periods and the existing bookings into the bookable start times, honouring duration,
  slot step, buffers, minimum notice, booking horizon and the daily and weekly caps. It handles both
  days a year on which the clocks change: a time that never happened is never offered, and an hour
  that happens twice is offered once. The engine has no clock and no database of its own, which is
  why all of that is covered by unit tests.
- **Event types and custom fields.** Configure the duration, slot grid, buffers, notice, horizon,
  limits, location, host, schedule, publication, access, content language, ordering and retention
  through the administrator. Custom fields support every form type listed below. A text or
  textarea field can have its own **Maximum characters** (0 keeps 255 for text and 8000 for a
  textarea): the booking form limits the field, names the maximum below it and counts down the
  characters left while typing, and the server refuses a longer answer at the field. Each event type
  has its own Joomla permission asset and independently generated feed credential. An event type's
  host cannot change while any booking is retained; create a new event type for a different host.
- **Menu item types.** Publish the list of event types or one event type through Joomla's menu
  manager, in one content language or in *All*, with SEF addresses. A page opens only through a
  menu item of its type: no query parameter switches a menu item to another view or event type,
  and without such a menu item the page answers 404 (see [Reachable addresses](#reachable-addresses)).
  Publication, access and content language are enforced too.
- **Public booking.** A booking page in steps, one at a time, beside an information column of
  the event type: 1. the month calendar, then the times of the chosen day, where the chosen time
  shows its **Next** button; 2. the visitor's details, with the chosen time and a **Back** link in
  the information column; 3. the confirmation with the summary, an `.ics` download and the
  reschedule and cancel links. On a narrow screen the date, the times and the details follow one
  after the other. Every step has its own address (`month`, `day`, `start`), so a reload and the
  browser's back button keep it, and everything works without JavaScript; the bundled booking
  script loads the next step in the background, writes it into the browser history, moves the
  focus and announces the step, and applies the browser's time zone. The form collects first and
  last name (two required fields), the email address, the telephone number for telephone
  appointments, optional guests up to the configured maximum and configured custom fields. A privacy
  notice (optionally an acknowledgement or consent checkbox), a honeypot, a session-bound signed render time and a short-lived keyed rate
  limit protect submission without an external CAPTCHA. If a captcha is selected under **System →
  Global Configuration → Site → Default Captcha**, the details step also shows it (see
  [Spam protection (captcha)](#spam-protection-captcha)).
- **Booking integrity and approval.** Pending and confirmed appointments both hold their slot.
  Submission serialises on the host row, rechecks the exact slot against current availability,
  and retains the database's unique active-slot constraint. The administrator can approve a
  pending appointment or cancel an appointment.

- **Email and calendar invitations.** Confirmations, pending notices, approval and cancellation
  notifications are sent to the invitee, each additional guest and the host through Joomla's
  configured mail transport. Each additional guest receives a guest template of its own with a
  neutral salutation, never one addressed to the booking person. Every message carries exactly one
  invitation: a `text/calendar; method=REQUEST` (or `CANCEL`) part inside `multipart/alternative`,
  next to the text and the HTML part, which is the form Outlook, Gmail and Apple Mail present as an
  invitation ("Accept", "Add to calendar"). There is no `.ics` attachment besides it: a second copy
  showed up in Outlook as a second `invite.ics` and a calendar attachment is only a file to open. The
  confirmation page keeps its `.ics` download. UTC calendar entries retain their UID and increase their
  sequence on changes, so an update replaces the entry and a cancellation removes it.
  The invitee's invitation is organised by the host. The host's own copy is organised by the address
  of **Options → Organiser of the host's calendar entries** (`calendar_organizer_email`), else by
  Joomla's «From email», with «From name», and names the host as attendee without a requested reply
  (`RSVP=FALSE`): a mail client shows an invitation from its own address as «you are the organiser»
  and offers no way to add it. An address equal to the host's own (case-insensitive) does not count.
  When neither address differs from the host's, the host's copy is published (`METHOD:PUBLISH`)
  instead, a cancellation then does not remove it in every calendar, and **System checks** warn with
  the number of such hosts. `METHOD:PUBLISH` is only that fallback, because
  clients do not reliably remove a published entry on cancellation; with `REQUEST`/`CANCEL` and no
  requested reply, accepting adds the entry without a mail to the sender. The host's copy describes
  the booking completely: name, address, telephone, guests, the visitor's time and every answer.
  The invitee's invitation carries the event's own description only.
  Notification failure never discards a saved booking: the page explicitly reports the mail problem.
  The mails follow the site's mail templates setting (com_mails): with «Mail Format» set to HTML or
  «HTML and plain text», the text is sent as HTML in the site's mail layout, including a template
  override such as `mytemplate:mailtemplate`, with links clickable and the text as alternative part.
  The reschedule, cancel, erase and meeting links show their label as link text in the HTML part, so a
  long signed URL cannot widen the mail. In the plain-text part the links the component adds itself stand
  as full URLs, each on a line of its own.
  On a site with plain-text mails the HTML alternative is the same text as escaped paragraphs without
  a layout, because PHPMailer writes the invitation only into a message with an HTML alternative. For
  the same reason these mails do not embed the logo of the mail layout as an inline part.
  If the layout is switched off or cannot be rendered, the HTML part is still the text as escaped
  paragraphs (never bare text) and the plain-text alternative is kept.

- **Signed appointment management and erasure.** Only the primary invitee receives the no-login
  reschedule, cancellation and erasure capabilities, including in reminders. The host receives
  calendar invitations without these bearer links. Each additional guest receives only a signed
  link of their own that removes their address from the booking and changes nothing else. Rescheduling updates the existing
  booking and UID under the host lock; it cannot take an
  overlapping slot from another event type. Cancellation releases the slot. Erasure clears all
  contact data, guests, answers, free text and conference metadata in one transaction, optionally
  deleting the row entirely. A future appointment triggers only a host cancellation with no former
  invitee data. The administrator can erase selected bookings with event-specific permission.

- **Scheduled reminders and retention.** The bundled task plugin offers separate reminder and
  retention routines. Confirmed appointments receive calendar reminders at configurable offsets;
  completed offsets are recorded without changing the booking's signed-link revision. Booking,
  audit and keyed rate-limit retention are bounded and can be rerun safely.

- **Calendar subscriptions and export.** Each host and event type has an independently rotatable
  bearer credential. Subscription responses support conditional requests, private caching and
  bounded history; booking-list ICS exports respect the event type's edit permission.

- **Opt-in video conferencing.** Self-hosted Jitsi, a generic room URL and a fixed room work without
  remote API requests. Event-specific overrides, separate host/guest JWT links, persistent failure
  diagnostics and an administrator retry action preserve a saved booking even if provisioning fails.

- **Booking administration.** Filter by event, status and UTC date range, search invitee full,
  first or last name and email, sort by start, last name, event type or status, choose the number
  per page and clear all filters in one step, export a filtered CSV, inspect details and custom
  answers, and reschedule using the same locked lifecycle. System checks report platform, mail configuration, Scheduler and audit health.

- **Joomla privacy integration.** The bundled privacy plugin exports readable booking records and
  removes matching records through Joomla's formal data-subject workflow. An address that is an
  additional guest of someone else's booking is exported and removed as a guest only.
  Email ownership is exact after Unicode case normalisation; accent-insensitive database collations
  cannot expose another person's booking. The minimal accountability audit is excluded from exports.

## Configuration

Open **Components → Appointments → Options → Permissions** to configure the component's Joomla
ACL. Event types, custom fields, schedules and blocked periods are configured from the dashboard.

### Options reference

**Components → Appointments → Options** has the tabs General, Close booking transfer, Video
conferencing, Internet calendars, Help, Permissions and Before uninstalling, and a read-only
**System check** tab (installation checks, required scheduled tasks, Scheduler trigger). The same
list, in the same words, is on the component's help page, section «All options». Event types,
schedules and fields have their own settings in their edit screens, each with a field help.

**General**

| Option | What it does | Default |
|---|---|---|
| Privacy notice on the booking form | Notice only (no checkbox), confirm acknowledgement (checkbox, nothing stored) or ask for consent (checkbox, stores time and wording version with the booking) | Notice only |
| Booking data information | Text that explains which personal data is collected and why; stands with the privacy notice and does not replace it | Empty |
| Privacy notice menu item, Section anchor of the menu item, Privacy notice URL | Where the privacy notice links to. The menu item takes precedence over the URL; the anchor (without `#`) is used only with a menu item; the URL may be relative | None, empty, empty |
| Preselected calling code | Calling code preselected in telephone fields, digits only | Empty (the visitor chooses) |
| Calling code choice | The visitor chooses the calling code, or only numbers with the preselected code are accepted (only with a valid code above) | The visitor chooses |
| Maximum number of additional guests | Additional e-mail addresses a booking person may enter, 0 to 50; 0 removes the guest field | 10 |
| On erasure | Keep an anonymised slot, or delete the booking entirely; both remove linked calendar copies | Keep an anonymised slot |
| Origin of bookings | Stores with each booking how the visitor reached the site (see [Origin of bookings](#origin-of-bookings-campaign-attribution)); switch on only after the privacy notice names it | Off |
| Reminder offsets (minutes) | Comma-separated minutes before a confirmed appointment, each 1 to 525600; empty switches reminders off; needs the task *Appointments: reminders* | `1440,60` |
| Public site URL | Canonical site root used for every link in e-mails; required, without it (and without `live_site`) no e-mail is sent and no booking is taken | Empty |
| Organiser of the host's calendar entries | Address named as organiser in the invitation to the host; must not belong to any host | Empty (Joomla's From email) |
| Booking retention (days) | Whole days 0 to 65535 after the end of an appointment before the retention task erases the booking; an event type can override it; 0 means at the next run, not unlimited | 365 |
| Erasure-audit retention (years) | Whole years 1 to 100 before the retention task deletes erasure records | 3 |
| Legal reason to block formal removal | Plain text; a non-empty reason blocks matching Joomla privacy removal requests and does not change self-service erasure or retention | Empty |

**Close booking transfer** (details: [Optional direct Close transfer](#optional-direct-close-transfer))

| Option | What it does | Default |
|---|---|---|
| Enabled | Switches the transfer on; needs a profile and the enabled scheduled task | Off |
| Close profiles (up to 20) | Per profile: Profile key, Event types (each event type belongs to at most one profile), Approved HTTPS API origin (no path), Server environment variable containing the API key (optional, only its name is stored), Expected organisation ID (optional) | No profile |
| Per profile: booking record | Booking record in Close (note on the lead, or custom activity with its type ID, JSON field mapping and JSON answers mapping), Answers in the booking note (local form field IDs) | Note |
| Per profile: campaign and lead | Campaign, Source (empty means Joomla appointments), Lead name from field, Contact title from field, Lead fields from answers (JSON), Fixed lead fields (JSON); fixed values are set on new leads only, answers also fill empty fields of existing leads | Empty |
| Per profile: origin | Transfer origin of the booking, Campaign visit (last or first), Lead field for utm_source, utm_medium, utm_campaign, utm_content and utm_term, Lead field for the origin channel, Values of the origin channels (JSON), Lead field for the referring website, Lead field for the landing page (cf_ ID or exact field name); see [Campaign parameters of the booking's origin](#campaign-parameters-of-the-bookings-origin) | Off, last visit, empty |
| Per profile: answers, matching, task | Form answers in lead and contact fields (JSON), All answers in the note, Assign new persons by company domain, Further free mail domains, Review task for changed values, Close user for the task | Empty, off |

**Video conferencing** (details: [Video conferencing](#video-conferencing))

| Option | What it does | Default |
|---|---|---|
| Conference provider | None, Jitsi, a room URL template or one permanent meeting URL; an event type can override it | None |
| Jitsi | Base URL, Room name pattern (`{prefix}`, `{alias}` and the mandatory `{random}`), Room prefix, Random room characters (16 to 64), Jitsi authentication (none or JWT) with signing secret, application ID, audience, issuer, subject, Moderator access before start (0 to 1440 minutes) and Token grace period after end (0 to 1440 minutes) | Pattern `{prefix}-{alias}-{random}`, prefix `appointment`, 24 characters, no authentication, audience `jitsi`, 30 and 60 minutes |
| Room URL template, Permanent meeting URL | Absolute HTTPS address containing `{room}` (no remote request), or one room reused for every meeting (closely timed appointments can collide) | Empty |
| Allow installed outbound adapters | Lets a separately installed third-party adapter contact its server; it may send a room seed, title, duration and UTC times, never invitee details | Off |

**Internet calendars** (details: [Internet calendars](#internet-calendars))

| Option | What it does | Default |
|---|---|---|
| Internet calendars | Switches the CalDAV calendars on; needs the plugins *System - Appointments CalDAV* and *User - Appointments internet calendars* | Off |
| Team groups, Group of external users | User groups of the team, and the group in which invited external users are created | Set by the installation when *Create user groups* is on, otherwise empty |
| Create user groups | On installation and update creates the team and external user groups and the access level «Internet calendars» if missing and adds both groups to the enforced multi-factor authentication | Yes |
| Access level of «My calendars» | Access level of the menu item; the page and its device actions refuse accounts outside it | Set by the installation when *Create user groups* is on, otherwise empty |
| Days per clean-up phase | A blocked device set to *Clean up* has its calendars emptied, then no longer delivered; each phase ends when the device has synchronised, at the latest after 1 to 90 days | 14 |
| Subscription feeds with token | The previous secret-address feeds, removed in version 2.0.0 | Off |

**Before uninstalling**: *Appointments data* chooses whether all data is kept or deleted when the
component is uninstalled (see [Uninstall](#uninstall)). Default: no choice yet, which keeps the data.

### Links and web-server rules

The booking pages have a SEF router, built from Joomla's standard routing rules like the core
components. The guest links in e-mails and the calendar subscriptions stay non-SEF on purpose:

- **Booking pages** are reached through a Joomla menu item of type *Event types* or *Book an
  appointment*, in one content language or in *All*. The event type of a *Book an appointment* item
  is chosen from the published event types; an item whose event type was unpublished later keeps it,
  marked as unpublished. Links the component builds (the event type list, the month and day
  navigation, redirects inside the booking flow) use the event type's own menu item in the current
  language or in *All*, otherwise an *Event types* item (`/<list item>/<event type alias>`).
  An event type without either menu item has no booking page. Addresses without a menu item, such
  as `/component/appointments/eventtype/<alias>`, `/component/appointments/?view=eventtype&id=…`
  and non-SEF `index.php?option=com_appointments&view=eventtype&id=…`, answer 404.
- **Links in e-mails** (reschedule, cancel, erase) are built as
  `index.php?option=com_appointments&view=manage&id=…&action=…&signature=…&Itemid=…` from the public
  site URL. They are signed, are also sent by the reminder task from the command line, where no site
  router is available, and must stay valid for as long as the booking exists. On a multilingual site
  Joomla adds the language prefix when such a link is opened. The `Itemid` frames the page: the
  *Book an appointment* item of the booking's event type, otherwise an *Event types* item, each in the
  reader's language or in *All*, published and open to guests. Without one the link has no `Itemid`.
  The signature does not cover the `Itemid`, which only chooses the frame. The confirmation, the
  receipts after a change and the guest's removal page use the same frame, so they are not shown
  in the frame of the home page (its modules and content above the result). A link without an
  `Itemid` from an earlier mail gets it with the redirect after the change.
- **Calendar subscriptions** use `index.php?option=com_appointments&task=feed.download&…`.

A site that blocks direct component addresses in its `.htaccess` therefore needs two exceptions,
otherwise guests cannot open the links of their e-mails or subscribe to a feed. Each line goes
into the existing rule as one more negated condition next to its other exceptions:

```apache
# Rule that redirects or blocks ?option=com_<x> on the frontend (non-POST). Exempt only a query
# whose one and only option parameter is com_appointments: a second option parameter with another
# value or without a value (PHP uses the last one, an empty one lets Joomla fall back to the menu
# item), an embedded "option=com_appointments" in another value, or a parameter name
# with any character other than letters, digits, "_" and "-" keep the request under the rule.
# PHP rewrites such names: it decodes "%6F" and "+" (a space), strips leading spaces, turns
# "." and " " into "_" and reads "[" as an array, so "+option" or "opti%6Fn" would also select
# a component. The option must be the first parameter, as in every link the component builds:
# PHP reads at most max_input_vars parameters, so a later one could be dropped unread.
RewriteCond %{QUERY_STRING} !^(?=option=com_appointments(?:&|$))(?!.*(?:^|&)option(?:&|$|=(?!com_appointments(?:&|$))))(?!.*(?:^|&)[^=&]*[^A-Za-z0-9_=&-])

# Rule that redirects or blocks /component/<x>. A query on such an address stays under the
# ?option= rule above, so another component cannot be reached through this path.
RewriteCond %{REQUEST_URI} !^(/[a-z]{2})?/component/appointments(/|$)
```

A plain `RewriteCond %{QUERY_STRING} !option=com_appointments` is not enough: it is a substring
match, so `?option=com_users&x=option=com_appointments` would also be exempted.

No exception is needed for `tmpl=component` or `format=feed`: the component uses neither. The
feed is served by the task `feed.download`.

The router does not remove these exceptions. The signed mail links and feed URLs have to be
stable and buildable without a site router, and a confirmation or signed page without a menu item
to frame it is still routed as `/component/appointments/?view=…`.

### Reachable addresses

The site part answers only what a published menu item offers, plus the few endpoints that check a
signature, a token or the browser session themselves. The component's dispatcher decides this
before any controller runs; there is no option to relax it. Everything else answers **404**, the
same answer as an address that does not exist, so it does not reveal that a view exists.

| Request | Reachable through | Checked by the page or task |
|---|---|---|
| List of event types (`view=eventtypes`, also without a view) | an *Event types* menu item only | its layout, format HTML |
| Booking page (`view=eventtype&id=…`) | its *Book an appointment* menu item (same event type), or below an *Event types* item | event type and schedule published, access level, content language; the menu item's layout; `format=raw` only for the date-and-time part that the booking script loads |
| «My calendars» (`view=mycalendars`, layout `device` for one device) | a *My calendars* menu item only | signed in, internet calendars on, own devices |
| Confirmation (`view=booking`) | any frame | the last booking of this browser session |
| Reschedule, cancel, erase (`view=manage`) | any frame | signature bound to booking, action and row version; `format=raw` only for the date-and-time part that the reschedule page loads |
| Account activation (`view=activation`) | any frame | one-time token, exchanged into the session |
| Tasks `booking.submit`, `booking.ics`, `booking.manage`, `guest.confirm`, `guest.remove`, `feed.download`, `devices.create`, `devices.rename`, `devices.removalMode`, `devices.remove`, `notifications.save`, `activation.complete` | any frame | POST with form token, signature, session or feed token, as described for each |

Refused with 404, for example: `/<booking page>?view=eventtypes`, `/<booking page>?id=<other event
type>`, another layout (`?layout=…`) or format (`?format=json`) of a menu item, a view without
a menu item of its type on any menu item, a further path segment below a *Book an appointment*
item, an unpublished event type below an *Event types* item, every task not in the table
(including `<controller>.display`, an empty or unknown task, `controller=…` without a task) and
`/component/appointments/…` or `index.php?option=com_appointments&view=…` without a menu item.
With Joomla's *Strict Routing* (SEF plugin) a request whose parameters have a canonical address
without a query is first redirected there; that address is answered by the same rules, so a
refused combination is never shown at the requested address. An update of the component empties
Joomla's page cache, so no page an earlier version answered is served from it.

The confirmation, the signed pages and their receipts carry the `Itemid` of the event type's
booking page (see *Links in e-mails* above). The mails of the internet calendars link «My
calendars» with the `Itemid` of its menu item, so create that menu item before inviting users
(see [Internet calendars](#internet-calendars), «Setting up»).

### Spam protection (captcha)

The booking form has no captcha option of its own. It uses the captcha selected under **System →
Global Configuration → Site → Default Captcha** through Joomla's captcha API
(`Captcha::getInstance()`, `display()`, `checkAnswer()`, helper `BookingCaptcha`), for example
Joomla's proof-of-work captcha. With no selection the form behaves exactly as before.

- The details step shows the widget above the send button, in a group labelled **Security check**
  (`role="group"` with `aria-labelledby`). The date-and-time step shows no widget, but loads the
  captcha's scripts (`BookingCaptcha::assets()`).
- With the booking script the details step is exchanged in place as without a captcha: a widget
  that is a custom element, such as Joomla's proof-of-work captcha, starts by itself, and the
  details typed before going back for another time stay in the page. Nothing of them is written
  to the browser's storage. Only a widget that its script renders when the page loads (an empty
  placeholder element, no form field) opens the details step as a whole page; details typed
  before are then not kept.
- `BookingController::submit()` checks the answer after the rate limit and the form signature,
  before any field: an unsolved or wrong answer stores nothing, sends no mail and returns to the
  details with the entries kept and a page-level message.
- A selected captcha plugin that is missing or disabled fails closed: the form says the security
  check cannot be loaded and every booking is refused.
- Rescheduling, cancelling and erasing through signed links have no captcha.

The suite `tests/scripts/24-captcha.php` covers this with a synthetic captcha plugin.

### Video conferencing
Select a provider in **Options → Video conferencing**, then set the event's location to **Video
conference**. An event can inherit the provider, disable it, choose another installed provider,
override the fixed-room URL or override the room prefix. Saved event overrides are independent of
the global settings.

| Setting | Behaviour |
|---|---|
| Provider | None by default; Jitsi, generic URL and fixed room are bundled. |
| Jitsi base URL | Absolute HTTPS URL of the operator's Jitsi server. |
| Room pattern | `{prefix}`, `{alias}`, and mandatory `{random}`; default `{prefix}-{alias}-{random}`. |
| Room prefix / entropy | Default `appointment` and 24 keyed random characters; at least 16. No invitee data. |
| Authentication | None or JWT. Configure the signing secret, application ID, audience, issuer and subject to match the Jitsi server. |
| Token timing | Guests enter from 15 minutes before the start. Moderator lead time defaults to 30 minutes; end grace defaults to 60 minutes. |
| Generic URL | An absolute HTTPS template containing `{room}`; no API request. |
| Fixed room | One permanent HTTPS link. Every booking reuses it, so close or overlapping meetings can collide. Use different event overrides or avoid overlaps. |
| Outbound adapters | Disabled by default. Only explicitly selected, installed third-party adapters can make requests after opt-in; none are bundled. |

The JWT secret is operator configuration, not invitee credentials. Its option is write-only: the
options page never shows the saved secret (it says only whether one is saved), an empty submit keeps
it, a new value replaces it and a checkbox deletes it. It is stored as a sodium secretbox with a key
derived from the server key for this purpose ("sealed:v1:" in the component parameters); an update
of the package seals a secret that an earlier version stored in clear, and a clear value keeps
working until then. A clear secret so long that the options would no longer fit their database
column (65535 bytes) once it is sealed stays as it is, and the update and every save of the options
say so: enter a new secret of at most 1024 bytes. Restrict component options and database backups; never log JWT-bearing join URLs. Room names use an HMAC of the booking identity,
not the public calendar UID. Only the host's message/calendar receives the moderator URL; guests
and subscription feeds receive guest links. Calendar attachments and a mandatory joining footer
are retained even with customised email templates.

The provider of an event follows the event's saved settings, including an explicit choice to
inherit the component option. Only an event type without any saved settings (for example one
written directly to the database) uses its stored provider before the component option. An event whose location is **Video conference** but for which no
provider resolves is not a silent success: the booking is saved and flagged with
`No conference provider is selected for this event type.`

Provisioning runs after the booking transaction commits. Every failure leaves the appointment saved,
marks the missing link and stores a short redacted diagnostic, also when the conference status
itself cannot be saved (then as a separate best-effort update). **Bookings → Retry conference link**
retries selected authorised bookings; success raises the calendar sequence and sends updates.
Rescheduling replaces time-bound tokens while preserving the booking UID. Cancellation and
erasure remove conference metadata and ask the provider to release the previous room.

Third-party plugins can register a provider with the component's DI-backed `ConferenceManager`,
available through `bootComponent('com_appointments')->getConferenceManager()`. Use `register()`;
provider names automatically appear in the selectors. Plugins can add their configuration using
Joomla's `onContentPrepareForm` event and their provider's `getConfigForm()` fragment. Outbound
providers must implement the bounded adapter contract: a five-second timeout and exactly one retry.
`MeetingRequest` contains only a keyed room seed, event title, duration and UTC start/end, never
invitee contact information.

### Formal privacy requests

Installation enables **Privacy - Appointments**; updates retain its enabled state and uninstall
removes it. Joomla's confirmed export request includes all matching primary-invitee booking
columns, decoded answers and their current field labels. Additional guests do not gain access to
the primary invitee's contact details by appearing in a booking: when the request address is a
guest of another person's booking, a separate domain (`appointments_guest_invitations`) lists only
the booking ID, the guest address as stored, the event type title, the UTC start and end and the
state. Guest addresses are matched exactly per line of `guest_emails` (trimmed Unicode lowercasing,
not full case folding, and no
substring match), so `notguest@example.com` never matches `guest@example.com`.

Formal removal takes such a guest address out of the other person's guest list and leaves that
booking, its invitee and the other guests unchanged; each removal writes an audit row with the
action `remove_guest` and the path `privacy_request`, without the address. A configured legal
reason blocks guest removals like invitee removals.

Formal removal uses the same transaction, anonymisation/deletion mode and host-only future
cancellation notice as the signed erase link. A nonempty **Legal reason to block formal removal**
blocks matching Joomla removal requests and explains the reason to the administrator. This option
does not alter signed self-service erasure or automatic retention; operators must configure those
policies consistently with their legal obligations. Accent differences never establish ownership,
and the request's email remains authoritative even if another privacy plugin has already changed
the associated Joomla user object.

**Staff data.** When Joomla finds an account for the request, the export also contains the data
the component keeps about that person as staff, whether or not the internet calendars are on:
blocked periods (absences, with their reason), the host record (dates only, never the feed
credential), the event types the account hosts with the name, role and photo shown about the
person, and the schedules it owns. Joomla's own user plugin pseudonymises the account itself, so
references to its id stay. Removal deletes blocked periods that are over, keeps current and future
ones for the slot calculation but removes their reason, and revokes the host feed credential (the
host row stays, because existing bookings lock it). Event types and schedules are team configuration
and are never changed automatically: the removal names them for the administrator to assign another
host and check the name, photo and role on the booking page. Deleting an account in the user manager
does not remove these rows.

Joomla runs the removal check before every removal, while it still finds the account: the check
records the verified account and whether it is a team member for the request
(`#__appointments_privacy_scope`), and the removal and every retry of the request use this record,
also after Joomla's user plugin has pseudonymised the account. A request without an account is
recorded as such. A request whose scope cannot be recorded is refused with a reason, and a request
without a recorded scope and without an account (checked before this version and retried after the
pseudonymisation) keeps its calendar entries for review.

Visitors without an account can use the separate
[Core privacy request adapter](../plg_system_privacyrequests/README.md), when the
operator has installed and enabled it. The bundled Appointments plugin supplies
callbacks; it does not itself make Core's account-only public forms guest-accessible.
Mailbox confirmation is not proof of every identity or entitlement, and Core success
does not cover export-only plugins or copies outside this site's control.

**Failed internal cleanup remains actionable.** For a formal Core removal,
`#__appointments_privacy_cleanup` captures an authenticated-encrypted operational
reference in the same transaction that clears the booking/guest address. It links the
Core request ID and booking ID to the pending cleanup, so **Remove** can retry even
when the cleared address no longer finds the booking. It stores no erased names,
addresses, form answers, booking prose, joining URLs or calendar keys. Primary-invitee
references retain the booking UID, host/event IDs, UTC times, sequence/modified time and
provider/room identifier needed to reject stale or reused conference rooms safely;
guest references retain only the booking identity and guest-cleanup role. These
encrypted identifiers are still linkable operational data, **not anonymous data**.

References are forgotten only after the actual calendar-copy/conference cleanup
succeeds; an empty search, acknowledgment or failed calendar rebuild cannot clear
them. A guest retry preserves the booking, primary invitee, remaining guests and owner
conference, and rebuilds their copy when required. An unreadable or tampered reference
fails closed. Resolve the reported provider/storage failure and retry native Remove;
do not delete the reference to make the warning disappear. There is no expiry that
silently abandons unresolved cleanup and no newly activated cleanup task.
Retries process at most 200 references, rotating attempted rows behind untouched
ones even when they fail. An unreadable first batch cannot starve later references.

A guest who leaves a booking through the **signed link** in their mail goes through the
same calendar-copy steps: the copy is removed and, with internet calendars on, written
again without the address. Both steps are always attempted. If either fails, the
visitor sees that the removal is not complete instead of a success message, the failure
is logged with the booking ID only, and a reference row with request ID `0`, the booking
ID and a random generation as payload (no address, link or key) stays in the same table.
Each removal writes a new generation, so an earlier removal or retry that finishes later
never forgets the reference of a newer one. The existing
**Appointments: internet calendar retention** Scheduler task retries these references on
each run (at most 200, also while internet calendars are off) and forgets one only when
both steps succeed and its generation is unchanged; its log shows `guest_copies_repaired` and `guest_copies_pending`.
A reference whose booking was deleted meanwhile, or whose internet calendars were switched
off, resolves once the copy can be removed; deleting all Appointments data on uninstall drops it.
The installer creates this task unconditionally, also while the internet calendars are switched off
(see [Scheduled tasks](#scheduled-tasks)). If it is missing, repeat the installation or update rather
than creating a manual duplicate: an existing task is never duplicated and only an absent task is
created switched on. While it is switched off or trashed, leave that operator choice intact and
switch the existing task on instead. A formal Core request does
not process these references, and the removed address no longer finds the booking.

Before Core pseudonymises an account, **CanRemove** captures its minimal staff scope
in authenticated-encrypted `#__appointments_privacy_staff`, bound to the Core request
ID and exact normalized request address. Later **Remove** attempts use that retained
user ID, not another lookup of the now-cleared account address. A scope captured
without an account takes over an account with exactly the request address that appears
later (a registration after the first attempt, for example); a captured account is never
replaced by another one. Local device/key/grant/
invitation teardown and ownership release must actually succeed; a successful staff
teardown does not make an unsearched calendar complete. The completion guard independently
checks the scope and remaining staff rows, even if an outcome flag says success.
Each removal also opens an authenticated pending-attempt marker before its work.
Expected partial failures and unexpected exceptions are logged/reported as warnings,
not thrown across Core's listener chain: later privacy plugins must still process
the original registered user in that same dispatch. The marker independently vetoes
Complete even with a missing or forged outcome flag. Only the current genuinely
successful attempt can clear it; a superseded attempt cannot overwrite a newer one.
A captured scope with no authenticated removal attempt also remains pending, including
when the first outcome write fails before booking cleanup can start. Older captured
scopes without attempt metadata require a successful native Remove retry, not a forged
success flag.
The encrypted ID remains linkable request/audit metadata needed for subsequent Core
retries, not anonymous booking data. Include it in the site's request-record retention
and access policy. Earlier interrupted requests without recoverable staff provenance
fail closed when their original account can no longer be identified; they need
operator investigation, not an automatic scope/status migration or a success flag.
This includes a request upgraded from a version without these tables: if Core's action
log already records a **Remove** for it but neither a staff scope nor an outcome row
exists, CanRemove blocks the retry and the completion guard blocks Complete. Core
captures the scope before it writes that log entry, so a current attempt never
matches. A site that purged or never kept that log entry cannot be detected this way.

`#__appointments_privacy_outcomes` records the request's incomplete/complete callback
outcome; outstanding cleanup references independently count as incomplete. The bundled
**Content - Appointments privacy completion guard** vetoes native Core **Complete**
while Appointments remains incomplete, even with the generic request adapter, DAV and
user plugins disabled. Installation enables this guard; updates preserve its state.
Keep it enabled while relying on the completion protection. Remove and Complete of the
same request are serialized by a per-request database lock, also without the generic
adapter. The guard holds the lock through Core's status save and rechecks the stored
request state. An overlapping operation is refused with a "still running" message and
can be retried after a reload. Core's removal audit
records an attempt, not proof of successful teardown. Complete is a separate authorized
Core action after a clean retry and scope review, never an automatic consequence of
callback dispatch.

Disabled calendars with remaining data, unreadable booking data and calendars the
handling session cannot unlock are explicit remaining-scope warnings, not "nothing
found". Use genuinely authorized key-holder access or an explicitly authorized native
calendar-management action; Superuser status does not unlock content. Inspect delivered
email/client calendar copies, backups and CRM/provider copies separately. Existing
booking/audit retention still applies, but it does not purge an unresolved operational
reference merely because the source booking has been anonymised or deleted.

### Scheduler, reminders and retention

The package installs and enables **Task - Appointments**. Updates preserve the plugin's
enabled/disabled state; uninstalling the package removes the plugin, and the component removes its Scheduler tasks.

#### Scheduled tasks

The bundled task plugin advertises these routine IDs. After **every installation and update**, the
shared installer (`shared/installer/ScheduledTasks.php`, routine list in `shared/installer/tasks.php`)
checks them in **System → Scheduled Tasks** and decides by itself:

| Routine ID | Purpose | Need | What the installer does |
|---|---|---|---|
| `plg_task_appointments.retention` | Ended-booking, booking-audit and expired rate-limit retention | **Required** (data protection) | Created switched on when missing: every 24 hours, batch size 100 |
| `plg_task_appointments.reminders` | Due booking reminders | **Required** while **Reminder offsets (minutes)** is not empty (default `1440,60`), otherwise not needed | Created switched on when missing: every five minutes, batch size 100 |
| `plg_task_appointments.teamretention` | Per-calendar retention plus booking-calendar upkeep | **Required** (also when internet calendars are off) | Created switched on when missing: every 24 hours |
| `plg_task_appointments.teamcleanup` | Blocked-device cleanup and sign-in-counter expiry | **Required** while the internet calendars are switched on | Created switched on when missing: every 24 hours |
| `plg_task_appointments.teamlog` | Internet-calendar audit retention | **Required** while the internet calendars are switched on | Created switched on when missing: every 24 hours |
| `plg_task_appointments.teaminvitations` | Expired internet-calendar invitations | **Required** while the internet calendars are switched on | Created switched on when missing: every 24 hours |
| `plg_task_appointments.close` | Queued Close delivery | **Optional** | Created **switched off** (five-minute rule) by the component's own installer, including on a fresh installation; switch it on once the transfer to Close is set up |

- A **missing required** task is created through the Scheduler's own task model, switched on, with
  the defaults of the plugin's task form, and the message after the installation names it, its
  schedule and why it matters. This applies to a first installation, an update and a reinstallation
  over kept tables alike: retention and reminders follow the retention period and reminder offsets
  configured in the options, which are the operator's decision.
- A task that **exists in any state** is never changed or duplicated. A required task that is
  **switched off or trashed** stays so, because someone switched it off on purpose; the message after
  the installation and the system check say what then does not happen and give the menu path to
  switch it on. A task deleted permanently is created again by the next installation or update, so
  switch a task off instead of deleting it.
- **Not needed** routines (no reminder offsets or feature-only internet-calendar routines when the
  internet calendars are switched off) are neither created
  nor mentioned. If you switch the internet calendars on later, the **System check** tab of the
  options lists their tasks as missing until the next installation or update creates them (or you
  create them yourself).
  `teamretention` is never in this not-needed set: it remains required for booking-calendar upkeep
  and failed guest-erasure copy repair even while internet calendars are off. Do not create a second
  worker manually; install/update and the shared installer preserve the existing routine row.
- If a task cannot be created, the installation shows a warning and you create it by hand.

The **System check** tab of the component options and of the task plugin lists every required task
with its state and last run, and whether Joomla's Scheduler is started: proven by a run of one of
these tasks within two days, otherwise judged by the configuration (System - Schedule Runner, Lazy
Scheduler or Web Cron). Configure Joomla's Scheduler execution mechanism or invoke its CLI from the
server's cron; a quiet website must not rely solely on visitor-triggered execution for timely
reminders.
Reminder/booking-retention `batch_size` defaults to 100 and accepts 1–1000; calendar and Close
routines use their own service bounds, not that batch form. While internet calendars are disabled,
`teamcleanup`, `teamlog` and `teaminvitations` do nothing, but `teamretention` still removes
booking-calendar orphans and advances booking encryption.

In the component options, set **Public site URL** to the canonical HTTP(S) site root, including a
Joomla subdirectory if applicable. **This setting is required** (or Joomla's `live_site`). Every
e-mail builds its absolute links (the signed reschedule, cancel and delete links, the guest
removal link, the activation and administrator links of the internet calendars) from this
setting, else from `live_site`, and **never from the address of a request**: that address follows
the request's `Host` header, which a visitor chooses on a server that answers for any host name.

Without a valid value the component fails closed and never loses a notification silently:

- It sends no e-mail at all (bookings, reminders, internet calendars) and logs each refused mail
  as an error in the `com_appointments` log.
- Booking pages answer `503` with a neutral notice («Booking is currently not possible. Please try
  again later.»), and a submitted booking is not saved.
- Reschedules and cancellations through the links of earlier e-mails are refused with the same
  notice. Erasure through its link stays possible; the host notice is then logged as not sent.
- Invitations to the internet calendars are refused with the reason.
- The administrator sees the reason: the component dashboard shows an error with a link to the
  options, and the system checks report the setting as an error.

A valid value is an HTTP(S) root without user name, password, query or fragment and with a
lower-case scheme, for example `https://www.example.com` or `https://www.example.com/joomla`. Use
HTTPS in production.

**Reminder offsets** is a comma-separated list of minutes before a confirmed appointment. The
default `1440,60` sends reminders one day and one hour beforehand; each value must be 1–525600.
An empty list disables reminders. Pending approval, cancelled, anonymised and already-started
appointments are not reminded. A delayed Scheduler run sends unsent due offsets while the
appointment is still in the future. Each successful offset receives a timestamp marker; rescheduling
resets the markers. Delivery is serialized with lifecycle changes. Mail failures mark the task
failed and leave that offset eligible for retry. SMTP cannot guarantee crash-proof exactly-once
delivery: a transport failure after some recipients accepted a message can repeat those deliveries
on retry.

**Booking retention** defaults to 365 days after the appointment ended. A nullable per-event-type
value inherits this default; zero removes completed data on the next run. The component's
**Erasure mode** chooses anonymisation or outright deletion. Eligibility is rechecked under the
host and booking locks, so a concurrently rescheduled appointment is not erased from a stale
candidate list. Retention uses the same erasure transaction and audit contract as self-service.

**Audit retention** defaults to three years, counted from the audit entry, and is independent of booking retention.
Expired keyed rate-limit windows become eligible for cleanup after one day. Each task's **Batch
size** defaults to 100 (1–1000); the retention routine processes at most that many bookings, audit
rows and rate-limit windows per invocation. Run additional batches or increase the frequency when
an existing backlog exceeds one daily batch. Monitor Scheduler results: disabling or failing the
task prevents both personal-data retention and metadata cleanup from being enforced.

### Retention and deletion rules

The same rules are on the administrator page **Components → Appointments → Help & tips**, section
**Retention and deletion**, in German, English and French. They protect the operator's own
appointments and make sure that the data of invitees disappears everywhere after the retention
period.

**The origin decides.** Every entry in an internet calendar is either a *booking copy* or an *entry
of its own*. The website writes a booking copy itself when somebody books (the object carries the
booking id). Everything else is an entry of its own, including an appointment that a device such as
Outlook uploaded. The website's automatic deletions only concern booking copies.

**Bookings disappear after the booking retention.** The task *Appointments: retention* processes
every booking whose end lies further back than the booking retention; **On erasure** decides
between anonymising and deleting the booking entirely. All copies of the booking go with it, from
every internet calendar and, at their next synchronisation, from every device, Outlook included. A
cancelled booking loses its copy at once, the booking itself only after the period. The period is
set in the Options, for example 30 days with **Delete the booking entirely**. An erasure record
without the invitee's data remains for its own retention.

**Booking copies belong to the website.** A change made to a booking copy on a device is
overwritten at the next change of the booking (reschedule, new conference link, removed guest), and
the copy is deleted with the booking retention at the latest. Notes about an appointment belong in
the CRM, not in the copy.

**Deleting in the calendar does not cancel the appointment.** If a device deletes a booking copy,
the booking stays and the invitee still turns up. The website accepts that and writes the copy
again only at the next change of the booking. Cancel only in the administrator's booking list. The
device setup page says the same.

**Entries of their own have no retention, enforced technically.** The calendar retention task
(`CalendarObjectStore::deleteEndedBefore()`) skips every object without a booking id before it even
reads its timing, and the deletion checks the booking id again under the row lock. A value above 0
in a calendar's field therefore never deletes an entry of the calendar's own, whatever kind of
calendar it is and whatever a device writes into it later. This variant was chosen over refusing
the field for calendars that hold entries of their own, because a device can add such an entry at
any time after the field was set, and because the check then sits at the only place that deletes.
An entry of its own disappears only if somebody deletes it on a device, if the whole calendar is
deleted, or if the person handling a privacy request decides to delete it (next rule).

**Privacy requests change entries of their own only after a decision.** A Joomla privacy request
removes the bookings and their copies automatically. It never changes an entry of a calendar's own
that contains the address: such entries are recorded (request, calendar and object address only,
no address and no content) and listed in **Privacy: review calendar entries**
(`index.php?option=com_appointments&view=privacyreview`, for users with `core.manage` on
com_privacy). The list shows calendar, start, title and the role of the address (organiser,
attendee, in the text) in the session of the person handling the request, with their own key
access. Per entry they choose **Remove only the address** (preselected: the attendee or organiser
line goes, every other occurrence becomes a placeholder, and the entry is written only if the search
would no longer find the address), **Delete the entry** (for every attendee and every device) or
**Leave unchanged** (only taken off the list). If the address belongs to a user of the internet
calendars (a grant, a device, a personal key, an owned calendar or an activation link), the request
changes no calendar entry in which the address appears and says so; only the copies of that
person's own bookings go with those bookings, because a copy never outlives its booking. The
account is handled by blocking or deleting the user. A decision applies only to the version shown:
if a device changed the entry in the meantime, it is shown again. The list has pages of 100.

**The calendar retention only deletes booking copies.** Each calendar has the field **Delete
booking copies after (days)**, default `0` (never). Booking retention deletes booking copies anyway;
a value above 0 only deletes them earlier, on every device that synchronises the calendar. Saving a
new value above 0 shows a warning with the number of those devices, and the edit form keeps a
warning while the value is above 0. For team calendars the value stays `0` for now.

**Removing and blocking devices, password reset.** When a device is removed or blocked, a password
is reset or a person's calendar access is blocked, each device follows its own removal setting (see
«Removing devices» and «Blocking and clean-up»). With **Clean up** the device receives its calendars
empty at its next synchronisation and deletes everything it synchronises with them, for example on
a phone. With **Block only** it is only refused and keeps its data. In both cases the server deletes
nothing. For Outlook with the main calendar, choose **Block only**; otherwise Outlook deletes the
host's own appointments there during a clean-up.

**Copies after switching on again and with a new target calendar.** While the internet calendars
are switched off, every booking copy is removed, and every clean-up run while they are off records a
request for all event types (table `#__appointments_copy_restore`); changing the target calendar of
an event type records one for that event type. Once the internet calendars are on, the task
*Appointments: internet calendar retention* writes the copies of all future bookings anew, up to 200
per run and one worker at a time, and moves copies out of a calendar that is no longer the target.
All future bookings are written, also those that still have a copy, because a copy that survived
the switched-off period may be stale. Only a copy whose ETag changed with the write (so the refresh
was committed) and that lies in the target alone counts; after a failed write the next run starts another pass, at most five, then
the request is kept as failed (`restore_failed` in the task log, the run fails) until a new request. Copies that a device deleted come back as well, but an entry of the target's own with the booking's UID (for
example an imported mail attachment) is never adopted by a restore. Past bookings
get no new copy. Without such a request nothing is rewritten, so a copy deleted on a device
otherwise stays deleted.

**Backups and restoring.** Keep backups of the website for at most 30 days and state that period in
the privacy policy. A backup contains bookings and copies deleted since. After a restore, catch up
on the deletions at once:

1. In **System → Scheduled Tasks**, run *Appointments: retention* and *Appointments: internet
   calendar retention* by hand at once, and again until the task log shows `bookings` 0 for the
   first and `restore_pending` 0 and `restore_failed` 0 for the second: each run handles one batch
   only. A request given up after five passes stays as `restore_failed` and makes the run fail;
   resolve the cause (for example the host's Write access), then request the restore anew by
   switching the internet calendars off and on again. Resolve failed runs before the devices
   synchronise.
2. Repeat every deletion requested since the date of the backup: deletion links from mails,
   deletions in the administrator and Joomla privacy requests. The restored database no longer
   knows them; the operator's own records decide.
3. Block devices and revoke grants again that were blocked or revoked after the date of the backup
   (see «Restoring a backup» for the epoch anchor).
4. Check the devices; at their next synchronisation they receive the state of the website.

**With Close, the booking retention waits for the transfer.** If the Close delivery is set up for a
booking (it has a delivery record), *Appointments: retention* skips it while the delivery is not
`done`, for at most 30 more days after its own retention (`SchedulerService::CLOSE_WAIT_DAYS`).
After that it is erased anyway and recorded in `#__appointments_close_missed` (booking id and time
only, kept 30 days). The dashboard warns while bookings wait, with the day the first one is erased
anyway, and reports bookings erased without the transfer for 30 days. A booking without a delivery
record never waits. The website never deletes anything in Close; Close is a separate system with
its own deletion rules. State the waiting period in the privacy policy.

#### What is deleted when

| What | When | Where |
|---|---|---|
| Booking | After the booking retention from the end of the appointment, for example 30 days. At once through the deletion link or a deletion in the administrator. | Website. Anonymised or deleted entirely, depending on **On erasure**. |
| Booking copy | With the booking. At once on a cancellation. Earlier if a calendar retention is set. | Every internet calendar and, at their next synchronisation, every device, Outlook included. |
| Entry of its own | Never because of its age. | Remains until somebody deletes it. |
| Entry of its own with the address from a privacy request | Only after a decision. Removing only the address is preselected. | Website and, at their next synchronisation, every device. |
| Booking copies while internet calendars are switched off | At the next run of the task or the next change of the booking. | Every internet calendar. Devices synchronise only after switching on again. |
| Calendars on a device set to **Clean up** | At the next synchronisation after removing the device, a block or a password reset. A device set to **Block only** is only refused and deletes nothing. | Only on the device. The server keeps everything. |
| Whole internet calendar | At once when somebody deletes it with all its entries in the administrator. | Website. On devices depending on the program. |
| Erasure record | After the erasure-audit retention in years. | Website. |
| Campaign statistics | Never because of its age. It holds no personal data: per booking only the day, event type, campaign and state, after the erasure of the booking only a count per day, event type, campaign and state. | Website. |
| Internet calendar log | After twelve months. | Website. |
| Backup of the website | After 30 days at most. | Backup storage. |
| Data in Close | Never by the website. A booking with a pending transfer stays on the website for up to 30 more days. | Close, under the rules of the CRM. |

#### Main Outlook calendar: choose «Block only» for the device

The target calendar of an event type may be synchronised two-way with the host's main Outlook
calendar. The host then sees the bookings in Outlook, and the host's own Outlook appointments block
times on the booking page. Two rules make this safe:

- The host's own appointments lie in the same calendar as the booking copies. Booking retention and
  calendar retention still only delete booking copies there, never the host's own appointments
  (enforced technically, see «Entries of their own have no retention» above).
- For the Outlook device, the removal setting is **Block only** (see «Removing devices»). The
  website then can never delete appointments in Outlook on a removal, a block or a password reset.

Setup with classic Outlook and CalDav Synchronizer:

1. In **Internet calendars**, create a calendar with the host as owner; leave **Blocks booking
   times** at Yes.
2. Choose it as **Target calendar** in the event type.
3. On the website, add a device for Outlook in **My calendars** and choose **Block only** for it.
4. In CalDav Synchronizer, assign the calendar to the main Outlook calendar, synchronisation mode
   «Outlook ↔ Server (Two-Way)».
5. Use a local Outlook calendar (for example a PST file), not an Exchange or Microsoft 365
   mailbox; otherwise the booking copies are also stored at Microsoft.
6. For phones and other devices with a calendar folder of their own, choose **Clean up**, so the
   calendars disappear there completely on a removal.

**Why «Block only»:** during a clean-up the website delivers an empty calendar to the device. In a
two-way synchronisation with the main calendar, Outlook aligns the calendar with it and deletes every
appointment in it, the host's own included. «Block only» refuses the device without delivering an
empty calendar, so Outlook keeps everything. The booking copies still disappear from Outlook after
the booking retention, as long as the device synchronises.

#### What is never deleted

- Data in Close; the website only creates and updates there.
- Entries of their own because of their age, neither by the booking retention nor by the calendar
  retention.
- Contents on the server during the clean-up of a device; only the device empties its copy.
- The user's own Outlook appointments by the website, if **Block only** is chosen for the Outlook
  device.
- A booking, by deleting its copy on a device.
- Erasure records before their own retention ends, and the internet calendar log before twelve
  months.
- Entries of their own by a privacy request without a decision, and entries with the address of a
  user of the internet calendars.

#### What the website cannot delete

- Copies on a device that no longer synchronises, for example because it was lost.
- Booking copies somebody moved or copied into an Outlook folder that is not synchronised.
- Appointments from booking mails that somebody accepted in Outlook. In Outlook they lie outside
  the website; in a synchronised calendar other than the target calendar they count as entries of
  their own.
- Backups, until they expire after their period.

### Navigation

Each administrator and site branch keeps links back to its list or overview, including empty,
disabled and recoverable error states. Administrator edit forms leave through Save & Close or
Cancel so their checkout is released. Authorisation and deliberate privacy-preserving 403/404
responses take precedence over navigation; public links never grant access to another person's
booking. Component options retain Joomla's native Close action.

The button **Back** (on a form **Cancel**) leads to the list of all event types,
through its *Event types* menu item; without such a menu item it leads to the home page. On
a *Book an appointment* menu item, which publishes one event type, it is hidden by default, so the
list does not show that item's visitors the other event types. The menu item's **Navigation** tab
shows it again and chooses its target (another menu item, otherwise the list). While it is hidden,
the confirmation, the signed pages and their receipts in that item's frame lead back to its booking
page instead, or to the list once that booking page can no longer be opened (event type or schedule
unpublished, another access level or language).

Adding a device checks existing account and address locks without reserving a password attempt;
successful device creation neither consumes sign-in attempts nor clears a real sign-in lock.

### Internet calendars

The administrator calendar list has an **Overview** toolbar link back to the component's existing
navigation. Calendar and activation-link screens retain a return action even while internet calendars
are switched off.

**Verification status:** This section documents the behaviour introduced in 1.4.0, which ships in
the published packages. It is not evidence that every behaviour has passed its checks: the [manual
client acceptance plan](tests/manual/teamcalendars.md) records no completed manual tests. Do not rely
on internet calendars in production until its required human acceptance checks are complete.

An internet calendar is a calendar on your own site that every authorised user reads and writes
with a CalDAV client, signed in with an app password. Calendars are created in the administrator
and shared per user; **nothing is visible that was not explicitly granted** (default deny), and
there are no secret addresses. Bookings of an event type land in its target calendar, and busy
times in a calendar block the booking page's slots. The binding specification is
[`team-calendars.md`](../.claude/skills/appointments/references/team-calendars.md).

#### Requirements a host can block

The component runs on any host that runs Joomla 5.4 or 6. The following can still be blocked by a
host's configuration. **Components → Appointments → System checks** tests each point on the site itself
and names the remedy.

| Requirement | Remedy when the system check fails |
|---|---|
| HTTPS. CalDAV answers over HTTPS only; a plain HTTP request gets `403` without a body or redirect, before its `Authorization` header is even read. | Enable TLS for the site. |
| HSTS (`Strict-Transport-Security`), recommended rather than required. | Enable HSTS in Joomla's HTTP headers plugin or in the web server. |
| The WebDAV methods `OPTIONS`, `PROPFIND`, `REPORT`, `PUT`, `DELETE` and `MKCALENDAR` reach PHP. | Allow them in the web server or firewall rules (ModSecurity or another web application firewall). |
| The `Authorization` header reaches PHP. | Keep the rule `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` from Joomla's `htaccess.txt`, or use the host's equivalent setting. |
| `/.well-known/caldav` reaches Joomla. | Add the rewrite, or configure clients with the full CalDAV address; only automatic discovery is lost. |
| PHP with libsodium, including Argon2id (`sodium_crypto_pwhash`). Required for the whole component, not only for the internet calendars: the installer refuses without it, because bookings are stored encrypted. | Enable the sodium extension. |
| `memory_limit` of at least 128M (Argon2id uses 64 MiB per sign-in). | Raise `memory_limit`. |

Every calendar user also needs a second factor in Joomla's multi-factor authentication. Only these
count, each with its Joomla plugin enabled: an **authenticator app** (TOTP), a **passkey**
(WebAuthn) and a **YubiKey**. Codes by e-mail, the fixed code and backup codes give no effective
grant: e-mail is the same channel as a password reset, so it would let a reset by mail alone reach
the calendars. Neither does an account in a group listed under «Never use MFA for these user
groups».

**Failed sign-ins** lock an account temporarily (after 10 failures, with a growing delay, never
permanently). The lock is checked before the password, on Joomla's own sign-in forms of the site
and the administrator and on CalDAV. Administrators get a mail when an account with a calendar
right is locked and can lift the lock in the devices view. Not covered, stated plainly:

- Joomla's **API Authentication - Basic Auth** plugin signs in with a password, without second
  factor and without the lock-out. Keep it disabled, as Joomla ships it; the system check warns
  when it is enabled.
- Sign-ins of other extensions that do not post `username` and `password` like Joomla's forms are
  refused while locked, but Joomla's answer there shows that the password was right.
- Guessing the second factor after a correct password is limited by Joomla itself (Users → Options
  → Multi-factor Authentication, by default 10 tries per hour); the system check warns when that
  limit is off or above 10.
- If the lock-out check itself fails (a database error), the website sign-in still works, so that
  nobody, administrators included, is locked out; the system check then warns. CalDAV and «Add
  device» refuse in that case.

#### Setting up

1. In **Options → Internet calendars**, switch **Internet calendars** on. While it is off, no
   calendar address answers and no key is handled at sign-in.
2. Enable the plugins **System - Appointments CalDAV** and **User - Appointments internet
   calendars**. Both are installed disabled.
3. Check the groups. With **Create user groups** on, installation and update create the groups
   «Internet calendars internal» and «Internet calendars external» below the registration group,
   the access level «Internet calendars», and add both groups to **Users → Options →
   Multi-factor Authentication → Enforce MFA for these user groups**. Never list them under the
   groups that skip MFA; the system check reports that as an error.
4. Create the **recovery key** in **Internet calendars** as a Super User with an enrolled, approved
   second factor. Administrative recovery needs neither a calendar grant nor team-group membership.
   Sign out and in again with password and second factor first: the key operations release the
   administrator's own key only from that authenticated session. Its secret is shown once.
   Print it **twice** and keep the two printouts offline in separate places, each together with a copy
   of what the server key comes from: the key file, or `$secret` in `configuration.php` as long as the
   installation has no key of its own (see "Server key"). The recovery key is never stored, and without it no
   calendar can be created.
5. Create a calendar, name its owner (the owner gets the manage role) and grant access to users.
   The owner must belong to a configured internal team group.
   When selecting your own account without an existing key pair, **Save** releases your first key
   only from the administrator session's verified password sign-in and completed second factor.
   Opening the list or form creates no key. A passwordless, remembered or MFA-incomplete session
   must sign in again with password and an approved second factor. Selecting another owner never
   initializes that person's key; their own authenticated key session must create it first.
6. Add a menu item **My calendars** with the access level «Internet calendars». There each user
   adds one device per client and receives the app password and the instructions for that client.
   The page opens only through this menu item, and the mails link it with its `Itemid`; without
   it «My calendars» answers 404.

#### Accounts

**Only an administrator creates accounts**, for team members and external users alike, in Joomla's
user management, in the team group or the external group. Joomla's own registration stays off;
there is no self-registration. The administrator grants the calendars and sends the activation
link: valid once, for 72 hours, bound to the account and its address. The person sets the password
with it; Joomla enforces the second factor at the first sign-in. When the activation is completed,
every user with the permission «Share with external users» receives a mail with a link that
revokes the access in one step (all grants removed, account blocked, devices cleaned up).

The first password sign-in prepares the user's key pair; an authenticated key action releases it
only after that session completes the approved second factor. A grant becomes usable only when
the real key pair and its calendar wrap exist.

#### Options

| Option | Default | Meaning |
|---|---|---|
| Internet calendars | off | The single switch of the feature. |
| Team groups | the group created by the installer | Members may receive grants from a calendar's managers. |
| Group of external users | the group created by the installer | Accounts of external users belong here. Only users with the permission «Share with external users» grant to them, at most the write role, and only on calendars that allow externals. A member of both groups counts as external. |
| Create user groups | on | Create missing groups and the access level on installation and update, and enforce MFA for both groups. |
| Access level of «My calendars» | the level created by the installer | Shows the menu item to calendar users only. The page and its device actions check it on the server too, together with membership of a team group or the external group: any other signed-in account gets 403, a guest 404. The page itself opens only through its menu item (404 at any other address). |
| Days per clean-up phase | 14 | Longest duration of each clean-up phase of a blocked device set to «Clean up» (see below). |
| Subscription feeds with token | off on a new installation, on after an update | The previous token feeds, replaced by the internet calendars. |

The CalDAV plugin holds the **CalDAV base address**, an absolute `https://` address (default: the
site address plus `/dav/`). The CalDAV path, the well-known redirect, the client instructions, the
mails and the system check all derive from it. A configured address is used only when it is valid:
`https://` with a host, no user name, password, query or fragment, at most 255 characters, and a
path below the site's own path that adds 1 to 3 plain segments (letters, digits, `.`, `_`, `~`,
`-`), the first of which is not a Joomla folder such as `administrator`, `media` or `images`.
Otherwise the default applies. The permission **Share with
external users** (`appointments.team.external`) is granted to nobody by default; Super Users have
it implicitly.

#### Roles

| Role | In the client | Web |
|---|---|---|
| Free/busy | read-only calendar of busy blocks titled «Busy», without any content | sees the calendar in «My calendars» |
| Read | read | same |
| Write | view, create, change and delete events | same |
| Manage | as write | shares with team members, revokes, edits title, colour and description |

#### Notifications

Who receives which mail about a booking depends on whether its event type has a **target calendar
in use**: internet calendars switched on and the calendar active. Every user with access to that
calendar is notified. The booking lands in the calendar as a copy only while the host has effective
write access to it; without it the host keeps the `host_*` mail with calendar invitation, and every
other user of the calendar still gets the calendar user mail.

| Recipient | Without target calendar in use | With target calendar in use |
|---|---|---|
| Booking person and additional guests | their mail with calendar invitation (ICS) and their own links | unchanged |
| Host | `host_*` mail with calendar invitation | calendar user mail **without** invitation, as below; without write access the `host_*` mail with invitation |
| Every other user with effective access to the calendar | nothing | calendar user mail **without** invitation |

Effective access means an active grant, an active account in an internet calendar group and an
approved second factor, for internal and external users alike. Calendar users get a mail on a new
booking (also one awaiting approval), an approval, a reschedule and a cancellation (also an
erasure); only the host gets the reminder. There is no invitation because the appointment already
reaches every calendar user through the synchronisation; an accepted invitation would show it a
second time, for example in Outlook when the calendar is synchronised with the main calendar.

| Role | Contents of the calendar user mail |
|---|---|
| Read, write, manage | What the calendar copy shows: event type, time, host, name and address of the booking person, guests, location and conference link. The host also gets the telephone number and the moderator link. Accounts that may open the booking list in the administrator also get a link to the booking. |
| Free/busy | The calendar and the time only, when a time becomes busy, moves or becomes free again; no mail on an approval. Templates of this role can use `{calendar_title}`, `{start}`, `{end}` and `{timezone}` only; any other placeholder stays empty, so no edited template can reveal a name, an address or a title. |

External users get what their role allows, like internal users with the same role. Each person
gets each mail once: the host who is also a calendar user, an account with several grants and an
address that already receives the booking person's or a guest's mail. Every mail uses the
recipient's account language and time zone, otherwise the site defaults.

**Switching the mails off:** in **My calendars** every calendar user switches the booking mails of
each calendar off and on again, for their own account only; the default is on. The task takes the
account from the signed-in session, never from the request, so neither a calendar owner nor an
administrator can change another person's setting. A host of an event type that books into the
calendar is warned that, with the mails off, they learn of new bookings only through the calendar.
The setting is kept in the account's own parameters and disappears with the account. Mails about
the account and its security cannot be switched off: new device, activation, changed grants,
suspended access, deleted calendar and locked account.

#### Devices and app passwords

In **My calendars → Add device**, the user names the device, picks the client and confirms the usage
rule: a lock code on the device, no forwarding to iCloud or Google calendars, report a loss at once.
Private smartphones are allowed under that rule. Adding a device requires a password sign-in with
the second factor in the same session and at least one grant. The app password is shown once and
stored only as a keyed hash; the user receives a mail for every new device. The Joomla password
never works for CalDAV. **Remove device** acts by the device's **When removed or blocked** setting,
chosen in **Add device** (see [Blocking and clean-up](#blocking-and-clean-up)).

#### Client instructions

The user name is the Joomla user name, the password is the device's app password. `<site>` stands
for your site's address; the CalDAV address below assumes the default base address.

| Client | Address | Refresh |
|---|---|---|
| Classic Outlook (Office LTSC 2024) with the CalDav Synchronizer add-in | profile «Generic CalDAV/CardDAV», DAV URL `https://<site>/dav/`, then «Discover resources and assign to Outlook folders», select the calendar and assign a new, empty Outlook calendar folder; after synchronising, the calendar appears under «My Calendars» in the Outlook calendar view and must be ticked there | sync mode two-way, interval 5 minutes, «Use WebDAV collection sync» on |
| iOS calendar | Settings → Calendar → Accounts → Add Account → Other → CalDAV account, server `<site>` | Fetch New Data → every 15 minutes |
| DAVx⁵ (Android) | «Login with URL and user name», `https://<site>/` | calendar sync interval 15 minutes (the Android minimum) |
| Thunderbird | New Calendar → On the Network, `https://<site>/dav/` | calendar properties → refresh every 5 minutes |
| eM Client | account → CalDAV, `https://<site>/dav/` | account → synchronisation every 5 minutes |

**Not supported:** the new Outlook for Windows and the Outlook apps on phones, because they do not
speak CalDAV. Use classic Outlook with CalDav Synchronizer on Windows and the phone's own calendar
(iOS) or DAVx⁵ (Android). The macOS calendar works with the iOS settings, but it is not part of the
tested set.

Clients refresh by polling; the server keeps the CTag and the sync token (RFC 6578) exact, so a
refresh without changes transfers no events. Menu paths can differ between client versions.

The setup page links the manufacturers' official download pages, opened in a new window: CalDav Synchronizer (`https://caldavsynchronizer.org/download-2/`, own installer, administrator rights, afterwards the «CalDav Synchronizer» tab in Outlook) and DAVx⁵ (`https://www.davx5.com/download/`). The addresses are language strings (`COM_APPOINTMENTS_TEAM_D_GUIDE_OUTLOOK_URL`, `COM_APPOINTMENTS_TEAM_D_GUIDE_DAVX5_URL`), so an operator can change them with a language override; only `https://` addresses are rendered. They are plain links the visitor clicks, the server never contacts them. Thunderbird needs no download.

#### Blocking and clean-up

Every device has the setting **When removed or blocked**. The user chooses it in **Add device** and
can change it later on the device page in «My calendars». An administrator with `core.admin`
changes it in **Internet calendars → Devices**. Nobody else can change it.

- **Clean up** (phones and tablets): the device first gets its calendars **empty**, so the client
  deletes its local copy. Then the calendars are **no longer listed**, so the client removes them.
  Then every request is refused with 401. Each phase ends when the device has fetched it, at the
  latest after **Days per clean-up phase**. Writes are refused during the clean-up, so a client
  cannot upload the deleted events again. The server keeps every entry.
- **Block only** (desktop programs): the device is revoked at once. Every request, PROPFIND and
  REPORT included, is refused with 401, and an empty calendar is never served. The client reports
  an error and deletes nothing. Its local copy stays until the user removes it in the client.

**Why «Block only» for Outlook with the main calendar.** CalDav Synchronizer in two-way mode
applies every change of the server to the Outlook folder it is assigned to. If that folder is the
user's main Outlook calendar, the synchronised items are the user's own appointments, and an empty
calendar during a clean-up would make Outlook delete them. With «Block only» Outlook only reports
an error and every appointment stays. A client that synchronises into a new, empty folder of its
own can use either setting.

The form preselects **Recommended for the chosen program**, which the server resolves as follows:

| Client | Recommended | Reason |
|---|---|---|
| Classic Outlook with CalDav Synchronizer | Block only | Two-way synchronisation, possibly with the main calendar |
| iOS calendar | Clean up | Phone or tablet, the internet calendars are calendars of their own account |
| DAVx⁵ (Android) | Clean up | Phone or tablet, as iOS |
| Thunderbird | Block only | Desktop program |
| eM Client | Block only | Desktop program |
| Other CalDAV client | Block only | The effect of an empty calendar is unknown. A refused sign-in can be undone, deleted appointments cannot |

**Who is affected.** «Remove device» in «My calendars» and **Block by device setting** in the
backend affect that one device only, every other device keeps working unchanged. A password reset,
a blocked Joomla account, blocked calendar access, a revoked access and a discarded invalid key
block every device of the user, each by its own setting. **Revoke now** in the backend always
revokes at once without the clean-up, for a lost or stolen device. When the grant for a single
calendar is withdrawn, the device keeps its other calendars. The withdrawn calendar is no longer
listed and answers 404, to PROPFIND and REPORT as well. A «Block only» device never receives it
empty, a «Clean up» device only when the whole device is cleaned up later.

**Updating.** Devices created before this setting existed get **Clean up**, the behaviour so far.
**System checks** reports active Outlook devices set to **Clean up**. Set them to **Block only** if
they synchronise two ways with the main Outlook calendar.

A device that never connects again keeps its local copy. That is why the usage rule asks for a lock
code.

#### What the encryption protects, and what not

**In one sentence: the encryption protects when the database or a backup of it leaks, not when
somebody executes code on the server.** It is encryption at rest; end-to-end encryption is not
possible with CalDAV clients.

- **Protected:** a copy of the database alone (dump, database backup, SQL injection in any
  extension) shows no content and no times of calendar entries, no app password and no key. Of
  the bookings, the personal fields (names, addresses, phone, answers) are encrypted, while their
  dates, times, event types and states stay readable, because reminders and the slot calculation
  need them. The token feeds of the section "Calendar subscriptions" store only a keyed digest
  of their secret address (from 1.5.0; up to 1.4 it was stored in clear text, which let a copy of
  the database alone read every feed while the feeds were switched on). A row added or changed in
  the database without the server key grants nothing. A Super User without a grant sees calendar lists and the log, never
  contents. Active accounts with `core.admin` on the component can edit settings, delete valid
  foreign or orphan calendars (with `core.delete`), revoke any grant and assign an owner.
  Grants, including self-grants and owner assignments, require a password-authenticated session
  with an approved second factor and the administrator's unlocked own user key (not a calendar key),
  and obey the configured audience and external-role limits. A key-holding grant without genuine
  wraps remains pending: only a real key holder or authorised use of the offline recovery key can
  complete it. Administrative privilege never decrypts contents. Each grant is logged and mailed
  to the owner and managers. Revocation preserves the pre-change owner and effective managers
  as notification recipients, including a removed sole owner; the actor receives no copy.

- **Not protected:** anybody who executes code on the server, which includes a compromised
  extension, the hosting provider and anybody with access to the files: while a key holder's request
  runs, the calendar key is in memory, and such an attacker can also capture app passwords. A copy
  of database **and** files together (the server key is in the files) reveals when
  events take place and decrypts the personal fields of bookings, because both use server keys;
  the contents of calendar entries stay encrypted. Devices that never connect again. Booking mails to the team, which carry content and ICS as before.
- **The server key is recovery material.** Without it every app password, every server-side key and
  every encrypted booking field is lost, and the recovery key alone does not repair that; the way back
  is the key file from the backup, or the old `$secret` in `configuration.php` as long as the
  installation has no key of its own. That is why a copy is kept with the recovery key.
- **Password reset:** a reset by mail or a password set by an administrator gives a new key pair;
  the user's grants are suspended and the devices are blocked, each by its **When removed or
  blocked** setting. A manager grants again, or an
  administrator uses the recovery key. A password reset alone never gives anybody calendar access.
- **Losing the recovery key and every key holder** of a calendar loses that calendar's contents, by
  design.
- **Known residual risk:** while a calendar connected to an event type cannot be read at all, a
  forged booking request (a crafted POST, not the booking page) for a time the page did not offer
  is accepted, because the busy times of that calendar are unknown. The booking page itself offers
  only free times.

**Administrative ownership:** assigning an active team account writes a Manage grant and updates
the owner atomically. Without real wraps the new owner's grant is not effective; ownership alone
does not permit contents or personal-calendar management. The former owner's existing grant is
retained, not silently revoked. Revoke it separately if required: wraps are removed, the epoch
advances and rotation is marked due until a genuine key holder rotates. Administratively revoking
the current owner also clears ownership. Ordinary settings, revocation and deletion do not need MFA or
a keyring; changing external sharing retains its separate permission and MFA requirements.
The backend still enforces Joomla ACL, POST, CSRF and held edit ids.
Grant changes, recovery grants and revocations retain the pre-change owner and effective managers
as security-notice recipients, including when an ownerless calendar loses its last effective manager.

Component administrators may configure calendar links and remove inaccessible links on booking
pages, deliberately controlling public free/busy exposure without obtaining contents. The host
still needs real effective access to busy calendars and real Write access to the target, including
when the host is a Super User. Ordinary editors still need their own effective access as well.

#### Updating to 1.4.0

The update encrypts the personal fields of existing bookings in batches, inside the update itself;
whatever it does not finish is encrypted at the next visit of an administrator to the component,
independent of the Scheduler. This migration window lasts at most 7 days. **An update never makes
data unreadable:** a booking still in clear text after the window stays readable, is shown as «not
verified», and **System checks** warns and shows how many are left. The action **Encrypt now**
there finishes the migration. After the window nothing else encrypts clear text, so that clear
text planted in the database later is never taken for a genuine booking.

#### Restoring a backup

Grants, calendars and devices carry counters (epochs) that every key rotation, revocation and
device block raises. A signed anchor file,
`administrator/components/com_appointments-data/epochs.php`, keeps the highest value, so a row
from an older database copy no longer counts. This is the protection against played-back rows.

- **Database only restored**, from a backup older than the last key rotation, revocation or device
  block (or an older row written back into it): the affected calendars and users **stay closed**, on
  purpose; revoked grants and devices cannot come back this way. To open them, delete
  `administrator/components/com_appointments-data/epochs.php`, which deliberately resets the
  protection, and then revoke again every device and grant that was revoked after the backup was
  taken.
- **Files and database restored together** is a legitimate rollback, and the anchor goes back too.
  Revoke again every device and grant that was revoked after the backup was taken.
- **System checks** reports when the anchor file cannot be written or is not kept up to date (the
  protection is then off), and when an anchored value lies below the verified database value.
- The anchor belongs to one installation: a fresh installation without retained Appointments
  tables removes any leftover anchor. An uninstall that keeps the tables preserves the anchor
  outside the component directory; choosing to delete the tables removes it.

#### Privacy requests and retention

Joomla's privacy component (**Users → Privacy**) handles export and removal requests. There is no
index of e-mail addresses anywhere, because whoever holds the server key could test known
addresses against it.

- **Bookings** are decrypted on the server in batches and matched by the invitee's and guests'
  addresses.
- **Calendar entries** are searched only in the session of the person handling the request, and
  only in the calendars that person can unlock (owner, manager, or keys recovered with the recovery
  key). Removal deletes the matching booking copies as normal changes, so clients drop them at the
  next synchronisation. Matching entries of a calendar's own are only recorded for a decision, see
  «Retention and deletion rules»; Joomla's **Complete** stays blocked until each is decided. Entries
  with the address of a team member (an account in the internet calendar team groups) or of another
  calendar user are never changed automatically: the removal leaves them and reports their number
  for the administrator to review.
- **Never silently incomplete:** every calendar that could not be searched is named in the export
  and in the removal result, with the way to search it (sign in as a key holder, or use the
  recovery key).
- Searches, exports and removals are logged with counts only, never the address or content.

Each calendar has its own **Delete booking copies after (days)** (0–65535). Its default `0`
disables age-based deletion; it does not inherit booking retention or prevent separate removal of
cancelled, erased or orphan booking copies. With internet calendars enabled, the calendar-retention
task deletes a **booking copy** (an object with a booking id) after its last safely determined
occurrence ends before the UTC cutoff. Objects without a booking id (entries of the calendar's own,
whether written by a device or imported) are never deleted by age, whatever the value; see
«Retention and deletion rules». Booking rows and erasure audits are not touched either. A later
booking change can recreate a copy. The log records only the count.

The backend fields explain these separate lifecycles, UTC cutoffs, ranges and Scheduler prerequisites.
An empty event-type booking-retention value inherits the component setting; booking `0` processes
already ended bookings on the next task run, unlike calendar `0`. The configurable erasure audit
(default three calendar years) is separate from the fixed twelve-month internet-calendar log.
Calendar list/edit pages also explain administrative control versus real content keys and the
password-and-approved-MFA gate for creating one's own first key on backend Save.

**Components → Appointments → Help & tips** provides the complete generic setup guide, also
linked from the dashboard and component Options. It covers the first calendar, schedules and
booking menus, administrative rights versus content keys, grants/ownership/recovery, devices,
the separate retention lifecycles, privacy, mail and troubleshooting. The page remains accessible
to users with component management permission when internet calendars are disabled, releases no
personal keys and changes no setting. It supplements, rather than replaces, contextual field help.
Its topic fragments reserve space for the native sticky administrator toolbar, including wrapped
mobile actions, so navigation does not hide the topic heading or the start of its text.
Help uses immediate native scrolling so consecutive contents clicks do not move their targets
between pointer press and release; browser fragment history remains native.

On narrow administrator screens, the access table scrolls horizontally within its calendar card
so every grant action remains reachable without widening the page. Long page headings use the
administrator template's native ellipsis; the complete heading remains available to assistive
technology. Native calendar switches also fit their settings column when labels and controls
share a row, without clipping the control or widening the page. Long calling-code choices in
Options use Joomla's normal in-flow radio labels, keeping their description below the complete
choice text rather than overlapping it.

#### Replacing the token feeds

The internet calendars replace the token feeds of the next section, whose secret addresses
contradict default deny. From 1.4.0 the option **Subscription feeds with token** controls them: off
on a new installation, on after an update (never overwritten). Off, the feed address answers `404`
and the Calendar feeds view explains the replacement; on, the feeds work unchanged with a
deprecation notice. Version 2.0.0 removes the feeds. Move each feed user to an internet calendar
before that.

#### Testing with real clients

The [manual test plan for internet calendars](tests/manual/teamcalendars.md) checks every supported
client, including the clean-up and the refresh interval. It runs only against a test installation.

### Calendar subscriptions

Open **Components → Appointments → Calendar feeds** with component management and options
permission. The view lists one event-type feed per event type and one combined host feed per host.
Event credentials also require edit permission for that event. A combined host credential is
available and rotatable only when you may edit every event type included in that host's feed.
Each credential controls only that feed; rotating a host URL does not rotate its event-type URLs,
and vice versa. Rotation requires explicit confirmation and revokes the old URL immediately.

The database stores only a keyed digest of each credential ("h1:" plus HMAC-SHA256 over the
feed's scope, id and token, with a key derived from the server key), never the URL itself, so a
digest copied to another feed opens nothing there. Therefore the view cannot show an existing
URL: **Rotate credential** issues a new URL and shows it once, in that response only (no redirect,
session or message stores it). Copy it into your calendar client's subscription settings right
away; reloading the response rotates again. A new event type or host starts with a credential that
no URL matches until it is rotated for the first time. Normal event-type edits cannot restore an
old credential.

Updating to 1.5.0 converts every stored clear-text credential into its digest, so every existing
subscription keeps working without any action. A new installation over tables kept from an older
version converts them the same way. The conversion runs only then, once: a clear-text value
written into the database afterwards is never converted and never opens a feed. If the
conversion fails, the installer says so, the affected feeds answer 404, and the conversion stays
marked as pending: the next installation of the package repeats it. Rotating the feeds also issues
new addresses.

**Treat the full URL as a password.** Anyone who obtains it can read the calendar's appointment
details. Never put it in an invitee email, a public page, an error report or application logs.
Configure web-server and reverse-proxy access logs to redact the `token` query parameter or omit
query strings on the feed endpoint; the component cannot control infrastructure access logs.
Use HTTPS and private calendar clients. Feed responses are `noindex` and private/no-store, enforce
a keyed request limit and return the same generic 404 for missing calendars and wrong credentials.
Fixed-length credentials are compared in constant time before loading bookings or generating ICS;
unauthenticated requests cannot trigger calendar-sized database or serialization work.

Subscriptions are **read-only**: deleting a calendar entry does not cancel its booking. A
15-minute refresh is requested, but the client controls when it actually refreshes. ETags allow
an unchanged response to return 304. Feeds bound future entries by the booking horizon, include
90 days of history and retain cancellation tombstones for 30 days. Anonymised entries expose only
their anonymous slot metadata, never former contact, custom-answer or conference data.

For an individual booking, use **Export ICS** in the booking list. The download requires edit
permission on that booking's event type; credentials for subscription feeds are not included.

### Booking information

In **Options**, configure the booking data information text and your site's privacy notice: a
**menu item** (optionally with a section anchor such as `privacy`; on a multilingual site the menu
item's language association is followed) or, without a menu item, a **URL** such as
`/privacy#booking`. The privacy notice in the information column of the booking card and, where
there is one, the checkbox label link to it in a new window; without either setting both are plain
text. The component has no default for either setting, because only the site knows the
address of its privacy notice: set one before you publish a booking page. The information text explains what you collect and why; it is not a legal privacy
notice. The timing check requires at least two seconds after
rendering and expires after one hour; reload an expired form.

| Option | Values | Effect |
|---|---|---|
| **Privacy notice on the booking form** (`consent_mode`) | `notice` (default) | No checkbox; only the privacy notice with its link. A posted checkbox value is ignored. Unknown values behave the same. |
| | `acknowledge` | A required checkbox "I have taken note …"; a booking without it is refused at the checkbox. Nothing is stored. |
| | `consent` | A required consent checkbox. The booking stores `consent_utc` (UTC time of the booking) and `consent_version`, the sha256 of mode, language tag and the exact plain label text, so a changed wording is recognisable. Choose it only if your processing is based on consent. |
| **Maximum number of additional guests** (`max_guests`) | 0–50, default 10 | See below. |
| **Preselected calling code** (`phone_default_country`) | digits, for example `41` | See "Telephone". |
| **Calling code choice** (`phone_country_choice`) | 1 (default) visitor chooses, 0 only the preselected code | See "Telephone". |

The consent proof is shown in the administrator's booking detail, exported in the CSV and in the
formal privacy export, and kept on an anonymised booking: it is evidence of the consent and holds
no data of the person. Joomla's **System - Privacy Consent** plugin does not touch this form (it
extends only the registration and profile forms of com_users), but when enabled it can redirect a
logged-in user who has not yet accepted the site's privacy policy to their profile before any site
page, including the booking page.
**Name.** First name and last name are separate required fields (`booking[first_name]`,
`booking[last_name]`, at most 127 characters each). The booking stores both parts in
`invitee_first_name` and `invitee_last_name` and the full name "first last" in `invitee_name`, which
the calendar entry (`ATTENDEE;CN`), the host notice and `{invitee_name}` keep using. Bookings made
before version 1.3.0 get both parts derived from the stored full name by the update: the last word
is the last name, the rest the first name, a single word becomes the first name.

Additional guests are optional, deduplicated and limited by **Options → Maximum number of
additional guests** (`max_guests`, 0–50, default 10; 0 removes the guest field, and a guest list
submitted anyway is refused as a tampered form). The server-side check is authoritative; the
field hint and the error message state the configured number. The field is a closed disclosure
("Invite further guests") that opens when it holds a value or an error.

**Telephone.** An event type whose location is *Telephone: host calls invitee* or *Telephone:
invitee calls host* always asks for the invitee's telephone number. It is a fixed, required field
next to name and email address, stored in the booking's `invitee_phone` column and therefore shown
in `{invitee_phone}` of the mails, the administrator's booking detail and CSV export, and erased
with the other contact data. Custom telephone fields of other event types keep filling
`invitee_phone` with their first answer as before; on a telephone event type the fixed field takes
precedence and custom telephone answers are only kept with the other custom answers.
Every telephone field has a calling-code selector and a number field. **Options → Preselected
calling code** (digits only, for example `41`) preselects a code. With **Options → Calling code
choice** set to *Only the preselected calling code* and a valid preselected code, every telephone
field accepts only numbers with that code: an empty selector means that code, and another code,
chosen or typed with `+` or `00`, is refused at the field. The visitor may also type the
whole international number starting with `+` or `00`; the code is then read from the number.
Spaces, brackets, dots, slashes and hyphens are ignored, and a single national trunk zero is
dropped ("+41 099 …" is stored as `+4199…`), except for the calling codes whose national numbers
keep it (Italy, San Marino, Vatican City, Côte d'Ivoire, Benin, Republic of the Congo). Numbers are
stored in E.164 form, at most 15 digits.
The number after the calling code must have a plausible length. For the calling codes whose
national numbers have one fixed length it must have exactly that length: 10 digits for North
America (+1) and for Russia and Kazakhstan (+7), 9 for France (+33), Spain (+34), Switzerland (+41)
and Portugal (+351), 8 for Denmark (+45). Swiss voicemail numbers, 860 followed by a nine-digit
number, have 12 digits after +41. Every other calling code needs at least 3 digits, and at most 15
digits together with the code. A number that
does not fit ("+41 123") is refused at its field with a message that the number has too few or too
many digits for its calling code.
With the default **Calling code choice** the preselected code is only a preselection: a visitor
with a foreign number chooses another code or types the number with `+`.

A telephone event type that collected the number through a custom telephone field (before the
fixed field existed) asks twice after the update. Unpublish that custom field; do not delete it, so
the answers already stored with earlier bookings keep their label in the booking detail. Those
bookings already have `invitee_phone` filled from the custom field, so no data has to be moved.

Invalid input is reported at the field it concerns, all fields in one round trip: the control gets
`aria-invalid="true"` and `aria-describedby` pointing to its message, and the first invalid control
receives the focus. An answer longer than its field allows (first and last name 127 characters,
e-mail address and text field 255, textarea 8000, or the field's own «Maximum characters») gets
the length message with that number, not the message of a missing or invalid value. A missing
telephone number marks the number field only, not the preselected calling code. A missing consent
and a missing confirmation on the reschedule, cancel and erase pages each have their own message. Only problems the visitor cannot fix in a field (an
expired or tampered form, too many attempts, a time just taken) appear as a message above the form.

Dates and times follow the site language: the month and the day are written in words with the
weekday and month names of the installed Joomla language, times read `09:00`, and the time zone is
stated once per page. The patterns are the `COM_APPOINTMENTS_DATE_FORMAT_*` keys of the component
language file and can be changed with a language override. The reschedule, cancel and erase pages
show the appointment in the invitee's time zone, like the booking page.

The booking page shows the times in the schedule's zone. The **Time zone** field below the calendar
is always visible and shows the zone of the times. Without JavaScript it is a normal select with a
button that applies the choice. The booking script switches to the browser's zone on arrival
(unless the address names a zone already) and turns the field into a button with the name of the zone in the page language as the browser knows it (for example "Mitteleuropäische Zeit", the identifier as tooltip) and its
current time: it opens a panel with a search field (an ARIA combobox) over the list of zones (an
ARIA listbox, each zone with its name and current time from the browser) and a switch between the
12-hour and the 24-hour clock. Arrow keys, Page Up and Page Down move through the list, Enter
chooses and Escape closes. The clock applies to every time of the page; it starts from the
language (`COM_APPOINTMENTS_CLOCK_DEFAULT`, `24` in all three bundled languages, 12-hour times use
`COM_APPOINTMENTS_DATE_FORMAT_TIME_12`) and a switched clock is the address parameter `clock`.

The displayed zone never changes the stored UTC appointment. Public times always come from the
schedule, including its clock-change conventions. If someone else takes a time while the form is
open, submission returns to the times of the same day with a friendly message and refreshed slot
choices; an address of step 2 whose time is no longer offered shows the times of its day with the
same message. A refusal the visitor can fix in a field returns to step 2 of the same time.
Confirmation pages require the submitting browser's session and are not public booking lookups.
The booking page (which shows a refused submission again with the visitor's own entries), the
confirmation, the signed pages, their receipts, the guest removal page and the activation page of
the internet calendars are kept out of Joomla's page cache (they exclude themselves from
**System - Page Cache**, which ignores the browser cache headers), so a cached copy never hands
their entries, links or form tokens to another visitor. The list of event types stays cacheable.
Installing or updating the component empties the site's page cache, so no page that an earlier
version let it store is served afterwards.
Public requests use the directly connected address for rate limiting, not untrusted forwarding
headers: an IPv4 address counts on its own, an IPv6 address counts together with its whole /64
network (one connection usually holds all of it), an IPv4-mapped IPv6 address as its IPv4 address.
The rate limiter stores only a keyed hash. The raw address reaches a booking only inside its
encrypted origin record, see [Origin of bookings](#origin-of-bookings-campaign-attribution).

### Origin of bookings (campaign attribution)

Every booking stores how the visitor reached the site, so a campaign can be evaluated per booking
and as a whole at any time. A typical path: a landing page (any Joomla page, for example an article
reached through `?utm_source=linkedin&utm_campaign=…`) whose button leads to the booking page. The
component option **Origin of bookings** (`attribution_capture`) is **off by default**: switch it on
only after your site's privacy notice names this processing (campaign parameters and click IDs,
referrer, landing and booking page, device, browser and IP addresses). While it is off nothing is
recorded, stored or counted.

**How it is recorded.** The bundled plugin **System - Appointments origin of bookings** records every
page view of the site in the visitor's Joomla session, the component's own pages also without it.
Only GET requests of HTML pages count, never an Ajax, raw or JSON request. There is no cookie of its
own, no script and no form field: a value posted with the booking form never reaches the record.

- The first page view of the session keeps its time, path and query and IP address.
- A page view that carries a `utm_*` parameter or a click ID, or arrives from another host (the
  Referer header, «www.» counts as the same site), is a *touch*. The first touch is kept. The last
  touch is replaced only by a touch with other parameters or by an arrival from another external
  host, never by internal navigation (also with the same parameters), a direct visit or a reload of
  the same touch. A touch keeps a referrer host only when it came from another site.
- The booking adds what its own request tells. The booking page is the page the form was sent from
  (its Referer on the site itself), else the last page of the session.

**What is stored**, as JSON in the encrypted column `attribution` of the booking:

| Field | Content |
|---|---|
| `first_seen_utc` | Time of the first page view of the session (UTC) |
| `landing_url` | Path and query of that first page view |
| `landing_ip` | IP address of that first page view |
| `first_touch`, `last_touch` | Each with `time_utc`, `landing_url` (path and query), `referrer` (the URL as the browser sent it), `referrer_host` and `parameters`: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `utm_id`, `gclid`, `gbraid`, `wbraid`, `fbclid`, `msclkid`, `li_fat_id`, `ttclid`, `twclid`, `mc_cid`, `mc_eid` |
| `page_views` | Page views of the session before the booking, the booking page included |
| `booking_page_url` | Path and query of the page the booking form was sent from |
| `booking_ip` | IP address of the booking request |
| `accept_language` | The browser's Accept-Language header |
| `user_agent` | The User-Agent header as sent |
| `device`, `browser`, `os` | Derived from the User-Agent: `desktop`, `mobile`, `tablet`, `bot` or `unknown`, the browser family and the operating system (an iPad that presents itself as a Mac counts as a desktop) |

The visitor's time zone is the booking's `invitee_timezone`, as before. Every value is valid UTF-8
without control or format characters and at most 2048 characters (Accept-Language 512). A whole record is at most 64 KiB of JSON: one that would be larger (only crafted values get there) keeps the first 256 characters of each value. Only the
parameters listed above are kept. URLs lose their fragment, a user name and password before the
host (up to the last `@` before the host), every query parameter whose name contains a word that
suggests a credential (`token`, `signature`, `secret`, `password`, `pwd`, `key`, `auth`, `session`,
`sid`, `code`, `nonce`, `hash`, `otp`, `ticket`, `mail`, `jwt`, `bearer`, `credential`, `activation`,
`invite`, `reset`, `verify`, `confirm`, `magic`, and `sig` alone or as `…_sig`), Joomla form tokens,
and every query parameter whose value looks like a token whatever its name:

- a JSON Web Token (`eyJ…` with at least two dot-separated parts), or
- a value of at least 32 characters made only of letters, digits and `-_.~+/=` in which a run of at
  least 12 characters between the separators `-`, `_`, `.` and `~` mixes letters and digits: a hex
  or Base64 token, a signed link, a session ID, a UUID.

Readable values keep letters and digits in separate words and stay, also when they are long, for
example `campaign=spring-2026-linkedin-retargeting-switzerland`. The campaign parameters and click
IDs above are never removed, whatever their values look like: a click ID is an opaque string by
design.

**Not collected.** Screen and viewport size would need a script that reads properties of the
device. That is an access to the visitor's terminal equipment, which needs consent under the
ePrivacy rules, and a known fingerprinting signal. The device class from the User-Agent answers the
marketing question without it. Browsers usually send only the origin of another site as referrer
(`strict-origin-when-cross-origin`), so `referrer` is often just `https://www.linkedin.com/`. The
session ends with Joomla's session lifetime: a visitor who books after it has expired is recorded
as a direct visit with the booking page.

**The channel** sums the record up: Google, Bing, LinkedIn, e-mail, another website, direct, a
caller from Close, or not determinable. The rules are those of the
[origin channel](#campaign-parameters-of-the-bookings-origin) for the last campaign visit. It is
derived from the stored record when it is shown and not stored itself, so an update migrates
nothing: a booking without a record shows `–`, and any other one the channel its record supports.
It is an indication, not proof: anybody can change the parameters of a link.

**Where it is shown.** The channel in the column **Channel** of the booking list and as the first
line of the origin on the booking. The whole record to the host only: on the booking in the administrator,
in the bookings CSV export (every field a column of its own, see
[Booking administration and system checks](#booking-administration-and-system-checks)), in the
formal privacy export and, without personal data, in the campaign statistics.

**Mails and calendar entries show only the channel and the campaign name.** The `{attribution}` line of the host mails
(the `host_*` and the content `calendar_*` defaults: confirmation, approval, change, cancellation and
the reminders, see [Email templates](#email-templates)) and the DESCRIPTION of the host's calendar
entry show «Channel: name» (a name from the fixed list above) and, with a campaign, «Campaign: name»
with `utm_campaign` of the last campaign visit, else of the first, and nothing else of the origin: no IP address, device, browser, operating system, User-Agent, browser
language, referrer, landing or booking page, click ID or page count. Without a stored origin
there is no line at all. The copy of a booking in a target calendar (internet calendars), which every
user of that calendar can read, shows neither of them. The reason: mails and calendar entries are copies outside the website. They are neither
encrypted nor anonymised after the retention period (for example 30 days) like the booking, so they
must not carry what the privacy notice promises to keep only encrypted and for that period. The
rendering is in the code, not in the template text: an edited template cannot show more than the
channel and the campaign name either. Never in a mail to the booking person or a guest or on a page of the booking
person.

**Close receives only the origin summary, and only when a profile asks for it.** With the profile
option **Transfer origin of the booking** (off by default), the origin channel, the referring
website as its domain, the landing page as its path, and `utm_source`, `utm_medium`,
`utm_campaign`, `utm_content` and `utm_term` of one campaign visit go into the booking Note and,
where mapped, into Lead fields (empty ones only on an existing Lead), see
[Campaign parameters of the booking's origin](#campaign-parameters-of-the-bookings-origin). Nothing
else of the record reaches Close: no click ID, IP address, device, browser, User-Agent, full
referrer URL or query. Output is escaped text: the administrator page and the HTML mail
never render a value as markup.

**Retention.** The record is one of the booking's personal fields: it is erased with them by the
deletion link, a formal privacy request, the retention task (for example 30 days after the end of
the appointment) and an erasure in the administrator, and it goes with the row in the delete mode.
**In the session** the component keeps only what the booking needs: the first visit with its single
IP address (never one per page view), the first and last touch, the page count and the last page.
Joomla removes it with the session at the end of the configured session lifetime. A stored booking
takes the values over encrypted, and the component removes them from the session as soon as the
booking is committed (also when the conference link or a mail fails afterwards), so a
later booking in the same session starts anew. With the option off nothing is kept, and values of
an earlier visit are removed at the next page view.

**Campaign statistics without personal data.** Each booking with a record also gets a row in
`#__appointments_campaign_stats`: booking ID, day of booking
(UTC), event type and its title at that
time, `utm_source`, `utm_medium`, `utm_campaign` and the referrer host of the last touch (else the
first), each cut at 100 characters, a value that looks like an e-mail address or a telephone number (nine or more digits),
also percent-encoded,
replaced by `(redacted)`, compared exactly (`Launch` and `launch` are two campaigns), and the current state. No name, address, URL, click ID, IP
address or device. The row is written in the booking's own transaction and follows its state.
The erasure of the booking (also in the delete mode) moves it, in the same transaction, into
`#__appointments_campaign_totals`: per day, event type, campaign, referrer host and state only the
number of erased bookings, without booking ID or row ID, and deletes the row. Nothing per booking
remains of an erased booking, and the evaluation of a campaign stays possible after the bookings are
anonymised or deleted.
**Export campaign statistics** in the bookings toolbar downloads the number of bookings and the
number per state (pending, confirmed, cancelled) per day, event type and campaign (rows and counts
added up), filtered by event
type and by the day of booking (the list's from and to dates). The statistics of a deleted event
type stay, named by its title at booking time, and only a component administrator exports them.
Owner decision of 16.11.2026: these statistics stay after the bookings are anonymised, so campaigns can be
evaluated at any time, and the full origin of a booking is visible to whoever may open the booking,
with the same permission as its personal data. Writing the row never fails a booking, except a
database lock conflict that already rolled the booking back. Campaign names are whatever the link carried: never put
personal data into `utm_*` values.

### Page markup and styling

Each public page sets its own browser title and main heading when the active menu item does not
point at it: the event type's title for a booking page below an *Event types* item, the
confirmation heading and the heading of the reschedule, cancel or erase page in the frame of a
booking page. When a menu item points at the page (for one
event type: at that event type), its browser page title (or else its menu title) applies and its
page heading replaces the default heading when the menu item shows the page heading. In both
cases Joomla's **Site Name in Page Titles** setting applies. Summaries name the end date of an
appointment that crosses midnight in the displayed zone.

**Information column.** Each event type chooses in **Display → Information column** what the
column beside the calendar shows: *Company logo and appointment* (an optional
logo from the media manager; the default, also for event types created before this setting) or
*Person with photo* (an optional photo shown as a circle, a name and an optional role), or
*Appointment only* (no image at all, for example when the site header already shows the logo). All
three show the title, duration, location type, description and location text, and on step 2 the
chosen date, time and time zone. An empty image, name or role is left out, and an unknown value falls back to
the logo layout. Images are local paths chosen in the media field; a relative path is made
absolute so it also resolves below a menu item's address. **Display → Title** places the title of
the event type *In the card* (the default, at the top of the information column) or *Above the
card* (as a heading above the card, aligned with its left edge, for all three layouts). Either way
it is the one main heading (`h1`) of the page.

**Step 1.** From the first view the card has its full width: the times column stands beside the
calendar and asks the visitor to choose a day until one is chosen, so the card does not grow when
the times appear (on a narrow column the calendar and the times stay views of their own). The
times legend shows the weekday and date without the year, which the month title already names;
screen readers hear the full "Available times on …" wording. The time zone field stands below the
times, with its label **Time zone** in the small size.

**Step 2.** One field per row, each as wide as the form (at most `--appointments-field-max-width`):
first name, last name, email, the telephone for telephone appointments, the custom fields and the
further guests. Every required field carries the same `*` after its label
(`.com-appointments-required`, hidden from screen readers, which hear that the control is
required). A telephone field is one input group: the calling code before the number, a select or,
with **Only the preselected calling code**, a fixed prefix with the flag of the country (the image
of Joomla's language switcher, when the code belongs to one country). The further guests are a text
field of addresses separated by commas, with a hint naming the maximum (**Maximum guests**); the
booking script turns it into chips: an address becomes a chip with Enter, a space, a comma or a
semicolon, pasted text becomes one chip per address, Backspace in the empty field removes the last
chip, and an invalid address or one beyond the maximum is marked. The server checks the list either
way. With the script the browser checks the form before sending and shows its messages at the
fields like a refusal of the server. On a narrow column the information column of step 2 keeps the
chosen date, time and zone and leaves out the description and the location text.

**Privacy notice.** With a configured privacy notice (menu item or address) the information
column ends with one short sentence that links to it, in every step and in the small size. It is
the only privacy text of the page with the default **Privacy notice on the booking form** *Notice
only*; the checkbox modes add their checkbox to step 2.

**Stylesheet and script versions.** The page loads the stylesheet and the booking script with the
CRC32 checksum of the served file as version (`appointments.css?1a2b3c4d`), also for a template
override of the file. A browser that keeps a static file for days therefore never combines an old
stylesheet or script with new markup after an update.

**Customisation.** The public pages are template-neutral: Joomla's standard form classes plus
`com-appointments-*` hooks. The bundled stylesheet draws a neutral look (a card with the
information column, round days, a column of times with a **Next** button on the chosen time) from
CSS custom properties on `.com-appointments`. A site template restyles the pages by setting them,
for example in its `user.css`:

```css
.com-appointments {
    --appointments-accent: #000;
    --appointments-accent-hover: #333;
    --appointments-radius: 0;
    --appointments-font-heading: "My Display Font", sans-serif;
}
```

The values must come after the component stylesheet or carry a more specific selector (for example
`body .com-appointments`). A template stylesheet registered in the template's `index.php` comes
after it, because the component registers its own stylesheet first.

The layout adapts to the width of the template's content column (container queries on
`.com-appointments-container`), not only to the screen. Below 36rem the steps stand one after the
other without a card frame, with one column of fields. From 36rem the page is a card with the
calendar and the times side by side and the information as a bar above them, from 54rem the
information is a column of its own beside them. The card is only as
wide as its content (information column, calendar, times and the card paddings), so a wide content
column keeps a compact card. The two thresholds follow from the default sizes below; a template
that makes the days, the times column or the information column much wider should check the
narrower widths.

| Property | Default | Used for |
|---|---|---|
| `--appointments-accent` | `#0b57d0` | Primary buttons, available days, the times, the selected day, the loading bar |
| `--appointments-accent-contrast` | `#fff` | Text on the accent colour |
| `--appointments-accent-hover` | `#0842a0` | Primary buttons on hover and keyboard focus |
| `--appointments-accent-hover-contrast` | `#fff` | Text on the hover colour |
| `--appointments-accent-soft` | accent at 10 % | Background of available days, month arrows and the confirmation mark |
| `--appointments-selected` | `#3c4043` | Background of the chosen time |
| `--appointments-selected-contrast` | `#fff` | Text of the chosen time |
| `--appointments-selected-border` | selected colour | Border of the chosen time |
| `--appointments-selected-border-width` | `1px` | Border width of the chosen time, for example `2px` for an outline without fill |
| `--appointments-slot-hover-background` | surface | Background of a time on hover |
| `--appointments-nav-background` | accent soft | Background of the month arrows |
| `--appointments-nav-hover-background` | accent soft | Background of the month arrows on hover |
| `--appointments-nav-hover-border-color` | accent | Border of the month arrows on hover |
| `--appointments-surface` | `#fff` | Background of the card, the time buttons and the list entries |
| `--appointments-surface-alt` | `#f6f7f9` | Background of the summary and of secondary buttons on hover |
| `--appointments-text` | `#1f2328` | Text and headings |
| `--appointments-muted` | `#59636e` | Secondary text: meta line, weekdays, notes |
| `--appointments-unavailable` | muted | Days without free times |
| `--appointments-unavailable-opacity` | `0.6` | Opacity of those days (`1` for a flat colour) |
| `--appointments-border-color` | `#d0d7de` | Card, column and secondary-button borders |
| `--appointments-border` | `1px solid` border colour | The border shorthand of card, columns and list entries |
| `--appointments-error` | `#b3261e` | Field errors and the danger button |
| `--appointments-focus` | accent | Focus outline of every control |
| `--appointments-radius` | `0.5rem` | Card, fields, list entries |
| `--appointments-button-radius` | radius | Buttons and time buttons |
| `--appointments-day-radius` | `50%` | Calendar days and month arrows (`0` for squares) |
| `--appointments-shadow` | soft shadow | Card shadow (`none` for a flat card) |
| `--appointments-font` | `inherit` | Text font of the pages |
| `--appointments-font-heading` | `inherit` | The main heading (event type title, confirmation) |
| `--appointments-heading-weight` | `700` | Weight of the main heading |
| `--appointments-heading-size` | `1.5rem` | Size of the main heading |
| `--appointments-page-title-gap` | `1.5rem` | Space between the title above the card and the card |
| `--appointments-font-subheading` | heading font | Step, month and summary titles |
| `--appointments-subheading-weight` | heading weight | Weight of those titles |
| `--appointments-label-weight` | `600` | Field labels and the times legend |
| `--appointments-label-letter-spacing` | `normal` | Field labels |
| `--appointments-button-font` | `inherit` | Button font |
| `--appointments-button-size` | `1rem` | Button text size |
| `--appointments-button-weight` | `600` | Button text weight |
| `--appointments-button-transform` | `none` | Button text transform, for example `uppercase` |
| `--appointments-button-letter-spacing` | `normal` | Button letter spacing |
| `--appointments-strong-weight` | `600` | Emphasised text: the chosen date, time and zone, names, summary terms, field errors |
| `--appointments-meta-weight` | strong weight | Duration and location type in the information column |
| `--appointments-weekday-weight` | strong weight | Weekday letters of the calendar |
| `--appointments-small-size` | `0.875rem` | Small text: time-zone line, field hints, consent note, location text, errors |
| `--appointments-step-title-size` | `1.125rem` | Step and summary titles |
| `--appointments-month-size` | `0.9375rem` | Month title of the calendar |
| `--appointments-day-font-size` | `0.9375rem` | Day numbers of the calendar |
| `--appointments-weekday-size` | `0.6875rem` | Weekday letters of the calendar |
| `--appointments-slot-font-size` | `1rem` | The times |
| `--appointments-field-background` | surface | Background of text fields and lists |
| `--appointments-field-border-color` | border colour | Border of text fields and lists |
| `--appointments-field-border-width` | `1px` | Border width of fields, for example `0 0 1px` for an underline |
| `--appointments-textarea-border-width` | field border width | Border width of multi-line fields |
| `--appointments-field-radius` | radius | Corner radius of fields |
| `--appointments-field-max-width` | `none` | Maximum width of a field |
| `--appointments-field-font-size` | `max(1rem, 16px)` | Text size in fields; below 16 px iOS zooms into the page |
| `--appointments-field-padding` | `0.5rem 0.75rem` | Inner padding of fields |
| `--appointments-field-line-height` | `1.5` | Line height in fields |
| `--appointments-field-min-height` | touch target | Minimum height of fields |
| `--appointments-field-gap` | `1rem` | Space between the fields of step 2 |
| `--appointments-label-size` | `inherit` | Text size of field labels |
| `--appointments-label-gap` | `0.375rem` | Space between a label and its field |
| `--appointments-error-size` | small size | Text size of field errors |
| `--appointments-error-weight` | strong weight | Weight of field errors |
| `--appointments-tel-gap` | `0.5rem` | Space between calling code and number (`0` when the group draws one line) |
| `--appointments-tel-border-width` | `0` | Border width of the telephone group in the field border colour, for example `0 0 1px` with fields drawn as a line |
| `--appointments-tel-prefix-background` | surface alt | Background of a fixed calling code |
| `--appointments-chip-background` | surface alt | Background of a guest chip |
| `--appointments-chip-radius` | radius | Corner radius of a guest chip |
| `--appointments-zone-label-weight` | `400` | Weight of the label **Time zone** |
| `--appointments-check-size` | `1.25rem` | Size of checkboxes and radio buttons |
| `--appointments-gap` | `0.75rem` | Gap between list entries |
| `--appointments-target` | `44px` | Minimum size of every touch target |
| `--appointments-day-size` | `2.5rem` | Diameter of a calendar day (never below the touch target) |
| `--appointments-calendar-width` | seven days plus `0.75rem` | Maximum width of the month calendar |
| `--appointments-card-padding` | `1.25rem` | Inner padding of the card columns and the confirmation |
| `--appointments-max-width` | `66rem` | Outer width limit of the booking page; the card itself is only as wide as its columns |
| `--appointments-narrow-width` | `42rem` | Width of the list, confirmation and manage pages |
| `--appointments-info-width` | `16rem` | Width of the information column beside the step |
| `--appointments-times-width` | `12rem` | Width of the times column beside the calendar |

Markup changes go into Joomla template overrides (**System → Site Templates → your template →
Create Overrides → com_appointments**), which copies the files to
`templates/<template>/html/com_appointments/`. Each part of the booking page is a file of its own:

| File | Part |
|---|---|
| `eventtype/default.php` | The booking page: the card, the information column, the step title and the step (also the time-zone choice) |
| `eventtype/default_info_logo.php` | Information column, layout *Company logo and appointment* |
| `eventtype/default_info_person.php` | Information column, layout *Person with photo* |
| `eventtype/default_info_event.php` | The event details every column layout shows, with the chosen time on step 2; on its own the layout *Appointment only* |
| `eventtype/default_zone.php` | The time zone field below the times: the select and the panel of the booking script |
| `eventtype/default_zone_note.php` | The sentence naming the zone of the times, read by screen readers with the field (also sent with the background update) |
| `eventtype/default_privacy_note.php` | The privacy notice at the foot of the information column |
| `eventtype/default_picker.php` | Step 1: calendar and times; also the whole response of the slot endpoint |
| `eventtype/default_details.php` | Step 2: the details form |
| `booking/default.php` | Step 3: the confirmation |
| `eventtypes/default.php` | The list of event types |
| `manage/default.php` | The reschedule, cancel and erase pages |

An override must keep the ids, the `data-appointments-*` attributes and the form field names it
copies, because the booking script and the server rely on them.

| Part | Structure and classes |
|---|---|
| Page | `.com-appointments` plus the view (`-eventtypes`, `-eventtype`, `-confirmation`, `-manage`), inside it `.com-appointments-container` (centred column, `max-width: var(--appointments-max-width)`, on the other views `--appointments-narrow-width`); on the booking page `[data-appointments-view]` with `data-step="time"` or `"details"`, the part the script replaces |
| Way back | `a.btn.com-appointments-return`, the button **Back** (on a form **Cancel**) at the top of the booking page and below the confirmation, manage and guest pages; left out on a *Book an appointment* menu item unless its **Navigation** options show it |
| Card | `#appointment-booking.com-appointments-layout` with `.com-appointments-layout-time` or `-details`, `.com-appointments-layout-day` while the times of a day are shown and `.com-appointments-info-logo` or `-person`; inside it `header.com-appointments-info.com-appointments-header` and `.com-appointments-main` |
| Information column | On step 2 first `a.btn.btn-outline-secondary.com-appointments-back[data-appointments-step]`; the logo `.com-appointments-info-media.com-appointments-info-logo > img.com-appointments-logo`, or the person `.com-appointments-info-media.com-appointments-host` with `img.com-appointments-host-photo` and `p.com-appointments-host-text` (`.com-appointments-host-name`, `.com-appointments-host-role`); then `h1.com-appointments-heading`, `ul.com-appointments-meta` (`li.com-appointments-duration`, `li.com-appointments-location-type`, on step 2 `li.com-appointments-selected` with `.com-appointments-selected-date` and `.com-appointments-selected-time`, and `li.com-appointments-selected-zone`, each with an inline `svg.com-appointments-icon`), `.com-appointments-description` and `p.com-appointments-location` |
| Step title | `h2#appointment-step-title.com-appointments-step-title` (`tabindex="-1"`, receives the focus after a step change) with a visually hidden "Step 1 of 3:" |
| Date and time | `form#appointment-time-form.com-appointments-time-form` (GET) around `#appointment-picker.com-appointments-picker` (layout `default_picker.php`; `.com-appointments-picker-day` and `data-day` once a day is chosen) with `.com-appointments-picker-grid` (calendar and `#appointment-times.com-appointments-times`), `p.form-text.com-appointments-zone-note#appointment-zone-note` and the hidden `timezone`; while the script loads it carries `aria-busy="true"` (progress cursor, a loading bar as `.com-appointments-calendar-nav::after`, the previous times disabled) |
| Time zone | `.com-appointments-zone-line` with the visually hidden `p#appointment-zone-note` and `form#appointment-zone-form.com-appointments-zone-form` (GET): `label.com-appointments-zone-label`, `.com-appointments-zone-row` (`select.form-select.com-appointments-zone-select`, `button.btn.btn-secondary.com-appointments-zone-submit`, hidden while the script runs) and `[data-appointments-zone].com-appointments-zone-picker` (hidden until the script shows it: `button.com-appointments-zone-button` with `.com-appointments-zone-current` and `.com-appointments-zone-now`, the panel `.com-appointments-zone-panel[role=dialog]` with `input.com-appointments-zone-search[role=combobox]`, `.com-appointments-clock` of two `button.com-appointments-clock-option[aria-pressed]` and `ul.com-appointments-zone-list[role=listbox]` of `li.com-appointments-zone-option`). The manage page keeps `form.com-appointments-zone` |
| Calendar | `section.com-appointments-calendar` with `nav.com-appointments-calendar-nav` (arrow buttons `a.btn.btn-outline-secondary.com-appointments-calendar-prev` / `-next` with `aria-label`, an inline chevron `svg.com-appointments-icon`; the way back from the current month is `span.disabled`; `h3.com-appointments-calendar-title`) and `table.com-appointments-calendar-grid` of always six weeks: a `thead` row of `th.com-appointments-weekday > abbr[title]` from Monday, `td.com-appointments-day-cell` (empty cells add `.com-appointments-day-empty`) holding `a.com-appointments-day.com-appointments-day-available` (selected day: `.com-appointments-day-selected`, `aria-current="date"`) or `span.com-appointments-day.com-appointments-day-unavailable` |
| Times | `a.btn.com-appointments-back.com-appointments-times-back` (back to the calendar, narrow columns only), `fieldset.com-appointments-slots` with `legend.com-appointments-slots-legend` and `.com-appointments-slot-list` of `div.form-check.com-appointments-slot` (`input.form-check-input.com-appointments-slot-input[type=radio][name=start]`, visually hidden; `label.form-check-label.com-appointments-slot-time`, the visible time button; `button.btn.btn-primary.com-appointments-slot-next`, shown for the checked time only), or `p.com-appointments-empty` |
| Details | `form#appointment-details-form.com-appointments-form.com-appointments-booking` (POST) with `section#appointment-details.com-appointments-step.com-appointments-step-details` and the hidden `booking[start]` and `booking[timezone]` |
| Form | `form.com-appointments-form` (manage pages `.com-appointments-manage-form`); on the booking page the fields stand in `.com-appointments-fields`, one field per row, one `div.com-appointments-field` per field with `label.form-label`, `input.form-control` / `textarea.form-control` / `select.form-select` and `div.form-text.com-appointments-field-description`; choice fields are `fieldset.com-appointments-field.com-appointments-field-group` with `legend.form-label` and `div.form-check` entries; telephone fields are `div.input-group.com-appointments-tel` with `select.com-appointments-tel-country` or, for a fixed code (`.com-appointments-tel-fixed`), `span.input-group-text.com-appointments-tel-prefix` (`img.com-appointments-tel-flag`, `.com-appointments-tel-code`), and `input.com-appointments-tel-number`, the fixed one in `.com-appointments-field-phone`; guests in `details.com-appointments-guests` with `textarea#booking-guests[data-appointments-guests]`, which the script hides behind `.com-appointments-chips` (`ul.com-appointments-chip-list` of `li.com-appointments-chip`, invalid ones `.is-invalid`, each with `button.com-appointments-chip-remove`, and `input.com-appointments-chip-entry`) |
| Privacy notice | `p.com-appointments-privacy-note` with `a.com-appointments-privacy-link`, the last element of the information column |
| Checkboxes | `div.form-check` with `input.form-check-input` and `label.form-check-label` (no margin, centred with the box); with a checkbox mode the consent `.com-appointments-privacy > .com-appointments-consent` with the link `a.com-appointments-privacy-link` and `p.form-text.com-appointments-consent-text`, confirmation `.com-appointments-confirm` |
| Errors | The control gets `.is-invalid`, `aria-invalid="true"` and `aria-describedby`; the message is `div.invalid-feedback.com-appointments-field-error` with the id `booking-<field>-error` or `manage-<field>-error` (the browser's check before sending: `<control id>-check`) |
| Actions | `div.com-appointments-actions` with `button.btn.btn-primary` (cancel and erase: `btn-danger`) |
| Confirmation | `#appointment-confirmation.com-appointments-card.com-appointments-confirmation-card.com-appointments-state-<0/1/2>` with `span.com-appointments-confirmation-mark`, `h1.com-appointments-heading` ("Appointment confirmed", "Appointment received" while it awaits approval, "Appointment cancelled"), `p.com-appointments-status` (see Result), `h2.com-appointments-title`, `dl.com-appointments-summary`, `p.com-appointments-join > a.btn.btn-primary`, and `.com-appointments-confirmation-actions` with `a.com-appointments-calendar-add` (the `.ics` download), `a.com-appointments-reschedule` and `a.com-appointments-cancel`, then `p.com-appointments-confirmation-note` |
| Summary | `h2.com-appointments-title`, `dl.com-appointments-summary` (date, time, time zone, location or email address), `p.com-appointments-status` |
| Result | A completed form shows its outcome as `p.com-appointments-status[role=status][tabindex=-1][autofocus][data-appointments-result]`: the confirmation, the completed manage page inside `div#appointment-result.com-appointments-manage` and the page with the app password of a new device. A successful booking redirects to `#appointment-confirmation` and a successful reschedule, cancellation or erasure to `#appointment-result`, so the outcome is in the first screen even below modules the template places above the component. A fragment keeps the browser from running `autofocus`, so the booking script focuses the status there; the device page is the answer to its form and relies on `autofocus`. Messages queued for the outcome (a notification email that could not be delivered, a missing or unreleased conference) are taken from Joomla's message queue and shown inside the result as `div#appointment-notices.com-appointments-notices` with one `div.alert.alert-<type>.com-appointments-alert` each; the status names them with `aria-describedby="appointment-notices"`, so they are in view and read out with it instead of above the component. A template override of the confirmation or the manage page may not print them, so with an override they stay in Joomla's message queue and the template shows them as before; the booking script focuses that live system-message region when an override leaves the notices there. On the confirmation, the stored warning of a failed conference (`p#appointment-conference-missing`, also after a reload) is part of the same `aria-describedby`. A refused field-error submission has no fragment or result, so the browser's native autofocus stays on the first invalid field; if the time is missing or malformed and no slot control can receive focus, `#booking-start-error` is the focusable alert. A page-level Joomla message is focused in its live system-message container only when a server-provided booking error or retained result notice requests it, no field, modal or success result already owns focus, and the visitor has not interacted |

**Override notice focus.** An explicit queued-warning request on a result override takes
precedence over that override's result autofocus, including a copy of the current layout.
The visible system-message container receives focus after Joomla renders it and is added to the
result's `aria-describedby` without removing existing descriptions. This is the exception to the
ordinary result-focus rule above: standard result layouts keep their notices inside the result
and never request this fallback. Invalid fields, modals, other focused controls and prior pointer
or keyboard interaction still prevent the fallback from taking focus.
Only a rendered modal or invalid control counts: a closed dialog a template keeps in every page
(`role="dialog" aria-modal="true"`, hidden with `display:none` or `visibility:hidden`) does not
keep the outcome or the message from the focus. `shared/tests/browser/booking-focus.spec.cjs`
checks this in Chromium and Firefox with the keyboard.
Initial result/message focus runs once at `pageshow`, after native fragment navigation
instead of during DOMContentLoaded; progressive form enhancement still starts at
DOMContentLoaded. Back-forward cache restores do not refocus the outcome. A script loaded
after the page has already loaded handles the outcome immediately, using the same guards.
Page-level refusals of signed manage actions use the same one-shot message-focus option,
scoped to the booking and action. Ordinary manage GETs and field-error forms remain
script-free. A rejected timezone is not echoed into the redirect; its validation message
is retained and the form uses its existing known timezone.
Booking refusals retain a valid submitted timezone even when the start is empty or malformed,
so automatic browser-zone detection does not reload the picker and discard its error alert.

**Steps and addresses.** Step 1 is the event type's address plus `month` (`YYYY-MM`), and `day`
(`YYYY-MM-DD`) once a day is chosen; step 2 adds `start`, the chosen time in UTC
(`YYYY-MM-DD HH:MM:SS`), and takes month and day from it; every address carries the displayed
`timezone`. A malformed `start` is a 400. The **Next** button of a time sends the GET form
`#appointment-time-form` to the step 2 address; the details are sent as before with
`task=booking.submit`. The confirmation offers the appointment as an `.ics` file through
`task=booking.ics&id=<booking>` (a link of an earlier confirmation is refused), with the same UID and sequence as the attachment of the confirmation email, and
the signed reschedule and cancel links of that email; like the confirmation page itself it is
only available to the browser session that made the booking. When the links cannot be built (an
invalid public site address in **Options**), only the `.ics` download is shown. The receipt of a
reschedule likewise shows the new signed reschedule and cancel links, the same as in the reschedule
email: only to the browser session that made the change and only while the appointment is still the
version this change produced. The receipts of a cancellation or erasure show no links.

**Booking script and slot endpoint.** `media/com_appointments/js/booking.js` is registered as the
web asset `com_appointments.booking` (deferred, no dependency) and loaded by the booking page, the
reschedule page of a signed link, the confirmation and a completed manage page, or a manage form
returning a one-shot page-level error. On the reschedule page it also loads the times in the
background, as described below. On the other manage pages it only handles outcome/message focus.
It adds `.com-appointments-js` to `.com-appointments`. A day or month link
(`a[data-appointments-load]`) and the zone selection request the same address plus `format=raw`
(on the reschedule page `Manage\RawView`, only for a valid reschedule link: an empty 404 for any
other link, an empty 400 for an invalid time zone, month, day or time; on any error answer the
script loads the full page instead)
and replace `#appointment-picker`
with the response; that response is the layout `default_picker.php` alone, so a template override
of it applies to the page and to the update, and the script never formats a date or time itself.
The **Next** button and the **Back** link (`a[data-appointments-step]`) request the full page of
their address and replace `[data-appointments-view]` with its counterpart. Each change is written
into the browser history (`history.pushState`; the back and forward buttons load the step of their
address the same way), the focus moves to the new times or the new step title, and a polite live
region announces the times legend or the step title. Details typed into step 2 are kept when the
visitor goes back for another time. Without JavaScript every link and the time form load the full
page and land at `#appointment-picker` or `#appointment-booking`; a refused submission with field
messages has no fragment, preserving native autofocus on its invalid control. The script writes no text of its
own, contains no inline code and makes no third-party request, so the page works under a Content
Security Policy without `unsafe-inline`. When a background request fails, it falls back to the
normal page request.

### Email templates

The installer creates eighteen editable site-wide templates in each shipped language: confirmation,
pending, approved, reschedule, cancellation, reminder, host notice and erasure notice, plus the six
guest templates `guest_confirmation`, `guest_pending`, `guest_approved`, `guest_reschedule`,
`guest_cancellation` and `guest_reminder`, and the four host templates `host_approved`,
`host_reschedule`, `host_cancellation` and `host_reminder`. Each recipient gets the template written
for them: the booking person the plain purpose, each additional guest the guest template (greeted
neutrally, never with the booking person's name), and the host `host_notice` for a new or pending
booking, the host template for approval, reschedule, cancellation and reminder (host wording with
the booking person's details, never a mail addressed to the booking person), and the erasure notice.
With a target calendar in use, the host and the other users of that calendar get the eight calendar
user templates instead, without calendar invitation: `calendar_booked`, `calendar_approved`,
`calendar_rescheduled`, `calendar_cancelled` and `calendar_reminder` for the roles that read
contents, `calendar_busy`, `calendar_busy_moved` and `calendar_free` for the free/busy role (see
[Notifications](#notifications)). They know the placeholder `{calendar_title}` in addition and
append a link to «My calendars», where each user switches them off.
An update adds missing templates, including the guest and host templates on an existing
installation, and never overwrites a template you edited. A site-wide template that still holds
exactly the default of the installed version (subject and body, byte for byte) follows the new
default; a template you changed and every template of a single event type stay as they are. When
the new default adds a placeholder that such a kept template lacks (for example `{cancel_reason}` in
`host_cancellation`), the update message names each of them with language, scope and the missing
placeholder, so you can add it by hand. If you customised the invitee templates
of those purposes for the host as well, adapt the new host templates.
An event-specific template takes precedence over the published site-wide template for that purpose
and language. If neither is available, the shipped default of that **same language** is used.
Every mail, including the seven internet-calendar/device/activation/security purposes, has
complete subject and body defaults in **de-DE, en-GB and fr-FR**. Each recipient's supported Joomla
account language wins, otherwise the default **site** language applies. The booking person and
each additional guest are looked up separately by their address; guests without an account do
not inherit the booking person's or request's language. Hosts use their own account preference.
An unsupported account preference uses the site default; an unsupported site language uses en-GB.
Updating the component preserves existing templates rather than overwriting operator changes. A
site-wide default template that still holds exactly the defaults of the installed version follows
the defaults of the new version, an edited one stays as it is.
Notification labels are installed privately from the same shipped language files, so rendering
does not require that Joomla core language pack to be installed. The website can remain German-only.
Configured HTML layouts render the same translated text and retain the plain-text alternative.

Templates are plain text. Placeholders are written `{name}` and replaced in one pass. A detail line
that holds only a label and one placeholder (`Location: {location}`) is left out when the value is
empty, so a telephone appointment shows no empty location:

| Placeholder | Value |
|---|---|
| `{event_title}`, `{description}`, `{location_text}`, `{location_type}` | The event type |
| `{location}` | The location text of the event type; a telephone appointment without one names the kind of call («Phone call, you will be called» for the invitee, «Telephone: host calls invitee» for host and guests). The same text is the `LOCATION` of the invitation |
| `{field_answers}` | Every answer to the custom fields as «Field: answer» lines in the order of the form, an empty answer as «no answer»; in mails to the booking person and the host, empty for guests. A line holding only this placeholder disappears when there are no answers |
| `{attribution}` | «Channel: name» with the channel of the booking and, with a campaign, a second line «Campaign: name» (`utm_campaign` of the last campaign visit, else of the first), and nothing else of its [origin](#origin-of-bookings-campaign-attribution); filled only in mails to the host (the `host_*` and content `calendar_*` defaults use it), empty in every other mail and without a stored origin. A line holding only this placeholder disappears when it is empty. An edited site template does not get it by itself: add the line where it should appear |
| `{invitee_time}` | The start in the booking person's zone with the zone, «2026-11-24 08:00 (America/New_York)», when it differs from the host's zone (used by the `host_*` defaults), otherwise empty |
| `{host_name}`, `{host_email}` | The host |
| `{invitee_name}` | Full name of the booking person ("first last"), unchanged since earlier versions |
| `{invitee_first_name}`, `{invitee_last_name}` | First and last name of the booking person |
| `{invitee_email}`, `{invitee_phone}`, `{invitee_timezone}`, `{invitee_language}` | Contact data of the booking person |
| `{guest_emails}` | All additional guests, one per line |
| `{conference_url}` | The joining link (the host's moderator link in the host's mail) |
| `{custom_fields.ID}` | One answer, ID being the custom field ID; `{custom_fields}` all answers as JSON |
| `{start}`, `{end}`, `{timezone}` | The appointment in the invitee's stored zone or the host's profile zone, formatted in the recipient's account language, otherwise the site default. In mails to the booking person and the guests, `{start}` and `{end}` add the host's time when the zones differ: «24.11.2026 08:00 (14:00 Europe/Zurich)» |
| `{state_label}` | The translated status |
| `{consent_utc}`, `{consent_version}` | The consent proof (UTC time and label version) with **Privacy notice on the booking form** *Consent checkbox*, otherwise empty |
| `{start_utc}`, `{end_utc}`, `{state}`, `{id}`, `{uid}`, `{sequence}` and the other booking columns | Raw booking values |
| `{reschedule_url}`, `{cancel_url}`, `{erase_url}` | Signed links, in mails to the booking person only |
| `{guest_email}`, `{guest_remove_url}` | In a guest template only: the guest's own address and the signed link that removes only that address |
| `{calendar_title}` | In a calendar user template only: the title of the target calendar |

Use only single-line values in subjects.

Only primary-invitee messages append the action-specific reschedule, cancellation and erasure
links, even if a customized template omits their placeholders. Every guest message appends the
guest's own removal link the same way. The host does not receive these capabilities, and a guest
never receives the invitee's. Feed credentials are never included in mail.

### Managing an appointment and deleting data

Every invitee message contains separate, action-specific signed reschedule, cancellation and
erasure links. A link is invalidated when the booking changes. The confirmation requires the
browser's normal Joomla CSRF token and one explicit confirmation, never a login or another email
round trip. A completed action has a same-browser receipt; repeating it does not repeat
notifications or audit entries. The receipt of a cancellation or a reschedule names the event type,
the date, the time range and the zone, says that a confirmation mail follows once the mails went out,
and after a cancellation offers **Book a new appointment** on the booking page of the event type.

The links carry the `Itemid` of the event type's **Book an appointment** menu item (else of an
**Event types** list), and the redirect after the confirmation keeps it, so every signed page and
its receipt stand in that menu item's frame. Without it Joomla's router falls back to the language's
default menu item, the home page, whose modules then wrap the receipt.

A reschedule or cancel link of the version that was cancelled (by the invitee, in another tab or by
the host) opens a notice that the appointment is already cancelled, with its date and time, a way to
a new booking and no form. The bookings table keeps that version for this purpose
(`cancelled_version_utc`). Every other link that opens nothing (an older version, a tampered
signature, an unknown id, an erased booking, a used erase link) answers 404 with one page of the
component, «Link no longer valid»: «This link is no longer valid. This click has not changed anything
about your appointment.», and how to go on: with the link in the most recent email about the
appointment or by contacting the site. The page is the same for all of these cases and shows nothing
of the appointment, so it does not reveal which case applies. It offers no new booking: whoever opens
such a link usually still has an appointment. A site that wants to name its telephone number there
overrides `COM_APPOINTMENTS_MANAGE_INVALID_HELP`. A
form of such a link that is still open in another tab changes nothing and leads to the same page.

The cancellation mail to the booking person offers only the erase link: an appointment that is
cancelled can no longer be rescheduled or cancelled, so its mails carry neither link, also not in
the placeholders `{reschedule_url}` and `{cancel_url}` of an edited template. The host's
cancellation mail (`host_cancellation`, with a target calendar `calendar_cancelled` for the host only)
names the reason the booking person gave; the line is left
out when there is none. The booking person's and the guests' mails do not repeat it.

Rescheduling keeps the booking ID and calendar UID, advances `SEQUENCE`, checks the new slot under
the same host lock as creation, excludes the current booking from its availability/cap checks and
resets reminder delivery markers. Pending bookings remain pending. A cancellation may include an
optional reason of at most 2,000 characters.

**Options → On erasure** selects an anonymised statistical slot (the default) or complete deletion
of the booking row. Both remove the full, first and last name, email, phone, invitee zone/language, guest addresses,
custom answers, cancellation text and conference metadata. A future appointment is cancelled
first. Its host-only cancellation contains just the slot and calendar identifiers, not the former
invitee details or the erasure reason. The provider is asked to release its room after the erasure
transaction commits; teardown failures are reported without undoing erasure. This holds outside a
web request too (a console script, the Scheduler's retention): a failure after the commit is logged
with the provider name and reported (`_conference_cleanup_error`), never thrown. The native providers
(Jitsi, generic room, fixed room) have no remote room to release, so with the component's provider
registry nothing is attempted for them. Where the component cannot be booted, that registry is
unavailable and a plugin may have registered a provider under a native name, so a room release is
then reported as failed rather than assumed done. A room of a plugin provider that cannot be released
after a complete deletion is not retried, because the booking row is gone: keeping its room
identifier for a retry would keep a value that opens the room. Formal privacy requests keep their own
retry reference (`#__appointments_privacy_cleanup`) and retry it.

**Guests.** Every mail to an additional guest carries a signed link
(`index.php?option=com_appointments&task=guest.confirm&id=…&signature=…`) with its own signing key.
It is bound to the booking, the guest's address and the booking's current version; the address
itself is not part of the URL. The page shows the appointment and the guest's address and a
confirmation button (POST with the Joomla CSRF token, task `guest.remove`); only then is that one
address removed from `guest_emails`. The booking, the booking person's data, the other guests and
the booking version stay unchanged, so the other people's links keep working. A used, tampered or
outdated link and a link of an erased booking answer 404; the same browser sees its receipt again.
Both steps are rate limited. A calendar entry the guest already accepted stays in their calendar,
which the page says.

The deletion audit stores only booking ID, action (`anonymise`, `delete` or `remove_guest`), path,
timestamp and, for administrator actions, the acting operator's Joomla user ID. It contains no invitee data, but that staff identifier is
accountability data and has its own retention. Staff data-subject requests about `actor_user_id`
entries must be answered by the operator from `#__appointments_audit`; the invitee privacy export
deliberately excludes that domain. The system check reports the oldest retained audit timestamp.

### Booking administration and system checks

The booking list and CSV use the same per-event edit permission. The toolbar of the list shows
**Approve** and **Cancel appointment** only with «Edit State», **Delete appointment** and **Erase personal data** only with
«Delete» on at least one listed event type, so no button ends in a refusal. Whoever may see the
bookings of an event type («Edit») may also change them; there is no separate reading permission in
the administrator. The help page, section «Permissions», explains every permission and how to give
another account access. Filters combine event type, state
(including pending `0`), an inclusive UTC start-date range and a search in the invitee's full,
first and last name and email address. The list sorts by start (default, latest first) or by last
name, then first name. The column **Channel** names how the booking came about
(see [Origin of bookings](#origin-of-bookings-campaign-attribution)); it is read from the encrypted
record and can neither be sorted nor filtered. The CSV has the columns `invitee_name`, `invitee_first_name` and
`invitee_last_name`, and the booking detail shows first and last name. CSV export
requires a token-protected POST and uses a consistent database snapshot with bounded read batches.
Its columns include contacts, guest addresses and raw custom answers, then `eventtype_id`,
`created_utc` and the [origin of each booking](#origin-of-bookings-campaign-attribution), every field
a column of its own (`first_utm_source` … `last_mc_eid`, `first_referrer`, `first_referrer_host`,
`landing_url`, `landing_ip`, `booking_ip`, `device`, `browser`, `os`, `user_agent` and more); protect
downloaded files as personal data. **Export campaign statistics** downloads the non-personal
aggregate with the same event type and date filters, applied to the day of booking. Spreadsheet-like text is prefixed with an apostrophe to prevent formula execution.

Event, custom-field and email-template lists and event selectors use that same permission scope:
an explicitly denied event's metadata is not disclosed. Site-wide templates additionally require
component options or administrator permission. An editor with no permitted event sees no event rows.

Open a start time to view booking details, readable custom answers, the origin of the booking, conference diagnostics and
single-event ICS. Rescheduling takes a **UTC** date/time, revalidates current availability and keeps
the original UID and approval state. Approval/cancellation require the event's state permission;
erasure requires delete permission. Moderator links are shown only to the host or a component
administrator, not to an ordinary event editor.

**System checks** requires component options permission. It reports PHP/Joomla versions, the site
time zone, configured mail transport, the public site URL for e-mail links (an error while
neither it nor `live_site` is valid: no mail is sent and no booking taken), the server key (see
"Server key"), enabled bundled plugins, each routine's most recent enabled
task and last run, invalid feed-credential counts and the oldest audit record. A configuration
check is not a delivery test or a remote connectivity probe. Configure and monitor both Scheduler
routines; a never-run task is explicitly shown as needing attention.

### List search tools

Every administrator list uses Joomla's standard search tools: a search field, the filters under
«Filter Options», sortable column headings, the sort and number-per-page selectors, paging and
«Clear». A filter is kept for the next visit until it is cleared. Filters only narrow what the
list's permission scope already shows, and a filter's choices list only values from that scope.

| List | Search | Filters |
|------|--------|---------|
| Bookings | Invitee name and e-mail address | Event type, status, UTC start date from and to |
| Event types | Title, `id:<number>` | Status, schedule |
| Booking fields | Label, `id:<number>` | Event type, field type, required, status |
| E-mail templates | Subject, `id:<number>` | Scope (event type or site-wide fallback), purpose, language, status |
| Schedules | Name, time zone | Status, host |
| Blocked periods | Note | Host, period (current and upcoming, past) |
| Devices | Device, name, username | Status |
| Internet calendar log | Reference under «Details» | Event, user ID, UTC date from and to |

Booking fields sorted by their order are grouped by event type. Drag a row by its handle to change
the order of the booking form: a row moves only within its own event type, also while the list is
filtered, and the event type is then numbered 1, 2, 3 and so on again. Dragging needs the
«Edit State» permission of the event type. Links of earlier releases with flat `filter_<name>`
parameters keep working, including `filter_eventtype_id=-1` (every scope) on the template list.
The booking list, the device list and the log refuse a forged filter value with HTTP 400 and clear
the stored filters, so the list opens normally on the next visit.

The schedule form has a «Hide past dates» switch above the date-specific times. It only hides rows
in the browser; saving keeps every date, because the form always sends all rows.

### Event types

| Setting | Purpose |
|---------|---------|
| Title, alias, description | Public title, unique URL alias and rich-text description |
| Schedule, host | Existing availability schedule and Joomla user hosting the appointment |
| Duration, slot step | Meeting length and independent grid spacing, in minutes |
| Buffers before/after | Minimum gaps around the meeting, in minutes |
| Minimum notice | Earliest bookable start relative to now, in minutes |
| Horizon days | Rolling Gregorian calendar days in the schedule's zone; zero selects a fixed range |
| Fixed start/end | Explicit UTC timestamps, `YYYY-MM-DD HH:MM:SS`; start inclusive, end exclusive |
| Daily/weekly limits | Per-event-type caps, with weeks starting Monday; zero means unlimited |
| Location and instructions | Host-calls telephone, invitee-calls telephone, in-person, custom text or conference |
| Conference provider | Inherit the component setting, disable, or select Jitsi, generic URL, fixed room or an installed adapter |
| Require approval | Holds a pending request's slot until approval or cancellation |
| Retention days | Per-event override; empty inherits the component setting, zero expires after the meeting ends |
| Colour | Six-digit hexadecimal colour |
| Display: information column | *Company logo and appointment* (logo), *Person with photo* (photo, name, role) or *Appointment only* (no image) beside the calendar; see "Page markup and styling" |
| Published, access, language | Visibility controls for the public list and direct event links |
| Ordering | Order in the public list |
| Permissions | Joomla per-event-type edit, state and deletion rules |

An event type with bookings cannot be deleted; unpublish it instead. Feed credentials cannot be
edited through the ordinary event form.

### Custom booking fields

Each field belongs to an event type and has a label, description, required flag, publication state
and ordering. Types are single-line text, multiline text, number, telephone with country selector,
email, URL, single choice, multiple choice, checkbox and date. Enter choices one per non-empty line
for the two choice types. Editing or deleting a field inherits its event type's permissions.
A text or multiline text field can take a value of the prefill link: «Prefill link» is «Company»
(`company`) or «Job title» (`title`), one field per value and event type. See «Prefill link» below.
A field in the trash leaves its value to another field. It cannot be published or unpublished from
the list again while another field of the event type holds that value: the list names that field.

### Prefill link

A link to a booking page can fill in the visitor's details, for example from a CRM email. The
details follow a `#` at the end of the address (the fragment), never a `?`:

```text
https://www.example.com/booking#first_name={{contact.first_name}}&last_name={{contact.last_name}}&email={{contact.primary_email}}&phone={{contact.primary_phone}}&company={{contact.lead.display_name}}&title={{contact.title}}
```

This is the link for a Close email template, with Close's merge fields; replace the address with
the one of the booking page (a menu item or `index.php?option=com_appointments&view=eventtype&id=…`).

| Key | Goes into |
|-----|-----------|
| `first_name`, `last_name`, `email` | First name, last name and email address |
| `phone` | The whole number, such as `+41 99 123 45 67`, split into the calling code and the number. A number without `+` or `00` goes into the number field as it is. With a fixed calling code (option «Calling code choice») only a number with that code is taken. Without the telephone field of a telephone appointment it goes into the first telephone field of the event type. |
| `company`, `title` | The text field of the event type whose «Prefill link» is «Company» or «Job title» |
| `f<ID>`, such as `f12` | The visible text or multiline text field with that ID of the event type |

How it works (`media/com_appointments/js/booking.js`):

- Browsers never send the fragment to the server, so the details reach neither the web server,
  its logs, the origin of the booking (attribution) nor a Referer. The script reads the fragment
  as soon as it runs, URL-decoded (`+` and `%20` are spaces; an unencoded `+` before the calling
  code stays a plus sign), and removes it from the address at once with `history.replaceState`.
- The values are kept in the session storage of the browser tab, bound to the event type of the
  page (`data-appointments-eventtype`). They last over step 1 (month, day, time, «Next»), whether
  the page changes in the background or by a normal link or form, and over a reload. Another tab
  or another event type does not see them. A new prefill link replaces them. When the browser
  blocks the session storage or refuses the write (a full or disabled storage), the values last as
  long as the page and are not read from the storage again: an older entry never replaces them. A
  page the browser restores from its back/forward cache reads the storage again. Values still
  marked as sent are deleted then, from the storage or, for such a copy of its own, from the page:
  the details of a completed booking do not come back, also when the confirmation could not delete
  them. Newer values that were not sent stay.
- In step 2 they fill only fields that are still empty: a value the visitor typed or the server
  shows again after a refused booking is never replaced. Values are set as text (`.value`), never
  as markup, without control characters and invisible format or direction marks, at most 8000 characters and cut at the length of
  their field. Hidden fields, the chosen time, the consent, further guests, the honeypot, choice
  fields and checkboxes are never filled.
- After a successful booking the values are deleted; after a refused one they stay.
- A fragment without any of these keys (such as `#appointment-picker`) is left as it is. Unknown
  keys and merge fields the sending system left unresolved (`{{…}}`) are ignored.
- The server checks every value exactly as a typed one; nothing about the booking changes.

If the sending system does not URL-encode the values, a value containing `&` or `#` (a company
name, for example) ends there. Check a test email before the first campaign.

#### Booking link for callers in Close

When a member of the team books for a customer on the telephone, through a link in Close
(Integration Link), the link carries a mark in its query, before the `#`:

```text
https://www.example.com/booking?utm_source=close&utm_medium=caller#first_name=…
```

An address that already has a `?` takes the mark with `&`. With **Origin of bookings** on, the
booking then has the channel `caller` («Caller from Close»), whatever else that link carries. Both
parameters are needed and case does not matter. Without the mark a caller is only recognised when the
browser reports `app.close.com` as referrer, which is not always the case: any other such booking
counts as direct. Never put the mark into a link customers receive, such as the email template above.

The channel does not name the caller, and the mark is not proof: anybody can change a link.

### Schedules

| Setting | Purpose |
|---------|---------|
| Title | Name shown in the administrator list |
| Time zone | IANA identifier used to interpret the weekly times and override dates |
| Owner | Joomla user who owns the schedule; defaults to the current operator when omitted |
| Weekly intervals | Weekday and start/end times in `HH:MM`; multiple intervals per day are allowed |
| Date-specific overrides | Date in `YYYY-MM-DD` and replacement intervals, or a whole-day closure |
| Published | Enables or disables the schedule; changing it requires `core.edit.state` |

An interval whose end precedes its start crosses midnight. A date-specific override replaces the
weekly intervals of that date, and a closed date cannot also contain open override intervals.
Overrides are dates in the schedule's zone, not instants converted into the reader's zone.
Their own intervals define that date's slot grid; an overlapping rule from the previous night
cannot add starts on another grid. A meeting starting before midnight may still extend into the
override's open time.
The time zone selector includes UTC explicitly and defaults new schedules to the site's zone.
Closed dates reload with empty time fields; the database's midnight sentinels are not editable
availability. A date skipped entirely by a time-zone change offers no windows, even for overnight
rules, and is never shifted onto the following date.

### Blocked periods

| Setting | Purpose |
|---------|---------|
| Host | Joomla user whose time is blocked |
| Title | Internal note; never shown publicly |
| Start and end | Entered in the operator's Joomla time zone and stored in UTC |

Calendar fields use `YYYY-MM-DD HH:MM:SS` in every language so submitted values can be validated
before conversion. Nonexistent or ambiguous local times at a clock change are refused instead of
silently shifted. A blocked period has no published state.
After such a refusal, the bounds temporarily render as plain text so the original input is not
normalised or converted again. Correcting and saving restores the normal calendar fields.

## Usage

1. Open **Components → Appointments → Schedules** and create a named schedule with a time zone.
2. Add weekly intervals and any date-specific replacements or closures, then save.
3. Open **Blocked periods** to record a host's absences independently of an event type.

4. Create an event type, assign the schedule and host, and configure its meeting rules.
5. Add its custom booking fields and create a Joomla menu item for the list or the individual type.

6. Open the public menu item, choose a displayed zone, day and time, complete the form and consent.
7. View bookings from the dashboard. Pending requests can be approved; cancellation releases the slot.

8. Configure email templates, conference settings if required, calendar subscriptions and both
   Scheduler routines. Review **System checks** and the site's own privacy notice before publishing.

## Server key

Everything the component signs or encrypts (booking data, signed links, anti-bot checks, keyed rate
counters, room names, feed credentials, Close API keys, the JWT signing secret and the server side of
the internet calendars) uses keys that `KeyProvider` derives from one server key, one per purpose.

**Where it comes from.** A new installation creates a random key of its own (32 bytes) in
`administrator/components/com_appointments-data/server-key.php`. The file has mode 0600, is written
atomically and read back, and answers a direct request with an empty page. The database holds only a
random identifier of the key in use. The key never appears in the administrator, in a log or in an
error message. An installation updated from 1.11 or earlier keeps deriving from the Joomla site secret
(`$secret` in `configuration.php`) until an administrator sets up its own key; an update never does so
by itself, and **System checks** recommends it. With a key of its own, the appointment data no longer
depends on the site secret, so that one can be changed without losing anything. Do not change the site secret
before the change to a key of its own is finished.

**Outside the web root.** Move the file to a folder the website can read and write, and name its
complete path, which must end in `.php` (lower case), in `configuration.php`:

```php
public $appointments_key_file = '/home/account/keys/server-key.php';
```

**Backup, restore and moving the site.** Back up the key file together with the database. A complete
backup of all files contains it, unless the file is kept outside the website: then back it up
separately. If the file is missing, damaged, unreadable or belongs to another database, the
administrator names the reason on every page of the component, the booking pages answer 503 and no mail
goes out. The rest of the website keeps working. The component never creates a new key in that case and never
falls back to the site secret: put the file back from the backup of the same time, and everything works
again.

A database from before the component had a key of its own does not fit a key file that is still there: the
administrator reports an entry that is missing in the database. Then rename the key file, for example to
`server-key-old.php`. Do not delete it, the newer database still needs it, and keep the ending `.php`, because a
web server sends other files as text. `configuration.php` must contain the site secret of that time. To return to the
newer database, put the key file back under its old name.

Files set aside as `server-key-<time>.php` belong to an earlier installation whose key file was
in the way of a new one.

**Setting up or changing the key.** **System checks → Server key**, as a Super User and with
a ticked confirmation. Make a backup of database and files first.

1. **Set up own key** or **Change key** writes the new key to the file, then opens everything that is
   encrypted or signed with the previous key, seals it with the new one, reads it back and compares every
   booking with its state before, all in one database transaction. Any difference, unreadable value or
   error takes everything back. No email, cancellation or Close transfer is triggered, and times,
   status, sequence and modification date of the bookings stay as they are. A booking that arrives in
   the meantime waits for a moment and is saved with the new key. While a Close transfer is running or
   the options are being saved, the change refuses to start.
2. Until **Finish change**, the previous key (also when it was the site secret) stays in the key file for what could not be moved at once: the
   secret addresses of token feeds, of which only a digest is stored. Each one moves when it is
   fetched. Finishing checks that everything opens with the new key and removes the previous one. Feed
   addresses nobody fetched in between have to be rotated afterwards.

Links in emails already sent (reschedule, cancel, delete, remove a guest) stop working with step 1 and
lead to the page «Link no longer valid». The next email about the appointment, for example the reminder,
contains valid ones. Existing video rooms and their links stay the same.

**Internet calendars.** Their data is also bound to the passwords of the users and cannot be sealed
again by the server. If they are in use when the key is changed, they keep their previous key, which is
then kept in the key file as well, so they too no longer depend on the site secret.

**Uninstalling** removes the key file only together with the data.

## Uninstall

Before uninstalling, open **Components → Appointments → Options → Before uninstalling** and
explicitly choose whether to keep or delete the component's data. If no choice has been made, the
uninstaller keeps every `#__appointments_*` table and reports this in the administrator message.
Because Joomla's uninstaller is not interactive, this choice must be saved before opening
**System → Manage → Extensions**. To delete data after an uninstall that kept it, reinstall the
component, choose **Delete all Appointments data**, and uninstall again.

#### Export and restore backup

Export individual bookings as ICS from the booking list and bookings as CSV from the bookings
view. Internet calendars can be synchronised or exported to ICS by a CalDAV client before removal.
These readable exports do not contain the component configuration, calendar permissions, device
credentials, key wraps, or audit history and are not a system backup.

For a complete recovery backup, capture the complete Joomla database and all Joomla files at the
same point in time. Include the key file (see "Server key"), also when it is kept outside the website,
and `configuration.php` with its original `$secret`; the encrypted data cannot be recovered with a
newly generated key or secret. Keep the Internet calendar
recovery key (shown only once) offline with the separately protected recovery material; it is not
stored in Joomla. Restrict access to the backup because it contains personal data and secrets.

Verify the backup before deleting component data:

1. Restore the database and all files to an isolated test installation, never over the live site.
   Keep the original `$secret`, and point the restored `configuration.php` only at the isolated
   database and test URL.
2. Disable outbound mail and Scheduler execution in the test installation until the restore has
   been checked, so restored tasks cannot contact invitees or alter retained data unexpectedly.
3. Sign in with an authorised calendar user and verify existing encrypted bookings and calendars
   are readable. Use the offline recovery key where needed.
4. Verify that a booking can be exported as ICS and bookings as CSV, and check that the Scheduler
   tasks and calendar access work. Do not copy real data or credentials into a public report.
5. If any check fails, treat the backup as unverified and do not delete the live component data.

Only after a successful restore and any needed readable exports should you select **Delete all
Appointments data** in the component options and uninstall.

A successful uninstall removes the bundled plugins, the dashboard module with its instances and
stored visit times, their Scheduler tasks and the component files.
When keeping data, preflight preserves the permission tree and replay-protection anchor before
Joomla starts removal. A conflicting retained permission tree or failed anchor migration stops
the uninstall before cleanup; resolve the reported problem before trying again.
It does not remove the Joomla user groups, access level, or MFA group settings created for Internet
calendars; review these separately if they are no longer used. When data is kept, the replay-protection
epoch anchor remains at its stable path outside the component directory and is reused after
reinstallation. When data is deleted, that anchor is deleted too.

## Development

The directory layout follows `com_dmarcreports`, with an additional site part:

```text
com_appointments/
├── appointments.xml                     # Manifest; version managed by release workflow
├── script.php                          # Install/update/uninstall
├── build.env, build.sh                  # Wrapper for the shared packager
├── composer.json, phpunit.xml           # Development-only PHPUnit
├── administrator/
│   ├── components/com_appointments/
│   │   ├── access.xml, LICENSE.txt
│   │   ├── forms/, services/, sql/
│   │   ├── src/                        # Controllers, pure helpers, models, tables and views
│   │   └── tmpl/
│   └── language/{de-DE,en-GB,fr-FR}/
├── components/com_appointments/         # Site services, models, views and LICENSE.txt
├── language/{de-DE,en-GB,fr-FR}/
├── media/com_appointments/              # Local assets only
├── plugins/                            # Bundled Scheduler and privacy plugins with licenses
├── updates/update.xml                   # Managed by release workflow
└── tests/                              # Unit tests and Docker integration harness
```

The binding [implementation plan](../.claude/skills/appointments/references/implementation-plan.md)
defines each stage's binding acceptance criteria. Versions are managed by the repository's two-stage
[release workflow](../README.md#releases), never set manually.

## Manual Acceptance Testing

The [manual acceptance plan](tests/manual/README.md) contains 240 identified cases and a complete
end-to-end scenario, including negative, boundary, concurrency and fault cases, real calendar
clients, conferencing and all three erasure paths. Use its
[blank report template](tests/manual/report-template.md) to record the actual tested commit and
observations privately. The plan records no completed manual tests; green CI does not replace
human acceptance. Generic test instructions are public; completed reports and sensitive evidence
must remain in access-controlled storage. The packager excludes the entire `tests/` directory.

## Automated Testing

[`appointments.yml`](../.github/workflows/appointments.yml) follows the repository's standard
Build & Test workflow: package build, PHP 8.1 syntax check, language lint, compatibility
requirements check, deprecated-API scan, PHPUnit, and real Joomla integration suites. It runs on
relevant pushes and pull requests to `main`, and by manual dispatch. **Collect Results** is the
required pull request check.

The workflow also tests the actual published `appointments-v1.3.0` package as the starting point
for an update on Joomla 5.4 and Joomla 6. It seeds prior-version schedules, event types and
plaintext bookings, installs the exact candidate ZIP through Joomla's CLI, then verifies the
database migration, preservation and readability of booking data during the seven-day migration
window, and legacy-feed compatibility. It expires the authentic migration token and exercises the
administrator encrypt-now action against those same upgraded bookings, requiring `v2:` ciphertext
and exactly one audit row per booking. The upgraded installations also run booking and strict
team-calendar behavior tests; Joomla 6 runs the real CalDAV clients. The transition-specific lane
reports an explicit skip once the repository's latest-release-only policy retires the v1.3.0 asset.

The client lane includes a complete synthetic password/TOTP sign-in, first calendar-key release
and device creation through the real site forms. Python `caldav` and `vdirsyncer` then read,
create, update and delete entries using those one-time app passwords. Negative checks cover
wrong credentials, account blocking (cleanup-only access) and revoked devices. A removed device set
to «Block only» must answer 401 to PROPFIND and REPORT at once, and its `vdirsyncer` copy must stay
complete. No real accounts,
credentials or TOTP seeds are included in test artifacts.

The full integration matrix runs on the newest Joomla 5.4 and Joomla 6 images with MySQL. A third
lane runs the schema-sensitive suites on Joomla 6 with MariaDB 10.6, because the booking table
relies on an indexed `STORED` generated column. No J2Commerce installation is needed.

### Test Suites

The authoritative list and order is [`tests/test.env`](tests/test.env):

| Suite | Coverage |
|-------|----------|
| Installation | Registration, installed files and database schema |
| Structure | Namespaces, forms, calendar-field contracts, languages and license deployment |
| Site page | Real HTTP responses for the public list, visibility filters and escaped output |
| Schedules | Form submission, stored intervals, validation, publication permissions and deletion |
| Blocked periods | Form submission, UTC conversion and invalid or ambiguous local-time rejection |
| Event types / custom fields | Administrator CRUD, settings, publication and menu types |
| Slots | Actual no-JavaScript choices match the pure engine, overrides and busy occupancy |
| Booking | Contact validation, approval and identical/cross-event concurrency |
| Mail / templates | Actual transport, both calendar MIME parts, recipient locales and scoped overrides |
| Lifecycle / erasure | Signed actions, stable UID/sequence, exact erasure and minimal audit |
| Feeds / Scheduler | Credentials, conditional responses, independent rotation, reminders and bounded retention |
| Conference | Automatic links, JWT separation, explicit failure, retry and lifecycle teardown |
| Privacy | Real typed Joomla privacy events, Unicode isolation, export/removal and legal blocking |
| Administration | Filters, CSV safety, reschedule, system checks, restricted event ACL by exact list/CSV row identity across pagination, toolbar buttons only with their permission, the dashboard module's scope, the help on permissions, Close action POST/token/component-administrator guards, and scoped mobile queue layout |
| Origin of bookings | Landing article with campaign parameters and click IDs, referrer from another host, last-touch rules, encrypted storage, host mail only, escaped administrator page, CSV columns, campaign statistics, privacy export, erasure and the option switched off |
| Dashboard module | Installed at cpanel, next appointments in the site zone and their order, pending mark, erased bookings left out, number since the last visit per session, the limit setting and its own help tab |
| List filters | Search tools of every administrator list: each filter narrows by exact row identity, permission scope of filters and their choices, paging and number per page, clearing, earlier flat links, refused forged values and the per-event-type drag order of booking fields |
| Backend views | Shared HTTP rendering checks for every administrator view |
| Installer messages | Shared install/update checks in en-GB, de-DE and fr-FR |
| Server key | Key of a new installation, change of an existing one with bookings arriving meanwhile, failures, later changes, missing or wrong key file |
| Uninstall | Component removal and table cleanup |

`node com_appointments/tests/close-queue-layout.cjs` (from the repository root) renders the actual
dashboard template with synthetic data and checks all Close queue columns, the complete UID and
ordinary reconciliation form interaction without horizontal scrolling. It uses the existing
`shared/tests/browser` Playwright dependencies and installed Edge/Firefox browsers across all
seven viewport widths, three locales and both themes; it makes no network requests or Joomla writes.
This isolated layout regression complements, but does not replace, installed-site browser acceptance.

The CI job «List tools in Chromium and Firefox (J6)» runs `tests/browser/list-filters.spec.cjs`
against an installed Joomla 6 test site at 1600 and 375 px: it drags booking fields within their
event type, filtered and unfiltered, and checks that the other event type keeps its order, and it
saves a schedule with «Hide past dates» switched on and checks that every date is still stored.
`tests/browser/list-filters-fixture.php` creates the synthetic administrator session and data.

The CI job «Prefill link in Chromium and Firefox (J6)» runs `tests/browser/prefill.spec.cjs`
against an installed Joomla 6 test site at 1600 and 375 px: a link with the visitor's details in
the fragment, a time chosen, the details form filled, the address without the fragment, the
telephone number split, hidden fields, the consent, guests and checkboxes untouched, the values
kept over a reload and deleted after the booking. `tests/browser/prefill-fixture.php` creates the
synthetic event type. `node --test com_appointments/tests/booking-prefill.test.cjs` checks the
same rules of `booking.js` without a browser.
PHPUnit covers the pure helpers without Joomla or a database, including DST, buffers, the slot
grid, minimum notice, booking horizons and caps. CI treats skipped integration assertions as
failures.

### Running Tests Locally

Use Bash (WSL or Git Bash) with Docker available. Build the package before starting the containers;
full prerequisites are in the shared
[testing guide](../.claude/skills/joomla-extensions/references/testing.md#local-prerequisites).

```bash
# From the repository root
(cd com_appointments && ./build.sh && cp *.zip tests/extension.zip)
cd com_appointments/tests

# Joomla 5.4; the runner waits for readiness
docker compose up -d
TEST_STRICT_SKIP=1 ./run-tests.sh all
docker compose down -v

# Joomla 6
docker compose -f docker-compose.joomla6.yml up -d
TEST_STRICT_SKIP=1 CONTAINER_NAME=com_appointments_j6_test ./run-tests.sh all
docker compose -f docker-compose.joomla6.yml down -v

# MariaDB; schema-sensitive suites only
docker compose -f docker-compose.mariadb.yml up -d
for suite in installation structure uninstall; do
  TEST_STRICT_SKIP=1 CONTAINER_NAME=com_appointments_mariadb_test ./run-tests.sh "$suite"
done
docker compose -f docker-compose.mariadb.yml down -v
```

Run the unit suite separately:

```bash
cd com_appointments
composer install
composer test:unit
```

Integration results are saved in `tests/test-results/`. If Bash or Docker is unavailable locally,
the package build and integration suites must be verified in CI, not reported as local passes.
The authenticated-client flow can additionally be reproduced without Docker against a disposable
native Joomla installation with trusted loopback HTTPS using
[`run-authenticated.py`](tests/caldav/run-authenticated.py); prerequisites and invocation are in the
[appointments testing reference](../.claude/skills/appointments/references/testing.md).
This narrower native test does not replace the full CI integration matrix.

## Troubleshooting

**Cannot access the component:** check Joomla administrator access and the component's permissions.

**A new schedule stays unpublished:** its creator needs `core.edit.state` to publish it; permission
to create a schedule alone does not grant permission to enable it.

**A schedule cannot be deleted:** remove its event-type assignments first.

**An update reports missing schedules:** an older installation contains event types pointing to
missing schedules (including the former zero default). Reassign those event types to existing
schedules before retrying the update. The installer refuses the upgrade rather than deleting or
silently remapping data; the registered SQL migration then enforces the same reference as a fresh
installation.

**An update stops before copying files:** an existing file differs from the package and its origin
is unknown. See [Update conflicts and recovery](#update-conflicts-and-recovery): review the listed
paths and hashes, resolve the conflict, then repeat the same update. Make a complete site backup
first.

**No e-mail is sent and no booking is taken:** **Public site URL** (or Joomla's live_site) is
empty. Set it, see [Scheduler, reminders and retention](#scheduler-reminders-and-retention).

**No reminders, or personal data stays stored beyond the retention period:** the scheduled tasks
*Appointments: reminders* and *Appointments: retention* are missing, switched off or never
triggered. Check **System → Scheduled Tasks**, the **System check** tab of the options and the
Scheduler trigger (see [Scheduled tasks](#scheduled-tasks)).

**Nothing reaches Close:** the transfer is switched off, the profile is incomplete, or the task
*Appointments: deliver approved bookings to Close* is switched off (it is created switched off).
The administrator overview shows the delivery status.

**Internet calendars do not answer:** the plugins *System - Appointments CalDAV* and *User -
Appointments internet calendars* are installed disabled and must be enabled deliberately; see
[Internet calendars](#internet-calendars).
**A blocked time is rejected:** verify the start precedes the end and neither bound falls in a
skipped or repeated local hour during a clock change.

## Multi-Language Support

All extensions and bundled plugins in this repository support exactly **de-DE, en-GB and fr-FR**,
with complete key and placeholder parity. **de-DE uses Swiss High German** (`ss`, never `ß`,
Swiss terminology and `z.B.`). No `de-CH` folders or build-generated copies are shipped.
The shared language lint and package checks enforce this rule, including for future extensions.

Like every extension in this repository, the component ships **English (`en-GB`)**, **German
(`de-DE`, Swiss High German)** and **French (`fr-FR`)**, for both the administrator and site part.
Visible text uses language keys; generic labels use Joomla core keys.

To add another language, translate these files and declare each in the corresponding manifest
`<languages>` block:

```text
administrator/language/{language-tag}/com_appointments.ini
administrator/language/{language-tag}/com_appointments.sys.ini
language/{language-tag}/com_appointments.ini
```

Keep keys and placeholders aligned with en-GB and run the shared language lint. See the repository's
[language guide](../README.md#languages) for the complete checklist.

## Support & Contact

Report defects or feature requests through this repository's
[issue tracker](https://github.com/Advans-IT-Solutions-GmbH/Joomla/issues).

## License

Copyright (C) 2026 Advans IT Solutions GmbH

GNU General Public License version 3 or later; see [LICENSE.txt](LICENSE.txt).

SPDX-License-Identifier: `GPL-3.0-or-later`

### Rescheduling page and administrator deletion

The reschedule page of an e-mail link reuses the layout, calendar, time list and time-zone field of the booking page; it adds only the event type title and the invitee e-mail address, and shows the current appointment. Choosing a time leads to a confirmation step with the checkbox.

**Delete appointment** in the booking list (permission «Delete» on the event type) removes the appointment row and writes an audit entry with the operator only. For an upcoming appointment that is not yet cancelled, the invitee and the host receive the usual cancellation e-mail with the calendar cancellation and without management links; guests of the deleted appointment are not mailed. An appointment that no longer exists when the deletion runs (stale list) is skipped and reported, the others are still deleted.
