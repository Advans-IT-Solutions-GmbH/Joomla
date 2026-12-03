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

    /** URLs already submitted in this request. */
    private array $sent = [];

    private bool $logReady = false;

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentAfterSave'    => 'onContentAfterSave',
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
     * The plugin's own settings are being saved: a missing or invalid key is replaced by a new one. The old
     * key file is removed when the key changes.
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
            $key = Rules::generateKey();
            $params->set('key', $key);
            $table->params = $params->toString();
        }

        $old = trim((string) $this->params->get('key', ''));

        if ($old !== $key && Rules::keyFileMatches(JPATH_ROOT, $old)) {
            @unlink(JPATH_ROOT . '/' . Rules::keyFileName($old));
        }
    }

    /** After the plugin's own settings are saved: key file in the site root. */
    public function onExtensionAfterSave(Event $event): void
    {
        $table = $this->arg($event, 'subject', 1) ?? $this->arg($event, 'table', 1);

        if (!$this->isOwnRow($table)) {
            return;
        }

        $key = trim((string) (new Registry((string) $table->params))->get('key', ''));

        if (!Rules::isValidKey($key) || Rules::keyFileMatches(JPATH_ROOT, $key)) {
            return;
        }

        if (@file_put_contents(JPATH_ROOT . '/' . Rules::keyFileName($key), $key) === false) {
            $this->getApplication()->enqueueMessage($this->getApplication()->getLanguage()->_('PLG_SYSTEM_INDEXNOW_KEYFILE_FAILED'), 'warning');
            $this->log('key file not written', Log::WARNING);
        }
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
     * URLs of public articles and, if enabled, of their shop products.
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
            $public[] = (int) $row->id;
            $link     = 'index.php?option=com_content&view=article&id=' . (int) $row->id . '&catid=' . (int) $row->catid
                . ($row->language !== '*' && $row->language !== '' ? '&lang=' . rawurlencode((string) $row->language) : '');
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
     * Site links of the enabled products of J2Store or J2Commerce whose source is one of the articles. A
     * shop that is not installed or not enabled is skipped, so there is no hard dependency.
     *
     * @param  int[]  $articleIds  ids of articles that are public now
     *
     * @return string[]
     */
    private function productLinks(array $articleIds): array
    {
        $db    = $this->getDatabase();
        $links = [];

        foreach (self::SHOPS as $option => $shop) {
            if (!ComponentHelper::isEnabled($option)) {
                continue;
            }

            $query = $this->query()
                ->select($db->quoteName($shop['id'], 'id'))
                ->from($db->quoteName($shop['table']))
                ->where($db->quoteName('product_source') . ' = ' . $db->quote('com_content'))
                ->where($db->quoteName('enabled') . ' = 1')
                ->whereIn($db->quoteName('product_source_id'), $articleIds, ParameterType::INTEGER);

            try {
                $ids = $db->setQuery($query)->loadColumn();
            } catch (\Throwable $e) {
                // A shop component without its products table: nothing to report for it.
                $this->log('products of ' . $option . ' not readable: ' . \get_class($e), Log::WARNING);

                continue;
            }

            foreach ($ids as $id) {
                $links[] = Rules::productLink($option, (int) $id);
            }
        }

        return array_values(array_filter($links));
    }

    /**
     * Articles that are public and indexable now, including their category and its parents (published,
     * access «Public»).
     *
     * @param  int[]  $ids
     *
     * @return object[]  rows with id, catid, language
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
            $robots = (string) (new Registry((string) $row->metadata))->get('robots', '');

            if (Rules::isPublicNow((int) $row->state, (int) $row->access, $row->publish_up, $row->publish_down, $robots, $now)
                && $this->categoryPublic((int) $row->catid)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** Category and all its parents published and with access «Public»? A missing category: no. */
    private function categoryPublic(int $catid): bool
    {
        if ($catid <= 0) {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $this->query()
            ->select($db->quoteName(['c.published', 'c.access']))
            ->from($db->quoteName('#__categories', 'c'))
            ->join('INNER', $db->quoteName('#__categories', 't'), $db->quoteName('t.lft') . ' BETWEEN ' . $db->quoteName('c.lft') . ' AND ' . $db->quoteName('c.rgt'))
            ->where($db->quoteName('t.id') . ' = :catid')
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('c.level') . ' > 0')
            ->bind(':catid', $catid, ParameterType::INTEGER);
        $rows = $db->setQuery($query)->loadObjectList();

        if ($rows === []) {
            return false;
        }

        foreach ($rows as $row) {
            if ((int) $row->published !== 1 || (int) $row->access !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is the target of a menu item public? An article must be public itself (publicArticles()), a category
     * including its parents (categoryPublic()). Other targets have no publication state of their own, there
     * the menu item decides.
     */
    private function menuTargetPublic(string $link): bool
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);

        if (($q['option'] ?? '') !== 'com_content') {
            return true;
        }

        $id = (int) ($q['id'] ?? 0);

        return match ($q['view'] ?? '') {
            'article'  => $this->publicArticles([$id]) !== [],
            'category' => $this->categoryPublic($id),
            default    => true,
        };
    }

    /**
     * URLs of public site menu items (components only, no URL, separator or heading items).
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
            $robots = (string) (new Registry((string) $row->params))->get('robots', '');

            if ((int) $row->client_id !== 0 || $row->type !== 'component'
                || !Rules::isPublicNow((int) $row->published, (int) $row->access, $row->publish_up, $row->publish_down, $robots, $now)
                || !$this->menuTargetPublic((string) $row->link)) {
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
        $reason   = Rules::decide(Uri::root(), (string) $this->params->get('host', ''), $key, $endpoint);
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
            $response = HttpFactory::getHttp()->post($endpoint, (string) $json, ['Content-Type' => 'application/json; charset=utf-8'], 5);
            $code     = (int) $response->getStatusCode();
        } catch (\Throwable $e) {
            $code = 0;
        }

        $ok   = \in_array($code, [200, 202], true);
        $lang = $this->getApplication()->getLanguage();
        $this->log(($ok ? 'sent' : 'failed') . ': HTTP ' . $code . ', ' . implode(' ', $urls), $ok ? Log::INFO : Log::WARNING);

        if ($this->getApplication()->isClient('administrator')) {
            $this->getApplication()->enqueueMessage(
                $ok ? \sprintf($lang->_('PLG_SYSTEM_INDEXNOW_SENT'), \count($urls)) : \sprintf($lang->_('PLG_SYSTEM_INDEXNOW_FAILED'), $code),
                $ok ? 'info' : 'warning'
            );
        }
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
