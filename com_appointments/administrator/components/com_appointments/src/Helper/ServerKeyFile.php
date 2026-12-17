<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * The file that holds the component's own server keys (data-model.md, "Server key").
 *
 * A PHP file whose first line stops every direct request and ends the PHP code, followed by JSON that is
 * read as data and never included. It holds random 32-byte roots, each under a random identifier. Which of them is in
 * use is not decided here but by the row of `#__appointments_server_key`, so that switching keys
 * commits together with the data sealed with them.
 *
 * Exceptions never carry the content of the file. No Joomla service, no database.
 *
 * @since  1.12.0
 */
final class ServerKeyFile
{
    private const HEADER = "<?php defined('_JEXEC') or die; __halt_compiler();\n";

    private const VERSION = 1;

    /** Name of the optional property of configuration.php with an absolute path outside the web root. */
    public const CONFIGURATION = 'appointments_key_file';

    /** @var array<string, string> identifier => root: 32 random bytes, or a former root that was taken over */
    private array $keys = [];

    /** Whether the data of this installation has been sealed with a key of this file before. */
    private bool $adopted = false;

    private function __construct(private readonly string $path)
    {
    }

    /** The path in use: the configured absolute path, otherwise the data folder next to the component. */
    public static function path(string $configured, string $administrator): string
    {
        $configured = trim($configured);

        if ($configured === '') {
            return $administrator . '/components/com_appointments-data/server-key.php';
        }

        $absolute = preg_match('~\A(?:/|[A-Za-z]:[\\\\/])~', $configured) === 1;

        // Only a .php name: a web server that reaches the file then runs the guard line instead of sending the keys.
        // In lower case: a handler that tells upper and lower case apart would send a .PHP file as text.
        if (!$absolute || !str_ends_with($configured, '.php')
            || preg_match('~[\x00-\x1f]|(?:\A|[\\\\/])\.\.(?:[\\\\/]|\z)~', $configured) === 1) {
            throw new ServerKeyException(ServerKeyException::LOCATION);
        }

        return $configured;
    }

    /** An empty ring for a file that does not exist yet. */
    public static function create(string $path): self
    {
        return new self($path);
    }

    /** Null when there is no file. A file that cannot be read or is damaged throws: it must never look absent. */
    public static function load(string $path): ?self
    {
        clearstatcache(true, $path);

        if (!file_exists($path)) {
            return null;
        }

        $content = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

        if (!\is_string($content)) {
            throw new ServerKeyException(ServerKeyException::UNREADABLE);
        }

        $data = str_starts_with($content, self::HEADER) ? json_decode(substr($content, \strlen(self::HEADER)), true) : null;

        if (!\is_array($data) || ($data['v'] ?? null) !== self::VERSION || !\is_array($data['keys'] ?? null) || !\is_bool($data['adopted'] ?? null)
            || !\is_array($data['checks'] ?? null)) {
            throw new ServerKeyException(ServerKeyException::DAMAGED);
        }

        $ring = new self($path);
        $ring->adopted = $data['adopted'];

        foreach ($data['keys'] as $id => $encoded) {
            $raw = \is_string($encoded) ? base64_decode($encoded, true) : false;
            $check = $data['checks'][$id] ?? null;

            // A root that was altered still looks like one; only its checksum tells, before anything is opened or sealed with it.
            if (!self::validId((string) $id) || !\is_string($raw) || $raw === '' || \strlen($raw) > 1024
                || !\is_string($check) || !hash_equals(self::checksum($raw), $check)) {
                throw new ServerKeyException(ServerKeyException::DAMAGED);
            }

            $ring->keys[(string) $id] = $raw;
        }

        return $ring;
    }

