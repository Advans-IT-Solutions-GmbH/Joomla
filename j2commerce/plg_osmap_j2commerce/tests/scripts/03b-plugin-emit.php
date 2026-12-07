<?php
/**
 * @package     J2Commerce.OSMap
 * Plugin Emit Tests for OSMap J2Commerce Plugin
 *
 * Exercises the product emit paths (category list, full list, product URL
 * construction) through the plugin's public OSMap entry point getTree(), the
 * method OSMap itself calls for every matching menu item, against real fixture
 * data.
 *
 * Covers issue #99: missing test coverage for emit methods and URL edge cases.
 */

define('_JEXEC', 1);
define('JPATH_BASE', '/var/www/html');

require_once JPATH_BASE . '/includes/defines.php';
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST']   ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
require_once JPATH_BASE . '/includes/framework.php';

require_once __DIR__ . '/_osmap_bootstrap.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

// Load the REAL OSMap library (Collector, Item) installed in the test image so
// the emit path runs against real OSMap classes, not stubs. Stubs are only used
// if OSMap could not be loaded at all.
$REAL_OSMAP = osmap_ensure_classes();
echo 'Real OSMap library loaded: ' . ($REAL_OSMAP ? 'yes' : 'NO (stubs)') . "\n";

// Register plugin PSR-4 namespace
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
 * Collector that records all nodes passed to printNode(). Extends the real
 * OSMap Collector (or the fallback stub) with a signature-compatible override.
 * The empty constructor bypasses the real Collector's SitemapInterface
 * requirement — only printNode() is exercised here.
 */
class RecordingCollector extends \Alledia\OSMap\Sitemap\Collector
{
    public array $nodes = [];
    public function __construct() {}
    public function printNode($node): bool
    {
        $this->nodes[] = (object) $node;
        return true;
    }
}

class PluginEmitTest
{
    private const MAIN_CLASS = 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2Commerce';
    private const NEW_CLASS  = 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew';

    private DatabaseInterface $db;
    private int $passed = 0;
    private int $failed = 0;
    private bool $isJ6;
    private string $productsTable;

    public function __construct()
    {
        $this->db            = Factory::getContainer()->get(DatabaseInterface::class);
        $this->isJ6          = (getenv('J2COMMERCE_STACK') === 'j6');
        $this->productsTable = $this->isJ6 ? '#__j2commerce_products' : '#__j2store_products';
    }

    /**
     * The plugin class that handles the shop component of this stack: the
     * J2Store class reads #__j2store_products, the J2Commerce 6 subclass reads
     * #__j2commerce_products. No property is changed from outside.
     */
    private function stackClass(): string
    {
        return $this->isJ6 ? self::NEW_CLASS : self::MAIN_CLASS;
    }

    private function makePlugin(?string $class = null): object
    {
        $class  = $class ?? $this->stackClass();
        $plugin = new $class(['params' => new Registry([])]);
        $plugin->setDatabase($this->db);

        return $plugin;
    }

    /**
     * A plugin whose product loading returns the given rows. Only the data
     * source is replaced (protected loadProducts()); getTree() and the URL
     * construction in printProductNode() run unchanged. This is the only way
     * to feed aliases that a real article cannot have (e.g. a leading slash)
     * without reaching into private members.
     *
     * The language a '*' product is served under is pinned to "no prefix",
     * because these tests are about the path and the site's language filter
     * state differs between stacks; testWildcardLanguage() covers the real
     * lookup.
     *
     * @param object[] $products
     */
    private function makePluginWithProducts(array $products): object
    {
        return $this->makeRoutingPlugin($products, false, null, '');
    }

