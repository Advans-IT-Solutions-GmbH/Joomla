<?php
/*
 * The operator contact link in the language of the page. On a multilingual site the public page
 * links the associated version of the configured menu item and of the article, contact or
 * category it names, so a visitor on an English or French page is not sent to the contact page of
 * another language. Without an association, on a single-language site and in the administrator the
 * configured route is linked unchanged.
 *
 * A: the routing rule (PrivacyRequests::localiseRoute) with synthetic menus and associations
 * B: the association lookup against the real native tables: published and accessible versions only
 * C: a single-language site keeps the configured route as before
 */
require __DIR__ . '/bootstrap.php';

use Advans\Plugin\System\PrivacyRequests\Extension\PrivacyRequests;

// ── A: routing rule ──────────────────────────────────────────────────────────
$menus = [
    10 => (object) ['language' => 'de-DE', 'link' => 'index.php?option=com_content&view=article&id=100'],
    11 => (object) ['language' => 'en-GB', 'link' => 'index.php?option=com_content&view=article&id=101'],
    12 => (object) ['language' => 'fr-FR', 'link' => 'index.php?option=com_content&view=article&id=102'],
    20 => (object) ['language' => '*', 'link' => 'index.php?option=com_contact&view=contact&id=7'],
    30 => (object) ['language' => 'de-DE', 'link' => 'index.php?option=com_contact&view=contact&id=8'],
    40 => (object) ['language' => 'de-DE', 'link' => 'index.php?option=com_contact&view=featured'],
    41 => (object) ['language' => 'en-GB', 'link' => 'index.php?option=com_contact&view=featured'],
    50 => (object) ['language' => 'de-DE', 'link' => 'index.php?option=com_content&view=article&id=200'],
    51 => (object) ['language' => 'en-GB', 'link' => 'index.php?option=com_content&view=article&id=201'],
    60 => (object) ['language' => 'de-DE', 'link' => 'index.php?option=com_content&view=categories&id=5'],
    61 => (object) ['language' => 'en-GB', 'link' => 'index.php?option=com_content&view=categories&id=6'],
];
$menuItem = static fn (int $id): ?object => $menus[$id] ?? null;
$menuAssoc = static fn (int $id): array => match (true) {
    \in_array($id, [10, 11, 12], true) => ['de-DE' => 10, 'en-GB' => 11, 'fr-FR' => 12, 'it-IT' => 99],
    \in_array($id, [40, 41], true) => ['de-DE' => 40, 'en-GB' => 41],
    \in_array($id, [50, 51], true) => ['de-DE' => 50, 'en-GB' => 51],
    \in_array($id, [60, 61], true) => ['de-DE' => 60, 'en-GB' => 61],
    default => [],
};
// Usable versions only: article 201 exists but cannot be opened, so it is not listed.
$itemAssoc = static function (string $option, string $view, int $id): array {
    if ($option === 'com_content' && $view === 'article' && \in_array($id, [100, 101, 102], true)) {
        return ['de-DE' => 100, 'en-GB' => 101, 'fr-FR' => 102];
    }
    if ($option === 'com_contact' && $view === 'contact' && $id === 8) {
        return ['en-GB' => 9];
    }

    return [];
};
$languages = [100 => 'de-DE', 101 => 'en-GB', 102 => 'fr-FR', 200 => 'de-DE', 7 => '*', 8 => 'de-DE', 9 => 'en-GB'];
$itemLanguage = static fn (string $option, string $view, int $id): ?string => $languages[$id] ?? null;
$rule = static fn (string $route, string $tag): string
    => PrivacyRequests::localiseRoute($route, $tag, $menuItem, $menuAssoc, $itemAssoc, $itemLanguage);

$route = 'index.php?option=com_content&view=article&id=100&Itemid=10';
privacyAssert($rule($route, 'en-GB') === 'index.php?option=com_content&view=article&id=101&Itemid=11&lang=en-GB',
    'A English page: the English article with the English menu item that opens it');
privacyAssert($rule($route, 'fr-FR') === 'index.php?option=com_content&view=article&id=102&Itemid=12&lang=fr-FR',
    'A French page: the French article with the French menu item');
