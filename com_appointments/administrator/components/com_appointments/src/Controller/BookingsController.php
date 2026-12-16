<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Controller;

use Advans\Component\Appointments\Administrator\Service\BookingStore;
use Advans\Component\Appointments\Administrator\Service\NotificationService;
use Advans\Component\Appointments\Administrator\Service\NotificationException;
use Advans\Component\Appointments\Administrator\Service\ConferenceService;
use Advans\Component\Appointments\Administrator\Helper\SlotTakenException;
use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

class BookingsController extends BaseController
{
    public function approve(): bool
    {
        return $this->transition(1);
    }

    public function cancel(): bool
    {
        return $this->transition(2);
    }

    public function exportCsv(): void
    {
        $this->requireEditRequest();
        $model = $this->getModel('Bookings', 'Administrator', ['ignore_request' => false]);
        // Appended after the columns of 1.5: event type ID, creation time and the origin of each
        // booking, every field in a column of its own (Attribution::columns()).
        $columns = array_merge(['id', 'eventtype_title', 'start_utc', 'end_utc', 'state', 'invitee_name', 'invitee_first_name', 'invitee_last_name', 'invitee_email',
            'invitee_phone', 'guest_emails', 'custom_fields', 'consent_utc', 'consent_version', 'sequence', 'conference_state', 'conference_error', 'anonymised_utc', 'unverified',
            'eventtype_id', 'created_utc'], \Advans\Component\Appointments\Administrator\Helper\Attribution::columns());
        $this->sendCsv('appointments.csv', $columns, $model->exportRows());
    }

    /**
     * The non-personal campaign aggregate as CSV: bookings per day of booking, event type,
     * campaign and referrer host, with the number per state. Same filters as the list (event
     * type, from, to), applied to the day of booking. It outlives the anonymisation of the
     * bookings, so a campaign can be evaluated at any time.
     */
    public function exportCampaigns(): void
    {
        $this->requireEditRequest();
        $model = $this->getModel('Bookings', 'Administrator', ['ignore_request' => false]);
        $this->sendCsv('appointments-campaigns.csv', ['day', 'eventtype_id', 'eventtype_title', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer_host',
            'bookings', 'pending', 'confirmed', 'cancelled'], $model->campaignRows());
    }

