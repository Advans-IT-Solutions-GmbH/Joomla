<?php
/**
 * @package     Appointments Component
 * @subpackage  Administrator
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * The origin of a booking (campaign attribution): how the visitor reached the site and the
 * booking page, kept in the Joomla session while they browse and stored with the booking.
 *
 * The session state holds the first landing (time, path and query, address), the number of
 * page views, the last page and two touches. A touch is a page view that carries a campaign
 * parameter of {@see self::PARAMETERS} or arrives from another host: the first touch is kept,
 * the last touch is replaced only by a touch with other parameters or by an arrival from another
 * external host, never by internal navigation (also with the same parameters), a direct visit or a
 * reload of the same touch. A touch keeps a referrer host only when it came from another site.
 *
 * The record of a booking ({@see self::record()}) adds what the submit itself tells: the
 * booking page, the address, Accept-Language and the User-Agent with the device class, browser
 * family and operating system derived from it. It is stored as JSON in the encrypted column
 * `attribution` of the booking ({@see BookingData::COLUMNS}) and erased with the other personal
 * fields ({@see Anonymiser::ERASED_FIELDS}).
 *
 * Every value is text without control or format characters, valid UTF-8, at most
 * {@see self::MAX_LENGTH} characters. Parameter names come from a fixed list, URLs lose their
 * fragment, a user name and password before the host, and every query parameter that may carry a
 * credential by its name (a token, a signature, a code, a Joomla form token) or by its value (a
 * JSON Web Token or another opaque token, {@see self::tokenLike()}). Output is plain text: pages
 * and mails escape it.
 *
 * Pure: no database and no Joomla runtime, so it is tested on its own.
 *
 * @since  1.6.0
 */
final class Attribution
{
    public const VERSION = 1;

    /** The longest stored value, in characters. */
    public const MAX_LENGTH = 2048;

    /** What the statistics keep instead of a value that looks like an e-mail address or a telephone number. */
    public const REDACTED = '(redacted)';

    /**
     * An e-mail address (also the full-width and the small form of the «@») or a telephone number in
     * the checking copy of a campaign value ({@see self::personalText()}): nine digits or other
     * numerals of any script, with at most two characters that are neither letters nor numerals
     * between two of them (hyphens, dots, slashes, brackets, a plus sign, any dash). Spaces are no
     * longer in the checking copy. Nine are enough to find a longer number too, and the pattern
     * then never has to follow a run of thousands of digits to its end.
     */
    private const PERSONAL = '/[@\x{FE6B}\x{FF20}]|\p{N}(?:[^\p{L}\p{N}]{0,2}\p{N}){8}/u';

    /** One character of valid UTF-8, as bytes: everything else is dropped before a value is checked ({@see self::bare()}). */
    private const UTF8_CHARACTER = '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/';

    /**
     * The notations {@see self::decodeStep()} opens. In a layer that is still encoded they stand for
     * one character each and are no digits of the value: «%32%30%32%36» is the year 2026, not eight
     * digits. {@see self::personal()} reads each of them as one letter there and sees what they
     * stand for in the next layer.
     */
    private const ESCAPES = '/(?:%u|\\\\u)[0-9a-f]{4}|\\\\u\{0*[0-9a-f]{1,6}\}|\\\\x[0-9a-f]{2}|%[0-9a-f]{2}|&#(?:x[0-9a-f]+|[0-9]+);?/i';

    /**
     * A character that shows nothing and can therefore stand between the characters of an address,
     * a number or a notation: control and format characters, unassigned and private code points,
     * every combining mark (among them the variation selectors and the combining grapheme joiner)
     * and the fillers that count as letters.
     */
    private const INVISIBLE = '[\p{C}\p{M}\x{115F}\x{1160}\x{3164}\x{FFA0}]';

    /** How many layers of encoding {@see self::personal()} opens before it gives up and reports personal data. */
    private const DECODE_ROUNDS = 5;

    /** The kinds of notation {@see self::decodeStep()} opens. */
    private const DECODE_STEPS = 4;

    /** How many texts {@see self::personalLayers()} reaches from one value before it gives up and reports personal data. */
    private const DECODE_TEXTS = 64;

    /** The longest campaign value of the non-personal aggregate, in characters. */
    public const AGGREGATE_LENGTH = 100;

    /** Where the state lives in the Joomla session. */
    public const SESSION_KEY = 'com_appointments.attribution';

    public const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id'];

