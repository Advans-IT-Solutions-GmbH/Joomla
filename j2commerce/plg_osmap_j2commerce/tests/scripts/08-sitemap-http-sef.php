<?php
/**
 * SEF Sitemap HTTP Test for the OSMap J2Commerce Plugin
 *
 * Runs only in the dedicated SEF-enabled stacks (J2COMMERCE_SEF=1): the J5 stack
 * (docker-entrypoint.sh + docker-compose.sef.yml) and the J6 stack
 * (docker-entrypoint-j6.sh + docker-compose.joomla6-sef.yml). It makes a real
 * HTTP request to the live OSMap XML sitemap and asserts that the emitted product
 * URLs are correctly-formed SEF paths carrying the /de/ language prefix (no
 * index.php, no option=com_... query string).
 *
 * The multilingual fixture is what makes the language-prefix assertion
 * meaningful: a single-language fixture has no prefix that could go missing,
 * which is how the #176 regression slipped through (issue #99/#183).
 *
 * On J6 the fixture additionally installs the de-DE language pack and seeds
 * dedicated published de-DE product routes, so this suite also requires every
 * product URL to resolve directly with HTTP 200 and without a 301 redirect
 * (issue #185). The J5 SEF stack installs no language pack, so it asserts URL
 * generation only and logs the live status for diagnostics.
 *
 * On J6 the suite then builds a small real shop (product list menu item with
 * a category, subcategories with and without products) and proves the category
 * pages of the plugin option "category_nodes" against the running shop: every
 * category address of the sitemap answers 200 without a redirect, lists the
 * expected product and is the address the shop itself leads to, see
 * assertCategoryPages().
 */
define('_JEXEC', 1);

// This test only applies to the dedicated SEF-enabled stack. It is part of
// TEST_SCRIPTS, so `./run-tests.sh all` would otherwise run it on the standard
// non-SEF J5/J6 stacks where SEF is intentionally disabled and it would fail.
// Skip cleanly (exit 0) unless the SEF environment flag (J2COMMERCE_SEF=1) is set.
if (getenv('J2COMMERCE_SEF') !== '1') {
    // CI sets TEST_STRICT_SKIP=1 and runs this suite only against the SEF stacks,
    // where J2COMMERCE_SEF is always set. Without this branch a lost J2COMMERCE_SEF
    // would turn the two SEF jobs, and the official-* gates that need them, green
    // without running a single assertion.
    if (getenv('TEST_STRICT_SKIP') === '1') {
        fwrite(STDERR, "FAILED: this suite needs J2COMMERCE_SEF=1, but it is not set (TEST_STRICT_SKIP=1)\n");
        exit(1);
    }

    fwrite(STDOUT, "skipped: SEF env not set (J2COMMERCE_SEF=1 required)\n");
    exit(0);
}

define('JPATH_BASE', '/var/www/html');
require_once JPATH_BASE . '/includes/defines.php';
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST']   ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
require_once JPATH_BASE . '/includes/framework.php';
require_once __DIR__ . '/_osmap_bootstrap.php';

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

// The real OSMap library of the test image, so the plugin is dispatched against the real
// Collector and Item, not against stubs. Needed for the direct dispatch further down, which
// asserts what the PLUGIN emits instead of only what the finished sitemap shows.
osmap_ensure_classes();

spl_autoload_register(function (string $class): void {
    $prefix = 'Advans\\Plugin\\Osmap\\J2Commerce\\';
    $base   = JPATH_PLUGINS . '/osmap/j2commerce/src/';

    if (str_starts_with($class, $prefix)) {
        $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (file_exists($file)) {
            require_once $file;
        }
    }
});

if (file_exists(JPATH_PLUGINS . '/osmap/j2commerce/j2commerce.php')) {
    require_once JPATH_PLUGINS . '/osmap/j2commerce/j2commerce.php';
}

/**
 * Collector that records every node handed to printNode(). The empty constructor bypasses the
 * real Collector's SitemapInterface requirement; printNode() is all the plugin uses.
 */
class SefRecordingCollector extends \Alledia\OSMap\Sitemap\Collector
{
    /** @var object[] */
    public array $nodes = [];

    public function __construct()
    {
    }

    public function printNode($node): bool
    {
        $this->nodes[] = (object) $node;

        return true;
    }
}

class SitemapHttpSefTest
{
    private int $passed = 0;
    private int $failed = 0;
    private string $sitemapUrl = 'http://localhost/index.php?option=com_osmap&view=xml&id=1';
    private bool $isJ6;
    private DatabaseInterface $db;

    public function __construct()
    {
        $this->isJ6 = getenv('J2COMMERCE_STACK') === 'j6';
        $this->db   = Factory::getContainer()->get(DatabaseInterface::class);
    }

