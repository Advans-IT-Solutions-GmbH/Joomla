<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Site\Controller;

use Advans\Component\Appointments\Administrator\Service\ServerKey;
use Advans\Component\Appointments\Administrator\Helper\BookingCaptcha;
use Advans\Component\Appointments\Administrator\Helper\BookingInput;
use Advans\Component\Appointments\Administrator\Helper\BookingValidationException;
use Advans\Component\Appointments\Administrator\Helper\ConsentMode;
use Advans\Component\Appointments\Administrator\Helper\EventLocation;
use Advans\Component\Appointments\Administrator\Helper\FormGuard;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\ManageMenuItem;
use Advans\Component\Appointments\Administrator\Helper\SlotTakenException;
use Advans\Component\Appointments\Administrator\Helper\UtcTimestamp;
use Advans\Component\Appointments\Administrator\Service\AttributionTracker;
use Advans\Component\Appointments\Administrator\Service\FeedService;
use Advans\Component\Appointments\Administrator\Service\InvalidBookingLinkException;
use Advans\Component\Appointments\Administrator\Service\RateLimiter;
use Advans\Component\Appointments\Site\Helper\PrivacyLink;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

class BookingController extends BaseController
{
    public function submit(): bool
    {
        $sessionToken = Session::getFormToken();

        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($sessionToken, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }

        $eventId = $this->input->getInt('id', 0);

        // Fail closed: without a configured public site URL no mail can be sent, so no booking is
        // taken. The booking page then shows its neutral notice; nothing of the form is kept.
        if (\Advans\Component\Appointments\Administrator\Helper\PublicSiteUrl::current() === null) {
            \Joomla\CMS\Log\Log::add('Appointment booking refused: no valid public site URL is configured.', \Joomla\CMS\Log\Log::ERROR, 'com_appointments');
            $this->setRedirect(Route::_('index.php?option=com_appointments&view=eventtype&id=' . $eventId, false));

            return false;
        }

        $events = $this->getModel('Eventtype');
        $event = $events->getItem($eventId);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $keys = KeyProvider::fromApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $data = $this->input->post->get('booking', [], 'array');
        $this->app->setUserState('com_appointments.booking.' . $eventId, $data);

        if (!(new RateLimiter($db, $keys))->allow('booking', $this->input->server->getString('REMOTE_ADDR'), $now, 10, 3600)) {
            return $this->refuse($eventId, 'COM_APPOINTMENTS_BOOKING_ERROR_RATE');
        }

        $genuine = fn (?KeyProvider $keys): bool => $keys !== null && (new FormGuard($keys))->verify(
            $eventId, $this->input->post->getInt('rendered_at', 0), $sessionToken,
            $this->input->post->getString('form_signature', ''), $this->input->post->getString('website', ''), $now
        );

        // A form that was open when the server key was changed is still accepted.
        if (!$genuine($keys) && !$genuine(ServerKey::fromApplication($db)->former())) {
            return $this->refuse($eventId, 'COM_APPOINTMENTS_BOOKING_ERROR_FORM');
        }

        // The Default Captcha of the Global Configuration, if one is chosen. Refused before any
        // field is checked or stored; the entries stay for the next attempt with a new captcha.
        if (!BookingCaptcha::passed((string) $this->app->get('captcha', ''), $this->input->post->getString(BookingCaptcha::FIELD, ''))) {
            return $this->refuse($eventId, 'COM_APPOINTMENTS_BOOKING_ERROR_CAPTCHA');
        }

        $start = is_string($data['start'] ?? null) ? UtcTimestamp::parse($data['start']) : null;
        $fieldErrors = [];

        if ($start === null) {
            $fieldErrors['start'] = 'COM_APPOINTMENTS_BOOKING_ERROR_SLOT';
        }

        // The checkbox exists only in the acknowledge and consent modes; in the notice mode a
        // posted value is ignored and nothing is required or stored.
        $params = ComponentHelper::getParams('com_appointments');
        $consentMode = ConsentMode::fromParams($params);
        $proof = [];

        // The version names the exact label of the current options: the view derives it with the same
        // helper and sends the version of the label it showed. A tick given to another mode or wording
        // (the options changed while the form was open) counts as missing, so the visitor confirms the
        // label now shown.
        $version = '';

        if (ConsentMode::requiresCheckbox($consentMode)) {
            $label = ConsentMode::labelText($consentMode, PrivacyLink::resolve($params) !== '',
                static fn (string $key): string => Text::_($key), Text::_('COM_APPOINTMENTS_BOOKING_PRIVACY_LINK'));
            $version = ConsentMode::version($consentMode, $this->app->getLanguage()->getTag(), $label);
        }

        if (ConsentMode::requiresCheckbox($consentMode) && ($this->input->post->getInt('consent') !== 1
            || !hash_equals($version, $this->input->post->getString('consent_version', '')))) {
            $fieldErrors['consent'] = $consentMode === ConsentMode::ACKNOWLEDGE
                ? 'COM_APPOINTMENTS_BOOKING_ERROR_ACKNOWLEDGE' : 'COM_APPOINTMENTS_BOOKING_ERROR_CONSENT';
        } elseif ($consentMode === ConsentMode::CONSENT) {
            $proof = ['consent_utc' => $now->format('Y-m-d H:i:s'), 'consent_version' => $version];
        }

        if ($fieldErrors !== []) {
            // Report the other fields in the same round trip, so the visitor corrects
            // everything at once. Nothing is saved on this path.
            try {
                (new BookingInput())->validate($data, $events->getFields($eventId), $this->app->getLanguage()->getTag(),
                    BookingInput::requiresPhone((string) $event->location_type),
                    BookingInput::maxGuests($params->get('max_guests', BookingInput::DEFAULT_MAX_GUESTS)), BookingInput::fixedDialCode($params));
            } catch (BookingValidationException $e) {
                if ($e->fieldErrors === []) {
                    return $this->refuse($eventId, $e->languageKey);
                }

                $fieldErrors += $e->fieldErrors;
            }

            return $this->refuse($eventId, '', $fieldErrors);
        }

        try {
            // The origin of the visit, from the session and this request: never a form field.
            $booking = $this->getModel('Booking')->create($events, $eventId, $data, $start, $now, $proof,
                AttributionTracker::forBooking($this->app, $now));
        } catch (BookingValidationException $e) {
            return $this->refuse($eventId, $e->fieldErrors === [] ? $e->languageKey : '', $e->fieldErrors);
        } catch (SlotTakenException $e) {
            return $this->refuse($eventId, 'COM_APPOINTMENTS_BOOKING_ERROR_TAKEN');
        }

        // The model removed the origin from the session as soon as the booking was committed.
        $this->app->setUserState('com_appointments.booking.' . $eventId, null);
        $this->app->setUserState('com_appointments.booking_errors.' . $eventId, null);
        $this->app->setUserState('com_appointments.confirmation.id', (int) $booking['id']);
        $this->app->setUserState('com_appointments.confirmation.modified_utc', (string) $booking['modified_utc']);
        $this->app->setUserState('com_appointments.confirmation.sequence', (int) $booking['sequence']);
        // The confirmation lands at its card, so modules a template places above the component
        // do not push the outcome out of the first screen; the booking script focuses its status.
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=booking' . $this->frame($eventId), false) . '#appointment-confirmation');

        return true;
    }

