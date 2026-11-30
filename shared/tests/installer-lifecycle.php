<?php
/**
 * Exercise the common lifecycle against a disposable filesystem and Joomla API doubles.
 * The CI installer-message suite additionally uses real Joomla.
 */

namespace Advans\Installer {
    // An installer runtime from before V2, loaded earlier in the same request by another
    // extension (for example in a bulk update). It must not take the place of this runtime.
    abstract class InstallerScript
    {
        public function preflight($type, $parent)
        {
            return false;
        }
    }

    final class FileGuard
    {
    }

    final class Destinations
    {
    }
}

namespace Joomla\CMS\Installer {
    class InstallerScript
    {
        public static bool $acceptPreflight = true;
        public static int $preflightCalls = 0;

        public function preflight($type, $parent)
        {
            self::$preflightCalls++;
            return self::$acceptPreflight;
        }
    }
}

namespace Advans\Installer\AppointmentsConflict\V2 {
    function chmod(string $file, int $mode): bool
    {
        $directory = dirname($file);
        if (!preg_match('/^\.appointments-recovery-[a-f0-9]{32}$/D', basename($directory))
            || is_link($directory)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0077) !== 0)) {
            throw new \RuntimeException('Restored plaintext must remain in private staging before publication.');
        }

        return \chmod($file, $mode);
    }
}

namespace Joomla\CMS\Installer\Adapter {
    class ModuleAdapter
    {
        protected $oldFiles;
    }
}

namespace Joomla\CMS {
    final class Version
    {
        public const MAJOR_VERSION = 5;

        public function getShortVersion(): string
        {
            return '5.4.0';
        }
    }

    final class Factory
    {
        public static object $app;
        public static object $db;

        public static function getApplication(): object
        {
            return self::$app;
        }

        public static function getContainer(): object
        {
            return new class {
                public function get(string $class): object
                {
                    return Factory::$db;
                }
            };
        }
    }
}

namespace Joomla\CMS\Language {
    final class Text
    {
        public static array $strings = [];

        public static function _(string $key): string
        {
            return self::$strings[$key] ?? $key;
        }

        public static function sprintf(string $key, mixed ...$arguments): string
        {
            return sprintf(self::_($key), ...$arguments);
        }
    }
}

namespace Joomla\CMS\Uri {
    final class Uri
    {
        public static string $scheme = 'http';

        public static function getInstance(): self { return new self(); }
        public function getScheme(): string { return self::$scheme; }
    }
}

namespace Joomla\CMS\Log {
    final class Log
    {
        public const ERROR = 1;
        public const WARNING = 2;

        /** @var list<string> */
        public static array $entries = [];

        public static function add(string $message, int $level, string $category): void
        {
            self::$entries[] = $message;
        }
    }
}

namespace Joomla\Database {
    final class ParameterType
    {
        public const STRING = 'string';
        public const INTEGER = 'int';
    }
}

namespace Joomla\Archive {
    /** The fixtures keep each bundled archive of a package as a directory "<name>.zip.d". */
    final class Archive
    {
        public function extract(string $archive, string $destination): bool
        {
            $copy = static function (string $from, string $to) use (&$copy): void {
                mkdir($to, 0700, true);

                foreach (new \DirectoryIterator($from) as $entry) {
                    if (!$entry->isDot()) {
                        $entry->isDir()
                            ? $copy($entry->getPathname(), $to . '/' . $entry->getFilename())
                            : copy($entry->getPathname(), $to . '/' . $entry->getFilename());
                    }
                }
            };

            if (!is_dir($archive . '.d')) {
                return false;
            }

            $copy($archive . '.d', $destination);

            return true;
        }
    }
}

namespace {
    define('_JEXEC', 1);
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    $work = sys_get_temp_dir() . '/advans-lifecycle-' . bin2hex(random_bytes(12));
    mkdir($work, 0700, true);
    define('JPATH_ROOT', $work . '/site');
    define('JPATH_SITE', JPATH_ROOT);
    define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/administrator');
    define('JPATH_PLUGINS', str_replace('/', DIRECTORY_SEPARATOR, JPATH_ROOT . '/plugins'));
    $support = dirname(__DIR__) . '/installer';
    require_once $support . '/load.php';
    require_once $support . '/AppointmentsConflict.php';
    $legacyV2 = $work . '/legacy-v2';
    mkdir($legacyV2, 0700, true);
    foreach (['InstallerScript', 'FileGuard', 'Destinations', 'Planner', 'Knowledge', 'Approval', 'State'] as $runtimeClass) {
        file_put_contents(
            $legacyV2 . '/' . $runtimeClass . '.php',
            "<?php namespace Advans\\Installer\\V2; final class " . $runtimeClass . " {}\n"
        );
    }
    spl_autoload_register(static function (string $class) use ($legacyV2): void {
        $prefix = 'Advans\\Installer\\V2\\';

        if (str_starts_with($class, $prefix)) {
            $file = $legacyV2 . '/' . substr($class, strlen($prefix)) . '.php';

            if (is_file($file)) {
                require_once $file;
            }
        }
    });

