<?php
/**
 * @package     Appointments Tests
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Tests\Unit;

use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\OptionSecretCipher;
use PHPUnit\Framework\TestCase;

/**
 * The Jitsi JWT signing secret is stored sealed in the component options, and its write-only field
 * keeps, replaces, deletes and migrates it. Every secret here is a synthetic dummy.
 */
final class OptionSecretCipherTest extends TestCase
{
    private const SITE = 'TestSiteSecret0123456789abcdef';
    private const OPTION = 'conference_jitsi_jwt_secret';
    // Low-entropy dummy on purpose, so the secret scan does not take it for a credential.
    private const SECRET = 'dummy-dummy-dummy-dummy-dummy';

    private function cipher(string $site = self::SITE): OptionSecretCipher
    {
        return new OptionSecretCipher(new KeyProvider($site));
    }

    public function testTheStoredValueIsSealedAndOpensToTheSecret(): void
    {
        $sealed = $this->cipher()->seal(self::OPTION, self::SECRET);

        $this->assertTrue(OptionSecretCipher::sealed($sealed));
        $this->assertStringNotContainsString(self::SECRET, $sealed);
        $this->assertStringNotContainsString(substr(self::SECRET, 10, 16), (string) base64_decode(substr($sealed, 10), true));
        $this->assertSame(self::SECRET, $this->cipher()->open(self::OPTION, $sealed));
        $this->assertSame(self::SECRET, $this->cipher()->reveal(self::OPTION, $sealed));
        $this->assertNotSame($sealed, $this->cipher()->seal(self::OPTION, self::SECRET), 'Every seal uses a fresh nonce');
    }

    public function testAValueOfAnotherSiteSecretOrOptionOrAForgeryOpensToNothing(): void
    {
        $sealed = $this->cipher()->seal(self::OPTION, self::SECRET);

        $this->assertNull($this->cipher(self::SITE . '-changed')->open(self::OPTION, $sealed));
        $this->assertSame('', $this->cipher(self::SITE . '-changed')->reveal(self::OPTION, $sealed),
            'An unreadable sealed value is never used as the secret itself');
        $this->assertNull($this->cipher()->open('another_option', $sealed));
        $this->assertNull($this->cipher()->open(self::OPTION, substr($sealed, 0, -4)));
        $this->assertNull($this->cipher()->open(self::OPTION, 'sealed:v1:' . base64_encode(str_repeat('x', 64))));
        $this->assertNull($this->cipher()->open(self::OPTION, self::SECRET));
    }

    public function testAClearValueFromBeforeSealingKeepsWorkingAndIsMigrated(): void
    {
        $this->assertFalse(OptionSecretCipher::sealed(self::SECRET));
        $this->assertSame(self::SECRET, $this->cipher()->reveal(self::OPTION, self::SECRET));
        $migrated = $this->cipher()->migrate(self::OPTION, self::SECRET);
        $this->assertTrue(OptionSecretCipher::sealed($migrated));
        $this->assertSame(self::SECRET, $this->cipher()->reveal(self::OPTION, $migrated));
        $this->assertSame($migrated, $this->cipher()->migrate(self::OPTION, $migrated), 'Migration is idempotent');
        $this->assertSame('', $this->cipher()->migrate(self::OPTION, ''));
        $this->assertSame('', $this->cipher()->reveal(self::OPTION, ''));
    }

    public function testAClearValueLongerThanTheInputBoundIsSealedToo(): void
    {
        $long = str_repeat('dummy-', 400);
        $this->assertGreaterThan(OptionSecretCipher::MAX_LENGTH, strlen($long));

        $migrated = $this->cipher()->migrate(self::OPTION, $long);
        $this->assertTrue(OptionSecretCipher::sealed($migrated), 'The update never leaves a long clear value in clear');
        $this->assertSame($long, $this->cipher()->reveal(self::OPTION, $migrated));
        $kept = $this->cipher()->store(self::OPTION, '', false, $long);
        $this->assertTrue(OptionSecretCipher::sealed($kept), 'Saving the options without input seals a long clear value');
        $this->assertSame($long, $this->cipher()->reveal(self::OPTION, $kept));

        $this->expectException(\InvalidArgumentException::class);
        $this->cipher()->store(self::OPTION, $long, false, $kept);
    }

    public function testTheWriteOnlyFieldKeepsReplacesAndDeletes(): void
    {
        $cipher = $this->cipher();
        $stored = $cipher->seal(self::OPTION, self::SECRET);

        $this->assertSame($stored, $cipher->store(self::OPTION, '', false, $stored), 'An empty submit keeps the stored secret');
        $replaced = $cipher->store(self::OPTION, 'synthetic-replacement-secret', false, $stored);
        $this->assertTrue(OptionSecretCipher::sealed($replaced));
        $this->assertSame('synthetic-replacement-secret', $cipher->reveal(self::OPTION, $replaced));
        $this->assertSame('', $cipher->store(self::OPTION, 'ignored-when-deleting', true, $stored), 'The checkbox deletes');
        $this->assertSame('', $cipher->store(self::OPTION, '', false, ''), 'Nothing stays nothing');
        $kept = $cipher->store(self::OPTION, '', false, self::SECRET);
        $this->assertTrue(OptionSecretCipher::sealed($kept), 'Saving the options seals a clear value from before sealing');
        $this->assertSame(self::SECRET, $cipher->reveal(self::OPTION, $kept));
    }

    public function testUnusableSecretsAreRefusedWithoutTheirValue(): void
    {
        foreach (['', str_repeat('s', OptionSecretCipher::MAX_LENGTH + 1)] as $secret) {
            try {
                $this->cipher()->seal(self::OPTION, $secret);
                $this->fail('Sealed an unusable secret of ' . strlen($secret) . ' bytes');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString('sss', $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->cipher()->seal('', self::SECRET);
    }
}
