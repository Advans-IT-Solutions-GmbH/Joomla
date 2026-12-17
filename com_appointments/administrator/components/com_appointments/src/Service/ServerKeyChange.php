<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\CloseKeyCipher;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\OptionSecretCipher;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyFile;
use Advans\Component\Appointments\Administrator\Helper\Team\CipherSuite;
use Advans\Component\Appointments\Administrator\Service\Close\CredentialStore;
use Advans\Component\Appointments\Administrator\Service\Close\Queue;
use Advans\Component\Appointments\Administrator\Service\Team\AuditService;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/**
 * Moves the stored data to a new server key (data-model.md, "Server key"). Only an administrator
 * starts it, never an installation or update.
 *
 * start(): the new key is written to the key file first. One transaction then opens every sealed value
 * with the old key, seals it with the new one, reads everything back, compares all bookings with
 * their state before, and stores the identifier of the new key. The commit therefore switches data
 * and key together: whatever fails before it leaves the installation as it was.
 *
 * Until finish() the old key stays known for what cannot be moved in that transaction: a request
 * that was running with the old key, and the addresses of token feeds, of which only a digest is
 * stored (FeedService moves each one when it is fetched).
 *
 * Bookings may arrive at any time. A change locks all hosts, then writes the state row, before it reads
 * anything. Every writer holds a shared lock on that row until it commits (ServerKey::refresh()): what is
 * being saved is finished and moved with the rest, what comes later waits and is sealed with the new key.
 * No number of bookings is assumed anywhere. A running transfer to Close or save of the options makes the
 * change refuse to start.
 *
 * Nothing here sends mail, changes a state, a sequence or `modified_utc`, or touches a transfer to
 * Close. Links signed with the old key stop working, the next mail carries new ones.
 *
 * @since  1.12.0
 */
final class ServerKeyChange
{
    /** Tables whose rows are bound to the keys of the internet calendars. */
    private const TEAM_TABLES = ['keyring', 'user_keys', 'calendars', 'calendar_keys', 'calendar_grants', 'calendar_key_wraps',
        'calendar_objects', 'calendar_busy', 'devices', 'invitations', 'teamlog', 'eventtype_calendars'];

    private const JWT_OPTION = 'conference_jitsi_jwt_secret';

    /** Rows read at once from the tables that grow with the bookings. */
    private const PAGE = 200;

    public function __construct(private readonly DatabaseInterface $db, private readonly ServerKey $key)
    {
    }

    /**
     * What stands in the way of a change, as language keys; empty when it can start.
     *
     * @return list<string>
     */
    public function obstacles(): array
    {
        $found = [];

        if (!CipherSuite::available()) {
            $found[] = 'COM_APPOINTMENTS_SERVER_KEY_OBSTACLE_SODIUM';
        }

        $state = $this->key->state();

        if ($state !== null && $state['former'] !== '') {
            $found[] = 'COM_APPOINTMENTS_SERVER_KEY_OBSTACLE_UNFINISHED';
        }

        if (BookingRecords::pending($this->db) > 0) {
            $found[] = 'COM_APPOINTMENTS_SERVER_KEY_OBSTACLE_CLEAR_BOOKINGS';
        }

        $jwt = (string) ($this->params()[self::JWT_OPTION] ?? '');

        if ($jwt !== '' && !OptionSecretCipher::sealed($jwt)) {
            $found[] = 'COM_APPOINTMENTS_SERVER_KEY_OBSTACLE_OPTION';
        }

        return $found;
    }