    $app = new class {
        public string $tag = 'en-GB';
        public array $messages = [];
        public bool $cli = true;

        public function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function isClient(string $client): bool
        {
            return $client === ($this->cli ? 'cli' : 'administrator');
        }

        public function getLanguage(): object
        {
            return $this;
        }

        public function load(string $extension, string $root): bool
        {
            \Joomla\CMS\Language\Text::$strings = parse_ini_file($root . '/language/' . $this->tag . '/' . $extension . '.ini', false, INI_SCANNER_RAW);

            return true;
        }

        public function enqueueMessage(string $message, string $type): void
        {
            $this->messages[] = [$message, $type];
        }

        /** @var list<array<string, mixed>> Tasks saved through the Scheduler's task model. */
        public array $saved = [];

        public function getIdentity(): object
        {
            return (object) ['id' => 42];
        }

        public function bootComponent(string $component): object
        {
            $app = $this;

            return new class($app) {
                public function __construct(private object $app) {}
                public function getMVCFactory(): self { return $this; }
                public function createModel(string $name, string $prefix, array $config): self { return $this; }

                public function save(array $data): bool
                {
                    $this->app->saved[] = $data;
                    \Joomla\CMS\Factory::$db->tasks[$data['type']][] = ['id' => 100 + count($this->app->saved), 'state' => $data['state'],
                        'last_execution' => null, 'last_exit_code' => 0, 'times_executed' => 0];

                    return true;
                }
            };
        }
    };
    \Joomla\CMS\Factory::$app = $app;
    \Joomla\CMS\Factory::$db = new class {
        public bool $enabled = false;
        /** @var array<string, list<array<string, mixed>>> Scheduler tasks by routine. */
        public array $tasks = [];
        /** @var array<string, array{enabled: int, params: string}> Extensions by "type:folder:element". */
        public array $extensions = [];
        private object $query;

        public function createQuery(): object
        {
            return new class {
                public string $from = '';
                /** @var list<string> */
                public array $where = [];
                public function select($value): self { return $this; }
                public function from($value): self { $this->from = (string) $value; return $this; }
                public function where($value): self { $this->where[] = (string) $value; return $this; }
                public function whereIn($column, $values, $type = null): self { return $this; }
                public function order($value): self { return $this; }
                public function bind(...$arguments): self { return $this; }
            };
        }

        public function quoteName($value) { return $value; }
        public function quote($value) { return "'" . $value . "'"; }
        public function setQuery($query): self { $this->query = $query; return $this; }

        private function condition(string $column): ?string
        {
            foreach ($this->query->where as $condition) {
                if (preg_match("/^$column = '(.*)'$/", $condition, $match) === 1) {
                    return $match[1];
                }
            }

            return null;
        }

        private function key(): string
        {
            return $this->condition('type') . ':' . ($this->condition('folder') ?? '') . ':' . $this->condition('element');
        }

        public function loadObject(): ?object
        {
            if (isset($this->extensions[$this->key()])) {
                return (object) ['extension_id' => 7, 'enabled' => $this->extensions[$this->key()]['enabled']];
            }

            // Lookups by folder and of the Scheduler component see only what a test registered.
            if ($this->condition('folder') !== null || $this->condition('element') === 'com_scheduler') {
                return null;
            }

            return (object) ['extension_id' => 1, 'enabled' => (int) $this->enabled];
        }

        public function loadResult(): ?string { return $this->extensions[$this->key()]['params'] ?? null; }
        public function loadAssocList(): array { return $this->tasks[$this->condition('type')] ?? []; }
        /** Bundled extensions of a package fixture are not installed. */
        public function loadAssoc(): ?array { return null; }
        public function getPrefix(): string { return 'test_'; }
        public function getTableList(): array { return ['test_j2commerce_orders', 'test_j2store_orders', 'test_scheduler_tasks']; }
    };    $assert = static function (bool $ok, string $message): void {
        if (!$ok) {
            throw new \RuntimeException($message);
        }
    };
    $remove = static function (string $directory) use (&$remove): void {
        foreach (new \DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }

            $entry->isDir() && !$entry->isLink() ? $remove($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    };

    try {
        $duplicateRuntime = $work . '/another-extension/advansinstaller';
        mkdir($duplicateRuntime, 0700, true);
        copy($support . '/load.php', $duplicateRuntime . '/load.php');
        $class = 'JFormFieldAdvanssystemcheck';
        require $duplicateRuntime . '/load.php';
        $assert($class === 'JFormFieldAdvanssystemcheck', 'Runtime loader overwrote Joomla FormHelper caller scope.');
        $assert(class_exists(\Advans\Installer\V3\InstallerScript::class, false), 'Loading another extension did not reuse the shared runtime.');
        // Mixed bulk update: an older runtime already holds Advans\Installer; this one must still
        // use its own classes, from its own files.
        $assert(class_exists(\Advans\Installer\InstallerScript::class, false), 'The older runtime fixture is not loaded.');

        foreach (['InstallerScript', 'FileGuard', 'Destinations', 'Planner', 'Knowledge', 'Approval', 'State'] as $runtimeClass) {
            $file = (new \ReflectionClass('Advans\\Installer\\V2\\' . $runtimeClass))->getFileName();
            $assert(realpath((string) $file) === realpath($legacyV2 . '/' . $runtimeClass . '.php'), 'The V3 loader replaced the installed V2 ' . $runtimeClass . '.');
        }
        // Bulk update in one request: the first extension's update folder, from which the shared
        // classes were loaded, is deleted before the next extension runs. The next one must read
        // the catalog, the task list and the translations from its own copy.
        $copyRuntime = static function (string $from, string $to) use (&$copyRuntime): void {
            mkdir($to, 0700, true);
            foreach (new \DirectoryIterator($from) as $entry) {
                if (!$entry->isDot()) {
                    $entry->isDir() ? $copyRuntime($entry->getPathname(), $to . '/' . $entry->getFilename())
                        : copy($entry->getPathname(), $to . '/' . $entry->getFilename());
                }
            }
        };
        $firstUpdate = $work . '/tmp/install_first/advansinstaller';
        $nextUpdate = $work . '/tmp/install_next/advansinstaller';
        $copyRuntime($support, $firstUpdate);
        $copyRuntime($support, $nextUpdate);
        // The first copy is an older release of another extension: its entries for the next
        // extension are stale and must give way to the next extension's own copy.
        $staleCatalog = file_get_contents($firstUpdate . '/catalog.php');
        $staleCatalog = str_replace("'element' => 'productcompare'", "'element' => 'stale-productcompare'", $staleCatalog, $staleCount);
        $staleTasks = str_replace("'plg_task_dmarcreports.ingest' => [", "'plg_task_dmarcreports.ingest' => ['stale' => true, ", file_get_contents($firstUpdate . '/tasks.php'), $staleTaskCount);
        $assert($staleCount === 1 && $staleTaskCount === 1, 'The bulk update fixture could not mark the older copy.');
        file_put_contents($firstUpdate . '/catalog.php', $staleCatalog);
        file_put_contents($firstUpdate . '/tasks.php', $staleTasks);
        file_put_contents(dirname($firstUpdate) . '/osmap_j2commerce.xml', '<?xml version="1.0"?><extension type="plugin" group="osmap"><name>PLG_OSMAP_J2COMMERCE</name></extension>');
        file_put_contents(dirname($nextUpdate) . '/plg_j2commerce_productcompare.xml', '<?xml version="1.0"?><extension type="plugin" group="j2commerce"><name>PLG_J2COMMERCE_PRODUCTCOMPARE</name></extension>');
        // A later copy of another, older extension (for example an options page) loaded after it.
        $lateUpdate = $work . '/tmp/install_late/advansinstaller';
        $copyRuntime($firstUpdate, $lateUpdate);
        copy(dirname($firstUpdate) . '/osmap_j2commerce.xml', dirname($lateUpdate) . '/osmap_j2commerce.xml');
        $taskUpdate = $work . '/tmp/install_task/advansinstaller';
        $copyRuntime($support, $taskUpdate);
        file_put_contents(dirname($taskUpdate) . '/dmarcreports.xml', '<?xml version="1.0"?><extension type="plugin" group="task"><name>PLG_TASK_DMARCREPORTS</name></extension>');
        $bulkCode = 'define("_JEXEC", 1); eval("namespace Joomla\\\\CMS\\\\Installer; class InstallerScript {}"); '
            . 'eval("namespace Joomla\\\\CMS; class Factory { public static string \\$language = \'\'; public static function getApplication(): object { return new class { public function getLanguage(): object { return \\$this; } public function load(string \\$extension, string \\$root): bool { Factory::\\$language = \\$root; return true; } }; } }"); '
            . 'require ' . var_export($firstUpdate . '/load.php', true) . '; '
            . '$remove = static function (string $d) use (&$remove): void { foreach (new DirectoryIterator($d) as $e) { if (!$e->isDot()) { $e->isDir() ? $remove($e->getPathname()) : unlink($e->getPathname()); } } rmdir($d); }; '
            . '$remove(' . var_export(dirname($firstUpdate), true) . '); '
            . 'require ' . var_export($nextUpdate . '/load.php', true) . '; '
            . '$check = \\Advans\\Installer\\V3\\SystemCheck::definition("plg_j2commerce_productcompare"); '
            . '$staleTask = isset(\\Advans\\Installer\\V3\\ScheduledTasks::routines("plg_task_dmarcreports")["plg_task_dmarcreports.ingest"]["stale"]); '
            . '\\Advans\\Installer\\V3\\SystemCheck::loadLanguage(); '
            . '$language = \\Joomla\\CMS\\Factory::$language; $nextCopy = ' . var_export($nextUpdate, true) . '; '
            . 'require ' . var_export($taskUpdate . '/load.php', true) . '; '
            . '$ownTask = !isset(\\Advans\\Installer\\V3\\ScheduledTasks::routines("plg_task_dmarcreports")["plg_task_dmarcreports.ingest"]["stale"]); '
            . 'require ' . var_export($lateUpdate . '/load.php', true) . '; '
            . '$kept = \\Advans\\Installer\\V3\\SystemCheck::definition("plg_j2commerce_productcompare")["element"] ?? ""; '
            . 'echo json_encode(["element" => $check["element"] ?? "", "staleTaskBeforeOwner" => $staleTask, "ownTask" => $ownTask, "language" => realpath($language) === realpath($nextCopy), "kept" => $kept]);';
        $bulk = proc_open([PHP_BINARY, '-r', $bulkCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $bulkPipes);
        $bulkOutput = stream_get_contents($bulkPipes[1]) . stream_get_contents($bulkPipes[2]);
        fclose($bulkPipes[1]);
        fclose($bulkPipes[2]);
        $bulkResult = json_decode(trim($bulkOutput), true);
        $assert(proc_close($bulk) === 0 && is_array($bulkResult),
            'A bulk update must not read installer data from an earlier, deleted update folder: ' . trim($bulkOutput));
        $assert($bulkResult['element'] === 'productcompare',
            'The next extension must use its own catalog entry, not the stale one of an earlier copy.');
        $assert($bulkResult['staleTaskBeforeOwner'] === true && $bulkResult['ownTask'] === true,
            'Scheduled tasks of an extension must come from its own copy, other copies only fill gaps.');
        $assert($bulkResult['language'] === true,
            'Installer translations must be loaded from the newest copy that still exists.');
        $assert($bulkResult['kept'] === 'productcompare',
            'A later copy of another extension must not replace the entries of an extension.');
        echo "PASS bulk update: each extension reads its own installer data and translations after the first update folder is deleted\n";

        $source = $work . '/source';
        $destination = JPATH_PLUGINS . '/ajax/joomlaajaxforms';
        $state = JPATH_ADMINISTRATOR . '/advans-installer-state/plg_ajax_joomlaajaxforms';
        mkdir($source, 0700, true);
        mkdir($destination, 0700, true);
        file_put_contents($source . '/payload.php', '<?php echo "new";');
        file_put_contents($source . '/untouched.php', '<?php echo "untouched, new release";');
        file_put_contents($destination . '/payload.php', '<?php echo "changed on this site";');
        file_put_contents($destination . '/untouched.php', '<?php echo "earlier release";');
        // The catalog of earlier releases knows the untouched file, not the changed one.
        \Advans\Installer\V3\State::write($source . '/' . \Advans\Installer\V3\Knowledge::CATALOG, [
            'complete' => true,
            'hashes'   => [
                hash('sha256', '<?php echo "earlier payload";'),
                hash('sha256', '<?php echo "earlier release";'),
            ],
        ]);
        $xml = '<extension type="plugin" group="ajax"><name>PLG_AJAX_JOOMLAAJAXFORMS</name><files><filename>payload.php</filename><filename>untouched.php</filename></files></extension>';
        file_put_contents($source . '/joomlaajaxforms.xml', $xml);
        $parent = new class($source, simplexml_load_string($xml)) {
            public function __construct(private string $source, private \SimpleXMLElement $manifest) {}
            public function getParent(): self { return $this; }
            public function getManifest(): \SimpleXMLElement { return $this->manifest; }
            public function getPath(string $key): string { return $key === 'manifest' ? $this->source . '/joomlaajaxforms.xml' : $this->source; }
        };
        $installer = new class extends \Advans\Installer\V3\InstallerScript {
            /** @var array<string, string> */
            public array $foreign = [];

            protected function guardedFiles(string $type, object $parent): array
            {
                return $this->foreign;
            }

            protected function extensionPostflight($type, $parent)
            {
                return true;
            }
        };
        $install = static function () use ($source, $destination): void {
            foreach (['payload.php', 'untouched.php', 'joomlaajaxforms.xml'] as $name) {
                copy($source . '/' . $name, $destination . '/' . $name);
            }
        };
        $backups = static fn(): array => glob($state . '/backups/*.php') ?: [];
        $messageText = static fn(): string => html_entity_decode(implode("\n", array_column($app->messages, 0)), ENT_QUOTES, 'UTF-8');

        // A second PHP process cannot enter a shared installer lifecycle until the first has
        // completed Joomla's file-copy phase and released its lock.
        $lockRoot = $work . '/concurrent-installer-state';
        $lockProbe = static function (string $root) use ($support): array {
            $code = 'define("_JEXEC", 1); require ' . var_export($support . '/State.php', true) . '; '
                . 'require ' . var_export($support . '/InstallerLock.php', true) . '; '
                . '$handle = \\Advans\\Installer\\V3\\InstallerLock::acquire(' . var_export($root, true) . '); '
                . 'echo is_resource($handle) ? "ACQUIRED" : "LOCKED"; '
                . '\\Advans\\Installer\\V3\\InstallerLock::release($handle);';
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), $output];
        };
        $firstLock = \Advans\Installer\V3\InstallerLock::acquire($lockRoot);
        $assert(is_resource($firstLock), 'The shared installer lock could not be acquired.');
        $nestedLock = \Advans\Installer\V3\InstallerLock::acquire($lockRoot);
        $assert($nestedLock === $firstLock, 'A nested child extension must share the package installer lock.');
        try {
            \Advans\Installer\V3\InstallerLock::release($nestedLock);
            [$lockCode, $lockOutput] = $lockProbe($lockRoot);
            $assert($lockCode === 0 && $lockOutput === 'LOCKED', 'A nested child released the package lock or a concurrent process was not stopped: ' . $lockOutput);
        } finally {
            \Advans\Installer\V3\InstallerLock::release($firstLock);
        }
        [$lockCode, $lockOutput] = $lockProbe($lockRoot);
        $assert($lockCode === 0 && $lockOutput === 'ACQUIRED', 'A later installer could not acquire the released lock.');
        $assert(filesize($lockRoot . '/installer.lock') === 0, 'The installer lock must not retain file content.');
        echo "PASS shared installer lock serializes independent installer processes without storing file bytes\n";

        $recovery = \Advans\Installer\AppointmentsConflict\V2\Guard::class;
        $emptyReviewState = $work . '/appointments-empty-review';
        $previousAttempt = ['id' => 'previous-local-transfer', 'installed' => false, 'rows' => ['retained' => ['existing' => str_repeat('a', 64)]]];
        \Advans\Installer\V3\State::write($emptyReviewState . '/recovery/attempt.php', $previousAttempt);
        $recovery::verifyInstalled([], $emptyReviewState);
        $assert(\Advans\Installer\V3\State::read($emptyReviewState . '/recovery/attempt.php') === $previousAttempt,
            'An update without conflicts must not overwrite an earlier local-transfer recovery attempt.');

        $partialState = $work . '/appointments-partial-install';
        $partialDestination = JPATH_ADMINISTRATOR . '/components/com_appointments/src/partial.php';
        mkdir(dirname($partialDestination), 0700, true);
        $localBytes = '<?php echo "saved on the administrator computer";';
        $incomingBytes = '<?php echo "partially installed package bytes";';
        $existingHash = hash('sha256', $localBytes);
        $incomingHash = hash('sha256', $incomingBytes);
        $rowId = hash('sha256', $partialDestination . "\0" . $existingHash . "\0" . $incomingHash);
        $partialRow = [
            'destination' => $partialDestination,
            'existing'    => $existingHash,
            'incoming'    => $incomingHash,
            'keep'        => true,
            'remove'      => false,
        ];
        \Advans\Installer\V3\State::write($partialState . '/recovery/attempt.php', [
            'id'        => 'partial-install',
            'installed' => false,
            'rows'      => [$rowId => $partialRow],
        ]);
        file_put_contents($partialDestination, $incomingBytes);
        $localUploadDirectory = realpath(sys_get_temp_dir()) . '/appointments-upload-' . bin2hex(random_bytes(6));
        mkdir($localUploadDirectory, 0700);
        $localCopy = $localUploadDirectory . '/appointments-local-copy.php';
        file_put_contents($localCopy, $localBytes);
        $recovery::restoreUpload($partialState, 'partial-install', $rowId, $incomingHash, $localCopy);
        $assert(file_get_contents($partialDestination) === $localBytes,
            'A hash-verified row in a partial installation must remain recoverable before the global install completes.');
        $missingDestination = JPATH_ADMINISTRATOR . '/components/com_appointments/src/missing-recovery.php';
        $missingState = $work . '/appointments-missing-recovery';
        $missingRowId = hash('sha256', $missingDestination . "\0" . $existingHash . "\0" . $incomingHash);
        \Advans\Installer\V3\State::write($missingState . '/recovery/attempt.php', [
            'id' => 'missing-install-file',
            'rows' => [$missingRowId => array_replace($partialRow, ['destination' => $missingDestination])],
        ]);
        $recovery::restoreUpload($missingState, 'missing-install-file', $missingRowId, '', $localCopy);
        $assert(file_get_contents($missingDestination) === $localBytes
            && (glob(dirname($missingDestination) . '/.appointments-recovery-*') ?: []) === [],
            'A hash-verified local copy must atomically restore a removed file and clean its request-scoped staging file.');
        unlink($localCopy);
        rmdir($localUploadDirectory);
        echo "PASS Appointments recovery preserves prior metadata and allows hash-verified partial-install recovery\n";

        // Appointments stops before Joomla copies any unknown owned files.
        $appointmentSource = $work . '/appointments-source';
        $appointmentState = JPATH_ADMINISTRATOR . '/advans-installer-state/com_appointments';
        $componentFile = JPATH_ADMINISTRATOR . '/components/com_appointments/example.php';
        $pluginFile = JPATH_PLUGINS . '/task/appointments/example.php';
        mkdir($appointmentSource . '/plugins/task/appointments', 0700, true);
        mkdir($appointmentSource . '/modules/mod_appointments/src', 0700, true);
        file_put_contents($appointmentSource . '/modules/mod_appointments/mod_appointments.xml',
            '<extension type="module" client="administrator"><name>MOD_APPOINTMENTS</name>'
            . '<files><filename module="mod_appointments">mod_appointments.php</filename><folder>src</folder></files></extension>');
        file_put_contents($appointmentSource . '/modules/mod_appointments/mod_appointments.php', '<?php');
        if (!is_dir(dirname($componentFile))) {
            mkdir(dirname($componentFile), 0700, true);
        }
        if (!is_dir(dirname($pluginFile))) {
            mkdir(dirname($pluginFile), 0700, true);
        }
        file_put_contents($appointmentSource . '/plugins/task/appointments/appointments.xml',
            '<extension type="plugin" group="task"><name>PLG_TASK_APPOINTMENTS</name></extension>');
        $appointmentManifest = simplexml_load_string('<extension type="component"><name>COM_APPOINTMENTS</name></extension>');
        $appointmentOwned = \Advans\Installer\V3\Destinations::owned($appointmentManifest, $appointmentSource);
        $appointmentOwned = \Advans\Installer\V3\Destinations::mergeOwned($appointmentOwned, [
            'prefixes' => [JPATH_ADMINISTRATOR . '/modules/mod_appointments'],
            'files' => [],
            'languages' => ['mod_appointments'],
        ]);
        $appointmentFiles = [];
        foreach ([$componentFile, $pluginFile] as $i => $path) {
            $candidate = $appointmentSource . '/candidate-' . $i;
            file_put_contents($candidate, 'release ' . $i);
            file_put_contents($path, 'unidentified ' . $i);
            $appointmentFiles[$path] = $candidate;
        }
        $appointmentKnowledge = \Advans\Installer\V3\Knowledge::load(
            $appointmentSource . '/missing-catalog.php', $appointmentState . '/installed.php'
        );
        $conflicts = \Advans\Installer\AppointmentsConflict\V2\Guard::inspect(
            $appointmentFiles, $appointmentOwned, $appointmentKnowledge
        );
        $assert(count($conflicts) === 2, 'Unknown component and bundled plugin files must both stop the update.');
        $assert(!is_dir($appointmentState . '/recovery/backups')
            && file_get_contents($componentFile) === 'unidentified 0'
            && file_get_contents($pluginFile) === 'unidentified 1',
            'Appointment conflicts must not create server copies or alter either destination.');
        // A pre-existing approval artifact is left untouched and cannot bypass the current review.
        $legacyApproval = dirname($appointmentState) . '/approved.php';
        \Advans\Installer\V3\State::write($legacyApproval, [
            \Advans\Installer\V3\FileGuard::normalize($componentFile) => [
                'existing' => hash_file('sha256', $componentFile),
                'incoming' => hash_file('sha256', $appointmentFiles[$componentFile]),
            ],
        ]);
        $legacyApprovalHash = hash_file('sha256', $legacyApproval);
        file_put_contents($appointmentFiles[$componentFile], 'different release');
        $retry = \Advans\Installer\AppointmentsConflict\V2\Guard::inspect(
            $appointmentFiles, $appointmentOwned, $appointmentKnowledge
        );
        $assert(count($retry) === 2 && $retry[0]['incoming'] === hash('sha256', 'different release'),
            'Retry must not accept an approval for another incoming hash.');
        $assert(file_get_contents($componentFile) === 'unidentified 0' && file_get_contents($pluginFile) === 'unidentified 1',
            'The conflict guard must not replace either destination.');
        $assert(hash_file('sha256', $legacyApproval) === $legacyApprovalHash,
            'A pre-existing approvals artifact must not be read as authorization or modified.');
        // The normal successful-install ledger records only release bytes actually present.
        copy($appointmentFiles[$componentFile], $componentFile);
        $incoming = \Advans\Installer\V3\FileGuard::compare($appointmentFiles)['incoming'];
        \Advans\Installer\V3\Knowledge::record($appointmentState . '/installed.php', 'fixture', $incoming);
        $record = \Advans\Installer\V3\State::read($appointmentState . '/installed.php');
        $assert(isset($record['files']['administrator/components/com_appointments/example.php'])
            && !isset($record['files']['plugins/task/appointments/example.php']),
            'The ledger must record installed release bytes, not preserved unknown bytes.');
        $appointmentKnowledge = \Advans\Installer\V3\Knowledge::load(
            $appointmentSource . '/missing-catalog.php', $appointmentState . '/installed.php'
        );
        file_put_contents($appointmentFiles[$componentFile], 'later release');
        $retry = \Advans\Installer\AppointmentsConflict\V2\Guard::inspect(
            $appointmentFiles, $appointmentOwned, $appointmentKnowledge, $appointmentState
        );
        $assert(count($retry) === 1 && $retry[0]['existing'] === hash('sha256', 'unidentified 1'),
            'Recorded release bytes must not be treated as unknown on the next update.');

        $recovery = \Advans\Installer\AppointmentsConflict\V2\Guard::class;
        $reviewState = $appointmentState . '/review-tests';
        $reviewSource = $appointmentSource . '/review-staging';
        mkdir($reviewSource, 0700, true);
        $reviewFiles = [];
        foreach ([
            JPATH_ADMINISTRATOR . '/components/com_appointments/src/recovery.php',
            JPATH_PLUGINS . '/task/appointments/src/recovery.php',
            JPATH_ADMINISTRATOR . '/modules/mod_appointments/src/recovery.php',
            JPATH_ADMINISTRATOR . '/components/com_appointments/recovery.xml',
        ] as $i => $path) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            $candidate = $reviewSource . '/review-' . $i . '.php';
            file_put_contents($path, 'unknown recovery ' . $i);
            file_put_contents($candidate, 'release recovery ' . $i);
            $reviewFiles[\Advans\Installer\V3\FileGuard::normalize($path)] = $candidate;
        }
        $rows = $recovery::inspect($reviewFiles, $appointmentOwned, $appointmentKnowledge);
        $review = $recovery::review($reviewState, 'recovery-test', $rows, $reviewFiles);
        $refused = static function (callable $action) use ($assert): void {
            try {
                $action();
            } catch (\RuntimeException) {
                return;
            }
            $assert(false, 'An unsupported or manipulated recovery request must be refused.');
        };
        $eligible = array_filter($review['rows'], static fn(array $row): bool => $row['keep']);
        $metadata = array_diff_key($review['rows'], $eligible);
        $assert(count($eligible) === 3 && count($metadata) === 1,
            'Only extension source, templates, forms, styles and scripts can be downloaded for local recovery.');
        $file = array_key_first($eligible);
        $removalDestination = $review['rows'][$file]['destination'];
        $removalSource = \Advans\Installer\V3\Destinations::operation($appointmentSource, 'Remove obsolete code');
        $assert(!$recovery::canKeep($removalDestination, $removalSource, [$removalDestination => $removalSource]),
            'A removal operation must never be offered for local recovery.');
        $refused(static fn() => $recovery::decide($reviewState, str_repeat('0', 64), $file, 'apply', true));
        $refused(static fn() => $recovery::decide($reviewState, $review['id'], '../configuration.php', 'apply', true));
        $refused(static fn() => $recovery::decide($reviewState, $review['id'], $file, 'apply', true));
        $refused(static fn() => $recovery::decide($reviewState, $review['id'], array_key_first($metadata), 'apply', true));
        $assert(!is_dir($reviewState . '/recovery/backups')
            && !str_contains((string) file_get_contents($reviewState . '/' . $recovery::REVIEW), 'unknown recovery'),
            'A conflict plan must contain paths and hashes only, with no server-side content copy.');
        $releaseHashes = \Advans\Installer\V3\FileGuard::compare($reviewFiles)['incoming'];
        foreach (array_keys($review['rows']) as $rowId) {
            $download = $recovery::download($reviewState, $review['id'], $rowId);
            $assert(hash('sha256', $download['bytes']) === $review['rows'][$rowId]['existing'],
                'The administrator download must match the reviewed local bytes.');
            $recovery::decide($reviewState, $review['id'], $rowId, 'apply', true);
        }
        $approved = $recovery::current($reviewState);
        $recovery::journal($reviewState, $approved);
        foreach ($approved['rows'] as $row) {
            copy($reviewFiles[$row['destination']], $row['destination']);
        }
        $recovery::verifyInstalled($approved, $reviewState);
        \Advans\Installer\V3\Knowledge::record($reviewState . '/installed.php', 'fixture', $releaseHashes);
        $attempt = $recovery::attempt($reviewState);
        $assert(($attempt['installed'] ?? false) === true
            && !str_contains((string) file_get_contents($reviewState . '/recovery/attempt.php'), 'unknown recovery'),
            'The recovery attempt must persist only hashes and paths, never the downloaded file bytes.');
        $previousAttemptHash = hash_file('sha256', $reviewState . '/recovery/attempt.php');
        $recovery::verifyInstalled([], $reviewState);
        $assert(hash_file('sha256', $reviewState . '/recovery/attempt.php') === $previousAttemptHash,
            'A conflict-free update must preserve the previous local-transfer recovery attempt.');
        require_once dirname(__DIR__, 2) . '/com_appointments/recovery/script.php';
        $companionInstaller = new \Com_appointmentsrecoveryInstallerScript();
        $parentChecks = \Joomla\CMS\Installer\InstallerScript::$preflightCalls;
        \Joomla\CMS\Installer\InstallerScript::$acceptPreflight = false;
        $assert($companionInstaller->preflight('install', new \stdClass()) === false
            && \Joomla\CMS\Installer\InstallerScript::$preflightCalls === $parentChecks + 1,
            'The independently installed companion must honor a failed Joomla compatibility preflight.');
        \Joomla\CMS\Installer\InstallerScript::$acceptPreflight = true;