    public function run(): bool
    {
        echo "=== SEF Sitemap HTTP Tests (" . ($this->isJ6 ? 'J6' : 'J5') . ") ===\n\n";

        $this->test('SEF is enabled in this environment', function () {
            if (!class_exists('JConfig')) {
                require_once JPATH_BASE . '/configuration.php';
            }
            $cfg = new \JConfig();
            return !empty($cfg->sef);
        });

        $xml = $this->fetchSitemap();
        if ($xml === null) {
            echo "FATAL: Could not fetch sitemap\n";
            return false;
        }

        echo "Sitemap fetched (" . strlen($xml) . " bytes)\n";

        $urls = $this->extractUrls($xml);
        echo "URLs found in sitemap: " . count($urls) . "\n";
        foreach ($urls as $url) {
            echo "  - {$url}\n";
        }
        echo "\n";

        // The product <loc> values are produced by the real OSMap web request,
        // so their scheme+host is whatever the live Apache/Joomla stack emits
        // (here http://localhost). Deriving the expected base from the actual
        // response — instead of reconstructing it with Uri::root() in this CLI
        // process, which resolves the base differently outside a web request —
        // lets the test assert the real SEF response while staying host-agnostic.
        $cliRoot = rtrim(\Joomla\CMS\Uri\Uri::root(), '/');
        $root    = $this->baseFromUrls($urls) ?? $cliRoot;
        echo "Base derived from response: {$root} (CLI Uri::root(): {$cliRoot})\n\n";

        // Only dump the full sitemap response when debugging (OSMAP_SEF_DEBUG=1)
        // or when XML validation fails, to avoid bloating CI logs/artifacts.
        $xmlValid = str_contains($xml, '<urlset') && str_contains($xml, 'sitemaps.org');
        if (getenv('OSMAP_SEF_DEBUG') === '1' || !$xmlValid) {
            echo "Full sitemap response:\n" . $xml . "\n\n";
        }

        $this->test('Sitemap returns valid XML', function () use ($xmlValid) {
            return $xmlValid;
        });

        if ($this->isJ6) {
            $this->test('J6 SEF fixture omits hidden product menu children', function () {
                $query = method_exists($this->db, 'createQuery')
                    ? $this->db->createQuery()
                    : $this->db->getQuery(true);
                $query->select('COUNT(*)')
                    ->from('#__menu')
                    ->where('parent_id = 9001')
                    ->where('published = -2');

                return (int) $this->db->setQuery($query)->loadResult() === 0;
            });

            $this->test('J6 SEF fixture seeds dedicated published product routes', function () {
                $query = method_exists($this->db, 'createQuery')
                    ? $this->db->createQuery()
                    : $this->db->getQuery(true);
                $query->select('COUNT(*)')
                    ->from('#__menu')
                    ->where('id IN (9011, 9012)')
                    ->where('parent_id = 9001')
                    ->where('published = 1')
                    ->where('language = ' . $this->db->quote('de-DE'));

                return (int) $this->db->setQuery($query)->loadResult() === 2;
            });
        }

        $aliases = ['test-product-alpha', 'test-product-beta'];
        if (!$this->isJ6) {
            // The J5 fixture also emits the enabled menu-less product (9004)
            // through the direct-query path (mechanism 2). Assert its /de/ prefix
            // too, so a missing prefix on that path cannot leave this lane green.
            $aliases[] = 'test-product-nomenu';
        }
        $productUrlsAll = [];

        foreach ($aliases as $alias) {
            // Every <loc> of this product, not only the first one. The sitemap can
            // hold a second entry for the same product (a published menu item at the
            // same path, or a de-duplication that keys on something else). Checking
            // only the first match would make the assertions below depend on OSMap's
            // traversal order and would miss an unprefixed or unreachable duplicate,
            // which is exactly the #176 defect shape.
            $productUrlsAll[$alias] = $this->findUrls($urls, $alias);
            $this->test("Sitemap contains {$alias}", function () use ($productUrlsAll, $alias) {
                return $productUrlsAll[$alias] !== [];
            });
        }

        $this->test('Every product URL carries the /de/ language SEF prefix (#176/#183)', function () use ($productUrlsAll, $root) {
            foreach ($productUrlsAll as $alias => $matches) {
                if ($matches === []) {
                    return false;
                }

                foreach ($matches as $url) {
                    if ($url !== $root . '/de/shop/' . $alias) {
                        return false;
                    }
                }
            }
            return true;
        });

        $this->test('Product URLs contain no index.php and no option=com_ query', function () use ($productUrlsAll) {
            foreach ($productUrlsAll as $matches) {
                if ($matches === []) {
                    return false;
                }

                foreach ($matches as $url) {
                    if (str_contains($url, 'index.php') || str_contains($url, 'option=com_')) {
                        return false;
                    }
                }
            }
            return true;
        });

        // Issue #183/#185: every sitemap URL must resolve directly with HTTP 200,
        // not only after a 301 canonicalisation hop. The J6 SEF fixture builds the
        // full multilingual stack for that (de-DE language pack, plg_system_
        // languagefilter enabled, dedicated published de-DE product routes), so the
        // status is asserted there. The J5 SEF stack installs no language pack and
        // therefore proves URL *generation* only; its live status is logged for
        // diagnostics. The #176/#183 regression itself — a missing /de/ language
        // prefix — is caught by the URL-form assertions above on both stacks.
        // Every <loc> of a product is fetched, not only the first one. A second entry
        // for the same product would otherwise never be requested, and a redirect or
        // a 404 on it would stay invisible although the requirement is that every
        // sitemap product URL resolves directly.
        foreach ($productUrlsAll as $alias => $matches) {
            foreach ($matches as $position => $url) {
                $label = count($matches) > 1
                    ? $alias . ' [' . ($position + 1) . '/' . count($matches) . ']'
                    : $alias;

                $response = $this->httpResponse($url);
                echo "  (info) {$label}: {$response['status']}"
                    . ($response['location'] !== null ? " -> {$response['location']}" : '') . "\n";

                if (!$this->isJ6) {
                    continue;
                }

                $this->test("Product {$label} URL resolves directly with HTTP 200 (#183/#185)", function () use ($response) {
                    return $response['status'] === 200;
                });

                $this->test("Product {$label} URL resolves without a redirect (no 301, no Location header) (#183/#185)", function () use ($response) {
                    return $response['status'] !== 301 && $response['location'] === null;
                });
            }
        }

        $this->test('Disabled product is not in the SEF sitemap', function () use ($urls) {
            foreach ($urls as $u) {
                if (str_contains($u, 'test-product-disabled')) {
                    return false;
                }
            }
            return true;
        });

        $this->assertPluginEmitsThePrefix();

        if ($this->isJ6) {
            $this->assertCategoryPages($root);
        }

        echo "\n=== SEF Sitemap HTTP Test Summary ===\n";
        echo "Passed: {$this->passed}, Failed: {$this->failed}\n";
        return $this->failed === 0;
    }

