<?php
/**
 * Installer script for com_appointments.
 *
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined('_JEXEC') or die;

require_once is_file(__DIR__ . '/advansinstaller/load.php')
    ? __DIR__ . '/advansinstaller/load.php'
    : dirname(__DIR__) . '/shared/installer/load.php';

use Joomla\CMS\Factory;
use Advans\Installer\V3\InstallerScript;
use Advans\Installer\V3\SystemCheck;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Asset;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Advans\Component\Appointments\Administrator\Service\Team\EpochAnchor;
use Advans\Component\Appointments\Administrator\Service\Team\TeamServices;

/**
 * Installer script of the component. The component is installed, updated and removed through the
 * package pkg_appointments, which also installs the dashboard module and the plugins, reviews the
 * files of all of them (Appointments Recovery), creates the scheduled tasks and owns the update
 * channel. This script does what only the component itself can do: its requirements, its tables,
 * its data migrations and its permission tree.
 */
class Com_appointmentsInstallerScript extends InstallerScript
{
    protected $minimumJoomla = '5.4';
    protected $minimumPhp = '8.1';

    private bool $hasExistingAppointmentsTables = false;

    /** Whether the existing tables still have the clear-text feed credential columns of up to 1.4. */
    private bool $hasLegacyFeedTokens = false;

    /**
     * Stored templates the update kept although the new default adds placeholders they lack:
     * [purpose, language, event type id (0 = site-wide), missing placeholders] (noteKeptTemplates()).
     *
     * @var list<array{0: string, 1: string, 2: int, 3: list<string>}>
     */
    private array $keptTemplates = [];

    /** The names of the mail templates, as in the template list, for the update message (reportKeptTemplates()). */
    private const PURPOSE_LABELS = [
        'confirmation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CONFIRMATION',
        'pending' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_PENDING',
        'approved' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_APPROVED',
        'reschedule' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_RESCHEDULE',
        'cancellation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CANCELLATION',
        'reminder' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_REMINDER',
        'host_notice' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_HOST_NOTICE',
        'host_approved' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_HOST_APPROVED',
        'host_reschedule' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_HOST_RESCHEDULE',
        'host_cancellation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_HOST_CANCELLATION',
        'host_reminder' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_HOST_REMINDER',
        'erasure_notice' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_ERASURE_NOTICE',
        'guest_confirmation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_CONFIRMATION',
        'guest_pending' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_PENDING',
        'guest_approved' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_APPROVED',
        'guest_reschedule' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_RESCHEDULE',
        'guest_cancellation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_CANCELLATION',
        'guest_reminder' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_GUEST_REMINDER',
        'calendar_booked' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_BOOKED',
        'calendar_approved' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_APPROVED',
        'calendar_rescheduled' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_RESCHEDULED',
        'calendar_cancelled' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_CANCELLED',
        'calendar_reminder' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_REMINDER',
        'calendar_busy' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_BUSY',
        'calendar_busy_moved' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_BUSY_MOVED',
        'calendar_free' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_CALENDAR_FREE',
        'team_device_added' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_DEVICE_ADDED',
        'team_invitation' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_INVITATION',
        'team_invitation_accepted' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_INVITATION_ACCEPTED',
        'team_grant_changed' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_GRANT_CHANGED',
        'team_access_suspended' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_ACCESS_SUSPENDED',
        'team_calendar_deleted' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_CALENDAR_DELETED',
        'team_account_locked' => 'COM_APPOINTMENTS_TEMPLATE_PURPOSE_TEAM_ACCOUNT_LOCKED',
    ];

    /** The #__user_profiles key the dashboard module stores the last visit under (removed on uninstall). */
    private const MODULE_PROFILE_KEY = 'mod_appointments.lastvisit';

    private const APPOINTMENT_TABLES = [
        'server_key',
        'close_delivery',
        'close_limits',
        'close_missed',
        'close_credentials',
        // Unreleased evaluation table; postflight already removes it on update.
        'close',
        'privacy_staff',
        'privacy_cleanup',
        'privacy_outcomes',
        'privacy_review',
        'copy_restore',
        'privacy_scope',
        'eventtype_calendars',
        'auth_failures',
        'teamlog_head',
        'teamlog',
        'invitations',
        'device_calendars',
        'devices',
        'calendar_busy',
        'calendar_changes',
        'calendar_objects',
        'calendar_key_wraps',
        'calendar_grants',
        'calendar_keys',
        'calendars',
        'user_keys',
        'keyring',
        'ratelimit',
        'audit',
        'campaign_totals',
        'campaign_stats',
        'templates',
        'fields',
        'bookings',
        'blocked',
        'eventtypes',
        'hosts',
        'schedule_rules',
        'schedules',
    ];

    private const SCHEDULER_TASK_TYPES = [
        'plg_task_appointments.close',
        'plg_task_appointments.reminders',
        'plg_task_appointments.retention',
        'plg_task_appointments.teamcleanup',
        'plg_task_appointments.teamlog',
        'plg_task_appointments.teaminvitations',
        'plg_task_appointments.teamretention',
    ];

    private const RETAINED_ASSET_NAME = 'com_appointments.retained';

    /**
     * Hard requirement checks before the files are copied.
     *
     * @param   string  $type    install|update|discover_install|uninstall
     * @param   mixed   $parent  The installer parent.
     *
     * @return  bool
     */
    public function preflight($type, $parent)
    {
        if ($type === 'uninstall') {
            return $this->prepareUninstall();
        }

        $language = Factory::getApplication()->getLanguage();
        $language->load('com_appointments', JPATH_ADMINISTRATOR);
        $language->load('com_appointments', __DIR__ . '/administrator', null, true);
        SystemCheck::loadLanguage();

        // The component alone would leave its module and plugins, its file review and its update
        // channel behind: it is installed and updated only by the package, which also takes over an
        // installation of the standalone component of earlier versions.
        if (in_array($type, ['install', 'update'], true) && !$this->installedByPackage()) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_PACKAGE_REQUIRED'), 'error');

            return false;
        }

        if (!parent::preflight($type, $parent)) {
            return false;
        }

