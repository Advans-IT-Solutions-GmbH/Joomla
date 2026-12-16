<?php

use Advans\Component\Appointments\Administrator\Helper\FeedToken;
use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Service\FeedService;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Conference/RuntimeStubs.php';
require_once dirname(__DIR__, 2) . '/administrator/components/com_appointments/src/Service/FeedService.php';

final class FeedServiceTest extends TestCase
{
    #[DataProvider('invalidCredentials')]
    public function testInvalidCredentialsNeverLoadEventsOrBookings(string $scope, int $id, string $token, ?array $credential): void
    {
        $db = $this->getMockBuilder(DatabaseInterface::class)
            ->onlyMethods(get_class_methods(DatabaseInterface::class))
            ->addMethods(['createQuery', 'loadAssocList'])->getMock();
        $db->method('quoteName')->willReturnArgument(0);
        $db->expects(self::once())->method('createQuery')->willReturn(new class {
            public function select($value): self { return $this; }
            public function from($value): self { return $this; }
            public function where($value): self { return $this; }
            public function join(...$values): self { return $this; }
        });
        $db->expects(self::once())->method('setQuery')->willReturnSelf();
        $db->expects(self::once())->method('loadAssoc')->willReturn($credential);
        $db->expects(self::never())->method('loadAssocList');
        self::assertNull((new FeedService($db, new KeyProvider('feed-service-test-secret')))->download($scope, $id, $token, new DateTimeImmutable('2026-10-01T12:00:00Z')));
    }

    #[DataProvider('formerAddresses')]
    public function testAnAddressUnderTheFormerKeyIsMovedOnceOnly(string $token, bool $moved): void
    {
        $former = new KeyProvider('former-feed-test-secret');
        $active = new KeyProvider('feed-service-test-secret');
        $stored = FeedToken::digest($former->key(KeyProvider::PURPOSE_FEED_TOKEN), 'event', 1, str_repeat('a', 64));
        $log = new \stdClass();
        $log->set = [];
        $log->where = [];
        $db = $this->getMockBuilder(DatabaseInterface::class)
            ->onlyMethods(get_class_methods(DatabaseInterface::class))
            ->addMethods(['createQuery'])->getMock();
        $db->method('quoteName')->willReturnArgument(0);
        $db->method('quote')->willReturnCallback(static fn ($value): string => "'" . $value . "'");
        $db->method('setQuery')->willReturnSelf();
        $log->row = $stored;
        $db->method('loadResult')->willReturnCallback(static fn () => $log->row);
        $db->method('createQuery')->willReturnCallback(static fn () => new class ($log) {
            public function __construct(private \stdClass $log) {}
            public function update($value): self { return $this; }
            public function set($value): self { $this->log->set[] = $value; return $this; }
            public function where($value): self { $this->log->where[] = $value; return $this; }
        });
        $move = new \ReflectionMethod(FeedService::class, 'moveToActiveKey');

        self::assertSame($moved, $move->invoke(new FeedService($db, $active, $former), 'event', 1, $stored, $token));
        self::assertFalse($move->invoke(new FeedService($db, $active), 'event', 1, $stored, $token), 'Without an unfinished change');

        if (!$moved) {
            self::assertSame([], $log->set);

            return;
        }

        self::assertSame(["feed_token = '" . FeedToken::digest($active->key(KeyProvider::PURPOSE_FEED_TOKEN), 'event', 1, $token) . "'"], $log->set);
        self::assertSame(['id = 1'], $log->where);
        $log->row = FeedToken::digest($active->key(KeyProvider::PURPOSE_FEED_TOKEN), 'event', 1, $token);
        self::assertTrue($move->invoke(new FeedService($db, $active, $former), 'event', 1, $stored, $token), 'Another fetch moved it first');
        $log->row = FeedToken::unissued();
        self::assertFalse($move->invoke(new FeedService($db, $active, $former), 'event', 1, $stored, $token), 'A rotation at the same moment wins');
        self::assertCount(1, $log->set);
    }

    public static function formerAddresses(): array
    {
        return ['valid' => [str_repeat('a', 64), true], 'wrong' => [str_repeat('b', 64), false], 'malformed' => ['bad', false]];
    }

    public static function invalidCredentials(): array
    {
        $key = (new KeyProvider('feed-service-test-secret'))->key(KeyProvider::PURPOSE_FEED_TOKEN);
        $digest = FeedToken::digest($key, 'event', 1, str_repeat('a', 64));
        $stored = ['feed_token' => $digest, 'title' => 'Fixture'];
        $legacy = ['feed_token' => str_repeat('a', 64), 'title' => 'Fixture'];

        return [
            'wrong' => ['event', 1, str_repeat('b', 64), $stored],
            'stored digest as token' => ['event', 1, substr($digest, 3), $stored],
            'unconverted clear text' => ['event', 1, str_repeat('a', 64), $legacy],
            'malformed' => ['event', 1, 'bad', $stored],
            'unknown' => ['event', 1, str_repeat('a', 64), null],
            'invalid scope' => ['invalid', 1, str_repeat('a', 64), $stored],
            'missing ID' => ['event', 0, str_repeat('a', 64), $stored],
            'wrong host' => ['host', 1, str_repeat('b', 64), $stored],
            'digest of another scope' => ['host', 1, str_repeat('a', 64), $stored],
        ];
    }
}