    /**
     * The nodes the PLUGIN itself emits on this fixture, asserted separately from the sitemap.
     *
     * The assertions above read the live sitemap, and on the J6 SEF fixture that sitemap has two
     * sources for the same locations: the plugin's direct query and the published `com_content`
     * routes 9011/9012 that the fixture seeds under the shop item. Both produce
     * `/de/shop/<alias>`, and OSMap de-duplicates them, so every assertion above would still pass
     * if the plugin emitted nothing at all. That is the one thing this suite is about, so it is
     * asserted at the source: `getTree()` is dispatched directly, exactly as OSMap does it, and
     * the nodes it hands to the collector are examined.
     *
     * Only the PATH is compared, and the part of it that CLI adds is cut off first: outside a web
     * request `Uri::root()` resolves to the directory of this script. What remains is the language
     * prefix and the menu path, which is what #176 was about.
     */
    private function assertPluginEmitsThePrefix(): void
    {
        echo "\n--- Nodes the plugin itself emits (not the published routes) ---\n";

        $option = $this->isJ6 ? 'com_j2commerce' : 'com_j2store';
        $klasse = $this->isJ6
            ? 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew'
            : 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2Commerce';

        if (!class_exists($klasse)) {
            $this->test('Plugin class for this stack is available', function () {
                return false;
            });

            return;
        }

        $plugin = new $klasse(['params' => new \Joomla\Registry\Registry([])]);
        $plugin->setDatabase($this->db);

        // The parent's language comes from the fixture itself, it is not written in here. Row 9001
        // carries the wildcard '*', and that is the point: with a wildcard list menu the plugin
        // falls back to the product article's own language (the articles are de-DE), and only that
        // path produces the prefix for a product without a menu item of its own. A hard-coded
        // 'de-DE' here would take the shortcut and a regression in the fallback would stay unseen.
        $sprache = (string) ($this->menuLanguage(9001) ?? '*');
        echo "    (parent language from the fixture: {$sprache})\n";

        $collector = new SefRecordingCollector();
        $parent    = osmap_make_item([
            'id'         => 9001,
            'link'       => 'index.php?option=' . $option . '&view=products',
            'component'  => $option,
            'path'       => 'shop',
            'browserNav' => 0,
            'language'   => $sprache,
        ]);

        $plugin->getTree($collector, $parent, new \Joomla\Registry\Registry([]));

        // In CLI Uri::root() resolves to the directory of this script, so every link carries that
        // as its path prefix. It is cut off, otherwise the comparison would be about the path of
        // the test file instead of the path of the product.
        $cliBasis = rtrim((string) (parse_url(\Joomla\CMS\Uri\Uri::root(), PHP_URL_PATH) ?? ''), '/');

        $pfade = [];
        foreach ($collector->nodes as $node) {
            $link = (string) ($node->link ?? '');
            $pfad = (string) (parse_url($link, PHP_URL_PATH) ?? '');

            if ($cliBasis !== '' && str_starts_with($pfad, $cliBasis)) {
                $pfad = substr($pfad, strlen($cliBasis));
            }

            $pfade[] = $pfad;
            echo "    - {$pfad}\n";
        }

        $this->test('The plugin emits product nodes of its own on this fixture', function () use ($pfade) {
            return $pfade !== [];
        });

        foreach (['test-product-alpha', 'test-product-beta'] as $alias) {
            $this->test("The plugin emits {$alias} with the /de/ prefix", function () use ($pfade, $alias) {
                foreach ($pfade as $pfad) {
                    if ($pfad === '/de/shop/' . $alias) {
                        return true;
                    }
                }

                return false;
            });
        }

        $this->test('No node the plugin emits lacks the /de/ prefix', function () use ($pfade) {
            foreach ($pfade as $pfad) {
                if (!str_starts_with($pfad, '/de/')) {
                    return false;
                }
            }

            return $pfade !== [];
        });
    }

