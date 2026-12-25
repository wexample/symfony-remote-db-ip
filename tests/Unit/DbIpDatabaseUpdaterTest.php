<?php

declare(strict_types=1);

namespace Wexample\SymfonyRemoteDbIp\Tests\Unit;

use Closure;
use DateTimeImmutable;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteGuard;
use Wexample\PhpRemote\Class\RemoteReporter;
use Wexample\PhpRemote\Enum\RemoteSignalKind;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteDbIp\DependencyInjection\WexampleSymfonyRemoteDbIpExtension;
use Wexample\SymfonyRemoteDbIp\EventSubscriber\DbIpAutoUpdateSubscriber;
use Wexample\SymfonyRemoteDbIp\Service\DbIpDatabaseUpdater;

final class DbIpDatabaseUpdaterTest extends TestCase
{
    use RemoteTestCaseTrait;

    private const string URL = 'https://db-ip.test/dbip-country-lite-%s.mmdb.gz';

    private string $directory;

    private string $database;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/db-ip-'.bin2hex(random_bytes(4));
        $this->database = $this->directory.'/sub/country.mmdb';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param list<string> $urls
     */
    private function updater(
        array $responses,
        ?array &$urls = null
    ): DbIpDatabaseUpdater {
        $http = new MockHttpClient(function (string $method, string $url) use (&$responses, &$urls): MockResponse {
            $urls[] = $url;

            return array_shift($responses);
        });

        return new DbIpDatabaseUpdater($http, $this->database, self::URL);
    }

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = fn (HttpClientInterface $http): DbIpDatabaseUpdater => new DbIpDatabaseUpdater($http, $this->database, self::URL, new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
    }

    public function testTheStatusSaysWhichMonthIsPublished(): void
    {
        $previous = (new DateTimeImmutable('first day of this month'))->modify('-1 month')->format('Y-m');

        $status = $this->updater([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['response_headers' => ['Last-Modified' => 'Tue, 01 Dec 2026 04:00:00 GMT']]),
        ], $urls)->checkStatus();