    /**
     * The calendar entry of the appointment on the confirmation page, as an .ics download.
     * Like that page it is only available to the browser session that made the booking; the
     * entry carries the same UID as the one attached to the confirmation email, so a calendar
     * that already holds the appointment updates it instead of adding a second one.
     */
    public function ics(): void
    {
        $booking = $this->getModel('Booking')->getItem();

        // Only the appointment the page showed: a link of an earlier confirmation in another tab is
        // stale once this session booked again, and never returns the newer appointment.
        if ($this->input->getInt('id', 0) !== (int) $booking->id || (int) $booking->state === 2) {
            throw new \RuntimeException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        try {
            // The location as the booking page names it for the invitee (EventLocation).
            $calendar = (new FeedService(Factory::getContainer()->get(DatabaseInterface::class)))->export((int) $booking->id,
                static fn (string $type, string $text): string => EventLocation::text($type, $text, EventLocation::INVITEE_SITE,
                    static fn (string $key): string => Text::_($key)));
        } catch (\DomainException | \InvalidArgumentException $e) {
            throw new \RuntimeException(Text::_('COM_APPOINTMENTS_FEEDS_ERROR_DATA'), 500, $e);
        }

        $this->app->setHeader('Cache-Control', 'private, no-store', true);
        $this->app->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        $this->app->setHeader('Referrer-Policy', 'no-referrer', true);
        $this->app->setHeader('Content-Type', 'text/calendar; charset=UTF-8; method=' . $calendar['method'], true);
        $this->app->setHeader('Content-Disposition', 'attachment; filename="' . $calendar['filename'] . '"', true);
        $this->app->sendHeaders();

        if ($this->input->getMethod() !== 'HEAD') {
            echo $calendar['body'];
        }

        $this->app->close();
    }

    public function manage(): bool
    {
        $token = Session::getFormToken();
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }
        $model = $this->getModel('Manage');

        try {
            $booking = $model->getItem();
        } catch (InvalidBookingLinkException $e) {
            // The form of a link that no longer applies, such as a tab left open while the appointment
            // was rescheduled elsewhere: the page of that link explains it (status 404, the same page
            // for every refused link). Nothing is changed and nothing is looked up for the frame.
            $this->setRedirect(Route::_('index.php?option=com_appointments&view=manage&id=' . $this->input->getInt('id')
                . '&action=' . $this->input->getCmd('action') . '&signature=' . urlencode($this->input->getString('signature', ''))
                . $this->frame(0), false));

            return false;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $keys = KeyProvider::fromApplication();
        $url = 'index.php?option=com_appointments&view=manage&id=' . $this->input->getInt('id')
            . '&action=' . $model->action() . '&signature=' . urlencode($model->signature());
        // The page and its receipt stay in the frame of the event type's booking page, also for a
        // link without an Itemid (a mail sent before the links carried one). Looked up only after
        // getItem() verified the signature (or found this session's receipt), so an unsigned
        // request learns nothing about a booking.
        $url .= $this->frame($booking !== null ? (int) $booking->eventtype_id : 0);
        $month = $this->input->post->getString('month', $this->input->getString('month', ''));
        $zone = $this->input->post->getString('timezone', $this->input->getString('timezone', ''));
        $day = $this->input->post->getString('day', $this->input->getString('day', ''));
        if ($month !== '') {
            $url .= '&month=' . urlencode($month);
            if (in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
                $url .= '&timezone=' . urlencode($zone);
            }
            if (UtcTimestamp::isDate($day) && substr($day, 0, 7) === $month) {
                $url .= '&day=' . urlencode($day);
            }
        }
        $start = $this->input->post->getString('start', '');
        if ($model->action() === 'reschedule' && UtcTimestamp::parse($start) !== null) {
            $url .= '&start=' . urlencode($start);
        }
        $this->setRedirect(Route::_($url, false));
        $focusKey = 'com_appointments.manage_focus_message.' . $this->input->getInt('id') . '.' . $model->action();
        $this->app->setUserState($focusKey, null);

        // Cancelled in the meantime (in another tab, by the host): nothing to change, the page
        // shows the cancelled appointment instead of a form.
        if ($booking !== null && $model->cancelled($booking)) {
            return false;
        }

        if (!(new RateLimiter($db, $keys))->allow('manage', $this->input->server->getString('REMOTE_ADDR'), $now, 60, 900)) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKING_ERROR_RATE'), 'error');
            $this->app->setUserState($focusKey, true);
            return false;
        }
        // Visible fields get their message at the field (manage layout), hidden values
        // a message for the whole form. A valid reason is kept for the next attempt.
        // Kept until the next submission of this action, so the messages are still at their
        // fields when the visitor reloads the page.
        $errorsKey = 'com_appointments.manage_errors.' . $this->input->getInt('id') . '.' . $model->action();
        $this->app->setUserState($errorsKey, null);
        $fieldErrors = [];
        $reason = $this->input->post->get('reason', '', 'raw');
        if (!is_string($reason) || preg_match('//u', $reason) !== 1 || mb_strlen($reason) > 2000 || str_contains($reason, "\0")) {
            $fieldErrors['reason'] = 'COM_APPOINTMENTS_MANAGE_ERROR_REASON';
        } else {
            $this->app->setUserState('com_appointments.cancel_reason', $reason);
        }
        if ($model->action() === 'reschedule' && !in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKING_ERROR_ZONE'), 'error');
            $this->app->setUserState($focusKey, true);
            return false;
        }
        $start = UtcTimestamp::parse($this->input->post->getString('start', ''));
        if ($model->action() === 'reschedule' && $start === null) {
            $fieldErrors['start'] = 'COM_APPOINTMENTS_BOOKING_ERROR_SLOT';
        }
        if ($this->input->post->getInt('confirm') !== 1) {
            $fieldErrors['confirm'] = 'COM_APPOINTMENTS_MANAGE_ERROR_CONFIRM';
        }
        if ($fieldErrors !== []) {
            $this->app->setUserState($errorsKey, $fieldErrors);
            return false;
        }
        // Fail closed like a new booking: a reschedule or cancellation is never saved while its
        // mails cannot be sent. Erasure stays possible; its host notice is logged as not sent.
        if ($model->action() !== 'erase' && \Advans\Component\Appointments\Administrator\Helper\PublicSiteUrl::current() === null) {
            \Joomla\CMS\Log\Log::add('Appointment change refused: no valid public site URL is configured.', \Joomla\CMS\Log\Log::ERROR, 'com_appointments');
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKING_UNAVAILABLE'), 'error');
            $this->app->setUserState($focusKey, true);
            return false;
        }

        try {
            $model->apply($now, $start, $reason);
        } catch (SlotTakenException $e) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKING_ERROR_TAKEN'), 'error');
            $this->app->setUserState($focusKey, true);
            return false;
        } catch (\DomainException $e) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_MANAGE_ERROR_STATE'), 'error');
            $this->app->setUserState($focusKey, true);
            return false;
        } catch (InvalidBookingLinkException $e) {
            // Changed by someone else between the check above and the change: the page of the link
            // (the redirect set above) now explains that the link no longer applies.
            return false;
        }
        $this->app->setUserState('com_appointments.cancel_reason', null);
        // Only the completed state lands at the result: on a refusal the page keeps its top, where
        // the template shows the message, or the first invalid field takes the focus.
        $this->setRedirect(Route::_($url, false) . '#appointment-result');

        return true;
    }

    /**
     * '&Itemid=…' of the page frame of a result, or '' for none. The confirmation, the signed
     * pages and their receipts are no menu views, so without an Itemid Joomla frames them with
     * its default menu item, usually the home page, and the outcome stands below its content.
     * The menu item the request came through when it belongs to this component, else the booking
     * page of the event type or an event type list (ManageMenuItem).
     */
    private function frame(int $eventtypeId): string
    {
        $itemId = ManageMenuItem::frame($this->app->getMenu()->getActive(), Factory::getContainer()->get(DatabaseInterface::class),
            $eventtypeId, $this->app->getLanguage()->getTag());

        return $itemId > 0 ? '&Itemid=' . $itemId : '';
    }

    /**
     * $key is a message for the whole form, shown in the system message area.
     * $fieldErrors are shown at their fields by the booking layout.
     */
    private function refuse(int $eventId, string $key, array $fieldErrors = []): bool
    {
        if ($key !== '') {
            $this->app->enqueueMessage(Text::_($key), 'error');
        }

        $this->app->setUserState('com_appointments.booking_focus_message.' . $eventId,
            $key !== '' && $fieldErrors === [] ? true : null);
        $this->app->setUserState('com_appointments.booking_errors.' . $eventId, $fieldErrors);
        $data = (array) $this->app->getUserState('com_appointments.booking.' . $eventId, []);
        $start = is_string($data['start'] ?? null) ? UtcTimestamp::parse($data['start']) : null;
        $zone = is_string($data['timezone'] ?? null) ? $data['timezone'] : '';
        $url = 'index.php?option=com_appointments&view=eventtype&id=' . $eventId;
        // Back to the details of the same time, unless the time itself is the problem: then
        // the times of its day, refreshed, so the visitor chooses another one.
        $details = !isset($fieldErrors['start']) && $key !== 'COM_APPOINTMENTS_BOOKING_ERROR_TAKEN';

        $validZone = in_array($zone, \DateTimeZone::listIdentifiers(), true);
        if ($validZone) {
            $url .= '&timezone=' . urlencode($zone);
        }

        if ($start !== null && $validZone) {
            $local = $start->setTimezone(new \DateTimeZone($zone));
            $url .= '&month=' . $local->format('Y-m') . '&day=' . $local->format('Y-m-d')
                . ($details ? '&start=' . urlencode(UtcTimestamp::toSql($start)) : '')
                // The clock the visitor switched to stays, like the zone.
                . (in_array($data['clock'] ?? null, ['12', '24'], true) ? '&clock=' . $data['clock'] : '');
        } else {
            $details = false;
        }

        // A field-error response keeps its native autofocus; a section fragment would suppress it.
        // Page-level errors stay in Joomla's system-message area and are focused by the booking script.
        $fragment = $key === '' && $fieldErrors === [] ? ($details ? '#appointment-details' : '#appointment-picker') : '';
        $this->setRedirect(Route::_($url, false) . $fragment);

        return false;
    }
}
