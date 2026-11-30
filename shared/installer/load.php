<?php
/**
 * @copyright (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Installer\V3;

defined('_JEXEC') or die;

(static function (): void {
    foreach (['RoutingCheck', 'SystemCheck', 'ScheduledTasks', 'Destinations', 'FileGuard', 'State', 'Knowledge', 'Planner', 'InstallerLock', 'InstallerScript', 'PackageChildren'] as $class) {
        if (!class_exists(__NAMESPACE__ . '\\' . $class, false)) {
            require_once __DIR__ . '/' . $class . '.php';
        }
    }

    // Read this copy's data now: the classes may come from another extension's update folder,
    // which Joomla deletes before the next extension of the same request is installed. A
    // runtime of an earlier release loaded first has no register() and keeps its old behaviour.
    if (method_exists(SystemCheck::class, 'register')) {
        SystemCheck::register(__DIR__);
    }
})();
