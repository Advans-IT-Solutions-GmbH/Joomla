<?php
/**
 * Structure tests for the Appointments component: the database schema and the
 * key source files shipped in the installed package.
 */

class StructureTest
{
    private $db;
    private $passed = 0;
    private $failed = 0;
    private $dbPrefix;
    private $admin = '/var/www/html/administrator/components/com_appointments';
    private $site = '/var/www/html/components/com_appointments';

    /**
     * Every table the install schema creates, without the `#__` prefix.
     */
    private const TABLES = [
        'appointments_schedules',
        'appointments_schedule_rules',
        'appointments_hosts',
        'appointments_eventtypes',
        'appointments_blocked',
        'appointments_bookings',
        'appointments_fields',
        'appointments_templates',
        'appointments_audit',
        'appointments_campaign_stats',
        'appointments_campaign_totals',
        'appointments_ratelimit',
        'appointments_keyring',
        'appointments_user_keys',
        'appointments_calendars',
        'appointments_calendar_keys',
        'appointments_calendar_grants',
        'appointments_calendar_key_wraps',
        'appointments_calendar_objects',
        'appointments_calendar_changes',
        'appointments_calendar_busy',
        'appointments_devices',
        'appointments_device_calendars',
        'appointments_invitations',
        'appointments_teamlog',
        'appointments_teamlog_head',
        'appointments_auth_failures',
        'appointments_eventtype_calendars',
        'appointments_copy_restore',
        'appointments_server_key',
        'appointments_privacy_scope',
        'appointments_privacy_review',
    ];

    public function __construct()
    {
        require '/var/www/html/configuration.php';
        $config = new JConfig();
        $this->dbPrefix = $config->dbprefix;
        $this->db = new mysqli($config->host, $config->user, $config->password, $config->db);
    }

