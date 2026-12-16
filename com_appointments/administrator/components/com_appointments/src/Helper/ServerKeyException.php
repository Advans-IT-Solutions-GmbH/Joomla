<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * The server key cannot be used or changed. The message is a language key that names the problem and
 * the way out, never a path or any part of a key.
 *
 * @since  1.12.0
 */
final class ServerKeyException extends \RuntimeException
{
    public const LOCATION = 'LOCATION';
    public const UNREADABLE = 'UNREADABLE';
    public const DAMAGED = 'DAMAGED';
    public const MISSING = 'MISSING';
    public const WRONG_FILE = 'WRONG_FILE';
    public const STATE_LOST = 'STATE_LOST';
    public const NOT_WRITABLE = 'NOT_WRITABLE';
    public const BUSY = 'BUSY';
    public const NOT_READY = 'NOT_READY';
    public const DATA_UNREADABLE = 'DATA_UNREADABLE';
    public const DEVIATION = 'DEVIATION';

    /** Written out in full for the language check. */
    private const MESSAGES = [
        self::LOCATION => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_LOCATION',
        self::UNREADABLE => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_UNREADABLE',
        self::DAMAGED => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_DAMAGED',
        self::MISSING => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_MISSING',
        self::WRONG_FILE => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_WRONG_FILE',
        self::STATE_LOST => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_STATE_LOST',
        self::NOT_WRITABLE => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_NOT_WRITABLE',
        self::BUSY => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_BUSY',
        self::NOT_READY => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_NOT_READY',
        self::DATA_UNREADABLE => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_DATA_UNREADABLE',
        self::DEVIATION => 'COM_APPOINTMENTS_SERVER_KEY_ERROR_DEVIATION',
    ];

    public function __construct(public readonly string $reason, public readonly string $place = '')
    {
        parent::__construct(self::MESSAGES[$reason], 503);
    }
}
