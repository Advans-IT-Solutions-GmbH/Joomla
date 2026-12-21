<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\Attribution;
use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\BookingDetails;
use Advans\Component\Appointments\Administrator\Helper\CalendarOrganizer;
use Advans\Component\Appointments\Administrator\Helper\CalendarNotice;
use Advans\Component\Appointments\Administrator\Helper\DefaultTemplates;
use Advans\Component\Appointments\Administrator\Helper\EventLocation;
use Advans\Component\Appointments\Administrator\Helper\IcsWriter;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\MailComposer;
use Advans\Component\Appointments\Administrator\Helper\MailHtml;
use Advans\Component\Appointments\Administrator\Helper\MailLanguage;
use Advans\Component\Appointments\Administrator\Helper\MailPresentation;
use Advans\Component\Appointments\Administrator\Helper\ManageLinks;
use Advans\Component\Appointments\Administrator\Helper\ManageMenuItem;
use Advans\Component\Appointments\Administrator\Helper\MenuViews;
use Advans\Component\Appointments\Administrator\Helper\NotificationSwitch;
use Advans\Component\Appointments\Administrator\Helper\PrivacyAddress;
use Advans\Component\Appointments\Administrator\Helper\PublicSiteUrl;
use Advans\Component\Appointments\Administrator\Helper\SignedLink;
use Advans\Component\Appointments\Administrator\Service\Team\TeamServices;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Mail\Exception\MailDisabledException;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

defined('_JEXEC') or die;

final class NotificationService
{
    private ?BookingData $data = null;

    /** The keys $data was built with: a change of the server key replaces them (ServerKey::refresh()). */
    private ?KeyProvider $dataKeys = null;

    /** Address of «My calendars» per language and set of view levels (myCalendarsLink()). */
    private array $myCalendarsLinks = [];

    /**
     * Custom fields per event type (fields()), for the recipients of one send() only: one service
     * instance can outlive a change of the fields (a Scheduler run, a test suite), and a stale
     * list would label the answers with their ids.
     */
    private array $fieldCache = [];

    /**
     * @param   TeamServices|null  $team  The internet calendars; null reads them from the application when needed.
     */
    public function __construct(private DatabaseInterface $db, private ?TeamServices $team = null)
    {
    }

    /**
     * The guest list of booking $id as stored now. A copy without an id keeps its own list; a
     * booking that is no longer stored has no guests to write to.
     *
     * A locking read: it sees the latest committed list even inside a transaction of the caller
     * that started earlier (the Scheduler's reminder run), and a guest removal that is still running
     * finishes first (BookingStore::removeGuest locks the row FOR UPDATE). A removal that starts
     * afterwards waits for the caller's transaction, so a removed address never gets a later mail.
     */
    private function currentGuests(int $id, mixed $copy): ?string
    {
        if ($id < 1) {
            return is_string($copy) ? $copy : null;
        }

        // Keeps a change of the server key out until the mails are gone, so from here on their links are
        // signed with the key that is in use when they arrive. Before the booking is locked, as everywhere.
        ServerKey::refresh($this->db);
        $row = $this->db->setQuery('SELECT ' . implode(', ', $this->db->quoteName(BookingData::readColumns())) . ' FROM '
            . $this->db->quoteName('#__appointments_bookings')
            . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id . ' LOCK IN SHARE MODE')->loadAssoc();
        // Stored encrypted; a list that cannot be opened has no guest to write to.
        $guests = $row ? $this->data()->openLenient($row)['guest_emails'] : null;

        return is_string($guests) ? $guests : null;
    }

    private function data(): BookingData
    {
        $keys = KeyProvider::fromApplication();

        if ($this->data === null || $this->dataKeys !== $keys) {
            $this->data = BookingData::fromApplication();
            $this->dataKeys = $keys;
        }

        return $this->data;
    }