    /**
     * Category pages over HTTP on a real J2Commerce 6 shop fixture (J6 only).
     *
     * The plugin derives the address of a category page from the menu rows, by
     * the rules of the shop router. This section proves the result against the
     * running shop instead of against those rules: every category address the
     * sitemap lists is requested without following redirects, has to answer
     * 200 and to list the expected product, and has to be the address the shop
     * itself leads to from the plain, non-SEF link of that category.
     *
     * Fixture, built here and removed again:
     *
     *   menu item "osmapcat-shop" (main menu, language All), product list of
     *   └── Osmapcat Root
     *       ├── Osmapcat A        one product
     *       ├── Osmapcat Empty    no product
     *       ├── Osmapcat Clash    one product; a product in the root category
     *       │                     has the same alias
     *       └── Osmapcat B        no product of its own
     *           └── Osmapcat B1   one product
     *
     * The site runs with one published content language, the language filter
     * on and the language code in the URL. No category has a menu item of its
     * own in the first part; the second part adds a product list menu item of
     * exactly "Osmapcat A" in a menu that is not part of the sitemap.
     */
    private function assertCategoryPages(string $root): void
    {
        echo "\n--- Category pages over HTTP (plugin option category_nodes) ---\n";

        $this->bootSiteApplication();

        $db       = $this->db;
        $restore  = [];
        $seeded   = [];
        $option   = 'index.php?option=com_j2commerce';
        $plugin   = $this->extensionRow('plugin', 'osmap', 'j2commerce');
        $sef      = $this->extensionRow('plugin', 'system', 'sef');
        $shopComp = $this->extensionRow('component', '', 'com_j2commerce');

        if ($plugin === null || $shopComp === null) {
            $this->test('Plugin and shop component rows are available', fn () => false);

            return;
        }

        try {
            // One published content language: every other one is unpublished
            // for the duration of this section.
            $default = (string) ((json_decode((string) ($this->extensionRow('component', '', 'com_languages')->params ?? ''), true) ?: [])['site'] ?? 'en-GB');
            $others  = $db->setQuery(
                $this->query()->select($db->quoteName('lang_id'))->from($db->quoteName('#__languages'))
                    ->where($db->quoteName('published') . ' = 1')
                    ->where($db->quoteName('lang_code') . ' <> ' . $db->quote($default))
            )->loadColumn();

            foreach ($others as $languageId) {
                $restore[] = fn () => $db->setQuery('UPDATE ' . $db->quoteName('#__languages') . ' SET ' . $db->quoteName('published') . ' = 1 WHERE ' . $db->quoteName('lang_id') . ' = ' . (int) $languageId)->execute();
                $db->setQuery('UPDATE ' . $db->quoteName('#__languages') . ' SET ' . $db->quoteName('published') . ' = 0 WHERE ' . $db->quoteName('lang_id') . ' = ' . (int) $languageId)->execute();
            }

            $prefix = osmap_wildcard_url_prefix($db);
            echo "    (default language {$default}, URL prefix '{$prefix}')\n";

            $this->test('The fixture site carries the language code in the URL', fn () => $prefix !== '');

            // The shop redirects a plain link to the address its router builds
            // when Joomla enforces SEF URLs; that redirect is the oracle below.
            if ($sef !== null) {
                $restore[] = fn () => $this->setExtensionParams((int) $sef->extension_id, (string) $sef->params);
                $sefParams = json_decode((string) $sef->params, true) ?: [];
                $sefParams['enforcesef'] = 1;
                $this->setExtensionParams((int) $sef->extension_id, json_encode($sefParams));
            }

            $restore[] = fn () => $this->setExtensionParams((int) $plugin->extension_id, (string) $plugin->params);

            // Categories, products and the shop menu item.
            $cat = [];
            foreach ([
                'root'  => [null, 'Osmapcat Root'],
                'a'     => ['root', 'Osmapcat A'],
                'empty' => ['root', 'Osmapcat Empty'],
                'b'     => ['root', 'Osmapcat B'],
                'b1'    => ['b', 'Osmapcat B1'],
                'clash' => ['root', 'Osmapcat Clash'],
            ] as $key => [$parentKey, $title]) {
                $cat[$key] = $this->seed($seeded, '#__categories', 'id', [
                    'parent_id' => $parentKey === null ? 1 : $cat[$parentKey], 'extension' => 'com_content',
                    'title' => $title, 'alias' => strtolower(str_replace(' ', '-', $title)), 'path' => '',
                    'published' => 1, 'access' => 1, 'language' => '*', 'level' => 1, 'lft' => 0, 'rgt' => 0,
                    'params' => '{}', 'metadata' => '{}', 'created_user_id' => 42,
                ]);
            }

            $rebuildCategories = function () use ($db): void {
                if (!(new \Joomla\CMS\Table\Category($db))->rebuild()) {
                    throw new \RuntimeException('Category rebuild failed');
                }
            };
            $rebuildMenu = function () use ($db): void {
                if (!(new \Joomla\CMS\Table\Menu($db))->rebuild()) {
                    throw new \RuntimeException('Menu rebuild failed');
                }
            };
            $rebuildCategories();

            // "Osmapcat Clash" is a category with a product, and a product of
            // the same alias lies directly in the root category: the shop
            // reads that address as the product.
            $titles = [
                'a' => 'Osmapcat Product One', 'b1' => 'Osmapcat Product Two',
                'clash' => 'Osmapcat Product Three', 'root' => 'Osmapcat Clash',
            ];
            foreach ($titles as $key => $title) {
                $this->seedProduct($seeded, $title, $cat[$key]);
            }

            $menuRootId = (int) $db->setQuery(
                $this->query()->select($db->quoteName('id'))->from($db->quoteName('#__menu'))->where($db->quoteName('parent_id') . ' = 0')
            )->loadResult();
            $menuItem = fn (string $menutype, string $alias, string $link): array => [
                'menutype' => $menutype, 'title' => $alias, 'alias' => $alias, 'path' => $alias, 'link' => $link,
                'type' => 'component', 'published' => 1, 'parent_id' => $menuRootId, 'level' => 1,
                'component_id' => (int) $shopComp->extension_id, 'language' => '*', 'access' => 1, 'client_id' => 0,
                'params' => '{}', 'img' => '', 'lft' => 0, 'rgt' => 0, 'home' => 0,
            ];
            $this->seed($seeded, '#__menu', 'id', $menuItem('mainmenu', 'osmapcat-shop', $option . '&view=products&catid=' . $cat['root']));
            $rebuildMenu();

            $shop     = $root . $prefix . '/osmapcat-shop';
            $expected = [
                'a'  => $this->shopCategoryAddress($shop, '/osmapcat-a', $cat['a']),
                'b'  => $this->shopCategoryAddress($shop, '/osmapcat-b', $cat['b']),
                'b1' => $this->shopCategoryAddress($shop, '/osmapcat-b/osmapcat-b1', $cat['b1']),
            ];
            // What each category page has to list: its own product, or the one
            // of its subcategory within the shop's default depth.
            $lists = ['a' => $titles['a'], 'b' => $titles['b1'], 'b1' => $titles['b1']];

            // A shop that keeps the category in the query gives "Osmapcat
            // Clash" an address of its own, which no product alias can take.
            if (str_contains($expected['a'], '?')) {
                $expected['clash'] = $shop . '?view=products&catid=' . $cat['clash'];
                $lists['clash']    = $titles['clash'];
            }

            $sitemapWith = function (?int $value) use ($plugin): array {
                $params = json_decode((string) $plugin->params, true) ?: [];
                unset($params['category_nodes']);

                if ($value !== null) {
                    $params['category_nodes'] = $value;
                }

                $this->setExtensionParams((int) $plugin->extension_id, json_encode((object) $params));

                // A query parameter of its own per request: the stack enables
                // every plugin, the page cache included, which would answer
                // with the sitemap of an earlier state.
                return $this->extractUrls((string) $this->fetchSitemap('&osmapcat=' . bin2hex(random_bytes(4))));
            };

            $missing = $sitemapWith(null);
            $off     = $sitemapWith(0);
            $on      = $sitemapWith(1);

            echo "    sitemap with the option on:\n";
            foreach ($on as $url) {
                echo "      - {$url}\n";
            }

            $this->test('Option missing: the sitemap lists the shop menu item and no category page', function () use ($missing, $shop, $expected) {
                return in_array($shop, $missing, true) && array_intersect($missing, $expected) === [];
            });

            // The product addresses are built as before this option existed;
            // their live status is logged, not asserted here.
            foreach ($this->findUrls($missing, '/osmapcat-product-') as $url) {
                echo "  (info) product address {$url}: " . $this->httpResponse($url)['status'] . "\n";
            }

            $this->test('Option off: sitemap identical to the sitemap without the option', fn () => $off === $missing && $off !== []);

            $this->test('Option on: exactly the expected category pages are added, everything else is unchanged and in the same order', function () use ($on, $off, $expected) {
                return array_values(array_diff($on, $expected)) === $off
                    && array_values(array_intersect($on, $expected)) === array_values($expected);
            });

            $this->test('Option on: the empty category is not listed', fn () => $this->findUrls($on, 'osmapcat-empty') === []);

            $this->test('Option on: the shop menu item itself is listed once', fn () => count(array_keys($on, $shop, true)) === 1);

            $clash         = $shop . '/osmapcat-clash';
            $clashResponse = $this->httpResponse($clash);
            echo "  (info) {$clash}: {$clashResponse['status']}\n";

            $this->test('Category with the alias of a product in the category above: the address stays the product, listed once', function () use ($on, $off, $clash) {
                return count(array_keys($on, $clash, true)) === 1 && count(array_keys($off, $clash, true)) === 1;
            });

            $this->test('That address shows the product, not the product list of the category', function () use ($clashResponse, $titles) {
                return $clashResponse['status'] === 200 && !str_contains($clashResponse['body'], $titles['clash']);
            });

            foreach ($expected as $key => $url) {
                $this->assertCategoryPage("Category {$key}", $url, $lists[$key], $cat[$key], $prefix, $root);
            }

            // A product list menu item of exactly "Osmapcat A" in a menu that
            // is not part of the sitemap: the shop addresses the category by
            // that menu item, and so does the sitemap.
            $this->seed($seeded, '#__menu_types', 'id', [
                'menutype' => 'osmapcat-other', 'title' => 'Osmapcat Other', 'description' => '', 'client_id' => 0,
            ]);
            $this->seed($seeded, '#__menu', 'id', $menuItem('osmapcat-other', 'osmapcat-direct', $option . '&view=products&catid=' . $cat['a']));
            $rebuildMenu();

            $competing = $sitemapWith(1);
            $direct    = $root . $prefix . '/osmapcat-direct';

            echo "    sitemap with the competing menu item:\n";
            foreach ($this->findUrls($competing, 'osmapcat-') as $url) {
                echo "      - {$url}\n";
            }

            $this->test('Competing product list menu item: the category is listed under that menu item, once', function () use ($competing, $direct, $expected) {
                return count(array_keys($competing, $direct, true)) === 1 && !in_array($expected['a'], $competing, true);
            });

            $this->test('Competing product list menu item: the other category pages keep their address', function () use ($competing, $expected) {
                foreach ($expected as $key => $url) {
                    if ($key !== 'a' && !in_array($url, $competing, true)) {
                        return false;
                    }
                }

                return true;
            });

            $this->assertCategoryPage('Category a under its own menu item', $direct, $titles['a'], $cat['a'], $prefix, $root);

            // A second product list menu item, on "Osmapcat B": the shop menu
            // item sits on the root category, this one on a category between
            // the root and "Osmapcat B1". The shop addresses B1 below the
            // menu item of the nearest parent category.
            $this->seed($seeded, '#__menu', 'id', $menuItem('osmapcat-other', 'osmapcat-branch', $option . '&view=products&catid=' . $cat['b']));
            $rebuildMenu();

            $nested   = $sitemapWith(1);
            $branch   = $root . $prefix . '/osmapcat-branch';
            $branchB1 = $this->shopCategoryAddress($branch, '/osmapcat-b1', $cat['b1']);

            echo "    sitemap with the product list menu item of a parent category:\n";
            foreach ($this->findUrls($nested, 'osmapcat-') as $url) {
                echo "      - {$url}\n";
            }

            $this->test('Product list menu item of a parent category: that category is listed under it, once', function () use ($nested, $branch, $expected) {
                return count(array_keys($nested, $branch, true)) === 1 && !in_array($expected['b'], $nested, true);
            });

            $this->test('Product list menu item of a parent category: the category below is listed under it, once', function () use ($nested, $branchB1, $expected) {
                return count(array_keys($nested, $branchB1, true)) === 1 && !in_array($expected['b1'], $nested, true);
            });

            $this->assertCategoryPage('Category b under its own menu item', $branch, $titles['b1'], $cat['b'], $prefix, $root);
            $this->assertCategoryPage('Category b1 below the menu item of its parent category', $branchB1, $titles['b1'], $cat['b1'], $prefix, $root);
        } catch (\Throwable $e) {
            $this->test('Category page fixture: ' . $e->getMessage(), fn () => false);
        } finally {
            foreach (array_reverse($seeded) as [$table, $key, $id]) {
                $db->setQuery('DELETE FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName($key) . ' = ' . (int) $id)->execute();
            }

            foreach (array_reverse($restore) as $undo) {
                $undo();
            }

            try {
                (new \Joomla\CMS\Table\Category($db))->rebuild();
                (new \Joomla\CMS\Table\Menu($db))->rebuild();
            } catch (\Throwable $e) {
                echo "    (rebuild after cleanup failed: {$e->getMessage()})\n";
            }
        }
    }

    /**
     * One category address from the sitemap against the running shop: 200
     * without a redirect, the expected product on the page, a canonical link
     * (when the page has one) that points at the page itself, and the same
     * address as the one the shop leads to from the plain link of the category.
     */
    private function assertCategoryPage(string $label, string $url, string $product, int $catid, string $prefix, string $root): void
    {
        $response = $this->httpResponse($url);
        echo "  (info) {$label}: {$url} -> {$response['status']}"
            . ($response['location'] !== null ? " -> {$response['location']}" : '') . "\n";

        $this->test("{$label}: address answers 200 without a redirect", function () use ($response) {
            return $response['status'] === 200 && $response['location'] === null;
        });

        $this->test("{$label}: the page lists the expected product", function () use ($response, $product) {
            $found = str_contains($response['body'], $product);

            if (!$found) {
                echo "    (page body, first 600 characters of the text: "
                    . substr(trim(preg_replace('/\s+/', ' ', strip_tags($response['body']))), 0, 600) . ")\n";
            }

            return $found;
        });

        $canonical = $this->canonicalOf($response['body']);
        echo "    (canonical: " . ($canonical ?? 'none') . ")\n";

        $this->test("{$label}: a canonical link, when present, points at the page itself", function () use ($canonical, $url) {
            return $canonical === null || rtrim($canonical, '/') === $url;
        });

        // The shop's own address: the plain link of the category, followed
        // until the shop answers. With enforced SEF URLs Joomla redirects it to
        // the address the shop router builds, but only when that address has
        // no query (plg_system_sef, enforceSEF()). Where the plain link
        // answers itself (J2Commerce 6.7.1 and later), the canonical link of
        // that page names the address the shop leads to. That page does not
        // pick a menu item of exactly the category or of a nearer parent
        // category, though: its canonical link stays on the first product
        // list menu item with the category in the query. A listed address on
        // such a menu item counts when that canonical link names the same
        // category, and the listed address itself is its own canonical link
        // (checked above).
        $own  = $root . '/index.php?option=com_j2commerce&view=products&catid=' . $catid . '&lang=' . ltrim($prefix, '/');
        $hops = [];
        $step = null;

        for ($i = 0; $i < 5; $i++) {
            $step   = $this->httpResponse($own);
            $hops[] = $own . ' [' . $step['status'] . ']';

            if ($step['status'] < 300 || $step['status'] >= 400 || $step['location'] === null) {
                break;
            }

            $own = str_starts_with($step['location'], 'http') ? $step['location'] : $root . '/' . ltrim($step['location'], '/');
        }

        $ownCanonical = $step !== null && $step['status'] === 200 ? $this->canonicalOf($step['body']) : null;
        echo "    (shop's own address: " . implode(' -> ', $hops)
            . ($ownCanonical !== null ? ", canonical {$ownCanonical}" : '') . ")\n";

        $sameCategory = false;
        if (
            $ownCanonical !== null && $canonical !== null && rtrim($canonical, '/') === $url
            && str_contains($own, 'option=com_j2commerce')
        ) {
            parse_str((string) parse_url($ownCanonical, PHP_URL_QUERY), $ownVars);
            $sameCategory = ($ownVars['view'] ?? '') === 'products' && (int) ($ownVars['catid'] ?? 0) === $catid;
        }

        $this->test("{$label}: it is the address the shop itself leads to", function () use ($own, $ownCanonical, $url, $sameCategory) {
            return rtrim($own, '/') === $url
                || ($ownCanonical !== null && rtrim($ownCanonical, '/') === $url)
                || $sameCategory;
        });
    }

    /**
     * The canonical link of a page, or null when it has none.
     */
    private function canonicalOf(string $body): ?string
    {
        if (preg_match('#<link[^>]+rel=["\']canonical["\'][^>]*>#i', $body, $tag)
            && preg_match('#href=["\']([^"\']+)["\']#i', $tag[0], $href)) {
            return html_entity_decode($href[1], ENT_QUOTES, 'UTF-8');
        }

        return null;
    }

    /**
     * The address the shop gives the product list of a category below a
     * product list menu item. Up to J2Commerce 6.7.0 that is the menu address
     * with the category path appended; since 6.7.1 the router keeps a
     * category without a menu item of its own in the query and names
     * `<menu>?view=products&catid=<id>` as the canonical link of the path
     * address. The path address is asked which of the two it is.
     */
    private function shopCategoryAddress(string $menuUrl, string $path, int $catid): string
    {
        $query     = $menuUrl . '?view=products&catid=' . $catid;
        $canonical = $this->canonicalOf($this->httpResponse($menuUrl . $path)['body']);

        return $canonical !== null && rtrim($canonical, '/') === $query ? $query : $menuUrl . $path;
    }

    /**
     * Inserts a row with a safe value for every NOT NULL column without a
     * default, records it for the cleanup and returns its id.
     */
    private function seed(array &$seeded, string $table, string $key, array $values): int
    {
        $columns = $this->db->getTableColumns($table, false);
        $now     = Factory::getDate('-1 day')->toSql();
        $row     = [];

        foreach ($columns as $name => $info) {
            $extra = strtolower((string) ($info->Extra ?? ''));

            if (str_contains($extra, 'auto_increment') || strtoupper((string) ($info->Null ?? 'YES')) === 'YES' || ($info->Default ?? null) !== null) {
                continue;
            }

            $type = strtolower((string) ($info->Type ?? 'varchar'));

            if (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|bit|year)/', $type)) {
                $row[$name] = 0;
            } elseif (str_starts_with($type, 'date') || str_starts_with($type, 'timestamp')) {
                $row[$name] = $now;
            } elseif (str_starts_with($type, 'enum') && preg_match("/^enum\\('([^']*)'/i", (string) $info->Type, $m)) {
                $row[$name] = $m[1];
            } else {
                $row[$name] = '';
            }
        }

        foreach ($values as $name => $value) {
            if (isset($columns[$name])) {
                $row[$name] = $value;
            }
        }

        $row = (object) $row;
        $this->db->insertObject($table, $row, $key);

        $id       = (int) $row->$key;
        $seeded[] = [$table, $key, $id];

        return $id;
    }

