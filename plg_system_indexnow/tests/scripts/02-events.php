<?php
/**
 * The installed plugin against the real Joomla events: key creation and key file on saving its own settings,
 * the public filter on articles, menu items, categories and the products of a synthetic shop, and that nothing
 * is submitted from a site that is not the reported host (the fixture runs under http://localhost, so every one
 * of these cases ends before the POST). The last part lets the fixture answer as the reported https host and
 * replaces the transport, so the submission itself runs without a request leaving the container.
 */
require __DIR__ . '/bootstrap.php';

use Advans\Plugin\System\IndexNow\Extension\IndexNow;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Dispatcher;
use Joomla\Event\Event;
use Joomla\Event\Priority;
use Joomla\Registry\Registry;

$make = static function (array $params) use ($app, $db): IndexNow {
    $plugin = new IndexNow(['name' => 'indexnow', 'type' => 'system', 'params' => json_encode($params)]);
    $plugin->setApplication($app);
    $plugin->setDatabase($db);

    return $plugin;
};
$table = static fn (string $element, array $params): object => (object) [
    'type' => 'plugin', 'folder' => 'system', 'element' => $element, 'params' => json_encode($params),
];
$saveSettings = static function (IndexNow $plugin, object $row): void {
    $plugin->onExtensionBeforeSave(new Event('onExtensionBeforeSave', ['context' => 'com_plugins.plugin', 'subject' => $row, 'isNew' => false]));
    $plugin->onExtensionAfterSave(new Event('onExtensionAfterSave', ['context' => 'com_plugins.plugin', 'subject' => $row, 'isNew' => false]));
};
$logFile = rtrim((string) $app->get('log_path', JPATH_ADMINISTRATOR . '/logs'), '/') . '/plg_system_indexnow.php';
$log = static fn (): string => is_file($logFile) ? (string) file_get_contents($logFile) : '';
$keyFiles = static fn (): array => array_values(preg_grep('~/[0-9a-f]{32}\.txt$~', glob(JPATH_ROOT . '/*.txt') ?: []));
$articleId = 0;
$created = [];
$menuIds = [];
$categoryMetadata = null;
$liveSite = null;
// The active item of the site menu, reset after the cases that set it.
$activeItem = new ReflectionProperty(\Joomla\CMS\Menu\AbstractMenu::class, 'active');
$shopExtension = 0;
$shopTable = false;
$shop6Extension = 0;
$shop6Table = false;
// ComponentHelper keeps the list of enabled components for the whole process.
$forgetComponents = static function (): void {
    (new ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, []);
};

