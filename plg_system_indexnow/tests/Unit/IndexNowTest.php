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

    /** decide() for a request that came in on the site URL itself, unless another request origin is given. */
    private static function decide(string $site, string $host, string $key, string $endpoint, ?string $request = null): string
    {
        $request ??= (string) parse_url($site, PHP_URL_SCHEME) . '://' . (string) parse_url($site, PHP_URL_HOST)
            . (parse_url($site, PHP_URL_PORT) !== null ? ':' . parse_url($site, PHP_URL_PORT) : '');

        return I::decide($site, $host, $key, $endpoint, $request);
    }

    private static function plugin(string $file): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
    }

    // A. Only the reported host submits ---------------------------------------------------------------------------

    public function testSiteWithKeyEndpointAndOwnHostMaySubmit(): void
    {
        $this->assertSame(I::OK, self::decide('https://www.example.com/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::OK, self::decide('https://www.example.com/', 'www.example.com', $this->key, self::ENDPOINT));
        $this->assertSame(I::OK, self::decide('https://www.example.com', 'https://WWW.example.com/', $this->key, self::ENDPOINT));
    }

    public function testEmptyHostMeansTheHostOfTheSiteUrl(): void
    {
        $this->assertSame('shop.example.net', I::reportHost('https://shop.example.net/', ''));
        $this->assertSame('www.example.com', I::reportHost('https://shop.example.net/', 'www.example.com'));
    }

    public function testCopyUnderAnotherHostNeverSubmitsWhenAHostIsConfigured(): void
    {
        foreach (['https://staging.example.com/', 'https://example.com/', 'https://www.example.com.evil.example/', 'https://copy.example.test/'] as $site) {
            $this->assertSame(I::SKIP_OTHER_HOST, self::decide($site, 'www.example.com', $this->key, self::ENDPOINT), $site);
        }
    }

    public function testHttpSubfolderPortAndLocalSitesNeverSubmit(): void
    {
        $this->assertSame(I::SKIP_NOT_HTTPS, self::decide('http://www.example.com/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NOT_ROOT, self::decide('https://www.example.com/joomla/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NOT_ROOT, self::decide('https://www.example.com:8443/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NO_HOST, self::decide('https://localhost/', '', $this->key, self::ENDPOINT));
        $this->assertSame(I::SKIP_NO_HOST, self::decide('https://192.0.2.10/', '', $this->key, self::ENDPOINT));
    }

    public function testTheRequestItselfMustComeInOverHttpsOnTheReportedHost(): void
    {
        // A restored copy that kept live_site: Uri::root() still says www.example.com, the request does not.
        foreach (['https://staging.example.com', 'http://www.example.com', 'https://www.example.com:8443', 'https://localhost', '',
            'https://user@www.example.com', 'https://www.example.com.evil.example'] as $request) {
            $this->assertSame(I::SKIP_REQUEST, self::decide('https://www.example.com/', '', $this->key, self::ENDPOINT, $request), $request);
            $this->assertSame(I::SKIP_REQUEST, self::decide('https://www.example.com/', 'www.example.com', $this->key, self::ENDPOINT, $request), $request);
        }

        $this->assertSame(I::OK, self::decide('https://www.example.com/', '', $this->key, self::ENDPOINT, 'https://WWW.example.com'));
        $this->assertSame(I::OK, self::decide('https://www.example.com/', '', $this->key, self::ENDPOINT, 'https://www.example.com:443'));
    }

    public function testMissingOrInvalidKeyNeverSubmits(): void
    {
        foreach (['', 'short', 'a b c d e f g h'] as $key) {
            $this->assertSame(I::SKIP_NO_KEY, self::decide('https://www.example.com/', '', $key, self::ENDPOINT));
        }
    }

    public function testNoEndpointByDefaultAndOnlyHttpsEndpoints(): void
    {
        $this->assertSame(I::SKIP_NO_ENDPOINT, self::decide('https://www.example.com/', '', $this->key, ''));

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

    public function testKeyFileIsWrittenExclusivelyAndNeverOverAnotherFile(): void
    {
        $dir = sys_get_temp_dir() . '/indexnow-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/security.txt', 'Contact: mailto:security@example.com');

        try {
            // A valid custom key whose file name is already taken by an unrelated file: left alone.
            $this->assertFalse(I::writeKeyFile($dir, 'security'));
            $this->assertSame('Contact: mailto:security@example.com', file_get_contents($dir . '/security.txt'));
            $this->assertFalse(I::keyFileMatches($dir, 'security'));

            // A new key: created; written again: kept as it is.
            $this->assertTrue(I::writeKeyFile($dir, $this->key));
            $this->assertSame($this->key, file_get_contents($dir . '/' . $this->key . '.txt'));
            $this->assertTrue(I::writeKeyFile($dir, $this->key));

            $this->assertFalse(I::writeKeyFile($dir, '../outside'));
            $this->assertFalse(is_file(\dirname($dir) . '/outside.txt'));

            if (\function_exists('symlink') && @symlink($dir . '/security.txt', $dir . '/linkedkey1.txt')) {
                $this->assertFalse(I::writeKeyFile($dir, 'linkedkey1'), 'a symbolic link is never followed');
                $this->assertSame('Contact: mailto:security@example.com', file_get_contents($dir . '/security.txt'));
                file_put_contents($dir . '/target.txt', 'linkedkey2');
                symlink($dir . '/target.txt', $dir . '/linkedkey2.txt');
                $this->assertFalse(I::keyFileMatches($dir, 'linkedkey2'), 'a symbolic link never counts as the key file');
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    // D. Public ---------------------------------------------------------------------------------------------------

    public function testRobotsInheritLikeCore(): void
    {
        // Empty means «inherit»: article (or other target), then menu item, then global configuration.
        $this->assertSame('noindex, follow', I::effectiveRobots('', '', 'noindex, follow'));
        $this->assertSame('noindex, nofollow', I::effectiveRobots('', 'noindex, nofollow', 'index, follow'));
        $this->assertSame('index, follow', I::effectiveRobots('index, follow', 'noindex, nofollow', 'noindex, follow'));
        $this->assertSame('', I::effectiveRobots('', ' ', ''));
        $this->assertFalse(I::mayIndex(I::effectiveRobots('', '', 'noindex, follow')));
        $this->assertTrue(I::mayIndex(I::effectiveRobots('', '', '')));
    }

    public function testMenuTargetsAreCheckedOrSkippedWhenNotProvable(): void
    {
        $kind = static fn (string $link): string => I::menuTarget($link)['kind'] . ':' . I::menuTarget($link)['id'];

        $this->assertSame('article:5', $kind('index.php?option=com_content&view=article&id=5'));
        $this->assertSame('category:9', $kind('index.php?option=com_content&view=category&layout=blog&id=9'));
        $this->assertSame('none:0', $kind('index.php?option=com_content&view=featured'));
        $this->assertSame('none:0', $kind('index.php?option=com_content&view=categories&id=0'));
        $this->assertSame('category:12', $kind('index.php?option=com_contact&view=category&id=12'));
        $this->assertSame('contact:3', $kind('index.php?option=com_contact&view=contact&id=3'));
        $this->assertSame('product:7', $kind('index.php?option=com_j2store&view=products&task=view&id=7'));
        $this->assertSame('product:7', $kind('index.php?option=com_j2commerce&view=product&id=7'));
        $this->assertSame('none:0', $kind('index.php?option=com_j2store&view=products'));
        $this->assertSame('none:0', $kind('index.php?option=com_content&view=archive'));
        $this->assertSame('none:0', $kind('index.php?option=com_contact&view=featured'));
        $this->assertSame('none:0', $kind('index.php?option=com_j2commerce&view=categories'));
        $this->assertSame('com_contact', I::menuTarget('index.php?option=com_contact&view=category&id=12')['option']);

        // A record of a component whose visibility is not checked here: never submitted.
        foreach (['index.php?option=com_tags&view=tag&id[0]=2', 'index.php?option=com_other&view=item&id=4',
            'index.php?option=com_content&view=article', 'index.php?option=com_contact&view=contact&id=x'] as $link) {
            $this->assertSame('unknown', I::menuTarget($link)['kind'], $link);
        }

        // A view without a record is not public by itself: only the views known to be open to guests count.
        foreach (['index.php?option=com_users&view=profile', 'index.php?option=com_users&view=login', 'index.php?option=com_content&view=form&layout=edit',
            'index.php?option=com_j2store&view=carts', 'index.php?option=com_j2commerce&view=myprofile', 'index.php?option=com_other&view=list',
            'index.php?option=com_other', 'index.php?option=com_content'] as $link) {
            $this->assertSame('unknown', I::menuTarget($link)['kind'], $link);
        }
    }

    public function testAnArticleWhoseMenuItemIsActiveNeedsEveryPossibleRouteToBePublic(): void
    {
        $item = static fn (string $link, bool $public = true, string $robots = ''): array => ['id' => 1, 'link' => $link, 'public' => $public, 'robots' => $robots, 'language' => '*'];
        $safe = static fn (array $items, string $articleRobots = '', string $global = ''): bool => I::articleRouteIsPublic(5, [9, 3], $items, $articleRobots, $global);

        $this->assertTrue($safe([]));
        $this->assertTrue($safe([$item('index.php?option=com_content&view=article&id=5'), $item('index.php?option=com_content&view=category&id=9')]));
        // A Registered or noindex item for exactly the article, its category or a parent category: not reported.
        $this->assertFalse($safe([$item('index.php?option=com_content&view=category&id=9'), $item('index.php?option=com_content&view=article&id=5', false)]));
        $this->assertFalse($safe([$item('index.php?option=com_content&view=category&layout=blog&id=3', false)]));
        $this->assertFalse($safe([$item('index.php?option=com_content&view=categories&id=9', false)]));
        $this->assertFalse($safe([$item('index.php?option=com_content&view=article&id=5', true, 'noindex, follow')]));
        $this->assertFalse($safe([$item('index.php?option=com_content&view=category&id=9')], '', 'noindex'));
        // The article's own robots value comes first, as in core.
        $this->assertTrue($safe([$item('index.php?option=com_content&view=article&id=5', true, 'noindex')], 'index, follow'));
        // Items for other articles, other categories or other components do not count.
        $this->assertTrue($safe([$item('index.php?option=com_content&view=article&id=6', false), $item('index.php?option=com_content&view=category&id=4', false),
            $item('index.php?option=com_contact&view=category&id=9', false), $item('index.php?option=com_content&view=featured', false)]));

        $ext = self::plugin('src/Extension/IndexNow.php');
        $this->assertStringContainsString('if ($this->isActiveMenuItem((int) $item->id)', $ext);
        $this->assertStringContainsString("&& !Rules::articleRouteIsPublic((int) \$row->id, \$this->publicCategoryChain((int) \$row->catid), \$this->componentMenuItems('com_content'), (string) \$row->robots, \$this->globalRobots())) {", $ext);
        $this->assertStringContainsString("if (!\$app->isClient('site')) {", $ext);
    }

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

    // D2. Shop products and the response of the endpoint -----------------------------------------------------------

    public function testOnlyHttp200And202CountAsAccepted(): void
    {
        $this->assertTrue(I::isAccepted(200));
        $this->assertTrue(I::isAccepted(202));

        foreach ([0, 201, 204, 301, 400, 403, 422, 429, 500] as $status) {
            $this->assertFalse(I::isAccepted($status), (string) $status);
        }
    }

    public function testJ2CommerceProductRobotsComeFromTheMenuNotFromTheArticle(): void
    {
        $this->assertSame('', I::productRobots('com_j2commerce', 'index, follow'));
        $this->assertSame('', I::productRobots('com_j2commerce', 'noindex, follow'));
        $this->assertSame('noindex, follow', I::productRobots('com_j2store', ' noindex, follow '));

        // An article that allows indexing does not lift the noindex of the J2Commerce product menu item.
        $this->assertFalse(I::mayIndex(I::effectiveRobots(I::productRobots('com_j2commerce', 'index, follow'), 'noindex, follow', '')));
        $this->assertTrue(I::mayIndex(I::effectiveRobots(I::productRobots('com_j2commerce', 'index, follow'), '', 'index, follow')));
        $this->assertFalse(I::mayIndex(I::effectiveRobots(I::productRobots('com_j2commerce', 'index, follow'), '', 'noindex')));
    }

    public function testShopMenuItemsAreTheProductACatalogueListOrSomethingElse(): void
    {
        $this->assertSame('product', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=product&id=7', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=product&id=8', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=product', 7));
        $this->assertSame('listing', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=products&catid=3', 7));
        $this->assertSame('listing', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=categories&id=0', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=carts', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2commerce', 'index.php?option=com_j2commerce&view=producttags&id=4', 7));

        $this->assertSame('product', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=products&task=view&id=7', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=products&task=view&id=8', 7));
        $this->assertSame('listing', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=products', 7));
        $this->assertSame('listing', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=products&catid[0]=3', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=categories', 7));
        $this->assertSame('other', I::shopMenuKind('com_j2store', 'index.php?option=com_j2store&view=checkout', 7));

        // An item of the other shop or of another component never counts.
        $this->assertSame('other', I::shopMenuKind('com_j2store', 'index.php?option=com_j2commerce&view=products', 7));
        $this->assertSame('other', I::shopMenuKind('com_content', 'index.php?option=com_content&view=products', 7));
    }

    public function testAProductIsReportedOnlyThroughPublicIndexableShopMenuItems(): void
    {
        $item = static fn (int $id, string $link, bool $public = true, string $robots = '', string $language = '*'): array
            => ['id' => $id, 'link' => $link, 'public' => $public, 'robots' => $robots, 'language' => $language];
        $pick = static fn (array $items, string $option = 'com_j2commerce', string $article = '', string $global = '', string $language = '*'): ?int
            => I::productMenuItem($option, 7, $items, $article, $global, $language);

        $list    = 'index.php?option=com_j2commerce&view=products&catid=3';
        $cats    = 'index.php?option=com_j2commerce&view=categories';
        $product = 'index.php?option=com_j2commerce&view=product&id=7';
        $cart    = 'index.php?option=com_j2commerce&view=carts';

        // Without a menu item of the shop the route cannot be established.
        $this->assertNull($pick([]));
        $this->assertNull($pick([$item(1, $cart)]));

        // A public catalogue list; a Registered cart or account item does not matter.
        $this->assertSame(2, $pick([$item(1, $cart, false), $item(2, $list)]));

        // One Registered or noindex catalogue list the router could choose: not reported.
        $this->assertNull($pick([$item(2, $list), $item(3, $cats, false)]));
        $this->assertNull($pick([$item(2, $list), $item(3, $cats, true, 'noindex, follow')]));

        // The item of exactly the product decides before any list.
        $this->assertSame(4, $pick([$item(3, $cats, false), $item(4, $product)]));
        $this->assertNull($pick([$item(2, $list), $item(4, $product, false)]));
        $this->assertNull($pick([$item(2, $list), $item(4, $product, true, 'noindex')]));
        $this->assertSame(2, $pick([$item(2, $list), $item(5, 'index.php?option=com_j2commerce&view=product&id=8', false)]));

        // Robots inherit: menu item, then the global configuration. The article does not decide for J2Commerce.
        $this->assertNull($pick([$item(2, $list)], 'com_j2commerce', '', 'noindex, nofollow'));
        $this->assertSame(2, $pick([$item(2, $list, true, 'index, follow')], 'com_j2commerce', '', 'noindex, nofollow'));
        $this->assertSame(2, $pick([$item(2, $list)], 'com_j2commerce', 'noindex', ''));
        $this->assertNull($pick([$item(2, $list, true, 'noindex')], 'com_j2commerce', 'index, follow', ''));

        // J2Store: the article's value is the most specific level.
        $store = 'index.php?option=com_j2store&view=products';
        $this->assertSame(6, $pick([$item(6, $store)], 'com_j2store'));
        $this->assertNull($pick([$item(6, $store)], 'com_j2store', 'noindex, follow'));
        $this->assertSame(6, $pick([$item(6, $store, true, 'noindex')], 'com_j2store', 'index, follow'));
        $this->assertNull($pick([$item(6, $store, false)], 'com_j2store'));
        $this->assertNull($pick([$item(2, $list)], 'com_j2store'), 'Items of the other shop do not route the product');

        // The item of the article's language first, then one for all languages, then any other.
        $this->assertSame(8, $pick([$item(7, $list, true, '', '*'), $item(8, $list, true, '', 'de-DE'), $item(9, $list, true, '', 'fr-FR')], 'com_j2commerce', '', '', 'de-DE'));
        $this->assertSame(7, $pick([$item(9, $list, true, '', 'fr-FR'), $item(7, $list, true, '', '*')], 'com_j2commerce', '', '', 'de-DE'));
        $this->assertSame(9, $pick([$item(9, $list, true, '', 'fr-FR')], 'com_j2commerce', '', '', 'de-DE'));
        $this->assertNull($pick([$item(8, $list, true, '', 'de-DE'), $item(9, $list, false, '', 'fr-FR')], 'com_j2commerce', '', '', 'de-DE'));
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

        // The POST lives in deliver(), which only ping() calls, after the checks and the request-local filter.
        $ping = substr($ext, strpos($ext, 'private function ping('), strpos($ext, 'private function deliver(') - strpos($ext, 'private function ping('));

        $this->assertSame(1, substr_count($ext, '$this->deliver('));
        $this->assertLessThan(strpos($ping, '$this->deliver('), strpos($ping, 'if ($reason !== Rules::OK) {'));
        $this->assertLessThan(strpos($ping, '$this->deliver('), strpos($ping, '$this->sent = array_merge($this->sent, $urls);'));
        $this->assertStringContainsString('array_diff(Rules::filterUrls($urls, $host), $this->sent)', $ping);
        $this->assertStringContainsString('if ($this->transport !== null) {', $ext);
        $this->assertStringContainsString('$ok   = Rules::isAccepted($code);', $ping);
    }

    public function testSavedContentIsHandledAfterTheShopStoredItsProduct(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString("'onContentAfterSave'    => ['onContentAfterSave', Priority::MIN],", $ext);
        $this->assertStringContainsString('use Joomla\\Event\\Priority;', $ext);
    }

    public function testHiddenProductsAndRestrictedShopRoutesAreNeverReported(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString("->where(\$db->quoteName('visibility') . ' = 1')", $ext);
        $this->assertStringContainsString('Rules::productMenuItem($option, (int) $product->id, $this->componentMenuItems($option)', $ext);
        $this->assertStringContainsString("'public'   => (int) \$row->access === 1,", $ext);
        $this->assertStringContainsString('Rules::productRobots($target[\'option\'], (string) $rows[0]->robots)', $ext);
        $this->assertStringContainsString(". '&Itemid=' . \$itemId", $ext);
    }

    public function testCategoryRobotsCountAndMenuAndCategoriesAreReadOncePerEvent(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString("return \$this->categoryRobots(\$target['id'], \$target['option']);", $ext);
        $this->assertStringContainsString("'c.metadata'", $ext);

        // One read per event and language, category or shop; every event starts with an empty batch.
        $this->assertSame(2, preg_match_all('~\$this->batch = \[\];\R\R\s+try \{~', $ext));

        foreach (["\$this->batch['menu'][\$language] = \$out;", "\$this->batch['chain'][\$cacheKey] = \$chain;", "\$this->batch['shop'][\$option] = \$out;"] as $needle) {
            $this->assertStringContainsString($needle, $ext);
        }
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
        $this->assertSame(I::OK, self::decide('https://www.example.com/', '', $this->key, 'https://api.indexnow.org/indexnow'));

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
        $this->assertStringContainsString('$target = $this->menuTargetRobots((string) $row->link);', $ext);
        $this->assertStringContainsString('if ($target === null || !Rules::mayIndex(Rules::effectiveRobots($target, $robots, $this->globalRobots())))', $ext);
    }

    public function testArticlesAreRoutedThroughAGuestMenuItemWithInheritedRobots(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString("->where(\$db->quoteName('access') . ' = 1')", $ext);
        $this->assertStringContainsString(". '&Itemid=' . (int) \$item->id;", $ext);
        $this->assertStringContainsString('Rules::effectiveRobots($row->robots, $item->robots, $this->globalRobots())', $ext);
        $this->assertStringContainsString("get('robots', '')", $ext);
    }

    public function testEveryPublicArticleStaysACandidateForItsProducts(): void
    {
        $ext  = self::plugin('src/Extension/IndexNow.php');
        $body = substr($ext, (int) strpos($ext, 'private function articleUrls('), 2200);
        $keep = strpos($body, '$public[(int) $row->id] = $row;');
        $skip = strpos($body, 'continue;');

        // Recorded before the first check that only decides the URL of the article itself.
        $this->assertNotFalse($keep);
        $this->assertNotFalse($skip);
        $this->assertLessThan($skip, $keep);
        $this->assertSame(1, substr_count($body, '$public[(int) $row->id] = $row;'));

        // The product is then judged by its own route: J2Commerce 6 ignores the noindex of the article.
        $list = [['id' => 7, 'link' => 'index.php?option=com_j2commerce&view=products', 'public' => true, 'robots' => '', 'language' => '*']];
        $this->assertSame(7, I::productMenuItem('com_j2commerce', 3, $list, 'noindex, follow', '', '*'));
        $list[0]['link'] = 'index.php?option=com_j2store&view=products';
        $this->assertNull(I::productMenuItem('com_j2store', 3, $list, 'noindex, follow', '', '*'));
        $this->assertSame(7, I::productMenuItem('com_j2store', 3, $list, '', '', '*'));
    }

    public function testAMenuItemOfADisabledComponentIsNotPublic(): void
    {
        $ext  = self::plugin('src/Extension/IndexNow.php');
        $body = substr($ext, (int) strpos($ext, 'private function menuTargetRobots('), 600);

        $this->assertStringContainsString("if (\$target['kind'] !== 'unknown' && !ComponentHelper::isEnabled(\$target['option'])) {\n            return null;", str_replace("\r\n", "\n", $body));
        $this->assertLessThan(strpos($body, 'switch ($target['), strpos($body, 'ComponentHelper::isEnabled('));

        // Every target that is checked names its component, so the check never asks for an empty one.
        foreach (['index.php?option=com_j2store&view=products', 'index.php?option=com_j2commerce&view=categories',
            'index.php?option=com_contact&view=featured', 'index.php?option=com_content&view=article&id=4'] as $link) {
            $target = I::menuTarget($link);
            $this->assertNotSame('unknown', $target['kind']);
            $this->assertNotSame('', $target['option']);
        }
    }

    public function testTheRequestOriginIsCheckedAndTheOldKeyFileGoesOnlyAfterTheSave(): void
    {
        $ext = self::plugin('src/Extension/IndexNow.php');

        $this->assertStringContainsString('$endpoint, $this->requestOrigin());', $ext);
        $this->assertStringContainsString("Uri::getInstance()->toString(['scheme', 'host', 'port'])", $ext);

        $before = substr($ext, strpos($ext, 'function onExtensionBeforeSave'), strpos($ext, 'function onExtensionAfterSave') - strpos($ext, 'function onExtensionBeforeSave'));
        $after  = substr($ext, strpos($ext, 'function onExtensionAfterSave'), strpos($ext, 'function arg(') - strpos($ext, 'function onExtensionAfterSave'));

        $this->assertStringNotContainsString('unlink', $before);
        $this->assertStringNotContainsString('file_put_contents', $ext);
        $this->assertLessThan(strpos($after, '@unlink('), strpos($after, 'Rules::writeKeyFile(JPATH_ROOT, $key)'));
    }

    public function testTheLogNeverCarriesTheKey(): void
    {
        $this->assertDoesNotMatchRegularExpression('~->log\([^;]*\$key~', self::plugin('src/Extension/IndexNow.php'));
    }
}
