<?php
/**
 * @package     Appointments Tests
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyFile;

/**
 * The keys of the test installation for scripts that run without a Joomla application: from the key
 * file that the state table names, or from the site secret while there is no row. Independent of
 * ServerKey on purpose, so a suite does not trust the class it tests.
 */
function appointments_test_keys(): KeyProvider
{
    defined('_JEXEC') || define('_JEXEC', 1);
    $root = defined('JPATH_ROOT') ? JPATH_ROOT : '/var/www/html';

    if (!class_exists('JConfig', false)) {
        require_once $root . '/configuration.php';
    }

    foreach (['KeyProvider', 'ServerKeyException', 'ServerKeyFile'] as $class) {
        if (!class_exists('Advans\\Component\\Appointments\\Administrator\\Helper\\' . $class)) {
            require_once $root . '/administrator/components/com_appointments/src/Helper/' . $class . '.php';
        }
    }

    $config = new JConfig();
    $db = new mysqli($config->host, $config->user, $config->password, $config->db);
    $table = $config->dbprefix . 'appointments_server_key';
    $state = $db->query("SHOW TABLES LIKE '" . addcslashes($table, '_%') . "'")->num_rows === 1
        ? $db->query("SELECT active, team FROM `{$table}` WHERE id = 1")->fetch_assoc() : null;
    $db->close();

    if (!$state) {
        return new KeyProvider((string) $config->secret);
    }

    $file = ServerKeyFile::load(ServerKeyFile::path((string) ($config->appointments_key_file ?? ''), $root . '/administrator'));

    if ($file === null) {
        throw new RuntimeException('The key file of the test installation is missing.');
    }

    return new KeyProvider($file->root($state['active']), $state['team'] === '' ? null : $file->root($state['team']));
}
