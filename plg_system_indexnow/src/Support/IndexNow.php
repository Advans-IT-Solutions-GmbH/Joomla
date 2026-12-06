<?php
/**
 * @package     IndexNow System Plugin
 * @subpackage  Support
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\IndexNow\Support;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The IndexNow rules without Joomla, so the unit tests can check them without a site or database.
 *
 *  - A submission leaves the site only from the host it reports for: the host of the running site
 *    (Uri::root()) must be the configured host, or, when no host is configured, the site's own host.
 *    The origin of the actual request must be that host too, over https and without another port,
 *    because Uri::root() follows the configured live_site. A copy of the site under another host
 *    (staging, a local copy, a preview) never submits, even with the key and live_site of the live site
 *    from a restored database.
 *  - Only https addresses of exactly that host are reported, and only from a site in the root of the
 *    host, because the key file must be reachable at https://<host>/<key>.txt.
 *  - The key is never shipped: the plugin creates it when its settings are saved and the field is empty,
 *    and writes the key file <key>.txt into the site root.
 *  - The endpoint is a setting. Its default (the shared IndexNow endpoint) lives in the manifest, not in code.
 */
final class IndexNow
{
    /** At most this many URLs per submission (IndexNow protocol). */
    public const MAX_URLS = 10000;

    /** Reasons why nothing is submitted. */
    public const OK               = '';
    public const SKIP_NO_KEY      = 'no_key';
    public const SKIP_NO_ENDPOINT = 'no_endpoint';
    public const SKIP_NO_HOST     = 'no_host';
    public const SKIP_NOT_HTTPS   = 'not_https';
    public const SKIP_NOT_ROOT    = 'not_site_root';
    public const SKIP_OTHER_HOST  = 'other_host';
    public const SKIP_REQUEST     = 'request_other_origin';
    public const SKIP_NO_KEY_FILE = 'no_key_file';
    public const SKIP_NO_URLS     = 'no_urls';

    /** A valid IndexNow key: 8 to 128 characters of a-z, A-Z, 0-9 and the hyphen. */
    public static function isValidKey(string $key): bool
    {
        return (bool) preg_match('~^[A-Za-z0-9-]{8,128}$~D', $key);
    }

    /** A new key: 32 hexadecimal characters from random_bytes(). */
    public static function generateKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** File name of the key file in the site root. */
    public static function keyFileName(string $key): string
    {
        return $key . '.txt';
    }

    /**
     * Only the host, lower case, without scheme, port, path and trailing dot. Empty when the value carries
     * no valid host name (an IP address or a single label such as localhost is not a public host).
     */
    public static function normalizeHost(string $value): string
    {
        $value = strtolower(trim($value));

        if ($value === '') {
            return '';
        }

        if (!preg_match('~^[a-z][a-z0-9+.-]*://~', $value)) {
            $value = 'https://' . $value;
        }

        $host = rtrim((string) parse_url($value, PHP_URL_HOST), '.');

        return preg_match('~^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z][a-z0-9-]{0,61}[a-z0-9]$~', $host)
            ? $host : '';
    }

    /**
     * The endpoint the submission is posted to, or empty when the value is not an https URL with a host and
     * without user information.
     */
    public static function normalizeEndpoint(string $value): string
    {
        $value = trim($value);

        if (!preg_match('~^https://~i', $value) || preg_match('~[\s<>"\'\\\\]~', $value)) {
            return '';
        }

        $parts = parse_url($value);

        if (!\is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || self::normalizeHost((string) $parts['host']) === '') {
            return '';
        }

        return $value;
    }

    /**
     * The host the plugin reports for: the configured host, otherwise the host of the running site.
     */
    public static function reportHost(string $siteRoot, string $configuredHost): string
    {
        return trim($configuredHost) !== '' ? self::normalizeHost($configuredHost) : self::normalizeHost($siteRoot);
    }

