<?php
/**
 * Plugin Class Tests for OSMap J2Commerce Plugin
 */
define('_JEXEC', 1);

// This suite asserts the dispatch on the standard stacks, with exact product URLs that carry no
// language prefix. The dedicated SEF stacks (J2COMMERCE_SEF=1) mark the fixture articles with a
// language, so every product URL there starts with /de/, and 08-sitemap-http-sef.php is the suite
// for those stacks. CI runs only 08 on the SEF containers. `./run-tests.sh all` on such a container
// would otherwise fail here on the prefix alone, before any dispatch behaviour is judged. This is
// the mirror image of the guard in 08, with the same TEST_STRICT_SKIP rule.
if (getenv('J2COMMERCE_SEF') === '1') {
    if (getenv('TEST_STRICT_SKIP') === '1') {
        fwrite(STDERR, "FAILED: this suite runs on the standard stacks, but J2COMMERCE_SEF=1 is set (TEST_STRICT_SKIP=1)\n");
        exit(1);
    }

    fwrite(STDOUT, "skipped: standard-stack suite, J2COMMERCE_SEF=1 is set\n");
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

// Use DI container instead of deprecated Factory::getDbo()
Factory::getContainer()->get(DatabaseInterface::class);

// Load the REAL OSMap library (Collector, Item) installed in the test image so
// the collection/emit path runs against real OSMap classes. Stubs are only
// defined if OSMap could not be loaded at all.
$REAL_OSMAP = osmap_ensure_classes();
echo 'Real OSMap library loaded: ' . ($REAL_OSMAP ? 'yes' : 'NO (stubs)') . "\n";

/**
 * Collector that records nodes. Extends the real OSMap Collector (or the
 * fallback stub) and overrides printNode() with a signature-compatible method.
 * The empty constructor bypasses the real Collector's SitemapInterface
 * requirement — only printNode() is needed here.
 */
class ClassTestRecordingCollector extends \Alledia\OSMap\Sitemap\Collector
{
    /** @var object[] */
    public array $nodes = [];
    public function __construct() {}
    public function printNode($node): bool
    {
        $this->nodes[] = (object) $node;
        return true;
    }
}

// Register plugin's PSR-4 namespace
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

require_once JPATH_PLUGINS . '/osmap/j2commerce/j2commerce.php';

class PluginClassTest
{
    private int $passed = 0;
    private int $failed = 0;

    private function makePlugin(string $class): object
    {
        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $params = new \Joomla\Registry\Registry([]);
        $plugin = new $class(['params' => $params]);
        $plugin->setDatabase($db);

        return $plugin;
    }

    private function currentOption(): string
    {
        return getenv('J2COMMERCE_STACK') === 'j6' ? 'com_j2commerce' : 'com_j2store';
    }

    private function expectedLink(string $alias): string
    {
        // The fixture menu item and articles are '*': with the language filter on
        // (production-like lane) they are served under the default language prefix.
        $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

        return rtrim(\Joomla\CMS\Uri\Uri::root(), '/') . osmap_wildcard_url_prefix($db) . '/shop/' . $alias;
    }

    public function run(): bool
    {
        echo "=== Plugin Class Tests ===\n\n";

        $this->test('Plugin entry point is loadable', function () {
            require_once JPATH_PLUGINS . '/osmap/j2commerce/j2commerce.php';
            return class_exists('PlgOsmapJ2commerce');
        });

        $this->test('PlgOsmapJ2commerce extends CMSPlugin', function () {
            return is_subclass_of('PlgOsmapJ2commerce', 'Joomla\\CMS\\Plugin\\CMSPlugin');
        });

        $this->test('getTree() method exists', function () {
            return method_exists('PlgOsmapJ2commerce', 'getTree');
        });

        $this->test('getComponentElement() method exists', function () {
            return method_exists('PlgOsmapJ2commerce', 'getComponentElement');
        });

        $this->test('J2Commerce handles com_j2store', function () {
            $plugin = $this->makePlugin('Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2Commerce');
            return $plugin->getComponentElement() === 'com_j2store';
        });

        $this->test('J2CommerceNew class exists', function () {
            return class_exists('Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew');
        });

        $this->test('J2CommerceNew extends J2Commerce', function () {
            return is_subclass_of(
                'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew',
                'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2Commerce'
            );
        });

        $this->test('J2CommerceNew handles com_j2commerce', function () {
            $plugin = $this->makePlugin('Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew');
            return $plugin->getComponentElement() === 'com_j2commerce';
        });

        $this->test('J2CommerceNew uses j2commerce_products table', function () {
            $plugin = $this->makePlugin('Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew');
            $rc     = new ReflectionClass($plugin);
            $prop   = $rc->getProperty('productsTable');
            $prop->setAccessible(true);
            return $prop->getValue($plugin) === '#__j2commerce_products';
        });

        // --- Reflection: method existence on J2Commerce ---
        $j2cClass = 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2Commerce';
        foreach ([
            'getTree',
            'emitSingleProduct',
            'emitProductsForCategory',
            'emitAllProducts',
            'printProductNode',
            'printMenuPathNode',
            'loadProducts',
            'createDbQuery',
        ] as $method) {
            $this->test("J2Commerce::$method() exists", function () use ($j2cClass, $method) {
                return method_exists($j2cClass, $method);
            });
        }

        // --- Reflection: method existence on J2CommerceNew ---
        $newClass = 'Advans\\Plugin\\Osmap\\J2Commerce\\Extension\\J2CommerceNew';
        $this->test('J2CommerceNew inherits emitSingleProduct()', function () use ($newClass) {
            if (!class_exists($newClass)) return false;
            $rc = new ReflectionClass($newClass);
            // Method must exist (inherited or overridden) and be callable
            return $rc->hasMethod('emitSingleProduct');
        });

        $this->test('J2CommerceNew::emitSingleProduct() uses j2commerce_products table', function () use ($newClass) {
            if (!class_exists($newClass)) return false;
            $rc  = new ReflectionClass($newClass);
            $obj = $rc->newInstanceWithoutConstructor();
            // productsTable property must be set to #__j2commerce_products
            $prop = $rc->getProperty('productsTable');
            $prop->setAccessible(true);
            return $prop->getValue($obj) === '#__j2commerce_products';
        });

        // --- emitSingleProduct() round-trip: real DB query, no crash ---
        $this->test('emitSingleProduct() returns null for non-existent article (no crash)', function () use ($j2cClass) {
            $db         = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $params     = new \Joomla\Registry\Registry([]);

            $plugin = new $j2cClass(['params' => $params]);
            $plugin->setDatabase($db);

            // Recording collector — real OSMap Collector subtype.
            $collector = new ClassTestRecordingCollector();

            $parent = osmap_make_item([]);

            $rc     = new ReflectionClass($plugin);
            $method = $rc->getMethod('emitSingleProduct');
            $method->setAccessible(true);

            // Article ID 999999999 does not exist — must return without adding nodes
            $method->invoke($plugin, $collector, $parent, new \Joomla\Registry\Registry(), 999999999);

            return count($collector->nodes) === 0;
        });

        // --- J2CommerceNew::emitSingleProduct() round-trip ---
        $this->test('J2CommerceNew::emitSingleProduct() queries #__j2commerce_products (no crash)', function () use ($newClass) {
            $db         = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $params     = new \Joomla\Registry\Registry([]);

            $plugin = new $newClass(['params' => $params]);
            $plugin->setDatabase($db);

            // Recording collector — real OSMap Collector subtype.
            $collector = new ClassTestRecordingCollector();

            $parent = osmap_make_item([]);
            $rc     = new ReflectionClass($plugin);
            $method = $rc->getMethod('emitSingleProduct');
            $method->setAccessible(true);

            // Non-existent article — must not crash even against #__j2commerce_products
            $method->invoke($plugin, $collector, $parent, new \Joomla\Registry\Registry(), 999999999);

            return count($collector->nodes) === 0;
        });

        // --- Real public dispatch against a seeded product (issue #99) ---
        // Article 9001 (Test Product Alpha) has an enabled product row on both
        // stacks. Drive the public plugin entry point through getTree() so the
        // component/table selection happens the same way OSMap triggers it.
        $this->test('PlgOsmapJ2commerce emits a real node for seeded product 9001', function () {
            $plugin = $this->makePlugin('PlgOsmapJ2commerce');
            $collector = new ClassTestRecordingCollector();
            $parent    = osmap_make_item([
                'id'         => 9001,
                'component'  => $this->currentOption(),
                'link'       => 'index.php?option=' . $this->currentOption() . '&view=product&id=9001',
                'path'       => 'shop',
                'browserNav' => 0,
            ]);

            $plugin->getTree($collector, $parent, new \Joomla\Registry\Registry());

            return count($collector->nodes) === 1
                && $collector->nodes[0]->link === $this->expectedLink('test-product-alpha')
                && $collector->nodes[0]->uid  === 'j2commerce.product.9001';
        });

        // A query failure has to stay invisible to OSMap but must reach the log
        // (issue #177). A callback logger records what the plugin writes, so a
        // regression to a silent catch fails here and not only the node count.
        $logged = [];
        \Joomla\CMS\Log\Log::addLogger(
            [
                'logger'   => 'callback',
                'callback' => static function ($entry) use (&$logged): void {
                    $logged[] = (string) $entry->message;
                },
            ],
            \Joomla\CMS\Log\Log::ALL,
            ['plg_osmap_j2commerce']
        );

        $this->test('Query failures in getTree(view=products) are caught, logged and emit no node', function () use (&$logged) {
            $plugin = new class (['params' => new \Joomla\Registry\Registry([])]) extends \Advans\Plugin\Osmap\J2Commerce\Extension\J2Commerce {
                protected string $productsTable = '#__content';
            };
            $plugin->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));

            $collector = new ClassTestRecordingCollector();
            $parent    = osmap_make_item([
                'id'         => 9001,
                'component'  => 'com_j2store',
                'link'       => 'index.php?option=com_j2store&view=products',
                'path'       => 'shop',
                'browserNav' => 0,
            ]);
            $before = count($logged);
            $plugin->getTree($collector, $parent, new \Joomla\Registry\Registry([]));

            $newEntries = array_slice($logged, $before);

            return count($collector->nodes) === 0
                && $newEntries !== []
                && str_contains(implode(' ', $newEntries), 'plg_osmap_j2commerce:');
        });

        echo "\n=== Plugin Class Test Summary ===\n";
        echo "Passed: {$this->passed}, Failed: {$this->failed}\n";
        return $this->failed === 0;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            if ($fn()) {
                echo "PASS {$name}\n";
                $this->passed++;
            } else {
                echo "FAIL {$name}\n";
                $this->failed++;
            }
        } catch (\Throwable $e) {
            echo "FAIL {$name} — {$e->getMessage()}\n";
            $this->failed++;
        }
    }
}

$test = new PluginClassTest();
exit($test->run() ? 0 : 1);