    /**
     * Like makePluginWithProducts(), but with the category-path routing of the
     * J2Commerce 6 stack switched on or off, optionally with the category paths
     * (#__categories.path by id) taken from a fixture map instead of the
     * database, and with the '*' language either pinned ($wildcardLanguage) or
     * read from the site (null). getTree() and printProductNode() run
     * unchanged.
     *
     * @param object[]                   $products
     * @param array<int, string>|null    $categoryPaths
     */
    private function makeRoutingPlugin(
        array $products,
        bool $categoryPathInUrl,
        ?array $categoryPaths = null,
        ?string $wildcardLanguage = ''
    ): object {
        $plugin = new class (['params' => new Registry([])]) extends \Advans\Plugin\Osmap\J2Commerce\Extension\J2Commerce {
            /** @var object[] */
            public array $fixtureProducts = [];
            /** @var array<int, string>|null */
            public ?array $fixtureCategoryPaths = null;
            public bool $fixtureCategoryPathInUrl = false;
            public ?string $fixtureWildcardLanguage = null;

            protected function routerAddsCategoryPath(): bool
            {
                return $this->fixtureCategoryPathInUrl;
            }

            protected function wildcardLanguage(): string
            {
                return $this->fixtureWildcardLanguage ?? parent::wildcardLanguage();
            }

            protected function loadProducts(?int $catid): array
            {
                return $this->fixtureProducts;
            }

            protected function categoryPath(int $catid): string
            {
                if ($this->fixtureCategoryPaths === null) {
                    return parent::categoryPath($catid);
                }

                return $this->fixtureCategoryPaths[$catid] ?? '';
            }
        };
        $plugin->setDatabase($this->db);
        $plugin->fixtureProducts          = $products;
        $plugin->fixtureCategoryPaths     = $categoryPaths;
        $plugin->fixtureCategoryPathInUrl = $categoryPathInUrl;
        $plugin->fixtureWildcardLanguage  = $wildcardLanguage;

        return $plugin;
    }

    /**
     * The OSMap parent menu item for a J2Store/J2Commerce list view. id 0 keeps
     * the hidden-menu-children mechanism out of these tests (covered in
     * 04-sitemap-output.php / 06-sitemap-http.php).
     */
    private function makeParent(object $plugin, string $query, string $path): object
    {
        return osmap_make_item([
            'id'         => 0,
            'link'       => 'index.php?option=' . $plugin->getComponentElement() . ($query !== '' ? '&' . $query : ''),
            'path'       => $path,
            'language'   => '*',
            'browserNav' => 0,
        ]);
    }

    /**
     * Compares emitted links with the expected ones and prints both on a
     * mismatch, so a failing run shows what the plugin produced.
     *
     * @param string[] $actual
     * @param string[] $expected
     */
    private function expectLinks(array $actual, array $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }

        echo '  expected: ' . implode(', ', $expected) . "\n";
        echo '  actual:   ' . implode(', ', $actual) . "\n";

