<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\FeedCalendar;
use Advans\Component\Appointments\Administrator\Helper\FeedToken;
use Advans\Component\Appointments\Administrator\Helper\IcsWriter;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

defined('_JEXEC') or die;

/**
 * The token feeds (deprecated since 1.4.0, removed in 2.0.0): a secret address
 * per event type and per host. They are replaced by the internet calendars,
 * which need a sign-in. Option `legacy_feeds` switches them; while it is off,
 * no feed is served, listed or rotated. The single-booking export is not a
 * token feed and stays.
 */
final class FeedService
{
    /**
     * Without keys, those of the running application are used. `$former` are the keys an unfinished change
     * of the server key replaced (ServerKey::former()); only download() needs them.
     */
    public function __construct(private DatabaseInterface $db, private ?KeyProvider $keys = null, private ?KeyProvider $former = null)
    {
    }

    /**
     * Converts every stored clear-text credential from before 1.5.0 into its keyed
     * digest. The token itself stays valid, so every existing subscription keeps
     * working. A stored digest is never touched again. A malformed clear-text value,
     * which never authenticated, becomes an unissued feed. Only the installer calls
     * this, once, for tables of up to 1.4: a clear-text value written into the
     * database later must stay unusable, so nothing else may convert it.
     *
     * @return  int  The number of converted credentials.
     */
    public function convertLegacy(): int
    {
        $db = $this->db;
        $key = $this->key();
        $converted = 0;

        foreach (['#__appointments_eventtypes' => ['id', 'event'], '#__appointments_hosts' => ['user_id', 'host']] as $table => [$column, $scope]) {
            $db->transactionStart();
            try {
                $query = $this->query()->select($db->quoteName([$column, 'feed_token']))->from($db->quoteName($table))
                    ->where($db->quoteName('feed_token') . ' NOT LIKE ' . $db->quote(FeedToken::PREFIX . '%'));
                foreach ($db->setQuery((string) $query . ' FOR UPDATE')->loadAssocList() as $row) {
                    $stored = (string) $row['feed_token'];
                    $digest = preg_match('/\A[a-f0-9]{64}\z/D', $stored) === 1 ? FeedToken::digest($key, $scope, (int) $row[$column], $stored) : FeedToken::unissued();
                    $query = $this->query()->update($db->quoteName($table))
                        ->set($db->quoteName('feed_token') . ' = ' . $db->quote($digest))
                        ->where($db->quoteName($column) . ' = ' . (int) $row[$column]);
                    $db->setQuery($query)->execute();
                    $converted++;
                }
                $db->transactionCommit();
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }
        }

        return $converted;
    }

    /**
     * Whether the token feeds are switched on. A missing value counts as off:
     * the installer writes the option on installation and update.
     */
    public static function legacyEnabled(Registry $params): bool
    {
        return (string) $params->get('legacy_feeds', '0') === '1';
    }

    /** @return array{body: string, etag: string, filename: string}|null */
    public function download(string $scope, int $id, string $token, \DateTimeImmutable $now): ?array
    {
        $validScope = in_array($scope, ['event', 'host'], true);
        $scope = $validScope ? $scope : 'event';
        $id = $validScope && $id > 0 ? $id : 0;
        $this->db->transactionStart();

        try {
            // The key in use now, not when this request began: a retired one must not open a feed any more. The
            // credential is read without a lock, so the order of the locks does not matter here.
            $this->refreshKeys();
            // The former key as well: a change can have started since this request began.
            $this->former = ServerKey::latestFormer($this->db, $this->former);
            $credential = $this->credential($scope, $id);
            $stored = (string) ($credential['feed_token'] ?? '');
            $authenticated = FeedToken::verify($this->key(), $scope, $id, $stored, $token);
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();

            throw $e;
        }

        $authenticated = $authenticated || $this->moveToActiveKey($scope, $id, $stored, $token);

        if (!$authenticated || !$validScope || $id === 0) {
            return null;
        }

        $events = $this->events($scope, $id);
        try {
            $horizons = [];
            $end = $now->modify('+1 second');
            foreach ($events as $event) {
                $horizon = FeedCalendar::horizon($event, $event['timezone'], $now);
                $horizons[(int) $event['id']] = $horizon->format('Y-m-d H:i:s');
                $end = max($end, $horizon);
            }
            $entries = $this->entries($events, $horizons, $now, $end);
            $body = (new IcsWriter())->feed($entries, (string) ($credential['title'] ?? ''), $now, $end);
            $etag = FeedCalendar::etag($body, $horizons);
        } catch (\InvalidArgumentException $e) {
            throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_DATA', 500, $e);
        }

        return ['body' => $body, 'etag' => $etag, 'filename' => 'appointments-' . $scope . '-' . $id . '.ics'];
    }