    /**
     * @param   bool  $withLinks  false for a booking that is deleted: its signed links would lead nowhere, so the
     *                            invitee's mail carries none and the guests, who could only remove their address
     *                            from a booking that is gone, get no mail.
     */
    public function send(array $booking, string $purpose, \DateTimeImmutable $now, bool $hostOnly = false, bool $withLinks = true): void
    {
        if (!in_array($purpose, DefaultTemplates::SENT, true)) {
            throw new \InvalidArgumentException('Unsupported notification purpose.');
        }

        $app = Factory::getApplication();
        // Convert global mail disablement into the component's recoverable
        // notification failure, not a page-level Joomla exception after saving.
        if (!$app->get('mailonline', true)) {
            Log::add('Appointment notification disabled: booking ' . (int) $booking['id'] . ', purpose ' . $purpose, Log::ERROR, 'com_appointments');
            throw new NotificationException('Appointment mail delivery is disabled.');
        }
        // Fail closed: without a configured public site URL no mail goes out, so no link is ever
        // built from the Host header of a request. The system checks show this as an error.
        if (PublicSiteUrl::current() === null) {
            Log::add('Appointment notification refused: no valid public site URL is configured (booking ' . (int) $booking['id']
                . ', purpose ' . $purpose . ').', Log::ERROR, 'com_appointments');
            throw new NotificationException('No valid public site URL is configured (component option or live_site).');
        }
        ServerKey::refresh($this->db);
        // The fields as they are now (fieldCache).
        $this->fieldCache = [];
        // Callers pass a stored row or a row opened before: opening is idempotent. A field that
        // cannot be decrypted is left blank (no mail to that address), only its column is logged.
        $failed = [];
        $booking = $this->data()->openLenient($booking, $failed);

        if ($failed !== []) {
            Log::add('Appointment notification: booking ' . (int) $booking['id'] . ' has fields that could not be decrypted (' . implode(', ', $failed) . ').', Log::WARNING, 'com_appointments');
        }

        $event = $this->event((int) $booking['eventtype_id']);
        $hostParams = json_decode((string) $event['host_params'], true) ?: [];
        // Every recipient uses their own account language, else the site's default.
        $siteLanguage = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $hostLanguage = MailLanguage::resolve((string) ($hostParams['language'] ?? ''), $siteLanguage);
        // With a target calendar in use, the host and every other user of that calendar get a mail
        // without invitation (CalendarNotice); without one, the host keeps the mail with invitation.
        // A host without write access to the target keeps the mail with invitation (no copy is
        // written), while every other user of the calendar still gets theirs.
        $calendar = $this->calendarAudience($booking, $event);
        $recipients = [];
        // The guests of the stored booking now, not of the copy the caller loaded earlier: a guest
        // who removed their address in the meantime gets no further mail and is no attendee of the
        // calendar entry. The list is read with a shared lock inside a transaction (a savepoint when the
        // caller, such as the Scheduler, already holds one) that lasts until every mail is out, so a
        // guest removal (BookingStore::removeGuest, FOR UPDATE on the same row) waits for the delivery
        // and a removed address is never written to afterwards.
        $stored = (int) $booking['id'] > 0;

        if ($stored) {
            $this->db->transactionStart(true);
        }

        try {
            $booking['guest_emails'] = $this->currentGuests((int) $booking['id'], $booking['guest_emails'] ?? null);

            if (!$hostOnly && !empty($booking['invitee_email'])) {
                $guests = isset(DefaultTemplates::GUEST[$purpose]) ? PrivacyAddress::guestList($booking['guest_emails'] ?? null) : [];
                $languages = MailLanguage::forAddresses($this->db, [$booking['invitee_email'], ...$guests], $siteLanguage);
                $recipients[] = [$booking['invitee_email'], $languages[$booking['invitee_email']], false, true, false];
                // A guest gets the guest template of the purpose, with a neutral salutation and the
                // link that removes only their own address. A purpose without one is not sent to guests.
                foreach ($guests as $guest) {
                    $recipients[] = [$guest, $languages[$guest], false, false, true];
                }
            }
            if ($calendar === null || $calendar['host_fallback']) {
                $recipients[] = [$event['host_email'], $hostLanguage, true, false, false];
            }

            $failures = 0;
            $conferences = ConferenceService::forComponent($this->db);

            foreach ($recipients as [$address, $tag, $isHost, $canManage, $isGuest]) {
                try {
                    $recipientPurpose = $isHost ? (DefaultTemplates::HOST[$purpose] ?? $purpose)
                        : ($isGuest ? DefaultTemplates::GUEST[$purpose] : $purpose);
                    $template = $this->template((int) $booking['eventtype_id'], $recipientPurpose, $tag);
                    $language = new Language($tag);
                    $language->load('com_appointments', JPATH_ADMINISTRATOR . '/components/com_appointments', $tag, true);
                    // «Label:» before a link on its own line, «Label :» in French.
                    $labelFormat = $language->_('COM_APPOINTMENTS_MAIL_LINK_LABEL');
                    $labelFormat = str_contains($labelFormat, '%s') ? $labelFormat : '%s:';
                    // The host reads the time in the host's zone, the invitee and the guests in the invitee's
                    // zone with the host's time added when it differs. The host mail names the invitee's
                    // time on a line of its own ({invitee_time}).
                    $hostZone = (string) (!empty($hostParams['timezone']) ? $hostParams['timezone'] : $app->get('offset', 'UTC'));
                    $timezone = $isHost ? $hostZone : (string) $booking['invitee_timezone'];
                    $presentation = (new MailPresentation())->placeholders($booking, $tag, $timezone, $isHost ? '' : $hostZone);
                    $stateKey = match ((int) $booking['state']) {
                        0 => 'COM_APPOINTMENTS_MAIL_STATE_PENDING',
                        1 => 'COM_APPOINTMENTS_MAIL_STATE_CONFIRMED',
                        2 => 'COM_APPOINTMENTS_MAIL_STATE_CANCELLED',
                        default => throw new \InvalidArgumentException('Invalid notification booking state.'),
                    };
                    $presentation['{state_label}'] = $language->_($stateKey);
                    $template['subject'] = strtr($template['subject'], $presentation);
                    $template['body'] = strtr($template['body'], $presentation);
                    // A cancelled appointment offers only the erase link (ManageLinks), also in the placeholders.
                    $links = !$withLinks ? [] : ($canManage ? ManageLinks::forState($this->links($booking, $tag), (int) $booking['state'])
                        : ($isGuest ? $this->guestLinks($booking, $address, $tag) : []));
                    $recipientBooking = $booking;
                    if ($isHost && !empty($booking['conference_url'])) {
                        $recipientBooking['conference_url'] = $conferences->hostUrl($booking) ?? $booking['conference_url'];
                    }
                    // A telephone appointment without its own location text names its type in the
                    // invitation and in {location}, in the recipient's language (EventLocation).
                    $translate = static fn (string $key): string => $language->_($key);
                    $recipientEvent = $event;
                    $recipientEvent['location'] = EventLocation::text((string) $event['location_type'], (string) ($event['location_text'] ?? ''),
                        $canManage ? EventLocation::INVITEE_MAIL : EventLocation::NEUTRAL, $translate);
                    // What the invitee entered: the answers for the invitee and the host, never for a guest,
                    // and nothing of an erased booking.
                    $erased = !empty($booking['anonymised_utc']);
                    $answers = $isGuest || $erased ? ''
                        : BookingDetails::answers($this->fields((int) $booking['eventtype_id']), $booking['custom_fields'] ?? null, $translate, $labelFormat);
                    $inviteeTime = $erased ? '' : (new MailPresentation())->inviteeTime($booking, $tag, $hostZone);

                    if ($isHost) {
                        // The host's copy: another address as organiser and the host as attendee, so a mail
                        // client offers to put it into the calendar (CalendarOrganizer). Without an address
                        // distinct from the host's own, the copy is published instead (the system checks warn).
                        $organizer = CalendarOrganizer::forHost((string) $event['host_email'],
                            (string) ComponentHelper::getParams('com_appointments')->get('calendar_organizer_email', ''),
                            (string) $app->get('mailfrom'), (string) $app->get('fromname'));

                        if ($organizer !== null) {
                            $recipientEvent['organizer_email'] = $organizer['email'];
                            $recipientEvent['organizer_name'] = $organizer['name'];
                            $recipientEvent['host_attendee'] = true;
                        } else {
                            $recipientEvent['publish'] = true;
                        }

                        // Everything the invitee entered in the calendar entry's description, so the entry is
                        // complete on its own. {description} of the template stays the event's description.
                        if (!$erased) {
                            $recipientEvent['calendar_description'] = $this->hostDescription($booking, $event, $answers, $inviteeTime, $language, $translate, $labelFormat);
                        }
                    }

                    // Of the origin of the booking only the channel and the campaign name (Attribution::text()): for the host
                    // only, never for the invitee or a guest, and nothing of an erased booking.
                    $origin = $isHost && !$erased ? Attribution::text(Attribution::decode($booking['attribution'] ?? null), $translate, $labelFormat) : '';
                    $message = (new MailComposer(new IcsWriter()))->compose($template, $recipientBooking, $recipientEvent, $links, $now,
                        ['{field_answers}' => $answers, '{invitee_time}' => $inviteeTime, '{attribution}' => $origin]);
                    // Each URL on a line of its own: a signed URL is long and has no break opportunity. The HTML
                    // part shows the label as link text instead (MailHtml), the text part keeps the full URL.
                    if (!empty($recipientBooking['conference_url']) && !str_contains($message['body'], $recipientBooking['conference_url'])) {
                        $message['body'] .= "\n\n" . sprintf($labelFormat, $language->_('COM_APPOINTMENTS_MAIL_JOIN')) . "\n" . $recipientBooking['conference_url'];
                    }

                    $footer = $canManage ? ManageLinks::footer($links, $translate, $labelFormat) : '';

                    if ($footer !== '') {
                        $message['body'] .= "\n\n" . $footer;
                    }

                    if ($isGuest) {
                        $message['body'] .= "\n\n" . sprintf($labelFormat, $language->_('COM_APPOINTMENTS_MAIL_GUEST_REMOVE')) . "\n" . $links['guest_remove_url'];
                    }

                    $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
                    $mailer->setSender([(string) $app->get('mailfrom'), (string) $app->get('fromname')]);
                    $mailer->addRecipient($address);
                    $mailer->setSubject($message['subject']);
                    // HTML in the site's mail layout when com_mails sends HTML, the text stays as
                    // alternative part. A site with plain-text mails keeps the text mail.
                    // Known URLs with the label they are shown with in the HTML part.
                    $known = [];
                    if (!empty($recipientBooking['conference_url'])) {
                        $known[(string) $recipientBooking['conference_url']] = $language->_('COM_APPOINTMENTS_MAIL_JOIN');
                    }
                    foreach (['reschedule_url' => 'COM_APPOINTMENTS_MAIL_RESCHEDULE', 'cancel_url' => 'COM_APPOINTMENTS_MAIL_CANCEL',
                        'erase_url' => 'COM_APPOINTMENTS_MAIL_DELETE', 'guest_remove_url' => 'COM_APPOINTMENTS_MAIL_GUEST_REMOVE'] as $field => $key) {
                        if (!empty($links[$field])) {
                            $known[(string) $links[$field]] = $language->_($key);
                        }
                    }
                    // No mailer for the layout: its logo would be an inline part (multipart/related), and
                    // PHPMailer then leaves out the invitation. See invitation().
                    $html = MailHtml::render($message['body'], $tag, (string) $app->get('sitename'), null, null, $known, $this->publicBase());
                    self::invitation($mailer, $message['body'], $html ?? MailHtml::textToHtml($message['body'], $known), $message['calendar']);

                    if (!$mailer->send()) {
                        throw new NotificationException('Mail delivery was rejected.');
                    }
                } catch (NotificationException | MailDisabledException | \PHPMailer\PHPMailer\Exception | \InvalidArgumentException $e) {
                    // Transport exceptions can contain recipients, URLs or SMTP credentials.
                    // Keep diagnostics deliberately limited to an internal booking id and purpose.
                    Log::add('Appointment notification failed: booking ' . (int) $booking['id'] . ', purpose ' . $purpose, Log::ERROR, 'com_appointments');
                    $failures++;
                }
            }

            if ($calendar !== null) {
                $taken = array_map(static fn (array $recipient): string => (string) $recipient[0], $recipients);
                $accounts = [];

                foreach ($calendar['members'] as $member) {
                    $accounts[(int) $member['user_id']] = $member['account'];
                }

                foreach (CalendarNotice::plan($purpose, (int) $event['host_user_id'], $calendar['members'], $taken) as $entry) {
                    try {
                        $this->sendToCalendarUser($entry, $accounts[$entry['user_id']], $booking, $event, $calendar, $siteLanguage, $now, $conferences);
                    } catch (NotificationException | MailDisabledException | \PHPMailer\PHPMailer\Exception | \InvalidArgumentException | \JsonException $e) {
                        Log::add('Appointment calendar notification failed: booking ' . (int) $booking['id'] . ', purpose ' . $purpose, Log::ERROR, 'com_appointments');
                        $failures++;
                    }
                }
            }
        } finally {
            // Nothing is written here: committing only releases the lock (or the savepoint).
            if ($stored) {
                $this->db->transactionCommit(true);
            }
        }

        if ($failures) {
            throw new NotificationException('One or more appointment notifications could not be delivered.');
        }
    }