    /** Detects damage, not forgery: whoever can write the file can write both. It never leaves the file. */
    private static function checksum(#[\SensitiveParameter] string $root): string
    {
        return hash('sha256', 'com_appointments:server-key-check:' . $root);
    }

    public static function validId(string $id): bool
    {
        // The leading letter keeps PHP from turning an all-digit identifier into an integer array key.
        return preg_match('/\Ak[a-f0-9]{31}\z/D', $id) === 1;
    }

    /** A new random key, not derived from anything. Returns its identifier, which says nothing about the key. */
    public function add(): string
    {
        $id = 'k' . substr(bin2hex(random_bytes(16)), 0, 31);
        $this->keys[$id] = random_bytes(32);

        return $id;
    }

    /**
     * Keeps a root the installation derived from before, for data that cannot be sealed again (the internet
     * calendars). Returns its identifier.
     */
    public function takeOver(#[\SensitiveParameter] string $root): string
    {
        $id = 'k' . substr(bin2hex(random_bytes(16)), 0, 31);
        $this->keys[$id] = $root;

        return $id;
    }

    public function has(string $id): bool
    {
        return isset($this->keys[$id]);
    }

    public function root(string $id): string
    {
        return $this->keys[$id] ?? throw new ServerKeyException(ServerKeyException::WRONG_FILE);
    }

    /** Drops every key that is not named. */
    public function keep(string ...$ids): void
    {
        $this->keys = array_intersect_key($this->keys, array_flip($ids));
    }

    /** Whether the file holds a key that is not named. */
    public function holdsOthers(string ...$ids): bool
    {
        return array_diff_key($this->keys, array_flip($ids)) !== [];
    }

    public function count(): int
    {
        return \count($this->keys);
    }

    public function adopted(): bool
    {
        return $this->adopted;
    }

    public function adopt(): void
    {
        $this->adopted = true;
    }

    /**
     * Replaces the file atomically with mode 0600, then reads it back. The temporary file is created
     * with that mode, so the keys are at no moment readable for another account.
     */
    public function save(): void
    {
        $folder = \dirname($this->path);
        $owner = self::expectedOwner($this->path);

        self::createFolder($folder, $owner);

        $content = self::HEADER . json_encode(['v' => self::VERSION, 'adopted' => $this->adopted,
            'keys' => (object) array_map('base64_encode', $this->keys),
            'checks' => (object) array_map(self::checksum(...), $this->keys)], JSON_THROW_ON_ERROR) . "\n";
        $temporary = $this->path . '.' . bin2hex(random_bytes(8)) . '.tmp.php';
        $mask = umask(0077);

        try {
            $handle = @fopen($temporary, 'x');

            if ($handle === false) {
                throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
            }

            $written = @fwrite($handle, $content) === \strlen($content) && fflush($handle) && @fsync($handle);
            fclose($handle);

            if (!$written || !@chmod($temporary, 0600) || !self::handOver($temporary, $owner) || !@rename($temporary, $this->path)) {
                throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
            }
        } finally {
            umask($mask);

            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        $stored = self::load($this->path);

        if ($stored === null || $stored->adopted !== $this->adopted || $stored->keys !== $this->keys) {
            throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
        }
    }

    /**
     * Creates what is missing of the path, one folder after the other: each new one is handed over, or the
     * website could not pass through it to the file. Folders that exist stay as they are.
     *
     * @param array{int, int}|null $owner
     */
    private static function createFolder(string $folder, ?array $owner): void
    {
        if (is_dir($folder)) {
            return;
        }

        if (\dirname($folder) !== $folder) {
            self::createFolder(\dirname($folder), $owner);
        }

        if (@mkdir($folder, 0700)) {
            if (!self::handOver($folder, $owner)) {
                throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
            }
        } elseif (!is_dir($folder)) {
            throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
        }
    }

    /**
     * An installation or a change on the command line may run as root, the website does not: the file then
     * gets the owner of the file it replaces, otherwise of the closest existing folder, so that the website
     * can read it with mode 0600.
     *
     * @return array{int, int}|null  Null when this process may not or need not hand the file over.
     */
    private static function expectedOwner(string $path): ?array
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }

        while (!file_exists($path) && \dirname($path) !== $path) {
            $path = \dirname($path);
        }

        $owner = @fileowner($path);
        $group = @filegroup($path);

        return $owner === false || $group === false ? null : [$owner, $group];
    }

    /** @param array{int, int}|null $owner */
    private static function handOver(string $path, ?array $owner): bool
    {
        return $owner === null || (@chgrp($path, $owner[1]) && @chown($path, $owner[0]));
    }

    /**
     * Keeps a file that is in the way under another name: it may belong to a database that is restored later.
     */
    public static function setAside(string $path): void
    {
        clearstatcache(true, $path);

        if (file_exists($path) && !@rename($path, substr($path, 0, -4) . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.php')) {
            throw new ServerKeyException(ServerKeyException::NOT_WRITABLE);
        }
    }

    /**
     * Removes the file, the files set aside and unfinished temporary files. Only when the data is deleted as well.
     * The folder may be shared with others, so only names that setAside() and save() create are touched.
     */
    public static function remove(string $path): bool
    {
        $removed = true;
        $folder = \dirname($path);
        $name = preg_quote(basename($path, '.php'), '~');
        $own = '~\A' . $name . '(?:-\d{14}-[a-f0-9]{6}\.php|\.php\.[a-f0-9]{16}\.tmp\.php)\z~D';
        $found = array_filter(is_dir($folder) ? (@scandir($folder) ?: []) : [], static fn (string $file): bool => preg_match($own, $file) === 1);

        foreach (array_merge([$path], array_map(static fn (string $file): string => $folder . '/' . $file, $found)) as $file) {
            $removed = (!is_file($file) || @unlink($file)) && $removed;
        }

        return $removed;
    }

    /** Whether other accounts of the server may read the file. Always false where file modes mean nothing (Windows). */
    public static function exposed(string $path): bool
    {
        $mode = DIRECTORY_SEPARATOR === '/' ? @fileperms($path) : false;

        return $mode !== false && ($mode & 0077) !== 0;
    }

    /** Never the keys: not in a dump, not in a log of variables. */
    public function __debugInfo(): array
    {
        return ['keys' => \count($this->keys), 'adopted' => $this->adopted];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Server keys cannot be serialised.');
    }
}