        $this->assertSame(RemoteState::Up, $status->state);
        $this->assertSame($previous.' published, made Tue, 01 Dec 2026 04:00:00 GMT.', $status->message);
        $this->assertSame(RemoteState::Down, $this->updater([new MockResponse('', ['http_code' => 404]), new MockResponse('', ['http_code' => 404])])->checkStatus()->state);
    }

    public function testAnUnreachableServerIsAFailureOfTheRemoteNotAMonthToSkip(): void
    {
        try {
            $this->updater([new MockResponse('', ['http_code' => 503]), $this->gzip('previous')], $urls)->update();
            $this->fail('A failing server was read as a month not out yet.');
        } catch (RemoteException $exception) {
            $this->assertSame(DbIpDatabaseUpdater::KEY, $exception->remoteKey);
        }

        $this->assertCount(1, $urls);
        $this->assertFileDoesNotExist($this->database);
    }

    public function testAFailedAutoUpdateIsReportedNotRaised(): void
    {
        $dispatcher = new class () implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };
        $subscriber = new DbIpAutoUpdateSubscriber(
            $this->updater([new MockResponse('', ['http_code' => 503])]),
            new ArrayAdapter(),
            new RemoteGuard(new RemoteReporter($dispatcher)),
            true
        );
        $event = new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());

        $subscriber->onTerminate($event);
        // The day is marked: nothing is asked again before tomorrow.
        $subscriber->onTerminate($event);

        $this->assertCount(1, $dispatcher->events);
        $this->assertSame(RemoteSignalKind::Failure, $dispatcher->events[0]->kind);
        $this->assertSame(DbIpDatabaseUpdater::KEY, $dispatcher->events[0]->remoteKey);
    }

    public function testAMachineWithoutTheFileFetchesItThoughAnotherSharingItsCacheAlreadyDid(): void
    {
        $cache = new ArrayAdapter();
        $event = new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());

        (new DbIpAutoUpdateSubscriber($this->updater([$this->gzip('database')]), $cache, new RemoteGuard(), true))->onTerminate($event);
        $this->assertFileExists($this->database);

        // The same day, on a machine with a disk of its own: what the first one fetched is not there.
        $other = $this->directory.'/other/country.mmdb';
        $updater = new DbIpDatabaseUpdater(new MockHttpClient([$this->gzip('database')]), $other, self::URL);
        (new DbIpAutoUpdateSubscriber($updater, $cache, new RemoteGuard(), true))->onTerminate($event);

        $this->assertFileExists($other);
    }

    public function testAFileGoneSinceItWasFetchedIsFetchedAgainWithoutWaitingForTheNextDay(): void
    {
        $subscriber = new DbIpAutoUpdateSubscriber($this->updater([$this->gzip('first'), $this->gzip('second')], $urls), new ArrayAdapter(), new RemoteGuard(), true);
        $event = new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());

        $subscriber->onTerminate($event);
        // In place and young: nothing more is asked.
        $subscriber->onTerminate($event);
        $this->assertCount(1, $urls);
        $this->assertSame('first', file_get_contents($this->database));

        // A release starting with an empty directory, while the cache still holds what it held.
        unlink($this->database);
        $subscriber->onTerminate($event);

        $this->assertFileExists($this->database);
        $this->assertSame('second', file_get_contents($this->database));
    }

    public function testTheExtensionBuildsItFromTheBundlesConfiguration(): void
    {
        $updater = $this->buildRemoteService(new WexampleSymfonyRemoteDbIpExtension(), DbIpDatabaseUpdater::class, ['database' => '/var/db-ip/country.mmdb', 'options' => ['retries' => 2]]);

        $this->assertEquals(new ClientOptions(timeout: 60, retries: 2), (new ReflectionProperty($updater, 'options'))->getValue($updater));
        $this->assertSame('/var/db-ip/country.mmdb', (new ReflectionProperty($updater, 'database'))->getValue($updater));
    }

    public function testTheExtensionHandsTheAutoUpdateItsGuard(): void
    {
        $subscriber = $this->buildRemoteService(
            new WexampleSymfonyRemoteDbIpExtension(),
            DbIpAutoUpdateSubscriber::class,
            prepare: static function (ContainerBuilder $container): void {
                // What the app holds: its cache, and symfony-remote's guard.
                $container->register('cache.app', ArrayAdapter::class);
                $container->register(RemoteGuard::class, RemoteGuard::class);
            }
        );

        $this->assertInstanceOf(RemoteGuard::class, (new ReflectionProperty($subscriber, 'guard'))->getValue($subscriber));
        $this->assertTrue((new ReflectionProperty($subscriber, 'autoUpdate'))->getValue($subscriber));
    }

    /**
     * The archive in pieces, as the network hands it.
     */
    private function gzip(string $content): MockResponse
    {
        return new MockResponse(str_split(gzencode($content), 7));
    }

    /**
     * Nothing a download wrote aside is left beside the database.
     */
    private function assertOnlyTheDatabaseIsLeft(): void
    {
        $this->assertSame([basename($this->database)], array_values(array_diff(scandir(dirname($this->database)), ['.', '..'])));
    }

    public function testTheMonthsFileIsInflatedInPlace(): void
    {
        $content = str_repeat('database bytes ', 1000);

        $month = $this->updater([$this->gzip($content)], $urls)->update();

        $this->assertSame((new DateTimeImmutable('first day of this month'))->format('Y-m'), $month);
        $this->assertSame([sprintf(self::URL, $month)], $urls);
        $this->assertSame($content, file_get_contents($this->database));
        $this->assertOnlyTheDatabaseIsLeft();
    }

    public function testTheArchiveInflatedToDiskIsNotKeptASecondTimeByTheTransport(): void
    {
        $buffer = null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$buffer): MockResponse {
            $buffer = $options['buffer'] ?? null;

            return $this->gzip('database bytes');
        });

        (new DbIpDatabaseUpdater($http, $this->database, self::URL))->update();

        // Left unsaid, the transport keeps what it hands out to give it again: a copy of the whole archive beside the file written.
        $this->assertFalse($buffer);
        $this->assertSame('database bytes', file_get_contents($this->database));
    }

    public function testThePreviousMonthIsTakenWhileTheNewOneIsNotOut(): void
    {
        $previous = (new DateTimeImmutable('first day of this month'))->modify('-1 month')->format('Y-m');

        $month = $this->updater([new MockResponse('', ['http_code' => 404]), $this->gzip('previous')], $urls)->update();

        $this->assertSame($previous, $month);
        $this->assertSame(sprintf(self::URL, $previous), $urls[1]);
        $this->assertSame('previous', file_get_contents($this->database));
    }

    public function testNeitherMonthOut(): void
    {
        $this->expectException(RuntimeException::class);

        $this->updater([new MockResponse('', ['http_code' => 404]), new MockResponse('', ['http_code' => 404])])->update();
    }

    public static function brokenDownloads(): array
    {
        $archive = gzencode(str_repeat('database bytes ', 1000));

        return [
            'an html page' => [['<html>Bad gateway</html>']],
            'an archive cut short' => [[substr($archive, 0, (int) (strlen($archive) / 2))]],
            'nothing' => [['']],
        ];
    }

    #[DataProvider('brokenDownloads')]
    public function testABrokenDownloadLeavesTheOldFileAndNothingElse(array $body): void
    {
        mkdir(dirname($this->database), 0775, true);
        file_put_contents($this->database, 'old database');

        try {
            $this->updater([new MockResponse($body)])->update();
            $this->fail('A broken download was put in place.');
        } catch (RuntimeException) {
        }

        $this->assertSame('old database', file_get_contents($this->database));
        $this->assertOnlyTheDatabaseIsLeft();
    }

    public function testTwoDownloadsAtOnceEachPutAWholeFileInPlace(): void
    {
        // The first is the shorter: written over the other's, it would leave the other's end after its own.
        $first = str_repeat('the automatic download ', 500);
        $second = str_repeat('the scheduled one ', 1000);
        $other = new DbIpDatabaseUpdater(new MockHttpClient([$this->gzip($second)]), $this->database, self::URL);

        // A transport that lets the other download run from its start to its end once the first has begun writing.
        $http = new class (new MockHttpClient([$this->gzip($first)]), $other->update(...)) implements HttpClientInterface {
            use DecoratorTrait;

            public function __construct(
                HttpClientInterface $client,
                private ?Closure $meanwhile,
            ) {
                $this->client = $client;
            }

            public function stream(
                ResponseInterface|iterable $responses,
                ?float $timeout = null
            ): ResponseStreamInterface {
                return new ResponseStream((function () use ($responses, $timeout): Generator {
                    foreach ($this->client->stream($responses, $timeout) as $response => $chunk) {
                        yield $response => $chunk;

                        if (null !== $this->meanwhile && ! $chunk->isFirst() && ! $chunk->isLast()) {
                            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                            $meanwhile();
                        }
                    }
                })());
            }
        };

        $month = (new DbIpDatabaseUpdater($http, $this->database, self::URL))->update();

        $this->assertSame((new DateTimeImmutable('first day of this month'))->format('Y-m'), $month);
        // The last to end is the one in place, and nothing of the other is mixed in it.
        $this->assertSame($first, file_get_contents($this->database));
        $this->assertOnlyTheDatabaseIsLeft();
    }

    public function testWhatADownloadStoppedHalfWayLeftIsRemovedByALaterOne(): void
    {
        mkdir(dirname($this->database), 0775, true);
        // Its process killed two hours ago: nobody is writing it any longer.
        file_put_contents($this->database.'.0a1b2c3d.part', 'half a database');
        touch($this->database.'.0a1b2c3d.part', time() - 2 * 3600);
        // Written to a moment ago: another download's, still running.
        file_put_contents($this->database.'.4e5f6a7b.part', 'half a database');

        $this->updater([$this->gzip('database')])->update();

        $this->assertFileDoesNotExist($this->database.'.0a1b2c3d.part');
        $this->assertFileExists($this->database.'.4e5f6a7b.part');
        $this->assertSame('database', file_get_contents($this->database));
    }

    public function testStaleness(): void
    {
        $updater = $this->updater([]);
        $this->assertTrue($updater->isStale());

        mkdir(dirname($this->database), 0775, true);
        file_put_contents($this->database, 'database');
        $this->assertFalse($updater->isStale());

        touch($this->database, time() - (DbIpDatabaseUpdater::MAX_AGE_DAYS + 1) * 86400);
        $this->assertTrue($updater->isStale());
    }
}