        // A bundled module's obsolete declarations are guarded by the shared destinations of the
        // package's children: a removed declared folder is a removal, a file Joomla keeps is not.
        $moduleSource = $work . '/module-source';
        mkdir($moduleSource . '/src', 0700, true);
        file_put_contents($moduleSource . '/mod_appointments.php', '<?php');
        $moduleXml = '<extension type="module" client="administrator"><name>MOD_APPOINTMENTS</name><files>'
            . '<filename module="mod_appointments">mod_appointments.php</filename><folder>src</folder></files></extension>';
        file_put_contents($moduleSource . '/mod_appointments.xml', $moduleXml);
        $moduleRoot = JPATH_ADMINISTRATOR . '/modules/mod_appointments';
        mkdir($moduleRoot . '/src/obsolete', 0700, true);
        file_put_contents($moduleRoot . '/src/obsolete/local.php', 'unknown obsolete module');
        file_put_contents($moduleRoot . '/src/retained.php', 'unknown retained module');
        file_put_contents($moduleRoot . '/mod_appointments.xml',
            '<extension type="module" client="administrator"><name>MOD_APPOINTMENTS</name><files>'
            . '<folder>src/obsolete</folder><filename>src/retained.php</filename></files></extension>');
        $moduleFiles = \Advans\Installer\V3\Destinations::files(simplexml_load_string($moduleXml), $moduleSource, $moduleSource . '/mod_appointments.xml');
        $obsolete = str_replace('\\', '/', $moduleRoot . '/src/obsolete/local.php');
        $assert(isset($moduleFiles[$obsolete]) && str_contains($moduleFiles[$obsolete], '/.advans-operations/')
            && !isset($moduleFiles[str_replace('\\', '/', $moduleRoot . '/src/retained.php')]),
            'Module plans must guard obsolete declarations, but not a file retained by Joomla under a declared folder.');
        $obsoleteRows = $recovery::inspect([$obsolete => $moduleFiles[$obsolete]], $appointmentOwned, $appointmentKnowledge);
        $obsoleteReview = $recovery::review($reviewState, 'obsolete-module', $obsoleteRows, $moduleFiles);
        $obsoleteId = array_key_first($obsoleteReview['rows']);
        $assert(!$obsoleteReview['rows'][$obsoleteId]['keep'] && $obsoleteReview['rows'][$obsoleteId]['remove'],
            'Obsolete module code must be a removal-only review row and cannot be retained through a server copy.');
        $refused(static fn() => $recovery::decide($reviewState, $obsoleteReview['id'], $obsoleteId, 'apply', true));
        $assert(!is_dir($reviewState . '/recovery/backups')
            && !str_contains((string) file_get_contents($reviewState . '/recovery/review.php'), 'unknown obsolete module'),
            'A removal review must not write or persist old file bytes on the server.');
        unlink($obsolete);
        unlink($moduleRoot . '/src/retained.php');
        unlink($moduleRoot . '/mod_appointments.xml');
        rmdir($moduleRoot . '/src/obsolete');

