<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Helper;

use Joomla\CMS\Captcha\Captcha;
use Joomla\CMS\Log\Log;

defined('_JEXEC') or die;

/**
 * The captcha of the public booking form: the one chosen under Global Configuration → Default
 * Captcha, through Joomla's captcha API. The component has no captcha option of its own; with an
 * empty setting the form has no captcha and the booking works as before.
 */
final class BookingCaptcha
{
    /** Name of the posted answer field. */
    public const FIELD = 'captcha';

    /**
     * The configured captcha, or null when none is chosen.
     *
     * @param string $name The Default Captcha setting of the Global Configuration.
     *
     * @throws \RuntimeException when the configured captcha plugin cannot be loaded
     */
    public static function instance(string $name): ?Captcha
    {
        if ($name === '' || $name === '0') {
            return null;
        }

        return Captcha::getInstance($name, ['namespace' => 'com_appointments.booking']);
    }

    /**
     * The widget HTML: null when no captcha is chosen, '' when one is chosen but renders nothing
     * (plugin missing or disabled). The form then says so and the server refuses it.
     */
    public static function display(string $name, string $id): ?string
    {
        try {
            $captcha = self::instance($name);

            if ($captcha === null) {
                return null;
            }

            return (string) $captcha->display(self::FIELD, $id, 'com-appointments-captcha-widget');
        } catch (\Throwable $e) {
            Log::add('Booking captcha could not be displayed (' . get_class($e) . ').', Log::WARNING, 'com_appointments');

            return '';
        }
    }

    /**
     * The scripts and styles of the configured captcha in the head of a booking page without the
     * form (the date-and-time step). The script exchanges the steps in place: the details step it
     * adopts then finds the widget's script already loaded, so a widget that is a custom element
     * (such as Joomla's proof-of-work captcha) starts by itself. The markup is discarded.
     */
    public static function assets(string $name): void
    {
        self::display($name, 'booking-captcha');
    }

    /**
     * Whether the posted answer is valid. Without a configured captcha there is nothing to check;
     * a captcha that cannot load, or a provider that throws, fails closed.
     */
    public static function passed(string $name, string $answer): bool
    {
        try {
            $captcha = self::instance($name);

            return $captcha === null || (bool) $captcha->checkAnswer($answer);
        } catch (\Throwable $e) {
            Log::add('Booking captcha could not be checked (' . get_class($e) . ').', Log::WARNING, 'com_appointments');

            return false;
        }
    }
}