    /**
     * The users of the target calendar of the event type, or null when no target calendar is in
     * use: none set, internet calendars off or the calendar inactive. Null keeps the host's mail
     * with invitation, so the host always learns of a booking. A calendar that cannot be read
     * counts as none, for the same reason. Every user with access to the calendar is notified: when
     * the host has no effective write access (BookingCalendarBridge then writes no copy),
     * `host_fallback` is true, the host keeps the mail with invitation and the other users still
     * get theirs.
     *
     * @return  array{id: int, title: string, host_fallback: bool, members: list<array{user_id: int, email: string, role: int, muted: bool, backend: bool, account: object}>}|null
     */
    private function calendarAudience(array $booking, array $event): ?array
    {
        $calendarId = (int) ($event['calendar_id'] ?? 0);
        $host = (int) ($event['host_user_id'] ?? 0);

        if ($calendarId < 1 || $host < 1 || (int) ($booking['host_user_id'] ?? $host) !== $host) {
            return null;
        }

        try {
            $team = $this->team ??= TeamServices::fromApplication();

            if (!$team->enabled()) {
                return null;
            }

            $calendar = $team->calendars()->get($calendarId);

            if ($calendar === null || (int) $calendar->state !== 1) {
                return null;
            }

            $grants = $team->grants();
            $hostAccess = $grants->accessFor($host, $calendarId);
            $hostFallback = $hostAccess === null || !$hostAccess->role->canWrite();

            $members = [];

            foreach ($grants->grantsOf($calendarId) as $grant) {
                $userId = (int) $grant->user_id;
                // Effective only: active grant, valid row, active account in a calendar group, second factor.
                // A host who falls back to the mail with invitation gets no second mail as a calendar user.
                if ($userId === $host && $hostFallback) {
                    continue;
                }

                $access = $userId === $host ? $hostAccess : $grants->accessFor($userId, $calendarId);
                $account = $access === null ? null : $this->account($userId);

                if ($account === null || (int) $account->block !== 0) {
                    continue;
                }

                $members[] = [
                    'user_id' => $userId,
                    'email' => (string) $account->email,
                    'role' => $access->role->value,
                    'muted' => \in_array($calendarId, NotificationSwitch::mutedFrom((string) $account->params), true),
                    'backend' => $access->role->holdsKey() && $this->opensBackend($userId),
                    'account' => $account,
                ];
            }

            return ['id' => $calendarId, 'title' => (string) $calendar->title, 'host_fallback' => $hostFallback, 'members' => $members];
        } catch (\Throwable $e) {
            Log::add('Appointment notification: the target calendar of event type ' . (int) $event['id'] . ' could not be read (' . $e::class . ').', Log::WARNING, 'com_appointments');

            return null;
        }
    }

