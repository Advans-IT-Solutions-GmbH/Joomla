<?php

namespace Advans\Component\Appointments\Tests\Unit;

use Advans\Component\Appointments\Administrator\Helper\Attribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributionTest extends TestCase
{
    private const HOST = 'www.example.test';

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    /** A page view as the system plugin passes it: path and query, Referer header, host, query parameters, address. */
    private function request(string $uri, string $referrer = '', string $ip = '192.0.2.10'): array
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return ['uri' => $uri, 'referrer' => $referrer, 'host' => self::HOST, 'query' => $query, 'ip' => $ip];
    }

    private function submit(array $overrides = []): array
    {
        return array_replace([
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'accept_language' => 'de-CH,de;q=0.9,en;q=0.8',
            'ip' => '198.51.100.7',
            'referrer' => 'https://www.example.test/de/erstgespraech-kmu-it',
            'host' => self::HOST,
        ], $overrides);
    }

    public function testLandingArticleWithCampaignAndClickIdsIsTheFirstAndLastTouch(): void
    {
        $state = Attribution::visit(null, $this->request(
            '/de/it-services?utm_source=linkedin&utm_medium=paid-social&utm_campaign=kmu-it-2026&utm_term=it%20support'
            . '&utm_content=video-a&utm_id=42&li_fat_id=LI-123&gclid=G-1&gbraid=GB&wbraid=WB&fbclid=FB&msclkid=MS'
            . '&ttclid=TT&twclid=TW&mc_cid=MC&mc_eid=ME&unrelated=dropped',
            'https://www.linkedin.com/feed/'
        ), $this->at('2026-11-16 08:00:00'));

        self::assertSame('2026-11-16 08:00:00', $state['first_seen_utc']);
        self::assertSame('192.0.2.10', $state['landing_ip']);
        self::assertStringStartsWith('/de/it-services?utm_source=linkedin', $state['landing_url']);
        self::assertSame(1, $state['views']);
        $touch = $state['first_touch'];
        self::assertSame($touch, $state['last_touch']);
        self::assertSame('https://www.linkedin.com/feed/', $touch['referrer']);
        self::assertSame('www.linkedin.com', $touch['referrer_host']);
        self::assertSame([
            'utm_source' => 'linkedin', 'utm_medium' => 'paid-social', 'utm_campaign' => 'kmu-it-2026', 'utm_term' => 'it support',
            'utm_content' => 'video-a', 'utm_id' => '42', 'gclid' => 'G-1', 'gbraid' => 'GB', 'wbraid' => 'WB', 'fbclid' => 'FB',
            'msclkid' => 'MS', 'li_fat_id' => 'LI-123', 'ttclid' => 'TT', 'twclid' => 'TW', 'mc_cid' => 'MC', 'mc_eid' => 'ME',
        ], $touch['parameters'], 'Every whitelisted parameter, in a fixed order, nothing else');
    }

    public function testReferrerFromAnotherHostIsATouchButTheOwnSiteIsNot(): void
    {
        $now = $this->at('2026-11-16 08:00:00');
        $external = Attribution::visit(null, $this->request('/de/it-services', 'https://www.google.com/'), $now);
        self::assertSame('www.google.com', $external['first_touch']['referrer_host']);
        self::assertSame([], $external['first_touch']['parameters']);

        foreach (['https://www.example.test/de/', 'https://example.test/de/', 'http://WWW.EXAMPLE.TEST/x', ''] as $referrer) {
            $state = Attribution::visit(null, $this->request('/de/it-services', $referrer), $now);
            self::assertNull($state['first_touch'], 'No touch for ' . ($referrer === '' ? 'a direct visit' : $referrer));
            self::assertSame('/de/it-services', $state['landing_url'], 'The first landing URL is kept even without a touch');
        }
    }

    public function testLastTouchIsOverwrittenOnlyByANewCampaignOrExternalReferrer(): void
    {
        $state = Attribution::visit(null, $this->request('/de/it-services?utm_source=linkedin&utm_campaign=a', 'https://www.linkedin.com/'),
            $this->at('2026-11-16 08:00:00'));
        // Internal navigation and a direct visit keep the touches.
        $state = Attribution::visit($state, $this->request('/de/team', 'https://www.example.test/de/it-services'), $this->at('2026-11-16 08:01:00'));
        $state = Attribution::visit($state, $this->request('/de/kontakt'), $this->at('2026-11-16 08:02:00'));
        self::assertSame('a', $state['last_touch']['parameters']['utm_campaign']);
        self::assertSame('2026-11-16 08:00:00', $state['last_touch']['time_utc']);
        // A reload of the same campaign keeps the time of the first arrival.
        $state = Attribution::visit($state, $this->request('/de/it-services?utm_source=linkedin&utm_campaign=a', 'https://www.linkedin.com/'),
            $this->at('2026-11-16 08:03:00'));
        self::assertSame('2026-11-16 08:00:00', $state['last_touch']['time_utc']);
        // An internal link that carries the same parameters keeps the external arrival and its referrer host.
        $state = Attribution::visit($state, $this->request('/de/erstgespraech?utm_source=linkedin&utm_campaign=a', 'https://www.example.test/de/it-services'),
            $this->at('2026-11-16 08:03:30'));
        self::assertSame('2026-11-16 08:00:00', $state['last_touch']['time_utc']);
        self::assertSame('www.linkedin.com', $state['last_touch']['referrer_host']);
        self::assertSame('www.linkedin.com', Attribution::campaign(['last_touch' => $state['last_touch']])['referrer_host']);
        // Another campaign replaces the last touch, the first stays.
        $state = Attribution::visit($state, $this->request('/de/it-services?utm_source=newsletter&utm_campaign=b&mc_cid=x', 'https://mail.example.org/'),
            $this->at('2026-11-16 08:04:00'));
        self::assertSame('a', $state['first_touch']['parameters']['utm_campaign']);
        self::assertSame('b', $state['last_touch']['parameters']['utm_campaign']);
        self::assertSame('2026-11-16 08:04:00', $state['last_touch']['time_utc']);
        self::assertSame('2026-11-16 08:00:00', $state['first_seen_utc']);
        self::assertSame('/de/it-services?utm_source=linkedin&utm_campaign=a', $state['landing_url'], 'The first landing URL never changes');
        self::assertSame(6, $state['views']);
        self::assertSame('/de/it-services?utm_source=newsletter&utm_campaign=b&mc_cid=x', $state['page_url']);
        // An internal link with other parameters is a new touch, but names no referrer host of the site itself.
        $internal = Attribution::visit($state, $this->request('/de/x?utm_source=site&utm_campaign=banner', 'https://www.example.test/de/'),
            $this->at('2026-11-16 08:05:00'));
        self::assertSame('banner', $internal['last_touch']['parameters']['utm_campaign']);
        self::assertSame('', $internal['last_touch']['referrer_host']);
    }

    public function testValuesAreCleanedCappedAndCredentialsLeaveTheUrls(): void
    {
        self::assertSame('ab', Attribution::clean("a\x00\x7f\u{202E}b\r\n"), 'Control and format characters are stripped');
        self::assertSame('a b c d', Attribution::clean("\ta\tb\r\nc\u{2028}d\n"), 'A tab or a line break is a space, not closed up');
        self::assertSame('', Attribution::clean("\xC3\x28"), 'Invalid UTF-8 is dropped');
        self::assertSame('', Attribution::clean(['array']));
        self::assertSame(Attribution::MAX_LENGTH, mb_strlen(Attribution::clean(str_repeat('ä', 5000))));

        $state = Attribution::visit(null, $this->request(
            '/index.php?option=com_appointments&view=manage&id=4&action=erase&signature=SECRETSIG&token=SECRETTOKEN'
            . '&0123456789abcdef0123456789abcdef=1&UTM_SOURCE=Upper&utm_campaign[]=array&utm_medium=' . str_repeat('m', 3000),
            "https://other.example.org/reset?code=SECRETCODE&page=2#frag\n"
        ), $this->at('2026-11-16 08:00:00'));

        $stored = json_encode($state);
        foreach (['SECRETSIG', 'SECRETTOKEN', '0123456789abcdef0123456789abcdef', 'SECRETCODE', '#frag'] as $secret) {
            self::assertStringNotContainsString($secret, $stored, 'Never stored: ' . $secret);
        }
        self::assertSame('Upper', $state['first_touch']['parameters']['utm_source'], 'Parameter names are matched case-insensitively');
        self::assertArrayNotHasKey('utm_campaign', $state['first_touch']['parameters'], 'An array value is ignored');
        self::assertSame(Attribution::MAX_LENGTH, strlen($state['first_touch']['parameters']['utm_medium']));
        self::assertSame('https://other.example.org/reset?page=2', $state['first_touch']['referrer']);
        self::assertSame('', Attribution::visit(null, $this->request('/', '', 'not-an-ip'), $this->at('2026-11-16 08:00:00'))['landing_ip']);
    }

    public function testCapabilitiesInAUrlAreNeverStoredWhateverTheyAreCalled(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl';
        $opaque = 'Zm9vYmFyYmF6cXV4MTIzNDU2Nzg5MDEyMzQ1Njc4OTA';
        $clickId = 'Cj0KCQiA4L67BhDUARIsADWrl7G1a2b3c4d5e6f7g8h9i0';

        self::assertSame('https://other.example.org/reset?page=2', Attribution::url('https://user:secret@other.example.org/reset?page=2'),
            'A user name and password before the host are dropped');
        self::assertSame('/lp?id=1&view=article', Attribution::url('/lp?x=' . $jwt . '&id=1&ref=' . $opaque . '&view=article', true),
            'A JSON Web Token or an opaque token is dropped under any parameter name');
        self::assertSame('/lp?design=keep', Attribution::url('/lp?jwt=a&sig=b&design=keep&invite=c&user_sig=d&reset=e&confirm=f', true),
            'Parameter names that name a capability are dropped, similar ordinary names are kept');
        self::assertSame('/lp?utm_source=linkedin&gclid=' . $clickId . '&q=some+words+longer+than+thirty-two+characters',
            Attribution::url('/lp?utm_source=linkedin&gclid=' . $clickId . '&q=some+words+longer+than+thirty-two+characters', true),
            'Click IDs and ordinary text stay');

        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&gclid=' . $clickId . '&ref=' . $opaque,
            'https://user:secret@other.example.org/x?t=' . $jwt), $this->at('2026-11-16 08:00:00'));
        foreach (['secret', $jwt, $opaque] as $capability) {
            self::assertStringNotContainsString($capability, json_encode($state), 'Never stored: ' . $capability);
        }
        self::assertSame($clickId, $state['first_touch']['parameters']['gclid']);
    }

    public function testOpaqueTokensOfEveryCommonShapeAreDroppedAndAPasswordWithAnAtSignGoesWhole(): void
    {
        $tokens = [
            'hex' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'uuid' => '9f1c2d3e-4b5a-4c6d-8e7f-a1b2c3d4e5f6',
            'base64url' => 'aB3_dE5fG7hJ9kL1mN3pQ5rS7tU9vW1xY3zA5bC7dE9',
            'base64' => 'Zm9vYmFy+YmF6cXV4MTIzNDU2Nzg5MDEy/MzQ1Njc4OTA=',
        ];

        foreach ($tokens as $shape => $token) {
            self::assertSame('/lp?view=article', Attribution::url('/lp?view=article&ref=' . rawurlencode($token), true),
                'A ' . $shape . ' token is dropped under an ordinary parameter name');
        }

        self::assertSame('https://other.example.org/x', Attribution::url('https://user:p@ss@other.example.org/x'),
            'A password with an unencoded «@» is dropped up to the host, nothing of it is left');
        self::assertSame('//other.example.org/x?page=2', Attribution::url('//user:secret@other.example.org/x?page=2'),
            'A scheme-relative address loses its user name and password too');
        self::assertSame('/x?page=2', Attribution::url('//user:secret@other.example.org/x?page=2', true),
            'A scheme-relative address keeps only path and query where only those are stored');
        $state = Attribution::visit(null, $this->request('/lp', '//user:secret@other.example.org/x'), $this->at('2026-11-16 08:00:00'));
        self::assertStringNotContainsString('secret', json_encode($state), 'A scheme-relative referrer keeps no password');
        self::assertSame('https://other.example.org/x?page=a@b', Attribution::url('https://other.example.org/x?page=a@b'),
            'An «@» in the query never counts as user information');
        self::assertSame('https://other.example.org/p@th?page=2', Attribution::url('https://other.example.org/p@th?page=2'),
            'An «@» in the path never counts as user information');
    }

    public function testCampaignParametersAndClickIdsAlwaysStayWithLongOpaqueValues(): void
    {
        $values = [
            'utm_source' => 'linkedin',
            'utm_medium' => 'paid-social',
            'utm_campaign' => '2026q4linkedinretargetingswisspharmalabs',
            'utm_term' => 'laboratory-it-support-2026-basel-zurich-bern',
            'utm_content' => 'video4b2b2026carouselslide3variantb7',
            'utm_id' => '7d3f9a2b1c8e4f6a9b0c2d4e6f8a1b3c',
            'gclid' => 'Cj0KCQiA4L67BhDUARIsADWrl7G1a2b3c4d5e6f7g8h9i0_BwE',
            'gbraid' => '0AAAAADkPq3x9Y2b7K1mN4pR8sT6vW0zA3cE5gH',
            'wbraid' => 'CkEKCQiA4L67BhDUARIsADWrl7G1a2b3c4d5e6f7g8',
            'fbclid' => 'IwAR2xYz9AbC3dEf4GhI5jKl6MnO7pQr8StU9vWx0Yz1AbC2dEf3GhI4jKl',
            'msclkid' => '0c3f1e2d4b5a69788796a5b4c3d2e1f0',
            'li_fat_id' => 'a1b2c3d4-e5f6-7a8b-9c0d-e1f2a3b4c5d6',
            'ttclid' => 'E.C.P.Cs0BkL2a3B4c5D6e7F8g9H0i1J2k3L4m5N6o7P8q9R0s1T2u3V4w5X6y7Z8',
            'twclid' => '2ab3cd4ef5gh6ij7kl8mn9op0qr1st2uv3wx4yz5',
            'mc_cid' => '9a8b7c6d5e',
            'mc_eid' => 'f1e2d3c4b5a6978877665544332211aa',
        ];
        self::assertSame(Attribution::PARAMETERS, array_keys($values), 'Every campaign parameter and click ID is covered');

        $query = http_build_query($values, '', '&', PHP_QUERY_RFC3986);
        self::assertSame('/lp?' . $query, Attribution::url('/lp?' . $query, true),
            'Campaign parameters and click IDs are never dropped, whatever their names or values look like');

        $state = Attribution::visit(null, $this->request('/lp?' . $query), $this->at('2026-11-16 08:00:00'));
        self::assertSame($values, $state['first_touch']['parameters']);
        self::assertSame('/lp?' . $query, $state['first_touch']['landing_url']);
    }

    public function testLongReadableValuesUnderOtherNamesAreKept(): void
    {
        foreach ([
            'campaign=spring-2026-linkedin-retargeting-switzerland',
            'ref=newsletter_2026_11_kmu_it_services_offer_basel',
            'article=it-support-for-laboratories-in-basel-and-zurich-2026',
            'promo=SUMMER2026-SWISS-PHARMA-LABS-RETARGETING-V2',
            'source=partner.example.org~2026~q4~landingpage~variant~b',
            'q=some+words+and+the+year+2026+longer+than+thirty-two+characters',
            'lang=de-CH&Itemid=101&id=42:laboratory-it-services-for-swiss-pharma-2026',
        ] as $query) {
            self::assertSame('/lp?' . $query, Attribution::url('/lp?' . $query, true), 'Kept: ' . $query);
        }
    }

    public function testRecordForTheBookingCombinesTheSessionAndTheSubmit(): void
    {
        $state = Attribution::visit(null, $this->request('/de/it-services?utm_source=linkedin', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/de/erstgespraech-kmu-it', 'https://www.example.test/de/it-services?utm_source=linkedin'),
            $this->at('2026-11-16 08:05:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:10:00'));

        self::assertSame(Attribution::VERSION, $record['version']);
        self::assertSame('2026-11-16 08:00:00', $record['first_seen_utc']);
        self::assertSame('/de/it-services?utm_source=linkedin', $record['landing_url']);
        self::assertSame('192.0.2.10', $record['landing_ip']);
        self::assertSame(2, $record['page_views']);
        self::assertSame('/de/erstgespraech-kmu-it', $record['booking_page_url']);
        self::assertSame('198.51.100.7', $record['booking_ip']);
        self::assertSame('de-CH,de;q=0.9,en;q=0.8', $record['accept_language']);
        self::assertSame(['desktop', 'Chrome', 'Windows'], [$record['device'], $record['browser'], $record['os']]);
        self::assertStringContainsString('Chrome/131', $record['user_agent']);
        self::assertSame('linkedin', $record['first_touch']['parameters']['utm_source']);
        self::assertSame($record, Attribution::decode(Attribution::encode($record)), 'Stored as JSON and read back unchanged');

        // Another tab opened an article after the booking form: the Referer of the submit names the booking page.
        $tabs = Attribution::visit($state, $this->request('/de/blog/artikel', 'https://www.example.test/de/'), $this->at('2026-11-16 08:06:00'));
        self::assertSame('/de/blog/artikel', $tabs['page_url']);
        self::assertSame('/de/erstgespraech-kmu-it', Attribution::record($tabs, $this->submit(), $this->at('2026-11-16 08:10:00'))['booking_page_url']);
        self::assertSame('/de/blog/artikel', Attribution::record($tabs, $this->submit(['referrer' => '']), $this->at('2026-11-16 08:10:00'))['booking_page_url'],
            'Without a Referer of the site the last page of the session counts');
        self::assertSame('/de/blog/artikel', Attribution::record($tabs, $this->submit(['referrer' => 'https://evil.example.org/x']),
            $this->at('2026-11-16 08:10:00'))['booking_page_url'], 'A Referer of another host is never the booking page');

        // Without a session (plugin off, session expired): what the submit itself tells, the page from its Referer.
        $bare = Attribution::record(null, $this->submit(['referrer' => 'https://www.example.test/de/erstgespraech-kmu-it?x=1']), $this->at('2026-11-16 08:10:00'));
        self::assertNull($bare['first_touch']);
        self::assertSame('', $bare['landing_url']);
        self::assertSame('/de/erstgespraech-kmu-it?x=1', $bare['booking_page_url']);
        $foreign = Attribution::record(null, $this->submit(['referrer' => 'https://evil.example.org/x']), $this->at('2026-11-16 08:10:00'));
        self::assertSame('', $foreign['booking_page_url'], 'A booking page on another host is not taken');
    }

    public function testTheRecordIsSealedWithThePersonalFieldsOfTheBooking(): void
    {
        self::assertContains('attribution', \Advans\Component\Appointments\Administrator\Helper\BookingData::COLUMNS);
        self::assertContains('attribution', \Advans\Component\Appointments\Administrator\Helper\Anonymiser::ERASED_FIELDS);
        $data = new \Advans\Component\Appointments\Administrator\Helper\BookingData(
            new \Advans\Component\Appointments\Administrator\Helper\KeyProvider('unit-site-secret'));
        $json = Attribution::encode(Attribution::record(null, $this->submit(), $this->at('2026-11-16 08:10:00')));
        $row = ['id' => 7, 'eventtype_id' => 3, 'host_user_id' => 11, 'uid' => str_repeat('ab', 32), 'created_utc' => '2026-11-04 09:00:00',
            'attribution' => $json];
        $sealed = $data->seal($row);

        self::assertStringStartsWith('v2:', $sealed['attribution']);
        self::assertStringNotContainsString('198.51.100.7', $sealed['attribution']);
        self::assertSame($json, $data->open($sealed)['attribution']);
    }

    public function testTheLargestRecordTheLimitsAllowOpensAgain(): void
    {
        $long = str_repeat("\u{1F600}", 5000);
        $query = array_fill_keys(Attribution::PARAMETERS, $long);
        $uri = '/' . str_repeat('p', 9000) . '?' . http_build_query($query);
        $state = Attribution::visit(null, ['uri' => $uri, 'referrer' => 'https://a.example.org/' . $long, 'host' => self::HOST, 'query' => $query,
            'ip' => '2001:db8::1'], $this->at('2026-11-16 08:00:00'));
        $query['utm_source'] = 'x' . $long;
        $state = Attribution::visit($state, ['uri' => $uri, 'referrer' => 'https://b.example.org/' . $long, 'host' => self::HOST, 'query' => $query,
            'ip' => '2001:db8::1'], $this->at('2026-11-16 08:01:00'));
        $record = Attribution::record($state, $this->submit(['user_agent' => $long, 'accept_language' => $long,
            'referrer' => 'https://www.example.test/' . $long]), $this->at('2026-11-16 08:02:00'));
        $json = Attribution::encode($record);

        self::assertLessThanOrEqual(Attribution::MAX_RECORD_BYTES, \strlen($json), 'A whole record stays within its budget, so many rows fit in memory');
        self::assertSame($record, Attribution::decode($json), 'The largest record opens again');
        self::assertSame(mb_substr($long, 0, Attribution::FIT_LENGTH), $record['user_agent'], 'Too large a record keeps the start of each value');
        self::assertSame('2001:db8::1', $record['landing_ip']);

        // An ordinary record keeps every value at its full length.
        $ordinary = Attribution::record(null, $this->submit(['user_agent' => str_repeat('a', 2000)]), $this->at('2026-11-16 08:02:00'));
        self::assertSame(2000, \strlen($ordinary['user_agent']));
    }

    public function testDecodeRejectsAnythingButARecord(): void
    {
        foreach ([null, '', 'not json', '[1,2]', '"text"', '{"version":2}', str_repeat(' ', Attribution::MAX_RECORD_BYTES + 1)] as $value) {
            self::assertNull(Attribution::decode($value));
        }
    }

    public function testClientIsDerivedFromTheUserAgent(): void
    {
        $cases = [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => ['mobile', 'Safari', 'iOS'],
            'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' => ['tablet', 'Safari', 'iPadOS'],
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36' => ['mobile', 'Samsung Internet', 'Android'],
            'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36' => ['tablet', 'Chrome', 'Android'],
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0' => ['desktop', 'Edge', 'Windows'],
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.6; rv:132.0) Gecko/20100101 Firefox/132.0' => ['desktop', 'Firefox', 'macOS'],
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 OPR/114.0.0.0' => ['desktop', 'Opera', 'Linux'],
            'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' => ['desktop', 'Chrome', 'ChromeOS'],
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' => ['bot', 'Other', 'Other'],
            '' => ['unknown', '', ''],
        ];

        foreach ($cases as $agent => $expected) {
            $client = Attribution::client($agent);
            self::assertSame($expected, [$client['device'], $client['browser'], $client['os']], $agent);
        }
    }

    public function testEveryFieldIsItsOwnCsvColumn(): void
    {
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_medium=paid&utm_campaign=c1&gclid=G', 'https://www.linkedin.com/x'),
            $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/lp?utm_source=newsletter&utm_campaign=c2', 'https://mail.example.org/'), $this->at('2026-11-16 09:00:00'));
        $flat = Attribution::flatten(Attribution::record($state, $this->submit(), $this->at('2026-11-16 09:30:00')));

        self::assertSame(Attribution::columns(), array_keys($flat));
        self::assertSame('linkedin', $flat['first_utm_source']);
        self::assertSame('paid', $flat['first_utm_medium']);
        self::assertSame('c1', $flat['first_utm_campaign']);
        self::assertSame('G', $flat['first_gclid']);
        self::assertSame('www.linkedin.com', $flat['first_referrer_host']);
        self::assertSame('https://www.linkedin.com/x', $flat['first_referrer']);
        self::assertSame('newsletter', $flat['last_utm_source']);
        self::assertSame('c2', $flat['last_utm_campaign']);
        self::assertSame('198.51.100.7', $flat['booking_ip']);
        self::assertSame('192.0.2.10', $flat['landing_ip']);
        self::assertSame('Windows', $flat['os']);
        self::assertSame(array_fill_keys(Attribution::columns(), ''), Attribution::flatten(null), 'A booking without a record has empty columns');
    }

    public function testCampaignOfTheAggregateIsTheLastTouchCappedAndHasNoPersonalField(): void
    {
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_medium=paid&utm_campaign=c1', 'https://www.linkedin.com/'),
            $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/lp?utm_source=' . str_repeat('s', 300) . '&utm_campaign=c2&mc_eid=PERSON', 'https://mail.example.org/'),
            $this->at('2026-11-16 09:00:00'));
        $campaign = Attribution::campaign(Attribution::record($state, $this->submit(), $this->at('2026-11-16 09:30:00')));

        self::assertSame(['utm_source', 'utm_medium', 'utm_campaign', 'referrer_host'], array_keys($campaign));
        self::assertSame(str_repeat('s', Attribution::AGGREGATE_LENGTH), $campaign['utm_source']);
        self::assertSame('', $campaign['utm_medium']);
        self::assertSame('c2', $campaign['utm_campaign']);
        self::assertSame('mail.example.org', $campaign['referrer_host']);
        self::assertSame(['utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'referrer_host' => ''], Attribution::campaign(null));
    }

    public function testTheStatisticsNeverKeepAnAddressOrANumberAVisitorPutIntoALink(): void
    {
        $state = Attribution::visit(null, $this->request('/lp?utm_source=' . rawurlencode('Anna.Muster@example.org') . '&utm_medium=sms'
            . '&utm_campaign=' . rawurlencode('call +41 99 123 45 67') . '&utm_term=kept', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $campaign = Attribution::campaign(Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00')));

        self::assertSame(Attribution::REDACTED, $campaign['utm_source'], 'An e-mail address is not kept');
        self::assertSame('sms', $campaign['utm_medium']);
        self::assertSame(Attribution::REDACTED, $campaign['utm_campaign'], 'A telephone number is not kept');
        self::assertSame('www.linkedin.com', $campaign['referrer_host']);

        $ordinary = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_campaign=kmu-it-2026-11', 'https://www.linkedin.com/'),
            $this->at('2026-11-16 08:00:00'));
        self::assertSame('kmu-it-2026-11', Attribution::campaign(Attribution::record($ordinary, $this->submit(), $this->at('2026-11-16 08:30:00')))['utm_campaign'],
            'An ordinary campaign name with a date stays');

        $forms = ['099-123-45-67' => true, '+41-99-123-45-67' => true, '0041 99 123 45 67' => true, '(099) 123.45.67' => true,
            'launch-2026-11-16' => false, 'q4-2026' => false, 'webinar-20261116' => false];
        foreach ($forms as $value => $redacted) {
            $visit = Attribution::visit(null, $this->request('/lp?utm_campaign=' . rawurlencode($value), 'https://www.linkedin.com/'),
                $this->at('2026-11-16 08:00:00'));
            self::assertSame($redacted ? Attribution::REDACTED : $value,
                Attribution::campaign(Attribution::record($visit, $this->submit(), $this->at('2026-11-16 08:30:00')))['utm_campaign'], $value);
        }
    }

    public function testTheCrmReceivesTheFiveParametersOfOneVisitOnly(): void
    {
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_medium=paid&utm_campaign=c1&utm_content=a&utm_term=t1',
            'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/lp?utm_source=google&utm_campaign=' . str_repeat('c', 300) . '&gclid=CLICK',
            'https://www.google.com/'), $this->at('2026-11-16 09:00:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 09:30:00'));

        $last = Attribution::utm($record);
        self::assertSame(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'], array_keys($last));
        self::assertSame(['google', '', str_repeat('c', 255), '', ''], array_values($last), 'Never mixed with the first visit, capped at 255');
        self::assertSame(['linkedin', 'paid', 'c1', 'a', 't1'], array_values(Attribution::utm($record, true)));

        $referrerOnly = Attribution::visit($state, $this->request('/lp', 'https://news.example.org/'), $this->at('2026-11-16 09:10:00'));
        self::assertSame('linkedin', Attribution::utm(Attribution::record($referrerOnly, $this->submit(), $this->at('2026-11-16 09:30:00')))['utm_source'],
            'A last visit without the five parameters falls back to the first one');

        $personal = Attribution::visit(null, $this->request('/lp?utm_source=' . rawurlencode('anna@example.org') . '&utm_term='
            . rawurlencode('099 123 45 67') . '&utm_medium=email', 'https://mail.example.org/'), $this->at('2026-11-16 08:00:00'));
        $values = Attribution::utm(Attribution::record($personal, $this->submit(), $this->at('2026-11-16 08:30:00')));
        self::assertSame([Attribution::REDACTED, 'email', Attribution::REDACTED], [$values['utm_source'], $values['utm_medium'], $values['utm_term']]);
        self::assertSame(array_fill_keys(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'], ''), Attribution::utm(null));

        // Cutting to the output length never hides an address or a number beyond the cut.
        foreach ([255, Attribution::AGGREGATE_LENGTH] as $max) {
            self::assertSame(Attribution::REDACTED, Attribution::campaignValue(str_repeat('a', $max - 8) . '0991234567', $max));
            self::assertSame(Attribution::REDACTED, Attribution::campaignValue(str_repeat('a', $max - 2) . 'name@example.org', $max));
            self::assertSame(str_repeat('a', $max), Attribution::campaignValue(str_repeat('a', $max + 20), $max));
        }
        // An oversized record is cut to FIT_LENGTH per value: a campaign value is checked whole first.
        $query = static function (string $term): string {
            $parts = [];
            foreach (Attribution::PARAMETERS as $name) {
                $parts[] = $name . '=' . ($name === 'utm_term' ? rawurlencode($term) : str_repeat('v', Attribution::MAX_LENGTH));
            }
            return '/lp?' . implode('&', $parts);
        };
        $term = str_repeat('a', Attribution::FIT_LENGTH - 8) . '0991234567' . str_repeat('b', 1780);
        $big = Attribution::visit(null, $this->request($query($term), 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $big = Attribution::visit($big, $this->request($query($term) . '&x=1', 'https://news.example.org/'), $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($big, $this->submit(), $this->at('2026-11-16 08:30:00'));
        self::assertSame(Attribution::REDACTED, $record['last_touch']['parameters']['utm_term'], 'Stored redacted, not cut to a partial number');
        self::assertSame(Attribution::REDACTED, Attribution::utm($record)['utm_term']);
        self::assertSame(Attribution::FIT_LENGTH, mb_strlen($record['last_touch']['parameters']['utm_source']), 'The record was cut to fit');

        $long = Attribution::visit(null, $this->request('/lp?utm_campaign=' . str_repeat('x', 95) . rawurlencode('anna@example.org'),
            'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        self::assertSame(Attribution::REDACTED, Attribution::campaign(Attribution::record($long, $this->submit(),
            $this->at('2026-11-16 08:30:00')))['utm_campaign'], 'The statistics check the value before cutting it');
    }

    /**
     * Values a link can carry that show an e-mail address or a telephone number only once they are
     * decoded: each must leave the record as `(redacted)`.
     *
     * @return  array<string, array{0: string}>
     */
    public static function encodedPersonalValues(): array
    {
        $digits = static fn (string $number, bool $upper): string => implode('', array_map(
            static fn (string $char): string => '%' . ($upper ? strtoupper(bin2hex($char)) : bin2hex($char)), str_split($number)));
        $nested = 'anna@example.org';

        for ($layer = 0; $layer < 12; $layer++) {
            $nested = rawurlencode($nested);
        }

        return [
            'address, %40' => ['anna%40example.org'],
            'address, every character encoded in lower case' => [strtolower($digits('anna@example.org', false))],
            'address, every character encoded in upper case' => [$digits('anna@example.org', true)],
            'address, encoded twice' => ['anna%2540example.org'],
            'address, encoded three times' => ['anna%252540example.org'],
            'address, mixed plain and encoded' => ['%61nna%40ex%61mple.org'],
            'address, full-width at sign' => ['anna%EF%BC%A0example.org'],
            'address, full-width at sign in lower case' => ['anna%ef%bc%a0example.org'],
            'address, small at sign unencoded' => ["anna\u{FE6B}example.org"],
            'address, %u0040' => ['anna%u0040example.org'],
            'address, numeric character reference' => ['anna&#64;example.org'],
            'address, hexadecimal character reference' => ['anna&#x40;example.org'],
            'address, named character reference' => ['anna&commat;example.org'],
            'address, character reference without semicolon' => ['anna&#64example.org'],
            'address, hexadecimal character reference without semicolon' => ['anna&#x40.example.org'],
            'address, encoded character reference' => ['anna%26%2364%3Bexample.org'],
            'address, next to bytes that are no UTF-8' => ['anna%FF%40example.org'],
            'address, character reference next to bytes that are no UTF-8' => ['anna%FF&#64;example.org'],
            'address, encoded percent sign of its escape' => ['anna&#37;40example.org'],
            'address, more layers than are opened' => [$nested],
            'number, runs of encoded spaces' => ['099%20%20%20123%20%20%2045%20%20%2067'],
            'number, encoded digits in lower case' => [$digits('0991234567', false)],
            'number, encoded digits in upper case' => [$digits('+41991234567', true)],
            'number, encoded digits encoded again' => [rawurlencode($digits('0991234567', true))],
            'number, some digits encoded' => ['09%39123%34567'],
            'number, encoded spaces' => ['099%20123%2045%2067'],
            'number, plus signs for spaces' => ['099+123+45+67'],
            'number, encoded hyphens in both cases' => ['099%2D123%2d45%2D67'],
            'number, encoded plus and spaces' => ['%2B41%2099%20123%2045%2067'],
            'number, mixed separators and encodings' => ['09%39 123%2045+67'],
            'number, control characters between the digits' => ['099%0A123%0945%0D67'],
            'number, no-break spaces between the digits' => ['099%C2%A0123%C2%A045%C2%A067'],
            'number, digits of another script' => [rawurlencode("\u{0660}\u{0669}\u{0669}\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}\u{0667}")],
            'number, next to bytes that are no UTF-8' => ['%FF099%20123%2045%2067'],
            'number, no-break spaces next to bytes that are no UTF-8' => ['%FF099%C2%A0123%C2%A045%C2%A067'],
            'number, digits of another script next to bytes that are no UTF-8' => ['%FF' . rawurlencode("\u{0660}\u{0669}\u{0669}\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}\u{0667}") . '%C0'],
            'number, bytes that are no UTF-8 between the digits' => ['099%FF123%C3%2845%FE67'],
            'address, full-width at sign next to bytes that are no UTF-8' => ['%C0anna%EF%BC%A0example.org%FF'],
            'number, decimal references of control characters' => ['099&#1;123&#1;45&#1;67'],
            'number, references of line break, tab and return' => ['099&#10;123&#9;45&#13;67'],
            'number, hexadecimal references of control characters' => ['099&#x1;123&#xA;45&#x0D;67'],
            'number, control references without semicolon' => ['099&#10 123&#9 45&#13 67'],
            'number, percent-encoded control references' => ['099%26%231%3B123%26%2310%3B45%26%23x9%3B67'],
            'number, control references encoded twice' => [rawurlencode('099%26%231%3B123%26%2310%3B45%26%23x9%3B67')],
            'number, references of digits' => ['&#48;&#57;&#57;&#49;&#50;&#51;&#52;&#53;&#54;&#55;'],
            'number, references of digits with leading zeros' => ['&#x0000030;&#00057;&#x39;123&#0000052;567'],
            'number, references of code points that do not exist between the digits' => ['099&#0;123&#x110000;45&#xD800;67&#99999999999;89'],
            'number, named references between the digits' => ['099&Tab;123&NewLine;45&nbsp;67'],
            'number, unknown named references between the digits' => ['099&zzz;123&zzz;45&zzz;67'],
            'number, spaces around hyphens' => ['099 - 123 - 45 - 67'],
            'number, encoded spaces around dashes' => ['099%20%E2%80%93%20123%20%E2%80%93%2045%20%E2%80%93%2067'],
            'number, full-width brackets and dots' => [rawurlencode("\u{FF08}099\u{FF09}123\u{FF0E}45\u{FF0E}67")],
            'number, underscores and commas' => ['099_123,45:67'],
            'number, full-width digits' => [rawurlencode("\u{FF10}\u{FF19}\u{FF19}\u{FF11}\u{FF12}\u{FF13}\u{FF14}\u{FF15}\u{FF16}\u{FF17}")],
            'number, zero-width characters between the digits' => ['0%E2%80%8B9%E2%80%8B9%E2%80%8B1%E2%80%8B2%E2%80%8B3%E2%80%8B4%E2%80%8B5%E2%80%8B6'],
            'number, mathematical digits as pairs of surrogate escapes' => [str_repeat('\uD835\uDFCE', 10)],
            'number, mathematical digits as pairs of percent-u surrogate escapes' => [str_repeat('%uD835%uDFCF', 10)],
            'number, mathematical digits as mixed pairs of surrogate escapes' => [str_repeat('%ud835\udfd0', 10)],
            'number, surrogate pairs encoded again' => [rawurlencode(str_repeat('\uD835\uDFCE', 10))],
            'number, mathematical digits as braced escapes' => [str_repeat('\u{1D7CE}', 10)],
            'number, single surrogates between the digits' => ['099\uD835123\uDFCE45%uD83567'],
            'number, braced escapes of digits' => ['\u{30}\u{39}\u{39}\u{31}\u{32}\u{33}\u{34}\u{35}\u{36}\u{37}'],
            'address, escape split by a combining grapheme joiner' => ['anna%4%CD%8F0example.org'],
            'address, escape split by a variation selector' => ['anna%4%EF%B8%8F0example.org'],
            'address, escape split by a combining accent' => ['anna%4%CC%810example.org'],
            'address, escape split by a filler that counts as a letter' => ['anna%4%E3%85%A40example.org'],
            'number, digits split by variation selectors' => ['0%EF%B8%8F9%EF%B8%8F9%EF%B8%8F1%CD%8F2%CD%8F3%CD%8F4567'],
            'address, braced escape with leading zeros' => ['anna\u{0000040}example.org'],
            'address, braced escape with many leading zeros' => ['anna\u{' . str_repeat('0', 40) . '40}example.org'],
            'number, braced escapes with leading zeros' => [str_repeat('\u{00000037}', 10)],
            'address, named reference behind two references' => ['anna&amp;amp;commat;example.org'],
            'address, named reference behind one reference' => ['anna&amp;commat;example.org'],
            'address, named reference' => ['anna&commat;example.org'],
            'address, named reference behind a percent-encoded reference' => ['anna%26amp%3Bcommat%3Bexample.org'],
            'number, named references of digits behind a reference' => ['099&amp;Tab;123&amp;amp;nbsp;45&amp;zzz;67'],
            'number, inside an encoded unknown reference' => ['%26%30%39%39%31%32%33%34%35%36%37%3B'],
            'number, inside an unknown reference' => ['&0991234567;'],
            'number, inside an unknown reference encoded twice' => ['%2526%2530%2539%2539%2531%2532%2533%2534%2535%2536%2537%253B'],
            'number, split over two unknown references' => ['%2609912%3B%2634567%3B'],
            'number, reference whose digits run into a percent escape' => ['099&#49%32;34567'],
            'number, reference whose digits run into a backslash escape' => ['099&#49\u0032;34567'],
            'address, percent escape whose digits come from a reference' => ['anna%4&#48;example.org'],
            'address, percent escape whose digits come from a backslash escape' => ['anna%4\u0030example.org'],
            'address, percent sign as a reference' => ['anna&#37;40example.org'],
            'address, percent sign as a named reference' => ['anna&percnt;40example.org'],
            'address, ampersand of a reference as a backslash escape' => ['anna\u0026#64;example.org'],
            'number, reference ended by an encoded tab' => ['099&#49%09234567'],
            'number, reference ended by an encoded line break' => ['099&#49%0A234567'],
            'number, reference ended by the reference of a tab' => ['099&#49&#9;234567'],
            'number, reference ended by a named tab' => ['099&#49&Tab;234567'],
            'number, reference ended by an encoded space' => ['099&#49%20234567'],
            'number, reference ended by a no-break space' => ['099&#49%C2%A0234567'],
            'address, ampersand reference without semicolon' => ['anna&amp#64;example.org'],
            'address, ampersand reference without semicolon before a percent escape' => ['anna&amp%2364;example.org'],
            'number, reference ended by a raw tab' => ["099&#49\t234567"],
            'number, reference ended by a raw line break' => ["099&#49\n234567"],
            'number, reference ended by a raw return and line break' => ["099&#49\r\n234567"],
            'number, reference ended by a raw line separator' => ["099&#49\u{2028}234567"],
            'number, no-break spaces as references without semicolon' => ['099&nbsp123&nbsp45&nbsp67'],
            'number, soft hyphens as references without semicolon' => ['099&shy123&shy45&shy67'],
            'number, superscript digits as references without semicolon' => ['&sup1&sup2&sup3&sup1&sup2&sup3&sup1&sup2&sup3'],
            'address, ampersand reference as the start of a longer word' => ['anna&ampamp;commat;example.org'],
            'address, ampersand reference in capitals without semicolon' => ['anna&AMPcommat;example.org'],
            'address, ampersand references without semicolon three deep' => ['anna&ampampamp#64;example.org'],
            'number, complete references that begin like one without semicolon' => ['099&notin;123&notin;45&notin;67'],
            'number, complete references that begin like the multiplication sign' => ['099&timesbar;123&timesbar;45&timesbar;67'],
            'number, complete references that begin like the division sign' => ['099&divideontimes;123&divideontimes;45&divideontimes;67'],
            'number, such a reference behind another reference' => ['099&amp;notin;123&amp;notin;45&amp;notin;67'],
            'address, escape split by an encoded space' => ['anna%4%200example.org'],
            'address, escape split by a space' => ['anna%4 0example.org'],
            'address, escape split by an encoded no-break space' => ['anna%4%C2%A00example.org'],
            'address, escape split by the reference of a space' => ['anna%4&#32;0example.org'],
            'address, escape split by the named reference of a no-break space' => ['anna%4&nbsp;0example.org'],
            'address, escape split by an unknown reference of one letter' => ['anna%4&z;0example.org'],
            'address, escape split by an unknown reference of two letters' => ['anna%4&zz;0example.org'],
            'address, escape split by an unknown reference of 32 characters' => ['anna%4&' . str_repeat('z', 32) . ';0example.org'],
            'address, escape split by an unknown reference of 33 characters' => ['anna%4&' . str_repeat('z', 33) . ';0example.org'],
            'address, escape split by an unknown reference of 200 characters' => ['anna%4&' . str_repeat('z', 200) . ';0example.org'],
            'address, escape split by an unknown reference that begins with a digit' => ['anna%4&1z;0example.org'],
            'number, escapes split by encoded spaces' => ['099%3%201%3%C2%A02%33%34%35%36%37'],
            'address, escape split by a zero-width character' => ['anna%4%E2%80%8B0example.org'],
            'address, escape split by a byte that is no UTF-8' => ['anna%4%FF0example.org'],
            'address, escape split by an unknown reference' => ['anna%4&zzz;0example.org'],
            'address, escape split by a control reference' => ['anna%4&#1;0example.org'],
            'address, escape split twice over' => ['anna%2%E2%80%8B540example.org'],
            'number, escapes split by a zero-width character' => ['099%3%E2%80%8B1%3%E2%80%8B2%33%34%35%36%37'],
            'number, escapes split by a byte that is no UTF-8' => ['099%3%FF1%3%C02%33%34%35%36%37'],
            'number, half a surrogate pair behind another encoding' => ['12345678\uD835%5CuDFCE'],
            'number, half a surrogate pair alone' => ['12345678%uD835'],
            'number, half a surrogate pair as a reference' => ['12345678&#xD835;&#57294;'],
            'address, backslash escape of the at sign' => ['anna\u0040example.org'],
            'address, hexadecimal backslash escape of the at sign' => ['anna\x40example.org'],
            'address, reference with leading zeros' => ['anna&#x0000040;example.org'],
        ];
    }

    #[DataProvider('encodedPersonalValues')]
    public function testAnEncodedAddressOrNumberNeverLeavesTheRecord(string $value): void
    {
        $record = fn (string $uri): array => Attribution::record(Attribution::visit(null, $this->request($uri, 'https://www.linkedin.com/'),
            $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00'));

        self::assertSame(Attribution::REDACTED, Attribution::campaignValue($value, 255));
        self::assertSame(Attribution::REDACTED, Attribution::campaignValue($value, Attribution::AGGREGATE_LENGTH));
        self::assertSame(Attribution::REDACTED, Attribution::campaignValue('spring-' . $value . '-sale', 255), 'Inside other text');

        // The query string: the campaign parameters for the CRM and for the statistics.
        $query = $record('/lp?utm_source=linkedin&utm_campaign=' . rawurlencode($value) . '&utm_term=' . rawurlencode('kept ' . $value));
        self::assertSame(Attribution::clean($value), $query['last_touch']['parameters']['utm_campaign'], 'The encrypted record keeps what the link carried');
        self::assertSame(['linkedin', Attribution::REDACTED, Attribution::REDACTED],
            [Attribution::utm($query)['utm_source'], Attribution::utm($query)['utm_campaign'], Attribution::utm($query)['utm_term']]);
        self::assertSame(Attribution::REDACTED, Attribution::campaign($query)['utm_campaign']);

        // The path: the landing page for the CRM, of a campaign visit and of a direct one.
        if (!str_contains($value, '&') && !str_contains($value, '#')) {
            self::assertSame(Attribution::REDACTED, Attribution::origin($record('/user/' . $value . '/termin?utm_source=linkedin'))['landing']);
            self::assertSame(Attribution::REDACTED, Attribution::origin(Attribution::record(Attribution::visit(null,
                $this->request('/user/' . $value), $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00')))['landing']);
        }
    }

    public function testAnEncodedValueWithoutAnAddressOrNumberStaysAsItWasStored(): void
    {
        foreach (['spring%20sale', 'caf%C3%A9', '50%25-off', '100%', 'a%2Bb', 'q&amp;a', 'launch-2026-11-16', 'webinar%2D20261116', '%32%30%32%36%31%31%31%36', 'launch%2D%32%30%32%36%2D11%2D16', '&#50&#48&#50&#54&#49&#49&#49&#54', '%u0032%u0030%u0032%u0036-11-16', 'sale\u0032\u0030\u0032\u0036', '%2532%2530%2532%2536%2531%2531',
            '%u00E9t%u00E9', 'tom &amp; anna', '0', 'r%E9sum%E9'] as $value) {
            self::assertSame($value, Attribution::campaignValue($value, 255), $value);
        }

        $record = Attribution::record(Attribution::visit(null, $this->request('/de/caf%C3%A9/erstgespr%c3%a4ch?utm_source=linkedin',
            'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00'));
        self::assertSame('/de/caf%C3%A9/erstgespr%c3%a4ch', Attribution::origin($record)['landing'], 'An ordinary encoded path is sent unchanged');
    }

    public function testAnOversizedRecordIsCheckedDecodedBeforeItIsCut(): void
    {
        $query = static function (string $term): string {
            $parts = [];
            foreach (Attribution::PARAMETERS as $name) {
                $parts[] = $name . '=' . ($name === 'utm_term' ? rawurlencode($term) : str_repeat('v', Attribution::MAX_LENGTH));
            }
            return '/lp?' . implode('&', $parts);
        };
        // The address begins before the cut and its «@» is encoded: cutting alone would keep its start.
        $term = str_repeat('a', Attribution::FIT_LENGTH - 8) . 'anna.muster%40example.org' . str_repeat('b', 1770);
        $big = Attribution::visit(null, $this->request($query($term), 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $big = Attribution::visit($big, $this->request($query($term) . '&x=1', 'https://news.example.org/'), $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($big, $this->submit(), $this->at('2026-11-16 08:30:00'));

        self::assertSame(Attribution::FIT_LENGTH, mb_strlen($record['last_touch']['parameters']['utm_source']), 'The record was cut to fit');
        self::assertSame(Attribution::REDACTED, $record['last_touch']['parameters']['utm_term']);
        self::assertSame(Attribution::REDACTED, $record['first_touch']['parameters']['utm_term']);
        self::assertSame(Attribution::REDACTED, Attribution::utm($record)['utm_term']);
    }

    public function testATextTooLongToBeKeptIsCheckedWholeBeforeItIsCut(): void
    {
        $filler = str_repeat('a', Attribution::MAX_LENGTH - 4);

        // The cut alone would keep «anna» or «0991» and drop the rest, which nothing recognises later.
        foreach (['anna@example.org', 'anna%40example.org', 'anna%2540example.org', '0991234567', '099%20123%2045%2067', '%30%39%39%31%32%33%34%35%36%37'] as $personal) {
            $state = Attribution::visit(null, $this->request('/lp?utm_campaign=' . $filler . $personal, 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
            $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));

            self::assertSame(Attribution::REDACTED, $record['last_touch']['parameters']['utm_campaign'], $personal);
            self::assertSame(Attribution::REDACTED, $record['last_touch']['landing_url'], $personal);
            self::assertSame(Attribution::REDACTED, Attribution::utm($record)['utm_campaign'], $personal);
            self::assertStringNotContainsString('anna', (string) json_encode($record), $personal);
            self::assertStringNotContainsString('099', (string) json_encode($record), $personal);

            $path = Attribution::visit(null, $this->request('/' . $filler . $personal . '/termin', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
            $record = Attribution::record($path, $this->submit(), $this->at('2026-11-16 08:30:00'));

            self::assertSame(Attribution::REDACTED, $record['last_touch']['landing_url'], $personal);
            self::assertSame(Attribution::REDACTED, Attribution::origin($record)['landing'], $personal);
        }

        // The host of a referrer is read whole and checked whole before it is cut to 255 characters.
        foreach (['anna%40example.org', 'anna%2540example', '0991234567', '%30%39%39%31%32%33%34%35%36%37'] as $personal) {
            $referrer = 'https://' . str_repeat('h', 251) . $personal . '.example.org/' . str_repeat('p', 3000);
            self::assertSame(Attribution::REDACTED, Attribution::host($referrer), $personal);
            $state = Attribution::visit(null, $this->request('/lp', $referrer), $this->at('2026-11-16 08:00:00'));
            $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));
            self::assertStringNotContainsString('anna', (string) json_encode($record), $personal);
            self::assertStringNotContainsString('099', (string) json_encode($record), $personal);
            self::assertStringNotContainsString('anna', (string) json_encode(Attribution::origin($record)), $personal);
            self::assertStringNotContainsString('099', (string) json_encode(Attribution::origin($record)), $personal);
        }
        self::assertSame(str_repeat('h', 255), Attribution::host('https://' . str_repeat('h', 300) . '/'), 'A long host without one is cut as before');
        self::assertSame('news.example.org', Attribution::host('https://News.Example.org/' . str_repeat('p', 5000)), 'The host of a long URL is still read');

        // A run of thousands of digits is found like any other number: the check does not give up on it.
        foreach ([str_repeat('7', 10000), str_repeat('7-', 10000), str_repeat('%37', 10000)] as $digits) {
            $state = Attribution::visit(null, $this->request('/lp?utm_campaign=' . $digits, 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
            $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));

            self::assertSame(Attribution::REDACTED, $record['last_touch']['parameters']['utm_campaign']);
            self::assertSame(Attribution::REDACTED, $record['last_touch']['landing_url']);
            self::assertSame(Attribution::REDACTED, Attribution::campaignValue($digits, 255));
        }

        // A long text without an address or number is cut as before.
        $state = Attribution::visit(null, $this->request('/lp?utm_campaign=' . $filler . 'spring-sale', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));

        self::assertSame($filler . 'spri', $record['last_touch']['parameters']['utm_campaign']);
        self::assertSame(Attribution::MAX_LENGTH, mb_strlen($record['last_touch']['landing_url']));
    }

    public function testACampaignCalledZeroNamesTheSameVisitForTheParametersAndTheOrigin(): void
    {
        $state = Attribution::visit(null, $this->request('/first?utm_campaign=spring', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/second?utm_campaign=0', 'https://www.google.com/'), $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));

        self::assertSame('0', Attribution::utm($record)['utm_campaign']);
        self::assertSame(['channel' => 'google', 'referrer' => 'google.com', 'landing' => '/second'], Attribution::origin($record),
            'The origin is of the visit the parameters are of');
        self::assertSame('spring', Attribution::utm($record, true)['utm_campaign']);
        self::assertSame(['channel' => 'linkedin', 'referrer' => 'linkedin.com', 'landing' => '/first'], Attribution::origin($record, true));

        // The other way round: the first visit carries only «0», the last one a name.
        $state = Attribution::visit(null, $this->request('/first?utm_term=0', 'https://www.bing.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/second?utm_campaign=autumn', 'https://www.google.com/'), $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));
        self::assertSame('0', Attribution::utm($record, true)['utm_term']);
        self::assertSame(['channel' => 'bing', 'referrer' => 'bing.com', 'landing' => '/first'], Attribution::origin($record, true));
    }

    public function testLinesForTheHostAreLabelledAndLeaveOutEmptyValues(): void
    {
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_campaign=c1', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $lines = Attribution::lines(Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00')), static fn (string $key): string => '[' . $key . ']');
        $labels = array_column($lines, 0);
        $values = array_column($lines, 1, 0);

        self::assertSame(['[COM_APPOINTMENTS_ATTRIBUTION_CHANNEL]', '[COM_APPOINTMENTS_CLOSE_ORIGIN_LINKEDIN]'], $lines[0], 'The channel comes first');
        self::assertContains('[COM_APPOINTMENTS_ATTRIBUTION_FIRST_SEEN]', $labels);
        self::assertSame('utm_source=linkedin, utm_campaign=c1', $values['[COM_APPOINTMENTS_ATTRIBUTION_FIRST_PARAMETERS]']);
        self::assertSame('https://www.linkedin.com/', $values['[COM_APPOINTMENTS_ATTRIBUTION_FIRST_REFERRER]']);
        self::assertSame('desktop, Chrome, Windows', $values['[COM_APPOINTMENTS_ATTRIBUTION_DEVICE]']);
        self::assertSame('198.51.100.7', $values['[COM_APPOINTMENTS_ATTRIBUTION_BOOKING_IP]']);
        self::assertNotContains('[COM_APPOINTMENTS_ATTRIBUTION_LAST_PARAMETERS]', $labels, 'The last touch is left out while it is the first');
        self::assertSame([], Attribution::lines(null, static fn (string $key): string => $key));
    }

    public function testMailsAndTheCalendarEntryShowOnlyTheChannelAndTheCampaignName(): void
    {
        $translate = static fn (string $key): string => ['COM_APPOINTMENTS_ATTRIBUTION_CAMPAIGN' => 'Campaign', 'COM_APPOINTMENTS_ATTRIBUTION_CHANNEL' => 'Channel',
            'COM_APPOINTMENTS_CLOSE_ORIGIN_EMAIL' => 'E-mail', 'COM_APPOINTMENTS_CLOSE_ORIGIN_GOOGLE' => 'Google search'][$key] ?? $key;
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin&utm_campaign=first-campaign&gclid=G-1', 'https://www.linkedin.com/feed/'),
            $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/lp?utm_source=newsletter&utm_campaign=last-campaign&mc_cid=MC-1', 'https://mail.example.org/'),
            $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));

        // The last touch, else the first.
        self::assertSame('last-campaign', Attribution::campaignName($record));
        $text = Attribution::text($record, $translate, '%s:');
        self::assertSame("Channel: E-mail\nCampaign: last-campaign", $text, 'The channel and the campaign name and nothing else');
        foreach (['198.51.100.7', '192.0.2.10', 'Chrome', 'Windows', 'desktop', 'linkedin', 'mail.example.org', 'G-1', 'MC-1', 'de-CH', '/lp', 'newsletter'] as $hidden) {
            self::assertStringNotContainsString($hidden, $text, 'Never in a mail or calendar entry: ' . $hidden);
        }

        $noLastCampaign = $record;
        $noLastCampaign['last_touch']['parameters'] = ['utm_source' => 'newsletter'];
        self::assertSame('first-campaign', Attribution::campaignName($noLastCampaign), 'A last touch without a campaign falls back to the first');
        self::assertSame("Channel : E-mail\nCampaign : first-campaign", Attribution::text($noLastCampaign, $translate, '%s :'));

        // No campaign: the channel alone. No record: no line at all, not even a label.
        $direct = Attribution::record(Attribution::visit(null, $this->request('/lp', 'https://www.google.com/'), $this->at('2026-11-16 08:00:00')),
            $this->submit(), $this->at('2026-11-16 08:30:00'));
        self::assertSame('', Attribution::campaignName($direct));
        self::assertSame('Channel: Google search', Attribution::text($direct, $translate, '%s:'));
        self::assertSame('', Attribution::text(null, $translate, '%s:'));
    }

    public function testOriginNamesTheChannelTheReferringDomainAndTheLandingPathOfOneVisit(): void
    {
        $visit = fn (string $uri, string $referrer = ''): array => Attribution::record(Attribution::visit(null,
            $this->request($uri, $referrer), $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00'));
        $channel = static fn (array $record): string => Attribution::origin($record)['channel'];

        self::assertSame('google', $channel($visit('/lp', 'https://www.google.ch/')));
        self::assertSame('google', $channel($visit('/lp?gclid=G-1')));
        self::assertSame('bing', $channel($visit('/lp', 'https://www.bing.com/search?q=x')));
        self::assertSame('bing', $channel($visit('/lp?msclkid=M-1')));
        self::assertSame('linkedin', $channel($visit('/lp', 'https://lnkd.in/abc')));
        self::assertSame('linkedin', $channel($visit('/lp?utm_source=LinkedIn&utm_medium=social')));
        self::assertSame('email', $channel($visit('/lp?utm_source=newsletter')));
        self::assertSame('email', $channel($visit('/lp?utm_medium=e-mail&utm_source=google')), 'A mailing wins over its source name');
        self::assertSame('email', $channel($visit('/lp', 'https://mail.google.com/')), 'Webmail is a mail, not a search');
        self::assertSame('other_website', $channel($visit('/lp', 'https://partner.example.org/page?id=5')));
        self::assertSame('other_website', $channel($visit('/lp?utm_source=facebook', 'https://l.facebook.com/')));
        // An unrecognised campaign source without a referring site cannot be told: unknown, not another website.
        self::assertSame(['channel' => 'unknown', 'referrer' => '', 'landing' => '/landing'],
            Attribution::origin($visit('/landing?utm_source=messe&utm_medium=flyer')));
        self::assertSame('unknown', $channel($visit('/lp?utm_source=facebook')));
        self::assertSame('linkedin', $channel($visit('/lp?utm_source=linkedin')), 'A recognised source stays without a referrer');
        self::assertSame('google', $channel($visit('/lp?utm_source=google&utm_medium=cpc')));
        self::assertSame('email', $channel($visit('/lp?utm_source=messe&utm_medium=newsletter')));
        // Any campaign mark without a recognised source and without a referring site is a campaign link
        // whose origin cannot be told: unknown, never direct.
        self::assertSame('unknown', $channel($visit('/lp?utm_campaign=winter')), 'utm_campaign alone');
        self::assertSame('unknown', $channel($visit('/lp?utm_medium=print&utm_content=a')));
        self::assertSame('unknown', $channel($visit('/lp?fbclid=F-1')), 'fbclid alone');
        self::assertSame('unknown', $channel($visit('/lp?ttclid=T-1')));
        self::assertSame('bing', $channel($visit('/lp?msclkid=M-2&utm_campaign=winter')), 'A recognised click ID stays');
        self::assertSame('other_website', $channel($visit('/lp?fbclid=F-2', 'https://l.facebook.com/')), 'With a referring site it stays another website');
        // Empty campaign values are no campaign mark: still direct.
        self::assertSame('direct', $channel($visit('/lp?utm_source=&utm_campaign=&fbclid=')), 'Empty values');
        self::assertSame('direct', $channel($visit('/lp?ref=x')));
        self::assertSame(['channel' => 'unknown', 'referrer' => '', 'landing' => ''], Attribution::origin(null));

        // Only the domain of the referring page and only the path of the landing page, never a query.
        $origin = Attribution::origin($visit('/landing?utm_source=partner&utm_campaign=c1', 'https://www.partner.example.org/blog/post?id=5&mail=a@b.ch'));
        self::assertSame(['channel' => 'other_website', 'referrer' => 'partner.example.org', 'landing' => '/landing'], $origin);
        self::assertSame('/start', Attribution::origin($visit('/start?x=1'))['landing'], 'A direct visit names its first page');
        self::assertSame(Attribution::REDACTED, Attribution::origin($visit('/user/max@example.org?a=1'))['landing']);

        // The same visit as the campaign parameters: the last one by default, the first on request.
        $state = Attribution::visit(null, $this->request('/first?utm_source=linkedin', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/second?utm_source=google&gclid=G-2', 'https://www.google.com/'), $this->at('2026-11-16 08:10:00'));
        $record = Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'));
        self::assertSame(['channel' => 'google', 'referrer' => 'google.com', 'landing' => '/second'], Attribution::origin($record));
        self::assertSame(['channel' => 'linkedin', 'referrer' => 'linkedin.com', 'landing' => '/first'], Attribution::origin($record, true));
    }

    public function testACallerFromCloseIsAChannelOfItsOwn(): void
    {
        $visit = fn (string $uri, string $referrer = ''): array => Attribution::record(Attribution::visit(null,
            $this->request($uri, $referrer), $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00'));
        $channel = static fn (array $record): string => Attribution::origin($record)['channel'];

        self::assertSame('caller', $channel($visit('/book?utm_source=close&utm_medium=caller')), 'The mark without a referrer');
        self::assertSame('caller', $channel($visit('/book?id=3&utm_source=Close&utm_medium=CALLER&utm_campaign=newsletter')), 'Case does not matter');
        self::assertSame('caller', $channel($visit('/book?utm_source=close&utm_medium=caller&gclid=G-1', 'https://www.google.com/')), 'The mark wins');

        // One half of the mark, a similar host or a customer's link from a Close mail is no caller.
        self::assertSame('unknown', $channel($visit('/book?utm_source=close')));
        self::assertSame('unknown', $channel($visit('/book?utm_medium=caller')));
        self::assertSame('unknown', $channel($visit('/book?utm_source=close&utm_medium=caller-list')));
        self::assertSame('email', $channel($visit('/book?utm_source=close&utm_medium=email')));
        self::assertSame('other_website', $channel($visit('/book', 'https://www.close.com/')));
        self::assertSame('other_website', $channel($visit('/book', 'https://app.close.com.example.org/')));
        self::assertSame('other_website', $channel($visit('/book', 'https://www.app.close.com/')));
        self::assertSame('direct', $channel($visit('/book')), 'A visit without any mark is not guessed');

        // The mark belongs to the last visit: an earlier campaign of the same browser does not hide it.
        $state = Attribution::visit(null, $this->request('/lp?utm_source=linkedin', 'https://www.linkedin.com/'), $this->at('2026-11-16 08:00:00'));
        $state = Attribution::visit($state, $this->request('/book?utm_source=close&utm_medium=caller'), $this->at('2026-11-16 08:10:00'));
        self::assertSame('caller', $channel(Attribution::record($state, $this->submit(), $this->at('2026-11-16 08:30:00'))));
    }

    /** A record stored before the channel existed: only the referrer names Close, and reading it is enough. */
    public function testAStoredBookingThatCameFromTheCloseApplicationShowsTheCallerWithoutAMigration(): void
    {
        $json = Attribution::encode(Attribution::record(Attribution::visit(null, $this->request('/book', 'https://app.close.com/'),
            $this->at('2026-11-16 08:00:00')), $this->submit(), $this->at('2026-11-16 08:30:00')));
        $stored = Attribution::decode($json);

        self::assertSame([], $stored['first_touch']['parameters']);
        self::assertSame(['channel' => 'caller', 'referrer' => 'app.close.com', 'landing' => '/book'], Attribution::origin($stored));
        self::assertSame('COM_APPOINTMENTS_CLOSE_ORIGIN_CALLER', Attribution::channelName($stored, static fn (string $key): string => $key));
        self::assertSame($json, Attribution::encode($stored), 'The stored record stays as it is');
    }

    public function testEveryChannelHasANameAndABookingWithoutARecordHasNone(): void
    {
        self::assertSame(Attribution::CHANNELS, array_keys(Attribution::CHANNEL_TEXTS));
        self::assertSame('', Attribution::channelName(null, static fn (string $key): string => $key));

        foreach (['de-DE', 'en-GB', 'fr-FR'] as $tag) {
            $strings = (string) file_get_contents(\dirname(__DIR__, 2) . '/administrator/language/' . $tag . '/com_appointments.ini');

            foreach ([...array_values(Attribution::CHANNEL_TEXTS), 'COM_APPOINTMENTS_ATTRIBUTION_CHANNEL'] as $key) {
                self::assertMatchesRegularExpression('/^' . $key . '="[^"]+"/m', $strings, $tag);
            }
        }
    }
}