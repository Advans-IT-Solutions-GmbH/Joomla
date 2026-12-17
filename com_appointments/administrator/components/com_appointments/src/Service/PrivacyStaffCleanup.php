<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\PrivacyAddress;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/** Minimal authenticated staff scope, captured before Core mutates the shared User. */
final class PrivacyStaffCleanup
{
    private ?string $observedPayload = null;
    private ?string $attempt = null;

    public function __construct(private DatabaseInterface $db, private KeyProvider $keys, private int $requestId)
    {
        if ($requestId < 1) {
            throw new \InvalidArgumentException('A Core request is required for staff cleanup provenance.');
        }
    }

    /**
     * One step on the scope: the key in use and the stored scope belong together from the read to the end of
     * the update. A change of the server key waits for it, and the next step takes the new key.
     *
     * @template T
     *
     * @param  callable(): T  $step
     *
     * @return T
     */
    private function step(callable $step): mixed
    {
        $this->db->transactionStart(true);
        try {
            $this->keys = ServerKey::latest($this->db, $this->keys, 'privacy-staff');
            $result = $step();
            $this->db->transactionCommit(true);

            return $result;
        } catch (\Throwable $error) {
            $this->db->transactionRollback(true);
            throw $error;
        }
    }

    public function remember(string $email, ?User $user): void
    {
        $this->step(fn () => $this->bind($email, $user));
    }

    private function bind(string $email, ?User $user): void
    {
        $current = $this->read();
        $userId = (int) ($user->id ?? 0);
        $address = $this->addressDigest($email);
        if ($userId > 0 && !PrivacyAddress::matches((string) $user->email, $email)) {
            throw new \UnexpectedValueException('The account does not match the Core request address.');
        }
        if ($current === null) {
            $previous = $this->db->setQuery('SELECT complete FROM ' . $this->db->quoteName('#__appointments_privacy_outcomes')
                . ' WHERE request_id = ' . $this->requestId)->loadResult();
            if ($userId === 0 && ($previous !== null || $this->priorCoreRemoval())) {
                // An older interrupted request may already have lost its original account.
                throw new \UnexpectedValueException('The original staff scope is unavailable; operator recovery is required.');
            }
            $payload = $this->seal(['user_id' => $userId, 'address' => $address, 'complete' => !$this->hasRows($userId)]);
            $this->db->setQuery('INSERT IGNORE INTO ' . $this->db->quoteName('#__appointments_privacy_staff')
                . ' (request_id, payload) VALUES (' . $this->requestId . ', ' . $this->db->quote($payload) . ')')->execute();
            // With a lock: the winner of a concurrent first binding is newer than the view of this transaction.
            $current = $this->read(true);
        }
        // Validate the winner of a concurrent first binding; never replace a captured account.
        if ($current === null || !hash_equals($current['address'], $address)
            || ($userId > 0 && $current['user_id'] !== $userId && $current['user_id'] !== 0)) {
            throw new \UnexpectedValueException('The Core request no longer matches its captured staff scope.');
        }
        if ($userId > 0 && $current['user_id'] === 0) {
            // An account with exactly the request address appeared after a scope without one was
            // captured (a later registration, for example). It is now the subject's account, as on a
            // first capture; refusing it would block every retry of an unfinished removal for good.
            // The caller holds the request's operation lock; write() still refuses a concurrent change.
            $current['user_id'] = $userId;
            $current['complete'] = $current['complete'] && !$this->hasRows($userId);
            $this->write($current);
        }
    }