    public function run(): bool
    {
        echo "=== Structure Tests ===\n\n";

        $this->test('Uninstall choice defaults to keeping data and is not handled by uninstall SQL', function () {
            $configPath = $this->admin . '/config.xml';
            $manifestPath = $this->admin . '/appointments.xml';
            $config = is_file($configPath) ? simplexml_load_file($configPath) : false;
            $manifest = is_file($manifestPath) ? simplexml_load_file($manifestPath) : false;

            if (!$config || !$manifest) {
                return false;
            }

            $field = $config->xpath('//field[@name="uninstall_data_action"]');

            if (!$field || (string) $field[0]['default'] !== '') {
                return false;
            }

            $options = [];

            foreach ($field[0]->option as $option) {
                $options[] = (string) $option['value'];
            }

            return $options === ['', 'keep', 'delete'] && !isset($manifest->uninstall);
        });

        foreach (self::TABLES as $table) {
            $this->test("Table #__{$table} exists", function () use ($table) {
                $result = $this->db->query("SHOW TABLES LIKE '{$this->dbPrefix}{$table}'");
                return $result && $result->num_rows === 1;
            });
        }

        $this->test('Bookings table carries the generated slot column', function () {
            $result = $this->db->query("SHOW COLUMNS FROM {$this->dbPrefix}appointments_bookings LIKE 'state_active'");
            return $result && $result->num_rows === 1;
        });

        $this->test('One active booking per slot is enforced by a unique index', function () {
            // The concurrency guarantee of this component is a database
            // constraint, not a check in PHP: the second simultaneous insert
            // for the same slot has to fail. A missing index would make that
            // guarantee disappear without any other test noticing.
            $result = $this->db->query("SHOW INDEX FROM {$this->dbPrefix}appointments_bookings WHERE Key_name = 'idx_active_slot'");

            if (!$result) {
                return false;
            }

            $columns = [];

            while ($row = $result->fetch_assoc()) {
                if ((int) $row['Non_unique'] !== 0) {
                    return false;
                }

                $columns[(int) $row['Seq_in_index']] = $row['Column_name'];
            }

            ksort($columns);

            return array_values($columns) === ['eventtype_id', 'start_utc', 'state_active'];
        });

        $this->test('A cancelled booking frees the slot again', function () {
            // Explicit UTC, never the server's default zone: the whole schema
            // stores UTC and a test must not be the one place that guesses.
            $utc = new \DateTimeZone('UTC');
            $reference = new \DateTimeImmutable('now', $utc);
            $now = $reference->format('Y-m-d H:i:s');
            $start = $reference->add(new \DateInterval('P10D'))->format('Y-m-d H:i:s');
            $end = $reference->add(new \DateInterval('P10DT20M'))->format('Y-m-d H:i:s');
            $table = "{$this->dbPrefix}appointments_bookings";

            // mysqli reports a duplicate key as an exception by default, so the
            // refusal is caught here instead of being read from a return value.
            $insert = function (string $uid, int $state) use ($table, $start, $end, $now): bool {
                try {
                    return (bool) $this->db->query(
                        "INSERT INTO {$table} (uid, eventtype_id, host_user_id, start_utc, end_utc, state, created_utc, modified_utc)"
                        . " VALUES ('{$uid}', 9901, 0, '{$start}', '{$end}', {$state}, '{$now}', '{$now}')"
                    );
                } catch (\mysqli_sql_exception $e) {
                    return false;
                }
            };

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9901");

            $firstConfirmed = $insert('structure-test-1', 1);
            // The second confirmed booking for the same slot must be refused.
            $secondRefused = !$insert('structure-test-2', 1);
            // After cancelling the first one, the slot is free again.
            $this->db->query("UPDATE {$table} SET state = 2 WHERE uid = 'structure-test-1'");
            $thirdAccepted = $insert('structure-test-3', 1);

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9901");

            return $firstConfirmed && $secondRefused && $thirdAccepted;
        });

        $this->test('A host has exactly one row, and its feed token is unique', function () {
            // The host row is the serialisation target of the booking
            // transaction: two submissions for one host have to lock the same
            // row. That only holds while the user id is the primary key, so a
            // second row for the same host must be refused. The feed token on
            // the same table is a bearer credential and must be unique too.
            $table = "{$this->dbPrefix}appointments_hosts";
            $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $userId = 990401;
            $tokenA = str_pad('structurehostA', 64, 'a', STR_PAD_LEFT);
            $tokenB = str_pad('structurehostB', 64, 'b', STR_PAD_LEFT);

            $insert = function (int $user, string $token) use ($table, $now): bool {
                try {
                    return (bool) $this->db->query(
                        "INSERT INTO {$table} (user_id, feed_token, created_utc, modified_utc)"
                        . " VALUES ({$user}, '{$token}', '{$now}', '{$now}')"
                    );
                } catch (\mysqli_sql_exception $e) {
                    return false;
                }
            };

            $this->db->query("DELETE FROM {$table} WHERE user_id IN ({$userId}, " . ($userId + 1) . ')');

            $first = $insert($userId, $tokenA);
            // A second row for the same host must not exist.
            $duplicateHostRefused = !$insert($userId, $tokenB);
            // Another host must not be able to carry the same feed token.
            $duplicateTokenRefused = !$insert($userId + 1, $tokenA);
            // A different host with its own token is accepted.
            $secondHostAccepted = $insert($userId + 1, $tokenB);

            $primaryKey = false;
            $result = $this->db->query("SHOW KEYS FROM {$table} WHERE Key_name = 'PRIMARY'");

            if ($result) {
                $columns = [];

                while ($row = $result->fetch_assoc()) {
                    $columns[] = $row['Column_name'];
                }

                $primaryKey = $columns === ['user_id'];
            }

            $this->db->query("DELETE FROM {$table} WHERE user_id IN ({$userId}, " . ($userId + 1) . ')');

            return $first && $duplicateHostRefused && $duplicateTokenRefused
                && $secondHostAccepted && $primaryKey;
        });

        $this->test('A pending booking holds the slot as well', function () {
            // State 0 is slot-holding by design: a request that is waiting for
            // the host's approval must not be overtaken. A regression that
            // generated state_active for confirmed bookings only would pass the
            // test above while letting two people request one slot.
            $utc = new \DateTimeZone('UTC');
            $reference = new \DateTimeImmutable('now', $utc);
            $now = $reference->format('Y-m-d H:i:s');
            $start = $reference->add(new \DateInterval('P15D'))->format('Y-m-d H:i:s');
            $end = $reference->add(new \DateInterval('P15DT20M'))->format('Y-m-d H:i:s');
            $table = "{$this->dbPrefix}appointments_bookings";

            $insert = function (string $uid, int $state) use ($table, $start, $end, $now): bool {
                try {
                    return (bool) $this->db->query(
                        "INSERT INTO {$table} (uid, eventtype_id, host_user_id, start_utc, end_utc, state, created_utc, modified_utc)"
                        . " VALUES ('{$uid}', 9903, 0, '{$start}', '{$end}', {$state}, '{$now}', '{$now}')"
                    );
                } catch (\mysqli_sql_exception $e) {
                    return false;
                }
            };

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9903");

            $pending = $insert('structure-pending-1', 0);
            // A confirmed booking must not overtake a pending request.
            $confirmedRefused = !$insert('structure-pending-2', 1);
            // A second pending request for the same slot is refused too.
            $pendingRefused = !$insert('structure-pending-3', 0);

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9903");

            return $pending && $confirmedRefused && $pendingRefused;
        });

        $this->test('A reschedule moves the booking and keeps its calendar identity', function () {
            // A reschedule updates the row: one UID, one row, a raised sequence.
            // Moving onto a slot another active booking holds has to fail on the
            // same unique index that protects a new booking.
            $utc = new \DateTimeZone('UTC');
            $reference = new \DateTimeImmutable('now', $utc);
            $now = $reference->format('Y-m-d H:i:s');
            $slotA = $reference->add(new \DateInterval('P20D'))->format('Y-m-d H:i:s');
            $slotB = $reference->add(new \DateInterval('P21D'))->format('Y-m-d H:i:s');
            $endB = $reference->add(new \DateInterval('P21DT20M'))->format('Y-m-d H:i:s');
            $table = "{$this->dbPrefix}appointments_bookings";

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9902");

            $insert = function (string $uid, string $start) use ($table, $now): bool {
                $end = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))
                    ->add(new \DateInterval('PT20M'))->format('Y-m-d H:i:s');

                try {
                    return (bool) $this->db->query(
                        "INSERT INTO {$table} (uid, eventtype_id, host_user_id, start_utc, end_utc, state, created_utc, modified_utc)"
                        . " VALUES ('{$uid}', 9902, 0, '{$start}', '{$end}', 1, '{$now}', '{$now}')"
                    );
                } catch (\mysqli_sql_exception $e) {
                    return false;
                }
            };

            $move = function (string $uid, string $start, string $end) use ($table): bool {
                try {
                    return (bool) $this->db->query(
                        "UPDATE {$table} SET start_utc = '{$start}', end_utc = '{$end}',"
                        . " sequence = sequence + 1 WHERE uid = '{$uid}'"
                    );
                } catch (\mysqli_sql_exception $e) {
                    return false;
                }
            };

            $first = $insert('structure-move-1', $slotA);
            $blocker = $insert('structure-move-2', $slotB);
            // Slot B is taken, so the move has to be refused.
            $refused = !$move('structure-move-1', $slotB, $endB);

            // Free slot B again, then the same move has to succeed.
            $this->db->query("UPDATE {$table} SET state = 2 WHERE uid = 'structure-move-2'");
            $moved = $move('structure-move-1', $slotB, $endB);

            $result = $this->db->query(
                "SELECT COUNT(*) AS rows_for_uid, MAX(sequence) AS seq, MAX(start_utc) AS start_utc"
                . " FROM {$table} WHERE uid = 'structure-move-1'"
            );
            $row = $result ? $result->fetch_assoc() : null;

            $this->db->query("DELETE FROM {$table} WHERE eventtype_id = 9902");

            return $first && $blocker && $refused && $moved && $row
                && (int) $row['rows_for_uid'] === 1
                && (int) $row['seq'] === 1
                && $row['start_utc'] === $slotB;
        });

        $this->test('The audit table holds no data of an invitee', function () {
            // Deletion evidence must never become a second copy of the data it
            // documents, so the exact column set is pinned here: an added
            // column fails this test. `actor_user_id` is the one operator
            // identifier the table keeps, for the admin path only.
            $result = $this->db->query("SHOW COLUMNS FROM {$this->dbPrefix}appointments_audit");

            if (!$result) {
                return false;
            }

            $columns = [];

            while ($row = $result->fetch_assoc()) {
                $columns[] = $row['Field'];
            }

            sort($columns);
            $expected = ['action', 'actor_user_id', 'booking_id', 'id', 'occurred_utc', 'path'];

            return $columns === $expected;
        });

        $this->test('A schedule rule is either weekly or date-specific', function () {
            // The same table carries both shapes: a weekly row has a weekday
            // and no date, a date-specific row has a date and no weekday. Both
            // columns are therefore nullable, and a schema change that made
            // either of them NOT NULL would break one of the two shapes.
            $rules = "{$this->dbPrefix}appointments_schedule_rules";
            $schedules = "{$this->dbPrefix}appointments_schedules";
            $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

            $this->db->query("DELETE FROM {$schedules} WHERE title = 'structure-fixture'");
            $this->db->query(
                "INSERT INTO {$schedules} (title, timezone, owner_user_id, published, created_utc, modified_utc)"
                . " VALUES ('structure-fixture', 'Europe/Zurich', 0, 1, '{$now}', '{$now}')"
            );
            $scheduleId = (int) $this->db->insert_id;

            try {
                $weekly = $this->db->query(
                    "INSERT INTO {$rules} (schedule_id, weekday, specific_date, start_time, end_time)"
                    . " VALUES ({$scheduleId}, 2, NULL, '10:00:00', '12:00:00')"
                );
                $override = $this->db->query(
                    "INSERT INTO {$rules} (schedule_id, weekday, specific_date, start_time, end_time, is_unavailable)"
                    . " VALUES ({$scheduleId}, NULL, '2026-12-24', '00:00:00', '00:00:00', 1)"
                );

                $result = $this->db->query(
                    "SELECT COUNT(*) AS total, SUM(is_unavailable) AS closed FROM {$rules}"
                    . " WHERE schedule_id = {$scheduleId}"
                );
                $row = $result ? $result->fetch_assoc() : null;

                $stored = $row && (int) $row['total'] === 2 && (int) $row['closed'] === 1;
            } finally {
                $this->db->query("DELETE FROM {$rules} WHERE schedule_id = {$scheduleId}");
                $this->db->query("DELETE FROM {$schedules} WHERE id = {$scheduleId}");
            }

            return $weekly && $override && $stored;
        });

        $this->testScheduleReferences();
        $this->testScheduleMigration();
        $this->testDisplayColumns();
        $this->testNameColumns();

        $files = [
            'Administrator provider'  => $this->admin . '/services/provider.php',
            'Component class'         => $this->admin . '/src/Extension/AppointmentsComponent.php',
            'KeyProvider helper'      => $this->admin . '/src/Helper/KeyProvider.php',
            'AvailabilityWindow'      => $this->admin . '/src/Helper/AvailabilityWindow.php',
            'ScheduleResolver'        => $this->admin . '/src/Helper/ScheduleResolver.php',
            'SlotEngine'              => $this->admin . '/src/Helper/SlotEngine.php',
            'SlotRules'               => $this->admin . '/src/Helper/SlotRules.php',
            'Schedule table'          => $this->admin . '/src/Table/ScheduleTable.php',
            'Blocked table'           => $this->admin . '/src/Table/BlockedTable.php',
            'Schedule form'           => $this->admin . '/forms/schedule.xml',
            'Schedule rule form'      => $this->admin . '/forms/schedulerule.xml',
            'Schedule override form'  => $this->admin . '/forms/scheduleoverride.xml',
            'Blocked period form'     => $this->admin . '/forms/blockedperiod.xml',
            'Schedules layout'        => $this->admin . '/tmpl/schedules/default.php',
            'Schedule layout'         => $this->admin . '/tmpl/schedule/edit.php',
            'Blocked periods layout'  => $this->admin . '/tmpl/blockeds/default.php',
            'Blocked period layout'   => $this->admin . '/tmpl/blocked/edit.php',
            'Dashboard view'          => $this->admin . '/src/View/Dashboard/HtmlView.php',
            'Dashboard layout'        => $this->admin . '/tmpl/dashboard/default.php',
            'Install SQL'             => $this->admin . '/sql/install.mysql.utf8.sql',
            'Schema migration'        => $this->admin . '/sql/updates/mysql/1.0.0.sql',
            'Display migration'       => $this->admin . '/sql/updates/mysql/1.3.0.sql',
            'Team calendar migration' => $this->admin . '/sql/updates/mysql/1.4.0.sql',
            'Feed digest migration'   => $this->admin . '/sql/updates/mysql/1.5.0.sql',
            'Access rules'            => $this->admin . '/access.xml',
            'Administrator LICENSE'   => $this->admin . '/LICENSE.txt',
            'Site provider'           => $this->site . '/services/provider.php',
            'Site event type list'    => $this->site . '/src/View/Eventtypes/HtmlView.php',
            'Site layout'             => $this->site . '/tmpl/eventtypes/default.php',
            'Booking page layout'     => $this->site . '/tmpl/eventtype/default.php',
            'Date and time layout'    => $this->site . '/tmpl/eventtype/default_picker.php',
            'Details layout'          => $this->site . '/tmpl/eventtype/default_details.php',
            'Logo column layout'      => $this->site . '/tmpl/eventtype/default_info_logo.php',
            'Person column layout'    => $this->site . '/tmpl/eventtype/default_info_person.php',
            'Event details layout'    => $this->site . '/tmpl/eventtype/default_info_event.php',
            'Confirmation layout'     => $this->site . '/tmpl/booking/default.php',
            'Site LICENSE'            => $this->site . '/LICENSE.txt',
        ];

        foreach ($files as $label => $path) {
            $this->test("{$label} is installed", function () use ($path) {
                return file_exists($path);
            });
        }

        $this->testCalendarFields();

        // An unwrapped table widens the whole administrator page on a phone; inside
        // .table-responsive it scrolls on its own.
        $tables = 0;
        foreach (glob($this->admin . '/tmpl/*/*.php') as $layout) {
            $source = (string) file_get_contents($layout);
            if (!preg_match('/<table\b/', $source)) {
                continue;
            }
            $tables += preg_match_all('/<table\b/', $source);
            $this->test('Every table in ' . basename(dirname($layout)) . '/' . basename($layout) . ' sits in .table-responsive', function () use ($source) {
                return preg_match_all('/<table\b/', $source)
                    === preg_match_all('/<div class="table-responsive">\s*<table\b/', $source);
            });
        }
        $this->test('Administrator tables were checked', function () use ($tables) {
            return $tables >= 14;
        });

        // Atum keeps the page title on one line and lets neither the header nor the main column
        // shrink, so a long title or a wide table widened the whole administrator page.
        $this->test('Administrator layout stylesheet lets the title wrap and the main column shrink', function () {
            $css = (string) @file_get_contents('/var/www/html/media/com_appointments/css/admin-layout.css');
            $assets = json_decode((string) @file_get_contents('/var/www/html/media/com_appointments/joomla.asset.json'), true);
            $names = array_column($assets['assets'] ?? [], 'uri', 'name');
            $dispatcher = (string) @file_get_contents($this->admin . '/src/Dispatcher/Dispatcher.php');

            return preg_match('/\.header-title\s*,[^{]*\.header-title\s*>\s*\.d-flex\s*,[^{]*\.container-title\s*\{[^}]*min-inline-size:\s*0/', $css)
                // Atum sets `.header .page-title` to nowrap with an ellipsis and loads after this file,
                // so the rule needs a higher specificity, not just the same one.
                && preg_match('/\.header\s+\.header-title\s+\.page-title\s*\{[^}]*white-space:\s*normal[^}]*text-overflow:\s*clip/', $css)
                && preg_match('/@media\s*\(width\s*<=\s*575\.98px\)\s*\{[^}]*\.header-title\s*\{[^}]*padding-inline-end/', $css)
                && preg_match('/\.container-main\s*\{[^}]*min-inline-size:\s*0/', $css)
                && ($names['com_appointments.admin.layout'] ?? '') === 'com_appointments/admin-layout.css'
                && str_contains($dispatcher, "useStyle('com_appointments.admin.layout')");
        });

        $this->test('Booking details wrap unbroken calendar identifiers and submitted values', function () {
            $layout = (string) file_get_contents($this->admin . '/tmpl/booking/default.php');
            $css = (string) file_get_contents('/var/www/html/media/com_appointments/css/admin-layout.css');

            return str_contains($layout, '<dl class="row com-appointments-booking-details">')
                && preg_match('/\.com-appointments-booking-details\s*>\s*dd\s*\{[^}]*overflow-wrap:\s*anywhere/', $css);
        });

        $this->testDeviceRemovalMigration();
        $this->testCancelledVersionMigration();

        echo "\n=== Structure Test Summary ===\n";
        echo "Passed: {$this->passed}, Failed: {$this->failed}\n";
        return $this->failed === 0;
    }

    private function connection(): \mysqli
    {
        $config = new \JConfig();
        $db = new \mysqli($config->host, $config->user, $config->password, $config->db);
        $db->query('SET SESSION innodb_lock_wait_timeout = 5');

        return $db;
    }

    private function refused(callable $operation, int $code): bool
    {
        try {
            $operation();
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() === $code) {
                return true;
            }

            throw $e;
        }

        return false;
    }

    private function waiting(\mysqli $db): bool
    {
        $read = [$db];
        $error = [$db];
        $reject = [];

        return \mysqli::poll($read, $error, $reject, 0, 200000) === 0;
    }

    private function testScheduleReferences(): void
    {
        $schedules = "{$this->dbPrefix}appointments_schedules";
        $events = "{$this->dbPrefix}appointments_eventtypes";
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->db->query(
            "INSERT INTO {$schedules} (title, created_utc, modified_utc)"
            . " VALUES ('structure-reference', '{$now}', '{$now}')"
        );
        $scheduleId = (int) $this->db->insert_id;
        $insert = "INSERT INTO {$events} (title, alias, schedule_id, feed_token, created_utc, modified_utc)"
            . " VALUES ('structure-reference', 'structure-reference', {$scheduleId},"
            . " '" . str_repeat('c', 64) . "', '{$now}', '{$now}')";

        try {
            $this->test('Event types require an explicit existing schedule', function () use ($events, $insert, $scheduleId) {
                $column = $this->db->query("SHOW COLUMNS FROM {$events} LIKE 'schedule_id'")->fetch_assoc();
                $zeroRefused = $this->refused(
                    fn () => $this->db->query(str_replace(", {$scheduleId},", ', 0,', $insert)),
                    1452
                );

                return $column['Null'] === 'NO' && $column['Default'] === null && $zeroRefused;
            });

            $this->test('An assignment committed first prevents concurrent deletion', function () use ($schedules, $events, $insert, $scheduleId) {
                $other = $this->connection();

                try {
                    $this->db->begin_transaction();
                    $this->db->query($insert);
                    $other->query("DELETE FROM {$schedules} WHERE id = {$scheduleId}", MYSQLI_ASYNC);
                    $waited = $this->waiting($other);
                    $this->db->commit();
                    $refused = $this->refused(fn () => $other->reap_async_query(), 1451);
                    $present = $this->db->query("SELECT id FROM {$schedules} WHERE id = {$scheduleId}")->num_rows === 1;

                    return $waited && $refused && $present;
                } finally {
                    $this->db->rollback();
                    $other->close();
                    $this->db->query("DELETE FROM {$events} WHERE schedule_id = {$scheduleId}");
                }
            });

            foreach (['insert', 'reassignment'] as $operation) {
                $this->test("Deletion committed first refuses a waiting {$operation}", function () use ($schedules, $events, $insert, $scheduleId, $operation) {
                    $other = $this->connection();
                    $this->db->query(
                        "INSERT INTO {$schedules} (title, created_utc, modified_utc)"
                        . " SELECT title, created_utc, modified_utc FROM {$schedules} WHERE id = {$scheduleId}"
                    );
                    $deletedId = (int) $this->db->insert_id;

                    try {
                        if ($operation === 'reassignment') {
                            $this->db->query($insert);
                            $sql = "UPDATE {$events} SET schedule_id = {$deletedId} WHERE schedule_id = {$scheduleId}";
                        } else {
                            $sql = str_replace(", {$scheduleId},", ", {$deletedId},", $insert);
                        }

                        $this->db->begin_transaction();
                        $this->db->query("SELECT id FROM {$schedules} WHERE id = {$deletedId} FOR UPDATE");
                        $this->db->query("DELETE FROM {$schedules} WHERE id = {$deletedId}");
                        $other->query($sql, MYSQLI_ASYNC);
                        $waited = $this->waiting($other);
                        $this->db->commit();
                        $refused = $this->refused(fn () => $other->reap_async_query(), 1452);
                        $orphans = $this->db->query(
                            "SELECT id FROM {$events} WHERE schedule_id = {$deletedId}"
                        )->num_rows;

                        return $waited && $refused && $orphans === 0;
                    } finally {
                        $this->db->rollback();
                        $other->close();
                        $this->db->query("DELETE FROM {$events} WHERE schedule_id IN ({$scheduleId}, {$deletedId})");
                        $this->db->query("DELETE FROM {$schedules} WHERE id = {$deletedId}");
                    }
                });
            }
        } finally {
            $this->db->query("DELETE FROM {$events} WHERE schedule_id = {$scheduleId}");
            $this->db->query("DELETE FROM {$schedules} WHERE id = {$scheduleId}");
        }
    }

    private function testScheduleMigration(): void
    {
        $schedules = "{$this->dbPrefix}appointments_upgrade_test_schedules";
        $events = "{$this->dbPrefix}appointments_upgrade_test_eventtypes";
        $migration = file_get_contents($this->admin . '/sql/updates/mysql/1.0.0.sql');

        if ($migration === false) {
            $this->test('Schema migration can be read', static fn () => false);

            return;
        }

        $sql = str_replace(
            '#__appointments_',
            $this->dbPrefix . 'appointments_upgrade_test_',
            preg_replace('/^--.*$/m', '', $migration)
        );

        foreach ([false, true] as $orphaned) {
            $this->test(
                $orphaned ? 'Legacy orphan references prevent migration without data loss' : 'Legacy schema migration preserves valid event types and enforces references',
                function () use ($schedules, $events, $sql, $orphaned) {
                    try {
                        // CREATE LIKE deliberately does not copy foreign keys.
                        $this->db->query("CREATE TABLE {$schedules} LIKE {$this->dbPrefix}appointments_schedules");
                        $this->db->query("CREATE TABLE {$events} LIKE {$this->dbPrefix}appointments_eventtypes");
                        $this->db->query("ALTER TABLE {$events} ALTER COLUMN schedule_id SET DEFAULT 0");
                        $this->db->query(
                            "INSERT INTO {$schedules} (id, title, created_utc, modified_utc)"
                            . " VALUES (1, 'legacy-reference', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
                        );
                        $scheduleId = $orphaned ? 0 : 1;
                        $this->db->query(
                            "INSERT INTO {$events} (id, alias, schedule_id, feed_token, created_utc, modified_utc)"
                            . " VALUES (1, 'legacy-reference', {$scheduleId}, '" . str_repeat('d', 64)
                            . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
                        );

                        if ($orphaned) {
                            $enforced = $this->refused(fn () => $this->db->query($sql), 1452);
                        } else {
                            $this->db->query($sql);
                            $enforced = $this->refused(
                                fn () => $this->db->query("DELETE FROM {$schedules} WHERE id = 1"),
                                1451
                            );
                        }

                        $row = $this->db->query("SELECT id, schedule_id FROM {$events}")->fetch_assoc();

                        return $enforced && (int) $row['id'] === 1 && (int) $row['schedule_id'] === $scheduleId;
                    } finally {
                        $this->db->query("DROP TABLE IF EXISTS {$events}");
                        $this->db->query("DROP TABLE IF EXISTS {$schedules}");
                    }
                }
            );
        }
    }

    /**
     * Every calendar field in the component, checked for the two defaults of
     * Joomla's calendar field that are traps rather than conveniences.
     *
     * - **No translated submit format.** With `translateformat="true"` the
     *   field submits the active language's `DATE_FORMAT_FILTER_DATETIME`, so
     *   the same form sends 2026-06-02 14:00:00 in English and 02.06.2026
     *   14:00:00 in German. Code that has to read the submitted text before
     *   Joomla converts it, to refuse an impossible date or a local time the
     *   clock change skips, cannot do that against a format that changes with
     *   the reader.
     * - **An explicit filter.** When the attribute is missing, the field
     *   defaults its *display* filter to `user_utc` while its output filter
     *   stays unset, so a stored bare date is converted on the way out and not
     *   on the way back in. For an operator west of UTC that moves the date one
     *   day earlier on every round trip.
     *
     * The test covers the forms as a set rather than the two fields this stage
     * happens to have, so a field added later is covered without anybody
     * remembering this.
     */
    /**
     * The information column of the booking page: the installed table carries its six
     * columns with the documented defaults, and the 1.3.0 migration adds them to a table of
     * the previous version, where every existing event type gets the company-logo layout
     * with the title in the card.
     */
    private function testDisplayColumns(): void
    {
        $expected = [
            'info_layout' => ['varchar(16)', 'logo'],
            'info_logo'   => ['varchar(2048)', ''],
            'info_photo'  => ['varchar(2048)', ''],
            'info_name'   => ['varchar(255)', ''],
            'info_role'   => ['varchar(255)', ''],
            'info_title'  => ['varchar(16)', 'card'],
        ];
        $columns = function (string $table): array {
            $found = [];
            $result = $this->db->query("SHOW COLUMNS FROM {$table} WHERE Field LIKE 'info\\_%'");

            while ($result && ($row = $result->fetch_assoc())) {
                $found[$row['Field']] = [strtolower($row['Type']), (string) $row['Default'], $row['Null']];
            }

            return $found;
        };
        $matches = static function (array $found) use ($expected): bool {
            foreach ($expected as $name => [$type, $default]) {
                // MariaDB reports a string default with its quotes, MySQL without.
                if (!isset($found[$name]) || $found[$name][0] !== $type || trim($found[$name][1], "'") !== $default || $found[$name][2] !== 'NO') {
                    return false;
                }
            }

            return count($found) === count($expected);
        };

        $this->test('Event types carry the information-column settings with their defaults', function () use ($columns, $matches) {
            return $matches($columns("{$this->dbPrefix}appointments_eventtypes"));
        });

        $migration = file_get_contents($this->admin . '/sql/updates/mysql/1.3.0.sql');
        $events = "{$this->dbPrefix}appointments_upgrade_test_eventtypes";

        $this->test('Display migration adds the columns and keeps existing event types on the logo layout', function () use ($migration, $events, $columns, $matches, $expected) {
            if ($migration === false) {
                return false;
            }

            try {
                $this->db->query("DROP TABLE IF EXISTS {$events}");
                // CREATE LIKE deliberately does not copy foreign keys.
                $this->db->query("CREATE TABLE {$events} LIKE {$this->dbPrefix}appointments_eventtypes");

                foreach (array_keys($expected) as $column) {
                    $this->db->query("ALTER TABLE {$events} DROP COLUMN {$column}");
                }

                $this->db->query(
                    "INSERT INTO {$events} (id, alias, schedule_id, feed_token, created_utc, modified_utc)"
                    . " VALUES (1, 'legacy-display', 1, '" . str_repeat('e', 64) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
                );
                $sql = str_replace('#__appointments_', $this->dbPrefix . 'appointments_upgrade_test_', preg_replace('/^--.*$/m', '', $migration));

                foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                    // The same file also migrates other tables; this test covers the event types.
                    if (str_contains($statement, $events)) {
                        $this->db->query($statement);
                    }
                }

                $row = $this->db->query("SELECT info_layout, info_logo, info_name, info_title FROM {$events} WHERE id = 1")->fetch_assoc();

                return $matches($columns($events)) && $row['info_layout'] === 'logo' && $row['info_logo'] === '' && $row['info_name'] === '' && $row['info_title'] === 'card';
            } finally {
                $this->db->query("DROP TABLE IF EXISTS {$events}");
            }
        });
    }

    /**
     * First and last name: the installed bookings table carries both nullable columns after
     * invitee_name, and the 1.3.0 migration adds them to a table of the previous version and
     * derives them from the stored full name without changing it. Anonymised rows stay NULL,
     * and running the derivation again changes nothing.
     */
    private function testNameColumns(): void
    {
        $columns = function (string $table): array {
            $found = [];
            $result = $this->db->query("SHOW COLUMNS FROM {$table} WHERE Field LIKE 'invitee\\_%name'");

            while ($result && ($row = $result->fetch_assoc())) {
                // MariaDB may report a NULL default as the text NULL.
                $found[] = [$row['Field'], strtolower($row['Type']), $row['Null'], strtoupper((string) $row['Default']) === 'NULL' ? null : $row['Default']];
            }

            return $found;
        };
        // Text types since 1.4.0, because the values are stored encrypted.
        $expected = [
            ['invitee_name', 'text', 'YES', null],
            ['invitee_first_name', 'text', 'YES', null],
            ['invitee_last_name', 'text', 'YES', null],
        ];
        // What the 1.3.0 migration alone adds to a table of the previous version;
        // 1.4.0 then turns all three columns into text for encrypted values.
        $afterNameMigration = [
            ['invitee_name', 'varchar(255)', 'YES', null],
            ['invitee_first_name', 'varchar(255)', 'YES', null],
            ['invitee_last_name', 'varchar(255)', 'YES', null],
        ];

        $this->test('Bookings carry first and last name after the full name', function () use ($columns, $expected) {
            return $columns("{$this->dbPrefix}appointments_bookings") === $expected;
        });
        $this->test('Bookings carry the nullable proof of consent', function () {
            $found = [];
            $result = $this->db->query("SHOW COLUMNS FROM {$this->dbPrefix}appointments_bookings WHERE Field LIKE 'consent\\_%'");
            while ($result && ($row = $result->fetch_assoc())) {
                $found[] = [$row['Field'], strtolower($row['Type']), $row['Null']];
            }

            return $found === [['consent_utc', 'datetime', 'YES'], ['consent_version', 'char(64)', 'YES']];
        });

        $migration = file_get_contents($this->admin . '/sql/updates/mysql/1.3.0.sql');
        $bookings = "{$this->dbPrefix}appointments_upgrade_test_bookings";

        $this->test('Name migration splits existing full names without data loss and keeps anonymised rows empty', function () use ($migration, $bookings, $columns, $afterNameMigration) {
            if ($migration === false) {
                return false;
            }

            try {
                $this->db->query("DROP TABLE IF EXISTS {$bookings}");
                $this->db->query("CREATE TABLE {$bookings} LIKE {$this->dbPrefix}appointments_bookings");
                $this->db->query("ALTER TABLE {$bookings} DROP COLUMN invitee_first_name");
                $this->db->query("ALTER TABLE {$bookings} DROP COLUMN invitee_last_name");
                $this->db->query("ALTER TABLE {$bookings} DROP COLUMN consent_utc");
                $this->db->query("ALTER TABLE {$bookings} DROP COLUMN consent_version");
                // CREATE TABLE LIKE copies the current 1.4 schema, so restore the 1.3 full-name type.
                $this->db->query("ALTER TABLE {$bookings} MODIFY invitee_name VARCHAR(255) DEFAULT NULL");
                $names = [1 => 'Anna Muster', 2 => '  Anna Maria  von Muster ', 3 => 'Cher', 4 => null, 5 => 'Zoë Ærø'];
                foreach ($names as $id => $name) {
                    $value = $name === null ? 'NULL' : "'" . $this->db->real_escape_string($name) . "'";
                    $this->db->query("INSERT INTO {$bookings} (id, uid, eventtype_id, start_utc, end_utc, invitee_name, created_utc, modified_utc)"
                        . " VALUES ({$id}, '" . str_repeat((string) $id, 64) . "', 1, '2026-01-0{$id} 10:00:00', '2026-01-0{$id} 11:00:00', {$value}, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
                }
                $sql = str_replace('#__appointments_', $this->dbPrefix . 'appointments_upgrade_test_', preg_replace('/^--.*$/m', '', $migration));
                $statements = array_values(array_filter(array_map('trim', explode(';', $sql)), static fn (string $statement): bool => str_contains($statement, $bookings)));

                foreach ($statements as $statement) {
                    $this->db->query($statement);
                }

                // The UPDATE again, as after an interrupted update: it must not change anything.
                foreach ($statements as $statement) {
                    if (str_starts_with($statement, 'UPDATE')) {
                        $this->db->query($statement);
                    }
                }

                $rows = [];
                $result = $this->db->query("SELECT id, invitee_name, invitee_first_name, invitee_last_name FROM {$bookings} ORDER BY id");
                while ($row = $result->fetch_assoc()) {
                    $rows[(int) $row['id']] = [$row['invitee_name'], $row['invitee_first_name'], $row['invitee_last_name']];
                }

                $consent = [];
                $result = $this->db->query("SHOW COLUMNS FROM {$bookings} WHERE Field LIKE 'consent\\_%'");
                while ($row = $result->fetch_assoc()) {
                    $consent[] = [$row['Field'], strtolower($row['Type']), $row['Null']];
                }
                $unset = (int) $this->db->query("SELECT COUNT(*) AS n FROM {$bookings} WHERE consent_utc IS NOT NULL OR consent_version IS NOT NULL")->fetch_assoc()['n'];
                $expectedRows = [
                    1 => ['Anna Muster', 'Anna', 'Muster'],
                    2 => ['  Anna Maria  von Muster ', 'Anna Maria  von', 'Muster'],
                    3 => ['Cher', 'Cher', ''],
                    4 => [null, null, null],
                    5 => ['Zoë Ærø', 'Zoë', 'Ærø'],
                ];
                $actualColumns = $columns($bookings);
                $expectedConsent = [['consent_utc', 'datetime', 'YES'], ['consent_version', 'char(64)', 'YES']];
                $passed = $actualColumns === $afterNameMigration && $unset === 0
                    && $consent === $expectedConsent && $rows === $expectedRows;

                if (!$passed) {
                    echo '  Name migration diagnostics: columns=' . json_encode($actualColumns, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                        . ', consent=' . json_encode($consent, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                        . ', consent values remaining=' . $unset
                        . ', rows=' . json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                }

                return $passed;
            } finally {
                $this->db->query("DROP TABLE IF EXISTS {$bookings}");
            }
        });
    }

    private function testCalendarFields(): void
    {
        $forms = glob($this->admin . '/forms/*.xml') ?: [];

        $this->test('There are calendar fields to check at all', function () use ($forms) {
            return $forms !== [];
        });

        $checked = 0;

        foreach ($forms as $form) {
            $xml = simplexml_load_file($form);

            if ($xml === false) {
                $this->test(basename($form) . ' is readable XML', function () {
                    return false;
                });

                continue;
            }

            foreach ($xml->xpath('//field[@type="calendar"]') ?: [] as $field) {
                $checked++;
                $name      = (string) $field['name'];
                $where     = basename($form) . ':' . $name;
                $translate = strtolower((string) $field['translateformat']);
                $filter    = strtolower((string) $field['filter']);

                $this->test($where . ' does not submit a translated format', function () use ($translate) {
                    return $translate === '' || $translate === 'false' || $translate === '0';
                });

                $this->test($where . ' names its filter explicitly', function () use ($filter) {
                    return $filter !== '';
                });

                $this->test($where . ' declares the format it submits', function () use ($field) {
                    return (string) $field['format'] !== '';
                });
            }
        }

        $this->test('Every calendar field was checked', function () use ($checked) {
            return $checked >= 3;
        });
    }

    /**
     * «When removed or blocked» (`removal_mode`): the column with «Clean up» as its default, and
     * the update path. An installation from before the setting is simulated by dropping the
     * column; a real update through the Joomla CLI must add it again, with `cleanup` (the
     * behaviour so far) for every existing device. The column is put back whatever happens.
     */
    private function testDeviceRemovalMigration(): void
    {
        $table = "{$this->dbPrefix}appointments_devices";
        $column = function () use ($table): ?array {
            $result = $this->db->query("SHOW COLUMNS FROM {$table} LIKE 'removal_mode'");

            return $result ? ($result->fetch_assoc() ?: null) : null;
        };

        $this->test('Devices carry «When removed or blocked» with «Clean up» as the default', function () use ($column) {
            $row = $column();

            return $row !== null && strtolower((string) $row['Type']) === 'varchar(16)' && $row['Null'] === 'NO'
                && trim((string) $row['Default'], "'") === 'cleanup';
        });

        $package = getenv('INSTALL_MESSAGES_PACKAGE') ?: '/tmp/extension.zip';

        $this->test('An update adds «When removed or blocked» to existing devices with «Clean up»', function () use ($table, $column, $package) {
            if (!is_file($package)) {
                echo "    update: package {$package} missing\n";

                return false;
            }

            defined('JOOMLA_ROOT') or define('JOOMLA_ROOT', '/var/www/html');
            require_once __DIR__ . '/shared-test-helpers.php';
            $id = 0;

            try {
                $this->db->query("ALTER TABLE {$table} DROP COLUMN removal_mode");

                if ($column() !== null) {
                    return false;
                }

                // A device of a version before the setting, an Outlook device. Owner 0 and a
                // random MAC: it never authenticates.
                $this->db->query("INSERT INTO {$table} (user_id, name, client, secret_hash, kek_salt, user_key_version, state,"
                    . " rule_version, rule_accepted_utc, created_utc, row_mac) VALUES (0, 'Legacy Outlook', 'outlook-caldavsynchronizer',"
                    . " X'" . bin2hex(random_bytes(32)) . "', X'" . bin2hex(random_bytes(16)) . "', 1, 1, '1', UTC_TIMESTAMP(), UTC_TIMESTAMP(),"
                    . " X'" . bin2hex(random_bytes(32)) . "')");
                $id = (int) $this->db->insert_id;
                [$code, $output] = sh_cli_install_checked(JOOMLA_ROOT, $package);
                $row = $column();
                $mode = $this->db->query("SELECT removal_mode FROM {$table} WHERE id = {$id}");
                $mode = $mode ? ($mode->fetch_assoc()['removal_mode'] ?? null) : null;

                if ($code !== 0 || $row === null || $mode !== 'cleanup') {
                    echo '    update: exit ' . $code . ', column ' . ($row === null ? 'missing' : 'present') . ', mode ' . var_export($mode, true)
                        . "\n    " . str_replace("\n", "\n    ", substr(trim($output), -1500)) . "\n";
                }

                return $code === 0 && $row !== null && trim((string) $row['Default'], "'") === 'cleanup' && $mode === 'cleanup';
            } finally {
                if ($id > 0) {
                    $this->db->query("DELETE FROM {$table} WHERE id = {$id}");
                }

                if ($column() === null) {
                    $this->db->query("ALTER TABLE {$table} ADD COLUMN removal_mode VARCHAR(16) NOT NULL DEFAULT 'cleanup' AFTER client");
                }
            }
        });
    }

    /**
     * The row version a cancellation replaced (`cancelled_version_utc`): a nullable DATETIME on a
     * new installation, added again by a real update through the Joomla CLI to an installation
     * without it. The column is put back whatever happens.
     */
    private function testCancelledVersionMigration(): void
    {
        $table = "{$this->dbPrefix}appointments_bookings";
        $column = function () use ($table): ?array {
            $result = $this->db->query("SHOW COLUMNS FROM {$table} LIKE 'cancelled_version_utc'");

            return $result ? ($result->fetch_assoc() ?: null) : null;
        };
        $nullableDatetime = static fn (?array $row): bool => $row !== null && strtolower((string) $row['Type']) === 'datetime'
            && $row['Null'] === 'YES' && in_array($row['Default'], [null, 'NULL'], true);

        $this->test('Bookings carry the nullable row version a cancellation replaced', fn () => $nullableDatetime($column()));
        $fields = "{$this->dbPrefix}appointments_fields";
        $maxLength = function () use ($fields): ?array {
            $result = $this->db->query("SHOW COLUMNS FROM {$fields} LIKE 'max_length'");

            return $result ? ($result->fetch_assoc() ?: null) : null;
        };
        $smallint = static fn (?array $row): bool => $row !== null && str_starts_with(strtolower((string) $row['Type']), 'smallint')
            && str_contains(strtolower((string) $row['Type']), 'unsigned') && $row['Null'] === 'NO' && trim((string) $row['Default'], "'") === '0';
        $this->test('Custom fields carry «Maximum characters» with 0 (the type limit) as the default', fn () => $smallint($maxLength()));
        $prefillKey = function () use ($fields): ?array {
            $result = $this->db->query("SHOW COLUMNS FROM {$fields} LIKE 'prefill_key'");

            return $result ? ($result->fetch_assoc() ?: null) : null;
        };
        $prefillColumn = static fn (?array $row): bool => $row !== null && strtolower((string) $row['Type']) === 'varchar(16)'
            && $row['Null'] === 'NO' && trim((string) $row['Default'], "'") === '';
        $this->test('Custom fields carry the value of a prefill link with none as the default', fn () => $prefillColumn($prefillKey()));

        $package = getenv('INSTALL_MESSAGES_PACKAGE') ?: '/tmp/extension.zip';

        // The same update refreshes a site-wide default template that still holds the defaults of the
        // installed version, and keeps an edited one: the installed version is simulated by its private
        // language copy with the 1.4.0 host notice, without {invitee_time} and {field_answers}.
        $this->test('An update adds the cancelled row version and the maximum characters and refreshes only unmodified default templates', function () use ($table, $column, $nullableDatetime, $package, $fields, $maxLength, $smallint, $prefillKey, $prefillColumn) {
            if (!is_file($package)) {
                echo "    update: package {$package} missing\n";

                return false;
            }

            defined('JOOMLA_ROOT') or define('JOOMLA_ROOT', '/var/www/html');
            require_once __DIR__ . '/shared-test-helpers.php';
            $templates = "{$this->dbPrefix}appointments_templates";
            $copy = static fn (string $tag): string => JOOMLA_ROOT . '/administrator/components/com_appointments/language/' . $tag . '/com_appointments.ini';
            $saved = ['de-DE' => (string) file_get_contents($copy('de-DE')), 'en-GB' => (string) file_get_contents($copy('en-GB'))];
            $body = function (string $tag): string {
                $result = $this->db->query("SELECT body FROM {$this->dbPrefix}appointments_templates WHERE eventtype_id=0 AND purpose='host_notice' AND language='{$tag}'");

                return (string) (($result ? $result->fetch_row() : null)[0] ?? '');
            };
            $rows = ['de-DE' => $body('de-DE'), 'en-GB' => $body('en-GB')];
            $old = static fn (string $text): string => str_replace(['Zeit beim Besucher: {invitee_time}\n', "Visitor's time: {invitee_time}\\n", '{field_answers}\n',
                '{attribution}\n'], '', $text);
            // The origin of bookings (1.6.0): column and aggregate table as a version before had them, none.
            $origin = function () use ($table): bool {
                $result = $this->db->query("SHOW COLUMNS FROM {$table} LIKE 'attribution'");

                return $result && $result->num_rows === 1;
            };
            $statsTable = "{$this->dbPrefix}appointments_campaign_stats";
            $totalsTable = "{$this->dbPrefix}appointments_campaign_totals";
            $exists = function (string $name): bool {
                $result = $this->db->query("SHOW TABLES LIKE '{$name}'");

                return $result && $result->num_rows === 1;
            };
            $stats = static fn (): bool => $exists($statsTable) && $exists($totalsTable);
            $fixtureDirectory = sys_get_temp_dir() . '/appointments-legacy-templates-' . bin2hex(random_bytes(6));
            $legacyPackage = $fixtureDirectory . '/extension.zip';

            try {
                if (!mkdir($fixtureDirectory, 0700) || !copy($package, $legacyPackage)) {
                    throw new \RuntimeException('Cannot prepare the legacy-template package fixture.');
                }
                $legacyZip = new \ZipArchive();
                if ($legacyZip->open($legacyPackage) !== true) {
                    throw new \RuntimeException('Cannot open the legacy-template package fixture.');
                }
                // The component is an archive inside the package.
                $componentArchive = $fixtureDirectory . '/com_appointments.zip';
                $componentZip = new \ZipArchive();
                if (file_put_contents($componentArchive, (string) $legacyZip->getFromName('packages/com_appointments.zip')) === false
                    || $componentZip->open($componentArchive) !== true) {
                    throw new \RuntimeException('Cannot open the component of the legacy-template package fixture.');
                }
                foreach ($saved as $tag => $ini) {
                    if (!$componentZip->addFromString('administrator/language/' . $tag . '/com_appointments.ini', $old($ini))) {
                        throw new \RuntimeException('Cannot stage the legacy-template language fixture.');
                    }
                }
                if (!$componentZip->close()
                    || !$legacyZip->addFromString('packages/com_appointments.zip', (string) file_get_contents($componentArchive))) {
                    throw new \RuntimeException('Cannot stage the component of the legacy-template package fixture.');
                }
                if (!$legacyZip->close()) {
                    throw new \RuntimeException('Cannot save the legacy-template package fixture.');
                }
                // Install the simulated older bytes normally so their provenance is recorded.
                [$legacyCode, $legacyOutput] = sh_cli_install_checked(JOOMLA_ROOT, $legacyPackage);
                if ($legacyCode !== 0) {
                    echo "    legacy template fixture: {$legacyOutput}\n";
                    return false;
                }
                $this->db->query("ALTER TABLE {$table} DROP COLUMN cancelled_version_utc");
                $this->db->query("ALTER TABLE {$fields} DROP COLUMN max_length");
                $this->db->query("ALTER TABLE {$fields} DROP COLUMN prefill_key");
                $this->db->query("ALTER TABLE {$table} DROP COLUMN attribution");
                $this->db->query("DROP TABLE {$statsTable}");
                $this->db->query("DROP TABLE {$totalsTable}");

                if ($column() !== null || $maxLength() !== null || $prefillKey() !== null || $origin() || $exists($statsTable) || $exists($totalsTable)) {
                    return false;
                }

                $oldDe = str_replace('\n', "\n", $old(str_replace("\n", '\n', $rows['de-DE'])));
                $this->db->query("UPDATE {$templates} SET body='" . $this->db->real_escape_string($oldDe) . "' WHERE eventtype_id=0 AND purpose='host_notice' AND language='de-DE'");
                $this->db->query("UPDATE {$templates} SET body='Edited by the operator' WHERE eventtype_id=0 AND purpose='host_notice' AND language='en-GB'");

                [$code, $output] = sh_cli_install_checked(JOOMLA_ROOT, $package);

                if ($code !== 0 || $column() === null) {
                    echo '    update: exit ' . $code . "\n    " . str_replace("\n", "\n    ", substr(trim($output), -1500)) . "\n";
                }

                $refreshed = $body('de-DE');
                $kept = $body('en-GB');

                if ($refreshed !== $rows['de-DE'] || $kept !== 'Edited by the operator') {
                    echo '    templates: de-DE ' . ($refreshed === $rows['de-DE'] ? 'refreshed' : 'not refreshed')
                        . ', en-GB ' . ($kept === 'Edited by the operator' ? 'kept' : 'overwritten') . "\n";
                }

                if (!$origin() || !$stats()) {
                    echo "    origin: the update did not add the attribution column or the campaign statistics\n";
                }

                return $code === 0 && $nullableDatetime($column()) && $smallint($maxLength()) && $prefillColumn($prefillKey()) && str_contains($refreshed, '{field_answers}')
                    && str_contains($refreshed, '{attribution}') && $origin() && $stats()
                    && $refreshed === $rows['de-DE'] && $kept === 'Edited by the operator';
            } finally {
                if (is_file($legacyPackage)) {
                    unlink($legacyPackage);
                }
                if (is_file($fixtureDirectory . '/com_appointments.zip')) {
                    unlink($fixtureDirectory . '/com_appointments.zip');
                }
                if (is_dir($fixtureDirectory)) {
                    rmdir($fixtureDirectory);
                }
                if ($column() === null) {
                    $this->db->query("ALTER TABLE {$table} ADD COLUMN cancelled_version_utc DATETIME DEFAULT NULL AFTER cancel_reason");
                }

                if (!$origin()) {
                    $this->db->query("ALTER TABLE {$table} ADD COLUMN attribution MEDIUMTEXT AFTER custom_fields");
                }

                if (!$exists($totalsTable)) {
                    $this->db->query("CREATE TABLE {$totalsTable} (`day` DATE NOT NULL, `eventtype_id` INT UNSIGNED NOT NULL,"
                        . " `eventtype_title` VARCHAR(255) NOT NULL DEFAULT '', `utm_source` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
                        . " `utm_medium` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `utm_campaign` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
                        . " `referrer_host` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `state` TINYINT NOT NULL, `bookings` INT UNSIGNED NOT NULL DEFAULT 0,"
                        . ' PRIMARY KEY (`day`, `eventtype_id`, `utm_source`, `utm_medium`, `utm_campaign`, `referrer_host`, `state`),'
                        . ' KEY `idx_eventtype_day` (`eventtype_id`, `day`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                }

                if (!$exists($statsTable)) {
                    $this->db->query("CREATE TABLE {$statsTable} (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `booking_id` INT UNSIGNED DEFAULT NULL, `day` DATE NOT NULL,"
                        . " `eventtype_id` INT UNSIGNED NOT NULL, `eventtype_title` VARCHAR(255) NOT NULL DEFAULT '',"
                        . " `utm_source` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `utm_medium` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
                        . " `utm_campaign` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '', `referrer_host` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',"
                        . ' `state` TINYINT NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `idx_booking` (`booking_id`), KEY `idx_eventtype_day` (`eventtype_id`, `day`),'
                        . ' KEY `idx_day` (`day`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                }

                if ($maxLength() === null) {
                    $this->db->query("ALTER TABLE {$fields} ADD COLUMN max_length SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER options");
                }

                if ($prefillKey() === null) {
                    $this->db->query("ALTER TABLE {$fields} ADD COLUMN prefill_key VARCHAR(16) NOT NULL DEFAULT '' AFTER max_length");
                }

                foreach ($saved as $tag => $ini) {
                    file_put_contents($copy($tag), $ini);
                }

                foreach ($rows as $tag => $text) {
                    $this->db->query("UPDATE {$templates} SET body='" . $this->db->real_escape_string($text) . "' WHERE eventtype_id=0 AND purpose='host_notice' AND language='{$tag}'");
                }
            }
        });
    }

    private function test(string $name, callable $fn): void
    {
        try {
            if ($fn()) { echo "✓ {$name}\n"; $this->passed++; }
            else { echo "✗ {$name}\n"; $this->failed++; }
        } catch (\Exception $e) {
            echo "✗ {$name} - Error: {$e->getMessage()}\n";
            $this->failed++;
        }
    }
}

$test = new StructureTest();
exit($test->run() ? 0 : 1);
