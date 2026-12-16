<?php
/**
 * @package     Appointments Component
 * @subpackage  Administrator
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Seals a secret component option (the Jitsi JWT signing secret) for storage in the component
 * parameters.
 *
 * The value is a sodium secretbox (XSalsa20-Poly1305) with a random nonce per value, like the
 * Close API key (CloseKeyCipher). Its key is derived from the server key for this purpose
 * and then for the option name, so a sealed value cannot be moved to another option. The database
 * never holds the secret in clear once it was saved or migrated.
 *
 * A stored value without the prefix is a clear value from a version before sealing: reveal()
 * returns it unchanged, so an installation keeps working until the update or the next save seals
 * it. Opening never throws: another server key, a truncated or forged value all read as "no
 * usable secret", and the operator enters it again.
 *
 * Pure: no Joomla service, no database, testable without a Joomla bootstrap.
 */
final class OptionSecretCipher
{
    /** Longest new secret accepted from the form. A clear value from before sealing is sealed whatever its length. */
    public const MAX_LENGTH = 1024;

    /**
     * The component parameters are stored as JSON in a TEXT column (#__extensions.params): the most
     * bytes it holds. A longer value is refused in strict SQL mode and cut off without it.
     */
    public const PARAMETER_BYTES = 65535;

    private const PREFIX = 'sealed:v1:';

    private string $key;

    public function __construct(KeyProvider $keys)
    {
        $this->key = $keys->key(KeyProvider::PURPOSE_OPTION_SECRET);
    }

    /** Whether a stored value is sealed (else it is empty or a clear value from before sealing). */
    public static function sealed(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX);
    }

    /** Whether the value can be stored: not empty and at most MAX_LENGTH bytes. */
    public static function valid(string $secret): bool
    {
        return $secret !== '' && strlen($secret) <= self::MAX_LENGTH;
    }

    /**
     * @throws \InvalidArgumentException When the option or the secret is unusable. The message never contains the secret.
     */
    public function seal(string $option, string $secret): string
    {
        if ($option === '') {
            throw new \InvalidArgumentException('A sealed secret belongs to an option.');
        }

        if (!self::valid($secret)) {
            throw new \InvalidArgumentException('The secret is empty or too long.');
        }

        return $this->box($option, $secret);
    }

    /**
     * The sealed form of any non-empty secret, without the length bound of new input. Always seals, also a
     * secret that itself looks like a sealed value: for one that was just opened (change of the server key).
     */
    public function box(string $option, string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = $this->subkey($option);

        try {
            return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, $key));
        } finally {
            sodium_memzero($key);
        }
    }

    /** The sealed secret, or null when the value cannot be opened with this server key for this option. */
    public function open(string $option, string $sealed): ?string
    {
        if ($option === '' || !self::sealed($sealed)) {
            return null;
        }

        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);

        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }

        $key = $this->subkey($option);

        try {
            $secret = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        } catch (\SodiumException $e) {
            return null;
        } finally {
            sodium_memzero($key);
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * The usable secret of a stored option value: a sealed value opened (empty when it cannot be
     * opened), a clear value from before sealing unchanged, an empty value empty.
     */
    public function reveal(string $option, string $stored): string
    {
        if (!self::sealed($stored)) {
            return $stored;
        }

        return $this->open($option, $stored) ?? '';
    }

    /**
     * The value to store for an option: a clear value from before sealing sealed, anything else
     * (empty, already sealed) unchanged, whatever the length of the clear value (MAX_LENGTH bounds new
     * input only). Used by the update and by every save of the options.
     */
    public function migrate(string $option, string $stored): string
    {
        if ($option === '') {
            throw new \InvalidArgumentException('A sealed secret belongs to an option.');
        }

        if ($stored === '' || self::sealed($stored)) {
            return $stored;
        }

        return $this->box($option, $stored);
    }

    /**
     * The value to store after a submit of the write-only option field (JwtsecretField): the delete
     * checkbox empties it, a new value replaces it (sealed), an empty submit keeps the stored value,
     * sealing a clear value from before sealing on the way.
     *
     * @throws \InvalidArgumentException When a new value is too long. The message never contains it.
     */
    public function store(string $option, string $submitted, bool $delete, string $stored): string
    {
        if ($delete) {
            return '';
        }

        if ($submitted !== '') {
            return $this->seal($option, $submitted);
        }

        return $this->migrate($option, $stored);
    }

    /**
     * Whether a set of component parameters still fits its column once it is stored as JSON, the way
     * Joomla serializes it. A sealed value is longer than its secret (nonce, tag and Base64, about
     * four thirds), so sealing a long clear value from before sealing can push the parameters past
     * PARAMETER_BYTES; whoever stores a sealed value asks this first and keeps the previous value
     * otherwise. Parameters that cannot be serialized do not fit. $reserve is the number of bytes
     * kept free for what the caller cannot measure yet.
     *
     * @param   array<string, mixed>  $parameters
     */
    public static function fits(array $parameters, int $reserve = 0): bool
    {
        $json = json_encode($parameters);

        return is_string($json) && strlen($json) + max(0, $reserve) <= self::PARAMETER_BYTES;
    }

    /**
     * The value to store for an option when its new value may not fit: $sealed when the parameters
     * fit with it and the reserve, else $stored when they fit with that, else $sealed when the
     * parameters fit with it at all (the previous value would make them larger still), else
     * $stored. The last case fits in no way: the caller refuses the save ({@see self::fits()}).
     *
     * @param   array<string, mixed>  $parameters  The other parameters of the save.
     */
    public static function choose(array $parameters, string $option, string $sealed, string $stored, int $reserve = 0): string
    {
        $fits = static fn (string $value, int $free): bool => self::fits([$option => $value] + $parameters, $free);

        if ($fits($sealed, $reserve)) {
            return $sealed;
        }

        return $fits($stored, $reserve) || !$fits($sealed, 0) ? $stored : $sealed;
    }

    private function subkey(string $option): string
    {
        return sodium_crypto_generichash('com_appointments:option-secret:' . $option, $this->key,
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
