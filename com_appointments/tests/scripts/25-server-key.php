<?php
/**
 * The component's own server key: a new installation, the change of an installation that still derives
 * from the site secret, bookings arriving during it, later changes, and every way it can fail.
 *
 * Keys, tokens and links are only ever compared. Nothing of them is printed, also not on failure.
 */

require __DIR__ . '/appointments-fixtures.php';
require __DIR__ . '/appointments-mail.php';
require __DIR__ . '/appointments-joomla.php';

use Advans\Component\Appointments\Administrator\Helper\BookingData;
use Advans\Component\Appointments\Administrator\Helper\CloseKeyCipher;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\OptionSecretCipher;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyFile;
use Advans\Component\Appointments\Administrator\Helper\SignedLink;
use Advans\Component\Appointments\Administrator\Service\BookingRecords;
use Advans\Component\Appointments\Administrator\Service\BookingStore;
use Advans\Component\Appointments\Administrator\Service\ConferenceService;
use Advans\Component\Appointments\Administrator\Service\FeedService;
use Advans\Component\Appointments\Administrator\Service\InvalidBookingLinkException;
use Advans\Component\Appointments\Administrator\Service\NotificationService;
use Advans\Component\Appointments\Administrator\Service\PrivacyCleanup;
use Advans\Component\Appointments\Administrator\Service\PrivacyService;
use Advans\Component\Appointments\Administrator\Service\PrivacyStaffCleanup;
use Advans\Component\Appointments\Administrator\Service\SchedulerService;
use Advans\Component\Appointments\Administrator\Service\ServerKey;
use Advans\Component\Appointments\Administrator\Service\ServerKeyChange;
use Advans\Component\Appointments\Administrator\Service\Team\AuditService;
use Advans\Component\Appointments\Administrator\Service\Team\BookingCalendarBridge;
use Advans\Component\Appointments\Administrator\Service\Team\TeamServices;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Registry\Registry;

const KEY_FILE = '/var/www/html/administrator/components/com_appointments-data/server-key.php';
const SYSTEM_PAGE = '/administrator/index.php?option=com_appointments&view=system';

$fixture = new AppointmentsFixture('server-key');
$db = $fixture->db;
$prefix = $fixture->prefix;
$failed = 0;
$check = static function (bool $ok, string $message) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n";
    $failed += $ok ? 0 : 1;
};
$site = new KeyProvider((string) (new JConfig())->secret);
$texts = array_merge(...array_map('parse_ini_file', array_filter(['/var/www/html/administrator/components/com_appointments/language/en-GB/com_appointments.ini',
    '/var/www/html/administrator/language/en-GB/com_appointments.ini'], 'is_file')));