    /**
     * One booking mail to one user of the target calendar, in that user's account language and
     * time zone, without calendar invitation. A role that reads contents gets the details of the
     * calendar copy (the host also the telephone and the moderator link); free/busy gets the time
     * only. Links: the booking in the administrator for whoever may open it, and «My calendars»,
     * where the mails of the calendar are switched off.
     *
     * @param   array{user_id: int, email: string, purpose: string, content: bool, host: bool, backend: bool}  $entry
     * @param   array{id: int, title: string}  $calendar
     */
    /**
     * Address of «My calendars» for a calendar user: the page opens only through a published menu
     * item of its type (MenuViews), so the link carries the item the user may open, in the user's
     * language or in "All", and a language-specific item adds its `lang` code (as TeamMailer).
     */
    private function myCalendarsLink(string $base, object $account, string $tag): string
    {
        try {
            $levels = array_values(array_unique(array_map('intval', Access::getAuthorisedViewLevels((int) ($account->id ?? 0)))));
        } catch (\Throwable $e) {
            // The mail still goes out; its link then lacks the menu item.
            Log::add('Appointment notification: the view levels of a calendar user could not be read (' . $e::class . ').', Log::WARNING, 'com_appointments');
            $levels = [];
        }

        sort($levels);
        $key = $tag . '|' . implode(',', $levels);

        if (!isset($this->myCalendarsLinks[$key])) {
            try {
                $itemId = MenuViews::itemFor($this->db, 'mycalendars', $tag, $levels);
                $code = MenuViews::languageCode($this->db, $itemId);
            } catch (\Throwable $e) {
                // The mail still goes out; its link then lacks the menu item.
                Log::add('Appointment notification: the «My calendars» menu item could not be read (' . $e::class . ').', Log::WARNING, 'com_appointments');
                $itemId = 0;
                $code = '';
            }
            $this->myCalendarsLinks[$key] = rtrim($base, '/') . '/index.php?option=com_appointments&view=mycalendars'
                . ($itemId > 0 ? '&Itemid=' . $itemId : '') . ($code !== '' ? '&lang=' . urlencode($code) : '');
        }

        return $this->myCalendarsLinks[$key];
    }