try {
    // Key and key file.
    $row = $table('indexnow', ['key' => '']);
    $saveSettings($make([]), $row);
    $key = (string) (new Registry($row->params))->get('key', '');
    $created[] = JPATH_ROOT . '/' . $key . '.txt';
    indexnowAssert((bool) preg_match('~^[0-9a-f]{32}$~', $key), 'Saving the settings with an empty key creates a key');
    indexnowAssert(trim((string) @file_get_contents(JPATH_ROOT . '/' . $key . '.txt')) === $key, 'Saving the settings writes the key file into the site root');

    $invalid = $table('indexnow', ['key' => 'not a key']);
    $saveSettings($make(['key' => $key]), $invalid);
    $newKey = (string) (new Registry($invalid->params))->get('key', '');
    $created[] = JPATH_ROOT . '/' . $newKey . '.txt';
    indexnowAssert($newKey !== $key && (bool) preg_match('~^[0-9a-f]{32}$~', $newKey), 'An invalid key is replaced by a new one');
    indexnowAssert(!is_file(JPATH_ROOT . '/' . $key . '.txt') && is_file(JPATH_ROOT . '/' . $newKey . '.txt'),
        'A changed key removes the old key file and writes the new one');

    // A custom key whose file name belongs to an unrelated file: that file stays, and so does the old key file.
    $foreign = JPATH_ROOT . '/customkey1.txt';
    file_put_contents($foreign, 'unrelated');
    $created[] = $foreign;
    $saveSettings($make(['key' => $newKey]), $table('indexnow', ['key' => 'customkey1']));
    indexnowAssert(file_get_contents($foreign) === 'unrelated', 'An existing file with the name of the key file is never overwritten');
    indexnowAssert(trim((string) file_get_contents(JPATH_ROOT . '/' . $newKey . '.txt')) === $newKey,
        'The old key file stays while the new one could not be written');

    $other = $table('other', ['key' => '']);
    $before = $keyFiles();
    $saveSettings($make([]), $other);
    indexnowAssert((string) (new Registry($other->params))->get('key', '') === '' && $keyFiles() === $before,
        'Saving another plugin creates no key and no key file');

    // Articles: the fixture runs under http://localhost, so the reported host never submits.
    $now = \Joomla\CMS\Factory::getDate()->toSql();
    $article = (object) [
        'title' => 'IndexNow fixture', 'alias' => 'indexnow-fixture-' . bin2hex(random_bytes(3)), 'introtext' => '<p>Fixture</p>',
        'fulltext' => '', 'state' => 1, 'catid' => 2, 'created' => $now, 'created_by' => 0, 'modified' => $now, 'modified_by' => 0,
        'images' => '{}', 'urls' => '{}', 'attribs' => '{}', 'metakey' => '', 'metadesc' => '', 'metadata' => '{}', 'access' => 1,
        'language' => '*', 'note' => '',
    ];
    $db->insertObject('#__content', $article, 'id');
    $articleId = (int) $article->id;
    indexnowAssert($articleId > 0, 'A synthetic public article exists');

    $save = static function (IndexNow $plugin) use ($articleId): void {
        $plugin->onContentAfterSave(new Event('onContentAfterSave', ['context' => 'com_content.article', 'subject' => (object) ['id' => $articleId], 'isNew' => false]));
    };
    $params = ['key' => $newKey, 'endpoint' => 'https://indexnow.example.test/indexnow', 'send_products' => 1];

    $start = strlen($log());
    $save($make(['key' => $newKey]));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: no_endpoint'), 'Without an endpoint nothing is submitted');

    $start = strlen($log());
    $save($make($params));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: no_host'), 'A site under localhost has no public host to report for');

    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    $entry = substr($log(), $start);
    indexnowAssert(str_contains($entry, 'skipped: not_https, 1 url(s)'),
        'A public article yields its URL, the http site still submits nothing (shop products on without a shop: no error)');
    indexnowAssert(!str_contains($entry, $newKey), 'The log never carries the key');

    $db->setQuery('UPDATE #__content SET state = 0 WHERE id = ' . $articleId)->execute();
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'An unpublished article yields no URL');

    $db->setQuery('UPDATE #__content SET state = 1, access = 2 WHERE id = ' . $articleId)->execute();
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'An article with registered access yields no URL');

    $db->setQuery('UPDATE #__content SET access = 1 WHERE id = ' . $articleId)->execute();
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com', 'send_articles' => 0]));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'Switching articles off yields no URL');

    $start = strlen($log());
    $make($params + ['host' => 'www.example.com'])->onContentChangeState(new Event('onContentChangeState',
        ['context' => 'com_content.article', 'subject' => [$articleId], 'value' => 0]));
    indexnowAssert(substr($log(), $start) === '', 'Unpublishing in the list submits nothing and logs nothing');

    // Robots: empty in the article inherits; a global noindex keeps the article out.
    $globalRobots = (string) $app->get('robots', '');
    $app->set('robots', 'noindex, follow');
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    $app->set('robots', $globalRobots);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'An article inheriting a global noindex yields no URL');

    // Menu items for the fixture.
    $menuItem = static function (string $link, int $access, string $params = '{}') use ($db, &$menuIds): int {
        $row = (object) [
            'menutype' => 'mainmenu', 'title' => 'IndexNow fixture', 'alias' => 'indexnow-' . bin2hex(random_bytes(4)), 'note' => '',
            'path' => 'indexnow-fixture', 'link' => $link, 'type' => 'component', 'published' => 1, 'parent_id' => 1, 'level' => 1,
            'component_id' => 0, 'browserNav' => 0, 'access' => $access, 'img' => '', 'template_style_id' => 0, 'params' => $params,
            'lft' => 0, 'rgt' => 0, 'home' => 0, 'language' => '*', 'client_id' => 0,
        ];
        $db->insertObject('#__menu', $row, 'id');
        $menuIds[] = (int) $row->id;

        return (int) $row->id;
    };
    $guestItem = static function (IndexNow $plugin) use ($articleId, $db): ?int {
        $article = $db->setQuery('SELECT id, catid, language FROM #__content WHERE id = ' . $articleId)->loadObject();
        $item    = (new ReflectionMethod($plugin, 'guestMenuItem'))->invoke($plugin, $article);

        return $item ? (int) $item->id : null;
    };

    // The route goes through a menu item a guest can open, never through a Registered one.
    $registered = $menuItem('index.php?option=com_content&view=article&id=' . $articleId, 2);
    $viaGuest   = $guestItem($make($params));
    indexnowAssert($viaGuest !== null && $viaGuest !== $registered, 'A Registered menu item for the article is never used for its URL');

    // Saved on the site with the chosen menu item active, core's menu rules look the route up again among the
    // items of the user who saves: the Registered item for the article could replace the chosen one.
    $siteMenu = $app->getMenu();
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'Without an active menu item the supplied menu item is kept and the article is reported');
    indexnowAssert($siteMenu->setActive($viaGuest) !== null && (int) $siteMenu->getActive()->id === $viaGuest, 'The menu item chosen for the article is the active one, as on a frontend save');
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'),
        'With the chosen menu item active, a Registered menu item for the article keeps it out');
    $db->setQuery('UPDATE #__menu SET published = 0 WHERE id = ' . $registered)->execute();
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'),
        'With the chosen menu item active and only public routes, the article is reported');
    $db->setQuery('UPDATE #__menu SET published = 1 WHERE id = ' . $registered)->execute();
    $activeItem->setValue($siteMenu, 0);
    $publicItem = $menuItem('index.php?option=com_content&view=article&id=' . $articleId, 1);
    indexnowAssert($guestItem($make($params)) === $publicItem, 'A public menu item for exactly the article is preferred');

    $menuSave = static function (IndexNow $plugin, int $id): void {
        $plugin->onContentAfterSave(new Event('onContentAfterSave', ['context' => 'com_menus.item', 'subject' => (object) ['id' => $id], 'isNew' => false]));
    };
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $publicItem);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A public menu item with a public article yields its URL');

    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_contact&view=contact&id=999999', 1));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A public menu item for a contact that is not public yields no URL');

    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_other&view=item&id=4', 1));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A menu item whose target cannot be checked yields no URL');

    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_users&view=profile', 1));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A public menu item for the user profile, a view that is not open to guests, yields no URL');

    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_content&view=featured', 1));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A public menu item for the featured articles yields its URL');

    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_content&view=featured', 1, '{"robots":"noindex, follow"}'));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A menu item with noindex yields no URL');

    // A category menu item follows the robots value of the category itself, as core does.
    $categoryItem = $menuItem('index.php?option=com_content&view=category&id=2', 1);
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $categoryItem);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A public menu item for a public category yields its URL');

    $categoryMetadata = (string) $db->setQuery('SELECT metadata FROM #__categories WHERE id = 2')->loadResult();
    $db->setQuery('UPDATE #__categories SET metadata = ' . $db->quote('{"robots":"noindex, follow"}') . ' WHERE id = 2')->execute();
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $categoryItem);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A category menu item whose category sets noindex yields no URL');
    $start = strlen($log());
    $save($make($params + ['host' => 'www.example.com']));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'The noindex of a category does not hide its articles, as in core');
    $db->setQuery('UPDATE #__categories SET metadata = ' . $db->quote($categoryMetadata) . ' WHERE id = 2')->execute();
    $categoryMetadata = null;

    // The listener for saved content runs after a listener of normal priority that was registered later, as
    // the content plugin of a shop is: what that listener stores is visible when the URLs are collected.
    $subscribed = IndexNow::getSubscribedEvents();
    indexnowAssert($subscribed['onContentAfterSave'] === ['onContentAfterSave', Priority::MIN], 'Saved content is handled at the lowest priority');
    $db->setQuery('UPDATE #__content SET state = 0 WHERE id = ' . $articleId)->execute();
    $dispatcher = new Dispatcher();
    $dispatcher->addSubscriber($make($params + ['host' => 'www.example.com']));
    $dispatcher->addListener('onContentAfterSave', static function () use ($db, $articleId): void {
        $db->setQuery('UPDATE #__content SET state = 1 WHERE id = ' . $articleId)->execute();
    }, Priority::NORMAL);
    $start = strlen($log());
    $dispatcher->dispatch('onContentAfterSave', new Event('onContentAfterSave', ['context' => 'com_content.article', 'subject' => (object) ['id' => $articleId], 'isNew' => false]));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A listener of normal priority registered later still runs before the URLs are collected');

    // Menu and categories are read once per event and again for the next event.
    $reader   = $make($params + ['host' => 'www.example.com']);
    $readMenu = new ReflectionMethod($reader, 'guestMenuItems');
    $readCats = new ReflectionMethod($reader, 'categoryChain');
    $menuOnce = $readMenu->invoke($reader, '*');
    indexnowAssert($menuOnce !== [] && $readMenu->invoke($reader, '*')[0] === $menuOnce[0], 'The guest menu of a language is read once per event');
    $queries = $db->getCount();
    $chain   = $readCats->invoke($reader, 2, 'com_content');
    $first   = $db->getCount() - $queries;
    indexnowAssert($chain !== [] && $first === 1 && $readCats->invoke($reader, 2, 'com_content') === $chain && $db->getCount() - $queries === 1,
        'A category chain is read once per event');
    $reader->onContentChangeState(new Event('onContentChangeState', ['context' => 'com_content.article', 'subject' => [$articleId], 'value' => 1]));
    indexnowAssert($readMenu->invoke($reader, '*')[0] !== $menuOnce[0], 'The next event reads the menu again');

    // Shop products, with a synthetic shop: the component row and the products table of J2Store.
    if (ComponentHelper::isEnabled('com_j2store')) {
        throw new RuntimeException('The fixture must not carry a real shop.');
    }

    $db->setQuery('CREATE TABLE ' . $db->quoteName('#__j2store_products') . ' (j2store_product_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,'
        . ' product_source VARCHAR(255) NOT NULL, product_source_id INT NOT NULL, enabled TINYINT NOT NULL, visibility TINYINT NOT NULL)')->execute();
    $shopTable = true;
    $shopRow   = (object) [
        'package_id' => 0, 'name' => 'com_j2store', 'type' => 'component', 'element' => 'com_j2store', 'folder' => '', 'client_id' => 1,
        'enabled' => 1, 'access' => 1, 'protected' => 0, 'locked' => 0, 'manifest_cache' => '{}', 'params' => '{}', 'custom_data' => '',
        'ordering' => 0, 'state' => 0, 'note' => '',
    ];
    $db->insertObject('#__extensions', $shopRow, 'extension_id');
    $shopExtension = (int) $shopRow->extension_id;
    $forgetComponents();
    indexnowAssert(ComponentHelper::isEnabled('com_j2store'), 'The synthetic shop component is enabled');

    $product = (object) ['product_source' => 'com_content', 'product_source_id' => $articleId, 'enabled' => 1, 'visibility' => 1];
    $db->insertObject('#__j2store_products', $product, 'j2store_product_id');
    $productId = (int) $product->j2store_product_id;
    $urlCount  = static function (array $extra = []) use ($save, $make, $params, $log): string {
        $start = strlen($log());
        $save($make($extra + $params + ['host' => 'www.example.com']));

        return substr($log(), $start);
    };

    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A product without a catalogue menu item of its shop is not reported');
    $shopList = $menuItem('index.php?option=com_j2store&view=products', 1);
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 2 url(s)'), 'A visible product with a public catalogue menu item is reported with its article');
    indexnowAssert(str_contains($urlCount(['send_products' => 0]), 'skipped: not_https, 1 url(s)'), 'Switching shop products off reports the article only');

    $db->setQuery('UPDATE #__j2store_products SET visibility = 0 WHERE j2store_product_id = ' . $productId)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A product with visibility 0 is not reported');
    $productItem = $menuItem('index.php?option=com_j2store&view=products&task=view&id=' . $productId, 1);
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $productItem);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A menu item for a product with visibility 0 yields no URL');
    $db->setQuery('UPDATE #__j2store_products SET visibility = 1, enabled = 0 WHERE j2store_product_id = ' . $productId)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A disabled product is not reported');
    $db->setQuery('UPDATE #__j2store_products SET enabled = 1 WHERE j2store_product_id = ' . $productId)->execute();
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $productItem);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A public menu item for a visible product with a public article yields its URL');
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 2 url(s)'), 'The public menu item of exactly the product routes it');

    $db->setQuery('UPDATE #__menu SET access = 2 WHERE id = ' . $productItem)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A Registered menu item for exactly the product keeps the product out, whatever lists exist');
    $db->setQuery('DELETE FROM #__menu WHERE id = ' . $productItem)->execute();

    $registeredList = $menuItem('index.php?option=com_j2store&view=products&catid[0]=2', 2);
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A Registered catalogue menu item the shop router could choose keeps the product out');
    $db->setQuery('DELETE FROM #__menu WHERE id = ' . $registeredList)->execute();
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{"robots":"noindex, follow"}') . ' WHERE id = ' . $shopList)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'A catalogue menu item with noindex keeps the product out');
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{}') . ' WHERE id = ' . $shopList)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 2 url(s)'), 'With only public, indexable shop menu items the product is reported again');

    // A product page has its own route and its own robots value. The noindex of the menu item the article is
    // routed through keeps the URL of the article out, not the product of that article.
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{"robots":"noindex, follow"}') . ' WHERE id = ' . $publicItem)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'An article kept out by the noindex of its menu item still reports its product');
    indexnowAssert(str_contains($urlCount(['send_products' => 0]), 'skipped: not_https, 0 url(s)'), 'Without shop products that article yields no URL');
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{}') . ' WHERE id = ' . $publicItem)->execute();

    // The article's own noindex is the most specific level for a J2Store product and keeps it out. J2Commerce 6
    // renders a product page with the robots value of its menu item only, so its product is still reported.
    $db->setQuery('UPDATE #__content SET metadata = ' . $db->quote('{"robots":"noindex, follow"}') . ' WHERE id = ' . $articleId)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 0 url(s)'), 'An article with noindex reports neither itself nor its J2Store product');

    if (ComponentHelper::isEnabled('com_j2commerce')) {
        throw new RuntimeException('The fixture must not carry a real shop.');
    }

    $db->setQuery('CREATE TABLE ' . $db->quoteName('#__j2commerce_products') . ' (j2commerce_product_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,'
        . ' product_source VARCHAR(255) NOT NULL, product_source_id INT NOT NULL, enabled TINYINT NOT NULL, visibility TINYINT NOT NULL)')->execute();
    $shop6Table = true;
    $shop6Row   = (object) (['name' => 'com_j2commerce', 'element' => 'com_j2commerce'] + (array) $shopRow);
    unset($shop6Row->extension_id);
    $db->insertObject('#__extensions', $shop6Row, 'extension_id');
    $shop6Extension = (int) $shop6Row->extension_id;
    $forgetComponents();
    indexnowAssert(ComponentHelper::isEnabled('com_j2commerce'), 'The synthetic J2Commerce 6 component is enabled');
    $product6 = (object) ['product_source' => 'com_content', 'product_source_id' => $articleId, 'enabled' => 1, 'visibility' => 1];
    $db->insertObject('#__j2commerce_products', $product6, 'j2commerce_product_id');
    $shop6List = $menuItem('index.php?option=com_j2commerce&view=products', 1);
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 1 url(s)'), 'An article with noindex still reports its J2Commerce 6 product');
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{"robots":"noindex, follow"}') . ' WHERE id = ' . $shop6List)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 0 url(s)'), 'The noindex of the J2Commerce 6 catalogue menu item keeps that product out');
    $db->setQuery('UPDATE #__menu SET params = ' . $db->quote('{}') . ' WHERE id = ' . $shop6List)->execute();
    $db->setQuery('UPDATE #__content SET metadata = ' . $db->quote('{}') . ' WHERE id = ' . $articleId)->execute();
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 3 url(s)'), 'A public, indexable article reports itself and its product in each shop');

    // A menu item outlives its component: once the shop is disabled Joomla serves no page for its menu items.
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $shop6List);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 1 url(s)'), 'A public catalogue menu item of an enabled shop yields its URL');
    $db->setQuery('UPDATE #__extensions SET enabled = 0 WHERE extension_id = ' . $shop6Extension)->execute();
    $forgetComponents();
    indexnowAssert(!ComponentHelper::isEnabled('com_j2commerce'), 'The synthetic J2Commerce 6 component is disabled');
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $shop6List);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A catalogue menu item of a disabled shop yields no URL');
    $start = strlen($log());
    $make($params + ['host' => 'www.example.com'])->onContentChangeState(new Event('onContentChangeState',
        ['context' => 'com_menus.item', 'subject' => [$shop6List], 'value' => 1]));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'Publishing a catalogue menu item of a disabled shop in the list yields no URL');
    indexnowAssert(str_contains($urlCount(), 'skipped: not_https, 2 url(s)'), 'The products of a disabled shop are not reported, those of the enabled shop are');
    $db->setQuery('DELETE FROM #__extensions WHERE extension_id = ' . $shop6Extension)->execute();
    $forgetComponents();
    $shop6Extension = 0;
    $start = strlen($log());
    $menuSave($make($params + ['host' => 'www.example.com']), $shop6List);
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A catalogue menu item of a shop that is no longer installed yields no URL');
    $db->setQuery('DELETE FROM #__menu WHERE id = ' . $shop6List)->execute();
    $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__j2commerce_products'))->execute();
    $shop6Table = false;

    // The submission itself, through a replaced transport: the site now answers as https://www.example.com.
    // The configured site address decides the root, whatever script path the fixture runs under.
    $liveSite = (string) $app->get('live_site', '');
    $_SERVER['HTTPS']     = 'on';
    $_SERVER['HTTP_HOST'] = 'www.example.com';
    $app->getInput()->server->set('HTTP_HOST', 'www.example.com');
    $app->set('live_site', 'https://www.example.com');
    \Joomla\CMS\Factory::getContainer()->get('config')->set('live_site', 'https://www.example.com');
    Uri::reset();
    indexnowAssert(Uri::root() === 'https://www.example.com/', 'The fixture answers as the reported https host for the submission tests');

    $calls     = [];
    $answer    = 200;
    $transport = static function (string $endpoint, string $json, array $headers, int $timeout) use (&$calls, &$answer): int {
        $calls[] = ['endpoint' => $endpoint, 'body' => json_decode($json, true), 'headers' => $headers, 'timeout' => $timeout];

        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    };
    $sender = static function (array $extra = []) use ($make, $params, $transport): IndexNow {
        $plugin = $make($extra + $params + ['host' => 'www.example.com']);
        $plugin->setTransport($transport);

        return $plugin;
    };
    $messages = count($app->getMessageQueue());

    $plugin = $sender();
    $start  = strlen($log());
    $save($plugin);
    $entry = substr($log(), $start);
    $body  = $calls[0]['body'] ?? [];
    indexnowAssert(count($calls) === 1 && $calls[0]['endpoint'] === $params['endpoint'] && $calls[0]['timeout'] === 5
        && ($calls[0]['headers']['Content-Type'] ?? '') === 'application/json; charset=utf-8', 'One POST goes to the configured endpoint as JSON with a 5-second timeout');
    indexnowAssert(($body['host'] ?? '') === 'www.example.com' && ($body['key'] ?? '') === $newKey
        && ($body['keyLocation'] ?? '') === 'https://www.example.com/' . $newKey . '.txt', 'The payload carries host, key and key location');
    indexnowAssert(is_array($body['urlList'] ?? null) && count($body['urlList']) === 2 && $body['urlList'] === array_values(array_unique($body['urlList']))
        && array_filter($body['urlList'], static fn ($url): bool => !is_string($url) || !str_starts_with($url, 'https://www.example.com/')) === [],
        'The payload lists the article and its product once each, as https URLs of the host');
    indexnowAssert(str_contains($entry, 'sent: HTTP 200, ' . implode(' ', $body['urlList'])) && !str_contains($entry, $newKey),
        'HTTP 200 is logged as sent with the URLs and without the key');

    $start = strlen($log());
    $save($plugin);
    indexnowAssert(count($calls) === 1 && str_contains(substr($log(), $start), 'skipped: no_urls, 0 url(s)'), 'The same URLs are not posted twice in one request');

    $answer = 202;
    $start  = strlen($log());
    $save($sender(['send_products' => 0]));
    indexnowAssert(count($calls) === 2 && count($calls[1]['body']['urlList']) === 1 && str_contains(substr($log(), $start), 'sent: HTTP 202, '), 'HTTP 202 counts as sent');

    $answer = 403;
    $plugin = $sender();
    $start  = strlen($log());
    $save($plugin);
    $entry = substr($log(), $start);
    indexnowAssert(count($calls) === 3 && str_contains($entry, 'failed: HTTP 403, ') && !str_contains($entry, $newKey), 'A rejected submission is logged as failed, without the key');
    $start = strlen($log());
    $save($plugin);
    indexnowAssert(count($calls) === 3 && str_contains(substr($log(), $start), 'skipped: no_urls'), 'A rejected submission is not repeated in the same request');

    $answer = new RuntimeException('synthetic transport failure');
    $start  = strlen($log());
    $save($sender());
    indexnowAssert(count($calls) === 4 && str_contains(substr($log(), $start), 'failed: HTTP 0, '), 'An exception of the transport is logged as failed and never stops the save');
    indexnowAssert(count($app->getMessageQueue()) === $messages, 'On the site nothing is shown to the visitor');

    $answer = 200;
    $start  = strlen($log());
    $save($sender(['host' => 'other.example.com']));
    indexnowAssert(count($calls) === 4 && str_contains(substr($log(), $start), 'skipped: other_host'), 'Under another host than the configured one nothing is posted');
    unlink(JPATH_ROOT . '/' . $newKey . '.txt');
    $start = strlen($log());
    $save($sender());
    indexnowAssert(count($calls) === 4 && str_contains(substr($log(), $start), 'skipped: no_key_file'), 'Without the key file nothing is posted');
} finally {
    $_SERVER['HTTP_HOST'] = 'localhost';
    unset($_SERVER['HTTPS']);
    $app->getInput()->server->set('HTTP_HOST', 'localhost');
    $activeItem->setValue($app->getMenu(), 0);
    if ($liveSite !== null) {
        $app->set('live_site', $liveSite);
        \Joomla\CMS\Factory::getContainer()->get('config')->set('live_site', $liveSite);
    }
    Uri::reset();

    if ($categoryMetadata !== null) {
        $db->setQuery('UPDATE #__categories SET metadata = ' . $db->quote($categoryMetadata) . ' WHERE id = 2')->execute();
    }
    if ($shopExtension > 0) {
        $db->setQuery('DELETE FROM #__extensions WHERE extension_id = ' . $shopExtension)->execute();
    }
    if ($shopTable) {
        $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__j2store_products'))->execute();
    }
    if ($shop6Extension > 0) {
        $db->setQuery('DELETE FROM #__extensions WHERE extension_id = ' . $shop6Extension)->execute();
    }
    if ($shop6Table) {
        $db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName('#__j2commerce_products'))->execute();
    }
    $forgetComponents();
    if ($articleId > 0) {
        $db->setQuery('DELETE FROM #__content WHERE id = ' . $articleId)->execute();
    }
    foreach ($menuIds as $id) {
        $db->setQuery('DELETE FROM #__menu WHERE id = ' . (int) $id)->execute();
    }
    foreach ($created as $file) {
        @unlink($file);
    }
}
