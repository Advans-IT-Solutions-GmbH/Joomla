<?php
/**
 * @package     Appointments Component
 * @subpackage  Administrator
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Dispatcher;

defined('_JEXEC') or die;

use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Service\ServerKey;
use Joomla\CMS\Dispatcher\ComponentDispatcher;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Language\Text;

/**
 * Administrator dispatcher. Every HTML page of the component loads the layout
 * stylesheet, so neither a long translated page title nor a wide table widens
 * the whole page.
 *
 * @since  1.4.1
 */
class Dispatcher extends ComponentDispatcher
{
    public function dispatch()
    {
        $document = $this->app->getDocument();
        if ($document instanceof HtmlDocument) {
            $assets = $document->getWebAssetManager();
            $assets->getRegistry()->addExtensionRegistryFile('com_appointments');
            $assets->useStyle('com_appointments.admin.layout');
            $this->warnAboutServerKey();
        }

        try {
            parent::dispatch();
        } catch (ServerKeyException $e) {
            throw new \RuntimeException(Text::_($e->getMessage()), 503, $e);
        }
    }

    /**
     * An unusable server key is named on every page of the component, also on those that still open. The
     * system check itself shows it in its list.
     */
    private function warnAboutServerKey(): void
    {
        if (!$this->app->getIdentity()->authorise('core.manage', 'com_appointments')
            || strtolower($this->input->getCmd('view', '')) === 'system') {
            return;
        }

        try {
            ServerKey::provider();
        } catch (ServerKeyException $e) {
            $this->app->enqueueMessage(Text::_($e->getMessage()), 'error');
        } catch (\Throwable $e) {
            // Any other failure is reported where it matters.
        }
    }
}
