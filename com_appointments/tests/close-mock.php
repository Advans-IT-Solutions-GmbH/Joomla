<?php
/**
 * Standalone synthetic lifecycle test. No network, Joomla installation or credentials.
 * A local fake Close API stands in for every remote organisation; nothing contacts a real account.
 * SQLite executes the queue SQL; MySQL advisory/row locks are represented, not concurrency-tested.
 * Run: php -d extension=pdo_sqlite -d extension=sodium -d extension=mbstring tests/close-mock.php
 */

namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\CMS {
    final class Factory
    {
        public static function getApplication(): object
        {
            return new class {
                public function get(string $name, mixed $default = null): mixed
                {
                    return $name === 'secret' ? str_repeat('synthetic-site-secret-', 3) : $default;
                }
            };
        }
        public static ?\Joomla\Database\DatabaseInterface $database = null;
        public static function getContainer(): object
        {
            return new class {
                public function get(string $id): ?\Joomla\Database\DatabaseInterface { return Factory::$database; }
            };
        }
    }
}
namespace Joomla\CMS\Log {
    final class Log
    {
        public const WARNING = 4;
        /** @var list<string> */
        public static array $entries = [];
        public static function add(string $message, int $priority = self::WARNING, string $category = ''): void
        {
            self::$entries[] = $category . ': ' . $message;
        }
    }
}
namespace Joomla\CMS\Component {
    final class ComponentHelper
    {
        public static object $params;
        public static function getParams(string $name): object { return self::$params; }
    }
}
namespace Advans\Component\Appointments\Administrator\Service\Close {
    function time(): int { return $GLOBALS['close_mock_time'] ?? \time(); }
}