    /**
     * Creates a new key and moves the data to it.
     *
     * @return array{bookings: int, close: int, feeds: int, team: bool}  `team`: the internet calendars keep the former key.
     */
    public function start(): array
    {
        return $this->exclusive(function (): array {
            if ($this->obstacles() !== []) {
                throw new ServerKeyException(ServerKeyException::NOT_READY);
            }

            $before = $this->key->state();
            $file = $this->key->file($before) ?? ServerKeyFile::create($this->key->path());
            $from = $this->key->current();
            // Keys of an earlier attempt that never became active are not kept.
            $file->keep(...array_filter([$before['active'] ?? '', $before['team'] ?? '']));
            // The site secret goes into the file as well: it can be changed before this change is finished.
            $former = $before['active'] ?? $this->key->keepSiteSecret($file);
            $active = $file->add();
            $team = $before['team'] ?? '';
            // Written before the transaction: data is never sealed with a key that is not on disk yet.
            $file->save();

            $result = $this->transaction(function () use ($before, $active, $former, $from, $file, &$team): array {
                $this->lockHosts();

                if ($this->key->state(ServerKey::EXCLUSIVE) !== $before) {
                    throw new ServerKeyException(ServerKeyException::BUSY);
                }

                // Before anything is read: waits for every writer that holds the state and keeps new ones waiting.
                $state = ['active' => $active, 'former' => $former, 'team' => $team];
                $this->key->store($state);

                if ($team === '' && $this->teamUsed()) {
                    $state['team'] = $team = $former;
                    $this->key->store($state);
                }

                $to = $this->key->providerOf($state + ['changed_utc' => ''], $file);
                $bookings = $this->bookings($from, $to);
                $close = $this->credentials($from, $to) + $this->deliveries($from, $to);
                $this->privacyStaff($from, $to);
                $this->privacyCleanup($from, $to);
                $this->options($from, $to);

                if ($team === '') {
                    $this->emptyTeamLog($from, $to);
                }

                // Short-lived counters under the old key count for nobody any more.
                $this->db->setQuery('DELETE FROM ' . $this->db->quoteName('#__appointments_ratelimit'))->execute();

                return ['bookings' => $bookings, 'close' => $close];
            });

            $this->confirm(['active' => $active, 'former' => $former, 'team' => $team]);
            ServerKey::reset();
            $this->forgetCachedOptions();
            $file->keep(...array_filter([$active, $former, $team]));
            // From here on a missing row means a lost state, not an installation without a key.
            $file->adopt();

            try {
                $file->save();
            } catch (ServerKeyException) {
                // The change is complete, and the file on disk holds every key it needs. The mark is set by the next
                // request (ServerKey::adopt()), keys that are no longer needed go with finish().
            }

            // A request that was sealing with the old key while the change committed.
            $this->catchUp();

            return $result + ['feeds' => $this->openFeeds(), 'team' => $team !== ''];
        });
    }

    /**
     * Ends the transition: what is still sealed with the former key is moved, then that key is removed.
     * Feed addresses nobody fetched since the change stop working.
     */
    public function finish(): void
    {
        $this->exclusive(function (): void {
            $state = $this->key->state();

            if ($state === null || $state['former'] === '') {
                return;
            }

            $file = $this->key->file($state);
            $this->catchUp();
            $this->transaction(function () use ($state): void {
                $this->lockHosts();

                if ($this->key->state(ServerKey::EXCLUSIVE) !== $state) {
                    throw new ServerKeyException(ServerKeyException::BUSY);
                }

                // Everything must open with the active key before the former one goes.
                $this->verifyAll($this->key->current());
                $this->key->store(['active' => $state['active'], 'former' => '', 'team' => $state['team']]);
            });
            $this->confirm(['active' => $state['active'], 'former' => '', 'team' => $state['team']]);
            ServerKey::reset();
            $this->forgetCachedOptions();
            // If the file cannot be written, the administrator is told, and the next request that can removes the
            // former key (ServerKey::adopt()). Nothing uses it any more, and the system checks name it until then.
            $file->keep(...array_filter([$state['active'], $state['team']]));
            $file->adopt();
            $file->save();
        });
    }