    /**
     * Caller must require component manage/options and event edit where applicable.
     * Stores only the digest of the new token and returns the token itself, which
     * the caller shows once and never stores.
     */
    public function rotate(string $scope, int $id, \DateTimeImmutable $now): string
    {
        if (!in_array($scope, ['event', 'host'], true) || $id < 1) {
            throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_NOT_FOUND');
        }

        if ($scope === 'host') {
            if ($this->events('host', $id) === []) {
                throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_NOT_FOUND');
            }
            (new HostStore($this->db))->ensure($id, $now);
        }

        $db = $this->db;
        $table = $scope === 'event' ? '#__appointments_eventtypes' : '#__appointments_hosts';
        $column = $scope === 'event' ? 'id' : 'user_id';
        $db->transactionStart();
        try {
            // Keeps a change of the server key out until the new address is stored. Lock order: hosts, state
            // of the server key, event types.
            if ($scope === 'event') {
                $this->refreshKeys();
            }
            $query = $this->query()->select($db->quoteName('feed_token'))
                ->from($db->quoteName($table))->where($db->quoteName($column) . ' = ' . $id);
            $stored = $db->setQuery((string) $query . ' FOR UPDATE')->loadResult();
            if ($stored === null) {
                throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_NOT_FOUND');
            }
            if ($scope === 'host') {
                $this->refreshKeys();
            }
            $key = $this->key();
            $token = FeedToken::rotate($key, $scope, $id, (string) $stored);
            $query = $this->query()->update($db->quoteName($table))
                ->set($db->quoteName('feed_token') . ' = ' . $db->quote(FeedToken::digest($key, $scope, $id, $token)))
                ->set($db->quoteName('modified_utc') . ' = ' . $db->quote($now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')))
                ->where($db->quoteName($column) . ' = ' . $id);
            $db->setQuery($query)->execute();
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }

        return $token;
    }

    /** The feeds of the given event types, without their digests; the caller has filtered the IDs by ACL. */
    public function eventFeeds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0));
        $db = $this->db;
        $query = $this->query()->select($db->quoteName(['id', 'title']))
            ->from($db->quoteName('#__appointments_eventtypes'))
            ->where($ids === [] ? '1 = 0' : $db->quoteName('id') . ' IN (' . implode(',', $ids) . ')')
            ->order($db->quoteName('title'));

