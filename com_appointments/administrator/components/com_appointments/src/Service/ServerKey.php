<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service;

use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyFile;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

/**
 * Decides which root the component's keys are derived from (data-model.md, "Server key").
 *
 * `#__appointments_server_key` has at most one row: `active` names the key of the key file the data
 * is sealed with, `former` the key of a change that is not finished yet, `team` the key the internet
 * calendars still use. Without a row and without a used key file the installation still derives from
 * the Joomla site secret, as up to 1.11. Every other combination is refused with a message: the
 * component never falls back to the site secret and never creates a key while sealed data may exist.
 *
 * @since  1.12.0
 */
final class ServerKey
{
    public const TABLE = '#__appointments_server_key';

    /** Stands for the Joomla site secret where a row names a key. */
    public const SITE = 'site';

    /** Locks of state(): writers share it, a change of the key needs it alone. */
    public const SHARED = 'LOCK IN SHARE MODE';
    public const EXCLUSIVE = 'FOR UPDATE';

    /** @var array{database: DatabaseInterface, secret: string, provider: KeyProvider, state: ?array}|null */
    private static ?array $cached = null;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly string $siteSecret,
        private readonly string $path
    ) {
    }

    public static function fromApplication(?DatabaseInterface $db = null): self
    {
        $app = Factory::getApplication();

        return new self($db ?? Factory::getContainer()->get(DatabaseInterface::class), (string) $app->get('secret', ''),
            ServerKeyFile::path((string) $app->get(ServerKeyFile::CONFIGURATION, ''), JPATH_ADMINISTRATOR));
    }

    /** The provider of the running request. The state is read once per request and again by refresh(). */
    public static function provider(): KeyProvider
    {
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $secret = (string) $app->get('secret', '');

        if (self::$cached === null || self::$cached['database'] !== $db || self::$cached['secret'] !== $secret) {
            $key = self::fromApplication($db);
            $key->settled(static fn (?array $state) => self::remember($db, $key, $state));
        }

        return self::$cached['provider'];
    }

    /** @param array{active: string, former: string, team: string, changed_utc: string}|null $state */
    private static function remember(DatabaseInterface $db, self $key, ?array $state): void
    {
        self::$cached = ['database' => $db, 'secret' => $key->siteSecret, 'provider' => $key->providerFor($state), 'state' => $state];
    }

    /**
     * Called by every writer, inside its transaction, before it seals or signs anything. The shared lock on
     * the state keeps a change of the key out until that transaction ends, and a writer that had to wait
     * for a change gets the new key: what it writes then is never sealed with a key that is on its way out.
     *
     * Lock order: hosts, then this state, then everything else (ServerKeyChange takes them in the same order).
     */
    public static function refresh(DatabaseInterface $db): void
    {
        $key = self::fromApplication($db);
        $state = $key->state(self::SHARED);

        if (self::$cached === null || self::$cached['state'] !== $state) {
            self::remember($db, $key, $state);
        }
    }

    /**
     * Runs a read of sealed rows that no writer protects (a page, a feed, an export). Rows and provider belong
     * together: a change of the key is kept out from the choice of the provider until the rows are read, or
     * a field sealed with the new key would be opened with the former one and shown empty. $read loads the rows and
     * takes its provider (the argument, or BookingData::fromApplication()); what it returned can be opened afterwards.
     *
     * Inside a transaction of the caller the rows can come from a view older than the last change. Then $read gets
     * the key of that view. If that key is gone, this is an error and never a row with empty fields.
     *
     * @template T
     *
     * @param  callable(KeyProvider): T  $read
     *
     * @return T
     */
    public static function reading(DatabaseInterface $db, callable $read): mixed
    {
        $db->transactionStart(true);

        try {
            self::refresh($db);
            $latest = self::$cached;
            $key = self::fromApplication($db);
            // Without a lock, so from the same view as the rows.
            $seen = $key->state();

            if ($seen !== $latest['state']) {
                self::$cached['provider'] = $seen === null ? $key->siteProvider()
                    : $key->providerOf($seen, $key->file($latest['state']) ?? throw new ServerKeyException(ServerKeyException::MISSING));
                self::$cached['state'] = $seen;
            }

            try {
                $result = $read(self::$cached['provider']);
            } finally {
                self::$cached = $latest;
            }

            $db->transactionCommit(true);

            return $result;
        } catch (\Throwable $e) {
            $db->transactionRollback(true);

            throw $e;
        }
    }

    /**
     * For a service that was given its provider earlier: refresh(), then the provider to seal with. It is
     * the given one unless the key of $purpose was replaced since (the internet calendars keep theirs). A
     * provider that does not come from the running application is kept.
     */
    public static function latest(DatabaseInterface $db, KeyProvider $held, string $purpose): KeyProvider
    {
        if (self::$cached === null) {
            return $held;
        }

        self::refresh($db);
        $current = self::$cached['provider'];

        return hash_equals($held->key($purpose), $current->key($purpose)) ? $held : $current;
    }

    /**
     * The former key as latest() gives the current one: null as soon as the change is finished, whatever the
     * caller was given before.
     */
    public static function latestFormer(DatabaseInterface $db, ?KeyProvider $held): ?KeyProvider
    {
        return self::$cached === null ? $held : self::fromApplication($db)->former(self::SHARED);
    }

    /**
     * Keeps a change of the key out until release() or the end of this database connection. For a writer
     * whose value is stored later, by other code (the options form), and for the change itself.
     */
    public static function hold(DatabaseInterface $db, int $seconds): bool
    {
        return (int) $db->setQuery('SELECT GET_LOCK(' . $db->quote(self::lockName($db)) . ', ' . max(0, $seconds) . ')')->loadResult() === 1;
    }

    public static function release(DatabaseInterface $db): void
    {
        $db->setQuery('SELECT RELEASE_LOCK(' . $db->quote(self::lockName($db)) . ')')->loadResult();
    }

    /**
     * Keeps a change of the key out while work runs that cannot be one transaction, because it reads sealed rows,
     * calls other systems and then changes the same rows again. Take the provider inside (latest()).
     *
     * @template T
     *
     * @param  callable(): T  $work
     *
     * @return T
     */
    public static function holding(DatabaseInterface $db, int $seconds, callable $work): mixed
    {
        if (!self::hold($db, $seconds)) {
            throw new ServerKeyException(ServerKeyException::BUSY);
        }

        try {
            return $work();
        } finally {
            self::release($db);
        }
    }

    private static function lockName(DatabaseInterface $db): string
    {
        return 'appointments-server-key-' . substr(hash('sha256', $db->setQuery('SELECT DATABASE()')->loadResult() . '|' . $db->getPrefix()), 0, 32);
    }

    /** After a change of the key in the same process. */
    public static function reset(): void
    {
        self::$cached = null;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function siteProvider(): KeyProvider
    {
        return new KeyProvider($this->siteSecret);
    }

    public function current(): KeyProvider
    {
        return $this->settled($this->providerFor(...));
    }

    /**
     * Row and file are two reads, and a change of the key can end between them: then the file does not fit
     * the row that was read, although nothing is wrong. An error therefore only counts when the row is still the
     * same. It is read again with the shared lock, which waits for a running change and sees past the
     * snapshot of a transaction of the caller.
     *
     * @template T
     *
     * @param  callable(?array): T  $use
     *
     * @return T
     */
    private function settled(callable $use, string $lock = ''): mixed
    {
        $state = $this->state($lock);

        while (true) {
            try {
                return $use($state);
            } catch (ServerKeyException $e) {
                $latest = $this->state(self::SHARED);

                if ($latest === $state) {
                    throw $e;
                }

                $state = $latest;
            }
        }
    }

    /** @param array{active: string, former: string, team: string, changed_utc: string}|null $state */
    private function providerFor(?array $state): KeyProvider
    {
        $file = $this->file($state);

        if ($state === null) {
            return $this->siteProvider();
        }

        if (!$file->adopted() || $file->holdsOthers(...self::named($state))) {
            $this->adopt();
        }

        return $this->providerOf($state, $file);
    }

    /**
     * Marks the key file as used. The row commits with the data and the mark follows it: set before the commit, an
     * interruption would lock out an installation whose data still opens with the previous key. Because the
     * process can stop between the two, every request that finds a row and a file without the mark sets it,
     * so a row that is lost later is always noticed. It also drops keys the row does not name: a retired key
     * whose removal failed, or one of a change that never started. Not while a change is running: that sets
     * the mark itself, and its new key is in the file before the row names it.
     */
    private function adopt(): void
    {
        if (!self::hold($this->db, 0)) {
            return;
        }

        try {
            // Read again under the lock, so a file that was written in the meantime is never replaced.
            $state = $this->state(self::SHARED);
            $file = $state === null ? null : $this->file($state);

            if ($file !== null && (!$file->adopted() || $file->holdsOthers(...self::named($state)))) {
                $file->keep(...self::named($state));
                $file->adopt();
                $file->save();
            }
        } catch (ServerKeyException) {
            // The next request tries again; the system checks name a folder that cannot be written.
        } finally {
            self::release($this->db);
        }
    }

    /**
     * The identifiers of the key file the row names.
     *
     * @param array{active: string, former: string, team: string, changed_utc: string} $state
     *
     * @return list<string>
     */
    private static function named(array $state): array
    {
        return array_values(array_diff([$state['active'], $state['former'], $state['team']], ['', self::SITE]));
    }

    /** Whether the key file still holds a key the row does not name, because it could not be written. */
    public function holdsRetired(): bool
    {
        return $this->settled(fn (?array $state): bool => $state !== null
            && ($this->file($state)?->holdsOthers(...self::named($state)) ?? false));
    }

    /** The provider of the key a change replaced, until that change is finished; otherwise null. */
    public function former(string $lock = ''): ?KeyProvider
    {
        return $this->settled(fn (?array $state): ?KeyProvider => $state === null || $state['former'] === ''
            ? null : new KeyProvider($this->root($state['former'], $this->file($state))), $lock);
    }

    /**
     * @param  string  $lock  SHARED or EXCLUSIVE inside a transaction; both also see the latest committed state.
     *
     * @return array{active: string, former: string, team: string, changed_utc: string}|null
     */
    public function state(string $lock = ''): ?array
    {
        $db = $this->db;

        try {
            $row = $db->setQuery('SELECT ' . implode(', ', $db->quoteName(['active', 'former', 'team', 'changed_utc'])) . ' FROM '
                . $db->quoteName(self::TABLE) . ' WHERE ' . $db->quoteName('id') . ' = 1' . ($lock === '' ? '' : ' ' . $lock))->loadAssoc();
        } catch (\Throwable $e) {
            // The database of a version without this table: the moment of an update before its script ran,
            // or a restored older backup. file() refuses it as soon as a used key file says otherwise.
            if (\in_array($db->replacePrefix(self::TABLE), $db->getTableList(), true)) {
                throw $e;
            }

            return null;
        }

        return \is_array($row) ? array_map('strval', $row) : null;
    }

    /**
     * The key file that belongs to the state, or null while there is none to use.
     *
     * @param array{active: string, former: string, team: string, changed_utc: string}|null $state
     */
    public function file(?array $state): ?ServerKeyFile
    {
        $file = ServerKeyFile::load($this->path);

        if ($state === null) {
            // A used key file without its row: an older database, or a removed row. Deriving from the site
            // secret here would let whoever can delete one row choose the key.
            if ($file !== null && $file->adopted()) {
                throw new ServerKeyException(ServerKeyException::STATE_LOST);
            }

            return $file;
        }

        if ($file === null) {
            throw new ServerKeyException(ServerKeyException::MISSING);
        }

        foreach (['active', 'former', 'team'] as $use) {
            if ($state[$use] !== '' && !($use === 'former' && $state[$use] === self::SITE) && !$file->has($state[$use])) {
                throw new ServerKeyException(ServerKeyException::WRONG_FILE);
            }
        }

        return $file;
    }

    /** @param array{active: string, former: string, team: string, changed_utc: string} $state */
    public function providerOf(array $state, ServerKeyFile $file): KeyProvider
    {
        return new KeyProvider($file->root($state['active']), $state['team'] === '' ? null : $file->root($state['team']));
    }

    /** @param array{active: string, former: string, team: string} $state */
    public function store(array $state): void
    {
        $db = $this->db;
        $db->setQuery('REPLACE INTO ' . $db->quoteName(self::TABLE) . ' (' . implode(', ', $db->quoteName(['id', 'active', 'former', 'team', 'changed_utc']))
            . ') VALUES (1, ' . $db->quote($state['active']) . ', ' . $db->quote($state['former']) . ', ' . $db->quote($state['team']) . ', '
            . $db->quote(gmdate('Y-m-d H:i:s')) . ')')->execute();
    }

    public static function install(DatabaseInterface $db): void
    {
        $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::TABLE)
            . " (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, active CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,"
            . " former VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',"
            . " team VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', changed_utc DATETIME NOT NULL)"
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
    }

    /**
     * A new installation without any data starts with a key of its own. The caller has established that
     * no table of an earlier installation was kept.
     */
    public function initialise(): void
    {
        $state = $this->state();

        if ($state !== null) {
            $this->file($state);

            return;
        }

        // A file of an earlier installation may belong to a database that is restored later: never overwritten.
        ServerKeyFile::setAside($this->path);
        $file = ServerKeyFile::create($this->path);
        $id = $file->add();
        $file->save();
        $this->store(['active' => $id, 'former' => '', 'team' => '']);
        $this->adopt();
        self::reset();
    }

    /** The root behind an identifier of the state. */
    public function root(string $id, ?ServerKeyFile $file): string
    {
        if ($id === self::SITE) {
            return $this->siteSecret;
        }

        return $file?->root($id) ?? throw new ServerKeyException(ServerKeyException::MISSING);
    }
}