    /**
     * Writes $rows as CSV (formula-safe cells, CsvCell) and sends it as a download.
     *
     * @param   list<string>  $columns
     */
    private function sendCsv(string $filename, array $columns, iterable $rows): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException(Text::_('COM_APPOINTMENTS_BOOKINGS_EXPORT_FAILED'), 503);
        }
        try {
            $db->transactionStart();
            try {
                if (fputcsv($output, $columns, ',', '"', '') === false) {
                    throw new \RuntimeException(Text::_('COM_APPOINTMENTS_BOOKINGS_EXPORT_FAILED'), 503);
                }
                foreach ($rows as $row) {
                    $values = array_map(static fn ($key) =>
                        \Advans\Component\Appointments\Administrator\Helper\CsvCell::safe(isset($row[$key]) ? (string) $row[$key] : null), $columns);
                    if (fputcsv($output, $values, ',', '"', '') === false) {
                        throw new \RuntimeException(Text::_('COM_APPOINTMENTS_BOOKINGS_EXPORT_FAILED'), 503);
                    }
                }
                $db->transactionCommit();
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }
            if (!rewind($output)) {
                throw new \RuntimeException(Text::_('COM_APPOINTMENTS_BOOKINGS_EXPORT_FAILED'), 503);
            }
            $this->app->setHeader('Content-Type', 'text/csv; charset=utf-8', true);
            $this->app->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true);
            $this->app->setHeader('Cache-Control', 'private, no-store', true);
            $this->app->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
            $this->app->sendHeaders();
            if (fpassthru($output) === false) {
                throw new \RuntimeException(Text::_('COM_APPOINTMENTS_BOOKINGS_EXPORT_FAILED'), 503);
            }
        } finally {
            fclose($output);
        }
        $this->app->close();
    }

    /**
     * «Encrypt now» (team-calendars.md, 5.10): encrypt the bookings of 1.3 left
     * in clear text, also after the migration window, and finish the migration.
     * Form token and core.admin; each booking is recorded in the audit log.
     */
    public function encrypt(): bool
    {
        $this->requireEditRequest();
        $user = $this->app->getIdentity();

        if (!$user->authorise('core.admin', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $count = \Advans\Component\Appointments\Administrator\Service\BookingRecords::encryptRemaining(Factory::getContainer()->get(DatabaseInterface::class),
            \Advans\Component\Appointments\Administrator\Helper\KeyProvider::fromApplication(), (int) $user->id);
        \Joomla\CMS\Log\Log::add('Appointment bookings: an administrator (user ' . (int) $user->id . ') encrypted ' . $count . ' bookings of 1.3.',
            \Joomla\CMS\Log\Log::INFO, 'com_appointments');
        $this->app->enqueueMessage(Text::sprintf('COM_APPOINTMENTS_TEAM_E_BOOKINGS_ENCRYPTED', $count));
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));

        return true;
    }

    public function reschedule(): bool
    {
        $this->requireEditRequest();
        $id = $this->input->post->getInt('id');
        if ($id < 1) {
            throw new \InvalidArgumentException(Text::_('COM_APPOINTMENTS_BOOKINGS_START_INVALID'), 400);
        }
        $model = $this->getModel('Booking', 'Administrator', ['ignore_request' => true]);
        $model->getItem($id);
        $value = $this->input->post->getString('start', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/D', $value) !== 1) {
            throw new \InvalidArgumentException(Text::_('COM_APPOINTMENTS_BOOKINGS_START_INVALID'), 400);
        }
        $value = str_replace('T', ' ', $value) . (strlen($value) === 16 ? ':00' : '');
        $start = \Advans\Component\Appointments\Administrator\Helper\UtcTimestamp::parse($value);
        if ($start === null) {
            throw new \InvalidArgumentException(Text::_('COM_APPOINTMENTS_BOOKINGS_START_INVALID'), 400);
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=booking&id=' . $id, false));
        try {
            $booking = (new BookingStore($db))->reschedule($id, $start, $now);
        } catch (SlotTakenException $e) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_SLOT_TAKEN'), 'warning');
            return false;
        } catch (\DomainException $e) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_START_INVALID'), 'warning');
            return false;
        }
        if (!empty($booking['_conference_error']) || !empty($booking['_conference_missing'])) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_STORAGE_ERROR'), 'error');
            return false;
        }
        if (!empty($booking['_conference_cleanup_error'])) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_CLEANUP_FAILED'), 'warning');
        }
        if (($booking['conference_state'] ?? '') === 'failed') {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_MISSING'), 'warning');
        }
        try {
            (new NotificationService($db))->send($booking, (int) $booking['state'] === 2 ? 'cancellation' : 'reschedule', $now);
        } catch (NotificationException $e) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_MAIL_FAILED'), 'error');
            return false;
        }
        $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_RESCHEDULED'), 'message');
        return true;
    }

    private function requireEditRequest(): void
    {
        $token = Session::getFormToken();
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }
        if (!$this->app->getIdentity()->authorise('core.manage', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
    }

    public function retryConference(): bool
    {
        $token = Session::getFormToken();
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }
        $user = $this->app->getIdentity();
        if (!$user->authorise('core.manage', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->input->post->get('cid', [], 'array')), static fn ($id) => $id > 0)));
        $rows = [];
        foreach ($ids as $id) {
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select('*')->from($db->quoteName('#__appointments_bookings'))->where($db->quoteName('id') . ' = ' . $id);
            [$data, $booking] = \Advans\Component\Appointments\Administrator\Service\ServerKey::reading($db, static fn (): array => [
                \Advans\Component\Appointments\Administrator\Helper\BookingData::fromApplication(), $db->setQuery($query)->loadAssoc()]);
            if (!$booking || !$user->authorise('core.edit', 'com_appointments.eventtype.' . (int) $booking['eventtype_id'])) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
            // Personal fields are encrypted at rest: compare and mail the opened row.
            $rows[] = $data->openLenient($booking);
        }
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));
        $success = true;
        foreach ($rows as $booking) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $booking = ConferenceService::forComponent($db)->provision($booking, $now, true);
            if (empty($booking['_conference_changed']) || !empty($booking['_conference_missing']) || !empty($booking['_conference_error'])) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_MISSING'), 'warning');
                $success = false;
                continue;
            }
            try {
                (new NotificationService($db))->send($booking, 'reschedule', $now);
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_RETRIED'), 'message');
            } catch (NotificationException $e) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_MAIL_FAILED'), 'error');
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Deletes the selected bookings, whatever the erase mode: the row goes. A booking that was still
     * to take place (pending or confirmed, end in the future) is announced as cancelled to the invitee
     * and the host with the calendar cancellation, the same mail as a cancellation (NotificationService,
     * purpose `cancellation`), without links to the booking that no longer exists. Needs «Delete» on
     * the event type of each booking; the deletion is recorded in the audit log like an erasure.
     */
    public function delete(): bool
    {
        $token = Session::getFormToken();
        $user = $this->app->getIdentity();
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }
        if (!$user->authorise('core.manage', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->input->post->get('cid', [], 'array')), static fn ($id) => $id > 0)));
        $existing = [];
        $missing = 0;
        foreach ($ids as $id) {
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select($db->quoteName('eventtype_id'))->from($db->quoteName('#__appointments_bookings'))->where($db->quoteName('id') . ' = ' . $id);
            $found = $db->setQuery($query)->loadResult();
            if ($found === null || $found === false) {
                // Already gone (deleted meanwhile, stale list): skipped and reported, not a refusal of the whole batch.
                $missing++;
                continue;
            }
            $eventId = (int) $found;
            if (!$eventId || !$user->authorise('core.delete', 'com_appointments.eventtype.' . $eventId)) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
            $existing[] = $id;
        }
        $ids = $existing;
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $deleted = 0;
        foreach ($ids as $id) {
            $result = (new BookingStore($db))->erase($id, $now, 'admin', true, (int) $user->id);
            if (!empty($result['changed'])) {
                $deleted++;
            }
            if (!empty($result['_conference_cleanup_error'])) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_CLEANUP_FAILED'), 'warning');
            }
            $locked = $result['booking'] ?? null;
            if (empty($result['changed']) || $locked === null || $locked['anonymised_utc'] !== null || (int) $locked['state'] === 2) {
                continue;
            }
            $end = \Advans\Component\Appointments\Administrator\Helper\UtcTimestamp::parse((string) $locked['end_utc']);
            if ($end === null || $end <= $now) {
                continue;
            }
            try {
                // The cancellation advances the invitation's SEQUENCE, so calendar clients apply it.
                (new NotificationService($db))->send(array_merge($locked, ['state' => 2, 'sequence' => (int) $locked['sequence'] + 1]), 'cancellation', $now, false, false);
            } catch (NotificationException $e) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_MAIL_FAILED'), 'error');
            }
        }
        $this->app->enqueueMessage(Text::sprintf('COM_APPOINTMENTS_BOOKINGS_N_DELETED', $deleted), 'message');
        if ($missing > 0) {
            $this->app->enqueueMessage(Text::sprintf('COM_APPOINTMENTS_BOOKINGS_N_MISSING', $missing), 'warning');
        }

        return true;
    }

    public function erase(): bool
    {
        $token = Session::getFormToken();
        $user = $this->app->getIdentity();
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }
        if (!$user->authorise('core.manage', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->input->post->get('cid', [], 'array')), static fn ($id) => $id > 0)));
        $existing = [];
        $missing = 0;
        foreach ($ids as $id) {
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select($db->quoteName('eventtype_id'))->from($db->quoteName('#__appointments_bookings'))->where($db->quoteName('id') . ' = ' . $id);
            $found = $db->setQuery($query)->loadResult();
            if ($found === null || $found === false) {
                // Already gone (deleted meanwhile, stale list): skipped and reported, not a refusal of the whole batch.
                $missing++;
                continue;
            }
            $eventId = (int) $found;
            if (!$eventId || !$user->authorise('core.delete', 'com_appointments.eventtype.' . $eventId)) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
            $existing[] = $id;
        }
        $ids = $existing;
        $delete = match (ComponentHelper::getParams('com_appointments')->get('erase_mode', 'anonymise')) {
            'anonymise' => false,
            'delete' => true,
            default => throw new \RuntimeException(Text::_('COM_APPOINTMENTS_CONFIG_ERASE_INVALID')),
        };
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($ids as $id) {
            $result = (new BookingStore($db))->erase($id, $now, 'admin', $delete, (int) $user->id);
            if (!empty($result['_conference_cleanup_error'])) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_CLEANUP_FAILED'), 'warning');
            }
            if ($result['notification'] !== null) {
                try {
                    (new NotificationService($db))->send($result['notification'], 'erasure_notice', $now, true);
                } catch (NotificationException $e) {
                    $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_MAIL_FAILED'), 'error');
                }
            }
        }
        $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_ERASED'), 'message');
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));

        return true;
    }

    private function transition(int $state): bool
    {
        $token = Session::getFormToken();

        if ($this->input->getMethod() !== 'POST' || $this->input->post->get($token, '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }

        $user = $this->app->getIdentity();

        if (!$user->authorise('core.manage', 'com_appointments')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->input->post->get('cid', [], 'array')), static fn ($id) => $id > 0)));

        foreach ($ids as $id) {
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select($db->quoteName('eventtype_id'))->from($db->quoteName('#__appointments_bookings'))->where($db->quoteName('id') . ' = ' . $id);
            $eventId = (int) $db->setQuery($query)->loadResult();

            if (!$eventId || !$user->authorise('core.edit.state', 'com_appointments.eventtype.' . $eventId)) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }
        }

        foreach ($ids as $id) {
            try {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $booking = (new BookingStore($db))->changeState($id, $state, $now);
                if (!empty($booking['_conference_cleanup_error'])) {
                    $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_CLEANUP_FAILED'), 'warning');
                }
                if (!empty($booking['_conference_error'])) {
                    $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_STORAGE_ERROR'), 'error');
                }
                if (!empty($booking['_changed']) && empty($booking['_conference_missing']) && empty($booking['_conference_error'])) {
                    (new NotificationService($db))->send($booking, $state === 1 ? 'approved' : 'cancellation', $now);
                }
            } catch (NotificationException $e) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_MAIL_FAILED'), 'error');
            } catch (\DomainException $e) {
                $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_ERROR_STATE'), 'error');
                $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));

                return false;
            }
        }

        $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_BOOKINGS_UPDATED'), 'message');
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=bookings', false));

        return true;
    }
}