privacyAssert($rule($route, 'de-DE') === 'index.php?option=com_content&view=article&id=100&Itemid=10&lang=de-DE',
    'A page in the language of the configured item: the configured target');
privacyAssert($rule('index.php?Itemid=10', 'en-GB') === 'index.php?option=com_content&view=article&id=101&Itemid=11&lang=en-GB',
    'A a bare menu route resolves the target of its menu item');
privacyAssert($rule('index.php?Itemid=10', 'it-IT') === 'index.php?option=com_content&view=article&id=100&Itemid=10&lang=de-DE',
    'A bare menu route without a usable version: the configured target in its own language, never the home page');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=7&Itemid=20', 'en-GB')
    === 'index.php?option=com_contact&view=contact&id=7&Itemid=20&lang=en-GB',
    'A a target and menu item for all languages stay, in the language of the page');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=8&Itemid=30', 'en-GB')
    === 'index.php?option=com_contact&view=contact&id=9&lang=en-GB',
    'A contact associated, menu item not: the English contact, the German menu item is dropped');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=8&Itemid=30', 'fr-FR')
    === 'index.php?option=com_contact&view=contact&id=8&Itemid=30&lang=de-DE',
    'A no usable version: the configured contact keeps its own language (no 404 from a forced language)');
privacyAssert($rule('index.php?Itemid=50', 'en-GB') === 'index.php?option=com_content&view=article&id=200&Itemid=50&lang=de-DE',
    'A an associated menu item whose own target cannot be opened is never linked');
privacyAssert($rule('index.php?Itemid=40', 'en-GB') === 'index.php?option=com_contact&view=featured&Itemid=41&lang=en-GB',
    'A a menu route without an article, contact or category follows its menu association');
privacyAssert($rule('index.php?Itemid=40', 'fr-FR') === 'index.php?option=com_contact&view=featured&Itemid=40&lang=de-DE',
    'A such a menu route without association keeps its menu item and language');
privacyAssert($rule('index.php?Itemid=60', 'en-GB') === 'index.php?option=com_content&view=categories&id=6&Itemid=61&lang=en-GB',
    'A a bare menu route takes the parameters of the associated menu item, not those of the configured one');
privacyAssert($rule('index.php?option=com_content&view=categories&id=5&Itemid=60', 'en-GB')
    === 'index.php?option=com_content&view=categories&id=6&Itemid=61&lang=en-GB',
    'A a route that repeats its menu link is treated like a bare menu route');
privacyAssert($rule('index.php?option=com_content&view=article&id=100&catid=3&Itemid=10', 'en-GB')
    === 'index.php?option=com_content&view=article&id=101&Itemid=11&lang=en-GB',
    'A a translated article drops the source catid, the router derives the category');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=8&catid=4&Itemid=30', 'fr-FR')
    === 'index.php?option=com_contact&view=contact&id=8&catid=4&Itemid=30&lang=de-DE',
    'A an untranslated target keeps its catid');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=8&Itemid=404', 'en-GB')
    === 'index.php?option=com_contact&view=contact&id=9&lang=en-GB',
    'A an unreachable configured menu item is dropped');
privacyAssert($rule('index.php?option=com_contact&view=contact&id=8&lang=de&Itemid=30', 'en-GB')
    === 'index.php?option=com_contact&view=contact&id=9&lang=en-GB',
    'A a configured lang parameter never overrides the language of the page');
privacyAssert($rule('index.php?option=com_content&view=article&id[]=100&Itemid=10', 'en-GB')
    === 'index.php?option=com_content&view=article&Itemid=11&lang=en-GB',
    'A array parameters are dropped, never passed to the router');
privacyAssert(!str_contains($rule('index.php?option=com_contact&view=contact&id=8&x=%3Cs%3E', 'en-GB'), '<'),
    'A other parameters stay encoded');
// ── B: association lookup on the native tables ───────────────────────────────
$plugin = $app->bootPlugin('privacyrequests', 'system');
privacyAssert($plugin instanceof PrivacyRequests, 'B the installed plugin boots');
$lookup = new ReflectionMethod(PrivacyRequests::class, 'itemAssociations');
$factory = $app->bootComponent('com_content')->getMVCFactory();
$stamp = bin2hex(random_bytes(4));
$created = [];
$categories = [];
$key =md5('privacy-contact-route-' . $stamp);

