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

    public function testASecretThatLooksSealedIsSealedLikeAnyOther(): void
    {
        $secret = 'sealed:v1:' . self::SECRET;

        $this->assertSame($secret, $this->cipher()->open(self::OPTION, $this->cipher()->box(self::OPTION, $secret)));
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

    public function testSealingAVeryLongClearValueCanOutgrowTheParameterColumn(): void
    {
        // Low-entropy filler, not a credential: only its length matters.
        $others = ['conference_provider' => 'jitsi', 'conference_jitsi_base_url' => 'https://meet.example.com', 'max_guests' => 5];
        $long = str_repeat('legacy-clear-filler-', 2450);
        $this->assertSame(49000, strlen($long));
        $this->assertTrue(OptionSecretCipher::fits($others + [self::OPTION => $long]), 'The clear value was storable');

        $sealed = $this->cipher()->migrate(self::OPTION, $long);
        $this->assertSame($long, $this->cipher()->open(self::OPTION, $sealed));
        $this->assertGreaterThan(OptionSecretCipher::PARAMETER_BYTES - 500, strlen($sealed));
        $this->assertFalse(OptionSecretCipher::fits($others + [self::OPTION => $sealed]), 'Its sealed form is not');

        // The bound is the column's: exactly 65535 bytes of JSON fit, one more does not.
        $exact = static fn (int $bytes): array => ['x' => str_repeat('a', $bytes - strlen('{"x":""}'))];
        $this->assertSame(OptionSecretCipher::PARAMETER_BYTES, strlen((string) json_encode($exact(OptionSecretCipher::PARAMETER_BYTES))));
        $this->assertTrue(OptionSecretCipher::fits($exact(OptionSecretCipher::PARAMETER_BYTES)));
        $this->assertFalse(OptionSecretCipher::fits($exact(OptionSecretCipher::PARAMETER_BYTES + 1)));
        $this->assertFalse(OptionSecretCipher::fits($exact(OptionSecretCipher::PARAMETER_BYTES), 1), 'A reserve is kept free');
        $this->assertTrue(OptionSecretCipher::fits($exact(OptionSecretCipher::PARAMETER_BYTES - 1024), 1024));
        $this->assertTrue(OptionSecretCipher::fits($exact(OptionSecretCipher::PARAMETER_BYTES), -5), 'A negative reserve is none');
        // Multibyte text counts in bytes as stored (escaped by JSON), and what cannot be serialized does not fit.
        $this->assertFalse(OptionSecretCipher::fits(['x' => str_repeat("\u{00E4}", 11000)]));
        $this->assertFalse(OptionSecretCipher::fits(['x' => "\xFF"]));
        $this->assertTrue(OptionSecretCipher::fits([]));

        // An ordinary secret stays far below the bound once sealed.
        $this->assertTrue(OptionSecretCipher::fits($others + [self::OPTION => $this->cipher()->seal(self::OPTION, str_repeat('d', OptionSecretCipher::MAX_LENGTH))]));
    }

    public function testTheValueThatLetsTheParametersFitIsChosen(): void
    {
        // Low-entropy filler, not a credential: only the lengths matter.
        $others = static fn (int $bytes): array => ['notes' => str_repeat('n', $bytes)];
        $legacy = str_repeat('legacy-clear-filler-', 2450);
        $new = 'sealed:v1:' . str_repeat('s', 1400);
        $choose = static fn (array $parameters, string $sealed, string $stored): string
            => OptionSecretCipher::choose($parameters, self::OPTION, $sealed, $stored, 1024);

        $this->assertSame($new, $choose($others(100), $new, $legacy), 'The new value fits with the reserve');
        $this->assertSame($legacy, $choose($others(100), 'sealed:v1:' . str_repeat('s', 65400), $legacy), 'The previous value fits, the new one does not');
        // The other options are large: with the new value the parameters fit the column but not the
        // reserve, with the previous value they would be far too large. The new value is kept.
        $this->assertFalse(OptionSecretCipher::fits($others(63500) + [self::OPTION => $new], 1024));
        $this->assertTrue(OptionSecretCipher::fits($others(63500) + [self::OPTION => $new]));
        $this->assertFalse(OptionSecretCipher::fits($others(63500) + [self::OPTION => $legacy]));
        $this->assertSame($new, $choose($others(63500), $new, $legacy), 'The previous value must not replace a new one that fits');
        // Nothing fits: the previous value is returned and the save is refused by the caller.
        $this->assertSame($legacy, $choose($others(66000), $new, $legacy));
        $this->assertFalse(OptionSecretCipher::fits($others(66000) + [self::OPTION => $legacy]));
        // The option's own entry among the parameters is replaced, not counted twice.
        $this->assertSame($new, $choose($others(100) + [self::OPTION => str_repeat('x', 70000)], $new, $legacy));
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