    private function sendToCalendarUser(array $entry, object $account, array $booking, array $event, array $calendar, string $siteLanguage,
        \DateTimeImmutable $now, ConferenceService $conferences): void
    {
        $app = Factory::getApplication();
        $params = json_decode((string) $account->params, true) ?: [];
        $tag = MailLanguage::resolve((string) ($params['language'] ?? ''), $siteLanguage);
        $timezone = (string) ($params['timezone'] ?? '');

        if (!\in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $timezone = (string) $app->get('offset', 'UTC');
        }

        $template = $this->template((int) $booking['eventtype_id'], $entry['purpose'], $tag);
        $language = new Language($tag);
        $language->load('com_appointments', JPATH_ADMINISTRATOR . '/components/com_appointments', $tag, true);
        $labelFormat = $language->_('COM_APPOINTMENTS_MAIL_LINK_LABEL');
        $labelFormat = str_contains($labelFormat, '%s') ? $labelFormat : '%s:';
        $presentation = (new MailPresentation())->placeholders($booking, $tag, $timezone);
        $title = trim((string) preg_replace('/[\r\n\t]+/', ' ', $calendar['title']));
        $base = $this->publicBase();
        $links = [];

        if ($entry['content']) {
            $presentation['{state_label}'] = $language->_(match ((int) $booking['state']) {
                0 => 'COM_APPOINTMENTS_MAIL_STATE_PENDING',
                1 => 'COM_APPOINTMENTS_MAIL_STATE_CONFIRMED',
                2 => 'COM_APPOINTMENTS_MAIL_STATE_CANCELLED',
                default => throw new \InvalidArgumentException('Invalid notification booking state.'),
            });
            $template['subject'] = strtr($template['subject'], $presentation);
            $template['body'] = strtr($template['body'], $presentation);
            // The host gets the whole booking with the moderator link; every other calendar user only
            // what the calendar copy shows (an allowlist), so no edited template reaches the telephone,
            // the answers or the cancellation reason.
            $recipientBooking = $entry['host'] ? $booking : CalendarNotice::contentBooking($booking);

            if ($entry['host'] && !empty($booking['conference_url'])) {
                $recipientBooking['conference_url'] = $conferences->hostUrl($booking) ?? $booking['conference_url'];
            }

            // One pass with the calendar title, so no answer can become a placeholder. The host, and
            // only the host, also gets the answers and the visitor's time, like the host_* mails.
            $extra = ['{calendar_title}' => $title];

            if ($entry['host'] && empty($booking['anonymised_utc'])) {
                $extra['{field_answers}'] = BookingDetails::answers($this->fields((int) $booking['eventtype_id']), $booking['custom_fields'] ?? null,
                    static fn (string $key): string => $language->_($key), $labelFormat);
                $extra['{invitee_time}'] = (new MailPresentation())->inviteeTime($booking, $tag, $timezone);
                $extra['{attribution}'] = Attribution::text(Attribution::decode($booking['attribution'] ?? null),
                    static fn (string $key): string => $language->_($key), $labelFormat);
            }

            // {location} of a telephone appointment without its own text: the neutral label, as in
            // the host_* mails (EventLocation). This mail carries no invitation, the synchronised
            // calendar entry is written elsewhere and stays as it is.
            $mailEvent = $event;
            $mailEvent['location'] = EventLocation::text((string) $event['location_type'], (string) ($event['location_text'] ?? ''),
                EventLocation::NEUTRAL, static fn (string $key): string => $language->_($key));
            $message = (new MailComposer(new IcsWriter()))->compose($template, $recipientBooking, $mailEvent, [], $now, $extra);
            $message = ['subject' => $message['subject'], 'body' => $message['body']];
            $conference = (string) ($recipientBooking['conference_url'] ?? '');

            if ($conference !== '' && (int) $booking['state'] !== 2) {
                $links[$conference] = 'COM_APPOINTMENTS_MAIL_JOIN';
            }

            if ($entry['backend'] && $base !== null) {
                $links[rtrim($base, '/') . '/administrator/index.php?option=com_appointments&view=booking&id=' . (int) $booking['id']] = 'COM_APPOINTMENTS_MAIL_CALENDAR_LINK_BOOKING';
            }
        } else {
            $message = CalendarNotice::freeBusyText($template, $presentation + ['{calendar_title}' => $title]);
        }

        if ($base !== null) {
            $links[$this->myCalendarsLink($base, $account, $tag)] = 'COM_APPOINTMENTS_MAIL_CALENDAR_LINK_SETTINGS';
        }

        $known = [];

        foreach ($links as $url => $key) {
            $known[(string) $url] = $language->_($key);

            if (!str_contains($message['body'], (string) $url)) {
                $message['body'] .= "\n\n" . sprintf($labelFormat, $language->_($key)) . "\n" . $url;
            }
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $message['subject'])) {
            throw new \InvalidArgumentException('Invalid mail subject.');
        }