    /**
     * May this site submit? Empty means yes, otherwise one of the SKIP_* reasons. The key file is not
     * checked here (keyFileMatches(), it needs the file system).
     *
     * @param  string  $siteRoot        Uri::root() of the running site
     * @param  string  $configuredHost  plugin parameter, empty for the host of the site URL
     * @param  string  $key             plugin parameter
     * @param  string  $endpoint        plugin parameter
     * @param  string  $requestOrigin   scheme, host and port of the actual request (not Uri::root(), which
     *                                  follows live_site), empty outside a web request
     */
    public static function decide(string $siteRoot, string $configuredHost, string $key, string $endpoint, string $requestOrigin): string
    {
        if (!self::isValidKey($key)) {
            return self::SKIP_NO_KEY;
        }

        if (self::normalizeEndpoint($endpoint) === '') {
            return self::SKIP_NO_ENDPOINT;
        }

        $host = self::reportHost($siteRoot, $configuredHost);

        if ($host === '') {
            return self::SKIP_NO_HOST;
        }

        $siteRoot = trim($siteRoot);

        if (stripos($siteRoot, 'https://') !== 0) {
            return self::SKIP_NOT_HTTPS;
        }

        // The key file lives in JPATH_ROOT and is announced as https://<host>/<key>.txt. In a subfolder the
        // two would differ.
        if (trim((string) parse_url($siteRoot, PHP_URL_PATH), '/') !== '' || parse_url($siteRoot, PHP_URL_PORT) !== null) {
            return self::SKIP_NOT_ROOT;
        }

        if (self::normalizeHost($siteRoot) !== $host) {
            return self::SKIP_OTHER_HOST;
        }

        // Uri::root() is the configured live_site when one is set. The request itself must come in over https on
        // exactly this host and the standard port, otherwise a copy that kept live_site would pass.
        $request = strtolower(trim($requestOrigin));
        $port    = parse_url($request, PHP_URL_PORT);

        if (!str_starts_with($request, 'https://') || ($port !== null && $port !== 443)
            || trim((string) parse_url($request, PHP_URL_PATH), '/') !== '' || parse_url($request, PHP_URL_USER) !== null
            || self::normalizeHost($request) !== $host) {
            return self::SKIP_REQUEST;
        }

        return self::OK;
    }

    /** Does the file contain exactly the key (trailing white space allowed)? */
    public static function keyFileMatches(string $siteRootPath, string $key): bool
    {
        if (!self::isValidKey($key)) {
            return false;
        }

        $file = rtrim($siteRootPath, '/\\') . '/' . self::keyFileName($key);

        return !is_link($file) && is_file($file) && trim((string) @file_get_contents($file)) === $key;
    }

    /**
     * Writes the key file, never over anything else: an existing file with exactly the key is kept, any other
     * existing entry of that name (another file such as security.txt, a symbolic link, a directory) is left
     * alone and the result is false. A new file is created exclusively.
     */
    public static function writeKeyFile(string $siteRootPath, string $key): bool
    {
        if (!self::isValidKey($key)) {
            return false;
        }

        if (self::keyFileMatches($siteRootPath, $key)) {
            return true;
        }

        $file = rtrim($siteRootPath, '/\\') . '/' . self::keyFileName($key);

        if (file_exists($file) || is_link($file)) {
            return false;
        }

        $handle = @fopen($file, 'x');

        if ($handle === false) {
            return false;
        }

        $ok = fwrite($handle, $key) === \strlen($key);
        fclose($handle);

        if (!$ok) {
            @unlink($file);
        }

        return $ok && self::keyFileMatches($siteRootPath, $key);
    }

    /**
     * The robots value that applies: the first one that is set, from the most specific level (article or other
     * target) over the menu item to the global configuration. Empty at one level means «inherit», as in core.
     */
    public static function effectiveRobots(string ...$levels): string
    {
        foreach ($levels as $robots) {
            if (trim($robots) !== '') {
                return trim($robots);
            }
        }

        return '';
    }

    /**
     * Views without a record of their own that guests can open, by component. Every other such view is
     * treated as not provable (menuTarget()): a form, a profile or a cart is no public page.
     */
    private const PUBLIC_VIEWS = [
        'com_content'    => ['featured', 'archive', 'categories'],
        'com_contact'    => ['featured', 'categories'],
        'com_j2store'    => ['products'],
        'com_j2commerce' => ['products', 'categories'],
    ];

