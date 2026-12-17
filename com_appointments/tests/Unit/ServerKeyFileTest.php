<?php
/**
 * @package     Appointments Tests
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Tests\Unit;

use Advans\Component\Appointments\Administrator\Helper\ServerKeyException;
use Advans\Component\Appointments\Administrator\Helper\ServerKeyFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerKeyFileTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/appointments-key-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    private function path(): string
    {
        return $this->folder . '/server-key.php';
    }

    private static function reason(callable $work): string
    {
        try {
            $work();
        } catch (ServerKeyException $e) {
            return $e->reason;
        }

        return '';
    }

    public function testAKeyIsRandomAndSurvivesSavingAndLoading(): void
    {
        $file = ServerKeyFile::create($this->path());
        $first = $file->add();
        $second = $file->add();
        $file->adopt();
        $file->save();
        $loaded = ServerKeyFile::load($this->path());

        self::assertNotNull($loaded);
        self::assertTrue($loaded->adopted());
        self::assertSame(32, strlen($loaded->root($first)));
        self::assertSame($file->root($first), $loaded->root($first));
        self::assertNotSame($loaded->root($first), $loaded->root($second));
        self::assertTrue(ServerKeyFile::validId($first));
        self::assertSame([$this->path()], glob($this->folder . '/*'), 'No temporary file is left behind');
    }

    public function testTheFileIsGuardedAndPrivate(): void
    {
        $file = ServerKeyFile::create($this->path());
        $file->add();
        $file->save();

        self::assertStringStartsWith("<?php defined('_JEXEC') or die; __halt_compiler();\n", (string) file_get_contents($this->path()));
        self::assertFalse(ServerKeyFile::exposed($this->path()));

        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($this->path()) & 0777);
            chmod($this->path(), 0640);
            clearstatcache();
            self::assertTrue(ServerKeyFile::exposed($this->path()));
        }
    }

    public function testATakenOverRootKeepsItsLength(): void
    {
        $file = ServerKeyFile::create($this->path());
        $id = $file->takeOver('a former root of 16+');
        $file->save();

        self::assertSame('a former root of 16+', ServerKeyFile::load($this->path())?->root($id));
    }

    public function testAMissingFileIsNullAndADamagedOneIsRefused(): void
    {
        self::assertNull(ServerKeyFile::load($this->path()));
        mkdir($this->folder);
        $guard = "<?php defined('_JEXEC') or die; __halt_compiler();\n";

        foreach (['', 'text', $guard, $guard . '{', $guard . '{"v":2,"adopted":true,"keys":{}}', $guard . '{"v":1,"keys":{}}',
            $guard . '{"v":1,"adopted":true,"keys":{}}', $guard . '{"v":1,"adopted":true,"keys":{"k1":"YQ=="},"checks":{}}',
            $guard . '{"v":1,"adopted":true,"keys":{"k' . str_repeat('a', 31) . '":""},"checks":{}}'] as $content) {
            file_put_contents($this->path(), $content);
            self::assertSame(ServerKeyException::DAMAGED, self::reason(fn () => ServerKeyFile::load($this->path())), $content);
        }
    }

    public function testAnAlteredRootThatStillLooksLikeOneIsRefused(): void
    {
        $file = ServerKeyFile::create($this->path());
        $encoded = base64_encode($file->root($file->add()));
        $file->save();
        $altered = ($encoded[0] === 'A' ? 'B' : 'A') . substr($encoded, 1);
        file_put_contents($this->path(), str_replace(json_encode($encoded), json_encode($altered), (string) file_get_contents($this->path()), $count));

        self::assertSame(1, $count);
        self::assertSame(ServerKeyException::DAMAGED, self::reason(fn () => ServerKeyFile::load($this->path())));
    }

    public function testAnUnknownIdentifierIsRefused(): void
    {
        $file = ServerKeyFile::create($this->path());
        $id = $file->add();
        $gone = $file->add();
        $file->keep($id);

        self::assertTrue($file->has($id));
        self::assertSame(1, $file->count());
        self::assertSame(ServerKeyException::WRONG_FILE, self::reason(fn () => $file->root($gone)));
    }

    public function testAFileInTheWayIsKeptAndOnlyRemovedWithTheData(): void
    {
        $file = ServerKeyFile::create($this->path());
        $file->add();
        $file->save();
        $content = file_get_contents($this->path());
        ServerKeyFile::setAside($this->path());
        $aside = glob($this->folder . '/server-key-*.php');

        self::assertFileDoesNotExist($this->path());
        self::assertCount(1, $aside);
        self::assertSame($content, file_get_contents($aside[0]));

        $file->save();
        file_put_contents($this->path() . '.' . str_repeat('0', 16) . '.tmp.php', 'unfinished');
        // The folder may hold files of others whose names begin the same way.
        $others = array_map(fn (string $name): string => $this->folder . '/' . $name,
            ['epochs.php', 'server-key-other-component.php', 'server-key.php.backup.tmp.php']);
        array_map(static fn (string $other) => file_put_contents($other, 'other'), $others);
        self::assertTrue(ServerKeyFile::remove($this->path()));
        self::assertEqualsCanonicalizing($others, glob($this->folder . '/*'));
    }

    public function testNothingPrintsAKey(): void
    {
        $file = ServerKeyFile::create($this->path());
        $root = $file->root($file->add());
        $dump = print_r($file, true);
        ob_start();
        var_dump($file);
        $dump .= ob_get_clean();

        self::assertStringNotContainsString($root, $dump);
        self::assertStringNotContainsString(base64_encode($root), $dump);
        $this->expectException(\LogicException::class);
        serialize($file);
    }

    public static function locations(): array
    {
        return [
            'default' => ['', '/site/administrator/components/com_appointments-data/server-key.php'],
            'absolute' => ['/home/account/keys/server-key.php', '/home/account/keys/server-key.php'],
            'windows' => ['D:\\keys\\server-key.php', 'D:\\keys\\server-key.php'],
            'relative' => ['keys/server-key.php', null],
            'not php' => ['/home/account/keys/server-key.txt', null],
            'upper case' => ['/home/account/keys/server-key.PHP', null],
            'parent folder' => ['/home/account/../server-key.php', null],
            'control character' => ["/home/account/\n/server-key.php", null],
        ];
    }

    #[DataProvider('locations')]
    public function testOnlyACompletePathToAPhpFileIsAccepted(string $configured, ?string $expected): void
    {
        if ($expected === null) {
            self::assertSame(ServerKeyException::LOCATION, self::reason(fn () => ServerKeyFile::path($configured, '/site/administrator')));

            return;
        }

        self::assertSame($expected, ServerKeyFile::path($configured, '/site/administrator'));
    }
}