        // Exercise the real package entry point: its review of every bundled extension stops before
        // the shared installer processing, also when a bundled plugin is the only remaining conflict.
        $packageSource = $work . '/appointments-package';
        $componentChild = $packageSource . '/packages/com_appointments.zip.d';
        $pluginChild = $packageSource . '/packages/plg_task_appointments.zip.d';
        foreach (['en-GB', 'de-DE', 'fr-FR'] as $tag) {
            mkdir($componentChild . '/administrator/language/' . $tag, 0700, true);
            file_put_contents($componentChild . '/administrator/language/' . $tag . '/com_appointments.ini', 'TEST="test"');
        }
        mkdir($pluginChild, 0700, true);
        mkdir($packageSource . '/advansinstaller', 0700, true);
        mkdir($packageSource . '/language/en-GB', 0700, true);
        is_dir(JPATH_SITE . '/language/en-GB') || mkdir(JPATH_SITE . '/language/en-GB', 0700, true);
        is_dir(JPATH_ADMINISTRATOR . '/language/en-GB') || mkdir(JPATH_ADMINISTRATOR . '/language/en-GB', 0700, true);
        copy(dirname(__DIR__, 2) . '/pkg_appointments/language/en-GB/pkg_appointments.ini', JPATH_SITE . '/language/en-GB/pkg_appointments.ini');
        copy(dirname(__DIR__, 2) . '/pkg_appointments/language/en-GB/pkg_appointments.ini', $packageSource . '/language/en-GB/pkg_appointments.ini');
        copy(dirname(__DIR__, 2) . '/com_appointments/administrator/language/en-GB/com_appointments.ini',
            JPATH_ADMINISTRATOR . '/language/en-GB/com_appointments.ini');
        file_put_contents($packageSource . '/advansinstaller/load.php', '<?php');
        file_put_contents($packageSource . '/LICENSE.txt', 'GPL-3.0-or-later');
        copy($appointmentFiles[$componentFile], $componentChild . '/administrator/example.php');
        copy($appointmentFiles[$pluginFile], $pluginChild . '/example.php');
        $componentXml = '<extension type="component"><name>COM_APPOINTMENTS</name><version>9.9.9</version><files/>'
            . '<administration><files folder="administrator"><filename>example.php</filename></files></administration></extension>';
        file_put_contents($componentChild . '/appointments.xml', $componentXml);
        file_put_contents($pluginChild . '/appointments.xml',
            '<extension type="plugin" group="task"><name>PLG_TASK_APPOINTMENTS</name><version>9.9.9</version><files><filename plugin="appointments">example.php</filename></files></extension>');
        $packageXml = '<extension type="package"><name>PKG_APPOINTMENTS</name><packagename>appointments</packagename><version>9.9.9</version>'
            . '<files folder="packages"><file type="component" id="com_appointments">com_appointments.zip</file>'
            . '<file type="plugin" id="appointments" group="task">plg_task_appointments.zip</file></files></extension>';
        file_put_contents($packageSource . '/pkg_appointments.xml', $packageXml);
        $fixtureParent = static fn(string $source, string $xml, string $manifest) => new class($source, simplexml_load_string($xml), $manifest) {
            public function __construct(private string $source, private \SimpleXMLElement $manifest, private string $file) {}
            public function getParent(): self { return $this; }
            public function getManifest(): \SimpleXMLElement { return $this->manifest; }
            public function getPath(string $key): string { return $key === 'manifest' ? $this->source . '/' . $this->file : $this->source; }
        };
        $packageParent = $fixtureParent($packageSource, $packageXml, 'pkg_appointments.xml');
        $packageState = JPATH_ADMINISTRATOR . '/advans-installer-state/pkg_appointments';
        // The package knows the component file it installed; the bundled plugin's file is unknown.
        \Advans\Installer\V3\State::write($packageState . '/installed.php', [
            'version' => 'fixture',
            'files' => ['administrator/components/com_appointments/example.php' => hash_file('sha256', $componentFile)],
        ]);
        require_once dirname(__DIR__, 2) . '/pkg_appointments/script.php';
        require_once dirname(__DIR__, 2) . '/com_appointments/script.php';
        $packageInstaller = new \Pkg_AppointmentsInstallerScript();
        $app->messages = [];
        $assert($packageInstaller->preflight('update', $packageParent) === false
            && str_contains($messageText(), 'PKG_APPOINTMENTS_INSTALL_CONFLICT_TITLE'),
            'The real package installer must pause before Joomla copies files when local changes need review: ' . $messageText());
        $assert(!\Pkg_AppointmentsInstallerScript::installing(), 'A paused package must not let its component install.');
        $app->messages = [];
        $assert($packageInstaller->preflight('update', $packageParent) === false,
            'The Appointments package must stop before Joomla copies files.');
        $assert(str_contains($messageText(), 'plugins/task/appointments/example.php')
            && str_contains($messageText(), hash('sha256', 'unidentified 1'))
            && !str_contains($messageText(), 'components/com_appointments/example.php'),
            'The Appointments package must display the unknown bundled plugin and its hash, and only that file.');
        $assert($packageInstaller->preflight('update', $packageParent) === false,
            'Repeating an Appointments update must not approve unknown files.');