        $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
        $mailer->setSender([(string) $app->get('mailfrom'), (string) $app->get('fromname')]);
        $mailer->addRecipient($entry['email']);
        $mailer->setSubject($message['subject']);
        $html = MailHtml::render($message['body'], $tag, (string) $app->get('sitename'), null, $mailer, $known, $base);

        if ($html !== null) {
            $mailer->isHtml(true);
            $mailer->setBody($html);
            $mailer->AltBody = $message['body'];
        } else {
            $mailer->setBody($message['body']);
            $mailer->isHtml(false);
        }

        // No attachment: the entry arrives through the calendar synchronisation.
        if (!$mailer->send()) {
            throw new NotificationException('Mail delivery was rejected.');
        }
    }

    /** Name, address, parameters and state of an account, or null. */
    private function account(int $userId): ?object
    {
        $db = $this->db;
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName(['id', 'name', 'email', 'params', 'block']))->from($db->quoteName('#__users'))
            ->where($db->quoteName('id') . ' = :id')->bind(':id', $userId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /** Whether the account may open the booking in the administrator. */
    private function opensBackend(int $userId): bool
    {
        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

        return (int) $user->id === $userId && (int) $user->block === 0
            && $user->authorise('core.login.admin') && $user->authorise('core.manage', 'com_appointments');
    }

    public function event(int $eventId): array
    {
        $db = $this->db;
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName(['e.id', 'e.title', 'e.description', 'e.duration_minutes', 'e.location_type', 'e.location_text',
            'e.host_user_id', 'e.calendar_id']))
            ->select($db->quoteName('u.email', 'host_email'))->select($db->quoteName('u.name', 'host_name'))
            ->select($db->quoteName('u.params', 'host_params'))
            ->from($db->quoteName('#__appointments_eventtypes', 'e'))
            ->join('INNER', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('e.host_user_id'))
            ->where($db->quoteName('e.id') . ' = ' . $eventId);
        $event = $db->setQuery($query)->loadAssoc();

        if (!$event || !filter_var($event['host_email'], FILTER_VALIDATE_EMAIL)) {
            throw new NotificationException('The appointment host has no valid mail address.');
        }

        $event['description'] = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $event['description'])), ENT_QUOTES, 'UTF-8');

        return $event;
    }

    public function template(int $eventId, string $purpose, string $language): array
    {
        $db = $this->db;
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName(['subject', 'body']))->from($db->quoteName('#__appointments_templates'))
            ->where($db->quoteName('eventtype_id') . ' IN (0,' . $eventId . ')')
            ->where($db->quoteName('purpose') . ' = ' . $db->quote($purpose))
            ->where($db->quoteName('language') . ' = ' . $db->quote($language))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('eventtype_id') . ' DESC')->setLimit(1);
        $row = $db->setQuery($query)->loadAssoc();
        if ($row) {
            return $row;
        }

        [$subject, $body] = DefaultTemplates::all()[$purpose]
            ?? throw new NotificationException('No template is available for this notification.');
        $strings = new Language($language);
        $strings->load('com_appointments', JPATH_ADMINISTRATOR . '/components/com_appointments', $language, true);

        return ['subject' => $strings->_($subject), 'body' => str_replace('\n', "\n", $strings->_($body))];
    }

    /**
     * Text, HTML and the invitation of a mail as one multipart/alternative: text/plain, text/html
     * and text/calendar with the method of the calendar (REQUEST or CANCEL). That alternative is
     * the part Outlook, Gmail and Apple Mail present as an invitation with «Accept» or «Add to
     * calendar»; an .ics attachment is only a file to open. One calendar part, no copy as an
     * attachment, so no client shows the entry twice.
     *
     * PHPMailer writes $Ical only into a message of type «alt» (or «alt_attach»): the mail always
     * has an HTML part (on a site with plain-text mails the same text as escaped paragraphs) and no
     * inline part, which is why the layout's logo is not embedded in these mails.
     */
    public static function invitation(object $mailer, string $text, string $html, string $calendar): void
    {
        $mailer->isHtml(true);
        $mailer->setBody($html);
        $mailer->AltBody = $text;
        $mailer->addCustomHeader('Content-Class', 'urn:content-classes:calendarmessage');
        $mailer->Ical = $calendar;
    }

    /**
     * DESCRIPTION of the host's copy: the event's description, then name and address always,
     * telephone, guests and the invitee's time when there are any, then every answer.
     */
    private function hostDescription(array $booking, array $event, string $answers, string $inviteeTime, Language $language,
        callable $translate, string $labelFormat): string
    {
        $origin = Attribution::decode($booking['attribution'] ?? null);
        $rows = [
            $language->_('COM_APPOINTMENTS_MAIL_DETAIL_NAME') => (string) ($booking['invitee_name'] ?? ''),
            $language->_('COM_APPOINTMENTS_MAIL_DETAIL_EMAIL') => (string) ($booking['invitee_email'] ?? ''),
        ];

        foreach ([
            'COM_APPOINTMENTS_MAIL_DETAIL_PHONE' => (string) ($booking['invitee_phone'] ?? ''),
            'COM_APPOINTMENTS_MAIL_DETAIL_GUESTS' => implode(', ', PrivacyAddress::guestList($booking['guest_emails'] ?? null)),
            'COM_APPOINTMENTS_MAIL_DETAIL_INVITEE_TIME' => $inviteeTime,
            // Of the origin only the channel and the campaign name, as in the host mail (Attribution::text()).
            'COM_APPOINTMENTS_ATTRIBUTION_CHANNEL' => Attribution::channelName($origin, $translate),
            'COM_APPOINTMENTS_ATTRIBUTION_CAMPAIGN' => Attribution::campaignName($origin),
        ] as $key => $value) {
            if ($value !== '') {
                $rows[$language->_($key)] = $value;
            }
        }

        return trim(BookingDetails::clean((string) ($event['description'] ?? '')) . "\n\n"
            . BookingDetails::host($rows, $answers, $translate, $labelFormat));
    }

    /**
     * The custom fields of an event type in the order of the booking form, for the answers in a
     * mail (BookingDetails). Unpublished fields too: an answer given before stays labelled.
     *
     * @return list<array{id: int, label: string, type: string}>
     */
    private function fields(int $eventId): array
    {
        if (!isset($this->fieldCache[$eventId])) {
            $db = $this->db;
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select($db->quoteName(['id', 'label', 'type']))->from($db->quoteName('#__appointments_fields'))
                ->where($db->quoteName('eventtype_id') . ' = ' . $eventId)
                ->order([$db->quoteName('ordering'), $db->quoteName('id')]);
            $this->fieldCache[$eventId] = $db->setQuery($query)->loadAssocList() ?: [];
        }

        return $this->fieldCache[$eventId];
    }

    /**
     * Public site URL for HTML mail layouts: the component's public_site_url, then live_site
     * (PublicSiteUrl), never the address of the request. Null when none is configured.
     */
    private function publicBase(): ?string
    {
        return PublicSiteUrl::current();
    }

    /**
     * The signed reschedule, cancel and erase addresses of $booking (id, modified_utc and, when
     * known, eventtype_id). $language is the language of the reader (a tag such as de-DE), which
     * chooses the menu item that frames the pages (ManageMenuItem); '' uses the site default.
     */
    public function links(array $booking, string $language = ''): array
    {
        $base = $this->linkBase();
        $signed = new SignedLink(KeyProvider::fromApplication());
        $result = [];
        $names = ['reschedule' => 'reschedule_url', 'cancel' => 'cancel_url', 'erase' => 'erase_url'];
        $frame = $this->frame($booking, $language);

        foreach ($names as $action => $key) {
            $result[$key] = $base . '/index.php?' . http_build_query([
                'option' => 'com_appointments', 'view' => 'manage', 'id' => (int) $booking['id'], 'action' => $action,
                'signature' => $signed->sign((int) $booking['id'], $action, $booking['modified_utc']),
            ] + $frame);
        }

        return $result;
    }

    /**
     * The guest's own address and the signed link that removes only that address from the
     * booking. The address is bound into the signature, never written into the URL.
     */
    public function guestLinks(array $booking, string $guest, string $language = ''): array
    {
        $signed = new SignedLink(KeyProvider::fromApplication());

        return [
            'guest_email' => $guest,
            'guest_remove_url' => $this->linkBase() . '/index.php?' . http_build_query([
                'option' => 'com_appointments', 'task' => 'guest.confirm', 'id' => (int) $booking['id'],
                'signature' => $signed->signGuest((int) $booking['id'], $guest, $booking['modified_utc']),
            ] + $this->frame($booking, $language)),
        ];
    }

    /**
     * ['Itemid' => …] of the menu item that frames the signed pages of $booking, or [] for none.
     * The parameter only picks the page frame; the signature does not cover it and needs not to.
     *
     * @return array<string, int>
     */
    private function frame(array $booking, string $language): array
    {
        $eventtypeId = (int) ($booking['eventtype_id'] ?? 0);

        if ($eventtypeId < 1 && (int) ($booking['id'] ?? 0) > 0) {
            $eventtypeId = (int) $this->db->setQuery('SELECT ' . $this->db->quoteName('eventtype_id') . ' FROM '
                . $this->db->quoteName('#__appointments_bookings') . ' WHERE ' . $this->db->quoteName('id') . ' = '
                . (int) $booking['id'])->loadResult();
        }

        if ($language === '') {
            $language = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        }

        $itemId = ManageMenuItem::find($this->db, $eventtypeId, $language);

        return $itemId > 0 ? ['Itemid' => $itemId] : [];
    }

    /**
     * Public site root for signed links, without a trailing slash: the configured address only
     * (PublicSiteUrl). Never the address of the request, whose Host header a visitor chooses.
     */
    private function linkBase(): string
    {
        return PublicSiteUrl::current()
            ?? throw new NotificationException('No valid public site URL is configured (component option or live_site).');
    }
}