        return false;
    }

    private function collect(object $plugin, object $parent): RecordingCollector
    {
        $collector = new RecordingCollector();
        $plugin->getTree($collector, $parent, new Registry([]));

        return $collector;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            if ($fn()) {
                echo "PASS $name\n";
                $this->passed++;
            } else {
                echo "FAIL $name\n";
                $this->failed++;
            }
        } catch (\Throwable $e) {
            echo "FAIL $name — " . $e->getMessage() . "\n";
            $this->failed++;
        }
    }

    // -------------------------------------------------------------------------

    private function testCategoryList(): void
    {
        echo "\n--- getTree(view=products&catid=…) → products of one category ---\n";

        // Discover the catid that fixture products actually use by querying
        // the products table directly — avoids hard-coding a catid that may
        // differ between J5 and J6 fixture setups.
        $db = $this->db;
        $q  = (method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true))
            ->select('DISTINCT ' . $db->quoteName('a.catid'))
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName($this->productsTable, 'p')
                . ' ON ' . $db->quoteName('p.product_source_id') . ' = ' . $db->quoteName('a.id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
                . ' AND ' . $db->quoteName('p.enabled') . ' = 1')
            ->where($db->quoteName('a.state') . ' = 1')
            ->setLimit(1);
        $fixtureCatid = (int) $db->setQuery($q)->loadResult();

        if ($fixtureCatid === 0) {
            if (getenv('TEST_STRICT_SKIP') === '1') {
                $this->test('fixture products available for the category list', fn () => false);
            } else {
                echo "SKIP category list — no enabled fixture products found\n";
            }
            return;
        }

        echo "  Using fixture catid=$fixtureCatid\n";

        $plugin    = $this->makePlugin();
        $collector = $this->collect($plugin, $this->makeParent($plugin, 'view=products&catid=' . $fixtureCatid, 'shop'));

        $this->test('category list emits nodes for fixture category', function () use ($collector) {
            return count($collector->nodes) >= 1;
        });

        $this->test('category list nodes have absolute URLs', function () use ($collector) {
            $root = rtrim(Uri::root(), '/');
            foreach ($collector->nodes as $node) {
                if (!str_starts_with($node->link, $root . '/')) {
                    echo "  Bad link: {$node->link}\n";
                    return false;
                }
            }
            return true;
        });

        $this->test('category list nodes have uid prefix j2commerce.product.', function () use ($collector) {
            foreach ($collector->nodes as $node) {
                if (!str_starts_with($node->uid, 'j2commerce.product.')) {
                    return false;
                }
            }
            return true;
        });

        // Non-existent category → 0 nodes, no crash
        $collector2 = $this->collect($plugin, $this->makeParent($plugin, 'view=products&catid=999999999', 'shop'));
        $this->test('category list with non-existent catid emits 0 nodes', function () use ($collector2) {
            return count($collector2->nodes) === 0;
        });
    }

    private function testFullList(): void
    {
        echo "\n--- getTree(view=products) → all products ---\n";

        $plugin    = $this->makePlugin();
        $collector = $this->collect($plugin, $this->makeParent($plugin, 'view=products', 'shop'));

        $this->test('full list emits at least 2 nodes (fixture products)', function () use ($collector) {
            return count($collector->nodes) >= 2;
        });

        $this->test('full list nodes have absolute URLs', function () use ($collector) {
            $root = rtrim(Uri::root(), '/');
            foreach ($collector->nodes as $node) {
                if (!str_starts_with($node->link, $root . '/')) {
                    echo "  Bad link: {$node->link}\n";
                    return false;
                }
            }
            return true;
        });

        $this->test('full list nodes have expandible=false', function () use ($collector) {
            foreach ($collector->nodes as $node) {
                if ($node->expandible !== false) {
                    return false;
                }
            }
            return true;
        });
    }

    private function testProductUrlEdgeCases(): void
    {
        echo "\n--- Product URL edge cases (getTree → printProductNode) ---\n";

        $root = rtrim(Uri::root(), '/');

        $linkFor = function (string $parentPath, string $alias, int $id): array {
            $plugin    = $this->makePluginWithProducts([
                (object) ['id' => $id, 'title' => 'Test', 'alias' => $alias, 'modified' => null, 'catid' => 2, 'language' => '*'],
            ]);
            $collector = $this->collect($plugin, $this->makeParent($plugin, 'view=products', $parentPath));

            return array_map(static fn (object $node): string => (string) $node->link, $collector->nodes);
        };

        // Case 1: normal alias, parent path "shop"
        $this->test('Normal alias: shop/my-product', function () use ($linkFor, $root) {
            return $this->expectLinks($linkFor('shop', 'my-product', 1), [$root . '/shop/my-product']);
        });

        // Case 2: alias with leading slash (must be stripped)
        $this->test('Alias with leading slash stripped', function () use ($linkFor, $root) {
            return $this->expectLinks($linkFor('shop', '/my-product', 2), [$root . '/shop/my-product']);
        });

        // Case 3: empty parent path (root-level shop)
        $this->test('Empty parent path: /my-product', function () use ($linkFor, $root) {
            return $this->expectLinks($linkFor('', 'my-product', 3), [$root . '/my-product']);
        });

        // Case 4: parent path with trailing slash (must not double-slash)
        $this->test('Parent path with trailing slash: no double slash', function () use ($linkFor, $root) {
            return $this->expectLinks($linkFor('shop/', 'my-product', 4), [$root . '/shop/my-product']);
        });

        // Case 5: alias must NOT be percent-encoded (rawurlencode removed)
        $this->test('Alias not percent-encoded (no rawurlencode)', function () use ($linkFor) {
            $links = $linkFor('shop', 'my-great-product', 5);
            return count($links) === 1
                && !preg_match('/%[0-9A-F]{2}/i', $links[0])
                && str_ends_with($links[0], '/my-great-product');
        });

        // Case 6: the same product twice in one run is emitted once
        $this->test('Duplicate product emitted once per getTree() run', function () {
            $product   = (object) ['id' => 6, 'title' => 'Test', 'alias' => 'dup', 'modified' => null, 'catid' => 2, 'language' => '*'];
            $plugin    = $this->makePluginWithProducts([$product, clone $product]);
            $collector = $this->collect($plugin, $this->makeParent($plugin, 'view=products', 'shop'));
            return count($collector->nodes) === 1;
        });
    }

    private function testCategoryPath(): void
    {
        echo "\n--- Category path between menu path and alias (J2Commerce 6 router) ---\n";

        $root = rtrim(Uri::root(), '/');

        // Fixture tree: 8 = shop, 14 = shop/membership, 15 = shop/membership/family,
        // 30 = other (outside the shop subtree).
        $paths = [8 => 'shop', 14 => 'shop/membership', 15 => 'shop/membership/family', 30 => 'other'];

        $linkFor = function (string $menuQuery, int $catid, bool $categoryPathInUrl, ?array $categoryPaths) {
            $plugin = $this->makeRoutingPlugin(
                [(object) ['id' => 70, 'title' => 'Member', 'alias' => 'member', 'modified' => null, 'catid' => $catid, 'language' => '*']],
                $categoryPathInUrl,
                $categoryPaths
            );
            $nodes = $this->collect($plugin, $this->makeParent($plugin, $menuQuery, 'shop'))->nodes;

            return array_map(static fn (object $node): string => (string) $node->link, $nodes);
        };

        $this->test('com_j2commerce inserts the category path, com_j2store does not', function () {
            $method = new \ReflectionMethod(self::MAIN_CLASS, 'routerAddsCategoryPath');
            return $method->invoke($this->makePlugin(self::NEW_CLASS)) === true
                && $method->invoke($this->makePlugin(self::MAIN_CLASS)) === false;
        });

        $this->test('Product directly in the menu category: URL unchanged (shop/member)', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products&catid=8', 8, true, $paths), [$root . '/shop/member']);
        });

        $this->test('Product in a subcategory: shop/membership/member', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products&catid=8', 14, true, $paths), [$root . '/shop/membership/member']);
        });

        $this->test('Product two levels down: shop/membership/family/member', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products&catid=8', 15, true, $paths), [$root . '/shop/membership/family/member']);
        });

        $this->test('Categories menu rooted at a category: path below that category', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=categories&id=14', 15, true, $paths), [$root . '/shop/family/member']);
        });

        $this->test('Categories menu without a category: full category path', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=categories', 14, true, $paths), [$root . '/shop/shop/membership/member']);
        });

        $this->test('Category outside the menu subtree: no category path', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products&catid=8', 30, true, $paths), [$root . '/shop/member']);
        });

        $this->test('Products menu without catid: no category path', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products', 14, true, $paths), [$root . '/shop/member']);
        });

        $this->test('J2Store router: subcategory product keeps shop/member', function () use ($linkFor, $root, $paths) {
            return $this->expectLinks($linkFor('view=products&catid=8', 14, false, $paths), [$root . '/shop/member']);
        });

        // The real #__categories lookup: the fixture products' category under a
        // root categories menu yields that category's stored path.
        $db  = $this->db;
        $row = $db->setQuery(
            (method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true))
                ->select([$db->quoteName('id'), $db->quoteName('path')])
                ->from($db->quoteName('#__categories'))
                ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
                ->where($db->quoteName('id') . ' > 1')
                ->where($db->quoteName('path') . ' <> ' . $db->quote(''))
                ->order($db->quoteName('id') . ' ASC')
                ->setLimit(1)
        )->loadObject();

        $this->test('Category path read from #__categories', function () use ($linkFor, $root, $row) {
            if (!$row) {
                echo "  No com_content category found\n";
                return false;
            }

            return $this->expectLinks($linkFor('view=categories', (int) $row->id, true, null), [$root . '/shop/' . $row->path . '/member']);
        });
    }

    /**
     * Runs $fn with plg_system_languagefilter switched on or off, the site
     * default language set to a throwaway language (zz-ZZ, sef 'zz') and the
     * filter's "Remove URL Language Code" option as given, then restores
     * every row it touched.
     */
    private function withLanguageSetup(bool $filterOn, bool $removeDefaultPrefix, callable $fn): bool
    {
        $db = $this->db;
        $q  = fn () => method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);

        $filter = $db->setQuery(
            $q()->select([$db->quoteName('extension_id'), $db->quoteName('enabled'), $db->quoteName('params')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('languagefilter'))
        )->loadObject();
        $languages = $db->setQuery(
            $q()->select([$db->quoteName('extension_id'), $db->quoteName('params')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_languages'))
        )->loadObject();

        if (!$filter || !$languages) {
            echo "  languagefilter or com_languages row missing\n";
            return false;
        }

        $setExtension = function (int $id, array $fields) use ($db, $q): void {
            $query = $q()->update($db->quoteName('#__extensions'))->where($db->quoteName('extension_id') . ' = ' . $id);
            foreach ($fields as $column => $value) {
                $query->set($db->quoteName($column) . ' = ' . $db->quote((string) $value));
            }
            $db->setQuery($query)->execute();
        };
        $deleteLanguage = function () use ($db, $q): void {
            $db->setQuery($q()->delete($db->quoteName('#__languages'))->where($db->quoteName('lang_code') . ' = ' . $db->quote('zz-ZZ')))->execute();
        };

        try {
            $deleteLanguage();
            $row = (object) [
                'lang_code' => 'zz-ZZ', 'title' => 'ZZ Test', 'title_native' => 'ZZ Test', 'sef' => 'zz',
                'image' => '', 'description' => '', 'metakey' => '', 'metadesc' => '', 'sitename' => '',
                'published' => 1, 'access' => 1, 'ordering' => 99,
            ];
            $db->insertObject('#__languages', $row);

            $filterParams = new Registry($filter->params ?? '');
            $filterParams->set('remove_default_prefix', $removeDefaultPrefix ? 1 : 0);
            $setExtension((int) $filter->extension_id, ['enabled' => $filterOn ? 1 : 0, 'params' => $filterParams->toString()]);

            $languageParams = new Registry($languages->params ?? '');
            $languageParams->set('site', 'zz-ZZ');
            $setExtension((int) $languages->extension_id, ['params' => $languageParams->toString()]);

            return (bool) $fn();
        } finally {
            $setExtension((int) $filter->extension_id, ['enabled' => (int) $filter->enabled, 'params' => (string) $filter->params]);
            $setExtension((int) $languages->extension_id, ['params' => (string) $languages->params]);
            $deleteLanguage();
        }
    }

    private function testWildcardLanguage(): void
    {
        echo "\n--- Language prefix for '*' products and menu items ---\n";

        $root = rtrim(Uri::root(), '/');

        $linkFor = function (string $productLanguage) {
            $plugin = $this->makeRoutingPlugin(
                [(object) ['id' => 80, 'title' => 'Item', 'alias' => 'item', 'modified' => null, 'catid' => 8, 'language' => $productLanguage]],
                true,
                [8 => 'shop'],
                null
            );

            return array_map(
                static fn (object $node): string => (string) $node->link,
                $this->collect($plugin, $this->makeParent($plugin, 'view=products&catid=8', 'shop'))->nodes
            );
        };

        $this->test("'*' with the language filter on: default language prefix (/zz/shop/item)", function () use ($linkFor, $root) {
            return $this->withLanguageSetup(true, false, fn () => $this->expectLinks($linkFor('*'), [$root . '/zz/shop/item']));
        });

        $this->test("'*' with the language filter off: no prefix (/shop/item)", function () use ($linkFor, $root) {
            return $this->withLanguageSetup(false, false, fn () => $this->expectLinks($linkFor('*'), [$root . '/shop/item']));
        });

        $this->test("'*' with \"Remove URL Language Code\": no prefix (/shop/item)", function () use ($linkFor, $root) {
            return $this->withLanguageSetup(true, true, fn () => $this->expectLinks($linkFor('*'), [$root . '/shop/item']));
        });

        $this->test('Concrete product language wins over the default language', function () use ($linkFor, $root) {
            // The product's own language (zz-ZZ here) is used as before; the
            // default-language fallback only applies to '*'.
            return $this->withLanguageSetup(true, false, fn () => $this->expectLinks($linkFor('zz-ZZ'), [$root . '/zz/shop/item']));
        });

        // "Remove URL Language Code" drops the prefix of the default language
        // however that language was selected: from the product article, from
        // the menu item OSMap passes, or from #__menu when OSMap's Item carries
        // no language. Another language keeps its prefix.
        $linkUnder = function (string $productLanguage, string $parentLanguage, int $parentId = 0) {
            $plugin = $this->makeRoutingPlugin(
                [(object) ['id' => 81, 'title' => 'Item', 'alias' => 'item', 'modified' => null, 'catid' => 8, 'language' => $productLanguage]],
                true,
                [8 => 'shop'],
                null
            );
            $parent           = $this->makeParent($plugin, 'view=products&catid=8', 'shop');
            $parent->language = $parentLanguage;
            $parent->id       = $parentId;

            return array_map(static fn (object $node): string => (string) $node->link, $this->collect($plugin, $parent)->nodes);
        };

        $this->test('Default-language product with "Remove URL Language Code": no prefix (/shop/item)', function () use ($linkUnder, $root) {
            return $this->withLanguageSetup(true, true, fn () => $this->expectLinks($linkUnder('zz-ZZ', '*'), [$root . '/shop/item']));
        });

        $this->test("'*' product beneath a default-language menu item with \"Remove URL Language Code\": no prefix", function () use ($linkUnder, $root) {
            return $this->withLanguageSetup(true, true, fn () => $this->expectLinks($linkUnder('*', 'zz-ZZ'), [$root . '/shop/item']));
        });

        $this->test("'*' product beneath a default-language menu item read from #__menu with \"Remove URL Language Code\": no prefix", function () use ($linkUnder, $root) {
            return $this->withLanguageSetup(true, true, fn () => $this->withMenuItem(
                'zz-ZZ',
                fn (int $menuId) => $this->expectLinks($linkUnder('*', '', $menuId), [$root . '/shop/item'])
            ));
        });

        $this->test("'*' product beneath a default-language menu item read from #__menu, prefix kept: /zz/shop/item", function () use ($linkUnder, $root) {
            return $this->withLanguageSetup(true, false, fn () => $this->withMenuItem(
                'zz-ZZ',
                fn (int $menuId) => $this->expectLinks($linkUnder('*', '', $menuId), [$root . '/zz/shop/item'])
            ));
        });

        $this->test('Another language keeps its prefix with "Remove URL Language Code" (/yy/shop/item)', function () use ($linkUnder, $root) {
            return $this->withLanguageSetup(true, true, fn () => $this->withLanguage(
                'yy-YY',
                'yy',
                fn () => $this->expectLinks($linkUnder('yy-YY', '*'), [$root . '/yy/shop/item'])
                    && $this->expectLinks($linkUnder('*', 'yy-YY'), [$root . '/yy/shop/item'])
            ));
        });
    }

    /**
     * Runs $fn with one more throwaway published content language, then
     * removes it.
     */
    private function withLanguage(string $code, string $sef, callable $fn): bool
    {
        $db     = $this->db;
        $q      = fn () => method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $delete = function () use ($db, $q, $code): void {
            $db->setQuery($q()->delete($db->quoteName('#__languages'))->where($db->quoteName('lang_code') . ' = ' . $db->quote($code)))->execute();
        };

        try {
            $delete();
            $row = (object) [
                'lang_code' => $code, 'title' => 'Test ' . $sef, 'title_native' => 'Test ' . $sef, 'sef' => $sef,
                'image' => '', 'description' => '', 'metakey' => '', 'metadesc' => '', 'sitename' => '',
                'published' => 1, 'access' => 1, 'ordering' => 98,
            ];
            $db->insertObject('#__languages', $row);

            return (bool) $fn();
        } finally {
            $delete();
        }
    }

    /**
     * Runs $fn with the id of a throwaway site menu item of the given language
     * that has no children, then removes it. The row only has to exist in
     * #__menu: the plugin reads its language there.
     */
    private function withMenuItem(string $language, callable $fn): bool
    {
        $db  = $this->db;
        $row = (object) [
            'menutype' => 'mainmenu', 'title' => 'OSMap language fixture', 'alias' => 'osmap-language-' . bin2hex(random_bytes(4)), 'note' => '',
            'path' => 'osmap-language-fixture', 'link' => 'index.php?option=com_content&view=featured', 'type' => 'component', 'published' => 0,
            'parent_id' => 1, 'level' => 1, 'component_id' => 0, 'browserNav' => 0, 'access' => 1, 'img' => '', 'template_style_id' => 0,
            'params' => '{}', 'lft' => 0, 'rgt' => 0, 'home' => 0, 'language' => $language, 'client_id' => 0,
        ];

        try {
            $db->insertObject('#__menu', $row, 'id');

            return (int) $row->id > 0 && (bool) $fn((int) $row->id);
        } finally {
            if (!empty($row->id)) {
                $q = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
                $db->setQuery($q->delete($db->quoteName('#__menu'))->where($db->quoteName('id') . ' = ' . (int) $row->id))->execute();
            }
        }
    }

    private function testJ2CommerceNewFullList(): void
    {
        echo "\n--- J2CommerceNew getTree(view=products) (J6 branch) ---\n";

        if (!class_exists(self::NEW_CLASS)) {
            $this->test('J2CommerceNew class available', fn () => false);
            return;
        }

        $plugin = $this->makePlugin(self::NEW_CLASS);

        $this->test('J2CommerceNew handles com_j2commerce', function () use ($plugin) {
            return $plugin->getComponentElement() === 'com_j2commerce';
        });

        // On the J5 stack #__j2commerce_products does not exist: the plugin logs
        // the query error and emits nothing. On J6 it emits the fixture products.
        $collector = null;
        $this->test('J2CommerceNew getTree() does not throw', function () use ($plugin, &$collector) {
            $collector = $this->collect($plugin, $this->makeParent($plugin, 'view=products', 'shop'));
            return true;
        });

        if ($collector === null) {
            return;
        }

        if ($this->isJ6) {
            $this->test('J2CommerceNew emits nodes on J6 stack', function () use ($collector) {
                return count($collector->nodes) >= 1;
            });
        } else {
            $this->test('J2CommerceNew emits 0 nodes on J5 stack', function () use ($collector) {
                return count($collector->nodes) === 0;
            });
        }
    }

    // -------------------------------------------------------------------------

    public function run(): bool
    {
        echo "=== Plugin Emit Tests ===\n";
        echo "Stack: " . ($this->isJ6 ? 'J6 (j2commerce)' : 'J5 (j2store)') . "\n";
        echo "Products table: {$this->productsTable}\n";
        echo "Plugin class: " . $this->stackClass() . "\n";

        $this->testCategoryList();
        $this->testFullList();
        $this->testProductUrlEdgeCases();
        $this->testCategoryPath();
        $this->testWildcardLanguage();
        $this->testJ2CommerceNewFullList();

        echo "\n=== Plugin Emit Test Summary ===\n";
        echo "Passed: {$this->passed}, Failed: {$this->failed}\n";

        return $this->failed === 0;
    }
}

$test = new PluginEmitTest();
exit($test->run() ? 0 : 1);