namespace {
    define('_JEXEC', 1);
    // No server key exists below this folder and the table is empty: the installation derives its keys from the site secret.
    define('JPATH_ADMINISTRATOR', __DIR__ . '/no-administrator');
    $src = dirname(__DIR__) . '/administrator/components/com_appointments/src/';
    spl_autoload_register(static function (string $class) use ($src): void {
        $prefix = 'Advans\\Component\\Appointments\\Administrator\\';
        if (str_starts_with($class, $prefix)) {
            require_once $src . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    });

    use Advans\Component\Appointments\Administrator\Helper\Attribution;
    use Advans\Component\Appointments\Administrator\Service\Close\Client;
    use Advans\Component\Appointments\Administrator\Service\Close\CredentialStore;
    use Advans\Component\Appointments\Administrator\Service\Close\DeliveryException;
    use Advans\Component\Appointments\Administrator\Service\Close\Profile;
    use Advans\Component\Appointments\Administrator\Service\Close\Queue;
    use Advans\Component\Appointments\Administrator\Service\Close\Settings;
    use Advans\Component\Appointments\Administrator\Service\Close\Transport;
    use Advans\Component\Appointments\Administrator\Service\PrivacyOutcome;
    use Joomla\CMS\Component\ComponentHelper;

    final class Params
    {
        public function __construct(public array $values) {}
        public function get(string $name, mixed $default = null): mixed { return $this->values[$name] ?? $default; }
    }

    final class MemoryDatabase implements \Joomla\Database\DatabaseInterface
    {
        public \PDO $pdo;
        private string $sql = '';
        public bool $locked = false;
        public bool $failWrite = false;
        public array $lockNames = [];
        public ?\Closure $afterCommit = null;
        public function __construct()
        {
            $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $this->pdo->exec('CREATE TABLE test_appointments_close_delivery (
                booking_id INTEGER PRIMARY KEY, profile TEXT, uid TEXT, target_sequence INTEGER, state TEXT, operation TEXT,
                reason TEXT, binding TEXT, organization_id TEXT, lead_id TEXT, contact_id TEXT, contact_created INTEGER, activity_id TEXT,
                attempts INTEGER, next_attempt INTEGER, last_attempt INTEGER, mac TEXT, match_rule TEXT, match_candidates TEXT, task_id TEXT, changes TEXT)');
            $this->pdo->exec('CREATE TABLE test_appointments_server_key (id INTEGER PRIMARY KEY, active TEXT, former TEXT, team TEXT, changed_utc TEXT)');
            $this->pdo->exec('CREATE TABLE test_appointments_close_limits (profile TEXT PRIMARY KEY, paused_until INTEGER)');
            $this->pdo->exec('CREATE TABLE test_appointments_close_credentials (eventtype_id INTEGER PRIMARY KEY, secret TEXT,
                modified_utc TEXT, modified_by INTEGER)');
            $this->pdo->exec('CREATE TABLE test_appointments_bookings (
                id INTEGER PRIMARY KEY, uid TEXT, sequence INTEGER, eventtype_id INTEGER, anonymised_utc TEXT,
                invitee_name TEXT, invitee_first_name TEXT, invitee_last_name TEXT, invitee_email TEXT, invitee_phone TEXT, start_utc TEXT, end_utc TEXT,
                state INTEGER, custom_fields TEXT, guest_emails TEXT, conference_url TEXT, attribution TEXT)');
            $this->pdo->exec('CREATE TABLE test_appointments_eventtypes (id INTEGER PRIMARY KEY, title TEXT)');
            $this->pdo->exec("INSERT INTO test_appointments_eventtypes VALUES (1,'Synthetic first call'),(2,'Synthetic IT call'),"
                . "(3,'Synthetic product call'),(4,'Synthetic unrouted call'),(5,'Synthetic activity call'),(6,'Synthetic campaign call'),(7,'Synthetic review call')");
            $this->pdo->exec('CREATE TABLE test_appointments_fields (id INTEGER PRIMARY KEY, label TEXT)');
            $this->pdo->exec("INSERT INTO test_appointments_fields VALUES (11,'Company'),(12,'Role'),(13,'Topic'),(14,'Systems'),"
                . "(31,'Company or club'),(32,'Request type'),(33,'Excel version'),(71,'Company'),(72,'Function'),(73,'Employees'),(74,'Topics'),(75,'Message'),(99,'Never transferred')");
            $this->pdo->exec('CREATE TABLE test_appointments_privacy_cleanup (request_id INTEGER)');
            $this->pdo->exec('CREATE TABLE test_appointments_privacy_outcomes (request_id INTEGER PRIMARY KEY, complete INTEGER)');
            $this->pdo->exec('CREATE TABLE test_appointments_privacy_staff (request_id INTEGER PRIMARY KEY, payload TEXT)');
        $this->pdo->exec('CREATE TABLE test_appointments_privacy_review (request_id INTEGER)');
        }
        public function getPrefix(): string { return 'test_'; }
        public function quoteName(string|array $name): string|array
        {
            return is_array($name) ? array_map($this->quoteName(...), $name) : '`' . str_replace('#__', 'test_', $name) . '`';
        }
        public function quote(string $value): string { return $this->pdo->quote($value); }
        public array $queries = [];
        public function setQuery(string $query): self
        {
            $this->queries[] = $query;
            $this->sql = str_replace([' FOR UPDATE', ' LOCK IN SHARE MODE', 'ON DUPLICATE KEY UPDATE complete = VALUES(complete)'],
                ['', '', 'ON CONFLICT(request_id) DO UPDATE SET complete = excluded.complete'], $query);
            return $this;
        }
        public function loadAssoc(): array|false { return $this->pdo->query($this->sql)->fetch(\PDO::FETCH_ASSOC); }
        public function loadAssocList(): array { return $this->pdo->query($this->sql)->fetchAll(\PDO::FETCH_ASSOC); }
        public function execute(): bool { $this->pdo->exec($this->sql); return true; }
        public function loadResult(): mixed
        {
            if ($this->sql === 'SELECT DATABASE()') { return 'synthetic_database'; }
            if (str_contains($this->sql, 'GET_LOCK')) {
                $this->lockNames[] = $this->sql;
                return $this->locked ? 0 : ($this->locked = true);
            }
            if (str_contains($this->sql, 'RELEASE_LOCK')) {
                $this->locked = false;
                return 1;
            }
            $value = $this->pdo->query($this->sql)->fetchColumn();
            return $value === false ? null : $value;
        }
        public function transactionStart(): void { $this->pdo->beginTransaction(); }
        public function transactionCommit(): void
        {
            $this->pdo->commit();
            if ($this->afterCommit !== null) {
                ($this->afterCommit)();
            }
        }
        public function transactionRollback(): void { if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); } }
        public function insertObject(string $table, object &$row): bool
        {
            $values = (array) $row;
            $query = $this->pdo->prepare('INSERT INTO ' . $this->quoteName($table) . ' (`'
                . implode('`,`', array_keys($values)) . '`) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')');
            return $query->execute(array_values($values));
        }
        public function updateObject(string $table, object &$row, string $key): bool
        {
            if ($this->failWrite && str_contains($table, 'close') && ($row->state ?? '') === 'done') {
                $this->failWrite = false;
                throw new \RuntimeException('Synthetic persistence failure after remote success.');
            }
            $values = (array) $row;
            $id = $values[$key];
            unset($values[$key]);
            $sets = array_map(static fn ($name): string => '`' . $name . '` = ?', array_keys($values));
            $query = $this->pdo->prepare('UPDATE ' . $this->quoteName($table) . ' SET ' . implode(',', $sets) . ' WHERE `' . $key . '` = ?');
            return $query->execute([...array_values($values), $id]);
        }
    }

    /** One synthetic Close organisation. It refuses DELETE so any deletion attempt fails loudly. */
    final class FakeClose
    {
        public array $requests = [];
        public array $contacts = [];
        public array $objects = [];
        /** The related object (or contact_name) of every contact search, in order. */
        public array $searches = [];
        /** The text condition mode of every contact search, in order. */
        public array $searchModes = [];
        /** [opaque request cursor, limit] of every search page read. */
        public array $pages = [];
        public string $mode = 'ok';
        public ?string $orgId = null;
        public array $leadFields = ['cf_origin' => false, 'cf_funnel' => false, 'cf_systems' => true, 'cf_product' => false];
        /** Contact custom fields: cf_ ID => accepts multiple values. */
        public array $contactFields = [];
        /** cf_ ID => name in the lead field catalog; the ID itself where none is set. */
        public array $fieldNames = [];
        /** cf_ ID => the choices a choices field accepts. */
        public array $choices = [];
        public ?\Closure $onPut = null;
        private int $next = 0;
        public function __construct(public string $org) {}
        public function handle(string $method, string $path, ?array $payload): array
        {
            $this->requests[] = [$method, $path, $payload];
            if ($method === 'DELETE') {
                throw new \LogicException('Synthetic Close refuses DELETE.');
            }
            if ($this->mode === '429') {
                return ['code' => 429, 'retry_after' => 60];
            }
            if ($method === 'GET' && $path === '/api/v1/me/') {
                return ['code' => 200, 'data' => ['id' => 'user_synthetic', 'organizations' => [['id' => $this->orgId ?? 'orga_' . $this->org]]]];
            }
            if ($path === '/api/v1/data/search/' && $this->mode === 'search503') {
                return ['code' => 503];
            }
            if ($path === '/api/v1/data/search/') {
                // The three searches of Client::match(): e-mail and telephone of a related object, the contact name.
                $condition = $payload['query']['queries'][1];
                $this->searches[] = $condition['related_object_type'] ?? 'contact_name';
                $mode = $condition['related_query']['condition']['mode'] ?? $condition['condition']['mode'] ?? '';
                $this->searchModes[] = $mode;
                $value = $condition['related_query']['condition']['value'] ?? $condition['condition']['value'];
                $queryWords = $mode === 'full_words'
                    ? array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim($value))) ?: []))
                    : [];
                $found = array_values(array_filter($this->contacts, static function (array $contact) use ($condition, $value, $mode): bool {
                    return match ($condition['related_object_type'] ?? '') {
                        // A domain asked for as words finds the addresses at that domain, like Close's word search.
                        'contact_email' => $mode === 'full_words'
                            ? array_filter($contact['emails'] ?? [], static fn ($e) => str_ends_with(strtolower($e['email']), '@' . strtolower($value))) !== []
                            : in_array(strtolower($value), array_map(static fn ($e) => strtolower($e['email']), $contact['emails'] ?? []), true),
                        'contact_phone' => in_array($value, array_column($contact['phones'] ?? [], 'phone'), true),
                        default => false,
                    };
                }));
                if (($condition['field']['object_type'] ?? '') === 'lead') {
                    // The lead name search of the duplicate check: leads whose name has all the words.
                    $this->searches[array_key_last($this->searches)] = 'lead_name';
                    $found = [];
                    foreach ($this->objects as $id => $object) {
                        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) ($object['name'] ?? ''))) ?: []));
                        if (str_starts_with($id, 'lead_') && array_diff($queryWords, $words) === []) {
                            $found[] = ['id' => $id, 'name' => $object['name']];
                        }
                    }
                } elseif ($this->searches[array_key_last($this->searches)] === 'contact_name' && $mode === 'full_words') {
                    $found = array_values(array_filter($this->contacts, static function (array $contact) use ($queryWords): bool {
                        $nameWords = array_values(array_filter(preg_split('/\s+/u',
                            mb_strtolower(trim((string) ($contact['name'] ?? '')))) ?: []));
                        return array_diff($queryWords, $nameWords) === [];
                    }));
                }
                if ($this->mode === 'ambiguous') {
                    $found = [$found[0] ?? [], $found[0] ?? []];
                }
                // Pages as Close returns them: the cursor of the next page, null after the last one.
                $limit = (int) $payload['_limit'];
                $cursor = $payload['cursor'] ?? null;
                $offset = 0;
                if ($cursor !== null && preg_match('/^synthetic-cursor-(\d+)$/D', $cursor, $match) === 1) {
                    $offset = (int) $match[1];
                } elseif ($cursor !== null) {
                    return ['code' => 400, 'body' => '{}'];
                }
                $this->pages[] = [$cursor, $limit];
                return ['code' => 200, 'data' => ['data' => array_slice($found, $offset, $limit),
                    'cursor' => count($found) > $offset + $limit ? 'synthetic-cursor-' . ($offset + $limit) : null]];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/lead/(lead_\w+)/\?_fields=id,name$~', $path, $match)) {
                return isset($this->objects[$match[1]]) ? ['code' => 200, 'data' => ['id' => $match[1], 'name' => $this->objects[$match[1]]['name'] ?? '']]
                    : ['code' => 404, 'body' => '{}'];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/custom_field/lead/\?_limit=(\d+)&_skip=(\d+)$~', $path, $match)) {
                // The lead field catalog, read only to resolve a field configured by its name.
                $fields = [];
                foreach ($this->leadFields as $id => $multiple) {
                    $fields[] = ['id' => $id, 'name' => $this->fieldNames[$id] ?? $id, 'type' => 'text', 'accepts_multiple_values' => $multiple];
                }
                return ['code' => 200, 'data' => ['data' => array_slice($fields, (int) $match[2], (int) $match[1]),
                    'has_more' => count($fields) > (int) $match[2] + (int) $match[1]]];
            }
            if (preg_match('~^/api/v1/lead/(lead_\w+)/$~', $path, $match) && in_array($method, ['GET', 'PUT'], true)) {
                if (!isset($this->objects[$match[1]])) {
                    return ['code' => 404, 'body' => '{}'];
                }
                if ($method === 'PUT') {
                    if ($this->onPut !== null) {
                        // Another Close writer changes the lead between our read and our write.
                        ($this->onPut)($match[1]);
                    }
                    // A choices field accepts only its existing choices, as Close does.
                    foreach ($this->choices as $field => $allowed) {
                        foreach ([...(array) ($payload['custom.' . $field] ?? []), ...(array) ($payload['custom.' . $field . '.add'] ?? [])] as $value) {
                            if (!in_array($value, $allowed, true)) {
                                return ['code' => 400, 'body' => '{"field-errors":{}}'];
                            }
                        }
                    }
                    foreach ($payload as $key => $value) {
                        if (str_ends_with($key, '.add')) {
                            // Close's add operation: one value appended to a multi-value field, the list is not sent.
                            $field = substr($key, 0, -4);
                            $this->objects[$match[1]][$field] = [...(array) ($this->objects[$match[1]][$field] ?? []), $value];
                            unset($payload[$key]);
                        }
                    }
                    $this->objects[$match[1]] = array_replace($this->objects[$match[1]], $payload);
                }
                return ['code' => 200, 'data' => ['id' => $match[1]] + $this->objects[$match[1]]];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/custom_field/contact/(cf_\w+)/$~', $path, $match)) {
                return isset($this->contactFields[$match[1]]) ? ['code' => 200, 'data' => ['id' => $match[1], 'type' => 'text',
                    'accepts_multiple_values' => $this->contactFields[$match[1]]]] : ['code' => 404, 'body' => '{}'];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/custom_field/contact/\?_limit=(\d+)&_skip=(\d+)$~', $path, $match)) {
                $fields = [];
                foreach ($this->contactFields as $id => $multiple) {
                    $fields[] = ['id' => $id, 'name' => $this->fieldNames[$id] ?? $id, 'type' => 'text', 'accepts_multiple_values' => $multiple];
                }
                return ['code' => 200, 'data' => ['data' => array_slice($fields, (int) $match[2], (int) $match[1]),
                    'has_more' => count($fields) > (int) $match[2] + (int) $match[1]]];
            }
            if ($method === 'PUT' && preg_match('~^/api/v1/contact/(cont_\w+)/$~', $path, $match) && isset($this->contacts[$match[1]])) {
                if ($this->mode === 'contact503') {
                    return ['code' => 503];
                }
                $this->contacts[$match[1]] = array_replace($this->contacts[$match[1]], $payload);
                return ['code' => 200, 'data' => $this->contacts[$match[1]]];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/custom_field/lead/(cf_\w+)/$~', $path, $match)) {
                return isset($this->leadFields[$match[1]]) ? ['code' => 200, 'data' => ['id' => $match[1],
                    'accepts_multiple_values' => $this->leadFields[$match[1]]] + (isset($this->choices[$match[1]])
                        ? ['type' => 'choices', 'choices' => $this->choices[$match[1]]] : ['type' => 'text'])] : ['code' => 404, 'body' => '{}'];
            }
            if ($method === 'GET' && $path === '/api/v1/custom_activity/actitype_synthetic/') {
                return ['code' => 200, 'data' => ['id' => 'actitype_synthetic', 'fields' => array_map(static fn ($id) =>
                    ['id' => $id, 'type' => 'text'], ['cf_uid', 'cf_seq', 'cf_start', 'cf_end', 'cf_state', 'cf_source',
                        'cf_event', 'cf_campaign', 'cf_new', 'cf_topic', 'cf_match'])]];
            }
            if ($method === 'POST' && $path === '/api/v1/lead/') {
                foreach ($this->choices as $field => $allowed) {
                    foreach ((array) ($payload['custom.' . $field] ?? []) as $value) {
                        if (!in_array($value, $allowed, true)) {
                            return ['code' => 400, 'body' => '{"field-errors":{}}'];
                        }
                    }
                }
                $lead = 'lead_' . $this->org . ++$this->next;
                $contact = 'cont_' . $this->org . $this->next;
                $this->objects[$lead] = $payload;
                $this->contacts[$contact] = ['id' => $contact, 'lead_id' => $lead] + $payload['contacts'][0];
                if ($this->mode === 'leadtimeout') {
                    throw new \RuntimeException('Synthetic timeout after remote write.');
                }
                return ['code' => 200, 'data' => ['id' => $lead, 'contacts' => [['id' => $contact]]]];
            }
            if ($method === 'POST' && $path === '/api/v1/contact/') {
                // A new contact on an existing lead.
                if (!isset($this->objects[$payload['lead_id'] ?? '']) || $this->mode === 'contact400') {
                    return ['code' => 400, 'body' => '{}'];
                }
                $contact = 'cont_' . $this->org . ++$this->next;
                $this->contacts[$contact] = ['id' => $contact] + $payload;
                return ['code' => 200, 'data' => $this->contacts[$contact]];
            }
            if ($method === 'POST' && $path === '/api/v1/task/') {
                $id = 'task_' . $this->org . ++$this->next;
                $this->objects[$id] = $payload + ['id' => $id];
                if ($this->mode === 'tasktimeout') {
                    throw new \RuntimeException('Synthetic timeout after remote write.');
                }
                if (isset($payload['assigned_to']) && $payload['assigned_to'] === 'user_unknown') {
                    unset($this->objects[$id]);
                    return ['code' => 400, 'body' => '{}'];
                }
                return ['code' => 200, 'data' => $this->objects[$id]];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/task/(task_\w+)/$~', $path, $match)) {
                return isset($this->objects[$match[1]]) ? ['code' => 200, 'data' => $this->objects[$match[1]]] : ['code' => 404, 'body' => '{}'];
            }
            if ($method === 'GET' && preg_match('~^/api/v1/contact/(cont_\w+)/$~', $path, $match)) {
                return isset($this->contacts[$match[1]]) ? ['code' => 200, 'data' => $this->contacts[$match[1]]] : ['code' => 404, 'body' => '{}'];
            }
            if ($method === 'POST' && in_array($path, ['/api/v1/activity/note/', '/api/v1/activity/custom/'], true)) {
                $id = 'acti_' . $this->org . ++$this->next;
                $this->objects[$id] = $payload + ['id' => $id, 'kind' => $path];
                if ($this->mode === 'timeout') {
                    throw new \RuntimeException('Synthetic timeout after remote write.');
                }
                if ($this->mode === '503') {
                    return ['code' => 503];
                }
                return ['code' => 200, 'data' => $this->objects[$id]];
            }
            if (preg_match('~^/api/v1/activity/(?:note|custom)/(acti_\w+)/$~', $path, $match) && isset($this->objects[$match[1]])) {
                if ($method === 'PUT') {
                    $this->objects[$match[1]] = array_replace($this->objects[$match[1]], $payload);
                }
                return ['code' => 200, 'data' => $this->objects[$match[1]]];
            }
            return ['code' => 404, 'body' => '{}'];
        }
        public function count(string $method, string $path = ''): int
        {
            return count(array_filter($this->requests, static fn ($request) => $request[0] === $method
                && ($path === '' || $request[1] === $path)));
        }
    }

    $checks = 0;
    $check = static function (bool $ok, string $label) use (&$checks): void {
        if (!$ok) { throw new \RuntimeException('FAIL ' . $label); }
        $checks++;
        echo 'PASS ' . $label . "\n";
    };
    $profileMain = ['key' => 'main', 'eventtypes' => ['1', '2'], 'origin' => 'https://main.example.test',
        'credential_env' => 'SYNTHETIC_MAIN_KEY', 'delivery' => 'note', 'note_answers' => '11,12,13,14',
        'campaign' => 'Synthetic campaign', 'source' => 'Website booking', 'lead_name' => '11', 'contact_title' => '12',
        'lead_answers' => '{"14":"cf_systems"}', 'lead_values' => '{"cf_origin":"Website","cf_funnel":"Website | First call"}'];
    $profileQr = ['key' => 'qr', 'eventtypes' => ['3'], 'origin' => 'https://qr.example.test',
        'credential_env' => 'SYNTHETIC_QR_KEY', 'delivery' => 'note', 'note_answers' => '31,32,33',
        'campaign' => 'Product', 'lead_name' => '31', 'lead_answers' => '{"32":"cf_product"}'];
    $params = new Params(['close_enabled' => 0, 'close_profiles' => ['close_profiles0' => $profileMain, 'close_profiles1' => $profileQr]]);
    ComponentHelper::$params = $params;
    $db = new MemoryDatabase();
    \Joomla\CMS\Factory::$database = $db;
    $remote = ['main' => new FakeClose('main'), 'qr' => new FakeClose('qr')];
    $origins = [];
    // Every request with the key it was sent with: [profile, key or null for the profile variable, method, path, payload].
    $keyed = [];
    $factory = static function (Profile $profile, ?string $key = null) use (&$remote, &$origins, &$keyed): \Closure {
        if ($profile->credential === 'SYNTHETIC_MISSING_KEY' && $key === null) {
            throw new \RuntimeException('Synthetic missing credential.');
        }
        if ($profile->credential === '' && $key === null) {
            // The production rule for a profile without a variable and without a stored key.
            return Transport::forProfile($profile, null);
        }
        $origins[$profile->key] = $profile->origin;
        return static function (string $method, string $path, ?array $payload) use ($profile, $key, &$remote, &$keyed): array {
            $keyed[] = [$profile->key, $key, $method, $path, json_encode($payload)];
            if ($remote[$profile->key]->mode === 'leak') {
                throw new \RuntimeException('Synthetic transport failure for ' . $key);
            }
            if ($remote[$profile->key]->mode === 'leak401') {
                return ['code' => 401, 'body' => '{"error":"Invalid API key ' . $key . '"}'];
            }
            return $remote[$profile->key]->handle($method, $path, $payload);
        };
    };
    $translate = static fn (string $key): string => ['COM_APPOINTMENTS_CLOSE_CHANGE_LINE' => '%1$s: old «%2$s» → new «%3$s»',
    'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_KEPT' => '%1$s: kept «%2$s», not applied «%3$s»',
    'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_FILLED' => '%1$s: empty → new «%3$s»', 'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_DIFFERS' => '%1$s: differs from «%2$s», not applied «%3$s»',
    'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_EMAIL' => 'E-mail',
    'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_PHONE' => 'Telephone', 'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_TITLE' => 'Title'][$key] ?? $key;
    $queue = new Queue($db, $params, $factory, static fn (array $row): array => $row, $translate, 'Europe/Zurich');
    $all = static function () use (&$remote): array {
        return array_merge(...array_map(static fn (FakeClose $close) => $close->requests, array_values($remote)));
    };
    $staffScope = static function (int $id) use ($db): void {
        $keys = \Advans\Component\Appointments\Administrator\Helper\KeyProvider::fromApplication();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $payload = base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode(['user_id' => 0, 'address' => str_repeat('a', 64), 'complete' => true,
                'attempt_pending' => false, 'attempt' => str_repeat('b', 32)], JSON_THROW_ON_ERROR),
            'appointments-privacy-staff:' . $id, $nonce, $keys->key('privacy-staff')));
        $db->pdo->prepare('INSERT OR REPLACE INTO test_appointments_privacy_staff VALUES (?,?)')->execute([$id, $payload]);
    };
    $booking = static fn (int $id, int $event, string $email, array $answers): array => ['id' => $id,
        'uid' => str_pad(dechex($id), 64, '0', STR_PAD_LEFT), 'sequence' => 0, 'eventtype_id' => $event, 'anonymised_utc' => null,
        'invitee_name' => 'Synthetic Invitee ' . $id, 'invitee_first_name' => 'Synthetic', 'invitee_last_name' => 'Invitee ' . $id,
        'invitee_email' => $email, 'invitee_phone' => '+41000000' . $id,
        'start_utc' => '2027-01-10 10:00:00', 'end_utc' => '2027-01-10 10:30:00', 'state' => 1,
        'custom_fields' => json_encode($answers + ['99' => 'NEVER_EXPORT']), 'guest_emails' => 'NEVER_GUEST',
        'conference_url' => 'NEVER_CAPABILITY'];
    $enrol = static function (array $row) use ($db): array {
        $object = (object) $row;
        $db->insertObject('#__appointments_bookings', $object);
        $db->transactionStart();
        Queue::changed($db, $row, created: true);
        $db->transactionCommit();
        return $row;
    };
    $mutate = static function (array $row, array $fields, bool $erase = false) use ($db): array {
        $row = array_replace($row, $fields);
        $db->transactionStart();
        $object = (object) $row;
        $db->updateObject('#__appointments_bookings', $object, 'id');
        Queue::changed($db, $row, $erase);
        $db->transactionCommit();
        return $row;
    };
    $state = static fn (int $id): array|false => $db->setQuery('SELECT * FROM test_appointments_close_delivery WHERE booking_id = ' . $id)->loadAssoc();
    $lifeSciences = ['11' => 'Synthetic Pharma AG', '12' => 'Head of QA', '13' => 'Validation question', '14' => ['ERP', 'LIMS']];

    // Disabled: nothing is enrolled and nothing is sent.
    $enrol($booking(1, 1, 'one@example.test', $lifeSciences));
    $check($state(1) === false && $queue->run()['disabled'] === 1 && $all() === [], 'disabled: no enrolment and no network');
    $params->values['close_enabled'] = 1;

    // Routing per event type.
    $enrol($booking(2, 4, 'unrouted@example.test', []));
    $check($state(2) === false, 'event type without a profile is never enrolled');
    $db->queries = [];
    $first = $enrol($booking(3, 1, 'new@example.test', $lifeSciences));
    $check(preg_grep('/FOR UPDATE|^DELETE/', $db->queries) === [],
        'enrolment takes no locking read on a missing key, so concurrent bookings cannot deadlock on a gap lock');
    $check($state(3)['profile'] === 'main', 'event type is routed to its profile at enrolment');
    $qr = $enrol($booking(4, 3, 'known@example.test', ['31' => 'Synthetic Club', '32' => 'Template', '33' => 'Excel for Windows']));
    $remote['qr']->contacts['cont_known'] = ['id' => 'cont_known', 'lead_id' => 'lead_known',
        'emails' => [['email' => 'KNOWN@example.test']], 'name' => 'Existing'];
    // The known lead already has a product: 'Lead fields from answers' fill existing leads only where empty.
    $remote['qr']->objects['lead_known'] = ['name' => 'Existing club', 'custom.cf_product' => 'Add-in'];
    $result = $queue->run();
    $check($result['failed'] === 0 && $state(3)['state'] === 'done' && $state(4)['state'] === 'done', 'both profiles deliver');
    $check($origins === ['main' => 'https://main.example.test', 'qr' => 'https://qr.example.test'],
        'each profile uses its own origin and credential reference');
    $check($remote['main']->count('POST', '/api/v1/lead/') === 1 && $remote['qr']->count('POST', '/api/v1/lead/') === 0
        && !str_contains(json_encode($remote['main']->requests), 'known@example.test')
        && !str_contains(json_encode($remote['qr']->requests), 'new@example.test'),
        'a booking reaches only the organisation of its profile');

    // New lead: enriched like the scheduling integration, plus company, title and origin fields.
    $lead = $remote['main']->objects['lead_main1'];
    $check($lead['name'] === 'Synthetic Pharma AG' && $lead['contacts'][0]['title'] === 'Head of QA'
        && $lead['contacts'][0]['emails'][0]['email'] === 'new@example.test'
        && $lead['contacts'][0]['phones'][0]['phone'] === '+410000003', 'new lead uses company as name and function as contact title');
    $check($lead['custom.cf_origin'] === 'Website' && $lead['custom.cf_funnel'] === 'Website | First call'
        && $lead['custom.cf_systems'] === ['ERP', 'LIMS'], 'new lead receives fixed origin values and multi-value answer fields');
    $check($remote['main']->count('GET', '/api/v1/custom_field/lead/cf_systems/') === 1,
        'lead fields are verified before personal data is sent');
    $note = $remote['main']->objects['acti_main2'];
    $check($note['kind'] === '/api/v1/activity/note/' && $note['lead_id'] === 'lead_main1' && $note['contact_id'] === 'cont_main1',
        'booking becomes one note on the new lead and contact');
    $check(str_contains($note['note'], 'Company: Synthetic Pharma AG') && str_contains($note['note'], 'Systems: ERP, LIMS')
        && str_contains($note['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_CAMPAIGN: Synthetic campaign')
        && str_contains($note['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_SOURCE: Website booking')
        && str_contains($note['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_NEW_CONTACT: COM_APPOINTMENTS_CLOSE_NOTE_YES')
        && str_contains($note['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_START: 2027-01-10 11:00 (Europe/Zurich)')
        && str_contains($note['note'], $first['uid']), 'note carries labelled answers, campaign, source, local time and UID');
    $check($note['title'] === 'COM_APPOINTMENTS_CLOSE_NOTE_TITLE' || str_contains($note['title'], 'Synthetic first call'),
        'note title names the event type');
    $serialized = json_encode($all());
    $check(!str_contains($serialized, 'NEVER_'), 'no unlisted answer, guest or conference capability leaves the website');

    // Existing contact: reused, never changed.
    $qrNote = $remote['qr']->objects['acti_qr1'];
    $check($qrNote['lead_id'] === 'lead_known' && $qrNote['contact_id'] === 'cont_known'
        && $remote['qr']->count('PUT') === 0 && $remote['qr']->count('GET', '/api/v1/custom_field/lead/cf_product/') === 1
        && $remote['qr']->requests[0][1] === '/api/v1/me/' && $remote['qr']->requests[1][1] === '/api/v1/custom_field/lead/cf_product/'
        && str_contains($qrNote['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_NEW_CONTACT: COM_APPOINTMENTS_CLOSE_NOTE_NO'),
        'known e-mail reuses contact and lead without any write to them');

    // Reschedule and cancellation update the same note; nothing is deleted.
    $first = $mutate($first, ['sequence' => 1, 'start_utc' => '2027-01-11 09:00:00', 'end_utc' => '2027-01-11 09:30:00']);
    $queue->run();
    $check($remote['main']->count('POST', '/api/v1/activity/note/') === 1 && $remote['main']->count('PUT', '/api/v1/activity/note/acti_main2/') === 1
        && str_contains($remote['main']->objects['acti_main2']['note'], '2027-01-11 10:00 (Europe/Zurich)'),
        'reschedule updates the same note');
    $first = $mutate($first, ['sequence' => 2, 'state' => 2]);
    $queue->run();
    $updated = $remote['main']->objects['acti_main2'];
    $check($updated['title'] === 'COM_APPOINTMENTS_CLOSE_NOTE_TITLE_CANCELLED'
        && str_contains($updated['note'], 'COM_APPOINTMENTS_CLOSE_NOTE_STATE_CANCELLED') && $remote['main']->count('POST', '/api/v1/activity/note/') === 1,
        'cancellation sets the cancelled status on the same note');
    $db->transactionStart();
    Queue::changed($db, array_replace($first, ['sequence' => 1]));
    $db->transactionCommit();
    $before = count($all());
    $queue->run();
    $check(count($all()) === $before && (int) $state(3)['target_sequence'] === 2, 'stale versions cannot regress delivery');

    // Website erasure only drops the local link.
    $before = count($all());
    $mutate($first, ['sequence' => 3, 'anonymised_utc' => '2027-02-01 00:00:00', 'invitee_email' => null], true);
    $queue->run(20, true);
    $check($state(3) === false && count($all()) === $before && isset($remote['main']->objects['acti_main2'], $remote['main']->contacts['cont_main1']),
        'erasure removes the local link and leaves note, contact and lead in Close untouched');
    $mutate($qr, ['sequence' => 1, 'anonymised_utc' => '2027-02-01 00:00:00'], true);
    $db->pdo->exec('DELETE FROM test_appointments_bookings WHERE id = 4');
    $check($state(4) === false && count($all()) === $before, 'hard deletion after transfer sends nothing to Close');
    $pending = $enrol($booking(5, 2, 'later@example.test', ['11' => 'Later Ltd']));
    $mutate($pending, ['sequence' => 1, 'anonymised_utc' => '2027-02-01 00:00:00'], true);
    $queue->run();
    $check($state(5) === false && count($all()) === $before, 'erasure before delivery cancels the transfer locally');

    // A privacy request never waits for Close, even with blocked and uncertain transfers outstanding.
    $remote['main']->mode = 'ambiguous';
    $blocked = $enrol($booking(6, 1, 'new@example.test', $lifeSciences));
    $queue->run();
    $ambiguousNote = $remote['main']->objects[$state(6)['activity_id']] ?? [];
    $check($state(6)['state'] === 'done' && $state(6)['match_rule'] === 'ambiguous_email' && $state(6)['match_candidates'] === 'lead_main1'
        && $remote['main']->count('POST', '/api/v1/lead/') === 2 && $state(6)['lead_id'] !== 'lead_main1'
        && str_contains($ambiguousNote['note'] ?? '', 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_EMAIL')
        && str_contains($ambiguousNote['note'] ?? '', 'COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES: lead_main1'),
        'several e-mail matches never block: a new lead, and the note names the matching leads as possible duplicates');
    $remote['main']->mode = 'ok';
    $staffScope(500);
    PrivacyOutcome::record($db, 500, true);
    $check(!PrivacyOutcome::incomplete($db, 500), 'formal privacy completion is independent of outstanding Close transfers');
    $outcome = file_get_contents(dirname(__DIR__) . '/administrator/components/com_appointments/src/Service/PrivacyOutcome.php');
    $service = file_get_contents(dirname(__DIR__) . '/administrator/components/com_appointments/src/Service/PrivacyService.php');
    $check(!str_contains($outcome, 'Close') && !str_contains($service, 'Close'), 'privacy services carry no Close dependency');
    $mutate($blocked, ['sequence' => 1, 'anonymised_utc' => '2027-02-01 00:00:00'], true);
    $check($state(6) === false, 'erasing a transferred booking leaves no obligation behind');

    // Owner requirement 18.11.2026: an existing lead is found by e-mail, else by telephone, else by
    // first and last name together with the company; never by the name alone. One match: the note goes
    // to it, which is never changed. Several: a new lead whose note names them as possible duplicates.
    $main = $remote['main'];
    $seed = static function (string $contact, string $lead, string $company, string $name, string $email, string $phone) use ($main): void {
        $main->objects[$lead] = ['name' => $company];
        $main->contacts[$contact] = ['id' => $contact, 'lead_id' => $lead, 'name' => $name,
            'emails' => [['email' => $email]], 'phones' => $phone === '' ? [] : [['phone' => $phone, 'phone_formatted' => 'display ' . $phone]]];
    };
    $noteOf = static fn (int $id): string => (string) ($main->objects[$state($id)['activity_id']]['note'] ?? '');
    $person = static fn (array $row, string $first, string $last): array => array_replace($row,
        ['invitee_first_name' => $first, 'invitee_last_name' => $last, 'invitee_name' => $first . ' ' . $last]);
    $check(Client::e164('0041 99 123 45 67') === '+41991234567' && Client::e164('+41 (99) 123-45-67') === '+41991234567'
        && Client::e164('099 123 45 67') === '' && Client::e164('') === '', 'telephone numbers are compared in E.164 form only');
    $check(str_contains((string) ($remote['qr']->objects['acti_qr1']['note'] ?? ''), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_EMAIL')
        && str_contains((string) ($remote['main']->objects['acti_main2']['note'] ?? ''), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NONE'),
        'the note says whether the contact was found by its e-mail address or is new');

    // Close's phone field is E.164; phone_formatted is display-only. The invitee input is normalized before search.
    $seed('cont_phone', 'lead_phone', 'Phone Company AG', 'Someone Else', 'office@phone.example.test', '+4100000041');
    $writesBefore = $main->count('PUT') + $main->count('POST', '/api/v1/lead/');
    $main->searches = [];
    $main->searchModes = [];
    $phoneBooking = $booking(41, 1, 'private-address@example.test', $lifeSciences);
    $phoneBooking['invitee_phone'] = '0041 000 000 41';
    $enrol($phoneBooking);
    $queue->run();
    $check($state(41)['state'] === 'done' && $state(41)['lead_id'] === 'lead_phone' && $state(41)['contact_id'] === 'cont_phone'
        && $state(41)['match_rule'] === 'phone' && $main->count('PUT') + $main->count('POST', '/api/v1/lead/') === $writesBefore + 1
        && $main->searches === ['contact_email', 'contact_phone'] && $main->searchModes === ['exact_value', 'exact_value']
        && str_contains($noteOf(41), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_PHONE')
        && str_contains($noteOf(41), 'COM_APPOINTMENTS_CLOSE_NOTE_EMAIL: private-address@example.test')
        && str_contains($noteOf(41), 'COM_APPOINTMENTS_CLOSE_NOTE_PHONE: 0041 000 000 41'),
        'formatted invitee input searches the documented canonical Close phone field');
    // Owner decision 01.12.2026: the contact already has an address, so the differing one is not written, only
    // named in the note; the same number in another notation is no difference; the lead's empty 'Lead fields
    // from answers' are filled.
    $check($main->contacts['cont_phone']['emails'] === [['email' => 'office@phone.example.test']]
        && $main->contacts['cont_phone']['phones'] === [['phone' => '+4100000041', 'phone_formatted' => 'display +4100000041']]
        && $main->count('PUT', '/api/v1/contact/cont_phone/') === 0
        && $main->objects['lead_phone'] === ['name' => 'Phone Company AG', 'custom.cf_systems' => ['ERP', 'LIMS']]
        && $main->count('PUT', '/api/v1/lead/lead_phone/') === 1
        && str_contains($noteOf(41), '- Systems: empty → new «ERP, LIMS»')
        && str_contains($noteOf(41), '- E-mail: differs from «office@phone.example.test», not applied «private-address@example.test»')
        && !str_contains($noteOf(41), 'Telephone:'),
        'the contact found by telephone keeps its address, the differing one is only named; an empty lead field is filled');

    // An e-mail match wins over a telephone match of another contact.
    $seed('cont_mail42', 'lead_mail42', 'Mail AG', 'Mail Person', 'mail42@example.test', '');
    $seed('cont_phone42', 'lead_phone42', 'Phone AG', 'Phone Person', 'other42@example.test', '+4100000042');
    $enrol($booking(42, 1, 'mail42@example.test', $lifeSciences));
    $queue->run();
    $check($state(42)['lead_id'] === 'lead_mail42' && $state(42)['match_rule'] === 'email', 'the e-mail address is searched first');

    // Several contacts with the number: never blocked, a new lead with both leads as possible duplicates.
    $seed('cont_dup43a', 'lead_dup43a', 'Dup A', 'Dup One', 'one43@example.test', '+4100000043');
    $seed('cont_dup43b', 'lead_dup43b', 'Dup B', 'Dup Two', 'two43@example.test', '+4100000043');
    $leadsBefore = $main->count('POST', '/api/v1/lead/');
    $main->searches = [];
    $enrol($booking(43, 1, 'nobody43@example.test', $lifeSciences));
    $queue->run();
    $check($state(43)['state'] === 'done' && $main->count('POST', '/api/v1/lead/') === $leadsBefore + 1
        && $state(43)['match_rule'] === 'ambiguous_phone' && $state(43)['match_candidates'] === 'lead_dup43a,lead_dup43b'
        && $main->searches === ['contact_email', 'contact_phone']
        && str_contains($noteOf(43), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_PHONE')
        && str_contains($noteOf(43), 'COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES: lead_dup43a, lead_dup43b'),
        'several telephone matches create a new lead and name the candidates; the name step is not tried');

    // 3. First and last name with the company, ignoring case and spacing after a full-words candidate search.
    $seed('cont_name44', 'lead_name44', 'Muster  Pharma AG', 'Erika Muster', 'erika@muster.example.test', '');
    $seed('cont_name44_extra', 'lead_name44_extra', 'Muster Pharma AG', 'Erika Muster Jr', 'erika.jr@muster.example.test', '');
    $row = $person($booking(44, 1, 'erika.private@example.test', ['11' => ' muster pharma ag'] + $lifeSciences), 'ERIKA', 'muster ');
    $row['invitee_phone'] = '';
    $main->searches = [];
    $main->searchModes = [];
    $enrol($row);
    $queue->run();
    $check($state(44)['lead_id'] === 'lead_name44' && $state(44)['contact_id'] === 'cont_name44' && $state(44)['match_rule'] === 'name_company'
        && $main->searches === ['contact_email', 'contact_name'] && $main->searchModes === ['exact_value', 'full_words']
        && str_contains($noteOf(44), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NAME_COMPANY')
        && $main->contacts['cont_name44']['emails'] === [['email' => 'erika@muster.example.test']],
        'full-words search returns candidates, then local exact name and company comparison selects only the same person');

    // The same name in another company is another person: a new lead, no duplicate.
    $row = $person($booking(45, 1, 'erika.other@example.test', ['11' => 'Other Pharma AG'] + $lifeSciences), 'Erika', 'Muster');
    $enrol($row);
    $queue->run();
    $check($state(45)['match_rule'] === 'none' && $state(45)['match_candidates'] === '' && $state(45)['lead_id'] !== 'lead_name44'
        && str_contains($noteOf(45), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NONE') && !str_contains($noteOf(45), 'DUPLICATES'),
        'the name alone never matches: another company gets a new lead');

    // Without a company answer the name step does not apply at all.
    $main->searches = [];
    $row = $person($booking(46, 2, 'erika.nocompany@example.test', []), 'Erika', 'Muster');
    $enrol($row);
    $queue->run();
    $check($state(46)['match_rule'] === 'none' && !in_array('contact_name', $main->searches, true),
        'without a company the name is not searched');

    // Several contacts with the name in leads of the same company: a new lead with both as duplicates.
    $seed('cont_name47a', 'lead_name47a', 'Twin GmbH', 'Max Twin', 'a47@example.test', '');
    $seed('cont_name47b', 'lead_name47b', 'twin gmbh', 'Max Twin', 'b47@example.test', '');
    $row = $person($booking(47, 1, 'max.private@example.test', ['11' => 'Twin GmbH'] + $lifeSciences), 'Max', 'Twin');
    $enrol($row);
    $queue->run();
    $check($state(47)['state'] === 'done' && $state(47)['match_rule'] === 'ambiguous_name_company'
        && $state(47)['match_candidates'] === 'lead_name47a,lead_name47b' && !in_array($state(47)['lead_id'], ['lead_name47a', 'lead_name47b'], true)
        && str_contains($noteOf(47), 'COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES: lead_name47a, lead_name47b'),
        'several name and company matches create a new lead and name the candidates');
    // The name step is bounded: the company of at most 10 leads is read. Here the only contact of the company is
    // the 11th lead: the step does not ask further, has its own reason, and the leads read are possible duplicates.
    for ($i = 1; $i <= 11; $i++) {
        $seed('cont_same48x' . $i, 'lead_same48x' . $i, $i === 11 ? 'Target AG' : 'Elsewhere ' . $i, 'Sam Same', 'same' . $i . '@example.test', '');
    }
    $leadsBefore = $main->count('POST', '/api/v1/lead/');
    $requestsBefore = count($main->requests);
    $enrol($person($booking(48, 1, 'sam.private@example.test', ['11' => 'Target AG'] + $lifeSciences), 'Sam', 'Same'));
    $queue->run();
    // Distinct leads: the review task reads the names of the same candidates again.
    $leadReads = count(array_unique(array_column(array_filter(array_slice($main->requests, $requestsBefore), static fn (array $r): bool => $r[0] === 'GET'
        && preg_match('~^/api/v1/lead/lead_same48x\d+/\?_fields=id,name$~', $r[1]) === 1), 1)));
    $check($state(48)['match_rule'] === 'ambiguous_name_limit' && $leadReads === 10
        && count(explode(',', $state(48)['match_candidates'])) === 10 && !str_contains($state(48)['match_candidates'], 'lead_same48x11')
        && $main->count('POST', '/api/v1/lead/') === $leadsBefore + 1
        && str_contains($noteOf(48), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_NAME_LIMIT')
        && !str_contains($noteOf(48), 'AMBIGUOUS_NAME_COMPANY'),
        'beyond 10 leads with the name the step stops reading, names its own reason and the leads read');
    // At most one search page: more contacts with the name than one page are ambiguous, no further page is read.
    for ($i = 1; $i <= 105; $i++) {
        $seed('cont_many49x' . $i, 'lead_many49x' . ($i % 40), $i === 105 ? 'Paged AG' : 'Other ' . ($i % 40), 'Pat Paged', 'pat' . $i . '@example.test', '');
    }
    $main->pages = [];
    $requestsBefore = count($main->requests);
    $enrol($person($booking(49, 1, 'pat.private@example.test', ['11' => 'Paged AG'] + $lifeSciences), 'Pat', 'Paged'));
    $queue->run();
    $leadReads = count(array_unique(array_column(array_filter(array_slice($main->requests, $requestsBefore), static fn (array $r): bool => $r[0] === 'GET'
        && str_starts_with($r[1], '/api/v1/lead/lead_many49x')), 1)));
    $check(array_filter($main->pages, static fn (array $page): bool => $page[0] !== null) === [] && $leadReads <= 10
        && $state(49)['match_rule'] === 'ambiguous_name_limit' && $state(49)['match_candidates'] !== ''
        && str_contains($noteOf(49), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_NAME_LIMIT'),
        'the name step reads one search page and at most 10 leads, then stops with its own reason');
    $limitTask = (new Client(new Profile(['key' => 'limit', 'origin' => 'https://api.close.test', 'eventtypes' => [1], 'review_task' => '1']),
        static fn (): array => ['code' => 200, 'data' => ['id' => 'lead_x', 'name' => 'X AG']]))
        ->task(['event_title' => 'Call', 'match_rule' => Client::MATCH_NAME_LIMIT, 'match_candidates' => ''], 'lead_x', 'cont_x',
            str_repeat('ab', 32), static fn (string $key): string => $key);
    $check($limitTask['text'] === "COM_APPOINTMENTS_CLOSE_TASK_TEXT\nCOM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_NAME_LIMIT\nCOM_APPOINTMENTS_CLOSE_NOTE_UID: " . str_repeat('ab', 32),
        'the review task names the bounded name step as its reason');
    $check(!str_contains(json_encode($all()), 'NEVER_'), 'the matching sends no unlisted answer, guest or conference capability');

    // Rate limits are per profile.
    $remote['main']->mode = '429';
    $limited = $enrol($booking(7, 1, 'limit@example.test', $lifeSciences));
    $other = $enrol($booking(8, 3, 'other@example.test', ['31' => 'Other Club', '32' => 'Usage']));
    $queue->run();
    $check($state(7)['state'] === 'retry' && $state(8)['state'] === 'done', 'a 429 pauses only its own profile');
    $remote['main']->mode = 'ok';
    $before = count($remote['main']->requests);
    $late = $enrol($booking(9, 2, 'late@example.test', ['11' => 'Late AG']));
    $enrol($booking(19, 3, 'healthy@example.test', ['31' => 'Healthy Club']));
    $result = $queue->run(1);
    $check(count($remote['main']->requests) === $before && $result['deferred'] >= 1, 'the paused profile waits for Retry-After, also for new bookings');
    $check($state(19)['state'] === 'done' && $state(9)['state'] === 'pending',
        'paused bookings do not fill the batch, other profiles still progress');
    $GLOBALS['close_mock_time'] = time() + 61;
    $queue->run();
    $check($state(7)['state'] === 'done' && $state(9)['state'] === 'done', 'delivery resumes after Retry-After');

    // Uncertain creation and read-only reconciliation.
    $remote['main']->mode = 'timeout';
    $uncertain = $enrol($booking(10, 1, 'new@example.test', $lifeSciences));
    $queue->run();
    $check($state(10)['state'] === 'uncertain' && $state(10)['operation'] === 'create_activity', 'timeout after a create is durable uncertainty');
    $before = count($all());
    $queue->run(20, true);
    $check(count($all()) === $before, 'safe retry never replays an uncertain create');
    $remote['main']->mode = 'ok';
    $created = array_key_last($remote['main']->objects);
    try { $queue->reconcile(10, 'acti_main2'); $check(false, 'foreign note rejected'); }
    catch (\RuntimeException $e) { $check($state(10)['state'] === 'uncertain', 'reconciliation rejects a note of another booking'); }
    $queue->reconcile(10, $created);
    $queue->run();
    $check($state(10)['activity_id'] === $created && $state(10)['state'] === 'done'
        && $remote['main']->count('PUT', '/api/v1/activity/note/' . $created . '/') === 1, 'verified reconciliation resumes with an update');
    $remote['main']->mode = '503';
    $enrol($booking(11, 1, 'new@example.test', $lifeSciences));
    $queue->run();
    $check($state(11)['state'] === 'uncertain', 'server error during a create is not assumed safe to repeat');
    $remote['main']->mode = 'ok';
    $enrol($booking(12, 1, 'new@example.test', $lifeSciences));
    $db->failWrite = true;
    $queue->run();
    $check($state(12)['state'] === 'uncertain', 'persistence failure after remote create keeps the precommitted intent');
    $raced = $enrol($booking(13, 1, 'new@example.test', $lifeSciences));
    $beforePosts = $remote['main']->count('POST', '/api/v1/activity/note/');
    $db->afterCommit = static function () use ($db, $state, $mutate, $raced): void {
        if (($state(13)['reason'] ?? '') === 'in_flight') {
            $db->afterCommit = null;
            $mutate($raced, ['sequence' => 1, 'anonymised_utc' => '2027-02-01 00:00:00'], true);
        }
    };
    $queue->run();
    $db->afterCommit = null;
    $check($remote['main']->count('POST', '/api/v1/activity/note/') === $beforePosts && $state(13) === false, 'erasure between intent and send stops the request');

    // A sequence change while the remote matching phase is checkpointed must not authenticate the old
    // booking snapshot after the rows are released.
    $racedMatch = $enrol($booking(51, 1, 'raced-match@example.test', $lifeSciences));
    $remote['main']->contacts['cont_raced_match'] = [
        'id' => 'cont_raced_match',
        'lead_id' => 'lead_raced_match',
        'emails' => [['email' => 'raced-match@example.test']],
        'name' => 'Raced Match',
    ];
    $db->afterCommit = static function () use ($db, $state, $mutate, $racedMatch): void {
        if (($state(51)['operation'] ?? '') === 'matching') {
            $db->afterCommit = null;
            $mutate($racedMatch, ['sequence' => 1]);
        }
    };
    $queue->run();
    $db->afterCommit = null;
    $check(($state(51)['match_rule'] ?? '') === ''
        && (int) $state(51)['target_sequence'] === 1
        && $state(51)['operation'] === ''
        && $state(51)['state'] === 'pending',
        'matching rejects a stale booking snapshot after a sequence change and requeues the new version');

    // Configuration faults never break a booking and never reach the network.
    $params->values['close_profiles']['close_profiles1']['eventtypes'] = ['1', '3'];
    $broken = $enrol($booking(14, 1, 'new@example.test', $lifeSciences));
    $check($state(14)['profile'] === '' && $state(14)['state'] === 'pending', 'invalid configuration still records the booking for later routing');
    $before = count($all());
    try { $queue->run(); $check(false, 'invalid configuration rejected'); }
    catch (\InvalidArgumentException $e) { $check(count($all()) === $before, 'overlapping event types stop delivery before any call'); }
    $params->values['close_profiles']['close_profiles1']['eventtypes'] = ['3'];
    $queue->run();
    $check($state(14)['profile'] === 'main' && $state(14)['state'] === 'done', 'a repaired configuration resolves the profile later');
    $params->values['close_profiles']['close_profiles0']['origin'] = 'https://other.example.test';
    $mutate($broken, ['sequence' => 1, 'state' => 2]);
    $before = count($all());
    $queue->run();
    $check($state(14)['state'] === 'blocked' && $state(14)['reason'] === 'profile_changed' && count($all()) === $before,
        'a changed destination never updates records of another organisation');
    $params->values['close_profiles']['close_profiles0']['origin'] = 'https://main.example.test';
    $params->values['close_profiles']['close_profiles1']['credential_env'] = 'SYNTHETIC_MISSING_KEY';
    $enrol($booking(15, 3, 'nokey@example.test', ['31' => 'No Key']));
    $queue->run();
    $check($state(15)['state'] === 'blocked' && $state(15)['reason'] === 'credential', 'a missing key blocks only its profile');
    $params->values['close_profiles']['close_profiles1']['credential_env'] = 'SYNTHETIC_QR_KEY';
    $remote['main']->leadFields = ['cf_origin' => false, 'cf_funnel' => false];
    $before = $remote['main']->count('POST', '/api/v1/lead/');
    $enrol($booking(16, 2, 'unknown-field@example.test', $lifeSciences));
    $queue->run();
    $check($state(16)['reason'] === 'http_404' && $remote['main']->count('POST', '/api/v1/lead/') === $before
        && !str_contains(json_encode($all()), 'unknown-field@example.test'),
        'an unknown lead field blocks before any personal data, including the e-mail search, is sent');
    $remote['main']->leadFields = ['cf_origin' => false, 'cf_funnel' => false, 'cf_systems' => true];

    // The authenticated organisation is bound per record and checked before personal data.
    $remote['main']->orgId = 'orga_replaced';
    $late = $mutate($late, ['sequence' => 1, 'state' => 2]);
    $before = count($remote['main']->requests);
    $queue->run();
    $after = array_slice($remote['main']->requests, $before);
    $check($state(9)['state'] === 'blocked' && $state(9)['reason'] === 'organization_changed'
        && array_column($after, 1) === ['/api/v1/me/'], 'a key of another organisation is detected before any booking data is sent');
    $remote['main']->orgId = null;
    $queue->run(20, true);
    $check($state(9)['state'] === 'done' && str_contains($remote['main']->objects[$state(9)['activity_id']]['title'], 'CANCELLED'),
        'the original organisation resumes the bound record');
    $params->values['close_profiles']['close_profiles1']['organization_id'] = 'orga_expected';
    $before = count($remote['qr']->requests);
    $enrol($booking(18, 3, 'expected@example.test', ['31' => 'Expected Club']));
    $queue->run();
    $check($state(18)['reason'] === 'organization_mismatch'
        && array_column(array_slice($remote['qr']->requests, $before), 1) === ['/api/v1/me/'],
        'an expected organisation that differs blocks before any personal data');
    unset($params->values['close_profiles']['close_profiles1']['organization_id']);
    $params->values['close_profiles']['close_profiles0']['organization_id'] = 'orga_main';
    $mutate($late, ['sequence' => 2, 'state' => 1]);
    $queue->run();
    $check($state(9)['state'] === 'done', 'adding a matching expected organisation later keeps existing records deliverable');
    unset($params->values['close_profiles']['close_profiles0']['organization_id']);
    $remote['main']->mode = 'search503';
    $enrol($booking(20, 1, 'failed-search@example.test', $lifeSciences));
    $queue->run();
    $check($state(20)['state'] === 'retry' && $state(20)['organization_id'] === 'orga_main' && $state(20)['binding'] !== '',
        'the destination is committed before the first request with personal data');
    $remote['main']->mode = 'ok';
    $remote['main']->orgId = 'orga_replaced';
    $GLOBALS['close_mock_time'] += 301;
    $before = count($remote['main']->requests);
    $queue->run();
    $check($state(20)['reason'] === 'organization_changed'
        && array_column(array_slice($remote['main']->requests, $before), 1) === ['/api/v1/me/'],
        'after a failed search a replaced key cannot receive the booking');
    $remote['main']->orgId = null;
    $check((new Profile(array_replace($profileMain, ['lead_name' => '20,10,20'])))->leadName === [20, 10],
        'field selectors keep their configured precedence');

    // Optional custom activity, only where the plan offers it.
    $params->values['close_profiles']['close_profiles2'] = ['key' => 'activity', 'eventtypes' => ['5'],
        'origin' => 'https://activity.example.test', 'credential_env' => 'SYNTHETIC_ACTIVITY_KEY', 'delivery' => 'activity',
        'activity_type' => 'actitype_synthetic', 'campaign' => 'Activity campaign',
        'activity_fields' => '{"uid":"cf_uid","sequence":"cf_seq","start":"cf_start","end":"cf_end","state":"cf_state","source":"cf_source","event_type":"cf_event","campaign":"cf_campaign","contact_created":"cf_new","matched_by":"cf_match"}',
        'activity_answers' => '{"13":"cf_topic"}'];
    $remote['activity'] = new FakeClose('activity');
    $activity = $enrol($booking(17, 5, 'activity@example.test', ['13' => 'Topic answer']));
    $queue->run();
    $custom = $remote['activity']->objects['acti_activity2'];
    $check($custom['kind'] === '/api/v1/activity/custom/' && $custom['custom.cf_event'] === 'Synthetic activity call'
        && $custom['custom.cf_campaign'] === 'Activity campaign' && $custom['custom.cf_new'] === 'yes'
        && $custom['custom.cf_topic'] === 'Topic answer' && $custom['custom.cf_state'] === 'confirmed' && $custom['custom.cf_match'] === 'none',
        'custom activity mode writes booking, campaign and answer fields');
    $mutate($activity, ['sequence' => 1, 'state' => 2]);
    $queue->run();
    $check($remote['activity']->objects['acti_activity2']['custom.cf_state'] === 'cancelled'
        && $remote['activity']->count('POST', '/api/v1/activity/custom/') === 1, 'custom activity is updated, never duplicated');

    // Keys entered per event type in the backend. Life Sciences (1) and IT (2) share the main organisation,
    // the product page (3) uses another one. All keys are synthetic dummies.
    $keyLs = 'api_SyntheticLifeSciencesKey0001.DummyOnlyAbCd';
    $keyIt = 'api_SyntheticItKey000000000002.DummyOnlyEfGh';
    $keyQr = 'api_SyntheticProductKey00003.DummyOnlyIjKl';
    $store = new CredentialStore($db);
    $store->put(1, $keyLs, 42);
    $store->put(2, $keyIt, 42);
    $store->put(3, $keyQr, 42);
    $stored = json_encode($db->pdo->query('SELECT * FROM test_appointments_close_credentials ORDER BY eventtype_id')->fetchAll(\PDO::FETCH_ASSOC));
    $check(count(json_decode($stored, true)) === 3 && !str_contains($stored, 'DummyOnly') && !str_contains($stored, 'Synthetic')
        && substr_count($stored, '"v1:') === 3, 'stored keys are sealed per event type and the database never holds a plain key');
    $check($store->status(1) === ['stored' => true, 'readable' => true, 'hint' => 'AbCd']
        && $store->status(4) === ['stored' => false, 'readable' => false, 'hint' => ''],
        'the status of a stored key reveals at most its last four characters');
    $sentWith = static function (string $email) use (&$keyed): array {
        return array_values(array_unique(array_column(array_filter($keyed,
            static fn (array $request): bool => str_contains($request[4], $email)), 1), SORT_REGULAR));
    };
    $keyed = [];
    $enrol($booking(21, 1, 'stored-ls@example.test', $lifeSciences));
    $enrol($booking(22, 2, 'stored-it@example.test', $lifeSciences));
    $enrol($booking(23, 3, 'stored-qr@example.test', ['31' => 'Stored Club']));
    $queue->run();
    $check($state(21)['state'] === 'done' && $state(22)['state'] === 'done' && $state(23)['state'] === 'done'
        && $sentWith('stored-ls@example.test') === [$keyLs] && $sentWith('stored-it@example.test') === [$keyIt]
        && $sentWith('stored-qr@example.test') === [$keyQr], 'every booking is sent with the key of its own event type');
    $check(!in_array(null, array_column($keyed, 1), true), 'a stored key takes precedence over the variable of the profile');
    foreach (['', 'api_with:colon', 'api with space'] as $unusable) {
        try {
            $store->put(3, $unusable, 42);
            $check(false, 'an unusable value is refused');
        } catch (\InvalidArgumentException $e) {
            $check($store->key(3) === $keyQr && !str_contains($e->getMessage(), $unusable === '' ? "\0" : $unusable),
                'an empty or unusable value never replaces a stored key: ' . strlen($unusable) . ' characters');
        }
    }
    try {
        $store->put(99, $keyQr, 42);
        $check(false, 'a key for a deleted event type is refused');
    } catch (\RuntimeException $e) {
        $check($store->status(99)['stored'] === false && !str_contains($e->getMessage(), 'DummyOnly'),
            'a key for an event type that no longer exists is refused and nothing is stored');
    }
    $store->delete(3);
    $keyed = [];
    $enrol($booking(24, 3, 'fallback-qr@example.test', ['31' => 'Fallback Club']));
    $queue->run();
    $check($store->status(3)['stored'] === false && $state(24)['state'] === 'done' && $sentWith('fallback-qr@example.test') === [null],
        'after deleting the key the variable of the profile applies again, so existing configurations keep working');

    // A changed site secret: the stored key is unreadable, nothing crashes, the variable still applies.
    $changed = new CredentialStore($db, new \Advans\Component\Appointments\Administrator\Helper\KeyProvider('another-synthetic-root-after-a-change'));
    $check($changed->key(1) === null && $changed->status(1) === ['stored' => true, 'readable' => false, 'hint' => ''],
        'a changed site secret makes a stored key unreadable without an error');
    $keyed = [];
    $enrol($booking(25, 1, 'secret-changed@example.test', $lifeSciences));
    (new Queue($db, $params, $factory, static fn (array $row): array => $row, $translate, 'Europe/Zurich', $changed))->run();
    $check($state(25)['state'] === 'done' && $sentWith('secret-changed@example.test') === [null],
        'with an unreadable key the transfer falls back to the profile variable');

    // A profile without a variable relies on the stored key alone.
    $check((new Profile(array_replace($profileQr, ['credential_env' => ''])))->credential === '', 'a profile may rely on stored keys alone');
    $params->values['close_profiles']['close_profiles1']['credential_env'] = '';
    $enrol($booking(26, 3, 'no-key@example.test', ['31' => 'No Key Club']));
    $queue->run();
    $check($state(26)['state'] === 'blocked' && $state(26)['reason'] === 'credential',
        'without a stored key and without a variable the profile blocks visibly');
    $store->put(3, $keyQr, 42);
    $queue->run(20, true);
    $check($state(26)['state'] === 'done' && $sentWith('no-key@example.test') === [$keyQr], 'a key entered later releases the blocked booking');

    // The key never leaves through an error: an HTTP error body or a transport message that contains it.
    $remote['qr']->mode = 'leak401';
    $enrol($booking(27, 3, 'leak-http@example.test', ['31' => 'Leak Club']));
    $queue->run();
    $remote['qr']->mode = 'leak';
    $enrol($booking(28, 3, 'leak-transport@example.test', ['31' => 'Leak Club']));
    $queue->run();
    $remote['qr']->mode = 'ok';
    $delivery = json_encode($db->pdo->query('SELECT * FROM test_appointments_close_delivery')->fetchAll(\PDO::FETCH_ASSOC));
    $check($state(27)['reason'] === 'http_401' && $state(28)['reason'] === 'transport' && !str_contains($delivery, 'DummyOnly'),
        'an HTTP error or a transport failure containing the key is recorded as a code only');
    try {
        (new Client(new Profile($profileQr), static fn () => throw new \RuntimeException('Failure for ' . $keyQr)))->request('GET', '/api/v1/me/');
        $check(false, 'a failing transport raises a delivery error');
    } catch (DeliveryException $e) {
        $check(!str_contains($e->getMessage(), 'DummyOnly') && $e->getPrevious() === null && !str_contains((string) $e, 'DummyOnly'),
            'a delivery error carries neither the key nor the original exception');
    }
    $params->values['close_profiles']['close_profiles1']['credential_env'] = 'SYNTHETIC_QR_KEY';

    // Campaign parameters of the booking's origin: note lines and lead fields per booking. Lead fields are
    // configured by cf_ ID or by their exact name; a new lead receives them, an existing lead only where empty.
    $origin = static fn (array $first, array $last): string => json_encode(['version' => 1, 'first_seen_utc' => '2027-01-01 08:00:00',
        'landing_url' => '/landing?utm_source=x', 'landing_ip' => '203.0.113.77',
        'first_touch' => ['time_utc' => '2027-01-01 08:00:00', 'landing_url' => '/a', 'referrer' => '', 'referrer_host' => '', 'parameters' => $first],
        'last_touch' => ['time_utc' => '2027-01-02 08:00:00', 'landing_url' => '/b', 'referrer' => 'https://search.example.test/q',
            'referrer_host' => 'search.example.test', 'parameters' => $last],
        'page_views' => 4, 'booking_page_url' => '/book', 'booking_ip' => '203.0.113.78', 'accept_language' => 'de-CH',
        'user_agent' => 'SyntheticAgentNeverSent/1.0', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Windows']);
    $firstTouch = ['utm_source' => 'linkedin', 'utm_medium' => 'social', 'utm_campaign' => 'first-campaign'];
    $lastTouch = ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'last-campaign',
        'utm_content' => 'ad@example.test', 'utm_term' => 'scheduling software', 'gclid' => 'SyntheticClickIdNeverSent'];
    $params->values['close_profiles']['close_profiles3'] = ['key' => 'utm', 'eventtypes' => ['6'], 'origin' => 'https://utm.example.test',
        'credential_env' => 'SYNTHETIC_UTM_KEY', 'delivery' => 'note', 'lead_values' => '{"cf_origin":"Website"}',
        'utm_transfer' => '1', 'utm_source_field' => 'cf_utmsource', 'utm_medium_field' => '  s - marketing utm  MEDIUM ',
        'utm_campaign_field' => 'cf_utmcampaign'];
    $remote['utm'] = new FakeClose('utm');
    $utmClose = $remote['utm'];
    $utmClose->leadFields = ['cf_origin' => false, 'cf_utmsource' => false, 'cf_utmmedium' => false, 'cf_utmcampaign' => false, 'cf_utmother' => false];
    $utmClose->fieldNames = ['cf_utmsource' => 'S - Marketing UTM Source', 'cf_utmmedium' => 'S - Marketing UTM Medium',
        'cf_utmcampaign' => 'S - Marketing UTM Kampagne', 'cf_utmother' => 'S - Marketing UTM Term'];
    $utmBooking = static fn (int $id, string $email, ?string $attribution): array => ['attribution' => $attribution]
        + $booking($id, 6, $email, []);
    $utmNote = static fn (int $id): string => (string) ($utmClose->objects[$state($id)['activity_id'] ?? '']['note'] ?? '');

    $enrol($utmBooking(60, 'utm-new@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $newLead = $utmClose->objects[$state(60)['lead_id']] ?? [];
    $check($state(60)['state'] === 'done' && ($newLead['custom.cf_utmsource'] ?? '') === 'google'
        && ($newLead['custom.cf_utmmedium'] ?? '') === 'cpc' && ($newLead['custom.cf_utmcampaign'] ?? '') === 'last-campaign'
        && ($newLead['custom.cf_origin'] ?? '') === 'Website' && !isset($newLead['custom.cf_utmother']),
        'a new lead receives the campaign parameters of the last campaign visit, a field configured by name included');
    $check($utmClose->count('GET', '/api/v1/custom_field/lead/?_limit=100&_skip=0') === 1
        && $utmClose->count('GET', '/api/v1/custom_field/lead/cf_utmmedium/') === 1
        && array_search('/api/v1/custom_field/lead/cf_utmmedium/', array_column($utmClose->requests, 1), true)
            < array_search('/api/v1/data/search/', array_column($utmClose->requests, 1), true),
        'a field name is resolved and its field checked before any personal data is sent');
    $check(str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_SOURCE: google')
        && str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_CAMPAIGN: last-campaign')
        && str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_TERM: scheduling software')
        && str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_CONTENT: (redacted)'),
        'the note lists all five parameters of the booking, an e-mail address in a parameter redacted');
    $utmSent = json_encode($utmClose->requests);
    $check(!str_contains($utmSent, 'SyntheticClickIdNeverSent') && !str_contains($utmSent, '203.0.113.7')
        && !str_contains($utmSent, 'SyntheticAgentNeverSent') && !str_contains($utmSent, 'ad@example.test')
        && !str_contains($utmSent, 'search.example.test\/q') && !str_contains($utmSent, 'linkedin') && !str_contains($utmNote(60), ': /a')
        && !str_contains($utmSent, 'utm_source=x'),
        'no click ID, address, User-Agent, referrer URL, query or value of the other visit leaves the website');
    $check(str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_ORIGIN: COM_APPOINTMENTS_CLOSE_ORIGIN_GOOGLE')
        && str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_REFERRER: search.example.test')
        && str_contains($utmNote(60), 'COM_APPOINTMENTS_CLOSE_NOTE_LANDING: /b'),
        'the note names the origin channel, the referring domain only and the landing path of the same visit');

    // An existing lead: empty campaign fields are filled, a value already there is never overwritten.
    $utmClose->objects['lead_utm61'] = ['name' => 'Known AG', 'custom.cf_utmsource' => 'newsletter', 'custom.cf_utmcampaign' => ''];
    $utmClose->contacts['cont_utm61'] = ['id' => 'cont_utm61', 'lead_id' => 'lead_utm61', 'name' => 'Known Person',
        'emails' => [['email' => 'utm-known@example.test']]];
    $enrol($utmBooking(61, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $puts = array_values(array_filter($utmClose->requests, static fn (array $r): bool => $r[0] === 'PUT' && $r[1] === '/api/v1/lead/lead_utm61/'));
    $check($state(61)['state'] === 'done' && $state(61)['lead_id'] === 'lead_utm61' && count($puts) === 1
        && $puts[0][2] === ['custom.cf_utmmedium' => 'cpc', 'custom.cf_utmcampaign' => 'last-campaign']
        && $utmClose->objects['lead_utm61']['custom.cf_utmsource'] === 'newsletter'
        && $utmClose->objects['lead_utm61']['name'] === 'Known AG' && !isset($utmClose->objects['lead_utm61']['custom.cf_origin']),
        'an existing lead gets only its empty campaign fields; its source, name and other fields stay');
    $check(str_contains($utmNote(61), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_SOURCE: google')
        && str_contains($utmNote(61), 'COM_APPOINTMENTS_CLOSE_NOTE_NEW_CONTACT: COM_APPOINTMENTS_CLOSE_NOTE_NO'),
        'the note of an existing lead still names the campaign of this booking');

    // Nothing left to fill, or no origin: no write to the existing lead.
    $putsBefore = $utmClose->count('PUT', '/api/v1/lead/lead_utm61/');
    $enrol($utmBooking(62, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $enrol($utmBooking(63, 'utm-known@example.test', null));
    $queue->run();
    $check($state(62)['state'] === 'done' && $state(63)['state'] === 'done'
        && $utmClose->count('PUT', '/api/v1/lead/lead_utm61/') === $putsBefore
        && str_contains($utmNote(63), 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_SOURCE: –') && str_contains($utmNote(63), 'COM_APPOINTMENTS_CLOSE_NOTE_LANDING: –')
        && str_contains($utmNote(63), 'COM_APPOINTMENTS_CLOSE_NOTE_ORIGIN: COM_APPOINTMENTS_CLOSE_ORIGIN_UNKNOWN'),
        'a lead with all campaign fields set, or a booking without origin, changes nothing; the note shows every origin line, unknown ones as –');

    // The first campaign visit on request; a last visit without parameters falls back to the first.
    $params->values['close_profiles']['close_profiles3']['utm_touch'] = 'first';
    $enrol($utmBooking(64, 'utm-first@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check(($utmClose->objects[$state(64)['lead_id']]['custom.cf_utmsource'] ?? '') === 'linkedin'
        && ($utmClose->objects[$state(64)['lead_id']]['custom.cf_utmcampaign'] ?? '') === 'first-campaign'
        && !str_contains($utmNote(64), 'scheduling software'), 'the first campaign visit is used when configured, never mixed with the last');
    $params->values['close_profiles']['close_profiles3']['utm_touch'] = 'last';
    $check(Attribution::utm(Attribution::decode($origin($firstTouch, ['gclid' => 'x'])))['utm_source'] === 'linkedin'
        && Attribution::utm(Attribution::decode($origin([], [])))['utm_source'] === ''
        && Attribution::utm(Attribution::decode($origin($firstTouch, ['utm_term' => '099 123 45 67'])))['utm_term'] === '(redacted)'
        && Attribution::utm(null) === array_fill_keys(Profile::UTM, ''),
        'a visit without the five parameters falls back to the other one, a telephone number is redacted');

    // A name that matches no field or several fields blocks before personal data is sent.
    $utmClose->fieldNames['cf_utmother'] = 'S - Marketing UTM Medium';
    $before = count($utmClose->requests);
    $enrol($utmBooking(65, 'utm-ambiguous@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(65)['state'] === 'blocked' && $state(65)['reason'] === 'lead_field'
        && !str_contains(json_encode(array_slice($utmClose->requests, $before)), 'utm-ambiguous@example.test'),
        'an ambiguous field name blocks before any personal data is sent');
    $utmClose->fieldNames['cf_utmother'] = 'S - Marketing UTM Term';

    // A catalog larger than the pages read cannot prove that a name is unique: blocked.
    $fieldsBefore = $utmClose->leadFields;
    for ($i = 0; $i < 1000; $i++) {
        $utmClose->leadFields['cf_bulk' . $i] = false;
    }
    $enrol($utmBooking(73, 'utm-catalog@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(73)['state'] === 'blocked' && $state(73)['reason'] === 'lead_field'
        && !str_contains(json_encode($utmClose->requests), 'utm-catalog@example.test'),
        'an incomplete field catalog blocks a name mapping before any personal data is sent');
    $utmClose->leadFields = $fieldsBefore;
    $queue->run(20, true);
    $check($state(73)['state'] === 'done', 'a complete catalog releases it');

    // A mapping that turns ambiguous after the contact was bound blocks the note as well. A rate limit
    // stops the first run right after the contact is bound; the mapping changes before the next run.
    $db->afterCommit = static function () use ($db, $state, $utmClose): void {
        $row = $state(74);
        if ($row !== false && $row['contact_id'] !== '' && $row['activity_id'] === '') {
            $db->afterCommit = null;
            $utmClose->mode = '429';
        }
    };
    $notesBefore = $utmClose->count('POST', '/api/v1/activity/note/');
    $enrol($utmBooking(74, 'utm-later@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $db->afterCommit = null;
    $utmClose->mode = 'ok';
    $notesBefore = $utmClose->count('POST', '/api/v1/activity/note/');
    $utmClose->fieldNames['cf_utmother'] = 'S - Marketing UTM Medium';
    $GLOBALS['close_mock_time'] = ($GLOBALS['close_mock_time'] ?? time()) + 3600;
    $queue->run();
    $check($state(74)['state'] === 'blocked' && $state(74)['reason'] === 'lead_field' && $state(74)['contact_id'] !== ''
        && $utmClose->count('POST', '/api/v1/activity/note/') === $notesBefore,
        'a mapping changed between matching and delivery blocks the note before more booking data is sent');
    $utmClose->fieldNames['cf_utmother'] = 'S - Marketing UTM Term';
    $queue->run(20, true);
    $check($state(74)['state'] === 'done', 'the repaired mapping releases the note');

    // Switched off: no note lines and no lead fields, whatever is mapped.
    $params->values['close_profiles']['close_profiles3']['utm_transfer'] = '0';
    $enrol($utmBooking(66, 'utm-off@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run(20, true);
    $offLead = $utmClose->objects[$state(66)['lead_id']] ?? [];
    $check($state(66)['state'] === 'done' && !isset($offLead['custom.cf_utmsource']) && !str_contains($utmNote(66), 'UTM_'),
        'without the profile option nothing of the origin is sent');
    $check((new Profile(array_replace($params->values['close_profiles']['close_profiles3'], ['utm_transfer' => '0'])))->utmFields === [],
        'a profile without the option keeps no campaign field mapping');
    $params->values['close_profiles']['close_profiles3']['utm_transfer'] = '1';
    foreach ([
        'one field for two parameters' => ['utm_term_field' => 'CF_UTMSOURCE', 'utm_content_field' => 'cf_UTMsource'],
        'a name used twice' => ['utm_term_field' => 's - marketing utm medium'],
        'an invalid cf_ ID' => ['utm_term_field' => 'cf_bad-id'],
        'a campaign field that also has a fixed value' => ['utm_term_field' => 'cf_origin'],
        'an unknown campaign visit' => ['utm_touch' => 'middle'],
        'a control character in a field name' => ['utm_term_field' => "UTM\nTerm"],
    ] as $label => $change) {
        try { new Profile(array_replace($params->values['close_profiles']['close_profiles3'], $change)); $check(false, 'rejects ' . $label); }
        catch (\InvalidArgumentException $e) { $check(true, 'profile rejects ' . $label); }
    }

    // Optional funnel: a fixed value per profile added to a multi-choice lead field. Existing choices of a
    // lead are kept and the value is appended when missing; nothing is replaced or removed.
    $funnelValue = 'Campaign | Landing page';
    $utmClose->leadFields['cf_funnelx'] = true;
    $utmClose->fieldNames['cf_funnelx'] = 'S - Funnel';
    $utmClose->choices['cf_funnelx'] = ['Phone sales', $funnelValue];
    $params->values['close_profiles']['close_profiles3'] += ['funnel_field' => 's - funnel', 'funnel_value' => $funnelValue];
    $leadPuts = static fn (string $lead): array => array_values(array_filter($utmClose->requests,
        static fn (array $r): bool => $r[0] === 'PUT' && $r[1] === '/api/v1/lead/' . $lead . '/'));
    $enrol($utmBooking(67, 'utm-funnel-new@example.test', null));
    $queue->run();
    $check($state(67)['state'] === 'done' && ($utmClose->objects[$state(67)['lead_id']]['custom.cf_funnelx'] ?? null) === [$funnelValue]
        && !isset($utmClose->objects[$state(67)['lead_id']]['contacts'][0]['custom.cf_funnelx']),
        'a new lead receives the funnel value');
    $utmClose->objects['lead_utm61']['custom.cf_funnelx'] = ['Phone sales'];
    $utmClose->choices['cf_funnelx'][] = 'Webinar';
    // Another writer adds a choice between the read and the write: the add operation keeps it.
    $utmClose->onPut = static function (string $lead) use ($utmClose): void {
        if ($lead === 'lead_utm61') {
            $utmClose->objects[$lead]['custom.cf_funnelx'][] = 'Webinar';
            $utmClose->onPut = null;
        }
    };
    $enrol($utmBooking(68, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(68)['state'] === 'done' && array_slice($leadPuts('lead_utm61'), -1)[0][2] === ['custom.cf_funnelx.add' => $funnelValue]
        && $utmClose->objects['lead_utm61']['custom.cf_funnelx'] === ['Phone sales', 'Webinar', $funnelValue]
        && $utmClose->objects['lead_utm61']['custom.cf_utmsource'] === 'newsletter',
        'the funnel value is added with the add operation, never by sending the list, so concurrent choices stay');
    $utmClose->objects['lead_utm61']['custom.cf_funnelx'] = ['Phone sales', $funnelValue];
    $putsBefore = $utmClose->count('PUT');
    $enrol($utmBooking(69, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(69)['state'] === 'done' && $utmClose->count('PUT') === $putsBefore
        && $utmClose->objects['lead_utm61']['custom.cf_funnelx'] === ['Phone sales', $funnelValue],
        'a lead that already carries the funnel value is not written');
    // Close refuses a value that is not a choice of the field: logged, and the booking is still transferred.
    $utmClose->choices['cf_funnelx'] = ['Phone sales'];
    $utmClose->objects['lead_utm61']['custom.cf_funnelx'] = ['Phone sales'];
    \Joomla\CMS\Log\Log::$entries = [];
    $enrol($utmBooking(70, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(70)['state'] === 'done' && $state(70)['activity_id'] !== '' && $utmClose->objects['lead_utm61']['custom.cf_funnelx'] === ['Phone sales']
        && count(\Joomla\CMS\Log\Log::$entries) === 1 && str_contains(\Joomla\CMS\Log\Log::$entries[0], 'booking 70 (http_400)')
        && !str_contains(\Joomla\CMS\Log\Log::$entries[0], '@'),
        'a refused funnel value is logged without personal data and the booking is transferred without it');
    $utmClose->choices['cf_funnelx'] = ['Phone sales', $funnelValue];
    // Only Close refusing the value is tolerated: a funnel field that no longer resolves blocks the booking.
    $utmClose->fieldNames['cf_funnelx'] = 'S - Funnel renamed';
    \Joomla\CMS\Log\Log::$entries = [];
    $notesBefore = $utmClose->count('POST', '/api/v1/activity/note/');
    $enrol($utmBooking(72, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(72)['state'] === 'blocked' && $state(72)['reason'] === 'lead_field' && \Joomla\CMS\Log\Log::$entries === []
        && $utmClose->count('POST', '/api/v1/activity/note/') === $notesBefore,
        'an unresolvable funnel field blocks the booking instead of being logged as a refusal');
    $utmClose->fieldNames['cf_funnelx'] = 'S - Funnel';
    $queue->run(20, true);
    $check($state(72)['state'] === 'done', 'the repaired field releases the blocked booking');
    // A single-value funnel field is set only while it is empty.
    $utmClose->leadFields['cf_funnelx'] = false;
    unset($utmClose->choices['cf_funnelx']);
    $utmClose->objects['lead_utm61']['custom.cf_funnelx'] = 'Existing funnel';
    $putsBefore = $utmClose->count('PUT');
    $enrol($utmBooking(71, 'utm-known@example.test', $origin($firstTouch, $lastTouch)));
    $queue->run();
    $check($state(71)['state'] === 'done' && $utmClose->count('PUT') === $putsBefore
        && $utmClose->objects['lead_utm61']['custom.cf_funnelx'] === 'Existing funnel', 'a single-value funnel field is never overwritten');
    $check(!preg_match('/"custom"\s*:/', json_encode($utmClose->requests)), 'no request sends a whole custom object');
    // Field definitions and choice lists belong to Close: narrowing a choices list deletes the removed
    // value on every lead. The extension reads them and writes lead values only.
    $writes = array_filter($all(), static fn (array $r): bool => $r[0] !== 'GET');
    $check(array_filter($writes, static fn (array $r): bool => !preg_match('~^/api/v1/(lead|contact|activity/note|activity/custom|data/search)/~', $r[1])) === []
        && array_filter($writes, static fn (array $r): bool => str_contains($r[1], 'custom_field')) === [],
        'no request ever writes a custom field definition or a choices list');
    $closeSources = implode("\n", array_map('file_get_contents', glob(dirname(__DIR__) . '/administrator/components/com_appointments/src/Service/Close/*.php')));
    $check(preg_match_all("~request\\('(?:POST|PUT)',\\s*'([^']*)~", $closeSources, $paths) > 0
        && array_filter($paths[1], static fn (string $path): bool => !preg_match('~^/api/v1/(lead|contact|data/search)/$~', $path)) === []
        && !preg_match('~custom_field[^\n]*(POST|PUT)|(POST|PUT)[^\n]*custom_field~', $closeSources),
        'no code path writes to a field definition: POST and PUT go to leads, contacts, tasks, notes, activities and searches only');
    foreach ([
        'a funnel field without a value' => ['funnel_value' => ''],
        'a funnel value without a field' => ['funnel_field' => ''],
        'a funnel field that is a campaign field' => ['funnel_field' => 'CF_utmsource '],
        'a funnel field that has a fixed value' => ['funnel_field' => 'cf_origin'],
    ] as $label => $change) {
        try { new Profile(array_replace($params->values['close_profiles']['close_profiles3'], $change)); $check(false, 'rejects ' . $label); }
        catch (\InvalidArgumentException $e) { $check(true, 'profile rejects ' . $label); }
    }
    unset($params->values['close_profiles']['close_profiles3']);

    // Full transfer profile: every form answer in its own lead field (choices through a value mapping), origin
    // channel, referring domain and landing page as lead fields, all answers in the note, company domain
    // matching and a review task for every booking.
    $remote['full'] = new FakeClose('full');
    $fullClose = $remote['full'];
    $fullClose->leadFields = ['cf_size' => false, 'cf_topics' => true, 'cf_message' => false, 'cf_herkunft' => false,
        'cf_referrer' => false, 'cf_landing' => false];
    $fullClose->contactFields = ['cf_functiontext' => false];
    $fullClose->fieldNames = ['cf_herkunft' => 'S - Herkunft', 'cf_functiontext' => 'Funktion im eigenen Wortlaut'];
    $fullClose->choices = ['cf_size' => ['1-10', '11-50'], 'cf_topics' => ['Schulung', 'Beratung', 'Support'],
        'cf_herkunft' => ['Google', 'Bing', 'LinkedIn', 'Direkt', 'E-Mail', 'Andere Website', 'Unbekannt']];
    $profileFull = ['key' => 'full', 'eventtypes' => ['7'], 'origin' => 'https://full.example.test', 'credential_env' => 'SYNTHETIC_FULL_KEY',
        'delivery' => 'note', 'lead_name' => '71', 'contact_title' => '72', 'note_all_answers' => '1', 'utm_transfer' => '1',
        'origin_field' => 's - herkunft', 'referrer_field' => 'cf_referrer', 'landing_field' => 'cf_landing',
        'origin_values' => '{"google":"Google","bing":"Bing","linkedin":"LinkedIn","direct":"Direkt","email":"E-Mail","other_website":"Andere Website","unknown":"Unbekannt"}',
        'answer_fields' => '{"73":{"field":"cf_size","values":{"up to 10":"1-10","11 to 50":"11-50"}},'
            . '"74":{"field":"cf_topics","values":{"Training":"Schulung","Consulting":"Beratung"}},"75":"cf_message",'
            . '"72":{"field":"funktion im eigenen  wortlaut","object":"contact"}}',
        'match_domain' => '1', 'free_domains' => 'free-provider.test', 'review_task' => '1', 'review_task_user' => 'user_reviewer'];
    $params->values['close_profiles']['close_profiles4'] = $profileFull;
    $fullBooking = static fn (int $id, string $email, array $answers, ?string $attribution = null): array => ['attribution' => $attribution]
        + $booking($id, 7, $email, $answers);
    $fullNote = static fn (int $id): string => (string) ($fullClose->objects[$state($id)['activity_id'] ?? '']['note'] ?? '');
    $fullPaths = static fn (int $from): array => array_map(static fn (array $r): string => $r[0] . ' ' . $r[1], array_slice($fullClose->requests, $from));
    $fullAnswers = ['71' => 'Synthetic Muster AG', '72' => 'CFO', '73' => 'up to 10', '74' => ['Training', 'Consulting', 'Other'], '75' => 'Please call me'];

    // A new lead: named like the company, the function as contact title, every answer and the origin in its field.
    \Joomla\CMS\Log\Log::$entries = [];
    $before = count($fullClose->requests);
    $enrol($fullBooking(80, 'anna@muster-full.test', $fullAnswers, $origin($firstTouch, $lastTouch)));
    $queue->run();
    $lead80 = $fullClose->objects[$state(80)['lead_id']] ?? [];
    $check($state(80)['state'] === 'done' && $state(80)['match_rule'] === 'none' && ($lead80['name'] ?? '') === 'Synthetic Muster AG'
        && ($lead80['contacts'][0]['title'] ?? '') === 'CFO' && ($lead80['contacts'][0]['custom.cf_functiontext'] ?? '') === 'CFO'
        && !isset($lead80['custom.cf_functiontext']),
        'a new lead is named like the company; the function is the contact title and fills the contact field, configured by name');
    $check(($lead80['custom.cf_size'] ?? null) === '1-10' && ($lead80['custom.cf_topics'] ?? null) === ['Schulung', 'Beratung']
        && ($lead80['custom.cf_message'] ?? null) === 'Please call me',
        'each answer reaches its lead field, a choice answer as its mapped Close value, free text as written');
    $check(($lead80['custom.cf_herkunft'] ?? null) === 'Google' && ($lead80['custom.cf_referrer'] ?? null) === 'search.example.test'
        && ($lead80['custom.cf_landing'] ?? null) === '/b', 'origin channel, referring domain and landing path fill their lead fields');
    $check(count(\Joomla\CMS\Log\Log::$entries) === 1 && str_contains(\Joomla\CMS\Log\Log::$entries[0], 'cf_topics')
        && str_contains(\Joomla\CMS\Log\Log::$entries[0], 'booking 80') && !str_contains(\Joomla\CMS\Log\Log::$entries[0], 'Other'),
        'an answer that is no choice of its field is left out of the field and logged without its value');
    // Owner decision 01.12.2026: a new lead needs no review, so it gets no task, only its note.
    $check((string) $state(80)['task_id'] === '' && !in_array('POST /api/v1/task/', $fullPaths($before), true)
        && in_array('POST /api/v1/activity/note/', $fullPaths($before), true), 'a new lead creates no review task, only its note');
    foreach (['Company: Synthetic Muster AG', 'Function: CFO', 'Employees: up to 10', 'Topics: Training, Consulting, Other',
        'Message: Please call me', 'Never transferred: NEVER_EXPORT', 'COM_APPOINTMENTS_CLOSE_NOTE_ORIGIN: COM_APPOINTMENTS_CLOSE_ORIGIN_GOOGLE',
        'COM_APPOINTMENTS_CLOSE_NOTE_REFERRER: search.example.test', 'COM_APPOINTMENTS_CLOSE_NOTE_LANDING: /b',
        'COM_APPOINTMENTS_CLOSE_NOTE_UTM_SOURCE: google', 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NONE'] as $expected) {
        $check(str_contains($fullNote(80), $expected), 'the note contains ' . $expected);
    }
    $check(!str_contains(json_encode($fullClose->requests), 'search.example.test\/q') && !str_contains(json_encode($fullClose->requests), 'SyntheticClickIdNeverSent'),
        'no referrer URL or click ID reaches Close');

    // Rescheduling updates the note and never creates a second task.
    $tasks = $fullClose->count('POST', '/api/v1/task/');
    $mutate($fullBooking(80, 'anna@muster-full.test', $fullAnswers, $origin($firstTouch, $lastTouch)),
        ['sequence' => 1, 'start_utc' => '2027-01-11 10:00:00', 'end_utc' => '2027-01-11 10:30:00']);
    $queue->run();
    $check($state(80)['state'] === 'done' && $fullClose->count('POST', '/api/v1/task/') === $tasks
        && $fullClose->count('PUT', '/api/v1/activity/note/' . $state(80)['activity_id'] . '/') === 1,
        'a change of the booking updates the note, the task stays the one of the first transfer');

    // An existing person (e-mail): a new form answer replaces the value in Close, origin fields are only filled
    // while empty, the name stays, and the replaced value creates the review task.
    $fullClose->objects['lead_fullknown'] = ['name' => 'Known Muster AG', 'custom.cf_size' => '11-50', 'custom.cf_herkunft' => ''];
    $fullClose->contacts['cont_fullknown'] = ['id' => 'cont_fullknown', 'lead_id' => 'lead_fullknown', 'name' => 'Known Person',
        'emails' => [['email' => 'known@muster-known.test']], 'title' => 'Old title'];
    $before = count($fullClose->requests);
    $enrol($fullBooking(81, 'known@muster-known.test', ['71' => 'Other Name AG', '72' => 'Owner', '73' => 'up to 10', '74' => ['Consulting'], '75' => 'Text'],
        $origin([], ['utm_source' => 'bing', 'utm_medium' => 'cpc'])));
    $queue->run();
    $put81 = array_values(array_filter(array_slice($fullClose->requests, $before),
        static fn (array $r): bool => $r[0] === 'PUT' && $r[1] === '/api/v1/lead/lead_fullknown/'));
    $check($state(81)['state'] === 'done' && $state(81)['match_rule'] === 'email' && $state(81)['lead_id'] === 'lead_fullknown'
        && $fullClose->count('POST', '/api/v1/lead/') === 1 && count($put81) === 1
        && $put81[0][2] === ['custom.cf_herkunft' => 'Bing', 'custom.cf_referrer' => 'search.example.test', 'custom.cf_landing' => '/b',
            'custom.cf_size' => '1-10', 'custom.cf_topics' => ['Beratung'], 'custom.cf_message' => 'Text'],
        'an existing lead gets its empty origin fields and the new answers, never the company answer as its name');
    $check($fullClose->objects['lead_fullknown']['name'] === 'Known Muster AG' && $fullClose->objects['lead_fullknown']['custom.cf_size'] === '1-10'
        && ($fullClose->objects[$state(81)['task_id']]['lead_id'] ?? '') === 'lead_fullknown',
        'a new answer replaces the earlier value, the lead name stays, and the booking still gets its review task');
    $task81 = (string) ($fullClose->objects[$state(81)['task_id']]['text'] ?? '');
    $check(str_contains($task81, 'Employees: old «11-50» → new «1-10»') && !str_contains($task81, 'COM_APPOINTMENTS_CLOSE_CHANGES_NONE')
        && str_contains($fullNote(81), "COM_APPOINTMENTS_CLOSE_NOTE_CHANGES:\n- Employees: old «11-50» → new «1-10»"),
        'task and note name the replaced value of the existing lead, old and new');
    $check(str_contains($task81, 'Topics: empty → new «Beratung»') && str_contains($task81, 'Message: empty → new «Text»')
        && str_contains($task81, 'Function: empty → new «Owner»') && str_contains($fullNote(81), '- Topics: empty → new «Beratung»'),
        'task and note also name every empty field the form filled, empty → new');
    $check(str_contains($task81, 'Title: old «Old title» → new «Owner»') && str_contains($fullNote(81), '- Title: old «Old title» → new «Owner»'),
        'a new title replaces the title of the existing contact, named old → new in task and note');
    $check(str_contains($fullNote(80), "COM_APPOINTMENTS_CLOSE_NOTE_CHANGES:\n- COM_APPOINTMENTS_CLOSE_CHANGES_NONE"),
        'a booking that changed nothing says so in its note');
    $check(str_starts_with((string) $state(81)['changes'], 'v1:') && !str_contains((string) $state(81)['changes'], '11-50')
        && (string) $state(80)['changes'] === '', 'the replaced values are kept sealed in the transfer record only');
    $check(($fullClose->contacts['cont_fullknown']['custom.cf_functiontext'] ?? '') === 'Owner' && $fullClose->contacts['cont_fullknown']['title'] === 'Owner'
        && $fullClose->contacts['cont_fullknown']['emails'] === [['email' => 'known@muster-known.test']] && !isset($fullClose->contacts['cont_fullknown']['phones']),
        'an empty contact field is filled and the title replaced; a list Close did not report is never sent');
    $enrol($fullBooking(90, 'known@muster-known.test', ['72' => 'Managing director'], $origin([], ['utm_source' => 'linkedin'])));
    $queue->run();
    $check($state(90)['state'] === 'done' && $fullClose->contacts['cont_fullknown']['custom.cf_functiontext'] === 'Managing director'
        && $fullClose->contacts['cont_fullknown']['title'] === 'Managing director' && $fullClose->count('PUT', '/api/v1/contact/cont_fullknown/') === 2,
        'a new answer replaces the contact field and the title');
    $check(str_contains((string) ($fullClose->objects[$state(90)['task_id']]['text'] ?? ''), 'Function: old «Owner» → new «Managing director»'),
        'a replaced contact field is named in the task');
    // The replaced values are committed before the first write: a failed contact update after a written lead
    // update loses none of them, and the retry names both.
    $fullClose->objects['lead_retry'] = ['name' => 'Retry AG', 'custom.cf_size' => '11-50'];
    $fullClose->contacts['cont_retry'] = ['id' => 'cont_retry', 'lead_id' => 'lead_retry', 'name' => 'Retry Person',
        'emails' => [['email' => 'retry@retry-ag.test']], 'custom.cf_functiontext' => 'Old function'];
    $fullClose->mode = 'contact503';
    $enrol($fullBooking(96, 'retry@retry-ag.test', ['72' => 'New function', '73' => 'up to 10']));
    $queue->run();
    $check($state(96)['state'] === 'retry' && $state(96)['contact_id'] === '' && $fullClose->objects['lead_retry']['custom.cf_size'] === '1-10'
        && $fullClose->contacts['cont_retry']['custom.cf_functiontext'] === 'Old function' && str_starts_with((string) $state(96)['changes'], 'v1:'),
        'a failed contact update after a written lead update keeps the sealed replaced values');
    $fullClose->mode = 'ok';
    $GLOBALS['close_mock_time'] = ($GLOBALS['close_mock_time'] ?? time()) + 3600;
    $queue->run();
    // A run that resumed the matching phase stops after it; the next run continues.
    $queue->run();
    $task96 = (string) ($fullClose->objects[$state(96)['task_id']]['text'] ?? '');
    $check($state(96)['state'] === 'done' && str_contains($task96, 'Employees: old «11-50» → new «1-10»')
        && str_contains($task96, 'Function: old «Old function» → new «New function»') && !str_contains($task96, 'CHANGES_NONE')
        && str_contains($fullNote(96), 'Employees: old «11-50» → new «1-10»'),
        'the retry names the lead value written by the failed attempt and the contact value it writes now');
    $check(Client::changeLines(null, [], static fn (string $key): string => $key) === ['COM_APPOINTMENTS_CLOSE_CHANGES_UNKNOWN'],
        'replaced values that were not recorded are reported as not determinable, never as none');
    $long = str_repeat('x', 300);
    $lines = Client::changeLines([['question' => 73, 'old' => $long, 'new' => 'b'], ['question' => 77, 'old' => 'a', 'new' => 'c']],
        [73 => 'Employees'], static fn (string $key): string => '%1$s: old «%2$s» → new «%3$s»');
    $check(count($lines) === 2 && mb_strlen($lines[0]) < 160 && str_contains($lines[0], '…') && $lines[1] === '#77: old «a» → new «c»',
        'long values are shortened and a field without label is named by its ID');
    $check($fullClose->objects['lead_fullknown']['custom.cf_herkunft'] === 'Bing' && $fullClose->objects['lead_fullknown']['custom.cf_size'] === '1-10'
        && $fullClose->objects['lead_fullknown']['custom.cf_message'] === 'Text',
        'a later origin never replaces the first one, and answers left empty never clear a value');
    $fieldPuts = static fn (): int => $fullClose->count('PUT', '/api/v1/lead/lead_fullknown/') + $fullClose->count('PUT', '/api/v1/contact/cont_fullknown/');
    $putsBefore = $fieldPuts();
    $enrol($fullBooking(95, 'known@muster-known.test', ['72' => 'Managing director', '73' => 'up to 10', '74' => ['Consulting'], '75' => 'Text']));
    $queue->run();
    $check($state(95)['state'] === 'done' && $fieldPuts() === $putsBefore,
'answers equal to the values in Close write nothing');

    // Owner decision 01.12.2026: an existing contact gets an e-mail address or telephone number only while its list is
    // empty; a differing one is only named in the note. The title follows the answers. Filling alone creates no review task.
    $fullClose->objects['lead_fill98'] = ['name' => 'Fill AG'];
    $fullClose->contacts['cont_fill98'] = ['id' => 'cont_fill98', 'lead_id' => 'lead_fill98', 'name' => 'Phone Only',
        'title' => null, 'emails' => [], 'phones' => [['phone' => '+4100000098', 'type' => 'mobile']]];
    $before = count($fullClose->requests);
    $enrol($fullBooking(98, 'fill98@fill-ag.test', ['72' => 'CTO']));
    $queue->run();
    $put98 = array_values(array_filter(array_slice($fullClose->requests, $before),
        static fn (array $r): bool => $r[0] === 'PUT' && $r[1] === '/api/v1/contact/cont_fill98/'));
    $check($state(98)['state'] === 'done' && $state(98)['match_rule'] === 'phone' && count($put98) === 1
        && $put98[0][2] === ['emails' => [['email' => 'fill98@fill-ag.test', 'type' => 'office']], 'title' => 'CTO', 'custom.cf_functiontext' => 'CTO']
        && $fullClose->contacts['cont_fill98']['phones'] === [['phone' => '+4100000098', 'type' => 'mobile']]
        && $fullClose->contacts['cont_fill98']['name'] === 'Phone Only',
        'an empty e-mail list gets the address and an empty title is filled; the same number is not sent again, the name stays');
    $check((string) $state(98)['task_id'] === '' && str_contains($fullNote(98), '- E-mail: empty → new «fill98@fill-ag.test»')
        && str_contains($fullNote(98), '- Title: empty → new «CTO»') && str_contains($fullNote(98), '- Function: empty → new «CTO»')
        && !str_contains($fullNote(98), 'Telephone:'),
        'only filled values: the note names them, and no review task is created');
    // Name and company: the contact has another address and no number. The number is filled, the address stays
    // as it is with all its fields and the differing one is only named; an equal title (case and spacing) stays.
    $fullClose->objects['lead_fill99'] = ['name' => 'Name Fill AG'];
    $fullClose->contacts['cont_fill99'] = ['id' => 'cont_fill99', 'lead_id' => 'lead_fill99', 'name' => 'Synthetic Invitee 99',
        'title' => 'Lead engineer', 'emails' => [['email' => 'office@name-fill.test', 'type' => 'home', 'is_unsubscribed' => true]], 'phones' => []];
    $before = count($fullClose->requests);
    $enrol($fullBooking(99, 'private99@example.test', ['71' => 'Name Fill AG', '72' => 'lead  ENGINEER']));
    $queue->run();
    $put99 = array_values(array_filter(array_slice($fullClose->requests, $before),
        static fn (array $r): bool => $r[0] === 'PUT' && $r[1] === '/api/v1/contact/cont_fill99/'));
    $check($state(99)['state'] === 'done' && $state(99)['match_rule'] === 'name_company' && count($put99) === 1
        && $put99[0][2] === ['phones' => [['phone' => '+4100000099', 'type' => 'office']], 'custom.cf_functiontext' => 'lead  ENGINEER']
        && $fullClose->contacts['cont_fill99']['emails'] === [['email' => 'office@name-fill.test', 'type' => 'home', 'is_unsubscribed' => true]]
        && $fullClose->contacts['cont_fill99']['title'] === 'Lead engineer',
        'an empty number list is filled; a present address is never sent, replaced or joined by the differing one');
    $check((string) $state(99)['task_id'] === ''
        && str_contains($fullNote(99), '- E-mail: differs from «office@name-fill.test», not applied «private99@example.test»')
        && str_contains($fullNote(99), '- Telephone: empty → new «+4100000099»') && !str_contains($fullNote(99), 'Title:'),
        'a differing address is named in the note as not applied and creates no review task');    // The same address in another case is no new address: nothing is sent.
    $fullClose->objects['lead_case102'] = ['name' => 'Case AG'];
    $fullClose->contacts['cont_case102'] = ['id' => 'cont_case102', 'lead_id' => 'lead_case102', 'name' => 'Case Person',
        'emails' => [['email' => 'Mixed.Case@Case-Mail.test', 'type' => 'home']]];
    $enrol($fullBooking(102, 'mixed.case@case-mail.test', []));
    $queue->run();
    $check($state(102)['state'] === 'done' && $state(102)['contact_id'] === 'cont_case102' && $fullClose->count('PUT', '/api/v1/contact/cont_case102/') === 0
        && $fullClose->contacts['cont_case102']['emails'] === [['email' => 'Mixed.Case@Case-Mail.test', 'type' => 'home']] && !str_contains($fullNote(102), 'E-mail:'),
        'the same address written differently adds nothing');
    // A failed contact update is retried: the added address is named once, from the record of the first attempt.
    $fullClose->objects['lead_fill100'] = ['name' => 'Retry Fill AG'];
    $fullClose->contacts['cont_fill100'] = ['id' => 'cont_fill100', 'lead_id' => 'lead_fill100', 'name' => 'Retry Fill',
        'emails' => [], 'phones' => [['phone' => '+41000000100']]];
    $fullClose->mode = 'contact503';
    $enrol($fullBooking(100, 'fill100@retry-fill.test', []));
    $queue->run();
    $fullClose->mode = 'ok';
    $GLOBALS['close_mock_time'] = ($GLOBALS['close_mock_time'] ?? time()) + 3600;
    $queue->run();
    $queue->run();
    $check($state(100)['state'] === 'done' && $fullClose->contacts['cont_fill100']['emails'] === [['email' => 'fill100@retry-fill.test', 'type' => 'office']]
        && substr_count($fullNote(100), 'E-mail: empty → new «fill100@retry-fill.test»') === 1 && (string) $state(100)['task_id'] === '',
        'the retry fills the address once and names it once');
    // Many long filled values and one replacement: the record is cut to fit its column, but the replacement that
    // needs the review task is stored first, so it is never the one dropped.
    $remote['many'] = new FakeClose('many');
    $manyClose = $remote['many'];
    $manyClose->leadFields = [];
    $manyMap = [];
    foreach (range(201, 216) as $question) {
        $manyClose->leadFields['cf_m' . $question] = false;
        $manyMap[(string) $question] = 'cf_m' . $question;
    }
    $params->values['close_profiles']['close_profiles5'] = ['key' => 'many', 'eventtypes' => ['8'], 'origin' => 'https://many.example.test',
        'credential_env' => 'SYNTHETIC_MANY_KEY', 'delivery' => 'note', 'answer_fields' => json_encode($manyMap), 'review_task' => '1'];
    $manyClose->objects['lead_many103'] = ['name' => 'Many AG', 'custom.cf_m216' => 'Old value'];
    $manyClose->contacts['cont_many103'] = ['id' => 'cont_many103', 'lead_id' => 'lead_many103', 'name' => 'Many Person',
        'emails' => [['email' => 'many103@many.test']]];
    $manyAnswers = array_fill_keys(array_map('strval', range(201, 215)), str_repeat('ä', 300)) + ['216' => 'New value'];
    $enrol($booking(103, 8, 'many103@many.test', $manyAnswers));
    $queue->run();
    $queue->run();
    $manyTask = (string) ($manyClose->objects[$state(103)['task_id']]['text'] ?? '');
    $manyNote = (string) ($manyClose->objects[$state(103)['activity_id']]['note'] ?? '');
    $check($state(103)['state'] === 'done' && $state(103)['task_id'] !== '' && str_contains($manyTask, '#216: old «Old value» → new «New value»')
        && str_contains($manyNote, '- #216: old «Old value» → new «New value»') && substr_count($manyNote, ': empty → new «') < 15
        && $manyClose->objects['lead_many103']['custom.cf_m216'] === 'New value',
        'a replacement among many long filled values survives the cut of the record and creates the review task');
    unset($params->values['close_profiles']['close_profiles5']);
    // A contact read without its lists never gets them sent: Close would replace the whole list.
    $detailClient = new Client(new Profile(['key' => 'details', 'origin' => 'https://api.close.test', 'eventtypes' => [1], 'contact_title' => '72']),
        static fn (string $method, string $path, ?array $payload): array => ['code' => 200, 'data' => ['id' => 'cont_nolists', 'lead_id' => 'lead_x', 'name' => 'No Lists']]);
    $check($detailClient->fillContact('cont_nolists', $booking(101, 1, 'n@no-lists.test', ['72' => 'CEO'])) === null && $detailClient->changes === [],
        'a contact read without e-mail list, number list and title is left unchanged');
    $check(Client::review([]) === false && Client::review([['question' => 0, 'field' => 'title', 'old' => '', 'new' => 'CEO']]) === false
        && Client::review([['question' => 0, 'field' => 'email', 'old' => 'a@x.test', 'new' => 'b@x.test', 'differs' => true]]) === false
        && Client::review([['question' => 73, 'old' => '11-50', 'new' => '1-10']]) === true
        && Client::review([['question' => 0, 'field' => 'title', 'old' => 'CFO', 'new' => 'CEO']]) === true
        && Client::review([['question' => 74, 'old' => 'Beratung', 'new' => 'Schulung', 'kept' => true]]) === true
        && Client::review(null) === true, 'only a replaced, kept or no longer known value needs the review task, never a fill or a differing address');
    $check(Client::changeLines([['question' => 0, 'field' => 'title', 'old' => '', 'new' => 'CEO'],
        ['question' => 0, 'field' => 'phone', 'old' => '+41000000001', 'new' => '+41000000002', 'differs' => true],
        ['question' => 0, 'field' => 'bogus', 'old' => '', 'new' => 'x']], [], $translate)
        === ['Title: empty → new «CEO»', 'Telephone: differs from «+41000000001», not applied «+41000000002»', '#0: empty → new «x»'], 'contact details are labelled by their own text');

    // A new person of a known company domain: a new contact on that lead, no new lead, nothing merged.
    $leadsBefore = $fullClose->count('POST', '/api/v1/lead/');
    $enrol($fullBooking(82, 'new.person@Muster-Known.test', ['71' => 'Known Muster', '72' => 'Head of IT', '74' => ['Training']]));
    $queue->run();
    $contact82 = $fullClose->contacts[$state(82)['contact_id']] ?? [];
    $check($state(82)['state'] === 'done' && $state(82)['match_rule'] === 'domain' && $state(82)['lead_id'] === 'lead_fullknown'
        && (int) $state(82)['contact_created'] === 1 && $fullClose->count('POST', '/api/v1/lead/') === $leadsBefore
        && ($contact82['lead_id'] ?? '') === 'lead_fullknown' && ($contact82['title'] ?? '') === 'Head of IT'
        && ($contact82['emails'][0]['email'] ?? '') === 'new.person@Muster-Known.test' && ($contact82['custom.cf_functiontext'] ?? '') === 'Head of IT',
        'a new person whose company domain is known becomes a new contact of that lead');
    // Found only by the company domain: the lead is not this person's own record. Its fields are filled where
    // empty only; a differing answer stays out of Close and is named in the task as a proposal.
    $task82 = (string) ($fullClose->objects[$state(82)['task_id']]['text'] ?? '');
    $check($fullClose->objects['lead_fullknown']['name'] === 'Known Muster AG' && $fullClose->objects['lead_fullknown']['custom.cf_topics'] === ['Beratung']
        && $fullClose->objects['lead_fullknown']['custom.cf_message'] === 'Text'
        && str_contains($fullNote(82), 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH: COM_APPOINTMENTS_CLOSE_NOTE_MATCH_DOMAIN')
        && str_contains($fullNote(82), 'COM_APPOINTMENTS_CLOSE_NOTE_NEW_CONTACT: COM_APPOINTMENTS_CLOSE_NOTE_YES')
        && ($fullClose->objects[$state(82)['task_id']]['contact_id'] ?? '') === $state(82)['contact_id'],
        'the lead of the domain keeps its name and its present answers; note and task name the new contact');
    $check(str_contains($task82, 'Topics: kept «Beratung», not applied «Schulung»') && !str_contains($task82, 'old «Beratung»')
        && str_contains($fullNote(82), '- Topics: kept «Beratung», not applied «Schulung»'),
        'task and note name the differing answer of a domain match as not applied');
    // An empty field of the domain's lead is filled.
    $fullClose->objects['lead_fullknown']['custom.cf_message'] = '';
    $enrol($fullBooking(97, 'third.person@muster-known.test', ['75' => 'Fill me', '74' => ['Consulting']]));
    $queue->run();
    $check($state(97)['match_rule'] === 'domain' && $fullClose->objects['lead_fullknown']['custom.cf_message'] === 'Fill me'
        && $fullClose->objects['lead_fullknown']['custom.cf_topics'] === ['Beratung'] && (string) $state(97)['task_id'] === ''
        && str_contains($fullNote(97), "COM_APPOINTMENTS_CLOSE_NOTE_CHANGES:\n- Message: empty → new «Fill me»")
        && !str_contains($fullNote(97), 'Topics: kept'),
        'a domain match fills an empty lead field without a review task, the note names it, and an equal answer is no proposal');

    // Free mail domains never identify a company: built-in and the profile's own list.
    $fullClose->contacts['cont_gmailx'] = ['id' => 'cont_gmailx', 'lead_id' => 'lead_gmailx', 'name' => 'Someone', 'emails' => [['email' => 'someone@gmail.com']]];
    $fullClose->contacts['cont_freex'] = ['id' => 'cont_freex', 'lead_id' => 'lead_freex', 'name' => 'Someone', 'emails' => [['email' => 'a@free-provider.test']]];
    $fullClose->objects['lead_gmailx'] = ['name' => 'Gmail Person'];
    $fullClose->objects['lead_freex'] = ['name' => 'Free Person'];
    $searches = count($fullClose->searches);
    $enrol($fullBooking(83, 'other@gmail.com', ['71' => 'Private']));
    $enrol($fullBooking(84, 'b@mail.free-provider.test', ['71' => 'Private two']));
    $queue->run();
    $check($state(83)['match_rule'] === 'none' && $state(84)['match_rule'] === 'none'
        && !in_array($state(83)['lead_id'], ['lead_gmailx', 'lead_freex'], true) && !in_array($state(84)['lead_id'], ['lead_gmailx', 'lead_freex'], true)
        && array_filter(array_keys(array_slice($fullClose->searches, $searches)), static fn (int $i): bool => $fullClose->searches[$searches + $i] === 'contact_email'
            && $fullClose->searchModes[$searches + $i] === 'full_words') === [],
        'a free mail domain is never searched as a company domain');
    $client = new Client(new Profile($profileFull), static fn () => ['code' => 500]);
    $check($client->companyDomain('x@GMX.ch') === '' && $client->companyDomain('x@hotmail.co.uk') === '' && $client->companyDomain('x@yahoo.fr') === ''
        && $client->companyDomain('x@proton.me') === '' && $client->companyDomain('x@bluewin.ch') === '' && $client->companyDomain('x@sub.free-provider.test') === ''
        && $client->companyDomain('x@Muster-Known.test') === 'muster-known.test' && $client->companyDomain('no-address') === '',
        'free mail providers are recognised with their country domains and subdomains');

    // A domain on several leads: a new lead, both named as possible duplicates.
    foreach (['a' => 'Two A AG', 'b' => 'Two B AG'] as $suffix => $name) {
        $fullClose->objects['lead_two' . $suffix] = ['name' => $name];
        $fullClose->contacts['cont_two' . $suffix] = ['id' => 'cont_two' . $suffix, 'lead_id' => 'lead_two' . $suffix, 'name' => 'Two ' . $suffix,
            'emails' => [['email' => $suffix . '@two-leads.test']]];
    }
    $enrol($fullBooking(85, 'c@two-leads.test', ['71' => 'Two C AG']));
    $queue->run();
    $check($state(85)['state'] === 'done' && $state(85)['match_rule'] === 'ambiguous_domain' && $state(85)['match_candidates'] === 'lead_twoa,lead_twob'
        && !in_array($state(85)['lead_id'], ['lead_twoa', 'lead_twob'], true) && (string) $state(85)['task_id'] === ''
        && str_contains($fullNote(85), 'COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES: lead_twoa, lead_twob'),
        'a domain of several leads gives a new lead whose note names the possible duplicates, without a review task');
    $taskText = static fn (string $key): string => ['COM_APPOINTMENTS_CLOSE_TASK_TEXT' => 'Check new booking: %s',
        'COM_APPOINTMENTS_CLOSE_TASK_DUPLICATE' => 'Possible duplicate: lead %s',
        'COM_APPOINTMENTS_CLOSE_TASK_DUPLICATES' => 'Possible duplicates: leads %s'][$key] ?? $key;
    $direct = new Client(new Profile($profileFull), static fn (string $method, string $path, ?array $payload): array => $fullClose->handle($method, $path, $payload));
    $taskUid = str_repeat('cd', 32);
    $task = $direct->task(['event_title' => 'First call', 'match_candidates' => 'lead_twoa,lead_missing'], 'lead_twob', 'cont_twob', $taskUid, $taskText);
    $check($task['text'] === "Check new booking: First call\nPossible duplicates: leads Two A AG (lead_twoa), lead_missing\nCOM_APPOINTMENTS_CLOSE_NOTE_UID: " . $taskUid,
        'the task names each possible duplicate with its lead name, an unreadable lead by its ID');
    $task = $direct->task(['event_title' => 'First call', 'match_candidates' => 'lead_twoa'], 'lead_twob', 'cont_twob', $taskUid, $taskText);
    $check($task['text'] === "Check new booking: First call\nPossible duplicate: lead Two A AG (lead_twoa)\nCOM_APPOINTMENTS_CLOSE_NOTE_UID: " . $taskUid,
        'one possible duplicate is named in the singular');

    // No person and no domain, but a lead with a similar name: a new lead, the similar one named in the note.
    $fullClose->objects['lead_similar'] = ['name' => 'Synthetic Similar GmbH'];
    $enrol($fullBooking(86, 'x@similar-new.test', ['71' => 'synthetic  similar ag']));
    $queue->run();
    $check($state(86)['state'] === 'done' && $state(86)['match_rule'] === 'none' && $state(86)['match_candidates'] === 'lead_similar'
        && $state(86)['lead_id'] !== 'lead_similar' && $fullClose->objects['lead_similar'] === ['name' => 'Synthetic Similar GmbH']
        && (string) $state(86)['task_id'] === ''
        && str_contains($fullNote(86), 'COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES: lead_similar'),
        'a similar lead name apart from legal form and case is named as a possible duplicate, never merged');
    $check(Client::companyCore('Muster AG') === 'muster' && Client::companyCore('MUSTER  GmbH') === 'muster'
        && Client::companyCore('Muster S.A.') === 'muster' && Client::companyCore('Muster Sàrl') === 'muster'
        && Client::companyCore('Muster & Co. KG') === 'muster' && Client::companyCore('Agentur Muster') === 'agentur muster',
        'legal forms, case, punctuation and spacing are ignored, words that only start like a legal form stay');

    // Only a replaced or kept value creates the review task: these bookings reach an existing person whose
    // company size differs from the new answer.
    $review = static function (int $id, string $email) use ($fullClose): void {
        $fullClose->objects['lead_review' . $id] = ['name' => 'Review ' . $id . ' AG', 'custom.cf_size' => '11-50'];
        $fullClose->contacts['cont_review' . $id] = ['id' => 'cont_review' . $id, 'lead_id' => 'lead_review' . $id,
            'name' => 'Review Person', 'emails' => [['email' => $email]]];
    };
    // An uncertain task creation is never sent again; it is reconciled with the task found in Close.
    $review(87, 'd@muster-new87.test');
    $fullClose->mode = 'tasktimeout';
    $enrol($fullBooking(87, 'd@muster-new87.test', ['71' => 'Eighty Seven AG', '73' => 'up to 10']));
    $queue->run();
    $fullClose->mode = 'ok';
    $tasks = $fullClose->count('POST', '/api/v1/task/');
    $queue->run(20, true);
    $check($state(87)['state'] === 'uncertain' && $state(87)['operation'] === 'create_task' && $state(87)['activity_id'] === ''
        && $fullClose->count('POST', '/api/v1/task/') === $tasks, 'an uncertain task creation blocks the note and is never repeated');
    $created = array_values(array_filter(array_keys($fullClose->objects), static fn (string $id): bool => str_starts_with($id, 'task_')));
    // The task carries the booking UID as its last line: lead and contact alone would also match the
    // review task of another booking of the same person, or any other task on that lead and contact.
    $task87 = $fullClose->objects[end($created)];
    $uid87 = $fullBooking(87, 'd@muster-new87.test', [])['uid'];
    $check(str_ends_with((string) $task87['text'], "\nCOM_APPOINTMENTS_CLOSE_NOTE_UID: " . $uid87), 'the review task ends with the UID of its booking');
    $fullClose->objects['task_fullother87'] = ['id' => 'task_fullother87',
        'text' => str_replace($uid87, $fullBooking(86, 'd@muster-new87.test', [])['uid'], (string) $task87['text'])] + $task87;
    $fullClose->objects['task_fullplain87'] = ['id' => 'task_fullplain87', 'text' => 'Call back'] + $task87;
    $fullClose->objects['task_fulllonger87'] = ['id' => 'task_fulllonger87', 'text' => 'UID: a' . $uid87] + $task87;
    $fullClose->objects['task_fullupper87'] = ['id' => 'task_fullupper87', 'text' => 'UID: A' . $uid87] + $task87;
    $fullClose->objects['task_fullword87'] = ['id' => 'task_fullword87', 'text' => 'UID: x' . $uid87 . 'x'] + $task87;
    $fullClose->objects['task_fullunder87'] = ['id' => 'task_fullunder87', 'text' => 'UID: ' . $uid87 . '_2'] + $task87;
    $fullClose->objects['task_fulllead87'] = ['id' => 'task_fulllead87', 'lead_id' => 'lead_fullknown'] + $task87;
    foreach (['task_fullother87' => 'the review task of another booking on the same lead and contact',
        'task_fullplain87' => 'a task without a booking UID on the same lead and contact',
        'task_fulllonger87' => 'a task whose text only contains the UID inside a longer value',
        'task_fullupper87' => 'a task whose UID follows an upper-case letter',
        'task_fullword87' => 'a task whose UID is enclosed in other letters',
        'task_fullunder87' => 'a task whose UID is followed by an underscore',
        'task_fulllead87' => 'a task with the UID on another lead'] as $foreign => $label) {
        try { $queue->reconcile(87, $foreign); $check(false, 'reconciliation rejects ' . $label); }
        catch (\RuntimeException $e) {
            $check($state(87)['state'] === 'uncertain' && (string) $state(87)['task_id'] === '', 'reconciliation rejects ' . $label);
        }
        unset($fullClose->objects[$foreign]);
    }
    $longTask = $client->task(['event_title' => str_repeat('Long title ', 600)], 'lead_a', 'cont_a', $uid87, $taskText);
    $check(mb_strlen($longTask['text']) <= 5000 && mb_strlen($longTask['text']) > 4980 && str_ends_with($longTask['text'], "\nCOM_APPOINTMENTS_CLOSE_NOTE_UID: " . $uid87)
        && Client::taskMatches(['id' => 'task_a'] + $longTask, 'task_a', 'lead_a', 'cont_a', $uid87)
        && !Client::taskMatches(['id' => 'task_a'] + $longTask, 'task_a', 'lead_a', 'cont_a', '')
        && Client::taskMatches(['id' => 'task_a', 'text' => '(' . $uid87 . ').'] + $longTask, 'task_a', 'lead_a', 'cont_a', $uid87),
        'a long task text is cut before the booking UID, never through it');
    try { $client->task([], 'lead_a', 'cont_a', 'not-a-uid', static fn (string $key): string => $key); $check(false, 'a task needs a booking UID'); }
    catch (DeliveryException $e) { $check($e->state === 'blocked' && $e->reason === 'booking_data', 'a task without a valid booking UID is never built'); }
    $queue->reconcile(87, end($created));
    $queue->run();
    $check($state(87)['state'] === 'done' && $state(87)['task_id'] === end($created) && $fullClose->count('POST', '/api/v1/task/') === $tasks
        && $state(87)['activity_id'] !== '', 'the reconciled task is linked and the note follows without a second task');

    // A Close user that does not exist blocks before the note; the repaired profile releases the booking.
    $params->values['close_profiles']['close_profiles4']['review_task_user'] = 'user_unknown';
    $review(88, 'e@muster-new88.test');
    $enrol($fullBooking(88, 'e@muster-new88.test', ['71' => 'Eighty Eight AG', '73' => 'up to 10']));
    $queue->run();
    $check($state(88)['state'] === 'blocked' && $state(88)['reason'] === 'http_400' && $state(88)['activity_id'] === '',
        'a refused task blocks the booking before its note');
    $params->values['close_profiles']['close_profiles4']['review_task_user'] = 'user_reviewer';
    $queue->run(20, true);
    $check($state(88)['state'] === 'done' && $state(88)['task_id'] !== '', 'the repaired task user releases the blocked booking');

    // More free mail providers, also by family with any country domain.
    $check($client->companyDomain('x@hin.ch') === '' && $client->companyDomain('x@ik.me') === '' && $client->companyDomain('x@mail.com') === ''
        && $client->companyDomain('x@aol.de') === '' && $client->companyDomain('x@zohomail.eu') === '' && $client->companyDomain('x@tuta.com') === ''
        && $client->companyDomain('x@windowslive.com') === '' && $client->companyDomain('x@etik.com') === '',
        'professional and further free mail providers never identify a company');
    $fullClose->contacts['cont_hin'] = ['id' => 'cont_hin', 'lead_id' => 'lead_hinx', 'name' => 'Doctor', 'emails' => [['email' => 'doc@hin.ch']]];
    $fullClose->objects['lead_hinx'] = ['name' => 'Some Practice'];
    $enrol($fullBooking(91, 'other.doc@hin.ch', ['71' => 'Other Practice']));
    $queue->run();
    $check($state(91)['state'] === 'done' && $state(91)['match_rule'] === 'none' && $state(91)['lead_id'] !== 'lead_hinx',
        'an address at hin.ch never joins another lead with the same domain');

    // A domain whose contacts exceed the pages read is not proven unique: a new lead, never an assignment.
    $fullClose->objects['lead_bigco'] = ['name' => 'Big Co AG'];
    for ($i = 0; $i < 205; $i++) {
        $fullClose->contacts['cont_big' . $i] = ['id' => 'cont_big' . $i, 'lead_id' => 'lead_bigco', 'name' => 'Big ' . $i,
            'emails' => [['email' => 'p' . $i . '@bigco.test']]];
    }
    $enrol($fullBooking(92, 'new@bigco.test', ['71' => 'Big Co AG']));
    $queue->run();
    $check($state(92)['state'] === 'done' && $state(92)['match_rule'] === 'ambiguous_domain' && $state(92)['lead_id'] !== 'lead_bigco',
        'an incomplete domain search result never assigns the person to a lead');
    foreach (array_keys($fullClose->contacts) as $id) {
        if (str_starts_with($id, 'cont_big')) {
            unset($fullClose->contacts[$id]);
        }
    }

    // A failed domain contact leaves no stale lead binding: the later new lead is reconciled on its own lead.
    $fullClose->objects['lead_stale'] = ['name' => 'Stale AG'];
    $fullClose->contacts['cont_stale'] = ['id' => 'cont_stale', 'lead_id' => 'lead_stale', 'name' => 'Stale', 'emails' => [['email' => 'a@stale.test']]];
    $fullClose->mode = 'contact400';
    $enrol($fullBooking(93, 'b@stale.test', ['71' => 'Stale AG']));
    $queue->run();
    $check($state(93)['state'] === 'blocked' && $state(93)['lead_id'] === 'lead_stale', 'a refused domain contact blocks the booking');
    unset($fullClose->contacts['cont_stale']);
    $fullClose->mode = 'leadtimeout';
    $queue->run(20, true);
    $fullClose->mode = 'ok';
    $check($state(93)['state'] === 'uncertain' && $state(93)['operation'] === 'create_contact' && $state(93)['lead_id'] === '',
        'the new lead after a failed domain contact is not bound to the old lead');
    $created93 = array_key_last(array_filter($fullClose->contacts, static fn (array $c): bool => ($c['emails'][0]['email'] ?? '') === 'b@stale.test'));
    $queue->reconcile(93, (string) $created93);
    $queue->run();
    $check($state(93)['state'] === 'done' && $state(93)['contact_id'] === $created93 && $state(93)['lead_id'] !== 'lead_stale',
        'the uncertain new lead is reconciled with its own contact and lead');

    // A booking already cancelled before its first transfer gets its note, but no review task.
    $tasks = $fullClose->count('POST', '/api/v1/task/');
    $review(94, 'g@cancelled-first.test');
    $enrol(['state' => 2] + $fullBooking(94, 'g@cancelled-first.test', ['71' => 'Cancelled AG', '73' => 'up to 10']));
    $queue->run();
    $check($state(94)['state'] === 'done' && $state(94)['activity_id'] !== '' && (string) $state(94)['task_id'] === ''
        && $fullClose->count('POST', '/api/v1/task/') === $tasks, 'a booking cancelled before its first transfer creates no review task');

    // Switched off: no task, no domain search, only the selected answers in the note.
    $params->values['close_profiles']['close_profiles4'] = array_replace($profileFull, ['review_task' => '0', 'match_domain' => '0', 'note_all_answers' => '0']);
    $tasks = $fullClose->count('POST', '/api/v1/task/');
    $enrol($fullBooking(89, 'f@muster-known.test', ['71' => 'Known Muster AG', '75' => 'Hi']));
    $queue->run();
    $check($state(89)['state'] === 'done' && $state(89)['match_rule'] === 'none' && $state(89)['lead_id'] !== 'lead_fullknown'
        && $fullClose->count('POST', '/api/v1/task/') === $tasks && (string) $state(89)['task_id'] === ''
        && str_contains($fullNote(89), 'Message: Hi') && !str_contains($fullNote(89), 'NEVER_EXPORT'),
        'without the options no task, no domain matching, and only mapped or selected answers in the note');

    // 'Lead fields from answers' with a choices field: a value the field refuses is left out of the lead
    // and logged as still being in the note, so the note lists these answers without "all answers" too.
    $fullClose->leadFields['cf_region'] = false;
    $fullClose->choices['cf_region'] = ['North', 'South'];
    $params->values['close_profiles']['close_profiles4'] = array_replace($profileFull, ['review_task' => '0', 'match_domain' => '0',
        'note_all_answers' => '0', 'lead_answers' => '{"13":"cf_region"}']);
    \Joomla\CMS\Log\Log::$entries = [];
    $enrol($fullBooking(105, 'h@muster-region105.test', ['71' => 'Region West AG', '13' => 'West']));
    $enrol($fullBooking(106, 'i@muster-region106.test', ['71' => 'Region North AG', '13' => 'North']));
    $queue->run();
    $lead105 = $fullClose->objects[$state(105)['lead_id']] ?? [];
    $lead106 = $fullClose->objects[$state(106)['lead_id']] ?? [];
    $check($state(105)['state'] === 'done' && ($lead105['name'] ?? '') === 'Region West AG' && !array_key_exists('custom.cf_region', $lead105)
        && count(array_filter(\Joomla\CMS\Log\Log::$entries, static fn (string $entry): bool => str_contains($entry, 'cf_region')
            && str_contains($entry, 'booking 105') && str_contains($entry, 'the note still has it') && !str_contains($entry, 'West'))) === 1,
        'a lead answer that is no choice of its field is left out of the lead and logged without its value');
    $check(str_contains($fullNote(105), 'Topic: West') && !str_contains($fullNote(105), 'NEVER_EXPORT'),
        'the note keeps the lead answer its field refused, without "all answers in the note"');
    $check($state(106)['state'] === 'done' && ($lead106['custom.cf_region'] ?? null) === 'North' && str_contains($fullNote(106), 'Topic: North')
        && !str_contains($fullNote(106), 'NEVER_EXPORT'), 'an accepted lead answer fills its field and is listed in the note as well');
    unset($fullClose->leadFields['cf_region'], $fullClose->choices['cf_region']);
    $params->values['close_profiles']['close_profiles4'] = array_replace($profileFull, ['review_task' => '0', 'match_domain' => '0', 'note_all_answers' => '0']);
    // The channel `caller` came later than the profile: no value for it, and the choices field does not know
    // it. The booking is transferred all the same, the note names the channel, and a mapping fills the field.
    $callerTouch = ['utm_source' => 'close', 'utm_medium' => 'caller'];
    \Joomla\CMS\Log\Log::$entries = [];
    $enrol($fullBooking(107, 'j@muster-caller107.test', ['71' => 'Caller AG'], $origin([], $callerTouch)));
    $queue->run();
    $lead107 = $fullClose->objects[$state(107)['lead_id']] ?? [];
    $check($state(107)['state'] === 'done' && ($lead107['name'] ?? '') === 'Caller AG' && !array_key_exists('custom.cf_herkunft', $lead107)
        && str_contains($fullNote(107), 'COM_APPOINTMENTS_CLOSE_NOTE_ORIGIN: COM_APPOINTMENTS_CLOSE_ORIGIN_CALLER')
        && count(array_filter(\Joomla\CMS\Log\Log::$entries, static fn (string $entry): bool => str_contains($entry, 'cf_herkunft'))) === 1,
        'a profile without a value for the caller channel still transfers the booking, and the note names the channel');
    $params->values['close_profiles']['close_profiles4'] = array_replace($params->values['close_profiles']['close_profiles4'],
        ['origin_values' => '{"caller":"Direkt"}']);
    $enrol($fullBooking(108, 'k@muster-caller108.test', ['71' => 'Caller Two AG'], $origin([], $callerTouch)));
    $queue->run();
    $check($state(108)['state'] === 'done' && ($fullClose->objects[$state(108)['lead_id']]['custom.cf_herkunft'] ?? null) === 'Direkt',
        'a value for the caller channel reaches the lead field');

    $fullWrites = array_filter($fullClose->requests, static fn (array $r): bool => $r[0] !== 'GET');
    $check(array_filter($fullWrites, static fn (array $r): bool => !preg_match('~^/api/v1/(lead|contact|task|activity/note|data/search)/~', $r[1])) === [],
        'the full profile writes only leads, contacts, tasks, notes and searches');
    $check(array_filter($fullWrites, static fn (array $r): bool => str_contains($r[1], 'custom_field')) === [], 'no field definition is written');
    foreach ([
        'an unknown origin channel' => ['origin_values' => '{"tiktok":"TikTok"}'],
        'an answer field that is the origin field' => ['answer_fields' => '{"75":"S - Herkunft"}'],
        'an answer that is also a lead answer' => ['lead_answers' => '{"75":"cf_other"}'],
        'an answer mapping without a field' => ['answer_fields' => '{"75":{"values":{"a":"b"}}}'],
        'an invalid task user' => ['review_task_user' => 'reviewer'],
        'an invalid free domain' => ['free_domains' => 'not a domain'],
        'two origin values in one field' => ['landing_field' => 'cf_referrer'],
    ] as $label => $change) {
        try { new Profile(array_replace($profileFull, $change)); $check(false, 'rejects ' . $label); }
        catch (\InvalidArgumentException|\JsonException $e) { $check(true, 'profile rejects ' . $label); }
    }
    unset($params->values['close_profiles']['close_profiles4']);
    // Nothing in this component can delete in Close.
    $methods = array_unique(array_column($all(), 0));
    sort($methods);
    $check($methods === ['GET', 'POST', 'PUT'], 'only GET, POST and PUT ever reached Close');
    $client = new Client(new Profile($profileMain), static fn () => ['code' => 204]);
    try { $client->request('DELETE', '/api/v1/activity/note/acti_x/'); $check(false, 'DELETE refused'); }
    catch (DeliveryException $e) { $check($e->reason === 'method', 'the client refuses DELETE before any transport'); }
    $sources = implode("\n", array_map('file_get_contents', glob(dirname(__DIR__) . '/administrator/components/com_appointments/src/Service/Close/*.php')));
    $check(!preg_match("~'DELETE'\s*,\s*\\\$path|request\('DELETE'~", $sources), 'no Close request path issues DELETE');

    // Configuration validation.
    foreach ([
        'http origin' => ['origin' => 'http://main.example.test'],
        'origin with path' => ['origin' => 'https://main.example.test/api'],
        'lowercase credential' => ['credential_env' => 'synthetic'],
        'missing event types' => ['eventtypes' => []],
        'bad key' => ['key' => 'Main Key'],
        'fixed and answer on one lead field' => ['lead_values' => '{"cf_systems":"x"}'],
        'list instead of object' => ['lead_answers' => '["cf_systems"]'],
        'activity without fields' => ['delivery' => 'activity', 'activity_type' => 'actitype_synthetic'],
    ] as $label => $change) {
        try { new Profile(array_replace($profileMain, $change)); $check(false, 'rejects ' . $label); }
        catch (\InvalidArgumentException|\JsonException $e) { $check(true, 'profile rejects ' . $label); }
    }
    foreach (['duplicate key' => [$profileMain, $profileMain], 'no profile' => []] as $label => $profiles) {
        try { new Settings(new Params(['close_profiles' => $profiles])); $check(false, 'rejects ' . $label); }
        catch (\InvalidArgumentException $e) { $check(true, 'settings reject ' . $label); }
    }
    $settings = new Settings(new Params(['close_profiles' => json_encode([$profileMain, $profileQr])]));
    $check($settings->profileFor(3)?->key === 'qr' && $settings->profileFor(4) === null, 'stored JSON profiles route the same way');

    // Integrity and serialization.
    $db->locked = true;
    $before = count($all());
    $refused = false;
    try { $queue->run(); }
    catch (\RuntimeException $e) { $refused = $e->getMessage() === 'Close delivery is already running.'; }
    $check($refused && count($all()) === $before, 'competing worker refused before network');
    $db->locked = false;
    $db->pdo->exec("UPDATE test_appointments_close_delivery SET activity_id='acti_forged' WHERE booking_id=9");
    $rejected = false;
    try { $queue->rows(); }
    catch (\RuntimeException $e) { $rejected = true; }
    $check($rejected, 'metadata tampering rejected');
    $check(!str_contains(json_encode($db->pdo->query('SELECT * FROM test_appointments_close_delivery')->fetchAll(\PDO::FETCH_ASSOC)), '@example.test'),
        'durable delivery queue contains no invitee payload');
    echo "Close synthetic lifecycle: {$checks} checks passed; no network, real account or credentials used.\n";
}