    private function addressDigest(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email), 'UTF-8'), $this->keys->key('privacy-staff-address'));
    }

    public function userId(): int
    {
        $scope = $this->step(fn (): ?array => $this->read());
        if ($scope === null) {
            throw new \UnexpectedValueException('Staff scope was not captured before Core removal.');
        }
        return $scope['user_id'];
    }

    public function finish(): void
    {
        $this->step(fn () => $this->complete());
    }

    private function complete(): void
    {
        $scope = $this->read();
        if ($scope === null) {
            throw new \UnexpectedValueException('Staff scope is missing.');
        }
        if ($this->hasRows($scope['user_id'])) {
            throw new \RuntimeException('Staff cleanup left outstanding access records or calendar ownership.');
        }
        $scope['complete'] = true;
        $this->write($scope);
    }

    public function beginAttempt(): void
    {
        $this->step(fn () => $this->openAttempt());
    }

    private function openAttempt(): void
    {
        $scope = $this->read();
        if ($scope === null) {
            throw new \UnexpectedValueException('Removal scope is missing.');
        }
        $this->attempt = bin2hex(random_bytes(16));
        $scope['attempt'] = $this->attempt;
        $scope['attempt_pending'] = true;
        $this->write($scope);
    }

    public function finishAttempt(): void
    {
        $this->step(fn () => $this->closeAttempt());
    }

    private function closeAttempt(): void
    {
        $scope = $this->read();
        if ($scope === null || $this->attempt === null || $scope['attempt'] !== $this->attempt
            || !$scope['complete'] || $this->hasRows($scope['user_id'])) {
            throw new \RuntimeException('The removal attempt is no longer current or staff cleanup remains incomplete.');
        }
        $scope['attempt_pending'] = false;
        $this->write($scope);
    }

    public function staffPending(): bool
    {
        $scope = $this->step(fn (): ?array => $this->read());
        if ($scope === null) {
            throw new \UnexpectedValueException('Staff cleanup scope is missing.');
        }
        return !$scope['complete'] || $this->hasRows($scope['user_id']);
    }

    private function write(array $scope): void
    {
        if ($this->observedPayload === null) {
            throw new \LogicException('An authenticated cleanup scope must be read before updating it.');
        }
        $this->db->setQuery('UPDATE ' . $this->db->quoteName('#__appointments_privacy_staff')
            . ' SET payload = ' . $this->db->quote($this->seal($scope))
            . ' WHERE request_id = ' . $this->requestId . ' AND BINARY payload = '
            . $this->db->quote($this->observedPayload))->execute();
        if ((int) $this->db->getAffectedRows() !== 1) {
            throw new \RuntimeException('The cleanup scope changed concurrently; a new removal attempt is required.');
        }
    }

    private function hasRows(int $userId): bool
    {
        if ($userId === 0) {
            return false;
        }
        foreach (['user_keys', 'devices', 'calendar_key_wraps', 'calendar_grants', 'invitations'] as $name) {
            if ((int) $this->db->setQuery('SELECT COUNT(*) FROM '
                . $this->db->quoteName('#__appointments_' . $name) . ' WHERE user_id = ' . $userId)->loadResult() > 0) {
                return true;
            }
        }
        return (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->db->quoteName('#__appointments_calendars')
            . ' WHERE owner_user_id = ' . $userId)->loadResult() > 0;
    }

    /**
     * Core dispatches onPrivacyCanRemoveData, which captures this scope, before it logs a removal.
     * A logged Core removal without any provenance therefore predates the provenance tables
     * (or ran without this plugin), and its account may already be pseudonymised.
     */
    private function priorCoreRemoval(): bool
    {
        $db = $this->db;
        $id = (string) $this->requestId;
        $messages = $db->setQuery('SELECT ' . $db->quoteName('message') . ' FROM ' . $db->quoteName('#__action_logs')
            . ' WHERE ' . $db->quoteName('extension') . ' = ' . $db->quote('com_privacy.request')
            . ' AND ' . $db->quoteName('message_language_key') . ' = ' . $db->quote('COM_PRIVACY_ACTION_LOG_REMOVE')
            . ' AND (' . $db->quoteName('message') . ' LIKE ' . $db->quote('%"id":"' . $id . '"%')
            . ' OR ' . $db->quoteName('message') . ' LIKE ' . $db->quote('%"id":' . $id . ',%')
            . ' OR ' . $db->quoteName('message') . ' LIKE ' . $db->quote('%"id":' . $id . '}%') . ')')->loadColumn();
        foreach ($messages as $message) {
            $decoded = json_decode((string) $message, true);
            if (is_array($decoded) && ($decoded['action'] ?? '') === 'remove' && (string) ($decoded['id'] ?? '') === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Change of the server key: the stored scope of one request under the new key, or null when it does
     * not open under the old one. The captured address is stored as a keyed digest only, so it is
     * computed again from the address of the request. Where that no longer matches (Core has
     * pseudonymised it), the digest is replaced by one that matches nothing, as it did before.
     */
    public static function rekey(int $requestId, string $payload, ?string $email, KeyProvider $from, KeyProvider $to): ?string
    {
        $aad = 'appointments-privacy-staff:' . $requestId;
        $packed = base64_decode($payload, true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = $packed === false || strlen($packed) <= $size ? false : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($packed, $size), $aad, substr($packed, 0, $size), $from->key('privacy-staff'));
        $scope = $plain === false ? null : json_decode($plain, true, 8);

        if (!is_array($scope) || !is_string($scope['address'] ?? null)) {
            return null;
        }

        $digest = static fn (KeyProvider $keys): string => hash_hmac('sha256', mb_strtolower(trim((string) $email), 'UTF-8'),
            $keys->key('privacy-staff-address'));
        $scope['address'] = $email !== null && hash_equals($digest($from), $scope['address']) ? $digest($to) : bin2hex(random_bytes(32));
        $nonce = random_bytes($size);

        return base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode($scope, JSON_THROW_ON_ERROR), $aad, $nonce, $to->key('privacy-staff')));
    }

    public static function pending(DatabaseInterface $db, int $requestId, bool $required = false): bool
    {
        $service = new self($db, KeyProvider::fromApplication(), $requestId);
        $scope = $service->step(fn (): ?array => $service->read());
        return $scope === null ? $required || $service->priorCoreRemoval()
            : $scope['attempt'] === null || $scope['attempt_pending']
                || !$scope['complete'] || $service->hasRows($scope['user_id']);
    }

    private function read(bool $lock = false): ?array
    {
        $payload = $this->db->setQuery('SELECT payload FROM ' . $this->db->quoteName('#__appointments_privacy_staff')
            . ' WHERE request_id = ' . $this->requestId . ($lock ? ' LOCK IN SHARE MODE' : ''))->loadResult();
        if ($payload === null) {
            $this->observedPayload = null;
            return null;
        }
        $this->observedPayload = (string) $payload;
        $packed = base64_decode((string) $payload, true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = $packed === false || strlen($packed) <= $size ? false
            : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($packed, $size), $this->aad(),
                substr($packed, 0, $size), $this->keys->key('privacy-staff'));
        if ($plain === false) {
            throw new \UnexpectedValueException('Unreadable staff cleanup provenance.');
        }
        $scope = json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($scope) || !is_int($scope['user_id'] ?? null) || $scope['user_id'] < 0
            || !is_string($scope['address'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $scope['address'])
            || !is_bool($scope['complete'] ?? null)
            || (array_key_exists('attempt_pending', $scope) && !is_bool($scope['attempt_pending']))
            || (array_key_exists('attempt', $scope)
                && $scope['attempt'] !== null
                && (!is_string($scope['attempt']) || !preg_match('/^[a-f0-9]{32}$/D', $scope['attempt'])))
            || (!empty($scope['attempt_pending']) && !is_string($scope['attempt'] ?? null))) {
            throw new \UnexpectedValueException('Invalid staff cleanup provenance.');
        }
        return $scope + ['attempt_pending' => false, 'attempt' => null];
    }

    private function seal(array $scope): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode($scope, JSON_THROW_ON_ERROR), $this->aad(), $nonce, $this->keys->key('privacy-staff')));
    }

    private function aad(): string
    {
        return 'appointments-privacy-staff:' . $this->requestId;
    }
}