    /**
     * Moves values that were still sealed with the former key after the change committed. Values under the
     * active key are left alone, a value that opens with neither is reported by finish().
     */
    public function catchUp(): int
    {
        $former = $this->key->former();

        if ($former === null) {
            return 0;
        }

        $current = $this->key->current();

        return $this->transaction(function () use ($former, $current): int {
            $this->lockHosts();
            $this->key->state(ServerKey::EXCLUSIVE);
            $this->options($former, $current, true);

            return $this->bookings($former, $current, true) + $this->credentials($former, $current, true)
                + $this->deliveries($former, $current, true) + $this->privacyStaff($former, $current, true)
                + $this->privacyCleanup($former, $current, true);
        });
    }

    /**
     * One booking that is still sealed with the former key, sealed with the active one; any other row comes back
     * unchanged. Inside the transaction of a caller that holds the host lock (the reminders).
     *
     * @param  array<string, mixed>  $row  The stored row, read FOR UPDATE.
     *
     * @return array<string, mixed>
     */
    public function catchUpBooking(array $row): array
    {
        if (($former = $this->key->former(ServerKey::SHARED)) === null) {
            return $row;
        }

        $new = new BookingData($this->key->current());
        $failed = [];
        $new->openLenient($row, $failed);

        if ($failed === []) {
            return $row;
        }

        $failed = [];
        $opened = (new BookingData($former))->openLenient($row, $failed);

        return $failed === [] ? array_replace($row, $this->storeSealed($row, $new->seal($opened))) : $row;
    }

    /**
     * Writes the sealed fields of one booking, and nothing else.
     *
     * @return array<string, string>  The columns written.
     */
    private function storeSealed(array $row, array $sealed): array
    {
        $db = $this->db;
        $fields = [];

        foreach (BookingData::COLUMNS as $column) {
            if ($row[$column] !== null) {
                $fields[$column] = (string) $sealed[$column];
            }
        }

        if ($fields !== []) {
            $db->setQuery('UPDATE ' . $db->quoteName('#__appointments_bookings') . ' SET ' . implode(', ', array_map(
                static fn (string $column, string $value): string => $db->quoteName($column) . ' = ' . $db->quote($value), array_keys($fields), $fields))
                . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $row['id'])->execute();
        }

        return $fields;
    }

    /** Feeds that exist while the former key is still accepted for their addresses. */
    public function openFeeds(): int
    {
        $db = $this->db;
        $state = $this->key->state();

        if ($state === null || $state['former'] === '') {
            return 0;
        }

        $count = 0;

        foreach (['eventtypes', 'hosts'] as $table) {
            $count += (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__appointments_' . $table) . ' WHERE '
                . $db->quoteName('feed_token') . ' LIKE ' . $db->quote('h1:%'))->loadResult();
        }

        return $count;
    }

    /** The lock order of every booking change: hosts first, then bookings (BookingStore::lockHost()). */
    private function lockHosts(): void
    {
        $this->db->setQuery('SELECT ' . $this->db->quoteName('user_id') . ' FROM ' . $this->db->quoteName('#__appointments_hosts')
            . ' ORDER BY ' . $this->db->quoteName('user_id') . ' FOR UPDATE')->loadColumn();
    }

    /** Whether the internet calendars hold anything that is bound to their keys. */
    private function teamUsed(): bool
    {
        foreach (self::TEAM_TABLES as $table) {
            if ($this->db->setQuery('SELECT 1 FROM ' . $this->db->quoteName('#__appointments_' . $table) . ' LIMIT 1')->loadResult() !== null) {
                return true;
            }
        }

        // The replay protection of the calendars is signed with their key and outlives their rows.
        return is_file(JPATH_ADMINISTRATOR . '/components/com_appointments-data/epochs.php');
    }