    /**
     * A published article with an enabled, visible shop product and its master
     * variant, which is what the shop needs to list and render a product.
     */
    private function seedProduct(array &$seeded, string $title, int $catid): void
    {
        $now       = Factory::getDate('-1 day')->toSql();
        $articleId = $this->seed($seeded, '#__content', 'id', [
            'title' => $title, 'alias' => strtolower(str_replace(' ', '-', $title)), 'introtext' => '<p>' . $title . '</p>',
            'fulltext' => '', 'state' => 1, 'catid' => $catid, 'created' => $now, 'created_by' => 42, 'modified' => $now,
            'publish_up' => $now, 'access' => 1, 'language' => '*', 'metadata' => '{}', 'attribs' => '{}', 'images' => '{}',
            'urls' => '{}', 'featured' => 0, 'version' => 1,
        ]);
        $productId = $this->seed($seeded, '#__j2commerce_products', 'j2commerce_product_id', [
            'product_source_id' => $articleId, 'product_source' => 'com_content', 'product_type' => 'simple',
            'visibility' => 1, 'enabled' => 1, 'taxprofile_id' => 0, 'params' => '{}', 'created_on' => $now, 'modified_on' => $now,
        ]);
        $variantId = $this->seed($seeded, '#__j2commerce_variants', 'j2commerce_variant_id', [
            'product_id' => $productId, 'is_master' => 1, 'sku' => 'OSMAPCAT-' . $productId, 'price' => 10,
            'manage_stock' => 0, 'availability' => 1, 'allow_backorder' => 0, 'quantity_restriction' => 0, 'shipping' => 0,
            'params' => '{}', 'created_on' => $now, 'modified_on' => $now,
        ]);

        if (in_array($this->db->getPrefix() . 'j2commerce_productquantities', $this->db->getTableList(), true)) {
            $this->seed($seeded, '#__j2commerce_productquantities', 'j2commerce_productquantity_id', [
                'variant_id' => $variantId, 'quantity' => 10,
            ]);
        }
    }

