<?php
/**
 * @package     OSMap J2Commerce Plugin
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\Osmap\J2Commerce\Extension;

defined('_JEXEC') or die;

use Alledia\OSMap\Sitemap\Collector;
use Alledia\OSMap\Sitemap\Item;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\SiteRouter;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

/**
 * OSMap plugin for J2Store and J2Commerce.
 *
 * OSMap calls getComponentElement() to match this plugin against menu items,
 * then calls getTree() for each matching menu item to collect sitemap nodes.
 *
 * Two sitemap mechanisms are supported:
 *
 * Supported menu item views:
 *   - view=products      product list (optional catid filter, incl. subtree)
 *   - view=product       single product by id
 *   - view=categories    products in the selected root category (id) and its
 *                        subtree; all products if the menu item has no category
 *   - view=categoryalias J2Commerce single-category alias (redirects to
 *                        view=products at runtime; treated identically here)
 *
 * Two URL mechanisms are combined for list views (both run, results are
 * de-duplicated by product id so a product covered by both appears once):
 *
 * 1. published=-2 hidden children: installations that manually create hidden
 *    com_content menu items (published=-2) per product carry the correct SEF
 *    path in the menu item's path field. These are used directly as sitemap
 *    URLs when present.
 *
 * 2. Direct product queries: products are loaded from #__content joined with
 *    the products table. Works on any standard J2Store or J2Commerce
 *    installation, and catches products that have no hidden menu child.
 *
 * Both mechanisms now build identical URL formats (Uri::root() + menu path +
 * language SEF prefix), so running both only adds completeness — a single
 * leftover published=-2 item no longer suppresses the full product run.
 *
 * Optional (plugin option "category_nodes", off by default): one node per
 * category page below a list menu item, ahead of the products, see
 * emitCategoryNodes().
 *
 * Supported components: com_j2store (J2Store) and com_j2commerce (J2Commerce).
 * The plugin registers itself for com_j2store by default. A second subclass
 * (J2CommerceNew) handles com_j2commerce and uses the j2commerce_products table.
 *
 * OSMap discovers plugins by calling getComponentElement() and getTree() —
 * no methods from Alledia\OSMap\Plugin\Base are used. Extending CMSPlugin
 * directly avoids a hard dependency on OSMap's internal class hierarchy,
 * which is not available during Joomla's plugin update/install process.
 */
