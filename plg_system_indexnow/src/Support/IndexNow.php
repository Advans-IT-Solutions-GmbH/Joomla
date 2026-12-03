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
 *    A copy of the site under another host (staging, a local copy, a preview) never submits, even with
 *    the key of the live site from a restored database.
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
     */
    public static function decide(string $siteRoot, string $configuredHost, string $key, string $endpoint): string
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

        return self::OK;
    }

    /** Does the file contain exactly the key (trailing white space allowed)? */
    public static function keyFileMatches(string $siteRootPath, string $key): bool
    {
        if (!self::isValidKey($key)) {
            return false;
        }

        $file = rtrim($siteRootPath, '/\\') . '/' . self::keyFileName($key);

        return is_file($file) && trim((string) @file_get_contents($file)) === $key;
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
        if ($state !== 1 || $access !== 1 || preg_match('~\bnoindex\b~i', $robots)) {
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
}
