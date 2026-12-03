<?php
/**
 * The installed plugin against the real Joomla events: key creation and key file on saving its own settings,
 * the public filter on articles, and that nothing is submitted from a site that is not the reported host
 * (the fixture runs under http://localhost, so every case ends before the POST).
 */
require __DIR__ . '/bootstrap.php';

use Advans\Plugin\System\IndexNow\Extension\IndexNow;
use Joomla\Event\Event;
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
    $menuSave($make($params + ['host' => 'www.example.com']), $menuItem('index.php?option=com_content&view=featured', 1, '{"robots":"noindex, follow"}'));
    indexnowAssert(str_contains(substr($log(), $start), 'skipped: not_https, 0 url(s)'), 'A menu item with noindex yields no URL');
} finally {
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
