<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Controller;

use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Service\ServerKey;
use Advans\Component\Appointments\Administrator\Service\ServerKeyChange;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/**
 * Starts and finishes a change of the server key (ServerKeyChange) from the system check. Both need
 * a POST with the form token, a Super User and a ticked confirmation: the key protects everything the
 * component stores, also from its own administrators.
 *
 * @since  1.12.0
 */
final class ServerkeyController extends BaseController
{
    public function start(): bool
    {
        return $this->change(function (ServerKeyChange $change): void {
            $result = $change->start();
            $this->app->enqueueMessage(Text::sprintf('COM_APPOINTMENTS_SERVER_KEY_STARTED', $result['bookings'], $result['close']));
        });
    }

    public function finish(): bool
    {
        return $this->change(function (ServerKeyChange $change): void {
            $change->finish();
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_SERVER_KEY_FINISHED'));
        });
    }

    /** @param callable(ServerKeyChange): void $work */
    private function change(callable $work): bool
    {
        $this->requireAdmin();
        $this->setRedirect(Route::_('index.php?option=com_appointments&view=system', false));

        if ($this->input->post->getInt('confirm', 0) !== 1) {
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_SERVER_KEY_CONFIRM_MISSING'), 'warning');

            return false;
        }

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $work(new ServerKeyChange($db, ServerKey::fromApplication($db)));

            return true;
        } catch (ServerKeyException $e) {
            // The place is a table name and a row number, never a value.
            $this->app->enqueueMessage(Text::_($e->getMessage()) . ($e->place === '' ? '' : ' (' . $e->place . ')'), 'error');
        } catch (\Throwable $e) {
            // No message of the error: a database error could quote a sealed value.
            Log::add('Appointments: the change of the server key failed (' . \get_class($e) . ').', Log::ERROR, 'com_appointments');
            $this->app->enqueueMessage(Text::_('COM_APPOINTMENTS_SERVER_KEY_ERROR_UNEXPECTED'), 'error');
        }

        return false;
    }

    private function requireAdmin(): void
    {
        if ($this->input->getMethod() !== 'POST' || $this->input->post->get(Session::getFormToken(), '', 'alnum') !== '1') {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }

        if (!$this->app->getIdentity()->authorise('core.admin')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
    }
}
