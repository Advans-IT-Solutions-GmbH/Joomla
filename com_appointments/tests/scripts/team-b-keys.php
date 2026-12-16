<?php
/**
 * Work package B: encryption and keys, against the real database of the test
 * site. The key service runs in this process with Joomla booted; the sign-in
 * with password and second factor runs over HTTP like a browser.
 *
 * Data: two fixture accounts, one calendar row, the recovery key. Everything is
 * removed at the end; the recovery key only when this part created it.
 */

use Advans\Component\Appointments\Administrator\Helper\Team\AppPassword;
use Advans\Component\Appointments\Administrator\Helper\Team\CalendarKey;
use Advans\Component\Appointments\Administrator\Helper\Team\CalendarRole;
use Advans\Component\Appointments\Administrator\Helper\Team\CipherSuite;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\Team\StoredObject;
use Advans\Component\Appointments\Administrator\Helper\Team\TeamException;
use Advans\Component\Appointments\Administrator\Helper\Team\TeamStates;
use Advans\Component\Appointments\Administrator\Service\Team\CalendarService;
use Advans\Component\Appointments\Administrator\Service\Team\EpochAnchor;
use Advans\Component\Appointments\Administrator\Service\Team\EpochAnchorInterface;
use Advans\Component\Appointments\Administrator\Service\Team\GrantService;
use Advans\Component\Appointments\Administrator\Service\Team\KeyService;
use Advans\Component\Appointments\Administrator\Service\Team\TeamServices;

require_once __DIR__ . '/appointments-serverkey.php';

return static function (TeamSuite $suite): void {
    $suite->test('No recovery key and no user key exist after installation', static function () use ($suite) {
        return $suite->count("SELECT COUNT(*) FROM {$suite->prefix}appointments_keyring") === 0
            && $suite->count("SELECT COUNT(*) FROM {$suite->prefix}appointments_user_keys") === 0;
    });

    $suite->test('B: earlier work packages left no calendar keys for a different recovery key', static function () use ($suite) {
        return $suite->count("SELECT COUNT(*) FROM {$suite->prefix}appointments_calendar_keys") === 0
            && $suite->count("SELECT COUNT(*) FROM {$suite->prefix}appointments_calendar_key_wraps") === 0;
    });

    $suite->test('User keys store only a public key and a wrapped secret', static function () use ($suite) {
        return $suite->columns('appointments_user_keys') === ['user_id', 'key_version', 'public_key', 'password_wrapped', 'password_salt', 'pwhash_opslimit', 'pwhash_memlimit', 'device_epoch', 'row_mac', 'created_utc', 'modified_utc'];
    });

    $suite->test('libsodium is available on the test server', static function () {
        return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') && function_exists('sodium_crypto_box_seal') && function_exists('sodium_crypto_pwhash');
    });

    require_once __DIR__ . '/appointments-joomla.php';
    require_once __DIR__ . '/appointments-http.php';

    $db = $suite->db;
    $p = $suite->prefix;
    $tag = 'teamb' . bin2hex(random_bytes(4));
    // The key service reads the epoch anchor outside the component folder. This
    // process may run as another system user than the web server, so a file it
    // creates is removed again at the end.
    $anchorFile = JPATH_ADMINISTRATOR . '/components/com_appointments-data/epochs.php';
    $st = ['users' => [], 'calendar' => 0, 'createdRecovery' => false, 'anchorExisted' => is_file($anchorFile), 'anchorDir' => is_dir(\dirname($anchorFile))];
    $services = TeamServices::fromApplication();
    /** @var KeyService $keys */
    $keys = $services->keys();

    $user = static function (string $name, string $password) use ($db, $p, $tag, &$st): int {
        $hash = $db->real_escape_string(password_hash($password, PASSWORD_BCRYPT));
        $login = $tag . $name;
        $db->query("INSERT INTO {$p}users (name,username,email,password,block,sendEmail,registerDate,params) VALUES ('{$login}','{$login}','{$login}@example.test','{$hash}',0,0,UTC_TIMESTAMP(),'{}')");
        $id = (int) $db->insert_id;
        $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$id}, 2)");
        $st['users'][] = $id;

        return $id;
    };
    $hex = static fn (string $bytes): string => "X'" . bin2hex($bytes) . "'";
    $row = static function (string $sql) use ($db): ?array {
        $result = $db->query($sql);

        return $result ? ($result->fetch_assoc() ?: null) : null;
    };
    $refusal = static function (callable $fn): int {
        try {
            $fn();
        } catch (TeamException $e) {
            return $e->getCode();
        }

        return 0;
    };

    $ownerPassword = 'Owner-' . bin2hex(random_bytes(6)) . '!';
    $memberPassword = 'Member-' . bin2hex(random_bytes(6)) . '!';
    $owner = $user('owner', $ownerPassword);
    $member = $user('member', $memberPassword);

    // ------------------------------------------------------------------
    // Recovery key
    // ------------------------------------------------------------------

    $recovery = '';

    if ($suite->isStub(GrantService::class) || !str_starts_with($suite->base, 'https://')) {
        $suite->pending('B: a no-grant backend administrator unlocks recovery only after a real second factor', 'C and HTTPS');
    } else {
        $suite->test('B: backend recovery and own calendar creation require a real password and second factor', static function () use ($suite, $db, $p, $user, $owner, $keys, $hex) {
            if ((int) $db->query("SELECT COUNT(*) FROM {$p}appointments_keyring WHERE purpose='recovery'")->fetch_row()[0] !== 0) {
                throw new \RuntimeException('Bootstrap regression needs an empty recovery keyring.');
            }

            $password = 'Bootstrap-' . bin2hex(random_bytes(12)) . '!';
            $admin = $user('bootstrap', $password);
            $holderPassword = 'Holder-' . bin2hex(random_bytes(12)) . '!';
            $holder = $user('bootstrap-holder', $holderPassword);
            $keys->createUserKey($holder, $holderPassword)->wipe();
            $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$admin}, 8)");
            $username = (string) $db->query("SELECT username FROM {$p}users WHERE id = {$admin}")->fetch_row()[0];
            $totp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
            $options = $db->real_escape_string(json_encode(['key' => $totp]));
            $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on) VALUES ({$admin}, 'Bootstrap', 'totp', 1, '{$options}', UTC_TIMESTAMP())");
            $record = (int) $db->insert_id;
            $componentParams = (string) $db->query("SELECT params FROM {$p}extensions WHERE type='component' AND element='com_appointments'")->fetch_row()[0];
            $usersParams = (string) $db->query("SELECT params FROM {$p}extensions WHERE type='component' AND element='com_users'")->fetch_row()[0];
            $pluginEnabled = (int) $db->query("SELECT enabled FROM {$p}extensions WHERE type='plugin' AND folder='user' AND element='appointments'")->fetch_row()[0];
            $params = json_decode($componentParams, true, 512, JSON_THROW_ON_ERROR);
            $params['teamcal_enabled'] = 1;
            $users = json_decode($usersParams, true, 512, JSON_THROW_ON_ERROR);
            // Prove optional MFA, not incidental membership in a forced group.
            $users['forceMFAUserGroups'] = [];
            $users['neverMFAUserGroups'] = [];
            $gate = bin2hex(random_bytes(32));
            $probeName = 'teamb-bootstrap-' . bin2hex(random_bytes(8)) . '.php';
            $probeFile = JPATH_ADMINISTRATOR . '/' . $probeName;
            $calendar = 0;
            $probe = <<<'PHP'
<?php
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals('__GATE__', (string) ($_POST['gate'] ?? ''))) {
    http_response_code(404);
    exit;
}
define('_JEXEC', 1);
require __DIR__ . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
$container = \Joomla\CMS\Factory::getContainer();
$container->alias('session', 'session.web.administrator')
    ->alias(\Joomla\Session\SessionInterface::class, 'session.web.administrator');
$app = $container->get(\Joomla\CMS\Application\AdministratorApplication::class);
\Joomla\CMS\Factory::$application = $app;
$app->getSession()->start();
$app->loadLanguage($container->get(\Joomla\CMS\Language\LanguageFactoryInterface::class)->createLanguage('en-GB'));
$app->createExtensionNamespaceMap();
$app->bootComponent('com_appointments');
$services = \Advans\Component\Appointments\Administrator\Service\Team\TeamServices::fromApplication();
$backendAdmin = new \ReflectionMethod($services->keySession(), 'isBackendKeyAdministrator');
$ordinaryUserExcluded = $app->isClient('administrator')
    && !$backendAdmin->invoke($services->keySession(), __ORDINARY_USER__);
