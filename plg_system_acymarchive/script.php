<?php
/**
 * @package     AcyMailing Archive Translations System Plugin
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined('_JEXEC') or die;

require_once is_file(__DIR__ . '/advansinstaller/load.php')
    ? __DIR__ . '/advansinstaller/load.php'
    : dirname(__DIR__) . '/shared/installer/load.php';

use Advans\Installer\V3\InstallerScript;

class PlgSystemAcymarchiveInstallerScript extends InstallerScript
{
    protected $minimumJoomla = '5.4';
    protected $minimumPhp = '8.1';

    /**
     * Enforce the declared minimum Joomla and PHP versions before any files are copied.
     *
     * @param   string  $type    install|update|discover_install
     * @param   mixed   $parent  The installer parent.
     *
     * @return  bool
     */
    public function preflight($type, $parent)
    {
        return parent::preflight($type, $parent);
    }

    /**
     * Nothing to do after installation or update: the plugin stays disabled after installation, and an
     * update keeps its state and settings. The administrator enables it.
     */
    protected function extensionPostflight(string $type, object $parent): void
    {
    }
}