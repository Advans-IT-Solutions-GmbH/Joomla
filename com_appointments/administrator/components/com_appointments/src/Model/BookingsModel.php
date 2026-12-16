<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Model;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Advans\Component\Appointments\Administrator\Helper\UtcTimestamp;
use Advans\Component\Appointments\Administrator\Helper\EventScope;
use Advans\Component\Appointments\Administrator\Helper\Attribution;
use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Service\BookingRecords;
use Advans\Component\Appointments\Administrator\Service\ServerKey;

defined('_JEXEC') or die;

class BookingsModel extends ListModel
{
    use ListFiltersTrait;

    /** @var array<string, int[]|null> Ids found in memory for a search or a name order, per state. */
    private array $matched = [];

    /** While the CSV export builds its query. */
    private bool $exporting = false;

    public function __construct($config = [], $factory = null)
    {
        $config['filter_fields'] ??= ['b.id', 'b.start_utc', 'b.state', 'e.title', 'b.invitee_last_name', 'b.invitee_first_name'];
        parent::__construct($config, $factory);
    }

    public function authorisedEvents(): array
    {
        return EventScope::events($this->getDatabase(), Factory::getApplication()->getIdentity());
    }

    protected function getListQuery()
    {
        $db = $this->getDatabase();
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName(['b.id', 'b.uid', 'b.created_utc', 'b.eventtype_id', 'b.host_user_id', 'b.start_utc', 'b.end_utc', 'b.state',
            'b.invitee_name', 'b.invitee_first_name', 'b.invitee_last_name', 'b.invitee_email', 'b.invitee_phone', 'b.guest_emails', 'b.custom_fields', 'b.cancel_reason', 'b.conference_url',
            'b.attribution', 'b.consent_utc', 'b.consent_version',
            'b.sequence', 'b.conference_state', 'b.conference_error', 'b.anonymised_utc']))
            ->select($db->quoteName('e.title', 'eventtype_title'))
            ->from($db->quoteName('#__appointments_bookings', 'b'))
            ->join('INNER', $db->quoteName('#__appointments_eventtypes', 'e') . ' ON ' . $db->quoteName('e.id') . ' = ' . $db->quoteName('b.eventtype_id'));
        $ids = array_map(static fn ($row) => (int) $row['id'], $this->authorisedEvents());

        if ($ids === [] || !Factory::getApplication()->getIdentity()->authorise('core.manage', 'com_appointments')) {
            $query->where('1 = 0');
        } else {
            $query->where($db->quoteName('b.eventtype_id') . ' IN (' . implode(',', $ids) . ')');
        }
        $event = (string) $this->getState('filter.eventtype_id', '');
        if ($event !== '') {
            $query->where($db->quoteName('b.eventtype_id') . ' = ' . (int) $event);
        }
        $state = (string) $this->getState('filter.state', '');
        if ($state !== '') {
            $query->where($db->quoteName('b.state') . ' = ' . (int) $state);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $comparison) {
            $day = (string) $this->getState('filter.' . $key, '');
            if ($day !== '') {
                $query->where($db->quoteName('b.start_utc') . ' ' . $comparison . ' '
                    . $db->quote($day . ($key === 'from' ? ' 00:00:00' : ' 23:59:59')));
            }
        }
        $order = (string) $this->getState('list.ordering', 'b.start_utc');
        $order = in_array($order, $this->filter_fields, true) ? $order : 'b.start_utc';
        $direction = strtoupper((string) $this->getState('list.direction')) === 'ASC' ? 'ASC' : 'DESC';
        // The CSV export pages by id: the name order of the page, which covers the newest bookings only, is left out.
        $byName = !$this->exporting && in_array($order, ['b.invitee_last_name', 'b.invitee_first_name'], true);
        // The id breaks ties (same event type, status or start), so the pages never repeat or skip a booking.
        $query->order($db->quoteName($byName ? 'b.start_utc' : $order) . ' ' . $direction)
            ->order($db->quoteName('b.id') . ' ' . $direction);
        $search = (string) $this->getState('filter.search', '');

        if ($search === '' && !$byName) {
            return $query;
        }

        // Names and addresses are encrypted at rest (team-calendars.md, 5.10): the search (the full
        // name finds "first last", first and last name each one of them, the address a part of it)
        // and the sorting by name (last name, then first name) are done in memory on the candidates
        // of the other filters, and the page is then cut from that list of ids.
        $key = $this->getStoreId('encrypted') . ':' . $order . ':' . $direction . ':' . (int) $byName;