$plain = static fn (string $html): string => (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
// The fixed part of a message, up to its first placeholder.
$says = static fn (string $html, string $key): bool => str_contains($plain($html), trim(preg_split('/%(?:\d\$)?[sd]/', $texts[$key])[0]));
$state = static fn (): ?array => $db->query("SELECT active,former,team FROM {$prefix}appointments_server_key WHERE id=1")->fetch_assoc();
$params = static fn (): array => json_decode((string) $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_row()[0], true) ?: [];
$setParams = static function (array $changes) use ($db, $prefix, $params): void {
    $json = $db->real_escape_string(json_encode(array_replace($params(), $changes), JSON_THROW_ON_ERROR));
    $db->query("UPDATE {$prefix}extensions SET params='{$json}' WHERE element='com_appointments' AND type='component'");
};
$fileKeys = static function (): array {
    $data = json_decode(substr((string) file_get_contents(KEY_FILE), strlen("<?php defined('_JEXEC') or die; __halt_compiler();\n")), true);

    return is_array($data['keys'] ?? null) ? $data['keys'] : [];
};
// Every table of the component and its options, as stored.
$dump = static function (array $without = []) use ($db, $prefix, $params): array {
    $tables = [];

    foreach ($db->query("SHOW TABLES LIKE '" . addcslashes($prefix . 'appointments_', '_%') . "%'")->fetch_all() as [$table]) {
        if (!in_array(substr($table, strlen($prefix . 'appointments_')), $without, true)) {
            $rows = array_map('serialize', $db->query("SELECT * FROM `{$table}`")->fetch_all(MYSQLI_ASSOC));
            sort($rows);
            $tables[$table] = hash('sha256', implode("\n", $rows));
        }
    }

    return $tables + ['params' => hash('sha256', serialize($params()))];
};
// Every booking with its fields in clear, by ID.
$bookings = static function (KeyProvider $keys) use ($db, $prefix): array {
    $data = new BookingData($keys);
    $all = [];

    foreach ($db->query("SELECT * FROM {$prefix}appointments_bookings ORDER BY id")->fetch_all(MYSQLI_ASSOC) as $row) {
        $opened = $data->open($row);
        unset($opened[BookingData::OPENED]);
        $all[(int) $row['id']] = array_map(static fn ($value): ?string => $value === null ? null : (string) $value, $opened);
    }

    return $all;
};
$opens = static function (KeyProvider $keys) use ($bookings): bool {
    try {
        $bookings($keys);

        return true;
    } catch (Throwable) {
        return false;
    }
};
$link = static fn (KeyProvider $keys, array $booking, string $action): string => '/index.php?' . http_build_query([
    'option' => 'com_appointments', 'view' => 'manage', 'id' => $booking['id'], 'action' => $action,
    'signature' => (new SignedLink($keys))->sign((int) $booking['id'], $action, $booking['modified_utc'])]);
$admin = new AppointmentsHttp('http://localhost', 'server-key-admin');
$guest = new AppointmentsHttp('http://localhost', 'server-key-guest');
$post = static function (string $task, array $fields = ['confirm' => 1], bool $token = true) use ($admin): string {
    $page = $admin->request(SYSTEM_PAGE);

    return $admin->request('/administrator/index.php?option=com_appointments', ['task' => 'serverkey.' . $task]
        + $fields + ($token ? [$admin->token($page) => 1] : []));
};
$reminders = static function () use ($db, $prefix): bool {
    $id = (int) $db->query("SELECT id FROM {$prefix}scheduler_tasks WHERE type='plg_task_appointments.reminders' AND state=1 ORDER BY id LIMIT 1")->fetch_row()[0];
    exec('cd /var/www/html && HTTP_HOST=localhost php cli/joomla.php scheduler:run --id=' . $id . ' 2>&1', $output, $exit);

    return $exit === 0;
};
// A connection whose commit fails without a word.
$config = new JConfig();
$lossy = new class (['host' => $config->host, 'user' => $config->user, 'password' => $config->password, 'database' => $config->db, 'prefix' => $config->dbprefix]) extends Joomla\Database\Mysqli\MysqliDriver {
    public bool $lost = false;

    public function transactionCommit($toSavepoint = false)
    {
        $this->lost ? parent::transactionRollback($toSavepoint) : parent::transactionCommit($toSavepoint);
    }
};
$unstored = static function (string $step) use ($lossy, $config): bool {
    $lossy->lost = true;

    try {
        (new ServerKeyChange($lossy, new ServerKey($lossy, (string) $config->secret, KEY_FILE)))->$step();
    } catch (Throwable $e) {
        return $e->getMessage() === 'The database did not store the change of the server key.';
    } finally {
        $lossy->lost = false;
        ServerKey::reset();
    }

    return false;
};
$day = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 days')->format('Y-m-d');
$owner = null;
$privacyRequest = 4000000001;

try {
    // --- A new installation -------------------------------------------------------------------------
    $fresh = $state();
    $check($fresh !== null && $fresh['former'] === '' && $fresh['team'] === '' && preg_match('/\Ak[a-f0-9]{31}\z/', $fresh['active']) === 1,
        'A new installation uses a key of its own');
    $check((fileperms(KEY_FILE) & 0777) === 0600 && posix_getpwuid(fileowner(KEY_FILE))['name'] === 'www-data',
        'The key file has mode 0600 and belongs to the account of the website, also after an installation as root');
    $keys = $fileKeys();
    $check(array_keys($keys) === [$fresh['active']] && strlen((string) base64_decode(reset($keys), true)) === 32
        && !hash_equals($site->key('signed-link'), appointments_test_keys()->key('signed-link')),
        'The key file holds one random key that is not derived from the site secret');
    $owner = [fileowner(KEY_FILE), filegroup(KEY_FILE)];
    // A configured path with several missing folders, created by root as in an installation on the command line.
    $nested = dirname(KEY_FILE) . '/nested/deeper/server-key.php';
    $other = ServerKeyFile::create($nested);
    $other->add();
    $other->save();
    $paths = [$nested, dirname($nested), dirname($nested, 2)];
    $check(posix_geteuid() === 0 && array_filter($paths, static fn (string $path): bool => [fileowner($path), filegroup($path)] !== $owner
        || (fileperms($path) & 0077) !== 0) === [], 'Every folder created on the way to the key file belongs to the account of the website');
    unlink($nested);
    rmdir(dirname($nested));
    rmdir(dirname($nested, 2));
    $database = '';

    foreach ($db->query("SHOW TABLES LIKE '" . addcslashes($prefix, '_%') . "%'")->fetch_all() as [$table]) {
        if (str_contains($table, 'appointments') || str_ends_with($table, 'extensions')) {
            $database .= serialize($db->query("SELECT * FROM `{$table}`")->fetch_all());
        }
    }

    $admin->login();
    $page = $admin->request(SYSTEM_PAGE);
    $leaks = static function (string $text) use ($fileKeys): bool {
        foreach ($fileKeys() as $encoded) {
            $raw = (string) base64_decode($encoded, true);

            if (str_contains($text, $encoded) || str_contains($text, $raw) || stripos($text, bin2hex($raw)) !== false) {
                return true;
            }
        }

        return false;
    };
    $check(!$leaks($database) && !$leaks($page), 'The key is neither in the database nor on the system page');
    $check($admin->status === 200 && $says($page, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_OWN') && !str_contains($page, 'server-key.php')
        && !str_contains($page, $fresh['active']), 'The system check names the kind of key, but neither path nor identifier');
    $direct = $guest->request('/administrator/components/com_appointments-data/server-key.php');
    $check($guest->status === 200 && !$leaks($direct) && trim($direct) === '', 'A direct request of the key file returns an empty page, not an error');

    // --- An installation from before: everything derives from the site secret --------------------------
    $legacy = static function () use ($db, $prefix, $site): void {
        $db->query('SET FOREIGN_KEY_CHECKS=0');

        foreach (['bookings', 'close_credentials', 'close_delivery', 'privacy_staff', 'privacy_cleanup', 'server_key', 'ratelimit', 'keyring', 'user_keys',
            'calendars', 'calendar_keys', 'calendar_grants', 'calendar_key_wraps', 'calendar_objects', 'calendar_busy', 'devices', 'invitations',
            'teamlog', 'eventtype_calendars'] as $table) {
            $db->query("DELETE FROM {$prefix}appointments_{$table}");
        }

        $db->query('SET FOREIGN_KEY_CHECKS=1');
        $db->query("UPDATE {$prefix}appointments_teamlog_head SET last_id=0, pruned_through_id=0, pruned_through_hash=NULL, last_hash=X'"
            . bin2hex(AuditService::emptyHead($site->key('team-log'))) . "'");
        array_map('unlink', glob(dirname(KEY_FILE) . '/{server-key,epochs}*', GLOB_BRACE) ?: []);
    };
    $legacy();
    // Looks like a sealed value itself, which is a valid secret.
    $jwtSecret = 'sealed:v1:fixture-signing-secret';
    $setParams(['public_site_url' => 'http://localhost', 'legacy_feeds' => '1', 'reminder_offsets' => '4000',
        BookingData::MIGRATION_OPTION => BookingData::migrationDoneMarker($site),
        'conference_provider' => 'jitsi', 'conference_jitsi_base_url' => 'https://meet.example.com', 'conference_jitsi_auth' => 'jwt',
        'conference_jitsi_jwt_secret' => (new OptionSecretCipher($site))->seal('conference_jitsi_jwt_secret', $jwtSecret),
        'conference_jitsi_jwt_app_id' => 'fixture-app', 'conference_jitsi_jwt_audience' => 'jitsi']);
    $event = $fixture->event();
    $db->query("UPDATE {$prefix}appointments_eventtypes SET location_type='conference' WHERE id={$event}");
    $first = $fixture->booking($event, $day . ' 10:00:00', ['guests' => 'guest@example.test'])['booking'];
    $second = $fixture->booking($event, $day . ' 11:00:00')['booking'];
    $check($state() === null && !is_file(KEY_FILE) && $first['conference_state'] === 'ok',
        'An installation without a key of its own keeps working with the site secret, and nothing creates a key by itself');
    // What remembers that a copy for the guest was written holds no key: no request, a plain generation.
    $db->query("INSERT INTO {$prefix}appointments_privacy_cleanup (request_id,booking_id,cleanup_key,guest,payload) VALUES (0,{$first['id']},'"
        . hash('sha256', 'fixture-copy') . "',0,'fixture-generation')");
    $db->query("INSERT INTO {$prefix}appointments_close_credentials (eventtype_id,secret,modified_utc) VALUES ({$event},'"
        . $db->real_escape_string((new CloseKeyCipher($site))->seal($event, 'fixture-credential')) . "','2026-01-01 00:00:00')");
    $feeds = [];

    foreach (['event' => [$event, 'eventtypes', 'id'], 'host' => [$fixture->host, 'hosts', 'user_id']] as $scope => [$id, $table, $column]) {
        $token = bin2hex(random_bytes(32));
        $digest = 'h1:' . hash_hmac('sha256', $scope . ':' . $id . ':' . $token, $site->key('feed-token'));
        $db->query("UPDATE {$prefix}appointments_{$table} SET feed_token='{$digest}' WHERE {$column}={$id}");
        $feeds[$scope] = '/index.php?' . http_build_query(['option' => 'com_appointments', 'task' => 'feed.download', 'scope' => $scope, 'id' => $id, 'token' => $token]);
    }

    $page = $admin->request(SYSTEM_PAGE);
    $check($says($page, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_SITE') && str_contains($page, 'value="serverkey.start"'),
        'The system check recommends a key of its own and offers the form');

    // --- Nothing starts without an explicit, permitted request ----------------------------------------
    $before = $dump(['ratelimit']);
    $html = $post('start', []);
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_CONFIRM_MISSING') && $dump(['ratelimit']) === $before, 'Without the ticked confirmation nothing changes');
    $post('start', ['confirm' => 1], false);
    $check($admin->status === 403 && $dump(['ratelimit']) === $before, 'Without the form token nothing changes');
    $admin->request('/administrator/index.php?option=com_appointments&task=serverkey.start&confirm=1');
    $check($admin->status === 403 && $dump(['ratelimit']) === $before, 'A GET request changes nothing');
    $guest->request('/administrator/index.php?option=com_appointments&task=serverkey.start', ['confirm' => 1]);
    $check($dump(['ratelimit']) === $before && !is_file(KEY_FILE), 'Without a sign-in nothing changes');

    // Full rights on the component, but no Super User.
    $assets = $db->query("SELECT id, name, rules FROM {$prefix}assets WHERE name IN ('root.1','com_appointments')")->fetch_all(MYSQLI_ASSOC);

    try {
        foreach ($assets as $asset) {
            $rules = json_decode($asset['rules'], true) ?: [];
            $rules = array_replace($rules, $asset['name'] === 'root.1' ? ['core.admin' => new stdClass(), 'core.login.admin' => [8 => 1] + ($rules['core.login.admin'] ?? [])]
                : array_fill_keys(['core.admin', 'core.manage', 'core.options'], ['8' => 1]));
            $db->query("UPDATE {$prefix}assets SET rules='" . $db->real_escape_string(json_encode($rules)) . "' WHERE id={$asset['id']}");
        }

        $page = $admin->request(SYSTEM_PAGE);
        $seen = $admin->status === 200 && $says($page, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_SITE') && !str_contains($page, 'serverkey.start');
        $admin->request('/administrator/index.php?option=com_appointments', ['task' => 'serverkey.start', 'confirm' => 1, $admin->token($page) => 1]);
        $check($seen && $admin->status === 403 && $dump(['ratelimit']) === $before, 'An administrator of the component who is no Super User sees the check, but changes nothing');
    } finally {
        foreach ($assets as $asset) {
            $db->query("UPDATE {$prefix}assets SET rules='" . $db->real_escape_string($asset['rules']) . "' WHERE id={$asset['id']}");
        }
    }

    // --- Failures leave everything as it was ------------------------------------------------------------
    $mails = AppointmentsMail::snapshot();
    $stored = $fixture->stored((int) $second['id']);
    $broken = substr($stored['invitee_email'], 0, -6) . (substr($stored['invitee_email'], -6, 1) === 'A' ? 'B' : 'A') . substr($stored['invitee_email'], -5);
    $db->query("UPDATE {$prefix}appointments_bookings SET invitee_email='{$broken}' WHERE id={$second['id']}");
    $before = $dump(['ratelimit']);
    $html = $post('start');
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_DATA_UNREADABLE') && str_contains($plain($html), 'bookings ' . $second['id'])
        && $dump(['ratelimit']) === $before && $state() === null, 'One booking that does not open stops the change and takes back the ones before it');
    $db->query("UPDATE {$prefix}appointments_bookings SET invitee_email='" . $db->real_escape_string($stored['invitee_email']) . "' WHERE id={$second['id']}");
    $before = $dump(['ratelimit']);
    $db->query("CREATE TRIGGER suite_server_key BEFORE UPDATE ON {$prefix}appointments_close_credentials FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected failure'");

    try {
        $html = $post('start');
    } finally {
        $db->query('DROP TRIGGER suite_server_key');
    }

    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_UNEXPECTED') && !str_contains($html, 'Injected failure')
        && $dump(['ratelimit']) === $before && $state() === null && $opens($site), 'A database error after the bookings were moved takes everything back and shows no details');
    $folder = dirname(KEY_FILE);
    array_map('unlink', glob(KEY_FILE . '*') ?: []);
    chown($folder, 'root');
    chmod($folder, 0755);

    try {
        $html = $post('start');
    } finally {
        chown($folder, $owner[0]);
    }

    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_NOT_WRITABLE') && $dump(['ratelimit']) === $before && !is_file(KEY_FILE),
        'Without a writable folder the change does not start');
    $lock = $db->query("SELECT GET_LOCK(CONCAT('appointments-close-', SUBSTR(SHA2(CONCAT(DATABASE(), '|{$prefix}'), 256), 1, 32)), 0)")->fetch_row()[0];
    $html = $post('start');
    $db->query("SELECT RELEASE_LOCK(CONCAT('appointments-close-', SUBSTR(SHA2(CONCAT(DATABASE(), '|{$prefix}'), 256), 1, 32)))");
    $check((int) $lock === 1 && $says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_BUSY') && $dump(['ratelimit']) === $before,
        'While a CRM transfer is running the change does not start');
    $told = $unstored('start');
    $guest->request(appointments_page($event));
    $check($told && $guest->status === 200 && $dump(['ratelimit']) === $before && $state() === null && $opens($site),
        'A commit that fails without an error is noticed, and everything keeps working with the previous key');

    // --- The change, with bookings arriving at the same time ---------------------------------------------
    // This process plays a request that began before the change: it has the former keys and options in memory.
    $check(hash_equals($site->key('signed-link'), KeyProvider::fromApplication()->key('signed-link')), 'The request that began before the change holds the former key');
    // A removal of personal data that was interrupted before the change: its scope, and a copy still to be cleaned up.
    $staffScope = new PrivacyStaffCleanup($joomlaDb, $site, $privacyRequest);
    $staffScope->remember('gone@example.test', null);
    $staffScope->beginAttempt();
    $cleanup = new PrivacyCleanup($joomlaDb, $site, $privacyRequest, 'gone@example.test');
    $cleanup->remember(['id' => $first['id'], 'guest_emails' => 'gone@example.test'], true);
    ComponentHelper::getParams('com_appointments')->loadArray($params());
    $eventRow = $db->query("SELECT * FROM {$prefix}appointments_eventtypes WHERE id={$event}")->fetch_assoc();
    ConferenceService::forComponent($joomlaDb);
    $early = new AppointmentsHttp('http://localhost', 'server-key-early');
    [, $path, $form] = $early->bookingForm($event, $day . ' 12:00:00', ['email' => 'early@example.test']);
    $open = new AppointmentsHttp('http://localhost', 'server-key-open');
    [, $openPath, $openForm] = $open->bookingForm($event, $day . ' 13:00:00', ['email' => 'open@example.test']);
    sleep(2);
    $compare = $bookings($site);
    $audit = (int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_audit")->fetch_row()[0];
    $oldLink = $link($site, $first, 'cancel');
    $guest->request($oldLink);
    $check($guest->status === 200, 'A link in an email already sent works before the change');
    $page = $admin->request(SYSTEM_PAGE);
    $holder = new mysqli((new JConfig())->host, (new JConfig())->user, (new JConfig())->password, (new JConfig())->db);
    $holder->query('START TRANSACTION');
    $holder->query("SELECT user_id FROM {$prefix}appointments_hosts WHERE user_id={$fixture->host} FOR UPDATE");
    $began = microtime(true);
    $released = false;
    // Both requests wait for the same host lock until it is released, then run in either order.
    [$html, $bookedPage] = AppointmentsHttp::parallel([
        [$admin, '/administrator/index.php?option=com_appointments', ['task' => 'serverkey.start', 'confirm' => 1, $admin->token($page) => 1]],
        [$early, $path, $form],
    ], static function () use ($holder, $began, &$released): void {
        if (!$released && microtime(true) - $began > 3) {
            $holder->query('COMMIT');
            $released = true;
        }
    });
    $current = appointments_test_keys();
    $now = $state();
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_STARTED') && $now !== null && $now['former'] !== '' && $now['team'] === ''
        && count($fileKeys()) === 2 && (fileperms(KEY_FILE) & 0777) === 0600, 'The change creates a key of its own and stores it in the file');
    $after = $bookings($current);
    $check(array_intersect_key($after, $compare) === $compare && array_diff_key($compare, $after) === [],
        'Every booking has the same data, times, status, sequence and modification date as before');
    $arrived = array_values(array_diff_key($after, $compare));
    $check($released && count($arrived) === 1 && $arrived[0]['invitee_email'] === 'early@example.test' && $arrived[0]['conference_state'] === 'ok'
        && preg_match('/Appointment (?:received|confirmed)/', $bookedPage) === 1, 'A booking sent during the change is saved, confirmed and opens with the new key');
    $check((int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_audit")->fetch_row()[0] === $audit, 'The change writes nothing into the audit of the bookings');
    $sent = array_map([AppointmentsMail::class, 'decoded'], AppointmentsMail::messagesSince($mails));
    $check($sent !== [] && array_filter($sent, static fn (string $mail): bool => str_contains($mail, $first['uid']) || str_contains($mail, $second['uid'])) === [],
        'No email goes out for the existing bookings, only for the one that arrived');
    $check((new CloseKeyCipher($current))->open($event, (string) $db->query("SELECT secret FROM {$prefix}appointments_close_credentials WHERE eventtype_id={$event}")->fetch_row()[0]) === 'fixture-credential'
        && (new OptionSecretCipher($current))->open('conference_jitsi_jwt_secret', (string) $params()['conference_jitsi_jwt_secret']) === $jwtSecret
        && BookingData::migrationDone((string) $params()[BookingData::MIGRATION_OPTION], $current), 'The credentials and options are sealed with the new key');

    $check((int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_privacy_cleanup WHERE request_id=0 AND payload='fixture-generation'")->fetch_row()[0] === 1,
        'A row that holds nothing sealed does not stop the change and stays as it is');

    $start = new DateTimeImmutable($day . ' 14:00:00', new DateTimeZone('UTC'));
    $time = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $late = (new BookingStore($joomlaDb))->create($eventRow, ['invitee_name' => 'Late Invitee', 'invitee_first_name' => 'Late', 'invitee_last_name' => 'Invitee',
        'invitee_email' => 'late@example.test', 'invitee_phone' => null, 'invitee_timezone' => 'UTC', 'invitee_language' => 'en-GB',
        'guest_emails' => '', 'custom_fields' => '{}'], $start, $time, $application->getIdentity()?->getAuthorisedViewLevels() ?? [1], 'en-GB');
    $late = ConferenceService::forComponent($joomlaDb)->provision($late, $time);
    $mails = AppointmentsMail::snapshot();
    (new NotificationService($joomlaDb))->send($late, 'confirmation', $time);
    $lateRow = $bookings($current)[(int) $late['id']] ?? [];
    $check(($lateRow['invitee_email'] ?? '') === 'late@example.test', 'A request that began before the change and saves after it seals with the new key');
    $check(($lateRow['conference_state'] ?? '') === 'ok', 'Its booking gets the video link');
    $linkOf = static function (array $messages, string $to, string $action): string {
        foreach ($messages as $mime) {
            $text = html_entity_decode(AppointmentsMail::decoded($mime), ENT_QUOTES | ENT_HTML5);

            if (preg_match('/^To:.*' . preg_quote($to, '/') . '/mi', $mime) === 1
                && preg_match('~http://localhost(/index\.php\?option=com_appointments[^\s"<>]*action=' . $action . '[^\s"<>]*)~', $text, $match) === 1) {
                return $match[1];
            }
        }

        return '';
    };
    $mailed = $linkOf(AppointmentsMail::messagesSince($mails), 'late@example.test', 'cancel');
    $mailed === '' || $guest->request($mailed);
    $check($mailed !== '' && $guest->status === 200, 'The links in its email are valid');

    // A request that checked its link before the change and waited for the lock: its verifier holds the former key.
    $refused = static function (callable $change): bool {
        try {
            $change();

            return false;
        } catch (InvalidBookingLinkException) {
            return true;
        }
    };
    $store = new BookingStore($joomlaDb);
    $former = new SignedLink($site);
    $untouched = $fixture->stored((int) $first['id']);
    $signature = static fn (string $action): string => $former->sign((int) $first['id'], $action, $first['modified_utc']);
    $check($refused(static fn () => $store->changeState((int) $first['id'], 2, $time, $former, $signature('cancel')))
        && $refused(static fn () => $store->reschedule((int) $first['id'], $start->modify('+2 hours'), $time, $former, $signature('reschedule')))
        && $refused(static fn () => $store->erase((int) $first['id'], $time, 'self_service', false, null, $former, $signature('erase')))
        && $refused(static fn () => $store->removeGuest((int) $first['id'], $time, 'self_service', null, $former,
            $former->signGuest((int) $first['id'], 'guest@example.test', $first['modified_utc'])))
        && $fixture->stored((int) $first['id']) === $untouched, 'A link of the former key authorises nothing once the change is complete');
    $rotated = (new FeedService($joomlaDb, $site))->rotate('event', $other = $fixture->event(), $time);
    $check($db->query("SELECT feed_token FROM {$prefix}appointments_eventtypes WHERE id={$other}")->fetch_row()[0]
        === 'h1:' . hash_hmac('sha256', 'event:' . $other . ':' . $rotated, $current->key('feed-token')), 'A new feed address is stored under the new key');

    // A fetch that began before the change knows neither the new key nor that there is a former one.
    $token = bin2hex(random_bytes(32));
    $db->query("UPDATE {$prefix}appointments_eventtypes SET feed_token='h1:" . hash_hmac('sha256', 'event:' . $other . ':' . $token, $site->key('feed-token'))
        . "' WHERE id={$other}");
    $check((new FeedService($joomlaDb, $site))->download('event', $other, $token, $time) !== null
        && $db->query("SELECT feed_token FROM {$prefix}appointments_eventtypes WHERE id={$other}")->fetch_row()[0]
            === 'h1:' . hash_hmac('sha256', 'event:' . $other . ':' . $token, $current->key('feed-token')),
        'A feed fetched while the change starts is served and moves to the new key');

    $bridge = new BookingCalendarBridge(new TeamServices($joomlaDb, $site, new Registry($params()), static fn (): DateTimeImmutable => $time));
    $copy = (new ReflectionMethod($bridge, 'booking'))->invoke($bridge, (int) $first['id']);
    $check($copy['invitee_email'] === $after[(int) $first['id']]['invitee_email'] && $copy['invitee_name'] === $after[(int) $first['id']]['invitee_name'],
        'A calendar worker that began before the change writes complete entries');

    $staffScope->finish();
    $staffScope->finishAttempt();
    $cleanup->retry('gone@example.test');
    $check(!PrivacyStaffCleanup::pending($joomlaDb, $privacyRequest, true) && $cleanup->pending() === 0,
        'A removal of personal data that began before the change can be finished after it');

    // Readers that chose their key before the change: rows and key always belong together.
    $stale = static function () use ($joomlaDb, $site): void {
        (new ReflectionProperty(ServerKey::class, 'cached'))->setValue(null, ['database' => $joomlaDb,
            'secret' => (string) (new JConfig())->secret, 'provider' => $site, 'state' => null]);
    };
    $stale();
    $ics = (string) preg_replace('/\r\n[ \t]/', '', (new FeedService($joomlaDb, $site))->export((int) $late['id'])['body']);
    $stale();
    $found = iterator_to_array((new PrivacyService($joomlaDb, new Registry($params())))->bookings('late@example.test'), false);
    $stale();
    $records = new BookingRecords($joomlaDb, $site);
    $matches = iterator_to_array($records->findByEmail('late@example.test', 1), false);
    $check(str_contains($ics, 'late@example.test') && array_column($found, 'id') == [$late['id']] && $found[0]['invitee_name'] === $lateRow['invitee_name']
        && array_column($matches, 'id') == [$late['id']] && $records->unreadable() === 0, 'An export that began before the change is complete');

    // --- Writers that come late --------------------------------------------------------------------------------
    $key = ServerKey::fromApplication($joomlaDb);
    $blocked = static function (string $lock) use ($holder, $prefix): bool {
        $holder->query('SET SESSION innodb_lock_wait_timeout=1');
        $holder->query('START TRANSACTION');

        try {
            $holder->query("SELECT active FROM {$prefix}appointments_server_key WHERE id=1 " . $lock);

            return false;
        } catch (mysqli_sql_exception $e) {
            return $e->getCode() === 1205;
        } finally {
            $holder->query('ROLLBACK');
        }
    };
    $check(ServerKey::reading($joomlaDb, static fn (): bool => $blocked('FOR UPDATE')) && !$blocked('FOR UPDATE'),
        'A reader keeps a change of the key out until its rows are read');
    $joomlaDb->transactionStart();
    ServerKey::refresh($joomlaDb);
    $check($blocked('FOR UPDATE') && !$blocked('LOCK IN SHARE MODE'), 'A writer keeps a change of the key out until it commits, but no other writer');
    $joomlaDb->transactionRollback();
    $check(!$blocked('FOR UPDATE'), 'After it ended, a change can start');

    $holder->query('START TRANSACTION');
    $holder->query("SELECT GET_LOCK('" . $db->real_escape_string($name = 'appointments-server-key-'
        . substr(hash('sha256', (new JConfig())->db . '|' . $prefix), 0, 32)) . "', 0)");
    $before = $dump(['ratelimit']);
    $html = $post('finish');
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_BUSY') && $dump(['ratelimit']) === $before, 'While the options are being saved no change runs');
    $untouched = $fixture->stored((int) $late['id']);

    try {
        (new PrivacyService($joomlaDb, new Registry($params())))->remove('late@example.test', $time);
        $waited = false;
    } catch (ServerKeyException $e) {
        $waited = $e->getMessage() === 'COM_APPOINTMENTS_SERVER_KEY_ERROR_BUSY';
    }

    $check($waited && $fixture->stored((int) $late['id']) === $untouched, 'A removal of personal data does not start during a change');
    $holder->query("SELECT RELEASE_LOCK('{$name}')");
    $holder->query('COMMIT');

    // A value written with the former key by a request the locks did not reach is moved, one booking at a time.
    $sealed = (new BookingData($site))->seal($bookings($current)[(int) $second['id']]);
    $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ' . ($sealed[$column] === null ? 'NULL'
        : "'" . $db->real_escape_string($sealed[$column]) . "'"), BookingData::COLUMNS));
    $db->query("UPDATE {$prefix}appointments_bookings SET {$set} WHERE id={$second['id']}");
    // Also when the site secret was changed before this change is finished.
    $changed = new ServerKey($joomlaDb, bin2hex(random_bytes(16)), KEY_FILE);
    $check(hash_equals($site->key('feed-token'), $changed->former()->key('feed-token')) && hash_equals($current->key('booking-data'), $changed->current()->key('booking-data')),
        'A change of the site secret before the end takes neither the former key nor the new one away');
    $change = new ServerKeyChange($joomlaDb, $changed);
    $joomlaDb->transactionStart();
    $change->catchUpBooking($fixture->stored((int) $second['id']));
    $untouched = $fixture->stored((int) $first['id']);
    $change->catchUpBooking($untouched);
    $joomlaDb->transactionCommit();
    $check($bookings($current) === $after + $bookings($current) && $fixture->stored((int) $first['id']) === $untouched,
        'A late booking under the former key is moved unchanged, the others are not written');
    $setParams(['conference_jitsi_jwt_secret' => (new OptionSecretCipher($site))->seal('conference_jitsi_jwt_secret', $jwtSecret),
        BookingData::MIGRATION_OPTION => BookingData::migrationDoneMarker($site)]);
    $change->catchUp();
    $check((new OptionSecretCipher($current))->open('conference_jitsi_jwt_secret', (string) $params()['conference_jitsi_jwt_secret']) === $jwtSecret
        && BookingData::migrationDone((string) $params()[BookingData::MIGRATION_OPTION], $current), 'Options that were saved from an older form are moved as well');

    $html = $guest->request($oldLink);
    $check($guest->status === 404 && str_contains($plain($html), 'This link is no longer valid. This click has not changed anything about your appointment.')
        && str_contains($plain($html), 'or contact us.'), 'A link from before the change shows the page that says so');
    $guest->request($link($current, $first, 'cancel'));
    $check($guest->status === 200 && (int) $fixture->row((int) $first['id'])['state'] === (int) $first['state'], 'A new link opens the same, unchanged appointment');
    $html = $open->request($openPath, $openForm);
    $check($open->status === 200 && preg_match('/Appointment (?:received|confirmed)/', $html) === 1, 'A form that was open during the change is still accepted');

    $guest->request($feeds['event']);
    $digest = (string) $db->query("SELECT feed_token FROM {$prefix}appointments_eventtypes WHERE id={$event}")->fetch_row()[0];
    parse_str((string) parse_url($feeds['event'], PHP_URL_QUERY), $query);
    $check($guest->status === 200 && $digest === 'h1:' . hash_hmac('sha256', 'event:' . $event . ':' . $query['token'], $current->key('feed-token')),
        'A calendar feed keeps its address and moves to the new key when it is fetched');

    $mails = AppointmentsMail::snapshot();
    $ran = $reminders();
    $messages = AppointmentsMail::messagesSince($mails);
    $mailed = $linkOf($messages, 'invitee@example.test', 'reschedule');
    $mailed === '' || $guest->request($mailed);
    $check($ran && $mailed !== '' && $guest->status === 200, 'The reminder after the change contains valid links');
    $moderators = 0;

    foreach ($messages as $mime) {
        preg_match_all('~https://meet\.example\.com/([A-Za-z0-9_-]+)\?jwt=[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.~',
            (string) preg_replace("/\r\n[ \t]/", '', AppointmentsMail::decoded($mime)), $found, PREG_SET_ORDER);

        foreach ($found as [, $room, $claims]) {
            $claims = json_decode((string) base64_decode(strtr($claims, '-_', '+/')), true);
            $moderators += $room === $first['conference_room'] && ($claims['context']['user']['moderator'] ?? false) === true ? 1 : 0;
        }
    }

    $check($moderators > 0, 'The host still gets the moderator link of the existing video room');

    // An address that does not open: no mail, and no note that there was one.
    $stored = $fixture->stored((int) $first['id']);
    $broken = substr($stored['invitee_email'], 0, -6) . (substr($stored['invitee_email'], -6, 1) === 'A' ? 'B' : 'A') . substr($stored['invitee_email'], -5);
    $db->query("UPDATE {$prefix}appointments_bookings SET invitee_email='{$broken}', reminder_sent_utc=NULL WHERE id={$first['id']}");
    $mails = AppointmentsMail::snapshot();
    $result = (new SchedulerService($joomlaDb, new Registry($params())))->reminders($time);
    $check($result['failed'] === 1 && $result['sent'] === 0 && AppointmentsMail::messagesSince($mails) === [] && $fixture->stored((int) $first['id'])['reminder_sent_utc'] === null,
        'A reminder whose address does not open is reported as failed and not marked as sent');
    $db->query("UPDATE {$prefix}appointments_bookings SET invitee_email='" . $db->real_escape_string($stored['invitee_email']) . "', reminder_sent_utc="
        . ($stored['reminder_sent_utc'] === null ? 'NULL' : "'" . $db->real_escape_string($stored['reminder_sent_utc']) . "'") . " WHERE id={$first['id']}");

    // --- Finishing, and a later change ---------------------------------------------------------------------
    $html = $post('start');
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_NOT_READY') && $state() === $now, 'No second change starts while one is unfinished');
    $check($unstored('finish') && $state() === $now && count($fileKeys()) === 2, 'When the end of a change is not stored, the former key stays in the file');
    $html = $post('finish');
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_FINISHED') && $state() === ['active' => $now['active'], 'former' => '', 'team' => '']
        && $opens(appointments_test_keys()), 'Finishing removes the former key');
    // Options from Joomla's cache, or of a request that began before the change.
    $cached = new ConferenceService($joomlaDb, new Registry(['conference_jitsi_jwt_secret' => (new OptionSecretCipher($site))->seal('conference_jitsi_jwt_secret', $jwtSecret)]));
    $check((new ReflectionMethod($cached, 'jwtSecret'))->invoke($cached) === $jwtSecret, 'Options cached before the change do not disturb the video links');
    parse_str((string) parse_url($feeds['host'], PHP_URL_QUERY), $query);
    // A fetch that began before the change was finished: it was given the former key.
    $fetch = new FeedService($joomlaDb, $current, $site);
    $digest = static fn (): string => (string) $db->query("SELECT feed_token FROM {$prefix}appointments_hosts WHERE user_id={$fixture->host}")->fetch_row()[0];
    $before = $digest();
    // One that began before the change itself: the former key is the only one it knows.
    $older = new FeedService($joomlaDb, $site);
    $check($fetch->download('host', $fixture->host, $query['token'], $time) === null
        && $older->download('host', $fixture->host, $query['token'], $time) === null && $digest() === $before,
        'A fetch that began before the change or before its end neither opens nor revives the address');
    $guest->request($feeds['host']);
    $check($guest->status === 404, 'A feed address nobody fetched in between no longer works');
    $guest->request($feeds['event']);
    $check($guest->status === 200, 'A feed address that was fetched in between still works');

    $compare = $bookings(appointments_test_keys());
    $mails = AppointmentsMail::snapshot();
    // A caller's transaction whose view of the database is older than the change.
    $joomlaDb->transactionStart();
    ServerKey::fromApplication($joomlaDb)->state();
    $html = $post('start');

    try {
        $ics = (string) preg_replace('/\r\n[ \t]/', '', (new FeedService($joomlaDb))->export((int) $late['id'])['body']);
        $found = iterator_to_array((new PrivacyService($joomlaDb, new Registry($params())))->bookings('late@example.test'), false);
        $row = (new ReflectionMethod(ConferenceService::class, 'booking'))->invoke(new ConferenceService($joomlaDb, new Registry()), (int) $late['id'], false);
        $nested = str_contains($ics, 'late@example.test') && array_column($found, 'id') == [$late['id']]
            && $found[0]['invitee_email'] === 'late@example.test' && $row['invitee_email'] === 'late@example.test';
    } finally {
        $joomlaDb->transactionRollback();
        ServerKey::reset();
    }

    $check($nested, 'A reader inside a transaction from before the change opens the rows it sees with the key they are sealed with');
    $rotated = $state();
    $check($says($html, 'COM_APPOINTMENTS_SERVER_KEY_STARTED') && $rotated['former'] === $now['active'] && $rotated['active'] !== $now['active']
        && count($fileKeys()) === 2 && $bookings(appointments_test_keys()) === $compare && AppointmentsMail::messagesSince($mails) === [],
        'A later change moves the data to another new key, unchanged and without an email');
    // A request whose view of the database is older than the end of the change, and the file newer.
    $joomlaDb->transactionStart();
    $view = ServerKey::fromApplication($joomlaDb)->state();
    $post('finish');
    ServerKey::reset();

    try {
        $settled = $view['former'] === $now['active'] && ServerKey::fromApplication($joomlaDb)->state() === $view
            && hash_equals(appointments_test_keys()->key('signed-link'), KeyProvider::fromApplication()->key('signed-link'))
            && ServerKey::fromApplication($joomlaDb)->former() === null;
    } finally {
        $joomlaDb->transactionRollback();
        ServerKey::reset();
    }

    $check($settled, 'A request that reads the row before and the file after the end of a change works');
    $check(array_keys($fileKeys()) === [$rotated['active']] && $bookings(appointments_test_keys()) === $compare, 'After finishing, the file holds the new key only');

    // --- A key that is missing or does not fit ----------------------------------------------------------------
    $content = (string) file_get_contents(KEY_FILE);
    $restore = static function () use ($content, $owner): void {
        file_put_contents(KEY_FILE, $content);
        chown(KEY_FILE, $owner[0]);
        chgrp(KEY_FILE, $owner[1]);
        chmod(KEY_FILE, 0600);
    };
    // A process that stopped between the commit and the mark in the file.
    file_put_contents(KEY_FILE, str_replace('"adopted":true', '"adopted":false', $content, $marks));
    $admin->request(SYSTEM_PAGE);
    $check($marks === 1 && file_get_contents(KEY_FILE) === $content, 'The next request marks a key file in use that was not marked yet');
    // A retired key whose removal failed: named while the folder cannot be written, then removed by itself.
    $data = json_decode(substr($content, strpos($content, "\n") + 1), true);
    $data['keys'][$extra = 'k' . str_repeat('1', 31)] = base64_encode($root = random_bytes(32));
    $data['checks'][$extra] = hash('sha256', 'com_appointments:server-key-check:' . $root);
    file_put_contents(KEY_FILE, strstr($content, "\n", true) . "\n" . json_encode($data) . "\n");
    chown($folder, 'root');

    try {
        $html = $admin->request(SYSTEM_PAGE);
        $guest->request(appointments_page($event));
        $kept = count($fileKeys());
    } finally {
        chown($folder, $owner[0]);
    }

    $check($kept === 2 && $guest->status === 200 && $says($html, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_RETIRED_FIX'),
        'A retired key that could not be removed is named in the system check and disturbs nothing');
    $html = $admin->request(SYSTEM_PAGE);
    $check(file_get_contents(KEY_FILE) === $content && !$says($html, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_RETIRED_FIX'),
        'As soon as the folder can be written, the next request removes it');
    $page = appointments_page($event);
    $row = $db->query("SELECT * FROM {$prefix}appointments_server_key")->fetch_assoc();
    $before = $dump(['server_key', 'ratelimit']);
    $cases = [
        'A missing key file' => ['MISSING', static fn () => unlink(KEY_FILE)],
        'A damaged key file' => ['DAMAGED', static fn () => file_put_contents(KEY_FILE, substr($content, 0, -20))],
        'A key file with an altered key' => ['DAMAGED', static fn () => file_put_contents(KEY_FILE,
            str_replace($encoded = json_encode($fileKeys()[$rotated['active']]), '"' . ($encoded[1] === 'A' ? 'B' : 'A') . substr($encoded, 2), $content))],
        'A key file of another installation' => ['WRONG_FILE', static fn () => file_put_contents(KEY_FILE,
            str_replace($rotated['active'], 'k' . str_repeat('0', 31), $content))],
        'A key file the website may not read' => ['UNREADABLE', static fn () => chown(KEY_FILE, 'root')],
        'A database without the entry for the key' => ['STATE_LOST', static fn () => $db->query("DELETE FROM {$prefix}appointments_server_key")],
    ];

    foreach ($cases as $case => [$reason, $damage]) {
        $damage();

        try {
            clearstatcache();
            $existed = is_file(KEY_FILE);
            $public = $guest->request($page);
            $publicStatus = $guest->status;
            $guest->request('/index.php');
            $home = $guest->status;
            $admin->request('/administrator/index.php');
            $dashboard = $admin->status;
            $system = $admin->request(SYSTEM_PAGE);
            clearstatcache();
            $check($publicStatus === 503 && str_contains($plain($public), 'Appointment booking is not available at the moment') && $home === 200
                && $dashboard === 200 && $admin->status === 200 && $says($system, 'COM_APPOINTMENTS_SERVER_KEY_ERROR_' . $reason)
                && !str_contains($system, 'value="serverkey.start"') && $existed === is_file(KEY_FILE)
                && $dump(['server_key', 'ratelimit']) === $before,
                $case . ' closes the appointments with a clear message, keeps the rest of the website up and creates no new key');
        } finally {
            $restore();
            $db->query("REPLACE INTO {$prefix}appointments_server_key (id,active,former,team,changed_utc)"
                . " VALUES (1,'{$row['active']}','{$row['former']}','{$row['team']}','{$row['changed_utc']}')");
        }
    }

    $guest->request($page);
    $check($guest->status === 200 && $bookings(appointments_test_keys()) === $compare, 'With the key file restored, everything works again');
    chmod(KEY_FILE, 0644);
    $html = $admin->request(SYSTEM_PAGE);
    chmod(KEY_FILE, 0600);
    $check($says($html, 'COM_APPOINTMENTS_SYSTEM_SERVER_KEY_EXPOSED_FIX'), 'The system check warns about a key file other accounts may read');

    // --- Internet calendars in use keep the key they were created with --------------------------------------------
    $legacy();
    ServerKey::reset();
    $setParams([BookingData::MIGRATION_OPTION => BookingData::migrationDoneMarker($site),
        'conference_jitsi_jwt_secret' => (new OptionSecretCipher($site))->seal('conference_jitsi_jwt_secret', $jwtSecret)]);
    $db->query("INSERT INTO {$prefix}appointments_user_keys (user_id, public_key, password_salt, pwhash_opslimit, pwhash_memlimit, row_mac, created_utc, modified_utc)"
        . " VALUES ({$fixture->host}, REPEAT(CHAR(1),32), REPEAT(CHAR(2),16), 1, 1, REPEAT(CHAR(0),32), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $post('start');
    $started = $state();
    $post('finish');
    $kept = $state();
    $admin->request(SYSTEM_PAGE);
    $file = $fileKeys();
    $with = appointments_test_keys();
    $check($started !== null && $started['team'] !== '' && $started['former'] === $started['team'] && $kept === ['active' => $started['active'], 'former' => '', 'team' => $started['team']]
        && count($file) === 2 && hash_equals((string) (new JConfig())->secret, (string) base64_decode($file[$kept['team']] ?? '', true)),
        'With internet calendars in use, their previous key is kept in the key file, also after finishing');
    $check(hash_equals($site->key(KeyProvider::PURPOSE_TEAM_LOG), $with->key(KeyProvider::PURPOSE_TEAM_LOG))
        && !hash_equals($site->key('signed-link'), $with->key('signed-link')) && !hash_equals($site->key('booking-data'), $with->key('booking-data')),
        'The internet calendars use it, everything else uses the new key');
    $post('start');
    $post('finish');
    $again = $state();
    $check($again['active'] !== $kept['active'] && $again['team'] === $kept['team'] && count($fileKeys()) === 2
        && hash_equals($site->key(KeyProvider::PURPOSE_TEAM_LOG), appointments_test_keys()->key(KeyProvider::PURPOSE_TEAM_LOG)), 'A later change keeps it as well');

    // --- A database from before the key of its own, with the newer key file still there --------------------------------
    $row = $db->query("SELECT * FROM {$prefix}appointments_server_key")->fetch_assoc();
    $aside = dirname(KEY_FILE) . '/server-key-old.php';
    $db->query("DELETE FROM {$prefix}appointments_server_key");

    try {
        $guest->request($page = appointments_page($event));
        $closed = $guest->status;
        rename(KEY_FILE, $aside);
        $guest->request($page);
        $opened = $guest->status;
        $direct = $guest->request('/administrator/components/com_appointments-data/server-key-old.php');
        $check($closed === 503 && $opened === 200 && trim($direct) === '' && !is_file(KEY_FILE),
            'With the key file renamed, a database from before works with the site secret again, and the renamed file shows nothing');
    } finally {
        is_file($aside) && rename($aside, KEY_FILE);
        $db->query("REPLACE INTO {$prefix}appointments_server_key (id,active,former,team,changed_utc)"
            . " VALUES (1,'{$row['active']}','{$row['former']}','{$row['team']}','{$row['changed_utc']}')");
    }
} catch (Throwable $e) {
    // The message of a test failure, without arguments: they could hold a key.
    echo 'FAIL ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ': ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    $db->query('DROP TRIGGER IF EXISTS suite_server_key');
    $db->query("DELETE FROM {$prefix}appointments_close_credentials WHERE secret LIKE 'v%' AND modified_utc='2026-01-01 00:00:00'");
    $db->query("DELETE FROM {$prefix}appointments_close_delivery");
    $db->query("DELETE FROM {$prefix}appointments_privacy_cleanup WHERE payload='fixture-generation'");
    $db->query("DELETE FROM {$prefix}appointments_privacy_cleanup WHERE request_id={$privacyRequest}");
    $db->query("DELETE FROM {$prefix}appointments_privacy_staff WHERE request_id={$privacyRequest}");
    $db->query("DELETE FROM {$prefix}appointments_user_keys WHERE user_id={$fixture->host}");
    $fixture->cleanup();
}

echo $failed === 0 ? "All server key tests passed.\n" : "{$failed} server key test(s) failed.\n";
exit($failed === 0 ? 0 : 1);
