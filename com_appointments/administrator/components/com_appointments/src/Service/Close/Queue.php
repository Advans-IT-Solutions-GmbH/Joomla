<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service\Close;

use Advans\Component\Appointments\Administrator\Service\ServerKey;
use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/**
 * Delivery metadata only: no copy of the booking payload. The one exception is the sealed list of
 * values of an existing lead or contact that the form filled, replaced or did not change (kept), each
 * with the form value (sealChanges()), for the note and the review task. Close is a separate system with its own
 * data protection handling. Website erasure (retention, self-service, administrator or a privacy
 * request) only drops the local link here; nothing is ever deleted in Close.
 */
final class Queue
{
    public const TABLE = '#__appointments_close_delivery';
    public const LIMITS = '#__appointments_close_limits';
    /** Unreleased evaluation layout; it held erasure obligations that no longer exist. */
    public const LEGACY_TABLE = '#__appointments_close';

    /**
     * Columns added after the first release of the table. The MAC leaves them out while they are
     * empty, so the rows of an earlier version stay authentic after the update.
     */
    private const MATCH_COLUMNS = [
        'match_rule' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'match_candidates' => "VARCHAR(1200) NOT NULL DEFAULT ''",
        // The review task of the first transfer (Profile::$task, only when a value was replaced or kept), once created.
        'task_id' => "VARCHAR(110) NOT NULL DEFAULT ''",
        // Booking data, sealed (sealChanges()): the values of an existing lead or contact that the form
        // filled, replaced or did not change (kept), each with the form value.
        'changes' => "VARCHAR(8192) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''",
    ];

    private ?string $profileKey = null;
    /** @var array<string, Client> */
    private array $clients = [];

    /**
     * @param ?\Closure(Profile, ?string): \Closure $transport   test transport factory; receives the stored key or null
     * @param ?\Closure(array): array               $open        test booking decryption
     * @param ?\Closure(string): string             $translate   test translation
     * @param ?CredentialStore                      $credentials the keys entered per event type
     */
    public function __construct(private DatabaseInterface $db, private object $params, private ?\Closure $transport = null,
        private ?\Closure $open = null, private ?\Closure $translate = null, private ?string $timezone = null,
        private ?CredentialStore $credentials = null)
    {
    }

