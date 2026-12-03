<?php
/**
 * @package     IndexNow System Plugin Tests
 * @subpackage  Unit
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\IndexNow\Tests\Unit;

use Advans\Plugin\System\IndexNow\Support\IndexNow as I;
use PHPUnit\Framework\TestCase;

/**
 * The IndexNow rules (src/Support/IndexNow.php) and the places in the plugin source that must call them.
 *
 * @covers \Advans\Plugin\System\IndexNow\Support\IndexNow
 */
final class IndexNowTest extends TestCase
{
    private const ENDPOINT = 'https://indexnow.example.org/indexnow';

    private string $key;

    protected function setUp(): void
    {
        // Built at run time: no key-like literal in the repository (Gitleaks generic-api-key).
        $this->key = str_repeat('ab12', 8);
    }

    private static function plugin(string $file): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
    }

    // A. Only the reported host submits ---------------------------------------------------------------------------

    public function testSiteWithKeyEndpointAndOwnHostMaySubmit(): void
    {
        $this->assertSame(I::OK, I::decide('https://www.example.com/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::OK, I::decide('https://www.example.com/', 'www.example.com', $this->key, self::ENDPOINT));
        $this->assertSame(I::OK, I::decide('https://www.example.com', 'https://WWW.example.com/', $this->key, self::ENDPOINT));
    }

    public function testEmptyHostMeansTheHostOfTheSiteUrl(): void
    {
        $this->assertSame('shop.example.net', I::reportHost('https://shop.example.net/', ''));
        $this->assertSame('www.example.com', I::reportHost('https://shop.example.net/', 'www.example.com'));
    }

    public function testCopyUnderAnotherHostNeverSubmitsWhenAHostIsConfigured(): void
    {
        foreach (['https://staging.example.com/', 'https://example.com/', 'https://www.example.com.evil.example/', 'https://copy.example.test/'] as $site) {
            $this->assertSame(I::SKIP_OTHER_HOST, I::decide($site, 'www.example.com', $this->key, self::ENDPOINT), $site);
        }
    }

    public function testHttpSubfolderPortAndLocalSitesNeverSubmit(): void
    {
        $this->assertSame(I::SKIP_NOT_HTTPS, I::decide('http://www.example.com/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NOT_ROOT, I::decide('https://www.example.com/joomla/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NOT_ROOT, I::decide('https://www.example.com:8443/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NO_HOST, I::decide('https://localhost/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NO_HOST, I::decide('https://192.0.2.10/', '', $this->key, self::ENDPOINT));
    }

    public function testMissingOrInvalidKeyNeverSubmits(): void
    {
        foreach (['', 'short', 'a b c d e f g h'] as $key) {
            $this->assertSame(I::SKIP_NO_KEY, I::decide('https://www.example.com/', '', $key, self::ENDPOINT));
        }
    }

    public function testNoEndpointByDefaultAndOnlyHttpsEndpoints(): void
    {
        $this->assertSame(I::SKIP_NO_ENDPOINT, I::decide('https://www.example.com/', '', $this->key, ''));

        foreach (['http://indexnow.example.org/indexnow', 'https://user@indexnow.example.org/indexnow', 'https:///indexnow',
            'https://indexnow.example.org/index now', 'ftp://indexnow.example.org/', 'https://indexnow.example.org/#x'] as $endpoint) {
            $this->assertSame('', I::normalizeEndpoint($endpoint), $endpoint);
        }

        $this->assertSame(self::ENDPOINT, I::normalizeEndpoint(' ' . self::ENDPOINT . ' '));
    }

    public function testHostIsNormalised(): void
    {
        $this->assertSame('www.example.com', I::normalizeHost('www.example.com.'));
        $this->assertSame('www.example.com', I::normalizeHost('www.example.com:443/de'));
        $this->assertSame('', I::normalizeHost('http://'));
        $this->assertSame('', I::normalizeHost(''));
    }

    // B. URLs -----------------------------------------------------------------------------------------------------

    public function testOnlyHttpsUrlsOfTheHostWithoutAnchorPortUserOrDuplicates(): void
    {
        $urls = I::filterUrls([
            'https://www.example.com/en/page', 'https://www.example.com/en/page#faq', 'http://www.example.com/en/x',
            'https://staging.example.com/en/x', 'https://www.example.com:8443/en/x', 'https://user@www.example.com/en/x',
            'https://www.example.com/en/a b', 'https://WWW.example.com/en/other', '',
        ], 'www.example.com');

        $this->assertSame(['https://www.example.com/en/page', 'https://WWW.example.com/en/other'], $urls);
    }

    public function testAtMostTenThousandUrls(): void
    {
        $urls = array_map(static fn (int $i): string => 'https://www.example.com/p' . $i, range(1, 10005));

        $this->assertCount(I::MAX_URLS, I::filterUrls($urls, 'www.example.com'));
    }

    public function testAbsoluteUrlNeverForTheAdministratorOrAForeignHost(): void
    {
        $this->assertSame('https://www.example.com/en/page', I::absoluteUrl('/en/page', 'www.example.com'));
        $this->assertSame('', I::absoluteUrl('/administrator/index.php', 'www.example.com'));
        $this->assertSame('', I::absoluteUrl('//evil.example/x', 'www.example.com'));
        $this->assertSame('', I::absoluteUrl('en/x', 'www.example.com'));
        $this->assertSame('', I::absoluteUrl('/en/x', ''));
    }

    public function testPayloadCarriesHostKeyKeyLocationAndUrls(): void
    {
        $this->assertSame([
            'host'        => 'www.example.com',
            'key'         => $this->key,
            'keyLocation' => 'https://www.example.com/' . $this->key . '.txt',
            'urlList'     => ['https://www.example.com/en/x'],
        ], I::payload('www.example.com', $this->key, ['https://www.example.com/en/x']));
    }

    public function testProductLinksForBothShopsOnly(): void
    {
        $this->assertSame('index.php?option=com_j2store&view=products&task=view&id=7', I::productLink('com_j2store', 7));
        $this->assertSame('index.php?option=com_j2commerce&view=product&id=7', I::productLink('com_j2commerce', 7));
        $this->assertSame('', I::productLink('com_other', 7));
        $this->assertSame('', I::productLink('com_j2store', 0));
    }

    // C. Key ------------------------------------------------------------------------------------------------------

    public function testGeneratedKeyIs32HexCharactersAndDiffersEachTime(): void
    {
        $key = I::generateKey();

        $this->assertMatchesRegularExpression('~^[0-9a-f]{32}$~', $key);
        $this->assertTrue(I::isValidKey($key));
        $this->assertNotSame($key, I::generateKey());
    }

    public function testKeyRules(): void
    {
        $this->assertTrue(I::isValidKey('abcd-123'));
        $this->assertFalse(I::isValidKey(str_repeat('a', 129)));
        $this->assertFalse(I::isValidKey('abc.defgh'));
        $this->assertFalse(I::isValidKey("abcdefgh\n"));
    }

    public function testKeyFileMatchesOnlyTheExactKey(): void
    {
        $dir = sys_get_temp_dir() . '/indexnow-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/' . $this->key . '.txt', $this->key . "\n");
        file_put_contents($dir . '/bbbbbbbbbb.txt', 'other');

        try {
            $this->assertTrue(I::keyFileMatches($dir, $this->key));
            $this->assertFalse(I::keyFileMatches($dir, 'bbbbbbbbbb'));
            $this->assertFalse(I::keyFileMatches($dir, 'cccccccccc'));
            $this->assertFalse(I::keyFileMatches($dir, '../x'));
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    // D. Public ---------------------------------------------------------------------------------------------------

    public function testPublicNow(): void
    {
        $now = new \DateTimeImmutable('2026-12-02 12:00:00', new \DateTimeZone('UTC'));

        $this->assertTrue(I::isPublicNow(1, 1, null, null, '', $now));
        $this->assertTrue(I::isPublicNow(1, 1, '2026-01-01 00:00:00', '0000-00-00 00:00:00', 'index, follow', $now));
        $this->assertFalse(I::isPublicNow(0, 1, null, null, '', $now));
        $this->assertFalse(I::isPublicNow(1, 2, null, null, '', $now));
        $this->assertFalse(I::isPublicNow(1, 1, '2026-12-03 00:00:00', null, '', $now));
        $this->assertFalse(I::isPublicNow(1, 1, null, '2026-12-01 00:00:00', '', $now));
        $this->assertFalse(I::isPublicNow(1, 1, null, null, 'noindex, follow', $now));
        $this->assertFalse(I::isPublicNow(1, 1, 'no date', null, '', $now));
    }

    // E. Plugin source --------------------------------------------------------------------------------------------

    public function testSubscribesToContentMenuAndOwnSettingsEvents(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        foreach (["'onContentAfterSave'", "'onContentChangeState'", "'onExtensionBeforeSave'", "'onExtensionAfterSave'", "'com_menus.item'", "'com_content.article'"] as $needle) {
            $this->assertStringContainsString($needle, $ext);
        }
    }

    public function testThePostComesOnlyAfterDecideAndTheKeyFileCheck(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertLessThan(strpos($ext, '->post($endpoint'), strpos($ext, 'Rules::decide(Uri::root()'));
        $this->assertStringContainsString('Rules::keyFileMatches(JPATH_ROOT, $key)', $ext);
        $this->assertSame(1, substr_count($ext, '->post('));
    }

    public function testNoKeyAndNoHostShippedAndTheSharedEndpointPreset(): void
    {
        $xml = self::plugin('indexnow.xml');

        foreach (['key', 'host'] as $field) {
            $this->assertMatchesRegularExpression('~name="' . $field . '"[^>]*default=""~s', $xml, $field);
        }

        // Maintainer-approved exception: the protocol-neutral shared endpoint, only as the manifest default.
        $this->assertMatchesRegularExpression('~name="endpoint"[^>]*default="https://api\.indexnow\.org/indexnow"~s', $xml);
        $this->assertSame('https://api.indexnow.org/indexnow', I::normalizeEndpoint('https://api.indexnow.org/indexnow'));
        $this->assertSame(I::OK, I::decide('https://www.example.com/', '', $this->key, 'https://api.indexnow.org/indexnow'));

        $code = $xml . self::plugin('src/Extension/IndexNow.php') . self::plugin('src/Support/IndexNow.php');
        $this->assertDoesNotMatchRegularExpression('~[0-9a-f]{32}~', $code);
        $this->assertDoesNotMatchRegularExpression('~https://[a-z0-9.-]*indexnow~i', self::plugin('src/Extension/IndexNow.php') . self::plugin('src/Support/IndexNow.php'));
    }

    public function testShopProductsAreOptionalAndOffByDefault(): void
    {
        $xml = self::plugin('indexnow.xml');
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertMatchesRegularExpression('~name="send_products"[^>]*default="0"~s', $xml);
        $this->assertStringContainsString('ComponentHelper::isEnabled($option)', $ext);
        $this->assertStringContainsString("get('send_products', 0)", $ext);
    }

    public function testInstallationDoesNotEnableThePlugin(): void
    {
        $script = self::plugin('script.php');

        $this->assertStringNotContainsString('enabled', $script);
        $this->assertStringNotContainsString('->update(', $script);
    }

    public function testArticlesNeedAPublicCategoryChainAndMenuItemsAPublicTarget(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString('&& $this->categoryPublic((int) $row->catid)', $ext);
        $this->assertStringContainsString("'c.level') . ' > 0'", $ext);
        $this->assertStringContainsString('|| !$this->menuTargetPublic((string) $row->link)', $ext);
    }

    public function testTheLogNeverCarriesTheKey(): void
    {
        $this->assertDoesNotMatchRegularExpression('~->log\([^;]*\$key~', self::plugin('src/Extension/IndexNow.php'));
    }
}
