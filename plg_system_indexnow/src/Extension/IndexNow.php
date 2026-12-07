<?php
/**
 * @package     IndexNow System Plugin
 * @subpackage  Extension
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\IndexNow\Extension;

use Advans\Plugin\System\IndexNow\Support\IndexNow as Rules;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Submits the URL of an article or menu item to the configured IndexNow endpoint as soon as it is saved or
 * published and is public. Optionally also the product pages of J2Store or J2Commerce products that belong
 * to the article. Only from the host it reports for (Rules::decide()). Creates the key when its own settings
 * are saved and the field is empty, and writes the key file into the site root. A failed submission never
 * stops the save.
 *
 * The listener for saved content runs at the lowest priority: system plugins are loaded before content
 * plugins, and a shop stores the product of an article in its own onContentAfterSave listener. Only after
 * that listener does the products table hold the product that was just created or changed.
 */
final class IndexNow extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    /** Log category (administrator/logs/plg_system_indexnow.php). */
    private const LOG = 'plg_system_indexnow';

    /** Shop components whose products are articles, with their products table. */
    private const SHOPS = [
        'com_j2store'    => ['table' => '#__j2store_products', 'id' => 'j2store_product_id'],
        'com_j2commerce' => ['table' => '#__j2commerce_products', 'id' => 'j2commerce_product_id'],
    ];

    /** Seconds the POST may take. */
    private const TIMEOUT = 5;

    /** URLs already submitted in this request. */
    private array $sent = [];

    /**
     * What one event reads once and reuses for every record of its batch: guest menu items by language,
     * category chains and the menu items of a shop. Emptied at the start of each event, so a later save in
     * the same request never sees the menu or the categories of an earlier one.
     */
    private array $batch = [];

    /** Posts the body and returns the HTTP status. Null: Joomla's HTTP client. The tests set their own. */
    private ?\Closure $transport = null;

    private bool $logReady = false;

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentAfterSave'    => ['onContentAfterSave', Priority::MIN],
            'onContentChangeState'  => 'onContentChangeState',
            'onExtensionBeforeSave' => 'onExtensionBeforeSave',
            'onExtensionAfterSave'  => 'onExtensionAfterSave',
        ];
    }

    /** Article (backend and frontend editing) or menu item saved. */
    public function onContentAfterSave(Event $event): void
    {
        $context = (string) $this->arg($event, 'context', 0);
        $item    = $this->arg($event, 'subject', 1) ?? $this->arg($event, 'item', 1);

        if (!\is_object($item) || empty($item->id)) {
            return;
        }

        $this->batch = [];

        try {
            if (\in_array($context, ['com_content.article', 'com_content.form'], true)) {
                $this->ping($this->articleUrls([(int) $item->id]));
            } elseif ($context === 'com_menus.item') {
                $this->ping($this->menuUrls([(int) $item->id]));
            }
        } catch (\Throwable $e) {
            $this->log('error ' . \get_class($e), Log::WARNING);
        }
    }

    /** State changed in the list: only «Published» submits. */
    public function onContentChangeState(Event $event): void
    {
        $context = (string) $this->arg($event, 'context', 0);
        $pks     = array_map('intval', (array) ($this->arg($event, 'subject', 1) ?? $this->arg($event, 'pks', 1) ?? []));
        $value   = (int) $this->arg($event, 'value', 2);

        if ($value !== 1 || $pks === []) {
            return;
        }

        $this->batch = [];

        try {
            if ($context === 'com_content.article') {
                $this->ping($this->articleUrls($pks));
            } elseif ($context === 'com_menus.item') {
                $this->ping($this->menuUrls($pks));
            }
        } catch (\Throwable $e) {
            $this->log('error ' . \get_class($e), Log::WARNING);
        }
    }

    /**
     * The plugin's own settings are being saved: a missing or invalid key is replaced by a new one. Nothing is
     * removed here: the save can still fail, and the stored key must keep its key file.
     */
    public function onExtensionBeforeSave(Event $event): void
    {
        $table = $this->arg($event, 'subject', 1) ?? $this->arg($event, 'table', 1);

        if (!$this->isOwnRow($table)) {
            return;
        }

        $params = new Registry((string) $table->params);
        $key    = trim((string) $params->get('key', ''));

        if (!Rules::isValidKey($key)) {
            $params->set('key', Rules::generateKey());
            $table->params = $params->toString();
        }
    }

    /**
     * After the plugin's own settings are saved: key file in the site root, created exclusively and never over
     * another file of that name. Only once the new key file holds the new key is the key file of the previous
     * key removed.
     */
    public function onExtensionAfterSave(Event $event): void
    {
        $table = $this->arg($event, 'subject', 1) ?? $this->arg($event, 'table', 1);

        if (!$this->isOwnRow($table)) {
            return;
        }

        $key = trim((string) (new Registry((string) $table->params))->get('key', ''));

        if (!Rules::isValidKey($key)) {
            return;
        }

        if (!Rules::writeKeyFile(JPATH_ROOT, $key)) {
            $this->getApplication()->enqueueMessage($this->getApplication()->getLanguage()->_('PLG_SYSTEM_INDEXNOW_KEYFILE_FAILED'), 'warning');
            $this->log('key file not written', Log::WARNING);

            return;
        }

        // $this->params still holds the settings loaded before this save.
        $old = trim((string) $this->params->get('key', ''));

        if ($old !== $key && Rules::keyFileMatches(JPATH_ROOT, $old)) {
            @unlink(JPATH_ROOT . '/' . Rules::keyFileName($old));
        }
    }

    /**
     * Replaces the HTTP client for the submission: a callable (endpoint, JSON body, headers, timeout in
     * seconds) that returns the HTTP status. For the tests, which must not post to a real endpoint.
     */
    public function setTransport(callable $transport): void
    {
        $this->transport = \Closure::fromCallable($transport);
    }

    /** Event argument by name (Joomla 5 and 6) or by position (legacy form). */
    private function arg(Event $event, string $name, int $index)
    {
        return $event->getArgument($name) ?? $event->getArgument($index);
    }

    /** The row of this plugin in #__extensions? */
    private function isOwnRow($table): bool
    {
        return \is_object($table) && ($table->type ?? '') === 'plugin' && ($table->folder ?? '') === 'system'
            && ($table->element ?? '') === 'indexnow';
    }

    /** A query object without the deprecated getQuery(true) where the driver offers createQuery(). */
    private function query()
    {
        $db = $this->getDatabase();

        return method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
    }

    /**
     * URLs of public articles and, if enabled, of their shop products. Each article is routed through a menu
     * item a guest can open (guestMenuItem()), never through the editor's view levels, and its robots value is
     * resolved as core does: article, then that menu item, then the global configuration. That route and that
     * robots value decide the URL of the article only: a product page has its own route and its own robots
     * value (productLinks()), so every article that is public stays a candidate for its products.
     *
     * @param  int[]  $ids
     *
     * @return string[]
     */
    private function articleUrls(array $ids): array
    {
        if ((int) $this->params->get('send_articles', 1) !== 1) {
            return [];
        }

        $urls   = [];
        $public = [];

        foreach ($this->publicArticles($ids) as $row) {
            $public[(int) $row->id] = $row;
            $item                   = $this->guestMenuItem($row);

            if ($item === null || !Rules::mayIndex(Rules::effectiveRobots($row->robots, $item->robots, $this->globalRobots()))) {
                continue;
            }

            // Saved on the site with exactly this menu item active: the router may replace it (see the rule).
            if ($this->isActiveMenuItem((int) $item->id)
                && !Rules::articleRouteIsPublic((int) $row->id, $this->publicCategoryChain((int) $row->catid), $this->componentMenuItems('com_content'), (string) $row->robots, $this->globalRobots())) {
                continue;
            }

            $link = 'index.php?option=com_content&view=article&id=' . (int) $row->id . '&catid=' . (int) $row->catid
                . ($row->language !== '*' && $row->language !== '' ? '&lang=' . rawurlencode((string) $row->language) : '')
                . '&Itemid=' . (int) $item->id;
            $urls[] = $this->siteUrl($link);
        }

        if ($public !== [] && (int) $this->params->get('send_products', 0) === 1) {
            foreach ($this->productLinks($public) as $link) {
                $urls[] = $this->siteUrl($link);
            }
        }

        return array_values(array_filter($urls));
    }

    /**
     * Site links of the enabled, visible products of J2Store or J2Commerce whose source is one of the articles.
     * A shop that is not installed or not enabled is skipped, so there is no hard dependency. A product is
     * left out unless every menu item its shop router can choose for it is public and may be indexed
     * (Rules::productMenuItem()): the shop router picks the menu item itself, by the view levels of the user
     * who saves, so an explicit Itemid alone would not keep a restricted or noindex route out.
     *
     * @param  object[]  $articles  rows of articles that are public now, by id (robots, language), whether or
     *                              not the URL of the article itself is reported
     *
     * @return string[]
     */
    private function productLinks(array $articles): array
    {
        $links = [];

        foreach (array_keys(self::SHOPS) as $option) {
            foreach ($this->enabledProducts($option, 'product_source_id', array_keys($articles)) as $product) {
                $article = $articles[(int) $product->article] ?? null;
                $link    = Rules::productLink($option, (int) $product->id);

                if ($article === null || $link === '') {
                    continue;
                }

                $itemId = Rules::productMenuItem($option, (int) $product->id, $this->componentMenuItems($option), (string) $article->robots, $this->globalRobots(), (string) $article->language);

                if ($itemId === null) {
                    continue;
                }

                $links[] = $link . '&Itemid=' . $itemId
                    . ($article->language !== '*' && $article->language !== '' ? '&lang=' . rawurlencode((string) $article->language) : '');
            }
        }

        return $links;
    }

    /**
     * The published site menu items of one component (a shop, com_content) that the site menu holds now
     * (within their publishing dates), of every access level and language, in menu order. Read once per event.
     *
     * @return array<int, array{id: int, link: string, public: bool, robots: string, language: string}>
     */
    private function componentMenuItems(string $option): array
    {
        if (isset($this->batch['shop'][$option])) {
            return $this->batch['shop'][$option];
        }

        $db    = $this->getDatabase();
        $like  = 'index.php?option=' . $option . '&%';
        $query = $this->query()
            ->select($db->quoteName(['id', 'link', 'access', 'publish_up', 'publish_down', 'params', 'language']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('link') . ' LIKE :link')
            ->order($db->quoteName('lft') . ' ASC')
            ->bind(':link', $like);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $out = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            // Outside its publishing dates an item is not in the site menu: the router cannot choose it.
            if (!Rules::isPublicNow(1, 1, $row->publish_up, $row->publish_down, '', $now)) {
                continue;
            }

            $out[] = [
                'id'       => (int) $row->id,
                'link'     => (string) $row->link,
                'public'   => (int) $row->access === 1,
                'robots'   => trim((string) (new Registry((string) $row->params))->get('robots', '')),
                'language' => (string) $row->language,
            ];
        }

        return $this->batch['shop'][$option] = $out;
    }

    /**
     * Enabled products of one shop that are visible in its catalogue and whose source is an article, by
     * product id or by article id. A shop that is not installed or not enabled, or a missing products table,
     * yields none. A product with visibility 0 is refused by the shop's own product page, so it is no public
     * page.
     *
     * @param  string  $column  'id' (product ids) or 'product_source_id' (article ids)
     * @param  int[]   $ids
     *
     * @return object[]  rows with id and article
     */
    private function enabledProducts(string $option, string $column, array $ids): array
    {
        if ($ids === [] || !isset(self::SHOPS[$option]) || !ComponentHelper::isEnabled($option)) {
            return [];
        }

        $db    = $this->getDatabase();
        $shop  = self::SHOPS[$option];
        $query = $this->query()
            ->select([$db->quoteName($shop['id'], 'id'), $db->quoteName('product_source_id', 'article')])
            ->from($db->quoteName($shop['table']))
            ->where($db->quoteName('product_source') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('visibility') . ' = 1')
            ->whereIn($db->quoteName($column === 'id' ? $shop['id'] : 'product_source_id'), $ids, ParameterType::INTEGER);

        try {
            return $db->setQuery($query)->loadObjectList();
        } catch (\Throwable $e) {
            // A shop component without its products table: nothing to report for it.
            $this->log('products of ' . $option . ' not readable: ' . \get_class($e), Log::WARNING);

            return [];
        }
    }

    /**
     * Articles that are public now, including their category and its parents (published, access «Public»).
     * The robots value is returned, not judged: it may inherit from the menu item and the configuration.
     *
     * @param  int[]  $ids
     *
     * @return object[]  rows with id, catid, language, robots (the article's own, empty = inherit)
     */
    private function publicArticles(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $this->query()
            ->select($db->quoteName(['id', 'catid', 'language', 'state', 'access', 'publish_up', 'publish_down', 'metadata']))
            ->from($db->quoteName('#__content'))
            ->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $out = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $row->robots = trim((string) (new Registry((string) $row->metadata))->get('robots', ''));

            if (Rules::isPublicNow((int) $row->state, (int) $row->access, $row->publish_up, $row->publish_down, '', $now)
                && $this->categoryPublic((int) $row->catid)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * The category and all its parents, nearest first, when every one of them is published and has access
     * «Public». Empty for a missing category or one that is not public. Read once per event and category.
     *
     * @return array<int, array{id: int, robots: string}>  robots: the category's own value, empty = inherit
     */
    private function categoryChain(int $catid, string $extension = 'com_content'): array
    {
        if ($catid <= 0) {
            return [];
        }

        $cacheKey = $extension . ':' . $catid;

        if (isset($this->batch['chain'][$cacheKey])) {
            return $this->batch['chain'][$cacheKey];
        }

        $db    = $this->getDatabase();
        $query = $this->query()
            ->select($db->quoteName(['c.id', 'c.published', 'c.access', 'c.metadata']))
            ->from($db->quoteName('#__categories', 'c'))
            ->join('INNER', $db->quoteName('#__categories', 't'), $db->quoteName('t.lft') . ' BETWEEN ' . $db->quoteName('c.lft') . ' AND ' . $db->quoteName('c.rgt'))
            ->where($db->quoteName('t.id') . ' = :catid')
            ->where($db->quoteName('c.extension') . ' = :extension')
            ->where($db->quoteName('c.level') . ' > 0')
            ->order($db->quoteName('c.level') . ' DESC')
            ->bind(':catid', $catid, ParameterType::INTEGER)
            ->bind(':extension', $extension);
        $chain = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if ((int) $row->published !== 1 || (int) $row->access !== 1) {
                $chain = [];

                break;
            }

            $chain[] = ['id' => (int) $row->id, 'robots' => trim((string) (new Registry((string) $row->metadata))->get('robots', ''))];
        }

        return $this->batch['chain'][$cacheKey] = $chain;
    }

    /**
     * Ids of the category and all its parents, nearest first, when every one of them is public.
     *
     * @return int[]
     */
    private function publicCategoryChain(int $catid, string $extension = 'com_content'): array
    {
        return array_column($this->categoryChain($catid, $extension), 'id');
    }

    /** Category and all its parents published and with access «Public»? A missing category: no. */
    private function categoryPublic(int $catid, string $extension = 'com_content'): bool
    {
        return $this->categoryChain($catid, $extension) !== [];
    }

    /**
     * The robots value a public category sets itself (empty = inherit), null when the category or one of its
     * parents is not public. Core applies the metadata of the category after the robots value of the menu
     * item, so a category with noindex is not indexable whatever the menu item says.
     */
    private function categoryRobots(int $catid, string $extension): ?string
    {
        $chain = $this->categoryChain($catid, $extension);

        return $chain === [] ? null : $chain[0]['robots'];
    }

    /**
     * Site menu items a guest can open now: published, access «Public», within their publishing dates, of
     * type component, in the given language or all languages, items of the language before items for all
     * languages and otherwise in menu order. Read and sorted once per event and language.
     *
     * @return object[]  rows with id, link, home, language, robots
     */
    private function guestMenuItems(string $language): array
    {
        if (isset($this->batch['menu'][$language])) {
            return $this->batch['menu'][$language];
        }

        $db        = $this->getDatabase();
        $languages = array_values(array_unique([$language === '' ? '*' : $language, '*']));
        $query     = $this->query()
            ->select($db->quoteName(['id', 'link', 'home', 'language', 'published', 'access', 'publish_up', 'publish_down', 'params']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('access') . ' = 1')
            ->whereIn($db->quoteName('language'), $languages, ParameterType::STRING)
            ->order($db->quoteName('lft') . ' ASC');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $out = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if (Rules::isPublicNow((int) $row->published, (int) $row->access, $row->publish_up, $row->publish_down, '', $now)) {
                $row->robots = trim((string) (new Registry((string) $row->params))->get('robots', ''));
                $out[]       = $row;
            }
        }

        $rank = static fn (object $item): int => $item->language === '*' ? 1 : 0;
        usort($out, static fn (object $a, object $b): int => $rank($a) <=> $rank($b));

        return $this->batch['menu'][$language] = $out;
    }

    /**
     * The menu item a guest reaches the article through, chosen explicitly so that the site router does not
     * pick one by the view levels of the user who saves: a public item for exactly this article, otherwise one
     * for its category or the nearest parent category, otherwise the public home item of its language. Items
     * of the article's language come before items for all languages. Null when a guest has none.
     */
    private function guestMenuItem(object $article): ?object
    {
        $items = $this->guestMenuItems((string) $article->language);

        $find = static function (callable $match) use ($items): ?object {
            foreach ($items as $item) {
                if ($match(Rules::menuTarget((string) $item->link), $item)) {
                    return $item;
                }
            }

            return null;
        };

        $item = $find(static fn (array $t): bool => $t['kind'] === 'article' && $t['id'] === (int) $article->id);

        foreach ($item === null ? $this->publicCategoryChain((int) $article->catid) : [] as $catid) {
            $item = $find(static fn (array $t): bool => $t['kind'] === 'category' && $t['option'] === 'com_content' && $t['id'] === $catid);

            if ($item !== null) {
                break;
            }
        }

        return $item ?? $find(static fn (array $t, object $i): bool => (int) $i->home === 1);
    }

    /**
     * Is this menu item the active one of the request on the site? Only then core's menu rules look the
     * route of an article up again instead of keeping the supplied Itemid. The administrator has no active
     * site menu item. When the active item cannot be read, the answer is yes, so the stricter rule applies.
     */
    private function isActiveMenuItem(int $id): bool
    {
        $app = $this->getApplication();

        if (!$app->isClient('site')) {
            return false;
        }

        try {
            $active = $app->getMenu()->getActive();
        } catch (\Throwable $e) {
            return true;
        }

        return $active !== null && (int) $active->id === $id;
    }

    /** The robots value of the global configuration, the last level of inheritance. */
    private function globalRobots(): string
    {
        return trim((string) $this->getApplication()->get('robots', ''));
    }

    /**
     * Is the target of a menu item public, and which robots value does it set itself? Null when it is not
     * public or its visibility cannot be established (Rules::menuTarget()). Supported: articles, contacts,
     * categories of both (with the robots value of the category itself), and J2Store or J2Commerce products
     * together with their article (Rules::productRobots() says whether the article's robots value counts). A
     * view without a record of its own: the menu item decides. A menu item outlives its component: of a
     * component that is disabled or no longer installed Joomla serves no page, so its target is not public.
     */
    private function menuTargetRobots(string $link): ?string
    {
        $target = Rules::menuTarget($link);

        if ($target['kind'] !== 'unknown' && !ComponentHelper::isEnabled($target['option'])) {
            return null;
        }

        switch ($target['kind']) {
            case 'none':
                return '';

            case 'article':
                $rows = $this->publicArticles([$target['id']]);

                return $rows === [] ? null : (string) $rows[0]->robots;

            case 'category':
                return $this->categoryRobots($target['id'], $target['option']);

            case 'contact':
                return $this->publicContactRobots($target['id']);

            case 'product':
                $products = $this->enabledProducts($target['option'], 'id', [$target['id']]);
                $rows     = $products === [] ? [] : $this->publicArticles([(int) $products[0]->article]);

                return $rows === [] ? null : Rules::productRobots($target['option'], (string) $rows[0]->robots);

            default:
                return null;
        }
    }

    /** Robots value of a public contact (published, «Public», within its dates, public category), else null. */
    private function publicContactRobots(int $id): ?string
    {
        if ($id <= 0) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $this->query()
            ->select($db->quoteName(['id', 'catid', 'published', 'access', 'publish_up', 'publish_down', 'metadata']))
            ->from($db->quoteName('#__contact_details'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        try {
            $row = $db->setQuery($query)->loadObject();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$row || !Rules::isPublicNow((int) $row->published, (int) $row->access, $row->publish_up, $row->publish_down, '', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            || !$this->categoryPublic((int) $row->catid, 'com_contact')) {
            return null;
        }

        return trim((string) (new Registry((string) $row->metadata))->get('robots', ''));
    }

    /**
     * URLs of public site menu items (components only, no URL, separator or heading items) whose target is
     * public as well. Robots: the target's own value, then the menu item's, then the global configuration.
     *
     * @param  int[]  $ids
     *
     * @return string[]
     */
    private function menuUrls(array $ids): array
    {
        if ((int) $this->params->get('send_menu', 1) !== 1) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $this->query()
            ->select($db->quoteName(['id', 'type', 'link', 'client_id', 'published', 'access', 'publish_up', 'publish_down', 'params', 'language']))
            ->from($db->quoteName('#__menu'))
            ->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);
        $now  = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $urls = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if ((int) $row->client_id !== 0 || $row->type !== 'component'
                || !Rules::isPublicNow((int) $row->published, (int) $row->access, $row->publish_up, $row->publish_down, '', $now)) {
                continue;
            }

            $target = $this->menuTargetRobots((string) $row->link);
            $robots = (string) (new Registry((string) $row->params))->get('robots', '');

            if ($target === null || !Rules::mayIndex(Rules::effectiveRobots($target, $robots, $this->globalRobots()))) {
                continue;
            }

            $urls[] = $this->siteUrl('index.php?Itemid=' . (int) $row->id
                . ($row->language !== '*' && $row->language !== '' ? '&lang=' . rawurlencode((string) $row->language) : ''));
        }

        return array_values(array_filter($urls));
    }

    /** The host this plugin reports for: the configured one, otherwise the host of the site URL. */
    private function host(): string
    {
        return Rules::reportHost(Uri::root(), (string) $this->params->get('host', ''));
    }

    /**
     * Scheme, host and port of the request being handled, from the server variables (Uri::getInstance()), not
     * from Uri::root(), which follows live_site. Empty outside a web request.
     */
    private function requestOrigin(): string
    {
        if ((string) $this->getApplication()->getInput()->server->getString('HTTP_HOST', '') === '') {
            return '';
        }

        return Uri::getInstance()->toString(['scheme', 'host', 'port']);
    }

    /** Site URL (site router, also in the administrator) on the reported host. */
    private function siteUrl(string $link): string
    {
        return Rules::absoluteUrl((string) Route::link('site', $link, false), $this->host());
    }

    /**
     * Submits the URLs when this site may submit. Otherwise nothing but a log entry.
     *
     * @param  string[]  $urls
     */
    private function ping(array $urls): void
    {
        $host     = $this->host();
        $key      = trim((string) $this->params->get('key', ''));
        $endpoint = Rules::normalizeEndpoint((string) $this->params->get('endpoint', ''));
        $reason   = Rules::decide(Uri::root(), (string) $this->params->get('host', ''), $key, $endpoint, $this->requestOrigin());
        $urls     = array_values(array_diff(Rules::filterUrls($urls, $host), $this->sent));

        if ($reason === Rules::OK && !Rules::keyFileMatches(JPATH_ROOT, $key)) {
            $reason = Rules::SKIP_NO_KEY_FILE;
        }

        if ($reason === Rules::OK && $urls === []) {
            $reason = Rules::SKIP_NO_URLS;
        }

        if ($reason !== Rules::OK) {
            $this->log('skipped: ' . $reason . ', ' . \count($urls) . ' url(s)');

            return;
        }

        $this->sent = array_merge($this->sent, $urls);
        $json       = json_encode(Rules::payload($host, $key, $urls), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $code = $this->deliver($endpoint, (string) $json);
        } catch (\Throwable $e) {
            $code = 0;
        }

        $ok   = Rules::isAccepted($code);
        $lang = $this->getApplication()->getLanguage();
        $this->log(($ok ? 'sent' : 'failed') . ': HTTP ' . $code . ', ' . implode(' ', $urls), $ok ? Log::INFO : Log::WARNING);

        if ($this->getApplication()->isClient('administrator')) {
            $this->getApplication()->enqueueMessage(
                $ok ? \sprintf($lang->_('PLG_SYSTEM_INDEXNOW_SENT'), \count($urls)) : \sprintf($lang->_('PLG_SYSTEM_INDEXNOW_FAILED'), $code),
                $ok ? 'info' : 'warning'
            );
        }
    }

    /** Posts the body to the endpoint and returns the HTTP status. Called by ping() only, after every check. */
    private function deliver(string $endpoint, string $json): int
    {
        $headers = ['Content-Type' => 'application/json; charset=utf-8'];

        if ($this->transport !== null) {
            return (int) ($this->transport)($endpoint, $json, $headers, self::TIMEOUT);
        }

        return (int) HttpFactory::getHttp()->post($endpoint, $json, $headers, self::TIMEOUT)->getStatusCode();
    }

    /** Entry in the plugin's own log, never with the key. */
    private function log(string $message, int $priority = Log::INFO): void
    {
        if (!$this->logReady) {
            Log::addLogger(['text_file' => self::LOG . '.php'], Log::ALL, [self::LOG]);
            $this->logReady = true;
        }

        Log::add($message, $priority, self::LOG);
    }
}