    public static function install(DatabaseInterface $db): void
    {
        $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName(self::LEGACY_TABLE))->execute();
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::TABLE) . ' (
            booking_id INT UNSIGNED NOT NULL PRIMARY KEY,
            profile VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
            uid CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            target_sequence INT UNSIGNED NOT NULL,
            state VARCHAR(16) NOT NULL DEFAULT \'pending\',
            operation VARCHAR(24) NOT NULL DEFAULT \'\',
            reason VARCHAR(48) NOT NULL DEFAULT \'\',
            binding CHAR(64) NOT NULL DEFAULT \'\',
            organization_id VARCHAR(110) NOT NULL DEFAULT \'\',
            lead_id VARCHAR(110) NOT NULL DEFAULT \'\',
            contact_id VARCHAR(110) NOT NULL DEFAULT \'\',
            contact_created TINYINT NOT NULL DEFAULT 0,
            activity_id VARCHAR(110) NOT NULL DEFAULT \'\',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt BIGINT NOT NULL DEFAULT 0,
            last_attempt BIGINT NOT NULL DEFAULT 0,
            mac CHAR(64) NOT NULL,
            match_rule VARCHAR(32) NOT NULL DEFAULT \'\',
            match_candidates VARCHAR(1200) NOT NULL DEFAULT \'\',
            task_id VARCHAR(110) NOT NULL DEFAULT \'\',
            changes VARCHAR(8192) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
            INDEX delivery_due (state, next_attempt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        // How a transfer was assigned to a contact and its possible duplicates (Client::match()), as lead
        // IDs, the review task ID and the replaced or kept values. Only `changes` holds booking data, and
        // only sealed (sealChanges()). Added to the table of an earlier version; empty in its rows.
        $columns = $db->getTableColumns(self::TABLE);
        foreach (self::MATCH_COLUMNS as $column => $definition) {
            if (!array_key_exists($column, $columns)) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName(self::TABLE) . ' ADD COLUMN ' . $db->quoteName($column) . ' ' . $definition)->execute();
            }
        }
        // Bookings the retention erased after the longest wait without reaching Close (dashboard warning).
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_close_missed') . ' (
            booking_id INT UNSIGNED NOT NULL PRIMARY KEY,
            erased_utc DATETIME NOT NULL,
            INDEX close_missed_erased (erased_utc)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::LIMITS) . ' (
            profile VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            paused_until BIGINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        // The Close API key of each event type, only as a value sealed with the server key (CredentialStore).
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_close_credentials') . ' (
            eventtype_id INT UNSIGNED NOT NULL PRIMARY KEY,
            secret VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            modified_utc DATETIME NOT NULL,
            modified_by INT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
    }

    /** Called inside the canonical write transaction. No network and no historical backfill. */
    public static function changed(DatabaseInterface $db, array $booking, bool $erased = false, bool $created = false): void
    {
        $id = (int) $booking['id'];
        $table = $db->quoteName(self::TABLE);
        if ($created) {
            // A new booking ID has no record yet. No locking read here: on a missing key InnoDB would keep a gap
            // lock, and concurrent bookings inserting into that gap could deadlock.
            $params = ComponentHelper::getParams('com_appointments');
            if ((int) $params->get('close_enabled', 0) !== 1
                || $db->setQuery('SELECT booking_id FROM ' . $table . ' WHERE booking_id = ' . $id)->loadResult() !== null) {
                return;
            }
            try {
                $profile = (new Settings($params))->profileFor((int) ($booking['eventtype_id'] ?? 0));
                if ($profile === null) {
                    return;
                }
                $key = $profile->key;
            } catch (\InvalidArgumentException|\JsonException $e) {
                // Never fail a booking on CRM configuration; the worker resolves the profile later and shows the error.
                $key = '';
            }
            $values = ['booking_id' => $id, 'profile' => $key, 'uid' => (string) $booking['uid'],
                'target_sequence' => (int) $booking['sequence'], 'state' => 'pending', 'operation' => '', 'reason' => '',
                'binding' => '', 'organization_id' => '', 'lead_id' => '', 'contact_id' => '', 'contact_created' => 0, 'activity_id' => '',
                'attempts' => 0, 'next_attempt' => 0, 'last_attempt' => 0];
            $row = (object) ($values + ['mac' => self::mac($values)]);
            if (!$db->insertObject(self::TABLE, $row)) {
                throw new \RuntimeException('Close delivery could not be queued.');
            }
            return;
        }
        // Changes of an existing booking need the current record, not an older snapshot. The caller commits
        // right after this call and waits for no further lock, so a gap lock here cannot close a cycle.
        $old = $db->setQuery('SELECT * FROM ' . $table . ' WHERE booking_id = ' . $id . ' FOR UPDATE')->loadAssoc();
        if ($erased) {
            // Close is isolated from website retention and privacy handling: only the local link goes.
            if ($old) {
                $db->setQuery('DELETE FROM ' . $table . ' WHERE booking_id = ' . $id)->execute();
            }
            return;
        }
        if (!$old) {
            return;
        }
        self::verify($old);
        if (!hash_equals((string) $old['uid'], (string) $booking['uid'])) {
            throw new \RuntimeException('Close booking identity does not match.');
        }
        if ((int) $booking['sequence'] <= (int) $old['target_sequence']) {
            return;
        }
        // Uncertain POSTs remain uncertain even when a newer change arrives.
        $change = ['target_sequence' => (int) $booking['sequence'],
            'state' => $old['state'] === 'uncertain' ? 'uncertain' : 'pending', 'next_attempt' => 0];
        if ($old['operation'] === 'matching') {
            // Remote name matching is resumable only for the snapshot that entered it. A booking
            // change invalidates that snapshot and must requeue normal delivery without reusing
            // the old remote-match phase.
            $change['operation'] = '';
        }
        $object = (object) (['booking_id' => $id] + $change + ['mac' => self::mac(array_replace($old, $change))]);
        if (!$db->updateObject(self::TABLE, $object, 'booking_id')) {
            throw new \RuntimeException('Close delivery change could not be queued.');
        }
    }

    public function count(): int
    {
        return (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->table())->loadResult();
    }

    public function rows(int $offset = 0): array
    {
        $rows = $this->db->setQuery('SELECT * FROM ' . $this->table() . ' ORDER BY booking_id DESC LIMIT 100 OFFSET '
            . max(0, $offset))->loadAssocList();
        foreach ($rows as $row) {
            self::verify($row);
        }
        return $rows;
    }

    /** Read-only remote reconciliation. It never authorizes another POST. */
    public function reconcile(int $id, string $remoteId): void
    {
        if ((int) $this->params->get('close_enabled', 0) !== 1) {
            throw new \RuntimeException('Close delivery is disabled.');
        }
        $settings = new Settings($this->params);
        $lock = $this->lockName();
        if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $this->db->quote($lock) . ', 0)')->loadResult() !== 1) {
            throw new \RuntimeException('Close delivery is already running.');
        }
        try {
            ServerKey::refresh($this->db);
            $this->db->transactionStart();
            try {
                $booking = $this->booking($id);
                $row = $this->row($id, true);
                $profile = $settings->profile((string) $row['profile']);
                if ($row['state'] !== 'uncertain' || $profile === null || !hash_equals($row['binding'], $profile->binding)
                    || !$booking || !hash_equals($row['uid'], (string) $booking['uid'])) {
                    throw new \RuntimeException('This transfer cannot be reconciled.');
                }
                if (($this->limits()[$profile->key] ?? 0) > time()) {
                    throw new \RuntimeException('Close delivery is waiting for its rate limit.');
                }
                $this->profileKey = $profile->key;
                $client = $this->client($profile, (int) $booking['eventtype_id']);
                if ($row['organization_id'] === ''|| !hash_equals($row['organization_id'], $client->organization())) {
                    throw new DeliveryException('blocked', 'organization_changed');
                }
                if ($row['operation'] === 'create_activity') {
                    $note = $profile->mode === Profile::MODE_NOTE;
                    $remoteId = Settings::id($remoteId, 'acti');
                    $remote = $client->request('GET', $this->activityPath($profile) . $remoteId . '/');
                    $marker = $note ? str_contains((string) ($remote['note'] ?? ''), $row['uid'])
                        : ($remote['custom.' . $profile->fields['uid']] ?? '') === $row['uid']
                            && ($remote['custom_activity_type_id'] ?? '') === $profile->type;
                    if (($remote['id'] ?? '') !== $remoteId || ($remote['lead_id'] ?? '') !== $row['lead_id']
                        || ($remote['contact_id'] ?? '') !== $row['contact_id'] || !$marker) {
                        throw new \RuntimeException('The remote activity does not match this booking.');
                    }
                    $change = ['activity_id' => $remoteId];
                } elseif ($row['operation'] === 'create_task') {
                    // The review task of this booking: on its lead and contact, with its UID in the text.
                    // Lead and contact alone would link the review task of another booking of the person.
                    $remoteId = Settings::id($remoteId, 'task');
                    $remote = $client->request('GET', '/api/v1/task/' . $remoteId . '/');
                    if (!Client::taskMatches($remote, $remoteId, $row['lead_id'], $row['contact_id'], $row['uid'])) {
                        throw new \RuntimeException('The remote task does not match this booking.');
                    }
                    $change = ['task_id' => $remoteId];
                } elseif ($row['operation'] === 'create_contact' && $booking['anonymised_utc'] === null) {
                    $remoteId = Settings::id($remoteId, 'cont');
                    $remote = $client->request('GET', '/api/v1/contact/' . $remoteId . '/');
                    $opened = $this->openBooking($booking);
                    if (!empty($opened[BookingData::UNVERIFIED]) || !filter_var($opened['invitee_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                        throw new \RuntimeException('The canonical booking cannot be verified.');
                    }
                    $matches = false;
                    foreach ($remote['emails'] ?? [] as $address) {
                        $matches = $matches || strcasecmp(trim((string) ($address['email'] ?? '')), trim((string) $opened['invitee_email'])) === 0;
                    }
                    // A contact added to the lead of its company domain must be on that lead.
                    if (!$matches || ($remote['id'] ?? '') !== $remoteId
                        || ($row['lead_id'] !== '' && ($remote['lead_id'] ?? '') !== $row['lead_id'])) {
                        throw new \RuntimeException('The remote contact does not match this booking.');
                    }
                    $change = ['contact_id' => $remoteId, 'lead_id' => Settings::id((string) ($remote['lead_id'] ?? ''), 'lead'),
                        'contact_created' => 1];
                } else {
                    throw new \RuntimeException('This transfer cannot be reconciled.');
                }
                $this->save($id, $change + ['state' => 'pending', 'reason' => '', 'operation' => '', 'next_attempt' => 0]);
                $this->db->transactionCommit();
            } catch (\Throwable $e) {
                $this->db->transactionRollback();
                if ($e instanceof DeliveryException && $e->reason === 'rate_limit' && $this->profileKey !== null) {
                    $this->limit($this->profileKey, time() + $e->delay);
                }
                throw $e;
            }
        } finally {
            $this->profileKey = null;
            $this->db->setQuery('SELECT RELEASE_LOCK(' . $this->db->quote($lock) . ')')->loadResult();
        }
    }

    public function run(int $limit = 20, bool $retryBlocked = false): array
    {
        $counts = ['processed' => 0, 'failed' => 0, 'disabled' => 0, 'deferred' => 0];
        if ((int) $this->params->get('close_enabled', 0) !== 1) {
            $counts['disabled'] = 1;
            return $counts;
        }
        // Also serialize contact creation across different bookings on this installation.
        $lock = $this->lockName();
        if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $this->db->quote($lock) . ', 0)')->loadResult() !== 1) {
            throw new \RuntimeException('Close delivery is already running.');
        }
        try {
            ServerKey::refresh($this->db);
            $settings = new Settings($this->params);
            $states = $retryBlocked ? "'pending','retry','blocked'" : "'pending','retry'";
            $due = ' WHERE state IN (' . $states . ')'
                . ' AND (next_attempt <= ' . time() . ($retryBlocked ? " OR state = 'blocked'" : '') . ')';
            // Paused profiles must not fill the batch and starve the other organisations.
            $paused = array_map(fn (string $key): string => $this->db->quote($key), array_keys($this->limits()));
            if ($paused !== []) {
                $counts['deferred'] = (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->table() . $due
                    . ' AND profile IN (' . implode(',', $paused) . ')')->loadResult();
                $due .= ' AND profile NOT IN (' . implode(',', $paused) . ')';
            }
            $rows = $this->db->setQuery('SELECT * FROM ' . $this->table() . $due
                . ' ORDER BY last_attempt ASC, booking_id ASC LIMIT ' . max(1, min(100, $limit)))->loadAssocList();
            foreach ($rows as $row) {
                $counts['processed']++;
                $snapshotSequence = (int) $row['target_sequence'];
                $snapshotOperation = (string) $row['operation'];
                // Destination binding, contact creation, review task and activity are separate crash-safe checkpoints.
                for ($step = 0; $step < 6; $step++) {
                    $this->profileKey = null;
                    try {
                        $result = $this->deliver((int) $row['booking_id'], $settings);
                        if ($result === 'deferred') {
                            $counts['deferred']++;
                        }
                        if ($result !== 'next') {
                            break;
                        }
                        $current = $this->find((int) $row['booking_id']);
                        if ($current !== null
                            && ((int) $current['target_sequence'] !== $snapshotSequence
                                || ($snapshotOperation === 'matching' && (string) $current['operation'] !== 'matching'))) {
                            break;
                        }
                    } catch (DeliveryException $e) {
                        $change = ['state' => $e->state, 'reason' => $e->reason, 'next_attempt' => time() + $e->delay];
                        if ($e->reason === 'rate_limit' && $this->profileKey !== null) {
                            // Rate limits are per Close organization: other profiles continue.
                            $this->limit($this->profileKey, time() + $e->delay);
                        }
                        $this->failure((int) $row['booking_id'], $change);
                        $counts['failed']++;
                        break;
                    } catch (\Throwable $e) {
                        // Do not turn a persisted uncertain write intent into a retry.
                        $current = $this->find((int) $row['booking_id']);
                        if ($current !== null) {
                            $this->failure((int) $row['booking_id'], ['state' => $current['state'] === 'uncertain' ? 'uncertain' : 'blocked',
                                'reason' => 'delivery_error']);
                        }
                        $counts['failed']++;
                        break;
                    }
                }
            }
        } finally {
            $this->profileKey = null;
            $this->db->setQuery('SELECT RELEASE_LOCK(' . $this->db->quote($lock) . ')')->loadResult();
        }
        $counts['failed'] = max($counts['failed'], (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->table()
            . " WHERE state IN ('uncertain','blocked')")->loadResult());
        return $counts;
    }

    /** @return 'stop'|'next'|'deferred' */
    private function deliver(int $id, Settings $settings): string
    {
        $db = $this->db;
        $db->transactionStart();
        try {
            $booking = $this->booking($id);
            $row = $this->find($id, true);
            if ($row === null) {
                $db->transactionCommit();
                return 'stop';
            }
            if (!$booking || $booking['anonymised_utc'] !== null) {
                // Erasure normally removes the link in its own transaction; drop any leftover link.
                $db->setQuery('DELETE FROM ' . $this->table() . ' WHERE booking_id = ' . $id)->execute();
                $db->transactionCommit();
                return 'stop';
            }
            if (!hash_equals($row['uid'], (string) $booking['uid'])) {
                throw new DeliveryException('blocked', 'booking_identity');
            }
            if ($row['state'] === 'uncertain') {
                $db->transactionCommit();
                return 'stop';
            }
            if ($row['profile'] === '') {
                $resolved = $settings->profileFor((int) $booking['eventtype_id']);
                if ($resolved === null) {
                    // The event type has no profile: it is not transferred.
                    $db->setQuery('DELETE FROM ' . $this->table() . ' WHERE booking_id = ' . $id)->execute();
                    $db->transactionCommit();
                    return 'stop';
                }
                $this->save($id, ['profile' => $resolved->key]);
                $row['profile'] = $resolved->key;
            }
            $profile = $settings->profile($row['profile']);
            if ($profile === null) {
                throw new DeliveryException('blocked', 'profile_missing');
            }
            $this->profileKey = $profile->key;
            if ($row['binding'] !== '' && !hash_equals($row['binding'], $profile->binding)) {
                throw new DeliveryException('blocked', 'profile_changed');
            }
            if (($this->limits()[$profile->key] ?? 0) > time()) {
                $db->transactionCommit();
                return 'deferred';
            }
            $opened = $this->openBooking($booking);
            if (!empty($opened[BookingData::UNVERIFIED])) {
                throw new DeliveryException('blocked', 'unverified_booking');
            }
            $client = $this->client($profile, (int) $booking['eventtype_id']);
            // Prove the destination before any personal data leaves: the authenticated organisation
            // must be the one this record is bound to.
            $organization = $client->organization();
            if ($row['organization_id'] !== '' && !hash_equals($row['organization_id'], $organization)) {
                throw new DeliveryException('blocked', 'organization_changed');
            }
            if ($row['organization_id'] === '' || $row['binding'] === '') {
                // Commit the destination before the first request that carries personal data, so a failed
                // search cannot roll it back and let a later key of another organisation receive the booking.
                $this->save($id, ['organization_id' => $organization, 'binding' => $profile->binding]);
                $db->transactionCommit();
                return 'next';
            }
            $assignment = [];
            if ($row['contact_id'] === '') {
                $client->validateLeadFields();
                if ((string) ($row['operation'] ?? '') !== 'matching') {
                    // Persist the matching phase without holding the booking and delivery rows while
                    // e-mail, telephone and name/company searches use the remote service.
                    $this->save($id, ['operation' => 'matching', 'state' => 'pending', 'reason' => '',
                        'binding' => $profile->binding]);
                    $db->transactionCommit();
                    return 'next';
                }

                $sequence = (int) $row['target_sequence'];
                $db->transactionCommit();

                // Remote reads are outside the booking lock. The locking revalidation below is not a
                // historical snapshot: it resumes only this UID and delivery version and rejects stale work.
                $db->transactionStart();
                $resumeBooking = $this->booking($id);
                $resume = $this->find($id, true);
                $resumeValid = $resume !== null && $resumeBooking !== null
                    && (int) $resume['target_sequence'] === $sequence
                    && $resume['state'] !== 'uncertain'
                    && (string) $resume['operation'] === 'matching'
                    && $resume['contact_id'] === ''
                    && hash_equals($resume['uid'], (string) $resumeBooking['uid'])
                    && hash_equals($resume['uid'], (string) $booking['uid'])
                    && (int) $resumeBooking['sequence'] === $sequence
                    && $resumeBooking['anonymised_utc'] === null
                    && hash_equals((string) $resume['profile'], $profile->key)
                    && ($resume['binding'] === '' || hash_equals($resume['binding'], $profile->binding));
                $db->transactionCommit();
                if (!$resumeValid) {
                    $db->transactionStart();
                    if ($this->find($id, true) !== null) {
                        $this->save($id, ['operation' => '', 'state' => 'pending', 'reason' => '']);
                    }
                    $db->transactionCommit();
                    return 'next';
                }

                $match = $client->match($opened);
                $assignment = ['match_rule' => $match['match_rule'], 'match_candidates' => $match['match_candidates']];

                $db->transactionStart();
                $currentBooking = $this->booking($id);
                $current = $this->find($id, true);
                if (!$this->matchingCurrent($current, $currentBooking, $booking, $sequence, $profile)) {
                    if ($current !== null) {
                        $this->save($id, ['operation' => '', 'state' => 'pending', 'reason' => '']);
                    }
                    $db->transactionCommit();
                    return 'next';
                }
                $client->changes = [];
                $changes = '';
                if (isset($match['lead_id'])) {
                    // Existing leads and contacts get every form value whose field is empty: mapped answers, the
                    // 'Lead fields from answers', the contact's title and, while its list is empty, its e-mail
                    // address or telephone number. New mapped answers and a new title replace; e-mail addresses,
                    // telephone numbers, origin and campaign values never do, and the lead keeps its name. A lead
                    // found only by the company domain of a new person is not that person's own record: there answers fill empty fields only, and a differing answer
                    // is kept for the review task as a proposal. Both updates and the values they fill or replace
                    // are read first. These are committed, sealed, before the first write, so a failed or
                    // interrupted write cannot lose them for the task and the note.
                    $leadFill = $client->fill($match['lead_id'], $opened, $this->translator(), $match['match_rule'] !== Client::MATCH_DOMAIN);
                    $contactFill = isset($match['contact_id']) ? $client->fillContact($match['contact_id'], $opened) : null;
                    $this->skipped($client, $id);
                    $changes = $this->keptChanges($id, $client, $current, $match['lead_id']);
                    if ($leadFill !== null || $contactFill !== null) {
                        $this->save($id, ['lead_id' => $match['lead_id'], 'changes' => $changes]);
                        $db->transactionCommit();
                        // Like the final send below, the writes run while the booking row is locked, so erasure cannot race them.
                        $db->transactionStart();
                        $currentBooking = $this->booking($id);
                        $current = $this->find($id, true);
                        if (!$this->matchingCurrent($current, $currentBooking, $booking, $sequence, $profile)) {
                            if ($current !== null) {
                                $this->save($id, ['operation' => '', 'state' => 'pending', 'reason' => '']);
                            }
                            $db->transactionCommit();
                            return 'next';
                        }
                    }
                    if ($leadFill !== null) {
                        $client->request('PUT', '/api/v1/lead/' . Settings::id($match['lead_id'], 'lead') . '/', $leadFill);
                    }
                    if ($contactFill !== null) {
                        $client->request('PUT', '/api/v1/contact/' . Settings::id($match['contact_id'], 'cont') . '/', $contactFill);
                    }
                }
                if (isset($match['contact_id'], $match['lead_id'])) {
                    $this->save($id, ['contact_id' => $match['contact_id'], 'lead_id' => $match['lead_id'],
                        'changes' => $changes] + $assignment
                        + ['operation' => '', 'binding' => $profile->binding, 'state' => 'pending', 'reason' => '']);
                    $db->transactionCommit();
                    return 'next';
                }
                if (isset($match['lead_id'])) {
                    // A new person of a company already in Close (e-mail domain): a new contact on that lead.
                    $payload = $client->contact($opened, $match['lead_id']);
                    $this->skipped($client, $id);
                    $path = '/api/v1/contact/';
                    $assignment['lead_id'] = $match['lead_id'];
                    $assignment['changes'] = $changes;
                } else {
                    $payload = $client->lead($opened, $this->translator());
                    $this->skipped($client, $id);
                    $path = '/api/v1/lead/';
                    // A lead of an earlier, failed domain assignment must not stay bound to this new lead.
                    $assignment['lead_id'] = '';
                    $assignment['changes'] = '';
                }
                $method = 'POST';
                $operation = 'create_contact';
            } else {
                $context = $this->context($opened, $client, (int) $row['contact_created'] === 1)
                    + ['match_rule' => (string) ($row['match_rule'] ?? ''), 'match_candidates' => (string) ($row['match_candidates'] ?? '')];
                $sealed = (string) ($row['changes'] ?? '');
                $existing = in_array((string) ($row['match_rule'] ?? ''), [Client::MATCH_EMAIL, Client::MATCH_PHONE,
                    Client::MATCH_NAME_COMPANY, Client::MATCH_DOMAIN], true);
                if ($profile->answerFields !== []) {
                    // null: the replaced values cannot be told (a record bound to an existing contact before they
                    // were kept, or a value that no longer opens); the task and note then say so.
                    $context['changes'] = $sealed === '' && $existing ? null : $this->openChanges($id, $sealed);
                } elseif ($existing && $sealed !== '' && ($recorded = $this->openChanges($id, $sealed)) !== []) {
                    // Without mapped answers an existing contact still gets an e-mail address or telephone number
                    // while it has none, its title and the 'Lead fields from answers'; a record without changes
                    // stays silent.
                    $context['changes'] = $recorded;
                }
                if ($profile->utmFields !== [] || $profile->funnelField !== '' || $profile->originFields !== [] || $profile->answerFields !== []) {
                    // The lead field mappings may have changed since the contact was bound:
                    // an unknown or ambiguous field blocks before the note carries more booking data.
                    $client->validateLeadFields();
                }
                // A booking already cancelled before its first transfer needs no review, nor does a new lead or an
                // existing one whose empty fields were only filled: the review task is created only when a
                // present value in Close was replaced or kept although the form differs (Client::review()).
                $task = $profile->task && $row['activity_id'] === '' && (string) ($row['task_id'] ?? '') === '' && (int) $opened['state'] !== 2
                    && array_key_exists('changes', $context) && Client::review($context['changes']);
                if ($task) {
                    // The review task belongs to the first transfer only, before its note; a later change
                    // of the booking (approval, rescheduling, cancellation) updates the note, never the task.
                    $payload = $client->task($context, $row['lead_id'], $row['contact_id'], $row['uid'], $this->translator());
                    $method = 'POST';
                    $path = '/api/v1/task/';
                    $operation = 'create_task';
                } else {
                    if ($profile->mode === Profile::MODE_ACTIVITY) {
                        $client->validateActivityFields();
                        $payload = $client->activity($opened, $context);
                    } else {
                        $payload = $client->note($opened, $context, $this->translator());
                    }
                    $method = $row['activity_id'] === '' ? 'POST' : 'PUT';
                    if ($method === 'POST') {
                        $this->funnel($client, $id, $row['lead_id']);
                    }
                    $path = $this->activityPath($profile) . ($method === 'PUT' ? Settings::id($row['activity_id'], 'acti') . '/' : '');
                    if ($method === 'POST') {
                        $payload['lead_id'] = Settings::id($row['lead_id'], 'lead');
                        $payload['contact_id'] = Settings::id($row['contact_id'], 'cont');
                    } else {
                        unset($payload['custom_activity_type_id']);
                    }
                    $operation = $method === 'POST' ? 'create_activity' : 'update_activity';
                }
            }
            $sequence = (int) $row['target_sequence'];
            $create = $method === 'POST';
            // Persist BEFORE the request; a crash cannot replay an uncertain POST.
            $this->save($id, ['state' => $create ? 'uncertain' : 'retry', 'operation' => $operation,
                'binding' => $profile->binding, 'reason' => 'in_flight', 'attempts' => (int) $row['attempts'] + 1] + $assignment);
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }

        $db->transactionStart();
        try {
            // Same lock order as BookingStore; erasure cannot race an outgoing request.
            $currentBooking = $this->booking($id);
            $current = $this->find($id, true);
            if ($current === null) {
                $db->transactionCommit();
                return 'stop';
            }
            if ((int) $current['target_sequence'] !== $sequence || !$currentBooking || $currentBooking['anonymised_utc'] !== null) {
                $this->save($id, ['state' => 'pending', 'reason' => '', 'operation' => '']);
                $db->transactionCommit();
                return 'next';
            }
            $result = $client->request($method, $path, $payload, $create);
            $change = ['state' => 'done', 'reason' => '', 'operation' => '', 'next_attempt' => 0];
            if ($operation === 'create_contact') {
                try {
                    if ($path === '/api/v1/contact/') {
                        // A new contact on the lead of its company domain: it must be on that lead.
                        $change['contact_id'] = Settings::id((string) ($result['id'] ?? ''), 'cont');
                        if (($result['lead_id'] ?? '') !== $payload['lead_id']) {
                            throw new \UnexpectedValueException();
                        }
                        $change['lead_id'] = $payload['lead_id'];
                    } else {
                        $change['lead_id'] = Settings::id((string) ($result['id'] ?? ''), 'lead');
                        if (count($result['contacts'] ?? []) !== 1) {
                            throw new \UnexpectedValueException();
                        }
                        $change['contact_id'] = Settings::id((string) ($result['contacts'][0]['id'] ?? ''), 'cont');
                    }
                    $change['contact_created'] = 1;
                } catch (\Throwable $e) {
                    throw new DeliveryException('uncertain', 'invalid_created_contact');
                }
                $change['state'] = 'pending';
            } elseif ($operation === 'create_task') {
                try {
                    $change['task_id'] = Settings::id((string) ($result['id'] ?? ''), 'task');
                } catch (\Throwable $e) {
                    throw new DeliveryException('uncertain', 'invalid_created_task');
                }
                // The note follows in the next step.
                $change['state'] = 'pending';
            } elseif ($operation === 'create_activity') {
                try {
                    $change['activity_id'] = Settings::id((string) ($result['id'] ?? ''), 'acti');
                } catch (\Throwable $e) {
                    throw new DeliveryException('uncertain', 'invalid_created_activity');
                }
            }
            $this->save($id, $change);
            $db->transactionCommit();
            return $change['state'] === 'pending' ? 'next' : 'stop';
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    /**
     * Adds the profile's funnel value to the booking's lead before its first note, for new and
     * existing leads alike (Client::funnel()); repeating it is harmless. A temporary failure retries
     * the booking. When Close refuses the value, for example because it is not a choice of the field,
     * the refusal is logged with its code and the booking is transferred without it.
     */
    private function funnel(Client $client, int $id, string $lead): void
    {
        if ($client->profile->funnelField === '') {
            return;
        }
        // Field validation and the lead read stay outside: an invalid mapping blocks the booking.
        $payload = $client->funnel($lead);
        if ($payload === null) {
            return;
        }
        try {
            $client->request('PUT', '/api/v1/lead/' . Settings::id($lead, 'lead') . '/', $payload);
        } catch (DeliveryException $e) {
            if ($e->state !== 'blocked') {
                throw $e;
            }
            Log::add('Appointment Close transfer: the funnel value of profile ' . $client->profile->key . ' was not set for booking '
                . $id . ' (' . $e->reason . '); the booking is transferred without it.', Log::WARNING, 'com_appointments');
        }
    }

    private function context(array $booking, Client $client, bool $created): array
    {
        $title = (string) $this->db->setQuery('SELECT title FROM ' . $this->db->quoteName('#__appointments_eventtypes')
            . ' WHERE id = ' . (int) $booking['eventtype_id'])->loadResult();
        $labels = [];
        // The labels of the note's answers and of the 'Lead fields from answers' a change can name.
        $questions = array_slice(array_values(array_unique([...$client->noteQuestions($booking),
            ...array_map('intval', array_keys($client->profile->leadAnswers))])), 0, 200);
        if ($questions !== []) {
            foreach ($this->db->setQuery('SELECT id, label FROM ' . $this->db->quoteName('#__appointments_fields')
                . ' WHERE id IN (' . implode(',', array_map('intval', $questions)) . ')')->loadAssocList() as $field) {
                $labels[(int) $field['id']] = (string) $field['label'];
            }
        }
        $zone = $this->timezone ?? (string) Factory::getApplication()->get('offset', 'UTC');
        if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            $zone = 'UTC';
        }
        return ['event_title' => $title, 'labels' => $labels, 'contact_created' => $created, 'timezone' => $zone];
    }

    /**
     * Logs the lead values Close would refuse because they are no choice of their field: left out of
     * the lead, still in the note. Only the profile key, the booking ID and the field ID are logged.
     */
    private function skipped(Client $client, int $id): void
    {
        foreach (array_unique($client->skipped) as $field) {
            Log::add('Appointment Close transfer: a value for Close field ' . $field . ' of profile ' . $client->profile->key
                . ' is no choice of that field and was left out for booking ' . $id . '; the note still has it.', Log::WARNING, 'com_appointments');
        }
        $client->skipped = [];
    }

    /**
     * The filled, replaced and kept values to store for this assignment, sealed, also when there are none.
     * A retry of the same assignment finds the values its earlier attempt already wrote unchanged now: the
     * values recorded for the same lead are kept and joined with any found now, each question or contact
     * detail once.
     */
    private function keptChanges(int $id, Client $client, array $row, string $lead): string
    {
        $changes = $client->changes;
        if ((string) ($row['changes'] ?? '') !== '' && $row['lead_id'] === $lead) {
            $recorded = $this->openChanges($id, (string) $row['changes']) ?? [];
            $subject = static fn (array $change): string => isset($change['field']) ? 'field:' . $change['field'] : 'question:' . $change['question'];
            $seen = array_map($subject, $recorded);
            $changes = [...$recorded, ...array_filter($changes, static fn (array $change): bool => !in_array($subject($change), $seen, true))];
        }
        return $this->sealChanges($id, $changes);
    }

    /** Whether the locked delivery and booking rows still belong to the matching phase of this snapshot. */
    private function matchingCurrent(?array $current, ?array $currentBooking, array $booking, int $sequence, Profile $profile): bool
    {
        return $current !== null && $currentBooking
            && (int) $current['target_sequence'] === $sequence
            && $current['state'] !== 'uncertain'
            && (string) $current['operation'] === 'matching'
            && $current['contact_id'] === ''
            && hash_equals($current['uid'], (string) $currentBooking['uid'])
            && hash_equals($current['uid'], (string) $booking['uid'])
            && (int) $currentBooking['sequence'] === $sequence
            && $currentBooking['anonymised_utc'] === null
            && hash_equals((string) $current['profile'], $profile->key)
            && ($current['binding'] === '' || hash_equals($current['binding'], $profile->binding));
    }

    /**
     * The filled, replaced, kept and differing values of a booking as stored: a sodium secretbox keyed
     * for this booking from the server key, sealed also when nothing changed, so '' only means "not
     * recorded". The values that need the review task (Client::review()) come first, so they are never
     * the ones dropped: values are cut and entries dropped from the end until the record fits its column.
     *
     * @param list<array{question: int, field?: string, old: string, new: string, kept?: true, differs?: true}> $changes
     */
    private function sealChanges(int $id, array $changes): string
    {
        // A stable sort: the order within each group stays.
        usort($changes, static fn (array $a, array $b): int => (int) Client::review([$b]) <=> (int) Client::review([$a]));
        $changes = array_map(static fn (array $change): array => ['question' => (int) $change['question']]
            + (in_array($change['field'] ?? null, Client::DETAIL_FIELDS, true) ? ['field' => $change['field']] : [])
            + ['old' => mb_substr($change['old'], 0, 150), 'new' => mb_substr($change['new'], 0, 150)]
            + (!empty($change['kept']) ? ['kept' => true] : []) + (!empty($change['differs']) ? ['differs' => true] : []), array_slice($changes, 0, 30));
        while (strlen($json = json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 5000) {
            array_pop($changes);
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = $this->changesKey($id);
        try {
            return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($json, $nonce, $key));
        } finally {
            sodium_memzero($key);
        }
    }

    /** @return ?list<array{question: int, field?: string, old: string, new: string, kept?: true, differs?: true}> null when the stored value cannot be opened */
    private function openChanges(int $id, string $sealed): ?array
    {
        if ($sealed === '') {
            return [];
        }
        $raw = str_starts_with($sealed, 'v1:') ? base64_decode(substr($sealed, 3), true) : false;
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $key = $this->changesKey($id);
        try {
            $json = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        } catch (\SodiumException $e) {
            return null;
        } finally {
            sodium_memzero($key);
        }
        $changes = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($changes)) {
            return null;
        }
        $valid = [];
        foreach ($changes as $change) {
            if (is_array($change) && is_int($change['question'] ?? null) && is_string($change['old'] ?? null) && is_string($change['new'] ?? null)) {
                $valid[] = ['question' => $change['question']]
                    + (in_array($change['field'] ?? null, Client::DETAIL_FIELDS, true) ? ['field' => $change['field']] : [])
                    + ['old' => $change['old'], 'new' => $change['new']]
                    + (($change['kept'] ?? false) === true ? ['kept' => true] : [])
                    + (($change['differs'] ?? false) === true ? ['differs' => true] : []);
            }
        }
        return $valid;
    }

    private static function changesKey(int $id, ?KeyProvider $keys = null): string
    {
        $base = ($keys ?? KeyProvider::fromApplication())->key(KeyProvider::PURPOSE_CLOSE_CHANGES);
        try {
            return sodium_crypto_generichash('com_appointments:close-changes:booking:' . $id, $base, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        } finally {
            sodium_memzero($base);
        }
    }

    /** Notes use the site's default language, independent of who triggered the delivery. */
    private function translator(): \Closure
    {
        if ($this->translate === null) {
            $tag = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
            $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag);
            $language->load('com_appointments', JPATH_ADMINISTRATOR, $tag, true);
            $language->load('com_appointments', JPATH_ADMINISTRATOR . '/components/com_appointments', $tag, true);
            $this->translate = static fn (string $key): string => $language->_($key);
        }
        return $this->translate;
    }

    /**
     * One client per profile and key: the key stored for the booking's event type, or the profile's
     * variable when there is none (or it cannot be opened, for example with another server key).
     * Event types with the same key share the client and its verified organisation.
     */
    private function client(Profile $profile, int $eventType): Client
    {
        $this->credentials ??= new CredentialStore($this->db);
        $key = $this->credentials->key($eventType);
        $id = $profile->key . '|' . ($key === null ? 'variable' : hash('sha256', $key));
        if (!isset($this->clients[$id]) || $this->clients[$id]->profile !== $profile) {
            try {
                $transport = $this->transport !== null ? ($this->transport)($profile, $key) : Transport::forProfile($profile, $key);
            } catch (\RuntimeException $e) {
                throw new DeliveryException('blocked', 'credential');
            }
            $this->clients[$id] = new Client($profile, $transport);
        }
        return $this->clients[$id];
    }

    private function activityPath(Profile $profile): string
    {
        return $profile->mode === Profile::MODE_NOTE ? '/api/v1/activity/note/' : '/api/v1/activity/custom/';
    }

    private function openBooking(array $booking): array
    {
        return $this->open !== null ? ($this->open)($booking) : BookingData::fromApplication()->open($booking);
    }

    private function booking(int $id): ?array
    {
        $table = $this->db->quoteName('#__appointments_bookings');
        // A locking read on a missing key would hold a gap lock against new bookings; check plainly first.
        if ($this->db->setQuery('SELECT id FROM ' . $table . ' WHERE id = ' . $id)->loadResult() === null) {
            return null;
        }
        return $this->db->setQuery('SELECT * FROM ' . $table . ' WHERE id = ' . $id . ' FOR UPDATE')->loadAssoc() ?: null;
    }

    private function find(int $id, bool $lock = false): ?array
    {
        if ($lock && $this->db->setQuery('SELECT booking_id FROM ' . $this->table() . ' WHERE booking_id = ' . $id)->loadResult() === null) {
            return null;
        }
        $row = $this->db->setQuery('SELECT * FROM ' . $this->table() . ' WHERE booking_id = ' . $id
            . ($lock ? ' FOR UPDATE' : ''))->loadAssoc();
        if (!$row) {
            return null;
        }
        self::verify($row);
        return $row;
    }

    private function row(int $id, bool $lock = false): array
    {
        $row = $this->find($id, $lock);
        if ($row === null) {
            throw new \RuntimeException('Close delivery metadata is missing.');
        }
        return $row;
    }

    private function save(int $id, array $fields): void
    {
        // A current (locking) read: under REPEATABLE READ a plain read could return an older snapshot and
        // authenticate stale values next to the newly written ones.
        $row = $this->db->setQuery('SELECT * FROM ' . $this->table() . ' WHERE booking_id = ' . $id . ' FOR UPDATE')->loadAssoc();
        if (!$row) {
            throw new \RuntimeException('Close delivery metadata is missing.');
        }
        self::verify($row);
        $fields['mac'] = self::mac(array_replace($row, $fields));
        $object = (object) (['booking_id' => $id] + $fields);
        if (!$this->db->updateObject(self::TABLE, $object, 'booking_id')) {
            throw new \RuntimeException('Close delivery metadata could not be saved.');
        }
    }

    private function failure(int $id, array $fields): void
    {
        $this->db->transactionStart();
        try {
            // Erasure may have removed the link after delivery rolled back.
            if ($this->find($id, true) === null) {
                $this->db->transactionCommit();
                return;
            }
            $fields['last_attempt'] = (int) $this->db->setQuery('SELECT COALESCE(MAX(last_attempt), 0) FROM ' . $this->table())->loadResult() + 1;
            $this->save($id, $fields);
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }

    /** @return array<string, int> profile key => rate limit end */
    private function limits(): array
    {
        $limits = [];
        foreach ($this->db->setQuery('SELECT profile, paused_until FROM ' . $this->db->quoteName(self::LIMITS)
            . ' WHERE paused_until > ' . time())->loadAssocList() as $row) {
            $limits[(string) $row['profile']] = (int) $row['paused_until'];
        }
        return $limits;
    }

    private function limit(string $profile, int $until): void
    {
        $table = $this->db->quoteName(self::LIMITS);
        $this->db->setQuery('DELETE FROM ' . $table . ' WHERE profile = ' . $this->db->quote($profile))->execute();
        $this->db->setQuery('INSERT INTO ' . $table . ' (profile, paused_until) VALUES (' . $this->db->quote($profile) . ', ' . $until . ')')->execute();
    }

    private static function mac(array $row, ?KeyProvider $keys = null): string
    {
        unset($row['mac']);
        foreach (array_keys(self::MATCH_COLUMNS) as $column) {
            if ((string) ($row[$column] ?? '') === '') {
                unset($row[$column]);
            }
        }
        ksort($row);
        $row = array_map(static fn ($value): string => (string) $value, $row);
        $key = ($keys ?? KeyProvider::fromApplication())->key(KeyProvider::PURPOSE_CLOSE_DELIVERY);
        return hash_hmac('sha256', json_encode($row, JSON_THROW_ON_ERROR), $key);
    }

    /**
     * Change of the server key: one delivery record as it must be stored under the new key, or null when it is not
     * authentic under the old one. State, counters and remote identifiers stay, so nothing is delivered again.
     *
     * @param  array<string, mixed>  $row  The complete row.
     * @return array{mac: string, changes?: string}|null
     */
    public static function rekey(array $row, KeyProvider $from, KeyProvider $to): ?array
    {
        if (!hash_equals(self::mac($row, $from), (string) ($row['mac'] ?? ''))) {
            return null;
        }

        $update = [];
        $sealed = (string) ($row['changes'] ?? '');

        if ($sealed !== '') {
            $raw = str_starts_with($sealed, 'v1:') ? base64_decode(substr($sealed, 3), true) : false;

            if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
                return null;
            }

            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::changesKey((int) $row['booking_id'], $from));

            if ($plain === false) {
                return null;
            }

            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $update['changes'] = 'v1:' . base64_encode($nonce
                . sodium_crypto_secretbox($plain, $nonce, self::changesKey((int) $row['booking_id'], $to)));
        }

        return $update + ['mac' => self::mac(array_replace($row, $update), $to)];
    }

    private static function verify(array $row): void
    {
        if (!hash_equals(self::mac($row), (string) ($row['mac'] ?? ''))) {
            throw new \RuntimeException('Close delivery metadata is not authentic.');
        }
    }

    private function table(): string
    {
        return $this->db->quoteName(self::TABLE);
    }

    private function lockName(): string
    {
        return self::lockFor($this->db);
    }

    /** The name of the lock a running transfer holds; a change of the server key takes it as well. */
    public static function lockFor(DatabaseInterface $db): string
    {
        $database = (string) $db->setQuery('SELECT DATABASE()')->loadResult();
        return 'appointments-close-' . substr(hash('sha256', $database . '|' . $db->getPrefix()), 0, 32);
    }
}