        if (!isset($this->matched[$key])) {
            $records = new BookingRecords($db, KeyProvider::fromApplication());
            $found = $search === '' ? null : $records->search($query, $search);
            $ids = $found['ids'] ?? null;
            $candidates = clone $query;

            if ($ids !== null) {
                $candidates->where($ids === [] ? '1 = 0' : $db->quoteName('b.id') . ' IN (' . implode(',', $ids) . ')');
            }

            $this->matched[$key] = $byName ? $records->orderedByName($candidates, $direction === 'DESC') : $ids;

            // Never silently incomplete: the search and the name order cover the newest bookings only.
            if (!empty($found['cut']) || ($byName && count($this->matched[$key]) >= BookingRecords::SEARCH_LIMIT)) {
                Factory::getApplication()->enqueueMessage(Text::sprintf('COM_APPOINTMENTS_TEAM_E_BOOKINGS_SEARCH_CUT', BookingRecords::SEARCH_LIMIT), 'warning');
            }
        }

        $ids = $this->matched[$key];
        $query->where($ids === [] ? '1 = 0' : $db->quoteName('b.id') . ' IN (' . implode(',', $ids) . ')');

        if ($byName && $ids !== []) {
            $query->clear('order')->order('FIELD(' . $db->quoteName('b.id') . ', ' . implode(',', $ids) . ')');
        }