    /**
     * A site application for this CLI process, which Joomla's table classes
     * need for the nested-set rebuilds. Built the way the fixture script of
     * this stack builds it (docker-entrypoint-j6.sh).
     */
    private function bootSiteApplication(): void
    {
        try {
            if (Factory::getApplication() !== null) {
                return;
            }
        } catch (\Throwable $e) {
            // None yet.
        }

        $container = Factory::getContainer();
        $input     = null;

        foreach (['Joomla\\CMS\\Input\\Input', 'Joomla\\Input\\Input'] as $inputClass) {
            try {
                if ($container->has($inputClass)) {
                    $input = $container->get($inputClass);
                    break;
                }
            } catch (\Throwable $e) {
                // Try the next candidate.
            }
        }

        $app = new \Joomla\CMS\Application\SiteApplication($input, $container->get('config'), null, $container);
        $app->setDispatcher($container->get(\Joomla\Event\DispatcherInterface::class));
        Factory::$application = $app;
    }

    private function query()
    {
        return method_exists($this->db, 'createQuery') ? $this->db->createQuery() : $this->db->getQuery(true);
    }

    /**
     * extension_id and params of one #__extensions row. Null when it is absent.
     */
    private function extensionRow(string $type, string $folder, string $element): ?object
    {
        $db    = $this->db;
        $query = $this->query()
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote($type))
            ->where($db->quoteName('element') . ' = ' . $db->quote($element));