class J2Commerce extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    protected $autoloadLanguage = true;

    /**
     * Create a database query object (Joomla 4/5/6 compatible).
     * Joomla 6 deprecates getQuery(true) in favour of createQuery().
     *
     * @return  \Joomla\Database\QueryInterface
     */
    private function createDbQuery(): \Joomla\Database\QueryInterface
    {
        $db = $this->getDb();
        return method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
    }

    /**
     * The Joomla component option this instance handles.
     * Subclass J2CommerceNew overrides this to 'com_j2commerce'.
     */
    protected string $component = 'com_j2store';

    /**
     * Products table — #__j2store_products for J2Store, #__j2commerce_products for J2Commerce.
     */
    protected string $productsTable = '#__j2store_products';

    /**
     * Product ids already emitted during the current getTree() call. Both URL
     * mechanisms run for list views; this prevents a product that is covered by
     * a published=-2 hidden child AND the direct query from appearing twice.
     *
     * @var array<int, true>
     */
    private array $emittedProductIds = [];

    /**
     * Memoised language SEF prefixes, keyed by lang_code, so a large product
     * run does not issue one #__languages query per emitted node.
     *
     * @var array<string, string>
     */
    private array $languageSefCache = [];

    /**
     * Category the current list menu item roots its URLs at, set per getTree()
     * call: the catid of a view=products menu item, the id of a view=categories
     * menu item (1 = the category root when it has none). Null when the router
     * adds no category path for the menu item (single product, products list
     * without a category, category alias).
     */
    private ?int $urlRootCategory = null;

    /**
     * Memoised #__categories.path values, keyed by category id.
     *
     * @var array<int, string>
     */
    private array $categoryPathCache = [];

    /**
     * Memoised #__menu.language values, keyed by menu item id.
     *
     * @var array<int, string>
     */
    private array $menuLanguageCache = [];

    /**
     * Memoised state of Joomla's language routing, see languageRouting(). Null
     * until resolved.
     *
     * @var array{filter: bool, removeDefaultPrefix: bool, default: string}|null
     */
    private ?array $languageRoutingCache = null;

    /**
     * Products of the current getTree() call when the category nodes loaded
     * them, so the product nodes reuse the same rows. Null otherwise.
     *
     * @var object[]|null
     */
    private ?array $productRows = null;

    /**
     * Whether the installed shop router keeps a category without a menu item
     * of its own in the query (J2Commerce 6.7.1 and later), once a probe of
     * routerCategoryQuery() decided it. Null while undecided.
     */
    private ?bool $routerKeepsCategory = null;

    /**
     * The answers of routerCategoryQuery() that do not stand for the router
     * version, keyed by category id, menu item id and page language: true for
     * the query form, false for the path form.
     *
     * @var array<string, bool>
     */
    private array $routerAnswers = [];

    /**
     * Whether the site router can be asked at all: site application with SEF
     * URLs on. Neither changes during a request. Null until first needed.
     */
    private ?bool $routerUsable = null;

    /**
     * The URL prefixes (sef) of the published content languages, as keys.
     * Null until first needed.
     *
     * @var array<string, true>|null
     */
    private ?array $languageSefs = null;

    /**
     * The languages of each category and its ancestors, keyed by category id,
     * once read by categoryLanguages().
     *
     * @var array<int, string[]>
     */
    private array $categoryLanguagesCache = [];

    /**
     * Memoised #__menu.params, keyed by menu item id.
     *
     * @var array<int, Registry>
     */
    private array $menuParamsCache = [];

    public static function getSubscribedEvents(): array
    {
        return [];
    }

    public function getComponentElement(): string
    {
        return $this->component;
    }

    /**
     * Returns the database driver. Falls back to the DI container when OSMap
     * loads the plugin via its legacy loader, which does not call setDatabase().
     */
    protected function getDb(): DatabaseInterface
    {
        try {
            return $this->getDatabase();
        } catch (\RuntimeException $e) {
            return Factory::getContainer()->get(DatabaseInterface::class);
        }
    }

    /**
     * Resolves the language SEF prefix (e.g. 'de/') for a menu item language.
     *
     * Returns '' for the "all languages" wildcard ('*'), an empty/absent
     * language, or when no published #__languages row matches. Callers pass
     * the language through resolveUrlLanguage() first: it resolves a wildcard
     * to a concrete language, because with the language filter on a '*' item
     * is served under the default language's prefix, and it returns '' for the
     * default language when the filter drops that prefix.
     */
    private function getLanguageSef(?string $language): string
    {
        if ($language === null || $language === '' || $language === '*') {
            return '';
        }

        if (isset($this->languageSefCache[$language])) {
            return $this->languageSefCache[$language];
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select($db->quoteName('sef'))
            ->from($db->quoteName('#__languages'))
            ->where($db->quoteName('lang_code') . ' = :lang')
            ->where($db->quoteName('published') . ' = 1')
            ->bind(':lang', $language)
            ->setLimit(1);

        try {
            $sef = $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            $this->logQueryError($e);

            // Cache the empty result so a persistent query failure logs once and
            // is not retried for every emitted product on a large sitemap.
            return $this->languageSefCache[$language] = '';
        }

        return $this->languageSefCache[$language] = ($sef ? $sef . '/' : '');
    }

    /**
     * What decides the language prefix of a SEF URL: whether
     * plg_system_languagefilter is enabled, whether its "Remove URL Language
     * Code" option drops the prefix of the default language, and the site
     * default language. Without the filter (or when it cannot be read) the
     * other two values are not used.
     *
     * @return array{filter: bool, removeDefaultPrefix: bool, default: string}
     */
    private function languageRouting(): array
    {
        if ($this->languageRoutingCache !== null) {
            return $this->languageRoutingCache;
        }

        $off = ['filter' => false, 'removeDefaultPrefix' => false, 'default' => ''];
        $db  = $this->getDb();

        try {
            $filter = $db->setQuery(
                $this->createDbQuery()
                    ->select([$db->quoteName('enabled'), $db->quoteName('params')])
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                    ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('languagefilter'))
                    ->setLimit(1)
            )->loadObject();

            if (!$filter || (int) $filter->enabled !== 1) {
                return $this->languageRoutingCache = $off;
            }

            $languages = $db->setQuery(
                $this->createDbQuery()
                    ->select($db->quoteName('params'))
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('com_languages'))
                    ->setLimit(1)
            )->loadResult();
        } catch (\Throwable $e) {
            $this->logQueryError($e);

            return $this->languageRoutingCache = $off;
        }

        return $this->languageRoutingCache = [
            'filter'              => true,
            'removeDefaultPrefix' => (int) (new Registry($filter->params ?? ''))->get('remove_default_prefix', 0) === 1,
            'default'             => (string) (new Registry($languages ?? ''))->get('site', 'en-GB'),
        ];
    }

    /**
     * The language a language-neutral ('*') URL is served under.
     *
     * With plg_system_languagefilter enabled Joomla serves a '*' item under the
     * site default language, so its SEF URL carries that language's prefix
     * (e.g. '/de/'), unless the filter's "Remove URL Language Code" option drops
     * the prefix of the default language. Without the filter there is no
     * prefix at all. Returns the default language code, or '' for "no prefix".
     */
    protected function wildcardLanguage(): string
    {
        $routing = $this->languageRouting();

        return $routing['filter'] && !$routing['removeDefaultPrefix'] ? $routing['default'] : '';
    }

    /**
     * The language whose URLs carry no prefix although the language filter is
     * on: the site default language while the filter's "Remove URL Language
     * Code" option is set. Returns '' when every language keeps its prefix.
     */
    protected function unprefixedLanguage(): string
    {
        $routing = $this->languageRouting();

        return $routing['filter'] && $routing['removeDefaultPrefix'] ? $routing['default'] : '';
    }

    /**
     * Picks the language whose SEF prefix a sitemap URL carries: the first
     * concrete one of the given candidates (e.g. menu item, then product
     * article), else the language a '*' item is served under. Returns '' for
     * "no prefix". That is also the answer for a concrete candidate that is
     * the default language while the language filter drops its prefix: the
     * prefix policy applies to the selected language, whichever way it was
     * selected, as in Joomla's own language router.
     */
    private function resolveUrlLanguage(?string ...$candidates): string
    {
        foreach ($candidates as $language) {
            if ($language !== null && $language !== '' && $language !== '*') {
                return $language === $this->unprefixedLanguage() ? '' : $language;
            }
        }

        return $this->wildcardLanguage();
    }
    /**
     * The language of a menu item as stored in #__menu. OSMap's collector does
     * not copy the column onto the Item it passes to getTree(), so the parent's
     * language has to be read here. Returns '' when unknown.
     */
    private function menuLanguage(int $menuId): string
    {
        if ($menuId <= 0) {
            return '';
        }

        if (isset($this->menuLanguageCache[$menuId])) {
            return $this->menuLanguageCache[$menuId];
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select($db->quoteName('language'))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $menuId, ParameterType::INTEGER)
            ->setLimit(1);

        try {
            $language = (string) $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            $this->logQueryError($e);
            $language = '';
        }

        return $this->menuLanguageCache[$menuId] = $language;
    }

    /**
     * The alias path of a com_content category (#__categories.path, e.g.
     * 'shop/membership'), or '' when the category does not exist.
     */
    protected function categoryPath(int $catid): string
    {
        if (isset($this->categoryPathCache[$catid])) {
            return $this->categoryPathCache[$catid];
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select($db->quoteName('path'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
            ->bind(':id', $catid, ParameterType::INTEGER)
            ->setLimit(1);

        try {
            $path = trim((string) $db->setQuery($query)->loadResult(), '/');
        } catch (\Throwable $e) {
            $this->logQueryError($e);
            $path = '';
        }

        return $this->categoryPathCache[$catid] = $path;
    }

    /**
     * Whether the shop router puts the category path between the menu path and
     * the product alias. The J2Commerce 6 router (com_j2commerce) does: a
     * product in a subcategory of the menu's category resolves under
     * `<menu>/<subcategory>/<alias>`. The J2Store router (com_j2store) does
     * not, its product URL is always `<menu>/<alias>`. Decided by the component
     * the current menu item belongs to, which the runtime class switches per
     * getTree() call.
     */
    protected function routerAddsCategoryPath(): bool
    {
        return $this->component === 'com_j2commerce';
    }

    /**
     * The category segments the shop router puts between the menu path and the
     * product alias: the path from the menu item's category down to the
     * product's category, mirroring the J2Commerce 6 router (products menu with
     * catid: subcategory segments; categories menu: path below its category, or
     * from the root when it has none). '' for a product directly in the menu's
     * category, for a stack whose router adds no category path, and whenever
     * the product's category does not lie below the menu's category.
     */
    private function relativeCategoryPath(object $product): string
    {
        if (!$this->routerAddsCategoryPath() || $this->urlRootCategory === null) {
            return '';
        }

        $catid = (int) ($product->catid ?? 0);

        if ($catid <= 1 || $catid === $this->urlRootCategory) {
            return '';
        }

        $path = $this->categoryPath($catid);

        if ($path === '' || $this->urlRootCategory <= 1) {
            return $path;
        }

        $rootPath = $this->categoryPath($this->urlRootCategory);

        if ($rootPath === '' || !str_starts_with($path, $rootPath . '/')) {
            return '';
        }

        return substr($path, strlen($rootPath) + 1);
    }

    /**
     * View access levels a guest (user id 0) is authorised to see. Used to keep
     * access-restricted products out of the public sitemap.
     *
     * @return int[]
     */
    private function guestViewLevels(): array
    {
        try {
            $levels = array_map('intval', Access::getAuthorisedViewLevels(0));
        } catch (\Throwable $e) {
            // Access needs a booted application/session; when that is unavailable
            // fall back to the Public view level (1). This is the conservative
            // default — it never leaks access-restricted products into the sitemap.
            return [1];
        }

        return $levels ?: [1];
    }

    /**
     * Restricts an article query to items whose publication window currently
     * includes "now": publish_up has already started (or is unset) and
     * publish_down has not yet passed (or is unset). A state = 1 article can
     * still be scheduled for the future or already expired, in which case its
     * front-end route is not publicly available and it must stay out of the
     * sitemap. Mirrors Joomla's own com_content date bounds, treating both NULL
     * and the driver's null-date sentinel ('0000-00-00 00:00:00' on J4/J5) as
     * "no limit".
     */
    private function applyPublicationWindow(\Joomla\Database\QueryInterface $query, string $prefix = 'a.'): void
    {
        $db  = $this->getDb();
        $now = $db->quote(Factory::getDate()->toSql());

        $nullDateClause = static function (string $column) use ($db): string {
            $clause = $db->quoteName($column) . ' IS NULL';

            // J4/J5 store an open-ended window as the null-date sentinel rather
            // than SQL NULL; treat it as "no limit" too. getNullDate() is gone
            // on some newer stacks, so guard it.
            if (method_exists($db, 'getNullDate')) {
                $clause .= ' OR ' . $db->quoteName($column) . ' = ' . $db->quote($db->getNullDate());
            }

            return $clause;
        };

        $query->where(
            '(' . $nullDateClause($prefix . 'publish_up')
            . ' OR ' . $db->quoteName($prefix . 'publish_up') . ' <= ' . $now . ')'
        )->where(
            '(' . $nullDateClause($prefix . 'publish_down')
            . ' OR ' . $db->quoteName($prefix . 'publish_down') . ' >= ' . $now . ')'
        );
    }

    /**
     * Restricts an article query (alias `a`) to articles whose category, and every
     * ancestor category, is published and readable by a guest. Joomla hides the
     * articles of an unpublished or access-restricted category, so the sitemap
     * must not list their titles and URLs either.
     */
    private function applyCategoryVisibility(\Joomla\Database\QueryInterface $query): void
    {
        $db = $this->getDb();

        $query->join(
            'INNER',
            $db->quoteName('#__categories', 'cv')
            . ' ON ' . $db->quoteName('cv.id') . ' = ' . $db->quoteName('a.catid')
            . ' AND ' . $db->quoteName('cv.extension') . ' = ' . $db->quote('com_content')
        )->where($this->categoryVisibilityClause('cv'));
    }

    /**
     * SQL condition: the #__categories row under the given alias and every
     * ancestor of it are published and readable by a guest.
     */
    private function categoryVisibilityClause(string $alias): string
    {
        $db     = $this->getDb();
        $levels = implode(',', $this->guestViewLevels());

        return 'NOT EXISTS (SELECT 1 FROM ' . $db->quoteName('#__categories', 'anc')
            . ' WHERE ' . $db->quoteName('anc.extension') . ' = ' . $db->quote('com_content')
            . ' AND ' . $db->quoteName('anc.lft') . ' <= ' . $db->quoteName($alias . '.lft')
            . ' AND ' . $db->quoteName('anc.rgt') . ' >= ' . $db->quoteName($alias . '.rgt')
            . ' AND (' . $db->quoteName('anc.published') . ' <> 1'
            . ' OR ' . $db->quoteName('anc.access') . ' NOT IN (' . $levels . ')))';
    }

    /**
     * Logs a real query failure.
 OSMap swallows every exception thrown by a
     * plugin (General.php catch (\Exception) — ignored), so without this a
     * failing query produces a silent, shop-less sitemap with no trace.
     */
    private function logQueryError(\Throwable $e): void
    {
        Log::add('plg_osmap_j2commerce: ' . $e->getMessage(), Log::ERROR, 'plg_osmap_j2commerce');
    }

    /**
     * Runs a query and returns its object list, logging genuine failures instead
     * of letting OSMap swallow them silently.
     *
     * @return object[]
     */
    private function safeLoadObjectList(\Joomla\Database\QueryInterface $query): array
    {
        $db = $this->getDb();

        try {
            return $db->setQuery($query)->loadObjectList() ?: [];
        } catch (\Throwable $e) {
            $this->logQueryError($e);

            return [];
        }
    }

    /**
     * Called by OSMap for each menu item whose option matches getComponentElement().
     *
     * For list views (products, categories, categoryalias) both URL mechanisms
     * run and their output is de-duplicated by product id. For view=product the
     * single product is emitted directly.
     */
    public function getTree(Collector $collector, Item $parent, Registry $params): void
    {
        $this->emittedProductIds = [];
        $this->productRows       = null;

        parse_str(parse_url($parent->link ?? '', PHP_URL_QUERY) ?? '', $query);

        $view     = $query['view'] ?? '';
        $catid    = isset($query['catid']) ? (int) $query['catid'] : null;
        $id       = isset($query['id'])    ? (int) $query['id']    : null;
        $parentId = (int) ($parent->id ?? 0);

        // The category the router roots this menu item's product URLs at (see
        // relativeCategoryPath()). Set before any node is emitted.
        if ($view === 'products' && $catid !== null && $catid > 0) {
            $this->urlRootCategory = $catid;
        } elseif ($view === 'categories') {
            $this->urlRootCategory = ($id !== null && $id > 1) ? $id : 1;
        } else {
            $this->urlRootCategory = null;
        }

        switch ($view) {
            case 'product':
                if ($id) {
                    $this->emitSingleProduct($collector, $parent, $params, $id);
                }
                return;

            case 'categoryalias':
                // J2Commerce: menu item pointing to a single category by alias.
                // Redirects to view=products with catid=id at runtime; treat the
                // same way here — emit products for that category (subtree).
                $catid = $id;
                // fall through

            case 'products':
            case 'categories':
                // Run BOTH mechanisms and de-duplicate by product id:
                //   1. published=-2 hidden children (site-specific SEF resolvers)
                //   2. direct product query (every enabled product)
                // A single leftover hidden child must not suppress the full run.
                //
                // view=categories carries the chosen root category in `id`;
                // view=products/categoryalias carry it in `catid`. Both restrict
                // to that category's subtree; null means every category. The root
                // category is resolved first so BOTH mechanisms honour the filter.
                $rootCat = ($view === 'categories') ? $id : $catid;
                $rootCat = ($rootCat !== null && $rootCat > 0) ? $rootCat : null;

                // Opt-in (off unless the stored setting says 1, so an update
                // changes no sitemap): the category pages below the menu item,
                // ahead of the products.
                if ((int) $params->get('category_nodes', 0) === 1) {
                    $this->emitCategoryNodes($collector, $parent, $params, $rootCat);
                }

                if ($parentId > 0) {
                    $this->emitHiddenMenuChildren($collector, $parent, $params, $parentId, $rootCat);
                }

                if ($rootCat !== null) {
                    $this->emitProductsForCategory($collector, $parent, $params, $rootCat);
                } else {
                    $this->emitAllProducts($collector, $parent, $params);
                }
                return;

            default:
                // Unknown view (wishlist, myprofile, checkout, etc.) — emit nothing.
                // Only try hidden children for menu items with no view parameter at all.
                if (empty($view) && $parentId > 0) {
                    $this->emitHiddenMenuChildren($collector, $parent, $params, $parentId);
                }
                return;
        }
    }

    // -------------------------------------------------------------------------
    // Mechanism 1: J2Store published=-2 hidden menu children
    // -------------------------------------------------------------------------

    /**
     * Queries #__menu for published=-2 children of $parentId, joins #__content
     * and the products table, filters to publicly visible/published/enabled
     * products, then emits one sitemap node per product using the menu item's
     * SEF path as the URL.
     *
     * Returns true if at least one node was emitted, false otherwise.
     */
    protected function emitHiddenMenuChildren(
        Collector $collector,
        Item $parent,
        Registry $params,
        int $parentId,
        ?int $rootCat = null
    ): bool {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([
                $db->quoteName('a.id', 'article_id'),
                $db->quoteName('m.id'),
                $db->quoteName('m.path'),
                $db->quoteName('m.language'),
                $db->quoteName('m.browserNav'),
                $db->quoteName('a.modified'),
                $db->quoteName('a.title'),
            ])
            ->from($db->quoteName('#__menu', 'm'))
            ->join(
                'INNER',
                $db->quoteName('#__content', 'a')
                . ' ON ((m.link LIKE CONCAT(' . $db->quote('%&id=') . ', a.id, ' . $db->quote('&%') . ')'
                . '   OR m.link LIKE CONCAT(' . $db->quote('%&id=') . ', a.id))'
                . '  AND m.link LIKE ' . $db->quote('%com_content%view=article%') . ')'
            )
            ->join(
                'INNER',
                $db->quoteName($this->productsTable, 'p')
                . ' ON ' . $db->quoteName('p.product_source_id') . ' = ' . $db->quoteName('a.id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
                . ' AND ' . $db->quoteName('p.enabled') . ' = 1'
                . ' AND ' . $db->quoteName('p.visibility') . ' = 1'
            )
            ->where($db->quoteName('m.published') . ' = -2')
            ->whereIn($db->quoteName('m.access'), $this->guestViewLevels())
            ->where($db->quoteName('m.parent_id') . ' = :parentId')
            ->where($db->quoteName('m.client_id') . ' = 0')
            ->where($db->quoteName('a.state') . ' = 1')
            ->whereIn($db->quoteName('a.access'), $this->guestViewLevels())
            ->bind(':parentId', $parentId, ParameterType::INTEGER)
            ->order($db->quoteName('a.title') . ' ASC');
        $this->applyPublicationWindow($query);
        $this->applyCategoryVisibility($query);

        // For a category-filtered menu item keep only hidden children whose
        // article lives in that category subtree, so products from sibling
        // categories are not pulled in via this mechanism.
        $this->applyCategorySubtreeFilter($query, $rootCat);

        $items = $this->safeLoadObjectList($query);

        foreach ($items as $item) {
            $this->printMenuPathNode($collector, $parent, $params, $item);
        }

        return count($items) > 0;
    }

    // -------------------------------------------------------------------------
    // Mechanism 2: J2Commerce 4+ view-based queries
    // -------------------------------------------------------------------------

    protected function emitSingleProduct(
        Collector $collector,
        Item $parent,
        Registry $params,
        int $articleId
    ): void {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([
                $db->quoteName('a.id'),
                $db->quoteName('a.title'),
                $db->quoteName('a.alias'),
                $db->quoteName('a.modified'),
                $db->quoteName('a.catid'),
                $db->quoteName('a.language'),
            ])
            ->from($db->quoteName('#__content', 'a'))
            ->join(
                'INNER',
                $db->quoteName($this->productsTable, 'p')
                . ' ON ' . $db->quoteName('p.product_source_id') . ' = ' . $db->quoteName('a.id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
                . ' AND ' . $db->quoteName('p.enabled') . ' = 1'
                . ' AND ' . $db->quoteName('p.visibility') . ' = 1'
            )
            ->where($db->quoteName('a.id') . ' = :id')
            ->where($db->quoteName('a.state') . ' = 1')
            ->whereIn($db->quoteName('a.access'), $this->guestViewLevels())
            ->bind(':id', $articleId, ParameterType::INTEGER);
        $this->applyPublicationWindow($query);
        $this->applyCategoryVisibility($query);

        try {
            $product = $db->setQuery($query)->loadObject();
        } catch (\Throwable $e) {
            // A missing products table is the normal state on the other stack
            // (e.g. a J2Store site has no #__j2commerce_products), so skip it
            // silently. Every other failure (malformed query, DB outage) is a
            // real problem and must be logged (#177), not swallowed.
            if (!$this->isMissingTableError($e)) {
                $this->logQueryError($e);
            }

            return;
        }

        if ($product) {
            $this->printProductNode($collector, $parent, $params, $product);
        }
    }

    /**
     * Detects the "products table does not exist" case (component not installed
     * on this stack) so it can be skipped silently, while genuine query errors
     * are still logged.
     */
    private function isMissingTableError(\Throwable $e): bool
    {
        $message = $e->getMessage();

        // Only a missing *products* table is the expected "component not
        // installed on this stack" case. Any other missing relation (e.g.
        // #__content, #__categories) is a genuine fault and must fall through
        // to logging (#177), so require the message to name the products table.
        // The driver reports the real, prefixed name (e.g. `jos_j2store_products`),
        // so match on the unprefixed token.
        $token = str_replace('#__', '', $this->productsTable);

        if ($token === '' || stripos($message, $token) === false) {
            return false;
        }

        // MySQL error 1146 (SQLSTATE 42S02) = base table or view not found.
        $needles = ['1146', '42S02', "doesn't exist", 'does not exist', 'Base table or view not found'];

        foreach ($needles as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    protected function emitProductsForCategory(
        Collector $collector,
        Item $parent,
        Registry $params,
        ?int $catid
    ): void {
        foreach ($this->productsOfMenuItem($catid) as $product) {
            $this->printProductNode($collector, $parent, $params, $product);
        }
    }

    protected function emitAllProducts(
        Collector $collector,
        Item $parent,
        Registry $params
    ): void {
        foreach ($this->productsOfMenuItem(null) as $product) {
            $this->printProductNode($collector, $parent, $params, $product);
        }
    }

    /**
     * The products of the current list menu item: the rows the category nodes
     * were built from when those ran in this getTree() call, else a fresh
     * query, exactly as without category nodes.
     *
     * @return object[]
     */
    private function productsOfMenuItem(?int $catid): array
    {
        return $this->productRows ?? $this->loadProducts($catid);
    }

    // -------------------------------------------------------------------------
    // Category pages (opt-in)
    // -------------------------------------------------------------------------

    /**
     * Emits one node per category page below the list menu item.
     *
     * A category page is the shop's product list of one category, reached
     * through the router of the menu item: `<menu path>/<category path below
     * the menu item's category>`. It exists only where the router adds that
     * path (see routerAddsCategoryPath() and $urlRootCategory); elsewhere
     * nothing is emitted.
     *
     * A category gets a node when
     *   - it lies below the menu item's category (that category itself is the
     *     menu item and is in the sitemap already),
     *   - it and every ancestor are published and readable by a guest,
     *   - its page lists at least one product the plugin emits: one of its own
     *     or one of a subcategory within the depth the shop includes in a
     *     category list (menu item option "show_subcategory_content"). The
     *     shop's own list filters count: only featured products when the menu
     *     item says so ("show_feature_only"), and with the language filter on
     *     only products in the language of the page or in "All". The options
     *     and the language are those of the menu item that addresses the
     *     category,
     *   - with the language filter on, its language is "All" or the language
     *     of the menu item.
     *
     * The address of a category is the one the shop router gives it, see
     * categoryDestination(): the menu item the router picks, plus the category
     * path below that menu item's category. That is the list menu item itself
     * unless another menu item of the shop takes precedence. The node then
     * carries the address under that other menu item: the plugin cannot see
     * which menus a sitemap contains, and OSMap keeps one entry per address
     * when the other menu is part of the sitemap too. Only a category that a
     * menu item in the menu OSMap is walking points at exactly gets no node,
     * because OSMap lists that menu item itself.
     */
    private function emitCategoryNodes(Collector $collector, Item $parent, Registry $params, ?int $rootCat): void
    {
        if (!$this->routerAddsCategoryPath() || $this->urlRootCategory === null) {
            return;
        }

        $categories = [];
        foreach ($this->loadCategories($this->urlRootCategory) as $category) {
            $categories[(int) $category->id] = $category;

            // The paths come with the batch, so no category costs a query of
            // its own further down.
            $this->categoryPathCache[(int) $category->id] ??= trim((string) ($category->path ?? ''), '/');
        }

        if ($categories === []) {
            return;
        }

        // The rows are kept for the product nodes that follow, so the query
        // runs once. They stay unfiltered: the list filters below only decide
        // which category pages are empty.
        $this->productRows = $this->loadProducts($rootCat);

        if ($this->productRows === []) {
            return;
        }

        $parentParams = $this->menuParams((int) ($parent->id ?? 0));
        $listedBy     = [];

        $parentLanguage = (string) ($parent->language ?? '');
        if ($parentLanguage === '') {
            $parentLanguage = $this->menuLanguage((int) ($parent->id ?? 0));
        }
        $menuIsConcrete = $parentLanguage !== '' && $parentLanguage !== '*';
        $routing        = $this->languageRouting();
        $filterOn       = $routing['filter'];
        $currentMenu    = (string) ($parent->menuItemType ?? '');
        $parentId       = (int) ($parent->id ?? 0);
        $shopMenus      = $this->shopMenuItems();

        parse_str((string) parse_url((string) ($parent->link ?? ''), PHP_URL_QUERY), $parentQuery);
        $parentIsProductList = ($parentQuery['view'] ?? '') === 'products';

        // Which categories have a subcategory, and the product aliases per
        // category: both decide below what a category address leads to.
        $hasChild       = [];
        $productAliases = null;

        foreach ($categories as $category) {
            $childLanguage = (string) ($category->language ?? '');
            $hasChild[(int) $category->parent_id][$childLanguage === '' ? '*' : $childLanguage] = true;
        }

        // The router looks the alias up among every product of the category,
        // published or not, so the same rows are read here and not the
        // published products of the sitemap. Read once, and only when an
        // address below a product list menu item comes up: that can be the
        // menu item being walked or the one the router picks instead.
        $aliasTaken = function (int $categoryId, string $alias) use (&$productAliases, $rootCat): bool {
            if ($productAliases === null) {
                $productAliases = [];

                foreach ($this->loadRoutedProductAliases($rootCat) as $product) {
                    $productAliases[(int) ($product->catid ?? 0)][(string) ($product->alias ?? '')] = true;
                }
            }

            return isset($productAliases[$categoryId][$alias]);
        };

        foreach ($categories as $id => $category) {
            $language   = (string) ($category->language ?? '');
            $isConcrete = $language !== '' && $language !== '*';

            if ($filterOn && $menuIsConcrete && $isConcrete && $language !== $parentLanguage) {
                continue;
            }

            // The language the page is served in decides which products its
            // list shows; without the language filter the list is not filtered.
            $pageLanguage = $filterOn
                ? ($menuIsConcrete ? $parentLanguage : ($isConcrete ? $language : $routing['default']))
                : null;

            // The page is the one of the menu item that addresses the category:
            // its list options and its language decide what the page lists.
            // The list menu item addresses it when the router picks it or
            // nothing else.
            $destination = $this->categoryDestination($id, $pageLanguage, $shopMenus);
            $menuItem    = null;
            $suffix      = '';
            $pageParams  = $parentParams;

            if (
                $destination !== null
                && (int) $destination['menu']->id !== $parentId
            ) {
                $menuItem = $destination['menu'];
                $suffix   = $destination['suffix'];

                // OSMap lists that menu item itself while it walks this menu,
                // but only menu items for all languages and those in the
                // language of the walk. A menu item in another language than
                // the list menu item may not be part of the walk: the
                // category keeps its node then, and OSMap keeps one entry per
                // address when the menu item is listed too.
                if (
                    $suffix === '' && $currentMenu !== '' && (string) $menuItem->menutype === $currentMenu
                    && in_array((string) $menuItem->language, ['', '*', $parentLanguage], true)
                ) {
                    continue;
                }

                $pageParams   = $this->menuParams((int) $menuItem->id);
                $itemLanguage = (string) $menuItem->language;

                if ($filterOn && $itemLanguage !== '' && $itemLanguage !== '*') {
                    $pageLanguage = $itemLanguage;
                }
            }

            $levels       = max(0, (int) $pageParams->get('show_subcategory_content', 3));
            $featuredOnly = (int) $pageParams->get('show_feature_only', 0) === 1;

            $listedFor = function (int $levels, bool $featuredOnly, int $from = 0, bool $cards = false) use (&$listedBy, $categories, $id): array {
                $key = $levels . '|' . (int) $featuredOnly . '|' . $from . '|' . (int) $cards;
                $listedBy[$key] ??= $this->listedLanguages($categories, $levels, $featuredOnly, $from, $cards);

                return $listedBy[$key][$id] ?? [];
            };

            // Below a category list menu item the shop shows the category list
            // of a category instead of its product list when the menu item is
            // rooted at exactly that category, or when the category's own
            // options ask for it (Router::parse(), "The category's own View
            // Type wins"). That page shows cards of the subcategories that
            // hold products; with the language filter on, Joomla's category
            // tree leaves out a subcategory in another language together with
            // everything below it. Below them it lists the category's own products
            // (display mode "products") or the popular products of the
            // category and everything below it ("categories_popular",
            // CategoriesModel::getPopularProducts(), which takes the
            // subcategories from the same category tree), and no product in the
            // mode "categories only"; the product list options do not apply
            // (Categories\HtmlView, tmpl/categories/default.php).
            $categoryOptions = new Registry((string) ($category->params ?? ''));
            $viewType        = (string) $categoryOptions->get('category_view_type', '');
            $categoryMode    = (string) $categoryOptions->get('subcategory_display_mode', '');
            $belowCategories = $menuItem !== null ? isset($menuItem->rootCategory) : !$parentIsProductList;

            if (
                $belowCategories
                && (($menuItem !== null && $suffix === '')
                    || $viewType === 'categories'
                    || ($viewType === '' && $categoryMode !== '' && $categoryMode !== 'products'))
            ) {
                $mode      = $categoryMode !== '' ? $categoryMode : (string) $pageParams->get('subcategory_display_mode', 'products');
                $showEmpty = $categoryOptions->get('show_empty_categories', '');
                $showEmpty = (int) ($showEmpty !== '' && $showEmpty !== null ? $showEmpty : $pageParams->get('show_empty_categories', 0)) === 1;
                $listed    = $listedFor(PHP_INT_MAX, false, 1, $filterOn)
                    + ($mode === 'products' ? $listedFor(0, false) : [])
                    + ($mode === 'categories_popular' ? $listedFor(PHP_INT_MAX, false, 0, $filterOn) : []);

                if ($showEmpty) {
                    $listed += $hasChild[$id] ?? [];
                }
            } else {
                $listed = $listedFor($levels, $featuredOnly);
            }

            if ($listed === [] || ($pageLanguage !== null && !isset($listed['*']) && !isset($listed[$pageLanguage]))) {
                continue;
            }

            // The query the address keeps when the shop router builds no
            // category path below a product list menu item, see
            // routerCategoryQuery().
            $keptQuery = '';

            if ($menuItem !== null) {
                if ($suffix !== '' && !isset($menuItem->rootCategory)) {
                    $keptQuery = $this->routerCategoryQuery(
                        $id,
                        (int) $menuItem->id,
                        (int) $menuItem->home === 1 ? '' : (string) $menuItem->path,
                        $pageLanguage,
                        $shopMenus
                    );
                }

                // Below another product list menu item the last segment is
                // read as a product of the category above first, as below.
                if (
                    $keptQuery === '' && $suffix !== '' && !isset($menuItem->rootCategory)
                    && $aliasTaken((int) $category->parent_id, basename($suffix))
                ) {
                    continue;
                }

                $prefix   = $this->getLanguageSef($this->resolveUrlLanguage((string) $menuItem->language, $parentLanguage, $language));
                $basePath = trim(((int) $menuItem->home === 1 ? '' : trim((string) $menuItem->path, '/')) . '/' . ($keptQuery === '' ? $suffix : ''), '/');
            } elseif (
                $parentIsProductList
                && ($destination === null || isset($destination['fallback']))
                && ($keptQuery = $this->routerCategoryQuery(
                    $id,
                    $parentId,
                    !empty($parent->home) ? '' : (string) ($parent->path ?? ''),
                    $pageLanguage,
                    $shopMenus
                )) !== ''
            ) {
                $prefix  = $this->getLanguageSef($this->resolveUrlLanguage($parentLanguage, $language));
                $basePath = trim(!empty($parent->home) ? '' : rtrim($parent->path ?? '', '/'), '/');
            } else {
                $path = $this->relativeCategoryPath((object) ['catid' => $id]);

                if ($path === '') {
                    continue;
                }

                // Below a product list menu item the router reads the last
                // segment as a product of the category above first
                // (Router::parse(), "Products menu with catid"). A product
                // there with the alias of this category takes the address, so
                // it does not lead to the category.
                if ($parentIsProductList && $aliasTaken((int) $category->parent_id, basename($path))) {
                    continue;
                }

                // Same prefix rule as for a product: the menu item's language,
                // else the category's own, else the language a '*' URL is
                // served under.
                $prefix   = $this->getLanguageSef($this->resolveUrlLanguage($parentLanguage, $language));
                // A home menu item has no path segment of its own in a URL,
                // whatever its stored path says.
                $basePath = trim((!empty($parent->home) ? '' : rtrim($parent->path ?? '', '/')) . '/' . $path, '/');
            }

            $collector->printNode((object) [
                'id'         => $id,
                'name'       => $category->title,
                'uid'        => 'j2commerce.category.' . $id,
                'modified'   => $category->modified_time,
                'browserNav' => $parent->browserNav,
                'priority'   => $params->get('category_priority', '0.7'),
                'changefreq' => $params->get('category_changefreq', 'weekly'),
                // An empty base path keeps the slash after the language prefix
                // or the site root, as Joomla builds it ('/de/?view=…').
                'link'       => rtrim(Uri::root(), '/') . '/' . $prefix . $basePath . ($keptQuery !== '' ? '?' . $keptQuery : ''),
                'expandible' => false,
            ]);
        }
    }

    /**
     * The query string the shop router leaves on the address of the product
     * list of a category below a product list menu item, or '' when it builds
     * a path for it.
     *
     * Up to J2Commerce 6.7.0 the router left a category without a menu item
     * of its own to Joomla's menu rules, which append the category path to
     * the product list menu item of the nearest parent category
     * (`<menu>/<subcategory>`). Since 6.7.1 (#2934) it keeps the category in
     * the query instead (`<menu>?view=products&catid=<id>`), and the shop
     * uses that address as the canonical link of the page. Both answer, so
     * the installed router is asked which one it builds. The query form only
     * counts when the router kept exactly the category in the query and built
     * the path of the menu item passed in ($menuPath, '' for the home menu
     * item); with another path the router chose another menu item, and the
     * path form stays.
     *
     * Only called once categoryDestination() found no menu item of the
     * category and no category list menu item for it in the page language.
     * With the language filter on, the router sees only the menu items and
     * categories for all languages and for the language of the sitemap
     * request. Its answer for a category therefore counts when that is the
     * page language and the category with all its ancestors is shown in it.
     * For a category that no menu item in the page language covers, it builds
     * the same address for every such category, so the answer is about the
     * router version: it is taken from the first such category that the
     * router can also be asked about in the request language (shown there and
     * not covered there either), and kept, positive or negative, for the
     * other such categories of the request. A category covered in the page
     * language, or one in another page language that the router cannot be
     * asked about, keeps the path form until such an answer exists. Outside
     * the site application, without SEF URLs or when the router fails, the
     * path form stays; a failure counts as a negative answer.
     *
     * @param array{products: array<int, object[]>, categories: object[]} $menus as returned by shopMenuItems()
     */
    private function routerCategoryQuery(int $catid, int $itemId, string $menuPath, ?string $pageLanguage, array $menus): string
    {
        $query = http_build_query(['view' => 'products', 'catid' => $catid], '', '&', PHP_QUERY_RFC3986);
        $key   = $catid . '|' . $itemId . '|' . ($pageLanguage ?? '');

        if (isset($this->routerAnswers[$key])) {
            return $this->routerAnswers[$key] ? $query : '';
        }

        // The answer about the router version holds only for a category that
        // no menu item in the page language covers: for a covered one the
        // router may still consume the catid.
        $freeInPage = $this->categoryWithoutMenu($catid, $menus, $pageLanguage);

        if ($freeInPage && $this->routerKeepsCategory !== null) {
            return $this->routerKeepsCategory ? $query : '';
        }

        $this->routerUsable ??= $this->siteRouterUsable();

        if (!$this->routerUsable) {
            return '';
        }

        $requestLanguage = $pageLanguage === null ? null : $this->requestLanguage();

        // A category the router does not show in the request language keeps
        // its catid whatever the version (Router::build(), "An unavailable
        // category keeps its catid"), so it says nothing.
        $shown = $this->categoryShownIn($catid, $requestLanguage);
        $probe = $shown && $this->categoryWithoutMenu($catid, $menus, $requestLanguage);

        if (!$shown || ($pageLanguage !== $requestLanguage && !($freeInPage && $probe))) {
            return '';
        }

        try {
            $uri = $this->buildSiteRoute(
                'index.php?option=com_j2commerce&view=products&catid=' . $catid . ($itemId > 0 ? '&Itemid=' . $itemId : '')
            );

            parse_str((string) $uri->getQuery(), $vars);
            unset($vars['Itemid'], $vars['lang']);

            // Kept exactly the category, below the menu item passed in.
            $keeps = $vars == ['view' => 'products', 'catid' => (string) $catid]
                && $this->routerPathIs((string) $uri->getPath(), $menuPath);
        } catch (\Throwable $e) {
            $keeps = false;
        }

        if ($probe) {
            $this->routerKeepsCategory = $keeps;
        } else {
            $this->routerAnswers[$key] = $keeps;
        }

        return $keeps ? $query : '';
    }

    /**
     * The address the site router builds for an internal link.
     */
    protected function buildSiteRoute(string $url): Uri
    {
        return Factory::getContainer()->get(SiteRouter::class)->build($url);
    }

    /**
     * Whether the site router can be asked: site application with SEF URLs.
     */
    protected function siteRouterUsable(): bool
    {
        try {
            $app = Factory::getApplication();

            return $app->isClient('site') && (bool) $app->get('sef');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The language of the sitemap request, which the router looks menu items
     * and categories up in. '' when it cannot be read.
     */
    protected function requestLanguage(): string
    {
        try {
            return (string) Factory::getApplication()->getLanguage()->getTag();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Whether the path of an address the router built is the path of the
     * menu item expected ($menuPath, '' for the home menu item): after the
     * site base path, 'index.php' (without URL rewriting), at most one
     * language prefix and, with the SEF suffix on, the '.html' suffix.
     */
    private function routerPathIs(string $path, string $menuPath): bool
    {
        $split = static fn (string $value): array => array_values(
            array_filter(explode('/', $value), static fn (string $segment): bool => $segment !== '')
        );

        $segments = $split($path);
        $base     = $split((string) Uri::base(true));

        if ($base !== [] && array_slice($segments, 0, count($base)) === $base) {
            $segments = array_slice($segments, count($base));
        }

        if (($segments[0] ?? '') === 'index.php') {
            array_shift($segments);
        }

        $route = implode('/', $segments);

        try {
            if ($route !== '' && Factory::getApplication()->get('sef_suffix') && str_ends_with($route, '.html')) {
                $route = substr($route, 0, -5);
            }
        } catch (\Throwable $e) {
            // No application: no suffix either.
        }

        $expected = implode('/', $split($menuPath));

        if ($route === $expected) {
            return true;
        }

        [$first, $rest] = array_pad(explode('/', $route, 2), 2, '');

        return $rest === $expected && isset($this->languageSefs()[$first]);
    }

    /**
     * The URL prefixes of the published content languages, as keys.
     *
     * @return array<string, true>
     */
    private function languageSefs(): array
    {
        if ($this->languageSefs !== null) {
            return $this->languageSefs;
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select($db->quoteName('sef'))
            ->from($db->quoteName('#__languages'))
            ->where($db->quoteName('published') . ' = 1');

        try {
            $sefs = (array) $db->setQuery($query)->loadColumn();
        } catch (\Throwable $e) {
            $this->logQueryError($e);
            $sefs = [];
        }

        $this->languageSefs = [];

        foreach ($sefs as $sef) {
            if ((string) $sef !== '') {
                $this->languageSefs[(string) $sef] = true;
            }
        }

        return $this->languageSefs;
    }

    /**
     * Whether Joomla's category tree shows the category in a language: the
     * category and every ancestor are for all languages or in that language
     * (Categories, "currentlang"). Always true without a language (language
     * filter off). False when the languages cannot be read.
     */
    private function categoryShownIn(int $catid, ?string $language): bool
    {
        if ($language === null) {
            return true;
        }

        $languages = $this->categoryLanguages($catid);

        if ($languages === []) {
            return false;
        }

        foreach ($languages as $categoryLanguage) {
            if (!in_array($categoryLanguage, ['', '*', $language], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The languages of a category and its ancestors. Empty when the category
     * is unknown or the query fails.
     *
     * @return string[]
     */
    protected function categoryLanguages(int $catid): array
    {
        if (isset($this->categoryLanguagesCache[$catid])) {
            return $this->categoryLanguagesCache[$catid];
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select('DISTINCT ' . $db->quoteName('anc.language'))
            ->from($db->quoteName('#__categories', 'c'))
            ->join(
                'INNER',
                $db->quoteName('#__categories', 'anc')
                . ' ON ' . $db->quoteName('anc.lft') . ' <= ' . $db->quoteName('c.lft')
                . ' AND ' . $db->quoteName('anc.rgt') . ' >= ' . $db->quoteName('c.rgt')
                . ' AND ' . $db->quoteName('anc.extension') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('c.id') . ' = :catid')
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->bind(':catid', $catid, ParameterType::INTEGER);

        try {
            $languages = array_map('strval', (array) $db->setQuery($query)->loadColumn());
        } catch (\Throwable $e) {
            $this->logQueryError($e);
            $languages = [];
        }

        return $this->categoryLanguagesCache[$catid] = $languages;
    }

    /**
     * Whether no published menu item addresses the category before the menu
     * rules do: no product list of exactly the category and no category list
     * rooted at the category, at one of its parents or at no category. With
     * a language (language filter on), only the menu items for all languages
     * and in that language count, as Joomla's site menu holds no other ones;
     * without one, every menu item counts.
     *
     * @param array{products: array<int, object[]>, categories: object[]} $menus as returned by shopMenuItems()
     */
    private function categoryWithoutMenu(int $catid, array $menus, ?string $language = null): bool
    {
        $counts = static fn (object $menu): bool => $language === null
            || in_array((string) $menu->language, ['', '*', $language], true);

        foreach ($menus['products'][$catid] ?? [] as $menu) {
            if ($counts($menu)) {
                return false;
            }
        }

        $path = $this->categoryPath($catid);

        foreach ($menus['categories'] as $menu) {
            if (!$counts($menu)) {
                continue;
            }

            $root = (int) $menu->rootCategory;

            if ($root <= 1 || $root === $catid) {
                return false;
            }

            $rootPath = $this->categoryPath($root);

            if ($rootPath !== '' && str_starts_with($path, $rootPath . '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The languages of the products each category page lists, by category id:
     * a product counts for its own category and for as many ancestors as the
     * shop includes subcategories in a list, featured products only when the
     * list shows nothing else. $from = 1 leaves out the category's own
     * products. With $cards a product counts for an ancestor only in a
     * language in which every category from its own up to the subcategory
     * right below that ancestor is shown: that is what the cards of a
     * category list need, as Joomla's category tree leaves out a category in
     * another language together with everything below it. One pass over the
     * products.
     *
     * @param array<int, object> $categories by id, with parent_id
     *
     * @return array<int, array<string, true>>
     */
    private function listedLanguages(array $categories, int $levels, bool $featuredOnly, int $from = 0, bool $cards = false): array
    {
        $listed = [];

        foreach ($this->productRows ?? [] as $product) {
            $catid = (int) ($product->catid ?? 0);
            if (!isset($categories[$catid]) || ($featuredOnly && (int) ($product->featured ?? 0) !== 1)) {
                continue;
            }

            $productLanguage = (string) ($product->language ?? '');
            $productLanguage = $productLanguage === '' ? '*' : $productLanguage;

            $node = $categories[$catid];
            for ($up = 0; $node !== null && $up <= $levels; $up++) {
                if ($up >= $from) {
                    $listed[(int) $node->id][$productLanguage] = true;
                }

                if ($cards) {
                    $nodeLanguage = (string) ($node->language ?? '');

                    if ($nodeLanguage !== '' && $nodeLanguage !== '*') {
                        if ($productLanguage !== '*' && $productLanguage !== $nodeLanguage) {
                            break;
                        }

                        $productLanguage = $nodeLanguage;
                    }
                }

                $node = $categories[(int) $node->parent_id] ?? null;
            }
        }

        return $listed;
    }

    /**
     * The menu item the J2Commerce 6 router addresses the product list of a
     * category by, and the category path it appends to that menu item
     * (Service\Router::preprocess() for view=products&catid=…):
     *
     *   1. a product list menu item of exactly this category
     *      (Router::findProductsMenuByCatid()),
     *   2. else a category list menu item whose category is this category or
     *      one of its ancestors, or which has no category
     *      (Router::findCategoriesMenuForCategory()); the path below that
     *      menu item's category is appended,
     *   3. else the router sets no menu item itself and Joomla's MenuRules
     *      pick one (parent::preprocess()): the product list menu item of the
     *      nearest parent category that has one, the path below that category
     *      is appended (StandardRules::build()). Marked 'fallback'.
     *
     * Within steps 1 and 2 the router takes the first menu item in menu order
     * that is in the page language, else the first one for all languages
     * (Router::pickMenuByLanguage()). It does not prefer a nearer ancestor.
     * In step 3 the nearer category wins whatever the language; among the
     * menu items of one category MenuRules::buildLookup() keeps the first one
     * for all languages unless one in the page language follows, and without
     * the language filter it only sees menu items for all languages.
     * The pick of step 1 always stands. The pick of step 2 stands unless the
     * menu item of step 3 is closer to the page language
     * (Router::preprocess(), "Restore our Itemid"). Null when no step finds a
     * menu item.
     *
     * @param array{products: array<int, object[]>, categories: object[]} $menus as returned by shopMenuItems()
     *
     * @return array{menu: object, suffix: string, rank: int, fallback?: true}|null
     */
    private function categoryDestination(int $catid, ?string $pageLanguage, array $menus): ?array
    {
        $best     = null;
        $bestRank = PHP_INT_MAX;

        foreach ($menus['products'][$catid] ?? [] as $menu) {
            $rank = $this->menuItemLanguageRank($menu, $pageLanguage);

            if ($rank < $bestRank) {
                $best     = ['menu' => $menu, 'suffix' => '', 'rank' => $rank];
                $bestRank = $rank;
            }
        }

        // A menu item of exactly the category stands whatever the language:
        // Router::build() returns its address before anything else, and the
        // menu rules leave it alone on its own page.
        if ($best !== null) {
            return $best;
        }

        $path = $this->categoryPath($catid);

        foreach ($menus['categories'] as $menu) {
            $rank = $this->menuItemLanguageRank($menu, $pageLanguage);

            if ($rank >= $bestRank) {
                continue;
            }

            $root = (int) $menu->rootCategory;

            if ($root === $catid) {
                $suffix = '';
            } elseif ($path === '') {
                continue;
            } elseif ($root <= 1) {
                $suffix = $path;
            } else {
                $rootPath = $this->categoryPath($root);

                if ($rootPath === '' || !str_starts_with($path, $rootPath . '/')) {
                    continue;
                }

                $suffix = substr($path, strlen($rootPath) + 1);
            }

            $best     = ['menu' => $menu, 'suffix' => $suffix, 'rank' => $rank];
            $bestRank = $rank;
        }

        // The router keeps its own pick from step 2 unless the menu
        // item the menu rules pick is closer to the page language
        // (Router::preprocess(), "Restore our Itemid").
        if ($path === '' || ($best !== null && $bestRank === 0)) {
            return $best;
        }

        $own     = $best;
        $best    = null;
        $nearest = '';

        foreach ($menus['products'] as $root => $items) {
            $rootPath = $this->categoryPath((int) $root);

            if ($rootPath === '' || strlen($rootPath) < strlen($nearest) || !str_starts_with($path, $rootPath . '/')) {
                continue;
            }

            $pick = null;

            foreach ($items as $menu) {
                $language = (string) $menu->language;

                if ($language === '' || $language === '*') {
                    $pick ??= $menu;
                } elseif ($pageLanguage !== null && $language === $pageLanguage) {
                    $pick = $menu;
                }
            }

            if ($pick !== null) {
                $nearest = $rootPath;
                $best    = [
                    'menu'     => $pick,
                    'suffix'   => substr($path, strlen($rootPath) + 1),
                    'rank'     => $this->menuItemLanguageRank($pick, $pageLanguage),
                    'fallback' => true,
                ];
            }
        }

        if ($own !== null && ($best === null || $best['rank'] >= $own['rank'])) {
            return $own;
        }

        return $best;
    }

    /**
     * How close a menu item is to the language of a page, as the router ranks
     * it (Router::menuLanguageRank()): 0 for the page language, 1 for all
     * languages. With the language filter on, Joomla's site menu holds no menu
     * item in another language, so such a menu item is never picked
     * (PHP_INT_MAX). Without a page language (language filter off) every menu
     * item ranks 0 and the first one in menu order wins.
     */
    private function menuItemLanguageRank(object $menu, ?string $pageLanguage): int
    {
        if ($pageLanguage === null) {
            return 0;
        }

        $language = (string) $menu->language;

        if ($language === $pageLanguage) {
            return 0;
        }

        return ($language === '' || $language === '*') ? 1 : PHP_INT_MAX;
    }

    /**
     * The published, guest-readable menu items of the shop, within their
     * publication dates, that address
     * category pages, in menu order: product lists of one category, by
     * category id, and category lists, each with the category it is rooted at
     * as rootCategory (1 when it has none). Their stored options fill the
     * cache of menuParams().
     *
     * @return array{products: array<int, object[]>, categories: object[]}
     */
    private function shopMenuItems(): array
    {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([
                $db->quoteName('id'),
                $db->quoteName('link'),
                $db->quoteName('path'),
                $db->quoteName('language'),
                $db->quoteName('home'),
                $db->quoteName('menutype'),
                $db->quoteName('params'),
            ])
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('link') . ' LIKE ' . $db->quote('index.php?option=' . $this->component . '&%'))
            ->whereIn($db->quoteName('access'), $this->guestViewLevels())
            ->order($db->quoteName('lft') . ' ASC');

        // Joomla's site menu leaves out a menu item before its start date and
        // after its end date (SiteMenu::load()), so the router never sees it.
        $this->applyPublicationWindow($query, '');

        $menus = ['products' => [], 'categories' => []];

        foreach ($this->safeLoadObjectList($query) as $row) {
            parse_str((string) parse_url((string) $row->link, PHP_URL_QUERY), $link);

            $view = (string) ($link['view'] ?? '');

            // The options come with the batch, so no menu item costs a query
            // of its own when its page is judged.
            if ($view === 'products' || $view === 'categories') {
                $this->menuParamsCache[(int) $row->id] = new Registry((string) $row->params);
            }

            if ($view === 'products' && (int) ($link['catid'] ?? 0) > 1) {
                $menus['products'][(int) $link['catid']][] = $row;
            } elseif ($view === 'categories') {
                $row->rootCategory     = max(1, (int) ($link['id'] ?? 0));
                $menus['categories'][] = $row;
            }
        }

        return $menus;
    }

    /**
     * The stored options of a menu item (#__menu.params). OSMap's Item does not
     * carry them. Empty when the menu item is unknown.
     */
    private function menuParams(int $menuId): Registry
    {
        if ($menuId <= 0) {
            return new Registry();
        }

        if (isset($this->menuParamsCache[$menuId])) {
            return $this->menuParamsCache[$menuId];
        }

        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $menuId, ParameterType::INTEGER)
            ->setLimit(1);

        try {
            $params = new Registry((string) $db->setQuery($query)->loadResult());
        } catch (\Throwable $e) {
            $this->logQueryError($e);
            $params = new Registry();
        }

        return $this->menuParamsCache[$menuId] = $params;
    }

    /**
     * The com_content categories below $rootCat (1 = every category) that are
     * published and readable by a guest together with all their ancestors, in
     * tree order.
     *
     * @return object[]
     */
    protected function loadCategories(int $rootCat): array
    {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([
                $db->quoteName('c.id'),
                $db->quoteName('c.title'),
                $db->quoteName('c.parent_id'),
                $db->quoteName('c.path'),
                $db->quoteName('c.params'),
                $db->quoteName('c.lft'),
                $db->quoteName('c.rgt'),
                $db->quoteName('c.level'),
                $db->quoteName('c.language'),
                $db->quoteName('c.modified_time'),
            ])
            ->from($db->quoteName('#__categories', 'c'))
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->where($this->categoryVisibilityClause('c'))
            ->order($db->quoteName('c.lft') . ' ASC');

        if ($rootCat > 1) {
            $query->join(
                'INNER',
                $db->quoteName('#__categories', 'r')
                . ' ON ' . $db->quoteName('r.lft') . ' < ' . $db->quoteName('c.lft')
                . ' AND ' . $db->quoteName('r.rgt') . ' > ' . $db->quoteName('c.rgt')
                . ' AND ' . $db->quoteName('r.extension') . ' = ' . $db->quote('com_content')
            )->where($db->quoteName('r.id') . ' = :root')
             ->bind(':root', $rootCat, ParameterType::INTEGER);
        }

        return $this->safeLoadObjectList($query);
    }

    // -------------------------------------------------------------------------
    // Data loading
    // -------------------------------------------------------------------------

    /**
     * Loads publicly visible, published, enabled products. When $catid is given
     * the result covers that category AND its descendants (via the #__categories
     * nested-set lft/rgt bounds), so a menu item pointing at a parent category
     * still lists products that live in its sub-categories.
     *
     * @return object[]
     */
    protected function loadProducts(?int $catid): array
    {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([
                $db->quoteName('a.id'),
                $db->quoteName('a.title'),
                $db->quoteName('a.alias'),
                $db->quoteName('a.modified'),
                $db->quoteName('a.catid'),
                $db->quoteName('a.language'),
                $db->quoteName('a.featured'),
            ])
            ->from($db->quoteName('#__content', 'a'))
            ->join(
                'INNER',
                $db->quoteName($this->productsTable, 'p')
                . ' ON ' . $db->quoteName('p.product_source_id') . ' = ' . $db->quoteName('a.id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
                . ' AND ' . $db->quoteName('p.enabled') . ' = 1'
                . ' AND ' . $db->quoteName('p.visibility') . ' = 1'
            )
            ->where($db->quoteName('a.state') . ' = 1')
            ->whereIn($db->quoteName('a.access'), $this->guestViewLevels())
            ->order($db->quoteName('a.title') . ' ASC');
        $this->applyPublicationWindow($query);
        $this->applyCategoryVisibility($query);

        $this->applyCategorySubtreeFilter($query, $catid);

        return $this->safeLoadObjectList($query);
    }

    /**
     * Category and alias of every product the router can resolve an address
     * segment to: the same rows as Router::getProductIdByAliasInCategory(),
     * which asks for neither the state of the article nor that of the product.
     *
     * @return object[]
     */
    protected function loadRoutedProductAliases(?int $catid): array
    {
        $db    = $this->getDb();
        $query = $this->createDbQuery()
            ->select([$db->quoteName('a.catid'), $db->quoteName('a.alias')])
            ->from($db->quoteName('#__content', 'a'))
            ->join(
                'INNER',
                $db->quoteName($this->productsTable, 'p')
                . ' ON ' . $db->quoteName('p.product_source_id') . ' = ' . $db->quoteName('a.id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
            );

        $this->applyCategorySubtreeFilter($query, $catid);

        return $this->safeLoadObjectList($query);
    }

    /**
     * Restricts a query (whose #__content alias is `a`) to products living in
     * $catid or any of its descendants, using the #__categories nested-set
     * lft/rgt bounds. A null $catid leaves the query unrestricted (whole shop).
     *
     * The :catid placeholder is bound on the outer query on purpose: casting the
     * subquery to string drops any parameters bound on the subquery object.
     */
    private function applyCategorySubtreeFilter(\Joomla\Database\QueryInterface $query, ?int $catid): void
    {
        if ($catid === null) {
            return;
        }

        $db  = $this->getDb();
        $sub = $this->createDbQuery()
            ->select($db->quoteName('c2.id'))
            ->from($db->quoteName('#__categories', 'c1'))
            ->join(
                'INNER',
                $db->quoteName('#__categories', 'c2')
                . ' ON ' . $db->quoteName('c2.lft') . ' >= ' . $db->quoteName('c1.lft')
                . ' AND ' . $db->quoteName('c2.rgt') . ' <= ' . $db->quoteName('c1.rgt')
                . ' AND ' . $db->quoteName('c2.extension') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('c1.id') . ' = :catid');

        $query->where($db->quoteName('a.catid') . ' IN (' . (string) $sub . ')')
              ->bind(':catid', $catid, ParameterType::INTEGER);
    }

    // -------------------------------------------------------------------------
    // Node output
    // -------------------------------------------------------------------------

    /**
     * Emits a sitemap node for a published=-2 hidden menu item.
     *
     * OSMap excludes published=-2 items from its routing cache, so passing
     * 'index.php?Itemid=<id>' produces an empty fullLink and the node is
     * suppressed. Instead, use the menu item's path field directly — it
     * already contains the correct SEF-relative path (e.g. 'shop/my-product')
     * and is always present for published=-2 items created by J2Store.
     * This is the same approach used by printProductNode().
     *
     * The language SEF prefix comes from the child menu item's own language, so
     * a multilingual site produces '/de/shop/my-product' rather than a bare
     * '/shop/my-product' that only resolves via a 301 redirect.
     */
    protected function printMenuPathNode(
        Collector $collector,
        Item $parent,
        Registry $params,
        object $item
    ): void {
        if (empty($item->id)) {
            return;
        }

        // De-duplicate against the direct product query (both mechanisms run).
        $articleId = (int) ($item->article_id ?? 0);
        if ($articleId > 0) {
            if (isset($this->emittedProductIds[$articleId])) {
                return;
            }
            $this->emittedProductIds[$articleId] = true;
        }

        // Build absolute URL from the menu item's SEF path, bypassing OSMap's
        // router (which skips published=-2 items). The prefix is taken from the
        // hidden child's own language (its SEF path carries no language segment);
        // a '*' child is served under the default language when the language
        // filter is on. The default language has no prefix when the filter
        // removes it.
        $prefix = $this->getLanguageSef($this->resolveUrlLanguage($item->language ?? ''));
        $link   = rtrim(Uri::root(), '/') . '/' . $prefix . ltrim($item->path, '/');

        $node = (object) [
            'id'         => $item->id,
            'name'       => $item->title,
            'uid'        => 'j2commerce.product.' . ($articleId > 0 ? $articleId : $item->id),
            'modified'   => $item->modified,
            'browserNav' => $item->browserNav ?? $parent->browserNav,
            'priority'   => $params->get('priority', '0.8'),
            'changefreq' => $params->get('changefreq', 'weekly'),
            'link'       => $link,
            'expandible' => false,
        ];

        $collector->printNode($node);
    }

    /**
     * Builds a product URL from the parent menu item's SEF path + product alias
     * and emits the node. This avoids router dependency — no view=product menu
     * item is required.
     */
    protected function printProductNode(
        Collector $collector,
        Item $parent,
        Registry $params,
        object $product
    ): void {
        // De-duplicate against the hidden-children mechanism (both run).
        $articleId = (int) ($product->id ?? 0);
        if ($articleId > 0) {
            if (isset($this->emittedProductIds[$articleId])) {
                return;
            }
            $this->emittedProductIds[$articleId] = true;
        }

        // Derive the product URL from the parent menu item's SEF path, the
        // category path the shop router inserts, and the alias, e.g. parent path
        // "shop" + subcategory "membership" + alias "my-product" →
        // "https://example.com/de/shop/membership/my-product". A product directly
        // in the menu's category has no category segment.
        //
        // The language SEF prefix comes from the parent menu item (read from
        // #__menu when OSMap's Item carries none), else from the product
        // article's own concrete language. When both are '*' the URL is served
        // under the site default language if the language filter is on, and
        // without a prefix if it is off. The default language has no prefix
        // when the filter removes it, however it was selected.
        // Joomla aliases are guaranteed URL-safe by JFilterOutput::stringURLSafe() — no
        // percent-encoding needed. rawurlencode() would produce %XX sequences that Joomla's
        // SEF router does not expect and cannot resolve.
        $parentLanguage = (string) ($parent->language ?? '');
        if ($parentLanguage === '') {
            $parentLanguage = $this->menuLanguage((int) ($parent->id ?? 0));
        }
        $prefix   = $this->getLanguageSef($this->resolveUrlLanguage($parentLanguage, $product->language ?? ''));
        $basePath = trim(rtrim($parent->path ?? '', '/') . '/' . $this->relativeCategoryPath($product), '/');
        $link     = rtrim(Uri::root(), '/') . '/' . $prefix
                  . ($basePath !== '' ? $basePath . '/' : '') . ltrim($product->alias, '/');

        $node = (object) [
            'id'         => $product->id,
            'name'       => $product->title,
            'uid'        => 'j2commerce.product.' . $product->id,
            'modified'   => $product->modified,
            'browserNav' => $parent->browserNav,
            'priority'   => $params->get('priority', '0.8'),
            'changefreq' => $params->get('changefreq', 'weekly'),
            'link'       => $link,
            'expandible' => false,
        ];

        $collector->printNode($node);
    }
}