        // The component ships its schema for the MySQL/MariaDB driver only, and
        // the booking table relies on a generated column to guarantee that one
        // slot can be held by one booking. On any other database server the
        // tables cannot be created and every query would fail, so refuse the
        // install with a clear message instead of leaving a half-installed
        // component behind. An update keeps whatever driver the existing tables
        // were created on.
        // Bookings are stored encrypted (team-calendars.md, 5.10), so libsodium is
        // required for every installation, not only for the internet calendars.
        if (!\function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') || !\function_exists('sodium_crypto_box_seal')) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_SODIUM_MISSING'), 'error');

            return false;
        }

        if ($type === 'install' || $type === 'discover_install') {
            $db         = Factory::getContainer()->get(DatabaseInterface::class);
            $serverType = method_exists($db, 'getServerType') ? $db->getServerType() : 'mysql';
            $prefix = $db->getPrefix() . 'appointments_';
            foreach ($db->getTableList() as $table) {
                if (str_starts_with($table, $prefix)) {
                    $this->hasExistingAppointmentsTables = true;
                    break;
                }
            }

            if ($serverType !== 'mysql') {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('COM_APPOINTMENTS_INSTALL_UNSUPPORTED_DB', $serverType),
                    'error'
                );

                return false;
            }
        }

        if ($type === 'update') {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $this->createDbQuery($db)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__appointments_eventtypes', 'e'))
                ->leftJoin(
                    $db->quoteName('#__appointments_schedules', 's')
                    . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('e.schedule_id')
                )
                ->where($db->quoteName('s.id') . ' IS NULL');

            if ((int) $db->setQuery($query)->loadResult() > 0) {
                Factory::getApplication()->enqueueMessage(
                    Text::_('COM_APPOINTMENTS_INSTALL_ORPHAN_SCHEDULES'),
                    'error'
                );

                return false;
            }
        }

        if (($type === 'install' || $type === 'discover_install') && !$this->restoreRetainedAssets()) {
            return false;
        }

        // Read before the schema update widens the columns: only tables of a version before
        // 1.5.0 hold clear-text feed credentials, and only those are converted, exactly once.
        // A conversion that failed stays marked as pending and is repeated by the next installation.
        $this->hasLegacyFeedTokens = $type !== 'uninstall' && ($this->feedTokenColumnsAreLegacy() || $this->feedTokenConversionPending());

        return true;
    }

    /**
     * Whether the package pkg_appointments is installing this component right now. Its script
     * reviewed the files of every bundled extension and handed its decisions to this installation.
     */
    private function installedByPackage(): bool
    {
        return class_exists('Pkg_AppointmentsInstallerScript', false)
            && is_callable(['Pkg_AppointmentsInstallerScript', 'installing'])
            && \Pkg_AppointmentsInstallerScript::installing();
    }

    /**
     * Destinations the component writes or removes outside its manifest's file lists. The package
     * names the same destinations in its own review, so they arrive here already decided.
     */
    protected function guardedFiles(string $type, object $parent): array
    {
        $root = JPATH_ADMINISTRATOR . '/components/com_appointments';
        $files = [
            $root . '/com_appointments.xml' => $this->removalCandidate($parent, 'Remove obsolete appointments manifest'),
        ];

        foreach (['en-GB', 'de-DE', 'fr-FR'] as $tag) {
            $files[$root . '/language/' . $tag . '/com_appointments.ini']
                = $parent->getParent()->getPath('source') . '/administrator/language/' . $tag . '/com_appointments.ini';
        }

        if ($type === 'install') {
            foreach (glob($root . '/data/epochs.php*') ?: [] as $file) {
                $files[$file] = $this->removalCandidate($parent, 'Remove obsolete calendar epoch anchor on fresh installation');
            }
        }

        return $files;
    }

    protected function extensionPostflight($type, $parent)
    {
        if ($type !== 'install' && $type !== 'update') {
            return true;
        }

        // Before anything below seals or opens a value.
        $this->ensureServerKey($type);

        // A fresh installation has fresh tables, so an epoch anchor left behind by
        // an earlier installation would close the new calendars and users.
        if ($type === 'install') {
            if ($this->hasExistingAppointmentsTables) {
                $this->migrateLegacyEpochAnchor();
            } else {
                $this->removeEpochAnchor();
            }
        } elseif ($type === 'update') {
            $this->migrateLegacyEpochAnchor();
        }

        // Before the first read of booking rows below (migration of clear rows, templates).
        $this->ensureAttribution();
        $db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
        require_once JPATH_ADMINISTRATOR . '/components/com_appointments/src/Service/Close/Queue.php';
        \Advans\Component\Appointments\Administrator\Service\Close\Queue::install($db);
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_privacy_outcomes')
            . ' (request_id INT UNSIGNED NOT NULL PRIMARY KEY, complete TINYINT NOT NULL DEFAULT 0)'
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_privacy_cleanup')
            . ' (request_id INT UNSIGNED NOT NULL, booking_id INT UNSIGNED NOT NULL,'
            . ' cleanup_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, guest TINYINT NOT NULL, payload TEXT NOT NULL,'
            . ' PRIMARY KEY (request_id, booking_id, cleanup_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        if (!array_key_exists('retry_order', $db->getTableColumns('#__appointments_privacy_cleanup'))) {
            $db->setQuery('ALTER TABLE ' . $db->quoteName('#__appointments_privacy_cleanup')
                . ' ADD COLUMN retry_order BIGINT UNSIGNED NOT NULL DEFAULT 0')->execute();
        }
        $retryIndex = array_filter($db->getTableKeys('#__appointments_privacy_cleanup'),
            static fn (object $key): bool => $key->Key_name === 'idx_privacy_retry');
        if ($retryIndex === []) {
            $db->setQuery('CREATE INDEX idx_privacy_retry ON ' . $db->quoteName('#__appointments_privacy_cleanup')
                . ' (request_id, retry_order, booking_id, cleanup_key)')->execute();
        }
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_privacy_staff')
            . ' (request_id INT UNSIGNED NOT NULL PRIMARY KEY, payload TEXT NOT NULL)'
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $this->ensureCopyRestoreTable();
        $this->seedMailTemplates($parent);
        $this->initialiseLegacyFeedSetting($type);
        $this->encryptExistingBookings($type);
        $this->convertLegacyFeedTokens();
        $this->sealOptionSecrets();
        // Also removes pages an earlier version answered that the strict menu views now refuse.
        $this->cleanPageCache();
        $this->ensureDeviceRemovalMode();
        $this->ensureCancelledVersion();
        $this->ensureFieldMaxLength();
        $this->ensureFieldPrefillKey();

        $app  = Factory::getApplication();
        $lang = $app->getLanguage();
        $lang->load('com_appointments', JPATH_ADMINISTRATOR);
        // The scheduled tasks of the task plugin are created by the package once the plugin is in place.
        $this->removeLegacyManifest();
        $this->ensureTeamGroups();

        // An update only gets a short confirmation; the first installation shows
        // where to find the component and how to begin.
        if ($type === 'update') {
            $manifest = method_exists($parent, 'getManifest') ? $parent->getManifest() : null;
            $version  = $manifest instanceof \SimpleXMLElement ? (string) $manifest->version : '';

            $app->enqueueMessage(
                Text::sprintf('COM_APPOINTMENTS_POSTINSTALL_UPDATED', htmlspecialchars($version)),
                'message'
            );
            $this->reportKeptTemplates();

            return true;
        }

        $box = 'padding:16px 20px;margin:16px 0;border-radius:4px;border-left:4px solid;background:#eff6ff;border-color:#2563eb';

        $message  = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:860px">';
        $message .= '<h2 style="margin-bottom:16px">' . Text::_('COM_APPOINTMENTS_POSTINSTALL_TITLE') . '</h2>';
        $message .= '<div style="' . $box . '">';
        $message .= '<p>' . Text::_('COM_APPOINTMENTS_POSTINSTALL_DESC') . '</p>';
        $message .= '</div>';
        $message .= '<p style="margin-top:12px;color:#6b7280;font-size:13px">' . Text::_('COM_APPOINTMENTS_POSTINSTALL_DOCS') . '</p>';
        $message .= '</div>';

        $app->enqueueMessage($message, 'message');

        return true;
    }

    /**
     * The tables of requests to write calendar copies anew and of privacy matches waiting for a
     * decision (see install.mysql.utf8.sql), also on
     * an update from a version without it. Independent of the schema version on purpose.
     */
    private function ensureCopyRestoreTable(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_copy_restore')
            . ' (`eventtype_id` INT UNSIGNED NOT NULL, `requested_utc` DATETIME NOT NULL,'
            . ' `token` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `after_booking_id` INT UNSIGNED NOT NULL DEFAULT 0,'
            . ' `failed` TINYINT UNSIGNED NOT NULL DEFAULT 0, `passes` TINYINT UNSIGNED NOT NULL DEFAULT 0,'
            . ' PRIMARY KEY (`eventtype_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_privacy_review')
            . ' (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `request_id` INT UNSIGNED NOT NULL, `calendar_id` INT UNSIGNED NOT NULL,'
            . ' `uri` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `created_utc` DATETIME NOT NULL, PRIMARY KEY (`id`),'
            . ' UNIQUE KEY `idx_privacy_review_entry` (`request_id`, `calendar_id`, `uri`), KEY `idx_privacy_review_calendar` (`calendar_id`),'
            . ' FOREIGN KEY (`calendar_id`) REFERENCES ' . $db->quoteName('#__appointments_calendars') . ' (`id`) ON DELETE CASCADE)'
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
    }

    /**
     * The origin of a booking (`attribution`) and the campaign aggregate (`campaign_stats`, see
     * install.mysql.utf8.sql), also on an update from a version without them and on an
     * installation over kept tables. Runs before anything reads the personal fields of a booking
     * (BookingData::readColumns() names the column). Idempotent and independent of the schema
     * version, like ensureDeviceRemovalMode().
     */
    private function ensureAttribution(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $table = $db->replacePrefix('#__appointments_bookings');

        if (\in_array($table, $db->getTableList(), true) && !\array_key_exists('attribution', $db->getTableColumns($table, false))) {
            $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName('attribution')
                . ' MEDIUMTEXT AFTER ' . $db->quoteName('custom_fields'))->execute();
        }

        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_campaign_stats')
            . ' (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `booking_id` INT UNSIGNED DEFAULT NULL, `day` DATE NOT NULL, `eventtype_id` INT UNSIGNED NOT NULL,'
            . " `eventtype_title` VARCHAR(255) NOT NULL DEFAULT '',"
            . " `utm_source` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `utm_medium` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
            . " `utm_campaign` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `referrer_host` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
            . ' `state` TINYINT NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `idx_booking` (`booking_id`), KEY `idx_eventtype_day` (`eventtype_id`, `day`),'
            . ' KEY `idx_day` (`day`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();

        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__appointments_campaign_totals')
            . ' (`day` DATE NOT NULL, `eventtype_id` INT UNSIGNED NOT NULL, `eventtype_title` VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' `utm_source` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', `utm_medium` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\','
            . ' `utm_campaign` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\', `referrer_host` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'\','
            . ' `state` TINYINT NOT NULL, `bookings` INT UNSIGNED NOT NULL DEFAULT 0,'
            . ' PRIMARY KEY (`day`, `eventtype_id`, `utm_source`, `utm_medium`, `utm_campaign`, `referrer_host`, `state`),'
            . ' KEY `idx_eventtype_day` (`eventtype_id`, `day`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();

        // A table of a test build before the release may differ: its own row ID with the booking link,
        // campaign columns that compare exactly, and rows of erased bookings (no booking link), which
        // now belong to the counts.
        $stats = $db->replacePrefix('#__appointments_campaign_stats');
        $columns = $db->getTableColumns($stats, false);

        if (!isset($columns['id'])) {
            $db->setQuery('ALTER TABLE ' . $db->quoteName($stats) . ' DROP PRIMARY KEY, ADD COLUMN ' . $db->quoteName('id')
                . ' INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, MODIFY ' . $db->quoteName('booking_id') . ' INT UNSIGNED DEFAULT NULL,'
                . ' ADD UNIQUE KEY ' . $db->quoteName('idx_booking') . ' (' . $db->quoteName('booking_id') . ')')->execute();
            $columns = $db->getTableColumns($stats, false);
        }

        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'referrer_host'] as $column) {
            if (isset($columns[$column]) && (string) ($columns[$column]->Collation ?? '') !== 'utf8mb4_bin') {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($stats) . ' MODIFY ' . $db->quoteName($column)
                    . " VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''")->execute();
            }
        }

        // Counted and deleted together, or neither: a retry after a failure counts nothing twice.
        $key = implode(', ', $db->quoteName(['day', 'eventtype_id', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer_host']));
        $db->transactionStart();

        try {
            $db->setQuery('INSERT INTO ' . $db->quoteName('#__appointments_campaign_totals') . ' (' . $key . ', ' . implode(', ', $db->quoteName(['eventtype_title', 'state', 'bookings']))
                . ') SELECT ' . $key . ', MAX(' . $db->quoteName('eventtype_title') . '), ' . $db->quoteName('state') . ', COUNT(*) FROM ' . $db->quoteName($stats)
                . ' WHERE ' . $db->quoteName('booking_id') . ' IS NULL GROUP BY ' . $key . ', ' . $db->quoteName('state')
                . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('bookings') . ' = ' . $db->quoteName('bookings') . ' + VALUES(' . $db->quoteName('bookings') . ')')->execute();
            $db->setQuery('DELETE FROM ' . $db->quoteName($stats) . ' WHERE ' . $db->quoteName('booking_id') . ' IS NULL')->execute();
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }
    }

    private function prepareUninstall(): bool
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $params = $this->componentParams($db, 'com_appointments') ?? [];

        if (($params['uninstall_data_action'] ?? '') === 'delete') {
            return true;
        }

        if ($this->hasRetainedComponentAsset($db)) {
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_UNINSTALL_RETAINED_ACL_CONFLICT'), 'error');

            return false;
        }

        // Joomla ignores failures in uninstall(), but honours preflight refusals.
        $this->migrateLegacyEpochAnchor();

        return $this->retainComponentAsset($db);
    }

    public function uninstall($parent)
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $params = $this->componentParams($db, 'com_appointments') ?? [];
        $deleteData = ($params['uninstall_data_action'] ?? '') === 'delete';

        // The module and the plugins are removed by the package. The tasks of the task plugin and
        // the last visits the dashboard module stored belong to the data of the component.
        $query = $this->createDbQuery($db)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__scheduler_tasks'))
            ->whereIn($db->quoteName('type'), self::SCHEDULER_TASK_TYPES, ParameterType::STRING);
        $taskIds = array_map('intval', (array) $db->setQuery($query)->loadColumn());
        $taskTable = Factory::getApplication()->bootComponent('com_scheduler')->getMVCFactory()
            ->createTable('Task', 'Administrator', ['dbo' => $db]);

        if ($taskIds !== [] && !$taskTable) {
            throw new \RuntimeException('The Scheduler task table is unavailable for asset cleanup.');
        }

        foreach ($taskIds as $taskId) {
            if (!$taskTable->delete($taskId)) {
                throw new \RuntimeException('The scheduled task could not be removed through the Scheduler table.');
            }
        }
        $db->setQuery($this->createDbQuery($db)->delete($db->quoteName('#__user_profiles'))
            ->where($db->quoteName('profile_key') . ' = ' . $db->quote(self::MODULE_PROFILE_KEY)))->execute();

        if ($deleteData) {
            foreach (self::APPOINTMENT_TABLES as $table) {
                $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__appointments_' . $table))->execute();
            }
            $this->removeEpochAnchor();
            $this->removeServerKey();
        } else {
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_UNINSTALL_DATA_RETAINED'), 'warning');
        }

        return true;
    }

    private function hasRetainedComponentAsset(DatabaseInterface $db): bool
    {
        $query = $this->createDbQuery($db)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote(self::RETAINED_ASSET_NAME));

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    /**
     * Joomla removes the component's asset subtree during uninstall, including per-event-type ACL.
     * Rename its root so Joomla leaves the subtree intact; preflight restores it on reinstall.
     */
    private function retainComponentAsset(DatabaseInterface $db): bool
    {
        $query = $this->createDbQuery($db)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote('com_appointments'));
        $assetId = (int) $db->setQuery($query)->loadResult();

        if ($assetId === 0) {
            return true;
        }

        $query = $this->createDbQuery($db)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote(self::RETAINED_ASSET_NAME));

        if ((int) $db->setQuery($query)->loadResult() > 0) {
            Factory::getApplication()->enqueueMessage(
                Text::_('COM_APPOINTMENTS_UNINSTALL_RETAINED_ACL_CONFLICT'),
                'error'
            );

            return false;
        }

        $query = $this->createDbQuery($db)
            ->update($db->quoteName('#__assets'))
            ->set($db->quoteName('name') . ' = ' . $db->quote(self::RETAINED_ASSET_NAME))
            ->where($db->quoteName('id') . ' = ' . $assetId);
        $db->setQuery($query)->execute();

        return true;
    }

    /**
     * Restore retained ACL before Joomla finalises a fresh component installation.
     */
    private function restoreRetainedAssets(): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $this->createDbQuery($db)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote(self::RETAINED_ASSET_NAME));
        $assetId = (int) $db->setQuery($query)->loadResult();

        if ($assetId === 0) {
            return true;
        }

        if (!$this->hasExistingAppointmentsTables) {
            $asset = new Asset($db);

            if (!$asset->load($assetId) || !$asset->delete()) {
                throw new \RuntimeException('Retained Appointments permissions could not be removed.');
            }

            return true;
        }

        $query = $this->createDbQuery($db)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote('com_appointments'));

        if ((int) $db->setQuery($query)->loadResult() > 0) {
            Factory::getApplication()->enqueueMessage(
                Text::_('COM_APPOINTMENTS_INSTALL_RETAINED_ACL_CONFLICT'),
                'error'
            );

            return false;
        }

        $query = $this->createDbQuery($db)
            ->update($db->quoteName('#__assets'))
            ->set($db->quoteName('name') . ' = ' . $db->quote('com_appointments'))
            ->where($db->quoteName('id') . ' = ' . $assetId);
        $db->setQuery($query)->execute();

        return true;
    }

    /**
     * The state table of the server key and, on a new installation without kept tables, the key itself.
     * An update and an installation over kept tables never create a key: their data is sealed already, so
     * an administrator changes it in the system check. Without a writable folder the component works with
     * the site secret as before and says so.
     */
    private function ensureServerKey(string $type): void
    {
        // A new installation registers the component's namespace only after this script.
        $source = JPATH_ADMINISTRATOR . '/components/com_appointments/src/';

        foreach (['Helper/KeyProvider', 'Helper/ServerKeyException', 'Helper/ServerKeyFile', 'Service/ServerKey'] as $class) {
            if (!class_exists('\\Advans\\Component\\Appointments\\Administrator\\' . str_replace('/', '\\', $class))) {
                require_once $source . $class . '.php';
            }
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        \Advans\Component\Appointments\Administrator\Service\ServerKey::install($db);

        if ($type !== 'install' || $this->hasExistingAppointmentsTables) {
            return;
        }

        try {
            \Advans\Component\Appointments\Administrator\Service\ServerKey::fromApplication($db)->initialise();
        } catch (\Throwable $e) {
            $app = Factory::getApplication();
            $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_SERVER_KEY_FAILED'), 'warning');
        }
    }

    /** The key file goes with the data it opens, and only with it. */
    private function removeServerKey(): void
    {
        try {
            $removed = \Advans\Component\Appointments\Administrator\Helper\ServerKeyFile::remove(
                \Advans\Component\Appointments\Administrator\Service\ServerKey::fromApplication()->path());
        } catch (\Throwable $e) {
            $removed = false;
        }

        if (!$removed) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_UNINSTALL_SERVER_KEY_NOT_REMOVED'), 'warning');
        }
    }

    /**
     * The replay-protection anchor of the internet calendars belongs to the
     * tables of one installation (team-calendars.md, 5.11).
     */
    private function removeEpochAnchor(): void
    {
        foreach ([$this->epochAnchorPath(), $this->legacyEpochAnchorPath()] as $path) {
            if (!is_file($path) && (glob($path . '.*.tmp') ?: []) === []) {
                continue;
            }

            try {
                $this->withEpochAnchorLocks([$path], function () use ($path): void {
                    foreach (glob($path . '.*.tmp') ?: [] as $temporary) {
                        if (is_file($temporary) && !File::delete($temporary)) {
                            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_ANCHOR_NOT_REMOVED'), 'warning');
                        }
                    }

                    if (is_file($path) && !File::delete($path)) {
                        Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_ANCHOR_NOT_REMOVED'), 'warning');
                    }
                });
            } catch (\Throwable $e) {
                Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_ANCHOR_NOT_REMOVED'), 'warning');
            }
        }
    }

    private function epochAnchorPath(): string
    {
        return JPATH_ADMINISTRATOR . '/components/com_appointments-data/epochs.php';
    }

    private function legacyEpochAnchorPath(): string
    {
        return JPATH_ADMINISTRATOR . '/components/com_appointments/data/epochs.php';
    }

    private function migrateLegacyEpochAnchor(): void
    {
        $source = $this->legacyEpochAnchorPath();

        if (!is_file($source)) {
            return;
        }

        Factory::getApplication()->bootComponent('com_appointments');
        (new EpochAnchor(TeamServices::fromApplication()))->migrateLegacy();
    }

    /**
     * Lock anchor paths in the same order used by migrations to avoid deadlocks.
     *
     * @template T
     *
     * @param   string[]       $paths
     * @param   callable():T   $operation
     *
     * @return  T
     */
    private function withEpochAnchorLocks(array $paths, callable $operation): mixed
    {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);
        $handles = [];

        try {
            foreach ($paths as $path) {
                $folder = dirname($path);

                if (!is_dir($folder) && !Folder::create($folder)) {
                    throw new \RuntimeException('The Appointments epoch anchor folder could not be created.');
                }

                $handle = @fopen($path . '.lock', 'c');

                if ($handle === false || !flock($handle, LOCK_EX)) {
                    if ($handle !== false) {
                        fclose($handle);
                    }

                    throw new \RuntimeException('The Appointments epoch anchor could not be locked.');
                }

                $handles[] = $handle;
            }

            return $operation();
        } finally {
            foreach (array_reverse($handles) as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /**
     * The token feeds are a secret address and are replaced by the team calendars
     * (removed in 2.0.0). A new installation starts with them switched off, an
     * existing installation keeps them on until the operator switches them off.
     * An explicit choice of the operator is never overwritten.
     */
    private function initialiseLegacyFeedSetting(string $type): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $element = 'com_appointments';
        $query = $this->createDbQuery($db)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = :element')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->bind(':element', $element);
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            return;
        }

        $params = json_decode((string) $row->params, true);
        $params = \is_array($params) ? $params : [];

        if (\array_key_exists('legacy_feeds', $params)) {
            return;
        }

        $params['legacy_feeds'] = $type === 'install' ? '0' : '1';
        $json = json_encode($params);
        $id = (int) $row->extension_id;
        $query = $this->createDbQuery($db)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->bind(':params', $json)
            ->bind(':id', $id, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    /**
     * Encrypt the personal fields of existing bookings (team-calendars.md, 5.10)
     * in batches during the installation itself (booking tables are small); what
     * is left after the time budget is finished at the next administrator visit
     * of the component, never depending on the Scheduler.
     * Idempotent, and a no-op until the booking record class exists.
     */
    private function encryptExistingBookings(string $type): void
    {
        $class = '\\Advans\\Component\\Appointments\\Administrator\\Service\\BookingRecords';

        if (!class_exists($class) || !method_exists($class, 'migrate')) {
            return;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $until = microtime(true) + 120;

        try {
            $keys = \Advans\Component\Appointments\Administrator\Helper\KeyProvider::fromApplication();

            // An update starts the time-limited migration window: only while its
            // keyed token is valid may clear text be read and encrypted.
            if ($type === 'update' && method_exists($class, 'begin')) {
                $class::begin($db, $keys);
            }

            while (microtime(true) < $until && $class::migrate($db, $keys, 200) > 0) {
                // Next batch.
            }
        } catch (\Throwable $e) {
            $app = Factory::getApplication();
            $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_BOOKING_ENCRYPTION_PENDING'), 'warning');
        }
    }

    /**
     * Whether the feed credential columns are still the CHAR(64) clear-text columns of up to 1.4.
     * False when the tables do not exist (yet).
     */
    private function feedTokenColumnsAreLegacy(): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            foreach (['#__appointments_eventtypes', '#__appointments_hosts'] as $table) {
                $column = $db->setQuery('SHOW COLUMNS FROM ' . $db->quoteName($table) . ' LIKE ' . $db->quote('feed_token'))->loadAssoc();

                if (\is_array($column) && strtolower((string) ($column['Type'] ?? '')) === 'char(64)') {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Whether an earlier conversion of the clear-text feed credentials did not finish (option
     * `feed_token_conversion` = pending, a hidden field so that saving the options keeps it).
     */
    private function feedTokenConversionPending(): bool
    {
        try {
            $params = $this->componentParams(Factory::getContainer()->get(DatabaseInterface::class), 'com_appointments');
        } catch (\Throwable $e) {
            return false;
        }

        return ($params['feed_token_conversion'] ?? '') === 'pending';
    }

    /**
     * Token feed credentials up to 1.4 were stored in clear text. Replace each with its keyed
     * digest (FeedToken), so the database holds no usable credential; the token in every
     * existing subscription address stays valid. Runs only when the installation found the
     * columns of up to 1.4 (an update, or a new installation over kept tables, whose columns
     * the schema update does not widen), or when such a conversion did not finish: it is marked
     * pending before it starts and done after it succeeded, so a failed conversion is repeated
     * by the next installation of the package, and after it succeeded clear text written into
     * the database is never converted and never authenticates. Until then the affected feeds
     * answer 404.
     */
    private function convertLegacyFeedTokens(): void
    {
        if (!$this->hasLegacyFeedTokens) {
            return;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $mark = function (string $state) use ($db): void {
            $params = $this->componentParams($db, 'com_appointments');

            if ($params !== null) {
                $params['feed_token_conversion'] = $state;
                $this->saveComponentParams($db, 'com_appointments', $params);
            }
        };

        try {
            $mark('pending');
            // A new installation over kept tables does not run the schema update that widens them.
            foreach (['#__appointments_hosts', '#__appointments_eventtypes'] as $table) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' MODIFY ' . $db->quoteName('feed_token') . ' CHAR(67) NOT NULL')->execute();
            }

            // A new installation registers the component's namespace only after this script.
            $source = JPATH_ADMINISTRATOR . '/components/com_appointments/src/';
            $classes = [
                '\\Advans\\Component\\Appointments\\Administrator\\Helper\\KeyProvider' => 'Helper/KeyProvider.php',
                '\\Advans\\Component\\Appointments\\Administrator\\Helper\\FeedToken'   => 'Helper/FeedToken.php',
                '\\Advans\\Component\\Appointments\\Administrator\\Service\\FeedService' => 'Service/FeedService.php',
            ];

            foreach ($classes as $class => $file) {
                if (!class_exists($class)) {
                    require_once $source . $file;
                }
            }

            $keys = \Advans\Component\Appointments\Administrator\Helper\KeyProvider::fromApplication();
            (new \Advans\Component\Appointments\Administrator\Service\FeedService($db, $keys))->convertLegacy();
            $mark('done');
        } catch (\Throwable $e) {
            $app = Factory::getApplication();
            $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_FEED_TOKENS_FAILED'), 'warning');
        }
    }

    /**
     * Up to 1.8 the Jitsi JWT signing secret was stored in clear in the component options (and
     * rendered into the options page). Seal a clear value with a key derived from the server key
     * (OptionSecretCipher), as every save of the options does since. Idempotent: a sealed or empty
     * value stays as it is. Until this succeeded, the clear value keeps working, so a failure never
     * fails the installation; the next save of the options or installation of the package seals it.
     */
    private function sealOptionSecrets(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $params = $this->componentParams($db, 'com_appointments');
            $option = 'conference_jitsi_jwt_secret';

            if ($params === null || !\is_string($params[$option] ?? null) || $params[$option] === '') {
                return;
            }

            // A new installation registers the component's namespace only after this script.
            $source = JPATH_ADMINISTRATOR . '/components/com_appointments/src/';

            foreach (['KeyProvider', 'OptionSecretCipher'] as $class) {
                if (!class_exists('\\Advans\\Component\\Appointments\\Administrator\\Helper\\' . $class)) {
                    require_once $source . 'Helper/' . $class . '.php';
                }
            }

            $cipher = new \Advans\Component\Appointments\Administrator\Helper\OptionSecretCipher(
                \Advans\Component\Appointments\Administrator\Helper\KeyProvider::fromApplication()
            );
            $sealed = $cipher->migrate($option, $params[$option]);

            if ($sealed !== $params[$option]) {
                $params[$option] = $sealed;

                // #__extensions.params is a TEXT column: a value that would no longer fit is never
                // truncated (non-strict SQL mode would do that silently), the operator is told instead.
                if (\strlen((string) json_encode($params)) > 65535) {
                    throw new \LengthException('The sealed option no longer fits the parameter column.');
                }

                $this->saveComponentParams($db, 'com_appointments', $params);
            }
        } catch (\Throwable $e) {
            $app = Factory::getApplication();
            $app->getLanguage()->load('com_appointments', JPATH_ADMINISTRATOR);
            $app->enqueueMessage(Text::_('COM_APPOINTMENTS_INSTALL_OPTION_SECRET_PENDING'), 'warning');
        }
    }

    /**
     * «System - Page Cache» answers a stored page without running the component, so a page that
     * an earlier version let it store (the booking page with a visitor's refused entries, the
     * activation page) would still be served after the update. Empty the site's page cache group;
     * the pages are stored again on demand. A failure never fails the installation.
     */
    private function cleanPageCache(): void
    {
        try {
            $app = Factory::getApplication();
            $cache = Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', [
                'defaultgroup' => 'page',
                'cachebase'    => (string) $app->get('cache_path', JPATH_SITE . '/cache'),
            ]);
            $cache->clean('page');
        } catch (\Throwable $e) {
            // Nothing to do: the page cache expires on its own after the configured cache time.
        }
    }

    /**
     * The setting «When removed or blocked» of each device (see install.mysql.utf8.sql), also on
     * an update from a version without it. Every existing device gets `cleanup`, the behaviour it
     * had so far; the system check then asks to review Outlook devices. Idempotent and
     * independent of the schema version on purpose, so the release number does not matter.
     */
    private function ensureDeviceRemovalMode(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $table = $db->replacePrefix('#__appointments_devices');

        if (!\in_array($table, $db->getTableList(), true)) {
            return;
        }

        if (\array_key_exists('removal_mode', $db->getTableColumns($table, false))) {
            return;
        }

        $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName('removal_mode')
            . " VARCHAR(16) NOT NULL DEFAULT 'cleanup' AFTER " . $db->quoteName('client'))->execute();
    }

    /**
     * The row version a cancellation replaced (`cancelled_version_utc`, see install.mysql.utf8.sql),
     * also on an update from a version without it. Bookings cancelled before stay NULL: their old
     * links keep answering with the refusal they got so far. Idempotent and independent of the
     * schema version, like ensureDeviceRemovalMode().
     */
    private function ensureCancelledVersion(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $table = $db->replacePrefix('#__appointments_bookings');

        if (!\in_array($table, $db->getTableList(), true)
            || \array_key_exists('cancelled_version_utc', $db->getTableColumns($table, false))) {
            return;
        }

        $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName('cancelled_version_utc')
            . ' DATETIME DEFAULT NULL AFTER ' . $db->quoteName('cancel_reason'))->execute();
    }

    /**
     * «Maximum characters» of a custom field (`max_length`, see install.mysql.utf8.sql), also on an
     * update from a version without it. Every existing field gets 0, the limit of its type it had so
     * far. Idempotent and independent of the schema version, like ensureDeviceRemovalMode().
     */
    private function ensureFieldMaxLength(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $table = $db->replacePrefix('#__appointments_fields');

        if (!\in_array($table, $db->getTableList(), true)
            || \array_key_exists('max_length', $db->getTableColumns($table, false))) {
            return;
        }

        $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName('max_length')
            . ' SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER ' . $db->quoteName('options'))->execute();
    }

    /**
     * «Prefill link» of a custom field (`prefill_key`, see install.mysql.utf8.sql), also on an
     * update from a version without it. Every existing field gets '', no prefill value. Idempotent
     * and independent of the schema version, like ensureFieldMaxLength().
     */
    private function ensureFieldPrefillKey(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $table = $db->replacePrefix('#__appointments_fields');

        if (!\in_array($table, $db->getTableList(), true)) {
            return;
        }

        $columns = $db->getTableColumns($table, false);

        if (\array_key_exists('prefill_key', $columns)) {
            return;
        }

        $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName('prefill_key')
            . " VARCHAR(16) NOT NULL DEFAULT ''"
            . (\array_key_exists('max_length', $columns) ? ' AFTER ' . $db->quoteName('max_length') : ''))->execute();
    }

    /**
     * The user groups of the team calendars: one for team members, one for
     * external users, both below the registration group (normally «Registered»)
     * and without any further permission, plus a view level holding both for the
     * «My calendars» menu item. Membership means «may receive calendar grants and
     * must use a second factor»; the role per calendar is in the grants table.
     *
     * Created only when the option `team_create_groups` is not switched off and
     * the configured group is missing. Both groups are added to Joomla's own
     * «enforce multi-factor authentication» list (com_users, forceMFAUserGroups);
     * nothing is ever removed from that list. Uninstalling leaves the groups,
     * because they may hold accounts.
     */
    private function ensureTeamGroups(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $params = $this->componentParams($db, 'com_appointments');

        if ($params === null || (string) ($params['team_create_groups'] ?? '1') === '0') {
            return;
        }

        $users = $this->componentParams($db, 'com_users') ?? [];
        $parent = (int) ($users['new_usertype'] ?? 2) ?: 2;
        $internal = array_values(array_filter(array_map('intval', (array) ($params['team_groups'] ?? []))));
        $external = (int) ($params['external_group'] ?? 0);

        if ($internal === [] || !$this->groupExists($db, $internal[0])) {
            $internal = [$this->findOrCreateGroup($db, $parent, $this->text('COM_APPOINTMENTS_TEAM_GROUP_INTERNAL', 'Internet calendars internal'))];
        }

        if ($external <= 0 || !$this->groupExists($db, $external)) {
            $external = $this->findOrCreateGroup($db, $parent, $this->text('COM_APPOINTMENTS_TEAM_GROUP_EXTERNAL', 'Internet calendars external'));
        }

        $level = (int) ($params['team_viewlevel'] ?? 0);

        if ($level <= 0 || !$this->viewLevelExists($db, $level)) {
            $level = $this->findOrCreateViewLevel($db, $this->text('COM_APPOINTMENTS_TEAM_VIEWLEVEL', 'Internet calendars'), array_merge($internal, [$external]));
        }

        $params['team_groups'] = $internal;
        $params['external_group'] = $external;
        $params['team_viewlevel'] = $level;
        $this->saveComponentParams($db, 'com_appointments', $params);

        $forced = array_values(array_unique(array_map('intval', (array) ($users['forceMFAUserGroups'] ?? []))));
        $missing = array_diff(array_merge($internal, [$external]), $forced);

        if ($missing !== []) {
            $users['forceMFAUserGroups'] = array_map('strval', array_values(array_merge($forced, $missing)));
            $this->saveComponentParams($db, 'com_users', $users);
        }
    }

    private function text(string $key, string $fallback): string
    {
        $text = Text::_($key);

        return $text === $key ? $fallback : $text;
    }

    private function groupExists(DatabaseInterface $db, int $id): bool
    {
        $query = $this->createDbQuery($db)->select('COUNT(*)')->from($db->quoteName('#__usergroups'))
            ->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() === 1;
    }

    private function findOrCreateGroup(DatabaseInterface $db, int $parent, string $title): int
    {
        $query = $this->createDbQuery($db)->select($db->quoteName('id'))->from($db->quoteName('#__usergroups'))
            ->where($db->quoteName('parent_id') . ' = :parent')->where($db->quoteName('title') . ' = :title')
            ->bind(':parent', $parent, ParameterType::INTEGER)->bind(':title', $title);
        $id = (int) $db->setQuery($query)->loadResult();

        if ($id > 0) {
            return $id;
        }

        $table = new \Joomla\CMS\Table\Usergroup($db);

        if (!$table->save(['parent_id' => $parent, 'title' => $title])) {
            throw new \RuntimeException('The team calendar user group could not be created.');
        }

        return (int) $table->id;
    }

    private function viewLevelExists(DatabaseInterface $db, int $id): bool
    {
        $query = $this->createDbQuery($db)->select('COUNT(*)')->from($db->quoteName('#__viewlevels'))
            ->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() === 1;
    }

    /**
     * @param   int[]  $groups
     */
    private function findOrCreateViewLevel(DatabaseInterface $db, string $title, array $groups): int
    {
        $query = $this->createDbQuery($db)->select($db->quoteName('id'))->from($db->quoteName('#__viewlevels'))
            ->where($db->quoteName('title') . ' = :title')->bind(':title', $title);
        $id = (int) $db->setQuery($query)->loadResult();

        if ($id > 0) {
            return $id;
        }

        $table = new \Joomla\CMS\Table\ViewLevel($db);

        if (!$table->save(['title' => $title, 'rules' => json_encode(array_values(array_map('intval', $groups)))])) {
            throw new \RuntimeException('The team calendar access level could not be created.');
        }

        return (int) $table->id;
    }

    /**
     * @return  array<string, mixed>|null  Null when the component is not registered.
     */
    private function componentParams(DatabaseInterface $db, string $element): ?array
    {
        $query = $this->createDbQuery($db)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = :element')->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->bind(':element', $element);
        $raw = $db->setQuery($query)->loadResult();

        if ($raw === null) {
            return null;
        }

        $params = json_decode((string) $raw, true);

        return \is_array($params) ? $params : [];
    }

    /**
     * @param   array<string, mixed>  $params
     */
    private function saveComponentParams(DatabaseInterface $db, string $element, array $params): void
    {
        $json = json_encode($params);
        $query = $this->createDbQuery($db)->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('element') . ' = :element')->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->bind(':params', $json)->bind(':element', $element);
        $db->setQuery($query)->execute();
    }

    /**
     * Earlier versions named the manifest com_appointments.xml. Joomla's database check
     * (System > Maintenance > Database) only reads appointments.xml and otherwise reports
     * the component as not up to date. An update leaves the old file behind, and Joomla
     * could still pick that older manifest when the component is uninstalled, so it is
     * removed once the current manifest is in place.
     */
    private function removeLegacyManifest(): void
    {
        $folder = JPATH_ADMINISTRATOR . '/components/com_appointments';

        if (!is_file($folder . '/appointments.xml') || !is_file($folder . '/com_appointments.xml')) {
            return;
        }

        try {
            File::delete($folder . '/com_appointments.xml');
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_APPOINTMENTS_INSTALL_LEGACY_MANIFEST', 'com_appointments.xml'),
                'warning'
            );
        }
    }

    private function seedMailTemplates($parent): void
    {
        $source = $parent->getParent()->getPath('source');
        require_once JPATH_ADMINISTRATOR . '/components/com_appointments/src/Helper/DefaultTemplates.php';
        require_once JPATH_ADMINISTRATOR . '/components/com_appointments/src/Helper/TemplateUpgrade.php';
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->keptTemplates = [];

        foreach (['en-GB', 'de-DE', 'fr-FR'] as $tag) {
            $file = $source . '/administrator/language/' . $tag . '/com_appointments.ini';
            // Recipient languages must work even without the corresponding Joomla language pack.
            $localLanguage = JPATH_ADMINISTRATOR . '/components/com_appointments/language/' . $tag;
            // The defaults of the installed version, before its copy is replaced: a site-wide template
            // that still holds exactly them follows the new defaults below, an edited one stays.
            $previous = is_file($localLanguage . '/com_appointments.ini')
                ? parse_ini_file($localLanguage . '/com_appointments.ini', false, INI_SCANNER_RAW) : false;
            if (!Folder::create($localLanguage) || !File::copy($file, $localLanguage . '/com_appointments.ini')) {
                throw new \RuntimeException('The appointment notification language could not be installed.');
            }
            $strings = parse_ini_file($file, false, INI_SCANNER_RAW);

            if (!is_array($strings)) {
                throw new \RuntimeException('The appointment template language source is unreadable.');
            }

            $defaults = \Advans\Component\Appointments\Administrator\Helper\DefaultTemplates::class;
            // all() adds the internet calendar mails (TEAM_KEYS) to the booking mails.
            $purposes = method_exists($defaults, 'all') ? $defaults::all() : $defaults::KEYS;

            foreach ($purposes as $purpose => [$subjectKey, $bodyKey]) {
                if (!isset($strings[$subjectKey], $strings[$bodyKey])) {
                    throw new \RuntimeException('A required appointment template translation is missing.');
                }

                $subject = $strings[$subjectKey];
                $body = str_replace('\\n', "\n", $strings[$bodyKey]);

                if (is_array($previous) && isset($previous[$subjectKey], $previous[$bodyKey])) {
                    $oldBody = str_replace('\\n', "\n", (string) $previous[$bodyKey]);
                    $this->followDefault($db, $purpose, $tag, (string) $previous[$subjectKey], $oldBody, $subject, $body);
                    $this->noteKeptTemplates($db, $purpose, $tag,
                        \Advans\Component\Appointments\Administrator\Helper\TemplateUpgrade::addedPair(
                            (string) $previous[$subjectKey], $oldBody, $subject, $body));
                }

                $sql = 'INSERT INTO ' . $db->quoteName('#__appointments_templates')
                    . ' (' . implode(',', $db->quoteName(['eventtype_id', 'purpose', 'language', 'subject', 'body', 'published'])) . ')'
                    . ' VALUES (0,' . $db->quote($purpose) . ',' . $db->quote($tag) . ',' . $db->quote($subject) . ',' . $db->quote($body) . ',1)'
                    . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('id') . ' = ' . $db->quoteName('id');
                $db->setQuery($sql)->execute();
            }
        }
    }

    /**
     * A site-wide default template ($purpose, $tag) that still holds exactly the defaults of the
     * installed version ($oldSubject, $oldBody) gets the defaults of this version. A template the
     * operator changed, in the subject or the body, stays as it is. Compared in PHP, byte for byte:
     * the table's collation would treat a change of case or trailing spaces as equal.
     */
    private function followDefault(DatabaseInterface $db, string $purpose, string $tag, string $oldSubject, string $oldBody,
        string $subject, string $body): void
    {
        if ($oldSubject === $subject && $oldBody === $body) {
            return;
        }

        $query = $this->createDbQuery($db)
            ->select($db->quoteName(['id', 'subject', 'body']))
            ->from($db->quoteName('#__appointments_templates'))
            ->where($db->quoteName('eventtype_id') . ' = 0')
            ->where($db->quoteName('purpose') . ' = ' . $db->quote($purpose))
            ->where($db->quoteName('language') . ' = ' . $db->quote($tag));
        $row = $db->setQuery($query)->loadAssoc();

        if (!$row || \Advans\Component\Appointments\Administrator\Helper\TemplateUpgrade::decide((string) $row['subject'], (string) $row['body'],
            $oldSubject, $oldBody, $subject, $body) !== \Advans\Component\Appointments\Administrator\Helper\TemplateUpgrade::FOLLOW) {
            return;
        }

        $update = $this->createDbQuery($db)
            ->update($db->quoteName('#__appointments_templates'))
            ->set($db->quoteName('subject') . ' = ' . $db->quote($subject))
            ->set($db->quoteName('body') . ' = ' . $db->quote($body))
            ->where($db->quoteName('id') . ' = ' . (int) $row['id']);
        $db->setQuery($update)->execute();
    }

    /**
     * Remembers the stored templates of $purpose in $tag (site-wide and per event type) that this
     * update keeps although the new default adds $added placeholders they lack: a template the
     * operator changed, or one of a single event type. Run after followDefault(), so a template
     * that followed the new default is not reported. extensionPostflight() names them.
     *
     * @param   list<string>  $added
     */
    private function noteKeptTemplates(DatabaseInterface $db, string $purpose, string $tag, array $added): void
    {
        if ($added === []) {
            return;
        }

        $query = $this->createDbQuery($db)
            ->select($db->quoteName(['eventtype_id', 'subject', 'body']))
            ->from($db->quoteName('#__appointments_templates'))
            ->where($db->quoteName('purpose') . ' = ' . $db->quote($purpose))
            ->where($db->quoteName('language') . ' = ' . $db->quote($tag))
            ->order($db->quoteName('eventtype_id'));

        foreach ($db->setQuery($query)->loadAssocList() as $row) {
            $missing = \Advans\Component\Appointments\Administrator\Helper\TemplateUpgrade::missingPair(
                (string) $row['subject'], (string) $row['body'], $added);

            if ($missing !== []) {
                $this->keptTemplates[] = [$purpose, $tag, (int) $row['eventtype_id'], $missing];
            }
        }
    }

    /**
     * The update message about the templates noteKeptTemplates() found: which template (purpose,
     * language, site-wide or event type) lacks which new placeholder. Nothing when there is none.
     */
    private function reportKeptTemplates(): void
    {
        if ($this->keptTemplates === []) {
            return;
        }

        $items = '';

        foreach ($this->keptTemplates as [$purpose, $tag, $eventtype, $missing]) {
            $label = isset(self::PURPOSE_LABELS[$purpose]) ? Text::_(self::PURPOSE_LABELS[$purpose]) : $purpose;
            $scope = $eventtype > 0 ? Text::sprintf('COM_APPOINTMENTS_POSTINSTALL_TEMPLATE_EVENTTYPE', $eventtype)
                : Text::_('COM_APPOINTMENTS_TEMPLATE_SITE_WIDE');
            $items .= '<li>' . htmlspecialchars($label . ' (' . $tag . ', ' . $scope . '): ' . implode(', ', $missing), ENT_QUOTES, 'UTF-8') . '</li>';
        }

        Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_POSTINSTALL_TEMPLATES_KEPT') . '<ul>' . $items . '</ul>', 'warning');
    }

    /**
     * Creates a query object compatible with Joomla 5 (getQuery) and 6 (createQuery).
     */
    private function createDbQuery(DatabaseInterface $db): \Joomla\Database\QueryInterface
    {
        return method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
    }
}