        // The component alone is refused: only the package installs it, with the package's decisions.
        $componentInstaller = new \Com_appointmentsInstallerScript();
        $app->messages = [];
        $assert($componentInstaller->preflight('update', $fixtureParent($componentChild, $componentXml, 'appointments.xml')) === false
            && str_contains($messageText(), 'COM_APPOINTMENTS_INSTALL_PACKAGE_REQUIRED'),
            'The component installed on its own must point to the package and change nothing: ' . $messageText());

        copy($appointmentFiles[$pluginFile], $pluginFile);
        \Advans\Installer\V3\State::write($packageState . '/installed.php', [
            'version' => 'fixture',
            'files' => [
                'administrator/components/com_appointments/example.php' => hash_file('sha256', $componentFile),
                'plugins/task/appointments/example.php' => hash_file('sha256', $pluginFile),
            ],
        ]);
        $changingInstaller = new class($componentFile) extends \Pkg_AppointmentsInstallerScript {
            private int $comparisons = 0;
            public function __construct(private string $file) {}
            protected function guardedFiles(string $type, object $parent): array
            {
                if (++$this->comparisons === 2) {
                    file_put_contents($this->file, 'changed during shared preflight');
                }
                return parent::guardedFiles($type, $parent);
            }
        };
        $assert($changingInstaller->preflight('update', $packageParent) === false,
            'A file becoming unknown during shared preflight must stop the installation.');
        $assert(file_get_contents($componentFile) === 'changed during shared preflight',
            'The second comparison must not replace the changed file.');
        $assert(!\Pkg_AppointmentsInstallerScript::installing(), 'A stopped package must not let its component install.');
        echo "PASS Appointments package: one review over every bundled extension, the component only through the package\n";

        // A pre-existing legacy copy is not read, changed, exported or pruned by the new runtime.
        \Advans\Installer\V3\State::directory($state . '/backups');
        $legacyCopy = $state . '/backups/legacy.php';
        file_put_contents($legacyCopy, 'pre-existing server copy');
        $legacyCopyHash = hash_file('sha256', $legacyCopy);
        $recommendation = JPATH_ADMINISTRATOR . '/advans-installer-state/backup-recommendation.php';
        if (is_file($recommendation)) {
            unlink($recommendation);
        }