    public const CLICK_IDS = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'li_fat_id', 'ttclid', 'twclid', 'mc_cid', 'mc_eid'];

    /** Every query parameter that is kept, in this order. */
    public const PARAMETERS = [...self::UTM, ...self::CLICK_IDS];

    private const MAX_VIEWS = 1000000;

    /**
     * The budget of a whole record as JSON, in bytes: {@see self::record()} keeps every record
     * within it ({@see self::fit()}) and {@see self::decode()} reads nothing larger. About 50 text
     * values of {@see self::FIT_LENGTH} characters of up to four bytes each fit.
     */
    public const MAX_RECORD_BYTES = 65536;

    /** The length every text value of a record over budget is cut to, in characters. */
    public const FIT_LENGTH = 256;

    /** Query parameters that are never stored with a URL. */
    private const SECRET = '/token|signature|secret|passw|pwd|key|auth|session|sid|code|nonce|hash|otp|ticket|mail|jwt|bearer|credential|activat|invit|reset|verif|confirm|magic|\Asig\z|_sig\z/i';

    /** The shortest query value that is checked for a token by its value ({@see self::tokenLike()}). */
    private const TOKEN_LENGTH = 32;

    /** The shortest run between separators that makes such a value a token when it mixes letters and digits. */
    private const TOKEN_RUN = 12;

    private const TOUCH_FIELDS =['time_utc', 'landing_url', 'referrer', 'referrer_host'];

    /**
     * Text without control or format characters (also bidirectional overrides; a tab or line break is a space), valid UTF-8,
     * trimmed and cut to $max characters; anything that is no text is ''.
     */
    public static function clean(mixed $value, int $max = self::MAX_LENGTH): string
    {
        if (!\is_string($value) && !\is_int($value)) {
            return '';
        }

        $value = (string) $value;

        if (preg_match('//u', $value) !== 1) {
            return '';
        }

        // A tab or a line break separates like a space, also the digits after a character reference
        // from the reference: it becomes a space and is not closed up.
        $value = (string) preg_replace('/[\t\n\x0B\f\r\x{85}\p{Zl}\p{Zp}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $value));

        return mb_substr($value, 0, $max);
    }

    /**
     * The campaign parameters of a query, by their names in lower case, in the order of
     * {@see self::PARAMETERS}. Empty values and values that are no text are left out. A value longer
     * than {@see self::MAX_LENGTH} is checked whole before it is cut: with an e-mail address or a
     * telephone number in it ({@see self::personal()}) it is stored as {@see self::REDACTED}, so the
     * cut never keeps the start of one.
     *
     * @param   array<mixed>  $query
     *
     * @return  array<string, string>
     */
    public static function parameters(array $query): array
    {
        $found = [];

        foreach ($query as $name => $value) {
            $name = strtolower((string) $name);

            if (\in_array($name, self::PARAMETERS, true) && !isset($found[$name])) {
                $value = self::cut(self::clean($value, PHP_INT_MAX), self::MAX_LENGTH);

                if ($value !== '') {
                    $found[$name] = $value;
                }
            }
        }

        $ordered = [];

        foreach (self::PARAMETERS as $name) {
            if (isset($found[$name])) {
                $ordered[$name] = $found[$name];
            }
        }

        return $ordered;
    }

    /**
     * A URL as stored: without fragment, without user name and password before the host, and
     * without any query parameter that may carry a credential (by its name, or by a value that
     * looks like a token), otherwise as it was sent. `$pathOnly` keeps path and query only (a URL
     * of the site itself). A URL too long to be kept whole is checked whole before it is cut, like a
     * campaign value ({@see self::cut()}).
     */
    public static function url(mixed $url, bool $pathOnly = false): string
    {
        $url = self::cut(self::clean($url, PHP_INT_MAX), 8192);

        if ($url === self::REDACTED) {
            return $url;
        }

        if ($url === '') {
            return '';
        }

        $url = explode('#', $url, 2)[0];
        $parts = explode('?', $url, 2);
        // A user name and password before the host («https://user:secret@host/», also scheme-relative
        // «//user:secret@host/») are never kept, up to the last «@» of the authority, so an
        // unencoded «@» in the password goes too.
        $base = preg_replace('#\A((?:[a-z][a-z0-9+.-]*:)?//)[^/?]*@#i', '$1', $parts[0]) ?? '';

        if ($pathOnly && preg_match('#\A(?:[a-z][a-z0-9+.-]*:)?//[^/?]*#i', $base, $origin) === 1) {
            $base = substr($base, \strlen($origin[0]));
            $base = $base === '' ? '/' : $base;
        }

        $kept = [];

        foreach (explode('&', $parts[1] ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_map(static fn (string $part): string => rawurldecode(str_replace('+', ' ', $part)), explode('=', $pair, 2) + [1 => '']);

            if (preg_match(self::SECRET, $name) === 1 || preg_match('/\A[a-f0-9]{32}\z/i', $name) === 1
                || (!\in_array(strtolower($name), self::PARAMETERS, true) && self::tokenLike($value))) {
                continue;
            }

            $kept[] = $pair;
        }

        return self::cut(self::clean($base . ($kept === [] ? '' : '?' . implode('&', $kept)), PHP_INT_MAX), self::MAX_LENGTH);
    }

    /**
     * A cleaned text cut to $max characters. A longer text is checked whole first: one that carries
     * an e-mail address or a telephone number, also encoded ({@see self::personal()}), becomes
     * {@see self::REDACTED}, because the cut could keep the start of the address or number, which
     * the later check of the cut text no longer recognises.
     */
    private static function cut(string $value, int $max): string
    {
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return self::personal($value) ? self::REDACTED : mb_substr($value, 0, $max);
    }

    /**
     * Whether a query value looks like a credential whatever its parameter is called: a JSON Web
     * Token, or an opaque string of at least {@see self::TOKEN_LENGTH} characters without spaces
     * (a reset or invitation token, a signed link, a session ID, a UUID) in which a run of at
     * least {@see self::TOKEN_RUN} characters between the separators «-», «_», «.» and «~» mixes
     * letters and digits. Readable values such as «spring-2026-linkedin-retargeting-switzerland»
     * keep letters and digits in separate words and stay. The campaign parameters and click IDs
     * (self::PARAMETERS) are not checked: a click ID is such a string by design.
     */
    private static function tokenLike(string $value): bool
    {
        if (preg_match('/\AeyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/', $value) === 1) {
            return true;
        }

        if (\strlen($value) < self::TOKEN_LENGTH || preg_match('#\A[A-Za-z0-9_.~+/=-]+\z#', $value) !== 1) {
            return false;
        }

        foreach (preg_split('/[-_.~]+/', $value) ?: [] as $run) {
            if (\strlen($run) >= self::TOKEN_RUN && preg_match('/[A-Za-z]/', $run) === 1 && preg_match('/[0-9]/', $run) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The host of a URL in lower case, '' for none. The URL is read whole, and a host longer than
     * 255 characters is checked whole before it is cut ({@see self::cut()}).
     */
    public static function host(mixed $url): string
    {
        $host = parse_url(self::clean($url, PHP_INT_MAX), PHP_URL_HOST);

        return \is_string($host) ? self::cut(self::clean(strtolower($host), PHP_INT_MAX), 255) : '';
    }

    /** Whether $referrer is on another host than the site ($siteHost); «www.» is the same site. */
    public static function external(string $referrer, string $siteHost): bool
    {
        $host = self::host($referrer);
        $site = strtolower(trim($siteHost));
        $strip = static fn (string $name): string => str_starts_with($name, 'www.') ? substr($name, 4) : $name;

        return $host !== '' && $strip($host) !== $strip((string) preg_replace('/:\d+\z/', '', $site));
    }

    /**
     * The session state after one page view.
     *
     * @param   array<string, mixed>|null  $state    The state so far, null at the first page view.
     * @param   array<string, mixed>       $request  `uri` (path and query), `referrer` (the Referer header),
     *                                               `host` (the site's host), `query` (the query parameters)
     *                                               and `ip` (the visitor's address).
     *
     * @return  array<string, mixed>
     */
    public static function visit(?array $state, array $request, \DateTimeImmutable $now): array
    {
        $time = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $uri = self::url($request['uri'] ?? '', true);
        $state = self::state($state);

        if ($state['first_seen_utc'] === '') {
            $state['first_seen_utc'] = $time;
            $state['landing_url'] = $uri;
            $state['landing_ip'] = self::ip($request['ip'] ?? '');
        }

        $state['views'] = min(self::MAX_VIEWS, $state['views'] + 1);
        $state['page_url'] = $uri;
        $referrer = \is_string($request['referrer'] ?? null) ? $request['referrer'] : '';
        $parameters = self::parameters(\is_array($request['query'] ?? null) ? $request['query'] : []);
        $external = self::external($referrer, \is_string($request['host'] ?? null) ? $request['host'] : '');

        if ($parameters === [] && !$external) {
            return $state;
        }

        // The referrer host of a touch is another site's only: a campaign link inside the site keeps none.
        $touch = ['time_utc' => $time, 'landing_url' => $uri, 'referrer' => self::url($referrer),
            'referrer_host' => $external ? self::host($referrer) : '', 'parameters' => $parameters];
        $state['first_touch'] ??= $touch;
        $last = $state['last_touch'];

        // A reload of the same arrival and an internal link that carries the same parameters keep it;
        // other parameters, or an arrival from another external host, replace it.
        if ($last === null || $last['parameters'] !== $touch['parameters'] || ($external && $last['referrer_host'] !== $touch['referrer_host'])) {
            $state['last_touch'] = $touch;
        }

        return $state;
    }

    /**
     * The record stored with a booking: the session state (null without one) and the submit.
     *
     * @param   array<string, mixed>  $submit  `user_agent`, `accept_language`, `ip`, `referrer` and `host` of the submit.
     *
     * @return  array<string, mixed>
     */
    public static function record(?array $state, array $submit, \DateTimeImmutable $now): array
    {
        $state = self::state($state);
        $referrer = \is_string($submit['referrer'] ?? null) ? $submit['referrer'] : '';
        // The page the form was sent from (its Referer on the site itself), else the last page of the
        // session: another tab may have opened a page after the booking form.
        $page = $referrer !== '' && self::host($referrer) !== '' && !self::external($referrer, \is_string($submit['host'] ?? null) ? $submit['host'] : '')
            ? self::url($referrer, true) : $state['page_url'];

        $agent = self::clean($submit['user_agent'] ?? '');

        return self::fit([
            'version' => self::VERSION,
            'first_seen_utc' => $state['first_seen_utc'],
            'landing_url' => $state['landing_url'],
            'landing_ip' => $state['landing_ip'],
            'first_touch' => $state['first_touch'],
            'last_touch' => $state['last_touch'],
            'page_views' => $state['views'],
            'booking_page_url' => $page,
            'booking_ip' => self::ip($submit['ip'] ?? ''),
            'accept_language' => self::clean($submit['accept_language'] ?? '', 512),
            'user_agent' => $agent,
        ] + self::client($agent));
    }

    /**
     * The record within {@see self::MAX_RECORD_BYTES} of JSON: an ordinary record is unchanged;
     * a larger one (only crafted values reach that) keeps the first {@see self::FIT_LENGTH}
     * characters of each text, or {@see self::REDACTED} for a longer text with an e-mail address or
     * a telephone number in it, so it always fits. Readers of many bookings then never hold
     * more than this per row.
     *
     * @param   array<string, mixed>  $record
     *
     * @return  array<string, mixed>
     */
    private static function fit(array $record): array
    {
        if (\strlen(self::encode($record)) <= self::MAX_RECORD_BYTES) {
            return $record;
        }

        // Every text is checked whole before it is cut: cutting must not leave the start of an e-mail
        // address or a telephone number that the full value would have redacted (cut()). That holds
        // for the campaign parameters and for the landing page and the referrer alike.
        array_walk_recursive($record, static function (mixed &$value): void {
            if (\is_string($value)) {
                $value = self::cut(self::clean($value, PHP_INT_MAX), self::FIT_LENGTH);
            }
        });

        return $record;
    }

    /**
     * Device class (desktop, mobile, tablet, bot, unknown), browser family and operating system
     * of a User-Agent. A heuristic: an iPad that presents itself as a Mac counts as a desktop.
     *
     * @return  array{device: string, browser: string, os: string}
     */
    public static function client(mixed $agent): array
    {
        $agent = self::clean($agent);

        if ($agent === '') {
            return ['device' => 'unknown', 'browser' => '', 'os' => ''];
        }

        $match = static fn (string $pattern): bool => preg_match($pattern, $agent) === 1;

        $device = match (true) {
            $match('/bot\b|crawl|spider|slurp|headless|lighthouse|preview/i') => 'bot',
            $match('/iPad|Tablet|Kindle|Silk|PlayBook/i'), $match('/Android/i') && !$match('/Mobile/i') => 'tablet',
            $match('/Mobi|iPhone|iPod|Windows Phone|BlackBerry|Opera Mini/i') => 'mobile',
            default => 'desktop',
        };

        $browser = match (true) {
            $device === 'bot' => 'Other',
            $match('/Edg(e|A|iOS)?\//') => 'Edge',
            $match('/OPR\/|Opera/') => 'Opera',
            $match('/SamsungBrowser\//') => 'Samsung Internet',
            $match('/Firefox\/|FxiOS\//') => 'Firefox',
            $match('/Chrome\/|CriOS\//') && !$match('/Chromium\//') => 'Chrome',
            $match('/Chromium\//') => 'Chromium',
            $match('/Safari\//') && $match('/Version\//') => 'Safari',
            $match('/MSIE |Trident\//') => 'Internet Explorer',
            default => 'Other',
        };

        $os = match (true) {
            $device === 'bot' => 'Other',
            $match('/Windows NT|Windows Phone/') => 'Windows',
            $match('/iPhone|iPod/') => 'iOS',
            $match('/iPad/') => 'iPadOS',
            $match('/CrOS/') => 'ChromeOS',
            $match('/Android/') => 'Android',
            $match('/Mac OS X|Macintosh/') => 'macOS',
            $match('/Linux|X11/') => 'Linux',
            default => 'Other',
        };

        return ['device' => $device, 'browser' => $browser, 'os' => $os];
    }

    /** @param  array<string, mixed>  $record */
    public static function encode(array $record): string
    {
        return json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * A stored record, cleaned again on reading, or null for anything that is not a record of
     * this version.
     *
     * @return  array<string, mixed>|null
     */
    public static function decode(mixed $json): ?array
    {
        if (!\is_string($json) || $json === '' || \strlen($json) > self::MAX_RECORD_BYTES) {
            return null;
        }

        try {
            $record = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($record) || ($record['version'] ?? null) !== self::VERSION) {
            return null;
        }

        $state = self::state(['first_seen_utc' => $record['first_seen_utc'] ?? '', 'landing_url' => $record['landing_url'] ?? '',
            'landing_ip' => $record['landing_ip'] ?? '', 'views' => $record['page_views'] ?? 0, 'page_url' => $record['booking_page_url'] ?? '',
            'first_touch' => $record['first_touch'] ?? null, 'last_touch' => $record['last_touch'] ?? null]);
        $agent = self::clean($record['user_agent'] ?? '');

        return [
            'version' => self::VERSION,
            'first_seen_utc' => $state['first_seen_utc'],
            'landing_url' => $state['landing_url'],
            'landing_ip' => $state['landing_ip'],
            'first_touch' => $state['first_touch'],
            'last_touch' => $state['last_touch'],
            'page_views' => $state['views'],
            'booking_page_url' => $state['page_url'],
            'booking_ip' => self::ip($record['booking_ip'] ?? ''),
            'accept_language' => self::clean($record['accept_language'] ?? '', 512),
            'user_agent' => $agent,
            'device' => self::clean($record['device'] ?? '', 32),
            'browser' => self::clean($record['browser'] ?? '', 32),
            'os' => self::clean($record['os'] ?? '', 32),
        ];
    }

    /**
     * The flat columns of a record, each field its own column (CSV export, privacy export).
     *
     * @return  list<string>
     */
    public static function columns(): array
    {
        $columns = ['first_seen_utc', 'landing_url', 'landing_ip', 'page_views', 'booking_page_url', 'booking_ip',
            'accept_language', 'device', 'browser', 'os', 'user_agent'];

        foreach (['first', 'last'] as $touch) {
            foreach ([...self::TOUCH_FIELDS, ...self::PARAMETERS] as $field) {
                $columns[] = $touch . '_' . $field;
            }
        }

        return $columns;
    }

    /**
     * The record as one value per column of {@see self::columns()}, '' where nothing is known.
     *
     * @param   array<string, mixed>|null  $record
     *
     * @return  array<string, string>
     */
    public static function flatten(?array $record): array
    {
        $flat = array_fill_keys(self::columns(), '');

        if ($record === null) {
            return $flat;
        }

        foreach (['first_seen_utc', 'landing_url', 'landing_ip', 'booking_page_url', 'booking_ip', 'accept_language', 'device', 'browser', 'os', 'user_agent'] as $field) {
            $flat[$field] = (string) ($record[$field] ?? '');
        }

        $flat['page_views'] = (int) ($record['page_views'] ?? 0) > 0 ? (string) (int) $record['page_views'] : '';

        foreach (['first', 'last'] as $name) {
            $touch = $record[$name . '_touch'] ?? null;

            if (!\is_array($touch)) {
                continue;
            }

            foreach (self::TOUCH_FIELDS as $field) {
                $flat[$name . '_' . $field] = (string) ($touch[$field] ?? '');
            }

            foreach (($touch['parameters'] ?? []) as $parameter => $value) {
                $flat[$name . '_' . $parameter] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * The campaign a booking counts for in the non-personal aggregate: the parameters of the last
     * touch (else the first), its referrer host, each cut to {@see self::AGGREGATE_LENGTH}. Never
     * a click ID, a URL or anything of the visitor's device.
     *
     * @param   array<string, mixed>|null  $record
     *
     * @return  array{utm_source: string, utm_medium: string, utm_campaign: string, referrer_host: string}
     */
    public static function campaign(?array $record): array
    {
        $touch = $record['last_touch'] ?? $record['first_touch'] ?? null;
        $parameters = \is_array($touch) && \is_array($touch['parameters'] ?? null) ? $touch['parameters'] : [];
        $cut = static fn (mixed $value): string => self::campaignValue($value, self::AGGREGATE_LENGTH);

        return [
            'utm_source' => $cut($parameters['utm_source'] ?? ''),
            'utm_medium' => $cut($parameters['utm_medium'] ?? ''),
            'utm_campaign' => $cut($parameters['utm_campaign'] ?? ''),
            'referrer_host' => $cut(\is_array($touch) ? ($touch['referrer_host'] ?? '') : ''),
        ];
    }

    /**
     * One campaign parameter value as it may leave the encrypted record: cleaned, at most $max
     * characters, and {@see self::REDACTED} when it looks like an e-mail address or a telephone
     * number. A visitor can put anything into a link: an e-mail address or a telephone number (nine
     * or more digits, also with spaces or up to two other signs such as hyphens, dots, slashes or brackets between them) never
     * reaches the statistics, which are kept after the booking is anonymised, nor a CRM. A date such
     * as 2026-11-16 has eight digits and stays. The whole stored value is checked before it is cut to
     * $max, so cutting can never hide an address or number at the end. An encoded address or number
     * («%40» for «@», percent-encoded digits, also encoded twice) is redacted as well
     * ({@see self::personal()}); a value without one is returned as it was stored, still encoded.
     */
    public static function campaignValue(mixed $value, int $max): string
    {
        $value = self::clean($value);

        return self::personal($value) ? self::REDACTED : self::clean($value, $max);
    }

    /**
     * Whether a value carries an e-mail address or a telephone number, as it stands or behind an
     * encoding. A link can carry both encoded, and the receiving system or its reader decodes them:
     * «%40» for «@», «%30» to «%39» for digits, «%20» or «+» between them, in upper or lower case,
     * mixed with plain characters, and encoded again («%2540»). The value is therefore checked as it
     * stands and after each step of decoding ({@see self::decodeStep()}), until decoding changes
     * nothing. A value still encoded after {@see self::DECODE_ROUNDS} layers is no campaign name or
     * path anyone wrote by hand: it counts as personal, so in doubt more is redacted, never less.
     * The same holds for half a surrogate pair and for a check that cannot be carried out.
     *
     * Each layer is read without what a notation can be split by ({@see self::bare()}), so «%4»,
     * an invisible character and «0» are «%40» in the next layer. In a layer that is still encoded,
     * the notations of the encoding are not read as digits ({@see self::ESCAPES}): an encoded date
     * stays, an encoded number is found one layer further.
     *
     * A space can split a notation («%4 0») and it can end one («&#10 123»), and the two readings
     * decode differently. The value is therefore read twice, with its spaces and without them, and
     * a find in either reading counts.
     */
    private static function personal(string $value): bool
    {
        return self::personalLayers($value, true) || self::personalLayers($value, false);
    }

    /**
     * {@see self::personal()} for one reading of the value: with its spaces or without them.
     *
     * The notations are opened one kind at a time ({@see self::decodeStep()}) and in every order,
     * because the order decides what a mixed value becomes: in «&#49%32;» the reference «&#49» is a
     * «1» when it is opened first and part of «&#4932;» when the percent-encoding is. Every text
     * that can be reached is checked. A value that needs more than {@see self::DECODE_ROUNDS} steps
     * or yields more than {@see self::DECODE_TEXTS} texts counts as personal.
     */
    private static function personalLayers(string $value, bool $spaces): bool
    {
        $first = self::bare($value, $spaces);

        if ($first === null) {
            return true;
        }

        $depth = [$first => 0];
        $queue = [$first];

        while ($queue !== []) {
            $value = (string) array_shift($queue);
            $settled = true;

            if (self::personalText(preg_replace(self::ESCAPES, 'x', $value) ?? $value)) {
                return true;
            }

            for ($step = 0; $step < self::DECODE_STEPS; $step++) {
                $half = false;
                $opened = self::bare(self::decodeStep($value, $step, $half), $spaces);

                // The opened text is checked before the references no decoder knows are dropped from
                // it: «&0991234567;» is such a reference and a telephone number.
                if ($half || $opened === null || self::personalText(preg_replace(self::ESCAPES, 'x', $opened) ?? $opened)) {
                    return true;
                }

                $decoded = self::withoutUnknownReferences($opened);

                if ($decoded === $value) {
                    continue;
                }

                $settled = false;

                if (isset($depth[$decoded])) {
                    continue;
                }

                if ($depth[$value] === self::DECODE_ROUNDS || \count($depth) === self::DECODE_TEXTS) {
                    return true;
                }

                $depth[$decoded] = $depth[$value] + 1;
                $queue[] = $decoded;
            }

            // Nothing is encoded any more: what looked like a notation is none and is read as it stands.
            if ($settled && self::personalText($value)) {
                return true;
            }
        }

        return false;
    }
    /**
     * A text without what an address, a number or a notation of an encoding can be split by: bytes
     * that are no valid UTF-8 (decoding can produce them, the valid characters around them stay),
     * control, format and other invisible characters ({@see self::INVISIBLE}) and, without $spaces, every kind of space:
     * «%4 0» is then read as «%40». Null when the text cannot be read.
     */
    private static function bare(string $text, bool $spaces): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = preg_match_all(self::UTF8_CHARACTER, $text, $characters) > 0 ? implode('', $characters[0]) : '';
        }

        if ($spaces) {
            // A tab or a line break ends a notation like a space does: it is read as one.
            $text = preg_replace('/[\t\n\x0B\f\r\x{85}]/u', ' ', $text);

            return $text === null ? null : preg_replace('/' . self::INVISIBLE . '+/u', '', $text);
        }

        return preg_replace('/(?:' . self::INVISIBLE . '|\p{Z})+/u', '', $text);
    }

    /**
     * One kind of notation opened, by its number below {@see self::DECODE_STEPS}:
     *
     * 0. the escapes «%uXXXX», «\uXXXX», «\u{X}» and «\xXX». Two escapes that are a pair of UTF-16
     *    surrogates are one character (the digits beyond the basic plane are written that way).
     * 1. percent-encoding.
     * 2. numeric character references, with or without their semicolon and for every code point:
     *    PHP's own decoder leaves those of control characters as they are, which would keep
     *    «099&#10;123» apart.
     * 3. named character references.
     *
     * A code point that does not exist yields nothing. Half a surrogate pair is no character:
     * $half reports it, because its other half may still be behind another encoding.
     */
    private static function decodeStep(string $value, int $step, bool &$half): string
    {
        $character = static function (string $digits, int $base) use (&$half): string {
            $digits = ltrim($digits, '0');
            $code = \strlen($digits) > 7 ? 0 : (int) base_convert($digits === '' ? '0' : $digits, $base, 10);
            $half = $half || ($code >= 0xD800 && $code <= 0xDFFF);
            $character = $code > 0 && $code <= 0x10FFFF ? mb_chr($code, 'UTF-8') : false;

            return $character === false ? '' : $character;
        };

        if ($step === 0) {
            return preg_replace_callback(
                '/(?:%u|\\\\u)(d[89ab][0-9a-f]{2})(?:%u|\\\\u)(d[c-f][0-9a-f]{2})|\\\\u\{0*([0-9a-f]{1,6})\}|(?:%u|\\\\u)([0-9a-f]{4})|\\\\x([0-9a-f]{2})/i',
                static function (array $match) use ($character): string {
                    if ($match[1] !== '') {
                        return $character(dechex(0x10000 + ((hexdec($match[1]) - 0xD800) << 10) + hexdec($match[2]) - 0xDC00), 16);
                    }

                    return $character(($match[3] ?? '') . ($match[4] ?? '') . ($match[5] ?? ''), 16);
                },
                $value
            ) ?? $value;
        }

        if ($step === 1) {
            return rawurldecode($value);
        }

        if ($step === 2) {
            return preg_replace_callback('/&#(?:x([0-9a-f]+)|([0-9]+));?/i',
                static fn (array $match): string => $match[1] !== '' ? $character($match[1], 16) : $character($match[2] ?? '', 10), $value) ?? $value;
        }

        // Browsers read the references of HTML 4 without their semicolon too, also at the start of a
        // longer word («&nbsp123», «&ampamp;»): these are opened first, the longest name that fits.
        static $legacy = null;

        if ($legacy === null) {
            $names = ['AMP', 'COPY', 'GT', 'LT', 'QUOT', 'REG'];

            foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_HTML401, 'UTF-8') as $entity) {
                if (preg_match('/\A&([a-z][a-z0-9]*);\z/i', $entity, $name) === 1
                    && html_entity_decode('&' . $name[1] . ';', ENT_QUOTES | ENT_HTML401, 'ISO-8859-1') !== '&' . $name[1] . ';') {
                    $names[] = $name[1];
                }
            }

            usort($names, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
            $legacy = '/&(' . implode('|', $names) . ')(?!;)([a-z0-9]*;)?/i';
        }

        $known = static fn (string $reference): bool => html_entity_decode($reference, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $reference;
        $value = preg_replace_callback($legacy, static function (array $match) use ($known): string {
            // The start of a complete reference of its own («&notin;» begins with «&not») is left to it.
            if (($match[2] ?? '') !== '' && $known($match[0])) {
                return $match[0];
            }

            foreach ([$match[1], strtolower($match[1])] as $name) {
                if ($known('&' . $name . ';')) {
                    return html_entity_decode('&' . $name . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8') . ($match[2] ?? '');
                }
            }

            return $match[0];
        }, $value) ?? $value;

        // The numeric references are kept from PHP's decoder: step 2 opens them, completely.
        return str_replace("\u{E000}", '&#', html_entity_decode(str_replace('&#', "\u{E000}", $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    /**
     * A decoded layer without the named references no decoder knows: such a reference can split a
     * notation («%4&zzz;0»). A reference the decoding has laid open («&amp;commat;» is now
     * «&commat;») stays for the next layer.
     */
    private static function withoutUnknownReferences(string $value): string
    {
        return preg_replace_callback('/&[a-z0-9]+;/i',
            static fn (array $match): string => html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8') === $match[0] ? '' : $match[0], $value) ?? $value;
    }

    /**
     * Whether a text that {@see self::bare()} has prepared shows an e-mail address or a telephone
     * number: {@see self::PERSONAL} in a copy without any kind of space. A check that fails counts
     * as a find.
     */
    private static function personalText(string $text): bool
    {
        $text = preg_replace('/\p{Z}+/u', '', $text);

        return $text === null || preg_match(self::PERSONAL, $text) !== 0;
    }
    /**
     * Whether any of the values is filled. «0» is a value like any other (a campaign may be called
     * that), so PHP's own notion of empty must not decide it.
     *
     * @param   array<string, string>  $values
     */
    private static function filled(array $values): bool
    {
        return array_filter($values, static fn (string $value): bool => $value !== '') !== [];
    }

    /**
     * The five campaign parameters `utm_source`, `utm_medium`, `utm_campaign`, `utm_content` and
     * `utm_term` of one touch, for a CRM: by default the last campaign visit, with $first the first
     * one. When the preferred touch carries none of the five, the other touch is used. All values
     * come from the same touch, never mixed. Each value passes {@see self::campaignValue()} with
     * at most 255 characters; no click ID, URL, address or device ever appears here.
     *
     * @param   array<string, mixed>|null  $record
     *
     * @return  array{utm_source: string, utm_medium: string, utm_campaign: string, utm_content: string, utm_term: string}
     */
    public static function utm(?array $record, bool $first = false): array
    {
        $names = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
        $order = $first ? ['first_touch', 'last_touch'] : ['last_touch', 'first_touch'];

        foreach ($order as $touch) {
            $parameters = \is_array($record[$touch]['parameters'] ?? null) ? $record[$touch]['parameters'] : [];
            $values = [];

            foreach ($names as $name) {
                $values[$name] = self::campaignValue($parameters[$name] ?? '', 255);
            }

            if (self::filled($values)) {
                return $values;
            }
        }

        return array_fill_keys($names, '');
    }

    /** The origin channels of {@see self::origin()}, in this order. */
    public const CHANNELS = ['google', 'bing', 'linkedin', 'direct', 'email', 'other_website', 'unknown', 'caller'];

    /** The name of each channel, written out for the language lint. */
    public const CHANNEL_TEXTS = [
        'google' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_GOOGLE',
        'bing' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_BING',
        'linkedin' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_LINKEDIN',
        'direct' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_DIRECT',
        'email' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_EMAIL',
        'other_website' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_OTHER_WEBSITE',
        'unknown' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_UNKNOWN',
        'caller' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_CALLER',
    ];

    /** The mark of the booking link a caller opens in Close: `utm_source=close&utm_medium=caller`. */
    private const CALLER_SOURCE = 'close';
    private const CALLER_MEDIUM = 'caller';

    /** The host of the Close application, the referrer of a link opened there. */
    private const CALLER_HOST = 'app.close.com';

    /**
     * The origin of a booking for a CRM, taken from the same visit as {@see self::utm()}: the channel
     * (one of {@see self::CHANNELS}), the referring website as its domain only (never a URL, path or
     * parameter) and the landing page as its path only (never the query). Without a campaign or
     * referring visit the channel is `direct` and the landing page is the first page of the visit;
     * without an origin record, or for a campaign link (any campaign parameter or click ID) that no rule
     * recognises and that came without a referring site, it is `unknown`. `caller` is a booking page a
     * caller opened in Close: the link carries the mark {@see self::CALLER_SOURCE} with
     * {@see self::CALLER_MEDIUM}, which wins over every other rule, or, without a mark any other rule
     * recognises, the visit came from {@see self::CALLER_HOST}. Anybody can write the mark into a link: it
     * tells how the page was opened, not who opened it. Domain and path pass {@see self::campaignValue()} with
     * at most 255 characters, so an e-mail address or telephone number in them is never sent, encoded or not.
     *
     * @param   array<string, mixed>|null  $record
     *
     * @return  array{channel: string, referrer: string, landing: string}
     */
    public static function origin(?array $record, bool $first = false): array
    {
        if ($record === null) {
            return ['channel' => 'unknown', 'referrer' => '', 'landing' => ''];
        }

        $order = $first ? ['first_touch', 'last_touch'] : ['last_touch', 'first_touch'];
        $touch = null;

        foreach ($order as $name) {
            $parameters = \is_array($record[$name]['parameters'] ?? null) ? $record[$name]['parameters'] : [];

            // The same test as utm(), so both always name the same visit: «0» is a campaign value too.
            if (self::filled(self::utm([$name => ['parameters' => $parameters]], false))) {
                $touch = $record[$name];
                break;
            }
        }

        foreach ($order as $name) {
            $touch ??= \is_array($record[$name] ?? null) ? $record[$name] : null;
        }

        $path = static function (mixed $url): string {
            $url = explode('?', explode('#', self::clean($url), 2)[0], 2)[0];

            return self::campaignValue($url, 255);
        };

        if ($touch === null) {
            return ['channel' => 'direct', 'referrer' => '', 'landing' => $path($record['landing_url'] ?? '')];
        }

        $parameters = \is_array($touch['parameters'] ?? null) ? array_change_key_case($touch['parameters']) : [];
        $exactHost = strtolower(self::clean($touch['referrer_host'] ?? '', 255));
        $host = str_starts_with($exactHost, 'www.') ? substr($exactHost, 4) : $exactHost;
        $text = static fn (string $name): string => strtolower(self::clean($parameters[$name] ?? ''));
        $source = $text('utm_source');
        $medium = $text('utm_medium');
        $has = static fn (array $names): bool => array_filter($names, static fn (string $name): bool => ($parameters[$name] ?? '') !== '') !== [];

        if ($source === self::CALLER_SOURCE && $medium === self::CALLER_MEDIUM) {
            $channel = 'caller';
        } elseif (preg_match('/e-?mail|newsletter/', $source . ' ' . $medium) === 1 || $has(['mc_cid', 'mc_eid'])
            || preg_match('/\A(?:mail|webmail)\.|(?:\A|\.)outlook\.(?:live|office|office365)\.com\z/', $host) === 1) {
            $channel = 'email';
        } elseif ($has(['gclid', 'gbraid', 'wbraid']) || str_contains($source, 'google') || preg_match('/(?:\A|\.)google\.[a-z.]{2,10}\z/', $host) === 1) {
            $channel = 'google';
        } elseif ($has(['msclkid']) || str_contains($source, 'bing') || preg_match('/(?:\A|\.)bing\.com\z/', $host) === 1) {
            $channel = 'bing';
        } elseif ($has(['li_fat_id']) || str_contains($source, 'linkedin') || preg_match('/(?:\A|\.)(?:linkedin\.com|lnkd\.in)\z/', $host) === 1) {
            $channel = 'linkedin';
        } elseif ($exactHost === self::CALLER_HOST) {
            $channel = 'caller';
        } elseif ($host !== '') {
            $channel = 'other_website';
        } elseif ($has(self::PARAMETERS)) {
            // A campaign link (any campaign parameter or click ID) that none of the rules above
            // recognises and that came without a referring site (a trade fair flyer, a QR code, a link
            // copied into a chat): where the visitor came from cannot be told, so it is neither claimed
            // to be another website nor a visit typed in directly.
            $channel = 'unknown';
        } else {
            $channel = 'direct';
        }

        return ['channel' => $channel, 'referrer' => self::campaignValue($host, 255), 'landing' => $path($touch['landing_url'] ?? '')];
    }

    /**
     * The translated name of the channel a booking came through ({@see self::origin()}, the last
     * campaign visit), '' without an origin record: a booking made while the recording was off, or an
     * erased one, claims no channel.
     *
     * @param   array<string, mixed>|null  $record
     */
    public static function channelName(?array $record, callable $translate): string
    {
        return $record === null ? '' : (string) $translate(self::CHANNEL_TEXTS[self::origin($record)['channel']]);
    }

    /**
     * Labelled lines for the host (booking page in the administrator): language key translated with
     * $translate, value. The channel comes first. Empty values are left out, and the last touch while
     * it is the first one.
     *
     * @param   array<string, mixed>|null  $record
     *
     * @return  list<array{0: string, 1: string}>
     */
    public static function lines(?array $record, callable $translate): array
    {
        if ($record === null) {
            return [];
        }

        $rows = [
            ['COM_APPOINTMENTS_ATTRIBUTION_CHANNEL', self::channelName($record, $translate)],
            ['COM_APPOINTMENTS_ATTRIBUTION_FIRST_SEEN', ($record['first_seen_utc'] ?? '') === '' ? '' : $record['first_seen_utc'] . ' UTC'],
            ['COM_APPOINTMENTS_ATTRIBUTION_LANDING', $record['landing_url'] ?? ''],
            ['COM_APPOINTMENTS_ATTRIBUTION_LANDING_IP', $record['landing_ip'] ?? ''],
        ];
        $first = $record['first_touch'] ?? null;
        $last = $record['last_touch'] ?? null;
        $touches = [
            [$first, ['COM_APPOINTMENTS_ATTRIBUTION_FIRST_TIME', 'COM_APPOINTMENTS_ATTRIBUTION_FIRST_LANDING',
                'COM_APPOINTMENTS_ATTRIBUTION_FIRST_REFERRER', 'COM_APPOINTMENTS_ATTRIBUTION_FIRST_PARAMETERS']],
            [$last === $first ? null : $last, ['COM_APPOINTMENTS_ATTRIBUTION_LAST_TIME', 'COM_APPOINTMENTS_ATTRIBUTION_LAST_LANDING',
                'COM_APPOINTMENTS_ATTRIBUTION_LAST_REFERRER', 'COM_APPOINTMENTS_ATTRIBUTION_LAST_PARAMETERS']],
        ];

        foreach ($touches as [$touch, $keys]) {
            if (!\is_array($touch)) {
                continue;
            }

            $parameters = [];

            foreach (($touch['parameters'] ?? []) as $name => $value) {
                $parameters[] = $name . '=' . $value;
            }

            $rows[] = [$keys[0], ($touch['time_utc'] ?? '') === '' ? '' : $touch['time_utc'] . ' UTC'];
            $rows[] = [$keys[1], $touch['landing_url'] ?? ''];
            $rows[] = [$keys[2], $touch['referrer'] ?? ''];
            $rows[] = [$keys[3], implode(', ', $parameters)];
        }

        if (!\is_array($first)) {
            $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_DIRECT', $translate('COM_APPOINTMENTS_ATTRIBUTION_DIRECT_VALUE')];
        }

        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_PAGE_VIEWS', (int) ($record['page_views'] ?? 0) > 0 ? (string) (int) $record['page_views'] : ''];
        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_BOOKING_PAGE', $record['booking_page_url'] ?? ''];
        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_BOOKING_IP', $record['booking_ip'] ?? ''];
        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_LANGUAGE', $record['accept_language'] ?? ''];
        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_DEVICE', implode(', ', array_filter(
            [(string) ($record['device'] ?? ''), (string) ($record['browser'] ?? ''), (string) ($record['os'] ?? '')],
            static fn (string $value): bool => $value !== ''))];
        $rows[] = ['COM_APPOINTMENTS_ATTRIBUTION_USER_AGENT', $record['user_agent'] ?? ''];
        $lines = [];

        foreach ($rows as [$key, $value]) {
            if (\is_string($value) && $value !== '') {
                $lines[] = [$translate($key), $value];
            }
        }

        return $lines;
    }

    /**
     * The campaign name of a booking: `utm_campaign` of the last touch, else of the first touch,
     * '' without one.
     *
     * @param   array<string, mixed>|null  $record
     */
    public static function campaignName(?array $record): string
    {
        foreach (['last_touch', 'first_touch'] as $touch) {
            $value = $record[$touch]['parameters']['utm_campaign'] ?? '';

            if (\is_string($value) && self::clean($value) !== '') {
                return self::clean($value);
            }
        }

        return '';
    }

    /**
     * What a mail and the calendar entry of the host show of the origin (the {attribution} block
     * and the entry's DESCRIPTION): one line with the channel ({@see self::channelName()}, a name from
     * a fixed list) and, with a campaign, one with its name ({@see self::campaignName()}), nothing
     * else, and '' without an origin record, so no label remains. Mails and calendar entries
     * are copies outside the website: they are neither encrypted nor anonymised with the booking,
     * so they never carry addresses, the device, referrers or pages. The full record is shown in
     * the administrator only. $labelFormat is the label format of the mail (`%s:`).
     *
     * @param   array<string, mixed>|null  $record
     */
    public static function text(?array $record, callable $translate, string $labelFormat): string
    {
        $labelFormat = str_contains($labelFormat, '%s') ? $labelFormat : '%s:';
        $lines = [];

        foreach (['COM_APPOINTMENTS_ATTRIBUTION_CHANNEL' => self::channelName($record, $translate),
            'COM_APPOINTMENTS_ATTRIBUTION_CAMPAIGN' => self::campaignName($record)] as $key => $value) {
            if ($value !== '') {
                $lines[] = sprintf($labelFormat, $translate($key)) . ' ' . $value;
            }
        }

        return implode("\n", $lines);
    }

    /** An IP address as text, '' for anything else. */
    private static function ip(mixed $value): string
    {
        $value = self::clean($value, 64);

        return filter_var($value, FILTER_VALIDATE_IP) === false ? '' : $value;
    }

    /**
     * A state with every key, each value cleaned (also one read from the session).
     *
     * @return  array{first_seen_utc: string, landing_url: string, landing_ip: string, views: int, page_url: string,
     *                first_touch: array<string, mixed>|null, last_touch: array<string, mixed>|null}
     */
    private static function state(?array $state): array
    {
        $state ??= [];
        $time = self::clean($state['first_seen_utc'] ?? '', 19);
        $views = $state['views'] ?? 0;

        return [
            'first_seen_utc' => preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $time) === 1 ? $time : '',
            'landing_url' => self::clean($state['landing_url'] ?? ''),
            'landing_ip' => self::ip($state['landing_ip'] ?? ''),
            'views' => \is_int($views) && $views > 0 ? min(self::MAX_VIEWS, $views) : 0,
            'page_url' => self::clean($state['page_url'] ?? ''),
            'first_touch' => self::touch($state['first_touch'] ?? null),
            'last_touch' => self::touch($state['last_touch'] ?? null),
        ];
    }

    /** @return  array<string, mixed>|null */
    private static function touch(mixed $touch): ?array
    {
        if (!\is_array($touch)) {
            return null;
        }

        $time = self::clean($touch['time_utc'] ?? '', 19);

        return [
            'time_utc' => preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $time) === 1 ? $time : '',
            'landing_url' => self::clean($touch['landing_url'] ?? ''),
            'referrer' => self::clean($touch['referrer'] ?? ''),
            'referrer_host' => self::clean($touch['referrer_host'] ?? '', 255),
            'parameters' => self::parameters(\is_array($touch['parameters'] ?? null) ? $touch['parameters'] : []),
        ];
    }
}