    /**
     * Every booking, sealed again and compared. The rows stay locked until the transaction ends.
     *
     * @param bool $partly  Only rows that no longer open with `$to` (catchUp()).
     */
    private function bookings(KeyProvider $from, KeyProvider $to, bool $partly = false): int
    {
        $old = new BookingData($from);
        $new = new BookingData($to);
        $expected = [];
        $moved = 0;

        foreach ($this->rows('#__appointments_bookings', 'id') as $row) {
            $id = (int) $row['id'];
            $failed = [];

            if ($partly) {
                $new->openLenient($row, $failed);

                if ($failed === []) {
                    continue;
                }
            }

            $opened = $old->openLenient($row, $failed);

            if ($failed !== []) {
                if ($partly) {
                    continue;
                }

                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'bookings ' . $id);
            }

            // Compared as a digest, so no clear copy of all bookings is held.
            $expected[$id] = self::fingerprint($opened);
            $moved += $this->storeSealed($row, $new->seal($opened)) === [] ? 0 : 1;
        }

        $found = 0;

        foreach ($this->rows('#__appointments_bookings', 'id') as $row) {
            $id = (int) $row['id'];

            if ($partly && !isset($expected[$id])) {
                continue;
            }

            $failed = [];
            $opened = $new->openLenient($row, $failed);

            if ($failed !== [] || !isset($expected[$id]) || !hash_equals($expected[$id], self::fingerprint($opened))) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'bookings ' . $id);
            }

            $found++;
        }

        if ($found !== \count($expected)) {
            throw new ServerKeyException(ServerKeyException::DEVIATION, 'bookings');
        }

        return $moved;
    }

    /**
     * Every row of a table, locked until the transaction ends, read in pages: a long history does not have to fit
     * into memory.
     *
     * @param  string  $key  The numeric primary key.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function rows(string $table, string $key): \Generator
    {
        $db = $this->db;
        $last = 0;

        do {
            $page = $db->setQuery('SELECT * FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName($key) . ' > ' . $last
                . ' ORDER BY ' . $db->quoteName($key) . ' LIMIT ' . self::PAGE . ' FOR UPDATE')->loadAssocList();

            foreach ($page as $row) {
                $last = (int) $row[$key];

                yield $row;
            }
        } while (\count($page) === self::PAGE);
    }

    /** Every column of an opened booking, so also times, state, sequence, reminders and `modified_utc`. */
    private static function fingerprint(array $opened): string
    {
        unset($opened[BookingData::OPENED]);
        ksort($opened);

        return hash('sha256', serialize(array_map(static fn ($value): ?string => $value === null ? null : (string) $value, $opened)), true);
    }

    private function credentials(KeyProvider $from, KeyProvider $to, bool $partly = false): int
    {
        $db = $this->db;
        $table = $db->quoteName(CredentialStore::TABLE);
        $old = new CloseKeyCipher($from);
        $new = new CloseKeyCipher($to);
        $moved = 0;

        foreach ($db->setQuery('SELECT eventtype_id, secret FROM ' . $table . ' FOR UPDATE')->loadAssocList() as $row) {
            $id = (int) $row['eventtype_id'];

            if ($partly && $new->open($id, (string) $row['secret']) !== null) {
                continue;
            }

            $plain = $old->open($id, (string) $row['secret']);

            if ($plain === null) {
                if ($partly) {
                    continue;
                }

                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'close_credentials ' . $id);
            }

            $db->setQuery('UPDATE ' . $table . ' SET secret = ' . $db->quote($new->seal($id, $plain)) . ' WHERE eventtype_id = ' . $id)->execute();
            $stored = $new->open($id, (string) $db->setQuery('SELECT secret FROM ' . $table . ' WHERE eventtype_id = ' . $id)->loadResult());

            if ($stored === null || !hash_equals($plain, $stored)) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'close_credentials ' . $id);
            }

            $moved++;
        }

        return $moved;
    }

    private function deliveries(KeyProvider $from, KeyProvider $to, bool $partly = false): int
    {
        $db = $this->db;
        $table = $db->quoteName(Queue::TABLE);
        $moved = 0;

        foreach ($this->rows(Queue::TABLE, 'booking_id') as $row) {
            $id = (int) $row['booking_id'];

            if ($partly && Queue::rekey($row, $to, $to) !== null) {
                continue;
            }

            $update = Queue::rekey($row, $from, $to);

            if ($update === null) {
                if ($partly) {
                    continue;
                }

                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'close_delivery ' . $id);
            }

            $set = [];

            foreach ($update as $column => $value) {
                $set[] = $db->quoteName($column) . ' = ' . $db->quote($value);
            }

            $db->setQuery('UPDATE ' . $table . ' SET ' . implode(', ', $set) . ' WHERE booking_id = ' . $id)->execute();
            $stored = $db->setQuery('SELECT * FROM ' . $table . ' WHERE booking_id = ' . $id)->loadAssoc();

            if (!\is_array($stored) || Queue::rekey($stored, $to, $to) === null
                || array_diff_key($stored, $update) != array_diff_key($row, $update)) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'close_delivery ' . $id);
            }

            $moved++;
        }

        return $moved;
    }

    private function privacyStaff(KeyProvider $from, KeyProvider $to, bool $partly = false): int
    {
        $db = $this->db;
        $moved = 0;
        $table = $db->quoteName('#__appointments_privacy_staff');
        $rows = $db->setQuery('SELECT s.request_id, s.payload, r.email FROM ' . $table . ' AS s LEFT JOIN ' . $db->quoteName('#__privacy_requests')
            . ' AS r ON r.id = s.request_id FOR UPDATE')->loadAssocList();

        foreach ($rows as $row) {
            $id = (int) $row['request_id'];

            if ($partly && PrivacyStaffCleanup::rekey($id, (string) $row['payload'], null, $to, $to) !== null) {
                continue;
            }

            $payload = PrivacyStaffCleanup::rekey($id, (string) $row['payload'], $row['email'] === null ? null : (string) $row['email'], $from, $to);

            if ($payload === null) {
                if ($partly) {
                    continue;
                }

                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'privacy_staff ' . $id);
            }

            $db->setQuery('UPDATE ' . $table . ' SET payload = ' . $db->quote($payload) . ' WHERE request_id = ' . $id)->execute();
            $stored = (string) $db->setQuery('SELECT payload FROM ' . $table . ' WHERE request_id = ' . $id)->loadResult();

            if (PrivacyStaffCleanup::rekey($id, $stored, null, $to, $to) === null) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'privacy_staff ' . $id);
            }

            $moved++;
        }

        return $moved;
    }

    private function privacyCleanup(KeyProvider $from, KeyProvider $to, bool $partly = false): int
    {
        $db = $this->db;
        $moved = 0;
        $table = $db->quoteName('#__appointments_privacy_cleanup');

        foreach ($db->setQuery('SELECT request_id, booking_id, cleanup_key, guest, payload FROM ' . $table . ' FOR UPDATE')->loadAssocList() as $row) {
            $place = (int) $row['request_id'] . '/' . (int) $row['booking_id'];

            if ($partly && PrivacyCleanup::rekey($row, $to, $to) !== null) {
                continue;
            }

            $update = PrivacyCleanup::rekey($row, $from, $to);

            if ($update === null) {
                if ($partly) {
                    continue;
                }

                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'privacy_cleanup ' . $place);
            }

            $at = ' WHERE request_id = ' . (int) $row['request_id'] . ' AND booking_id = ' . (int) $row['booking_id'] . ' AND cleanup_key = ';
            $db->setQuery('UPDATE ' . $table . ' SET cleanup_key = ' . $db->quote($update['cleanup_key']) . ', payload = '
                . $db->quote($update['payload']) . $at . $db->quote($row['cleanup_key']))->execute();
            $stored = $db->setQuery('SELECT request_id, booking_id, cleanup_key, guest, payload FROM ' . $table . $at
                . $db->quote($update['cleanup_key']))->loadAssoc();

            if (!\is_array($stored) || PrivacyCleanup::rekey($stored, $to, $to) === null) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'privacy_cleanup ' . $place);
            }

            $moved++;
        }

        return $moved;
    }

    /**
     * The sealed Jitsi secret and the keyed end marker of the booking migration; every other option stays.
     *
     * @param bool $partly  Only what a form that was open during the change brought back (catchUp()).
     */
    private function options(KeyProvider $from, KeyProvider $to, bool $partly = false): void
    {
        $params = $this->params(true);
        $before = $params;
        $jwt = (string) ($params[self::JWT_OPTION] ?? '');

        if ($partly && ($jwt === '' || (new OptionSecretCipher($to))->open(self::JWT_OPTION, $jwt) !== null
            || (new OptionSecretCipher($from))->open(self::JWT_OPTION, $jwt) === null)) {
            $jwt = '';
        }

        if ($jwt !== '') {
            $plain = (new OptionSecretCipher($from))->open(self::JWT_OPTION, $jwt);

            if ($plain === null) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'extensions ' . self::JWT_OPTION);
            }

            // box() seals a value of any length, also one stored before a limit existed.
            $params[self::JWT_OPTION] = (new OptionSecretCipher($to))->box(self::JWT_OPTION, $plain);

            if ((new OptionSecretCipher($to))->open(self::JWT_OPTION, $params[self::JWT_OPTION]) !== $plain) {
                throw new ServerKeyException(ServerKeyException::DEVIATION, 'extensions ' . self::JWT_OPTION);
            }
        }

        // No row is in clear any more (obstacles()), so a marker of either kind becomes the end marker.
        $marker = (string) ($params[BookingData::MIGRATION_OPTION] ?? '');

        if ($marker !== '' && (!$partly || BookingData::migrationDone($marker, $from))) {
            $params[BookingData::MIGRATION_OPTION] = BookingData::migrationDoneMarker($to);
        }

        if ($params === $before) {
            return;
        }

        $json = json_encode($params, JSON_THROW_ON_ERROR);

        if (\strlen($json) > OptionSecretCipher::PARAMETER_BYTES) {
            throw new ServerKeyException(ServerKeyException::DEVIATION, 'extensions');
        }

        $db = $this->db;
        $db->setQuery('UPDATE ' . $db->quoteName('#__extensions') . ' SET ' . $db->quoteName('params') . ' = ' . $db->quote($json)
            . $this->component())->execute();

        if ($this->params() != $params) {
            throw new ServerKeyException(ServerKeyException::DEVIATION, 'extensions');
        }
    }

    /**
     * Whether the database kept what the transaction wrote, before anything in the key file follows it. The drivers
     * of Joomla ignore a commit that fails. The second COMMIT ends a transaction that is still open, so the row
     * that is read is the stored one and not one only this connection sees.
     *
     * @param  array{active: string, former: string, team: string}  $expected
     */
    private function confirm(array $expected): void
    {
        $this->db->setQuery('COMMIT')->execute();
        $state = $this->key->state();

        if ($state === null || array_intersect_key($state, $expected) !== $expected) {
            throw new \RuntimeException('The database did not store the change of the server key.');
        }
    }

    /** Joomla caches the options of all components: they would still hold the secret under the former key. */
    private function forgetCachedOptions(): void
    {
        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => '_system'])->clean('_system');
        } catch (\Throwable) {
            // ConferenceService reads the stored option itself when the cached one does not open.
        }
    }

    /** The head seal of a log without entries. With entries the log keeps the former key (teamUsed()). */
    private function emptyTeamLog(KeyProvider $from, KeyProvider $to): void
    {
        $db = $this->db;
        $table = $db->quoteName('#__appointments_teamlog_head');
        $row = $db->setQuery('SELECT last_id, HEX(last_hash) AS last_hash FROM ' . $table . ' WHERE id = ' . AuditService::HEAD_ID . ' FOR UPDATE')->loadAssoc();

        if (!\is_array($row)) {
            return;
        }

        $old = strtoupper(bin2hex(AuditService::emptyHead($from->key(KeyProvider::PURPOSE_TEAM_LOG))));

        if ((int) $row['last_id'] !== 0 || !hash_equals($old, strtoupper((string) $row['last_hash']))) {
            throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'teamlog_head');
        }

        $db->setQuery('UPDATE ' . $table . " SET last_hash = X'" . bin2hex(AuditService::emptyHead($to->key(KeyProvider::PURPOSE_TEAM_LOG)))
            . "' WHERE id = " . AuditService::HEAD_ID)->execute();
    }

    private function verifyAll(KeyProvider $keys): void
    {
        $db = $this->db;
        $data = new BookingData($keys);

        foreach ($this->rows('#__appointments_bookings', 'id') as $row) {
            $failed = [];
            $data->openLenient($row, $failed);

            if ($failed !== []) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'bookings ' . (int) $row['id']);
            }
        }

        $cipher = new CloseKeyCipher($keys);

        foreach ($db->setQuery('SELECT eventtype_id, secret FROM ' . $db->quoteName(CredentialStore::TABLE) . ' FOR UPDATE')->loadAssocList() as $row) {
            if ($cipher->open((int) $row['eventtype_id'], (string) $row['secret']) === null) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'close_credentials ' . (int) $row['eventtype_id']);
            }
        }

        foreach ($this->rows(Queue::TABLE, 'booking_id') as $row) {
            if (Queue::rekey($row, $keys, $keys) === null) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'close_delivery ' . (int) $row['booking_id']);
            }
        }

        foreach ($db->setQuery('SELECT request_id, payload FROM ' . $db->quoteName('#__appointments_privacy_staff') . ' FOR UPDATE')->loadAssocList() as $row) {
            if (PrivacyStaffCleanup::rekey((int) $row['request_id'], (string) $row['payload'], null, $keys, $keys) === null) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'privacy_staff ' . (int) $row['request_id']);
            }
        }

        foreach ($db->setQuery('SELECT request_id, booking_id, cleanup_key, guest, payload FROM '
            . $db->quoteName('#__appointments_privacy_cleanup') . ' FOR UPDATE')->loadAssocList() as $row) {
            if (PrivacyCleanup::rekey($row, $keys, $keys) === null) {
                throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'privacy_cleanup ' . (int) $row['request_id'] . '/' . (int) $row['booking_id']);
            }
        }

        $jwt = (string) ($this->params()[self::JWT_OPTION] ?? '');

        if ($jwt !== '' && (new OptionSecretCipher($keys))->open(self::JWT_OPTION, $jwt) === null) {
            throw new ServerKeyException(ServerKeyException::DATA_UNREADABLE, 'extensions ' . self::JWT_OPTION);
        }
    }

    /** @return array<string, mixed> */
    private function params(bool $lock = false): array
    {
        $params = json_decode((string) $this->db->setQuery('SELECT ' . $this->db->quoteName('params') . ' FROM '
            . $this->db->quoteName('#__extensions') . $this->component() . ($lock ? ' FOR UPDATE' : ''))->loadResult(), true);

        return \is_array($params) ? $params : [];
    }

    private function component(): string
    {
        $db = $this->db;

        return ' WHERE ' . $db->quoteName('type') . ' = ' . $db->quote('component') . ' AND ' . $db->quoteName('element') . ' = '
            . $db->quote('com_appointments');
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->db->transactionStart();

        try {
            $result = $work();
            $this->db->transactionCommit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->transactionRollback();

            throw $e;
        }
    }

    /**
     * One change at a time, and none while the options are being saved or a transfer to Close is running.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function exclusive(callable $work): mixed
    {
        $db = $this->db;

        if (!ServerKey::hold($db, 0)) {
            throw new ServerKeyException(ServerKeyException::BUSY);
        }

        $transfer = $db->quote(Queue::lockFor($db));

        try {
            if ((int) $db->setQuery('SELECT GET_LOCK(' . $transfer . ', 5)')->loadResult() !== 1) {
                throw new ServerKeyException(ServerKeyException::BUSY);
            }

            try {
                return $work();
            } finally {
                $db->setQuery('SELECT RELEASE_LOCK(' . $transfer . ')')->loadResult();
            }
        } finally {
            ServerKey::release($db);
        }
    }
}