    /**
     * What a site menu item of type component shows, so its target can be checked on its own:
     *  - article (com_content), contact (com_contact), product (com_j2store, com_j2commerce): one record by id
     *  - category: a category of com_content or com_contact by id (also «categories» with a parent id)
     *  - none: a view without a record of its own that is known to be open to guests (PUBLIC_VIEWS: featured,
     *    archive, the list of all categories, the shop catalogue); the menu item decides
     *  - unknown: any other view or component, with or without a record (id, catid, …). A view without a
     *    record is not public by itself (a form, a profile, a cart), and the public visibility of another
     *    record cannot be established here, so neither is submitted.
     *
     * @return array{kind: string, option: string, id: int}
     */
    public static function menuTarget(string $link): array
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);

        $option = \is_string($q['option'] ?? null) ? $q['option'] : '';
        $view   = \is_string($q['view'] ?? null) ? $q['view'] : '';
        $id     = \is_scalar($q['id'] ?? null) ? (int) $q['id'] : 0;
        $out    = static fn (string $kind, int $id = 0): array => ['kind' => $kind, 'option' => $option, 'id' => $id];

        if (\in_array($option, ['com_content', 'com_contact'], true)) {
            if ($view === 'categories') {
                // All categories from the root: core lists only what the visitor may see.
                return $id > 1 ? $out('category', $id) : $out('none');
            }

            if ($view === 'category') {
                return $id > 0 ? $out('category', $id) : $out('unknown');
            }

            if (($option === 'com_content' && $view === 'article') || ($option === 'com_contact' && $view === 'contact')) {
                return $id > 0 ? $out($option === 'com_content' ? 'article' : 'contact', $id) : $out('unknown');
            }
        }

        if (($option === 'com_j2store' && ($view === 'product' || ($view === 'products' && ($q['task'] ?? '') === 'view')))
            || ($option === 'com_j2commerce' && $view === 'product')) {
            return $id > 0 ? $out('product', $id) : $out('unknown');
        }

        // Any other parameter naming a record: not provable here.
        foreach (array_keys($q) as $name) {
            if (!\in_array($name, ['option', 'view', 'layout', 'task', 'Itemid', 'lang'], true)) {
                return $out('unknown');
            }
        }

        return \in_array($view, self::PUBLIC_VIEWS[$option] ?? [], true) ? $out('none') : $out('unknown');
    }

    /**
     * May an article be reported while the menu item chosen for it is the active menu item of the request?
     *
     * Core's menu rules keep a supplied Itemid, unless it is the active menu item: then they look the route
     * up again among the menu items the user who saves may see, and a more specific one replaces it. So in
     * that case the article is reported only when every published menu item that shows exactly this article
     * or one of its categories is public and may be indexed, whichever of them the router takes.
     *
     * @param  int[]  $categoryIds  the category of the article and its parents
     * @param  array<int, array{id: int, link: string, public: bool, robots: string, language: string}>  $items
     *         the published menu items of com_content, of every access level
     */
    public static function articleRouteIsPublic(int $articleId, array $categoryIds, array $items, string $articleRobots, string $globalRobots): bool
    {
        foreach ($items as $item) {
            $target = self::menuTarget((string) ($item['link'] ?? ''));

            if ($target['option'] !== 'com_content'
                || !(($target['kind'] === 'article' && $target['id'] === $articleId)
                    || ($target['kind'] === 'category' && \in_array($target['id'], $categoryIds, true)))) {
                continue;
            }

            if (empty($item['public']) || !self::mayIndex(self::effectiveRobots($articleRobots, (string) ($item['robots'] ?? ''), $globalRobots))) {
                return false;
            }
        }

        return true;
    }

    /** May a page with this robots value be indexed? */
    public static function mayIndex(string $robots): bool
    {
        return !preg_match('~\bnoindex\b~i', $robots);
    }

    /**
     * The URLs that may be reported: https, exactly the host, without fragment, without duplicates, at most
     * MAX_URLS. Everything else is dropped.
     *
     * @param  string[]  $urls
     *
     * @return string[]
     */
    public static function filterUrls(array $urls, string $host): array
    {
        $host = self::normalizeHost($host);
        $out  = [];

        foreach ($urls as $url) {
            $url = trim(explode('#', (string) $url, 2)[0]);

            if ($host === '' || !preg_match('~^https://~i', $url) || preg_match('~[\s<>"\']~', $url)
                || strtolower((string) parse_url($url, PHP_URL_HOST)) !== $host || parse_url($url, PHP_URL_PORT) !== null
                || parse_url($url, PHP_URL_USER) !== null) {
                continue;
            }

            $out[$url] = true;

            if (\count($out) >= self::MAX_URLS) {
                break;
            }
        }

        return array_keys($out);
    }

    /**
     * Absolute URL on the host from a site path (Route::link(), relative). The base path of the installation
     * stays, it is part of the address. Empty for a path that does not start with a slash or leads to the
     * administrator.
     */
    public static function absoluteUrl(string $path, string $host): string
    {
        $host = self::normalizeHost($host);
        $path = trim($path);

        if ($host === '' || $path === '' || $path[0] !== '/' || str_starts_with($path, '//')
            || preg_match('~(^|/)administrator(/|$)~', (string) parse_url($path, PHP_URL_PATH))) {
            return '';
        }

        return 'https://' . $host . $path;
    }

    /**
     * Body of the submission (JSON for the POST to the endpoint).
     *
     * @param  string[]  $urls
     */
    public static function payload(string $host, string $key, array $urls): array
    {
        $host = self::normalizeHost($host);

        return [
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => 'https://' . $host . '/' . self::keyFileName($key),
            'urlList'     => array_values($urls),
        ];
    }

    /**
     * Is an article or menu item public and indexable now? Published (1), access «Public» (1), publish up
     * not in the future, not expired, robots without noindex. Dates in database format (UTC).
     */
    public static function isPublicNow(int $state, int $access, ?string $publishUp, ?string $publishDown, string $robots, \DateTimeImmutable $now): bool
    {
        if ($state !== 1 || $access !== 1 || !self::mayIndex($robots)) {
            return false;
        }

        $utc = new \DateTimeZone('UTC');

        foreach ([[$publishUp, true], [$publishDown, false]] as [$value, $isUp]) {
            $value = trim((string) $value);

            if ($value === '' || str_starts_with($value, '0000-00-00')) {
                continue;
            }

            try {
                $date = new \DateTimeImmutable($value, $utc);
            } catch (\Exception $e) {
                return false;
            }

            if ($isUp ? $date > $now : $date <= $now) {
                return false;
            }
        }

        return true;
    }

    /**
     * Site links of the shop products that belong to the given articles, by shop. J2Store and J2Commerce 4
     * route a product through com_j2store, J2Commerce 6 through com_j2commerce.
     *
     * @param  string  $option     com_j2store or com_j2commerce
     * @param  int     $productId  id of the product row
     */
    public static function productLink(string $option, int $productId): string
    {
        if ($productId <= 0) {
            return '';
        }

        return match ($option) {
            'com_j2store'    => 'index.php?option=com_j2store&view=products&task=view&id=' . $productId,
            'com_j2commerce' => 'index.php?option=com_j2commerce&view=product&id=' . $productId,
            default          => '',
        };
    }

    /** Did the endpoint accept the submission? HTTP 200 and 202 (IndexNow protocol), nothing else. */
    public static function isAccepted(int $status): bool
    {
        return \in_array($status, [200, 202], true);
    }

    /**
     * The robots value a shop product page takes from its article, as the most specific level before the menu
     * item and the global configuration. J2Commerce 6 (com_j2commerce) renders a product page with the robots
     * value of its menu item only, so the article's value must not decide there. For J2Store (com_j2store)
     * the article's value stays the most specific level.
     */
    public static function productRobots(string $option, string $articleRobots): string
    {
        return $option === 'com_j2commerce' ? '' : trim($articleRobots);
    }

    /**
     * What a menu item of a shop is for the route of one product:
     *  - product: the menu item of exactly this product
     *  - listing: a catalogue list the shop router routes products through (products; for J2Commerce 6 also
     *    categories)
     *  - other: anything else (cart, checkout, account, another product, another component)
     */
    public static function shopMenuKind(string $option, string $link, int $productId): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);

        if (!\in_array($option, ['com_j2store', 'com_j2commerce'], true) || ($q['option'] ?? '') !== $option) {
            return 'other';
        }

        $target = self::menuTarget($link);

        if ($target['kind'] === 'product') {
            return $productId > 0 && $target['id'] === $productId ? 'product' : 'other';
        }

        $view = \is_string($q['view'] ?? null) ? $q['view'] : '';

        if ($view === 'products' && !isset($q['task']) && !isset($q['id'])) {
            return 'listing';
        }

        return $option === 'com_j2commerce' && $view === 'categories' ? 'listing' : 'other';
    }

    /**
     * The menu item a shop product is reported through, or null when the product is not reported.
     *
     * The shop routers choose the menu item themselves, among the items the user who saves may see, and
     * override an Itemid that does not fit: the item of exactly this product first, otherwise a catalogue
     * list. So the product is reported only when every item of the deciding group is public and may be
     * indexed, whichever of them the router takes: the items of exactly this product when there are any,
     * otherwise all catalogue lists of the shop. Without any such item nothing is reported, because the route
     * of the product cannot be established.
     *
     * @param  array<int, array{id: int, link: string, public: bool, robots: string, language: string}>  $items
     *         the published menu items of the shop component, of every access level, in menu order
     * @param  string  $articleRobots  robots value of the product's article (see productRobots())
     * @param  string  $language       language of the article: an item of this language is preferred, then
     *                                 one for all languages
     */
    public static function productMenuItem(string $option, int $productId, array $items, string $articleRobots, string $globalRobots, string $language): ?int
    {
        $groups = ['product' => [], 'listing' => []];

        foreach ($items as $item) {
            $kind = self::shopMenuKind($option, (string) ($item['link'] ?? ''), $productId);

            if (isset($groups[$kind])) {
                $groups[$kind][] = $item;
            }
        }

        $deciding = $groups['product'] !== [] ? $groups['product'] : $groups['listing'];
        $best     = null;
        $bestRank = PHP_INT_MAX;

        foreach ($deciding as $item) {
            $robots = self::effectiveRobots(self::productRobots($option, $articleRobots), (string) ($item['robots'] ?? ''), $globalRobots);

            if (empty($item['public']) || !self::mayIndex($robots)) {
                return null;
            }

            $itemLanguage = (string) ($item['language'] ?? '*');
            $rank         = $itemLanguage === $language ? 0 : (\in_array($itemLanguage, ['*', ''], true) ? 1 : 2);

            if ($rank < $bestRank) {
                $best     = (int) $item['id'];
                $bestRank = $rank;
            }
        }

        return $best;
    }
}
