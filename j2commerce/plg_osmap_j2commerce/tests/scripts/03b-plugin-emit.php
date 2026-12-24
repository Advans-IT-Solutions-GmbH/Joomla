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

            /** @var object[] Products the router knows but the sitemap does not list. */
            public array $fixtureUnlistedProducts = [];

            protected function loadRoutedProductAliases(?int $catid): array
            {
                return array_merge($this->fixtureProducts, $this->fixtureUnlistedProducts);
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
     * 04-sitemap-output.php / 06-sitemap-http.php). menuItemType is the menu
     * OSMap is walking, as its collector sets it on every item.
     */
    private function makeParent(object $plugin, string $query, string $path): object
    {
        return osmap_make_item([
            'id'           => 0,
            'link'         => 'index.php?option=' . $plugin->getComponentElement() . ($query !== '' ? '&' . $query : ''),
            'path'         => $path,
            'language'     => '*',
            'browserNav'   => 0,
            'menuItemType' => 'mainmenu',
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

    private function collect(object $plugin, object $parent, array $pluginParams = []): RecordingCollector
    {
        $collector = new RecordingCollector();
        $plugin->getTree($collector, $parent, new Registry($pluginParams));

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
    private function withMenuItem(string $language, callable $fn, array $overrides = []): bool
    {
        $db  = $this->db;
        $row = (object) array_merge([
            'menutype' => 'mainmenu', 'title' => 'OSMap language fixture', 'alias' => 'osmap-language-' . bin2hex(random_bytes(4)), 'note' => '',
            'path' => 'osmap-language-fixture', 'link' => 'index.php?option=com_content&view=featured', 'type' => 'component', 'published' => 0,
            'parent_id' => 1, 'level' => 1, 'component_id' => 0, 'browserNav' => 0, 'access' => 1, 'img' => '', 'template_style_id' => 0,
            'params' => '{}', 'lft' => 0, 'rgt' => 0, 'home' => 0, 'language' => $language, 'client_id' => 0,
        ], $overrides);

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

    /**
     * Runs $fn with a throwaway com_content category tree and removes it again.
     * $fn receives the category ids by key:
     *
     *   root                      the category the list menu item points at
     *   ├── a                     published, one product
     *   ├── empty                 published, no product
     *   ├── unpublished           one product
     *   ├── restricted            not readable by a guest, one product
     *   ├── foreign               language yy-YY, one product
     *   ├── parent                no product of its own
     *   │   └── child             no product of its own
     *   │       └── grandchild    one product
     *   ├── menu                  one product, the tests give it a menu item
     *   └── hidden                unpublished
     *       └── hiddenchild       published, one product
     *
     * The nested-set values lie above every existing category, so no existing
     * category contains the tree and no rebuild is needed.
     */
    private function withCategoryTree(callable $fn): bool
    {
        $db   = $this->db;
        $q    = fn () => method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $base = (int) $db->setQuery($q()->select('MAX(' . $db->quoteName('rgt') . ')')->from($db->quoteName('#__categories')))->loadResult() + 100;
        $now  = Factory::getDate()->toSql();

        // key => [parent key, lft offset, rgt offset, level, published, access, language]
        $tree = [
            'root'        => [null, 0, 23, 1, 1, 1, '*'],
            'a'           => ['root', 1, 2, 2, 1, 1, '*'],
            'empty'       => ['root', 3, 4, 2, 1, 1, '*'],
            'unpublished' => ['root', 5, 6, 2, 0, 1, '*'],
            'restricted'  => ['root', 7, 8, 2, 1, 2, '*'],
            'foreign'     => ['root', 9, 10, 2, 1, 1, 'yy-YY'],
            'parent'      => ['root', 11, 16, 2, 1, 1, '*'],
            'child'       => ['parent', 12, 15, 3, 1, 1, '*'],
            'grandchild'  => ['child', 13, 14, 4, 1, 1, '*'],
            'menu'        => ['root', 17, 18, 2, 1, 1, '*'],
            'hidden'      => ['root', 19, 22, 2, 0, 1, '*'],
            'hiddenchild' => ['hidden', 20, 21, 3, 1, 1, '*'],
        ];

        $ids    = [];
        $paths  = [];
        $delete = function () use ($db, $q): void {
            $db->setQuery(
                $q()->delete($db->quoteName('#__categories'))->where($db->quoteName('alias') . ' LIKE ' . $db->quote('osmapcat-%'))
            )->execute();
        };

        try {
            $delete();

            foreach ($tree as $key => [$parentKey, $lft, $rgt, $level, $published, $access, $language]) {
                $alias       = 'osmapcat-' . $key;
                $paths[$key] = ($parentKey !== null ? $paths[$parentKey] . '/' : '') . $alias;
                $row         = (object) [
                    'asset_id' => 0, 'parent_id' => $parentKey !== null ? $ids[$parentKey] : 1, 'lft' => $base + $lft, 'rgt' => $base + $rgt,
                    'level' => $level, 'path' => $paths[$key], 'extension' => 'com_content', 'title' => 'Category ' . $key, 'alias' => $alias,
                    'note' => '', 'description' => '', 'published' => $published, 'access' => $access, 'params' => '{}', 'metadesc' => '',
                    'metakey' => '', 'metadata' => '{}', 'created_user_id' => 0, 'created_time' => $now, 'modified_user_id' => 0,
                    'modified_time' => $now, 'hits' => 0, 'language' => $language, 'version' => 1,
                ];
                $db->insertObject('#__categories', $row, 'id');
                $ids[$key] = (int) $row->id;
            }

            return (bool) $fn($ids);
        } finally {
            $delete();
        }
    }

    /**
     * One fixture product per category that holds one in withCategoryTree(),
     * plus one directly in the root category.
     *
     * $overrides changes fields of the product of a category key, e.g.
     * ['a' => ['featured' => 1]].
     *
     * @param  array<string, int>                  $ids
     * @param  array<string, array<string, mixed>> $overrides
     * @return object[]
     */
    private function categoryTreeProducts(array $ids, array $overrides = []): array
    {
        $products = [];
        $number   = 9100;

        foreach (['root', 'a', 'unpublished', 'restricted', 'foreign', 'grandchild', 'menu', 'hiddenchild'] as $key) {
            $products[] = (object) array_merge([
                'id' => ++$number, 'title' => 'Product ' . $key, 'alias' => 'product-' . $key, 'modified' => null,
                'catid' => $ids[$key], 'language' => '*', 'featured' => 0,
            ], $overrides[$key] ?? []);
        }

        return $products;
    }

    private function testCategoryNodes(): void
    {
        echo "\n--- Category pages (plugin option category_nodes) ---\n";

        $root = rtrim(Uri::root(), '/');
        $on   = ['category_nodes' => 1];

        $uids = static fn (array $nodes): array => array_map(static fn (object $node): string => (string) $node->uid, $nodes);
        $categoryNodes = static fn (array $nodes): array => array_values(array_filter(
            $nodes,
            static fn (object $node): bool => str_starts_with((string) $node->uid, 'j2commerce.category.')
        ));
        $productNodes = static fn (array $nodes): array => array_values(array_filter(
            $nodes,
            static fn (object $node): bool => !str_starts_with((string) $node->uid, 'j2commerce.category.')
        ));
        $categoryLinks = static fn (array $nodes): array => array_map(
            static fn (object $node): string => (string) $node->link,
            $categoryNodes($nodes)
        );

        $this->test('Category tree fixture and its tests', function () use ($root, $on, $uids, $categoryNodes, $productNodes, $categoryLinks) {
            return $this->withCategoryTree(function (array $ids) use ($root, $on, $uids, $categoryNodes, $productNodes, $categoryLinks): bool {
                $products = $this->categoryTreeProducts($ids);
                $plugin   = $this->makeRoutingPlugin($products, true, null, '');
                $parent   = fn (?string $query = null) => $this->makeParent($plugin, $query ?? 'view=products&catid=' . $ids['root'], 'shop');
                $uid      = static fn (string $key): string => 'j2commerce.category.' . $ids[$key];

                $missing = $this->collect($plugin, $parent())->nodes;
                $off     = $this->collect($plugin, $parent(), ['category_nodes' => 0])->nodes;
                $onNodes = $this->collect($plugin, $parent(), $on)->nodes;

                $this->test('Option missing from the stored settings: product nodes only', function () use ($missing, $categoryNodes, $products) {
                    return $categoryNodes($missing) === [] && count($missing) === count($products);
                });

                $this->test('Option off: output identical to the output without the option', function () use ($missing, $off) {
                    return $off == $missing;
                });

                $this->test('Option on: the product nodes are unchanged, in the same order', function () use ($missing, $onNodes, $productNodes) {
                    return $productNodes($onNodes) == $missing;
                });

                $this->test('Option on: categories with products come first, in tree order, ahead of every product', function () use ($onNodes, $uids, $uid, $missing) {
                    $expected = array_merge(
                        [$uid('a'), $uid('foreign'), $uid('parent'), $uid('child'), $uid('grandchild'), $uid('menu')],
                        $uids($missing)
                    );

                    return $this->expectLinks($uids($onNodes), $expected);
                });

                $this->test('Category URLs: menu path + category path below the menu category', function () use ($onNodes, $categoryLinks, $root) {
                    return $this->expectLinks($categoryLinks($onNodes), [
                        $root . '/shop/osmapcat-a',
                        $root . '/shop/osmapcat-foreign',
                        $root . '/shop/osmapcat-parent',
                        $root . '/shop/osmapcat-parent/osmapcat-child',
                        $root . '/shop/osmapcat-parent/osmapcat-child/osmapcat-grandchild',
                        $root . '/shop/osmapcat-menu',
                    ]);
                });

                $absent = function (string $key) use ($onNodes, $uids, $uid): bool {
                    return !in_array($uid($key), $uids($onNodes), true);
                };

                $this->test('The category of the menu item itself gets no second node', fn () => $absent('root'));
                $this->test('Empty category: no node', fn () => $absent('empty'));
                $this->test('Unpublished category: no node', fn () => $absent('unpublished'));
                $this->test('Category a guest may not read: no node', fn () => $absent('restricted'));
                $this->test('Published category below an unpublished one: no node', fn () => $absent('hidden') && $absent('hiddenchild'));

                $this->test('Category nodes are not expandible and carry the category title', function () use ($onNodes, $categoryNodes) {
                    foreach ($categoryNodes($onNodes) as $node) {
                        if ($node->expandible !== false || !str_starts_with((string) $node->name, 'Category ')) {
                            return false;
                        }
                    }

                    return true;
                });

                $this->test('Default priority 0.7 and change frequency weekly for categories', function () use ($onNodes, $categoryNodes) {
                    foreach ($categoryNodes($onNodes) as $node) {
                        if ((string) $node->priority !== '0.7' || $node->changefreq !== 'weekly') {
                            return false;
                        }
                    }

                    return true;
                });

                $this->test('Own priority and change frequency are applied to categories only', function () use ($plugin, $parent, $on, $categoryNodes, $productNodes) {
                    $nodes = $this->collect($plugin, $parent(), $on + [
                        'category_priority' => '0.3', 'category_changefreq' => 'monthly', 'priority' => '0.9', 'changefreq' => 'daily',
                    ])->nodes;

                    foreach ($categoryNodes($nodes) as $node) {
                        if ((string) $node->priority !== '0.3' || $node->changefreq !== 'monthly') {
                            return false;
                        }
                    }
                    foreach ($productNodes($nodes) as $node) {
                        if ((string) $node->priority !== '0.9' || $node->changefreq !== 'daily') {
                            return false;
                        }
                    }

                    return $categoryNodes($nodes) !== [] && $productNodes($nodes) !== [];
                });

                // A parent category without products of its own: its page lists
                // the products of its subcategories as deep as the menu item's
                // "show_subcategory_content" says (default 3 levels).
                $withDepth = function (?int $levels) use ($plugin, $ids, $on, $uids): array {
                    $nodes = [];
                    $this->withMenuItem('*', function (int $menuId) use (&$nodes, $plugin, $ids, $on): bool {
                        $parent     = $this->makeParent($plugin, 'view=products&catid=' . $ids['root'], 'shop');
                        $parent->id = $menuId;
                        $nodes      = $this->collect($plugin, $parent, $on)->nodes;

                        return true;
                    }, ['params' => $levels === null ? '{}' : json_encode(['show_subcategory_content' => $levels])]);

                    return $uids($nodes);
                };

                $this->test('Parent without own products, default depth: node for parent, child and grandchild', function () use ($withDepth, $uid) {
                    $found = $withDepth(null);

                    return in_array($uid('parent'), $found, true) && in_array($uid('child'), $found, true) && in_array($uid('grandchild'), $found, true);
                });

                $this->test('Subcategory depth 1: child listed, parent (two levels above the product) not', function () use ($withDepth, $uid) {
                    $found = $withDepth(1);

                    return !in_array($uid('parent'), $found, true) && in_array($uid('child'), $found, true) && in_array($uid('grandchild'), $found, true);
                });

                $this->test('Subcategory depth 0: only the category that holds the product', function () use ($withDepth, $uid) {
                    $found = $withDepth(0);

                    return !in_array($uid('parent'), $found, true) && !in_array($uid('child'), $found, true) && in_array($uid('grandchild'), $found, true);
                });

                // A category with a menu item of its own is addressed by that menu
                // item. In the menu OSMap is walking (mainmenu here), OSMap lists
                // that menu item itself.
                $ownMenu = fn (string $link, int $published) => function () use ($plugin, $parent, $on, $uids, $uid, $link, $published): bool {
                    $found = [];
                    $this->withMenuItem('*', function () use (&$found, $plugin, $parent, $on, $uids): bool {
                        $found = $uids($this->collect($plugin, $parent(), $on)->nodes);

                        return true;
                    }, ['link' => $link, 'published' => $published]);

                    return in_array($uid('menu'), $found, true) === ($published !== 1);
                };
                $option = 'index.php?option=' . $plugin->getComponentElement();

                $this->test('Category without a menu item of its own: node', fn () => !$absent('menu'));
                $this->test('Category with a product list menu item of its own: no node', $ownMenu($option . '&view=products&catid=' . $ids['menu'], 1));
                $this->test('Category with a categories menu item of its own: no node', $ownMenu($option . '&view=categories&id=' . $ids['menu'], 1));
                $this->test('Unpublished menu item for the category: node stays', $ownMenu($option . '&view=products&catid=' . $ids['menu'], 0));

                // The menu item of the category lies in a menu OSMap is not
                // walking, which may not be part of the sitemap at all: the
                // category stays in the sitemap, under the address of that menu
                // item, once.
                $this->test('Menu item of the category in another menu: one node, with the address of that menu item', function () use ($plugin, $parent, $on, $categoryNodes, $uid, $option, $ids, $root) {
                    $links = [];
                    $this->withMenuItem('*', function () use (&$links, $plugin, $parent, $on, $categoryNodes, $uid): bool {
                        foreach ($categoryNodes($this->collect($plugin, $parent(), $on)->nodes) as $node) {
                            if ($node->uid === $uid('menu')) {
                                $links[] = (string) $node->link;
                            }
                        }

                        return true;
                    }, [
                        'link' => $option . '&view=products&catid=' . $ids['menu'], 'published' => 1,
                        'menutype' => 'osmapcat-other', 'path' => 'osmapcat-own-page',
                    ]);

                    return $this->expectLinks($links, [$root . '/osmapcat-own-page']);
                });

                $this->test('Categories menu rooted at the category: same category nodes', function () use ($plugin, $parent, $on, $onNodes, $categoryLinks, $ids) {
                    $nodes = $this->collect($plugin, $parent('view=categories&id=' . $ids['root']), $on)->nodes;

                    return $this->expectLinks($categoryLinks($nodes), $categoryLinks($onNodes));
                });

                $this->test('Categories menu without a category: full category path, the root category included', function () use ($plugin, $parent, $on, $categoryLinks, $root) {
                    $links = $categoryLinks($this->collect($plugin, $parent('view=categories'), $on)->nodes);

                    return in_array($root . '/shop/osmapcat-root', $links, true)
                        && in_array($root . '/shop/osmapcat-root/osmapcat-a', $links, true)
                        && !in_array($root . '/shop/osmapcat-root/osmapcat-empty', $links, true);
                });

                foreach (['view=products' => 'Products menu without a category', 'view=categoryalias&id=' . $ids['root'] => 'Category alias menu'] as $query => $label) {
                    $this->test($label . ': no category nodes, products as without the option', function () use ($plugin, $parent, $on, $query, $categoryNodes) {
                        $with    = $this->collect($plugin, $parent($query), $on)->nodes;
                        $without = $this->collect($plugin, $parent($query))->nodes;

                        return $categoryNodes($with) === [] && $with == $without;
                    });
                }

                $this->test('Router without category paths (J2Store): no category nodes, products as without the option', function () use ($products, $ids, $on, $categoryNodes) {
                    $j2store = $this->makeRoutingPlugin($products, false, null, '');
                    $item    = fn () => $this->makeParent($j2store, 'view=products&catid=' . $ids['root'], 'shop');
                    $with    = $this->collect($j2store, $item(), $on)->nodes;

                    return $categoryNodes($with) === [] && $with == $this->collect($j2store, $item())->nodes;
                });

                // Language: with the language filter on, a category in another
                // concrete language than the menu item is not served below it.
                $languageLinks = function (string $menuLanguage) use ($products, $ids, $on, $categoryLinks): array {
                    $routed = $this->makeRoutingPlugin($products, true, null, null);
                    $item   = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');
                    $item->language = $menuLanguage;

                    return $categoryLinks($this->collect($routed, $item, $on)->nodes);
                };

                // The shop's own list filters decide whether a category page
                // shows a product: featured products only when the menu item
                // says so, and with the language filter on only products in
                // the language of the page or in "All".
                $keysFor = function (array $overrides, array $menuParams, ?string $wildcard, array $unlisted = []) use ($ids, $on, $uids): array {
                    $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids, $overrides), true, null, $wildcard);
                    $routed->fixtureUnlistedProducts = $unlisted;
                    $found  = [];
                    $this->withMenuItem('*', function (int $menuId) use (&$found, $routed, $ids, $on, $uids): bool {
                        $item     = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');
                        $item->id = $menuId;
                        $found    = $uids($this->collect($routed, $item, $on)->nodes);

                        return true;
                    }, ['params' => json_encode($menuParams)]);

                    $keys = [];
                    foreach (array_flip($ids) as $id => $key) {
                        if (in_array('j2commerce.category.' . $id, $found, true)) {
                            $keys[] = $key;
                        }
                    }

                    return $keys;
                };
                $allKeys = ['a', 'foreign', 'parent', 'child', 'grandchild', 'menu'];

                $this->test('Featured-only menu item: only categories whose page lists a featured product', function () use ($keysFor) {
                    return $this->expectLinks(
                        $keysFor(['a' => ['featured' => 1], 'grandchild' => ['featured' => 1]], ['show_feature_only' => 1], ''),
                        ['a', 'parent', 'child', 'grandchild']
                    );
                });

                $this->test('Menu item without the featured-only option: featured or not makes no difference', function () use ($keysFor, $allKeys) {
                    return $this->expectLinks($keysFor(['a' => ['featured' => 1]], ['show_feature_only' => 0], ''), $allKeys);
                });

                $this->test('Language filter on: a category whose only products are in another language than its page gets no node', function () use ($keysFor) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', fn () => $this->expectLinks(
                        $keysFor(['menu' => ['language' => 'yy-YY'], 'grandchild' => ['language' => 'yy-YY']], [], null),
                        ['a', 'foreign']
                    )));
                });

                $this->test('Language filter on: a product in the language of the page counts', function () use ($keysFor, $allKeys) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', fn () => $this->expectLinks(
                        $keysFor(['menu' => ['language' => 'zz-ZZ'], 'foreign' => ['language' => 'yy-YY']], [], null),
                        $allKeys
                    )));
                });
                // A category with a menu item of its own in another menu: its
                // page is the one of that menu item, so that menu item's list
                // options decide whether the page is empty, not those of the
                // list menu item the plugin was called for.
                $otherMenu = fn (array $overrides) => array_merge([
                    'link' => $option . '&view=products&catid=' . $ids['menu'], 'published' => 1,
                    'menutype' => 'osmapcat-other', 'path' => 'osmapcat-own-page',
                ], $overrides);

                $this->test('Own menu item lists featured products only, list menu item does not: its empty page gets no node', function () use ($keysFor, $otherMenu) {
                    $keys = [];
                    $this->withMenuItem('*', function () use (&$keys, $keysFor): bool {
                        $keys = $keysFor([], [], '');

                        return true;
                    }, $otherMenu(['params' => json_encode(['show_feature_only' => 1])]));

                    return $this->expectLinks($keys, ['a', 'foreign', 'parent', 'child', 'grandchild']);
                });

                $this->test('List menu item lists featured products only, own menu item does not: its page gets a node', function () use ($keysFor, $otherMenu) {
                    $keys = [];
                    $this->withMenuItem('*', function () use (&$keys, $keysFor): bool {
                        $keys = $keysFor([], ['show_feature_only' => 1], '');

                        return true;
                    }, $otherMenu([]));

                    return $this->expectLinks($keys, ['menu']);
                });

                // The router takes a product list menu item of the category
                // before any category list menu item, whatever their languages.
                $this->test('Product list menu item for all languages and category list menu item in the page language: the product list is the address', function () use ($ids, $on, $categoryNodes, $uid, $otherMenu, $option, $root) {
                    return $this->withLanguageSetup(true, true, function () use ($ids, $on, $categoryNodes, $uid, $otherMenu, $option, $root): bool {
                        $links = [];
                        $inner = function () use (&$links, $ids, $on, $categoryNodes, $uid): bool {
                            $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, null);
                            $item   = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');

                            foreach ($categoryNodes($this->collect($routed, $item, $on)->nodes) as $node) {
                                if ($node->uid === $uid('menu')) {
                                    $links[] = (string) $node->link;
                                }
                            }

                            return true;
                        };
                        $this->withMenuItem('zz-ZZ', function () use ($inner, $otherMenu): bool {
                            return $this->withMenuItem('*', $inner, $otherMenu(['path' => 'osmapcat-products-page']));
                        }, $otherMenu([
                            'link' => $option . '&view=categories&id=' . $ids['menu'], 'path' => 'osmapcat-categories-page',
                        ]));

                        return $this->expectLinks($links, [$root . '/osmapcat-products-page']);
                    });
                });

                // A home menu item has no path segment of its own in a URL,
                // although OSMap passes its stored path.
                $this->test('List menu item is the home page: category address without the stored menu path', function () use ($plugin, $parent, $on, $categoryLinks, $root) {
                    $home       = $parent();
                    $home->home = true;

                    return in_array($root . '/osmapcat-a', $categoryLinks($this->collect($plugin, $home, $on)->nodes), true);
                });

                // Competing category list menu items. The shop router addresses
                // a category by the first category list menu item, in menu
                // order, that is rooted at the category or one of its parents
                // or has no category, the page language before "All"; it
                // appends the category path below that menu item's category.
                // The fixture rows sort ahead of every real menu item (lft < 0).
                $withMenus = function (array $rows, callable $fn) use (&$withMenus): bool {
                    if ($rows === []) {
                        return (bool) $fn();
                    }

                    $row = array_shift($rows);

                    return $this->withMenuItem($row['language'] ?? '*', function () use (&$withMenus, $rows, $fn): bool {
                        return $withMenus($rows, $fn);
                    }, array_merge(['published' => 1, 'menutype' => 'osmapcat-other'], $row));
                };
                $linksOf = function (object $routed, array $keys, array $pluginParams) use ($ids, $categoryNodes, $uid): array {
                    $item  = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');
                    $links = [];

                    foreach ($categoryNodes($this->collect($routed, $item, $pluginParams)->nodes) as $node) {
                        foreach ($keys as $key) {
                            if ($node->uid === $uid($key)) {
                                $links[] = (string) $node->link;
                            }
                        }
                    }

                    return $links;
                };
                $parentMenu = ['link' => $option . '&view=categories&id=' . $ids['parent'], 'path' => 'osmapcat-anc', 'lft' => -1];
                $rootMenu   = ['link' => $option . '&view=categories', 'path' => 'osmapcat-all', 'lft' => -3];

                $this->test('Category list menu item of a parent category in another menu: address below that menu item, its list options decide', function () use ($withMenus, $linksOf, $parentMenu, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([array_merge($parentMenu, ['params' => json_encode(['show_subcategory_content' => 0])])], function () use (&$links, $linksOf, $plugin, $on): bool {
                        $links = $linksOf($plugin, ['a', 'parent', 'child', 'grandchild'], $on);

                        return true;
                    });

                    // Depth 0 on that menu item: the product list of "child"
                    // shows nothing, the list menu item's depth of 3 does not
                    // count for it. "parent" is that menu item's own category
                    // list and stays.
                    return $this->expectLinks($links, [
                        $root . '/shop/osmapcat-a',
                        $root . '/osmapcat-anc',
                        $root . '/osmapcat-anc/osmapcat-child/osmapcat-grandchild',
                    ]);
                });

                $this->test('Category list menu item of exactly the category in another menu: its page is a category list, product list options do not empty it', function () use ($withMenus, $linksOf, $parentMenu, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([array_merge($parentMenu, ['params' => json_encode(['show_subcategory_content' => 0, 'show_feature_only' => 1])])], function () use (&$links, $linksOf, $plugin, $on): bool {
                        $links = $linksOf($plugin, ['parent'], $on);

                        return true;
                    });

                    return $this->expectLinks($links, [$root . '/osmapcat-anc']);
                });

                // A category list page shows cards of the subcategories that
                // hold products, and its own products unless its display mode
                // is "categories only".
                $this->test('Category list menu item of exactly a category without subcategories, display mode "categories only": its page shows nothing, no node', function () use ($withMenus, $linksOf, $plugin, $on, $option, $ids, $root) {
                    $leaf  = ['link' => $option . '&view=categories&id=' . $ids['a'], 'path' => 'osmapcat-leaf', 'lft' => -1];
                    $links = [];
                    $withMenus([array_merge($leaf, ['params' => json_encode(['subcategory_display_mode' => 'categories'])])], function () use (&$links, $linksOf, $plugin, $on): bool {
                        $links = $linksOf($plugin, ['a'], $on);

                        return true;
                    });
                    $default = [];
                    $withMenus([$leaf], function () use (&$default, $linksOf, $plugin, $on): bool {
                        $default = $linksOf($plugin, ['a'], $on);

                        return true;
                    });

                    // "Categories and popular products" lists the products of
                    // the category itself among the popular ones.
                    $popular = [];
                    $withMenus([array_merge($leaf, ['params' => json_encode(['subcategory_display_mode' => 'categories_popular'])])], function () use (&$popular, $linksOf, $plugin, $on): bool {
                        $popular = $linksOf($plugin, ['a'], $on);

                        return true;
                    });

                    return $this->expectLinks($links, [])
                        && $this->expectLinks($default, [$root . '/osmapcat-leaf'])
                        && $this->expectLinks($popular, [$root . '/osmapcat-leaf']);
                });

                $this->test('Category whose own options ask for the category list, below a category list menu item with depth 0: the subcategory cards keep it', function () use ($withMenus, $linksOf, $parentMenu, $plugin, $on, $ids, $root) {
                    $db = $this->db;
                    $q  = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
                    $db->setQuery(
                        $q->update($db->quoteName('#__categories'))
                            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode(['category_view_type' => 'categories'])))
                            ->where($db->quoteName('id') . ' = ' . (int) $ids['child'])
                    )->execute();

                    $links = [];

                    try {
                        $withMenus([array_merge($parentMenu, ['params' => json_encode(['show_subcategory_content' => 0])])], function () use (&$links, $linksOf, $plugin, $on): bool {
                            $links = $linksOf($plugin, ['child'], $on);

                            return true;
                        });
                    } finally {
                        $q = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
                        $db->setQuery(
                            $q->update($db->quoteName('#__categories'))
                                ->set($db->quoteName('params') . ' = ' . $db->quote('{}'))
                                ->where($db->quoteName('id') . ' = ' . (int) $ids['child'])
                        )->execute();
                    }

                    return $this->expectLinks($links, [$root . '/osmapcat-anc/osmapcat-child']);
                });

                // Joomla's site menu holds a menu item only between its start
                // and end date, so the router does not see it outside of them.
                $this->test('Menu item of the category before its start date or after its end date: it does not address the category', function () use ($withMenus, $linksOf, $otherMenu, $plugin, $on, $root) {
                    $run = function (array $dates) use ($withMenus, $linksOf, $otherMenu, $plugin, $on): array {
                        $links = [];
                        $withMenus([$otherMenu($dates)], function () use (&$links, $linksOf, $plugin, $on): bool {
                            $links = $linksOf($plugin, ['menu'], $on);

                            return true;
                        });

                        return $links;
                    };
                    $shop = [$root . '/shop/osmapcat-menu'];

                    return $this->expectLinks($run([]), [$root . '/osmapcat-own-page'])
                        && $this->expectLinks($run(['publish_up' => Factory::getDate('+1 day')->toSql()]), $shop)
                        && $this->expectLinks($run(['publish_down' => Factory::getDate('-1 day')->toSql()]), $shop)
                        && $this->expectLinks($run(['publish_up' => Factory::getDate('-1 day')->toSql(), 'publish_down' => Factory::getDate('+1 day')->toSql()]), [$root . '/osmapcat-own-page']);
                });

                // Without a menu item of its own and without a category list
                // menu item, the router leaves the choice to Joomla's
                // MenuRules: the product list menu item of the nearest parent
                // category, with the path below that category.
                $branchMenu = ['link' => $option . '&view=products&catid=' . $ids['parent'], 'path' => 'osmapcat-branch', 'lft' => -2];
                $branchKeys = ['a', 'parent', 'child', 'grandchild'];

                $this->test('Product list menu item of a parent category in another menu: the categories below it get its address, the others keep theirs', function () use ($withMenus, $linksOf, $branchMenu, $branchKeys, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([$branchMenu], function () use (&$links, $linksOf, $branchKeys, $plugin, $on): bool {
                        $links = $linksOf($plugin, $branchKeys, $on);

                        return true;
                    });

                    return $this->expectLinks($links, [
                        $root . '/shop/osmapcat-a',
                        $root . '/osmapcat-branch',
                        $root . '/osmapcat-branch/osmapcat-child',
                        $root . '/osmapcat-branch/osmapcat-child/osmapcat-grandchild',
                    ]);
                });

                $this->test('That menu item lists no subcategory content: its options decide, the pages without products of their own get no node', function () use ($withMenus, $linksOf, $branchMenu, $branchKeys, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([array_merge($branchMenu, ['params' => json_encode(['show_subcategory_content' => 0])])], function () use (&$links, $linksOf, $branchKeys, $plugin, $on): bool {
                        $links = $linksOf($plugin, $branchKeys, $on);

                        return true;
                    });

                    return $this->expectLinks($links, [
                        $root . '/shop/osmapcat-a',
                        $root . '/osmapcat-branch/osmapcat-child/osmapcat-grandchild',
                    ]);
                });

                $this->test('Two product list menu items of the same parent category, both for all languages: the first in menu order addresses the categories below', function () use ($withMenus, $linksOf, $branchMenu, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([$branchMenu, array_merge($branchMenu, ['path' => 'osmapcat-branch-two', 'lft' => -1])], function () use (&$links, $linksOf, $plugin, $on): bool {
                        $links = $linksOf($plugin, ['child', 'grandchild'], $on);

                        return true;
                    });

                    return $this->expectLinks($links, [
                        $root . '/osmapcat-branch/osmapcat-child',
                        $root . '/osmapcat-branch/osmapcat-child/osmapcat-grandchild',
                    ]);
                });

                // A product list menu item of exactly the category always
                // stands, whatever the language of the others.
                $this->test('Product list menu item of the category for all languages, one of its parent category in the page language: the menu item of the category itself stays the address', function () use ($withMenus, $linksOf, $branchMenu, $on, $ids, $option, $root) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', function () use ($withMenus, $linksOf, $branchMenu, $on, $ids, $option, $root): bool {
                        $links = [];
                        $own   = ['link' => $option . '&view=products&catid=' . $ids['child'], 'path' => 'osmapcat-own-child', 'lft' => -1];
                        $withMenus([array_merge($branchMenu, ['language' => 'yy-YY']), $own], function () use (&$links, $on, $ids): bool {
                            $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, null);
                            $item   = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');
                            $item->language = 'yy-YY';

                            foreach ($this->collect($routed, $item, $on)->nodes as $node) {
                                if ($node->uid === 'j2commerce.category.' . $ids['child']) {
                                    $links[] = (string) $node->link;
                                }
                            }

                            return true;
                        });

                        return $this->expectLinks($links, [$root . '/yy/osmapcat-own-child']);
                    }));
                });

                // While a category list menu item walks the tree, the router
                // can still address a category below a product list menu item,
                // where a product alias in the category above comes first.
                $this->test('Category list menu item walked, category addressed below a product list menu item of its parent category: a product there with its alias takes the address', function () use ($withMenus, $branchMenu, $categoryNodes, $on, $ids, $root) {
                    $run = function (array $unlisted) use ($withMenus, $branchMenu, $categoryNodes, $on, $ids): array {
                        $links = [];
                        $withMenus([$branchMenu], function () use (&$links, $unlisted, $categoryNodes, $on, $ids): bool {
                            $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, '');
                            $routed->fixtureUnlistedProducts = $unlisted;
                            $item   = $this->makeParent($routed, 'view=categories&id=' . $ids['root'], 'shop');

                            foreach ($categoryNodes($this->collect($routed, $item, $on)->nodes) as $node) {
                                if (in_array($node->uid, ['j2commerce.category.' . $ids['child'], 'j2commerce.category.' . $ids['grandchild']], true)) {
                                    $links[] = (string) $node->link;
                                }
                            }

                            return true;
                        });

                        return $links;
                    };
                    $deep = $root . '/osmapcat-branch/osmapcat-child/osmapcat-grandchild';

                    return $this->expectLinks($run([]), [$root . '/osmapcat-branch/osmapcat-child', $deep])
                        && $this->expectLinks($run([(object) ['catid' => $ids['parent'], 'alias' => 'osmapcat-child']]), [$deep]);
                });

                // The router keeps a category list menu item unless the menu
                // rules find a menu item closer to the page language.
                $this->test('Category list menu item of the category for all languages, product list menu item of its parent category in the page language: the one in the page language is the address', function () use ($withMenus, $linksOf, $branchMenu, $on, $ids, $option, $root) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', function () use ($withMenus, $linksOf, $branchMenu, $on, $ids, $option, $root): bool {
                        $own   = ['link' => $option . '&view=categories&id=' . $ids['child'], 'path' => 'osmapcat-own-child', 'lft' => -1];
                        $run   = function (string $branchLanguage) use ($withMenus, $linksOf, $branchMenu, $own, $on, $ids): array {
                            $links = [];
                            $withMenus([array_merge($branchMenu, ['language' => $branchLanguage]), $own], function () use (&$links, $linksOf, $on, $ids): bool {
                                // Products and the walked menu item in yy-YY, so yy-YY is the page language.
                                $products = $this->categoryTreeProducts($ids, ['grandchild' => ['language' => 'yy-YY']]);
                                $routed   = $this->makeRoutingPlugin($products, true, null, null);
                                $item     = $this->makeParent($routed, 'view=products&catid=' . $ids['root'], 'shop');
                                $item->language = 'yy-YY';

                                foreach ($this->collect($routed, $item, $on)->nodes as $node) {
                                    if ($node->uid === 'j2commerce.category.' . $ids['child']) {
                                        $links[] = (string) $node->link;
                                    }
                                }

                                return true;
                            });

                            return $links;
                        };

                        return $this->expectLinks($run('yy-YY'), [$root . '/yy/osmapcat-branch/osmapcat-child'])
                            && $this->expectLinks($run('*'), [$root . '/yy/osmapcat-own-child']);
                    }));
                });

                $this->test('Below that menu item too, a product in the category above with the alias of a category takes the address', function () use ($withMenus, $linksOf, $branchMenu, $on, $ids, $root) {
                    $links = [];
                    $withMenus([$branchMenu], function () use (&$links, $linksOf, $on, $ids): bool {
                        $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, '');
                        $routed->fixtureUnlistedProducts = [(object) ['catid' => $ids['parent'], 'alias' => 'osmapcat-child']];
                        $links = $linksOf($routed, ['child', 'grandchild'], $on);

                        return true;
                    });

                    return $this->expectLinks($links, [$root . '/osmapcat-branch/osmapcat-child/osmapcat-grandchild']);
                });

                $this->test('With that menu item present, the product nodes and the output without the option are unchanged', function () use ($withMenus, $branchMenu, $plugin, $parent, $on, $productNodes) {
                    $plain   = $this->collect($plugin, $parent(), [])->nodes;
                    $same    = false;
                    $withMenus([$branchMenu], function () use (&$same, $plain, $plugin, $parent, $on, $productNodes): bool {
                        $same = serialize($this->collect($plugin, $parent(), [])->nodes) === serialize($plain)
                            && serialize($this->collect($plugin, $parent(), ['category_nodes' => 0])->nodes) === serialize($plain)
                            && serialize($productNodes($this->collect($plugin, $parent(), $on)->nodes)) === serialize($plain);

                        return true;
                    });

                    return $same;
                });

                // With the language filter on, Joomla's category tree leaves
                // out a subcategory in another language and what lies below
                // it, so its products do not make a card on the page.
                $this->test('Language filter on, category list page whose only subcategory is in another language: no card and no popular product, no node, also with empty categories shown', function () use ($withMenus, $linksOf, $parentMenu, $on, $ids) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', function () use ($withMenus, $linksOf, $parentMenu, $on, $ids): bool {
                        $db          = $this->db;
                        $setLanguage = function (string $language) use ($db, $ids): void {
                            $q = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
                            $db->setQuery(
                                $q->update($db->quoteName('#__categories'))
                                    ->set($db->quoteName('language') . ' = ' . $db->quote($language))
                                    ->where($db->quoteName('id') . ' = ' . (int) $ids['child'])
                            )->execute();
                        };
                        $linksWith = function (array $menuParams) use ($withMenus, $linksOf, $parentMenu, $on, $ids): array {
                            $links = [];
                            $withMenus([array_merge($parentMenu, ['params' => json_encode($menuParams)])], function () use (&$links, $linksOf, $on, $ids): bool {
                                $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, null);
                                $links  = $linksOf($routed, ['parent'], $on);

                                return true;
                            });

                            return $links;
                        };

                        $cardsOnly = ['subcategory_display_mode' => 'categories'];
                        $shown     = $linksWith($cardsOnly);

                        try {
                            $setLanguage('yy-YY');
                            $hidden    = $linksWith($cardsOnly);
                            $showEmpty = $linksWith($cardsOnly + ['show_empty_categories' => 1]);
                            // The popular products come from the same
                            // category tree, so they are left out as well.
                            $popular   = $linksWith(['subcategory_display_mode' => 'categories_popular']);
                        } finally {
                            $setLanguage('*');
                        }

                        if (count($shown) !== 1 || !str_ends_with($shown[0], '/osmapcat-anc')) {
                            echo '  subcategory for all languages: expected one node ending in /osmapcat-anc, got ' . json_encode($shown) . "\n";

                            return false;
                        }

                        return $this->expectLinks($hidden, []) && $this->expectLinks($showEmpty, []) && $this->expectLinks($popular, []);
                    }));
                });

                // Below a product list menu item the shop reads the last URL
                // segment as a product of the category above first.
                $this->test('Product in the category above with the alias of a category: the address is the product, no category node', function () use ($keysFor) {
                    return $this->expectLinks(
                        $keysFor(['root' => ['alias' => 'osmapcat-a']], [], ''),
                        ['foreign', 'parent', 'child', 'grandchild', 'menu']
                    );
                });

                // The router does not ask whether that product is published.
                $this->test('Unpublished product in the category above with the alias of a category: the address still resolves to the product, no category node', function () use ($keysFor, $ids) {
                    return $this->expectLinks(
                        $keysFor([], [], '', [(object) ['catid' => $ids['root'], 'alias' => 'osmapcat-a']]),
                        ['foreign', 'parent', 'child', 'grandchild', 'menu']
                    );
                });

                $this->test('Product with the alias of a category but in another category: the category keeps its node', function () use ($keysFor, $ids, $allKeys) {
                    return $this->expectLinks(
                        $keysFor([], [], '', [(object) ['catid' => $ids['parent'], 'alias' => 'osmapcat-a']]),
                        $allKeys
                    );
                });

                // OSMap lists a menu item itself only when it is for all
                // languages or in the language of the walk.
                $this->test('Menu item of the category in the same menu but in another language than the list menu item: the node stays, with the address of that menu item', function () use ($linksOf, $ids, $on, $option, $root) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage('yy-YY', 'yy', function () use ($linksOf, $ids, $on, $option, $root): bool {
                        $links = [];
                        $this->withMenuItem('yy-YY', function () use (&$links, $linksOf, $ids, $on): bool {
                            $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, null);
                            $links  = $linksOf($routed, ['foreign'], $on);

                            return true;
                        }, ['link' => $option . '&view=products&catid=' . $ids['foreign'], 'published' => 1, 'path' => 'osmapcat-own-yy']);

                        return $this->expectLinks($links, [$root . '/yy/osmapcat-own-yy']);
                    }));
                });

                $this->test('Category list menu item without a category, earlier in menu order than the one of a parent category: it is the address', function () use ($withMenus, $linksOf, $parentMenu, $rootMenu, $plugin, $on, $root) {
                    $links = [];
                    $withMenus([$parentMenu, $rootMenu], function () use (&$links, $linksOf, $plugin, $on): bool {
                        $links = $linksOf($plugin, ['a', 'parent', 'child'], $on);

                        return true;
                    });

                    return $this->expectLinks($links, [
                        $root . '/osmapcat-all/osmapcat-root/osmapcat-a',
                        $root . '/osmapcat-all/osmapcat-root/osmapcat-parent',
                        $root . '/osmapcat-all/osmapcat-root/osmapcat-parent/osmapcat-child',
                    ]);
                });

                $this->test('Competing category list menu items: product nodes unchanged, option off and missing unchanged', function () use ($withMenus, $parentMenu, $rootMenu, $plugin, $parent, $on, $missing, $productNodes) {
                    $same = false;
                    $withMenus([$parentMenu, $rootMenu], function () use (&$same, $plugin, $parent, $on, $missing, $productNodes): bool {
                        $same = $productNodes($this->collect($plugin, $parent(), $on)->nodes) == $missing
                            && $this->collect($plugin, $parent())->nodes == $missing
                            && $this->collect($plugin, $parent(), ['category_nodes' => 0])->nodes == $missing
                            && serialize($this->collect($plugin, $parent(), ['category_nodes' => 0])->nodes) === serialize($missing);

                        return true;
                    });

                    return $same;
                });

                $this->test('Two languages: the category list menu item in the page language is the address, ahead of an earlier one for all languages and of one in another language', function () use ($withMenus, $linksOf, $parentMenu, $rootMenu, $ids, $on, $root) {
                    return $this->withLanguageSetup(true, true, function () use ($withMenus, $linksOf, $parentMenu, $rootMenu, $ids, $on, $root): bool {
                        $links = [];
                        $withMenus([
                            array_merge($parentMenu, ['language' => 'zz-ZZ', 'path' => 'osmapcat-zz']),
                            $rootMenu,
                            array_merge($parentMenu, ['language' => 'yy-YY', 'path' => 'osmapcat-yy', 'lft' => -5]),
                        ], function () use (&$links, $linksOf, $ids, $on): bool {
                            $routed = $this->makeRoutingPlugin($this->categoryTreeProducts($ids), true, null, null);
                            $links  = $linksOf($routed, ['a', 'parent', 'child'], $on);

                            return true;
                        });

                        return $this->expectLinks($links, [
                            $root . '/osmapcat-all/osmapcat-root/osmapcat-a',
                            $root . '/osmapcat-zz',
                            $root . '/osmapcat-zz/osmapcat-child',
                        ]);
                    });
                });

                $this->test('Language filter off: the language of a product does not matter', function () use ($keysFor, $allKeys) {
                    return $this->withLanguageSetup(false, false, fn () => $this->withLanguage('yy-YY', 'yy', fn () => $this->expectLinks(
                        $keysFor(['menu' => ['language' => 'yy-YY'], 'grandchild' => ['language' => 'yy-YY']], [], null),
                        $allKeys
                    )));
                });

                // Category links below the menu item, in tree order, with the
                // given prefix per category key ('' = no prefix, null = left out).
                $expected = static function (array $prefixes) use ($root): array {
                    $paths = [
                        'a' => 'osmapcat-a', 'foreign' => 'osmapcat-foreign', 'parent' => 'osmapcat-parent',
                        'child' => 'osmapcat-parent/osmapcat-child', 'grandchild' => 'osmapcat-parent/osmapcat-child/osmapcat-grandchild',
                        'menu' => 'osmapcat-menu',
                    ];
                    $links = [];

                    foreach ($paths as $key => $path) {
                        $prefix = array_key_exists($key, $prefixes) ? $prefixes[$key] : $prefixes['*'];

                        if ($prefix !== null) {
                            $links[] = $root . '/' . $prefix . 'shop/' . $path;
                        }
                    }

                    return $links;
                };

                $this->test('Language filter on, menu item zz-ZZ: yy-YY category left out, the others under /zz/', function () use ($languageLinks, $expected) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage(
                        'yy-YY',
                        'yy',
                        fn () => $this->expectLinks($languageLinks('zz-ZZ'), $expected(['*' => 'zz/', 'foreign' => null]))
                    ));
                });

                $this->test("Language filter on, menu item '*': yy-YY category under /yy/, '*' categories under the default language", function () use ($languageLinks, $expected) {
                    return $this->withLanguageSetup(true, false, fn () => $this->withLanguage(
                        'yy-YY',
                        'yy',
                        fn () => $this->expectLinks($languageLinks('*'), $expected(['*' => 'zz/', 'foreign' => 'yy/']))
                    ));
                });

                $this->test('"Remove URL Language Code", menu item in the default language: no prefix, yy-YY category left out', function () use ($languageLinks, $expected) {
                    return $this->withLanguageSetup(true, true, fn () => $this->withLanguage(
                        'yy-YY',
                        'yy',
                        fn () => $this->expectLinks($languageLinks('zz-ZZ'), $expected(['*' => '', 'foreign' => null]))
                    ));
                });

                $this->test('Language filter off: no category is left out for its language', function () use ($languageLinks, $expected) {
                    return $this->withLanguageSetup(false, false, fn () => $this->withLanguage(
                        'yy-YY',
                        'yy',
                        fn () => $this->expectLinks($languageLinks('zz-ZZ'), $expected(['*' => 'zz/']))
                    ));
                });

                return true;
            });
        });

        // The real product query of this stack: without the option, and with it
        // switched off, the output is the same; switched on, the product nodes
        // are still the same ones in the same order.
        $plugin = $this->makePlugin();
        $item   = fn () => $this->makeParent($plugin, 'view=categories', 'shop');
        $before = $this->collect($plugin, $item())->nodes;

        $this->test('Real catalogue, option off: identical to the output without the option', function () use ($plugin, $item, $before) {
            return $before !== [] && $this->collect($plugin, $item(), ['category_nodes' => 0])->nodes == $before;
        });

        $this->test('Real catalogue, option on: product nodes unchanged' . ($this->isJ6 ? ', category nodes ahead of them' : ', no category nodes on J2Store'), function () use ($plugin, $item, $before, $on, $categoryNodes, $productNodes) {
            $nodes      = $this->collect($plugin, $item(), $on)->nodes;
            $categories = $categoryNodes($nodes);

            if ($productNodes($nodes) != $before) {
                return false;
            }

            return $this->isJ6
                ? $categories !== [] && array_slice($nodes, 0, count($categories)) == $categories
                : $categories === [];
        });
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

    /**
     * A plugin whose site router answers from a queue: each entry is the
     * address (path and query) the router builds, or a \Throwable it throws.
     * The calls are counted. Category paths and the languages of each
     * category chain come from fixtures, the request language is pinned and
     * the router counts as usable unless $usable is false.
     *
     * @param array<int, string>   $paths     category path by id
     * @param array<int, string[]> $languages languages of category and ancestors by id
     */
    private function makeRouterPlugin(array $paths, array $languages = [], string $requestLanguage = 'en-GB', bool $usable = true): object
    {
        $plugin = new class (['params' => new Registry([])]) extends \Advans\Plugin\Osmap\J2Commerce\Extension\J2Commerce {
            /** @var array<int, string|\Throwable> */
            public array $answers = [];
            public int $calls = 0;
            /** @var string[] */
            public array $urls = [];
            /** @var array<int, string> */
            public array $fixturePaths = [];
            /** @var array<int, string[]> */
            public array $fixtureLanguages = [];
            public string $fixtureRequestLanguage = 'en-GB';
            public bool $fixtureUsable = true;

            protected function buildSiteRoute(string $url): Uri
            {
                $this->calls++;
                $this->urls[] = $url;
                $answer       = array_shift($this->answers) ?? '';

                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return new Uri($answer);
            }

            protected function siteRouterUsable(): bool
            {
                return $this->fixtureUsable;
            }

            protected function requestLanguage(): string
            {
                return $this->fixtureRequestLanguage;
            }

            protected function categoryPath(int $catid): string
            {
                return $this->fixturePaths[$catid] ?? '';
            }

            protected function categoryLanguages(int $catid): array
            {
                return $this->fixtureLanguages[$catid] ?? ['*'];
            }
        };
        $plugin->setDatabase($this->db);
        $plugin->fixturePaths           = $paths;
        $plugin->fixtureLanguages       = $languages;
        $plugin->fixtureRequestLanguage = $requestLanguage;
        $plugin->fixtureUsable          = $usable;

        return $plugin;
    }

    /**
     * routerCategoryQuery(): when the query form (J2Commerce 6.7.1) is used,
     * when the path form (6.7.0) stays, and which answers are kept.
     */
    private function testRouterCategoryQuery(): void
    {
        echo "\n--- routerCategoryQuery(): query form only below the menu item passed in, answers kept ---\n";

        $method = new \ReflectionMethod(self::MAIN_CLASS, 'routerCategoryQuery');
        $ask    = static fn (object $plugin, int $catid, int $itemId, string $menuPath, ?string $pageLanguage, array $menus): string
            => $method->invoke($plugin, $catid, $itemId, $menuPath, $pageLanguage, $menus);

        // 40 = shop (product list menu item 501, path shop-menu), 41..44 below it.
        $paths   = [40 => 'shop', 41 => 'shop/a', 42 => 'shop/b', 43 => 'shop/c', 44 => 'shop/d'];
        $noMenus = ['products' => [40 => [(object) ['id' => 501, 'language' => '*']]], 'categories' => []];
        $base    = rtrim((string) Uri::base(true), '/');
        $built   = static fn (string $route, string $query = ''): string
            => $base . '/index.php/' . $route . ($query !== '' ? '?' . $query : '');
        $keep    = static fn (int $catid): string => 'view=products&catid=' . $catid . '&Itemid=501';

        $this->test('6.7.1: catid kept below the menu item passed in → query form', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(41))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === 'view=products&catid=41'
                && $plugin->urls === ['index.php?option=com_j2commerce&view=products&catid=41&Itemid=501'];
        });

        $this->test('6.7.0: router builds the category path → path form (unchanged)', function () use ($ask, $paths, $noMenus, $built) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu/a')];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === '';
        });

        $this->test('catid kept but below another menu item → path form', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('other-menu', $keep(41))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === '';
        });

        $this->test('catid kept below a longer path than the menu item → path form', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu/a', $keep(41))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === '';
        });

        $this->test('Home menu item: catid kept at the site root → query form', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('', $keep(41))];

            return $ask($plugin, 41, 501, '', null, $noMenus) === 'view=products&catid=41';
        });

        $this->test('Home menu item: catid kept below another menu item → path form', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(41))];

            return $ask($plugin, 41, 501, '', null, $noMenus) === '';
        });

        $sef = (string) $this->db->setQuery(
            $this->db->getQuery(true)
                ->select($this->db->quoteName('sef'))
                ->from($this->db->quoteName('#__languages'))
                ->where($this->db->quoteName('published') . ' = 1')
                ->where($this->db->quoteName('sef') . " <> ''")
                ->setLimit(1)
        )->loadResult();

        if ($sef !== '') {
            $this->test('Language prefix before the menu path → query form', function () use ($ask, $paths, $noMenus, $built, $keep, $sef) {
                $plugin          = $this->makeRouterPlugin($paths);
                $plugin->answers = [$built($sef . '/shop-menu', $keep(41))];

                return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === 'view=products&catid=41';
            });
        }

        $this->test('Positive answer kept for the next uncovered category (one router call)', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(41))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === 'view=products&catid=41'
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === 'view=products&catid=42'
                && $plugin->calls === 1;
        });

        $this->test('Path form answer kept: the next uncovered category is not asked', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu/a'), $built('shop-menu', $keep(42))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === ''
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === ''
                && $plugin->calls === 1;
        });

        $this->test('Wrong menu path kept as negative: the next uncovered category is not asked', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('other-menu', $keep(41)), $built('shop-menu', $keep(42))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === ''
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === ''
                && $plugin->calls === 1;
        });

        $this->test('Other query kept as negative: the next uncovered category is not asked', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(41) . '&limitstart=0'), $built('shop-menu', $keep(42))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === ''
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === ''
                && $plugin->calls === 1;
        });

        $this->test('Router failure kept as negative: no second router call', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [new \RuntimeException('router down'), $built('shop-menu', $keep(42))];

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === ''
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === ''
                && $plugin->calls === 1;
        });

        $this->test('Router not usable (no SEF / not site): path form, router not asked', function () use ($ask, $paths, $noMenus) {
            $plugin = $this->makeRouterPlugin($paths, [], 'en-GB', false);

            return $ask($plugin, 41, 501, 'shop-menu', null, $noMenus) === ''
                && $ask($plugin, 42, 501, 'shop-menu', null, $noMenus) === ''
                && $plugin->calls === 0;
        });

        // 43 is covered by a category list menu item rooted at it.
        $covered = $noMenus;
        $covered['categories'][] = (object) ['id' => 601, 'language' => '*', 'rootCategory' => 43];

        $this->test('Covered category: asked itself, its answer kept for it alone', function () use ($ask, $paths, $covered, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu/c'), $built('shop-menu', $keep(41))];

            return $ask($plugin, 43, 501, 'shop-menu', null, $covered) === ''
                && $ask($plugin, 43, 501, 'shop-menu', null, $covered) === ''
                && $plugin->calls === 1
                && $ask($plugin, 41, 501, 'shop-menu', null, $covered) === 'view=products&catid=41'
                && $plugin->calls === 2;
        });

        // Language filter on: page language de-CH, request language en-GB.
        // 44 is covered only by an en-GB menu item; for de-CH it is uncovered.
        $foreign = $noMenus;
        $foreign['categories'][] = (object) ['id' => 602, 'language' => 'en-GB', 'rootCategory' => 44];

        $this->test('Other page language, category covered only in the request language: not asked before a version answer', function () use ($ask, $paths, $foreign) {
            $plugin = $this->makeRouterPlugin($paths);

            return $ask($plugin, 44, 501, 'shop-menu', 'de-CH', $foreign) === '' && $plugin->calls === 0;
        });

        $this->test('Other page language: version answer from an askable category applies to it', function () use ($ask, $paths, $foreign, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(41))];

            return $ask($plugin, 41, 501, 'shop-menu', 'de-CH', $foreign) === 'view=products&catid=41'
                && $ask($plugin, 44, 501, 'shop-menu', 'de-CH', $foreign) === 'view=products&catid=44'
                && $plugin->calls === 1;
        });

        $this->test('Category in the page language, hidden in the request language: not asked, no version answer', function () use ($ask, $paths, $noMenus, $built, $keep) {
            $plugin          = $this->makeRouterPlugin($paths, [42 => ['*', 'de-CH']]);
            $plugin->answers = [$built('shop-menu/a')];

            return $ask($plugin, 42, 501, 'shop-menu', 'de-CH', $noMenus) === ''
                && $plugin->calls === 0
                && $ask($plugin, 41, 501, 'shop-menu', 'de-CH', $noMenus) === ''
                && $plugin->calls === 1;
        });

        $this->test('Same page and request language, category covered in another language only: version answer applies', function () use ($ask, $paths, $built, $keep) {
            $menus = ['products' => [44 => [(object) ['id' => 503, 'language' => 'de-CH']]], 'categories' => []];
            $plugin          = $this->makeRouterPlugin($paths);
            $plugin->answers = [$built('shop-menu', $keep(44))];

            return $ask($plugin, 44, 501, 'shop-menu', 'en-GB', $menus) === 'view=products&catid=44'
                && $ask($plugin, 41, 501, 'shop-menu', 'en-GB', $menus) === 'view=products&catid=41'
                && $plugin->calls === 1;
        });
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
        $this->testCategoryNodes();
        $this->testRouterCategoryQuery();
        $this->testJ2CommerceNewFullList();

        echo "\n=== Plugin Emit Test Summary ===\n";
        echo "Passed: {$this->passed}, Failed: {$this->failed}\n";

        return $this->failed === 0;
    }
}

$test = new PluginEmitTest();
exit($test->run() ? 0 : 1);