try {
    $article = static function (string $language, int $state, ?string $publishDown = null, int $catid = 2) use ($factory, $stamp, &$created): int {
        $table = $factory->createTable('Article', 'Administrator');
        $ok = $table->save([
            'title' => "Privacy contact $language $stamp " . \count($created),
            'alias' => 'privacy-contact-' . strtolower($language) . '-' . $stamp . '-' . \count($created),
            'introtext' => 'Synthetic contact page.',
            'catid' => $catid,
            'state' => $state,
            'access' => 1,
            'language' => $language,
            // Both ends set: the table swaps a publish_down that lies before publish_up.
            'publish_up' => $publishDown === null ? null : '2000-01-01 00:00:00',
            'publish_down' => $publishDown,
        ]);
        if (!$ok) {
            throw new RuntimeException('Cannot create a synthetic article.');
        }
        $created[] = (int) $table->id;

        return (int) $table->id;
    };
    $de = $article('de-DE', 1);
    $en = $article('en-GB', 1);
    $fr = $article('fr-FR', 0);
    $it = $article('it-IT', 1, '2001-01-01 00:00:00');
    foreach ([$de, $en, $fr, $it] as $id) {
        $row = (object) ['id' => $id, 'context' => 'com_content.item', 'key' => $key];
        $db->insertObject('#__associations', $row);
    }

    $found = $lookup->invoke($plugin, 'com_content', 'article', $de);
    privacyAssert(($found['en-GB'] ?? 0) === $en, 'B the published English version is found');
    privacyAssert(!isset($found['fr-FR']), 'B an unpublished version is never linked');
    privacyAssert(!isset($found['it-IT']), 'B an expired version (publish_down in the past) is never linked');
    privacyAssert(!isset($found['de-DE']), 'B the item itself is not its own association');
    $language = new ReflectionMethod(PrivacyRequests::class, 'itemLanguage');
    privacyAssert($language->invoke($plugin, 'com_content', 'article', $de) === 'de-DE', 'B the language of the configured target is read');
    privacyAssert($language->invoke($plugin, 'com_users', 'login', $de) === null, 'B no language for other targets');
    privacyAssert($lookup->invoke($plugin, 'com_content', 'featured', $de) === [], 'B other views are not resolved');
    privacyAssert($lookup->invoke($plugin, 'com_users', 'login', $de) === [], 'B other components are not resolved');

    $db->setQuery('UPDATE #__content SET access = 3 WHERE id = ' . $en)->execute();
    // Another source id: Associations::getAssociations() caches per source id and conditions.
    $guest = $lookup->invoke($plugin, 'com_content', 'article', $fr);
    privacyAssert(($guest['de-DE'] ?? 0) === $de, 'B the lookup from another version finds the published German one');
    privacyAssert(!isset($guest['en-GB']), 'B a version the visitor may not view is never linked');

    // A published category below an unpublished parent: Joomla does not open its articles.
    $category = static function (int $parent, int $published) use ($db, $stamp, &$categories): int {
        $table = new \Joomla\CMS\Table\Category($db);
        $table->setLocation($parent, 'last-child');
        $ok = $table->save([
            'extension' => 'com_content',
            'title' => "Privacy contact category $stamp " . \count($categories),
            'alias' => 'privacy-contact-category-' . $stamp . '-' . \count($categories),
            'published' => $published,
            'access' => 1,
            'language' => '*',
            'parent_id' => $parent,
            'params' => '{}',
            'metadata' => '{}',
        ]);
        if (!$ok) {
            throw new RuntimeException('Cannot create a synthetic category.');
        }
        $categories[] = (int) $table->id;

        return (int) $table->id;
    };
    $parent = $category(1, 0);
    $child = $category($parent, 1);
    // Saving below an unpublished parent stores the child unpublished too: set the states directly.
    $db->setQuery('UPDATE #__categories SET published = 0 WHERE id = ' . $parent)->execute();
    $db->setQuery('UPDATE #__categories SET published = 1 WHERE id = ' . $child)->execute();
    $key2 = $key . '-tree';
    $de2 = $article('de-DE', 1);
    $en2 = $article('en-GB', 1, null, $child);
    $fr2 = $article('fr-FR', 1);
    foreach ([$de2, $en2, $fr2] as $id) {
        $row = (object) ['id' => $id, 'context' => 'com_content.item', 'key' => md5($key2)];
        $db->insertObject('#__associations', $row);
    }
    $tree = $lookup->invoke($plugin, 'com_content', 'article', $de2);
    privacyAssert(($tree['fr-FR'] ?? 0) === $fr2, 'B a version in a visible category tree is found');
    privacyAssert(!isset($tree['en-GB']), 'B a version below an unpublished parent category is never linked');
    $db->setQuery('UPDATE #__categories SET published = 1 WHERE id = ' . $parent)->execute();
    $open = $lookup->invoke($plugin, 'com_content', 'article', $fr2);
    if (($open['en-GB'] ?? 0) !== $en2) {
        // Diagnostics: the synthetic article, its category path and the lookup result.
        echo json_encode([
            'open' => $open,
            'article' => $db->setQuery('SELECT id, catid, state, access, language, publish_up, publish_down FROM #__content WHERE id = ' . $en2)->loadAssoc(),
            'path' => $db->setQuery('SELECT anc.id, anc.extension, anc.lft, anc.rgt, anc.published, anc.access FROM #__categories AS anc'
                . ' JOIN #__categories AS node ON node.id = ' . $child . ' WHERE anc.lft <= node.lft AND anc.rgt >= node.rgt')->loadAssocList(),
        ]) . "\n";
    }
    privacyAssert(($open['en-GB'] ?? 0) === $en2, 'B once the parent is published the version is linked again');

    // Each further case looks up from a fresh source id: Associations caches per source id.
    $source = static function (string $language) use ($article, $db, $key2): int {
        $id = $article($language, 1);
        $row = (object) ['id' => $id, 'context' => 'com_content.item', 'key' => md5($key2)];
        $db->insertObject('#__associations', $row);

        return $id;
    };
    $parentState = static function (int $published, string $extension = 'com_content') use ($db, $parent): void {
        $db->setQuery('UPDATE #__categories SET published = ' . $published . ', extension = '
            . $db->quote($extension) . ' WHERE id = ' . $parent)->execute();
    };
    $parentState(2);
    $archived = $lookup->invoke($plugin, 'com_content', 'article', $source('it-IT'));
    privacyAssert(($archived['en-GB'] ?? 0) === $en2, 'B an archived parent category does not hide the version (as in core)');
    $parentState(-2);
    $trashed = $lookup->invoke($plugin, 'com_content', 'article', $source('es-ES'));
    privacyAssert(!isset($trashed['en-GB']), 'B a trashed parent category hides the version');
    $parentState(0, 'com_contact');
    $foreign = $lookup->invoke($plugin, 'com_content', 'article', $source('nl-NL'));
    privacyAssert(($foreign['en-GB'] ?? 0) === $en2, 'B an unpublished enclosing category of another extension does not hide the version');
    $parentState(1);
} finally {
    $db->setQuery('DELETE FROM #__associations WHERE ' . $db->quoteName('key') . ' IN ('
        . $db->quote($key) . ', ' . $db->quote(md5($key . '-tree')) . ')')->execute();
    foreach ($created as $id) {
        // Through the table, so the asset row of the article goes too.
        $factory->createTable('Article', 'Administrator')->delete($id);
    }
    foreach (array_reverse($categories) as $id) {
        (new \Joomla\CMS\Table\Category($db))->delete($id);
    }
}

// ── C: single-language site ──────────────────────────────────────────────────
privacyAssert(!\Joomla\CMS\Language\Multilanguage::isEnabled(), 'C the fixture site is single-language');
// The fixture boots the plugin disabled, without a params registry: give it the setting.
$plugin->params = new \Joomla\Registry\Registry(['contact_route' => 'index.php?option=com_contact&view=contact&id=42']);
$link = (new ReflectionMethod(PrivacyRequests::class, 'contactLink'))->invoke($plugin);
privacyAssert(str_contains($link, 'href="' . htmlspecialchars(rtrim(\Joomla\CMS\Uri\Uri::root(), '/')
    . '/index.php?option=com_contact&view=contact&id=42', ENT_QUOTES, 'UTF-8') . '"'),
    'C the configured route is linked unchanged');