        // 1. The recommendation stops the first update; a retry is accepted without creating a copy.
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === false
            && str_contains($messageText(), 'Before you update'),
            'The first update attempt must show the independently-restorable full-site backup recommendation and stop.');
        $assert(file_get_contents($destination . '/payload.php') === '<?php echo "changed on this site";'
            && count($backups()) === 1,
            'The recommendation must stop before changing files or creating server copies.');
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === false
            && str_contains($messageText(), 'plugins/ajax/joomlaajaxforms/payload.php'),
            'An acknowledged update must still stop on modified own files.');
        file_put_contents($destination . '/payload.php', '<?php echo "earlier payload";');
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === true, 'After manually resolving the conflict, the known update must proceed.');
        $assert(file_get_contents($destination . '/payload.php') === '<?php echo "earlier payload";', 'Preflight changed a destination.');
        [$lockCode, $lockOutput] = $lockProbe(JPATH_ADMINISTRATOR . '/advans-installer-state');
        $assert($lockCode === 0 && $lockOutput === 'LOCKED', 'The shared lock must span preflight and Joomla file copying.');
        $install();
        $assert($installer->postflight('update', $parent) === true, 'Successful extension postflight was not preserved.');
        [$lockCode, $lockOutput] = $lockProbe(JPATH_ADMINISTRATOR . '/advans-installer-state');
        $assert($lockCode === 0 && $lockOutput === 'ACQUIRED', 'Postflight must release the shared installer lock.');
        $assert(count($backups()) === 1 && hash_file('sha256', $legacyCopy) === $legacyCopyHash,
            'The update must preserve pre-existing server copies and create no new ones.');
        $record = \Advans\Installer\V3\State::read($state . '/' . \Advans\Installer\V3\Knowledge::RECORD);
        $assert(($record['files']['plugins/ajax/joomlaajaxforms/payload.php'] ?? '') === hash('sha256', '<?php echo "new";'), 'The record lacks a written file.');

        // 2. The record makes the next update recognise the files this installation wrote.
        file_put_contents($source . '/payload.php', '<?php echo "newer";');
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === true, 'An update over recorded files must not stop.');
        $assert(count($backups()) === 1 && hash_file('sha256', $legacyCopy) === $legacyCopyHash,
            'A later update must not create, change or prune server copies.');
        $install();
        $installer->postflight('update', $parent);
        $assert(!str_contains($messageText(), 'payload.php'), 'An untouched file must not be reported.');

        // 3. A foreign file without a safe automatic choice pauses the installation, with a plain explanation.
        $foreign = JPATH_ROOT . '/media/other_extension/other.php';
        mkdir(dirname($foreign), 0700, true);
        file_put_contents($foreign, '<?php echo "other extension";');
        file_put_contents($source . '/foreign-incoming.php', '<?php echo "ours";');
        $installer->foreign = [$foreign => $source . '/foreign-incoming.php'];
        $app->tag = 'de-DE';
        \Advans\Installer\V3\SystemCheck::loadLanguage();
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === false, 'An unclassified foreign file must pause the installation.');
        $assert(file_get_contents($foreign) === '<?php echo "other extension";', 'The pause changed the foreign file.');
        $paused = $messageText();
        $assert(str_contains($paused, 'Es wurde nichts verändert') && str_contains($paused, 'media/other_extension/other.php'), 'The pause must explain in the site language which file is affected.');
        $assert(str_contains($paused, hash('sha256', '<?php echo "other extension";'))
            && str_contains($paused, hash('sha256', '<?php echo "ours";')),
            'The pause must show current and incoming hashes without an approval bypass.');
        $app->tag = 'en-GB';
        \Advans\Installer\V3\SystemCheck::loadLanguage();
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === false, 'Repeating an update must not bypass an unresolved conflict.');
        copy($source . '/foreign-incoming.php', $foreign);
        $assert($installer->preflight('update', $parent) === true, 'An already-resolved file matching the package must be accepted.');
        $install();
        $installer->postflight('update', $parent);
        $assert(count($backups()) === 1 && hash_file('sha256', $legacyCopy) === $legacyCopyHash,
            'Resolving a conflict must not create or prune server copies.');
        $installer->foreign = [];

        // 4. An unknown local edit stops the installation; no server copy is created.
        file_put_contents($destination . '/payload.php', '<?php echo "changed again";');
        $app->messages = [];
        $assert($installer->preflight('update', $parent) === false, 'An unknown local edit must stop the installation.');
        $assert(str_contains($messageText(), 'plugins/ajax/joomlaajaxforms/payload.php')
            && str_contains($messageText(), hash('sha256', '<?php echo "changed again";')),
            'The pause must identify the local file and its current hash.');
        $assert(file_get_contents($destination . '/payload.php') === '<?php echo "changed again";'
            && count($backups()) === 1,
            'A conflict pause must leave the edited file and pre-existing server copy untouched.');
        file_put_contents($destination . '/payload.php', '<?php echo "newer";');

        foreach (['en-GB', 'de-DE', 'fr-FR'] as $tag) {
            $app->tag = $tag;
            $app->messages = [];
            $assert($installer->preflight('update', $parent) === true, 'Untouched update must not stop.');
            $assert($installer->postflight('install', $parent) === true, 'Successful extension postflight was not preserved.');
            $html = (string) (array_values(array_filter(array_column($app->messages, 0), static fn(string $message): bool => str_contains($message, 'advans-system-check')))[0] ?? '');
            $strings = \Joomla\CMS\Language\Text::$strings;

            foreach (['ADVANS_CHECK_PASSED', 'ADVANS_CHECK_BLOCKERS', 'ADVANS_CHECK_WARNINGS', 'ADVANS_CHECK_REPEAT'] as $key) {
                $assert(str_contains(html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $strings[$key]), 'Missing translated section: ' . $tag . ' ' . $key);
            }

            $assert(!str_contains($html, 'ADVANS_CHECK_'), 'Untranslated shared key in live report.');
            $assert(str_contains($html, 'extension_id=1'), 'Report does not link to the repeatable plugin check.');
            $document = new \DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $section = $document->getElementsByTagName('section')->item(0);
            $assert($section !== null && $section->getAttribute('style') === 'min-width:0;max-width:100%;overflow-wrap:anywhere', 'Shared report must wrap long function names within narrow administrator panels.');
        }

        \Joomla\CMS\Factory::$db->enabled = false;
        $disabled = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        \Joomla\CMS\Factory::$db->enabled = true;
        $enabled = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        $assert(count($disabled['warnings']) === count($enabled['warnings']) + 1, 'Repeating the check did not refresh actual plugin state.');
        $assert($enabled['blockers'] === [], 'Available platform was reported blocked.');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_HTTPS_UNKNOWN'), array_column($enabled['warnings'], 1), true), 'CLI transport was incorrectly treated as verified.');
        $app->cli = false;
        $insecure = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_HTTPS_INSECURE'), array_column($insecure['warnings'], 1), true), 'HTTP request was not reported insecure.');
        \Joomla\CMS\Uri\Uri::$scheme = 'https';
        $secure = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_HTTPS_CURRENT'), array_column($secure['passed'], 1), true), 'HTTPS administrator request was not recognized.');
        $rewrite = "RewriteCond %{QUERY_STRING} ^option=com_ [NC]\nRewriteRule ^index\\.php$ / [R=301,L]\n";
        file_put_contents(JPATH_ROOT . '/.htaccess', $rewrite);
        $blocked = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_BLOCKED'), array_column($blocked['warnings'], 1), true), 'Blocking option rewrite was not reported.');
        $assert(file_get_contents(JPATH_ROOT . '/.htaccess') === $rewrite, 'Routing check modified existing server configuration.');
        $allowlisted = "RewriteCond %{QUERY_STRING} !^option=com_ajax [NC]\n" . $rewrite;
        file_put_contents(JPATH_ROOT . '/.htaccess', $allowlisted);
        $safe = \Advans\Installer\V3\SystemCheck::results('plg_ajax_joomlaajaxforms');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_UNVERIFIED'), array_column($safe['warnings'], 1), true), 'Allowlisted routes were blocked or incorrectly reported as HTTP-verified.');
        $routing = new \Advans\Installer\V3\RoutingCheck();
        $assert($routing->analyse("RewriteRule ^component/(.*)$ / [R=301,L]") === ['component'], 'Component route blocking was missed.');
        $assert($routing->analyse("RewriteCond %{QUERY_STRING} !plugin= [NC]\nRewriteRule ^component/(.*)$ / [R=301,L]") === [], 'Plugin exclusion was ignored.');
        $assert($routing->analyse("RewriteCond %{QUERY_STRING} !plugin= [NC,OR]\nRewriteCond %{REQUEST_URI} ^/component/\nRewriteRule ^component/(.*)$ / [R=301,L]") === ['component'], 'OR group bypass was missed.');
        $assert($routing->analyse("RewriteCond %{HTTPS} off\nRewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]") === [], 'Generic HTTPS redirection was treated as component blocking.');
        $assert($routing->analyse($rewrite, 'com_appointments') === ['option'], 'Non-AJAX component option routes were not checked.');
        foreach ([
            "RewriteCond %{QUERY_STRING} ^option=com_ajax [NC]\n",
            "RewriteCond %{QUERY_STRING} plugin=j2commercePrivacy [NC]\nRewriteCond %{QUERY_STRING} group=privacy [NC]\nRewriteCond %{QUERY_STRING} task=confirmRequest [NC]\n",
            "RewriteCond %{QUERY_STRING} plugin=j2commercePrivacy [NC]\nRewriteCond %{QUERY_STRING} group=privacy [NC]\nRewriteCond %{QUERY_STRING} task=deleteAddress [NC]\n",
        ] as $privacyConditions) {
            $privacyRule = $privacyConditions . "RewriteRule ^index\\.php$ - [F,L]\n";
            file_put_contents(JPATH_ROOT . '/.htaccess', $privacyRule);
            $privacy = \Advans\Installer\V3\SystemCheck::results('plg_privacy_j2commerce');
            $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_BLOCKED'), array_column($privacy['warnings'], 1), true), 'Privacy AJAX endpoint blocking was missed.');
            file_put_contents(JPATH_ROOT . '/.htaccess', "RewriteCond %{QUERY_STRING} !group=privacy [NC]\n" . $privacyRule);
            $privacy = \Advans\Installer\V3\SystemCheck::results('plg_privacy_j2commerce');
            $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_UNVERIFIED'), array_column($privacy['warnings'], 1), true), 'Privacy AJAX route exclusion was ignored.');
        }
        foreach (['format=html', 'format=json&task=capabilities'] as $parameters) {
            $conditions = "RewriteCond %{QUERY_STRING} plugin=privacyrequests [NC]\nRewriteCond %{QUERY_STRING} group=system [NC]\nRewriteCond %{QUERY_STRING} " . $parameters . " [NC]\n";
            $rule = $conditions . "RewriteRule ^index\\.php$ - [F,L]\n";
            file_put_contents(JPATH_ROOT . '/.htaccess', $rule);
            $privacy = \Advans\Installer\V3\SystemCheck::results('plg_system_privacyrequests');
            $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_BLOCKED'), array_column($privacy['warnings'], 1), true), 'Generic privacy form/capability route blocking was missed.');
            file_put_contents(JPATH_ROOT . '/.htaccess', "RewriteCond %{QUERY_STRING} !plugin=privacyrequests [NC]\n" . $rule);
            $privacy = \Advans\Installer\V3\SystemCheck::results('plg_system_privacyrequests');
            $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_UNVERIFIED'), array_column($privacy['warnings'], 1), true), 'Generic privacy route exclusion was ignored.');
        }
        file_put_contents(JPATH_ROOT . '/.htaccess', "RewriteCond %{QUERY_STRING} plugin=joomlaajaxforms [NC]\nRewriteRule ^index\\.php$ - [F,L]\n");
        $privacy = \Advans\Installer\V3\SystemCheck::results('plg_system_privacyrequests');
        $assert(in_array(\Joomla\CMS\Language\Text::_('ADVANS_CHECK_ROUTING_UNVERIFIED'), array_column($privacy['warnings'], 1), true), 'Generic privacy check incorrectly targeted another AJAX plugin.');
        $mixedShops = \Advans\Installer\V3\SystemCheck::results('plg_osmap_j2commerce');
        $shopRows = array_values(array_filter($mixedShops['passed'], static fn(array $row): bool => $row[0] === \Joomla\CMS\Language\Text::_('ADVANS_CHECK_SHOP')));
        $assert(count($shopRows) === 1 && $shopRows[0][1] === 'com_j2commerce, com_j2store', 'Mixed-shop check hid an enabled shop or implied a shared routing priority.');
        $productSource = $work . '/product-source';
        $canonical = JPATH_PLUGINS . '/j2commerce/productcompare';
        $mirror = JPATH_PLUGINS . '/j2store/productcompare';
        foreach ([$productSource, $canonical, $mirror] as $directory) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($productSource . '/payload.php', '<?php echo "incoming";');
        file_put_contents($canonical . '/custom.php', '<?php echo "canonical custom";');
        file_put_contents($mirror . '/custom.php', '<?php echo "mirror custom";');
        $productXml = '<extension type="plugin" group="j2commerce"><name>plg_j2commerce_productcompare</name><files><filename plugin="productcompare">payload.php</filename></files></extension>';
        $productManifest = $productSource . '/plg_j2commerce_productcompare.xml';
        file_put_contents($productManifest, $productXml);
        file_put_contents($canonical . '/productcompare.xml', '<foreign/>');
        $productFiles = \Advans\Installer\V3\Destinations::files(simplexml_load_string($productXml), $productSource, $productManifest);
        $productOwned = \Advans\Installer\V3\Destinations::owned(simplexml_load_string($productXml), $productSource);
        $assert(\Advans\Installer\V3\Destinations::isOwned($canonical . '/productcompare.xml', $productOwned), 'The options manifest lies in the plugin folder and is its own file.');
        $assert(!\Advans\Installer\V3\Destinations::isOwned($mirror . '/payload.php', $productOwned), 'The Joomla 5 mirror lies in J2Store\'s plugin group and is foreign territory.');
        $assert(\Advans\Installer\V3\Destinations::isOwned(JPATH_ADMINISTRATOR . '/language/en-GB/plg_j2commerce_productcompare.ini', $productOwned), 'The plugin language file is its own file.');
        $assert(!\Advans\Installer\V3\Destinations::isOwned(JPATH_ADMINISTRATOR . '/language/en-GB/plg_j2store_other.ini', $productOwned), 'Another extension\'s language file is foreign.');
        require dirname(__DIR__, 2) . '/j2commerce/plg_j2commerce_productcompare/script.php';
        $decide = new \ReflectionMethod(\PlgJ2commerceProductcompareInstallerScript::class, 'foreignDecision');
        $mirrorPayload = \Advans\Installer\V3\FileGuard::normalize($mirror . '/payload.php');
        $mirrorTarget = str_replace('\\', '/', $mirror . '/payload.php');
        file_put_contents($mirrorPayload, '<?php echo "unknown prior file";');
        $productInstaller = new \PlgJ2commerceProductcompareInstallerScript();
        $mirrorComparison = \Advans\Installer\V3\FileGuard::compare([$mirrorPayload => $productFiles[$mirrorTarget]]);
        $mirrorPlan = \Advans\Installer\V3\Planner::plan(
            $mirrorComparison['differing'],
            [],
            static fn(): bool => false,
            static fn(string $destination, string $existing, bool $known): string => $decide->invoke($productInstaller, $destination, $existing, $known),
            \Advans\Installer\V3\Knowledge::load($work . '/missing-catalog.php', $work . '/missing-record.php')
        );
        $assert(count($mirrorPlan['halts']) === 1 && file_get_contents($mirrorPayload) === '<?php echo "unknown prior file";',
            'A clean install must pause on an unknown pre-existing Product Compare mirror file without changing it.');
        file_put_contents($mirror . '/other.xml', '<extension type="plugin" group="j2store"><name>plg_j2store_other</name></extension>');
        $assert($decide->invoke($productInstaller, $mirrorPayload, str_repeat('0', 64), false) === \Advans\Installer\V3\Planner::SKIP,
            'A mirror folder owned by another extension must be left untouched.');
        unlink($mirror . '/other.xml');
        unlink($mirrorPayload);

        require dirname(__DIR__, 2) . '/j2commerce/plg_osmap_j2commerce/script.php';
        $factory = JPATH_ADMINISTRATOR . '/components/com_osmap/library/Alledia/OSMap/Factory.php';
        $factorySource = "<?php\nreturn Table::getInstance(\$tableName, \$prefix);\n";
        $factoryReplacement = "<?php\nreturn Table::getInstance(\$tableName, \$prefix) ?: null;\n";
        mkdir(dirname($factory), 0700, true);
        file_put_contents($factory, $factorySource);
        $osmapInstaller = new \PlgosmapJ2commerceInstallerScript();
        $sourceParent = new class($productSource) {
            public function __construct(private string $source) {}
            public function getParent(): self { return $this; }
            public function getPath(string $key): string { return $this->source; }
        };
        $guardedFiles = new \ReflectionMethod(\PlgosmapJ2commerceInstallerScript::class, 'guardedFiles');
        $factoryFiles = $guardedFiles->invoke($osmapInstaller, 'install', $sourceParent);
        $factoryComparison = \Advans\Installer\V3\FileGuard::compare($factoryFiles);
        $osmapDecision = new \ReflectionMethod(\PlgosmapJ2commerceInstallerScript::class, 'foreignDecision');
        $factoryPlan = \Advans\Installer\V3\Planner::plan(
            $factoryComparison['differing'],
            [],
            static fn(): bool => false,
            static fn(string $destination, string $existing, bool $known): string => $osmapDecision->invoke($osmapInstaller, $destination, $existing, $known),
            \Advans\Installer\V3\Knowledge::load($work . '/missing-catalog.php', $work . '/missing-record.php')
        );
        $assert(count($factoryPlan['halts']) === 1 && file_get_contents($factory) === $factorySource
            && file_get_contents((string) $factoryFiles[$factory]) === $factoryReplacement,
            'A clean install must pause before changing an existing OSMap Factory.php file.');

        require dirname(__DIR__, 2) . '/j2commerce/plg_privacy_j2commerce/script.php';
        $override = JPATH_SITE . '/templates/example/html/com_j2commerce/checkout/default_shipping_payment.php';
        $overrideBytes = (string) file_get_contents(dirname(__DIR__, 2) . '/j2commerce/plg_privacy_j2commerce/tests/scripts/fixture-checkout-override-1.5.5.php');
        mkdir(dirname($override), 0700, true);
        file_put_contents($override, $overrideBytes);
        $privacyInstaller = new \Plgprivacyj2commerceInstallerScript();
        $privacyDecision = new \ReflectionMethod(\Plgprivacyj2commerceInstallerScript::class, 'foreignDecision');
        $removeCandidate = \Advans\Installer\V3\Destinations::operation($productSource, 'Remove obsolete checkout override after manual review');
        $overrideComparison = \Advans\Installer\V3\FileGuard::compare([$override => $removeCandidate]);
        $overridePlan = \Advans\Installer\V3\Planner::plan(
            $overrideComparison['differing'],
            [hash_file('sha256', $removeCandidate) => \Advans\Installer\V3\State::read($removeCandidate)['operation']],
            static fn(): bool => false,
            static fn(string $destination, string $existing, bool $known): string => $privacyDecision->invoke($privacyInstaller, $destination, $existing, $known),
            \Advans\Installer\V3\Knowledge::load($work . '/missing-catalog.php', $work . '/missing-record.php')
        );
        $assert(count($overridePlan['halts']) === 1 && file_get_contents($override) === $overrideBytes,
            'A clean install must pause on an earlier supported Privacy checkout override without renaming or deleting it.');
        $assert(!is_dir($work . '/site/administrator/advans-installer-state/backup'),
            'Special-operation conflict planning must not create server-side file copies.');

        $optionsInstaller = new \ReflectionMethod(\PlgJ2commerceProductcompareInstallerScript::class, 'installOptionsManifest');
        $optionsParent = new class($productManifest) {
            public function __construct(private string $manifest) {}
            public function getParent(): self { return $this; }
            public function getPath(string $key): string { return $this->manifest; }
        };
        $optionsInstaller->invoke(new \PlgJ2commerceProductcompareInstallerScript(), $optionsParent);
        $assert(file_get_contents($canonical . '/productcompare.xml') === $productXml, 'Plugin options manifest was not installed with its element name.');
        $copyMirror = new \ReflectionMethod(\PlgJ2commerceProductcompareInstallerScript::class, 'copyMirrorFiles');
        $copyMirror->invoke(new \PlgJ2commerceProductcompareInstallerScript(), $productFiles, $mirror);
        $assert(file_get_contents($mirror . '/payload.php') === '<?php echo "incoming";', 'Incoming mirrored payload was not copied.');
        $assert(file_get_contents($mirror . '/productcompare.xml') === $productXml, 'Joomla 5 mirror lacks the element-named options manifest.');
        $assert(file_get_contents($mirror . '/custom.php') === '<?php echo "mirror custom";', 'An unlisted canonical file overwrote a mirror customization.');
        $legacyCopy = new \ReflectionMethod(\PlgJ2commerceProductcompareInstallerScript::class, 'copyLegacyTree');
        $legacyCopy->invoke(new \PlgJ2commerceProductcompareInstallerScript(), $canonical, $work . '/legacy-copy');
        $assert(file_get_contents($work . '/legacy-copy/custom.php') === '<?php echo "canonical custom";', 'Legacy uninstall copy helper did not preserve the old plugin files.');
        if (PHP_OS_FAMILY !== 'Windows') {
            $remove($mirror);
            $assert(symlink($canonical, $mirror), 'Could not create the disposable legacy mirror symlink.');
            (new \PlgJ2commerceProductcompareInstallerScript())->uninstall(null);
            $assert(!is_link($mirror) && is_file($mirror . '/custom.php'), 'Legacy symlink uninstall did not prepare a real directory for Joomla.');
            $assert(is_file($canonical . '/custom.php'), 'Legacy symlink preparation removed its original target.');
        }
        // 6. Scheduled tasks: a missing required task is created switched on and reported, an
        //    existing one is never changed or duplicated, one switched off on purpose is reported,
        //    an extension without required tasks says nothing.
        $tasks = \Advans\Installer\V3\ScheduledTasks::class;
        $handled = new \ReflectionProperty($tasks, 'handled');
        $db = \Joomla\CMS\Factory::$db;
        $reset = static function () use ($handled, $app): void {
            $handled->setValue(null, []);
            $app->messages = [];
            $app->saved = [];
        };
        $app->tag = 'en-GB';
        \Advans\Installer\V3\SystemCheck::loadLanguage();
        $strings = \Joomla\CMS\Language\Text::$strings;
        $text = static fn(): string => html_entity_decode(implode("\n", array_column($app->messages, 0)), ENT_QUOTES, 'UTF-8');
        $repository = dirname(__DIR__, 2);

        foreach ([
            'task/j2commerceprivacy/forms/autocleanup.xml' => '/j2commerce/plg_privacy_j2commerce/plugins/task/j2commerceprivacy/forms/autocleanup.xml',
            'task/appointments/forms/batch.xml'            => '/com_appointments/plugins/task/appointments/forms/batch.xml',
        ] as $target => $form) {
            mkdir(dirname(JPATH_PLUGINS . '/' . $target), 0700, true);
            copy($repository . $form, JPATH_PLUGINS . '/' . $target);
        }

        $db->extensions = [
            'plugin:task:j2commerceprivacy' => ['enabled' => 1, 'params' => '{}'],
            'plugin:privacy:j2commerce'     => ['enabled' => 0, 'params' => '{"retention_years":"7","fiscal_year_end":"06-30","anonymize_orders":"0","delete_addresses":"0"}'],
            'component::com_scheduler'      => ['enabled' => 1, 'params' => '{}'],
            'plugin:system:schedulerunner'  => ['enabled' => 1, 'params' => '{}'],
        ];
        $routine = 'plg_task_j2commerceprivacy.autocleanup';

        // A missing task uses its own cleanup defaults; only retention settings come from the parent.
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert(count($app->saved) === 1 && $app->saved[0]['type'] === $routine && $app->saved[0]['state'] === 1, 'A missing required task must be created once, switched on.');
        $rules = $app->saved[0]['execution_rules'];
        $assert($rules['rule-type'] === 'interval-days' && $rules['interval-days'] === 1 && $rules['exec-time'] === '02:15' && $rules['exec-day'] === gmdate('d'), 'The anonymisation task must run every day at 02:15 UTC.');
        $assert($app->saved[0]['params'] === ['retention_years' => 7, 'fiscal_year_end' => '06-30', 'anonymize_orders' => 1, 'delete_addresses' => 1], 'The task must retain its own cleanup defaults and inherit only the plugin retention settings: ' . json_encode($app->saved[0]['params']));
        $assert($app->saved[0]['title'] === 'PLG_TASK_J2COMMERCEPRIVACY_TASK_AUTOCLEANUP_TITLE' && $app->saved[0]['created_by'] === 42, 'The task must carry the routine title and its creator.');
        $assert(count($app->messages) === 2 && $app->messages[0][1] === 'message', 'The created task and an unproven Lazy Scheduler trigger must be reported.');
        $assert(str_contains($text(), 'was missing. The installation created it and switched it on: it runs every day at 02:15 UTC. It anonymises shop orders')
            && str_contains($text(), 'Retention period: 7 years after the end of the fiscal year on 06-30'), 'The report must name the schedule, the purpose and the settings: ' . $text());
        $passed = array_column(\Advans\Installer\V3\SystemCheck::results('pkg_privacy_j2commerce')['passed'], 1);
        $assert(in_array($strings['ADVANS_CHECK_TASK_NOT_RUN'], $passed, true), 'The system check must list the switched-on task that has not run yet.');

        // Update with the task switched on: nothing saved, nothing said.
        $reset();
        $before = $db->tasks;
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert($app->saved === [] && $db->tasks === $before && count($app->messages) === 1 && str_contains($text(), 'Lazy Scheduler'), 'An existing switched-on task must stay unchanged and the unproven trigger must be reported.');

        // Switched off or trashed on purpose: unchanged, reported with the way to switch it on, a blocker in the system check.
        foreach ([0, -2] as $state) {
            $db->tasks[$routine] = [['id' => 5, 'state' => $state, 'last_execution' => '2026-01-01 02:15:00', 'last_exit_code' => 0, 'times_executed' => 3]];
            $before = $db->tasks;
            $reset();
            $tasks::ensure('pkg_privacy_j2commerce');
            $assert($app->saved === [] && $db->tasks === $before, 'A task switched off on purpose must not be changed or duplicated.');
            $assert(count($app->messages) === 2 && str_contains($text(), 'is switched off or in the trash')
                && str_contains($text(), 'System → Manage → Scheduled Tasks') && str_contains($text(), 'Lazy Scheduler'), 'A switched-off required task must be reported with the menu path and the trigger warning.');
            $blockers = array_column(\Advans\Installer\V3\SystemCheck::results('pkg_privacy_j2commerce')['blockers'], 1);
            $assert(in_array($strings['ADVANS_CHECK_TASK_OFF'], $blockers, true), 'The system check must report a switched-off required task as a blocker.');
        }

        // One report per request: the package and its children check the same routine.
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $count = count($app->messages);
        $tasks::ensure('plg_task_j2commerceprivacy');
        $assert($count === 2 && count($app->messages) === 2, 'A routine and its trigger must be reported once per request.');

        // Extensions without required tasks: no message, nothing created.
        foreach (['plg_ajax_joomlaajaxforms', 'plg_system_privacyrequests', 'com_j2store_cleanup', 'com_appointments', 'plg_privacy_j2commerce'] as $id) {
            $reset();
            $tasks::ensure($id);
            $assert($app->messages === [] && $app->saved === [], 'An extension without required tasks must say nothing: ' . $id);
        }

        // Classification: reminders while offsets are set, retention always, Close never by the shared runtime,
        // internet calendar routines only while the internet calendars are switched on.
        $db->extensions['plugin:task:appointments'] = ['enabled' => 1, 'params' => '{}'];
        $created = static function (string $params) use ($db, $reset, $tasks, $app): array {
            $db->tasks = [];
            $db->extensions['component::com_appointments'] = ['enabled' => 1, 'params' => $params];
            $reset();
            $tasks::ensure('pkg_appointments');

            return array_column($app->saved, 'type');
        };
        $assert($created('{}') === ['plg_task_appointments.reminders', 'plg_task_appointments.retention', 'plg_task_appointments.teamretention'], 'Defaults: reminders, retention and calendar upkeep retention are required.');
        $assert($app->saved[0]['params'] === ['batch_size' => 100] && $app->saved[0]['execution_rules']['interval-minutes'] === 5, 'Reminders: every five minutes, batch size 100.');
        $assert($created('{"reminder_offsets":" , ","teamcal_enabled":"1"}') === ['plg_task_appointments.retention', 'plg_task_appointments.teamcleanup',
            'plg_task_appointments.teamlog', 'plg_task_appointments.teaminvitations', 'plg_task_appointments.teamretention'], 'Without offsets no reminders; internet calendars on need their four tasks.');

        // Joomla's Scheduler cannot start tasks: reported once; a recent run proves it does.
        $db->tasks = [$routine => [['id' => 5, 'state' => 1, 'last_execution' => gmdate('Y-m-d H:i:s', time() - 3600), 'last_exit_code' => 0, 'times_executed' => 9]]];
        $db->extensions['plugin:system:schedulerunner']['enabled'] = 0;
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert($app->messages === [], 'A run within two days proves that the Scheduler starts tasks.');
        $db->tasks[$routine][0]['last_execution'] = '2026-01-01 02:15:00';
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert(count($app->messages) === 1 && $app->messages[0][1] === 'warning' && str_contains($text(), 'System - Schedule Runner'), 'A Scheduler without trigger must be reported.');
        $db->extensions['plugin:system:schedulerunner']['enabled'] = 1;
        $db->extensions['component::com_scheduler']['params'] = '{"lazy_scheduler":{"enabled":0},"webcron":{"enabled":0}}';
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert(str_contains($text(), 'Neither the Lazy Scheduler nor Web Cron'), 'A Scheduler started only by a server cron job must be reported.');
        $db->extensions['component::com_scheduler']['params'] = '{"lazy_scheduler":{"enabled":1},"webcron":{"enabled":0}}';
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert(count($app->messages) === 1 && $app->messages[0][1] === 'message' && str_contains($text(), 'started by visits'), 'Configured Lazy Scheduler is informational until a real recent run proves it.');

        // Duplicate routines: report the task that actually ran, not the lowest-ID duplicate.
        $db->tasks[$routine] = [
            ['id' => 3, 'state' => 1, 'last_execution' => null, 'last_exit_code' => 0, 'times_executed' => 0],
            ['id' => 7, 'state' => 1, 'last_execution' => gmdate('Y-m-d H:i:s', time() - 3600), 'last_exit_code' => 0, 'times_executed' => 4],
        ];
        $inspected = \Advans\Installer\V3\ScheduledTasks::inspect('pkg_privacy_j2commerce');
        $routineRow = array_values(array_filter($inspected, static fn(array $row): bool => $row['routine'] === $routine))[0] ?? null;
        $assert($routineRow !== null && (int) ($routineRow['task']['id'] ?? 0) === 7, 'Duplicate enabled tasks must prefer the task with the most recent execution.');

        // Task plugin missing: nothing can be created, the report says why.
        unset($db->extensions['plugin:task:j2commerceprivacy']);
        $db->tasks = [];
        $reset();
        $tasks::ensure('pkg_privacy_j2commerce');
        $assert($app->saved === [] && str_contains($text(), 'cannot be created, because its task plugin is not installed'), 'A missing task plugin must be reported.');
        $db->extensions = [];
        $db->tasks = [];

        foreach (['de-DE', 'fr-FR'] as $tag) {
            $app->tag = $tag;
            \Advans\Installer\V3\SystemCheck::loadLanguage();
            $assert(\Advans\Installer\V3\ScheduledTasks::schedule(['rule-type' => 'interval-days', 'interval-days' => 1, 'exec-time' => '02:15']) !== 'ADVANS_TASKS_DAILY_AT', 'Untranslated schedule in ' . $tag);
        }

        $app->tag = 'en-GB';
        \Advans\Installer\V3\SystemCheck::loadLanguage();
        echo "PASS scheduled tasks: missing required task created switched on and reported, existing task unchanged, switched-off task reported, no message without required tasks, Scheduler trigger checked\n";
        // Package handoff: a retried package attempt keeps what the earlier attempt decided for its children.
        $firstChanges = [['destination' => '/site/plugins/task/x/x.xml', 'existing' => str_repeat('a', 64), 'incoming' => str_repeat('b', 64)]];
        $handoff = \Advans\Installer\V3\InstallerScript::decisions([], $firstChanges);
        $planner = \Advans\Installer\V3\Planner::class;
        $retry = $planner::plan(
            ['/site/plugins/task/x/x.xml' => ['existing' => str_repeat('a', 64), 'incoming' => str_repeat('b', 64)]],
            [], static fn(): bool => true, static fn(): string => $planner::REPLACE,
            \Advans\Installer\V3\Knowledge::load($work . '/none.php', $work . '/none.php'), $handoff
        );
        $assert($retry['changes'] === [] && $retry['halts'] === [], 'The planner skips what an earlier attempt decided.');
        $assert(\Advans\Installer\V3\InstallerScript::decisions($handoff, $retry['changes']) === $handoff,
            'A retried package attempt must keep the decisions of the earlier attempt for its bundled extensions.');
        $more = \Advans\Installer\V3\InstallerScript::decisions($handoff, [['destination' => '/site/y.xml', 'existing' => str_repeat('c', 64), 'incoming' => str_repeat('d', 64)]]);
        $assert(count($more) === 2 && isset($more['/site/plugins/task/x/x.xml'], $more['/site/y.xml']), 'New decisions are added to the earlier ones.');

        // OSMap compatibility patch: a known stock file is adjusted by the software, anything else pauses.
        require_once dirname(__DIR__, 2) . '/j2commerce/plg_osmap_j2commerce/script.php';
        $osmap = new class extends \PlgosmapJ2commerceInstallerScript {
            public function decide(string $destination, string $hash): string
            {
                return $this->foreignDecision($destination, $hash, false);
            }

            protected function stockFactoryHashes(): array
            {
                return ['stock' . str_repeat('0', 59) => 'test release'];
            }
        };
        $factoryFile = \Advans\Installer\V3\FileGuard::normalize(JPATH_ADMINISTRATOR . '/components/com_osmap/library/Alledia/OSMap/Factory.php');
        $assert($osmap->decide($factoryFile, 'stock' . str_repeat('0', 59)) === \Advans\Installer\V3\Planner::ADJUST,
            'A known stock OSMap Factory.php must be adjusted without a step for the site owner.');
        $assert($osmap->decide($factoryFile, str_repeat('f', 64)) === \Advans\Installer\V3\Planner::HALT,
            'An unknown or locally modified OSMap Factory.php must pause the installation.');
        $stockPlan = \Advans\Installer\V3\Planner::plan(
            [$factoryFile => ['existing' => 'stock' . str_repeat('0', 59), 'incoming' => str_repeat('1', 64)]],
            [], static fn(): bool => false, fn(string $d, string $e, bool $k): string => $osmap->decide($d, $e),
            \Advans\Installer\V3\Knowledge::load($work . '/none.php', $work . '/none.php')
        );
        $unknownPlan = \Advans\Installer\V3\Planner::plan(
            [$factoryFile => ['existing' => str_repeat('f', 64), 'incoming' => str_repeat('1', 64)]],
            [], static fn(): bool => false, fn(string $d, string $e, bool $k): string => $osmap->decide($d, $e),
            \Advans\Installer\V3\Knowledge::load($work . '/none.php', $work . '/none.php')
        );
        $assert(count($stockPlan['changes']) === 1 && $stockPlan['halts'] === [] && $unknownPlan['changes'] === [] && count($unknownPlan['halts']) === 1,
            'Planning: the stock Factory.php is changed, an unknown one halts before anything is changed.');
        $assert(preg_match('/\A[a-f0-9]{64}\z/', array_key_first((new \ReflectionClassConstant(\PlgosmapJ2commerceInstallerScript::class, 'STOCK_FACTORY'))->getValue())) === 1,
            'The shipped stock hashes are SHA-256 values.');
        echo "PASS package handoff keeps earlier decisions; OSMap patch: known stock file adjusted, unknown bytes pause\n";
        echo "PASS common lifecycle: known files update without server copies, conflicts pause before Joomla changes files, shared lock spans file copying, translated reports and refreshed state\n";
    } finally {
        $remove($work);
    }
}