        return $db->setQuery($query)->loadAssocList();
    }

    /** The host feeds, without their digests. Caller must require component manage/options first. */
    public function hostFeeds(\DateTimeImmutable $now, array $authorisedHosts): array
    {
        $db = $this->db;
        $authorisedHosts = array_values(array_filter(array_map('intval', $authorisedHosts), static fn ($id) => $id > 0));
        $query = $this->query()->select('DISTINCT ' . $db->quoteName('host_user_id'))
            ->from($db->quoteName('#__appointments_eventtypes'))
            ->where($authorisedHosts === [] ? '1 = 0' : $db->quoteName('host_user_id') . ' IN (' . implode(',', $authorisedHosts) . ')')
            ->order($db->quoteName('host_user_id'));
        $ids = $db->setQuery($query)->loadColumn();
        foreach ($ids as $id) {
            (new HostStore($db))->ensure((int) $id, $now);
        }
        $query = $this->query()->select($db->quoteName('h.user_id'))
            ->select($db->quoteName('u.name', 'title'))
            ->from($db->quoteName('#__appointments_hosts', 'h'))
            ->join('INNER', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('h.user_id'))
            ->where($ids === [] ? '1 = 0' : $db->quoteName('h.user_id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')')
            ->order($db->quoteName('u.name'));

        return $db->setQuery($query)->loadAssocList();
    }

    public function hostEventIds(int $id): array
    {
        $db = $this->db;
        $query = $this->query()->select($db->quoteName('id'))
            ->from($db->quoteName('#__appointments_eventtypes'))
            ->where($db->quoteName('host_user_id') . ' = ' . $id);

        return array_map('intval', $db->setQuery($query)->loadColumn());
    }

    public function bookingEventId(int $id): int
    {
        $db = $this->db;
        $query = $this->query()->select($db->quoteName('eventtype_id'))
            ->from($db->quoteName('#__appointments_bookings'))->where($db->quoteName('id') . ' = ' . $id);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * Caller authorises the booking's event before fetching its personal fields.
     *
     * @param   callable(string, string): string|null  $location  The LOCATION text from location type and stored
     *                                                           text, for a reader-specific wording (EventLocation);
     *                                                           null keeps the stored text.
     */
    public function export(int $id, ?callable $location = null): array
    {
        $db = $this->db;
        $query = $this->bookingQuery()->where($db->quoteName('b.id') . ' = ' . $id);
        [$data, $row] = ServerKey::reading($db, static fn (): array => [BookingData::fromApplication(), $db->setQuery($query)->loadAssoc()]);
        $row = $row ? $data->openLenient($row) : null;
        if (!$row) {
            throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_NOT_FOUND', 404);
        }
        $event = $this->events('event', (int) $row['eventtype_id'])[0] ?? null;
        if ($event === null) {
            throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_NOT_FOUND', 404);
        }
        $event['description'] = $this->plainDescription((string) $event['description']);
        if ($location !== null) {
            $event['location'] = $location((string) $event['location_type'], (string) $event['location_text']);
        }
        $writer = new IcsWriter();
        $stamp = \Advans\Component\Appointments\Administrator\Helper\UtcTimestamp::parse($row['modified_utc']);
        if ($stamp === null) {
            throw new \DomainException('COM_APPOINTMENTS_FEEDS_ERROR_DATA');
        }

        return ['body' => $writer->attachment($row, $event, $stamp), 'method' => $writer->method($row),
            'filename' => 'appointment-' . $id . '.ics'];
    }

    /**
     * While a change of the server key is not finished, an address that was issued under the former key is
     * still accepted and its digest stored under the active key: only the caller knows the token, so the
     * change itself cannot do that. Checked again under the locks: an address is not revived when the change was
     * finished, or the address rotated, since this request began.
     */
    private function moveToActiveKey(string $scope, int $id, string $stored, string $token): bool
    {
        if ($this->former === null || $id === 0
            || !FeedToken::verify($this->former->key(KeyProvider::PURPOSE_FEED_TOKEN), $scope, $id, $stored, $token)) {
            return false;
        }

        $db = $this->db;
        $table = $db->quoteName($scope === 'event' ? '#__appointments_eventtypes' : '#__appointments_hosts');
        $row = $db->quoteName($scope === 'event' ? 'id' : 'user_id') . ' = ' . $id;
        $db->transactionStart();

        try {
            $read = 'SELECT ' . $db->quoteName('feed_token') . ' FROM ' . $table . ' WHERE ' . $row . ' FOR UPDATE';

            // Lock order as in rotate(): hosts, state of the server key, event types.
            if ($scope === 'host') {
                $stored = (string) $db->setQuery($read)->loadResult();
            }

            $this->refreshKeys();
            $former = ServerKey::latestFormer($db, $this->former);

            if ($scope === 'event') {
                $stored = (string) $db->setQuery($read)->loadResult();
            }

            // Another fetch may have moved it in the meantime.
            $valid = FeedToken::verify($this->key(), $scope, $id, $stored, $token);

            if (!$valid && $former !== null && FeedToken::verify($former->key(KeyProvider::PURPOSE_FEED_TOKEN), $scope, $id, $stored, $token)) {
                $query = $this->query()->update($table)
                    ->set($db->quoteName('feed_token') . ' = ' . $db->quote(FeedToken::digest($this->key(), $scope, $id, $token)))
                    ->where($row);
                $db->setQuery($query)->execute();
                $valid = true;
            }

            $db->transactionCommit();

            return $valid;
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }
    }

    private function credential(string $scope, int $id): ?array
    {
        $db = $this->db;
        if ($scope === 'event') {
            $query = $this->query()->select($db->quoteName(['feed_token', 'title']))
                ->from($db->quoteName('#__appointments_eventtypes'))->where($db->quoteName('id') . ' = ' . $id);
        } else {
            $query = $this->query()->select($db->quoteName('h.feed_token'))->select($db->quoteName('u.name', 'title'))
                ->from($db->quoteName('#__appointments_hosts', 'h'))
                ->join('INNER', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('h.user_id'))
                ->where($db->quoteName('h.user_id') . ' = ' . $id);
        }

        return $db->setQuery($query)->loadAssoc() ?: null;
    }

    private function events(string $scope, int $id): array
    {
        $db = $this->db;
        $query = $this->query()->select($db->quoteName(['e.id', 'e.title', 'e.description', 'e.duration_minutes',
            'e.slot_step_minutes', 'e.buffer_before_minutes', 'e.buffer_after_minutes', 'e.min_notice_minutes',
            'e.horizon_days', 'e.horizon_start_utc', 'e.horizon_end_utc', 'e.max_per_day', 'e.max_per_week',
            'e.location_type', 'e.location_text', 's.timezone']))
            ->select($db->quoteName('u.email', 'host_email'))->select($db->quoteName('u.name', 'host_name'))
            ->from($db->quoteName('#__appointments_eventtypes', 'e'))
            ->join('INNER', $db->quoteName('#__appointments_schedules', 's'), $db->quoteName('s.id') . ' = ' . $db->quoteName('e.schedule_id'))
            ->join('INNER', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('e.host_user_id'))
            ->where($db->quoteName($scope === 'event' ? 'e.id' : 'e.host_user_id') . ' = ' . $id)
            ->order($db->quoteName('e.id'));

        return $db->setQuery($query)->loadAssocList();
    }

    private function entries(array $events, array $horizons, \DateTimeImmutable $now, \DateTimeImmutable $end): array
    {
        $db = $this->db;
        $map = array_column($events, null, 'id');
        $query = $this->bookingQuery()
            ->where($map === [] ? '1 = 0' : $db->quoteName('b.eventtype_id') . ' IN (' . implode(',', array_map('intval', array_keys($map))) . ')')
            ->where($db->quoteName('b.end_utc') . ' > ' . $db->quote($now->modify('-90 days')->format('Y-m-d H:i:s')))
            ->where($db->quoteName('b.start_utc') . ' < ' . $db->quote($end->format('Y-m-d H:i:s')))
            ->where('(' . $db->quoteName('b.state') . ' IN (0,1) OR (' . $db->quoteName('b.state') . ' = 2 AND '
                . $db->quoteName('b.modified_utc') . ' >= ' . $db->quote($now->modify('-30 days')->format('Y-m-d H:i:s')) . '))');
        [$data, $rows] = ServerKey::reading($db, static fn (): array => [BookingData::fromApplication(), $db->setQuery($query)->loadAssocList()]);
        $entries = [];
        foreach ($rows as $row) {
            // Personal fields are encrypted at rest; one that cannot be decrypted is left out of the entry.
            $row = $data->openLenient($row);
            if ($row['start_utc'] >= $horizons[$row['eventtype_id']]) {
                continue;
            }
            $event = $map[$row['eventtype_id']];
            $event['description'] = $this->plainDescription((string) $event['description']);
            $entries[] = ['booking' => $row, 'event' => $event];
        }

        return $entries;
    }

    private function bookingQuery()
    {
        $db = $this->db;

        // The calendar entry needs no origin of the booking (BookingData::lightSelect()).
        return $this->query()->select($db->quoteName(['b.id', 'b.eventtype_id', 'b.sequence', 'b.state',
            'b.start_utc', 'b.end_utc', 'b.modified_utc']))->select(BookingData::lightSelect($db, 'b'))
            ->from($db->quoteName('#__appointments_bookings', 'b'));
    }

    private function refreshKeys(): void
    {
        $this->keys = ServerKey::latest($this->db, $this->keys ?? KeyProvider::fromApplication(), KeyProvider::PURPOSE_FEED_TOKEN);
    }

    private function key(): string
    {
        $this->keys ??= KeyProvider::fromApplication();

        return $this->keys->key(KeyProvider::PURPOSE_FEED_TOKEN);
    }

    private function plainDescription(string $description): string
    {
        $description = preg_replace('/<\s*(?:br\s*\/?|\/p|\/div|\/li)\s*>/i', "\n", $description);

        return trim(html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function query()
    {
        return method_exists($this->db, 'createQuery') ? $this->db->createQuery() : $this->db->getQuery(true);
    }
}
