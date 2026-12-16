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
 * Supplies the component's signing keys.
 *
 * Every key is derived from one root: the component's own random server key
 * (ServerKeyFile, Service\ServerKey), or the Joomla site secret on an installation
 * that has not changed to a key of its own yet. It is unique per site, never
 * written to the database and never rendered into a page. One key is derived per purpose, so a key that is
 * used for a signed link can never verify a rate-limit bucket and the two
 * cannot be confused in a later refactor.
 *
 * The class is a pure function of its input: no Joomla service, no database,
 * no clock. It is constructed with the root, not with the application, which
 * is what makes it testable without a Joomla bootstrap.
 *
 * @since  1.0.0
 */
final class KeyProvider
{
    /**
     * Keys the reschedule, cancel and erasure links are signed with.
     */
    public const PURPOSE_SIGNED_LINK = 'signed-link';

    /**
     * Keys the link with which an additional guest removes their own address
     * from a booking. Separate from the invitee's links, so neither kind of
     * link can ever verify as the other.
     */
    public const PURPOSE_GUEST_LINK = 'guest-link';

    /**
     * Keys the rate limiter hashes a visitor's IP address with, so the
     * rate-limit table never holds a readable address.
     */
    public const PURPOSE_RATE_LIMIT = 'rate-limit';

    /**
     * Keys the digest of a token feed credential (FeedToken), so the database
     * holds no usable credential and a row written without the server key
     * matches no token.
     */
    public const PURPOSE_FEED_TOKEN = 'feed-token';

    /**
     * Team calendars, one key per purpose. See
     * `.claude/skills/appointments/references/team-calendars.md`, section
     * "Server keys". They can stay on the former root when the server key changes ($teamRoot).
     */
    public const PURPOSE_TEAM_APP_PASSWORD = 'team-app-password';
    public const PURPOSE_TEAM_DEVICE_KEK = 'team-device-kek';
    public const PURPOSE_TEAM_PASSWORD_KEK = 'team-password-kek';
    public const PURPOSE_TEAM_TIMING = 'team-timing';
    public const PURPOSE_TEAM_ROW_MAC = 'team-row-mac';
    public const PURPOSE_TEAM_UID = 'team-uid';
    public const PURPOSE_TEAM_LOG = 'team-log';
    public const PURPOSE_TEAM_AUTH_BUCKET = 'team-auth-bucket';
    public const PURPOSE_TEAM_INVITATION = 'team-invitation';
    public const PURPOSE_TEAM_ANCHOR = 'team-anchor';
    public const PURPOSE_TEAM_ENVELOPE = 'team-envelope';

    /**
     * Personal data of bookings at rest (encryption), see team-calendars.md,
     * section 5.10. There is deliberately no blind index of e-mail addresses:
     * whoever holds the server key could test known addresses against it.
     */
    public const PURPOSE_BOOKING_DATA = 'booking-data';

    /**
     * Seals the Close API key of an event type (CloseKeyCipher).
     */
    public const PURPOSE_CLOSE_API_KEY = 'close-api-key';

    /**
     * Seals the values of an existing Close lead or contact that a booking's new answers replaced, kept
     * with the transfer record for its review task and note and erased with it.
     */
    public const PURPOSE_CLOSE_CHANGES = 'close-changes';

    /**
     * Seals secret component options such as the Jitsi JWT signing secret (OptionSecretCipher).
     */
    public const PURPOSE_OPTION_SECRET = 'option-secret';

    /** Metadata of a Close delivery record. */
    public const PURPOSE_CLOSE_DELIVERY = 'close-delivery-metadata';

    /** Every purpose of the internet calendars starts with this. */
    private const TEAM_PREFIX = 'team-';

    private string $root;

    private string $teamRoot;

    /**
     * @param   string   $root      The server key, or the Joomla site secret of an installation without one.
     * @param   ?string  $teamRoot  The root of the PURPOSE_TEAM_* keys when it differs: their data is bound to the
     *                              users' passwords and cannot be sealed again without them.
     *
     * @throws  \InvalidArgumentException  When a root is empty.
     */
    public function __construct(#[\SensitiveParameter] string $root, #[\SensitiveParameter] ?string $teamRoot = null)
    {
        if ($root === '' || $teamRoot === '') {
            throw new \InvalidArgumentException('The server key is not configured.');
        }

        $this->root = $root;
        $this->teamRoot = $teamRoot ?? $root;
    }

    /**
     * The keys of this installation. The only place the component gets its root from.
     *
     * @throws  ServerKeyException         When the server key exists but cannot be used.
     * @throws  \InvalidArgumentException  When there is neither a server key nor a site secret.
     */
    public static function fromApplication(): self
    {
        return \Advans\Component\Appointments\Administrator\Service\ServerKey::provider();
    }

    /**
     * The 32 raw bytes of the key for one purpose.
     *
     * @param   string  $purpose  One of the PURPOSE_* constants.
     *
     * @return  string  32 raw bytes.
     *
     * @throws  \InvalidArgumentException  When the purpose is empty.
     */
    public function key(string $purpose): string
    {
        if ($purpose === '') {
            throw new \InvalidArgumentException('A key purpose must not be empty.');
        }

        return hash_hmac('sha256', 'com_appointments:' . $purpose,
            str_starts_with($purpose, self::TEAM_PREFIX) ? $this->teamRoot : $this->root, true);
    }

    /** Never the root: not in a dump, not in a log of variables. */
    public function __debugInfo(): array
    {
        return [];
    }
}