        if ($folder !== '') {
            $query->where($db->quoteName('folder') . ' = ' . $db->quote($folder));
        }

        return $db->setQuery($query)->loadObject() ?: null;
    }

    private function setExtensionParams(int $extensionId, string $params): void
    {
        $db = $this->db;
        $db->setQuery(
            $this->query()->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($params))
                ->where($db->quoteName('extension_id') . ' = ' . $extensionId)
        )->execute();
    }

    /**
     * The language of a menu row, as the fixture wrote it. Null when the row is absent.
     */
    private function menuLanguage(int $id): ?string
    {
        $query = method_exists($this->db, 'createQuery')
            ? $this->db->createQuery()
            : $this->db->getQuery(true);
        $query->select($this->db->quoteName('language'))
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('id') . ' = ' . (int) $id);

        $sprache = $this->db->setQuery($query)->loadResult();

        return $sprache === null ? null : (string) $sprache;
    }

    /**
     * Every sitemap URL that mentions the needle, in document order.
     *
     * @return string[]
     */
    private function findUrls(array $urls, string $needle): array
    {
        $matches = [];

        foreach ($urls as $u) {
            if (str_contains($u, $needle)) {
                $matches[] = $u;
            }
        }

        return $matches;
    }

    /**
     * Returns the direct HTTP response for $url without following redirects.
     * This lets the test distinguish a real 200 from a URL that only resolves
     * after a 301 canonicalisation hop. Returns status 0 when the host is
     * unreachable.
     *
     * @return array{status:int, location:?string, body:string}
     */
    private function httpResponse(string $url): array
    {
        $ctx = stream_context_create(['http' => [
            'method'          => 'GET',
            'timeout'         => 30,
            'follow_location' => 0,
            'ignore_errors'   => true,
        ]]);

        // Reset so a request that fails before receiving any response cannot
        // report the previous request's headers (the wrapper only repopulates
        // $http_response_header on a completed response).
        $http_response_header = [];
        $status               = 0;
        $location             = null;

        $body = @file_get_contents($url, false, $ctx);

        if ($body === false && empty($http_response_header)) {
            return ['status' => 0, 'location' => null, 'body' => ''];
        }

        foreach (($http_response_header ?? []) as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $status = (int) $m[1];
            }
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, strlen('Location:')));
            }
        }

        return ['status' => $status, 'location' => $location, 'body' => (string) $body];
    }

    private function baseFromUrls(array $urls): ?string
    {
        foreach ($urls as $u) {
            if (preg_match('#^(https?://[^/]+)#i', $u, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    private function fetchSitemap(string $suffix = ''): ?string
    {
        for ($i = 0; $i < 6; $i++) {
            $ctx = stream_context_create(['http' => [
                'timeout'         => 30,
                'follow_location' => 1,
                'ignore_errors'   => true,
            ]]);
            $body = @file_get_contents($this->sitemapUrl . $suffix, false, $ctx);
            if ($body !== false && strlen($body) > 0) {
                return $body;
            }
            echo "Waiting for Apache... ({$i})\n";
            sleep(5);
        }
        return null;
    }

    private function extractUrls(string $xml): array
    {
        $urls = [];
        if (preg_match_all('/<loc>(.*?)<\/loc>/s', $xml, $matches)) {
            foreach ($matches[1] as $raw) {
                $url = trim($raw);
                if (str_starts_with($url, '<![CDATA[') && str_ends_with($url, ']]>')) {
                    $url = substr($url, 9, -3);
                }
                $url = html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8');
                $urls[] = $url;
            }
        }
        return $urls;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            if ($fn()) { echo "✓ {$name}\n"; $this->passed++; }
            else       { echo "✗ {$name}\n"; $this->failed++; }
        } catch (\Throwable $e) {
            echo "✗ {$name} - Error: {$e->getMessage()}\n";
            $this->failed++;
        }
    }
}

$test = new SitemapHttpSefTest();
exit($test->run() ? 0 : 1);