        return $query;
    }

    /**
     * Items with their personal fields opened (a field that cannot be decrypted is blank).
     */
    public function getItems()
    {
        // Built first: its search reads in batches of its own.
        $this->_getListQuery();
        [$data, $items] = ServerKey::reading($this->getDatabase(), fn (): array => [BookingData::fromApplication(), parent::getItems()]);

        if (!is_array($items)) {
            return $items;
        }

        foreach ($items as $item) {
            foreach ($data->openLenient((array) $item) as $field => $value) {
                $item->$field = $value;
            }
        }

        return $items;
    }

    protected function filterNames(): array
    {
        return ['search', 'eventtype_id', 'state', 'from', 'to'];
    }

    protected function populateState($ordering = 'b.start_utc', $direction = 'DESC')
    {
        // Searchtools send filter[...]; links of earlier releases the flat filter_<name>.
        $this->adoptFlatFilters();
        parent::populateState($ordering, $direction);
        foreach ($this->filterNames() as $key) {
            $value = $this->rawFilter($key);
            if ($value === null
                || ($key === 'eventtype_id' && $value !== '' && (!ctype_digit($value) || (int) $value < 1 || strlen($value) > 10))
                || ($key === 'state' && !in_array($value, ['', '0', '1', '2'], true))
                || (in_array($key, ['from', 'to'], true) && $value !== '' && !UtcTimestamp::isDate($value))
                || ($key === 'search' && (preg_match('//u', $value) !== 1 || mb_strlen($value) > 200))) {
                $this->rejectFilters('COM_APPOINTMENTS_BOOKINGS_FILTER_INVALID');
            }
            $this->setState('filter.' . $key, $value);
        }
        $from = $this->state->get('filter.from', '');
        $to = $this->state->get('filter.to', '');
        if ($from !== '' && $to !== '' && $from > $to) {
            $this->rejectFilters('COM_APPOINTMENTS_BOOKINGS_FILTER_INVALID');
        }
    }

    protected function getStoreId($id = '')
    {
        foreach ($this->filterNames() as $key) {
            $id .= ':' . $this->getState('filter.' . $key);
        }

        return parent::getStoreId($id);
    }

    /**
     * The campaign statistics (CampaignStats: the rows of bookings and the counts of erased ones)
     * counted per day of booking, event type and campaign,
     * with the number per state, filtered by event type and by the day of booking (filters «from»
     * and «to»), oldest first. The event types this user may see; the statistics of a deleted
     * event type (named by its title at booking time) only for a component administrator.
     *
     * @return  \Generator<array<string, mixed>>
     */
    public function campaignRows(): \Generator
    {
        $db = $this->getDatabase();
        $user = Factory::getApplication()->getIdentity();
        $ids = array_map(static fn ($row) => (int) $row['id'], $this->authorisedEvents());
        $orphans = $user->authorise('core.admin', 'com_appointments');

        if (($ids === [] && !$orphans) || !$user->authorise('core.manage', 'com_appointments')) {
            return;
        }

        $scope = [];

        if ($ids !== []) {
            $scope[] = $db->quoteName('s.eventtype_id') . ' IN (' . implode(',', $ids) . ')';
        }

        if ($orphans) {
            $scope[] = $db->quoteName('e.id') . ' IS NULL';
        }

        // The rows of bookings not erased (one each) and the counts of erased ones, added up per group
        // by the database and read in ordered batches, so the export holds one batch at a time.
        $stats = \Advans\Component\Appointments\Administrator\Service\CampaignStats::class;
        $state = static fn (int $value, string $number): string => 'CASE WHEN ' . $db->quoteName('s.state') . ' = ' . $value
            . ' THEN ' . $number . ' ELSE 0 END';
        $parts = [];

        foreach ([$stats::TABLE => '1', $stats::TOTALS => $db->quoteName('s.bookings')] as $table => $number) {
            $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
            $query->select($db->quoteName(array_map(static fn (string $column): string => 's.' . $column, $stats::KEY)))
                ->select('COALESCE(' . $db->quoteName('e.title') . ', ' . $db->quoteName('s.eventtype_title') . ') AS ' . $db->quoteName('eventtype_title'))
                ->select($number . ' AS ' . $db->quoteName('bookings'))
                ->select($state(0, $number) . ' AS ' . $db->quoteName('pending'))
                ->select($state(1, $number) . ' AS ' . $db->quoteName('confirmed'))
                ->select($state(2, $number) . ' AS ' . $db->quoteName('cancelled'))
                ->from($db->quoteName($table, 's'))
                ->join('LEFT', $db->quoteName('#__appointments_eventtypes', 'e') . ' ON ' . $db->quoteName('e.id') . ' = ' . $db->quoteName('s.eventtype_id'))
                ->where('(' . implode(' OR ', $scope) . ')');
            $event = (string) $this->getState('filter.eventtype_id', '');

            if ($event !== '') {
                $query->where($db->quoteName('s.eventtype_id') . ' = ' . (int) $event);
            }

            foreach (['from' => '>=', 'to' => '<='] as $filter => $comparison) {
                $day = (string) $this->getState('filter.' . $filter, '');

                if ($day !== '') {
                    $query->where($db->quoteName('s.day') . ' ' . $comparison . ' ' . $db->quote($day));
                }
            }

            $parts[] = (string) $query;
        }

        $key = $db->quoteName(array_map(static fn (string $column): string => 'u.' . $column, $stats::KEY));
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($key)
            ->select('MAX(' . $db->quoteName('u.eventtype_title') . ') AS ' . $db->quoteName('eventtype_title'));

        foreach (['bookings', 'pending', 'confirmed', 'cancelled'] as $column) {
            $query->select('SUM(' . $db->quoteName('u.' . $column) . ') AS ' . $db->quoteName($column));
        }

        $query->from('(' . implode(' UNION ALL ', $parts) . ') AS ' . $db->quoteName('u'))
            ->group($key)
            ->order($key);
        $offset = 0;

        do {
            $rows = $db->setQuery($query->setLimit(500, $offset))->loadAssocList();
            $offset += 500;

            foreach ($rows as $row) {
                yield $row;
            }
        } while (count($rows) === 500);
    }

    public function exportRows(): \Generator
    {
        $db = $this->getDatabase();
        $last = 0;
        do {
            $this->exporting = true;

            try {
                $query = $this->getListQuery();
            } finally {
                $this->exporting = false;
            }

            $query = $query->clear('order')->order($db->quoteName('b.id') . ' ASC')
                ->where($db->quoteName('b.id') . ' > ' . $last)->setLimit(200);
            [$data, $rows] = ServerKey::reading($db, static fn (): array => [BookingData::fromApplication(), $db->setQuery($query)->loadAssocList()]);
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                // Opened right before the output; a field that cannot be decrypted is exported empty.
                $failed = [];
                $row = $data->openLenient($row, $failed);
                // A booking of 1.3 still in clear text after the migration window (team-calendars.md, 5.10).
                $row['unverified'] = empty($row[BookingData::UNVERIFIED]) ? '' : '1';
                // The origin of the booking, every field in a column of its own (Attribution::columns()).
                $row += Attribution::flatten(Attribution::decode($row['attribution'] ?? null));

                if ($failed !== []) {
                    Log::add('Appointment export: booking ' . $last . ' has fields that could not be decrypted (' . implode(', ', $failed) . ').', Log::WARNING, 'com_appointments');
                }

                yield $row;
            }
        } while (count($rows) === 200);
    }
}
