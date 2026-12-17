<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\PrivacyAddress;
use Advans\Component\Appointments\Administrator\Service\Team\BookingCalendarBridgeInterface;
use Advans\Component\Appointments\Administrator\Service\Team\TeamServices;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/** Unfinished internal cleanup, not another request lifecycle or an archive of erased content. */
final class PrivacyCleanup
{
    /** Seconds a removal waits for a running change of the server key. */
    public const WAIT = 10;

    public function __construct(private DatabaseInterface $db, private KeyProvider $keys, private int $requestId, private string $address)
    {
        if ($requestId < 1) {
            throw new \InvalidArgumentException('A Core privacy request is required for cleanup provenance.');
        }
    }

    /**
     * Called with the locked booking, in the SAME transaction as erasure. Only the
     * identifiers needed to retry teardown survive; never names, addresses or keys.
     */
    public function remember(array $booking, bool $guest): string
    {
        if ($guest ? !PrivacyAddress::isGuest($booking['guest_emails'], $this->address)
            : !PrivacyAddress::matches((string) $booking['invitee_email'], $this->address)) {
            throw new \RuntimeException('The booking changed after the privacy search. Retry the request.');
        }
        $snapshot = $guest ? ['id' => (int) $booking['id']] : array_intersect_key($booking, array_flip([
            'id', 'uid', 'host_user_id', 'eventtype_id', 'start_utc', 'end_utc', 'sequence', 'modified_utc',
            'conference_provider', 'conference_room',
        ]));
        $this->keys = ServerKey::latest($this->db, $this->keys, 'privacy-cleanup');
        $key = hash_hmac('sha256', json_encode([(int) $booking['id'], $guest,
            $snapshot['conference_provider'] ?? null, $snapshot['conference_room'] ?? null], JSON_THROW_ON_ERROR),
            $this->keys->key('privacy-cleanup-index'));
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $payload = base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode($snapshot, JSON_THROW_ON_ERROR), $this->aad((int) $booking['id'], $key, $guest),
            $nonce, $this->keys->key('privacy-cleanup')));
        $this->db->setQuery('INSERT IGNORE INTO ' . $this->db->quoteName('#__appointments_privacy_cleanup')
            . ' (request_id, booking_id, cleanup_key, guest, payload) VALUES ('
            . $this->requestId . ', ' . (int) $booking['id'] . ', ' . $this->db->quote($key) . ', '
            . ($guest ? 1 : 0) . ', ' . $this->db->quote($payload) . ')')->execute();

        return $key;
    }

    public function forget(int $bookingId, string $key): void
    {
        $this->db->setQuery('DELETE FROM ' . $this->db->quoteName('#__appointments_privacy_cleanup')
            . ' WHERE request_id = ' . $this->requestId . ' AND booking_id = ' . $bookingId
            . ' AND cleanup_key = ' . $this->db->quote($key))->execute();
    }

    /**
     * Retry only copies linked by a prior authorized removal. No email search,
     * invented calendar grants, Scheduler activation or unchecked acknowledgment.
     *
     * A change of the server key gives every reference a new index and payload, so it is kept out from reading
     * the references until the last one is claimed, torn down and deleted.
     */
    public function retry(string $address): void
    {
        ServerKey::holding($this->db, self::WAIT, function () use ($address): void {
            $this->keys = ServerKey::latest($this->db, $this->keys, 'privacy-cleanup');
            $this->retryHeld($address);
        });
    }

    private function retryHeld(string $address): void
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__appointments_privacy_cleanup'))
            ->where($this->db->quoteName('request_id') . ' = ' . $this->requestId)
            ->order($this->db->quoteName(['retry_order', 'booking_id', 'cleanup_key']))
            ->setLimit(200);
        $rows = $this->db->setQuery($query)->loadAssocList();
        $cursor = (int) $this->db->setQuery('SELECT MAX(retry_order) FROM '
            . $this->db->quoteName('#__appointments_privacy_cleanup') . ' WHERE request_id = ' . $this->requestId)->loadResult();
        foreach ($rows as $row) {
            // Advance even failed/unreadable obligations. A persistent first page
            // must not starve later rows; a competing retry must claim separately.
            $this->db->setQuery('UPDATE ' . $this->db->quoteName('#__appointments_privacy_cleanup')
                . ' SET retry_order = ' . (++$cursor) . ' WHERE request_id = ' . $this->requestId
                . ' AND booking_id = ' . (int) $row['booking_id']
                . ' AND cleanup_key = ' . $this->db->quote((string) $row['cleanup_key'])
                . ' AND retry_order = ' . (int) $row['retry_order'])->execute();
            if ($this->db->getAffectedRows() !== 1) {
                continue;
            }
            try {
                $id = (int) $row['booking_id'];
                $guest = (bool) $row['guest'];
                $snapshot = $this->open($row);
                [$data, $current] = ServerKey::reading($this->db, fn (): array => [BookingData::fromApplication(),
                    $this->db->setQuery('SELECT * FROM ' . $this->db->quoteName('#__appointments_bookings') . ' WHERE id = ' . $id)->loadAssoc()]);
                if ($current && $current['anonymised_utc'] === null) {
                    // A primary booking which is still live belongs to the normal removal
                    // pass. An additional guest must never destroy its owner's conference.
                    if (!$guest || PrivacyAddress::isGuest($data->open($current)['guest_emails'], $address)) {
                        continue;
                    }
                }
                $bridge = TeamServices::fromApplication()->bookings();
                if (!$bridge->onBookingErased($id)) {
                    continue;
                }
                if (!$guest) {
                    $result = ConferenceService::forComponent($this->db)->destroy($snapshot);
                    if (!empty($result['_conference_cleanup_error']) || !empty($result['_conference_error'])) {
                        continue;
                    }
                } elseif ($current && $current['anonymised_utc'] === null) {
                    // Rebuild from the current row, not from erased guest information.
                    if (!$bridge->onBookingSaved(['id' => $id])) {
                        continue;
                    }
                }
                $this->forget($id, (string) $row['cleanup_key']);
            } catch (\Throwable $error) {
                // The queue remains actionable and blocks completion, including unreadable
                // or tampered provenance. Do not log its provider references or ciphertext.
                Log::add('Appointment privacy cleanup retry failed (' . get_class($error) . ').',
                    Log::WARNING, 'com_appointments');
            }
        }
    }

    public function pending(): int
    {
        return (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->db->quoteName('#__appointments_privacy_cleanup')
            . ' WHERE request_id = ' . $this->requestId)->loadResult();
    }

    /**
     * A guest removal outside a Core request (the signed guest link) whose calendar copy could
     * not be rewritten. Core request ids start at 1, so request 0 holds these references; the
     * row carries the booking id only, no address, link or key.
     *
     * Every removal writes a new random generation into the payload, under the lock of the
     * booking row. A removal or retry forgets the reference only if the generation is still
     * the one it saw, so an older one never drops the obligation of a newer removal.
     */
    public static function rememberCopy(DatabaseInterface $db, int $bookingId): string
    {
        $generation = bin2hex(random_bytes(16));
        $quoted = $db->quote($generation);
        $db->setQuery('INSERT INTO ' . $db->quoteName('#__appointments_privacy_cleanup')
            . ' (request_id, booking_id, cleanup_key, guest, payload) VALUES (0, ' . $bookingId . ', '
            . $db->quote(hash('sha256', 'guest-copy:' . $bookingId)) . ', 1, ' . $quoted . ')'
            . ' ON DUPLICATE KEY UPDATE payload = ' . $quoted)->execute();

        return $generation;
    }

    public static function forgetCopy(DatabaseInterface $db, int $bookingId, string $generation): void
    {
        $db->setQuery('DELETE FROM ' . $db->quoteName('#__appointments_privacy_cleanup')
            . ' WHERE request_id = 0 AND booking_id = ' . $bookingId . ' AND payload = ' . $db->quote($generation))->execute();
    }

    /**
     * Retry of {@see self::rememberCopy()}: the copy is removed and written again from the
     * current booking; the reference goes only when both steps succeed.
     *
     * @return  array{guest_copies_repaired: int, guest_copies_pending: int}
     */
    public static function retryCopies(DatabaseInterface $db, BookingCalendarBridgeInterface $bridge, int $limit): array
    {
        $table = $db->quoteName('#__appointments_privacy_cleanup');
        $rows = $db->setQuery('SELECT booking_id, cleanup_key, retry_order, payload FROM ' . $table
            . ' WHERE request_id = 0 ORDER BY retry_order, booking_id LIMIT ' . max(1, $limit))->loadAssocList();
        $cursor = (int) $db->setQuery('SELECT MAX(retry_order) FROM ' . $table . ' WHERE request_id = 0')->loadResult();
        $repaired = 0;
        foreach ($rows as $row) {
            $id = (int) $row['booking_id'];
            $key = $db->quote((string) $row['cleanup_key']);
            // Claim as in retry(): a failing reference moves back and a parallel run skips it.
            $db->setQuery('UPDATE ' . $table . ' SET retry_order = ' . (++$cursor) . ' WHERE request_id = 0'
                . ' AND booking_id = ' . $id . ' AND cleanup_key = ' . $key
                . ' AND retry_order = ' . (int) $row['retry_order'])->execute();
            if ($db->getAffectedRows() !== 1) {
                continue;
            }
            try {
                $erased = $bridge->onBookingErased($id);
                if ($bridge->onBookingSaved(['id' => $id]) && $erased) {
                    // A removal that committed meanwhile wrote a new generation and keeps its reference.
                    $db->setQuery('DELETE FROM ' . $table . ' WHERE request_id = 0 AND booking_id = ' . $id
                        . ' AND cleanup_key = ' . $key . ' AND payload = ' . $db->quote((string) $row['payload']))->execute();
                    $repaired += $db->getAffectedRows() === 1 ? 1 : 0;
                }
            } catch (\Throwable $error) {
                Log::add('Appointment guest calendar copy retry failed (' . get_class($error) . ').',
                    Log::WARNING, 'com_appointments');
            }
        }

        return ['guest_copies_repaired' => $repaired, 'guest_copies_pending' => (int) $db->setQuery('SELECT COUNT(*) FROM '
            . $table . ' WHERE request_id = 0')->loadResult()];
    }

    /**
     * Change of the server key: index and payload of one row under the new key, or null when it does not
     * open under the old one. A row of rememberCopy() holds nothing sealed and stays as it is.
     *
     * @return array{cleanup_key: string, payload: string}|null
     */
    public static function rekey(array $row, KeyProvider $from, KeyProvider $to): ?array
    {
        if ((int) $row['request_id'] === 0) {
            return ['cleanup_key' => (string) $row['cleanup_key'], 'payload' => (string) $row['payload']];
        }

        $aad = static fn (string $key): string => 'appointments-privacy-cleanup:' . (int) $row['request_id'] . ':' . (int) $row['booking_id']
            . ':' . $key . ':' . ((bool) $row['guest'] ? 1 : 0);
        $packed = base64_decode((string) $row['payload'], true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = $packed === false || strlen($packed) <= $size ? false : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($packed, $size), $aad((string) $row['cleanup_key']), substr($packed, 0, $size), $from->key('privacy-cleanup'));
        $snapshot = $plain === false ? null : json_decode($plain, true, 16);

        if (!is_array($snapshot) || (int) ($snapshot['id'] ?? 0) !== (int) $row['booking_id']) {
            return null;
        }

        $index = hash_hmac('sha256', json_encode([(int) $row['booking_id'], (bool) $row['guest'],
            $snapshot['conference_provider'] ?? null, $snapshot['conference_room'] ?? null], JSON_THROW_ON_ERROR),
            $to->key('privacy-cleanup-index'));
        $nonce = random_bytes($size);

        return ['cleanup_key' => $index, 'payload' => base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plain, $aad($index), $nonce, $to->key('privacy-cleanup')))];
    }

    private function open(array $row): array
    {
        $packed = base64_decode((string) $row['payload'], true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($packed === false || strlen($packed) <= $size) {
            throw new \UnexpectedValueException('Invalid privacy cleanup provenance.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($packed, $size),
            $this->aad((int) $row['booking_id'], (string) $row['cleanup_key'], (bool) $row['guest']),
            substr($packed, 0, $size), $this->keys->key('privacy-cleanup'));
        if ($plain === false) {
            throw new \UnexpectedValueException('Unreadable privacy cleanup provenance.');
        }
        $snapshot = json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || (int) ($snapshot['id'] ?? 0) !== (int) $row['booking_id']) {
            throw new \UnexpectedValueException('Mismatched privacy cleanup provenance.');
        }

        return $snapshot;
    }

    private function aad(int $bookingId, string $key, bool $guest): string
    {
        return 'appointments-privacy-cleanup:' . $this->requestId . ':' . $bookingId . ':' . $key . ':' . ($guest ? 1 : 0);
    }
}