$identity = $app->getIdentity();
$id = (int) ($identity->id ?? 0);
if (($_POST['silent'] ?? '') === '1' && $id > 0) {
    $services->keySession()->onLogin($id, '');
}
$unlocked = false;
$context = null;
try {
    if (($_POST['inspect_only'] ?? '') !== '1') {
        $context = $services->keySession()->requireUnlocked();
        $unlocked = true;
    }
} catch (\Advans\Component\Appointments\Administrator\Helper\Team\TeamException $e) {
    if ($e->getCode() !== 423) {
        throw $e;
    }
}
$created = false;
$recovered = false;
if ($unlocked && $identity->authorise('core.admin', 'com_appointments') && ($_POST['create'] ?? '') === '1') {
    $secret = $services->keys()->createRecoveryKey($id);
    $created = $services->keys()->recoveryFingerprint() !== null;
    $services->keys()->createCalendarKeys(__CALENDAR__, __HOLDER__);
    $ring = $services->keys()->recoverKeyring(__CALENDAR__, $secret);
    $recovered = $ring !== null;
    $ring?->wipe();
    \Advans\Component\Appointments\Administrator\Helper\Team\CipherSuite::wipe($secret);
}
$noKey = $context !== null && $services->keys()->openKeyring(__CALENDAR__, $context) === null;
$context?->wipe();
header('Content-Type: application/json');
echo json_encode([
    'unlocked' => $unlocked,
    'created' => $created,
    'recovered' => $recovered,
    'noAudience' => $services->grants()->audienceOf($id) === 'none',
    'noCalendars' => $services->grants()->calendarsFor($id) === [],
    'noAccess' => $services->grants()->accessFor($id, __CALENDAR__) === null,
    'noKey' => $noKey,
    'ordinaryUserExcluded' => $ordinaryUserExcluded,
    'passed' => (int) $app->getSession()->get('com_users.mfa_checked', 0) === 1,
]);
PHP;
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
                CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            $request = static function (string $path, ?array $data = null) use ($curl, $suite): string {
                curl_setopt_array($curl, [CURLOPT_URL => $suite->base . $path, CURLOPT_POST => $data !== null]);

                if ($data !== null) {
                    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
                }

                $response = curl_exec($curl);

                if ($response === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
                    throw new \RuntimeException('Bootstrap fixture request failed.');
                }

                return $response;
            };
            $token = static function (string $html): string {
                if (!preg_match('/name="([a-f0-9]{32})"\s+value="1"/', $html, $match)) {
                    throw new \RuntimeException('Bootstrap fixture form token missing.');
                }

                return $match[1];
            };
            $inspect = static fn (bool $create = false, bool $inspectOnly = false, bool $silent = false): array => json_decode($request('/administrator/' . $probeName, [
                'gate' => $gate, 'create' => $create ? '1' : '0', 'inspect_only' => $inspectOnly ? '1' : '0',
                'silent' => $silent ? '1' : '0',
            ]), true, 512, JSON_THROW_ON_ERROR);

            try {
                $uri = bin2hex(random_bytes(16));
                $db->query("INSERT INTO {$p}appointments_calendars (uri, title, owner_user_id, row_mac, created_utc, modified_utc) VALUES ('{$uri}', 'Bootstrap isolation', {$holder}, " . $hex(str_repeat("\0", 32)) . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
                $calendar = (int) $db->insert_id;
                $mac = $keys->rowMac('calendars', ['id' => $calendar, 'uri' => $uri, 'owner_user_id' => $holder, 'allow_external' => 0, 'state' => 1]);
                $db->query("UPDATE {$p}appointments_calendars SET row_mac=" . $hex($mac) . " WHERE id={$calendar}");
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string(json_encode($params, JSON_THROW_ON_ERROR)) . "' WHERE type='component' AND element='com_appointments'");
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string(json_encode($users, JSON_THROW_ON_ERROR)) . "' WHERE type='component' AND element='com_users'");
                $db->query("UPDATE {$p}extensions SET enabled=1 WHERE type='plugin' AND folder='user' AND element='appointments'");

                if (file_put_contents($probeFile, str_replace(['__GATE__', '__CALENDAR__', '__HOLDER__', '__ORDINARY_USER__'], [$gate, (string) $calendar, (string) $holder, (string) $owner], $probe)) === false) {
                    throw new \RuntimeException('Could not write bootstrap fixture probe.');
                }

                $guest = $inspect();
                $form = $request('/administrator/index.php');
                $request('/administrator/index.php', [
                    'option' => 'com_login', 'task' => 'login', 'username' => $username, 'passwd' => $password,
                    'return' => base64_encode('index.php'), $token($form) => 1,
                ]);
                $pending = $inspect();
                $captive = $request('/administrator/index.php?option=com_users&view=captive');
                $request('/administrator/index.php?option=com_users&task=captive.validate&record_id=' . $record, [
                    'code' => teamBTotp($totp, time()), $token($captive) => 1,
                ]);
                $passed = $inspect(true);
                $recoveryCreated = (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_keyring WHERE purpose='recovery'")->fetch_row()[0] === 1;
                $noImplicitGrants = (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_calendar_grants WHERE user_id={$admin}")->fetch_row()[0] === 0;
                $siteSession = new \Advans\Component\Appointments\Administrator\Service\Team\KeySession(TeamServices::fromApplication());
                $backendAdmin = new \ReflectionMethod($siteSession, 'isBackendKeyAdministrator');
                $notOnSite = !$backendAdmin->invoke($siteSession, $admin);

                $db->query("DELETE FROM {$p}user_usergroup_map WHERE user_id={$admin} AND group_id=8");
                $revokedAdmin = $inspect();
                $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$admin}, 8)");
                $users['neverMFAUserGroups'] = [8];
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string(json_encode($users, JSON_THROW_ON_ERROR)) . "' WHERE type='component' AND element='com_users'");
                $excluded = $inspect();
                $users['neverMFAUserGroups'] = [];
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string(json_encode($users, JSON_THROW_ON_ERROR)) . "' WHERE type='component' AND element='com_users'");
                $db->query("UPDATE {$p}user_mfa SET method='email' WHERE id={$record}");
                $emailOnly = $inspect();
                $db->query("UPDATE {$p}user_mfa SET method='backupcodes' WHERE id={$record}");
                $backupOnly = $inspect();
                $db->query("DELETE FROM {$p}user_mfa WHERE user_id={$admin}");
                $noFactor = $inspect();

                $checks = [
                    'guestLocked' => !$guest['unlocked'],
                    'passwordOnlyLocked' => !$pending['unlocked'] && !$pending['passed'],
                    'totpUnlocks' => $passed['passed'] && $passed['unlocked'],
                    'recoveryCreated' => $passed['created'] && $recoveryCreated,
                    'explicitRecoveryWorks' => $passed['recovered'],
                    'noImplicitCalendarAccess' => $passed['noAudience'] && $passed['noCalendars'] && $passed['noAccess'] && $passed['noKey'] && $noImplicitGrants,
                    'backendOnly' => $notOnSite,
                    'ordinaryUserExcluded' => $passed['ordinaryUserExcluded'] && !$revokedAdmin['unlocked'],
                    'neverMfaExcluded' => !$excluded['unlocked'],
                    'emailExcluded' => !$emailOnly['unlocked'],
                    'backupExcluded' => !$backupOnly['unlocked'],
                    'removedFactorExcluded' => !$noFactor['unlocked'],
                ];

                $teamGroup = (int) ((array) $params['team_groups'])[0];
                $accounts = [];
                $records = [];

                foreach (['own', 'silent', 'no-factor', 'foreign', 'manager', 'new-owner'] as $kind) {
                    $password = 'Calendar-' . bin2hex(random_bytes(12)) . '!';
                    $id = $user('calendar-' . $kind, $password);
                    $accounts[$kind] = ['id' => $id, 'password' => $password];
                    $db->query("INSERT IGNORE INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$id}, {$teamGroup})");

                    if (\in_array($kind, ['own', 'silent', 'no-factor'], true)) {
                        $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$id}, 8)");
                    }

                    if ($kind === 'manager') {
                        $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$id}, 7)");
                    }

                    if (\in_array($kind, ['own', 'silent', 'manager', 'new-owner'], true)) {
                        $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on)"
                            . " VALUES ({$id}, 'Synthetic TOTP', 'totp', 1, '{$options}', UTC_TIMESTAMP())");
                        $records[$kind] = (int) $db->insert_id;
                    }
                }

                $signIn = static function (string $kind, bool $complete) use ($curl, $request, $token, $db, $p, $accounts, $records, $totp): void {
                    curl_setopt($curl, CURLOPT_COOKIELIST, 'ALL');
                    $account = $accounts[$kind];
                    $login = (string) $db->query("SELECT username FROM {$p}users WHERE id={$account['id']}")->fetch_row()[0];
                    $form = $request('/administrator/index.php');
                    $request('/administrator/index.php', [
                        'option' => 'com_login', 'task' => 'login', 'username' => $login, 'passwd' => $account['password'],
                        'return' => base64_encode('index.php'), $token($form) => 1,
                    ]);

                    if ($complete) {
                        $captive = $request('/administrator/index.php?option=com_users&view=captive');
                        $request('/administrator/index.php?option=com_users&task=captive.validate&record_id=' . $records[$kind], [
                            'code' => teamBTotp($totp, time()), $token($captive) => 1,
                        ]);
                    }
                };
                $save = static function (int $ownerId, string $title) use ($request, $token): string {
                    $form = $request('/administrator/index.php?option=com_appointments&view=calendar&layout=edit');

                    return $request('/administrator/index.php?option=com_appointments&task=calendars.save', [
                        'id' => 0, 'jform' => ['title' => $title, 'owner_user_id' => $ownerId], $token($form) => 1,
                    ]);
                };
                $noRows = static function (int $id) use ($db, $p): bool {
                    return (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_user_keys WHERE user_id={$id}")->fetch_row()[0] === 0
                        && (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_calendars WHERE owner_user_id={$id}")->fetch_row()[0] === 0;
                };
                $language = \Joomla\CMS\Factory::getApplication()->getLanguage();
                $language->load('com_appointments', JPATH_ADMINISTRATOR, 'en-GB', true);
                $ownerKeyText = $language->_('COM_APPOINTMENTS_TEAM_C_ERROR_OWNER_KEY');
                $lockedText = $language->_('COM_APPOINTMENTS_TEAM_B_ERROR_KEYS_LOCKED');
                $ownCalendar = 0;

                try {
                    $ownId = $accounts['own']['id'];
                    $signIn('own', false);
                    $beforeFactor = $inspect(false, true);
                    $save($ownId, 'Synthetic unconfirmed own calendar');
                    $checks['ownPasswordOnlyDoesNotCreateKeyOrCalendar'] = !$beforeFactor['passed'] && $noRows($ownId);
                    $captive = $request('/administrator/index.php?option=com_users&view=captive');
                    $request('/administrator/index.php?option=com_users&task=captive.validate&record_id=' . $records['own'], [
                        'code' => teamBTotp($totp, time()), $token($captive) => 1,
                    ]);
                    $request('/administrator/index.php?option=com_appointments&view=calendar&layout=edit');
                    $checks['ownRealFactorDoesNotInitializeOnGet'] = $inspect(false, true)['passed'] && $noRows($ownId);
                    $save($ownId, 'Synthetic authenticated own calendar');
                    $ownCalendar = (int) $db->query("SELECT COALESCE(MAX(id),0) FROM {$p}appointments_calendars WHERE owner_user_id={$ownId}")->fetch_row()[0];
                    $ownKeys = $keys->unlockWithPassword($ownId, $accounts['own']['password']);
                    $ring = $ownKeys === null ? null : $keys->openKeyring($ownCalendar, $ownKeys);
                    $checks['ownPostCreatesRealKeyCalendarAndWrap'] = $ownCalendar > 0 && $ring !== null;
                    $ring?->wipe();
                    $ownKeys?->wipe();
                    $foreignId = $accounts['foreign']['id'];
                    $refused = $save($foreignId, 'Synthetic foreign owner without key');
                    $checks['foreignOwnerIsNeverInitialized'] = $noRows($foreignId)
                        && str_contains($refused, $ownerKeyText)
                        && !str_contains($refused, 'COM_APPOINTMENTS_TEAM_C_ERROR_OWNER_KEY');

                    $administration = new TeamServices(
                        \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class),
                        appointments_test_keys(),
                        new \Joomla\Registry\Registry($params),
                        static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
                    );
                    foreach (['manager', 'new-owner'] as $kind) {
                        $keys->createUserKey($accounts[$kind]['id'], $accounts[$kind]['password'])->wipe();
                    }
                    $ownKeys = $keys->unlockWithPassword($ownId, $accounts['own']['password']);
                    try {
                        $administration->grants()->grant($ownId, $ownCalendar, $accounts['manager']['id'], CalendarRole::Manage, $ownKeys);
                    } finally {
                        $ownKeys?->wipe();
                    }
                    $ownershipState = static function () use ($db, $p, $ownCalendar): string {
                        return hash('sha256', serialize([
                            $db->query("SELECT owner_user_id FROM {$p}appointments_calendars WHERE id={$ownCalendar}")->fetch_row(),
                            $db->query("SELECT * FROM {$p}appointments_calendar_grants WHERE calendar_id={$ownCalendar} ORDER BY id")->fetch_all(MYSQLI_ASSOC),
                            $db->query("SELECT * FROM {$p}appointments_calendar_key_wraps WHERE calendar_id={$ownCalendar} ORDER BY key_version,user_id")->fetch_all(MYSQLI_ASSOC),
                        ]));
                    };
                    $ownerPath = '/administrator/index.php?option=com_appointments&task=calendars.assignOwner&id=' . $ownCalendar;
                    $editPath = '/administrator/index.php?option=com_appointments&task=calendars.edit&id=' . $ownCalendar;
                    $rawOwnership = static function (string $path, ?array $data = null) use ($curl, $suite): int {
                        curl_setopt_array($curl, [CURLOPT_URL => $suite->base . $path,
                            CURLOPT_POST => $data !== null, CURLOPT_FOLLOWLOCATION => false]);
                        if ($data !== null) {
                            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
                        }
                        try {
                            if (curl_exec($curl) === false) {
                                throw new \RuntimeException('Ownership HTTP regression request failed.');
                            }
                            return (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                        } finally {
                            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
                        }
                    };
                    $newOwner = $accounts['new-owner']['id'];
                    $state = $ownershipState();
                    $checks['assignOwnerGetRefusedWithoutMutation'] =
                        $rawOwnership($ownerPath . '&user_id=' . $newOwner) === 403 && $ownershipState() === $state;
                    $edit = $request($editPath);
                    $checks['assignOwnerMissingTokenRefusedWithoutMutation'] =
                        $rawOwnership($ownerPath, ['id' => $ownCalendar, 'user_id' => $newOwner]) === 403
                        && $ownershipState() === $state;
                    $list = $request('/administrator/index.php?option=com_appointments&task=calendars.cancel', [
                        'id' => $ownCalendar, $token($edit) => 1,
                    ]);
                    $checks['assignOwnerUnheldIdRefusedWithoutMutation'] =
                        $rawOwnership($ownerPath, ['id' => $ownCalendar, 'user_id' => $newOwner, $token($list) => 1]) === 403
                        && $ownershipState() === $state;
                    $edit = $request($editPath);
                    $request($ownerPath, ['id' => $ownCalendar, 'user_id' => $newOwner, $token($edit) => 1]);
                    $checks['assignOwnerAuthenticatedPostCreatesRealManageWrap'] =
                        (int) $db->query("SELECT owner_user_id FROM {$p}appointments_calendars WHERE id={$ownCalendar}")->fetch_row()[0] === $newOwner
                        && $administration->grants()->accessFor($newOwner, $ownCalendar)?->role === CalendarRole::Manage;
                    $edit = $request($editPath);
                    $request('/administrator/index.php?option=com_appointments&task=calendars.cancel', [
                        'id' => $ownCalendar, $token($edit) => 1,
                    ]);
                    $signIn('manager', true);
                    $edit = $request($editPath);
                    $state = $ownershipState();
                    $checks['assignOwnerManagerWithoutCoreAdminRefusedWithoutMutation'] =
                        $administration->grants()->accessFor($accounts['manager']['id'], $ownCalendar)?->role === CalendarRole::Manage
                        && $rawOwnership($ownerPath, ['id' => $ownCalendar, 'user_id' => $ownId, $token($edit) => 1]) === 403
                        && $ownershipState() === $state;
                    $request('/administrator/index.php?option=com_appointments&task=calendars.cancel', [
                        'id' => $ownCalendar, $token($edit) => 1,
                    ]);

                    $signIn('silent', true);
                    $silent = $inspect(false, true, true);
                    $refused = $save($accounts['silent']['id'], 'Synthetic silent own calendar');
                    $checks['silentKeyCallbackDoesNotForgeSessionMfa'] = $silent['passed'];
                    $checks['silentSessionCannotCreateKeyOrCalendar'] = $noRows($accounts['silent']['id'])
                        && str_contains($refused, $lockedText)
                        && !str_contains($refused, 'COM_APPOINTMENTS_TEAM_B_ERROR_KEYS_LOCKED');
                    $edit = $request($editPath);
                    $state = $ownershipState();
                    $refused = $request($ownerPath, ['id' => $ownCalendar, 'user_id' => $ownId, $token($edit) => 1]);
                    $checks['assignOwnerLockedKeySessionRefusedWithoutMutation'] =
                        str_contains($refused, $lockedText) && $ownershipState() === $state;
                    $edit = $request($editPath);
                    $request('/administrator/index.php?option=com_appointments&task=calendars.cancel', [
                        'id' => $ownCalendar, $token($edit) => 1,
                    ]);
                    $signIn('no-factor', false);
                    $refused = $save($accounts['no-factor']['id'], 'Synthetic no-factor own calendar');
                    $checks['missingFactorCannotCreateKeyOrCalendar'] = $noRows($accounts['no-factor']['id'])
                        && str_contains($refused, $lockedText)
                        && !str_contains($refused, 'COM_APPOINTMENTS_TEAM_B_ERROR_KEYS_LOCKED');
                } finally {
                    if ($ownCalendar > 0) {
                        $services = TeamServices::fromApplication();
                        $services->calendars()->delete($accounts['own']['id'], $ownCalendar);
                    }
                }
                echo '  Bootstrap checks: ' . json_encode($checks, JSON_THROW_ON_ERROR) . "\n";

                return !\in_array(false, $checks, true);
            } finally {
                curl_close($curl);

                if (is_file($probeFile)) {
                    unlink($probeFile);
                }

                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($componentParams) . "' WHERE type='component' AND element='com_appointments'");
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($usersParams) . "' WHERE type='component' AND element='com_users'");
                $db->query("UPDATE {$p}extensions SET enabled={$pluginEnabled} WHERE type='plugin' AND folder='user' AND element='appointments'");
                $db->query("DELETE FROM {$p}appointments_keyring WHERE purpose='recovery' AND created_by={$admin}");
                $db->query("DELETE FROM {$p}appointments_calendar_key_wraps WHERE calendar_id={$calendar}");
                $db->query("DELETE FROM {$p}appointments_calendar_keys WHERE calendar_id={$calendar}");
                $db->query("DELETE FROM {$p}appointments_calendars WHERE id={$calendar}");
                $db->query("DELETE FROM {$p}user_mfa WHERE user_id={$admin}");
            }
        });
    }

    $suite->test('B: the recovery key is created once, printed with a typing check, its secret never stored', static function () use ($suite, $keys, $refusal, $row, $p, &$recovery, &$st) {
        if ($suite->count("SELECT COUNT(*) FROM {$p}appointments_keyring") > 0) {
            return false;
        }

        $recovery = $keys->createRecoveryKey(42);
        $st['createdRecovery'] = true;
        $secret = KeyService::parseRecoverySecret($recovery);
        $stored = $row("SELECT public_key, fingerprint, HEX(public_key) AS h FROM {$p}appointments_keyring WHERE purpose = 'recovery'");

        return $secret !== null
            && $stored !== null
            && hash_equals($stored['public_key'], CipherSuite::publicKeyOf($secret))
            && $keys->recoveryFingerprint() === implode('-', str_split(KeyService::fingerprintOf($stored['public_key']), 4))
            && stripos($stored['h'], bin2hex($secret)) === false
            && $refusal(static fn () => $keys->createRecoveryKey(42)) === 409;
    });

    // ------------------------------------------------------------------
    // User keys
    // ------------------------------------------------------------------

    $ownerKeys = null;

    $suite->test('B: a user key opens only with the right password, and the table holds no secret', static function () use ($keys, $owner, $ownerPassword, $row, $p, &$ownerKeys) {
        $ownerKeys = $keys->createUserKey($owner, $ownerPassword);
        $stored = $row("SELECT HEX(password_wrapped) AS w, pwhash_opslimit, pwhash_memlimit FROM {$p}appointments_user_keys WHERE user_id = {$owner}");
        $again = $keys->unlockWithPassword($owner, $ownerPassword);

        return $again !== null
            && hash_equals($again->publicKey(), $ownerKeys->publicKey())
            && $keys->unlockWithPassword($owner, $ownerPassword . 'x') === null
            && stripos($stored['w'], bin2hex($ownerKeys->secretKey())) === false
            && (int) $stored['pwhash_opslimit'] === SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE
            && (int) $stored['pwhash_memlimit'] === SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
            && $keys->hasUserKey($owner);
    });

    $suite->test('B: a second key pair for the same user is refused', static function () use ($keys, $owner, $ownerPassword, $refusal) {
        return $refusal(static fn () => $keys->createUserKey($owner, $ownerPassword)) === 409;
    });

    $suite->test('B: a changed public key or weakened Argon2 limits in the database mean no key', static function () use ($db, $keys, $owner, $ownerPassword, $p) {
        $db->query("UPDATE {$p}appointments_user_keys SET pwhash_opslimit = 1, pwhash_memlimit = 8192 WHERE user_id = {$owner}");
        $downgraded = $keys->unlockWithPassword($owner, $ownerPassword) === null && $keys->userPublicKey($owner) === null
            && $keys->userKeyStatus($owner)['status'] === 'tampered';
        $db->query("UPDATE {$p}appointments_user_keys SET pwhash_opslimit = " . SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE . ', pwhash_memlimit = ' . SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE . " WHERE user_id = {$owner}");

        $db->query("UPDATE {$p}appointments_user_keys SET public_key = CONCAT(LEFT(public_key, 31), CHAR(ASCII(RIGHT(public_key, 1)) ^ 1)) WHERE user_id = {$owner}");
        $swapped = $keys->userPublicKey($owner) === null && !$keys->hasUserKey($owner);
        $db->query("UPDATE {$p}appointments_user_keys SET public_key = CONCAT(LEFT(public_key, 31), CHAR(ASCII(RIGHT(public_key, 1)) ^ 1)) WHERE user_id = {$owner}");

        return $downgraded && $swapped && $keys->userPublicKey($owner) !== null;
    });

    $suite->test('B: a password change in an unlocked session rewraps the same key pair', static function () use ($keys, $owner, &$ownerPassword, &$ownerKeys) {
        $new = $ownerPassword . '-new';
        $keys->rewrapForPassword($ownerKeys, $new);
        $old = $keys->unlockWithPassword($owner, $ownerPassword);
        $ownerPassword = $new;
        $current = $keys->unlockWithPassword($owner, $new);

        return $old === null && $current !== null && hash_equals($current->publicKey(), $ownerKeys->publicKey())
            && $current->userKeyVersion() === $ownerKeys->userKeyVersion();
    });

    $suite->test('B: a device wrap opens only with its app password and its salt', static function () use ($keys, $owner, &$ownerKeys) {
        $app = AppPassword::generate();
        $salt = random_bytes(AppPassword::SALT_BYTES);
        $wrapped = $keys->wrapForDevice($ownerKeys, $app['raw'], $salt);
        $opened = $keys->unlockWithDevice($owner, $app['raw'], $salt, $wrapped);

        return $opened !== null && hash_equals($opened->publicKey(), $ownerKeys->publicKey())
            && $keys->unlockWithDevice($owner, AppPassword::generate()['raw'], $salt, $wrapped) === null
            && $keys->unlockWithDevice($owner, $app['raw'], random_bytes(AppPassword::SALT_BYTES), $wrapped) === null
            && $keys->unlockWithDevice($owner + 1000000, $app['raw'], $salt, $wrapped) === null;
    });

    // ------------------------------------------------------------------
    // Calendar keys, objects, recovery
    // ------------------------------------------------------------------

    $suite->test('B: a calendar whose owner has no key pair cannot get keys', static function () use ($db, $keys, $member, $p, $refusal, $hex, &$st) {
        $uri = bin2hex(random_bytes(16));
        $db->query("INSERT INTO {$p}appointments_calendars (uri, title, owner_user_id, row_mac, created_utc, modified_utc) VALUES ('{$uri}', 'Team B', {$member}, " . $hex(str_repeat("\0", 32)) . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        $st['calendar'] = (int) $db->insert_id;

        return $st['calendar'] > 0 && $refusal(static fn () => $keys->createCalendarKeys($st['calendar'], $member)) === 409;
    });

    $suite->test('B: calendar keys: owner wrap, recovery wrap and a sealing pair under the calendar key', static function () use ($keys, $owner, $suite, $p, &$ownerKeys, &$st) {
        $keys->createCalendarKeys($st['calendar'], $owner);
        $ring = $keys->openKeyring($st['calendar'], $ownerKeys);

        return $ring !== null && $ring->current()->version() === 1
            && $suite->count("SELECT COUNT(*) FROM {$p}appointments_calendar_keys WHERE calendar_id = {$st['calendar']}") === 1
            && $suite->count("SELECT COUNT(*) FROM {$p}appointments_calendar_key_wraps WHERE calendar_id = {$st['calendar']} AND user_id = {$owner}") === 1;
    });

    $suite->test('B: objects of both schemes open only in their place', static function () use ($keys, &$ownerKeys, &$st) {
        $ring = $keys->openKeyring($st['calendar'], $ownerKeys);
        $object = static fn (string $uri, int $scheme, int $version, string $payload) => new StoredObject(1, $st['calendar'], $uri, str_repeat('e', 32), \strlen($payload), $scheme, $version, $payload, '', null, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $one = $keys->encryptObject($ring->current(), 'a.ics', 'BEGIN:VCALENDAR one');
        $sealed = $keys->sealObject($st['calendar'], 'b.ics', 'BEGIN:VCALENDAR two');

        return $keys->decryptObject($ring, $object('a.ics', TeamStates::SCHEME_CALENDAR_KEY, 1, $one)) === 'BEGIN:VCALENDAR one'
            && $sealed['scheme'] === TeamStates::SCHEME_SEALED && $sealed['version'] === 1
            && $keys->decryptObject($ring, $object('b.ics', TeamStates::SCHEME_SEALED, 1, $sealed['payload'])) === 'BEGIN:VCALENDAR two'
            && $keys->decryptObject($ring, $object('c.ics', TeamStates::SCHEME_SEALED, 1, $sealed['payload'])) === null
            && $keys->decryptObject($ring, $object('c.ics', TeamStates::SCHEME_CALENDAR_KEY, 1, $one)) === null;
    });

    $suite->test('B: a wrap planted in the database is refused (calendar key must open its MAC-protected row)', static function () use ($db, $keys, $member, $memberPassword, $p, $hex, &$st) {
        $memberKeys = $keys->createUserKey($member, $memberPassword);
        $forged = CipherSuite::seal($memberKeys->publicKey(), CipherSuite::randomKey());
        $db->query("INSERT INTO {$p}appointments_calendar_key_wraps (calendar_id, key_version, user_id, user_key_version, wrapped, created_utc) VALUES ({$st['calendar']}, 1, {$member}, {$memberKeys->userKeyVersion()}, " . $hex($forged) . ', UTC_TIMESTAMP())');
        $refused = $keys->openKeyring($st['calendar'], $memberKeys) === null;
        $db->query("DELETE FROM {$p}appointments_calendar_key_wraps WHERE calendar_id = {$st['calendar']} AND user_id = {$member}");

        return $refused;
    });

    $suite->test('B: a changed calendar key row means no keyring and no sealing', static function () use ($db, $keys, $p, $refusal, &$ownerKeys, &$st) {
        $flip = "UPDATE {$p}appointments_calendar_keys SET box_public_key = CONCAT(LEFT(box_public_key, 31), CHAR(ASCII(RIGHT(box_public_key, 1)) ^ 1)) WHERE calendar_id = {$st['calendar']}";
        $db->query($flip);
        $fresh = TeamServices::fromApplication()->keys();
        $refused = $fresh->openKeyring($st['calendar'], $ownerKeys) === null
            && $refusal(static fn () => $fresh->sealObject($st['calendar'], 'x.ics', 'X')) === 409;
        $db->query($flip);

        return $refused && TeamServices::fromApplication()->keys()->openKeyring($st['calendar'], $ownerKeys) !== null;
    });

    $suite->test('B: an object sealed without the server MAC (anybody can seal to the public key) is never read', static function () use ($keys, $row, $p, &$ownerKeys, &$st) {
        $box = $row("SELECT box_public_key FROM {$p}appointments_calendar_keys WHERE calendar_id = {$st['calendar']} AND key_version = 1")['box_public_key'];
        $planted = CipherSuite::seal($box, "ACv1\n" . json_encode(['c' => $st['calendar'], 'u' => 'p.ics']) . "\nBEGIN:VCALENDAR planted");
        $object = new StoredObject(1, $st['calendar'], 'p.ics', str_repeat('e', 32), \strlen($planted), TeamStates::SCHEME_SEALED, 1, $planted, '', null, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        return $keys->decryptObject($keys->openKeyring($st['calendar'], $ownerKeys), $object) === null;
    });

    $suite->test('B: the key version of the calendar row is never followed down, and a missing newer key row fails closed', static function () use ($db, $p, &$ownerKeys, &$st) {
        $db->query("UPDATE {$p}appointments_calendars SET key_version = 0 WHERE id = {$st['calendar']}");
        $back = TeamServices::fromApplication()->keys()->openKeyring($st['calendar'], $ownerKeys);
        $db->query("UPDATE {$p}appointments_calendars SET key_version = 7 WHERE id = {$st['calendar']}");
        $forward = TeamServices::fromApplication()->keys()->openKeyring($st['calendar'], $ownerKeys);
        $db->query("UPDATE {$p}appointments_calendars SET key_version = 1 WHERE id = {$st['calendar']}");

        return $back !== null && $back->current()->version() === 1 && $forward === null;
    });

    $suite->test('B: a reset never overwrites a key row that fails its MAC (the old site secret must still find it)', static function () use ($db, $keys, $member, $p, $refusal, $row) {
        $flip = "UPDATE {$p}appointments_user_keys SET public_key = CONCAT(LEFT(public_key, 31), CHAR(ASCII(RIGHT(public_key, 1)) ^ 1)) WHERE user_id = {$member}";
        $db->query($flip);
        $before = $row("SELECT HEX(public_key) AS k, key_version FROM {$p}appointments_user_keys WHERE user_id = {$member}");
        $code = $refusal(static fn () => $keys->resetUserKey($member));
        $after = $row("SELECT HEX(public_key) AS k, key_version FROM {$p}appointments_user_keys WHERE user_id = {$member}");
        $db->query($flip);

        return $code === 409 && $before === $after && $keys->hasUserKey($member);
    });

    $superUser = (int) ($row("SELECT user_id FROM {$p}user_usergroup_map WHERE group_id = 8 ORDER BY user_id LIMIT 1")['user_id'] ?? 0);

    $suite->test('B: discarding a key without core.admin is refused', static function () use ($keys, $member, $owner, $refusal, $superUser) {
        return $superUser > 0
            && $refusal(static fn () => $keys->discardUserKey($owner, $member)) === 403;
    });

    if ($suite->isStub(GrantService::class)) {
        $suite->pending('B: discarding a damaged key row replaces it by a reset row of the next version, deletes the wraps and raises the device epoch', 'C');
    } else {
        $suite->test('B: discarding a damaged key row requires the authenticated core.admin actor', static function () use ($db, $keys, $member, $memberPassword, $owner, $p, $refusal, $superUser) {
            $application = \Joomla\CMS\Factory::getApplication();
            $originalIdentity = $application->getIdentity();
            $userFactory = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class);
            $guest = $originalIdentity !== null && $originalIdentity->guest ? $originalIdentity : $userFactory->loadUserById(0);
            $admin = $userFactory->loadUserById($superUser);
            $flip = "UPDATE {$p}appointments_user_keys SET public_key = CONCAT(LEFT(public_key, 31), CHAR(ASCII(RIGHT(public_key, 1)) ^ 1)) WHERE user_id = {$member}";
            $before = $db->query("SELECT key_version, device_epoch FROM {$p}appointments_user_keys WHERE user_id = {$member}")->fetch_row();

            try {
                $application->loadIdentity($guest);
                $db->query($flip);
                $guestRefused = $refusal(static fn () => $keys->discardUserKey($superUser, $member)) === 403;
                $application->loadIdentity($userFactory->loadUserById($owner));
                $impersonationRefused = $refusal(static fn () => $keys->discardUserKey($superUser, $member)) === 403;
                $stillDamaged = $keys->userKeyStatus($member)['status'] === 'tampered';
                $db->query($flip);
                $application->loadIdentity($admin);
                $adminRefusedForValidRow = $refusal(static fn () => $keys->discardUserKey($superUser, $member)) === 409;

                $db->query($flip);
                $keys->discardUserKey($superUser, $member);
                $status = $keys->userKeyStatus($member);
                $replaced = $status['status'] === 'reset' && $status['version'] > (int) $before[0] && $status['device_epoch'] > (int) $before[1]
                    && (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_calendar_key_wraps WHERE user_id = {$member}")->fetch_row()[0] === 0;
                $again = $keys->createUserKey($member, $memberPassword);

                return $guestRefused && $impersonationRefused && $stillDamaged && $adminRefusedForValidRow && $replaced
                    && $again->userKeyVersion() > $status['version'] && $keys->userKeyStatus($member)['device_epoch'] === $status['device_epoch'];
            } finally {
                if ($keys->userKeyStatus($member)['status'] === 'tampered') {
                    $db->query($flip);
                }
                $application->loadIdentity($originalIdentity ?? $guest);
            }
        });
    }

    $suite->test('B: the recovery secret opens the calendar, another secret does not', static function () use ($keys, &$recovery, &$ownerKeys, &$st) {
        $ring = $keys->recoverKeyring($st['calendar'], $recovery);
        $own = $keys->openKeyring($st['calendar'], $ownerKeys);
        $wrong = KeyService::formatRecoverySecret(CipherSuite::keyPair()['secret']);

        return $ring !== null && $own !== null && hash_equals($own->current()->key(), $ring->current()->key())
            && $keys->recoverKeyring($st['calendar'], $wrong) === null
            && $keys->recoverKeyring($st['calendar'], 'not a secret') === null;
    });

    $suite->test('B: the recovery key rotates only with the old secret', static function () use ($keys, $refusal, $suite, $p, &$recovery, &$st) {
        if ($suite->count("SELECT COUNT(*) FROM {$p}appointments_calendar_keys WHERE calendar_id <> {$st['calendar']}") !== 0) {
            throw new \RuntimeException('Recovery rotation fixture contains calendar keys from another work package.');
        }

        $wrong = KeyService::formatRecoverySecret(CipherSuite::keyPair()['secret']);

        if ($refusal(static fn () => $keys->rotateRecoveryKey($wrong, 42)) !== 403) {
            return false;
        }

        $old = $recovery;
        $recovery = $keys->rotateRecoveryKey($old, 42);

        return $recovery !== $old
            && $keys->recoverKeyring($st['calendar'], $recovery) !== null
            && $keys->recoverKeyring($st['calendar'], $old) === null;
    });

    // ------------------------------------------------------------------
    // Completion and rotation need the grant service (work package C)
    // ------------------------------------------------------------------

    if ($suite->isStub(GrantService::class) || !method_exists(GrantService::class, 'rowValid') || !method_exists(CalendarService::class, 'bumpEpoch')) {
        $suite->pending('B: pending wraps are completed for effective grants only, never for suspended ones', 'C');
        $suite->pending('B: rotation creates the next version for every remaining holder and the recovery key', 'C');
    } else {
        // The grant service verifies the calendar row too: give the fixture
        // calendar a valid MAC under the current epoch.
        $calendarRow = $row("SELECT * FROM {$p}appointments_calendars WHERE id = {$st['calendar']}");
        $db->query("UPDATE {$p}appointments_calendars SET row_mac = " . $hex($keys->rowMac('calendars', CalendarService::macFields((object) $calendarRow))) . " WHERE id = {$st['calendar']}");
        $grant = static function (int $userId, int $role, int $state) use ($db, $p, $hex, $keys, &$st): void {
            $epoch = GrantService::calendarEpoch(TeamServices::fromApplication(), $st['calendar']);
            $version = GrantService::userKeyVersion(TeamServices::fromApplication(), $userId);
            $fields = GrantService::macFields(['calendar_id' => $st['calendar'], 'user_id' => $userId, 'role' => $role, 'state' => $state, 'audience' => TeamStates::AUDIENCE_TEAM, 'granted_by' => 42, 'confirmed_by' => null], $epoch, $version);
            $mac = $keys->rowMac('calendar_grants', $fields);
            $db->query("REPLACE INTO {$p}appointments_calendar_grants (calendar_id, user_id, role, state, audience, granted_by, row_mac, created_utc, modified_utc) VALUES ({$st['calendar']}, {$userId}, {$role}, {$state}, 'team', 42, " . $hex($mac) . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        };
        $effective = static function (int $userId) use ($db, $p): void {
            $groups = (array) \Joomla\CMS\Component\ComponentHelper::getParams('com_appointments')->get('team_groups', []);
            $group = (int) ($groups[0] ?? 0);
            $db->query("INSERT IGNORE INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$userId}, {$group})");
            $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on) VALUES ({$userId}, 'B', 'totp', 1, '{}', UTC_TIMESTAMP())");
        };

        $suite->test('B: pending wraps are completed for effective grants only, never for suspended ones', static function () use ($keys, $member, $owner, $grant, $effective, $suite, $p, &$ownerKeys, &$st) {
            $effective($owner);
            $effective($member);
            $grant($owner, 4, TeamStates::GRANT_ACTIVE);
            $grant($member, 2, TeamStates::GRANT_SUSPENDED);
            $ring = TeamServices::fromApplication()->keys()->openKeyring($st['calendar'], $ownerKeys);
            $none = $keys->completePendingWraps($ring) === 0;
            $grant($member, 2, TeamStates::GRANT_PENDING_KEY);
            $written = $keys->completePendingWraps($ring);

            return $none && $written === 1
                && $suite->count("SELECT COUNT(*) FROM {$p}appointments_calendar_key_wraps WHERE calendar_id = {$st['calendar']} AND user_id = {$member}") === 1;
        });

        $suite->test('B: rotation creates the next version for every remaining holder and the recovery key', static function () use ($db, $keys, $member, $memberPassword, $p, &$recovery, &$ownerKeys, &$st) {
            $db->query("UPDATE {$p}appointments_calendars SET rotation_due = 1 WHERE id = {$st['calendar']}");
            $ring = TeamServices::fromApplication()->keys()->openKeyring($st['calendar'], $ownerKeys);
            $memberRing = $keys->openKeyring($st['calendar'], $keys->unlockWithPassword($member, $memberPassword));
            $recovered = $keys->recoverKeyring($st['calendar'], $recovery);

            return $ring !== null && $ring->current()->version() === 2 && $ring->version(1) !== null
                && $memberRing !== null && $memberRing->current()->version() === 2
                && $recovered !== null && $recovered->current()->version() === 2;
        });

        $suite->test('B: rotation after a revoked holder opened the old key never returns the new key to that requester', static function () use ($keys, $member, $memberPassword, $owner, $grant, $refusal, &$ownerKeys, &$st) {
            $staleRing = $keys->openKeyring($st['calendar'], $ownerKeys);

            if ($staleRing === null) {
                return false;
            }

            $grant($owner, 4, TeamStates::GRANT_SUSPENDED);
            $application = \Joomla\CMS\Factory::getApplication();
            $originalIdentity = $application->getIdentity();
            $userFactory = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class);
            $ownerIdentity = $userFactory->loadUserById($owner);

            try {
                $application->loadIdentity($ownerIdentity);
                $rejected = $refusal(static fn () => $keys->rotateCalendarKey($staleRing)) === 409;
            } finally {
                $application->loadIdentity($originalIdentity ?? $userFactory->loadUserById(0));
            }

            $memberKeys = $keys->unlockWithPassword($member, $memberPassword);
            $memberRing = $memberKeys === null ? null : $keys->openKeyring($st['calendar'], $memberKeys);

            return $rejected && $memberRing !== null && $memberRing->current()->version() === 3
                && $keys->openKeyring($st['calendar'], $ownerKeys) === null;
        });
    }

    // ------------------------------------------------------------------
    // Reset
    // ------------------------------------------------------------------

    $suite->test('B: a reset makes the old key unusable, deletes every wrap and lets the next password sign-in create a new pair', static function () use ($keys, $owner, $suite, $p, &$ownerPassword, &$ownerKeys, &$st) {
        $app = AppPassword::generate();
        $salt = random_bytes(AppPassword::SALT_BYTES);
        $deviceWrap = $keys->wrapForDevice($ownerKeys, $app['raw'], $salt);
        $before = $keys->userKeyStatus($owner)['version'];
        $keys->resetUserKey($owner);
        $status = $keys->userKeyStatus($owner);
        $gone = $status['status'] === 'reset' && $status['version'] === $before + 1
            && $keys->unlockWithPassword($owner, $ownerPassword) === null
            && $keys->unlockWithDevice($owner, $app['raw'], $salt, $deviceWrap) === null
            && !$keys->hasUserKey($owner)
            && $keys->openKeyring($st['calendar'], $ownerKeys) === null
            && $suite->count("SELECT COUNT(*) FROM {$p}appointments_calendar_key_wraps WHERE user_id = {$owner}") === 0;
        $ownerKeys = $keys->createUserKey($owner, $ownerPassword);

        return $gone && $ownerKeys->userKeyVersion() === $before + 2 && $keys->unlockWithPassword($owner, $ownerPassword) !== null;
    });

    // ------------------------------------------------------------------
    // Sign-in over HTTP with a real second factor
    // ------------------------------------------------------------------

    $totpKey = '';
    $suite->test('B: Joomla marks a password sign-in as passed only after the second factor (com_users.mfa_checked)', static function () use ($suite, $db, $p, $member, $memberPassword, $tag, &$totpKey) {
        $totpKey = '';
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

        for ($i = 0; $i < 32; $i++) {
            $totpKey .= $alphabet[random_int(0, 31)];
        }

        // Joomla stores MFA options encrypted, but reads unencrypted options too.
        $options = $db->real_escape_string(json_encode(['key' => $totpKey]));
        $db->query("DELETE FROM {$p}user_mfa WHERE user_id = {$member}");
        $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on) VALUES ({$member}, 'B', 'totp', 1, '{$options}', UTC_TIMESTAMP())");
        $recordId = (int) $db->insert_id;

        $http = new AppointmentsHttp($suite->base, 'teamb');
        $form = $http->request('/index.php?option=com_users&view=login');
        $http->request('/index.php?option=com_users&task=user.login', [
            'username' => $tag . 'member', 'password' => $memberPassword,
            'return' => base64_encode('index.php'), $http->token($form) => 1,
        ]);
        $pending = teamBSession($db, $p, $member);
        $captive = $http->request('/index.php?option=com_users&view=captive');
        $http->request('/index.php?option=com_users&task=captive.validate&record_id=' . $recordId, [
            'code' => teamBTotp($totpKey, time()), $http->token($captive) => 1,
        ]);
        $passed = teamBSession($db, $p, $member);
        $escrowCookie = str_contains((string) @file_get_contents(teamBCookieJar($http)), 'appointments_keys_');

        echo '  Joomla session after password: mfa_checked=' . var_export($pending?->get('com_users.mfa_checked'), true)
            . ', after second factor: ' . var_export($passed?->get('com_users.mfa_checked'), true) . "\n";

        $https = str_starts_with($suite->base, 'https://');

        return $pending !== null && (int) $pending->get('com_users.mfa_checked', 0) === 0
            && $passed !== null && (int) $passed->get('com_users.mfa_checked', 0) === 1
            // Without HTTPS the key session keeps nothing: no escrow, no cookie.
            && ($https || ($pending->get('com_appointments.team_keys.site') === null && !$escrowCookie));
    });

    $suite->test('B: session MFA proof rejects backup and e-mail factors, including same-second use', static function () use ($db, $p, $member, $services) {
        // Joomla ignores MFA records with empty options, so the codes are real.
        $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on) VALUES ({$member}, 'B codes', 'backupcodes', 0, '[\"40517342\",\"83610277\"]', UTC_TIMESTAMP())");
        $db->query("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on) VALUES ({$member}, 'B email', 'email', 0, '{\"fixture\":\"email\"}', UTC_TIMESTAMP())");
        $session = new \Advans\Component\Appointments\Administrator\Service\Team\KeySession($services);
        $snapshot = new \ReflectionMethod($session, 'factorSnapshot');
        $usedSince = new \ReflectionMethod($session, 'nonCountingFactorUsedSince');
        $atSignIn = $snapshot->invoke($session, $member);
        $signedInAt = time();
        $notYet = !$usedSince->invoke($session, $member, $signedInAt);
        // A TOTP update in any session cannot by itself prove this session's factor.
        $db->query("UPDATE {$p}user_mfa SET last_used = UTC_TIMESTAMP() WHERE user_id = {$member} AND method = 'totp'");
        $withTotp = $snapshot->invoke($session, $member);
        $totpNotCountedAsExcluded = !$usedSince->invoke($session, $member, $signedInAt);
        // A backup or e-mail code used in the sign-in second still fails closed.
        $stamp = gmdate('Y-m-d H:i:s', $signedInAt);
        $db->query("UPDATE {$p}user_mfa SET last_used = '{$stamp}' WHERE user_id = {$member} AND method = 'backupcodes'");
        $backupSnapshot = $snapshot->invoke($session, $member);
        $backupRejected = $usedSince->invoke($session, $member, $signedInAt);
        $db->query("UPDATE {$p}user_mfa SET last_used = NULL WHERE user_id = {$member} AND method = 'backupcodes'");
        $db->query("UPDATE {$p}user_mfa SET last_used = '{$stamp}' WHERE user_id = {$member} AND method = 'email'");
        $emailRejected = $usedSince->invoke($session, $member, $signedInAt);
        $db->query("DELETE FROM {$p}user_mfa WHERE user_id = {$member} AND method IN ('backupcodes', 'email')");

        return $notYet && $totpNotCountedAsExcluded && hash_equals($atSignIn, $withTotp)
            && !hash_equals($atSignIn, $backupSnapshot) && $backupRejected && $emailRejected;
    });

    if (!str_starts_with($suite->base, 'https://')) {
        $suite->pending('B: escrow at a password sign-in over HTTPS (cookie attributes, session without key)', 'G');
    } elseif ($suite->isStub(GrantService::class)) {
        $suite->pending('B: escrow at a password sign-in over HTTPS (cookie attributes, session without key)', 'C');
    } else {
        $suite->test('B: escrow at a password sign-in over HTTPS (cookie attributes, session without key)', static function () use ($suite, $db, $p, $member, $memberPassword, $tag, $keys) {
            $groups = (array) \Joomla\CMS\Component\ComponentHelper::getParams('com_appointments')->get('team_groups', []);
            $db->query("INSERT IGNORE INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$member}, " . (int) ($groups[0] ?? 0) . ')');
            // Switch the feature and the user plugin on for this test only.
            $params = (string) $db->query("SELECT params FROM {$p}extensions WHERE type='component' AND element='com_appointments'")->fetch_row()[0];
            $pluginEnabled = (int) $db->query("SELECT enabled FROM {$p}extensions WHERE type='plugin' AND folder='user' AND element='appointments'")->fetch_row()[0];
            $on = json_decode($params ?: '{}', true) ?: [];
            $on['teamcal_enabled'] = 1;
            $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string(json_encode($on)) . "' WHERE type='component' AND element='com_appointments'");
            $db->query("UPDATE {$p}extensions SET enabled = 1 WHERE type='plugin' AND folder='user' AND element='appointments'");
            $headers = '';
            $curl = curl_init($suite->base . '/index.php?option=com_users&view=login');
            $jar = sys_get_temp_dir() . '/teamb-' . bin2hex(random_bytes(6));
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30,
            ]);
            $form = curl_exec($curl);

            if ($form === false || (int) curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200
                || !preg_match('/name="([a-f0-9]{32})"\s+value="1"/', $form, $token)) {
                $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                curl_close($curl);
                unset($curl);
                @unlink($jar);
                $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($params) . "' WHERE type='component' AND element='com_appointments'");
                $db->query("UPDATE {$p}extensions SET enabled = {$pluginEnabled} WHERE type='plugin' AND folder='user' AND element='appointments'");
                throw new \RuntimeException('The password sign-in form did not render a token: HTTP ' . $status . '.');
            }

            curl_setopt_array($curl, [
                CURLOPT_URL => $suite->base . '/index.php?option=com_users&task=user.login', CURLOPT_POST => true,
                // Inspect the password response itself, before the captive page.
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_POSTFIELDS => http_build_query(['username' => $tag . 'member', 'password' => $memberPassword, 'return' => base64_encode('index.php'), $token[1] => 1]),
                CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$headers) { $headers .= $line; return \strlen($line); },
            ]);
            curl_exec($curl);
            $postStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

            if (!curl_setopt($curl, CURLOPT_COOKIELIST, 'FLUSH')) {
                throw new \RuntimeException('The password sign-in cookie jar could not be flushed.');
            }

            curl_close($curl);
            unset($curl);
            $jarContents = file_get_contents($jar);
            @unlink($jar);
            $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($params) . "' WHERE type='component' AND element='com_appointments'");
            $db->query("UPDATE {$p}extensions SET enabled = {$pluginEnabled} WHERE type='plugin' AND folder='user' AND element='appointments'");

            if ($jarContents === false) {
                throw new RuntimeException('The password sign-in cookie jar could not be read.');
            }

            preg_match('/^Set-Cookie:\s*(?:__Host-)?appointments_keys_site=([0-9a-f]{64});([^\r\n]*)/mi', $headers, $cookie);
            $session = null;
            $sessionId = null;
            $sessionCookiePresent = false;

            foreach (preg_split('/\R/', $jarContents) ?: [] as $line) {
                if (str_starts_with($line, '#HttpOnly_')) {
                    $line = substr($line, \strlen('#HttpOnly_'));
                } elseif ($line === '' || $line[0] === '#') {
                    continue;
                }

                $fields = preg_split('/\s+/', trim($line)) ?: [];

                if (\count($fields) < 7 || $fields[5] === 'appointments_keys_site'
                    || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $fields[6])) {
                    continue;
                }

                $sessionCookiePresent = true;
                $candidate = teamBSession($db, $p, $member, $fields[6]);

                if ($candidate !== null) {
                    $sessionId = $fields[6];
                    $session = $candidate;
                    break;
                }
            }

            $escrow = $session?->get('com_appointments.team_keys.site');
            $escrow = \is_object($escrow) ? (array) $escrow : $escrow;
            $rawRow = $sessionId === null ? null : $db->query(
                "SELECT data FROM {$p}session WHERE userid = {$member} AND session_id = '" . $db->real_escape_string($sessionId) . "'"
            )->fetch_row();
            $raw = (string) ($rawRow[0] ?? '');
            $secret = $keys->unlockWithPassword($member, $memberPassword)?->secretKey() ?? random_bytes(32);
            $attributes = strtolower($cookie[2] ?? '');
            $postSucceeded = $postStatus >= 200 && $postStatus < 400;
            $tokenPresent = isset($token[1]);
            $cookiePresent = isset($cookie[1]);
            $escrowPresent = \is_array($escrow);
            $mfaNotChecked = $escrowPresent && (int) ($escrow['mb'] ?? -1) === 0;
            $sessionSecretAbsent = !str_contains($raw, $secret) && stripos($raw, bin2hex($secret)) === false
                && !str_contains($raw, base64_encode($secret))
                && stripos(base64_decode(preg_match('/joomla\|s:\d+:"([^"]*)"/', $raw, $m) ? $m[1] : ''), bin2hex($secret)) === false
                && (!$cookiePresent || !str_contains($raw, $cookie[1]));
            $secureCookie = str_contains($attributes, 'httponly') && str_contains($attributes, 'secure')
                && str_contains($attributes, 'samesite=strict') && !str_contains($attributes, 'expires=');
            $passed = $postSucceeded && $tokenPresent && $cookiePresent && $escrowPresent && $mfaNotChecked
                && $secureCookie && $sessionSecretAbsent;

            if (!$passed) {
                echo '  B escrow diagnostics: HTTPS=' . (str_starts_with($suite->base, 'https://') ? 'yes' : 'no')
                    . ', POST status=' . $postStatus . ', token=' . ($tokenPresent ? 'yes' : 'no')
                    . ', key cookie=' . ($cookiePresent ? 'yes' : 'no')
                    . ', session cookie=' . ($sessionCookiePresent ? 'yes' : 'no')
                    . ', matching session=' . ($sessionId !== null ? 'yes' : 'no')
                    . ', escrow=' . ($escrowPresent ? 'yes' : 'no')
                    . ', mb=0=' . ($mfaNotChecked ? 'yes' : 'no')
                    . ', secret absent=' . ($sessionSecretAbsent ? 'yes' : 'no') . "\n";
            }

            return $passed;
        });
    }

    // ------------------------------------------------------------------

    $suite->test('B: the epoch anchor keeps the highest epoch, never lowers it, and rebuilds itself when its signature fails', static function () use ($services) {
        $file = sys_get_temp_dir() . '/teamb-anchor-' . bin2hex(random_bytes(6)) . '/epochs.php';
        $anchor = new EpochAnchor($services, $file);
        $anchor->record(EpochAnchorInterface::KIND_CALENDAR, 5, 3);
        $anchor->record(EpochAnchorInterface::KIND_CALENDAR, 5, 2);
        $anchor->record(EpochAnchorInterface::KIND_USER, 9, 4);
        $fresh = new EpochAnchor($services, $file);
        $kept = $fresh->minimum(EpochAnchorInterface::KIND_CALENDAR, 5) === 3 && $fresh->minimum(EpochAnchorInterface::KIND_USER, 9) === 4
            && !$fresh->accepts(EpochAnchorInterface::KIND_CALENDAR, 5, 2) && $fresh->accepts(EpochAnchorInterface::KIND_CALENDAR, 5, 3)
            && str_starts_with((string) file_get_contents($file), "<?php defined('_JEXEC') or die;");
        // A forged raise of the anchor (without the server key) is not believed.
        file_put_contents($file, str_replace('"5":3', '"5":99', (string) file_get_contents($file)));
        $forged = (new EpochAnchor($services, $file))->minimum(EpochAnchorInterface::KIND_CALENDAR, 5) !== 99;

        foreach (glob(\dirname($file) . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }

        @rmdir(\dirname($file));

        return $kept && $forged;
    });

    $suite->test('B: a late write by an older request remains enforced from the legacy anchor path', static function () use ($services) {
        $legacyFile = JPATH_ADMINISTRATOR . '/components/com_appointments/data/epochs.php';
        $folder = \dirname($legacyFile);
        $folderExisted = is_dir($folder);
        $original = is_file($legacyFile) ? file_get_contents($legacyFile) : null;
        if ($original === false) {
            throw new \RuntimeException('Could not read the legacy epoch anchor fixture.');
        }

        try {
            if (!$folderExisted && !mkdir($folder, 0755, true)) {
                throw new \RuntimeException('Could not create the legacy epoch anchor folder.');
            }

            $id = random_int(1000000000, 2000000000);
            $epoch = random_int(1000, 2000);
            $data = [
                EpochAnchorInterface::KIND_CALENDAR => [],
                EpochAnchorInterface::KIND_CALENDAR_KEY => [],
                EpochAnchorInterface::KIND_LOG => [],
                EpochAnchorInterface::KIND_USER => [$id => $epoch],
            ];
            $key = $services->keyProvider()->key(KeyProvider::PURPOSE_TEAM_ANCHOR);
            $mac = hash_hmac('sha256', EpochAnchor::canonical($data), $key);
            CipherSuite::wipe($key);
            $document = [
                'v' => 2,
                EpochAnchorInterface::KIND_CALENDAR => (object) [],
                EpochAnchorInterface::KIND_CALENDAR_KEY => (object) [],
                EpochAnchorInterface::KIND_LOG => (object) [],
                EpochAnchorInterface::KIND_USER => (object) [$id => $epoch],
                'mac' => $mac,
            ];
            $bytes = "<?php defined('_JEXEC') or die;\n" . json_encode($document, JSON_THROW_ON_ERROR) . "\n";

            if (file_put_contents($legacyFile, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Could not write the legacy epoch anchor fixture.');
            }

            return (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_USER, $id) === $epoch;
        } finally {
            if ($original !== null) {
                if (file_put_contents($legacyFile, $original) !== strlen($original)) {
                    throw new \RuntimeException('Could not restore the previous legacy epoch anchor.');
                }
            } elseif (is_file($legacyFile) && !@unlink($legacyFile)) {
                throw new \RuntimeException('Could not remove the legacy epoch anchor fixture.');
            }

            if (!$folderExisted && is_dir($folder) && !@rmdir($folder)) {
                throw new \RuntimeException('Could not remove the legacy epoch anchor fixture folder.');
            }
        }
    });

    $suite->test('B: retrying migration merges authenticated maxima from both anchor paths and retires the legacy file', static function () use ($services) {
        $stableFile = JPATH_ADMINISTRATOR . '/components/com_appointments-data/epochs.php';
        $legacyFile = JPATH_ADMINISTRATOR . '/components/com_appointments/data/epochs.php';
        $stableFolder = \dirname($stableFile);
        $legacyFolder = \dirname($legacyFile);
        $stableExisted = is_file($stableFile);
        $legacyExisted = is_file($legacyFile);
        $stableBytes = $stableExisted ? file_get_contents($stableFile) : null;
        $legacyBytes = $legacyExisted ? file_get_contents($legacyFile) : null;
        $stableLockExisted = is_file($stableFile . '.lock');
        $legacyLockExisted = is_file($legacyFile . '.lock');
        $stableFolderExisted = is_dir($stableFolder);
        $legacyFolderExisted = is_dir($legacyFolder);

        if ($stableBytes === false || $legacyBytes === false) {
            throw new \RuntimeException('Could not snapshot the epoch anchor migration fixtures.');
        }

        $makeBytes = static function (array $data) use ($services): string {
            $key = $services->keyProvider()->key(KeyProvider::PURPOSE_TEAM_ANCHOR);
            $mac = hash_hmac('sha256', EpochAnchor::canonical($data), $key);
            CipherSuite::wipe($key);
            $document = ['v' => 2];

            foreach ([EpochAnchorInterface::KIND_CALENDAR, EpochAnchorInterface::KIND_CALENDAR_KEY, EpochAnchorInterface::KIND_LOG, EpochAnchorInterface::KIND_USER] as $kind) {
                $map = $data[$kind];
                ksort($map, SORT_NUMERIC);
                $document[$kind] = (object) $map;
            }

            $document['mac'] = $mac;

            return "<?php defined('_JEXEC') or die;\n" . json_encode($document, JSON_THROW_ON_ERROR) . "\n";
        };

        try {
            foreach ([$stableFolder, $legacyFolder] as $folder) {
                if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
                    throw new \RuntimeException('Could not create an epoch anchor migration folder.');
                }
            }

            $id = random_int(1000000000, 2000000000);
            $otherId = $id + 1;
            $stableData = [
                EpochAnchorInterface::KIND_CALENDAR => [$id => 8],
                EpochAnchorInterface::KIND_CALENDAR_KEY => [],
                EpochAnchorInterface::KIND_LOG => [],
                EpochAnchorInterface::KIND_USER => [$id => 4],
            ];
            $legacyData = [
                EpochAnchorInterface::KIND_CALENDAR => [$id => 5],
                EpochAnchorInterface::KIND_CALENDAR_KEY => [$id => 2],
                EpochAnchorInterface::KIND_LOG => [$id => 7],
                EpochAnchorInterface::KIND_USER => [$id => 9],
            ];

            if (file_put_contents($stableFile, $makeBytes($stableData)) === false
                || file_put_contents($legacyFile, $makeBytes($legacyData)) === false) {
                throw new \RuntimeException('Could not write the dual epoch anchor fixtures.');
            }

            $anchor = new EpochAnchor($services);
            $anchor->migrateLegacy();
            $merged = (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_CALENDAR, $id) === 8
                && (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_CALENDAR_KEY, $id) === 2
                && (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_LOG, $id) === 7
                && (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_USER, $id) === 9
                && !is_file($legacyFile);

            $lateData = [
                EpochAnchorInterface::KIND_CALENDAR => [$id => 6],
                EpochAnchorInterface::KIND_CALENDAR_KEY => [],
                EpochAnchorInterface::KIND_LOG => [$otherId => 3],
                EpochAnchorInterface::KIND_USER => [$id => 12],
            ];

            if (file_put_contents($legacyFile, $makeBytes($lateData)) === false) {
                throw new \RuntimeException('Could not write the late epoch anchor fixture.');
            }

            $anchor->migrateLegacy();
            $retried = (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_CALENDAR, $id) === 8
                && (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_LOG, $otherId) === 3
                && (new EpochAnchor($services))->minimum(EpochAnchorInterface::KIND_USER, $id) === 12
                && !is_file($legacyFile);

            return $merged && $retried;
        } finally {
            foreach ([[$stableFile, $stableExisted, $stableBytes], [$legacyFile, $legacyExisted, $legacyBytes]] as [$file, $existed, $bytes]) {
                if ($existed) {
                    if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                        throw new \RuntimeException('Could not restore an epoch anchor migration fixture.');
                    }
                } elseif (is_file($file) && !@unlink($file)) {
                    throw new \RuntimeException('Could not remove an epoch anchor migration fixture.');
                }
            }

            foreach ([[$stableFile . '.lock', $stableLockExisted], [$legacyFile . '.lock', $legacyLockExisted]] as [$file, $existed]) {
                if (!$existed && is_file($file) && !@unlink($file)) {
                    throw new \RuntimeException('Could not remove an epoch anchor lock fixture.');
                }
            }

            foreach ([$legacyFolder, $stableFolder] as $folder) {
                $wasPresent = $folder === $legacyFolder ? $legacyFolderExisted : $stableFolderExisted;

                if (!$wasPresent && is_dir($folder) && count(scandir($folder) ?: []) === 2 && !@rmdir($folder)) {
                    throw new \RuntimeException('Could not remove an epoch anchor migration folder.');
                }
            }
        }
    });

    $suite->test('B: epoch anchor migration handles legacy-only and invalid legacy layouts', static function () use ($services) {
        $root = sys_get_temp_dir() . '/teamb-anchor-legacy-only-' . bin2hex(random_bytes(6));
        $stableFolder = $root . '/stable';
        $legacyFolder = $root . '/legacy';
        $stableFile = $stableFolder . '/epochs.php';
        $legacyFile = $legacyFolder . '/epochs.php';
        $id = random_int(1000000000, 2000000000);
        $data = [
            EpochAnchorInterface::KIND_CALENDAR => [],
            EpochAnchorInterface::KIND_CALENDAR_KEY => [],
            EpochAnchorInterface::KIND_LOG => [],
            EpochAnchorInterface::KIND_USER => [$id => 7],
        ];
        $key = $services->keyProvider()->key(KeyProvider::PURPOSE_TEAM_ANCHOR);
        $mac = hash_hmac('sha256', EpochAnchor::canonical($data), $key);
        CipherSuite::wipe($key);
        $document = [
            'v' => 2,
            EpochAnchorInterface::KIND_CALENDAR => (object) [],
            EpochAnchorInterface::KIND_CALENDAR_KEY => (object) [],
            EpochAnchorInterface::KIND_LOG => (object) [],
            EpochAnchorInterface::KIND_USER => (object) [$id => 7],
            'mac' => $mac,
        ];
        $bytes = "<?php defined('_JEXEC') or die;\n" . json_encode($document, JSON_THROW_ON_ERROR) . "\n";

        try {
            if (!mkdir($legacyFolder, 0755, true) || file_put_contents($legacyFile, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Could not create the legacy-only epoch anchor fixture.');
            }

            (new EpochAnchor($services, $stableFile, $legacyFile))->migrateLegacy();

            $migrated = is_dir($stableFolder)
                && !is_file($legacyFile)
                && (new EpochAnchor($services, $stableFile))->minimum(EpochAnchorInterface::KIND_USER, $id) === 7;

            $blocker = $root . '/not-a-directory';
            $blockedLegacyFolder = $root . '/blocked-legacy';
            $blockedLegacyFile = $blockedLegacyFolder . '/epochs.php';
            $blockedStableFile = $blocker . '/stable/epochs.php';

            if (file_put_contents($blocker, 'not a directory') === false
                || !mkdir($blockedLegacyFolder, 0755, true)
                || file_put_contents($blockedLegacyFile, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Could not create the blocked epoch anchor fixture.');
            }

            $failedClosed = false;

            try {
                (new EpochAnchor($services, $blockedStableFile, $blockedLegacyFile))->migrateLegacy();
            } catch (\RuntimeException $exception) {
                $failedClosed = $exception->getMessage() === 'The stable Appointments epoch anchor is not writable.'
                    && is_file($blockedLegacyFile);
            }

            $invalidStableFolder = $root . '/invalid-stable';
            $invalidLegacyFolder = $root . '/invalid-legacy';
            $invalidStableFile = $invalidStableFolder . '/epochs.php';
            $invalidLegacyFile = $invalidLegacyFolder . '/epochs.php';
            $invalidLegacyBytes = "<?php defined('_JEXEC') or die;\n{}\n";

            if (!mkdir($invalidStableFolder, 0755, true)
                || !mkdir($invalidLegacyFolder, 0755, true)
                || file_put_contents($invalidStableFile, $bytes) !== strlen($bytes)
                || file_put_contents($invalidLegacyFile, $invalidLegacyBytes) !== strlen($invalidLegacyBytes)) {
                throw new \RuntimeException('Could not create the invalid legacy epoch anchor fixture.');
            }

            $anchor = new EpochAnchor($services, $invalidStableFile, $invalidLegacyFile);
            $anchor->migrateLegacy();
            $anchor->migrateLegacy();
            $invalidLegacyIgnored = file_get_contents($invalidStableFile) === $bytes
                && file_get_contents($invalidLegacyFile) === $invalidLegacyBytes
                && (new EpochAnchor($services, $invalidStableFile))->minimum(EpochAnchorInterface::KIND_USER, $id) === 7;

            return $migrated && $failedClosed && $invalidLegacyIgnored;
        } finally {
            foreach ([
                $stableFile,
                $stableFile . '.lock',
                $legacyFile,
                $legacyFile . '.lock',
                $root . '/not-a-directory',
                $root . '/blocked-legacy/epochs.php',
                $root . '/blocked-legacy/epochs.php.lock',
                $root . '/invalid-stable/epochs.php',
                $root . '/invalid-stable/epochs.php.lock',
                $root . '/invalid-legacy/epochs.php',
                $root . '/invalid-legacy/epochs.php.lock',
            ] as $file) {
                if (is_file($file) && !@unlink($file)) {
                    throw new \RuntimeException('Could not remove a legacy-only epoch anchor fixture.');
                }
            }

            foreach ([
                $legacyFolder,
                $stableFolder,
                $root . '/blocked-legacy',
                $root . '/invalid-stable',
                $root . '/invalid-legacy',
                $root,
            ] as $folder) {
                if (is_dir($folder) && !@rmdir($folder)) {
                    throw new \RuntimeException('Could not remove a legacy-only epoch anchor fixture folder.');
                }
            }
        }
    });

    $suite->test('B: recordAfterCommit anchors only what was committed, nothing while a transaction is open, never a rolled-back value', static function () use ($services, &$st) {
        $file = sys_get_temp_dir() . '/teamb-anchor-' . bin2hex(random_bytes(6)) . '/epochs.php';
        $anchor = new EpochAnchor($services, $file);
        $jdb = $services->db();
        $jdb->transactionStart();
        $anchor->recordAfterCommit(EpochAnchorInterface::KIND_CALENDAR_KEY, $st['calendar']);
        $queued = $anchor->minimum(EpochAnchorInterface::KIND_CALENDAR_KEY, $st['calendar']) === 0;
        // The end of a request with a transaction still open (fatal error,
        // timeout) anchors nothing: the connection rolls back when it closes.
        $anchor->flush();
        $skipped = !is_file($file) || (new EpochAnchor($services, $file))->minimum(EpochAnchorInterface::KIND_CALENDAR_KEY, $st['calendar']) === 0;
        $jdb->transactionRollback();
        $anchor->flush();
        $committed = (new EpochAnchor($services, $file))->minimum(EpochAnchorInterface::KIND_CALENDAR_KEY, $st['calendar']) >= 1;

        foreach (glob(\dirname($file) . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }

        @rmdir(\dirname($file));

        return $queued && $skipped && $committed;
    });

    $suite->test('B: a calendar whose key version is anchored above its newest key row fails closed', static function () use ($services, &$recovery, &$st) {
        $before = TeamServices::fromApplication()->keys()->recoverKeyring($st['calendar'], $recovery) !== null;
        $services->anchor()->record(EpochAnchorInterface::KIND_CALENDAR_KEY, $st['calendar'], 99);

        return $before && (!$services->anchor()->writable()
            || TeamServices::fromApplication()->keys()->recoverKeyring($st['calendar'], $recovery) === null);
    });

    $suite->test('B: without a writable anchor everything works without it', static function () use ($services) {
        $anchor = new EpochAnchor($services, '/proc/teamb-not-writable/epochs.php');

        return !$anchor->writable() && $anchor->minimum(EpochAnchorInterface::KIND_USER, 1) === 0 && $anchor->accepts(EpochAnchorInterface::KIND_USER, 1, 1);
    });

    $suite->test('B: removes its fixture data', static function () use ($db, $p, $anchorFile, &$st) {
        if (!$st['anchorExisted']) {
            foreach ([$anchorFile, $anchorFile . '.lock'] as $file) {
                @unlink($file);
            }

            foreach (glob(\dirname($anchorFile) . '/*.tmp') ?: [] as $leftover) {
                @unlink($leftover);
            }

            if (!$st['anchorDir']) {
                @rmdir(\dirname($anchorFile));
            }
        }
        $users = implode(',', array_map('intval', $st['users'] ?: [0]));

        if ($st['calendar'] > 0) {
            $db->query("DELETE FROM {$p}appointments_calendar_grants WHERE calendar_id = {$st['calendar']}");
            $db->query("DELETE FROM {$p}appointments_calendars WHERE id = {$st['calendar']}");
        }

        $db->query("DELETE FROM {$p}appointments_calendar_key_wraps WHERE user_id IN ({$users})");
        $db->query("DELETE FROM {$p}appointments_user_keys WHERE user_id IN ({$users})");
        $db->query("DELETE FROM {$p}user_mfa WHERE user_id IN ({$users})");
        $db->query("DELETE FROM {$p}session WHERE userid IN ({$users})");
        $db->query("DELETE FROM {$p}user_usergroup_map WHERE user_id IN ({$users})");
        $db->query("DELETE FROM {$p}users WHERE id IN ({$users})");

        if ($st['createdRecovery']) {
            $db->query("DELETE FROM {$p}appointments_keyring WHERE purpose = 'recovery'");
        }

        return (int) $db->query("SELECT COUNT(*) FROM {$p}users WHERE id IN ({$users})")->fetch_row()[0] === 0
            && (int) $db->query("SELECT COUNT(*) FROM {$p}appointments_calendar_keys WHERE calendar_id = " . (int) $st['calendar'])->fetch_row()[0] === 0;
    });
};

/**
 * The Joomla session registry for a session ID, or the user's newest session when omitted.
 */
function teamBSession(mysqli $db, string $prefix, int $userId, ?string $sessionId = null): ?\Joomla\Registry\Registry
{
    $where = $sessionId === null ? '' : " AND session_id = '" . $db->real_escape_string($sessionId) . "'";
    $result = $db->query("SELECT data FROM {$prefix}session WHERE userid = {$userId}{$where} ORDER BY time DESC LIMIT 1");
    $data = $result ? (string) ($result->fetch_row()[0] ?? '') : '';

    if (!preg_match('/joomla\|s:\d+:"([^"]*)"/', $data, $match)) {
        return null;
    }

    $registry = @unserialize((string) base64_decode($match[1]));

    return $registry instanceof \Joomla\Registry\Registry ? $registry : null;
}

/**
 * RFC 6238 code (SHA-1, 30 s, 6 digits) as Joomla's TOTP plugin checks it.
 */
function teamBTotp(string $base32, int $time): string
{
    $bits = '';

    foreach (str_split($base32) as $char) {
        $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
    }

    $key = '';

    foreach (str_split(substr($bits, 0, intdiv(\strlen($bits), 8) * 8), 8) as $byte) {
        $key .= \chr(bindec($byte));
    }

    $hash = hash_hmac('sha1', pack('J', intdiv($time, 30)), $key, true);
    $offset = \ord($hash[19]) & 0x0f;
    $value = ((\ord($hash[$offset]) & 0x7f) << 24) | (\ord($hash[$offset + 1]) << 16) | (\ord($hash[$offset + 2]) << 8) | \ord($hash[$offset + 3]);

    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/**
 * The cookie jar file of an AppointmentsHttp client.
 */
function teamBCookieJar(AppointmentsHttp $http): string
{
    return (string) (new \ReflectionProperty($http, 'cookie'))->getValue($http);
}
